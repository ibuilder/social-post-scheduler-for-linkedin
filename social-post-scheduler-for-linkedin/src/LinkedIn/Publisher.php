<?php
/**
 * Orchestrates a single publish attempt.
 *
 * @package WPLS
 */

namespace WPLS\LinkedIn;

use WP_Post;
use WPLS\Auth\TokenStore;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the preconditions, request and bookkeeping for publishing one post.
 *
 * @since 1.0.0
 */
class Publisher {

	/**
	 * How long the per-post lock is held, in seconds.
	 *
	 * Comfortably longer than the HTTP timeout so a slow request cannot be
	 * overtaken by a second worker.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const LOCK_TTL = 120;

	/**
	 * Payload builder.
	 *
	 * @since 1.0.0
	 * @var PostBuilder
	 */
	private $builder;

	/**
	 * Token store.
	 *
	 * @since 1.0.0
	 * @var TokenStore
	 */
	private $tokens;

	/**
	 * API client, when one was injected.
	 *
	 * @since 1.0.0
	 * @var Client|null
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param PostBuilder|null $builder Payload builder.
	 * @param TokenStore|null  $tokens  Token store.
	 * @param Client|null      $client  API client. Built lazily when omitted so a
	 *                                  refreshed token is picked up.
	 */
	public function __construct( PostBuilder $builder = null, TokenStore $tokens = null, Client $client = null ) {
		$this->builder = $builder instanceof PostBuilder ? $builder : new PostBuilder();
		$this->tokens  = $tokens instanceof TokenStore ? $tokens : new TokenStore();
		$this->client  = $client;
	}

	/**
	 * Publishes a post to LinkedIn.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $post_id Post id.
	 * @param bool $force   Publish again even when the post already has a URN.
	 * @return PublishResult Outcome of the attempt.
	 */
	public function publish( $post_id, $force = false ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return $this->finish( $post_id, PublishResult::skipped( __( 'The post no longer exists.', 'social-post-scheduler-for-linkedin' ) ) );
		}

		if ( 'publish' !== $post->post_status ) {
			return $this->finish( $post_id, PublishResult::skipped( __( 'The post is not published.', 'social-post-scheduler-for-linkedin' ) ) );
		}

		$existing_urn = (string) get_post_meta( $post_id, PostMeta::URN, true );

		if ( '' !== $existing_urn && ! $force ) {
			return $this->finish(
				$post_id,
				PublishResult::skipped( __( 'This post has already been published to LinkedIn.', 'social-post-scheduler-for-linkedin' ) )
			);
		}

		$author_urn = $this->builder->author_urn( $post );

		if ( '' === $author_urn ) {
			return $this->finish(
				$post_id,
				PublishResult::failure( __( 'No LinkedIn organization URN is configured.', 'social-post-scheduler-for-linkedin' ) )
			);
		}

		if ( ! $this->tokens->ensure_fresh() ) {
			return $this->finish(
				$post_id,
				PublishResult::failure( __( 'The LinkedIn connection is missing or expired. Reconnect the site to continue publishing.', 'social-post-scheduler-for-linkedin' ) )
			);
		}

		if ( ! $this->acquire_lock( $post_id ) ) {
			return $this->finish(
				$post_id,
				PublishResult::skipped( __( 'Another publish attempt for this post is already running.', 'social-post-scheduler-for-linkedin' ) )
			);
		}

		try {
			$payload = $this->builder->build_link_payload( $post, $author_urn );

			if ( '' === trim( (string) ( $payload['commentary'] ?? '' ) ) ) {
				return $this->finish(
					$post_id,
					PublishResult::failure( __( 'The generated LinkedIn commentary was empty.', 'social-post-scheduler-for-linkedin' ) )
				);
			}

			$client   = $this->client instanceof Client ? $this->client : new Client();
			$started  = time();
			$response = $client->create_post( $payload );

			$result = $response->is_success()
				? PublishResult::success( $response->created_urn(), $response )
				: PublishResult::failure( $response->error_message(), $response );

			$this->record( $post, $result, $started );

			return $this->finish( $post_id, $result, true );
		} finally {
			$this->release_lock( $post_id );
		}
	}

	/**
	 * Takes the per-post publish lock.
	 *
	 * WP-Cron can fire the same job twice under load, and an editor can press
	 * "post now" while a queued run is in flight.
	 *
	 * With a persistent object cache this uses wp_cache_add(), whose ADD is
	 * atomic on Redis and Memcached, so two workers cannot both win. Without
	 * one, wp_cache_add() is per-request only and the lock falls back to a
	 * transient, which is read-then-write and therefore best effort. The stored
	 * post URN is the real backstop in that case: it is checked before every
	 * send and written immediately after a success.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return bool True when this process holds the lock.
	 */
	private function acquire_lock( $post_id ) {
		$key = 'wpls_publish_lock_' . (int) $post_id;

		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key, time(), 'wpls', self::LOCK_TTL );
		}

		if ( get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, time(), self::LOCK_TTL );

		return true;
	}

	/**
	 * Releases the per-post publish lock.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private function release_lock( $post_id ) {
		$key = 'wpls_publish_lock_' . (int) $post_id;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, 'wpls' );

			return;
		}

		delete_transient( $key );
	}

	/**
	 * Writes post meta and a log row for a completed attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post       $post    Post that was published.
	 * @param PublishResult $result  Attempt outcome.
	 * @param int           $started Timestamp the request began.
	 * @return void
	 */
	private function record( WP_Post $post, PublishResult $result, $started ) {
		$attempt  = (int) get_post_meta( $post->ID, PostMeta::RETRY_COUNT, true );
		$response = $result->response();

		update_post_meta( $post->ID, PostMeta::LAST_STATUS, $result->status() );
		update_post_meta( $post->ID, PostMeta::LAST_ATTEMPT_AT, time() );

		if ( $result->is_success() ) {
			update_post_meta( $post->ID, PostMeta::URN, $result->urn() );
			delete_post_meta( $post->ID, PostMeta::LAST_ERROR );
			delete_post_meta( $post->ID, PostMeta::NEXT_RETRY_AT );
		} else {
			update_post_meta( $post->ID, PostMeta::LAST_ERROR, $result->message() );
		}

		Logger::log(
			$result->is_success() ? 'info' : 'error',
			$result->is_success()
				? sprintf(
					/* translators: %s: LinkedIn post URN. */
					__( 'Published to LinkedIn as %s.', 'social-post-scheduler-for-linkedin' ),
					$result->urn()
				)
				: $result->message(),
			array(
				'post_id'      => $post->ID,
				'action'       => 'publish',
				'status'       => $result->status(),
				'http_code'    => $result->http_code(),
				'linkedin_urn' => $result->urn(),
				'retry_count'  => $attempt,
				'scheduled_at' => get_post_time( 'U', true, $post ),
				'queued_at'    => (int) get_post_meta( $post->ID, PostMeta::QUEUED_AT, true ),
				'requested_at' => $started,
				'duration_ms'  => null === $response ? 0 : $response->duration_ms(),
				'context'      => null === $response ? null : array(
					'error_type' => $response->error_type(),
					'body'       => $this->summarize_body( $response->body() ),
				),
			)
		);
	}

	/**
	 * Logs the outcome if needed, fires the completion action, and returns the
	 * result unchanged.
	 *
	 * Attempts that never reached the API still have to appear on the Logs
	 * screen: "no organization URN" and "not connected" are the two failures an
	 * administrator is most likely to be debugging, and they would otherwise
	 * leave no trace anywhere.
	 *
	 * Skips are recorded at debug level so that routine ones, such as a queued
	 * job finding the post already published, do not drown out real failures.
	 *
	 * @since 1.0.0
	 *
	 * @param int           $post_id Post id.
	 * @param PublishResult $result  Attempt outcome.
	 * @param bool          $logged  Whether record() already stored a row.
	 * @return PublishResult The same result.
	 */
	private function finish( $post_id, PublishResult $result, $logged = false ) {
		if ( ! $logged && ! $result->is_success() ) {
			Logger::log(
				$result->is_skipped() ? 'debug' : 'error',
				$result->message(),
				array(
					'post_id' => (int) $post_id,
					'action'  => 'publish',
					'status'  => $result->status(),
				)
			);
		}

		/**
		 * Fires after a publish attempt completes, whatever the outcome.
		 *
		 * @since 1.0.0
		 *
		 * @param PublishResult $result  Attempt outcome.
		 * @param int           $post_id Post id.
		 */
		do_action( 'wpls_publish_result', $result, (int) $post_id );

		return $result;
	}

	/**
	 * Reduces an error body to something safe and small enough to log.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $body Decoded response body.
	 * @return array<string, mixed> Trimmed body.
	 */
	private function summarize_body( array $body ) {
		$keep = array();

		foreach ( array( 'status', 'code', 'message', 'serviceErrorCode', 'errorDetailType' ) as $key ) {
			if ( isset( $body[ $key ] ) && is_scalar( $body[ $key ] ) ) {
				$keep[ $key ] = $body[ $key ];
			}
		}

		return $keep;
	}

	/**
	 * Runs a lightweight authenticated call to verify the stored credentials.
	 *
	 * Any response other than a transport failure or a 401 proves the token is
	 * valid; a 403 only means this app cannot enumerate pages, which is normal
	 * for apps without an organization admin scope.
	 *
	 * @since 1.0.0
	 *
	 * @return array{ok: bool, message: string, status: int} Diagnostic summary.
	 */
	public function test_connection() {
		if ( ! $this->tokens->is_connected() ) {
			return array(
				'ok'      => false,
				'message' => __( 'This site is not connected to LinkedIn yet.', 'social-post-scheduler-for-linkedin' ),
				'status'  => 0,
			);
		}

		$this->tokens->ensure_fresh();

		$client   = $this->client instanceof Client ? $this->client : new Client();
		$response = $client->get_organizations();

		if ( $response->is_success() ) {
			$count = isset( $response->body()['elements'] ) && is_array( $response->body()['elements'] )
				? count( $response->body()['elements'] )
				: 0;

			return array(
				'ok'      => true,
				'message' => sprintf(
					/* translators: %d: number of LinkedIn pages the connected account administers. */
					_n(
						'Connected. The authorised account administers %d LinkedIn page.',
						'Connected. The authorised account administers %d LinkedIn pages.',
						$count,
						'social-post-scheduler-for-linkedin'
					),
					$count
				),
				'status'  => $response->status(),
			);
		}

		if ( 401 === $response->status() ) {
			return array(
				'ok'      => false,
				'message' => __( 'LinkedIn rejected the stored access token. Reconnect the site.', 'social-post-scheduler-for-linkedin' ),
				'status'  => 401,
			);
		}

		if ( 403 === $response->status() ) {
			return array(
				'ok'      => true,
				'message' => __( 'Connected. The token is valid, but this LinkedIn app cannot list pages, so the organization URN must be entered manually.', 'social-post-scheduler-for-linkedin' ),
				'status'  => 403,
			);
		}

		return array(
			'ok'      => false,
			'message' => $response->error_message(),
			'status'  => $response->status(),
		);
	}

	/**
	 * Returns the configured author URN.
	 *
	 * @since 1.0.0
	 *
	 * @return string Author URN.
	 */
	public function author_urn() {
		return $this->builder->author_urn();
	}
}

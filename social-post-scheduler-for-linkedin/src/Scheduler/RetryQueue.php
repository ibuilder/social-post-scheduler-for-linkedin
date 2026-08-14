<?php
/**
 * Background queue and retry policy for publish jobs.
 *
 * @package WPLS
 */

namespace WPLS\Scheduler;

use WPLS\LinkedIn\PublishResult;
use WPLS\LinkedIn\Publisher;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules publish attempts and re-schedules the ones worth retrying.
 *
 * Action Scheduler is used when a sibling plugin provides it, because it
 * survives long queues and gives admins a visible job list. Otherwise the
 * plugin falls back to WP-Cron, which is available everywhere.
 *
 * @since 1.0.0
 */
class RetryQueue {

	/**
	 * Hook name for a queued publish attempt.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const HOOK = 'wpls_publish_post';

	/**
	 * Hook name for the daily log pruning job.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const PRUNE_HOOK = 'wpls_prune_logs';

	/**
	 * Action Scheduler group name.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const GROUP = 'wpls';

	/**
	 * Backoff delays, in seconds, indexed by attempt number.
	 *
	 * @since 1.0.0
	 * @var int[]
	 */
	private const BACKOFF = array(
		5 * MINUTE_IN_SECONDS,
		30 * MINUTE_IN_SECONDS,
		2 * HOUR_IN_SECONDS,
		12 * HOUR_IN_SECONDS,
	);

	/**
	 * Publisher used to run jobs.
	 *
	 * @since 1.0.0
	 * @var Publisher|null
	 */
	private $publisher;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Publisher|null $publisher Publisher override, used by tests.
	 */
	public function __construct( Publisher $publisher = null ) {
		$this->publisher = $publisher;
	}

	/**
	 * Returns the maximum number of attempts before a job is abandoned.
	 *
	 * @since 1.0.0
	 *
	 * @return int Attempt ceiling.
	 */
	public static function max_attempts() {
		/**
		 * Filters how many times a failed publish is retried.
		 *
		 * @since 1.0.0
		 *
		 * @param int $attempts Maximum attempts, including the first.
		 */
		return max( 1, (int) apply_filters( 'wpls_max_attempts', count( self::BACKOFF ) + 1 ) );
	}

	/**
	 * Whether Action Scheduler is available on this site.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when Action Scheduler can be used.
	 */
	public static function has_action_scheduler() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Whether WordPress's own cron spawner has been switched off.
	 *
	 * When DISABLE_WP_CRON is set, something outside WordPress must call
	 * wp-cron.php on a schedule. If nothing does, queued posts are recorded but
	 * never sent, which otherwise fails silently. Action Scheduler is affected
	 * too: it is driven by the same cron spawn unless a runner is configured.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when WP-Cron will not spawn itself.
	 */
	public static function wp_cron_is_disabled() {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	/**
	 * Registers the queue's hook callbacks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
		add_action( self::PRUNE_HOOK, array( $this, 'prune' ) );
	}

	/**
	 * Queues a publish attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id   Post id.
	 * @param int $timestamp When to run. Defaults to as soon as possible.
	 * @param int $attempt   Zero-based attempt number.
	 * @return bool True when the job was scheduled.
	 */
	public function enqueue( $post_id, $timestamp = 0, $attempt = 0 ) {
		$post_id   = (int) $post_id;
		$attempt   = max( 0, (int) $attempt );
		$timestamp = $timestamp > 0 ? (int) $timestamp : time();

		if ( $post_id <= 0 ) {
			return false;
		}

		$args = array( $post_id, $attempt );

		if ( self::has_action_scheduler() ) {
			$scheduled = (bool) as_schedule_single_action( $timestamp, self::HOOK, $args, self::GROUP );
		} else {
			/*
			 * WP-Cron silently ignores a duplicate event with the same hook,
			 * args and timestamp, so clear any existing one before scheduling
			 * to make re-queuing deterministic.
			 */
			$existing = wp_next_scheduled( self::HOOK, $args );

			if ( false !== $existing ) {
				wp_unschedule_event( $existing, self::HOOK, $args );
			}

			$scheduled = false !== wp_schedule_single_event( $timestamp, self::HOOK, $args );
		}

		/*
		 * Only claim the post is queued once it actually is. Writing the state
		 * up front would leave a post reading "queued" for ever when scheduling
		 * failed.
		 */
		if ( ! $scheduled ) {
			return false;
		}

		if ( 0 === $attempt ) {
			update_post_meta( $post_id, PostMeta::QUEUED_AT, time() );
			update_post_meta( $post_id, PostMeta::LAST_STATUS, 'queued' );
		}

		update_post_meta( $post_id, PostMeta::RETRY_COUNT, $attempt );
		update_post_meta( $post_id, PostMeta::NEXT_RETRY_AT, $timestamp );

		return true;
	}

	/**
	 * Runs a queued publish attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @param int $attempt Zero-based attempt number.
	 * @return void
	 */
	public function run( $post_id, $attempt = 0 ) {
		$post_id = (int) $post_id;
		$attempt = max( 0, (int) $attempt );

		$publisher = $this->publisher instanceof Publisher ? $this->publisher : new Publisher();
		$result    = $publisher->publish( $post_id );

		delete_post_meta( $post_id, PostMeta::NEXT_RETRY_AT );

		if ( $result->is_success() || $result->is_skipped() ) {
			return;
		}

		$this->maybe_retry( $post_id, $attempt, $result );
	}

	/**
	 * Schedules the next attempt when the failure is transient.
	 *
	 * @since 1.0.0
	 *
	 * @param int           $post_id Post id.
	 * @param int           $attempt Attempt number that just failed.
	 * @param PublishResult $result  Failure detail.
	 * @return bool True when another attempt was scheduled.
	 */
	public function maybe_retry( $post_id, $attempt, PublishResult $result ) {
		$post_id = (int) $post_id;
		$attempt = (int) $attempt;

		if ( ! $result->is_retryable() ) {
			update_post_meta( $post_id, PostMeta::LAST_STATUS, 'failed' );

			Logger::warning(
				__( 'Not retrying: LinkedIn rejected the request in a way that needs an administrator to intervene.', 'social-post-scheduler-for-linkedin' ),
				array(
					'post_id'     => $post_id,
					'action'      => 'retry_skipped',
					'status'      => 'failed',
					'http_code'   => $result->http_code(),
					'retry_count' => $attempt,
				)
			);

			return false;
		}

		$next = $attempt + 1;

		if ( $next >= self::max_attempts() ) {
			update_post_meta( $post_id, PostMeta::LAST_STATUS, 'failed' );

			Logger::error(
				sprintf(
					/* translators: %d: number of attempts made. */
					__( 'Giving up after %d failed attempts. Use Resend on the Logs screen to try again.', 'social-post-scheduler-for-linkedin' ),
					$next
				),
				array(
					'post_id'     => $post_id,
					'action'      => 'retry_exhausted',
					'status'      => 'failed',
					'http_code'   => $result->http_code(),
					'retry_count' => $attempt,
				)
			);

			return false;
		}

		// Copy to a local first: end() takes its argument by reference.
		$backoff = self::BACKOFF;
		$delay   = $backoff[ $attempt ] ?? $backoff[ count( $backoff ) - 1 ];

		// A 429 or 503 may carry an explicit Retry-After; honour it when longer.
		$response = $result->response();

		if ( null !== $response && $response->retry_after() > $delay ) {
			$delay = $response->retry_after();
		}

		/**
		 * Filters the delay before the next retry.
		 *
		 * @since 1.0.0
		 *
		 * @param int           $delay   Delay in seconds.
		 * @param int           $attempt Attempt number that just failed.
		 * @param int           $post_id Post id.
		 * @param PublishResult $result  Failure detail.
		 */
		$delay = max( 30, (int) apply_filters( 'wpls_retry_delay', $delay, $attempt, $post_id, $result ) );

		update_post_meta( $post_id, PostMeta::LAST_STATUS, 'retrying' );

		Logger::warning(
			sprintf(
				/* translators: 1: attempt number, 2: human readable delay. */
				__( 'Attempt %1$d failed; retrying in %2$s.', 'social-post-scheduler-for-linkedin' ),
				$next,
				human_time_diff( time(), time() + $delay )
			),
			array(
				'post_id'     => $post_id,
				'action'      => 'retry_scheduled',
				'status'      => 'retrying',
				'http_code'   => $result->http_code(),
				'retry_count' => $attempt,
			)
		);

		return $this->enqueue( $post_id, time() + $delay, $next );
	}

	/**
	 * Cancels every pending job for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function cancel( $post_id ) {
		$post_id  = (int) $post_id;
		$attempts = self::max_attempts();

		if ( self::has_action_scheduler() ) {
			for ( $attempt = 0; $attempt < $attempts; $attempt++ ) {
				as_unschedule_all_actions( self::HOOK, array( $post_id, $attempt ), self::GROUP );
			}
		} else {
			for ( $attempt = 0; $attempt < $attempts; $attempt++ ) {
				$args      = array( $post_id, $attempt );
				$timestamp = wp_next_scheduled( self::HOOK, $args );

				while ( false !== $timestamp ) {
					wp_unschedule_event( $timestamp, self::HOOK, $args );
					$timestamp = wp_next_scheduled( self::HOOK, $args );
				}
			}
		}

		delete_post_meta( $post_id, PostMeta::NEXT_RETRY_AT );
	}

	/**
	 * Re-queues a post from scratch, clearing prior failure state.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return bool True when the job was scheduled.
	 */
	public function requeue( $post_id ) {
		$post_id = (int) $post_id;

		$this->cancel( $post_id );

		delete_post_meta( $post_id, PostMeta::LAST_ERROR );
		update_post_meta( $post_id, PostMeta::RETRY_COUNT, 0 );

		return $this->enqueue( $post_id, time(), 0 );
	}

	/**
	 * Removes log rows older than the configured retention window.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function prune() {
		$removed = LogRepository::prune( Options::log_retention_days() );

		if ( $removed > 0 ) {
			Logger::debug(
				sprintf(
					/* translators: %d: number of deleted log rows. */
					__( 'Pruned %d expired log rows.', 'social-post-scheduler-for-linkedin' ),
					$removed
				),
				array(
					'action' => 'prune_logs',
					'status' => 'info',
				)
			);
		}
	}
}

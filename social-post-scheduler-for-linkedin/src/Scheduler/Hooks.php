<?php
/**
 * WordPress hooks that feed the publish queue.
 *
 * @package WPLS
 */

namespace WPLS\Scheduler;

use WP_Post;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Decides when a post becomes a LinkedIn publish job.
 *
 * The API call never happens inline: the editor's save request only writes a
 * queue entry, so a slow or failing LinkedIn never blocks publishing in
 * WordPress.
 *
 * @since 1.0.0
 */
class Hooks {

	/**
	 * Queue used to schedule jobs.
	 *
	 * @since 1.0.0
	 * @var RetryQueue
	 */
	private $queue;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param RetryQueue|null $queue Queue override, used by tests.
	 */
	public function __construct( RetryQueue $queue = null ) {
		$this->queue = $queue instanceof RetryQueue ? $queue : new RetryQueue();
	}

	/**
	 * Registers the hook callbacks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_delete_post' ) );
	}

	/**
	 * Queues a LinkedIn publish when a post reaches the published state.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $new_status Status being applied.
	 * @param string  $old_status Status being replaced.
	 * @param WP_Post $post       Post object.
	 * @return void
	 */
	public function on_transition_post_status( $new_status, $old_status, $post ) {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$should_queue = $this->should_queue( $new_status, $old_status, $post );

		/**
		 * Filters whether a post should be queued for LinkedIn publishing.
		 *
		 * @since 1.0.0
		 *
		 * @param bool    $should_queue Whether to queue the post.
		 * @param WP_Post $post         Post object.
		 * @param string  $new_status   Status being applied.
		 * @param string  $old_status   Status being replaced.
		 */
		$should_queue = (bool) apply_filters( 'wpls_should_queue_post', $should_queue, $post, $new_status, $old_status );

		if ( ! $should_queue ) {
			return;
		}

		$dedupe   = $this->dedupe_hash( $post );
		$existing = (string) get_post_meta( $post->ID, PostMeta::DEDUPE, true );

		if ( $existing === $dedupe ) {
			return;
		}

		/*
		 * Only record the dedupe hash once the job is genuinely scheduled.
		 * Writing it first would mean a failed schedule left the post
		 * permanently un-queueable for this revision, with nothing to show for
		 * it: another plugin short-circuiting pre_schedule_event is enough to
		 * cause that.
		 */
		if ( ! $this->queue->enqueue( $post->ID, time(), 0 ) ) {
			Logger::error(
				__( 'Could not schedule the LinkedIn publish job. Check that WP-Cron is working, then use Resend on the Logs screen.', 'social-post-scheduler-for-linkedin' ),
				array(
					'post_id' => $post->ID,
					'action'  => 'queue',
					'status'  => 'failed',
				)
			);

			return;
		}

		update_post_meta( $post->ID, PostMeta::DEDUPE, $dedupe );

		Logger::info(
			__( 'Queued for publishing to LinkedIn.', 'social-post-scheduler-for-linkedin' ),
			array(
				'post_id'      => $post->ID,
				'action'       => 'queue',
				'status'       => 'queued',
				'scheduled_at' => get_post_time( 'U', true, $post ),
				'queued_at'    => time(),
			)
		);
	}

	/**
	 * Applies the built-in eligibility rules.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $new_status Status being applied.
	 * @param string  $old_status Status being replaced.
	 * @param WP_Post $post       Post object.
	 * @return bool Whether the post qualifies for queueing.
	 */
	private function should_queue( $new_status, $old_status, WP_Post $post ) {
		// Only the moment a post first becomes public is interesting.
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return false;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return false;
		}

		if ( ! in_array( $post->post_type, Options::post_types(), true ) ) {
			return false;
		}

		// Password protected posts would only expose a login wall on LinkedIn.
		if ( '' !== (string) $post->post_password ) {
			return false;
		}

		if ( ! $this->is_enabled_for_post( $post ) ) {
			return false;
		}

		// Already sent: nothing to do until an admin explicitly resends.
		if ( '' !== (string) get_post_meta( $post->ID, PostMeta::URN, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Determines whether LinkedIn publishing is switched on for a post.
	 *
	 * Posts that predate the plugin, or that were created outside the editor,
	 * have no stored preference and fall back to the site default.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post object.
	 * @return bool Whether the post opts in.
	 */
	public function is_enabled_for_post( WP_Post $post ) {
		$stored = get_post_meta( $post->ID, PostMeta::ENABLED, true );

		if ( '' === $stored || null === $stored ) {
			return Options::auto_post_default();
		}

		return (bool) $stored;
	}

	/**
	 * Builds the hash used to suppress duplicate queue entries.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post object.
	 * @return string Hash value.
	 */
	public function dedupe_hash( WP_Post $post ) {
		return hash(
			'sha256',
			implode(
				'|',
				array(
					(string) $post->ID,
					(string) get_permalink( $post ),
					(string) get_post_modified_time( 'U', true, $post ),
				)
			)
		);
	}

	/**
	 * Removes queue entries and history when a post is permanently deleted.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function on_delete_post( $post_id ) {
		$post_id = (int) $post_id;

		$this->queue->cancel( $post_id );
		LogRepository::delete_for_post( $post_id );
	}
}

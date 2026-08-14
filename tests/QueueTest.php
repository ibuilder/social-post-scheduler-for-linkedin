<?php
/**
 * Queue creation, guards and deduplication.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\Scheduler\Hooks;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\PostMeta;

/**
 * Covers when a post transition does and does not create a background job.
 */
class QueueTest extends TestCase {

	/**
	 * Returns whether a publish job is scheduled for a post.
	 *
	 * @param int $post_id Post id.
	 * @return bool True when a first-attempt job exists.
	 */
	private function is_queued( $post_id ) {
		return false !== wp_next_scheduled( RetryQueue::HOOK, array( (int) $post_id, 0 ) );
	}

	/**
	 * A scheduled post moving to published is queued exactly once.
	 *
	 * @return void
	 */
	public function test_future_to_publish_queues_the_post() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		$this->assertTrue( $this->is_queued( $post->ID ) );
		$this->assertSame( 'queued', get_post_meta( $post->ID, PostMeta::LAST_STATUS, true ) );
	}

	/**
	 * Publishing straight from draft is queued too.
	 *
	 * @return void
	 */
	public function test_draft_to_publish_queues_the_post() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		( new Hooks() )->on_transition_post_status( 'publish', 'draft', $post );

		$this->assertTrue( $this->is_queued( $post->ID ) );
	}

	/**
	 * An already published post being edited is not re-queued.
	 *
	 * @return void
	 */
	public function test_publish_to_publish_does_not_queue() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		( new Hooks() )->on_transition_post_status( 'publish', 'publish', $post );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * Transitions to non-public statuses are ignored.
	 *
	 * @return void
	 */
	public function test_non_publish_transitions_are_ignored() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		$hooks = new Hooks();
		$hooks->on_transition_post_status( 'draft', 'publish', $post );
		$hooks->on_transition_post_status( 'trash', 'publish', $post );
		$hooks->on_transition_post_status( 'pending', 'draft', $post );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * A post that opted out is never queued.
	 *
	 * @return void
	 */
	public function test_disabled_post_is_not_queued() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '' );

		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * With no stored preference the site default decides.
	 *
	 * @return void
	 */
	public function test_site_default_applies_when_the_post_has_no_preference() {
		$post = $this->make_post();
		delete_post_meta( $post->ID, PostMeta::ENABLED );

		update_option( 'wpls_auto_post_default', false );
		$this->assertFalse( ( new Hooks() )->is_enabled_for_post( $post ) );

		update_option( 'wpls_auto_post_default', true );
		$this->assertTrue( ( new Hooks() )->is_enabled_for_post( $post ) );
	}

	/**
	 * Unsupported post types are skipped.
	 *
	 * @return void
	 */
	public function test_unsupported_post_types_are_skipped() {
		$page = $this->make_post( array( 'post_type' => 'page' ) );
		update_post_meta( $page->ID, PostMeta::ENABLED, '1' );

		update_option( 'wpls_post_types', array( 'post' ) );

		( new Hooks() )->on_transition_post_status( 'publish', 'draft', $page );

		$this->assertFalse( $this->is_queued( $page->ID ) );
	}

	/**
	 * Password protected posts are skipped: LinkedIn would only see a login wall.
	 *
	 * @return void
	 */
	public function test_password_protected_posts_are_skipped() {
		$post = $this->make_post( array( 'post_password' => 'hunter2' ) );
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * A post that already reached LinkedIn is not queued again.
	 *
	 * @return void
	 */
	public function test_post_with_an_existing_urn_is_not_queued() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );
		update_post_meta( $post->ID, PostMeta::URN, 'urn:li:share:1' );

		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * Repeated identical transitions produce a single job.
	 *
	 * @return void
	 */
	public function test_dedupe_hash_suppresses_a_repeated_transition() {
		$post  = $this->make_post();
		$hooks = new Hooks();

		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		$hooks->on_transition_post_status( 'publish', 'future', $post );

		$stored = get_post_meta( $post->ID, PostMeta::DEDUPE, true );
		$this->assertNotEmpty( $stored );
		$this->assertSame( $hooks->dedupe_hash( $post ), $stored );

		// Clear the scheduled job, then fire the identical transition again.
		( new RetryQueue() )->cancel( $post->ID );

		$hooks->on_transition_post_status( 'publish', 'future', $post );

		$this->assertFalse( $this->is_queued( $post->ID ), 'The duplicate transition should not have re-queued the post.' );
	}

	/**
	 * The filter can veto a post that would otherwise qualify.
	 *
	 * @return void
	 */
	public function test_should_queue_filter_can_veto() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		add_filter( 'wpls_should_queue_post', '__return_false' );

		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		remove_filter( 'wpls_should_queue_post', '__return_false' );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}

	/**
	 * Deleting a post clears its pending jobs.
	 *
	 * @return void
	 */
	public function test_deleting_a_post_cancels_its_jobs() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		$hooks = new Hooks();
		$hooks->on_transition_post_status( 'publish', 'future', $post );
		$this->assertTrue( $this->is_queued( $post->ID ) );

		$hooks->on_delete_post( $post->ID );

		$this->assertFalse( $this->is_queued( $post->ID ) );
	}
}

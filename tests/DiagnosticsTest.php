<?php
/**
 * Regressions for failures that previously left no trace.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\Admin\Notices;
use WPLS\Auth\TokenStore;
use WPLS\LinkedIn\Publisher;
use WPLS\Scheduler\Hooks;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Crypto;

/**
 * Covers the diagnostics an administrator relies on when publishing breaks.
 *
 * Every one of these failure modes previously succeeded silently, which made
 * the Logs screen misleading rather than merely incomplete.
 */
class DiagnosticsTest extends TestCase {

	/**
	 * A missing organization URN is written to the log table.
	 *
	 * @return void
	 */
	public function test_missing_author_urn_is_logged() {
		Options::set_secret( 'wpls_access_token', 'tok' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', '' );

		$post = $this->make_post();

		$this->assertFalse( ( new Publisher() )->publish( $post->ID )->is_success() );

		$row = LogRepository::latest_for_post( $post->ID );

		$this->assertNotNull( $row, 'The failure must be visible on the Logs screen.' );
		$this->assertSame( 'failed', $row->status );
		$this->assertStringContainsString( 'organization', strtolower( $row->message ) );
	}

	/**
	 * A disconnected site is written to the log table.
	 *
	 * @return void
	 */
	public function test_disconnected_site_is_logged() {
		( new TokenStore() )->clear();
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );

		$post = $this->make_post();

		( new Publisher() )->publish( $post->ID );

		$row = LogRepository::latest_for_post( $post->ID );

		$this->assertNotNull( $row );
		$this->assertSame( 'failed', $row->status );
	}

	/**
	 * Empty commentary is reported rather than sent as a blank post.
	 *
	 * @return void
	 */
	public function test_empty_commentary_is_logged() {
		Options::set_secret( 'wpls_access_token', 'tok' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );

		$post = $this->make_post();

		$blank = static function () {
			return '';
		};

		add_filter( 'wpls_post_text', $blank );
		$result = ( new Publisher() )->publish( $post->ID );
		remove_filter( 'wpls_post_text', $blank );

		$this->assertFalse( $result->is_success() );

		$row = LogRepository::latest_for_post( $post->ID );

		$this->assertNotNull( $row );
		$this->assertSame( 'failed', $row->status );
	}

	/**
	 * Routine skips stay out of the log at the default verbosity.
	 *
	 * @return void
	 */
	public function test_skips_are_quiet_at_default_verbosity() {
		Options::set( 'wpls_logging_level', 'info' );
		Options::set_secret( 'wpls_access_token', 'tok' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );

		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::URN, 'urn:li:share:already' );

		$this->assertTrue( ( new Publisher() )->publish( $post->ID )->is_skipped() );
		$this->assertSame( 0, LogRepository::count( array( 'post_id' => $post->ID ) ) );
	}

	/**
	 * Turning verbosity up makes those same skips visible.
	 *
	 * @return void
	 */
	public function test_skips_are_visible_at_debug_verbosity() {
		Options::set( 'wpls_logging_level', 'debug' );
		Options::set_secret( 'wpls_access_token', 'tok' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );

		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::URN, 'urn:li:share:already' );

		( new Publisher() )->publish( $post->ID );

		$row = LogRepository::latest_for_post( $post->ID );

		$this->assertNotNull( $row );
		$this->assertSame( 'skipped', $row->status );
	}

	/**
	 * A failed schedule leaves the post re-queueable and says so.
	 *
	 * @return void
	 */
	public function test_failed_schedule_does_not_persist_the_dedupe_hash() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		// Simulate another plugin short-circuiting cron scheduling.
		$block = static function () {
			return false;
		};

		add_filter( 'pre_schedule_event', $block );
		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );
		remove_filter( 'pre_schedule_event', $block );

		$this->assertSame(
			'',
			(string) get_post_meta( $post->ID, PostMeta::DEDUPE, true ),
			'A post whose job never scheduled must stay re-queueable.'
		);

		$row = LogRepository::latest_for_post( $post->ID );
		$this->assertNotNull( $row, 'A scheduling failure must be reported.' );
		$this->assertSame( 'failed', $row->status );

		// With scheduling working again, the same transition must now queue.
		( new Hooks() )->on_transition_post_status( 'publish', 'future', $post );

		$this->assertNotFalse( wp_next_scheduled( RetryQueue::HOOK, array( $post->ID, 0 ) ) );
		$this->assertNotSame( '', (string) get_post_meta( $post->ID, PostMeta::DEDUPE, true ) );
	}

	/**
	 * A successful schedule still records the dedupe hash.
	 *
	 * @return void
	 */
	public function test_successful_schedule_persists_the_dedupe_hash() {
		$post  = $this->make_post();
		$hooks = new Hooks();

		update_post_meta( $post->ID, PostMeta::ENABLED, '1' );

		$hooks->on_transition_post_status( 'publish', 'future', $post );

		$this->assertSame( $hooks->dedupe_hash( $post ), get_post_meta( $post->ID, PostMeta::DEDUPE, true ) );
	}

	/**
	 * An unencodable payload is reported instead of sent as an empty body.
	 *
	 * @return void
	 */
	public function test_unencodable_payload_is_rejected_before_sending() {
		Options::set_secret( 'wpls_access_token', 'tok' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );

		$sent = false;

		add_filter(
			'pre_http_request',
			static function () use ( &$sent ) {
				$sent = true;

				return array(
					'headers'  => array(),
					'body'     => '{}',
					'response' => array(
						'code'    => 201,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);

		// INF cannot be represented in JSON, so encoding fails.
		$breaker = static function ( $payload ) {
			$payload['broken'] = INF;

			return $payload;
		};

		add_filter( 'wpls_linkedin_payload', $breaker );

		$post   = $this->make_post();
		$result = ( new Publisher() )->publish( $post->ID );

		remove_filter( 'wpls_linkedin_payload', $breaker );
		remove_all_filters( 'pre_http_request' );

		$this->assertFalse( $result->is_success() );
		$this->assertFalse( $sent, 'No HTTP request should have been made with an unencodable body.' );
		$this->assertSame( '', (string) get_post_meta( $post->ID, PostMeta::URN, true ) );

		$row = LogRepository::latest_for_post( $post->ID );
		$this->assertNotNull( $row );
		$this->assertSame( 'failed', $row->status );
	}

	/**
	 * Content with invalid UTF-8 still produces a sendable body.
	 *
	 * Databases migrated from latin1 routinely contain byte sequences that are
	 * not valid UTF-8, and those posts must not become unpublishable.
	 *
	 * @return void
	 */
	public function test_invalid_utf8_content_still_encodes() {
		$post = $this->make_post();

		/*
		 * WordPress strips invalid bytes on insert, so they can only reach the
		 * builder from a row written outside the API, which is exactly what a
		 * latin1 import produces. Mutate the loaded object to reproduce that
		 * without asking the database to store something it will reject.
		 */
		$post->post_title   = 'Caf' . chr( 0xE9 ) . ' notes';
		$post->post_content = 'Broken ' . chr( 0xB1 ) . chr( 0xC3 ) . ' bytes';

		$payload = ( new \WPLS\LinkedIn\PostBuilder() )->build_link_payload( $post, 'urn:li:organization:1' );

		$json = wp_json_encode( $payload );

		$this->assertIsString( $json, 'A post with invalid UTF-8 must still produce a sendable body.' );
		$this->assertIsArray( json_decode( $json, true ) );
	}

	/**
	 * Connection notices appear where the fix is, and nowhere else.
	 *
	 * Plugin directory guideline 11 treats warnings that follow an
	 * administrator around the admin as hijacking, so these must not reach the
	 * Dashboard or unrelated screens.
	 *
	 * @return void
	 */
	public function test_connection_notices_are_scoped_to_relevant_screens() {
		// CLI does not load the admin bootstrap, so pull in the screen API.
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';

		( new TokenStore() )->clear();

		$admin = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
			)
		);

		$this->assertNotEmpty( $admin, 'The test site needs an administrator.' );

		$previous = get_current_user_id();
		wp_set_current_user( $admin[0]->ID );

		$notices = new Notices();

		$render = static function () use ( $notices ) {
			ob_start();
			$notices->render();

			return (string) ob_get_clean();
		};

		$expectations = array(
			'dashboard'            => false,
			'edit-post'            => false,
			'options-general'      => false,
			'plugins'              => true,
			'toplevel_page_wpls-settings' => true,
		);

		foreach ( $expectations as $screen_id => $should_show ) {
			set_current_screen( $screen_id );

			$output = $render();

			if ( $should_show ) {
				$this->assertStringContainsString(
					'not connected to LinkedIn',
					$output,
					"Expected a connection notice on the {$screen_id} screen."
				);
			} else {
				$this->assertStringNotContainsString(
					'not connected to LinkedIn',
					$output,
					"A connection notice must not appear on the {$screen_id} screen."
				);
			}
		}

		wp_set_current_user( $previous );
	}

	/**
	 * A stored secret that no longer decrypts is reported as unreadable.
	 *
	 * @return void
	 */
	public function test_undecryptable_secret_is_detected() {
		if ( ! Crypto::is_available() ) {
			$this->markTestSkipped( 'OpenSSL AES-256-GCM is not available on this host.' );
		}

		// Well formed envelope, but not ciphertext this site's key can authenticate.
		update_option( 'wpls_client_secret', 'wpls1:' . base64_encode( random_bytes( 64 ) ) );

		$this->assertTrue( Options::secret_is_unreadable( 'wpls_client_secret' ) );
		$this->assertSame( '', Options::client_secret() );
	}

	/**
	 * A readable secret is not misreported as broken.
	 *
	 * @return void
	 */
	public function test_readable_secret_is_not_flagged() {
		Options::set_secret( 'wpls_client_secret', 'a-real-secret' );

		$this->assertFalse( Options::secret_is_unreadable( 'wpls_client_secret' ) );
		$this->assertSame( 'a-real-secret', Options::client_secret() );
	}

	/**
	 * An absent secret is not misreported as broken.
	 *
	 * @return void
	 */
	public function test_absent_secret_is_not_flagged() {
		update_option( 'wpls_client_secret', '' );

		$this->assertFalse( Options::secret_is_unreadable( 'wpls_client_secret' ) );
	}
}

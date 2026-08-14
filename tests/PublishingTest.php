<?php
/**
 * Publishing, idempotency, OAuth state and secret handling.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\Auth\OAuthController;
use WPLS\Auth\TokenStore;
use WPLS\LinkedIn\Publisher;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Crypto;

/**
 * Covers the end-to-end publish path and the security-sensitive helpers.
 */
class PublishingTest extends TestCase {

	/**
	 * Puts the site into a connected, fully configured state.
	 *
	 * @return void
	 */
	private function connect() {
		Options::set_secret( 'wpls_access_token', 'test-access-token' );
		Options::set( 'wpls_token_expires_at', time() + ( 30 * DAY_IN_SECONDS ) );
		Options::set( 'wpls_author_urn', 'urn:li:organization:1234' );
	}

	/**
	 * A successful call stores the URN and marks the post published.
	 *
	 * @return void
	 */
	public function test_successful_publish_records_the_urn() {
		$this->connect();
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:777' ) );

		$post   = $this->make_post();
		$result = ( new Publisher() )->publish( $post->ID );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'urn:li:share:777', $result->urn() );
		$this->assertSame( 'urn:li:share:777', get_post_meta( $post->ID, PostMeta::URN, true ) );
		$this->assertSame( 'success', get_post_meta( $post->ID, PostMeta::LAST_STATUS, true ) );
	}

	/**
	 * Every attempt lands in the log table with its HTTP status.
	 *
	 * @return void
	 */
	public function test_attempts_are_logged_with_the_status_code() {
		$this->connect();
		$this->stub_http( 422, array( 'message' => 'FIELD_LENGTH_TOO_LONG' ) );

		$post = $this->make_post();
		( new Publisher() )->publish( $post->ID );

		$row = LogRepository::latest_for_post( $post->ID );

		$this->assertNotNull( $row );
		$this->assertSame( 'failed', $row->status );
		$this->assertSame( 422, (int) $row->http_code );
		$this->assertStringContainsString( 'FIELD_LENGTH_TOO_LONG', $row->message );
	}

	/**
	 * Publishing twice is refused unless it is explicitly forced.
	 *
	 * @return void
	 */
	public function test_second_publish_is_skipped_without_force() {
		$this->connect();
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:1' ) );

		$post      = $this->make_post();
		$publisher = new Publisher();

		$this->assertTrue( $publisher->publish( $post->ID )->is_success() );

		$second = $publisher->publish( $post->ID );

		$this->assertFalse( $second->is_success() );
		$this->assertTrue( $second->is_skipped() );
	}

	/**
	 * Forcing a resend is allowed and overwrites the stored URN.
	 *
	 * @return void
	 */
	public function test_forced_publish_is_allowed() {
		$this->connect();

		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::URN, 'urn:li:share:old' );

		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:new' ) );

		$result = ( new Publisher() )->publish( $post->ID, true );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'urn:li:share:new', get_post_meta( $post->ID, PostMeta::URN, true ) );
	}

	/**
	 * A held lock stops a second worker from sending the same post.
	 *
	 * @return void
	 */
	public function test_a_held_lock_blocks_a_concurrent_attempt() {
		$this->connect();
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:1' ) );

		$post = $this->make_post();

		// Simulate a worker that is mid-flight.
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( 'wpls_publish_lock_' . $post->ID, time(), 'wpls', 120 );
		} else {
			set_transient( 'wpls_publish_lock_' . $post->ID, time(), 120 );
		}

		$result = ( new Publisher() )->publish( $post->ID );

		$this->assertTrue( $result->is_skipped() );
		$this->assertSame( '', (string) get_post_meta( $post->ID, PostMeta::URN, true ) );

		wp_cache_delete( 'wpls_publish_lock_' . $post->ID, 'wpls' );
		delete_transient( 'wpls_publish_lock_' . $post->ID );
	}

	/**
	 * The lock is released once the attempt finishes, including on failure.
	 *
	 * @return void
	 */
	public function test_lock_is_released_after_an_attempt() {
		$this->connect();
		$this->stub_http( 500, array( 'message' => 'boom' ) );

		$post = $this->make_post();

		( new Publisher() )->publish( $post->ID );

		$this->assertFalse( get_transient( 'wpls_publish_lock_' . $post->ID ) );
		$this->assertFalse( wp_cache_get( 'wpls_publish_lock_' . $post->ID, 'wpls' ) );

		// A later attempt must therefore be able to run.
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:2' ) );

		$this->assertTrue( ( new Publisher() )->publish( $post->ID )->is_success() );
	}

	/**
	 * Nothing is sent while the site is disconnected.
	 *
	 * @return void
	 */
	public function test_publish_fails_when_disconnected() {
		Options::set( 'wpls_author_urn', 'urn:li:organization:1' );
		( new TokenStore() )->clear();

		$post   = $this->make_post();
		$result = ( new Publisher() )->publish( $post->ID );

		$this->assertFalse( $result->is_success() );
		$this->assertStringContainsString( 'connection', strtolower( $result->message() ) );
	}

	/**
	 * Nothing is sent while no organization is configured.
	 *
	 * @return void
	 */
	public function test_publish_fails_without_an_organization_urn() {
		Options::set_secret( 'wpls_access_token', 'test-access-token' );
		Options::set( 'wpls_token_expires_at', time() + DAY_IN_SECONDS );
		Options::set( 'wpls_author_urn', '' );

		$post   = $this->make_post();
		$result = ( new Publisher() )->publish( $post->ID );

		$this->assertFalse( $result->is_success() );
		$this->assertStringContainsString( 'organization', strtolower( $result->message() ) );
	}

	/**
	 * Drafts and pending posts are never sent.
	 *
	 * @return void
	 */
	public function test_unpublished_posts_are_skipped() {
		$this->connect();

		$post   = $this->make_post( array( 'post_status' => 'draft' ) );
		$result = ( new Publisher() )->publish( $post->ID );

		$this->assertTrue( $result->is_skipped() );
	}

	/**
	 * A missing post is skipped rather than fatal.
	 *
	 * @return void
	 */
	public function test_missing_post_is_skipped() {
		$this->connect();

		$this->assertTrue( ( new Publisher() )->publish( 99999999 )->is_skipped() );
	}

	/**
	 * The result action fires for every attempt.
	 *
	 * @return void
	 */
	public function test_publish_result_action_fires() {
		$this->connect();
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:5' ) );

		$seen = array();

		$listener = static function ( $result, $post_id ) use ( &$seen ) {
			$seen[] = array( $result->status(), $post_id );
		};

		add_action( 'wpls_publish_result', $listener, 10, 2 );

		$post = $this->make_post();
		( new Publisher() )->publish( $post->ID );

		remove_action( 'wpls_publish_result', $listener, 10 );

		$this->assertCount( 1, $seen );
		$this->assertSame( 'success', $seen[0][0] );
		$this->assertSame( $post->ID, $seen[0][1] );
	}

	/**
	 * The manual publish action requires the publish capability.
	 *
	 * @return void
	 */
	public function test_manual_publish_requires_the_publish_capability() {
		$post = $this->make_post();

		$subscriber = self::factory_user( 'subscriber' );
		$editor     = self::factory_user( 'editor' );

		$original = get_current_user_id();

		wp_set_current_user( $subscriber );
		$this->assertFalse( current_user_can( 'publish_post', $post->ID ) );

		wp_set_current_user( $editor );
		$this->assertTrue( current_user_can( 'publish_post', $post->ID ) );

		// Settings and logs remain administrator-only.
		$this->assertFalse( current_user_can( 'manage_options' ) );

		wp_set_current_user( $original );

		wp_delete_user( $subscriber );
		wp_delete_user( $editor );
	}

	/**
	 * Creates a user with the given role.
	 *
	 * @param string $role Role name.
	 * @return int User id.
	 */
	private static function factory_user( $role ) {
		// wp_delete_user() lives in the admin includes, which CLI does not load.
		require_once ABSPATH . 'wp-admin/includes/user.php';

		return wp_insert_user(
			array(
				'user_login' => 'wpls_' . $role . '_' . wp_generate_password( 6, false, false ),
				'user_pass'  => wp_generate_password( 16, true, true ),
				'user_email' => $role . '_' . wp_generate_password( 6, false, false ) . '@example.test',
				'role'       => $role,
			)
		);
	}

	/**
	 * An OAuth callback with an unknown state value is rejected.
	 *
	 * @return void
	 */
	public function test_oauth_callback_rejects_an_unknown_state() {
		$request = new \WP_REST_Request( 'GET', '/wpls/v1/callback' );
		$request->set_param( 'code', 'some-code' );
		$request->set_param( 'state', 'never-issued' );

		$response = ( new OAuthController() )->handle_callback( $request );

		$this->assertSame( 302, $response->get_status() );
		$this->assertStringContainsString( 'invalid_state', (string) $response->get_headers()['Location'] );
		$this->assertFalse( ( new TokenStore() )->is_connected() );
	}

	/**
	 * A state value issued to another user is rejected.
	 *
	 * @return void
	 */
	public function test_oauth_callback_rejects_a_state_issued_to_another_user() {
		set_transient(
			'wpls_oauth_state_someone-elses',
			array(
				'user_id'    => get_current_user_id() + 4242,
				'created_at' => time(),
			),
			MINUTE_IN_SECONDS
		);

		$request = new \WP_REST_Request( 'GET', '/wpls/v1/callback' );
		$request->set_param( 'code', 'some-code' );
		$request->set_param( 'state', 'someone-elses' );

		$response = ( new OAuthController() )->handle_callback( $request );

		$this->assertStringContainsString( 'invalid_state', (string) $response->get_headers()['Location'] );
		$this->assertFalse( ( new TokenStore() )->is_connected() );
	}

	/**
	 * A state value is single use.
	 *
	 * @return void
	 */
	public function test_oauth_state_is_consumed_on_first_use() {
		set_transient(
			'wpls_oauth_state_single-use',
			array(
				'user_id'    => get_current_user_id(),
				'created_at' => time(),
			),
			MINUTE_IN_SECONDS
		);

		$this->stub_http( 400, array( 'error' => 'invalid_request' ) );

		$request = new \WP_REST_Request( 'GET', '/wpls/v1/callback' );
		$request->set_param( 'code', 'some-code' );
		$request->set_param( 'state', 'single-use' );

		( new OAuthController() )->handle_callback( $request );

		$this->assertFalse( get_transient( 'wpls_oauth_state_single-use' ) );
	}

	/**
	 * A declined authorisation is reported without storing anything.
	 *
	 * @return void
	 */
	public function test_oauth_callback_handles_a_declined_authorisation() {
		$request = new \WP_REST_Request( 'GET', '/wpls/v1/callback' );
		$request->set_param( 'error', 'user_cancelled_authorize' );
		$request->set_param( 'error_description', 'The user declined.' );

		$response = ( new OAuthController() )->handle_callback( $request );

		$this->assertStringContainsString( 'denied', (string) $response->get_headers()['Location'] );
		$this->assertFalse( ( new TokenStore() )->is_connected() );
	}

	/**
	 * The OAuth callback route is registered with a permission callback.
	 *
	 * @return void
	 */
	public function test_oauth_callback_route_is_registered_and_guarded() {
		do_action( 'rest_api_init' );

		$routes = rest_get_server()->get_routes();
		$route  = '/' . OAuthController::REST_NAMESPACE . OAuthController::REST_ROUTE;

		$this->assertArrayHasKey( $route, $routes );

		foreach ( $routes[ $route ] as $handler ) {
			$this->assertArrayHasKey( 'permission_callback', $handler );
			$this->assertIsCallable( $handler['permission_callback'] );
		}
	}

	/**
	 * A redirect URI carrying a query string is reported as unusable.
	 *
	 * LinkedIn discards the query string from registered redirect URLs, so this
	 * has to be detectable rather than silently failing at connect time.
	 *
	 * @return void
	 */
	public function test_query_string_redirect_uri_is_detected() {
		$plain = static function () {
			return 'https://example.test/index.php?rest_route=/wpls/v1/callback';
		};

		add_filter( 'wpls_redirect_uri', $plain );
		$unusable = OAuthController::redirect_uri_is_unregisterable();
		remove_filter( 'wpls_redirect_uri', $plain );

		$this->assertTrue( $unusable );

		$pretty = static function () {
			return 'https://example.test/wp-json/wpls/v1/callback';
		};

		add_filter( 'wpls_redirect_uri', $pretty );
		$usable = OAuthController::redirect_uri_is_unregisterable();
		remove_filter( 'wpls_redirect_uri', $pretty );

		$this->assertFalse( $usable );
	}

	/**
	 * The token store reads lifetimes from LinkedIn rather than assuming them.
	 *
	 * @return void
	 */
	public function test_token_store_persists_the_returned_lifetimes() {
		$store = new TokenStore();

		$this->assertTrue(
			$store->store(
				array(
					'access_token'             => 'abc',
					'expires_in'               => 5184000,
					'refresh_token'            => 'def',
					'refresh_token_expires_in' => 31536000,
					'scope'                    => 'w_organization_social',
				)
			)
		);

		$this->assertTrue( $store->is_connected() );
		$this->assertTrue( $store->can_refresh() );
		$this->assertSame( 'w_organization_social', $store->scope() );
		$this->assertGreaterThan( time() + ( 59 * DAY_IN_SECONDS ), $store->expires_at() );
	}

	/**
	 * A response without a refresh token does not clear an existing one.
	 *
	 * @return void
	 */
	public function test_missing_refresh_token_does_not_wipe_the_stored_one() {
		$store = new TokenStore();

		$store->store(
			array(
				'access_token'  => 'abc',
				'expires_in'    => 100,
				'refresh_token' => 'keep-me',
			)
		);

		$store->store(
			array(
				'access_token' => 'xyz',
				'expires_in'   => 100,
			)
		);

		$this->assertSame( 'keep-me', $store->refresh_token() );
	}

	/**
	 * Tokens are never stored as plaintext.
	 *
	 * @return void
	 */
	public function test_tokens_are_encrypted_in_the_options_table() {
		if ( ! Crypto::is_available() ) {
			$this->markTestSkipped( 'OpenSSL AES-256-GCM is not available on this host.' );
		}

		( new TokenStore() )->store(
			array(
				'access_token' => 'plaintext-token-value',
				'expires_in'   => 3600,
			)
		);

		$raw = (string) get_option( 'wpls_access_token' );

		$this->assertNotSame( 'plaintext-token-value', $raw );
		$this->assertTrue( Crypto::is_encrypted( $raw ) );
		$this->assertSame( 'plaintext-token-value', Options::get_secret( 'wpls_access_token' ) );
	}

	/**
	 * Tampered ciphertext fails authentication instead of returning garbage.
	 *
	 * @return void
	 */
	public function test_tampered_ciphertext_is_rejected() {
		if ( ! Crypto::is_available() ) {
			$this->markTestSkipped( 'OpenSSL AES-256-GCM is not available on this host.' );
		}

		$cipher  = Crypto::encrypt( 'a-real-secret' );
		$tampered = substr( $cipher, 0, -4 ) . 'AAAA';

		$this->assertSame( '', Crypto::decrypt( $tampered ) );
	}

	/**
	 * Secret options are never autoloaded.
	 *
	 * @return void
	 */
	public function test_secret_options_are_not_autoloaded() {
		global $wpdb;

		Options::set_secret( 'wpls_access_token', 'a-token' );

		$autoload = $wpdb->get_var(
			$wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'wpls_access_token' )
		);

		$this->assertNotSame( 'yes', $autoload, 'Secrets must not be autoloaded.' );
	}

	/**
	 * Disconnecting removes every credential.
	 *
	 * @return void
	 */
	public function test_disconnect_clears_all_credentials() {
		$store = new TokenStore();

		$store->store(
			array(
				'access_token'  => 'abc',
				'expires_in'    => 3600,
				'refresh_token' => 'def',
			)
		);

		$store->clear();

		$this->assertFalse( $store->is_connected() );
		$this->assertSame( '', $store->access_token() );
		$this->assertSame( '', $store->refresh_token() );
		$this->assertSame( 0, $store->expires_at() );
	}
}

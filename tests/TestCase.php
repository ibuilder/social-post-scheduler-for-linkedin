<?php
/**
 * Shared test scaffolding.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;

/**
 * Base class providing HTTP stubbing and per-test cleanup.
 */
abstract class TestCase extends PHPUnitTestCase {

	/**
	 * Post ids created during a test, removed on teardown.
	 *
	 * @var int[]
	 */
	private $created_posts = array();

	/**
	 * Whether an HTTP stub is currently installed.
	 *
	 * @var bool
	 */
	private $http_stubbed = false;

	/**
	 * Resets plugin state before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		foreach ( Options::defaults() as $name => $value ) {
			// The schema version tracks the installed table, not test state.
			if ( 'wpls_db_version' === $name ) {
				continue;
			}

			update_option( $name, $value );
		}

		LogRepository::truncate();
	}

	/**
	 * Cleans up posts, cron events and stubs after each test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( $this->http_stubbed ) {
			remove_all_filters( 'pre_http_request' );
			$this->http_stubbed = false;
		}

		foreach ( $this->created_posts as $post_id ) {
			( new RetryQueue() )->cancel( $post_id );
			wp_delete_post( $post_id, true );
		}

		$this->created_posts = array();

		LogRepository::truncate();

		parent::tearDown();
	}

	/**
	 * Creates a post that is removed automatically when the test finishes.
	 *
	 * @param array<string, mixed> $args Post arguments.
	 * @return \WP_Post Created post.
	 */
	protected function make_post( array $args = array() ) {
		$post_id = wp_insert_post(
			array_merge(
				array(
					'post_title'   => 'A worked example of background publishing',
					'post_content' => '<!-- wp:paragraph --><p>Queues decouple the editor from the network.</p><!-- /wp:paragraph -->',
					'post_status'  => 'publish',
					'post_type'    => 'post',
				),
				$args
			),
			true
		);

		$this->assertNotWPError( $post_id );

		$this->created_posts[] = (int) $post_id;

		return get_post( (int) $post_id );
	}

	/**
	 * Installs a canned HTTP response for every outgoing request.
	 *
	 * @param int                  $status  HTTP status code to return.
	 * @param array<string, mixed> $body    Response body, encoded as JSON.
	 * @param array<string, string> $headers Response headers.
	 * @return void
	 */
	protected function stub_http( $status, array $body = array(), array $headers = array() ) {
		$this->http_stubbed = true;

		add_filter(
			'pre_http_request',
			static function () use ( $status, $body, $headers ) {
				return array(
					'headers'  => $headers,
					'body'     => wp_json_encode( $body ),
					'response' => array(
						'code'    => $status,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/**
	 * Installs a transport-level failure for every outgoing request.
	 *
	 * @return void
	 */
	protected function stub_http_error() {
		$this->http_stubbed = true;

		add_filter(
			'pre_http_request',
			static function () {
				return new \WP_Error( 'http_request_failed', 'Connection timed out' );
			},
			10,
			3
		);
	}

	/**
	 * Fails the test when the value is a WP_Error.
	 *
	 * @param mixed $value Value to check.
	 * @return void
	 */
	protected function assertNotWPError( $value ) {
		$this->assertFalse(
			is_wp_error( $value ),
			is_wp_error( $value ) ? $value->get_error_message() : ''
		);
	}
}

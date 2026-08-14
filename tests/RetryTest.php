<?php
/**
 * Error classification and retry policy.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\LinkedIn\ApiResponse;
use WPLS\LinkedIn\Client;
use WPLS\LinkedIn\PublishResult;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\PostMeta;

/**
 * Covers which failures are retried, when, and which are not.
 */
class RetryTest extends TestCase {

	/**
	 * Builds a failure result with a given status and error kind.
	 *
	 * @param int                   $status     HTTP status code.
	 * @param string                $error_type Error kind.
	 * @param array<string, string> $headers    Response headers.
	 * @return PublishResult Failure result.
	 */
	private function failure( $status, $error_type, array $headers = array() ) {
		return PublishResult::failure(
			'failed',
			new ApiResponse( false, $status, array(), $headers, $error_type, 'failed' )
		);
	}

	/**
	 * Returns the timestamp of a scheduled attempt, or false.
	 *
	 * @param int $post_id Post id.
	 * @param int $attempt Attempt number.
	 * @return int|false Timestamp or false.
	 */
	private function scheduled( $post_id, $attempt ) {
		return wp_next_scheduled( RetryQueue::HOOK, array( (int) $post_id, (int) $attempt ) );
	}

	/**
	 * The client maps LinkedIn status codes onto the right error kinds.
	 *
	 * @return void
	 */
	public function test_status_codes_map_to_error_kinds() {
		$cases = array(
			401 => ApiResponse::ERROR_AUTH,
			403 => ApiResponse::ERROR_AUTH,
			404 => ApiResponse::ERROR_NOT_FOUND,
			400 => ApiResponse::ERROR_VALIDATION,
			422 => ApiResponse::ERROR_VALIDATION,
			429 => ApiResponse::ERROR_RATE_LIMIT,
			409 => ApiResponse::ERROR_SERVER,
			500 => ApiResponse::ERROR_SERVER,
			503 => ApiResponse::ERROR_SERVER,
		);

		foreach ( $cases as $status => $expected ) {
			$this->stub_http( $status, array( 'message' => 'nope' ) );

			$response = ( new Client( 'test-token', '202607' ) )->create_post( array( 'author' => 'urn:li:organization:1' ) );

			$this->assertSame( $expected, $response->error_type(), "HTTP {$status} was misclassified" );

			remove_all_filters( 'pre_http_request' );
		}
	}

	/**
	 * A transport failure is reported as a network error and is retryable.
	 *
	 * @return void
	 */
	public function test_transport_failure_is_a_retryable_network_error() {
		$this->stub_http_error();

		$response = ( new Client( 'test-token', '202607' ) )->create_post( array() );

		$this->assertSame( ApiResponse::ERROR_NETWORK, $response->error_type() );
		$this->assertSame( 0, $response->status() );
		$this->assertTrue( $response->is_retryable() );
	}

	/**
	 * The created post URN is read from the x-restli-id response header.
	 *
	 * @return void
	 */
	public function test_created_urn_is_read_from_the_restli_header() {
		$this->stub_http( 201, array(), array( 'x-restli-id' => 'urn:li:share:123' ) );

		$response = ( new Client( 'test-token', '202607' ) )->create_post( array() );

		$this->assertTrue( $response->is_success() );
		$this->assertSame( 'urn:li:share:123', $response->created_urn() );
	}

	/**
	 * Rate limiting schedules another attempt.
	 *
	 * @return void
	 */
	public function test_rate_limit_schedules_a_retry() {
		$post = $this->make_post();

		$this->assertTrue(
			( new RetryQueue() )->maybe_retry( $post->ID, 0, $this->failure( 429, ApiResponse::ERROR_RATE_LIMIT ) )
		);

		$this->assertNotFalse( $this->scheduled( $post->ID, 1 ) );
		$this->assertSame( 'retrying', get_post_meta( $post->ID, PostMeta::LAST_STATUS, true ) );
	}

	/**
	 * Server errors schedule another attempt.
	 *
	 * @return void
	 */
	public function test_server_error_schedules_a_retry() {
		$post = $this->make_post();

		$this->assertTrue(
			( new RetryQueue() )->maybe_retry( $post->ID, 0, $this->failure( 503, ApiResponse::ERROR_SERVER ) )
		);

		$this->assertNotFalse( $this->scheduled( $post->ID, 1 ) );
	}

	/**
	 * A rejected payload is never retried on a timer.
	 *
	 * @return void
	 */
	public function test_validation_error_is_not_retried() {
		$post = $this->make_post();

		$this->assertFalse(
			( new RetryQueue() )->maybe_retry( $post->ID, 0, $this->failure( 400, ApiResponse::ERROR_VALIDATION ) )
		);

		$this->assertFalse( $this->scheduled( $post->ID, 1 ) );
		$this->assertSame( 'failed', get_post_meta( $post->ID, PostMeta::LAST_STATUS, true ) );
	}

	/**
	 * An auth failure needs an administrator, so it is not retried either.
	 *
	 * @return void
	 */
	public function test_auth_error_is_not_retried() {
		$post = $this->make_post();

		$this->assertFalse(
			( new RetryQueue() )->maybe_retry( $post->ID, 0, $this->failure( 401, ApiResponse::ERROR_AUTH ) )
		);

		$this->assertFalse( $this->scheduled( $post->ID, 1 ) );
	}

	/**
	 * Backoff grows between attempts.
	 *
	 * @return void
	 */
	public function test_backoff_increases_with_each_attempt() {
		$first  = $this->make_post();
		$second = $this->make_post();
		$queue  = new RetryQueue();

		$queue->maybe_retry( $first->ID, 0, $this->failure( 500, ApiResponse::ERROR_SERVER ) );
		$queue->maybe_retry( $second->ID, 1, $this->failure( 500, ApiResponse::ERROR_SERVER ) );

		$this->assertLessThan(
			$this->scheduled( $second->ID, 2 ),
			$this->scheduled( $first->ID, 1 ),
			'The second attempt should wait longer than the first.'
		);
	}

	/**
	 * A Retry-After header longer than the default backoff wins.
	 *
	 * @return void
	 */
	public function test_retry_after_header_extends_the_delay() {
		$post  = $this->make_post();
		$delay = 3 * HOUR_IN_SECONDS;

		( new RetryQueue() )->maybe_retry(
			$post->ID,
			0,
			$this->failure( 429, ApiResponse::ERROR_RATE_LIMIT, array( 'retry-after' => (string) $delay ) )
		);

		$scheduled = $this->scheduled( $post->ID, 1 );

		$this->assertNotFalse( $scheduled );
		$this->assertGreaterThan( time() + ( 2 * HOUR_IN_SECONDS ), $scheduled );
	}

	/**
	 * Retrying stops once the attempt ceiling is reached.
	 *
	 * @return void
	 */
	public function test_retries_stop_at_the_attempt_ceiling() {
		$post = $this->make_post();
		$last = RetryQueue::max_attempts() - 1;

		$this->assertFalse(
			( new RetryQueue() )->maybe_retry( $post->ID, $last, $this->failure( 500, ApiResponse::ERROR_SERVER ) )
		);

		$this->assertFalse( $this->scheduled( $post->ID, $last + 1 ) );
		$this->assertSame( 'failed', get_post_meta( $post->ID, PostMeta::LAST_STATUS, true ) );
	}

	/**
	 * The delay filter can override the backoff schedule.
	 *
	 * @return void
	 */
	public function test_retry_delay_filter_is_applied() {
		$post = $this->make_post();

		$fixed = static function () {
			return 60;
		};

		add_filter( 'wpls_retry_delay', $fixed );
		( new RetryQueue() )->maybe_retry( $post->ID, 0, $this->failure( 500, ApiResponse::ERROR_SERVER ) );
		remove_filter( 'wpls_retry_delay', $fixed );

		$this->assertLessThanOrEqual( time() + 90, $this->scheduled( $post->ID, 1 ) );
	}

	/**
	 * Re-queuing clears prior failure state and starts from attempt zero.
	 *
	 * @return void
	 */
	public function test_requeue_resets_attempt_state() {
		$post = $this->make_post();

		update_post_meta( $post->ID, PostMeta::RETRY_COUNT, 3 );
		update_post_meta( $post->ID, PostMeta::LAST_ERROR, 'previous failure' );

		( new RetryQueue() )->requeue( $post->ID );

		$this->assertNotFalse( $this->scheduled( $post->ID, 0 ) );
		$this->assertSame( '0', (string) get_post_meta( $post->ID, PostMeta::RETRY_COUNT, true ) );
		$this->assertSame( '', (string) get_post_meta( $post->ID, PostMeta::LAST_ERROR, true ) );
	}
}

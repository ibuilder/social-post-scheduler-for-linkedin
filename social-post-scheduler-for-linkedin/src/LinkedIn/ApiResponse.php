<?php
/**
 * Value object describing the outcome of a LinkedIn API call.
 *
 * @package WPLS
 */

namespace WPLS\LinkedIn;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable result of a single HTTP exchange with LinkedIn.
 *
 * Errors are classified into a small set of kinds so calling code can decide
 * whether to retry without needing to know LinkedIn's status code table.
 *
 * @since 1.0.0
 */
final class ApiResponse {

	/**
	 * Credentials are missing, expired or revoked. Needs admin intervention.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_AUTH = 'auth';

	/**
	 * The request was well formed but rejected. Retrying will not help.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_VALIDATION = 'validation';

	/**
	 * Rate limit exceeded. Safe to retry after a delay.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_RATE_LIMIT = 'rate_limit';

	/**
	 * LinkedIn side failure. Safe to retry.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_SERVER = 'server';

	/**
	 * The request never reached LinkedIn. Safe to retry.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_NETWORK = 'network';

	/**
	 * The referenced resource does not exist.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ERROR_NOT_FOUND = 'not_found';

	/**
	 * Whether the call succeeded.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private $success;

	/**
	 * HTTP status code, or 0 when the request never completed.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private $status;

	/**
	 * Decoded response body.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>
	 */
	private $body;

	/**
	 * Response headers, lowercased.
	 *
	 * @since 1.0.0
	 * @var array<string, string>
	 */
	private $headers;

	/**
	 * Error kind, or an empty string on success.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $error_type;

	/**
	 * Human readable error summary.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $error_message;

	/**
	 * Request duration in milliseconds.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private $duration_ms;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param bool                  $success       Whether the call succeeded.
	 * @param int                   $status        HTTP status code.
	 * @param array<string, mixed>  $body          Decoded body.
	 * @param array<string, string> $headers       Response headers.
	 * @param string                $error_type    Error kind.
	 * @param string                $error_message Error summary.
	 * @param int                   $duration_ms   Duration in milliseconds.
	 */
	public function __construct( $success, $status, array $body = array(), array $headers = array(), $error_type = '', $error_message = '', $duration_ms = 0 ) {
		$this->success       = (bool) $success;
		$this->status        = (int) $status;
		$this->body          = $body;
		$this->headers       = $headers;
		$this->error_type    = (string) $error_type;
		$this->error_message = (string) $error_message;
		$this->duration_ms   = (int) $duration_ms;
	}

	/**
	 * Whether the call succeeded.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True on success.
	 */
	public function is_success() {
		return $this->success;
	}

	/**
	 * Returns the HTTP status code.
	 *
	 * @since 1.0.0
	 *
	 * @return int Status code, or 0 when the request never completed.
	 */
	public function status() {
		return $this->status;
	}

	/**
	 * Returns the decoded response body.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Body data.
	 */
	public function body() {
		return $this->body;
	}

	/**
	 * Returns a single response header.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Header name, case insensitive.
	 * @return string Header value, or an empty string when absent.
	 */
	public function header( $name ) {
		return (string) ( $this->headers[ strtolower( (string) $name ) ] ?? '' );
	}

	/**
	 * Returns the error kind.
	 *
	 * @since 1.0.0
	 *
	 * @return string One of the ERROR_* constants, or an empty string on success.
	 */
	public function error_type() {
		return $this->error_type;
	}

	/**
	 * Returns the human readable error summary.
	 *
	 * @since 1.0.0
	 *
	 * @return string Error message.
	 */
	public function error_message() {
		return $this->error_message;
	}

	/**
	 * Returns the request duration.
	 *
	 * @since 1.0.0
	 *
	 * @return int Milliseconds.
	 */
	public function duration_ms() {
		return $this->duration_ms;
	}

	/**
	 * Returns the URN of a newly created post.
	 *
	 * LinkedIn returns it in the `x-restli-id` response header rather than the
	 * body, falling back to the body's `id` field on some endpoints.
	 *
	 * @since 1.0.0
	 *
	 * @return string Post URN, or an empty string when absent.
	 */
	public function created_urn() {
		$urn = $this->header( 'x-restli-id' );

		if ( '' === $urn && isset( $this->body['id'] ) && is_string( $this->body['id'] ) ) {
			$urn = $this->body['id'];
		}

		return $urn;
	}

	/**
	 * Whether the failure is worth retrying automatically.
	 *
	 * Authentication and validation failures need a human to change something,
	 * so they are never retried on a timer.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when a later attempt could succeed unchanged.
	 */
	public function is_retryable() {
		if ( $this->success ) {
			return false;
		}

		return in_array(
			$this->error_type,
			array( self::ERROR_RATE_LIMIT, self::ERROR_SERVER, self::ERROR_NETWORK ),
			true
		);
	}

	/**
	 * Returns the server-requested retry delay, when one was supplied.
	 *
	 * @since 1.0.0
	 *
	 * @return int Delay in seconds, or 0 when the response did not specify one.
	 */
	public function retry_after() {
		$value = $this->header( 'retry-after' );

		if ( '' === $value ) {
			return 0;
		}

		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}

		$timestamp = strtotime( $value );

		if ( false === $timestamp ) {
			return 0;
		}

		return max( 0, $timestamp - time() );
	}
}

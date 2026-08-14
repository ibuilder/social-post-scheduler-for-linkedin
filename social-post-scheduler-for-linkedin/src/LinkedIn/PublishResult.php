<?php
/**
 * Value object describing the outcome of a publish attempt.
 *
 * @package WPLS
 */

namespace WPLS\LinkedIn;

defined( 'ABSPATH' ) || exit;

/**
 * Result of attempting to publish one WordPress post to LinkedIn.
 *
 * @since 1.0.0
 */
final class PublishResult {

	/**
	 * Whether the post reached LinkedIn.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private $success;

	/**
	 * Machine readable outcome: `success`, `failed` or `skipped`.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $status;

	/**
	 * Human readable summary.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $message;

	/**
	 * Created post URN, when successful.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $urn;

	/**
	 * Underlying API response, when a request was made.
	 *
	 * @since 1.0.0
	 * @var ApiResponse|null
	 */
	private $response;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param bool             $success  Whether the post reached LinkedIn.
	 * @param string           $status   Outcome name.
	 * @param string           $message  Human readable summary.
	 * @param string           $urn      Created post URN.
	 * @param ApiResponse|null $response Underlying API response.
	 */
	public function __construct( $success, $status, $message = '', $urn = '', ApiResponse $response = null ) {
		$this->success  = (bool) $success;
		$this->status   = (string) $status;
		$this->message  = (string) $message;
		$this->urn      = (string) $urn;
		$this->response = $response;
	}

	/**
	 * Builds a successful result.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $urn      Created post URN.
	 * @param ApiResponse $response Underlying API response.
	 * @return self Success result.
	 */
	public static function success( $urn, ApiResponse $response ) {
		return new self( true, 'success', __( 'Published to LinkedIn.', 'social-post-scheduler-for-linkedin' ), $urn, $response );
	}

	/**
	 * Builds a failure result.
	 *
	 * @since 1.0.0
	 *
	 * @param string           $message  Human readable summary.
	 * @param ApiResponse|null $response Underlying API response, when one exists.
	 * @return self Failure result.
	 */
	public static function failure( $message, ApiResponse $response = null ) {
		return new self( false, 'failed', $message, '', $response );
	}

	/**
	 * Builds a skipped result.
	 *
	 * Used when the attempt was deliberately not made, for example because the
	 * post was already published to LinkedIn.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Reason the attempt was skipped.
	 * @return self Skipped result.
	 */
	public static function skipped( $message ) {
		return new self( false, 'skipped', $message );
	}

	/**
	 * Whether the post reached LinkedIn.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True on success.
	 */
	public function is_success() {
		return $this->success;
	}

	/**
	 * Whether the attempt was deliberately not made.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when skipped.
	 */
	public function is_skipped() {
		return 'skipped' === $this->status;
	}

	/**
	 * Whether another attempt could succeed without admin intervention.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when a retry is worthwhile.
	 */
	public function is_retryable() {
		return null !== $this->response && $this->response->is_retryable();
	}

	/**
	 * Returns the outcome name.
	 *
	 * @since 1.0.0
	 *
	 * @return string `success`, `failed` or `skipped`.
	 */
	public function status() {
		return $this->status;
	}

	/**
	 * Returns the human readable summary.
	 *
	 * @since 1.0.0
	 *
	 * @return string Summary text.
	 */
	public function message() {
		return $this->message;
	}

	/**
	 * Returns the created post URN.
	 *
	 * @since 1.0.0
	 *
	 * @return string URN, or an empty string.
	 */
	public function urn() {
		return $this->urn;
	}

	/**
	 * Returns the underlying API response.
	 *
	 * @since 1.0.0
	 *
	 * @return ApiResponse|null Response, or null when no request was made.
	 */
	public function response() {
		return $this->response;
	}

	/**
	 * Returns the HTTP status code of the underlying request.
	 *
	 * @since 1.0.0
	 *
	 * @return int Status code, or 0 when no request was made.
	 */
	public function http_code() {
		return null === $this->response ? 0 : $this->response->status();
	}
}

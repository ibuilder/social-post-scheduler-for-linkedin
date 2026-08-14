<?php
/**
 * Per-post state and its registration.
 *
 * @package WPLS
 */

namespace WPLS\Storage;

use WPLS\Support\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin's post meta keys.
 *
 * Every key is registered with an explicit sanitisation and authorisation
 * callback so the values are validated no matter which code path writes them,
 * including the REST API and third-party importers.
 *
 * @since 1.0.0
 */
final class PostMeta {

	/**
	 * Whether the post should be sent to LinkedIn.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const ENABLED = '_wpls_enabled';

	/**
	 * Editor supplied commentary override.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const CAPTION = '_wpls_custom_caption';

	/**
	 * Whether to prefer the post excerpt over a generated summary.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const USE_EXCERPT = '_wpls_use_excerpt';

	/**
	 * Hashtags to append to the commentary.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const HASHTAGS = '_wpls_hashtags';

	/**
	 * Outcome of the most recent attempt.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const LAST_STATUS = '_wpls_last_status';

	/**
	 * Summary of the most recent failure.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const LAST_ERROR = '_wpls_last_error';

	/**
	 * URN of the created LinkedIn post.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const URN = '_wpls_linkedin_urn';

	/**
	 * Number of attempts made so far.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const RETRY_COUNT = '_wpls_retry_count';

	/**
	 * Hash identifying the queued revision, used to suppress duplicates.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const DEDUPE = '_wpls_dedupe';

	/**
	 * Timestamp of the most recent attempt.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const LAST_ATTEMPT_AT = '_wpls_last_attempt_at';

	/**
	 * Timestamp of the next scheduled retry.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const NEXT_RETRY_AT = '_wpls_next_retry_at';

	/**
	 * Timestamp the job entered the queue.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const QUEUED_AT = '_wpls_queued_at';

	/**
	 * Returns every meta key the plugin owns.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Meta keys.
	 */
	public static function all_keys() {
		return array(
			self::ENABLED,
			self::CAPTION,
			self::USE_EXCERPT,
			self::HASHTAGS,
			self::LAST_STATUS,
			self::LAST_ERROR,
			self::URN,
			self::RETRY_COUNT,
			self::DEDUPE,
			self::LAST_ATTEMPT_AT,
			self::NEXT_RETRY_AT,
			self::QUEUED_AT,
		);
	}

	/**
	 * Registers meta for every supported post type.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		$definitions = array(
			self::ENABLED         => array( 'boolean', array( __CLASS__, 'sanitize_bool' ) ),
			self::USE_EXCERPT     => array( 'boolean', array( __CLASS__, 'sanitize_bool' ) ),
			self::CAPTION         => array( 'string', array( Sanitizer::class, 'multiline_text' ) ),
			self::HASHTAGS        => array( 'string', 'sanitize_text_field' ),
			self::LAST_STATUS     => array( 'string', 'sanitize_key' ),
			self::LAST_ERROR      => array( 'string', 'sanitize_text_field' ),
			self::URN             => array( 'string', 'sanitize_text_field' ),
			self::RETRY_COUNT     => array( 'integer', 'absint' ),
			self::DEDUPE          => array( 'string', 'sanitize_text_field' ),
			self::LAST_ATTEMPT_AT => array( 'integer', 'absint' ),
			self::NEXT_RETRY_AT   => array( 'integer', 'absint' ),
			self::QUEUED_AT       => array( 'integer', 'absint' ),
		);

		foreach ( Options::post_types() as $post_type ) {
			foreach ( $definitions as $key => $definition ) {
				register_post_meta(
					$post_type,
					$key,
					array(
						'type'              => $definition[0],
						'single'            => true,
						'show_in_rest'      => false,
						'sanitize_callback' => $definition[1],
						'auth_callback'     => static function ( $allowed, $meta_key, $object_id ) {
							return current_user_can( 'edit_post', (int) $object_id );
						},
					)
				);
			}
		}
	}

	/**
	 * Sanitises a boolean meta value into `1` or an empty string.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw value.
	 * @return string `1` when truthy, otherwise an empty string.
	 */
	public static function sanitize_bool( $value ) {
		return Sanitizer::boolean( $value ) ? '1' : '';
	}

	/**
	 * Deletes every plugin meta key from a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function delete_for_post( $post_id ) {
		foreach ( self::all_keys() as $key ) {
			delete_post_meta( (int) $post_id, $key );
		}
	}
}

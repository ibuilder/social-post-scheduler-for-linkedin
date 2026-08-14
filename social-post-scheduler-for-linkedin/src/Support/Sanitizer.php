<?php
/**
 * Shared sanitisation and validation helpers.
 *
 * @package WPLS
 */

namespace WPLS\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless sanitisation helpers used by settings, meta and REST-ish input.
 *
 * @since 1.0.0
 */
final class Sanitizer {

	/**
	 * Maximum number of characters LinkedIn accepts in a post commentary.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const MAX_COMMENTARY_LENGTH = 3000;

	/**
	 * Sanitises a LinkedIn organization or person URN.
	 *
	 * Accepts the canonical `urn:li:organization:123` form and also tolerates a
	 * bare numeric id, which is what admins most often paste out of the
	 * LinkedIn page URL.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Normalised URN, or an empty string when invalid.
	 */
	public static function urn( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		if ( preg_match( '/^[0-9]+$/', $value ) ) {
			return 'urn:li:organization:' . $value;
		}

		if ( preg_match( '/^urn:li:(organization|organizationBrand|person):[A-Za-z0-9_\-]+$/', $value ) ) {
			return $value;
		}

		return '';
	}

	/**
	 * Sanitises a LinkedIn API version string in YYYYMM form.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $value    Raw input.
	 * @param string $fallback Value returned when input is not a valid version.
	 * @return string Six digit version string.
	 */
	public static function api_version( $value, $fallback ) {
		$value = trim( (string) $value );

		if ( ! preg_match( '/^(20[2-9][0-9])(0[1-9]|1[0-2])$/', $value ) ) {
			return $fallback;
		}

		return $value;
	}

	/**
	 * Sanitises a free-text template, preserving newlines.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitised multi-line text.
	 */
	public static function multiline_text( $value ) {
		$value = (string) $value;

		// Normalise line endings before sanitising so \r\n survives as \n.
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );

		return sanitize_textarea_field( $value );
	}

	/**
	 * Normalises a user supplied hashtag list into a clean array.
	 *
	 * Accepts comma, whitespace or hash separated input and returns unique
	 * lowercase-preserving tags without the leading hash.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @param int   $limit Maximum number of hashtags to keep.
	 * @return string[] List of bare hashtag words.
	 */
	public static function hashtags( $value, $limit = 5 ) {
		$value = (string) $value;
		$limit = max( 0, (int) $limit );

		if ( 0 === $limit || '' === trim( $value ) ) {
			return array();
		}

		$parts  = preg_split( '/[\s,#]+/u', $value, -1, PREG_SPLIT_NO_EMPTY );
		$parts  = is_array( $parts ) ? $parts : array();
		$result = array();

		foreach ( $parts as $part ) {
			// LinkedIn hashtags are alphanumeric only; strip everything else.
			$tag = preg_replace( '/[^\p{L}\p{N}_]/u', '', $part );

			if ( null === $tag || '' === $tag ) {
				continue;
			}

			$key = strtolower( $tag );

			/*
			 * Keep the casing the author typed first, so an intentional
			 * CamelCase tag is not overwritten by a later all-lowercase
			 * repetition of the same word.
			 */
			if ( ! isset( $result[ $key ] ) ) {
				$result[ $key ] = $tag;
			}

			if ( count( $result ) >= $limit ) {
				break;
			}
		}

		return array_values( $result );
	}

	/**
	 * Sanitises a value that must be one of a fixed set of choices.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed    $value    Raw input.
	 * @param string[] $allowed  Permitted values.
	 * @param string   $fallback Value returned when input is not permitted.
	 * @return string One of the allowed values.
	 */
	public static function enum( $value, array $allowed, $fallback ) {
		$value = sanitize_key( (string) $value );

		return in_array( $value, $allowed, true ) ? $value : (string) $fallback;
	}

	/**
	 * Casts a checkbox-style value to a strict boolean.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return bool Whether the flag is enabled.
	 */
	public static function boolean( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		return in_array( strtolower( (string) $value ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Sanitises a list of post type slugs down to registered, public types.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input, expected to be an array of slugs.
	 * @return string[] Valid post type slugs.
	 */
	public static function post_types( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$valid = array();

		foreach ( $value as $slug ) {
			$slug = sanitize_key( (string) $slug );

			if ( '' !== $slug && post_type_exists( $slug ) ) {
				$valid[ $slug ] = $slug;
			}
		}

		return array_values( $valid );
	}

	/**
	 * Truncates text to a maximum length on a word boundary where possible.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text   Input text.
	 * @param int    $length Maximum length in characters.
	 * @return string Truncated text.
	 */
	public static function truncate( $text, $length ) {
		$text   = (string) $text;
		$length = (int) $length;

		if ( $length <= 0 || mb_strlen( $text ) <= $length ) {
			return $text;
		}

		$slice = mb_substr( $text, 0, $length );
		$space = mb_strrpos( $slice, ' ' );

		// Only break on a word boundary if it does not lose too much text.
		if ( false !== $space && $space > (int) ( $length * 0.6 ) ) {
			$slice = mb_substr( $slice, 0, $space );
		}

		return rtrim( $slice );
	}
}

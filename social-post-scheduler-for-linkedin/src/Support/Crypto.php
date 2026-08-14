<?php
/**
 * Authenticated encryption for secrets held at rest.
 *
 * @package WPLS
 */

namespace WPLS\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts and decrypts OAuth secrets using AES-256-GCM.
 *
 * The key is derived with HKDF from a site-stable secret: the
 * WPLS_ENCRYPTION_KEY constant when defined, otherwise WordPress's own auth
 * salts. Ciphertext is self-describing and versioned so the payload format can
 * change without breaking existing installs.
 *
 * When the platform cannot provide authenticated encryption the class degrades
 * to storing values verbatim and reports that fact, so the admin UI can warn
 * rather than silently pretending secrets are protected.
 *
 * @since 1.0.0
 */
final class Crypto {

	/**
	 * Prefix identifying version 1 ciphertext.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX_V1 = 'wpls1:';

	/**
	 * OpenSSL cipher used for authenticated encryption.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const CIPHER = 'aes-256-gcm';

	/**
	 * Length in bytes of the GCM authentication tag.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const TAG_LENGTH = 16;

	/**
	 * Determines whether authenticated encryption is available on this host.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when secrets can be encrypted at rest.
	 */
	public static function is_available() {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'hash_hkdf' ) ) {
			return false;
		}

		$methods = openssl_get_cipher_methods();

		return is_array( $methods ) && in_array( self::CIPHER, $methods, true );
	}

	/**
	 * Encrypts a plaintext secret.
	 *
	 * @since 1.0.0
	 *
	 * @param string $plaintext Value to protect.
	 * @return string Ciphertext envelope, or the original value when encryption is unavailable.
	 */
	public static function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;

		if ( '' === $plaintext || ! self::is_available() ) {
			return $plaintext;
		}

		$key = self::derive_key();

		if ( '' === $key ) {
			return $plaintext;
		}

		$iv_length = openssl_cipher_iv_length( self::CIPHER );

		if ( ! is_int( $iv_length ) || $iv_length <= 0 ) {
			return $plaintext;
		}

		try {
			$iv = random_bytes( $iv_length );
		} catch ( \Exception $e ) {
			// Without a CSPRNG we must not pretend the value is encrypted.
			return $plaintext;
		}

		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );

		if ( false === $ciphertext ) {
			return $plaintext;
		}

		/*
		 * The IV, tag and ciphertext are raw binary and have to survive a
		 * round trip through a text option column, so they are base64 encoded
		 * for transport. This is not obfuscation: the plaintext is already
		 * protected by AES-256-GCM above.
		 */
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe transport encoding for ciphertext, not obfuscation.
		return self::PREFIX_V1 . base64_encode( $iv . $tag . $ciphertext );
	}

	/**
	 * Decrypts a value produced by {@see Crypto::encrypt()}.
	 *
	 * Values that are not recognised as ciphertext are returned unchanged, which
	 * keeps upgrades from a plaintext install working.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Stored value.
	 * @return string Plaintext, or an empty string when the value cannot be authenticated.
	 */
	public static function decrypt( $value ) {
		$value = (string) $value;

		if ( '' === $value || 0 !== strpos( $value, self::PREFIX_V1 ) ) {
			return $value;
		}

		if ( ! self::is_available() ) {
			return '';
		}

		$key = self::derive_key();

		if ( '' === $key ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reverses the transport encoding applied in encrypt(); strict mode rejects malformed input.
		$raw = base64_decode( substr( $value, strlen( self::PREFIX_V1 ) ), true );

		if ( false === $raw ) {
			return '';
		}

		$iv_length = openssl_cipher_iv_length( self::CIPHER );

		if ( ! is_int( $iv_length ) || strlen( $raw ) <= $iv_length + self::TAG_LENGTH ) {
			return '';
		}

		$iv         = substr( $raw, 0, $iv_length );
		$tag        = substr( $raw, $iv_length, self::TAG_LENGTH );
		$ciphertext = substr( $raw, $iv_length + self::TAG_LENGTH );

		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );

		// A false return means the tag did not verify: treat as no value at all.
		return false === $plaintext ? '' : $plaintext;
	}

	/**
	 * Reports whether a stored value is in encrypted form.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Stored value.
	 * @return bool True when the value carries the ciphertext envelope.
	 */
	public static function is_encrypted( $value ) {
		return 0 === strpos( (string) $value, self::PREFIX_V1 );
	}

	/**
	 * Derives the symmetric key from the site's stable secret material.
	 *
	 * @since 1.0.0
	 *
	 * @return string Raw 32 byte key, or an empty string when no secret exists.
	 */
	private static function derive_key() {
		$secret = '';

		if ( defined( 'WPLS_ENCRYPTION_KEY' ) && is_string( WPLS_ENCRYPTION_KEY ) ) {
			$secret = (string) WPLS_ENCRYPTION_KEY;
		}

		if ( '' === $secret ) {
			foreach ( array( 'LOGGED_IN_KEY', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'NONCE_SALT' ) as $constant ) {
				if ( defined( $constant ) && is_string( constant( $constant ) ) ) {
					$secret .= (string) constant( $constant );
				}
			}
		}

		/*
		 * A fresh wp-config still carries the "put your unique phrase here"
		 * placeholders. Those are public knowledge, so refuse to derive a key
		 * from them and let the caller fall back to reporting no encryption.
		 */
		if ( strlen( $secret ) < 32 || false !== stripos( $secret, 'put your unique phrase here' ) ) {
			return '';
		}

		return hash_hkdf( 'sha256', $secret, 32, 'wpls-secret-at-rest-v1' );
	}
}

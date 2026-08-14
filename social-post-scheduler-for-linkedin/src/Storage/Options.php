<?php
/**
 * Typed access to the plugin's options.
 *
 * @package WPLS
 */

namespace WPLS\Storage;

use WPLS\Support\Crypto;
use WPLS\Support\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes plugin configuration.
 *
 * Every option is registered individually so the Settings API can attach a
 * dedicated sanitisation callback to each one. Secrets are stored with
 * autoload disabled and encrypted at rest, and credentials may be pinned in
 * wp-config.php to keep them out of the database entirely.
 *
 * @since 1.0.0
 */
final class Options {

	/**
	 * Option group used by the Settings API.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const GROUP = 'wpls_settings';

	/**
	 * Default LinkedIn API version, in YYYYMM form.
	 *
	 * LinkedIn sunsets versioned APIs on a rolling basis, so this is only a
	 * starting point; admins can move it forward from the settings screen
	 * without a plugin update.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const DEFAULT_API_VERSION = '202607';

	/**
	 * Default commentary template.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const DEFAULT_TEMPLATE = "{{title}}\n\n{{excerpt}}\n\nRead more: {{url}}";

	/**
	 * Default OAuth scopes requested at authorization time.
	 *
	 * Requesting a scope the LinkedIn app has not been approved for makes the
	 * whole authorization fail, so the default is the minimum needed to publish
	 * as an organization and admins can widen it once more products are granted.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const DEFAULT_SCOPES = 'w_organization_social r_organization_social';

	/**
	 * Options that hold secrets and must never be autoloaded.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private const SECRET_OPTIONS = array(
		'wpls_client_secret',
		'wpls_access_token',
		'wpls_refresh_token',
	);

	/**
	 * Returns the option name to default value map.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Defaults keyed by option name.
	 */
	public static function defaults() {
		return array(
			'wpls_client_id'                => '',
			'wpls_client_secret'            => '',
			'wpls_access_token'             => '',
			'wpls_refresh_token'            => '',
			'wpls_token_expires_at'         => 0,
			'wpls_refresh_token_expires_at' => 0,
			'wpls_token_scope'              => '',
			'wpls_member_id'                => '',
			'wpls_connected_at'             => 0,
			'wpls_author_urn'               => '',
			'wpls_oauth_scopes'             => self::DEFAULT_SCOPES,
			'wpls_linkedin_version'         => self::DEFAULT_API_VERSION,
			'wpls_default_template'         => self::DEFAULT_TEMPLATE,
			'wpls_logging_level'            => 'info',
			'wpls_auto_post_default'        => false,
			'wpls_allow_manual_publish'     => true,
			'wpls_post_types'               => array( 'post' ),
			'wpls_hashtag_limit'            => 3,
			'wpls_log_retention_days'       => 30,
			'wpls_db_version'               => '0',
		);
	}

	/**
	 * Returns the list of every option name the plugin owns.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Option names.
	 */
	public static function all_option_names() {
		return array_keys( self::defaults() );
	}

	/**
	 * Reads a raw option value, falling back to its registered default.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Option name.
	 * @return mixed Stored value or default.
	 */
	public static function get( $name ) {
		$defaults = self::defaults();
		$name     = (string) $name;

		if ( ! array_key_exists( $name, $defaults ) ) {
			return null;
		}

		return get_option( $name, $defaults[ $name ] );
	}

	/**
	 * Writes an option, keeping secrets out of the autoloaded option cache.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value to store.
	 * @return bool Whether the value changed.
	 */
	public static function set( $name, $value ) {
		$name = (string) $name;

		if ( ! array_key_exists( $name, self::defaults() ) ) {
			return false;
		}

		$autoload = in_array( $name, self::SECRET_OPTIONS, true ) ? false : null;

		return update_option( $name, $value, $autoload );
	}

	/**
	 * Reads and decrypts a secret option.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Option name.
	 * @return string Plaintext secret, or an empty string when unavailable.
	 */
	public static function get_secret( $name ) {
		return Crypto::decrypt( (string) self::get( $name ) );
	}

	/**
	 * Encrypts and stores a secret option.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name  Option name.
	 * @param string $value Plaintext secret.
	 * @return bool Whether the value changed.
	 */
	public static function set_secret( $name, $value ) {
		$value = (string) $value;

		if ( '' === $value ) {
			return self::set( $name, '' );
		}

		return self::set( $name, Crypto::encrypt( $value ) );
	}

	/**
	 * Reports whether a stored secret exists but can no longer be decrypted.
	 *
	 * This happens when the wp-config authentication salts are rotated, or when
	 * a database is copied to a host with different salts: the ciphertext is
	 * still there but the derived key no longer authenticates it. Without this
	 * check the admin screen would keep claiming a secret is stored while every
	 * publish silently fails.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Option name.
	 * @return bool True when the stored value is present but unreadable.
	 */
	public static function secret_is_unreadable( $name ) {
		$raw = (string) self::get( $name );

		return '' !== $raw && '' === Crypto::decrypt( $raw );
	}

	/**
	 * Returns the OAuth client id.
	 *
	 * @since 1.0.0
	 *
	 * @return string Client id.
	 */
	public static function client_id() {
		if ( defined( 'WPLS_CLIENT_ID' ) && is_string( WPLS_CLIENT_ID ) && '' !== WPLS_CLIENT_ID ) {
			return (string) WPLS_CLIENT_ID;
		}

		return (string) self::get( 'wpls_client_id' );
	}

	/**
	 * Returns the OAuth client secret.
	 *
	 * @since 1.0.0
	 *
	 * @return string Client secret.
	 */
	public static function client_secret() {
		if ( defined( 'WPLS_CLIENT_SECRET' ) && is_string( WPLS_CLIENT_SECRET ) && '' !== WPLS_CLIENT_SECRET ) {
			return (string) WPLS_CLIENT_SECRET;
		}

		return self::get_secret( 'wpls_client_secret' );
	}

	/**
	 * Reports whether credentials come from wp-config.php rather than the database.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when both credentials are defined as constants.
	 */
	public static function credentials_are_pinned() {
		return defined( 'WPLS_CLIENT_ID' ) && defined( 'WPLS_CLIENT_SECRET' );
	}

	/**
	 * Returns the configured author URN for outgoing posts.
	 *
	 * @since 1.0.0
	 *
	 * @return string Organization or person URN.
	 */
	public static function author_urn() {
		return (string) self::get( 'wpls_author_urn' );
	}

	/**
	 * Returns the OAuth scopes to request, as a space delimited string.
	 *
	 * @since 1.0.0
	 *
	 * @return string Scope list.
	 */
	public static function scopes() {
		$scopes = trim( (string) self::get( 'wpls_oauth_scopes' ) );

		return '' === $scopes ? self::DEFAULT_SCOPES : $scopes;
	}

	/**
	 * Returns the LinkedIn API version header value.
	 *
	 * @since 1.0.0
	 *
	 * @return string Version in YYYYMM form.
	 */
	public static function api_version() {
		return Sanitizer::api_version( self::get( 'wpls_linkedin_version' ), self::DEFAULT_API_VERSION );
	}

	/**
	 * Returns the commentary template.
	 *
	 * @since 1.0.0
	 *
	 * @return string Template with placeholder tokens.
	 */
	public static function template() {
		$template = (string) self::get( 'wpls_default_template' );

		return '' === trim( $template ) ? self::DEFAULT_TEMPLATE : $template;
	}

	/**
	 * Returns the post types eligible for LinkedIn publishing.
	 *
	 * @since 1.0.0
	 *
	 * @return string[] Post type slugs.
	 */
	public static function post_types() {
		$types = self::get( 'wpls_post_types' );

		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : array();
	}

	/**
	 * Returns whether new posts opt into LinkedIn publishing by default.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when auto-posting is on by default.
	 */
	public static function auto_post_default() {
		return Sanitizer::boolean( self::get( 'wpls_auto_post_default' ) );
	}

	/**
	 * Returns whether editors may publish already-published posts on demand.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the manual action is enabled.
	 */
	public static function allow_manual_publish() {
		return Sanitizer::boolean( self::get( 'wpls_allow_manual_publish' ) );
	}

	/**
	 * Returns the maximum number of hashtags appended to a post.
	 *
	 * @since 1.0.0
	 *
	 * @return int Hashtag limit.
	 */
	public static function hashtag_limit() {
		return max( 0, min( 10, (int) self::get( 'wpls_hashtag_limit' ) ) );
	}

	/**
	 * Returns how many days of log rows to retain.
	 *
	 * @since 1.0.0
	 *
	 * @return int Retention window in days; 0 disables pruning.
	 */
	public static function log_retention_days() {
		return max( 0, min( 3650, (int) self::get( 'wpls_log_retention_days' ) ) );
	}

	/**
	 * Returns the configured logging verbosity.
	 *
	 * @since 1.0.0
	 *
	 * @return string One of `error`, `warning`, `info` or `debug`.
	 */
	public static function logging_level() {
		return Sanitizer::enum( self::get( 'wpls_logging_level' ), array( 'error', 'warning', 'info', 'debug' ), 'info' );
	}

	/**
	 * Reports whether the site currently holds a usable access token.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when connected.
	 */
	public static function is_connected() {
		return '' !== self::get_secret( 'wpls_access_token' );
	}

	/**
	 * Deletes every option owned by the plugin.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function delete_all() {
		foreach ( self::all_option_names() as $name ) {
			delete_option( $name );
		}
	}
}

<?php
/**
 * Persistence and lifecycle management for LinkedIn OAuth tokens.
 *
 * @package WPLS
 */

namespace WPLS\Auth;

use WPLS\LinkedIn\ApiResponse;
use WPLS\LinkedIn\Client;
use WPLS\Storage\Options;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Stores access and refresh tokens and keeps them usable.
 *
 * Token lifetimes are read from LinkedIn's response rather than assumed, because
 * LinkedIn has changed them before and only tells approved partners about
 * programmatic refresh at all.
 *
 * @since 1.0.0
 */
class TokenStore {

	/**
	 * How long before expiry a token is considered due for refresh.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const REFRESH_WINDOW = 3 * DAY_IN_SECONDS;

	/**
	 * How long before expiry the admin should start seeing a warning.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const WARN_WINDOW = 7 * DAY_IN_SECONDS;

	/**
	 * Transient key guarding against concurrent refresh attempts.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const REFRESH_LOCK = 'wpls_token_refresh_lock';

	/**
	 * Persists a successful token response.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data Decoded token endpoint response.
	 * @return bool True when an access token was stored.
	 */
	public function store( array $data ) {
		$access_token = isset( $data['access_token'] ) ? (string) $data['access_token'] : '';

		if ( '' === $access_token ) {
			return false;
		}

		$now = time();

		Options::set_secret( 'wpls_access_token', $access_token );
		Options::set( 'wpls_token_expires_at', isset( $data['expires_in'] ) ? $now + (int) $data['expires_in'] : 0 );
		Options::set( 'wpls_token_scope', isset( $data['scope'] ) ? sanitize_text_field( (string) $data['scope'] ) : '' );
		Options::set( 'wpls_connected_at', $now );

		/*
		 * Only approved partners receive a refresh token. When one is absent,
		 * keep any previously stored value rather than wiping it, so a partial
		 * response cannot silently downgrade the site to manual reconnects.
		 */
		if ( ! empty( $data['refresh_token'] ) ) {
			Options::set_secret( 'wpls_refresh_token', (string) $data['refresh_token'] );
			Options::set(
				'wpls_refresh_token_expires_at',
				isset( $data['refresh_token_expires_in'] ) ? $now + (int) $data['refresh_token_expires_in'] : 0
			);
		}

		return true;
	}

	/**
	 * Returns the stored access token.
	 *
	 * @since 1.0.0
	 *
	 * @return string Access token, or an empty string when disconnected.
	 */
	public function access_token() {
		return Options::get_secret( 'wpls_access_token' );
	}

	/**
	 * Returns the stored refresh token.
	 *
	 * @since 1.0.0
	 *
	 * @return string Refresh token, or an empty string when none was issued.
	 */
	public function refresh_token() {
		return Options::get_secret( 'wpls_refresh_token' );
	}

	/**
	 * Returns the access token expiry timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @return int Unix timestamp, or 0 when unknown.
	 */
	public function expires_at() {
		return (int) Options::get( 'wpls_token_expires_at' );
	}

	/**
	 * Returns the granted scope string.
	 *
	 * @since 1.0.0
	 *
	 * @return string Space or comma delimited scopes.
	 */
	public function scope() {
		return (string) Options::get( 'wpls_token_scope' );
	}

	/**
	 * Whether an access token is currently stored.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when connected.
	 */
	public function is_connected() {
		return '' !== $this->access_token();
	}

	/**
	 * Whether the stored access token has passed its expiry.
	 *
	 * An unknown expiry is treated as still valid, since LinkedIn is the
	 * authority and a 401 will surface the truth on the next call.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the token is known to have expired.
	 */
	public function is_expired() {
		$expires_at = $this->expires_at();

		return $expires_at > 0 && $expires_at <= time();
	}

	/**
	 * Seconds remaining before the access token expires.
	 *
	 * @since 1.0.0
	 *
	 * @return int Remaining seconds, or -1 when the expiry is unknown.
	 */
	public function seconds_remaining() {
		$expires_at = $this->expires_at();

		return $expires_at > 0 ? $expires_at - time() : -1;
	}

	/**
	 * Whether the admin should be warned that reconnection is due soon.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the token expires inside the warning window.
	 */
	public function needs_attention() {
		if ( ! $this->is_connected() ) {
			return false;
		}

		$remaining = $this->seconds_remaining();

		return $remaining >= 0 && $remaining <= self::WARN_WINDOW;
	}

	/**
	 * Whether a programmatic refresh token is available and still valid.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the token can be refreshed without a browser round trip.
	 */
	public function can_refresh() {
		if ( '' === $this->refresh_token() ) {
			return false;
		}

		$expires_at = (int) Options::get( 'wpls_refresh_token_expires_at' );

		return 0 === $expires_at || $expires_at > time();
	}

	/**
	 * Refreshes the access token when it is close to expiring.
	 *
	 * @since 1.0.0
	 *
	 * @param Client|null $client Optional client override, used by tests.
	 * @return bool True when a usable access token is available afterwards.
	 */
	public function ensure_fresh( Client $client = null ) {
		if ( ! $this->is_connected() ) {
			return false;
		}

		$remaining = $this->seconds_remaining();

		// Unknown expiry, or comfortably in the future: nothing to do.
		if ( $remaining < 0 || $remaining > self::REFRESH_WINDOW ) {
			return true;
		}

		if ( ! $this->can_refresh() ) {
			return ! $this->is_expired();
		}

		// A cron run and a page load can both land here at once.
		if ( get_transient( self::REFRESH_LOCK ) ) {
			return ! $this->is_expired();
		}

		set_transient( self::REFRESH_LOCK, 1, 2 * MINUTE_IN_SECONDS );

		$client   = $client instanceof Client ? $client : new Client();
		$response = $client->refresh_token( $this->refresh_token() );

		delete_transient( self::REFRESH_LOCK );

		if ( $response->is_success() && $this->store( $response->body() ) ) {
			Logger::info(
				__( 'LinkedIn access token refreshed.', 'social-post-scheduler-for-linkedin' ),
				array(
					'action' => 'token_refresh',
					'status' => 'success',
				)
			);

			return true;
		}

		Logger::error(
			sprintf(
				/* translators: %s: error detail returned by LinkedIn. */
				__( 'Could not refresh the LinkedIn access token: %s', 'social-post-scheduler-for-linkedin' ),
				$response->error_message()
			),
			array(
				'action'    => 'token_refresh',
				'status'    => 'failed',
				'http_code' => $response->status(),
			)
		);

		/*
		 * A rejected refresh token is dead: clear it so the UI stops promising a
		 * refresh that cannot happen and prompts a reconnect instead.
		 */
		if ( ApiResponse::ERROR_AUTH === $response->error_type() || ApiResponse::ERROR_VALIDATION === $response->error_type() ) {
			Options::set_secret( 'wpls_refresh_token', '' );
			Options::set( 'wpls_refresh_token_expires_at', 0 );
		}

		return ! $this->is_expired();
	}

	/**
	 * Discards all stored credentials.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function clear() {
		Options::set_secret( 'wpls_access_token', '' );
		Options::set_secret( 'wpls_refresh_token', '' );
		Options::set( 'wpls_token_expires_at', 0 );
		Options::set( 'wpls_refresh_token_expires_at', 0 );
		Options::set( 'wpls_token_scope', '' );
		Options::set( 'wpls_member_id', '' );
		Options::set( 'wpls_connected_at', 0 );

		delete_transient( self::REFRESH_LOCK );
	}
}

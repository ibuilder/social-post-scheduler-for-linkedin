<?php
/**
 * LinkedIn OAuth 2.0 authorization code flow.
 *
 * @package WPLS
 */

namespace WPLS\Auth;

use WP_REST_Request;
use WP_REST_Response;
use WPLS\LinkedIn\Client;
use WPLS\Storage\Options;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Drives the connect and disconnect flows.
 *
 * The callback is a REST route rather than an admin-post action because
 * LinkedIn normalises registered redirect URLs and ignores their query string.
 * A clean path is therefore the only form guaranteed to match what LinkedIn has
 * on file.
 *
 * @since 1.0.0
 */
class OAuthController {

	/**
	 * REST namespace for the callback route.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const REST_NAMESPACE = 'wpls/v1';

	/**
	 * REST route for the callback.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const REST_ROUTE = '/callback';

	/**
	 * Prefix for the transient holding a pending OAuth state value.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const STATE_PREFIX = 'wpls_oauth_state_';

	/**
	 * How long a pending authorization request stays valid.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const STATE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Token store.
	 *
	 * @since 1.0.0
	 * @var TokenStore
	 */
	private $tokens;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param TokenStore|null $tokens Token store.
	 */
	public function __construct( TokenStore $tokens = null ) {
		$this->tokens = $tokens instanceof TokenStore ? $tokens : new TokenStore();
	}

	/**
	 * Registers the hooks this controller owns.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_wpls_oauth_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_wpls_oauth_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_route' ) );
	}

	/**
	 * Registers the OAuth callback route.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_rest_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_callback' ),
				'permission_callback' => array( $this, 'callback_permission' ),
				'args'                => array(
					'code'  => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'state' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Authorises access to the OAuth callback route.
	 *
	 * The callback is reached by the administrator's own browser immediately
	 * after consenting on LinkedIn, so their session cookie is present and the
	 * usual settings capability applies.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the current user may complete the connection.
	 */
	public function callback_permission() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Returns the redirect URI registered with the LinkedIn app.
	 *
	 * @since 1.0.0
	 *
	 * @return string Absolute callback URL.
	 */
	public static function redirect_uri() {
		$uri = rest_url( self::REST_NAMESPACE . self::REST_ROUTE );

		/**
		 * Filters the OAuth redirect URI.
		 *
		 * The value must match the redirect URL registered in the LinkedIn
		 * developer portal exactly.
		 *
		 * @since 1.0.0
		 *
		 * @param string $uri Callback URL.
		 */
		return (string) apply_filters( 'wpls_redirect_uri', $uri );
	}

	/**
	 * Reports whether the redirect URI carries a query string.
	 *
	 * LinkedIn strips the query string from redirect URLs registered in the
	 * developer portal, so a callback that depends on one can never be matched.
	 * That happens when the site uses plain permalinks and rest_url() falls back
	 * to the `?rest_route=` form.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True when the callback URL cannot be registered as-is.
	 */
	public static function redirect_uri_is_unregisterable() {
		return false !== strpos( self::redirect_uri(), '?' );
	}

	/**
	 * Starts the authorization flow.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_connect() {
		$this->authorize_request( 'wpls_oauth_connect' );

		if ( '' === Options::client_id() || '' === Options::client_secret() ) {
			$this->redirect_back( 'missing_credentials' );
		}

		$state = wp_generate_password( 32, false, false );

		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user_id'    => get_current_user_id(),
				'created_at' => time(),
			),
			self::STATE_TTL
		);

		$url = add_query_arg(
			array(
				'response_type' => 'code',
				'client_id'     => rawurlencode( Options::client_id() ),
				'redirect_uri'  => rawurlencode( self::redirect_uri() ),
				'state'         => rawurlencode( $state ),
				'scope'         => rawurlencode( Options::scopes() ),
			),
			( new Client() )->oauth_base() . '/oauth/v2/authorization'
		);

		/*
		 * This deliberately leaves the site: the destination is LinkedIn's own
		 * authorization endpoint, so wp_safe_redirect() would reject it. The URL
		 * is built here from a filtered constant and never from request input.
		 */
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Intentional off-site redirect to the LinkedIn authorization endpoint.
		wp_redirect( $url );
		exit;
	}

	/**
	 * Clears the stored connection.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_disconnect() {
		$this->authorize_request( 'wpls_oauth_disconnect' );

		$this->tokens->clear();

		Logger::info(
			__( 'Disconnected from LinkedIn.', 'social-post-scheduler-for-linkedin' ),
			array(
				'action' => 'oauth_disconnect',
				'status' => 'success',
			)
		);

		$this->redirect_back( 'disconnected' );
	}

	/**
	 * Completes the authorization flow.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Incoming callback request.
	 * @return WP_REST_Response Redirect back to the settings screen.
	 */
	public function handle_callback( WP_REST_Request $request ) {
		$error = sanitize_text_field( (string) $request->get_param( 'error' ) );

		if ( '' !== $error ) {
			$description = sanitize_text_field( (string) $request->get_param( 'error_description' ) );

			Logger::warning(
				sprintf(
					/* translators: 1: LinkedIn error code, 2: error description. */
					__( 'LinkedIn authorization was not completed (%1$s): %2$s', 'social-post-scheduler-for-linkedin' ),
					$error,
					$description
				),
				array(
					'action' => 'oauth_callback',
					'status' => 'failed',
				)
			);

			return $this->redirect_response( 'denied' );
		}

		$state = sanitize_text_field( (string) $request->get_param( 'state' ) );
		$code  = sanitize_text_field( (string) $request->get_param( 'code' ) );

		if ( '' === $state || '' === $code ) {
			return $this->redirect_response( 'invalid_response' );
		}

		$stored = get_transient( self::STATE_PREFIX . $state );

		// Single use: consume the state whether or not the rest of the flow works.
		delete_transient( self::STATE_PREFIX . $state );

		if ( ! is_array( $stored ) || (int) ( $stored['user_id'] ?? 0 ) !== get_current_user_id() ) {
			Logger::warning(
				__( 'Rejected a LinkedIn OAuth callback whose state value did not match a pending request.', 'social-post-scheduler-for-linkedin' ),
				array(
					'action' => 'oauth_callback',
					'status' => 'failed',
				)
			);

			return $this->redirect_response( 'invalid_state' );
		}

		$response = ( new Client() )->exchange_code( $code, self::redirect_uri() );

		if ( ! $response->is_success() || ! $this->tokens->store( $response->body() ) ) {
			Logger::error(
				sprintf(
					/* translators: %s: error detail returned by LinkedIn. */
					__( 'Could not exchange the LinkedIn authorization code: %s', 'social-post-scheduler-for-linkedin' ),
					$response->error_message()
				),
				array(
					'action'    => 'oauth_callback',
					'status'    => 'failed',
					'http_code' => $response->status(),
				)
			);

			return $this->redirect_response( 'exchange_failed' );
		}

		Logger::info(
			__( 'Connected to LinkedIn.', 'social-post-scheduler-for-linkedin' ),
			array(
				'action' => 'oauth_callback',
				'status' => 'success',
			)
		);

		return $this->redirect_response( 'connected' );
	}

	/**
	 * Verifies capability and nonce for an admin-post action.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action Nonce action name.
	 * @return void
	 */
	private function authorize_request( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage the LinkedIn connection.', 'social-post-scheduler-for-linkedin' ),
				esc_html__( 'Permission denied', 'social-post-scheduler-for-linkedin' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( $action );
	}

	/**
	 * Redirects back to the settings screen with a status flag.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status slug appended to the URL.
	 * @return void
	 */
	private function redirect_back( $status ) {
		wp_safe_redirect( $this->settings_url( $status ) );
		exit;
	}

	/**
	 * Builds a REST redirect response back to the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status slug appended to the URL.
	 * @return WP_REST_Response Redirect response.
	 */
	private function redirect_response( $status ) {
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', $this->settings_url( $status ) );

		return $response;
	}

	/**
	 * Builds the settings screen URL carrying a status flag.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status slug.
	 * @return string Admin URL.
	 */
	private function settings_url( $status ) {
		return add_query_arg(
			array(
				'page'         => 'wpls-settings',
				'wpls_message' => sanitize_key( $status ),
			),
			admin_url( 'admin.php' )
		);
	}
}

<?php
/**
 * HTTP client for the LinkedIn REST API.
 *
 * @package WPLS
 */

namespace WPLS\LinkedIn;

use WPLS\Storage\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the WordPress HTTP API for LinkedIn's versioned REST endpoints.
 *
 * Endpoint paths and the version header are configurable rather than hardcoded,
 * because LinkedIn sunsets API versions on a rolling schedule and a site must be
 * able to move forward without waiting for a plugin release.
 *
 * @since 1.0.0
 */
class Client {

	/**
	 * Default REST API host.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const API_BASE = 'https://api.linkedin.com';

	/**
	 * Default OAuth host.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const OAUTH_BASE = 'https://www.linkedin.com';

	/**
	 * Default request timeout in seconds.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const TIMEOUT = 15;

	/**
	 * Bearer token used for authenticated calls.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $access_token;

	/**
	 * LinkedIn API version header value, in YYYYMM form.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $api_version;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $access_token Bearer token. Defaults to the stored token.
	 * @param string $api_version  Version header. Defaults to the stored version.
	 */
	public function __construct( $access_token = null, $api_version = null ) {
		$this->access_token = null === $access_token ? Options::get_secret( 'wpls_access_token' ) : (string) $access_token;
		$this->api_version  = null === $api_version ? Options::api_version() : (string) $api_version;
	}

	/**
	 * Returns the REST API base URL.
	 *
	 * @since 1.0.0
	 *
	 * @return string Base URL without a trailing slash.
	 */
	public function api_base() {
		/**
		 * Filters the LinkedIn REST API base URL.
		 *
		 * Intended for integration tests that point the client at a local
		 * stub server.
		 *
		 * @since 1.0.0
		 *
		 * @param string $base Base URL.
		 */
		return untrailingslashit( (string) apply_filters( 'wpls_api_base', self::API_BASE ) );
	}

	/**
	 * Returns the OAuth base URL.
	 *
	 * @since 1.0.0
	 *
	 * @return string Base URL without a trailing slash.
	 */
	public function oauth_base() {
		/**
		 * Filters the LinkedIn OAuth base URL.
		 *
		 * @since 1.0.0
		 *
		 * @param string $base Base URL.
		 */
		return untrailingslashit( (string) apply_filters( 'wpls_oauth_base', self::OAUTH_BASE ) );
	}

	/**
	 * Creates a post.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $payload Post body as defined by the Posts API.
	 * @return ApiResponse Outcome of the call.
	 */
	public function create_post( array $payload ) {
		return $this->request( 'POST', '/rest/posts', array( 'body' => $payload ) );
	}

	/**
	 * Retrieves a post by URN.
	 *
	 * @since 1.0.0
	 *
	 * @param string $urn Post URN.
	 * @return ApiResponse Outcome of the call.
	 */
	public function get_post( $urn ) {
		return $this->request( 'GET', '/rest/posts/' . rawurlencode( (string) $urn ) );
	}

	/**
	 * Lists organizations the authenticated member administers.
	 *
	 * Requires an organization admin scope, which not every approved app has.
	 * A 403 therefore means "connected, but this app cannot enumerate pages",
	 * not "broken".
	 *
	 * @since 1.0.0
	 *
	 * @return ApiResponse Outcome of the call.
	 */
	public function get_organizations() {
		return $this->request(
			'GET',
			'/rest/organizationAcls',
			array(
				'query'   => array(
					'q'     => 'roleAssignee',
					'state' => 'APPROVED',
					'count' => 50,
				),
				'headers' => array( 'X-RestLi-Method' => 'FINDER' ),
			)
		);
	}

	/**
	 * Retrieves the display name for an organization URN.
	 *
	 * @since 1.0.0
	 *
	 * @param string $urn Organization URN.
	 * @return ApiResponse Outcome of the call.
	 */
	public function get_organization( $urn ) {
		$id = (string) preg_replace( '/^.*:/', '', (string) $urn );

		if ( '' === $id ) {
			return new ApiResponse( false, 0, array(), array(), ApiResponse::ERROR_VALIDATION, __( 'An organization URN is required.', 'social-post-scheduler-for-linkedin' ) );
		}

		return $this->request( 'GET', '/rest/organizations/' . rawurlencode( $id ) );
	}

	/**
	 * Exchanges an authorization code for an access token.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code         Authorization code from the OAuth callback.
	 * @param string $redirect_uri Redirect URI used in the authorization request.
	 * @return ApiResponse Outcome of the call.
	 */
	public function exchange_code( $code, $redirect_uri ) {
		return $this->token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => (string) $code,
				'redirect_uri' => (string) $redirect_uri,
			)
		);
	}

	/**
	 * Exchanges a refresh token for a fresh access token.
	 *
	 * Programmatic refresh is only enabled for approved LinkedIn partners; other
	 * apps never receive a refresh token and must reconnect interactively.
	 *
	 * @since 1.0.0
	 *
	 * @param string $refresh_token Stored refresh token.
	 * @return ApiResponse Outcome of the call.
	 */
	public function refresh_token( $refresh_token ) {
		return $this->token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => (string) $refresh_token,
			)
		);
	}

	/**
	 * Performs a POST against the OAuth token endpoint.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, string> $body Grant specific parameters.
	 * @return ApiResponse Outcome of the call.
	 */
	private function token_request( array $body ) {
		$client_id     = Options::client_id();
		$client_secret = Options::client_secret();

		if ( '' === $client_id || '' === $client_secret ) {
			return new ApiResponse(
				false,
				0,
				array(),
				array(),
				ApiResponse::ERROR_AUTH,
				__( 'A LinkedIn client ID and client secret must be configured first.', 'social-post-scheduler-for-linkedin' )
			);
		}

		$body['client_id']     = $client_id;
		$body['client_secret'] = $client_secret;

		$started = microtime( true );

		$response = wp_remote_post(
			$this->oauth_base() . '/oauth/v2/accessToken',
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/x-www-form-urlencoded',
					'Accept'       => 'application/json',
				),
				'body'        => $body,
			)
		);

		return $this->build_response( $response, (int) round( ( microtime( true ) - $started ) * 1000 ) );
	}

	/**
	 * Performs an authenticated request against the REST API.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path beginning with a slash.
	 * @param array<string, mixed> $args   {
	 *     Optional. Request options.
	 *
	 *     @type array $query   Query string parameters.
	 *     @type array $body    Body encoded as JSON for write methods.
	 *     @type array $headers Extra headers merged over the defaults.
	 * }
	 * @return ApiResponse Outcome of the call.
	 */
	public function request( $method, $path, array $args = array() ) {
		if ( '' === $this->access_token ) {
			return new ApiResponse(
				false,
				0,
				array(),
				array(),
				ApiResponse::ERROR_AUTH,
				__( 'This site is not connected to LinkedIn.', 'social-post-scheduler-for-linkedin' )
			);
		}

		$url = $this->api_base() . $path;

		if ( ! empty( $args['query'] ) && is_array( $args['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $args['query'] ) ), $url );
		}

		$headers = array_merge(
			array(
				'Authorization'             => 'Bearer ' . $this->access_token,
				'LinkedIn-Version'          => $this->api_version,
				'X-Restli-Protocol-Version' => '2.0.0',
				'Accept'                    => 'application/json',
			),
			isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array()
		);

		$request = array(
			'method'      => strtoupper( (string) $method ),
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => $headers,
		);

		if ( isset( $args['body'] ) && is_array( $args['body'] ) ) {
			$encoded = wp_json_encode( $args['body'] );

			/*
			 * The payload passes through the wpls_linkedin_payload filter, so a
			 * third party can put something unencodable into it, such as an
			 * object or a resource. Fail loudly here rather than sending a
			 * request with an empty body and puzzling over LinkedIn's 400.
			 */
			if ( false === $encoded ) {
				return new ApiResponse(
					false,
					0,
					array(),
					array(),
					ApiResponse::ERROR_VALIDATION,
					__( 'The LinkedIn request payload could not be encoded as JSON. A filter has most likely added a value that cannot be serialised.', 'social-post-scheduler-for-linkedin' )
				);
			}

			$request['headers']['Content-Type'] = 'application/json';
			$request['body']                    = $encoded;
		}

		/**
		 * Filters the arguments passed to wp_remote_request() for LinkedIn calls.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $request Request arguments.
		 * @param string               $url     Target URL.
		 */
		$request = (array) apply_filters( 'wpls_http_request_args', $request, $url );

		$started  = microtime( true );
		$response = wp_remote_request( $url, $request );

		return $this->build_response( $response, (int) round( ( microtime( true ) - $started ) * 1000 ) );
	}

	/**
	 * Converts a WordPress HTTP response into an ApiResponse.
	 *
	 * @since 1.0.0
	 *
	 * @param array|\WP_Error $response    Raw response from the HTTP API.
	 * @param int             $duration_ms Elapsed time in milliseconds.
	 * @return ApiResponse Normalised outcome.
	 */
	private function build_response( $response, $duration_ms ) {
		if ( is_wp_error( $response ) ) {
			return new ApiResponse(
				false,
				0,
				array(),
				array(),
				ApiResponse::ERROR_NETWORK,
				$response->get_error_message(),
				$duration_ms
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$headers = $this->normalize_headers( $response );

		$decoded = json_decode( $raw, true );
		$body    = is_array( $decoded ) ? $decoded : array();

		if ( $status >= 200 && $status < 300 ) {
			return new ApiResponse( true, $status, $body, $headers, '', '', $duration_ms );
		}

		return new ApiResponse(
			false,
			$status,
			$body,
			$headers,
			$this->classify( $status ),
			$this->describe_error( $status, $body, $raw ),
			$duration_ms
		);
	}

	/**
	 * Maps an HTTP status code onto an error kind.
	 *
	 * @since 1.0.0
	 *
	 * @param int $status HTTP status code.
	 * @return string One of the ApiResponse ERROR_* constants.
	 */
	private function classify( $status ) {
		if ( 401 === $status || 403 === $status ) {
			return ApiResponse::ERROR_AUTH;
		}

		if ( 404 === $status ) {
			return ApiResponse::ERROR_NOT_FOUND;
		}

		if ( 429 === $status ) {
			return ApiResponse::ERROR_RATE_LIMIT;
		}

		/*
		 * 409 is a write conflict that LinkedIn explicitly documents as safe to
		 * retry, so it is grouped with the server-side failures.
		 */
		if ( 409 === $status || $status >= 500 ) {
			return ApiResponse::ERROR_SERVER;
		}

		return ApiResponse::ERROR_VALIDATION;
	}

	/**
	 * Builds a readable summary from a LinkedIn error body.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $status HTTP status code.
	 * @param array<string, mixed> $body   Decoded body.
	 * @param string               $raw    Raw body text.
	 * @return string Error summary.
	 */
	private function describe_error( $status, array $body, $raw ) {
		$parts = array();

		foreach ( array( 'message', 'error_description', 'error', 'code' ) as $key ) {
			if ( ! empty( $body[ $key ] ) && is_scalar( $body[ $key ] ) ) {
				$parts[] = (string) $body[ $key ];
			}
		}

		if ( empty( $parts ) && '' !== trim( $raw ) ) {
			$parts[] = wp_strip_all_tags( $raw );
		}

		$detail = implode( ' | ', array_unique( $parts ) );

		if ( '' === $detail ) {
			$detail = __( 'No error detail was returned.', 'social-post-scheduler-for-linkedin' );
		}

		return sprintf( 'HTTP %d: %s', (int) $status, $detail );
	}

	/**
	 * Extracts response headers into a lowercased map.
	 *
	 * @since 1.0.0
	 *
	 * @param array $response Raw HTTP API response.
	 * @return array<string, string> Header map.
	 */
	private function normalize_headers( $response ) {
		$headers = wp_remote_retrieve_headers( $response );

		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}

		if ( ! is_array( $headers ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $headers as $name => $value ) {
			$normalized[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}

		return $normalized;
	}
}

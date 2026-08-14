<?php
/**
 * Settings screen and option registration.
 *
 * @package WPLS
 */

namespace WPLS\Admin;

use WPLS\Auth\OAuthController;
use WPLS\Auth\TokenStore;
use WPLS\LinkedIn\Client;
use WPLS\LinkedIn\Publisher;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\Options;
use WPLS\Support\Crypto;
use WPLS\Support\Logger;
use WPLS\Support\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the plugin's settings screen and registers its options.
 *
 * @since 1.0.0
 */
class SettingsPage {

	/**
	 * Menu slug for the settings screen.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const SLUG = 'wpls-settings';

	/**
	 * Capability required to view and change settings.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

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
	 */
	public function __construct() {
		$this->tokens = new TokenStore();
	}

	/**
	 * Registers hooks for the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_wpls_test_connection', array( $this, 'handle_test_connection' ) );
		add_action( 'admin_post_wpls_send_test_post', array( $this, 'handle_send_test_post' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Adds the top level menu and its settings entry.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'LinkedIn Scheduler', 'social-post-scheduler-for-linkedin' ),
			__( 'LinkedIn', 'social-post-scheduler-for-linkedin' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-share',
			81
		);

		add_submenu_page(
			self::SLUG,
			__( 'LinkedIn Scheduler Settings', 'social-post-scheduler-for-linkedin' ),
			__( 'Settings', 'social-post-scheduler-for-linkedin' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Loads the stylesheet on the plugin's own screens only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook_suffix Current admin page identifier.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, self::SLUG ) && false === strpos( (string) $hook_suffix, LogsPage::SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'wpls-admin',
			WPLS_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			WPLS_VERSION
		);
	}

	/**
	 * Registers every option with the Settings API.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_settings() {
		$settings = array(
			'wpls_client_id'            => array( 'string', array( $this, 'sanitize_client_id' ) ),
			'wpls_client_secret'        => array( 'string', array( $this, 'sanitize_client_secret' ) ),
			'wpls_author_urn'           => array( 'string', array( Sanitizer::class, 'urn' ) ),
			'wpls_oauth_scopes'         => array( 'string', array( $this, 'sanitize_scopes' ) ),
			'wpls_linkedin_version'     => array( 'string', array( $this, 'sanitize_version' ) ),
			'wpls_default_template'     => array( 'string', array( Sanitizer::class, 'multiline_text' ) ),
			'wpls_post_types'           => array( 'array', array( Sanitizer::class, 'post_types' ) ),
			'wpls_auto_post_default'    => array( 'boolean', array( $this, 'sanitize_bool' ) ),
			'wpls_allow_manual_publish' => array( 'boolean', array( $this, 'sanitize_bool' ) ),
			'wpls_hashtag_limit'        => array( 'integer', array( $this, 'sanitize_hashtag_limit' ) ),
			'wpls_logging_level'        => array( 'string', array( $this, 'sanitize_logging_level' ) ),
			'wpls_log_retention_days'   => array( 'integer', array( $this, 'sanitize_retention' ) ),
		);

		$defaults = Options::defaults();

		foreach ( $settings as $name => $definition ) {
			register_setting(
				Options::GROUP,
				$name,
				array(
					'type'              => $definition[0],
					'sanitize_callback' => $definition[1],
					'default'           => $defaults[ $name ],
					'show_in_rest'      => false,
				)
			);
		}
	}

	/**
	 * Sanitises the OAuth client id.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitised client id.
	 */
	public function sanitize_client_id( $value ) {
		return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value );
	}

	/**
	 * Sanitises and encrypts the OAuth client secret.
	 *
	 * An empty submission means "leave the stored secret alone", so the value
	 * never has to be echoed back into the form.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Ciphertext to store.
	 */
	public function sanitize_client_secret( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return (string) get_option( 'wpls_client_secret', '' );
		}

		return Crypto::encrypt( preg_replace( '/[^\x20-\x7E]/', '', $value ) );
	}

	/**
	 * Sanitises the requested OAuth scope list.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Space delimited scopes.
	 */
	public function sanitize_scopes( $value ) {
		$parts = preg_split( '/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : array();

		$clean = array();

		foreach ( $parts as $part ) {
			$scope = preg_replace( '/[^a-zA-Z0-9_.]/', '', $part );

			if ( '' !== $scope ) {
				$clean[ $scope ] = $scope;
			}
		}

		return empty( $clean ) ? Options::DEFAULT_SCOPES : implode( ' ', $clean );
	}

	/**
	 * Sanitises the LinkedIn API version.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string Version in YYYYMM form.
	 */
	public function sanitize_version( $value ) {
		return Sanitizer::api_version( $value, Options::DEFAULT_API_VERSION );
	}

	/**
	 * Sanitises a checkbox value.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return bool Whether the box was ticked.
	 */
	public function sanitize_bool( $value ) {
		return Sanitizer::boolean( $value );
	}

	/**
	 * Sanitises the hashtag limit.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return int Limit between 0 and 10.
	 */
	public function sanitize_hashtag_limit( $value ) {
		return max( 0, min( 10, (int) $value ) );
	}

	/**
	 * Sanitises the log retention window.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return int Days between 0 and 3650.
	 */
	public function sanitize_retention( $value ) {
		return max( 0, min( 3650, (int) $value ) );
	}

	/**
	 * Sanitises the logging verbosity.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Raw input.
	 * @return string One of the supported levels.
	 */
	public function sanitize_logging_level( $value ) {
		return Sanitizer::enum( $value, array( 'error', 'warning', 'info', 'debug' ), 'info' );
	}

	/**
	 * Verifies the stored credentials against LinkedIn.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_test_connection() {
		$this->authorize( 'wpls_test_connection' );

		$result = ( new Publisher() )->test_connection();

		set_transient(
			$this->notice_key(),
			array(
				'type'    => $result['ok'] ? 'success' : 'error',
				'message' => (string) $result['message'],
			),
			MINUTE_IN_SECONDS
		);

		$this->redirect_back();
	}

	/**
	 * Publishes a one-off diagnostic post to LinkedIn.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_send_test_post() {
		$this->authorize( 'wpls_send_test_post' );

		$publisher = new Publisher();
		$author    = $publisher->author_urn();

		if ( '' === $author ) {
			$this->fail_with( __( 'Set a LinkedIn organization URN before sending a test post.', 'social-post-scheduler-for-linkedin' ) );
		}

		$payload = array(
			'author'                    => $author,
			'commentary'                => sprintf(
				/* translators: 1: site name, 2: site URL. */
				__( 'Connection test from %1$s (%2$s). Sent by Social Post Scheduler for LinkedIn.', 'social-post-scheduler-for-linkedin' ),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				home_url( '/' )
			),
			'visibility'                => 'PUBLIC',
			'distribution'              => array(
				'feedDistribution'               => 'NONE',
				'targetEntities'                 => array(),
				'thirdPartyDistributionChannels' => array(),
			),
			'lifecycleState'            => 'PUBLISHED',
			'isReshareDisabledByAuthor' => true,
		);

		$response = ( new Client() )->create_post( $payload );

		Logger::log(
			$response->is_success() ? 'info' : 'error',
			$response->is_success()
				? __( 'Test post sent to LinkedIn.', 'social-post-scheduler-for-linkedin' )
				: $response->error_message(),
			array(
				'action'       => 'test_post',
				'status'       => $response->is_success() ? 'success' : 'failed',
				'http_code'    => $response->status(),
				'linkedin_urn' => $response->created_urn(),
				'duration_ms'  => $response->duration_ms(),
			)
		);

		set_transient(
			$this->notice_key(),
			array(
				'type'    => $response->is_success() ? 'success' : 'error',
				'message' => $response->is_success()
					? sprintf(
						/* translators: %s: LinkedIn post URN. */
						__( 'Test post created: %s. It was sent with feed distribution disabled, so it will not appear in followers\' feeds.', 'social-post-scheduler-for-linkedin' ),
						$response->created_urn()
					)
					: $response->error_message(),
			),
			MINUTE_IN_SECONDS
		);

		$this->redirect_back();
	}

	/**
	 * Renders the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'social-post-scheduler-for-linkedin' ) );
		}

		$this->render_flash();

		echo '<div class="wrap wpls-wrap">';
		echo '<h1>' . esc_html__( 'LinkedIn Scheduler', 'social-post-scheduler-for-linkedin' ) . '</h1>';

		$this->render_connection_panel();

		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';

		settings_fields( Options::GROUP );

		$this->render_credentials_section();
		$this->render_publishing_section();
		$this->render_diagnostics_section();

		submit_button();

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Renders the connection status panel and its actions.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_connection_panel() {
		$connected = $this->tokens->is_connected();
		$remaining = $this->tokens->seconds_remaining();

		echo '<div class="wpls-panel">';
		echo '<h2>' . esc_html__( 'Connection', 'social-post-scheduler-for-linkedin' ) . '</h2>';

		echo '<p class="wpls-status">';
		if ( $connected ) {
			echo '<span class="wpls-badge wpls-badge-ok">' . esc_html__( 'Connected', 'social-post-scheduler-for-linkedin' ) . '</span> ';

			if ( $remaining > 0 ) {
				echo esc_html(
					sprintf(
						/* translators: %s: human readable duration, e.g. "3 days". */
						__( 'The access token expires in %s.', 'social-post-scheduler-for-linkedin' ),
						human_time_diff( time(), time() + $remaining )
					)
				);
			} elseif ( 0 === $remaining || $this->tokens->is_expired() ) {
				echo esc_html__( 'The access token has expired.', 'social-post-scheduler-for-linkedin' );
			}

			if ( $this->tokens->can_refresh() ) {
				echo ' ' . esc_html__( 'It will be refreshed automatically.', 'social-post-scheduler-for-linkedin' );
			} else {
				echo ' ' . esc_html__( 'This LinkedIn app cannot refresh tokens programmatically, so the site must be reconnected manually before it expires.', 'social-post-scheduler-for-linkedin' );
			}
		} else {
			echo '<span class="wpls-badge wpls-badge-off">' . esc_html__( 'Not connected', 'social-post-scheduler-for-linkedin' ) . '</span> ';

			if ( Options::secret_is_unreadable( 'wpls_access_token' ) ) {
				echo esc_html__( 'An access token is stored but can no longer be decrypted, which usually means the authentication salts in wp-config.php changed. Reconnect to issue a fresh token.', 'social-post-scheduler-for-linkedin' );
			} else {
				echo esc_html__( 'Enter the app credentials below, save, then connect.', 'social-post-scheduler-for-linkedin' );
			}
		}
		echo '</p>';

		$scope = $this->tokens->scope();

		if ( '' !== $scope ) {
			echo '<p><strong>' . esc_html__( 'Granted scopes:', 'social-post-scheduler-for-linkedin' ) . '</strong> <code>' . esc_html( $scope ) . '</code></p>';
		}

		echo '<p class="wpls-actions">';

		if ( $connected ) {
			$this->render_action_button( 'wpls_oauth_disconnect', __( 'Disconnect', 'social-post-scheduler-for-linkedin' ) );
			$this->render_action_button( 'wpls_oauth_connect', __( 'Reconnect', 'social-post-scheduler-for-linkedin' ), 'button-primary' );
			$this->render_action_button( 'wpls_test_connection', __( 'Test connection', 'social-post-scheduler-for-linkedin' ) );
			$this->render_action_button( 'wpls_send_test_post', __( 'Send test post', 'social-post-scheduler-for-linkedin' ) );
		} else {
			$this->render_action_button( 'wpls_oauth_connect', __( 'Connect to LinkedIn', 'social-post-scheduler-for-linkedin' ), 'button-primary' );
		}

		echo '</p>';

		echo '<p class="description">';
		echo esc_html__( 'Add this exact URL as an authorised redirect URL in your LinkedIn app:', 'social-post-scheduler-for-linkedin' );
		echo ' <code class="wpls-redirect-uri">' . esc_html( OAuthController::redirect_uri() ) . '</code>';
		echo '</p>';

		if ( OAuthController::redirect_uri_is_unregisterable() ) {
			echo '<p class="notice notice-error wpls-inline-notice">';
			echo esc_html__( 'This site uses plain permalinks, so the callback URL above contains a query string. LinkedIn discards the query string from redirect URLs registered in the developer portal, so connecting will fail. Switch Settings → Permalinks to any option other than Plain, then reload this page.', 'social-post-scheduler-for-linkedin' );
			echo '</p>';
		}

		if ( ! Crypto::is_available() ) {
			echo '<p class="notice notice-warning wpls-inline-notice">';
			echo esc_html__( 'This server cannot provide authenticated encryption, so LinkedIn secrets are stored unencrypted. Ask your host to enable the OpenSSL extension, or define credentials in wp-config.php instead.', 'social-post-scheduler-for-linkedin' );
			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * Renders a nonce-protected admin-post form button.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action  Admin-post action name, also used as the nonce action.
	 * @param string $label   Button label.
	 * @param string $variant Extra button class.
	 * @return void
	 */
	private function render_action_button( $action, $label, $variant = 'button-secondary' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpls-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		wp_nonce_field( $action );
		echo '<button type="submit" class="button ' . esc_attr( $variant ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Renders the credentials fields.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_credentials_section() {
		$pinned = Options::credentials_are_pinned();

		echo '<h2>' . esc_html__( 'LinkedIn app', 'social-post-scheduler-for-linkedin' ) . '</h2>';

		if ( $pinned ) {
			echo '<p class="description">';
			echo esc_html__( 'Credentials are defined in wp-config.php and cannot be edited here.', 'social-post-scheduler-for-linkedin' );
			echo '</p>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->render_text_row(
			'wpls_client_id',
			__( 'Client ID', 'social-post-scheduler-for-linkedin' ),
			(string) Options::get( 'wpls_client_id' ),
			__( 'From the Auth tab of your LinkedIn developer app.', 'social-post-scheduler-for-linkedin' ),
			$pinned
		);

		echo '<tr><th scope="row"><label for="wpls_client_secret">' . esc_html__( 'Client secret', 'social-post-scheduler-for-linkedin' ) . '</label></th><td>';
		printf(
			'<input type="password" id="wpls_client_secret" name="wpls_client_secret" value="" class="regular-text" autocomplete="new-password"%s />',
			$pinned ? ' disabled="disabled"' : ''
		);
		echo '<p class="description">';

		if ( Options::secret_is_unreadable( 'wpls_client_secret' ) ) {
			echo '<strong>' . esc_html__( 'A client secret is stored but can no longer be decrypted. This normally means the authentication salts in wp-config.php changed, or the database was moved to a host with different salts. Enter the client secret again to repair it.', 'social-post-scheduler-for-linkedin' ) . '</strong>';
		} elseif ( '' !== (string) get_option( 'wpls_client_secret', '' ) ) {
			echo esc_html__( 'A client secret is stored. Leave this field blank to keep it, or enter a new one to replace it.', 'social-post-scheduler-for-linkedin' );
		} else {
			echo esc_html__( 'No client secret is stored yet.', 'social-post-scheduler-for-linkedin' );
		}

		echo '</p></td></tr>';

		$this->render_text_row(
			'wpls_author_urn',
			__( 'Organization URN', 'social-post-scheduler-for-linkedin' ),
			Options::author_urn(),
			__( 'For example <code>urn:li:organization:1234567</code>. A bare page ID is also accepted.', 'social-post-scheduler-for-linkedin' ),
			false,
			true
		);

		$this->render_text_row(
			'wpls_oauth_scopes',
			__( 'OAuth scopes', 'social-post-scheduler-for-linkedin' ),
			Options::scopes(),
			__( 'Space separated. Requesting a scope your LinkedIn app has not been approved for makes the whole authorisation fail.', 'social-post-scheduler-for-linkedin' )
		);

		$this->render_text_row(
			'wpls_linkedin_version',
			__( 'API version', 'social-post-scheduler-for-linkedin' ),
			Options::api_version(),
			__( 'Sent as the <code>LinkedIn-Version</code> header, in YYYYMM form. Move this forward when LinkedIn sunsets a version.', 'social-post-scheduler-for-linkedin' ),
			false,
			true
		);

		echo '</tbody></table>';
	}

	/**
	 * Renders the publishing behaviour fields.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_publishing_section() {
		echo '<h2>' . esc_html__( 'Publishing', 'social-post-scheduler-for-linkedin' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Post types', 'social-post-scheduler-for-linkedin' ) . '</th><td>';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Post types', 'social-post-scheduler-for-linkedin' ) . '</legend>';

		$enabled = Options::post_types();
		$types   = get_post_types( array( 'public' => true ), 'objects' );

		foreach ( $types as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}

			printf(
				'<label><input type="checkbox" name="wpls_post_types[]" value="%1$s"%2$s /> %3$s</label><br />',
				esc_attr( $type->name ),
				checked( in_array( $type->name, $enabled, true ), true, false ),
				esc_html( $type->labels->singular_name )
			);
		}

		echo '</fieldset></td></tr>';

		$this->render_checkbox_row(
			'wpls_auto_post_default',
			__( 'Enable by default', 'social-post-scheduler-for-linkedin' ),
			__( 'Send new posts to LinkedIn unless the author opts out.', 'social-post-scheduler-for-linkedin' ),
			Options::auto_post_default()
		);

		$this->render_checkbox_row(
			'wpls_allow_manual_publish',
			__( 'Allow manual publishing', 'social-post-scheduler-for-linkedin' ),
			__( 'Show a "Post now to LinkedIn" button on already-published posts.', 'social-post-scheduler-for-linkedin' ),
			Options::allow_manual_publish()
		);

		echo '<tr><th scope="row"><label for="wpls_default_template">' . esc_html__( 'Commentary template', 'social-post-scheduler-for-linkedin' ) . '</label></th><td>';
		printf(
			'<textarea id="wpls_default_template" name="wpls_default_template" rows="5" class="large-text code">%s</textarea>',
			esc_textarea( Options::template() )
		);
		echo '<p class="description">' . esc_html__( 'Available tokens: {{title}}, {{excerpt}}, {{url}}, {{site_name}}, {{author}}, {{date}}, {{categories}}, {{tags}}.', 'social-post-scheduler-for-linkedin' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="wpls_hashtag_limit">' . esc_html__( 'Hashtag limit', 'social-post-scheduler-for-linkedin' ) . '</label></th><td>';
		printf(
			'<input type="number" id="wpls_hashtag_limit" name="wpls_hashtag_limit" value="%d" min="0" max="10" class="small-text" />',
			(int) Options::hashtag_limit()
		);
		echo '<p class="description">' . esc_html__( 'Maximum hashtags appended to a post. Set to 0 to disable.', 'social-post-scheduler-for-linkedin' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
	}

	/**
	 * Renders the diagnostics fields.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_diagnostics_section() {
		echo '<h2>' . esc_html__( 'Diagnostics', 'social-post-scheduler-for-linkedin' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$levels  = array(
			'error'   => __( 'Errors only', 'social-post-scheduler-for-linkedin' ),
			'warning' => __( 'Warnings and errors', 'social-post-scheduler-for-linkedin' ),
			'info'    => __( 'Normal activity', 'social-post-scheduler-for-linkedin' ),
			'debug'   => __( 'Verbose', 'social-post-scheduler-for-linkedin' ),
		);
		$current = Options::logging_level();

		echo '<tr><th scope="row"><label for="wpls_logging_level">' . esc_html__( 'Logging level', 'social-post-scheduler-for-linkedin' ) . '</label></th><td>';
		echo '<select id="wpls_logging_level" name="wpls_logging_level">';

		foreach ( $levels as $value => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}

		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="wpls_log_retention_days">' . esc_html__( 'Log retention', 'social-post-scheduler-for-linkedin' ) . '</label></th><td>';
		printf(
			'<input type="number" id="wpls_log_retention_days" name="wpls_log_retention_days" value="%d" min="0" max="3650" class="small-text" /> %s',
			(int) Options::log_retention_days(),
			esc_html__( 'days', 'social-post-scheduler-for-linkedin' )
		);
		echo '<p class="description">' . esc_html__( 'Older log rows are deleted daily. Set to 0 to keep everything.', 'social-post-scheduler-for-linkedin' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Background queue', 'social-post-scheduler-for-linkedin' ) . '</th><td>';
		echo esc_html(
			RetryQueue::has_action_scheduler()
				? __( 'Action Scheduler is active and will run publish jobs.', 'social-post-scheduler-for-linkedin' )
				: __( 'WP-Cron will run publish jobs. Install Action Scheduler for more reliable background processing on busy sites.', 'social-post-scheduler-for-linkedin' )
		);

		if ( RetryQueue::wp_cron_is_disabled() ) {
			echo '<p class="notice notice-warning wpls-inline-notice">';
			echo esc_html__( 'This site defines DISABLE_WP_CRON, so WordPress will not run scheduled jobs by itself. Confirm that a system cron calls wp-cron.php regularly, otherwise posts will be queued but never sent to LinkedIn.', 'social-post-scheduler-for-linkedin' );
			echo '</p>';
		}

		echo '</td></tr>';

		echo '</tbody></table>';
	}

	/**
	 * Renders a single text input row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name        Option and field name.
	 * @param string $label       Field label.
	 * @param string $value       Current value.
	 * @param string $description Help text, may contain inline code tags.
	 * @param bool   $disabled    Whether the field is read-only.
	 * @param bool   $allow_html  Whether the description contains markup.
	 * @return void
	 */
	private function render_text_row( $name, $label, $value, $description = '', $disabled = false, $allow_html = false ) {
		echo '<tr><th scope="row"><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td>';

		printf(
			'<input type="text" id="%1$s" name="%1$s" value="%2$s" class="regular-text"%3$s />',
			esc_attr( $name ),
			esc_attr( $value ),
			$disabled ? ' disabled="disabled"' : ''
		);

		if ( '' !== $description ) {
			echo '<p class="description">';
			if ( $allow_html ) {
				echo wp_kses( $description, array( 'code' => array() ) );
			} else {
				echo esc_html( $description );
			}
			echo '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * Renders a single checkbox row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name    Option and field name.
	 * @param string $label   Row label.
	 * @param string $text    Checkbox caption.
	 * @param bool   $checked Whether the box is ticked.
	 * @return void
	 */
	private function render_checkbox_row( $name, $label, $text, $checked ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		printf(
			'<label><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s /> %3$s</label>',
			esc_attr( $name ),
			checked( (bool) $checked, true, false ),
			esc_html( $text )
		);
		echo '</td></tr>';
	}

	/**
	 * Prints any queued one-off notice.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_flash() {
		$flash = get_transient( $this->notice_key() );

		if ( is_array( $flash ) && ! empty( $flash['message'] ) ) {
			delete_transient( $this->notice_key() );

			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( 'success' === ( $flash['type'] ?? '' ) ? 'success' : 'error' ),
				esc_html( (string) $flash['message'] )
			);
		}

		$this->render_status_message();
	}

	/**
	 * Prints the notice matching a `wpls_message` query flag.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_status_message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag on a capability-gated screen; nothing is changed by it.
		$message = isset( $_GET['wpls_message'] ) ? sanitize_key( wp_unslash( $_GET['wpls_message'] ) ) : '';

		if ( '' === $message ) {
			return;
		}

		$messages = array(
			'connected'           => array( 'success', __( 'Connected to LinkedIn.', 'social-post-scheduler-for-linkedin' ) ),
			'disconnected'        => array( 'success', __( 'Disconnected from LinkedIn.', 'social-post-scheduler-for-linkedin' ) ),
			'denied'              => array( 'error', __( 'Authorisation was cancelled or declined on LinkedIn.', 'social-post-scheduler-for-linkedin' ) ),
			'invalid_state'       => array( 'error', __( 'The authorisation response could not be verified. Start the connection again.', 'social-post-scheduler-for-linkedin' ) ),
			'invalid_response'    => array( 'error', __( 'LinkedIn returned an incomplete authorisation response.', 'social-post-scheduler-for-linkedin' ) ),
			'exchange_failed'     => array( 'error', __( 'The authorisation code could not be exchanged for an access token. Check the Logs screen for detail.', 'social-post-scheduler-for-linkedin' ) ),
			'missing_credentials' => array( 'error', __( 'Save a client ID and client secret before connecting.', 'social-post-scheduler-for-linkedin' ) ),
		);

		if ( ! isset( $messages[ $message ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $message ][0] ),
			esc_html( $messages[ $message ][1] )
		);
	}

	/**
	 * Verifies capability and nonce for an admin-post action.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action Nonce action name.
	 * @return void
	 */
	private function authorize( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'social-post-scheduler-for-linkedin' ),
				esc_html__( 'Permission denied', 'social-post-scheduler-for-linkedin' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( $action );
	}

	/**
	 * Stores an error notice and returns to the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Error text.
	 * @return void
	 */
	private function fail_with( $message ) {
		set_transient(
			$this->notice_key(),
			array(
				'type'    => 'error',
				'message' => (string) $message,
			),
			MINUTE_IN_SECONDS
		);

		$this->redirect_back();
	}

	/**
	 * Returns the per-user transient key for one-off notices.
	 *
	 * @since 1.0.0
	 *
	 * @return string Transient key.
	 */
	private function notice_key() {
		return 'wpls_notice_' . get_current_user_id();
	}

	/**
	 * Redirects to the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function redirect_back() {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}

<?php
/**
 * Admin notices for connection health and action feedback.
 *
 * @package WPLS
 */

namespace WPLS\Admin;

use WPLS\Auth\TokenStore;
use WPLS\Storage\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces connection problems where an administrator will actually see them.
 *
 * @since 1.0.0
 */
class Notices {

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
	 * Registers the notice hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_filter( 'plugin_action_links_' . WPLS_PLUGIN_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Prints the applicable notices.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( SettingsPage::CAPABILITY ) ) {
			return;
		}

		$this->render_publish_result();

		$screen = get_current_screen();
		$id     = $screen ? (string) $screen->id : '';

		// Connection health belongs on the plugin's own screens and the dashboard.
		$relevant = 'dashboard' === $id || false !== strpos( $id, SettingsPage::SLUG ) || false !== strpos( $id, LogsPage::SLUG );

		if ( ! $relevant ) {
			return;
		}

		if ( ! $this->tokens->is_connected() ) {
			$this->notice(
				'warning',
				__( 'Social Post Scheduler for LinkedIn is not connected to LinkedIn yet, so scheduled posts will not be shared.', 'social-post-scheduler-for-linkedin' ),
				__( 'Open settings', 'social-post-scheduler-for-linkedin' )
			);

			return;
		}

		if ( '' === Options::author_urn() ) {
			$this->notice(
				'warning',
				__( 'No LinkedIn organization URN is configured, so posts cannot be published.', 'social-post-scheduler-for-linkedin' ),
				__( 'Set the organization', 'social-post-scheduler-for-linkedin' )
			);

			return;
		}

		if ( $this->tokens->is_expired() ) {
			$this->notice(
				'error',
				__( 'The LinkedIn access token has expired. Reconnect the site to resume publishing.', 'social-post-scheduler-for-linkedin' ),
				__( 'Reconnect', 'social-post-scheduler-for-linkedin' )
			);

			return;
		}

		if ( $this->tokens->needs_attention() && ! $this->tokens->can_refresh() ) {
			$this->notice(
				'warning',
				sprintf(
					/* translators: %s: human readable duration, e.g. "5 days". */
					__( 'The LinkedIn access token expires in %s and this app cannot refresh it automatically. Reconnect before then to avoid missed posts.', 'social-post-scheduler-for-linkedin' ),
					human_time_diff( time(), time() + max( 0, $this->tokens->seconds_remaining() ) )
				),
				__( 'Reconnect', 'social-post-scheduler-for-linkedin' )
			);
		}
	}

	/**
	 * Prints the outcome of a manual publish action.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_publish_result() {
		$key    = 'wpls_publish_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );

		$success = ! empty( $notice['success'] );
		$message = isset( $notice['message'] ) ? (string) $notice['message'] : '';

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $success ? 'success' : 'error' ),
			esc_html(
				'' !== $message
					? $message
					: ( $success
						? __( 'Published to LinkedIn.', 'social-post-scheduler-for-linkedin' )
						: __( 'The post could not be published to LinkedIn.', 'social-post-scheduler-for-linkedin' ) )
			)
		);
	}

	/**
	 * Adds a settings shortcut to the plugin row.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string> $links Existing action links.
	 * @return array<int, string> Links with the settings entry prepended.
	 */
	public function action_links( $links ) {
		if ( ! is_array( $links ) ) {
			$links = array();
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG ) ),
				esc_html__( 'Settings', 'social-post-scheduler-for-linkedin' )
			)
		);

		return $links;
	}

	/**
	 * Prints one notice with a link to the settings screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type       Notice type: `error`, `warning` or `success`.
	 * @param string $message    Notice text.
	 * @param string $link_label Label for the settings link.
	 * @return void
	 */
	private function notice( $type, $message, $link_label ) {
		printf(
			'<div class="notice notice-%1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
			esc_attr( $type ),
			esc_html( $message ),
			esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG ) ),
			esc_html( $link_label )
		);
	}
}

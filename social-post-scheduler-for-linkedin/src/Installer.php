<?php
/**
 * Activation, deactivation and multisite provisioning.
 *
 * @package WPLS
 */

namespace WPLS;

use WP_Site;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\Options;
use WPLS\Storage\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Prepares and tears down per-site infrastructure.
 *
 * @since 1.0.0
 */
final class Installer {

	/**
	 * Upper bound on the number of sites provisioned during network activation.
	 *
	 * Very large networks are provisioned lazily instead, on each site's first
	 * admin request, so activation cannot time out.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const NETWORK_BATCH_LIMIT = 200;

	/**
	 * Runs on plugin activation.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide Whether the plugin was network activated.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			$sites = get_sites(
				array(
					'number'   => self::NETWORK_BATCH_LIMIT,
					'fields'   => 'ids',
					'archived' => 0,
					'deleted'  => 0,
				)
			);

			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}

			return;
		}

		self::install_site();
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * Scheduled work is cleared, but no data is destroyed: removing history on
	 * deactivation would make a routine plugin update look like data loss.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $network_wide Whether the plugin was network deactivated.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		if ( $network_wide && is_multisite() ) {
			$sites = get_sites(
				array(
					'number' => self::NETWORK_BATCH_LIMIT,
					'fields' => 'ids',
				)
			);

			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_schedules();
				restore_current_blog();
			}

			return;
		}

		self::uninstall_schedules();
	}

	/**
	 * Provisions a newly created site on a network.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Site $site New site.
	 * @return void
	 */
	public static function on_new_site( $site ) {
		if ( ! $site instanceof WP_Site ) {
			return;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! is_plugin_active_for_network( WPLS_PLUGIN_BASENAME ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	/**
	 * Creates tables, seeds defaults and schedules maintenance for one site.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function install_site() {
		Schema::install();

		foreach ( Options::defaults() as $name => $value ) {
			// add_option() is a no-op when the option already exists.
			add_option( $name, $value, '', 'no' );
		}

		self::schedule_maintenance();
	}

	/**
	 * Ensures the daily maintenance job exists.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function schedule_maintenance() {
		if ( ! wp_next_scheduled( RetryQueue::PRUNE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', RetryQueue::PRUNE_HOOK );
		}
	}

	/**
	 * Clears the plugin's scheduled work for the current site.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function uninstall_schedules() {
		wp_clear_scheduled_hook( RetryQueue::PRUNE_HOOK );

		if ( RetryQueue::has_action_scheduler() ) {
			as_unschedule_all_actions( RetryQueue::HOOK );

			return;
		}

		$crons = _get_cron_array();

		if ( ! is_array( $crons ) ) {
			return;
		}

		/*
		 * Publish jobs carry their post id and attempt number as arguments, so
		 * there is no single signature to clear: walk the cron array and drop
		 * every event registered against the hook.
		 */
		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! isset( $hooks[ RetryQueue::HOOK ] ) || ! is_array( $hooks[ RetryQueue::HOOK ] ) ) {
				continue;
			}

			foreach ( $hooks[ RetryQueue::HOOK ] as $event ) {
				$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
				wp_unschedule_event( (int) $timestamp, RetryQueue::HOOK, $args );
			}
		}
	}
}

<?php
/**
 * Removes every trace of the plugin when it is deleted.
 *
 * @package WPLS
 */

/*
 * WP_UNINSTALL_PLUGIN is the guard WordPress documents for this file: it is
 * defined only when core is genuinely running an uninstall. ABSPATH is checked
 * as well so the file is inert if it is ever reached any other way.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Autoloader.php';

if ( ! defined( 'WPLS_PLUGIN_DIR' ) ) {
	define( 'WPLS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

WPLS\Autoloader::register();

/**
 * Deletes plugin data for the current site.
 *
 * @since 1.0.0
 *
 * @return void
 */
function wpls_uninstall_site() {
	global $wpdb;

	WPLS\Storage\Schema::drop();
	WPLS\Storage\Options::delete_all();

	wp_clear_scheduled_hook( WPLS\Scheduler\RetryQueue::PRUNE_HOOK );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( WPLS\Scheduler\RetryQueue::HOOK );
	}

	foreach ( WPLS\Storage\PostMeta::all_keys() as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	/*
	 * Transients are keyed per user or per post, so there is no single name to
	 * delete. Options and site meta are cleared directly; on installs with a
	 * persistent object cache the copies there expire on their own.
	 */
	$like         = $wpdb->esc_like( '_transient_wpls_' ) . '%';
	$like_timeout = $wpdb->esc_like( '_transient_timeout_wpls_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup at uninstall; there is no core API for deleting transients by prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like,
			$like_timeout
		)
	);
}

if ( is_multisite() ) {
	$wpls_sites = get_sites(
		array(
			'number' => 500,
			'fields' => 'ids',
		)
	);

	foreach ( $wpls_sites as $wpls_site_id ) {
		switch_to_blog( (int) $wpls_site_id );
		wpls_uninstall_site();
		restore_current_blog();
	}
} else {
	wpls_uninstall_site();
}

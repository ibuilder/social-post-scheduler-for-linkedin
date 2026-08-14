<?php
/**
 * Plugin container and bootstrap.
 *
 * @package WPLS
 */

namespace WPLS;

use WPLS\Admin\LogsPage;
use WPLS\Admin\MetaBox;
use WPLS\Admin\Notices;
use WPLS\Admin\SettingsPage;
use WPLS\Auth\OAuthController;
use WPLS\CLI\Commands;
use WPLS\Scheduler\Hooks;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\PostMeta;
use WPLS\Storage\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's components onto WordPress.
 *
 * @since 1.0.0
 */
final class Plugin {

	/**
	 * Whether boot() has already run.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Publish queue.
	 *
	 * @since 1.0.0
	 * @var RetryQueue|null
	 */
	private $queue = null;

	/**
	 * Registers every hook the plugin needs.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		add_action( 'plugins_loaded', array( $this, 'on_plugins_loaded' ) );
		add_action( 'init', array( $this, 'on_init' ) );

		if ( is_admin() ) {
			add_action( 'plugins_loaded', array( $this, 'register_admin' ), 11 );
			add_action( 'admin_init', array( $this, 'on_admin_init' ) );
		}

		if ( is_multisite() ) {
			add_action( 'wp_initialize_site', array( Installer::class, 'on_new_site' ), 20 );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Commands::register();
		}
	}

	/**
	 * Registers components that must exist for both front end and cron requests.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function on_plugins_loaded() {
		$this->queue = new RetryQueue();
		$this->queue->register();

		( new Hooks( $this->queue ) )->register();
		( new OAuthController() )->register();
	}

	/**
	 * Registers post meta once post types exist.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function on_init() {
		PostMeta::register();
	}

	/**
	 * Registers the admin surface and runs deferred migrations.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function on_admin_init() {
		/*
		 * Migrations run here rather than only on activation so that a site
		 * updated via WP-CLI, or provisioned lazily on a large network, still
		 * ends up with the current schema.
		 */
		Schema::maybe_install();
		Installer::schedule_maintenance();
	}

	/**
	 * Returns the shared publish queue.
	 *
	 * @since 1.0.0
	 *
	 * @return RetryQueue Queue instance.
	 */
	public function queue() {
		if ( ! $this->queue instanceof RetryQueue ) {
			$this->queue = new RetryQueue();
		}

		return $this->queue;
	}

	/**
	 * Registers the admin screens.
	 *
	 * Called from the constructor path on admin requests only, so the list table
	 * base class and other admin-only dependencies are guaranteed to exist.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_admin() {
		( new SettingsPage() )->register();
		( new LogsPage() )->register();
		( new MetaBox() )->register();
		( new Notices() )->register();
	}
}

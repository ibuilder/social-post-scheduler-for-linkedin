<?php
/**
 * Custom table schema management.
 *
 * @package WPLS
 */

namespace WPLS\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and migrates the plugin's log table.
 *
 * Logging volume on a busy editorial site is high enough that storing history
 * in options or post meta would bloat the autoloaded cache, so a dedicated
 * table is used and versioned independently of the plugin version.
 *
 * @since 1.0.0
 */
final class Schema {

	/**
	 * Current schema version.
	 *
	 * Bump this whenever the table definition below changes so existing sites
	 * run dbDelta again on the next admin request.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const DB_VERSION = '1.0.0';

	/**
	 * Unprefixed table name.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const TABLE = 'wpls_logs';

	/**
	 * Returns the fully prefixed log table name for the current site.
	 *
	 * @since 1.0.0
	 *
	 * @return string Table name.
	 */
	public static function table_name() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or migrates the log table when the stored version is stale.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( (string) Options::get( 'wpls_db_version' ) === self::DB_VERSION ) {
			return;
		}

		self::install();
	}

	/**
	 * Runs dbDelta against the table definition.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		/*
		 * dbDelta is whitespace sensitive: two spaces before each key
		 * definition and a single space around column types are required for
		 * it to diff the schema correctly.
		 */
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL auto_increment,
			post_id bigint(20) unsigned NOT NULL default 0,
			action varchar(50) NOT NULL default '',
			status varchar(20) NOT NULL default '',
			level varchar(10) NOT NULL default 'info',
			http_code smallint(5) unsigned default NULL,
			message text,
			context longtext,
			linkedin_urn varchar(255) default NULL,
			retry_count int(11) NOT NULL default 0,
			scheduled_at datetime default NULL,
			queued_at datetime default NULL,
			requested_at datetime default NULL,
			duration_ms int(10) unsigned default NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY status (status),
			KEY created_at (created_at),
			KEY post_status (post_id,status)
		) {$collate};";

		dbDelta( $sql );

		Options::set( 'wpls_db_version', self::DB_VERSION );
	}

	/**
	 * Drops the log table.
	 *
	 * Only called from the uninstall routine.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;

		$table = self::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table identifiers cannot be bound as placeholders and the name is built from $wpdb->prefix, not user input.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}
}

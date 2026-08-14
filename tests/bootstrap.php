<?php
/**
 * PHPUnit bootstrap: loads a real WordPress install and the plugin under test.
 *
 * Point WPLS_WP_ROOT at any WordPress installation that has the plugin active.
 * The bundled .wp-sandbox install is used by default.
 *
 * @package WPLS\Tests
 */

$wpls_root = getenv( 'WPLS_WP_ROOT' );

if ( ! $wpls_root ) {
	$wpls_root = dirname( __DIR__ ) . '/.wp-sandbox';
}

if ( ! file_exists( $wpls_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Could not find a WordPress install at {$wpls_root}.\n" );
	fwrite( STDERR, "Set WPLS_WP_ROOT to a WordPress root that has the plugin activated.\n" );
	exit( 1 );
}

// wp-load.php inspects these when running outside a web request.
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_NAME'] = 'localhost';

define( 'WP_USE_THEMES', false );

require_once $wpls_root . '/wp-load.php';

if ( ! class_exists( 'WPLS\\Plugin' ) ) {
	fwrite( STDERR, "The plugin is not active in {$wpls_root}.\n" );
	fwrite( STDERR, "Run: wp plugin activate social-post-scheduler-for-linkedin\n" );
	exit( 1 );
}

require_once __DIR__ . '/TestCase.php';

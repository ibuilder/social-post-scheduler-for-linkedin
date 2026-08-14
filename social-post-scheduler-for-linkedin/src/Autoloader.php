<?php
/**
 * PSR-4 style autoloader for the plugin's own classes.
 *
 * @package WPLS
 */

namespace WPLS;

defined( 'ABSPATH' ) || exit;

/**
 * Maps the WPLS namespace onto the plugin's src/ directory.
 *
 * A hand-rolled autoloader is used rather than Composer's so that the plugin
 * ships without a vendor directory and stays reviewable as plain source.
 *
 * @since 1.0.0
 */
final class Autoloader {

	/**
	 * Namespace prefix handled by this autoloader.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const PREFIX = 'WPLS\\';

	/**
	 * Registers the autoloader with SPL.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads the file backing a fully qualified class name.
	 *
	 * @since 1.0.0
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		$class_name = (string) $class_name;

		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );

		/*
		 * Reject anything that is not a plain sequence of PHP identifiers so a
		 * crafted class name can never be used to traverse outside src/.
		 */
		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $relative ) ) {
			return;
		}

		$path = WPLS_PLUGIN_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}

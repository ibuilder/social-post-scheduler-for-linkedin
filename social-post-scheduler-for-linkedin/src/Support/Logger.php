<?php
/**
 * Level-aware logging facade.
 *
 * @package WPLS
 */

namespace WPLS\Support;

use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Writes plugin activity to the log table, filtered by configured verbosity.
 *
 * Nothing is written to PHP's error log: on shared hosting that file is often
 * world readable, and API responses can echo back parts of a request.
 *
 * @since 1.0.0
 */
final class Logger {

	/**
	 * Severity ranking used to compare a message against the configured level.
	 *
	 * @since 1.0.0
	 * @var array<string, int>
	 */
	private const LEVELS = array(
		'error'   => 40,
		'warning' => 30,
		'info'    => 20,
		'debug'   => 10,
	);

	/**
	 * Records an error.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $message Human readable summary.
	 * @param array<string, mixed> $data    Additional row values.
	 * @return int Inserted row id, or 0 when suppressed.
	 */
	public static function error( $message, array $data = array() ) {
		return self::log( 'error', $message, $data );
	}

	/**
	 * Records a warning.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $message Human readable summary.
	 * @param array<string, mixed> $data    Additional row values.
	 * @return int Inserted row id, or 0 when suppressed.
	 */
	public static function warning( $message, array $data = array() ) {
		return self::log( 'warning', $message, $data );
	}

	/**
	 * Records an informational event.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $message Human readable summary.
	 * @param array<string, mixed> $data    Additional row values.
	 * @return int Inserted row id, or 0 when suppressed.
	 */
	public static function info( $message, array $data = array() ) {
		return self::log( 'info', $message, $data );
	}

	/**
	 * Records a debug event.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $message Human readable summary.
	 * @param array<string, mixed> $data    Additional row values.
	 * @return int Inserted row id, or 0 when suppressed.
	 */
	public static function debug( $message, array $data = array() ) {
		return self::log( 'debug', $message, $data );
	}

	/**
	 * Writes a row when the level meets the configured threshold.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $level   Severity name.
	 * @param string               $message Human readable summary.
	 * @param array<string, mixed> $data    Additional row values.
	 * @return int Inserted row id, or 0 when suppressed.
	 */
	public static function log( $level, $message, array $data = array() ) {
		$level = isset( self::LEVELS[ $level ] ) ? $level : 'info';

		if ( ! self::should_log( $level ) ) {
			return 0;
		}

		$data['level']   = $level;
		$data['message'] = (string) $message;

		if ( ! isset( $data['status'] ) ) {
			$data['status'] = 'error' === $level ? 'failed' : 'info';
		}

		/**
		 * Fires just before a log row is written.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $level   Severity name.
		 * @param string               $message Human readable summary.
		 * @param array<string, mixed> $data    Row values about to be stored.
		 */
		do_action( 'wpls_log', $level, (string) $message, $data );

		return LogRepository::insert( $data );
	}

	/**
	 * Determines whether a level passes the configured verbosity threshold.
	 *
	 * @since 1.0.0
	 *
	 * @param string $level Severity name.
	 * @return bool True when the message should be stored.
	 */
	public static function should_log( $level ) {
		$configured = Options::logging_level();

		$threshold = self::LEVELS[ $configured ] ?? self::LEVELS['info'];
		$candidate = self::LEVELS[ $level ] ?? self::LEVELS['info'];

		return $candidate >= $threshold;
	}
}

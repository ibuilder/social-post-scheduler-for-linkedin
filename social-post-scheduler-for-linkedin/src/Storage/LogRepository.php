<?php
/**
 * Persistence for publish attempt history.
 *
 * @package WPLS
 */

namespace WPLS\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes rows in the plugin's log table.
 *
 * All access goes through $wpdb->prepare(). The table is plugin-owned, so there
 * is no core API to use instead and no object-cache group that would stay
 * coherent across the cron and request contexts that write to it.
 *
 * @since 1.0.0
 */
final class LogRepository {

	/**
	 * Maximum number of characters of an API response body kept in a row.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	public const MAX_MESSAGE_LENGTH = 1000;

	/**
	 * Inserts a log row.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $data {
	 *     Row values. Unknown keys are ignored.
	 *
	 *     @type int    $post_id      Related post id.
	 *     @type string $action       Machine name of the attempted action.
	 *     @type string $status       Result status: success, failed, retrying, skipped.
	 *     @type string $level        Severity: error, warning, info, debug.
	 *     @type int    $http_code    HTTP status code, when a request was made.
	 *     @type string $message      Human readable summary.
	 *     @type array  $context      Additional structured detail.
	 *     @type string $linkedin_urn Created post URN on success.
	 *     @type int    $retry_count  Attempt number.
	 *     @type int    $duration_ms  Request duration.
	 * }
	 * @return int Inserted row id, or 0 on failure.
	 */
	public static function insert( array $data ) {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$row = array(
			'post_id'      => isset( $data['post_id'] ) ? (int) $data['post_id'] : 0,
			'action'       => substr( (string) ( $data['action'] ?? '' ), 0, 50 ),
			'status'       => substr( (string) ( $data['status'] ?? '' ), 0, 20 ),
			'level'        => substr( (string) ( $data['level'] ?? 'info' ), 0, 10 ),
			'http_code'    => isset( $data['http_code'] ) && $data['http_code'] ? (int) $data['http_code'] : null,
			'message'      => self::truncate_message( (string) ( $data['message'] ?? '' ) ),
			'context'      => self::encode_context( $data['context'] ?? null ),
			'linkedin_urn' => substr( (string) ( $data['linkedin_urn'] ?? '' ), 0, 255 ),
			'retry_count'  => isset( $data['retry_count'] ) ? (int) $data['retry_count'] : 0,
			'scheduled_at' => self::normalize_datetime( $data['scheduled_at'] ?? null ),
			'queued_at'    => self::normalize_datetime( $data['queued_at'] ?? null ),
			'requested_at' => self::normalize_datetime( $data['requested_at'] ?? null ),
			'duration_ms'  => isset( $data['duration_ms'] ) ? (int) $data['duration_ms'] : null,
			'created_at'   => $now,
		);

		$formats = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; $wpdb->insert escapes all values and there is no core API for it.
		$inserted = $wpdb->insert( Schema::table_name(), $row, $formats );

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Returns a page of log rows matching the given filters.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args {
	 *     Optional. Query arguments.
	 *
	 *     @type int    $post_id  Restrict to one post.
	 *     @type string $status   Restrict to one status.
	 *     @type string $search   Substring match against the message.
	 *     @type int    $per_page Rows per page. Default 25.
	 *     @type int    $page     One-based page number. Default 1.
	 *     @type string $orderby  Column to sort by. Default `created_at`.
	 *     @type string $order    `ASC` or `DESC`. Default `DESC`.
	 * }
	 * @return array<int, object> Log rows.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$per_page = max( 1, min( 200, (int) ( $args['per_page'] ?? 25 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		list( $where, $params ) = self::build_where( $args );

		$orderby = self::safe_orderby( $args['orderby'] ?? 'created_at' );
		$order   = 'ASC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? 'ASC' : 'DESC';
		$table   = Schema::table_name();

		$params[] = $per_page;
		$params[] = $offset;

		/*
		 * Every caller-supplied value is bound through prepare(), which is also
		 * given the replacements as a single array. The interpolated fragments
		 * are not caller input: $table is built from $wpdb->prefix, and $where,
		 * $orderby and $order are assembled in this class from allow-listed
		 * column names and fixed placeholder strings.
		 *
		 * This is a plugin-owned table, so there is no core API to use instead,
		 * and no object-cache group that would stay coherent between the web
		 * request and the cron worker that both write to it.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Justified immediately above.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", $params )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Counts log rows matching the given filters.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Same filters accepted by {@see LogRepository::query()}.
	 * @return int Row count.
	 */
	public static function count( array $args = array() ) {
		global $wpdb;

		list( $where, $params ) = self::build_where( $args );

		$table = Schema::table_name();

		/*
		 * $table is built from $wpdb->prefix and $where is assembled in this
		 * class from fixed placeholder strings; every caller value is bound
		 * through prepare(). See query() for why a direct call is used.
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Justified immediately above.
		if ( empty( $params ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $params )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Returns the most recent log row for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return object|null Log row, or null when the post has no history.
	 */
	public static function latest_for_post( $post_id ) {
		$rows = self::query(
			array(
				'post_id'  => (int) $post_id,
				'per_page' => 1,
				'page'     => 1,
			)
		);

		return $rows ? $rows[0] : null;
	}

	/**
	 * Returns post ids whose most recent attempt ended in failure.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Maximum number of ids to return.
	 * @return int[] Post ids.
	 */
	public static function failed_post_ids( $limit = 100 ) {
		global $wpdb;

		$limit = max( 1, min( 1000, (int) $limit ) );
		$table = Schema::table_name();

		/*
		 * Group by post and keep only those whose newest row is a failure, so a
		 * post that later succeeded is not resent.
		 */
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is derived from $wpdb->prefix, not user input.
		$sql = "SELECT l.post_id FROM {$table} l
			INNER JOIN (
				SELECT post_id, MAX(id) AS max_id FROM {$table} WHERE post_id > 0 GROUP BY post_id
			) newest ON newest.max_id = l.id
			WHERE l.status = 'failed'
			ORDER BY l.id DESC
			LIMIT %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Limit is bound through prepare(); plugin-owned table with no core API.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $limit ) );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Deletes every log row for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post id.
	 * @return int Number of rows removed.
	 */
	public static function delete_for_post( $post_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; $wpdb->delete escapes all values.
		$deleted = $wpdb->delete( Schema::table_name(), array( 'post_id' => (int) $post_id ), array( '%d' ) );

		return (int) $deleted;
	}

	/**
	 * Removes rows older than the retention window.
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Retention window in days. 0 disables pruning.
	 * @return int Number of rows removed.
	 */
	public static function prune( $days ) {
		global $wpdb;

		$days = (int) $days;

		if ( $days <= 0 ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$table  = Schema::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is derived from $wpdb->prefix, not user input.
		$sql = "DELETE FROM {$table} WHERE created_at < %s";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cutoff is bound through prepare(); plugin-owned table.
		$deleted = $wpdb->query( $wpdb->prepare( $sql, $cutoff ) );

		return (int) $deleted;
	}

	/**
	 * Removes every log row.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function truncate() {
		global $wpdb;

		$table = Schema::table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table is derived from $wpdb->prefix; plugin-owned table with no core API.
		$wpdb->query( "TRUNCATE TABLE {$table}" );
	}

	/**
	 * Builds the WHERE clause and bound parameters for a filter set.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args Filter arguments.
	 * @return array{0: string, 1: array<int, mixed>} Clause and parameters.
	 */
	private static function build_where( array $args ) {
		$clauses = array();
		$params  = array();

		if ( ! empty( $args['post_id'] ) ) {
			$clauses[] = 'post_id = %d';
			$params[]  = (int) $args['post_id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$clauses[] = 'status = %s';
			$params[]  = substr( (string) $args['status'], 0, 20 );
		}

		if ( ! empty( $args['search'] ) ) {
			global $wpdb;

			$clauses[] = 'message LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}

		$where = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';

		return array( $where, $params );
	}

	/**
	 * Validates a sort column against an allow-list.
	 *
	 * @since 1.0.0
	 *
	 * @param string $orderby Requested column.
	 * @return string Safe column name.
	 */
	private static function safe_orderby( $orderby ) {
		$allowed = array( 'id', 'post_id', 'status', 'http_code', 'retry_count', 'created_at' );
		$orderby = sanitize_key( (string) $orderby );

		return in_array( $orderby, $allowed, true ) ? $orderby : 'created_at';
	}

	/**
	 * Shortens an API message to the stored maximum.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Raw message.
	 * @return string Truncated message.
	 */
	private static function truncate_message( $message ) {
		$message = trim( (string) $message );

		if ( strlen( $message ) <= self::MAX_MESSAGE_LENGTH ) {
			return $message;
		}

		return substr( $message, 0, self::MAX_MESSAGE_LENGTH - 3 ) . '...';
	}

	/**
	 * Encodes structured context as JSON.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $context Context payload.
	 * @return string|null JSON string, or null when there is nothing to store.
	 */
	private static function encode_context( $context ) {
		if ( null === $context || array() === $context || '' === $context ) {
			return null;
		}

		$encoded = wp_json_encode( $context );

		if ( false === $encoded ) {
			return null;
		}

		return substr( $encoded, 0, 60000 );
	}

	/**
	 * Normalises a timestamp into a UTC MySQL datetime string.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Unix timestamp or datetime string.
	 * @return string|null Datetime string, or null when empty.
	 */
	private static function normalize_datetime( $value ) {
		if ( empty( $value ) ) {
			return null;
		}

		if ( is_numeric( $value ) ) {
			return gmdate( 'Y-m-d H:i:s', (int) $value );
		}

		$timestamp = strtotime( (string) $value );

		return false === $timestamp ? null : gmdate( 'Y-m-d H:i:s', $timestamp );
	}
}

<?php
/**
 * WP-CLI commands.
 *
 * @package WPLS
 */

namespace WPLS\CLI;

use WP_CLI;
use WPLS\Auth\TokenStore;
use WPLS\LinkedIn\Publisher;
use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\LogRepository;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;

defined( 'ABSPATH' ) || exit;

/**
 * Operational commands for running the plugin headlessly.
 *
 * @since 1.0.0
 */
class Commands {

	/**
	 * Registers the command namespace with WP-CLI.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		WP_CLI::add_command( 'wpls', __CLASS__ );
	}

	/**
	 * Verifies the stored LinkedIn credentials.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpls test-connection
	 *
	 * @subcommand test-connection
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function test_connection() {
		$result = ( new Publisher() )->test_connection();

		if ( $result['ok'] ) {
			WP_CLI::success( $result['message'] );

			return;
		}

		WP_CLI::error( $result['message'] );
	}

	/**
	 * Shows the current connection and queue state.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpls status
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function status() {
		$tokens    = new TokenStore();
		$remaining = $tokens->seconds_remaining();

		$rows = array(
			array(
				'key'   => 'connected',
				'value' => $tokens->is_connected() ? 'yes' : 'no',
			),
			array(
				'key'   => 'token_expires_in',
				'value' => $remaining < 0 ? 'unknown' : human_time_diff( time(), time() + max( 0, $remaining ) ),
			),
			array(
				'key'   => 'can_refresh',
				'value' => $tokens->can_refresh() ? 'yes' : 'no',
			),
			array(
				'key'   => 'scopes',
				'value' => $tokens->scope(),
			),
			array(
				'key'   => 'author_urn',
				'value' => Options::author_urn(),
			),
			array(
				'key'   => 'api_version',
				'value' => Options::api_version(),
			),
			array(
				'key'   => 'post_types',
				'value' => implode( ', ', Options::post_types() ),
			),
			array(
				'key'   => 'queue_backend',
				'value' => RetryQueue::has_action_scheduler() ? 'action-scheduler' : 'wp-cron',
			),
			array(
				'key'   => 'wp_cron_spawning',
				'value' => RetryQueue::wp_cron_is_disabled() ? 'DISABLED (needs a system cron)' : 'enabled',
			),
			array(
				'key'   => 'failed_posts',
				'value' => (string) count( LogRepository::failed_post_ids( 1000 ) ),
			),
		);

		WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Publishes one post to LinkedIn immediately.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : The WordPress post ID to publish.
	 *
	 * [--force]
	 * : Publish again even when the post already has a LinkedIn URN.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpls publish 42
	 *     wp wpls publish 42 --force
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function publish( $args, $assoc_args ) {
		$post_id = isset( $args[0] ) ? absint( $args[0] ) : 0;

		if ( $post_id <= 0 ) {
			WP_CLI::error( 'A valid post ID is required.' );
		}

		$force  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$result = ( new Publisher() )->publish( $post_id, $force );

		if ( $result->is_success() ) {
			WP_CLI::success( sprintf( 'Published as %s', $result->urn() ) );

			return;
		}

		if ( $result->is_skipped() ) {
			WP_CLI::warning( $result->message() );

			return;
		}

		WP_CLI::error( $result->message() );
	}

	/**
	 * Re-queues every post whose latest attempt failed.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of posts to re-queue.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--dry-run]
	 * : List the affected posts without queueing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpls resend-failures
	 *     wp wpls resend-failures --limit=25 --dry-run
	 *
	 * @subcommand resend-failures
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function resend_failures( $args, $assoc_args ) {
		$limit   = absint( WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 100 ) );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );

		$ids = LogRepository::failed_post_ids( $limit > 0 ? $limit : 100 );

		if ( empty( $ids ) ) {
			WP_CLI::success( 'No failed posts to resend.' );

			return;
		}

		if ( $dry_run ) {
			WP_CLI::log( sprintf( 'Would re-queue %d post(s): %s', count( $ids ), implode( ', ', $ids ) ) );

			return;
		}

		$queue = new RetryQueue();
		$count = 0;

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			delete_post_meta( $post_id, PostMeta::URN );

			if ( $queue->requeue( $post_id ) ) {
				++$count;
			}
		}

		WP_CLI::success( sprintf( 'Re-queued %d post(s).', $count ) );
	}

	/**
	 * Deletes log rows older than the configured retention window.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<number>]
	 * : Override the configured retention window.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpls prune-logs
	 *     wp wpls prune-logs --days=7
	 *
	 * @subcommand prune-logs
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function prune_logs( $args, $assoc_args ) {
		$days    = WP_CLI\Utils\get_flag_value( $assoc_args, 'days', null );
		$days    = null === $days ? Options::log_retention_days() : absint( $days );
		$removed = LogRepository::prune( $days );

		WP_CLI::success( sprintf( 'Deleted %d log row(s).', $removed ) );
	}
}

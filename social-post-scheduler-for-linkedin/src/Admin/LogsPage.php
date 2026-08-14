<?php
/**
 * Logs and diagnostics screen.
 *
 * @package WPLS
 */

namespace WPLS\Admin;

use WPLS\Scheduler\RetryQueue;
use WPLS\Storage\LogRepository;
use WPLS\Storage\PostMeta;
use WPLS\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Lists publish attempts and offers recovery actions.
 *
 * @since 1.0.0
 */
class LogsPage {

	/**
	 * Menu slug for the logs screen.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const SLUG = 'wpls-logs';

	/**
	 * Capability required to view logs.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Rows shown per page.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const PER_PAGE = 25;

	/**
	 * Registers the screen's hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_wpls_resend', array( $this, 'handle_resend' ) );
		add_action( 'admin_post_wpls_clear_logs', array( $this, 'handle_clear_logs' ) );
	}

	/**
	 * Adds the logs submenu entry.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			SettingsPage::SLUG,
			__( 'LinkedIn Scheduler Logs', 'social-post-scheduler-for-linkedin' ),
			__( 'Logs', 'social-post-scheduler-for-linkedin' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Renders the logs screen.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'social-post-scheduler-for-linkedin' ) );
		}

		$filters = $this->current_filters();

		$args = array(
			'status'   => $filters['status'],
			'search'   => $filters['search'],
			'post_id'  => $filters['post_id'],
			'page'     => $filters['paged'],
			'per_page' => self::PER_PAGE,
		);

		$rows  = LogRepository::query( $args );
		$total = LogRepository::count( $args );

		echo '<div class="wrap wpls-wrap">';
		echo '<h1>' . esc_html__( 'LinkedIn Scheduler Logs', 'social-post-scheduler-for-linkedin' ) . '</h1>';

		$this->render_flash();
		$this->render_toolbar( $filters );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wpls_resend" />';
		wp_nonce_field( 'wpls_resend' );

		$this->render_bulk_actions();
		$this->render_table( $rows );
		$this->render_pagination( $total, $filters );

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Reads and validates the current filter state from the query string.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed> Filter values.
	 */
	private function current_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters on a capability-gated screen; no state is changed.
		$status  = isset( $_GET['wpls_status'] ) ? sanitize_key( wp_unslash( $_GET['wpls_status'] ) ) : '';
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$post_id = isset( $_GET['wpls_post'] ) ? absint( wp_unslash( $_GET['wpls_post'] ) ) : 0;
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $status, array( 'success', 'failed', 'retrying', 'queued', 'skipped', 'info' ), true ) ) {
			$status = '';
		}

		return array(
			'status'  => $status,
			'search'  => $search,
			'post_id' => $post_id,
			'paged'   => $paged,
		);
	}

	/**
	 * Renders the filter form and maintenance actions.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $filters Current filter values.
	 * @return void
	 */
	private function render_toolbar( array $filters ) {
		$statuses = array(
			''         => __( 'All statuses', 'social-post-scheduler-for-linkedin' ),
			'success'  => __( 'Success', 'social-post-scheduler-for-linkedin' ),
			'failed'   => __( 'Failed', 'social-post-scheduler-for-linkedin' ),
			'retrying' => __( 'Retrying', 'social-post-scheduler-for-linkedin' ),
			'queued'   => __( 'Queued', 'social-post-scheduler-for-linkedin' ),
			'skipped'  => __( 'Skipped', 'social-post-scheduler-for-linkedin' ),
			'info'     => __( 'Info', 'social-post-scheduler-for-linkedin' ),
		);

		echo '<div class="wpls-toolbar">';

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="wpls-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';

		echo '<label class="screen-reader-text" for="wpls_status">' . esc_html__( 'Filter by status', 'social-post-scheduler-for-linkedin' ) . '</label>';
		echo '<select id="wpls_status" name="wpls_status">';

		foreach ( $statuses as $value => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $filters['status'], $value, false ),
				esc_html( $label )
			);
		}

		echo '</select> ';

		printf(
			'<label class="screen-reader-text" for="wpls_search">%1$s</label><input type="search" id="wpls_search" name="s" value="%2$s" placeholder="%3$s" />',
			esc_html__( 'Search log messages', 'social-post-scheduler-for-linkedin' ),
			esc_attr( (string) $filters['search'] ),
			esc_attr__( 'Search messages', 'social-post-scheduler-for-linkedin' )
		);

		echo ' <button type="submit" class="button">' . esc_html__( 'Filter', 'social-post-scheduler-for-linkedin' ) . '</button>';
		echo '</form>';

		echo '<div class="wpls-maintenance">';
		$this->render_action_button( 'wpls_resend', __( 'Resend all failed', 'social-post-scheduler-for-linkedin' ), array( 'wpls_scope' => 'failed' ) );
		$this->render_action_button( 'wpls_clear_logs', __( 'Clear all logs', 'social-post-scheduler-for-linkedin' ) );
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Renders a standalone nonce-protected action button.
	 *
	 * @since 1.0.0
	 *
	 * @param string                $action Admin-post action name.
	 * @param string                $label  Button label.
	 * @param array<string, string> $fields Extra hidden fields.
	 * @return void
	 */
	private function render_action_button( $action, $label, array $fields = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wpls-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';

		foreach ( $fields as $name => $value ) {
			printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( $value ) );
		}

		wp_nonce_field( $action );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Renders the bulk action selector.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_bulk_actions() {
		echo '<div class="tablenav top"><div class="alignleft actions bulkactions">';
		echo '<label class="screen-reader-text" for="wpls_bulk">' . esc_html__( 'Bulk action', 'social-post-scheduler-for-linkedin' ) . '</label>';
		echo '<select id="wpls_bulk" name="wpls_scope">';
		echo '<option value="selected">' . esc_html__( 'Resend selected', 'social-post-scheduler-for-linkedin' ) . '</option>';
		echo '</select> ';
		echo '<button type="submit" class="button action">' . esc_html__( 'Apply', 'social-post-scheduler-for-linkedin' ) . '</button>';
		echo '</div></div>';
	}

	/**
	 * Renders the log table.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, object> $rows Log rows.
	 * @return void
	 */
	private function render_table( array $rows ) {
		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<td class="manage-column check-column"><span class="screen-reader-text">' . esc_html__( 'Select', 'social-post-scheduler-for-linkedin' ) . '</span></td>';
		echo '<th scope="col">' . esc_html__( 'When', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Post', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Action', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'HTTP', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Try', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Detail', 'social-post-scheduler-for-linkedin' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $rows ) ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No log entries yet.', 'social-post-scheduler-for-linkedin' ) . '</td></tr>';
		}

		foreach ( $rows as $row ) {
			$post_id = (int) $row->post_id;

			echo '<tr>';

			echo '<th scope="row" class="check-column">';
			if ( $post_id > 0 ) {
				printf(
					'<label class="screen-reader-text" for="wpls-row-%1$d">%2$s</label><input type="checkbox" id="wpls-row-%1$d" name="wpls_post_ids[]" value="%1$d" />',
					(int) $row->id,
					esc_html__( 'Select this entry', 'social-post-scheduler-for-linkedin' )
				);
				// The checkbox carries the post id, not the row id, so resends deduplicate naturally.
				printf(
					'<input type="hidden" name="wpls_row_post_%1$s" value="%2$s" />',
					esc_attr( (string) (int) $row->id ),
					esc_attr( (string) $post_id )
				);
			}
			echo '</th>';

			echo '<td>' . esc_html( $this->format_datetime( (string) $row->created_at ) ) . '</td>';

			echo '<td>';
			if ( $post_id > 0 ) {
				$title = get_the_title( $post_id );
				$link  = get_edit_post_link( $post_id );

				if ( $link ) {
					printf(
						'<a href="%1$s">%2$s</a>',
						esc_url( $link ),
						esc_html( '' !== $title ? $title : sprintf( '#%d', $post_id ) )
					);
				} else {
					echo esc_html( '' !== $title ? $title : sprintf( '#%d', $post_id ) );
				}
			} else {
				echo '&mdash;';
			}
			echo '</td>';

			echo '<td>' . esc_html( (string) $row->action ) . '</td>';
			echo '<td><span class="wpls-badge wpls-badge-' . esc_attr( (string) $row->status ) . '">' . esc_html( (string) $row->status ) . '</span></td>';
			echo '<td>' . esc_html( $row->http_code ? (string) $row->http_code : '—' ) . '</td>';
			echo '<td>' . esc_html( (string) (int) $row->retry_count ) . '</td>';

			echo '<td>';
			echo esc_html( (string) $row->message );

			if ( ! empty( $row->linkedin_urn ) ) {
				echo '<br /><code class="wpls-urn">' . esc_html( (string) $row->linkedin_urn ) . '</code>';
			}
			echo '</td>';

			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Renders pagination links.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $total   Total matching rows.
	 * @param array<string, mixed> $filters Current filter values.
	 * @return void
	 */
	private function render_pagination( $total, array $filters ) {
		$pages = (int) ceil( $total / self::PER_PAGE );

		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => (int) $filters['paged'],
				'total'     => $pages,
				'type'      => 'array',
				'prev_text' => __( '&laquo; Previous', 'social-post-scheduler-for-linkedin' ),
				'next_text' => __( 'Next &raquo;', 'social-post-scheduler-for-linkedin' ),
			)
		);

		if ( ! is_array( $links ) ) {
			return;
		}

		echo '<div class="tablenav bottom"><div class="tablenav-pages">';
		printf(
			'<span class="displaying-num">%s</span> ',
			esc_html(
				sprintf(
					/* translators: %s: number of log entries. */
					_n( '%s entry', '%s entries', $total, 'social-post-scheduler-for-linkedin' ),
					number_format_i18n( $total )
				)
			)
		);

		echo '<span class="pagination-links">';
		foreach ( $links as $link ) {
			echo wp_kses(
				$link,
				array(
					'a'    => array(
						'href'  => array(),
						'class' => array(),
					),
					'span' => array( 'class' => array() ),
				)
			);
		}
		echo '</span></div></div>';
	}

	/**
	 * Re-queues failed posts.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_resend() {
		$this->require_capability();
		check_admin_referer( 'wpls_resend' );

		$scope = isset( $_POST['wpls_scope'] ) ? sanitize_key( wp_unslash( $_POST['wpls_scope'] ) ) : 'selected';
		$queue = new RetryQueue();
		$ids   = array();

		if ( 'failed' === $scope ) {
			$ids = LogRepository::failed_post_ids( 200 );
		} elseif ( isset( $_POST['wpls_post_ids'] ) && is_array( $_POST['wpls_post_ids'] ) ) {
			$row_ids = array_map( 'absint', wp_unslash( $_POST['wpls_post_ids'] ) );

			foreach ( $row_ids as $row_id ) {
				$key = 'wpls_row_post_' . $row_id;

				if ( isset( $_POST[ $key ] ) ) {
					$ids[] = absint( wp_unslash( $_POST[ $key ] ) );
				}
			}
		}

		$ids   = array_values( array_unique( array_filter( $ids ) ) );
		$count = 0;

		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}

			// A resend is an explicit instruction, so clear the previous URN.
			delete_post_meta( $post_id, PostMeta::URN );

			if ( $queue->requeue( $post_id ) ) {
				++$count;
			}
		}

		Logger::info(
			sprintf(
				/* translators: %d: number of posts re-queued. */
				__( 'Re-queued %d post(s) for LinkedIn publishing.', 'social-post-scheduler-for-linkedin' ),
				$count
			),
			array(
				'action' => 'resend',
				'status' => 'info',
			)
		);

		$this->finish(
			sprintf(
				/* translators: %d: number of posts re-queued. */
				_n( '%d post was re-queued.', '%d posts were re-queued.', $count, 'social-post-scheduler-for-linkedin' ),
				$count
			)
		);
	}

	/**
	 * Deletes every log row.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_clear_logs() {
		$this->require_capability();
		check_admin_referer( 'wpls_clear_logs' );

		LogRepository::truncate();

		$this->finish( __( 'All log entries were deleted.', 'social-post-scheduler-for-linkedin' ) );
	}

	/**
	 * Stops the request unless the current user may manage the plugin.
	 *
	 * Callers pair this with their own inline check_admin_referer() call so the
	 * nonce verification stays visible in the handler it protects.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You do not have permission to perform this action.', 'social-post-scheduler-for-linkedin' ),
				esc_html__( 'Permission denied', 'social-post-scheduler-for-linkedin' ),
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * Stores a notice and returns to the logs screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Notice text.
	 * @return void
	 */
	private function finish( $message ) {
		set_transient(
			'wpls_logs_notice_' . get_current_user_id(),
			(string) $message,
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Prints a queued one-off notice.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	private function render_flash() {
		$key     = 'wpls_logs_notice_' . get_current_user_id();
		$message = get_transient( $key );

		if ( ! is_string( $message ) || '' === $message ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * Formats a stored UTC datetime in the site's timezone.
	 *
	 * @since 1.0.0
	 *
	 * @param string $datetime UTC datetime string.
	 * @return string Localised datetime.
	 */
	private function format_datetime( $datetime ) {
		$timestamp = strtotime( $datetime . ' UTC' );

		if ( false === $timestamp ) {
			return $datetime;
		}

		return (string) wp_date(
			sprintf( '%s %s', (string) get_option( 'date_format' ), (string) get_option( 'time_format' ) ),
			$timestamp
		);
	}
}

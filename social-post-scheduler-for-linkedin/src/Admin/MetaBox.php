<?php
/**
 * Per-post LinkedIn controls on the editor screen.
 *
 * @package WPLS
 */

namespace WPLS\Admin;

use WP_Post;
use WPLS\LinkedIn\Publisher;
use WPLS\Scheduler\Hooks;
use WPLS\Storage\Options;
use WPLS\Storage\PostMeta;
use WPLS\Support\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the LinkedIn meta box and saves its fields.
 *
 * @since 1.0.0
 */
class MetaBox {

	/**
	 * Meta box id.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const BOX_ID = 'wpls_linkedin';

	/**
	 * Nonce action used when saving the meta box.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const NONCE_ACTION = 'wpls_save_meta';

	/**
	 * Nonce field name used when saving the meta box.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private const NONCE_NAME = 'wpls_meta_nonce';

	/**
	 * Registers the meta box hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );
		add_action( 'admin_post_wpls_publish_now', array( $this, 'handle_publish_now' ) );
	}

	/**
	 * Registers the meta box on every supported post type.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function add_meta_box() {
		foreach ( Options::post_types() as $post_type ) {
			add_meta_box(
				self::BOX_ID,
				__( 'LinkedIn', 'social-post-scheduler-for-linkedin' ),
				array( $this, 'render' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	/**
	 * Renders the meta box.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being edited.
	 * @return void
	 */
	public function render( $post ) {
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$enabled = ( new Hooks() )->is_enabled_for_post( $post );
		$urn     = (string) get_post_meta( $post->ID, PostMeta::URN, true );
		$status  = (string) get_post_meta( $post->ID, PostMeta::LAST_STATUS, true );
		$error   = (string) get_post_meta( $post->ID, PostMeta::LAST_ERROR, true );

		echo '<p><label><input type="checkbox" name="wpls_enabled" value="1"' . checked( $enabled, true, false ) . ' /> ';
		echo esc_html__( 'Post to LinkedIn when published', 'social-post-scheduler-for-linkedin' );
		echo '</label></p>';

		echo '<p><label for="wpls_custom_caption"><strong>' . esc_html__( 'Override commentary', 'social-post-scheduler-for-linkedin' ) . '</strong></label>';
		printf(
			'<textarea id="wpls_custom_caption" name="wpls_custom_caption" rows="4" class="widefat" maxlength="%1$d" placeholder="%2$s">%3$s</textarea>',
			(int) Sanitizer::MAX_COMMENTARY_LENGTH,
			esc_attr__( 'Leave blank to use the site template.', 'social-post-scheduler-for-linkedin' ),
			esc_textarea( (string) get_post_meta( $post->ID, PostMeta::CAPTION, true ) )
		);
		echo '</p>';

		echo '<p><label><input type="checkbox" name="wpls_use_excerpt" value="1"' . checked( (bool) get_post_meta( $post->ID, PostMeta::USE_EXCERPT, true ), true, false ) . ' /> ';
		echo esc_html__( 'Prefer the post excerpt over a generated summary', 'social-post-scheduler-for-linkedin' );
		echo '</label></p>';

		echo '<p><label for="wpls_hashtags"><strong>' . esc_html__( 'Hashtags', 'social-post-scheduler-for-linkedin' ) . '</strong></label>';
		printf(
			'<input type="text" id="wpls_hashtags" name="wpls_hashtags" class="widefat" value="%1$s" placeholder="%2$s" />',
			esc_attr( (string) get_post_meta( $post->ID, PostMeta::HASHTAGS, true ) ),
			esc_attr__( 'marketing, WordPress', 'social-post-scheduler-for-linkedin' )
		);
		printf(
			'<span class="description">%s</span>',
			esc_html(
				sprintf(
					/* translators: %d: maximum number of hashtags. */
					_n( 'Up to %d hashtag is appended.', 'Up to %d hashtags are appended.', Options::hashtag_limit(), 'social-post-scheduler-for-linkedin' ),
					(int) Options::hashtag_limit()
				)
			)
		);
		echo '</p>';

		echo '<hr />';
		echo '<p><strong>' . esc_html__( 'Last result', 'social-post-scheduler-for-linkedin' ) . '</strong><br />';

		if ( '' === $status ) {
			echo esc_html__( 'Not sent yet.', 'social-post-scheduler-for-linkedin' );
		} else {
			echo esc_html( $this->status_label( $status ) );
		}

		if ( '' !== $urn ) {
			echo '<br /><code class="wpls-urn">' . esc_html( $urn ) . '</code>';
		}

		if ( '' !== $error ) {
			echo '<br /><span class="wpls-error">' . esc_html( $error ) . '</span>';
		}

		echo '</p>';

		$this->render_publish_now( $post );
	}

	/**
	 * Renders the manual publish action for already-published posts.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being edited.
	 * @return void
	 */
	private function render_publish_now( WP_Post $post ) {
		if ( ! Options::allow_manual_publish() || 'publish' !== $post->post_status ) {
			return;
		}

		if ( ! current_user_can( 'publish_post', $post->ID ) ) {
			return;
		}

		$urn = (string) get_post_meta( $post->ID, PostMeta::URN, true );

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'wpls_publish_now',
					'post_id' => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'wpls_publish_now_' . $post->ID
		);

		printf(
			'<p><a href="%1$s" class="button">%2$s</a></p>',
			esc_url( $url ),
			esc_html(
				'' === $urn
					? __( 'Post now to LinkedIn', 'social-post-scheduler-for-linkedin' )
					: __( 'Post to LinkedIn again', 'social-post-scheduler-for-linkedin' )
			)
		);

		if ( '' !== $urn ) {
			echo '<p class="description">' . esc_html__( 'This post has already been shared. Sending it again creates a second LinkedIn post.', 'social-post-scheduler-for-linkedin' ) . '</p>';
		}
	}

	/**
	 * Saves the meta box fields.
	 *
	 * @since 1.0.0
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post being saved.
	 * @return void
	 */
	public function save( $post_id, $post = null ) {
		$post_id = (int) $post_id;

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( $post instanceof WP_Post && ! in_array( $post->post_type, Options::post_types(), true ) ) {
			return;
		}

		// Absent nonce means this save came from somewhere without the meta box.
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		update_post_meta( $post_id, PostMeta::ENABLED, isset( $_POST['wpls_enabled'] ) ? '1' : '' );
		update_post_meta( $post_id, PostMeta::USE_EXCERPT, isset( $_POST['wpls_use_excerpt'] ) ? '1' : '' );

		$caption = isset( $_POST['wpls_custom_caption'] )
			? sanitize_textarea_field( wp_unslash( $_POST['wpls_custom_caption'] ) )
			: '';

		update_post_meta(
			$post_id,
			PostMeta::CAPTION,
			Sanitizer::truncate( Sanitizer::multiline_text( $caption ), Sanitizer::MAX_COMMENTARY_LENGTH )
		);

		$hashtags = isset( $_POST['wpls_hashtags'] )
			? sanitize_text_field( wp_unslash( $_POST['wpls_hashtags'] ) )
			: '';

		update_post_meta( $post_id, PostMeta::HASHTAGS, implode( ', ', Sanitizer::hashtags( $hashtags, 10 ) ) );
	}

	/**
	 * Handles the manual "post now" action.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function handle_publish_now() {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;

		check_admin_referer( 'wpls_publish_now_' . $post_id );

		if ( ! Options::allow_manual_publish() ) {
			wp_die(
				esc_html__( 'Manual publishing is disabled in the LinkedIn Scheduler settings.', 'social-post-scheduler-for-linkedin' ),
				esc_html__( 'Action unavailable', 'social-post-scheduler-for-linkedin' ),
				array( 'response' => 403 )
			);
		}

		if ( ! $post_id || ! current_user_can( 'publish_post', $post_id ) ) {
			wp_die(
				esc_html__( 'You do not have permission to publish this post to LinkedIn.', 'social-post-scheduler-for-linkedin' ),
				esc_html__( 'Permission denied', 'social-post-scheduler-for-linkedin' ),
				array( 'response' => 403 )
			);
		}

		$result = ( new Publisher() )->publish( $post_id, true );

		/*
		 * The outcome is stashed in a per-user transient rather than passed back
		 * through the URL. Reflecting it would let a crafted link show an
		 * administrator an arbitrary success or failure message.
		 */
		set_transient(
			'wpls_publish_notice_' . get_current_user_id(),
			array(
				'success' => $result->is_success(),
				'message' => Sanitizer::truncate( $result->message(), 200 ),
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( get_edit_post_link( $post_id, 'raw' ) );
		exit;
	}

	/**
	 * Converts a stored status slug into a readable label.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status slug.
	 * @return string Translated label.
	 */
	private function status_label( $status ) {
		$labels = array(
			'queued'   => __( 'Queued', 'social-post-scheduler-for-linkedin' ),
			'retrying' => __( 'Retrying after a temporary failure', 'social-post-scheduler-for-linkedin' ),
			'success'  => __( 'Published', 'social-post-scheduler-for-linkedin' ),
			'failed'   => __( 'Failed', 'social-post-scheduler-for-linkedin' ),
			'skipped'  => __( 'Skipped', 'social-post-scheduler-for-linkedin' ),
		);

		return $labels[ $status ] ?? $status;
	}
}

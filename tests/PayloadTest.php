<?php
/**
 * Commentary and payload construction.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\LinkedIn\PostBuilder;
use WPLS\Storage\PostMeta;
use WPLS\Support\Sanitizer;

/**
 * Covers template rendering and the Posts API request body.
 */
class PayloadTest extends TestCase {

	/**
	 * The default template renders title, excerpt and permalink.
	 *
	 * @return void
	 */
	public function test_default_template_renders_title_excerpt_and_url() {
		$post = $this->make_post( array( 'post_excerpt' => 'A short summary.' ) );
		update_post_meta( $post->ID, PostMeta::USE_EXCERPT, '1' );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertStringContainsString( 'A worked example of background publishing', $text );
		$this->assertStringContainsString( 'A short summary.', $text );
		$this->assertStringContainsString( get_permalink( $post ), $text );
	}

	/**
	 * Markup and entities never reach LinkedIn.
	 *
	 * @return void
	 */
	public function test_markup_and_entities_are_flattened() {
		$post = $this->make_post(
			array(
				'post_title'   => 'Caching &amp; queues',
				'post_excerpt' => '<strong>Bold</strong> &mdash; and &quot;quoted&quot;.',
			)
		);
		update_post_meta( $post->ID, PostMeta::USE_EXCERPT, '1' );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertStringContainsString( 'Caching & queues', $text );
		$this->assertStringNotContainsString( '<strong>', $text );
		$this->assertStringNotContainsString( '&amp;', $text );
		$this->assertStringNotContainsString( '&quot;', $text );
	}

	/**
	 * A per-post override replaces the template entirely.
	 *
	 * @return void
	 */
	public function test_custom_caption_overrides_the_template() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::CAPTION, 'Hand written commentary.' );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertStringContainsString( 'Hand written commentary.', $text );
		$this->assertStringNotContainsString( 'Read more:', $text );
	}

	/**
	 * Hashtags are appended, capped and never duplicated.
	 *
	 * @return void
	 */
	public function test_hashtags_are_appended_within_the_limit() {
		update_option( 'wpls_hashtag_limit', 2 );

		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::HASHTAGS, 'WordPress, Queues, Extra' );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertStringContainsString( '#WordPress', $text );
		$this->assertStringContainsString( '#Queues', $text );
		$this->assertStringNotContainsString( '#Extra', $text );
	}

	/**
	 * A hashtag already present in the commentary is not repeated.
	 *
	 * @return void
	 */
	public function test_hashtag_already_in_the_text_is_not_repeated() {
		$post = $this->make_post();
		update_post_meta( $post->ID, PostMeta::CAPTION, 'Already mentions #WordPress inline.' );
		update_post_meta( $post->ID, PostMeta::HASHTAGS, 'WordPress' );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertSame( 1, substr_count( strtolower( $text ), '#wordpress' ) );
	}

	/**
	 * Commentary is capped at LinkedIn's documented limit.
	 *
	 * @return void
	 */
	public function test_commentary_is_capped_at_the_api_limit() {
		$post = $this->make_post( array( 'post_content' => str_repeat( 'word ', 5000 ) ) );
		update_post_meta( $post->ID, PostMeta::CAPTION, str_repeat( 'x', 6000 ) );

		$text = ( new PostBuilder() )->build_text( $post );

		$this->assertLessThanOrEqual( Sanitizer::MAX_COMMENTARY_LENGTH, mb_strlen( $text ) );
	}

	/**
	 * The link payload matches the Posts API article schema.
	 *
	 * @return void
	 */
	public function test_link_payload_matches_the_posts_api_schema() {
		$post    = $this->make_post( array( 'post_excerpt' => 'Summary text.' ) );
		$payload = ( new PostBuilder() )->build_link_payload( $post, 'urn:li:organization:99' );

		$this->assertSame( 'urn:li:organization:99', $payload['author'] );
		$this->assertSame( 'PUBLIC', $payload['visibility'] );
		$this->assertSame( 'PUBLISHED', $payload['lifecycleState'] );
		$this->assertFalse( $payload['isReshareDisabledByAuthor'] );

		$this->assertSame( 'MAIN_FEED', $payload['distribution']['feedDistribution'] );
		$this->assertSame( array(), $payload['distribution']['targetEntities'] );
		$this->assertSame( array(), $payload['distribution']['thirdPartyDistributionChannels'] );

		$this->assertSame( get_permalink( $post ), $payload['content']['article']['source'] );
		$this->assertSame( 'A worked example of background publishing', $payload['content']['article']['title'] );
		$this->assertArrayHasKey( 'description', $payload['content']['article'] );

		// Thumbnails need an uploaded image asset, which is phase two.
		$this->assertArrayNotHasKey( 'thumbnail', $payload['content']['article'] );
	}

	/**
	 * The payload is valid JSON, as the client will encode it.
	 *
	 * @return void
	 */
	public function test_payload_encodes_to_json() {
		$post    = $this->make_post();
		$payload = ( new PostBuilder() )->build_link_payload( $post, 'urn:li:organization:99' );

		$json = wp_json_encode( $payload );

		$this->assertIsString( $json );
		$this->assertIsArray( json_decode( $json, true ) );
	}

	/**
	 * The author filter can redirect a post to a different page.
	 *
	 * @return void
	 */
	public function test_author_filter_can_change_the_target_organization() {
		update_option( 'wpls_author_urn', 'urn:li:organization:1' );

		$override = static function () {
			return 'urn:li:organization:2';
		};

		add_filter( 'wpls_linkedin_author', $override );
		$urn = ( new PostBuilder() )->author_urn();
		remove_filter( 'wpls_linkedin_author', $override );

		$this->assertSame( 'urn:li:organization:2', $urn );
	}

	/**
	 * A filter returning an invalid URN is rejected rather than sent.
	 *
	 * @return void
	 */
	public function test_author_filter_output_is_still_validated() {
		$bad = static function () {
			return 'not-a-urn';
		};

		add_filter( 'wpls_linkedin_author', $bad );
		$urn = ( new PostBuilder() )->author_urn();
		remove_filter( 'wpls_linkedin_author', $bad );

		$this->assertSame( '', $urn );
	}

	/**
	 * The share URL filter is applied, for example to add UTM parameters.
	 *
	 * @return void
	 */
	public function test_share_url_filter_is_applied() {
		$post = $this->make_post();

		$utm = static function ( $url ) {
			return add_query_arg( 'utm_source', 'linkedin', $url );
		};

		add_filter( 'wpls_share_url', $utm );
		$payload = ( new PostBuilder() )->build_link_payload( $post, 'urn:li:organization:1' );
		remove_filter( 'wpls_share_url', $utm );

		$this->assertStringContainsString( 'utm_source=linkedin', $payload['content']['article']['source'] );
	}
}

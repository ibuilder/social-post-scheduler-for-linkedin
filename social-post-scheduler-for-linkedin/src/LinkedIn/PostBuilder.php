<?php
/**
 * Translates a WordPress post into a LinkedIn Posts API payload.
 *
 * @package WPLS
 */

namespace WPLS\LinkedIn;

use WP_Post;
use WPLS\Storage\Options;
use WPLS\Support\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Builds post commentary and request payloads.
 *
 * Deliberately free of WordPress hook logic so payload construction can be unit
 * tested and reused by future media or reshare flows.
 *
 * @since 1.0.0
 */
class PostBuilder {

	/**
	 * Maximum length of the article description LinkedIn will render.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const MAX_DESCRIPTION_LENGTH = 256;

	/**
	 * Maximum length of the article title LinkedIn will render.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const MAX_TITLE_LENGTH = 200;

	/**
	 * Builds the commentary text for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being published.
	 * @return string Commentary, already truncated to LinkedIn's limit.
	 */
	public function build_text( WP_Post $post ) {
		$override = (string) get_post_meta( $post->ID, '_wpls_custom_caption', true );

		if ( '' !== trim( $override ) ) {
			$text = $this->normalize( $override );
		} else {
			$text = $this->render_template( Options::template(), $post );
		}

		$text = $this->append_hashtags( $text, $post );
		$text = Sanitizer::truncate( $text, Sanitizer::MAX_COMMENTARY_LENGTH );

		/**
		 * Filters the commentary text sent to LinkedIn.
		 *
		 * @since 1.0.0
		 *
		 * @param string  $text Commentary text.
		 * @param WP_Post $post Post being published.
		 */
		$text = (string) apply_filters( 'wpls_post_text', $text, $post );

		return Sanitizer::truncate( $text, Sanitizer::MAX_COMMENTARY_LENGTH );
	}

	/**
	 * Builds a link-share payload for a post.
	 *
	 * LinkedIn does not scrape the target URL, so the title and description must
	 * be supplied explicitly. Thumbnails require an uploaded image asset and are
	 * intentionally left out of this phase.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post       Post being published.
	 * @param string  $author_urn Organization or person URN posting the content.
	 * @return array<string, mixed> Request payload.
	 */
	public function build_link_payload( WP_Post $post, $author_urn ) {
		$permalink = $this->permalink( $post );

		$payload = array(
			'author'                    => (string) $author_urn,
			'commentary'                => $this->build_text( $post ),
			'visibility'                => 'PUBLIC',
			'distribution'              => array(
				'feedDistribution'               => 'MAIN_FEED',
				'targetEntities'                 => array(),
				'thirdPartyDistributionChannels' => array(),
			),
			'lifecycleState'            => 'PUBLISHED',
			'isReshareDisabledByAuthor' => false,
		);

		if ( '' !== $permalink ) {
			$payload['content'] = array(
				'article' => array(
					'source' => $permalink,
					'title'  => Sanitizer::truncate( $this->plain_title( $post ), self::MAX_TITLE_LENGTH ),
				),
			);

			$description = $this->build_excerpt( $post, self::MAX_DESCRIPTION_LENGTH );

			if ( '' !== $description ) {
				$payload['content']['article']['description'] = $description;
			}
		}

		// TODO: Phase 2 — upload the featured image via the Images API and set
		// content.article.thumbnail to the returned urn:li:image URN.

		/**
		 * Filters the complete payload sent to the LinkedIn Posts API.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $payload    Request payload.
		 * @param WP_Post              $post       Post being published.
		 * @param string               $author_urn Author URN.
		 */
		return (array) apply_filters( 'wpls_linkedin_payload', $payload, $post, (string) $author_urn );
	}

	/**
	 * Resolves the author URN to publish as.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post|null $post Post being published, when known.
	 * @return string Author URN, or an empty string when unconfigured.
	 */
	public function author_urn( WP_Post $post = null ) {
		$urn = Options::author_urn();

		/**
		 * Filters the LinkedIn author URN used for a post.
		 *
		 * Allows routing different post types or categories to different
		 * organization pages.
		 *
		 * @since 1.0.0
		 *
		 * @param string       $urn  Author URN.
		 * @param WP_Post|null $post Post being published.
		 */
		return Sanitizer::urn( apply_filters( 'wpls_linkedin_author', $urn, $post ) );
	}

	/**
	 * Renders a template string against a post.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $template Template containing `{{token}}` placeholders.
	 * @param WP_Post $post     Post being published.
	 * @return string Rendered text.
	 */
	public function render_template( $template, WP_Post $post ) {
		$tokens = $this->tokens( $post );

		$rendered = str_replace(
			array_map(
				static function ( $key ) {
					return '{{' . $key . '}}';
				},
				array_keys( $tokens )
			),
			array_values( $tokens ),
			(string) $template
		);

		return $this->normalize( $rendered );
	}

	/**
	 * Returns the replacement values available to templates.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being published.
	 * @return array<string, string> Token map without the surrounding braces.
	 */
	public function tokens( WP_Post $post ) {
		$tokens = array(
			'title'      => $this->plain_title( $post ),
			'excerpt'    => $this->build_excerpt( $post, 400 ),
			'url'        => $this->permalink( $post ),
			'site_name'  => $this->decode( (string) get_bloginfo( 'name' ) ),
			'author'     => $this->decode( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) ),
			'date'       => (string) get_the_date( '', $post ),
			'categories' => $this->term_list( $post, 'category' ),
			'tags'       => $this->term_list( $post, 'post_tag' ),
		);

		/**
		 * Filters the template tokens available when building commentary.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string> $tokens Token map.
		 * @param WP_Post               $post   Post being published.
		 */
		return (array) apply_filters( 'wpls_template_tokens', $tokens, $post );
	}

	/**
	 * Builds the excerpt text for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post   Post being published.
	 * @param int     $length Maximum length in characters.
	 * @return string Plain text excerpt.
	 */
	public function build_excerpt( WP_Post $post, $length = 400 ) {
		$use_excerpt = (bool) get_post_meta( $post->ID, '_wpls_use_excerpt', true );
		$excerpt     = trim( (string) $post->post_excerpt );

		if ( '' === $excerpt || ! $use_excerpt ) {
			$content = (string) $post->post_content;

			/*
			 * Render blocks directly instead of applying `the_content`. That
			 * filter belongs to the theme and other plugins, and running it
			 * outside the loop for a post that is not being displayed invites
			 * side effects: injected adverts, related-post markup, and in the
			 * worst case recursion back into this builder.
			 */
			$content = do_blocks( $content );
			$content = strip_shortcodes( $content );

			// Remove any block delimiter comments left behind.
			$content = (string) preg_replace( '/<!--\s*\/?wp:.*?-->/s', '', $content );

			$excerpt = wp_trim_words( wp_strip_all_tags( $content, true ), 55, '' );
		}

		if ( '' === $excerpt && '' !== trim( (string) $post->post_excerpt ) ) {
			$excerpt = (string) $post->post_excerpt;
		}

		return Sanitizer::truncate( $this->normalize( $excerpt ), (int) $length );
	}

	/**
	 * Returns the post title as plain text.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being published.
	 * @return string Decoded title.
	 */
	public function plain_title( WP_Post $post ) {
		return $this->normalize( wp_strip_all_tags( (string) $post->post_title ) );
	}

	/**
	 * Returns the canonical permalink for a post.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post Post being published.
	 * @return string Absolute URL, or an empty string when unavailable.
	 */
	public function permalink( WP_Post $post ) {
		$permalink = get_permalink( $post );

		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return '';
		}

		/**
		 * Filters the URL shared with LinkedIn.
		 *
		 * A convenient place to append UTM parameters.
		 *
		 * @since 1.0.0
		 *
		 * @param string  $permalink Canonical permalink.
		 * @param WP_Post $post      Post being published.
		 */
		$permalink = (string) apply_filters( 'wpls_share_url', $permalink, $post );

		return esc_url_raw( $permalink );
	}

	/**
	 * Appends hashtags to commentary without exceeding the configured limit.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $text Commentary built so far.
	 * @param WP_Post $post Post being published.
	 * @return string Commentary with hashtags appended.
	 */
	private function append_hashtags( $text, WP_Post $post ) {
		$limit = Options::hashtag_limit();

		if ( $limit <= 0 ) {
			return $text;
		}

		$tags = Sanitizer::hashtags( (string) get_post_meta( $post->ID, '_wpls_hashtags', true ), $limit );

		if ( empty( $tags ) ) {
			return $text;
		}

		$rendered = array();

		foreach ( $tags as $tag ) {
			$hash = '#' . $tag;

			// Skip anything the commentary already mentions.
			if ( false === stripos( $text, $hash ) ) {
				$rendered[] = $hash;
			}
		}

		if ( empty( $rendered ) ) {
			return $text;
		}

		return rtrim( $text ) . "\n\n" . implode( ' ', $rendered );
	}

	/**
	 * Returns a comma separated list of term names for a taxonomy.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Post $post     Post being published.
	 * @param string  $taxonomy Taxonomy slug.
	 * @return string Term names, or an empty string.
	 */
	private function term_list( WP_Post $post, $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) || ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return '';
		}

		$terms = get_the_terms( $post, $taxonomy );

		if ( ! is_array( $terms ) ) {
			return '';
		}

		return implode( ', ', array_map( array( $this, 'decode' ), wp_list_pluck( $terms, 'name' ) ) );
	}

	/**
	 * Flattens markup and whitespace into clean plain text.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text Input text.
	 * @return string Normalised text.
	 */
	private function normalize( $text ) {
		$text = $this->decode( wp_strip_all_tags( (string) $text ) );

		// Collapse runs of spaces and tabs but keep paragraph breaks intact.
		$text = (string) preg_replace( '/[ \t]+/u', ' ', $text );
		$text = (string) preg_replace( '/\R{3,}/u', "\n\n", str_replace( array( "\r\n", "\r" ), "\n", $text ) );
		$text = (string) preg_replace( '/[ \t]+\n/u', "\n", $text );

		return trim( $text );
	}

	/**
	 * Decodes HTML entities into their literal characters.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text Input text.
	 * @return string Decoded text.
	 */
	private function decode( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}

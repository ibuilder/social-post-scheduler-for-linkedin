<?php
/**
 * Settings and input sanitisation.
 *
 * @package WPLS\Tests
 */

namespace WPLS\Tests;

use WPLS\Admin\SettingsPage;
use WPLS\Storage\Options;
use WPLS\Support\Crypto;
use WPLS\Support\Sanitizer;

/**
 * Covers every sanitisation callback the Settings API relies on.
 */
class SanitizationTest extends TestCase {

	/**
	 * A bare page id is expanded into a canonical organization URN.
	 *
	 * @return void
	 */
	public function test_bare_numeric_id_becomes_an_organization_urn() {
		$this->assertSame( 'urn:li:organization:1234567', Sanitizer::urn( '1234567' ) );
	}

	/**
	 * Canonical URNs pass through untouched.
	 *
	 * @return void
	 */
	public function test_canonical_urns_are_preserved() {
		$this->assertSame( 'urn:li:organization:42', Sanitizer::urn( ' urn:li:organization:42 ' ) );
		$this->assertSame( 'urn:li:person:AbC-_1', Sanitizer::urn( 'urn:li:person:AbC-_1' ) );
	}

	/**
	 * Anything that is not a recognised URN is rejected outright.
	 *
	 * @return void
	 */
	public function test_malformed_urns_are_rejected() {
		$this->assertSame( '', Sanitizer::urn( 'urn:li:organization:<script>' ) );
		$this->assertSame( '', Sanitizer::urn( 'javascript:alert(1)' ) );
		$this->assertSame( '', Sanitizer::urn( 'urn:li:unknown:1' ) );
		$this->assertSame( '', Sanitizer::urn( '' ) );
	}

	/**
	 * Only well formed YYYYMM versions are accepted.
	 *
	 * @return void
	 */
	public function test_api_version_falls_back_when_invalid() {
		$this->assertSame( '202607', Sanitizer::api_version( '202607', '202601' ) );
		$this->assertSame( '202601', Sanitizer::api_version( '2026-07', '202601' ) );
		$this->assertSame( '202601', Sanitizer::api_version( '202613', '202601' ) );
		$this->assertSame( '202601', Sanitizer::api_version( 'abcdef', '202601' ) );
	}

	/**
	 * Hashtags are de-duplicated case insensitively and capped.
	 *
	 * @return void
	 */
	public function test_hashtags_are_normalised_deduplicated_and_capped() {
		$this->assertSame(
			array( 'WordPress', 'Marketing' ),
			Sanitizer::hashtags( '#WordPress, #wordpress #Marketing', 5 )
		);

		$this->assertCount( 2, Sanitizer::hashtags( 'one two three four', 2 ) );
		$this->assertSame( array(), Sanitizer::hashtags( 'anything', 0 ) );
		$this->assertSame( array(), Sanitizer::hashtags( '!!! ???' ) );
	}

	/**
	 * Enumerated settings fall back rather than storing arbitrary input.
	 *
	 * @return void
	 */
	public function test_enum_rejects_values_outside_the_allow_list() {
		$allowed = array( 'error', 'info' );

		$this->assertSame( 'error', Sanitizer::enum( 'error', $allowed, 'info' ) );
		$this->assertSame( 'info', Sanitizer::enum( 'verbose', $allowed, 'info' ) );
	}

	/**
	 * Post type settings are filtered down to registered types.
	 *
	 * @return void
	 */
	public function test_post_types_are_filtered_to_registered_types() {
		$this->assertSame( array( 'post', 'page' ), Sanitizer::post_types( array( 'post', 'page' ) ) );
		$this->assertSame( array( 'post' ), Sanitizer::post_types( array( 'post', 'not_a_real_type' ) ) );
		$this->assertSame( array(), Sanitizer::post_types( 'post' ) );
	}

	/**
	 * Truncation never exceeds the requested length.
	 *
	 * @return void
	 */
	public function test_truncate_respects_the_limit() {
		$this->assertSame( 'short', Sanitizer::truncate( 'short', 50 ) );
		$this->assertLessThanOrEqual( 10, mb_strlen( Sanitizer::truncate( 'a much longer sentence than ten', 10 ) ) );
	}

	/**
	 * The client secret is encrypted before it reaches the database.
	 *
	 * @return void
	 */
	public function test_client_secret_is_encrypted_at_rest() {
		if ( ! Crypto::is_available() ) {
			$this->markTestSkipped( 'OpenSSL AES-256-GCM is not available on this host.' );
		}

		$page   = new SettingsPage();
		$stored = $page->sanitize_client_secret( 'super-secret-value' );

		$this->assertNotSame( 'super-secret-value', $stored );
		$this->assertTrue( Crypto::is_encrypted( $stored ) );
		$this->assertSame( 'super-secret-value', Crypto::decrypt( $stored ) );
	}

	/**
	 * Submitting a blank secret keeps the stored one rather than wiping it.
	 *
	 * @return void
	 */
	public function test_blank_client_secret_submission_keeps_the_existing_value() {
		$page = new SettingsPage();

		update_option( 'wpls_client_secret', $page->sanitize_client_secret( 'original' ) );

		$this->assertSame(
			(string) get_option( 'wpls_client_secret' ),
			$page->sanitize_client_secret( '' )
		);
		$this->assertSame( 'original', Options::get_secret( 'wpls_client_secret' ) );
	}

	/**
	 * Scope input is reduced to a clean space delimited list.
	 *
	 * @return void
	 */
	public function test_scopes_are_normalised() {
		$page = new SettingsPage();

		$this->assertSame(
			'w_organization_social r_organization_social',
			$page->sanitize_scopes( "w_organization_social,  r_organization_social\n" )
		);

		$this->assertSame( 'w_organization_social', $page->sanitize_scopes( 'w_organization_social w_organization_social' ) );
		$this->assertSame( Options::DEFAULT_SCOPES, $page->sanitize_scopes( '!!!' ) );
	}

	/**
	 * Numeric settings are clamped to their supported range.
	 *
	 * @return void
	 */
	public function test_numeric_settings_are_clamped() {
		$page = new SettingsPage();

		$this->assertSame( 10, $page->sanitize_hashtag_limit( 999 ) );
		$this->assertSame( 0, $page->sanitize_hashtag_limit( -5 ) );
		$this->assertSame( 3650, $page->sanitize_retention( 99999 ) );
		$this->assertSame( 0, $page->sanitize_retention( -1 ) );
	}

	/**
	 * Every registered setting declares a sanitisation callback.
	 *
	 * @return void
	 */
	public function test_all_registered_settings_have_a_sanitize_callback() {
		global $wp_registered_settings;

		( new SettingsPage() )->register_settings();

		$found = 0;

		foreach ( (array) $wp_registered_settings as $name => $config ) {
			if ( 0 !== strpos( $name, 'wpls_' ) ) {
				continue;
			}

			++$found;

			$this->assertArrayHasKey( 'sanitize_callback', $config, "{$name} has no sanitize_callback" );
			$this->assertIsCallable( $config['sanitize_callback'], "{$name} sanitize_callback is not callable" );
		}

		$this->assertGreaterThan( 0, $found, 'No plugin settings were registered.' );
	}
}

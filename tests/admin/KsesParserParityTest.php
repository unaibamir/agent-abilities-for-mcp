<?php
/**
 * Every admin tab means the same thing under WordPress 7.2's HTML API kses as under the legacy one.
 *
 * WordPress 7.2 reimplements wp_kses() with the HTML API and turns it on by default. The admin markup
 * tests compare strings in the legacy serialization (TestCase::use_legacy_kses()), so this is what
 * proves the new parser keeps every element, attribute and text node this plugin's admin output
 * relies on. Each tab is rendered once; every wp_kses() input it produced is filtered by both parsers
 * and the two results are compared as tokens: tag names, attribute names with decoded values in any
 * order, and decoded text. Only serialization may differ. Each tab renders its empty state here;
 * the classes that pin the legacy parser run the same comparison on the markup they render with
 * data in it (TestCase::use_legacy_kses()).
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;

final class KsesParserParityTest extends TestCase {

	/**
	 * Distinct wp_kses() inputs the ten tabs produce, at minimum. A floor, so the comparison cannot pass by capturing nothing.
	 */
	private const INPUT_FLOOR = 100;

	public function test_every_admin_tab_keeps_its_meaning_under_both_kses_parsers(): void {
		if ( ! function_exists( 'wp_sanitize_html_kses' ) ) {
			$this->markTestSkipped( 'The HTML API kses ships with WordPress 7.2.' );
		}
		$this->acting_as( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$inputs = array();
		$busy   = false;
		add_filter(
			'pre_kses',
			static function ( $content, $allowed, $protocols ) use ( &$inputs, &$busy ) {
				if ( ! $busy && is_string( $content ) && '' !== $content ) {
					$inputs[ md5( serialize( array( $content, $allowed, $protocols ) ) ) ] = array( $content, $allowed, $protocols ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a dedupe key, never stored.
				}
				return $content;
			},
			-1000,
			3
		);

		foreach ( array_keys( aafm_admin_tabs() ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			aafm_render_admin_page();
			ob_end_clean();
		}
		unset( $_GET['tab'] );

		$busy  = true;
		$diffs = array();
		foreach ( $inputs as $row ) {
			list( $content, $allowed, $protocols ) = $row;
			$legacy                                = $this->kses_with_parser( $content, $allowed, $protocols, true );
			$modern                                = $this->kses_with_parser( $content, $allowed, $protocols, false );
			if ( $this->kses_tokens( $legacy ) !== $this->kses_tokens( $modern ) ) {
				$diffs[] = substr( $content, 0, 200 );
			}
		}

		$this->assertGreaterThanOrEqual( self::INPUT_FLOOR, count( $inputs ), 'Too few kses inputs were captured to mean anything.' );
		$this->assertSame( array(), $diffs, 'The two kses parsers disagree on what this admin markup means.' );
	}
}

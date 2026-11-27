<?php
/**
 * Every admin tab means the same thing under WordPress 7.2's HTML API kses as under the legacy one.
 *
 * WordPress 7.2 reimplements wp_kses() with the HTML API and turns it on by default. The admin markup
 * tests compare strings in the legacy serialization (TestCase::use_legacy_kses()), so this is what
 * proves the new parser keeps every element, attribute and text node this plugin's admin output
 * relies on. Each tab is rendered once; every wp_kses() input it produced is filtered by both parsers
 * and the two results are compared as tokens: tag names, attribute names with decoded values in any
 * order, and decoded text. Only serialization may differ.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;
use WP_HTML_Tag_Processor;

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
			$legacy                                = $this->filtered( $content, $allowed, $protocols, true );
			$modern                                = $this->filtered( $content, $allowed, $protocols, false );
			if ( $this->tokens( $legacy ) !== $this->tokens( $modern ) ) {
				$diffs[] = substr( $content, 0, 200 );
			}
		}

		$this->assertGreaterThanOrEqual( self::INPUT_FLOOR, count( $inputs ), 'Too few kses inputs were captured to mean anything.' );
		$this->assertSame( array(), $diffs, 'The two kses parsers disagree on what this admin markup means.' );
	}

	/**
	 * Run wp_kses() with one parser forced.
	 *
	 * @param string         $content   Markup.
	 * @param array[]|string $allowed   Allowed HTML.
	 * @param string[]       $protocols Allowed protocols.
	 * @param bool           $legacy    Whether to force the legacy parser.
	 * @return string
	 */
	private function filtered( string $content, $allowed, $protocols, bool $legacy ): string {
		$force = $legacy ? '__return_true' : '__return_false';
		add_filter( 'wp_kses_force_legacy_parser', $force, PHP_INT_MAX );
		try {
			return wp_kses( $content, $allowed, $protocols );
		} finally {
			remove_filter( 'wp_kses_force_legacy_parser', $force, PHP_INT_MAX );
		}
	}

	/**
	 * Markup as a serialization-free token list.
	 *
	 * @param string $html Markup.
	 * @return list<string>
	 */
	private function tokens( string $html ): array {
		$processor = new WP_HTML_Tag_Processor( $html );
		$out       = array();
		$text      = '';
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type ) {
				$text .= $processor->get_modifiable_text();
				continue;
			}
			if ( '' !== trim( $text ) ) {
				$out[] = 'text:' . (string) preg_replace( '/\s+/', ' ', trim( $text ) );
			}
			$text = '';
			if ( '#tag' !== $type ) {
				$out[] = $type . ':' . $processor->get_modifiable_text();
				continue;
			}
			$name = strtolower( (string) $processor->get_tag() );
			if ( $processor->is_tag_closer() ) {
				$out[] = '/' . $name;
				continue;
			}
			$attributes = array();
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $attribute ) {
				$value                    = $processor->get_attribute( $attribute );
				$attributes[ $attribute ] = true === $value ? '' : (string) $value;
			}
			ksort( $attributes );
			$out[] = '<' . $name . ' ' . (string) wp_json_encode( $attributes );
			$inner = trim( $processor->get_modifiable_text() );
			if ( '' !== $inner ) {
				$out[] = 'raw:' . (string) preg_replace( '/\s+/', ' ', $inner );
			}
		}
		if ( '' !== trim( $text ) ) {
			$out[] = 'text:' . (string) preg_replace( '/\s+/', ' ', trim( $text ) );
		}
		return $out;
	}
}

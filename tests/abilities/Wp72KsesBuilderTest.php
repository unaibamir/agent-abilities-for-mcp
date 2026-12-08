<?php
/**
 * Builder pages under WordPress 7.2's HTML API kses.
 *
 * The 7.2 kses rewrites some markup when a user without unfiltered_html saves a page, and the text
 * of a page builder page includes its shortcodes: 7.2.0 stores [x text="It&#039;s"] as
 * [x text="It&#39;s"], and line breaks, images and attribute order change too (the release
 * candidates also decoded &quot;, which ended an attribute early). The builder write tools replay
 * that save before writing and refuse when it would change the page beyond the edit, so the page
 * keeps its content. A user who may post unfiltered HTML is not filtered on save, and the same write
 * goes through.
 *
 * The parser is forced on so these tests do not depend on a later default change.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;
use WP_Error;

final class Wp72KsesBuilderTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_sanitize_html_kses' ) ) {
			$this->markTestSkipped( 'The HTML API kses ships with WordPress 7.2.' );
		}
		add_filter( 'wp_kses_force_legacy_parser', '__return_false', PHP_INT_MAX );
		add_filter( 'aafm_integration_active_wpbakery', '__return_true' );
		add_filter( 'aafm_integration_active_avada', '__return_true' );
	}

	public function test_a_restricted_editor_cannot_save_a_wpbakery_page_the_new_kses_would_break(): void {
		$page = '[vc_row][vc_column][vc_custom_heading text="It&#039;s here"][vc_column_text]<p>Hello there.</p>[/vc_column_text][/vc_column][/vc_row]';
		$this->assertStringContainsString( '[vc_custom_heading text="It&#39;s here"]', wp_kses_post( $page ), 'Fixture: the new kses rewrites the reference.' );
		$id = $this->create_unfiltered_post(
			array(
				'post_type'    => 'page',
				'post_content' => $page,
			)
		);

		$this->act_as_restricted_editor();
		$out = aafm_exec_wpbakery_replace_text(
			array(
				'post_id' => $id,
				'search'  => 'Hello there.',
				'replace' => 'Howdy.',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_wpbakery_save_would_change_page', $out->get_error_code() );
		$this->assertSame( $page, get_post_field( 'post_content', $id, 'raw' ) );

		$this->act_as_unfiltered_admin();
		$this->assertIsArray(
			aafm_exec_wpbakery_replace_text(
				array(
					'post_id' => $id,
					'search'  => 'Hello there.',
					'replace' => 'Howdy.',
				)
			)
		);
		$this->assertSame( str_replace( 'Hello there.', 'Howdy.', $page ), get_post_field( 'post_content', $id, 'raw' ) );
	}

	/**
	 * The 7.2 kses decodes a numeric character reference that has no semicolon, which the gate's own
	 * decoder does not match. The bracket rule has to hold on the text that is stored.
	 */
	/**
	 * WordPress 7.2.0 completes a numeric reference that has no semicolon (&#91 is stored as &#91;), and the
	 * builders' editors turn &#91; into a real bracket on their next save. The decoder needs the semicolon, so
	 * the form kses would store is decoded and checked as well, for both builders and both spellings.
	 *
	 * @dataProvider unfinished_bracket_references
	 *
	 * @param string $text Text with an unfinished bracket reference.
	 */
	public function test_a_restricted_editor_cannot_spell_a_bracket_with_an_unfinished_character_reference( string $text ): void {
		$this->act_as_restricted_editor();

		$out = aafm_wpbakery_body_text( $text );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_wpbakery_brackets_need_unfiltered_html', $out->get_error_code() );

		$out = aafm_avada_body_text( $text );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_avada_brackets_need_unfiltered_html', $out->get_error_code() );
	}

	/**
	 * Decimal and hex, with and without a leading zero.
	 *
	 * @return array<string,array{string}>
	 */
	public function unfinished_bracket_references(): array {
		return array(
			'decimal' => array( 'See &#91 note &#93 below.' ),
			'hex'     => array( 'See &#x5B note &#x5D below.' ),
			'padded'  => array( 'See &#091 note below.' ),
		);
	}

	public function test_a_restricted_editor_cannot_save_an_avada_page_the_new_kses_would_break(): void {
		$page = '[fusion_builder_container][fusion_builder_row][fusion_builder_column type="1_1"][fusion_title title="It&#039;s here"][/fusion_title][fusion_text]Hello there.[/fusion_text][/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]';
		$this->assertStringContainsString( '[fusion_title title="It&#39;s here"]', wp_kses_post( $page ), 'Fixture: the new kses rewrites the reference.' );
		$id = $this->create_unfiltered_post(
			array(
				'post_type'    => 'page',
				'post_content' => $page,
			)
		);
		update_post_meta( $id, 'fusion_builder_status', 'active' );

		$this->act_as_restricted_editor();
		$out = aafm_exec_avada_replace_text(
			array(
				'post_id' => $id,
				'search'  => 'Hello there.',
				'replace' => 'Howdy.',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_avada_save_would_change_page', $out->get_error_code() );
		$this->assertSame( $page, get_post_field( 'post_content', $id, 'raw' ) );

		$this->act_as_unfiltered_admin();
		$this->assertIsArray(
			aafm_exec_avada_replace_text(
				array(
					'post_id' => $id,
					'search'  => 'Hello there.',
					'replace' => 'Howdy.',
				)
			)
		);
		$this->assertSame( str_replace( 'Hello there.', 'Howdy.', $page ), get_post_field( 'post_content', $id, 'raw' ) );
	}

	/**
	 * The refusal is not limited to quote entities. Text written in the builder's editor nearly
	 * always holds a self-closing line break or a non-breaking space, and the 7.2 kses rewrites both
	 * (<br /> to <br>, &nbsp; to the character), so the same save would change the page.
	 */
	public function test_a_restricted_editor_is_refused_on_a_wpbakery_page_with_ordinary_editor_markup(): void {
		$page = '[vc_row][vc_column][vc_column_text]<p>Line one<br />Line two&nbsp;here.</p>[/vc_column_text][/vc_column][/vc_row]';
		$this->assertStringNotContainsString( '&quot;', $page, 'Fixture: no quote entity.' );
		$this->assertNotSame( $page, wp_kses_post( $page ), 'Fixture: the new kses rewrites the page.' );
		$id = $this->create_unfiltered_post(
			array(
				'post_type'    => 'page',
				'post_content' => $page,
			)
		);

		$this->act_as_restricted_editor();
		$out = aafm_exec_wpbakery_replace_text(
			array(
				'post_id' => $id,
				'search'  => 'Line one',
				'replace' => 'First line',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_wpbakery_save_would_change_page', $out->get_error_code() );
		$this->assertSame( $page, get_post_field( 'post_content', $id, 'raw' ) );

		$this->act_as_unfiltered_admin();
		$this->assertIsArray(
			aafm_exec_wpbakery_replace_text(
				array(
					'post_id' => $id,
					'search'  => 'Line one',
					'replace' => 'First line',
				)
			)
		);
		$this->assertSame( str_replace( 'Line one', 'First line', $page ), get_post_field( 'post_content', $id, 'raw' ) );
	}

	/**
	 * An editor who may not post unfiltered HTML.
	 */
	private function act_as_restricted_editor(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		( new \WP_User( $editor ) )->add_cap( 'unfiltered_html', false );
		wp_set_current_user( 0 );
		wp_set_current_user( $editor );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * An administrator who may post unfiltered HTML.
	 */
	private function act_as_unfiltered_admin(): void {
		$this->acting_as( 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		wp_set_current_user( get_current_user_id() ); // Re-run kses_init() for the new capability.
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
	}
}

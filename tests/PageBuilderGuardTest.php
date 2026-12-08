<?php
/**
 * Marker detection for aafm_post_has_foreign_builder_ownership().
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests;

use AAFM\Tests\Support\QueryFaultInjector;

final class PageBuilderGuardTest extends TestCase {

	private const UNKNOWN_OWNER_MESSAGE = 'This content may belong to a page builder, and the plugin could not tell which one, so it refused the write. Edit the content in the page builder directly, or try again.';

	public function test_elementor_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_elementor_data', '[]' );
		$this->assertSame( 'elementor', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_divi_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'et_pb_use_builder', 'on' );
		$this->assertSame( 'divi', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_beaver_builder_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_fl_builder_data', array() );
		$this->assertSame( 'beaver-builder', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_avada_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );
		$this->assertSame( 'avada', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_avada_converted_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_converted', 'yes' );
		$this->assertSame( 'avada', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_visual_composer_marker_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'vcv-pageContent', '[{"tag":"vcvpageroot"}]' );
		$this->assertSame( 'visual-composer', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_a_plain_post_has_no_builder_ownership(): void {
		$id = self::factory()->post->create();
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_divi_marker_set_to_off_is_not_ownership(): void {
		// et_pb_use_builder can legitimately be present but set to a falsy value on a post the
		// builder was toggled OFF for; only a truthy/'on' value means the builder currently owns
		// this content.
		$id = self::factory()->post->create();
		update_post_meta( $id, 'et_pb_use_builder', 'off' );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_the_filter_can_add_a_marker(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_optimizepress_marker', '1' );

		$add = static function ( array $markers ): array {
			$markers['_optimizepress_marker'] = 'optimizepress';
			return $markers;
		};
		add_filter( 'aafm_page_builder_markers', $add );
		try {
			$this->assertSame( 'optimizepress', aafm_post_has_foreign_builder_ownership( $id ) );
		} finally {
			remove_filter( 'aafm_page_builder_markers', $add );
		}
	}

	public function test_owned_error_names_the_builder(): void {
		$error = aafm_page_builder_owned_error( 'beaver-builder' );
		$this->assertSame( 'aafm_page_builder_owned', $error->get_error_code() );
		$this->assertStringContainsString( 'Beaver Builder', $error->get_error_message() );
	}

	public function set_up(): void {
		parent::set_up();
		QueryFaultInjector::reset_fired_count();
	}

	/**
	 * Run one guard call and count the queries that read the marker rows directly.
	 *
	 * @param int  $id        Post id.
	 * @param bool $pure_read Pass the pure-read flag.
	 * @return array{0: mixed, 1: int} The guard's answer and the raw marker query count.
	 */
	private function guard_counting_raw_reads( int $id, bool $pure_read = false ): array {
		$count   = 0;
		$counter = static function ( string $query ) use ( &$count ): string {
			if ( false !== strpos( $query, 'aafm_match_' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $counter );
		try {
			$answer = $pure_read ? aafm_post_has_foreign_builder_ownership( $id, true ) : aafm_post_has_foreign_builder_ownership( $id );
		} finally {
			remove_filter( 'query', $counter );
		}
		return array( $answer, $count );
	}

	public function test_the_unknown_ownership_answer_is_the_string_unknown(): void {
		$this->assertTrue( defined( 'AAFM_BUILDER_OWNERSHIP_UNKNOWN' ) );
		$this->assertSame( 'unknown', constant( 'AAFM_BUILDER_OWNERSHIP_UNKNOWN' ) );
	}

	public function test_a_failed_marker_read_refuses_as_unknown(): void {
		$id = self::factory()->post->create();

		$answer = QueryFaultInjector::fail_query(
			'aafm_match_',
			static function () use ( $id ) {
				return aafm_post_has_foreign_builder_ownership( $id );
			}
		);

		$this->assertSame( 1, QueryFaultInjector::fired_count() );
		$this->assertSame( 'unknown', $answer );
	}

	public function test_an_avada_marker_with_a_failed_marker_read_refuses_as_unknown(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );

		$answer = QueryFaultInjector::break_query_with_real_error(
			'aafm_match_',
			static function () use ( $id ) {
				return aafm_post_has_foreign_builder_ownership( $id );
			}
		);

		$this->assertSame( 1, QueryFaultInjector::fired_count() );
		$this->assertSame( 'unknown', $answer, 'Unknown ownership beats a marker that did match.' );
	}

	public function test_avada_plus_visual_composer_refuses_as_unknown(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );
		update_post_meta( $id, 'vcv-pageContent', '[{"tag":"vcvpageroot"}]' );

		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_both_avada_markers_count_as_one_builder(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );
		update_post_meta( $id, 'fusion_builder_converted', 'yes' );

		$this->assertSame( 'avada', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_a_marker_supplied_only_by_a_read_filter_refuses(): void {
		$id     = self::factory()->post->create();
		$supply = static function ( $value, $object_id, $meta_key ) use ( $id ) {
			return ( $id === (int) $object_id && '_elementor_data' === $meta_key ) ? '[]' : $value;
		};
		add_filter( 'get_post_metadata', $supply, 10, 3 );
		try {
			$answer = aafm_post_has_foreign_builder_ownership( $id );
		} finally {
			remove_filter( 'get_post_metadata', $supply, 10 );
		}

		$this->assertSame( 'elementor', $answer );
	}

	public function test_a_stored_marker_that_a_read_filter_hides_still_refuses(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_elementor_data', '[{"id":"a1"}]' );
		$hide = static function ( $value, $object_id, $meta_key ) use ( $id ) {
			return ( $id === (int) $object_id && '_elementor_data' === $meta_key ) ? '' : $value;
		};
		add_filter( 'get_post_metadata', $hide, 10, 3 );
		try {
			$this->assertSame( '', get_post_meta( $id, '_elementor_data', true ), 'precondition: core no longer sees the marker' );
			$answer = aafm_post_has_foreign_builder_ownership( $id );
		} finally {
			remove_filter( 'get_post_metadata', $hide, 10 );
		}

		$this->assertSame( 'elementor', $answer );
	}

	public function test_a_marker_stored_under_another_spelling_refuses_as_unknown(): void {
		$id = self::factory()->post->create();
		add_metadata( 'post', $id, 'ET_PB_USE_BUILDER', 'on' );
		$this->assertSame( '', get_post_meta( $id, 'et_pb_use_builder', true ), 'precondition: core sees no row under the listed spelling' );

		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_a_guard_call_reads_every_marker_in_one_query(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'et_pb_use_builder', 'on' );

		list( $answer, $count ) = $this->guard_counting_raw_reads( $id );

		$this->assertSame( 'divi', $answer );
		$this->assertSame( 1, $count );
	}

	public function test_an_empty_marker_map_is_no_ownership_and_reads_nothing(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_elementor_data', '[]' );
		add_filter( 'aafm_page_builder_markers', '__return_empty_array' );
		try {
			list( $answer, $count ) = $this->guard_counting_raw_reads( $id );
		} finally {
			remove_filter( 'aafm_page_builder_markers', '__return_empty_array' );
		}

		$this->assertFalse( $answer );
		$this->assertSame( 0, $count );
	}

	public function test_a_post_that_does_not_exist_has_no_ownership(): void {
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( 999999 ) );
	}

	public function test_a_marker_held_only_in_the_meta_cache_refuses(): void {
		$id = self::factory()->post->create();
		update_meta_cache( 'post', array( $id ) );
		$cached = wp_cache_get( $id, 'post_meta' );
		$cached = is_array( $cached ) ? $cached : array();

		$cached['fusion_builder_status'] = array( 'active' );
		wp_cache_set( $id, $cached, 'post_meta' );

		$this->assertSame( 'avada', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_pure_read_mode_keeps_the_first_marker_in_map_order(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );
		update_post_meta( $id, 'vcv-pageContent', '[{"tag":"vcvpageroot"}]' );

		list( $answer, $count ) = $this->guard_counting_raw_reads( $id, true );

		$this->assertSame( 'avada', $answer );
		$this->assertSame( 0, $count, 'Pure-read mode reads through core only.' );
	}

	public function test_pure_read_mode_reads_a_failed_load_as_no_ownership(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );
		wp_cache_delete( $id, 'post_meta' );

		$answer = QueryFaultInjector::break_query_with_real_error(
			array( 'SELECT post_id, meta_key, meta_value FROM', 'postmeta' ),
			static function () use ( $id ) {
				return aafm_post_has_foreign_builder_ownership( $id, true );
			},
			1
		);
		wp_cache_delete( $id, 'post_meta' );

		$this->assertSame( 1, QueryFaultInjector::fired_count() );
		$this->assertFalse( $answer );
	}

	public function test_owned_error_for_unknown_ownership_says_the_builder_could_not_be_determined(): void {
		$error = aafm_page_builder_owned_error( 'unknown' );
		$this->assertSame( 'aafm_page_builder_owned', $error->get_error_code() );
		$this->assertSame( array( 'status' => 409 ), $error->get_error_data() );
		$this->assertSame( self::UNKNOWN_OWNER_MESSAGE, $error->get_error_message() );
	}

	public function test_a_marker_whose_first_row_is_off_is_no_ownership(): void {
		$id = self::factory()->post->create();
		add_metadata( 'post', $id, 'et_pb_use_builder', 'off' );
		add_metadata( 'post', $id, 'et_pb_use_builder', 'on' );

		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	/**
	 * A post with this content.
	 *
	 * @param string $content Post content.
	 * @return int
	 */
	private function post_with( string $content ): int {
		return self::factory()->post->create( array( 'post_content' => $content ) );
	}

	public function test_wpbakery_row_in_content_is_detected(): void {
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $this->post_with( '[vc_row][vc_column]Hi[/vc_column][/vc_row]' ) ) );
	}

	public function test_wpbakery_section_with_no_row_is_detected(): void {
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $this->post_with( '[vc_section el_class="x"]Hi[/vc_section]' ) ) );
	}

	public function test_a_wpb_status_of_false_with_shortcodes_is_still_owned(): void {
		$id = $this->post_with( '[vc_row]Hi[/vc_row]' );
		update_post_meta( $id, '_wpb_vc_js_status', 'false' );
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_a_wpb_status_with_no_shortcodes_is_not_owned(): void {
		$id = $this->post_with( 'Plain words.' );
		update_post_meta( $id, '_wpb_vc_js_status', 'true' );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_vc_row_inner_alone_does_not_match(): void {
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $this->post_with( '[vc_row_inner]Hi[/vc_row_inner]' ) ) );
	}

	public function test_bricks_content_is_detected(): void {
		$id   = self::factory()->post->create();
		$tree = array(
			array(
				'id'   => 'abc',
				'name' => 'section',
			),
		);
		update_post_meta( $id, '_bricks_page_content_2', $tree );
		update_post_meta( $id, '_bricks_editor_mode', 'bricks' );
		$this->assertSame( 'bricks', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_bricks_with_absent_mode_and_data_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_bricks_page_header_2', array( array( 'id' => 'hdr' ) ) );
		$this->assertSame( 'bricks', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_bricks_switched_to_wordpress_is_not_owned(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_bricks_page_content_2', array( array( 'id' => 'abc' ) ) );
		update_post_meta( $id, '_bricks_editor_mode', 'wordpress' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Bricks stores the literal mode value.
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id, true ) );
	}

	public function test_bricks_mode_alone_with_no_data_is_not_owned(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_bricks_editor_mode', 'bricks' );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_bricks_empty_array_is_not_owned(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_bricks_page_content_2', array() );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_a_serialized_string_under_a_bricks_area_key_is_not_decoded_again(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, '_bricks_page_content_2', 'a:1:{i:0;a:1:{s:2:"id";s:6:"abcdef";}}' );
		$this->assertSame( 'a:1:{i:0;a:1:{s:2:"id";s:6:"abcdef";}}', get_post_meta( $id, '_bricks_page_content_2', true ), 'Fixture: core hands back the string, not an array.' );

		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id, true ) );
	}

	public function test_each_oxygen_key_is_detected(): void {
		foreach ( array( '_ct_builder_json', '_ct_builder_shortcodes', 'ct_builder_json', 'ct_builder_shortcodes', '_oxygen_data' ) as $key ) {
			$id = self::factory()->post->create();
			update_post_meta( $id, $key, '[ct_section]' );
			$this->assertSame( 'oxygen', aafm_post_has_foreign_builder_ownership( $id ), $key );
		}
		$empty = self::factory()->post->create();
		update_post_meta( $empty, '_ct_builder_shortcodes', '' );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $empty ), 'An empty string is off.' );
	}

	public function test_each_breakdance_key_is_detected(): void {
		foreach ( array( '_breakdance_data', 'breakdance_data' ) as $key ) {
			$id = self::factory()->post->create();
			update_post_meta( $id, $key, '{"tree_json_string":"{}"}' );
			$this->assertSame( 'breakdance', aafm_post_has_foreign_builder_ownership( $id ), $key );
		}
	}

	public function test_brizy_enabled_is_detected(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'brizy_enabled', '1' );
		$this->assertSame( 'brizy', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_brizy_disabled_is_not_owned(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'brizy_enabled', 0 );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_bricks_plus_wpbakery_refuses_as_unknown(): void {
		$id = $this->post_with( '[vc_row]Hi[/vc_row]' );
		update_post_meta( $id, '_bricks_page_content_2', array( array( 'id' => 'abc' ) ) );
		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	public function test_pure_read_mode_sees_the_new_builders(): void {
		$wpb = $this->post_with( '[vc_row]Hi[/vc_row]' );
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $wpb, true ) );
		$bricks = self::factory()->post->create();
		update_post_meta( $bricks, '_bricks_page_footer_2', array( array( 'id' => 'ftr' ) ) );
		$this->assertSame( 'bricks', aafm_post_has_foreign_builder_ownership( $bricks, true ) );
		$brizy = self::factory()->post->create();
		update_post_meta( $brizy, 'brizy_enabled', '1' );
		$this->assertSame( 'brizy', aafm_post_has_foreign_builder_ownership( $brizy, true ) );
	}

	/**
	 * Each marker added in 1.13.2, with the value its vendor writes while the builder owns the page
	 * (sources beside each key in aafm_page_builder_default_markers()).
	 *
	 * @return array<string,array{0:string,1:mixed,2:string}>
	 */
	public static function new_markers(): array {
		return array(
			'enfold'                => array( '_aviaLayoutBuilder_active', 'active', 'enfold' ),
			'thrive architect'      => array( 'tcb_editor_enabled', '1', 'thrive-architect' ),
			'thrive landing page'   => array( 'tve_landing_page', 'blank_v2', 'thrive-architect' ),
			'siteorigin'            => array(
				'panels_data',
				array(
					'widgets' => array( array( 'text' => 'Hi' ) ),
					'grids'   => array( array( 'cells' => 1 ) ),
				),
				'siteorigin',
			),
			'themify json'          => array( '_themify_builder_settings_json', '[{"element_id":"a1","cols":[]}]', 'themify-builder' ),
			'themify legacy'        => array( '_themify_builder_settings', array( array( 'row_order' => 0 ) ), 'themify-builder' ),
			'live composer'         => array( 'dslc_code', '[dslc_modules_section][/dslc_modules_section]', 'live-composer' ),
			'seedprod landing page' => array( '_seedprod_page', '1', 'seedprod' ),
			'seedprod theme page'   => array( '_seedprod_edited_with_seedprod', '1', 'seedprod' ),
			'zion builder'          => array( '_zionbuilder_page_status', 'enabled', 'zion-builder' ),
			'droip'                 => array( 'droip_editor_mode', 'droip', 'droip' ),
			'betheme'               => array( 'mfn-page-items', 'YToxOntpOjA7YToxOntzOjQ6InR5cGUiO3M6Nzoic2VjdGlvbiI7fX0=', 'betheme' ),
			'nicepage'              => array( '_np_html', '<section class="u-section-1"></section>', 'nicepage' ),
		);
	}

	/**
	 * A page carrying the marker is owned in both read modes, and the key is closed to the meta tools.
	 *
	 * @dataProvider new_markers
	 *
	 * @param string $key     Marker meta key.
	 * @param mixed  $value   The value the vendor writes.
	 * @param string $builder Expected owner.
	 */
	public function test_each_marker_added_in_1_13_2_is_detected_and_hard_blocked( string $key, $value, string $builder ): void {
		$id = self::factory()->post->create();
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ), 'precondition: a plain post has no owner' );
		update_post_meta( $id, $key, $value );

		$this->assertSame( $builder, aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertSame( $builder, aafm_post_has_foreign_builder_ownership( $id, true ) );
		$this->assertTrue( aafm_hard_blocked_meta_key( $key ), "$key is closed to the meta tools." );
	}

	public function test_an_enfold_page_switched_back_to_the_default_editor_is_not_owned(): void {
		// Enfold's set_alb_builder_status() writes 'active' or '' and never deletes the key.
		$id = self::factory()->post->create();
		update_post_meta( $id, '_aviaLayoutBuilder_active', '' );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id, true ) );
	}

	public function test_colibri_owns_a_page_only_while_its_json_entry_is_set(): void {
		$owned = self::factory()->post->create();
		update_post_meta( $owned, 'extend_builder', array( 'json' => 4711 ) );
		$this->assertSame( 'colibri', aafm_post_has_foreign_builder_ownership( $owned ) );
		$this->assertSame( 'colibri', aafm_post_has_foreign_builder_ownership( $owned, true ) );

		// Colibri's unset_meta_value() leaves the array behind without the entry; -1 is its "none".
		foreach ( array( array( 'partial' => 3 ), array( 'json' => -1 ), array( 'json' => '-1' ), array(), 'not-an-array' ) as $off ) {
			$id = self::factory()->post->create();
			update_post_meta( $id, 'extend_builder', $off );
			$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ), wp_json_encode( $off ) );
			$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id, true ), wp_json_encode( $off ) );
		}
	}

	/**
	 * Both views of the Colibri value are already unserialized. A string someone typed into a custom
	 * field, which core stores serialized twice, must never be unserialized a second time.
	 */
	public function test_a_serialized_string_under_the_colibri_key_is_not_decoded_again(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'extend_builder', 'a:1:{s:4:"json";i:4711;}' );
		$this->assertSame( 'a:1:{s:4:"json";i:4711;}', get_post_meta( $id, 'extend_builder', true ), 'Fixture: core hands back the string, not an array.' );

		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $id, true ) );
	}

	public function test_a_colibri_value_supplied_only_by_a_read_filter_refuses(): void {
		$id     = self::factory()->post->create();
		$supply = static function ( $value, $object_id, $meta_key ) use ( $id ) {
			return ( $id === (int) $object_id && 'extend_builder' === $meta_key ) ? array( array( 'json' => 9 ) ) : $value;
		};
		add_filter( 'get_post_metadata', $supply, 10, 3 );
		try {
			$answer = aafm_post_has_foreign_builder_ownership( $id );
		} finally {
			remove_filter( 'get_post_metadata', $supply, 10 );
		}

		$this->assertSame( 'colibri', $answer );
	}

	public function test_the_colibri_key_is_read_in_the_same_query_and_is_hard_blocked(): void {
		$id = self::factory()->post->create();
		update_post_meta( $id, 'extend_builder', array( 'json' => 4711 ) );

		list( $answer, $count ) = $this->guard_counting_raw_reads( $id );

		$this->assertSame( 'colibri', $answer );
		$this->assertSame( 1, $count, 'The Colibri key rides in the one marker query.' );
		$this->assertTrue( aafm_hard_blocked_meta_key( 'extend_builder' ) );
	}

	public function test_a_colibri_row_stored_under_another_spelling_refuses_as_unknown(): void {
		$id = self::factory()->post->create();
		add_metadata( 'post', $id, 'EXTEND_BUILDER', array( 'json' => 4711 ) );
		$this->assertSame( '', get_post_meta( $id, 'extend_builder', true ), 'precondition: core sees no row under the listed spelling' );

		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	/**
	 * Pages whose builder is found in post_content: the root block or shortcode each vendor writes.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function content_built_pages(): array {
		return array(
			'pagelayer block'       => array( 'pagelayer', '<!-- wp:pagelayer/pl_row {"stretch":"auto"} --><!-- wp:pagelayer/pl_col --><!-- /wp:pagelayer/pl_col --><!-- /wp:pagelayer/pl_row -->' ),
			'pagelayer older block' => array( 'pagelayer', '<!-- sp:pagelayer/pl_row --><!-- /sp:pagelayer/pl_row -->' ),
			'pagelayer shortcode'   => array( 'pagelayer', '[pl_row][pl_col]Hi[/pl_col][/pl_row]' ),
			'bold section'          => array( 'bold-page-builder', '[bt_bb_section layout="boxed_1200"][bt_bb_row][bt_bb_column]Hi[/bt_bb_column][/bt_bb_row][/bt_bb_section]' ),
			'bold older section'    => array( 'bold-page-builder', '[bt_section][bt_row]Hi[/bt_row][/bt_section]' ),
		);
	}

	/**
	 * The guard names the builder, and neither WPBakery consumer of the WPBakery pattern takes the page.
	 *
	 * @dataProvider content_built_pages
	 *
	 * @param string $builder Expected owner.
	 * @param string $content Stored post_content.
	 */
	public function test_a_pagelayer_or_bold_page_is_guarded_and_is_never_read_as_wpbakery( string $builder, string $content ): void {
		add_filter( 'aafm_integration_active_wpbakery', '__return_true' );
		$id   = $this->post_with( $content );
		$post = get_post( $id );

		$answer = aafm_post_has_foreign_builder_ownership( $id );

		$this->assertSame( $builder, $answer );
		$this->assertSame( $builder, aafm_post_has_foreign_builder_ownership( $id, true ) );
		$this->assertSame( 0, preg_match( aafm_page_builder_content_pattern(), $content ), 'The WPBakery pattern itself does not match.' );
		$this->assertFalse( aafm_builder_ownership_allows( 'wpbakery', $answer, $post ), 'The WPBakery element tools refuse the page.' );
		$this->assertNull( aafm_restore_builder( $answer, $post, $post ), 'Restore revision does not take it for a WPBakery page.' );
	}

	public function test_content_that_only_mentions_an_inner_tag_is_not_owned(): void {
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $this->post_with( '[bt_bb_row]Hi[/bt_bb_row]' ) ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $this->post_with( '<!-- wp:pagelayer/pl_heading --><!-- /wp:pagelayer/pl_heading -->' ) ) );
		$this->assertFalse( aafm_post_has_foreign_builder_ownership( $this->post_with( '[pl_row_inner]Hi[/pl_row_inner]' ) ) );
	}

	public function test_two_builders_in_the_content_refuse_as_unknown(): void {
		$id = $this->post_with( '[vc_row]Hi[/vc_row][bt_bb_section]Hi[/bt_bb_section]' );
		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $id, true ), 'A pure read keeps the first one found.' );
	}

	public function test_a_new_marker_plus_a_content_builder_refuses_as_unknown(): void {
		$id = $this->post_with( '[bt_bb_section]Hi[/bt_bb_section]' );
		update_post_meta( $id, '_aviaLayoutBuilder_active', 'active' );
		$this->assertSame( 'unknown', aafm_post_has_foreign_builder_ownership( $id ) );
	}

	/**
	 * BeTheme prints its own sections and then the post content, so one page can hold Muffin data
	 * and WPBakery rows; a page rebuilt in WPBakery can also keep the data of the builder it left.
	 * Two owners answer unknown, and then the WPBakery tools refuse the page as well.
	 */
	public function test_a_wpbakery_page_that_also_carries_a_new_marker_is_refused_by_the_wpbakery_tools_too(): void {
		$id = $this->post_with( '[vc_row][vc_column][vc_column_text]Hi[/vc_column_text][/vc_column][/vc_row]' );
		$this->assertSame( 'wpbakery', aafm_post_has_foreign_builder_ownership( $id ) );
		$this->assertTrue( aafm_builder_ownership_allows( 'wpbakery', 'wpbakery', get_post( $id ) ) );

		update_post_meta( $id, 'mfn-page-items', 'YTowOnt9' );
		$answer = aafm_post_has_foreign_builder_ownership( $id );
		$this->assertSame( 'unknown', $answer );
		$this->assertFalse( aafm_builder_ownership_allows( 'wpbakery', $answer, get_post( $id ) ) );
	}

	public function test_owned_error_spells_the_new_builders_the_way_their_vendors_do(): void {
		$labels = array(
			'enfold'            => 'Enfold',
			'thrive-architect'  => 'Thrive Architect',
			'siteorigin'        => 'SiteOrigin',
			'themify-builder'   => 'Themify Builder',
			'live-composer'     => 'Live Composer',
			'seedprod'          => 'SeedProd',
			'zion-builder'      => 'Zion Builder',
			'droip'             => 'Droip',
			'betheme'           => 'BeTheme',
			'nicepage'          => 'Nicepage',
			'colibri'           => 'Colibri',
			'pagelayer'         => 'Pagelayer',
			'bold-page-builder' => 'Bold Page Builder',
		);
		foreach ( $labels as $slug => $label ) {
			$this->assertSame( $label, aafm_page_builder_label( $slug ) );
			$this->assertContains( $slug, aafm_page_builder_slugs() );
		}
		$this->assertSame(
			'This content belongs to SiteOrigin. Writing to it through this ability could have no visible effect or damage SiteOrigin\'s layout, because the builder controls how this content is stored and shown. Edit it in SiteOrigin directly.',
			aafm_page_builder_owned_error( 'siteorigin' )->get_error_message()
		);
	}

	public function test_owned_error_names_wpbakery_and_makes_no_claim_about_where_it_stores_data(): void {
		$this->assertSame(
			'This content belongs to WPBakery. Writing to it through this ability could have no visible effect or damage WPBakery\'s layout, because the builder controls how this content is stored and shown. Edit it in WPBakery directly.',
			aafm_page_builder_owned_error( 'wpbakery' )->get_error_message()
		);
		$this->assertSame(
			'This content belongs to Elementor. Writing to it through this ability could have no visible effect or damage Elementor\'s layout, because the builder controls how this content is stored and shown. Edit it in Elementor directly.',
			aafm_page_builder_owned_error( 'elementor' )->get_error_message()
		);
	}

	/**
	 * Each builder's page as the vendor itself marks it, from the vendor's own code or docs.
	 *
	 * Divi 4.27.8 writes `_et_pb_use_builder` = 'on' (includes/builder/core.php:5049). Elementor 4.4
	 * writes `_elementor_data` and `_elementor_edit_mode` = 'builder' (core/base/document.php:44-46).
	 * Beaver Builder 2.11 writes `_fl_builder_data` and `_fl_builder_enabled` (classes/
	 * class-fl-builder-model.php:867, :5963). Avada Builder 3.16.1 writes `fusion_builder_status` =
	 * 'active' (inc/class-fusion-builder.php:1736). Visual Composer 45.16 writes `vcv-pageContent`
	 * (Modules/Editors/DataAjax/Controller.php:418). Brizy 2.8 writes `brizy_enabled` as an int
	 * (editor/entity.php:149). Bricks writes `_bricks_page_content_2` and `_bricks_editor_mode`.
	 * WPBakery 9.1 keeps its layout as shortcodes in post_content. Oxygen (`ct_builder_shortcodes`,
	 * `_oxygen_data` in Oxygen 6) and Breakdance (`_breakdance_data`) are proprietary and not on
	 * hand; their keys come from third-party integrations, not vendor source.
	 *
	 * @return array<string,array{0:string,1:string,2:array<string,mixed>}>
	 */
	public static function vendor_marked_pages(): array {
		return array(
			'divi'            => array( 'divi', '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_text]Divi[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]', array( '_et_pb_use_builder' => 'on' ) ),
			'elementor'       => array(
				'elementor',
				'<p>Elementor fallback</p>',
				array(
					'_elementor_data'      => '[{"id":"e1","elType":"container"}]',
					'_elementor_edit_mode' => 'builder',
				),
			),
			'beaver-builder'  => array(
				'beaver-builder',
				'<p>Beaver fallback</p>',
				array(
					'_fl_builder_data'    => array( 'n1' => array( 'type' => 'row' ) ),
					'_fl_builder_enabled' => '1',
				),
			),
			'avada'           => array( 'avada', '[fusion_builder_container][fusion_builder_row][/fusion_builder_row][/fusion_builder_container]', array( 'fusion_builder_status' => 'active' ) ),
			'visual-composer' => array( 'visual-composer', '<p>VC output</p>', array( 'vcv-pageContent' => '{"elements":{"a1":{"tag":"textBlock"}}}' ) ),
			'brizy'           => array( 'brizy', '<p>Brizy output</p>', array( 'brizy_enabled' => 1 ) ),
			'oxygen'          => array( 'oxygen', '<p>Oxygen fallback</p>', array( 'ct_builder_shortcodes' => '[ct_section ct_options=\'{"ct_id":2}\'][/ct_section]' ) ),
			'oxygen-6'        => array( 'oxygen', '<p>Oxygen fallback</p>', array( '_oxygen_data' => '{"tree_json_string":"{\"root\":{}}"}' ) ),
			'breakdance'      => array( 'breakdance', '<p>Breakdance fallback</p>', array( '_breakdance_data' => '{"tree_json_string":"{\"root\":{}}"}' ) ),
			'bricks'          => array(
				'bricks',
				'<p>Bricks fallback</p>',
				array(
					'_bricks_page_content_2' => array(
						array(
							'id'   => 'abcdef',
							'name' => 'section',
						),
					),
					'_bricks_editor_mode'    => 'bricks',
				),
			),
			'wpbakery'        => array( 'wpbakery', '[vc_row][vc_column][vc_column_text]WPBakery[/vc_column_text][/vc_column][/vc_row]', array() ),
			// Added in 1.13.2. Each page is marked the way the vendor source read for the marker map marks it.
			'enfold'          => array(
				'enfold',
				'<p>Enfold fallback</p>',
				array(
					'_aviaLayoutBuilder_active'   => 'active',
					'_aviaLayoutBuilderCleanData' => '[av_textblock]Enfold[/av_textblock]',
				),
			),
			'thrive'          => array(
				'thrive-architect',
				'<p>Thrive fallback</p>',
				array(
					'tcb_editor_enabled' => '1',
					'tve_updated_post'   => '<div class="thrv_wrapper">Thrive</div>',
				),
			),
			'siteorigin'      => array(
				'siteorigin',
				'<p>SiteOrigin fallback</p>',
				array(
					'panels_data' => array(
						'widgets' => array( array( 'text' => 'SiteOrigin' ) ),
						'grids'   => array( array( 'cells' => 1 ) ),
					),
				),
			),
			'themify'         => array( 'themify-builder', '<p>Themify text</p>', array( '_themify_builder_settings_json' => '[{"element_id":"a1","cols":[]}]' ) ),
			'live-composer'   => array( 'live-composer', '<p>Live Composer fallback</p>', array( 'dslc_code' => '[dslc_modules_section][/dslc_modules_section]' ) ),
			'seedprod'        => array( 'seedprod', '<div class="sp-el-section">SeedProd</div>', array( '_seedprod_page' => '1' ) ),
			'zion-builder'    => array( 'zion-builder', '<p>Zion fallback</p>', array( '_zionbuilder_page_status' => 'enabled' ) ),
			'droip'           => array( 'droip', '<p>Droip fallback</p>', array( 'droip_editor_mode' => 'droip' ) ),
			'betheme'         => array( 'betheme', '<p>BeTheme text</p>', array( 'mfn-page-items' => 'YToxOntpOjA7YToxOntzOjQ6InR5cGUiO3M6Nzoic2VjdGlvbiI7fX0=' ) ),
			'nicepage'        => array( 'nicepage', '<p>Nicepage fallback</p>', array( '_np_html' => '<section class="u-section-1"></section>' ) ),
			'colibri'         => array( 'colibri', '<div class="colibri-page">Colibri</div>', array( 'extend_builder' => array( 'json' => 4711 ) ) ),
			'pagelayer'       => array( 'pagelayer', '<!-- wp:pagelayer/pl_row --><!-- wp:pagelayer/pl_col --><!-- /wp:pagelayer/pl_col --><!-- /wp:pagelayer/pl_row -->', array() ),
			'bold'            => array( 'bold-page-builder', '[bt_bb_section][bt_bb_row][bt_bb_column]Bold[/bt_bb_column][/bt_bb_row][/bt_bb_section]', array() ),
		);
	}

	/**
	 * A page marked the way its vendor marks it is refused by update-page and replace-in-post.
	 *
	 * @dataProvider vendor_marked_pages
	 *
	 * @param string              $builder Expected owner.
	 * @param string              $body    Stored body.
	 * @param array<string,mixed> $markers Meta key => value, as the vendor writes them.
	 */
	public function test_a_page_marked_the_vendors_own_way_is_refused( string $builder, string $body, array $markers ): void {
		$this->acting_as( 'administrator' );
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $body,
			)
		);
		foreach ( $markers as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		$stored = get_post( $id )->post_content;

		$this->assertSame( $builder, aafm_post_has_foreign_builder_ownership( $id ) );
		$update = aafm_exec_update_page(
			array(
				'page_id' => $id,
				'content' => '<p>Overwritten.</p>',
			)
		);
		$this->assertWPError( $update, $builder );
		$this->assertSame( 'aafm_page_builder_owned', $update->get_error_code(), $builder );
		$this->assertSame( aafm_page_builder_owned_error( $builder )->get_error_message(), $update->get_error_message(), $builder );

		$replace = aafm_exec_replace_in_post(
			array(
				'post_id' => $id,
				'search'  => substr( $stored, 0, 3 ),
				'replace' => 'XYZ',
			)
		);
		$this->assertWPError( $replace, $builder );
		$this->assertSame( 'aafm_page_builder_owned', $replace->get_error_code(), $builder );

		clean_post_cache( $id );
		$this->assertSame( $stored, get_post( $id )->post_content, 'Nothing was written on the ' . $builder . ' page.' );
	}

	public function test_the_divi_marker_is_hard_blocked_from_the_meta_tools(): void {
		$this->assertTrue( aafm_hard_blocked_meta_key( '_et_pb_use_builder' ) );
	}

	public function test_the_new_builders_are_named_in_descriptions(): void {
		$names = aafm_page_builder_names();
		foreach ( array( 'WPBakery', 'Bricks', 'Oxygen', 'Breakdance', 'Brizy', 'Enfold', 'Thrive Architect', 'SiteOrigin', 'Themify Builder', 'Live Composer', 'SeedProd', 'Zion Builder', 'Droip', 'BeTheme', 'Nicepage', 'Colibri', 'Pagelayer', 'Bold Page Builder' ) as $label ) {
			$this->assertStringContainsString( $label, $names );
		}
	}
}

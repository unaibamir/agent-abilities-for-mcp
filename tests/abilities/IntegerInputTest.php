<?php
/**
 * An integer argument reaches the ability as the integer the caller sent.
 *
 * WordPress 7.2 sanitizes ability input against its schema inside WP_Ability::prepare_input(), on
 * every path (core's execute() and the MCP adapter's permission check alike). For a type list,
 * rest_sanitize_value_from_schema() casts to the FIRST listed type the value matches, and an
 * integer matches `number`. So a value schema listing `number` before `integer` turned 5 into 5.0
 * and 12345678901234567 into 12345678901234568.0: a meta write stored a different number than the
 * caller sent, with no error. Listing `integer` first keeps integers whole; floats and strings
 * still match their own types.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;

final class IntegerInputTest extends TestCase {

	/**
	 * Input schemas that carry a number-or-integer value list, at minimum: post meta, user meta, term
	 * meta, and the meta map on post and page writes. A floor, so the sweep cannot pass by walking nothing.
	 */
	private const MIXED_TYPE_FLOOR = 4;

	public function set_up(): void {
		parent::set_up();
		$this->in_action( 'wp_abilities_api_categories_init', 'aafm_register_categories' );
	}

	public function test_a_large_integer_meta_value_is_stored_exactly_through_core_execute(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'external_id' ) );
		$this->register_enabled( array( 'aafm/update-post-meta' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		$result = wp_get_ability( 'aafm/update-post-meta' )->execute(
			array(
				'post_id'  => $id,
				'meta_key' => 'external_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 12345678901234567,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( '12345678901234567', get_post_meta( $id, 'external_id', true ) );
	}

	public function test_every_input_type_list_names_integer_before_number(): void {
		$this->register_enabled( array_keys( aafm_get_abilities_registry() ) );

		$checked = 0;
		$wrong   = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( 0 !== strpos( $ability->get_name(), 'aafm/' ) ) {
				continue;
			}
			$this->walk( (array) $ability->get_input_schema(), $ability->get_name(), $checked, $wrong );
		}

		$this->assertGreaterThanOrEqual( self::MIXED_TYPE_FLOOR, $checked, 'The sweep walked too few mixed type lists to mean anything.' );
		$this->assertSame( array(), $wrong, 'These input type lists cast an integer to a float on WordPress 7.2.' );
	}

	/**
	 * Walk a schema, counting every type list that holds both number and integer.
	 *
	 * @param array<mixed> $schema  Schema node.
	 * @param string       $path    Where the node sits, for the failure message.
	 * @param int          $checked Running count of mixed type lists seen.
	 * @param list<string> $wrong   Paths whose list names number first.
	 */
	private function walk( array $schema, string $path, int &$checked, array &$wrong ): void {
		$type = $schema['type'] ?? null;
		if ( is_array( $type ) && in_array( 'number', $type, true ) ) {
			++$checked;
			$integer = array_search( 'integer', $type, true );
			if ( false === $integer || $integer > array_search( 'number', $type, true ) ) {
				$wrong[] = $path;
			}
		}
		foreach ( $schema as $key => $child ) {
			if ( is_array( $child ) ) {
				$this->walk( $child, $path . '.' . $key, $checked, $wrong );
			}
		}
	}
}

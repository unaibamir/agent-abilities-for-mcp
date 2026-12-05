<?php
/**
 * A bridged permission check sees the input the foreign ability's own execute() will see.
 *
 * WordPress 7.2 prepares input (normalize, validate, sanitize) inside execute() before the permission
 * callback runs, and asks direct callers of check_permissions() to do the same. The wrapper's schema
 * is a flattened copy of the foreign one, so the two can cast a value differently: here the foreign
 * schema is anyOf a lowercase string or an integer, the copy says string or integer, and "5" stays a
 * string under the copy while the foreign ability casts it to 5. The bridge now prepares the input on
 * the foreign ability itself before asking it, on the call path and on the discovery probe. Input the
 * foreign ability refuses is asked with the forwarded input on both paths, so the answer is the
 * foreign plugin's own: a denial when it denies, and its input error when it permits the caller.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;

final class BridgePreparedPermissionTest extends TestCase {

	private const SLUG    = 'preparefix/count-things';
	private const PERMITS = 'preparefix/label-things';

	/**
	 * A lowercase word or an integer. The flattened copy keeps only the two types.
	 *
	 * @return array<string,mixed>
	 */
	private static function union_schema(): array {
		return array(
			'type'  => 'object',
			'anyOf' => array(
				array(
					'type'       => 'object',
					'properties' => array(
						'count' => array(
							'type'    => 'string',
							'pattern' => '^[a-z]+$',
						),
					),
				),
				array(
					'type'       => 'object',
					'properties' => array( 'count' => array( 'type' => 'integer' ) ),
				),
			),
		);
	}

	public function set_up(): void {
		parent::set_up();
		if ( ! method_exists( 'WP_Ability', 'prepare_input' ) ) {
			$this->markTestSkipped( 'Ability input is prepared before the permission check from WordPress 7.2.' );
		}
		$this->in_action( 'wp_abilities_api_categories_init', 'aafm_register_categories' );
		$this->in_action(
			'wp_abilities_api_categories_init',
			static function (): void {
				wp_register_ability_category(
					'prepare-fixture',
					array(
						'label'       => 'Prepare fixture',
						'description' => 'Throwaway fixture.',
					)
				);
			}
		);
		$this->in_action(
			'wp_abilities_api_init',
			static function (): void {
				wp_register_ability(
					'preparefix/open-door',
					array(
						'label'               => 'Open door',
						'description'         => 'Fixture.',
						'category'            => 'prepare-fixture',
						'input_schema'        => array(
							'type'       => 'object',
							'properties' => array( 'title' => array( 'type' => 'string' ) ),
							'required'   => array( 'title' ),
						),
						'execute_callback'    => static fn() => array(),
						'permission_callback' => '__return_true',
					)
				);
				wp_register_ability(
					self::SLUG,
					array(
						'label'               => 'Count things',
						'description'         => 'Fixture.',
						'category'            => 'prepare-fixture',
						'input_schema'        => self::union_schema(),
						'execute_callback'    => static fn( $input ) => array( 'count' => $input['count'] ?? null ),
						// The foreign plugin allows an integer count only.
						'permission_callback' => static fn( $input ) => is_int( $input['count'] ?? null ),
						'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
					)
				);
				wp_register_ability(
					self::PERMITS,
					array(
						'label'               => 'Label things',
						'description'         => 'Fixture.',
						'category'            => 'prepare-fixture',
						'input_schema'        => self::union_schema(),
						'execute_callback'    => static fn( $input ) => array( 'count' => $input['count'] ?? null ),
						// The foreign plugin allows every caller.
						'permission_callback' => '__return_true',
						'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
					)
				);
			}
		);
		update_option( 'aafm_enabled_bridged_abilities', array( self::SLUG, self::PERMITS ) );
		$this->in_action( 'wp_abilities_api_init', 'aafm_register_enabled_bridged_abilities' );
		$this->acting_as( 'administrator' );
	}

	public function tear_down(): void {
		foreach ( array( aafm_bridge_tool_name( self::SLUG ), aafm_bridge_tool_name( self::PERMITS ), self::SLUG, self::PERMITS, 'preparefix/open-door' ) as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		if ( wp_has_ability_category( 'prepare-fixture' ) ) {
			wp_unregister_ability_category( 'prepare-fixture' );
		}
		delete_option( 'aafm_enabled_bridged_abilities' );
		parent::tear_down();
	}

	public function test_the_copy_and_the_foreign_schema_cast_the_value_differently(): void {
		$foreign = wp_get_ability( self::SLUG )->prepare_input( array( 'count' => '5' ) );
		$copy    = wp_get_ability( aafm_bridge_tool_name( self::SLUG ) )->prepare_input( array( 'count' => '5' ) );

		$this->assertSame( array( 'count' => 5 ), $foreign, 'Fixture: the foreign ability casts "5" to 5.' );
		$this->assertSame( array( 'count' => '5' ), $copy, 'Fixture: the flattened copy keeps "5" a string.' );
	}

	public function test_a_call_the_foreign_ability_permits_is_permitted_through_the_bridge(): void {
		$result = wp_get_ability( aafm_bridge_tool_name( self::SLUG ) )->execute( array( 'count' => '5' ) );

		$this->assertSame( array( 'count' => 5 ), $result );
	}

	public function test_discovery_asks_the_foreign_ability_with_its_own_prepared_input(): void {
		$this->assertSame( 'allow', aafm_bridge_permission_state( self::SLUG, array( 'count' => '5' ) ) );
		$this->assertSame( 'allow', aafm_bridge_permission_state( 'preparefix/open-door', array() ), 'The id-free probe is still asked when the foreign schema refuses it, as before 7.2.' );
	}

	public function test_input_the_foreign_ability_refuses_gets_its_input_error_when_its_callback_permits(): void {
		$input   = array( 'count' => 'ABC' );
		$wrapper = wp_get_ability( aafm_bridge_tool_name( self::PERMITS ) );
		$this->assertTrue( is_wp_error( aafm_bridge_permission_input( wp_get_ability( self::PERMITS ), $input ) ), 'Fixture: the foreign schema refuses an uppercase count.' );
		$this->assertSame( $input, $wrapper->prepare_input( $input ), 'Fixture: the flattened copy accepts it.' );

		$result = $wrapper->execute( $input );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code(), 'The foreign plugin permits the caller, so the answer is its input error, not a denial.' );
	}

	public function test_input_the_foreign_ability_refuses_is_still_denied_when_its_callback_denies(): void {
		$result = wp_get_ability( aafm_bridge_tool_name( self::SLUG ) )->execute( array( 'count' => 'ABC' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}
}

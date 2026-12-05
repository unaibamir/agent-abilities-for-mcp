<?php
/**
 * Governed post-meta abilities: the shared per-object + per-key gate, and the
 * scalar-only read path that refuses to leak arrays/serialized blobs.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;
use WP_Error;

final class PostMetaTest extends TestCase {

	public function test_get_meta_happy_path_and_gates(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_type'   => 'post',
			)
		);
		update_post_meta( $id, 'subtitle', 'A scalar' );

		$this->assertTrue(
			aafm_perm_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		$this->assertSame(
			array(
				'post_id'  => $id,
				'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'A scalar',
			),
			aafm_exec_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		$this->assertFalse(
			aafm_perm_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'unlisted', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		$this->assertFalse(
			aafm_perm_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => '_edit_lock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
	}

	public function test_get_meta_refuses_non_scalar_value(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'data' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );
		update_post_meta( $id, 'data', array( 'x' => 1 ) );
		$this->assertInstanceOf(
			WP_Error::class,
			aafm_exec_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'data', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
	}

	public function test_get_meta_denies_other_authors_post(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = self::factory()->post->create( array( 'post_author' => $owner ) );
		update_post_meta( $id, 'subtitle', 'x' );
		wp_set_current_user( $other );
		$this->assertFalse(
			aafm_perm_get_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
	}

	public function test_perm_callback_returns_false_on_empty_input(): void {
		$this->assertFalse( aafm_perm_get_post_meta( array() ) );
	}

	public function test_update_meta_writes_scalar_and_blocks_array(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		$this->assertTrue(
			aafm_perm_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => 'x',
				)
			)
		);
		aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'New <b>title</b>',
			)
		);
		$this->assertSame( 'New title', get_post_meta( $id, 'subtitle', true ) );
		$this->assertInstanceOf(
			WP_Error::class,
			aafm_exec_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => array( 1 ),
				)
			)
		);
	}

	public function test_update_meta_denies_blocked_and_other_author(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = self::factory()->post->create( array( 'post_author' => $owner ) );
		wp_set_current_user( $other );
		$this->assertFalse(
			aafm_perm_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => 'x',
				)
			)
		);
		wp_set_current_user( $owner );
		$this->assertFalse(
			aafm_perm_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => '_edit_lock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => 'x',
				)
			)
		);
		$this->assertFalse(
			aafm_perm_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'unlisted', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => 'x',
				)
			)
		);
	}

	public function test_update_meta_idempotent_resend_of_non_string_scalars(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'count', 'ratio', 'flag' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		foreach ( array(
			'count' => 7,
			'ratio' => 1.5,
			'flag'  => true,
		) as $key => $val ) {
			$first = aafm_exec_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => $val,
				)
			);
			$this->assertIsArray( $first, "first write of $key should succeed" );
			// Re-send the identical value: update_post_meta no-ops (returns false). The
			// read-back guard must NOT treat that as a failure.
			$second = aafm_exec_update_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					'value'    => $val,
				)
			);
			$this->assertIsArray( $second, "idempotent re-send of $key must not error" );
			$this->assertArrayHasKey( 'value', $second );
		}
	}

	public function test_update_meta_response_reflects_stored_value(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_upper' ) );
		register_post_meta(
			'post',
			'aafm_upper',
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => static fn( $v ) => is_string( $v ) ? strtoupper( $v ) : $v,
			)
		);
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		$result = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_upper', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'hello',
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( get_post_meta( $id, 'aafm_upper', true ), $result['value'] );
		$this->assertSame( 'HELLO', $result['value'] );
		unregister_post_meta( 'post', 'aafm_upper' );
	}

	public function test_delete_meta_removes_key(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );
		update_post_meta( $id, 'subtitle', 'gone' );
		$this->assertSame(
			array(
				'deleted'      => true,
				'status'       => 'deleted',
				'previous'     => 'gone',
				'acknowledged' => true,
				'observed'     => array(
					'exists' => false,
					'count'  => 0,
				),
			),
			aafm_exec_delete_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		$this->assertSame( '', get_post_meta( $id, 'subtitle', true ) );
	}

	public function test_delete_meta_gates_block_and_other_author(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = self::factory()->post->create( array( 'post_author' => $owner ) );
		update_post_meta( $id, 'subtitle', 'x' );
		wp_set_current_user( $other );
		$this->assertFalse(
			aafm_perm_delete_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'subtitle', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		wp_set_current_user( $owner );
		$this->assertFalse(
			aafm_perm_delete_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => '_edit_lock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
		$this->assertFalse(
			aafm_perm_delete_post_meta(
				array(
					'post_id'  => $id,
					'meta_key' => 'unlisted', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				)
			)
		);
	}

	public function test_meta_abilities_registered(): void {
		$reg = aafm_get_abilities_registry();
		$this->assertArrayHasKey( 'aafm/get-post-meta', $reg );
		$this->assertArrayHasKey( 'aafm/update-post-meta', $reg );
		$this->assertArrayHasKey( 'aafm/delete-post-meta', $reg );
	}

	/**
	 * Every page-builder ownership marker (includes/page-builder-
	 * guard.php) must be absolutely blocked from update-post-meta/delete-post-meta, even when the
	 * operator has exposed every other meta key via `*` - clearing a marker (e.g.
	 * fusion_builder_status) let aafm_exec_update_post()'s ownership check pass on the very next
	 * call and write through the refusal guard entirely.
	 */
	public function test_page_builder_marker_keys_are_hard_blocked_even_with_star_exposed(): void {
		update_option( 'aafm_allowed_meta_keys', array( '*' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$id = self::factory()->post->create();
		update_post_meta( $id, 'fusion_builder_status', 'active' );

		foreach ( array_keys( aafm_page_builder_markers() ) as $marker_key ) {
			$this->assertFalse(
				aafm_perm_update_post_meta(
					array(
						'post_id'  => $id,
						'meta_key' => $marker_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					)
				),
				"$marker_key must be hard-blocked from update-post-meta even with * exposed."
			);
			$this->assertFalse(
				aafm_perm_delete_post_meta(
					array(
						'post_id'  => $id,
						'meta_key' => $marker_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
					)
				),
				"$marker_key must be hard-blocked from delete-post-meta even with * exposed."
			);
		}

		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'fusion_builder_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => '',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'active', get_post_meta( $id, 'fusion_builder_status', true ), 'The marker must survive an attempted clear untouched.' );
	}

	/**
	 * The write-confirmation guard only checked `false ===
	 * update_post_meta(...)`, so a metadata filter that short-circuits update_post_metadata to a
	 * truthy value bypassed the write entirely while the guard never noticed - the write reported
	 * success and returned the old stored value.
	 */
	public function test_update_meta_returns_an_error_when_the_write_is_vetoed(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );
		update_post_meta( $id, 'aafm_note', 'old value' );

		$veto = static fn() => true;
		add_filter( 'update_post_metadata', $veto, 10, 0 );
		$out  = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'new value',
			)
		);
		remove_filter( 'update_post_metadata', $veto, 10 );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A vetoed meta write must return an error, not a success reporting the old value.'
		);
	}

	/**
	 * The confirmation guard compared the fresh read against the plugin's own
	 * pre-write intent, so a site-registered sanitize_post_meta_{key} callback (register_meta()'s
	 * sanitize_callback lands there, exactly like update_metadata() itself runs on every meta
	 * write) that legitimately normalizes the value on save was indistinguishable from a filter
	 * vetoing the write, and the ability returned a false error even though the write landed
	 * exactly as the site's own sanitizer defines "landed".
	 */
	public function test_update_meta_confirms_a_legitimate_sanitize_meta_normalization(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		// A site-registered sanitizer that appends a fixed suffix, the same shape as a vendor
		// plugin's own meta normalization (trimming, casting, or otherwise reshaping the value on
		// its way into storage).
		$normalize = static fn( $value ) => $value . '-normalized';
		add_filter( 'sanitize_post_meta_aafm_note', $normalize );
		$out       = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'new value',
			)
		);
		remove_filter( 'sanitize_post_meta_aafm_note', $normalize );

		$this->assertIsArray(
			$out,
			'A write that landed in its sanitizer-normalized form must not be reported as an unconfirmed write.'
		);
		$this->assertSame(
			'new value-normalized',
			get_post_meta( $id, 'aafm_note', true ),
			'precondition: the registered sanitizer must have actually normalized the stored value.'
		);
		$this->assertSame( 'new value-normalized', $out['value'], 'The response must reflect the value actually stored, not the caller\'s pre-normalization intent.' );
	}

	/**
	 * "nothing was asked to change" used to be judged from the raw values
	 * alone ($intended === $old), blind to whether $old was already in the site's own canonical
	 * form. Resubmitting the literal value already stored, when that value is NOT canonical, is a
	 * real ask (the sanitizer should still normalize it) - a persistence veto that blocks even
	 * that canonicalization must not be waved through as a confirmed no-op just because the raw
	 * input happened to match what was already there.
	 */
	public function test_update_meta_rejects_a_veto_that_blocks_canonicalization_of_a_same_value_resubmission(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		// Stored value is deliberately NOT canonical yet - set before the sanitizer below is
		// registered, so this write is not itself normalized.
		update_post_meta( $id, 'aafm_note', 'old' );

		$normalize = static fn( $value ) => strtoupper( (string) $value );
		add_filter( 'sanitize_post_meta_aafm_note', $normalize );

		// A persistence veto blocks the write outright, so storage never moves off the
		// non-canonical 'old' - simulating a filter (or a write conflict) that keeps the old row
		// exactly as it was, canonicalization included.
		$veto = static fn() => true;
		add_filter( 'update_post_metadata', $veto, 10, 0 );

		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'old',
			)
		);

		remove_filter( 'update_post_metadata', $veto, 10 );
		remove_filter( 'sanitize_post_meta_aafm_note', $normalize );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A veto that blocks the canonicalization of a same-value resubmission must not be reported as a confirmed no-op.'
		);
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ), 'precondition: the veto must have genuinely kept the non-canonical value in place.' );
	}

	/**
	 * The confirmation guard used to run sanitize_meta() against
	 * wp_slash( $intended ) and then unslash the sanitizer's OUTPUT, but core's own
	 * update_metadata() unslashes the incoming value and THEN sanitizes it - the guard was
	 * feeding a slash-sensitive registered sanitizer a different input than core's own call ever
	 * sees. A value containing an apostrophe (which wp_slash() escapes with a backslash) exposed
	 * the mismatch: the guard's recomputation saw a backslash-quote sequence the real write never
	 * did, and a sanitizer keyed on that saw two different inputs and produced two different
	 * outputs, so a write that landed exactly as core's own sanitizer defines "landed" was
	 * reported as unconfirmed.
	 */
	public function test_update_meta_confirms_a_write_whose_value_contains_a_quote_and_backslash(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		// A sanitizer that behaves differently when it sees a backslash immediately before a
		// quote - the exact input a slashed-then-sanitized value would carry that an
		// unslashed-then-sanitized value never would.
		$slash_sensitive = static function ( $value ) {
			return ( is_string( $value ) && false !== strpos( $value, "\\'" ) ) ? 'SAW_A_SLASHED_QUOTE' : $value;
		};
		add_filter( 'sanitize_post_meta_aafm_note', $slash_sensitive );
		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => "O'Reilly",
			)
		);
		remove_filter( 'sanitize_post_meta_aafm_note', $slash_sensitive );

		$this->assertIsArray(
			$out,
			'A write whose value contains a quote must not be misjudged as unconfirmed because the guard fed the sanitizer a slashed form the real write never used.'
		);
		$this->assertSame(
			"O'Reilly",
			get_post_meta( $id, 'aafm_note', true ),
			"precondition: the sanitizer must not have fired, since core's own call never sees a slashed value here."
		);
		$this->assertSame( "O'Reilly", $out['value'] );
	}

	/**
	 * Note: aafm_sanitize_meta_value()'s coercion-to-array probe used to always pass
	 * the literal string 'post' as the object subtype, so a sanitize_callback registered for a
	 * page (or any other non-'post' type) never reached the subtype-specific hook the probe
	 * checked - the value's own documented scalar-only guarantee did not actually apply to it.
	 */
	public function test_update_post_meta_catches_a_page_specific_array_coercion(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$id = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_type'   => 'page',
			)
		);

		register_post_meta(
			'page',
			'aafm_note',
			array(
				'single'            => true,
				'sanitize_callback' => static fn() => array( 'evil' => 1 ),
			)
		);
		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'new value',
			)
		);
		unregister_post_meta( 'page', 'aafm_note' );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A page-registered sanitizer that coerces the value to an array must be caught, not silently allowed through because the preliminary probe checked the wrong post type.'
		);
	}

	/**
	 * The probe and the confirmation guard used to resolve the object
	 * subtype from get_post_type( $id ) directly, bypassing core's own get_object_subtype()
	 * and the get_object_subtype_post filter it runs through. A site remapping a post's write-
	 * time subtype (a multi-tenant plugin scoping meta by a virtual subtype, for example) was
	 * invisible to both, so a sanitize_callback registered for the REMAPPED subtype could coerce
	 * a scalar into an array while this plugin's own boundary still checked the wrong subtype.
	 */
	public function test_update_post_meta_honours_a_get_object_subtype_post_filter(): void {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		// A regular 'post' whose write-time subtype a site remaps to 'tenant' - never a real
		// registered post type, so this can only be caught by following the filter, not by
		// reading get_post_type() directly.
		$id = self::factory()->post->create( array( 'post_author' => $author ) );

		$remap = static fn() => 'tenant';
		add_filter( 'get_object_subtype_post', $remap );
		register_post_meta(
			'tenant',
			'aafm_note',
			array(
				'single'            => true,
				'sanitize_callback' => static fn() => array( 'evil' => 1 ),
			)
		);
		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'new value',
			)
		);
		unregister_post_meta( 'tenant', 'aafm_note' );
		remove_filter( 'get_object_subtype_post', $remap );

		$this->assertInstanceOf(
			WP_Error::class,
			$out,
			'A sanitize_callback registered for a get_object_subtype_post-remapped subtype must be caught, not missed because the probe read get_post_type() instead of following the filter.'
		);
	}

	/**
	 * An author's post with `aafm_note` allowlisted, the current user set to that author.
	 *
	 * @return int Post id.
	 */
	private function note_post(): int {
		update_option( 'aafm_allowed_meta_keys', array( 'aafm_note' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		return self::factory()->post->create( array( 'post_author' => $author ) );
	}

	/**
	 * Run update-post-meta for `aafm_note`.
	 *
	 * @param int   $id    Post id.
	 * @param mixed $value Value.
	 * @return array<string,mixed>|WP_Error
	 */
	private function update_note( int $id, $value ) {
		return aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => $value,
			)
		);
	}

	/**
	 * Run delete-post-meta for `aafm_note`.
	 *
	 * @param int $id Post id.
	 * @return array<string,mixed>|WP_Error
	 */
	private function delete_note( int $id ) {
		return aafm_exec_delete_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
			)
		);
	}

	/**
	 * Assert an error with the ability's code, the status's message and identifier-only data.
	 *
	 * @param mixed  $out     The ability result.
	 * @param string $status  Expected status.
	 * @param string $message Expected message.
	 * @param int    $id      Post id.
	 */
	private function assert_meta_error( $out, string $status, string $message, int $id ): void {
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'aafm_error', $out->get_error_code() );
		$this->assertSame( $message, $out->get_error_message() );
		$this->assertSame(
			array(
				'status'    => $status,
				'kind'      => 'post_meta',
				'object_id' => $id,
				'key'       => 'aafm_note',
			),
			$out->get_error_data()
		);
	}

	public function test_update_meta_reports_written_with_the_previous_value(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$this->assertSame(
			array(
				'post_id'      => $id,
				'meta_key'     => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- response array key.
				'value'        => 'new',
				'status'       => 'written',
				'previous'     => 'old',
				'acknowledged' => true,
				'observed'     => array(
					'exists' => true,
					'count'  => 1,
				),
			),
			$this->update_note( $id, 'new' )
		);
	}

	public function test_update_meta_reports_unchanged_with_no_write(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$this->assertSame(
			array(
				'post_id'  => $id,
				'meta_key' => 'aafm_note', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- response array key.
				'value'    => 'old',
				'status'   => 'unchanged',
				'previous' => 'old',
			),
			$this->update_note( $id, 'old' )
		);
	}

	public function test_update_meta_under_a_veto_false_filter_returns_the_refused_error(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );
		add_filter( 'update_post_metadata', '__return_false' );
		$out = $this->update_note( $id, 'new' );
		remove_filter( 'update_post_metadata', '__return_false' );

		$this->assert_meta_error( $out, 'refused', 'The site refused or failed the write; read the key to see its current state.', $id );
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ) );
	}

	public function test_update_meta_under_a_veto_true_filter_returns_the_unconfirmed_error(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );
		add_filter( 'update_post_metadata', '__return_true' );
		$out = $this->update_note( $id, 'new' );
		remove_filter( 'update_post_metadata', '__return_true' );

		$this->assert_meta_error( $out, 'unconfirmed', 'The write could not be confirmed; read the key to see its current state.', $id );
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ) );
	}

	public function test_update_meta_with_a_failed_read_back_returns_the_unconfirmed_error(): void {
		global $wpdb;
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$suppressed = $wpdb->suppress_errors( true );
		$armed      = false;
		$arm        = static function () use ( &$armed ): void {
			$armed = true;
		};
		add_action( 'updated_post_meta', $arm );
		$fail = static function ( string $query ) use ( &$armed, $wpdb ): string {
			return ( $armed && false !== strpos( $query, $wpdb->postmeta ) && 0 === stripos( ltrim( $query ), 'SELECT' ) ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		ob_start();
		$out = $this->update_note( $id, 'new' );
		ob_end_clean();
		remove_filter( 'query', $fail );
		remove_action( 'updated_post_meta', $arm );
		$wpdb->suppress_errors( $suppressed );

		$this->assert_meta_error( $out, 'unconfirmed', 'The write could not be confirmed; read the key to see its current state.', $id );
		wp_cache_delete( $id, 'post_meta' );
		$this->assertSame( 'new', get_post_meta( $id, 'aafm_note', true ), 'the write itself landed' );
	}

	public function test_delete_meta_reports_deleted_with_the_previous_value(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$this->assertSame(
			array(
				'deleted'      => true,
				'status'       => 'deleted',
				'previous'     => 'old',
				'acknowledged' => true,
				'observed'     => array(
					'exists' => false,
					'count'  => 0,
				),
			),
			$this->delete_note( $id )
		);
	}

	public function test_delete_meta_of_an_absent_key_reports_absent(): void {
		$id = $this->note_post();

		$this->assertSame(
			array(
				'deleted' => true,
				'status'  => 'absent',
			),
			$this->delete_note( $id )
		);
	}

	public function test_delete_meta_with_a_surviving_row_returns_the_refused_error(): void {
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );
		add_filter( 'delete_post_metadata', '__return_true' );
		$out = $this->delete_note( $id );
		remove_filter( 'delete_post_metadata', '__return_true' );

		$this->assert_meta_error( $out, 'refused', 'The site refused or failed the delete; read the key to see its current state.', $id );
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ) );
	}

	public function test_delete_meta_with_a_failed_baseline_read_returns_the_read_failed_error(): void {
		global $wpdb;
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$suppressed = $wpdb->suppress_errors( true );
		ob_start();
		$out = QueryFaultInjector::fail_query(
			$wpdb->postmeta,
			function () use ( $id ) {
				return $this->delete_note( $id );
			}
		);
		ob_end_clean();
		$wpdb->suppress_errors( $suppressed );

		$this->assert_meta_error( $out, 'read_failed', 'The current value could not be read, so nothing was deleted. Try again.', $id );
		wp_cache_delete( $id, 'post_meta' );
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ) );
	}

	/**
	 * `value` is read through core after the write, exactly as get_post_meta( ..., true )
	 * reads it, so a read filter shapes it as it always has, on written and on unchanged.
	 */
	public function test_update_post_meta_value_is_read_through_core_with_its_filters(): void {
		global $wpdb;
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', '7' );
		$table  = $wpdb->postmeta;
		$column = 'post_id';
		$as_int = static function ( $value, $object_id, $meta_key, $single ) use ( $wpdb, $table, $column ) {
			if ( 'aafm_note' !== $meta_key ) {
				return $value;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE %i = %d AND meta_key = %s', $table, $column, $object_id, $meta_key ) );
			if ( null === $stored ) {
				return $value;
			}
			return $single ? (int) $stored : array( (int) $stored );
		};
		add_filter( 'get_post_metadata', $as_int, 10, 4 );

		$unchanged = $this->update_note( $id, '7' );
		$written   = $this->update_note( $id, '8' );
		$core      = get_post_meta( $id, 'aafm_note', true );

		remove_filter( 'get_post_metadata', $as_int, 10 );

		$this->assertSame( 'unchanged', $unchanged['status'] );
		$this->assertSame( 7, $unchanged['value'] );
		$this->assertSame( 'written', $written['status'] );
		$this->assertSame( 8, $written['value'] );
		$this->assertSame( $core, $written['value'] );
	}

	/**
	 * A failed load on that response read is an error, never a made-up value.
	 */
	public function test_update_post_meta_with_its_response_read_faulted_returns_the_unconfirmed_error(): void {
		global $wpdb;
		foreach ( array( 'no-flush', 'real-error' ) as $shape ) {
			$id = $this->note_post();
			update_post_meta( $id, 'aafm_note', 'old' );
			$run        = function () use ( $id ) {
				return $this->update_note( $id, 'old' );
			};
			$needle     = array( 'meta_key, meta_value FROM', $wpdb->postmeta, ' IN (' );
			$suppressed = $wpdb->suppress_errors( true );
			\AAFM\Tests\Support\QueryFaultInjector::reset_fired_count();
			ob_start();
			$out = 'no-flush' === $shape
				? \AAFM\Tests\Support\QueryFaultInjector::fail_query( $needle, $run )
				: \AAFM\Tests\Support\QueryFaultInjector::break_query_with_real_error( $needle, $run );
			ob_end_clean();
			$wpdb->suppress_errors( $suppressed );

			$this->assertGreaterThan( 0, \AAFM\Tests\Support\QueryFaultInjector::fired_count(), $shape );
			$this->assert_meta_error( $out, 'unconfirmed', 'The write could not be confirmed; read the key to see its current state.', $id );
		}
	}

	public function test_update_post_meta_with_a_failed_baseline_read_returns_the_read_failed_error(): void {
		global $wpdb;
		$id = $this->note_post();
		update_post_meta( $id, 'aafm_note', 'old' );

		$suppressed = $wpdb->suppress_errors( true );
		ob_start();
		$out = \AAFM\Tests\Support\QueryFaultInjector::fail_query(
			$wpdb->postmeta,
			function () use ( $id ) {
				return $this->update_note( $id, 'new' );
			}
		);
		ob_end_clean();
		$wpdb->suppress_errors( $suppressed );

		$this->assert_meta_error( $out, 'read_failed', 'The current value could not be read, so nothing was written. Try again.', $id );
		wp_cache_delete( $id, 'post_meta' );
		$this->assertSame( 'old', get_post_meta( $id, 'aafm_note', true ) );
	}

	/**
	 * A key that fails the activity-log key rule reaches error_data as null, still present, so an
	 * agent-supplied string never lands in the error log.
	 */
	public function test_a_post_meta_error_for_a_malformed_key_carries_a_null_key(): void {
		update_option( 'aafm_allowed_meta_keys', array( '*' ) );
		$this->acting_as( 'author' );
		$id = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		add_filter( 'update_post_metadata', '__return_false' );
		$out = aafm_exec_update_post_meta(
			array(
				'post_id'  => $id,
				'meta_key' => 'bad key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
				'value'    => 'x',
			)
		);
		remove_filter( 'update_post_metadata', '__return_false' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame(
			array(
				'status'    => 'refused',
				'kind'      => 'post_meta',
				'object_id' => $id,
				'key'       => null,
			),
			$out->get_error_data()
		);
	}

	public function test_an_agent_cannot_clear_a_new_marker_or_the_bricks_mode_under_the_star_allowlist(): void {
		update_option( 'aafm_allowed_meta_keys', array( '*' ) );
		$this->acting_as( 'administrator' );
		$id = self::factory()->post->create();

		foreach ( array( 'ct_builder_json', 'ct_builder_shortcodes', 'breakdance_data', 'brizy_enabled', '_oxygen_data', '_bricks_editor_mode', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2', '_aviaLayoutBuilder_active', 'tcb_editor_enabled', 'tve_landing_page', 'panels_data', '_themify_builder_settings_json', '_themify_builder_settings', 'dslc_code', '_seedprod_page', '_seedprod_edited_with_seedprod', '_zionbuilder_page_status', 'droip_editor_mode', 'mfn-page-items', '_np_html', 'extend_builder' ) as $key ) {
			$input = array(
				'post_id'  => $id,
				'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
			);
			$this->assertFalse( aafm_perm_update_post_meta( $input ), "$key must be blocked from update-post-meta." );
			$this->assertFalse( aafm_perm_delete_post_meta( $input ), "$key must be blocked from delete-post-meta." );
		}
	}

	/**
	 * Thrive Architect, Droip and Brizy keep the layout in a key of its own, apart from the marker,
	 * and core protects none of them. Thrive also unserializes every key it reads a second time and
	 * adds "_{template}" to the key on a landing page, so its whole family of keys is closed.
	 */
	public function test_an_agent_cannot_rewrite_or_delete_a_builder_layout_key_under_the_star_allowlist(): void {
		update_option( 'aafm_allowed_meta_keys', array( '*' ) );
		$this->acting_as( 'administrator' );
		$id = self::factory()->post->create();

		foreach ( array( 'tve_updated_post', 'tve_updated_post_lead-generation-video', 'tve_globals', 'tve_custom_css_lead-generation-video', 'thrive_icon_pack', 'thrive_icon_pack_lead-generation-video', 'thrive_tcb_post_fonts', 'droip', 'brizy', 'brizy-compiled-sections' ) as $key ) {
			$this->assertFalse( is_protected_meta( $key, 'post' ), "Premise: core does not protect $key." );
			$input = array(
				'post_id'  => $id,
				'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- test fixture: ability-input array key, not a meta query.
			);
			$this->assertFalse( aafm_perm_update_post_meta( $input ), "$key must be blocked from update-post-meta." );
			$this->assertFalse( aafm_perm_delete_post_meta( $input ), "$key must be blocked from delete-post-meta." );
		}
		foreach ( array( 'tver_notes', 'my_tve_notes', 'thrive_notes', 'brizy_notes' ) as $key ) {
			$this->assertFalse( aafm_hard_blocked_meta_key( $key ), "$key only starts the same way and stays open." );
		}
	}

	public function test_the_bricks_keys_stay_blocked_when_a_filter_unprotects_them(): void {
		$unprotect = static function ( $is_protected, $key ) {
			return 0 === strpos( (string) $key, '_bricks_' ) ? false : $is_protected;
		};
		add_filter( 'is_protected_meta', $unprotect, 10, 2 );
		try {
			foreach ( array( '_bricks_editor_mode', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2' ) as $key ) {
				$this->assertFalse( is_protected_meta( $key, 'post' ), "Premise: $key is unprotected." );
				$this->assertTrue( aafm_hard_blocked_meta_key( $key ), "$key must stay hard-blocked." );
			}
		} finally {
			remove_filter( 'is_protected_meta', $unprotect, 10 );
		}
	}
}

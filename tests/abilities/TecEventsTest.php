<?php
/**
 * The Events Calendar: events (list/get/create/update/delete, permission-denied).
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;
use AAFM\Tests\IntegrationStubs;

final class TecEventsTest extends TestCase {

	use IntegrationStubs;

	public function set_up(): void {
		parent::set_up();
		$this->stub_tec();
		add_filter( 'aafm_integration_active_tec', '__return_true' );
	}

	public function tear_down(): void {
		remove_filter( 'aafm_integration_active_tec', '__return_true' );
		parent::tear_down();
	}

	private function create_event( array $overrides = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => \Tribe__Events__Main::POSTTYPE,
					'post_status' => 'publish',
				),
				$overrides
			)
		);
	}

	public function test_update_event_says_a_venue_cannot_be_cleared_with_this_tool(): void {
		$update = aafm_args_tec_update_event()['input_schema']['properties']['venue_id'];
		$create = aafm_args_tec_create_event()['input_schema']['properties']['venue_id'];

		$this->assertStringContainsString( 'cannot be cleared', $update['description'] );
		$this->assertStringNotContainsString( 'cannot be cleared', $create['description'], 'A new event has no venue to clear.' );
	}

	public function test_create_event_requires_edit_tribe_events(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( aafm_tec_perm_create_event() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( aafm_tec_perm_create_event() );
	}

	public function test_create_event_persists_title_dates_and_venue(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$venue_id = $this->create_venue_for_test();

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'Test Event',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
				'venue_id'   => $venue_id,
			)
		);

		$this->assertArrayHasKey( 'event', $out );
		$this->assertSame( 'Test Event', $out['event']['title'] );
		$this->assertSame( '2027-01-01 09:00:00', $out['event']['start_date'] );
		$this->assertSame( $venue_id, $out['event']['venue_id'] );
	}

	public function test_create_event_with_multiple_organizers_stores_each_as_a_separate_row(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$o1 = $this->create_organizer_for_test( 'Org One' );
		$o2 = $this->create_organizer_for_test( 'Org Two' );

		$out = aafm_exec_tec_create_event(
			array(
				'title'         => 'Multi-organizer event',
				'start_date'    => '2027-02-01 09:00:00',
				'end_date'      => '2027-02-01 12:00:00',
				'organizer_ids' => array( $o1, $o2 ),
			)
		);

		sort( $out['event']['organizer_ids'] );
		$expected = array( $o1, $o2 );
		sort( $expected );
		$this->assertSame( $expected, $out['event']['organizer_ids'] );
	}

	/**
	 * Note: venue_id/organizer_ids used to pass through absint() alone. The real TEC
	 * repository silently drops an invalid relationship id rather than erroring, so a caller
	 * naming an ordinary post as the venue would previously get a normal success response with
	 * the venue relationship simply missing. Must now be refused up front instead.
	 */
	public function test_create_event_refuses_a_venue_id_that_is_not_a_venue(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$not_a_venue = self::factory()->post->create();

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'Should be refused',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
				'venue_id'   => $not_a_venue,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_invalid_venue', $out->get_error_code() );
	}

	/**
	 * Companion to the venue case above, for organizer_ids.
	 */
	public function test_update_event_refuses_an_organizer_id_that_is_not_an_organizer(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id         = $this->create_event();
		$not_an_organizer = self::factory()->post->create();

		$out = aafm_exec_tec_update_event(
			array(
				'event_id'      => $event_id,
				'organizer_ids' => array( $not_an_organizer ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_invalid_organizer', $out->get_error_code() );
	}

	public function test_create_event_with_a_public_status_requires_publish_capability(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		// Grant only the create-level cap, not publish, mirroring the shared _shared.php floor.
		get_userdata( $author )->add_cap( 'edit_tribe_events' );

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'Should be refused',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
				'status'     => 'publish',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_status_forbidden', $out->get_error_code() );
	}

	/**
	 * Note: aafm_exec_tec_create_event() never called aafm_force_draft(),
	 * so the operator's force-draft-on-create setting silently never applied to events - fixed at
	 * the shared aafm_resolve_create_status()/aafm_authorize_post_status() chokepoint (posts.php)
	 * that this ability, like every other create ability, routes status through.
	 */
	public function test_create_event_honours_force_draft_even_for_an_authorized_publish_request(): void {
		update_option( 'aafm_force_draft', true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'Force-drafted event',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
				'status'     => 'publish',
			)
		);

		delete_option( 'aafm_force_draft' );

		$this->assertArrayHasKey( 'event', $out );
		$this->assertSame( 'draft', $out['event']['status'] );
	}

	/**
	 * Note: aafm_exec_tec_create_event() built its own ORM args array
	 * instead of routing through aafm_insert_post(), so the max-title-length setting never
	 * applied to it - fixed via aafm_tec_enforce_content_safety() (tec/_shared.php).
	 */
	public function test_create_event_enforces_the_max_title_length(): void {
		update_option( 'aafm_max_title_len', 5 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'This title is far too long',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
			)
		);

		delete_option( 'aafm_max_title_len' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_title_too_long', $out->get_error_code() );
	}

	/**
	 * Same gap as the title-length case above, for strict block
	 * validation - fixed via the same aafm_tec_enforce_content_safety() call.
	 */
	public function test_create_event_enforces_strict_block_validation(): void {
		update_option( 'aafm_block_guard_strict', true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$out = aafm_exec_tec_create_event(
			array(
				'title'      => 'Bad markup event',
				'content'    => '<!-- wp:heading --><h2 class="has-text-color">Hi</h2><!-- /wp:heading -->',
				'start_date' => '2027-01-01 09:00:00',
				'end_date'   => '2027-01-01 12:00:00',
			)
		);

		delete_option( 'aafm_block_guard_strict' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_invalid_block_content', $out->get_error_code() );
	}

	public function test_update_event_refuses_an_end_before_the_start_and_leaves_the_dates(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->create_event();
		update_post_meta( $id, '_EventStartDate', '2027-01-01 09:00:00' );
		update_post_meta( $id, '_EventEndDate', '2027-01-01 12:00:00' );

		$both       = aafm_exec_tec_update_event(
			array(
				'event_id'   => $id,
				'start_date' => '2027-01-02 13:00:00',
				'end_date'   => '2027-01-02 09:00:00',
			)
		);
		$only_end   = aafm_exec_tec_update_event(
			array(
				'event_id' => $id,
				'end_date' => '2026-12-31 09:00:00',
			)
		);
		$only_start = aafm_exec_tec_update_event(
			array(
				'event_id'   => $id,
				'start_date' => '2027-01-01 15:00:00',
			)
		);

		foreach ( array( $both, $only_end, $only_start ) as $res ) {
			$this->assertInstanceOf( \WP_Error::class, $res );
			$this->assertSame( 'aafm_invalid_event_dates', $res->get_error_code() );
		}
		$this->assertSame( '2027-01-01 09:00:00', get_post_meta( $id, '_EventStartDate', true ) );
		$this->assertSame( '2027-01-01 12:00:00', get_post_meta( $id, '_EventEndDate', true ) );
	}

	public function test_update_event_still_accepts_a_valid_date_change(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->create_event();
		update_post_meta( $id, '_EventStartDate', '2027-01-01 09:00:00' );
		update_post_meta( $id, '_EventEndDate', '2027-01-01 12:00:00' );

		$res = aafm_exec_tec_update_event(
			array(
				'event_id' => $id,
				'end_date' => '2027-01-01 18:00:00',
			)
		);

		$this->assertNotInstanceOf( \WP_Error::class, $res );
	}

	/**
	 * The Events Calendar works out the duration only when it gets both dates, and refuses the event
	 * when the old duration no longer fits. So one date always travels with the stored other one.
	 *
	 * @dataProvider single_date_updates
	 *
	 * @param array<string,mixed> $input    The dates sent.
	 * @param array<int,mixed>    $expected Stored start, end and duration afterwards.
	 * @param array<string,mixed> $meta     Event meta that differs from a 09:00 to 12:30 event.
	 */
	public function test_update_event_with_one_date_recalculates_the_duration( array $input, array $expected, array $meta = array() ): void {
		$id = $this->timed_event( $meta );

		$res = aafm_exec_tec_update_event( array( 'event_id' => $id ) + $input );

		$this->assertNotInstanceOf( \WP_Error::class, $res );
		$this->assertSame( $expected, $this->stored_dates( $id ) );
		$this->assertNotInstanceOf(
			\WP_Error::class,
			aafm_exec_tec_update_event(
				array(
					'event_id' => $id,
					'title'    => 'Later',
				)
			),
			'The event stays editable.'
		);
	}

	/**
	 * One date sent, for a timed event, a stuck one, an all-day one and one across a clock change.
	 *
	 * @return array<string,array<int,array<int|string,mixed>>>
	 */
	public function single_date_updates(): array {
		$all_day = array(
			'_EventAllDay'    => 'yes',
			'_EventStartDate' => '2027-02-01 00:00:00',
			'_EventEndDate'   => '2027-02-03 23:59:59',
			'_EventDuration'  => 259199,
		);
		return array(
			'later start'         => array( array( 'start_date' => '2027-02-01 10:00:00' ), array( '2027-02-01 10:00:00', '2027-02-01 12:30:00', 9000 ) ),
			'earlier end'         => array( array( 'end_date' => '2027-02-01 11:00:00' ), array( '2027-02-01 09:00:00', '2027-02-01 11:00:00', 7200 ) ),
			'later end'           => array( array( 'end_date' => '2027-02-01 13:00:00' ), array( '2027-02-01 09:00:00', '2027-02-01 13:00:00', 14400 ) ),
			'stuck event'         => array( array( 'end_date' => '2027-02-01 11:30:00' ), array( '2027-02-01 10:00:00', '2027-02-01 11:30:00', 5400 ), array( '_EventStartDate' => '2027-02-01 10:00:00' ) ),
			'all-day, end day'    => array( array( 'end_date' => '2027-02-02' ), array( '2027-02-01 00:00:00', '2027-02-02 23:59:59', 172799 ), $all_day ),
			'all-day, start day'  => array( array( 'start_date' => '2027-02-03 10:00:00' ), array( '2027-02-03 00:00:00', '2027-02-03 23:59:59', 86399 ), $all_day ),
			'all-day turned off'  => array(
				array(
					'end_date' => '2027-02-01 15:00:00',
					'all_day'  => false,
				),
				array( '2027-02-01 00:00:00', '2027-02-01 15:00:00', 54000 ),
				$all_day,
			),
			'own timezone, clock' => array(
				array( 'end_date' => '2027-03-14 04:00:00' ),
				array( '2027-03-14 01:00:00', '2027-03-14 04:00:00', 7200 ),
				array(
					'_EventTimezone'  => 'America/New_York',
					'_EventStartDate' => '2027-03-14 01:00:00',
					'_EventEndDate'   => '2027-03-14 06:00:00',
					'_EventDuration'  => 14400,
				),
			),
		);
	}

	public function test_update_event_refuses_one_date_past_the_other_and_writes_nothing(): void {
		$id    = $this->timed_event();
		$title = get_post( $id )->post_title;
		$res   = aafm_exec_tec_update_event(
			array(
				'event_id'   => $id,
				'title'      => 'Not stored',
				'start_date' => '2027-02-01 12:30:01',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'aafm_invalid_event_dates', $res->get_error_code() );
		$this->assertSame( $title, get_post( $id )->post_title );
		$this->assertSame( array( '2027-02-01 09:00:00', '2027-02-01 12:30:00', 12600 ), $this->stored_dates( $id ) );
	}

	public function test_update_event_with_one_date_asks_for_both_when_the_other_was_never_set(): void {
		$id = $this->timed_event();
		delete_post_meta( $id, '_EventEndDate' );
		$res = aafm_exec_tec_update_event(
			array(
				'event_id'   => $id,
				'start_date' => '2027-02-01 10:00:00',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'aafm_invalid_event_dates', $res->get_error_code() );
		$this->assertStringContainsString( 'both', $res->get_error_message() );
		$this->assertSame( '2027-02-01 09:00:00', get_post_meta( $id, '_EventStartDate', true ) );
	}

	/**
	 * An event from 09:00 to 12:30, edited by an administrator.
	 *
	 * @param array<string,mixed> $meta Meta that differs.
	 * @return int Event id.
	 */
	private function timed_event( array $meta = array() ): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id    = $this->create_event();
		$meta += array(
			'_EventStartDate' => '2027-02-01 09:00:00',
			'_EventEndDate'   => '2027-02-01 12:30:00',
			'_EventDuration'  => 12600,
		);
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id;
	}

	/**
	 * The stored start, end and duration.
	 *
	 * @param int $id Event id.
	 * @return array<int,mixed>
	 */
	private function stored_dates( int $id ): array {
		return array( get_post_meta( $id, '_EventStartDate', true ), get_post_meta( $id, '_EventEndDate', true ), (int) get_post_meta( $id, '_EventDuration', true ) );
	}

	public function test_create_event_names_the_end_before_start_problem(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$res = aafm_exec_tec_create_event(
			array(
				'title'      => 'Backwards',
				'start_date' => '2027-01-01 12:00:00',
				'end_date'   => '2027-01-01 09:00:00',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $res );
		$this->assertSame( 'aafm_invalid_event_dates', $res->get_error_code() );
	}

	public function test_the_get_event_description_mentions_the_description_field(): void {
		$this->assertStringContainsString( 'description', aafm_get_abilities_registry_full()['aafm/tec-get-event']['description'] );
	}

	public function test_get_event_returns_the_stored_description(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->create_event( array( 'post_content' => '<p>Bring a coat.</p>' ) );

		$out = aafm_exec_tec_get_event( array( 'event_id' => $id ) );

		$this->assertSame( '<p>Bring a coat.</p>', $out['event']['description'] );
	}

	public function test_get_event_withholds_the_description_of_a_password_protected_event(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->create_event(
			array(
				'post_content'  => 'Secret body.',
				'post_password' => 'pw',
			)
		);

		$out = aafm_exec_tec_get_event( array( 'event_id' => $id ) );

		$this->assertSame( '', $out['event']['description'] );
	}

	public function test_the_event_list_stays_lean_without_descriptions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->create_event( array( 'post_title' => 'Listed event' ) );

		$out = aafm_exec_tec_get_events( array() );

		$this->assertNotEmpty( $out['events'] );
		$this->assertArrayNotHasKey( 'description', $out['events'][0] );
	}

	public function test_update_event_status_text_describes_update_not_create(): void {
		$status = aafm_args_tec_update_event()['input_schema']['properties']['status']['description'];

		$this->assertStringNotContainsString( 'Defaults to draft', $status );
		$this->assertStringContainsString( 'current status', $status );
	}

	public function test_get_event_returns_null_error_for_a_non_event_post(): void {
		$post = self::factory()->post->create(); // ordinary post, not an event.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$out = aafm_exec_tec_get_event( array( 'event_id' => $post ) );
		$this->assertInstanceOf( \WP_Error::class, $out );
	}

	public function test_update_event_requires_edit_access_to_that_event(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $owner_id )->add_cap( 'edit_tribe_events' );
		$other_id = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $other_id )->add_cap( 'edit_tribe_events' );

		$event_id = $this->create_event(
			array(
				'post_author' => $owner_id,
				'post_status' => 'draft',
			)
		);

		wp_set_current_user( $other_id );
		$this->assertFalse( aafm_tec_perm_edit_event( array( 'event_id' => $event_id ) ) );

		wp_set_current_user( $owner_id );
		$this->assertTrue( aafm_tec_perm_edit_event( array( 'event_id' => $event_id ) ) );
	}

	/**
	 * Force draft never takes a live event offline: an update that repeats the status the event
	 * already has leaves it live, while a draft event asked to publish is held as a draft.
	 */
	public function test_update_event_force_draft_spares_a_repeated_status_and_holds_a_real_publish(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$live  = $this->create_event();
		$draft = $this->create_event( array( 'post_status' => 'draft' ) );

		update_option( 'aafm_force_draft', true );
		$kept = aafm_exec_tec_update_event(
			array(
				'event_id' => $live,
				'status'   => 'publish',
			)
		);
		$held = aafm_exec_tec_update_event(
			array(
				'event_id' => $draft,
				'status'   => 'publish',
			)
		);
		delete_option( 'aafm_force_draft' );

		$this->assertSame( 'publish', $kept['event']['status'] );
		$this->assertSame( 'draft', $held['event']['status'] );
	}

	public function test_update_event_changes_only_the_fields_given(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event( array( 'post_title' => 'Original' ) );
		update_post_meta( $event_id, '_EventStartDate', '2027-03-01 10:00:00' );

		$out = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'title'    => 'Updated title',
			)
		);

		$this->assertSame( 'Updated title', $out['event']['title'] );
		$this->assertSame( '2027-03-01 10:00:00', $out['event']['start_date'] );
	}

	/**
	 * Round 9's content-safety fix wired aafm_tec_enforce_content_safety()
	 * into event creation and both venue/organizer paths, but missed this one - the update path is
	 * a separate execute function that builds and saves its own ORM args, so the check has to be
	 * called here too, not inherited from the create-side fix.
	 */
	public function test_update_event_enforces_the_max_title_length(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();

		update_option( 'aafm_max_title_len', 5 );
		$out = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'title'    => 'This title is far too long',
			)
		);
		delete_option( 'aafm_max_title_len' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_title_too_long', $out->get_error_code() );
	}

	public function test_update_event_enforces_strict_block_validation(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();

		update_option( 'aafm_block_guard_strict', true );
		$out = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'content'  => '<!-- wp:heading --><h2 class="has-text-color">Hi</h2><!-- /wp:heading -->',
			)
		);
		delete_option( 'aafm_block_guard_strict' );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_invalid_block_content', $out->get_error_code() );
	}

	/**
	 * TEC's own repository unsets a falsy all_day meta_input entirely
	 * rather than writing it, so the ORM save alone never clears an existing 'yes' - proven here
	 * against a stub that reproduces that exact quirk (TecStubStore.php's write_meta()), not one
	 * that would pass this assertion regardless of whether the separate delete_post_meta() call
	 * in aafm_exec_tec_update_event() actually runs.
	 */
	public function test_update_event_all_day_false_actually_clears_a_real_all_day_event(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		$out = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'all_day'  => false,
			)
		);

		$this->assertFalse( $out['event']['all_day'] );
		$this->assertSame( '', get_post_meta( $event_id, '_EventAllDay', true ) );
	}

	/**
	 * Note: delete_post_meta()'s bool return was discarded here, so a
	 * delete_post_metadata filter vetoing the delete must surface as a structured error, not a
	 * success response claiming the all-day flag was cleared while the meta row survives.
	 */
	public function test_update_event_returns_an_error_when_the_all_day_clear_is_vetoed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		$veto = static fn() => false;
		add_filter( 'delete_post_metadata', $veto, 10, 0 );
		$out  = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'all_day'  => false,
			)
		);
		remove_filter( 'delete_post_metadata', $veto, 10 );

		$this->assertInstanceOf(
			\WP_Error::class,
			$out,
			'A vetoed all-day-clear delete must return an error, not a success claiming it was cleared.'
		);
	}

	public function test_delete_event_on_a_trashed_event_says_it_is_already_in_the_trash(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event( array( 'post_status' => 'trash' ) );

		$out = aafm_exec_tec_delete_event( array( 'event_id' => $event_id ) );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_already_trashed', $out->get_error_code() );
	}

	public function test_delete_event_trashes_not_permanently_deletes(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();

		$out = aafm_exec_tec_delete_event( array( 'event_id' => $event_id ) );

		$this->assertSame( array( 'trashed' => true ), $out );
		$this->assertSame( 'trash', get_post_status( $event_id ) );
	}

	/**
	 * Tec-delete-event must refuse, not silently permanently delete,
	 * on a Trash-disabled site - matching the trash-post/trash-page/delete-block guarantee
	 * (see tests/abilities/TrashDisabledTest.php's identical disable_trash() pattern).
	 */
	public function test_delete_event_refuses_and_keeps_event_when_trash_disabled(): void {
		add_filter( 'aafm_trash_is_enabled', '__return_false' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();

		$out = aafm_exec_tec_delete_event( array( 'event_id' => $event_id ) );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_trash_disabled', $out->get_error_code() );

		// Critical: the event must still exist (NOT force-deleted).
		$event = get_post( $event_id );
		$this->assertNotNull( $event, 'tec-delete-event permanently deleted the event when Trash was disabled.' );
		$this->assertSame( 'publish', $event->post_status );

		remove_filter( 'aafm_trash_is_enabled', '__return_false' );
	}

	public function test_get_events_lists_and_searches(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->create_event( array( 'post_title' => 'Findable Concert' ) );
		$this->create_event( array( 'post_title' => 'Other Thing' ) );

		$out = aafm_exec_tec_get_events( array( 'search' => 'Findable' ) );

		$this->assertSame( 1, $out['total'] );
		$this->assertSame( 'Findable Concert', $out['events'][0]['title'] );
	}

	/**
	 * Tec-get-events defaulted to the repository's own published-only
	 * query, so a draft event a caller had just created (tec-create-event defaults to draft) was
	 * invisible to the matching list ability. This admin fixture holds every TEC capability
	 * (stub_tec()), so it does not by itself distinguish which capability actually authorizes
	 * status=draft - that split (edit_tribe_events for draft/pending/future, read_private_
	 * tribe_events for private) is proven by the dedicated tests below, added with the
	 * change that gave draft/pending/future their own editable-events gate.
	 */
	public function test_get_events_can_list_drafts_with_read_private_capability(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->create_event( array( 'post_title' => 'Published Event' ) );
		$this->create_event(
			array(
				'post_title'  => 'Draft Event',
				'post_status' => 'draft',
			)
		);

		$default = aafm_exec_tec_get_events( array() );
		$this->assertSame( 1, $default['total'], 'The default status filter must stay published-only.' );

		$drafts = aafm_exec_tec_get_events( array( 'status' => 'draft' ) );
		$this->assertSame( 1, $drafts['total'] );
		$this->assertSame( 'Draft Event', $drafts['events'][0]['title'] );
	}

	/**
	 * This test's name and its original docblock (now above, on the
	 * previous test) both attributed this refusal to a missing read_private_tribe_events
	 * capability, but a bare 'author' fixture is refused because it has neither edit_tribe_events
	 * NOR read_private_tribe_events - the real read_private-specific gate is now proven by
	 * test_get_events_private_status_still_requires_read_private_capability() below, which uses
	 * status=private and a fixture that DOES hold edit_tribe_events.
	 */
	public function test_get_events_refuses_a_draft_status_without_edit_capability(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );

		$out = aafm_exec_tec_get_events( array( 'status' => 'draft' ) );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_invalid_status', $out->get_error_code() );
	}

	/**
	 * 'draft'/'pending'/'future' must be gated on the EDIT capability,
	 * not the private-read one - a caller who only holds edit_tribe_events (TEC's stock
	 * Author/Contributor shape) can create a draft via aafm_tec_perm_create_event()'s own gate,
	 * and must be able to list it back, without ever holding read_private_tribe_events.
	 */
	public function test_a_role_with_only_edit_capability_lists_its_own_draft(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $author )->add_cap( 'edit_tribe_events' );
		wp_set_current_user( $author );

		$created = aafm_exec_tec_create_event(
			array(
				'title'      => 'My Own Draft',
				'start_date' => '2027-04-01 09:00:00',
				'end_date'   => '2027-04-01 12:00:00',
			)
		);
		$this->assertArrayHasKey( 'event', $created, 'Setup: creating an event with only edit_tribe_events must succeed and default to draft.' );

		// A second author's own draft must stay invisible - the containment this MEDIUM fixed.
		$other_author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->create_event(
			array(
				'post_author' => $other_author,
				'post_status' => 'draft',
				'post_title'  => 'Someone Elses Draft',
			)
		);

		$out = aafm_exec_tec_get_events( array( 'status' => 'draft' ) );

		$this->assertIsArray( $out, 'A caller with only edit_tribe_events must be allowed to request status=draft.' );
		$this->assertSame( 1, $out['total'] );
		$this->assertSame( 'My Own Draft', $out['events'][0]['title'] );
	}

	/**
	 * Note: read_private_tribe_events alone must not widen a draft/pending/
	 * future listing to every author's events - a role with the private-read cap but not
	 * edit_others_tribe_events is still contained to its own.
	 */
	public function test_a_role_with_read_private_but_not_edit_others_cannot_see_another_authors_draft(): void {
		$viewer = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $viewer )->add_cap( 'edit_tribe_events' );
		get_userdata( $viewer )->add_cap( 'read_private_tribe_events' );

		$other_author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->create_event(
			array(
				'post_author' => $other_author,
				'post_status' => 'draft',
				'post_title'  => 'Someone Elses Draft',
			)
		);
		$this->create_event(
			array(
				'post_author' => $viewer,
				'post_status' => 'draft',
				'post_title'  => 'My Own Draft',
			)
		);

		wp_set_current_user( $viewer );
		$out = aafm_exec_tec_get_events( array( 'status' => 'draft' ) );

		$this->assertSame( 1, $out['total'], 'read_private_tribe_events must not widen visibility beyond the caller\'s own drafts without edit_others_tribe_events.' );
		$this->assertSame( 'My Own Draft', $out['events'][0]['title'] );
	}

	/**
	 * 'private' keeps its own, unchanged gate: read_private_tribe_events, not edit_tribe_events.
	 */
	public function test_get_events_private_status_still_requires_read_private_capability(): void {
		$this->create_event(
			array(
				'post_status' => 'private',
				'post_title'  => 'A Private Event',
			)
		);

		$editor_only = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $editor_only )->add_cap( 'edit_tribe_events' );
		wp_set_current_user( $editor_only );
		$refused = aafm_exec_tec_get_events( array( 'status' => 'private' ) );
		$this->assertInstanceOf( \WP_Error::class, $refused, 'edit_tribe_events alone must not unlock the private status.' );
		$this->assertSame( 'aafm_invalid_status', $refused->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$allowed = aafm_exec_tec_get_events( array( 'status' => 'private' ) );
		$this->assertSame( 1, $allowed['total'] );
		// get_the_title() prefixes a private post's title with "Private: " (core behavior).
		$this->assertSame( 'Private: A Private Event', $allowed['events'][0]['title'] );
	}

	/**
	 * Helper: create a venue post directly (bypassing the ability) for use as a fixture.
	 */
	private function create_venue_for_test(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => \Tribe__Events__Venue::POSTTYPE,
				'post_title'  => 'Test Venue',
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Helper: create an organizer post directly (bypassing the ability) for use as a fixture.
	 *
	 * @param string $title Organizer post title.
	 */
	private function create_organizer_for_test( string $title = 'Test Organizer' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => \Tribe__Events__Organizer::POSTTYPE,
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
	}

	public function test_update_event_all_day_clear_under_a_veto_returns_the_all_day_error(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		$veto = static fn() => false;
		add_filter( 'delete_post_metadata', $veto, 10, 0 );
		$out  = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'all_day'  => false,
			)
		);
		remove_filter( 'delete_post_metadata', $veto, 10 );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_write_unconfirmed', $out->get_error_code() );
		$this->assertSame( 'yes', get_post_meta( $event_id, '_EventAllDay', true ) );
	}

	public function test_update_event_all_day_clear_under_a_write_fault_returns_the_all_day_error(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		\AAFM\Tests\Support\QueryFaultInjector::reset_fired_count();
		$suppressed = $wpdb->suppress_errors( true );
		$out        = \AAFM\Tests\Support\QueryFaultInjector::break_query_with_real_error(
			array( 'DELETE FROM ' . $wpdb->postmeta, 'meta_id' ),
			static fn() => aafm_exec_tec_update_event(
				array(
					'event_id' => $event_id,
					'all_day'  => false,
				)
			),
			1
		);
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 1, \AAFM\Tests\Support\QueryFaultInjector::fired_count() );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_write_unconfirmed', $out->get_error_code() );
	}

	/**
	 * The error_data an all-day clear's error carries for a writer status.
	 *
	 * @param string $status   Writer status.
	 * @param int    $event_id Event id.
	 * @return array<string,mixed>
	 */
	private function all_day_error_data( string $status, int $event_id ): array {
		return array(
			'status'    => $status,
			'kind'      => 'post_meta',
			'object_id' => $event_id,
			'key'       => '_EventAllDay',
		);
	}

	public function test_a_vetoed_all_day_clear_reports_refused_in_its_error_data(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		$veto = static fn() => false;
		add_filter( 'delete_post_metadata', $veto, 10, 0 );
		$out  = aafm_exec_tec_update_event(
			array(
				'event_id' => $event_id,
				'all_day'  => false,
			)
		);
		remove_filter( 'delete_post_metadata', $veto, 10 );

		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_write_unconfirmed', $out->get_error_code() );
		$this->assertSame( $this->all_day_error_data( 'refused', $event_id ), $out->get_error_data() );
	}

	public function test_an_all_day_clear_under_a_write_fault_reports_refused_in_its_error_data(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		\AAFM\Tests\Support\QueryFaultInjector::reset_fired_count();
		$suppressed = $wpdb->suppress_errors( true );
		$out        = \AAFM\Tests\Support\QueryFaultInjector::break_query_with_real_error(
			array( 'DELETE FROM ' . $wpdb->postmeta, 'meta_id' ),
			static fn() => aafm_exec_tec_update_event(
				array(
					'event_id' => $event_id,
					'all_day'  => false,
				)
			),
			1
		);
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 1, \AAFM\Tests\Support\QueryFaultInjector::fired_count() );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_write_unconfirmed', $out->get_error_code() );
		$this->assertSame( $this->all_day_error_data( 'refused', $event_id ), $out->get_error_data() );
	}

	public function test_an_all_day_clear_whose_baseline_read_fails_reports_read_failed_in_its_error_data(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$event_id = $this->create_event();
		update_post_meta( $event_id, '_EventAllDay', 'yes' );

		\AAFM\Tests\Support\QueryFaultInjector::reset_fired_count();
		$suppressed = $wpdb->suppress_errors( true );
		$out        = \AAFM\Tests\Support\QueryFaultInjector::break_query_with_real_error(
			array( 'meta_key, meta_value FROM', $wpdb->postmeta, ' AND meta_key = ' ),
			static fn() => aafm_exec_tec_update_event(
				array(
					'event_id' => $event_id,
					'all_day'  => false,
				)
			),
			1
		);
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 1, \AAFM\Tests\Support\QueryFaultInjector::fired_count() );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 'aafm_tec_write_unconfirmed', $out->get_error_code() );
		$this->assertSame( $this->all_day_error_data( 'read_failed', $event_id ), $out->get_error_data() );
		$this->assertSame( 'yes', get_post_meta( $event_id, '_EventAllDay', true ) );
	}

	public function test_an_unknown_tec_entity_is_refused_without_a_repository_call_and_logs_one_row(): void {
		$seen    = array();
		$observe = static function ( $result, $target ) use ( &$seen ): void {
			$seen[] = array( $result, $target );
		};
		add_action( 'aafm_write_completed', $observe, 10, 2 );
		$out = aafm_tec_write( 'bogus', array( 'title' => 'Never created' ) );
		remove_action( 'aafm_write_completed', $observe, 10 );

		$this->assertSame( array( 'status' => 'refused' ), $out, 'no repository call, so nothing returned' );
		$this->assertSame(
			array(
				array(
					array( 'status' => 'refused' ),
					array(
						'kind'      => 'tec',
						'entity'    => null,
						'object_id' => null,
						'key'       => null,
					),
				),
			),
			$seen
		);
	}
}

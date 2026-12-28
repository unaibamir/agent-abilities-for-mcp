<?php
/**
 * Per-site uninstall cleanup removes the option and the log table.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Audit;

use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;

final class UninstallTest extends TestCase {

	/**
	 * When aafm_delete_data_on_uninstall is not set (default), aafm_uninstall_site_data()
	 * must be a no-op: config options, the activity-log table, the OAuth tables, and the
	 * OAuth schema-version option must all survive.
	 */
	public function test_uninstall_keeps_data_when_flag_not_set(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_force_draft', true );
		// Confirm the flag is absent (default keep-path).
		delete_option( 'aafm_delete_data_on_uninstall' );

		aafm_uninstall_site_data();

		// Config options survive.
		$this->assertNotFalse( get_option( 'aafm_enabled_abilities' ), 'aafm_enabled_abilities must survive when flag is off.' );
		$this->assertNotFalse( get_option( 'aafm_force_draft' ), 'aafm_force_draft must survive when flag is off.' );
		// Activity log table survives.
		$this->assertTrue( $this->activity_log_table_exists(), 'Activity log table must survive when flag is off.' );
		// OAuth schema version survives (proxy for OAuth tables still present).
		$this->assertNotFalse( get_option( 'aafm_oauth_schema_version' ), 'aafm_oauth_schema_version must survive when flag is off.' );
	}

	/**
	 * Before-values are content: the change table goes on every uninstall, even with the delete-data flag off.
	 */
	public function test_default_uninstall_drops_the_changes_table_with_the_delete_data_flag_off(): void {
		aafm_install_activity_log();
		delete_option( 'aafm_delete_data_on_uninstall' );
		$this->assertTrue( aafm_activity_log_table_present( aafm_changes_table() ), 'precondition: the table exists.' );

		aafm_uninstall_site_data();

		$this->assertFalse( aafm_activity_log_table_present( aafm_changes_table() ) );
		// Put the table back for later tests on this connection.
		aafm_install_activity_log();
	}

	/**
	 * Final review M1: the Connection Doctor's header-seen memo is removed with the site's data.
	 */
	public function test_uninstall_site_removes_the_doctor_header_seen_memo(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		set_transient( 'aafm_doctor_header_seen', 1, 300 );

		aafm_uninstall_site();

		$this->assertFalse( get_transient( 'aafm_doctor_header_seen' ) );
	}

	/**
	 * Note: aafm_uninstall_should_delete_data() used to read the flag with a bare
	 * $wpdb->get_var(), which returns the PREVIOUS query's row when the current query itself
	 * fails. Plant a positive scalar from an unrelated query, then force the flag's own SELECT to
	 * fail via one of $wpdb->query()'s no-flush paths (the `query` filter returning empty), and
	 * confirm the failure is refused rather than certified as permission to delete every option,
	 * the activity log, and the OAuth tables.
	 */
	public function test_uninstall_should_delete_data_fails_closed_when_the_read_fails_after_a_positive_prior_query(): void {
		delete_option( 'aafm_delete_data_on_uninstall' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'SELECT 1' );

		$result = QueryFaultInjector::fail_query(
			'aafm_delete_data_on_uninstall',
			static function () {
				return aafm_uninstall_should_delete_data();
			}
		);

		$this->assertFalse( $result, 'a failed read must never be certified as permission to delete site data' );
	}

	/**
	 * Team-lead item A: the default (retain-data) uninstall path used to return before ever
	 * reaching either wp_clear_scheduled_hook() call, leaving both daily cron events behind
	 * with no plugin left to run their callbacks. Cron registrations are executable plugin
	 * machinery, not retained user data, so they must go regardless of the retention choice.
	 */
	public function test_uninstall_clears_both_cron_events_when_flag_not_set(): void {
		delete_option( 'aafm_delete_data_on_uninstall' );
		wp_schedule_event( time(), 'daily', 'aafm_prune_activity_log_daily' );
		wp_schedule_event( time(), 'daily', 'aafm_oauth_cleanup' );
		$this->assertNotFalse( wp_next_scheduled( 'aafm_prune_activity_log_daily' ), 'precondition: the prune event must be scheduled.' );
		$this->assertNotFalse( wp_next_scheduled( 'aafm_oauth_cleanup' ), 'precondition: the OAuth cleanup event must be scheduled.' );

		aafm_uninstall_site_data();

		$this->assertFalse( wp_next_scheduled( 'aafm_prune_activity_log_daily' ), 'the prune event must be cleared even when data is retained.' );
		$this->assertFalse( wp_next_scheduled( 'aafm_oauth_cleanup' ), 'the OAuth cleanup event must be cleared even when data is retained.' );
	}

	/**
	 * When aafm_delete_data_on_uninstall is explicitly set to true, aafm_uninstall_site_data()
	 * must run the full teardown: all config options gone, activity-log table dropped, OAuth
	 * schema-version option gone, and the flag option itself must also be gone.
	 */
	public function test_uninstall_wipes_everything_when_flag_is_set(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_force_draft', true );
		update_option( 'aafm_oauth_schema_version', '4' );
		update_option( 'aafm_delete_data_on_uninstall', true );

		aafm_uninstall_site_data();

		// Every config option is gone.
		foreach ( aafm_config_option_names() as $option ) {
			$this->assertFalse( get_option( $option, false ), "Option {$option} must be deleted when the uninstall flag is set." );
		}
		// Activity log table is gone.
		$this->assertFalse( $this->activity_log_table_exists(), 'Activity log table must be dropped when flag is set.' );
		// OAuth schema version is gone.
		$this->assertFalse( get_option( 'aafm_oauth_schema_version', false ), 'aafm_oauth_schema_version must be deleted when flag is set.' );
		// The flag itself must not leak.
		$this->assertFalse( get_option( 'aafm_delete_data_on_uninstall', false ), 'aafm_delete_data_on_uninstall must be deleted after the wipe.' );
	}

	/**
	 * A delete-data uninstall removes the durable first-call flag with the rest of the config.
	 */
	public function test_delete_data_uninstall_clears_first_call_option(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_first_call_recorded', '1' );
		update_option( 'aafm_delete_data_on_uninstall', true );

		aafm_uninstall_site_data();

		$this->assertFalse( get_option( 'aafm_first_call_recorded', false ) );
	}

	/**
	 * The one-time OAuth upgrade-preserve guard is a real stored option, so a delete-data uninstall
	 * must remove it rather than orphan it. It must NOT be swept by reset: clearing it on reset would
	 * let the preserve migration re-run and could flip OAuth back on after a reset.
	 */
	public function test_uninstall_removes_oauth_toggle_migrated_but_reset_keeps_it(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();

		// Reset leaves the guard in place (it is not part of the reset set).
		update_option( 'aafm_oauth_toggle_migrated', '1', true );
		aafm_reset_plugin();
		$this->assertSame( '1', get_option( 'aafm_oauth_toggle_migrated' ), 'Reset must not clear the OAuth preserve guard.' );
		$this->assertNotContains( 'aafm_oauth_toggle_migrated', aafm_config_option_names(), 'The guard must stay out of the reset set.' );

		// Delete-data uninstall removes it.
		update_option( 'aafm_oauth_toggle_migrated', '1', true );
		update_option( 'aafm_delete_data_on_uninstall', true );
		aafm_uninstall_site_data();
		$this->assertFalse( get_option( 'aafm_oauth_toggle_migrated', false ), 'Uninstall-with-delete-data must remove the OAuth preserve guard.' );
	}

	/**
	 * What an uninstall leaves behind or removes of the switch for web addresses.
	 *
	 * @param bool $delete Whether the owner chose to delete the data.
	 */
	private function assert_uninstall_of_the_web_address_switch( bool $delete ): void {
		$options = array( 'aafm_oauth_cimd_enabled', 'aafm_oauth_cimd_health', 'aafm_oauth_cimd_default_migrated', 'aafm_oauth_cimd_default_touched' );
		foreach ( $options as $option ) {
			update_option( $option, '1' );
		}
		update_option( 'aafm_delete_data_on_uninstall', $delete );
		aafm_uninstall_site_data();
		foreach ( $options as $option ) {
			$this->assertSame( ! $delete, aafm_option_row( $option )['found'], $option );
		}
	}

	public function test_uninstall_removes_the_web_address_switch_only_with_the_data(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		$this->assert_uninstall_of_the_web_address_switch( false );
		$this->assert_uninstall_of_the_web_address_switch( true );
		$this->assertSame( array(), array_intersect( array( 'aafm_oauth_cimd_default_migrated', 'aafm_oauth_cimd_default_touched' ), aafm_config_option_names() ), 'A reset must not start the migration again.' );
	}

	/**
	 * Each site of a network has its own switch and result, and its own data choice.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_removes_the_web_address_switch_of_one_site_only(): void {
		$this->skipWithoutMultisite();
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		switch_to_blog( (int) self::factory()->blog->create() );
		$this->assertTrue( aafm_oauth_cimd_enabled() );
		$this->assert_uninstall_of_the_web_address_switch( false );
		$this->assert_uninstall_of_the_web_address_switch( true );
		restore_current_blog();
		$this->assertFalse( aafm_oauth_cimd_enabled() );
	}

	/**
	 * Team-lead item A, the delete-data path: both cron events must still be cleared, the same
	 * as the retain-data path - the unconditional clear at the top of the function must not
	 * regress once the full teardown below it also runs.
	 */
	public function test_uninstall_clears_both_cron_events_when_flag_is_set(): void {
		update_option( 'aafm_delete_data_on_uninstall', true );
		wp_schedule_event( time(), 'daily', 'aafm_prune_activity_log_daily' );
		wp_schedule_event( time(), 'daily', 'aafm_oauth_cleanup' );

		aafm_uninstall_site_data();

		$this->assertFalse( wp_next_scheduled( 'aafm_prune_activity_log_daily' ), 'the prune event must be cleared when data is deleted.' );
		$this->assertFalse( wp_next_scheduled( 'aafm_oauth_cleanup' ), 'the OAuth cleanup event must be cleared when data is deleted.' );
	}

	/**
	 * Team-lead item A, multisite: the plugin's own deactivation callbacks only clear cron in
	 * the CURRENT blog context, so they cannot close this gap on a network. uninstall.php's
	 * aafm_run_uninstall() reaches every site by switching into it before calling
	 * aafm_uninstall_site_data() - this pins that a switched-to subsite's own cron gets
	 * cleared, not just the main site's.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_clears_cron_on_a_switched_multisite_blog(): void {
		$this->skipWithoutMultisite();
		$blog_id = (int) self::factory()->blog->create();

		switch_to_blog( $blog_id );
		delete_option( 'aafm_delete_data_on_uninstall' );
		wp_schedule_event( time(), 'daily', 'aafm_prune_activity_log_daily' );
		wp_schedule_event( time(), 'daily', 'aafm_oauth_cleanup' );
		$this->assertNotFalse( wp_next_scheduled( 'aafm_prune_activity_log_daily' ), 'precondition: the subsite must have the prune event scheduled.' );

		aafm_uninstall_site_data();

		$prune_after = wp_next_scheduled( 'aafm_prune_activity_log_daily' );
		$oauth_after = wp_next_scheduled( 'aafm_oauth_cleanup' );
		restore_current_blog();

		$this->assertFalse( $prune_after, 'the prune event must be cleared on the switched-to subsite.' );
		$this->assertFalse( $oauth_after, 'the OAuth cleanup event must be cleared on the switched-to subsite.' );
	}

	/**
	 * 1.7.2 bug #7: aafm_config_option_names() never lists aafm_oauth_access_ttl or
	 * aafm_oauth_refresh_ttl (the two OAuth token-lifetime overrides read by
	 * includes/oauth/tokens.php), so a delete-data uninstall leaves both behind instead of wiping
	 * "all my data" as promised.
	 *
	 * RED against the current code: both options survive aafm_uninstall_site_data() with the
	 * delete-data flag set, because they are outside the config-option list every other option in
	 * this test relies on.
	 */
	public function test_uninstall_wipes_oauth_ttl_overrides_when_flag_is_set(): void {
		update_option( 'aafm_oauth_access_ttl', 1234 );
		update_option( 'aafm_oauth_refresh_ttl', 5678 );
		update_option( 'aafm_delete_data_on_uninstall', true );

		aafm_uninstall_site_data();

		$this->assertFalse( get_option( 'aafm_oauth_access_ttl', false ), 'aafm_oauth_access_ttl must be deleted when the uninstall flag is set.' );
		$this->assertFalse( get_option( 'aafm_oauth_refresh_ttl', false ), 'aafm_oauth_refresh_ttl must be deleted when the uninstall flag is set.' );
	}

	/**
	 * BLOCKER: aafm_uninstall_site_data() must decide whether to wipe the site from the actual
	 * database row, never from get_option()'s cache. Plants the exact shape a stale persistent
	 * object cache leaves behind - the row for aafm_delete_data_on_uninstall gone (or never
	 * written), the autoloaded blob still claiming it is "1" - and asserts nothing is dropped: a
	 * stale cached true must never authorize a wipe the database itself does not back.
	 */
	public function test_uninstall_keeps_data_when_db_row_is_absent_despite_a_stale_cached_true(): void {
		global $wpdb;
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_oauth_schema_version', '4' );

		$wpdb->delete( $wpdb->options, array( 'option_name' => 'aafm_delete_data_on_uninstall' ) );
		$all                                  = wp_load_alloptions( true );
		$all['aafm_delete_data_on_uninstall'] = '1';
		wp_cache_set( 'alloptions', $all, 'options' );
		$this->assertTrue( (bool) get_option( 'aafm_delete_data_on_uninstall', false ), 'Precondition: the stale cache is what get_option() sees.' );
		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'aafm_delete_data_on_uninstall' ) ),
			'Precondition: no DB row backs the cached true.'
		);

		aafm_uninstall_site_data();

		$this->assertSame( array( 'aafm/get-posts' ), get_option( 'aafm_enabled_abilities' ), 'A stale cached true must not authorize a wipe when the database row is absent.' );
		$this->assertTrue( $this->activity_log_table_exists(), 'The activity log table must survive a cache-only "true".' );
		$this->assertSame( '4', get_option( 'aafm_oauth_schema_version' ), 'aafm_oauth_schema_version must survive a cache-only "true".' );
	}

	/**
	 * The mirror image, and the reason this cannot simply always retain data: when the database
	 * row genuinely says true, the wipe must still proceed, whatever the cache happens to hold.
	 */
	public function test_uninstall_wipes_everything_when_the_db_row_is_genuinely_true(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_oauth_schema_version', '4' );
		update_option( 'aafm_delete_data_on_uninstall', true );
		// A stale cache in the other direction must not block a genuine, DB-backed wipe either.
		wp_cache_delete( 'aafm_delete_data_on_uninstall', 'options' );

		aafm_uninstall_site_data();

		$this->assertFalse( get_option( 'aafm_enabled_abilities', false ), 'A genuinely stored true must still authorize the wipe.' );
		$this->assertFalse( $this->activity_log_table_exists(), 'Activity log table must be dropped when the DB row is genuinely true.' );
		$this->assertFalse( get_option( 'aafm_oauth_schema_version', false ), 'aafm_oauth_schema_version must be deleted when the DB row is genuinely true.' );
		$this->assertFalse( get_option( 'aafm_delete_data_on_uninstall', false ), 'The flag itself must not leak after the wipe.' );
	}

	/**
	 * Multisite variant of the retention case above: a subsite's own cache must not be able to
	 * authorize a wipe of that subsite's data when its own options table disagrees.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_keeps_data_on_a_switched_multisite_blog_despite_a_stale_cached_true(): void {
		global $wpdb;
		$this->skipWithoutMultisite();
		$blog_id = (int) self::factory()->blog->create();

		switch_to_blog( $blog_id );
		aafm_install_activity_log();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'aafm_delete_data_on_uninstall' ) );
		$all                                  = wp_load_alloptions( true );
		$all['aafm_delete_data_on_uninstall'] = '1';
		wp_cache_set( 'alloptions', $all, 'options' );

		aafm_uninstall_site_data();

		$kept_enabled = get_option( 'aafm_enabled_abilities' );
		$log_survived = $this->activity_log_table_exists();
		restore_current_blog();

		$this->assertSame( array( 'aafm/get-posts' ), $kept_enabled, 'A stale cached true on a subsite must not authorize wiping that subsite.' );
		$this->assertTrue( $log_survived, "The subsite's activity log table must survive a cache-only \"true\"." );
	}

	public function test_cleanup_drops_table_and_option(): void {
		aafm_install_activity_log();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		$this->assertTrue( $this->activity_log_table_exists() );

		aafm_uninstall_site();

		$this->assertFalse( get_option( 'aafm_enabled_abilities' ) );
		$this->assertFalse( $this->activity_log_table_exists() );
	}

	public function test_uninstall_clears_the_digest_event_when_data_is_retained(): void {
		delete_option( 'aafm_delete_data_on_uninstall' );
		wp_schedule_event( time(), 'daily', 'aafm_notifications_digest' );
		$this->assertNotFalse( wp_next_scheduled( 'aafm_notifications_digest' ), 'precondition: the digest event must be scheduled.' );

		aafm_uninstall_site_data();

		$this->assertFalse( wp_next_scheduled( 'aafm_notifications_digest' ), 'the digest event must be cleared even when data is retained.' );
	}

	public function test_uninstall_clears_the_backup_check_event(): void {
		delete_option( 'aafm_delete_data_on_uninstall' );
		wp_schedule_event( time() + 60, 'hourly', 'aafm_backup_verify' );
		$this->assertNotFalse( wp_next_scheduled( 'aafm_backup_verify' ), 'precondition: the event must be scheduled.' );

		aafm_uninstall_site_data();

		$this->assertFalse( wp_next_scheduled( 'aafm_backup_verify' ), 'the backup check event must be cleared on uninstall.' );
	}

	public function test_uninstall_clears_the_digest_event_when_data_is_deleted(): void {
		update_option( 'aafm_delete_data_on_uninstall', true );
		wp_schedule_event( time(), 'daily', 'aafm_notifications_digest' );

		aafm_uninstall_site_data();

		$this->assertFalse( wp_next_scheduled( 'aafm_notifications_digest' ), 'the digest event must be cleared when data is deleted.' );
	}

	/**
	 * The digest event is cleared on a switched-to subsite too.
	 *
	 * @group ms-required
	 */
	public function test_uninstall_clears_the_digest_event_on_a_switched_multisite_blog(): void {
		$this->skipWithoutMultisite();
		$blog_id = (int) self::factory()->blog->create();
		switch_to_blog( $blog_id );
		delete_option( 'aafm_delete_data_on_uninstall' );
		wp_schedule_event( time(), 'daily', 'aafm_notifications_digest' );

		aafm_uninstall_site_data();

		$after = wp_next_scheduled( 'aafm_notifications_digest' );
		restore_current_blog();
		$this->assertFalse( $after, 'the digest event must be cleared on the switched-to subsite.' );
	}

	/**
	 * Uninstall must delete the FULL configuration option set, not just the hardcoded
	 * enabled-abilities literal - this proves the pre-existing leak fix (aafm_allowed_meta_keys
	 * plus the Slice C options all survived uninstall before). It must also drop the
	 * detected-keys transient, the only outside-config-list row in the same defect class.
	 *
	 * Asserts via get_option/get_transient === false, never a table probe (the temp-table CI
	 * lesson: the suite's DROP TABLE is rewritten to its TEMPORARY form).
	 */
	public function test_cleanup_removes_all_config_options_and_detected_keys_transient(): void {
		aafm_install_activity_log();
		update_option( 'aafm_allowed_meta_keys', array( 'subtitle' ) );
		update_option( 'aafm_denied_meta_keys', array( 'secret_key' ) );
		update_option( 'aafm_exposed_user_meta_keys', array( 'profile_color' ) );
		update_option( 'aafm_denied_user_meta_keys', array( 'private_note' ) );
		update_option( 'aafm_exposed_term_meta_keys', array( 'seo_title' ) );
		update_option( 'aafm_denied_term_meta_keys', array( 'term_secret' ) );
		set_transient( 'aafm_detected_meta_keys', array( 'x' ), HOUR_IN_SECONDS );

		aafm_uninstall_site();

		foreach ( aafm_config_option_names() as $option ) {
			$this->assertFalse( get_option( $option, false ), "Option {$option} should be deleted by uninstall." );
		}
		$this->assertFalse( get_transient( 'aafm_detected_meta_keys' ) );
	}

	/**
	 * A delete-data uninstall must not leave the per-tool role limits behind.
	 */
	public function test_delete_data_removes_the_allowlist_overrides(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_ability_allowlist_overrides', array( 'aafm/get-posts' => array( 'editor' ) ) );
		update_option( 'aafm_delete_data_on_uninstall', true );

		aafm_uninstall_site_data();

		$this->assertFalse( get_option( 'aafm_ability_allowlist_overrides', false ), 'Uninstall with delete data must remove the per-tool role limits.' );
	}

	/**
	 * Run aafm_uninstall_site_data() with the PHP error log pointed at a temp file, and return what it
	 * wrote.
	 *
	 * @param callable $run Runs the uninstall, with any fault armed.
	 * @return string
	 */
	private function capture_uninstall_log( callable $run ): string {
		$file     = (string) wp_tempnam( 'aafm-uninstall-log' );
		$previous = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test capture of the PHP log.
		try {
			$run();
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore.
		}
		$logged = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
		wp_delete_file( $file );
		return $logged;
	}

	public function test_a_failed_delete_is_named_in_the_error_log_and_the_rest_still_run(): void {
		global $wpdb;
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_force_draft', true );
		update_option( 'aafm_oauth_schema_version', '4' );
		update_option( 'aafm_delete_data_on_uninstall', true );

		$logged = $this->capture_uninstall_log(
			static function () use ( $wpdb ): void {
				QueryFaultInjector::fail_query( array( 'DELETE FROM', $wpdb->options, "'aafm_force_draft'" ), 'aafm_uninstall_site_data' );
			}
		);

		// The WP_DEBUG write-outcome trace logs each delete too; only the uninstall's own line counts.
		$lines = preg_grep( '/Agent Abilities for MCP/', explode( "\n", $logged ) );
		$this->assertCount( 1, $lines, 'One line for the whole teardown.' );
		$line = (string) reset( $lines );
		$this->assertStringContainsString( 'uninstall could not delete these options: aafm_force_draft', $line );
		$this->assertStringNotContainsString( 'aafm_enabled_abilities', $line, 'Deletes that succeeded are not named.' );
		$this->assertFalse( get_option( 'aafm_enabled_abilities', false ), 'The deletes after the failed one still ran.' );
		$this->assertFalse( get_option( 'aafm_oauth_schema_version', false ) );
		$this->assertFalse( get_option( 'aafm_delete_data_on_uninstall', false ) );
		$this->assertFalse( $this->activity_log_table_exists(), 'The activity log table is still dropped.' );
	}

	public function test_a_clean_delete_data_uninstall_logs_nothing(): void {
		aafm_install_activity_log();
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts' ) );
		update_option( 'aafm_delete_data_on_uninstall', true );

		// The WP_DEBUG write-outcome trace may log each delete; the uninstall's own line must not appear.
		$this->assertStringNotContainsString( 'Agent Abilities for MCP', $this->capture_uninstall_log( 'aafm_uninstall_site_data' ) );
	}
}

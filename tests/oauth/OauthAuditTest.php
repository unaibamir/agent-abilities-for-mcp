<?php
/**
 * Tests for OAuth lifecycle audit logging.
 *
 * The register/authorize/token/refresh/revoke lifecycle records one activity-log row
 * per event so an illicit-consent-grant intrusion is no longer invisible. These tests
 * verify the rows are written with the right event/status/context and that only
 * non-secret context is recorded.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\OAuth;

use AAFM\Tests\TestCase;

/**
 * Verifies aafm_oauth_log_event() and its host-derivation helper.
 */
class OauthAuditTest extends TestCase {

	/**
	 * The lifecycle rows land in the activity log, so it must exist for the current blog.
	 */
	/**
	 * Fetch the single most recent activity row, or null when the log is empty.
	 *
	 * @return array<string,mixed>|null
	 */
	private function latest_row(): ?array {
		$rows = aafm_query_activity( array( 'per_page' => 5 ) );
		return isset( $rows[0] ) && is_array( $rows[0] ) ? $rows[0] : null;
	}

	/**
	 * A token-mint event writes one row: ability `oauth:token`, status success, the acting
	 * user, and the client_id + redirect host as non-secret context in the argument-keys.
	 */
	public function test_token_event_writes_a_row_with_client_and_host_context(): void {
		aafm_oauth_log_event(
			'token',
			'success',
			array(
				'client_id'     => 'abc123def456abc123def456abc12345',
				'redirect_host' => 'app.example.com',
				'user_id'       => 7,
				'user_login'    => 'agent',
			)
		);

		$row = $this->latest_row();
		$this->assertIsArray( $row, 'A token event must write an activity row.' );
		$this->assertSame( 'oauth:token', $row['ability'] );
		$this->assertSame( 'success', $row['status'] );
		$this->assertSame( 7, (int) $row['principal_user_id'] );
		$this->assertSame( 'agent', $row['principal_login'] );

		// The client_id (the join key) survives intact; the host is recorded as a normalised slug.
		$this->assertStringContainsString( 'client_abc123def456abc123def456abc12345', (string) $row['arg_keys'] );
		$this->assertStringContainsString( 'host_app-example-com', (string) $row['arg_keys'] );
	}

	/**
	 * A hostile redirect host is normalised to a sanitize_key-safe slug, never stored raw, so
	 * it cannot smuggle unexpected characters into the log.
	 */
	public function test_host_is_normalised_in_the_log(): void {
		aafm_oauth_log_event(
			'register',
			'success',
			array(
				'client_id'     => 'deadbeef',
				'redirect_host' => 'EVIL.Example.COM:8443',
			)
		);

		$row = $this->latest_row();
		$this->assertIsArray( $row );
		$this->assertSame( 'oauth:register', $row['ability'] );
		$this->assertStringContainsString( 'host_evil-example-com-8443', (string) $row['arg_keys'] );
	}

	/**
	 * An unknown event name is a no-op: no row is written, so a typo can never create a bogus
	 * audit entry.
	 */
	public function test_unknown_event_writes_nothing(): void {
		aafm_oauth_log_event( 'not_a_real_event', 'success', array( 'client_id' => 'x' ) );

		$this->assertNull( $this->latest_row(), 'An unknown event must not write a row.' );
	}

	/**
	 * A failed refresh is auditable as a `denied` row (this is the reuse-detection signal path).
	 */
	public function test_refresh_denied_event_records_denied_status(): void {
		aafm_oauth_log_event( 'refresh', 'denied', array( 'client_id' => 'c0ffee' ) );

		$row = $this->latest_row();
		$this->assertIsArray( $row );
		$this->assertSame( 'oauth:refresh', $row['ability'] );
		$this->assertSame( 'denied', $row['status'] );
	}

	/**
	 * A denied bearer event (a presented-but-invalid aafm_oat_ credential) is auditable,
	 * same as a denied refresh - this is the resolver's failed-authentication signal.
	 */
	public function test_bearer_denied_event_records_denied_status(): void {
		aafm_oauth_log_event( 'bearer', 'denied', array( 'client_id' => 'c0ffee' ) );

		$row = $this->latest_row();
		$this->assertIsArray( $row );
		$this->assertSame( 'oauth:bearer', $row['ability'] );
		$this->assertSame( 'denied', $row['status'] );
		$this->assertStringContainsString( 'client_c0ffee', (string) $row['arg_keys'] );
	}

	/**
	 * A bearer event with no resolvable client_id (an unknown token never reaches a client
	 * row) still writes a row - the context is simply empty, never a reason to drop the event.
	 */
	public function test_bearer_denied_event_without_client_id_still_writes_a_row(): void {
		aafm_oauth_log_event( 'bearer', 'denied' );

		$row = $this->latest_row();
		$this->assertIsArray( $row );
		$this->assertSame( 'oauth:bearer', $row['ability'] );
		$this->assertSame( 'denied', $row['status'] );
	}

	/**
	 * A single source IP cannot grow the log past AAFM_FAILED_AUTH_LOG_MAX_PER_WINDOW bearer-denial
	 * rows inside the window. A real-but-invalid token (expired, wrong audience, deactivated client)
	 * resolves before REST routing, so nothing else bounds a replay - this cap is the only limit.
	 */
	public function test_bearer_denials_are_bounded_per_ip_within_the_window(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.42';

		for ( $i = 0; $i < AAFM_FAILED_AUTH_LOG_MAX_PER_WINDOW + 3; $i++ ) {
			aafm_oauth_log_event( 'bearer', 'denied', array( 'client_id' => 'c0ffee' ) );
		}

		$rows = aafm_query_activity( array( 'per_page' => 50 ) );
		$this->assertCount(
			AAFM_FAILED_AUTH_LOG_MAX_PER_WINDOW,
			$rows,
			'A single IP must not be able to write more than the capped number of bearer-denial rows in one window.'
		);
	}

	/**
	 * The grant-lifecycle events are user-driven, not attacker-replayable, so the bearer cap must
	 * not touch them: firing well past the cap still writes every token-mint row.
	 */
	public function test_lifecycle_events_are_not_capped(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.43';

		$fires = AAFM_FAILED_AUTH_LOG_MAX_PER_WINDOW + 3;
		for ( $i = 0; $i < $fires; $i++ ) {
			aafm_oauth_log_event( 'token', 'success', array( 'client_id' => 'c0ffee' ) );
		}

		$rows = aafm_query_activity( array( 'per_page' => 50 ) );
		$this->assertCount( $fires, $rows, 'Lifecycle events must never be dropped by the bearer-denial cap.' );
	}

	/**
	 * The host helper derives host[:port] from a redirect URI and returns '' when unparseable.
	 */
	public function test_audit_host_from_uri(): void {
		$this->assertSame( 'app.example.com', aafm_oauth_audit_host_from_uri( 'https://app.example.com/cb?x=1' ) );
		$this->assertSame( 'localhost:8443', aafm_oauth_audit_host_from_uri( 'https://localhost:8443/callback' ) );
		$this->assertSame( '', aafm_oauth_audit_host_from_uri( '/relative/only' ) );
	}

	public function test_every_event_names_the_client_in_its_own_column(): void {
		$id = 'abc123def456abc123def456abc12345';
		foreach ( array( 'register', 'authorize', 'token', 'refresh', 'revoke', 'bearer' ) as $event ) {
			aafm_oauth_log_event( $event, 'denied', array( 'client_id' => $id ) );
			$this->assertSame( $id, (string) $this->latest_row()['client_id'], $event );
		}
		$this->assertCount( 6, aafm_query_activity( array( 'conn' => $id ) ), 'The connection filter finds them.' );
	}

	/**
	 * The column holds 191 characters, and a value it cannot store would lose the whole row.
	 */
	public function test_an_id_the_column_cannot_hold_still_leaves_a_row(): void {
		aafm_install_oauth_tables();
		foreach ( array( str_repeat( 'a', 300 ), "abc\xC3\x28", "a\nb", "caf\xC3\xA9" ) as $id ) {
			aafm_clear_activity_log();
			$request = new \WP_REST_Request( 'POST', '/agent-abilities-for-mcp/oauth/token' );
			$request->set_body_params(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => 'unknown',
					'client_id'     => $id,
				)
			);
			aafm_oauth_rest_token_refresh( $request );
			$rows = array_values( array_filter( aafm_query_activity( array( 'per_page' => 5 ) ), static fn( array $row ): bool => 'oauth:refresh' === $row['ability'] ) );
			$this->assertCount( 1, $rows, rawurlencode( $id ) );
			$this->assertSame( 'denied', $rows[0]['status'] );
			$this->assertSame( '', (string) $rows[0]['client_id'] );
		}
	}

	public function test_an_event_can_carry_a_detail(): void {
		aafm_oauth_log_event( 'authorize', 'denied', array( 'detail' => 'state' ) );
		$this->assertSame( 'state', (string) $this->latest_row()['detail'] );
		aafm_oauth_log_event( 'authorize', 'denied' );
		$this->assertSame( '', (string) $this->latest_row()['detail'] );
	}

	public function test_an_event_that_names_its_client_is_still_no_tool_call(): void {
		aafm_oauth_log_event( 'token', 'success', array( 'client_id' => 'c0ffee' ) );
		$this->assertSame( 0, aafm_activity_summary( true )['total'] );
		$this->assertSame( array(), aafm_recent_agent_calls( 5 )['value'] );
		$this->assertSame( array(), aafm_query_activity( array( 'conn' => 'none' ) ) );
	}
}

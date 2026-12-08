<?php
/**
 * Quick Connect wizard: first-run gating, the explicit OAuth-enable path, finish/dismiss flags,
 * the agent-user marker, and reset returning the site to first-run.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;

final class QuickConnectTest extends TestCase {

	/**
	 * Expected markup is the legacy kses serialization; see TestCase::use_legacy_kses().
	 *
	 * @var bool
	 */
	protected $legacy_kses = true;

	/**
	 * Reset the wizard flags and OAuth toggle before each case so gating is deterministic.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( 'aafm_quickconnect_finished' );
		delete_option( 'aafm_quickconnect_dismissed' );
		delete_option( 'aafm_oauth_enabled' );
		delete_option( 'aafm_oauth_dcr_enabled' );
		// Finishing the wizard sets read-only mode, and that is audited like any other flip of the
		// switch, so the log table has to exist or the write surfaces as raw wpdb output.
		aafm_install_activity_log();
	}

	/**
	 * Invoke an AJAX handler in-process: route wp_die through an exception so the JSON send does
	 * not exit the test, and swallow the echoed body. The option side effects the handler makes
	 * before wp_send_json_* run are already applied when the exception is caught.
	 *
	 * @param callable $handler The AJAX handler to invoke.
	 * @param array    $post    $_POST fields to set (the nonce is added automatically).
	 * @return void
	 */
	private function invoke_ajax( callable $handler, array $post = array() ): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die = static function (): void {
			throw new \WPDieException( 'aafm-die' );
		};
		add_filter( 'wp_die_ajax_handler', static fn() => $die );
		add_filter( 'wp_die_handler', static fn() => $die );

		$nonce             = wp_create_nonce( 'aafm_admin' );
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;
		foreach ( $post as $key => $value ) {
			$_POST[ $key ] = $value;
		}

		ob_start();
		try {
			$handler();
		} catch ( \WPDieException $e ) {
			// Expected: wp_send_json_* dies after writing the response.
			unset( $e );
		} finally {
			ob_end_clean();
		}

		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_die_handler' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_POST['nonce'], $_REQUEST['nonce'] );
		foreach ( array_keys( $post ) as $key ) {
			unset( $_POST[ $key ] );
		}
	}

	/**
	 * Invoke an AJAX handler and report whether it called wp_die (denied or completed). Unlike
	 * {@see invoke_ajax()}, the nonce is caller-controlled so the check_ajax_referer gate can be
	 * exercised too. Any option side effects the handler applies before it dies are already in
	 * place when this returns, so the caller asserts on state, not just on the die.
	 *
	 * @param callable $handler    The AJAX handler to invoke.
	 * @param array    $post       $_POST fields to set.
	 * @param bool     $with_nonce Whether to supply a valid aafm_admin nonce.
	 * @return bool True if the handler called wp_die.
	 */
	private function run_ajax( callable $handler, array $post, bool $with_nonce ): bool {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die = static function (): void {
			throw new \WPDieException( 'aafm-die' );
		};
		add_filter( 'wp_die_ajax_handler', static fn() => $die );
		add_filter( 'wp_die_handler', static fn() => $die );

		$nonce             = $with_nonce ? wp_create_nonce( 'aafm_admin' ) : 'not-a-valid-nonce';
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;
		foreach ( $post as $key => $value ) {
			$_POST[ $key ] = $value;
		}

		$died = false;
		ob_start();
		try {
			$handler();
		} catch ( \WPDieException $e ) {
			$died = true;
			unset( $e );
		} finally {
			ob_end_clean();
		}

		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_die_handler' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_POST['nonce'], $_REQUEST['nonce'] );
		foreach ( array_keys( $post ) as $key ) {
			unset( $_POST[ $key ] );
		}
		return $died;
	}

	/**
	 * The OAuth handler is nonce + manage_options gated: a subscriber (with a valid nonce) is denied
	 * and, critically, aafm_oauth_enabled is never written. The wizard does not write a DCR option at
	 * all (DCR is its own default-on toggle), so a denied call leaves the OAuth surface off.
	 */
	public function test_oauth_handler_denies_subscriber_and_never_writes_oauth(): void {
		$this->acting_as( 'subscriber' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ), true );

		$this->assertTrue( $died, 'The handler must deny a subscriber (wp_die at 403).' );
		$this->assertFalse( get_option( 'aafm_oauth_enabled', false ), 'A subscriber must not write aafm_oauth_enabled.' );
		$this->assertFalse( get_option( 'aafm_oauth_dcr_enabled', false ), 'The wizard writes no DCR option at all.' );
		$this->assertFalse( aafm_oauth_enabled(), 'OAuth must stay off after a denied wizard call.' );
	}

	/**
	 * A bad nonce is rejected before the OAuth option is ever written, even for an admin. Fails if
	 * the check_ajax_referer gate is removed. The wizard never writes a DCR option, so that row also
	 * stays absent.
	 */
	public function test_oauth_handler_rejects_bad_nonce_and_never_writes_oauth(): void {
		$this->acting_as( 'administrator' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ), false );

		$this->assertTrue( $died, 'A bad nonce must be rejected (wp_die).' );
		$this->assertFalse( get_option( 'aafm_oauth_enabled', false ), 'A bad-nonce call must not write aafm_oauth_enabled.' );
		$this->assertFalse( get_option( 'aafm_oauth_dcr_enabled', false ), 'The wizard writes no DCR option.' );
	}

	/**
	 * The finish handler is nonce + manage_options gated: a subscriber is denied, the completion
	 * flag is never set, and no ability bundle is applied. Fails if the cap gate is removed.
	 */
	public function test_finish_handler_denies_subscriber_and_makes_no_state_change(): void {
		$this->acting_as( 'subscriber' );
		delete_option( 'aafm_enabled_abilities' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_finish', array( 'write' => '1' ), true );

		$this->assertTrue( $died, 'The handler must deny a subscriber (wp_die at 403).' );
		$this->assertFalse( get_option( 'aafm_quickconnect_finished', false ), 'A subscriber must not set the completion flag.' );
		$this->assertNotContains( 'aafm/create-post', aafm_get_enabled_abilities(), 'A denied finish must not apply the write bundle.' );
		$this->assertNotContains( 'aafm/get-posts', aafm_get_enabled_abilities(), 'A denied finish must not apply the read bundle.' );
	}

	/**
	 * A bad nonce is rejected before the finish handler applies anything, even for an admin. Fails
	 * if the check_ajax_referer gate is removed.
	 */
	public function test_finish_handler_rejects_bad_nonce_and_makes_no_state_change(): void {
		$this->acting_as( 'administrator' );
		delete_option( 'aafm_enabled_abilities' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_finish', array( 'write' => '1' ), false );

		$this->assertTrue( $died, 'A bad nonce must be rejected (wp_die).' );
		$this->assertFalse( get_option( 'aafm_quickconnect_finished', false ), 'A bad-nonce call must not set the completion flag.' );
		$this->assertNotContains( 'aafm/create-post', aafm_get_enabled_abilities(), 'A bad-nonce finish must not apply the write bundle.' );
	}

	/**
	 * The dismiss handler is nonce + manage_options gated: a subscriber is denied and the permanent
	 * opt-out flag is never set. Fails if the cap gate is removed.
	 */
	public function test_dismiss_handler_denies_subscriber_and_never_sets_flag(): void {
		$this->acting_as( 'subscriber' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_dismiss', array(), true );

		$this->assertTrue( $died, 'The handler must deny a subscriber (wp_die at 403).' );
		$this->assertFalse( get_option( 'aafm_quickconnect_dismissed', false ), 'A subscriber must not set the dismissed flag.' );
	}

	/**
	 * A bad nonce is rejected before the dismiss flag is set, even for an admin. Fails if the
	 * check_ajax_referer gate is removed.
	 */
	public function test_dismiss_handler_rejects_bad_nonce_and_never_sets_flag(): void {
		$this->acting_as( 'administrator' );

		$died = $this->run_ajax( 'aafm_ajax_quickconnect_dismiss', array(), false );

		$this->assertTrue( $died, 'A bad nonce must be rejected (wp_die).' );
		$this->assertFalse( get_option( 'aafm_quickconnect_dismissed', false ), 'A bad-nonce call must not set the dismissed flag.' );
	}

	/**
	 * Invoke an AJAX handler and return the decoded wp_send_json_* payload. Same in-process routing
	 * as {@see invoke_ajax()}, but the echoed JSON body is captured and decoded instead of discarded,
	 * so a caller can assert on `success` and the returned state - not just on option side effects.
	 *
	 * @param callable $handler The AJAX handler to invoke.
	 * @param array    $post    $_POST fields to set (the nonce is added automatically).
	 * @return array The decoded JSON response.
	 */
	private function capture_ajax_json( callable $handler, array $post = array() ): array {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$die = static function (): void {
			throw new \WPDieException( 'aafm-die' );
		};
		add_filter( 'wp_die_ajax_handler', static fn() => $die );
		add_filter( 'wp_die_handler', static fn() => $die );

		$nonce             = wp_create_nonce( 'aafm_admin' );
		$_POST['nonce']    = $nonce;
		$_REQUEST['nonce'] = $nonce;
		foreach ( $post as $key => $value ) {
			$_POST[ $key ] = $value;
		}

		ob_start();
		try {
			$handler();
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$body = (string) ob_get_clean();

		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_die_handler' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_POST['nonce'], $_REQUEST['nonce'] );
		foreach ( array_keys( $post ) as $key ) {
			unset( $_POST[ $key ] );
		}

		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * On a new install the wizard renders the switch on but OAuth is still off in the database. The
	 * markup must say so, so the JS saves OAuth when the URL is copied, and the copy must tell the
	 * operator that copying is what turns it on. Rendering writes nothing.
	 */
	public function test_wizard_render_reports_oauth_off_and_says_copying_turns_it_on(): void {
		$this->acting_as( 'administrator' );
		ob_start();
		aafm_quickconnect_render();
		$html = (string) ob_get_clean();

		$this->assertFalse( get_option( 'aafm_oauth_enabled', false ), 'Rendering the wizard must never write the OAuth option.' );
		$this->assertStringContainsString( 'data-qc-oauth-saved="0"', $html, 'The switch must carry the stored state, so the JS knows a copy has to save it.' );
		$this->assertStringContainsString( 'Copying the URL turns OAuth on.', $html );
		$this->assertStringContainsString( 'Copy the URL to turn OAuth on, then continue.', $html );
		$this->assertStringNotContainsString( 'It stays off until you continue', $html, 'The old line sent users to paste a URL that could not connect yet.' );
	}

	/**
	 * When OAuth is already on (a reopened wizard), the switch reports it and the hint says so.
	 */
	public function test_wizard_render_reports_oauth_on_when_already_saved(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_oauth_enabled', '1' );
		ob_start();
		aafm_quickconnect_render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-qc-oauth-saved="1"', $html );
		$this->assertStringContainsString( 'OAuth is on. Paste the URL into your agent, then continue.', $html );
	}

	/**
	 * The paste line names the same client menu paths the readme does.
	 */
	public function test_wizard_paste_line_follows_the_readme_client_paths(): void {
		$this->acting_as( 'administrator' );
		ob_start();
		aafm_quickconnect_render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'ChatGPT &rarr; Plugins &rarr; Add custom MCP server', $html );
		$this->assertStringContainsString( 'Claude &rarr; Customize &rarr; Connectors', $html );
	}

	/**
	 * On a valid privileged call the OAuth handler returns a success payload carrying the resulting
	 * enabled state, so the wizard's Continue step can trust the write before it advances. Turning it
	 * on returns success + '1'; turning it back off returns success + '0'. This is the contract the
	 * JS relies on to stop advancing on a failed write.
	 */
	public function test_oauth_handler_returns_success_and_resulting_state(): void {
		$this->acting_as( 'administrator' );

		$on = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );
		$this->assertTrue( $on['success'] ?? false, 'A valid privileged enable call must report success.' );
		$this->assertSame( '1', $on['data']['aafm_oauth_enabled'] ?? null, 'The payload must carry the resulting on state.' );
		$this->assertTrue( aafm_oauth_enabled() );

		$off = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '0' ) );
		$this->assertTrue( $off['success'] ?? false, 'A valid privileged disable call must report success.' );
		$this->assertSame( '0', $off['data']['aafm_oauth_enabled'] ?? null, 'The payload must carry the resulting off state.' );
		$this->assertFalse( aafm_oauth_enabled() );
	}

	/**
	 * A denied (subscriber) call returns a failure payload and changes no state, so the JS keeps the
	 * operator on the connection step. Pairs with the enable-path success contract above.
	 */
	public function test_oauth_handler_denied_call_reports_failure_without_state_change(): void {
		$this->acting_as( 'subscriber' );

		$json = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );

		$this->assertFalse( $json['success'] ?? true, 'A denied call must report failure.' );
		$this->assertFalse( get_option( 'aafm_oauth_enabled', false ), 'A denied call must not write the OAuth option.' );
	}

	/**
	 * Issue #90 - the wizard-only path used to leave a NON-connectable state.
	 *
	 * The wizard's connection step enables OAuth. Dynamic Client Registration is now on by default
	 * (its own toggle), so enabling OAuth from the wizard is enough to make registration effective:
	 * a user who set OAuth up entirely through the wizard - its whole purpose, since its copy says
	 * this "is what lets ChatGPT, Claude, and Manus connect" - now ends up connectable. Before, DCR
	 * defaulted off, so the AS metadata omitted registration_endpoint and POST /register 404'd. The
	 * wizard writes no DCR option; DCR is on by default without one.
	 */
	public function test_wizard_oauth_enable_advertises_registration_with_default_on_dcr(): void {
		$this->acting_as( 'administrator' );

		// Fixture: OAuth off, so no registration endpoint is advertised even though DCR is on by default.
		$this->assertFalse( aafm_oauth_enabled(), 'Fixture: OAuth starts off.' );
		$this->assertTrue( aafm_oauth_dcr_enabled(), 'Fixture: DCR is on by default.' );
		$this->assertArrayNotHasKey(
			'registration_endpoint',
			aafm_oauth_authorization_server_metadata(),
			'Fixture: with OAuth off the AS metadata must not advertise a registration endpoint.'
		);

		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );

		$this->assertTrue( aafm_oauth_enabled(), 'The explicit connection action turns OAuth on.' );
		$this->assertTrue( aafm_oauth_dcr_enabled(), 'DCR stays on by default; the wizard leaves a connectable state.' );
		$this->assertFalse(
			get_option( 'aafm_oauth_dcr_enabled', false ),
			'The wizard writes no separate DCR option - DCR is on by its own default.'
		);

		$meta = aafm_oauth_authorization_server_metadata();
		$this->assertArrayHasKey(
			'registration_endpoint',
			$meta,
			'With OAuth on and DCR on by default, discovery must advertise registration_endpoint.'
		);
		$this->assertStringContainsString( 'agent-abilities-for-mcp/oauth/register', (string) $meta['registration_endpoint'] );
	}

	/**
	 * Issue #90, end to end over the real REST stack: after the wizard enables OAuth, a DCR client
	 * can actually POST /oauth/register and get a 201 + client_id, instead of the disabled-route 404
	 * that the wizard-only path produced before. This is the assertion a real MCP client
	 * (claude.ai / ChatGPT) depends on to complete its first connect.
	 */
	public function test_wizard_oauth_enable_makes_register_endpoint_reachable(): void {
		if ( ! defined( 'AAFM_OAUTH_ALLOW_HTTP' ) ) {
			define( 'AAFM_OAUTH_ALLOW_HTTP', true );
		}
		aafm_install_oauth_tables();

		$this->acting_as( 'administrator' );

		// Wizard-only setup: the connection step is the ONLY thing the operator does.
		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook fired to populate the REST server in the test.
		do_action( 'rest_api_init' );

		$request = new \WP_REST_Request( 'POST', '/agent-abilities-for-mcp/oauth/register' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'redirect_uris' => array( 'https://app.example/cb' ),
					'client_name'   => 'Issue90 Client',
				)
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame(
			201,
			$response->get_status(),
			'A client must be able to self-register after the wizard connects OAuth; a 404 here is the issue #90 bug.'
		);
		$data = $response->get_data();
		$this->assertNotEmpty( $data['client_id'] ?? '', 'Registration must return a client_id.' );
	}

	/**
	 * Turning OAuth off again in the wizard stops advertising the registration endpoint, because the
	 * AS metadata gates registration_endpoint on OAuth being on. The DCR toggle itself is a separate
	 * setting the wizard does not touch, so it stays on by default; there is no orphaned registration
	 * surface because the register route also gates on OAuth.
	 */
	public function test_wizard_oauth_disable_stops_advertising_registration(): void {
		$this->acting_as( 'administrator' );

		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );
		$this->assertArrayHasKey( 'registration_endpoint', aafm_oauth_authorization_server_metadata(), 'Precondition: registration advertised while OAuth is on.' );

		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '0' ) );

		$this->assertFalse( aafm_oauth_enabled(), 'Turning the connection off turns OAuth off.' );
		$this->assertArrayNotHasKey(
			'registration_endpoint',
			aafm_oauth_authorization_server_metadata(),
			'With OAuth off, no registration endpoint is advertised, whatever the DCR toggle says.'
		);
		$this->assertTrue( aafm_oauth_dcr_enabled(), 'The wizard does not touch the DCR toggle; it stays on by default.' );
	}

	/**
	 * The OAuth handler's success payload reports the current DCR toggle state alongside OAuth, so
	 * the wizard's Continue step can reflect it. DCR is its own toggle: on by default, and reported
	 * as such whether OAuth is being turned on or off. When the operator has turned DCR off, the
	 * payload reports it off.
	 */
	public function test_oauth_handler_payload_reports_dcr_state(): void {
		$this->acting_as( 'administrator' );

		// DCR on by default: reported on both when enabling and disabling OAuth (it is independent).
		$on = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );
		$this->assertTrue( $on['success'] ?? false );
		$this->assertSame( '1', $on['data']['aafm_oauth_dcr_enabled'] ?? null, 'DCR is on by default.' );

		$off = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '0' ) );
		$this->assertTrue( $off['success'] ?? false );
		$this->assertSame( '1', $off['data']['aafm_oauth_dcr_enabled'] ?? null, 'DCR stays on; the wizard does not touch it.' );

		// With DCR explicitly turned off, the payload reflects that.
		update_option( 'aafm_oauth_dcr_enabled', '0' );
		$dcr_off = $this->capture_ajax_json( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );
		$this->assertSame( '0', $dcr_off['data']['aafm_oauth_dcr_enabled'] ?? null, 'A turned-off DCR toggle is reported off.' );
	}

	/**
	 * The finish handler's success payload reports the current DCR toggle state, so the success
	 * receipt reflects it. DCR is on by default, so a finish reports dcr_enabled 1 unless the operator
	 * turned the toggle off, in which case it reports 0. Removing the finish payload's dcr_enabled
	 * field fails this.
	 */
	public function test_finish_handler_payload_reports_dcr_state(): void {
		$this->acting_as( 'administrator' );

		// DCR on by default: the finish receipt reports it on.
		$on = $this->capture_ajax_json( 'aafm_ajax_quickconnect_finish', array( 'write' => '0' ) );
		$this->assertTrue( $on['success'] ?? false, 'A privileged finish must report success.' );
		$this->assertArrayHasKey( 'dcr_enabled', $on['data'] ?? array(), 'The finish payload must carry dcr_enabled.' );
		$this->assertSame( 1, $on['data']['dcr_enabled'] ?? null, 'DCR is on by default, so the finish receipt reports it on.' );

		// Operator turned DCR off: the finish receipt reports it off.
		delete_option( 'aafm_quickconnect_finished' );
		update_option( 'aafm_oauth_dcr_enabled', '0' );
		$off = $this->capture_ajax_json( 'aafm_ajax_quickconnect_finish', array( 'write' => '0' ) );
		$this->assertTrue( $off['success'] ?? false );
		$this->assertSame( 0, $off['data']['dcr_enabled'] ?? null, 'With DCR turned off, the finish receipt reports it off.' );
	}

	public function test_should_render_true_for_admin_on_first_run(): void {
		$this->acting_as( 'administrator' );
		$this->assertTrue( aafm_quickconnect_should_render() );
	}

	public function test_should_render_false_after_finished(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_quickconnect_finished', '1' );
		$this->assertFalse( aafm_quickconnect_should_render() );
	}

	public function test_should_render_false_after_permanent_dismiss(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_quickconnect_dismissed', '1' );
		$this->assertFalse( aafm_quickconnect_should_render() );
	}

	public function test_should_render_false_for_non_admin(): void {
		$this->acting_as( 'subscriber' );
		$this->assertFalse( aafm_quickconnect_should_render() );
	}

	/**
	 * The wizard renders on first run and its markup carries the live endpoint, but rendering it
	 * must NEVER write the OAuth option or the DCR option - it has no side effects on either toggle.
	 * OAuth's off-by-default posture and DCR's on-by-default posture are both preserved on load
	 * without a row being written.
	 */
	public function test_render_outputs_markup_without_enabling_oauth(): void {
		$this->acting_as( 'administrator' );
		$this->assertFalse( aafm_oauth_enabled(), 'Fixture: OAuth starts off.' );

		ob_start();
		aafm_quickconnect_render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="aafm-qc"', $html );
		$this->assertStringContainsString( aafm_endpoint_url(), $html );
		// The load did not turn OAuth on, and wrote no toggle rows.
		$this->assertFalse( aafm_oauth_enabled(), 'Rendering the wizard must not enable OAuth.' );
		$this->assertFalse( get_option( 'aafm_oauth_enabled', false ), 'No aafm_oauth_enabled row may be written on render.' );
		$this->assertFalse( get_option( 'aafm_oauth_dcr_enabled', false ), 'No aafm_oauth_dcr_enabled row may be written on render.' );
	}

	public function test_render_outputs_nothing_when_finished(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_quickconnect_finished', '1' );
		ob_start();
		aafm_quickconnect_render();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	/**
	 * OAuth flips on ONLY through the explicit connection-step action, and can be turned off the
	 * same way. Nothing else in the wizard touches the option.
	 */
	public function test_oauth_ajax_enables_only_on_explicit_action(): void {
		$this->acting_as( 'administrator' );
		$this->assertFalse( aafm_oauth_enabled(), 'Off before any explicit action.' );

		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '1' ) );
		$this->assertSame( '1', get_option( 'aafm_oauth_enabled' ) );
		$this->assertTrue( aafm_oauth_enabled() );

		$this->invoke_ajax( 'aafm_ajax_quickconnect_oauth', array( 'enabled' => '0' ) );
		$this->assertSame( '0', get_option( 'aafm_oauth_enabled' ) );
		$this->assertFalse( aafm_oauth_enabled() );
	}

	/**
	 * Finishing with write off records the completion flag and enables the read bundle only.
	 */
	public function test_finish_without_write_sets_flag_and_reads_only(): void {
		$this->acting_as( 'administrator' );
		$this->invoke_ajax( 'aafm_ajax_quickconnect_finish', array( 'write' => '0' ) );

		$this->assertSame( '1', get_option( 'aafm_quickconnect_finished' ) );
		$this->assertFalse( aafm_quickconnect_should_render(), 'The wizard is done, so it must not reopen.' );

		$enabled = aafm_get_enabled_abilities();
		$this->assertContains( 'aafm/get-posts', $enabled );
		$this->assertNotContains( 'aafm/create-post', $enabled );
	}

	/**
	 * Finishing with write on enables the content write bundle, still never a destructive ability.
	 */
	public function test_finish_with_write_enables_content_writes(): void {
		$this->acting_as( 'administrator' );
		$this->invoke_ajax( 'aafm_ajax_quickconnect_finish', array( 'write' => '1' ) );

		$enabled = aafm_get_enabled_abilities();
		$this->assertContains( 'aafm/create-post', $enabled );
		$this->assertNotContains( 'aafm/delete-post', $enabled );
	}

	/**
	 * "Don't show this again" sets the permanent opt-out flag, and the wizard stops rendering.
	 */
	public function test_dismiss_ajax_sets_permanent_flag(): void {
		$this->acting_as( 'administrator' );
		$this->invoke_ajax( 'aafm_ajax_quickconnect_dismiss' );

		$this->assertSame( '1', get_option( 'aafm_quickconnect_dismissed' ) );
		$this->assertFalse( aafm_quickconnect_should_render() );
	}

	/**
	 * The dismiss flag used to be a bare update_option() whose result was
	 * discarded, so a failed write still reported success and the client-side handler closed the
	 * modal regardless - the wizard would then silently reopen on the next visit with the operator
	 * believing they had permanently dismissed it. A failed write must now report an error and
	 * leave the option undismissed.
	 */
	public function test_dismiss_ajax_reports_failure_when_the_write_fails(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_quickconnect_dismissed', '0' );

		// Matches the bare option name, not only the `option_name = '...'` WHERE-clause shape:
		// a narrower match lets the row's existence-check SELECT fail while update_option()'s
		// own add_option() fallback still reaches the option name through an INSERT ... ON
		// DUPLICATE KEY UPDATE, which is not written as `option_name = '...'` and so would slip
		// through untouched and actually persist the new value - the opposite of the write
		// failure this test means to simulate.
		add_filter(
			'query',
			static function ( string $query ): string {
				return false !== strpos( $query, 'aafm_quickconnect_dismissed' )
					? 'SELECT * FROM aafm_missing_table_for_test'
					: $query;
			}
		);
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );

		$json = $this->capture_ajax_json( 'aafm_ajax_quickconnect_dismiss' );

		$wpdb->suppress_errors( $suppressed );
		remove_all_filters( 'query' );

		$this->assertFalse( (bool) ( $json['success'] ?? true ), 'A failed dismiss write must not report success.' );
		$this->assertSame( '0', get_option( 'aafm_quickconnect_dismissed' ), 'The undismissed state must survive a failed write.' );
	}

	/**
	 * The dedicated agent-user creation path stamps the plugin marker, so the onboarding
	 * "connected" signal recognises it. This is the same path the wizard's app-password branch uses.
	 */
	public function test_agent_user_creation_stamps_marker(): void {
		$this->acting_as( 'administrator' );
		$result = aafm_create_agent_user( aafm_quickconnect_agent_login() );

		$this->assertIsArray( $result );
		$user_id = (int) $result['user_id'];
		$this->assertSame( 1, (int) get_user_meta( $user_id, aafm_agent_user_marker_meta_key(), true ) );
		$this->assertNotSame( array(), aafm_created_agent_users() );
	}

	/**
	 * The wizard flags are part of the canonical config-option set, so a plugin reset returns the
	 * site to first-run: both flags are cleared and the wizard renders again.
	 */
	public function test_reset_returns_site_to_first_run(): void {
		$this->acting_as( 'administrator' );
		aafm_install_activity_log();
		aafm_install_oauth_tables();

		update_option( 'aafm_quickconnect_finished', '1' );
		update_option( 'aafm_quickconnect_dismissed', '1' );

		$names = aafm_config_option_names();
		$this->assertContains( 'aafm_quickconnect_finished', $names );
		$this->assertContains( 'aafm_quickconnect_dismissed', $names );
		$this->assertContains( 'aafm_menu_pointer_active', $names );

		aafm_reset_plugin();

		$this->assertFalse( get_option( 'aafm_quickconnect_finished', false ) );
		$this->assertFalse( get_option( 'aafm_quickconnect_dismissed', false ) );
		$this->assertTrue( aafm_quickconnect_should_render(), 'After a reset the wizard shows again.' );
	}

	/**
	 * The wizard's last screen.
	 *
	 * @return string
	 */
	private function wizard_html(): string {
		$this->acting_as( 'administrator' );
		ob_start();
		aafm_quickconnect_render();
		return (string) ob_get_clean();
	}

	/**
	 * Finishing the wizard saves settings; nothing has connected yet, so the finish screen must not
	 * say it has. The approve-in-your-client sentence stays.
	 */
	public function test_finish_screen_does_not_claim_connected_before_a_connection(): void {
		$html = $this->wizard_html();
		$this->assertStringNotContainsString( 'Connected and governed', $html );
		$this->assertStringNotContainsString( 'can reach this site through the MCP server now', $html );
		$this->assertStringContainsString( '<h2>Ready to connect</h2>', $html );
		$this->assertStringContainsString( 'approve the connection when it asks', $html );
		$this->assertStringNotContainsString( 'exactly what you allowed', $html, 'Tools are also limited by the role of the account the agent connects as.' );
		$this->assertStringContainsString( 'and only what its WordPress role permits', $html );
	}

	public function test_wizard_step_headers_are_buttons_inside_headings(): void {
		$html = $this->wizard_html();
		// h2 under the dialog's h1. No step is done yet, so no head can act: all start aria-disabled.
		$this->assertSame( 3, preg_match_all( '#<h2 class="aafm-qc-job-heading"><button type="button" class="aafm-qc-job-head" aria-expanded="(true|false)" aria-disabled="true">#', $html, $m ) );
		$this->assertSame( array( 'true', 'false', 'false' ), $m[1], 'Only the first step starts expanded.' );
		$this->assertStringNotContainsString( '<h3 class="aafm-qc-job-heading">', $html );
		// Only step heads that cannot act are aria-disabled; the app-password disclosure always works.
		$this->assertSame( 1, preg_match( '#<button type="button" class="aafm-qc-alttrigger"[^>]*>#', $html, $alt ) );
		$this->assertStringNotContainsString( 'aria-disabled', $alt[0] );
		$this->assertSame( 3, substr_count( $html, 'aria-disabled="true"' ), 'Exactly the three step heads.' );
		$this->assertStringNotContainsString( '<div class="aafm-qc-job-head"', $html );
	}

	public function test_wizard_progress_meter_has_progressbar_role_and_values(): void {
		$html = $this->wizard_html();
		$this->assertSame( 1, preg_match( '#<div class="aafm-qc-meter"([^>]*)>#', $html, $m ) );
		$this->assertStringContainsString( 'role="progressbar"', $m[1] );
		$this->assertStringContainsString( 'aria-valuemin="1"', $m[1] );
		$this->assertStringContainsString( 'aria-valuemax="3"', $m[1] );
		$this->assertStringContainsString( 'aria-valuenow="1"', $m[1] );
		$this->assertStringContainsString( 'aria-label="', $m[1] );
		$this->assertStringNotContainsString( 'aria-hidden', $m[1] );
	}

	public function test_wizard_render_updates_aria_valuenow(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled static asset from disk in a test.
		$js = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		$at = strpos( $js, 'if ( stepNow ) {', (int) strpos( $js, '#bindQuickConnect() {' ) );
		$this->assertNotFalse( $at );
		$branch = substr( $js, (int) $at, 500 );
		$this->assertStringContainsString( 'stepNow.textContent = String( state.step );', $branch );
		$this->assertStringContainsString( "meter?.setAttribute( 'aria-valuenow', String( state.step ) );", $branch );
		$this->assertStringContainsString( "head?.setAttribute( 'aria-expanded', String( i === state.step ) );", $js );
		$this->assertStringContainsString( "head?.setAttribute( 'aria-disabled', String( i >= state.step ) );", $js, 'Only a done step head can act.' );
	}

	public function test_wizard_shows_no_percent_beside_the_step_count(): void {
		$this->acting_as( 'administrator' );
		ob_start();
		aafm_quickconnect_render();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'data-qc-pct', $html );
		$this->assertStringNotContainsString( '0%', $html );
		$this->assertStringContainsString( 'data-qc-stepnow', $html );
		$this->assertStringContainsString( 'aria-valuetext="Step 1 of 3"', $html );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$js = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		$this->assertStringNotContainsString( 'qc-pct', $js );
	}
}

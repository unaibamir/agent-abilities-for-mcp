<?php
/**
 * Connection Doctor: the probe handler and its token rules, every check, the "could not test"
 * state, the support report's redaction, and the AJAX entry point. The loopback requests are
 * stubbed through pre_http_request, so nothing here talks to a network.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\Support\AjaxHarness;
use AAFM\Tests\Support\OutsideCheck;
use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;

final class ConnectionDoctorTest extends TestCase {

	use AjaxHarness;
	use OutsideCheck;

	/**
	 * Loopback requests the stub saw.
	 *
	 * @var array<int,array{url:string,args:array<string,mixed>}>
	 */
	private $requests = array();

	/**
	 * The SERVER_SOFTWARE value the test found, restored in tear_down().
	 *
	 * @var string|null
	 */
	private $server_software;

	/**
	 * The HTTPS server variable the test found, restored in tear_down().
	 *
	 * @var mixed
	 */
	private $https;

	/**
	 * Every probe slot a test armed or the doctor created, by transient name.
	 *
	 * @var list<string>
	 */
	private $slots_seen = array();

	/**
	 * The administrator the doctor runs as.
	 *
	 * @var int
	 */
	private $admin_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->requests        = array();
		$this->server_software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : null;
		$this->https           = isset( $_SERVER['HTTPS'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ) : null;
		update_option( 'permalink_structure', '/%postname%/' );
		// OAuth is off unless a test turns it on; a row leaked by another suite must not decide this one.
		delete_option( 'aafm_oauth_enabled' );
		$this->admin_id   = $this->acting_as( 'administrator' );
		$this->slots_seen = array();
		add_action(
			'set_transient',
			function ( $transient ): void {
				if ( 0 === strpos( (string) $transient, 'aafm_doctor_probe_' ) ) {
					$this->slots_seen[] = (string) $transient;
				}
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'wp_is_application_passwords_available' );
		remove_all_filters( 'aafm_doctor_known_blockers' );
		remove_all_filters( 'bp_enable_private_rest_apis' );
		remove_all_filters( 'aafm_test_bb_allowed_endpoint' );
		foreach ( $this->slots_seen as $slot ) {
			delete_transient( $slot );
		}
		delete_transient( 'aafm_doctor_header_seen' );
		delete_option( 'aafm_oauth_enabled' );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_COOKIE[ LOGGED_IN_COOKIE ] );
		if ( null === $this->server_software ) {
			unset( $_SERVER['SERVER_SOFTWARE'] );
		} else {
			$_SERVER['SERVER_SOFTWARE'] = $this->server_software;
		}
		if ( null === $this->https ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $this->https;
		}
		$this->reset_ajax_harness();
		parent::tear_down();
	}

	/**
	 * Stub every loopback request.
	 *
	 * @param callable $responder fn( string $url, array $args ): array|\WP_Error.
	 * @return void
	 */
	private function respond( callable $responder ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $responder ) {
				$this->requests[] = array(
					'url'  => (string) $url,
					'args' => (array) $args,
				);
				return $responder( (string) $url, (array) $args );
			},
			10,
			3
		);
	}

	/**
	 * A canned HTTP response in the shape pre_http_request wants.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 * @return array<string,mixed>
	 */
	private function http( int $code, string $body = '' ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The JSON body the probe handler sends.
	 *
	 * @param bool $seen  Whether the Authorization header arrived.
	 * @param bool $route Whether the MCP route is registered.
	 * @return string
	 */
	private function doctor_answer( bool $seen, bool $route = true ): string {
		return (string) wp_json_encode(
			array(
				'aafm_doctor' => array(
					'authorization_seen' => $seen,
					'route_registered'   => $route,
				),
			)
		);
	}

	/**
	 * Pick one doctor row by id.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @param string                         $id   Row id.
	 * @return array<string,mixed>
	 */
	private function row( array $rows, string $id ): array {
		foreach ( $rows as $row ) {
			if ( $id === $row['id'] ) {
				return $row;
			}
		}
		$this->fail( "No doctor row with id $id" );
	}

	/**
	 * A responder for a healthy site: the MCP route answers the probe, everything else is a 404.
	 *
	 * @return callable
	 */
	private function endpoint_ok(): callable {
		return function ( string $url ) {
			return false !== strpos( $url, 'agent-abilities-for-mcp' ) ? $this->http( 200, $this->doctor_answer( true ) ) : $this->http( 404 );
		};
	}

	/**
	 * A REST server stand-in that reports the MCP route as registered or not.
	 *
	 * @param bool $has_route Whether the MCP route is registered.
	 * @return \WP_REST_Server
	 */
	private function rest_server( bool $has_route ): \WP_REST_Server {
		$routes = $has_route ? array( aafm_mcp_rest_route() => array() ) : array( '/wp/v2/posts' => array() );
		return new class( $routes ) extends \WP_REST_Server {
			/**
			 * The routes this stand-in reports.
			 *
			 * @var array<string,mixed>
			 */
			private $fixed;

			/**
			 * Build the stand-in.
			 *
			 * @param array<string,mixed> $fixed Routes to report.
			 */
			public function __construct( array $fixed ) {
				parent::__construct();
				$this->fixed = $fixed;
			}

			/**
			 * The fixed routes.
			 *
			 * @param string $route_namespace Unused.
			 * @return array<string,mixed>
			 */
			public function get_routes( $route_namespace = '' ) {
				unset( $route_namespace );
				return $this->fixed;
			}
		};
	}

	/**
	 * A well-formed probe token for a user.
	 *
	 * @param int    $user_id The administrator's id.
	 * @param string $random  The 32-character random part.
	 * @return string
	 */
	private function token_for( int $user_id, string $random = 'abcdefghijklmnopqrstuvwxyz012345' ): string {
		return $user_id . '.' . $random;
	}

	/**
	 * Arm the one-shot probe the way aafm_doctor_probe() does.
	 *
	 * @param int    $user_id The administrator's id.
	 * @param string $token   The plain token.
	 * @return void
	 */
	private function arm( int $user_id, string $token ): void {
		set_transient( $this->slot( $user_id, $token ), hash( 'sha256', $token ), 60 );
	}

	/**
	 * The transient name of one token's slot.
	 *
	 * @param int    $user_id The administrator's id.
	 * @param string $token   The plain token.
	 * @return string
	 */
	private function slot( int $user_id, string $token ): string {
		return aafm_doctor_probe_key( $user_id, $token );
	}

	/**
	 * Assert that no probe slot the test saw is still stored.
	 *
	 * @param string $message Failure message.
	 * @return void
	 */
	private function assertNoSlotLeft( string $message ): void {
		$this->assertNotSame( array(), $this->slots_seen, 'The test saw no slot at all, so this check proves nothing.' );
		foreach ( $this->slots_seen as $slot ) {
			$this->assertFalse( get_transient( $slot ), $message );
		}
	}

	/**
	 * Every status the doctor explains.
	 *
	 * @return array<string,array{0:int,1:bool,2:string,3:string}>
	 */
	public function statuses(): array {
		return array(
			'401 oauth off'  => array( 401, false, 'warn', 'plugin' ),
			'401 oauth on'   => array( 401, true, 'fail', 'plugin' ),
			'403'            => array( 403, false, 'fail', 'host' ),
			'404'            => array( 404, false, 'fail', 'you' ),
			'406'            => array( 406, false, 'fail', 'host' ),
			'429'            => array( 429, false, 'warn', 'host' ),
			'500'            => array( 500, false, 'fail', 'host' ),
			'503'            => array( 503, false, 'fail', 'host' ),
			'302'            => array( 302, false, 'warn', 'you' ),
			'unexpected 418' => array( 418, false, 'warn', 'host' ),
		);
	}

	/**
	 * Each status maps to a verdict and a person who can fix it.
	 *
	 * @dataProvider statuses
	 *
	 * @param int    $code   HTTP status.
	 * @param bool   $oauth  Whether OAuth is on.
	 * @param string $status Wanted verdict.
	 * @param string $who    Wanted owner.
	 * @return void
	 */
	public function test_http_status_is_explained_with_who_fixes_it( int $code, bool $oauth, string $status, string $who ): void {
		$read = aafm_doctor_interpret_http_status( $code, $oauth );
		$this->assertSame( $status, $read['status'] );
		$this->assertSame( $who, $read['who'] );
		$this->assertNotSame( '', $read['detail'] );
	}

	/**
	 * A POST to the MCP route carrying the probe header.
	 *
	 * @param string $token The header value.
	 * @return \WP_REST_Request
	 */
	private function probe_request( string $token ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', aafm_mcp_rest_route() );
		$request->set_header( 'x-aafm-doctor', $token );
		return $request;
	}

	public function test_probe_handler_answers_a_live_token_exactly_once(): void {
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'AAFM-Doctor ' . $token;
		$request                       = $this->probe_request( $token );
		$server                        = $this->rest_server( true );

		$response = aafm_doctor_handle_probe( null, $server, $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame(
			array(
				'aafm_doctor' => array(
					'authorization_seen'     => true,
					'route_registered'       => true,
					'transport_headers_seen' => false,
					'json_body_seen'         => false,
				),
			),
			$response->get_data()
		);
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $request ), 'A token is good for one answer.' );
		$this->assertFalse( get_transient( $this->slot( $this->admin_id, $token ) ), 'The stored hash is deleted on use.' );
	}

	public function test_probe_answer_never_authenticates_anyone_and_never_echoes_the_token(): void {
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'AAFM-Doctor ' . $token;
		wp_set_current_user( 0 );

		$response = aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) );

		$this->assertSame( 0, get_current_user_id(), 'Answering the probe does not log anyone in.' );
		$this->assertSame( array( 'authorization_seen', 'route_registered', 'transport_headers_seen', 'json_body_seen' ), array_keys( $response->get_data()['aafm_doctor'] ) );
		$this->assertContainsOnly( 'bool', $response->get_data()['aafm_doctor'], true, 'Booleans and nothing else.' );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $response->get_headers(), 'No cookie or token header in the answer.' );
	}

	public function test_probe_handler_reports_a_stripped_authorization_header(): void {
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );

		$response = aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) );

		$this->assertFalse( $response->get_data()['aafm_doctor']['authorization_seen'] );
	}

	public function test_probe_handler_accepts_the_redirected_server_variable(): void {
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'AAFM-Doctor ' . $token;

		$response = aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) );

		$this->assertTrue( $response->get_data()['aafm_doctor']['authorization_seen'] );
	}

	public function test_probe_handler_reports_a_route_that_is_not_registered(): void {
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );

		$response = aafm_doctor_handle_probe( null, $this->rest_server( false ), $this->probe_request( $token ) );

		$this->assertFalse( $response->get_data()['aafm_doctor']['route_registered'] );
	}

	public function test_probe_handler_ignores_everything_that_is_not_a_live_probe(): void {
		$token  = $this->token_for( $this->admin_id );
		$server = $this->rest_server( true );
		$this->arm( $this->admin_id, $token );

		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $this->token_for( $this->admin_id, 'ZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZZ' ) ) ), 'Wrong token.' );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( '' ) ), 'Empty token.' );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( 'tok123' ) ), 'Not shaped like a probe token.' );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $token . 'x' ) ), 'Too long.' );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $this->admin_id . '.' . str_repeat( '!', 32 ) ) ), 'Bad characters.' );

		$other = new \WP_REST_Request( 'POST', '/wp/v2/posts' );
		$other->set_header( 'x-aafm-doctor', $token );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $other ), 'Another route.' );

		$get = new \WP_REST_Request( 'GET', aafm_mcp_rest_route() );
		$get->set_header( 'x-aafm-doctor', $token );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $get ), 'Not a POST.' );

		$taken = new \WP_REST_Response( array( 'x' => 1 ), 200 );
		$this->assertSame( $taken, aafm_doctor_handle_probe( $taken, $server, $this->probe_request( $token ) ), 'Never overrides an earlier answer.' );

		$this->assertNotFalse( get_transient( $this->slot( $this->admin_id, $token ) ), 'None of the refused calls consumed the live token.' );

		delete_transient( $this->slot( $this->admin_id, $token ) );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $token ) ), 'No live token.' );
	}

	public function test_a_token_is_bound_to_the_admin_who_started_the_run(): void {
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$token = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );
		$server = $this->rest_server( true );

		// The same random part presented under another user's id looks up that user's slot, which is empty.
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $this->token_for( $other ) ) ) );
		$this->assertNotFalse( get_transient( $this->slot( $this->admin_id, $token ) ), 'The admin\'s own slot is untouched.' );

		// A slot armed for another user does not answer a token carrying a different user id.
		$this->arm( $other, $this->token_for( $other ) );
		$this->assertNull( aafm_doctor_handle_probe( null, $server, $this->probe_request( $this->token_for( $this->admin_id, 'abcdefghijklmnopqrstuvwxyz012346' ) ) ) );
	}

	public function test_a_token_of_a_user_who_lost_manage_options_is_refused_and_burned(): void {
		$demoted = self::factory()->user->create( array( 'role' => 'editor' ) );
		$token   = $this->token_for( $demoted );
		$this->arm( $demoted, $token );

		$this->assertNull( aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) ) );
		$this->assertFalse( get_transient( $this->slot( $demoted, $token ) ), 'A refused token is still spent.' );
	}

	public function test_the_token_is_compared_in_constant_time_and_never_written_to_a_log(): void {
		// A timing-safe compare cannot be told from === by behaviour, so pin it in the source.
		$reflection = new \ReflectionFunction( 'aafm_doctor_handle_probe' );
		$source     = implode( '', array_slice( (array) file( (string) $reflection->getFileName() ), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1 ) );
		$this->assertStringContainsString( 'hash_equals(', $source );
		$this->assertStringNotContainsString( 'aafm_log_activity', $source );
		$this->assertStringNotContainsString( 'error_log', $source );

		$whole = implode( '', (array) file( (string) $reflection->getFileName() ) );
		$this->assertStringNotContainsString( 'aafm_log_activity', $whole, 'The Doctor never writes an activity row.' );
		$this->assertStringNotContainsString( 'error_log', $whole );
	}

	public function test_two_runs_by_the_same_admin_keep_separate_slots(): void {
		$first  = $this->token_for( $this->admin_id, 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' );
		$second = $this->token_for( $this->admin_id, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' );
		$this->assertNotSame( $this->slot( $this->admin_id, $first ), $this->slot( $this->admin_id, $second ) );
		$server = $this->rest_server( true );

		// Run one is in flight (its slot is armed) while run two starts, finishes and cleans up.
		$this->arm( $this->admin_id, $first );
		$this->arm( $this->admin_id, $second );
		$this->assertInstanceOf( \WP_REST_Response::class, aafm_doctor_handle_probe( null, $server, $this->probe_request( $second ) ) );
		$this->assertNotFalse( get_transient( $this->slot( $this->admin_id, $first ) ), 'Run two spending its token leaves run one\'s slot alone.' );
		$this->assertInstanceOf( \WP_REST_Response::class, aafm_doctor_handle_probe( null, $server, $this->probe_request( $first ) ), 'Run one is still answered.' );

		// A whole second doctor run (arm, request, delete) in the middle of a pending first run.
		$this->arm( $this->admin_id, $first );
		$this->respond( $this->endpoint_ok() );
		aafm_doctor_run_checks();
		$this->assertNotFalse( get_transient( $this->slot( $this->admin_id, $first ) ), 'A finished run deletes only its own slot.' );
		$this->assertInstanceOf( \WP_REST_Response::class, aafm_doctor_handle_probe( null, $server, $this->probe_request( $first ) ) );
	}

	public function test_the_doctor_row_is_not_labelled_like_the_rail_row(): void {
		$this->respond( $this->endpoint_ok() );
		$rail = aafm_diagnostic_auth_header_check();

		$this->assertNotSame( $rail['label'], $this->row( aafm_doctor_run_checks(), 'auth_header' )['label'] );
	}

	public function test_the_ajax_answer_carries_the_rail_row_as_it_now_reads(): void {
		$this->respond( $this->endpoint_ok() );
		$this->post_as( 'administrator' );

		$json = $this->run_handler( 'aafm_ajax_run_doctor' );

		$this->assertSame( 'pass', $json['data']['rail']['status'] );
		$this->assertSame( aafm_diagnostic_auth_header_check()['detail'], $json['data']['rail']['detail'] );
	}

	public function test_the_rail_row_can_be_found_by_the_script(): void {
		ob_start();
		aafm_render_connection_tab();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, 'data-check="auth_header"' ) );
	}

	public function test_the_probe_handler_is_hooked_first(): void {
		$this->assertSame( 1, has_filter( 'rest_pre_dispatch', 'aafm_doctor_handle_probe' ) );
	}

	public function test_a_healthy_site_passes_with_one_request_and_no_credentials_sent(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$stored = array();
		$this->respond(
			function ( string $url, array $args ) use ( &$stored ) {
				$stored[] = get_transient( $this->slot( $this->admin_id, (string) $args['headers']['X-AAFM-Doctor'] ) );
				return $this->endpoint_ok()( $url );
			}
		);

		$rows = aafm_doctor_run_checks();

		$this->assertSame( 'pass', $this->row( $rows, 'endpoint' )['status'] );
		$this->assertSame( 200, $this->row( $rows, 'endpoint' )['http'] );
		$this->assertSame( 'pass', $this->row( $rows, 'auth_header' )['status'] );
		$this->assertSame( 'pass', $this->row( $rows, 'app_passwords' )['status'] );
		$this->assertSame( 'pass', $this->row( $rows, 'permalinks' )['status'] );
		$this->assertSame( 'pass', $this->row( $rows, 'security_plugins' )['status'] );
		$this->assertCount( 1, $this->requests, 'One probe, no discovery requests while OAuth is off.' );

		$args  = $this->requests[0]['args'];
		$token = (string) ( $args['headers']['X-AAFM-Doctor'] ?? '' );
		$this->assertMatchesRegularExpression( '/^' . $this->admin_id . '\.[A-Za-z0-9]{32}$/', $token, 'Token is the admin id plus 32 random characters.' );
		$this->assertSame( 'AAFM-Doctor ' . $token, (string) ( $args['headers']['Authorization'] ?? '' ), 'An auth scheme core and the OAuth validator ignore.' );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertEmpty( $args['cookies'] ?? array(), 'No browser cookies ride along.' );
		$this->assertCount( 1, $stored );
		$this->assertSame( hash( 'sha256', $token ), $stored[0], 'Only a hash of the token is stored.' );
		$this->assertNotSame( $token, $stored[0] );
		$this->assertNoSlotLeft( 'The token does not outlive the run.' );
	}

	public function test_the_stored_token_has_a_short_lifetime(): void {
		$ttl = null;
		add_action(
			'set_transient',
			static function ( $transient, $value, $expiration ) use ( &$ttl ): void {
				unset( $value );
				if ( 0 === strpos( (string) $transient, 'aafm_doctor_probe_' ) ) {
					$ttl = $expiration;
				}
			},
			10,
			3
		);
		$this->respond( $this->endpoint_ok() );

		aafm_doctor_run_checks();

		$this->assertIsInt( $ttl );
		$this->assertGreaterThan( 0, $ttl );
		$this->assertLessThanOrEqual( 60, $ttl );
	}

	public function test_the_doctor_refuses_to_probe_without_an_administrator(): void {
		$this->respond( $this->endpoint_ok() );

		wp_set_current_user( 0 );
		$rows = aafm_doctor_run_checks();
		$this->assertSame( 'skip', $this->row( $rows, 'endpoint' )['status'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$rows = aafm_doctor_run_checks();
		$this->assertSame( 'skip', $this->row( $rows, 'endpoint' )['status'] );

		$this->assertSame( array(), $this->requests, 'No request, and so no token, for a user who may not run it.' );
	}

	public function test_a_stripped_header_is_a_host_failure_with_the_matching_snippet(): void {
		$this->respond(
			function () {
				return $this->http( 200, $this->doctor_answer( false ) );
			}
		);
		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3';

		$row = $this->row( aafm_doctor_run_checks(), 'auth_header' );

		$this->assertSame( 'fail', $row['status'] );
		$this->assertSame( 'host', $row['who'] );
		$this->assertStringContainsString( 'fastcgi_param HTTP_AUTHORIZATION', $row['fix'] );
		$this->assertStringNotContainsString( 'RewriteRule', $row['fix'] );

		$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.58 (Unix)';
		$row                        = $this->row( aafm_doctor_run_checks(), 'auth_header' );
		$this->assertStringContainsString( 'RewriteRule', $row['fix'] );
		$this->assertStringNotContainsString( 'fastcgi_param', $row['fix'] );

		$_SERVER['SERVER_SOFTWARE'] = 'SomethingElse/1';
		$row                        = $this->row( aafm_doctor_run_checks(), 'auth_header' );
		$this->assertStringContainsString( 'RewriteRule', $row['fix'] );
		$this->assertStringContainsString( 'fastcgi_param', $row['fix'] );
	}

	public function test_the_doctor_and_the_help_tab_share_one_header_snippet(): void {
		$snippets                   = aafm_authorization_header_snippets();
		$_SERVER['SERVER_SOFTWARE'] = 'SomethingElse/1';
		$fix                        = aafm_doctor_header_snippet();
		foreach ( array_merge( $snippets['apache'], $snippets['nginx'] ) as $line ) {
			$this->assertStringContainsString( $line, $fix, 'The Doctor shows the shared line.' );
		}

		ob_start();
		aafm_render_help_tab();
		$help = (string) ob_get_clean();
		foreach ( array_merge( $snippets['apache'], $snippets['nginx'] ) as $line ) {
			$this->assertStringContainsString( 'data-copy="' . esc_attr( $line ) . '"', $help, 'The Help tab shows the shared line.' );
		}
	}

	public function test_a_site_that_cannot_call_itself_says_could_not_test_and_never_fail(): void {
		$this->respond(
			static function () {
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to secret-host.internal port 443' );
			}
		);

		$rows = aafm_doctor_run_checks();

		$this->assertSame( 'skip', $this->row( $rows, 'endpoint' )['status'] );
		$this->assertSame( 'skip', $this->row( $rows, 'auth_header' )['status'] );
		foreach ( $rows as $row ) {
			if ( in_array( $row['id'], array( 'endpoint', 'auth_header' ), true ) ) {
				$this->assertNotSame( 'fail', $row['status'] );
			}
		}
		$report = aafm_doctor_build_report( $rows );
		$this->assertStringContainsString( 'http_request_failed', $report );
		$this->assertStringNotContainsString( 'secret-host.internal', $report );
		$this->assertNoSlotLeft( 'A failed request still spends the token.' );
	}

	public function test_a_blocked_request_is_explained_and_the_header_row_is_not_blamed(): void {
		$this->respond(
			function () {
				return $this->http( 403 );
			}
		);

		$rows = aafm_doctor_run_checks();

		$this->assertSame( 'fail', $this->row( $rows, 'endpoint' )['status'] );
		$this->assertSame( 'host', $this->row( $rows, 'endpoint' )['who'] );
		$this->assertSame( 403, $this->row( $rows, 'endpoint' )['http'] );
		$this->assertSame( 'skip', $this->row( $rows, 'auth_header' )['status'] );
	}

	public function test_an_unregistered_mcp_route_fails_the_endpoint_row_even_though_the_probe_was_answered(): void {
		$this->respond(
			function () {
				return $this->http( 200, $this->doctor_answer( true, false ) );
			}
		);

		$rows = aafm_doctor_run_checks();

		$endpoint = $this->row( $rows, 'endpoint' );
		$this->assertSame( 'fail', $endpoint['status'] );
		$this->assertSame( 'plugin', $endpoint['who'] );
		$this->assertSame( 200, $endpoint['http'] );
		$this->assertSame( 'pass', $this->row( $rows, 'auth_header' )['status'], 'The header check is still valid.' );
	}

	public function test_application_passwords_switched_off_by_a_filter_names_the_filter(): void {
		// Core's "supported" test is is_ssl() or a local environment; make it true so the row is the filtered one.
		$_SERVER['HTTPS'] = 'on';
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$this->respond( $this->endpoint_ok() );

		$row = $this->row( aafm_doctor_run_checks(), 'app_passwords' );

		$this->assertSame( 'fail', $row['status'] );
		$this->assertSame( 'plugin', $row['who'] );
		$this->assertStringContainsString( 'filter', $row['detail'] );
	}

	public function test_application_passwords_on_a_site_that_is_not_https_say_so(): void {
		if ( 'local' === wp_get_environment_type() || 'development' === wp_get_environment_type() ) {
			$this->markTestSkipped( 'Core treats a local environment as supported, so the plain-HTTP branch cannot be reached.' );
		}
		unset( $_SERVER['HTTPS'] );
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$this->respond( $this->endpoint_ok() );

		$row = $this->row( aafm_doctor_run_checks(), 'app_passwords' );

		$this->assertSame( 'fail', $row['status'] );
		$this->assertSame( 'you', $row['who'] );
	}

	/**
	 * Final review M4: behind a TLS-terminating proxy the home URL is https while the request is
	 * not, so "this site is on plain HTTP" would be wrong. The wording must name the proxy header.
	 * (The row itself is unreachable in a local environment, which core treats as supported.)
	 */
	public function test_unsupported_application_passwords_behind_a_tls_proxy_blame_the_forwarded_header(): void {
		$proxy = aafm_doctor_unsupported_detail( 'https' );
		$plain = aafm_doctor_unsupported_detail( 'http' );

		$this->assertStringContainsString( 'X-Forwarded-Proto', $proxy );
		$this->assertStringNotContainsString( 'plain HTTP', $proxy );
		$this->assertStringContainsString( 'plain HTTP', $plain );
	}

	public function test_http_and_https_site_urls(): void {
		$this->respond( $this->endpoint_ok() );
		update_option( 'home', 'http://example.org' );
		$this->assertSame( 'warn', $this->row( aafm_doctor_run_checks(), 'https' )['status'] );
		update_option( 'home', 'https://example.org' );
		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'https' )['status'] );
	}

	public function test_plain_permalinks_warn_and_pretty_pass(): void {
		$this->respond( $this->endpoint_ok() );
		update_option( 'permalink_structure', '' );
		$row = $this->row( aafm_doctor_run_checks(), 'permalinks' );
		$this->assertSame( 'warn', $row['status'] );
		$this->assertSame( 'you', $row['who'] );
		$this->assertStringContainsString( 'every OAuth connection ends', $row['detail'], 'The advice says what switching costs.' );
		$this->assertStringContainsString( 'the MCP endpoint card at the top of this tab', $row['detail'], 'The passing row shows no address, so the advice points where the new one is.' );
		$this->assertStringNotContainsString( 'this row shows', $row['detail'] );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'permalinks' )['status'] );
	}

	public function test_a_known_security_plugin_that_is_active_is_named(): void {
		add_filter(
			'aafm_doctor_known_blockers',
			static function ( array $known ): array {
				$known['fake-firewall/fake-firewall.php'] = 'Fake Firewall';
				return $known;
			}
		);
		update_option( 'active_plugins', array( 'fake-firewall/fake-firewall.php' ) );
		$this->respond( $this->endpoint_ok() );

		$row = $this->row( aafm_doctor_run_checks(), 'security_plugins' );

		$this->assertSame( 'warn', $row['status'] );
		$this->assertSame( 'plugin', $row['who'] );
		$this->assertStringContainsString( 'Fake Firewall', $row['detail'] );
	}

	public function test_oauth_discovery_is_checked_only_when_oauth_is_on(): void {
		$this->respond( $this->endpoint_ok() );
		$ids = wp_list_pluck( aafm_doctor_run_checks(), 'id' );
		$this->assertNotContains( 'oauth_discovery', $ids );

		update_option( 'aafm_oauth_enabled', '1' );
		$this->requests = array();
		remove_all_filters( 'pre_http_request' );
		$this->respond(
			function ( string $url ) {
				if ( false !== strpos( $url, '.well-known' ) ) {
					return $this->http( 404 );
				}
				return $this->http( 200, $this->doctor_answer( true ) );
			}
		);
		$row = $this->row( aafm_doctor_run_checks(), 'oauth_discovery' );

		$this->assertSame( 'fail', $row['status'] );
		$this->assertSame( 'host', $row['who'] );
		$this->assertStringContainsString( 'location ^~ /.well-known/', $row['fix'] );
		$this->assertSame( 404, $row['http'] );
		$this->assertCount( 4, $this->requests, 'One probe, the two discovery documents, and the REST copy.' );
	}

	public function test_oauth_discovery_passes_when_both_documents_answer_json(): void {
		update_option( 'aafm_oauth_enabled', '1' );
		$this->respond(
			function ( string $url ) {
				if ( false !== strpos( $url, '.well-known' ) ) {
					return $this->http( 200, '{"resource":"x"}' );
				}
				return $this->http( 200, $this->doctor_answer( true ) );
			}
		);

		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'oauth_discovery' )['status'] );
	}

	/**
	 * Run the doctor with OAuth on against one served authorization server document.
	 *
	 * @param array<string,mixed> $served Document.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows_for_served( array $served ): array {
		remove_all_filters( 'pre_http_request' );
		$this->respond(
			function ( string $url ) use ( $served ) {
				if ( false !== strpos( $url, 'oauth-authorization-server' ) ) {
					return $this->http( 200, (string) wp_json_encode( $served ) );
				}
				if ( false !== strpos( $url, 'oauth-protected-resource' ) ) {
					return $this->http( 200, (string) wp_json_encode( aafm_oauth_protected_resource_metadata() ) );
				}
				return $this->http( 200, $this->doctor_answer( true ) );
			}
		);
		return aafm_doctor_run_checks();
	}

	/**
	 * Port 443 is what https means without a port, on either side.
	 */
	public function test_an_address_on_the_same_site_and_port_is_the_same_route(): void {
		$route = '/agent-abilities-for-mcp/oauth/register';
		$same  = static fn( string $served, string $ours ): bool => aafm_doctor_same_route( $served . '/wp-json' . $route, $ours . '/wp-json' . $route, $route );
		$this->assertTrue( $same( 'https://site.example:443', 'https://site.example' ) );
		$this->assertTrue( $same( 'https://site.example', 'https://site.example:443' ) );
		$this->assertTrue( $same( 'https://site.example:8443', 'https://site.example:8443' ) );
		$this->assertFalse( $same( 'https://site.example:8443', 'https://site.example' ) );
		$this->assertFalse( $same( 'https://site.example', 'https://site.example:8443' ) );
		$this->assertFalse( $same( 'https://site.example:80', 'https://site.example' ) );
	}

	/**
	 * A page cache or another plugin can answer for the discovery address. Every difference that
	 * decides how an app signs in is reported.
	 */
	public function test_an_old_copy_of_the_discovery_document_is_reported(): void {
		$text = 'Apps receive an old copy of this site\'s sign-in details, or another plugin answers in its place. Clear your page cache and any CDN cache, then check again. To keep it from coming back, exclude these addresses from caching:';
		$key  = 'client_id_metadata_document_supported';
		update_option( 'aafm_oauth_enabled', '1' );
		$this->outside();
		$this->checked();
		$now = aafm_oauth_authorization_server_metadata();
		$this->assertTrue( $now[ $key ] );
		$register = 'registration_endpoint';

		$cases = array(
			'both the same'                      => array( $now, false ),
			'a language folder in the address'   => array( array( $register => home_url( '/de/wp-json/agent-abilities-for-mcp/oauth/register' ) ) + $now, false ),
			'plain permalinks, encoded'          => array( array( $register => home_url( '/index.php?rest_route=%2Fagent-abilities-for-mcp%2Foauth%2Fregister' ) ) + $now, false ),
			'from before the check passed'       => array( array_diff_key( $now, array( $key => 1 ) ), true ),
			'false in place of true'             => array( array( $key => false ) + $now, true ),
			'without registration'               => array( array_diff_key( $now, array( $register => 1 ) ), true ),
			'registration of another plugin'     => array( array( $register => home_url( '/wp-json/other/register' ) ) + $now, true ),
			'registration is not an address'     => array( array( $register => array() ) + $now, true ),
			'registration on another host'       => array( array( $register => 'https://other.example/wp-json/agent-abilities-for-mcp/oauth/register' ) + $now, true ),
			'another host, plain permalinks'     => array( array( $register => 'http://other.example/?rest_route=/agent-abilities-for-mcp/oauth/register' ) + $now, true ),
			'registration on another scheme'     => array( array( $register => set_url_scheme( $now[ $register ], 'https' ) ) + $now, true ),
			'registration on another port'       => array( array( $register => str_replace( 'example.org', 'example.org:8443', $now[ $register ] ) ) + $now, true ),
			'the default port, written out'      => array( array( $register => str_replace( 'example.org', 'example.org:80', $now[ $register ] ) ) + $now, false ),
			'the route in some other argument'   => array( array( $register => home_url( '/?next=/agent-abilities-for-mcp/oauth/register' ) ) + $now, true ),
			'the route in front of a longer one' => array( array( $register => home_url( '/wp-json/agent-abilities-for-mcp/oauth/register/other' ) ) + $now, true ),
			'capitals in the host'               => array( array( $register => str_replace( 'example.org', 'Example.ORG', $now[ $register ] ) ) + $now, false ),
			'a language as an argument'          => array( array( $register => home_url( '/?rest_route=/agent-abilities-for-mcp/oauth/register&lang=de' ) ) + $now, false ),
		);
		foreach ( $cases as $label => list( $served, $reported ) ) {
			$rows = $this->rows_for_served( $served );
			$this->assertSame( $reported, in_array( 'oauth_discovery_stale', array_column( $rows, 'id' ), true ), $label );
			if ( $reported ) {
				$row = $this->row( $rows, 'oauth_discovery_stale' );
				$this->assertSame( array( 'warn', 'you', $text ), array( $row['status'], $row['who'], $row['detail'] ), $label );
				$this->assertSame(
					array(
						home_url( '/.well-known/oauth-protected-resource' ),
						home_url( '/.well-known/oauth-authorization-server' ),
						rest_url( 'agent-abilities-for-mcp/oauth/protected-resource' ),
						rest_url( 'agent-abilities-for-mcp/oauth/authorization-server' ),
					),
					explode( "\n", $row['fix'] )
				);
			}
		}

		// Left over after the switch or registration went off.
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertStringContainsString( $text, $this->row( $this->rows_for_served( $now ), 'oauth_discovery_stale' )['detail'] );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		update_option( 'aafm_oauth_dcr_enabled', '0' );
		$this->assertStringContainsString( $text, $this->row( $this->rows_for_served( $now ), 'oauth_discovery_stale' )['detail'] );
		$this->assertNotContains( 'oauth_discovery_stale', array_column( $this->rows_for_served( array_diff_key( $now, array( $register => 1 ) ) ), 'id' ) );
	}

	public function test_the_older_reasons_for_an_old_document_come_first(): void {
		update_option( 'aafm_oauth_enabled', '1' );
		$this->outside();
		$row = $this->row( $this->rows_for_served( array( 'issuer' => 'https://old.example' ) ), 'oauth_discovery_stale' );
		$this->assertStringStartsWith( 'A discovery document names a different site address', $row['detail'] );
		$this->assertStringEndsWith( 'exclude these addresses from caching:', $row['detail'] );

		// Only the older reason: its own text, and no list.
		$this->checked();
		$row = $this->row( $this->rows_for_served( array( 'issuer' => 'https://old.example' ) + aafm_oauth_authorization_server_metadata() ), 'oauth_discovery_stale' );
		$this->assertStringStartsWith( 'A discovery document names a different site address', $row['detail'] );
		$this->assertStringNotContainsString( 'exclude these addresses', $row['detail'] );
		$this->assertSame( '', $row['fix'] );
	}

	public function test_the_row_about_web_addresses(): void {
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		$run = fn(): array => $this->rows_for_served( aafm_oauth_authorization_server_metadata() );
		$this->outside();
		$this->assertNotContains( 'cimd', array_column( $run(), 'id' ), 'Only while OAuth is on.' );
		$this->assertSame( 0, $this->checks );

		update_option( 'aafm_oauth_enabled', '1' );
		$row = $this->row( $run(), 'cimd' );
		$this->assertSame( 1, $this->checks, 'The run checks first.' );
		$this->assertSame( 'App details by web address', $row['label'] );
		$this->assertSame( array( 'pass', '' ), array( $row['status'], $row['who'] ) );
		$this->assertSame( 'This site can reach outside addresses, so apps can identify themselves with a web address. If an app shows a 403 error before the approval page appears, a firewall may be refusing the web address in the request. Ask your host to allow a web address inside requests to ' . home_url( '/?aafm_oauth=authorize' ) . ', ' . rest_url( 'agent-abilities-for-mcp/' ) . ' and ' . wp_login_url() . ' on this site, and to keep the firewall\'s other rules on for them. If the firewall also stops Revoke, Pause all access still works, but it stops every connection until you resume. If a sign-in fails, search the Activity Log for cimd to see why.', $row['detail'] );

		$this->outside( 503 );
		$row = $this->row( $run(), 'cimd' );
		$this->assertSame( array( 'warn', 'host', 'http_503' ), array( $row['status'], $row['who'], $row['code'] ) );
		$this->assertSame( 'This site could not reach api.wordpress.org, so apps are not told that they can use a web address. They register themselves instead. Ask your host to allow outgoing HTTPS requests.', $row['detail'] );
		update_option( 'aafm_oauth_dcr_enabled', '0' );
		$this->assertSame( 'This site could not reach api.wordpress.org, so apps are not told that they can use a web address. Dynamic client registration is off too, so new apps cannot connect. Ask your host to allow outgoing HTTPS requests.', $this->row( $run(), 'cimd' )['detail'] );

		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->checks = 0;
		$row          = $this->row( $run(), 'cimd' );
		$this->assertSame( array( 'pass', 'Off. Dynamic client registration is off too, so new apps cannot connect.' ), array( $row['status'], $row['detail'] ) );
		update_option( 'aafm_oauth_dcr_enabled', '1' );
		$this->assertSame( 'Off. Apps register themselves instead.', $this->row( $run(), 'cimd' )['detail'] );
		$this->assertSame( 0, $this->checks );
	}

	/**
	 * A block in wp-config.php is for the owner to lift, not the host.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_row_about_web_addresses_names_a_block_in_wp_config(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		update_option( 'aafm_oauth_enabled', '1' );
		$row = $this->row( $this->rows_for_served( aafm_oauth_authorization_server_metadata() ), 'cimd' );
		$this->assertSame( array( 'warn', 'you' ), array( $row['status'], $row['who'] ) );
		$this->assertSame( 'blocked_by_site', $row['code'] );
		$this->assertSame( 'WP_HTTP_BLOCK_EXTERNAL in wp-config.php blocks requests to outside addresses, so apps are not told that they can use a web address. They register themselves instead. Allowing only api.wordpress.org in WP_ACCESSIBLE_HOSTS is not enough, because this site also has to reach the apps\' own servers. If you want apps to use a web address, remove WP_HTTP_BLOCK_EXTERNAL. That also lets WordPress and your other plugins contact outside addresses, so leave it in place if apps can register themselves.', $row['detail'] );
	}

	/**
	 * Some causes have nothing to do with outgoing HTTPS, and that advice would never clear the warning.
	 */
	public function test_the_row_about_web_addresses_gives_advice_that_fits_the_cause(): void {
		update_option( 'aafm_oauth_enabled', '1' );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		$row = static function ( string $cause ): array {
			update_option(
				'aafm_oauth_cimd_health',
				array(
					'ok'      => false,
					'checked' => time(),
					'cause'   => $cause,
				)
			);
			return aafm_doctor_check_cimd();
		};
		$out = $row( 'proxy' );
		$this->assertSame( array( 'warn', '', 'proxy' ), array( $out['status'], $out['who'], $out['code'] ) );
		$this->assertSame( 'This site sends its requests through a proxy, and this plugin does not read app details through one, so apps are not told that they can use a web address. They register themselves instead.', $out['detail'] );
		$out = $row( 'no_curl' );
		$this->assertSame( array( 'warn', 'host', 'no_curl' ), array( $out['status'], $out['who'], $out['code'] ) );
		$this->assertSame( 'PHP on this site has no cURL extension, so apps are not told that they can use a web address. They register themselves instead. Ask your host to turn the extension on.', $out['detail'] );
		foreach ( array( 'dns', 'timeout', 'connect', 'tls', 'http_503' ) as $cause ) {
			$this->assertStringStartsWith( 'This site could not reach api.wordpress.org, ', $row( $cause )['detail'], $cause );
			$this->assertStringEndsWith( ' Ask your host to allow outgoing HTTPS requests.', $row( $cause )['detail'], $cause );
		}

		delete_option( 'aafm_oauth_cimd_health' );
		$this->outside();
		$served = aafm_oauth_authorization_server_metadata();
		$out    = QueryFaultInjector::fail_query( array( 'INSERT INTO', 'aafm_oauth_cimd_health' ), fn(): array => $this->row( $this->rows_for_served( $served ), 'cimd' ) );
		$this->assertSame( array( 'warn', 'you', '' ), array( $out['status'], $out['who'], $out['code'] ) );
		$this->assertSame( 'The result of the check for outside addresses could not be saved, so apps are not told that they can use a web address. They register themselves instead. Choose Check my connection to run it again.', $out['detail'] );
	}

	public function test_a_run_returns_the_new_line_under_the_switch(): void {
		update_option( 'aafm_oauth_enabled', '1' );
		$this->outside();
		$this->respond( $this->endpoint_ok() );
		$this->post_as( 'administrator' );
		$this->assertStringStartsWith( 'This site tells apps that they can use a web address. Last checked ', $this->run_handler( 'aafm_ajax_run_doctor' )['data']['cimd_status'] );
	}

	public function test_a_doctor_run_writes_no_activity_rows(): void {
		$this->respond( $this->endpoint_ok() );
		$before = aafm_activity_count();

		aafm_doctor_run_checks();

		$this->assertSame( $before, aafm_activity_count() );
	}

	public function test_a_probe_that_fails_or_is_refused_writes_no_activity_rows(): void {
		$before = aafm_activity_count();
		$token  = $this->token_for( $this->admin_id );
		$this->arm( $this->admin_id, $token );

		aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( 'bad' ) );
		aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) );
		aafm_doctor_handle_probe( null, $this->rest_server( true ), $this->probe_request( $token ) );

		$this->assertSame( $before, aafm_activity_count() );
	}

	public function test_the_rail_row_shows_the_last_probe_result_instead_of_a_permanent_warning(): void {
		$rail = static function (): array {
			return array_column( aafm_diagnostic_checks(), null, 'id' )['auth_header'];
		};

		$this->assertSame( 'warn', $rail()['status'], 'Not tested yet.' );

		$this->respond( $this->endpoint_ok() );
		aafm_doctor_run_checks();
		$this->assertSame( 'pass', $rail()['status'] );

		remove_all_filters( 'pre_http_request' );
		$this->respond(
			function () {
				return $this->http( 200, $this->doctor_answer( false ) );
			}
		);
		aafm_doctor_run_checks();
		$this->assertSame( 'fail', $rail()['status'] );

		remove_all_filters( 'pre_http_request' );
		$this->respond(
			static function () {
				return new \WP_Error( 'http_request_failed', 'x' );
			}
		);
		aafm_doctor_run_checks();
		$this->assertSame( 'warn', $rail()['status'], 'A run that could not test forgets the old answer.' );
	}

	public function test_the_connection_tab_has_one_authorization_header_row_in_the_rail(): void {
		ob_start();
		aafm_render_connection_tab();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, 'Authorization header reaches WordPress' ) );
	}

	public function test_the_report_holds_no_secret_and_no_site_host(): void {
		$admin_id = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'secretlogin-xyz',
			)
		);
		wp_set_current_user( $admin_id );
		$created = \WP_Application_Passwords::create_new_application_password( $admin_id, array( 'name' => 'doctor test' ) );
		$this->assertIsArray( $created );
		$_COOKIE[ LOGGED_IN_COOKIE ] = 'cookie-secret-value';
		$this->respond( $this->endpoint_ok() );

		$rows   = aafm_doctor_run_checks();
		$report = aafm_doctor_build_report( $rows );

		$token = (string) ( $this->requests[0]['args']['headers']['X-AAFM-Doctor'] ?? '' );
		$this->assertNotSame( '', $token );
		$this->assertStringNotContainsString( $token, $report, 'The probe token.' );
		$this->assertStringNotContainsString( substr( $token, strpos( $token, '.' ) + 1 ), $report, 'The random part of the probe token.' );
		$this->assertStringNotContainsString( (string) $created[0], $report, 'Application password.' );
		$this->assertStringNotContainsString( 'secretlogin-xyz', $report, 'User name.' );
		$this->assertStringNotContainsString( 'cookie-secret-value', $report, 'Cookie value.' );
		$this->assertStringNotContainsString( LOGGED_IN_COOKIE, $report, 'Cookie name.' );
		$this->assertStringNotContainsString( 'http://', $report, 'No URLs.' );
		$this->assertStringNotContainsString( 'https://', $report, 'No URLs.' );
		$this->assertStringNotContainsString( 'wp-json', $report, 'No endpoint path.' );
		$this->assertStringNotContainsString( 'example.org', $report, 'No host name.' );
		$this->assertStringContainsString( 'Plugin: ' . AAFM_VERSION, $report );
		$this->assertStringContainsString( '- endpoint: pass HTTP 200', $report );
		$this->assertStringContainsString( 'Active plugins (', $report );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $rows ), 'The rows the browser gets carry no token either.' );
	}

	public function test_the_ajax_entry_point_returns_rows_and_a_report_to_an_admin(): void {
		$this->respond( $this->endpoint_ok() );
		$this->post_as( 'administrator' );

		$json = $this->run_handler( 'aafm_ajax_run_doctor' );

		$this->assertTrue( (bool) ( $json['success'] ?? false ) );
		$this->assertContains( 'endpoint', wp_list_pluck( $json['data']['rows'], 'id' ) );
		$this->assertStringContainsString( 'Agent Abilities for MCP connection report', $json['data']['report'] );
	}

	public function test_the_ajax_entry_point_refuses_a_non_admin_and_a_bad_nonce_without_a_request(): void {
		$this->respond( $this->endpoint_ok() );

		$this->post_as( 'editor' );
		$json = $this->run_handler( 'aafm_ajax_run_doctor' );
		$this->assertFalse( (bool) ( $json['success'] ?? true ) );

		$this->post_as( 'administrator' );
		$_POST['nonce']    = 'bad';
		$_REQUEST['nonce'] = 'bad';
		$json              = $this->run_handler( 'aafm_ajax_run_doctor' );
		$this->assertSame( array(), $json );

		$this->assertSame( array(), $this->requests, 'No loopback request was made for either refused call.' );
	}

	public function test_the_connection_tab_renders_the_card_labelled_as_run_from_this_server(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_connection_tab();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="aafm-doctor"', $html );
		$this->assertStringContainsString( 'id="aafm-doctor-run"', $html );
		$this->assertStringContainsString( 'id="aafm-doctor-show-all"', $html );
		$this->assertMatchesRegularExpression( '/id="aafm-doctor-copy"[^>]*hidden/', $html );
		$this->assertStringContainsString( 'run from this site&#039;s own server', str_replace( '&apos;', '&#039;', $html ) );
	}

	/**
	 * Make BuddyBoss Platform's private REST switch read as on or off. The stub mirrors the real
	 * bp_enable_private_rest_apis() (bp-core/bp-core-options.php): a bool that ends in its own
	 * filter of the same name. Without BuddyBoss App the restriction applies whenever it is true.
	 *
	 * @param bool $on Whether private REST APIs are on.
	 * @return void
	 */
	private function buddyboss_private_rest( bool $on ): void {
		if ( ! function_exists( 'bp_enable_private_rest_apis' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a global vendor function cannot be declared inside this namespaced file.
			eval( 'function bp_enable_private_rest_apis( $default = false ) { return apply_filters( \'bp_enable_private_rest_apis\', (bool) $default ); }' );
		}
		add_filter( 'bp_enable_private_rest_apis', $on ? '__return_true' : '__return_false' );
	}

	public function test_doctor_flags_buddyboss_private_rest_with_a_specific_line(): void {
		$this->respond( $this->endpoint_ok() );
		update_option( 'aafm_oauth_enabled', '1' );
		$this->buddyboss_private_rest( false );
		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'security_plugins' )['status'], 'BuddyBoss with private REST off is no warning.' );

		$this->buddyboss_private_rest( true );
		$row = $this->row( aafm_doctor_run_checks(), 'security_plugins' );

		$this->assertSame( 'warn', $row['status'] );
		$this->assertSame( 'plugin', $row['who'] );
		$this->assertStringContainsString( 'BuddyBoss', $row['detail'] );
		$this->assertStringContainsString( 'Only authenticated users can access the REST API.', $row['detail'], 'The owner can match the error they saw.' );
		$this->assertStringContainsString( 'wp-json/agent-abilities-for-mcp/', $row['detail'] );
		$this->assertStringContainsString( 'Public Rest APIs', $row['detail'] );
		$this->assertStringNotContainsString( 'Application Password', $row['detail'], 'BuddyBoss lets a signed-in Application Password through.' );
	}

	public function test_doctor_buddyboss_line_is_silent_with_oauth_off(): void {
		$this->respond( $this->endpoint_ok() );
		$this->buddyboss_private_rest( true );
		$this->assertFalse( aafm_oauth_enabled(), 'precondition: OAuth is off.' );

		$this->assertFalse( aafm_doctor_buddyboss_private_rest(), 'Every call carries an Application Password, which BuddyBoss lets through.' );
		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'security_plugins' )['status'] );

		update_option( 'aafm_oauth_enabled', '1' );
		$this->assertTrue( aafm_doctor_buddyboss_private_rest(), 'With OAuth on, the unauthenticated OAuth routes are refused.' );
	}

	public function test_doctor_generic_rest_login_line_is_not_duplicated(): void {
		add_filter(
			'aafm_doctor_known_blockers',
			static function ( array $known ): array {
				$known['fake-firewall/fake-firewall.php'] = 'Fake Firewall';
				return $known;
			}
		);
		update_option( 'active_plugins', array( 'fake-firewall/fake-firewall.php' ) );
		update_option( 'aafm_oauth_enabled', '1' );
		$this->buddyboss_private_rest( true );
		// On a real BuddyBoss site with private REST on, the probe gets BuddyBoss's 401.
		$this->respond( fn() => $this->http( 401 ) );

		$rows   = aafm_doctor_run_checks();
		$detail = $this->row( $rows, 'security_plugins' )['detail'];
		$all    = implode( "\n", array_column( $rows, 'detail' ) );
		$probe  = $this->row( $rows, 'endpoint' )['detail'];

		$this->assertStringContainsString( 'Fake Firewall can restrict the REST API', $detail, 'The generic line names only the known plugins.' );
		$this->assertSame( 1, substr_count( $all, 'BuddyBoss has Private Rest APIs switched on' ), 'The BuddyBoss line appears once.' );
		$this->assertStringNotContainsString( 'BuddyBoss can restrict', $all, 'BuddyBoss is not also folded into the generic line.' );
		$this->assertSame( 1, substr_count( $all, 'can restrict the REST API' ) );
		$this->assertSame( 1, substr_count( $all, 'requires a login for the whole REST API' ), 'The generic 401 diagnosis appears once, on the endpoint row.' );
		$this->assertStringContainsString( 'A membership or security plugin is the usual cause', $probe, 'The endpoint row names the symptom.' );
		$this->assertStringNotContainsString( 'BuddyBoss', $probe, 'The cause is named once, on the plugins row.' );
	}

	public function test_doctor_401_diagnosis_names_membership_lockdown(): void {
		$read = aafm_doctor_interpret_http_status( 401, false );

		$this->assertStringContainsString( 'requires a login for the whole REST API', $read['detail'] );
		$this->assertStringContainsString( 'membership', $read['detail'] );
		$this->assertStringNotContainsString( 'even a correct Application Password', $read['detail'], 'A signed-in Application Password request gets through, as on the Connection tab.' );
		$this->assertStringContainsString( 'OAuth', $read['detail'] );
	}

	/**
	 * Make BuddyBoss's own endpoint check answer for this test. The stub mirrors the real
	 * bb_is_allowed_endpoint() (bp-core/bp-core-functions.php): true for an allowed route, null otherwise.
	 *
	 * @param array<int,string> $allowed Routes to allow.
	 * @return void
	 */
	private function buddyboss_allows( array $allowed ): void {
		if ( ! function_exists( 'bb_is_allowed_endpoint' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a global vendor function cannot be declared inside this namespaced file.
			eval( 'function bb_is_allowed_endpoint( $current_endpoint ) { return apply_filters( \'aafm_test_bb_allowed_endpoint\', null, $current_endpoint ); }' );
		}
		add_filter(
			'aafm_test_bb_allowed_endpoint',
			static fn( $verdict, string $route ) => in_array( $route, $allowed, true ) ? true : null,
			10,
			2
		);
	}

	public function test_doctor_buddyboss_line_clears_once_both_routes_are_public(): void {
		$this->respond( $this->endpoint_ok() );
		update_option( 'aafm_oauth_enabled', '1' );
		$this->buddyboss_private_rest( true );
		$oauth = '/' . aafm_oauth_rest_namespace();

		$this->buddyboss_allows( array( aafm_mcp_rest_route(), $oauth . '/token' ) );
		$this->assertSame( 'warn', $this->row( aafm_doctor_run_checks(), 'security_plugins' )['status'], 'Client registration is still blocked, and it is the first call an AI client makes.' );

		remove_all_filters( 'aafm_test_bb_allowed_endpoint' );
		$this->buddyboss_allows( array( $oauth . '/register', $oauth . '/token' ) );
		$this->assertSame( 'pass', $this->row( aafm_doctor_run_checks(), 'security_plugins' )['status'], 'The owner followed the advice, so the line is gone.' );
	}

	public function test_the_plugin_who_line_names_membership_plugins_too(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a plugin source file in a test.
		$js = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a plugin source file in a test.
		$page = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/page.php' );
		$this->assertStringContainsString( "'doctorWhoPlugin', 'A security or membership plugin may be the cause'", $js );
		$this->assertStringContainsString( "'doctorWhoPlugin'          => __( 'A security or membership plugin may be the cause'", $page );
	}
}

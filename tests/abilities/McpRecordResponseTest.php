<?php
/**
 * The MCP route's response filters read the bundled adapter's real answers.
 *
 * MCP Adapter 0.7.0 and later builds most responses as schema records and hands WordPress a
 * stdClass whose error member is a record object. The error reader used to accept arrays only, so
 * for those answers the transport log wrote no row and the status filter never ran. The sibling
 * tests feed the filters hand-built bodies; these send requests through the adapter itself, so a
 * change in what it returns fails here first.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Abilities;

use AAFM\Tests\TestCase;
use WP_REST_Request;
use WP_REST_Response;

final class McpRecordResponseTest extends TestCase {

	private const MODERN  = '2026-07-28';
	private const LEGACY  = '2025-11-25';
	private const ADDRESS = '203.0.113.21';

	/**
	 * $_SERVER as set_up() found it.
	 *
	 * @var array<string,mixed>
	 */
	private array $server = array();

	/**
	 * Whether this test already has a REST server of its own.
	 *
	 * @var bool
	 */
	private bool $has_rest_server = false;

	public function set_up(): void {
		parent::set_up();
		$this->server           = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::ADDRESS;
		// The transport log's per-address cap is a transient, which the per-test rollback may not reset.
		delete_transient( 'aafm_tx_' . md5( self::ADDRESS ) );
		$this->acting_as( 'administrator' );
	}

	public function tear_down(): void {
		$_SERVER = $this->server;
		parent::tear_down();
	}

	/**
	 * Send one JSON-RPC message through the real REST dispatch and the adapter. The request runs on
	 * a REST server of the test's own, built by mcp_spy_server() with rest_api_init fired and the
	 * MCP route on it. The base class puts the earlier server back in tear_down(), so the route
	 * never stays on the global server for a later test class to find.
	 *
	 * @param string               $body    JSON-RPC body.
	 * @param array<string,string> $headers Request headers besides Content-Type.
	 * @return array{0:WP_REST_Request,1:WP_REST_Response}
	 */
	private function send( string $body, array $headers ): array {
		$adapter = \WP\MCP\Core\McpAdapter::instance();
		if ( null === $adapter->get_server( 'aafm-server' ) ) {
			$this->in_action(
				'mcp_adapter_init',
				static function () use ( $adapter ): void {
					aafm_register_mcp_server( $adapter );
				}
			);
		}
		if ( ! $this->has_rest_server ) {
			$this->mcp_spy_server();
			$this->has_rest_server = true;
		}
		$request = new WP_REST_Request( 'POST', aafm_mcp_rest_route() );
		$request->set_header( 'Content-Type', 'application/json' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body( $body );
		$response = rest_do_request( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		return array( $request, $response );
	}

	/**
	 * A 2026-07-28 request body: the revision travels in the per-request _meta.
	 *
	 * @param string              $method JSON-RPC method.
	 * @param array<string,mixed> $params Params besides _meta.
	 * @return string
	 */
	private function modern_body( string $method, array $params = array() ): string {
		$params['_meta'] = array(
			'io.modelcontextprotocol/protocolVersion'    => self::MODERN,
			'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
		);
		return (string) wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 7,
				'method'  => $method,
				'params'  => $params,
			)
		);
	}

	/**
	 * The two headers every 2026-07-28 request carries.
	 *
	 * @param string $method JSON-RPC method.
	 * @return array<string,string>
	 */
	private function modern_headers( string $method ): array {
		return array(
			'MCP-Protocol-Version' => self::MODERN,
			'Mcp-Method'           => $method,
		);
	}

	/**
	 * Run the rest_post_dispatch chain the way WP_REST_Server::serve_request() does.
	 *
	 * @param WP_REST_Request  $request  Request.
	 * @param WP_REST_Response $response Dispatch result.
	 * @return WP_REST_Response
	 */
	private function served( WP_REST_Request $request, WP_REST_Response $response ): WP_REST_Response {
		return apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, applied as serve_request() does.
	}

	/**
	 * The (transport) rows written so far, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function transport_rows(): array {
		return aafm_query_activity(
			array(
				'ability'  => '(transport)',
				'per_page' => 50,
			)
		);
	}

	public function test_a_2026_07_28_unknown_method_is_read_and_logged_and_keeps_its_404(): void {
		list( $request, $response ) = $this->send( $this->modern_body( 'subscriptions/listen' ), $this->modern_headers( 'subscriptions/listen' ) );
		$this->assertInstanceOf( \stdClass::class, $response->get_data(), 'Fixture: the adapter answers with a schema record, not an array.' );
		$this->assertSame( 404, $response->get_status(), 'Fixture: the adapter answers an unknown method with 404.' );

		$this->assertSame( -32601, aafm_mcp_response_error_code( $response, $request ) );

		$out = $this->served( $request, $response );

		$this->assertSame( 404, $out->get_status(), 'MCP 2026-07-28 requires the 404 for a method the server does not implement.' );
		$this->assertSame( 11, has_filter( 'rest_post_dispatch', 'aafm_log_mcp_transport_outcome' ), 'The logger is hooked after the status filter.' );
		$rows = $this->transport_rows();
		$this->assertCount( 1, $rows, 'The refused request leaves one (transport) row.' );
		$this->assertSame( 'error', $rows[0]['status'] );
		foreach ( array( 'method_not_found', 'code:-32601', 'http:404', 'method:subscriptions/listen' ) as $part ) {
			$this->assertStringContainsString( $part, (string) $rows[0]['detail'] );
		}
	}

	public function test_a_rejected_header_is_logged_by_name(): void {
		list( $request, $response ) = $this->send( $this->modern_body( 'tools/list' ), array( 'MCP-Protocol-Version' => self::MODERN ) );
		$this->assertSame( 400, $response->get_status(), 'Fixture: the adapter refuses a request with no Mcp-Method header.' );

		$this->assertSame( -32020, aafm_mcp_response_error_code( $response, $request ) );
		$this->served( $request, $response );

		$rows = $this->transport_rows();
		$this->assertCount( 1, $rows );
		foreach ( array( 'header_mismatch', 'code:-32020', 'http:400' ) as $part ) {
			$this->assertStringContainsString( $part, (string) $rows[0]['detail'] );
		}
	}

	public function test_a_rejected_protocol_version_is_logged_by_name(): void {
		list( $request, $response ) = $this->send( '{"jsonrpc":"2.0","id":7,"method":"tools/list"}', array( 'MCP-Protocol-Version' => '2027-01-01' ) );
		$this->assertSame( 400, $response->get_status(), 'Fixture: the adapter refuses a revision it does not serve.' );

		$this->assertSame( -32022, aafm_mcp_response_error_code( $response, $request ) );
		$this->served( $request, $response );

		$rows = $this->transport_rows();
		$this->assertCount( 1, $rows );
		foreach ( array( 'unsupported_protocol_version', 'code:-32022', 'http:400' ) as $part ) {
			$this->assertStringContainsString( $part, (string) $rows[0]['detail'] );
		}
	}

	/**
	 * A client that cached its tool list can call a tool the owner has since switched off (the stale
	 * list case in the readme FAQ). The row that call leaves is its one trace in the Activity Log.
	 */
	public function test_an_unknown_tool_is_logged_again(): void {
		$headers             = $this->modern_headers( 'tools/call' );
		$headers['Mcp-Name'] = 'aafm-no-such-tool';
		$body                = $this->modern_body(
			'tools/call',
			array(
				'name'      => 'aafm-no-such-tool',
				'arguments' => new \stdClass(),
			)
		);

		list( $request, $response ) = $this->send( $body, $headers );

		$this->assertSame( -32602, aafm_mcp_response_error_code( $response, $request ) );
		$this->served( $request, $response );

		$rows = $this->transport_rows();
		$this->assertCount( 1, $rows );
		foreach ( array( 'invalid_params', 'code:-32602', 'method:tools/call' ) as $part ) {
			$this->assertStringContainsString( $part, (string) $rows[0]['detail'] );
		}
	}

	/**
	 * Open a session the way a client on the older revision does.
	 *
	 * @param string|int $id JSON-RPC id of the initialize request.
	 * @return array{0:WP_REST_Request,1:WP_REST_Response}
	 */
	private function initialize( $id ): array {
		$body = (string) wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'method'  => 'initialize',
				'params'  => array(
					'protocolVersion' => self::LEGACY,
					'capabilities'    => new \stdClass(),
					'clientInfo'      => array(
						'name'    => 'record-test',
						'version' => '1',
					),
				),
			)
		);
		$sent = $this->send( $body, array() );
		$this->assertSame( 200, $sent[1]->get_status(), 'Fixture: initialize succeeds.' );
		return $sent;
	}

	public function test_an_unknown_method_in_a_session_is_reported_in_band_and_logged(): void {
		list( , $init ) = $this->initialize( 1 );
		$session        = (string) ( $init->get_headers()['Mcp-Session-Id'] ?? '' );
		$this->assertNotSame( '', $session, 'Fixture: initialize opened a session.' );

		list( $request, $response ) = $this->send(
			'{"jsonrpc":"2.0","id":2,"method":"logging/setLevel","params":{"level":"info"}}',
			array(
				'Mcp-Session-Id'       => $session,
				'MCP-Protocol-Version' => self::LEGACY,
			)
		);
		$this->assertSame( 404, $response->get_status(), 'Fixture: the adapter maps method not found to 404 in a session too.' );
		$this->assertSame( -32601, aafm_mcp_response_error_code( $response, $request ) );

		$out = $this->served( $request, $response );

		$this->assertSame( 200, $out->get_status(), 'In a session a 404 reads as "the session ended", so the error is reported in band.' );
		$rows = $this->transport_rows();
		$this->assertCount( 1, $rows );
		foreach ( array( 'method_not_found', 'code:-32601', 'http:200', 'method:logging/setLevel' ) as $part ) {
			$this->assertStringContainsString( $part, (string) $rows[0]['detail'] );
		}
	}

	public function test_the_session_guard_keeps_the_request_id_of_a_real_initialize_answer(): void {
		list( $request, $response ) = $this->initialize( 'init-7' );
		$this->assertInstanceOf( \stdClass::class, $response->get_data(), 'Fixture: the adapter answers initialize with a schema record.' );
		// The session write is made to look lost: the store reads back empty.
		$lost = static function ( $value, $object_id, $meta_key ) {
			return 0 === strpos( (string) $meta_key, 'mcp_adapter_sessions' ) ? array( array() ) : $value;
		};
		add_filter( 'get_user_metadata', $lost, 10, 3 );
		try {
			$out = aafm_mcp_guard_unpersisted_session( $response, rest_get_server(), $request );
		} finally {
			remove_filter( 'get_user_metadata', $lost, 10 );
		}

		$this->assertSame( 500, $out->get_status() );
		$this->assertSame( 'init-7', $out->get_data()['id'], 'The client can match the error to its initialize call.' );
		$this->assertSame( -32603, $out->get_data()['error']['code'] );
	}
}

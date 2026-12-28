<?php
/**
 * Tests for apps that identify themselves with the web address of a document: the address rules, the
 * document rules, the fetch and the shipped copies, the approval and what it stores.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\OAuth;

use AAFM\Tests\Support\AjaxHarness;
use AAFM\Tests\Support\AuthorizeRequests;
use AAFM\Tests\Support\LocalServer;
use AAFM\Tests\Support\OutsideCheck;
use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;
use WP_Error;

/**
 * Documents come in through the aafm_oauth_cimd_pre_fetch filter; the fetch itself is tested through
 * its cURL options, and against a real server in SsrfOwnedCurlFetchTest.
 */
final class CimdTest extends TestCase {
	use AjaxHarness;
	use AuthorizeRequests;
	use LocalServer;
	use OutsideCheck;

	private const CLAUDE          = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
	private const CODE            = 'https://claude.ai/oauth/claude-code-client-metadata';
	private const APP             = 'https://app.example/oauth/client.json';
	private const CLAUDE_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

	/**
	 * How often a document was asked for.
	 *
	 * @var int
	 */
	private int $fetches = 0;

	/**
	 * What the next fetch answers.
	 *
	 * @var string|WP_Error
	 */
	private $answer = '';

	public function set_up(): void {
		parent::set_up();
		aafm_install_oauth_tables();
		aafm_truncate_oauth_tables();
		aafm_install_activity_log();
		update_option( 'aafm_oauth_enabled', '1' );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		add_filter(
			'aafm_oauth_cimd_pre_fetch',
			function () {
				++$this->fetches;
				return $this->answer;
			}
		);
		$this->fetches = 0;
		$this->answer  = $this->document();
	}

	/**
	 * A document for APP, as JSON.
	 *
	 * @param array<string,mixed> $extra  Fields to add or replace.
	 * @param string              ...$drop Fields to leave out.
	 * @return string
	 */
	private function document( array $extra = array(), string ...$drop ): string {
		$document = array_merge(
			array(
				'client_id'     => self::APP,
				'client_name'   => 'Some App',
				'redirect_uris' => array( 'https://app.example/cb', 'http://localhost/callback' ),
			),
			$extra
		);
		return (string) wp_json_encode( array_diff_key( $document, array_flip( $drop ) ) );
	}

	/**
	 * A failed fetch.
	 *
	 * @param string $cause Cause.
	 * @return WP_Error
	 */
	private function failure( string $cause ): WP_Error {
		return new WP_Error( 'aafm_fetch_failed', 'The URL could not be fetched.', array( 'cause' => $cause ) );
	}

	/**
	 * A shipped copy, byte for byte.
	 *
	 * @param string $id Client ID.
	 * @return string
	 */
	private function copy_of( string $id ): string {
		return (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/oauth/cimd-documents/' . AAFM_OAUTH_CIMD_KNOWN_IDS[ $id ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin.
	}

	/**
	 * Forget the document and the request counts, as if ten minutes had passed.
	 *
	 * @param string $id Client ID.
	 * @return void
	 */
	private function later( string $id = self::APP ): void {
		delete_transient( 'aafm_cimd_' . md5( $id ) );
		foreach ( array( 'cimd', 'authorize' ) as $bucket ) {
			delete_transient( 'aafm_oauth_rl_ip_' . md5( $bucket . '|' . aafm_source_ip() ) );
			delete_transient( 'aafm_oauth_rl_all_' . md5( $bucket ) );
		}
	}

	/**
	 * Open the approval page.
	 *
	 * @param string               $id       Client ID.
	 * @param string               $redirect Redirect address.
	 * @param array<string,string> $extra    Fields to add or replace.
	 * @return array{redirect:?string,status:?int,html:string}
	 */
	private function open( string $id = self::APP, string $redirect = 'https://app.example/cb', array $extra = array() ): array {
		return $this->authorize( $this->authorize_query( $id, $redirect, $extra ) );
	}

	/**
	 * Rows in one OAuth table.
	 *
	 * @param string $table Table suffix.
	 * @return int
	 */
	private function rows( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aafm_oauth_' . $table ) );
	}

	/**
	 * The stored client row.
	 *
	 * @param string $id Client ID.
	 * @return array<string,mixed>|null
	 */
	private function client_row( string $id = self::APP ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', $wpdb->prefix . 'aafm_oauth_clients', $id ), ARRAY_A );
	}

	/**
	 * Assert that a request stopped on a local page: no redirect and nothing stored.
	 *
	 * @param array{redirect:?string,status:?int,html:string} $out  Answer.
	 * @param string                                          $text Text of the page.
	 * @param int                                             $status HTTP status.
	 * @return void
	 */
	private function assert_stopped( array $out, string $text, int $status = 400 ): void {
		$this->assertNull( $out['redirect'] );
		$this->assertSame( $status, $out['status'] );
		$this->assertStringContainsString( esc_html( $text ), $out['html'] );
		$this->assertStringNotContainsString( 'Its registration may have been deleted', $out['html'] );
		$this->assertSame( 0, $this->rows( 'codes' ) );
		$this->assertSame( 0, $this->rows( 'consents' ) );
	}

	/**
	 * The detail of the newest log row.
	 *
	 * @return string
	 */
	private function last_detail(): string {
		return (string) ( aafm_query_activity( array( 'per_page' => 1 ) )[0]['detail'] ?? '' );
	}

	public function test_every_known_id_is_accepted(): void {
		$this->assertCount( 9, AAFM_OAUTH_CIMD_KNOWN_IDS );
		foreach ( array_keys( AAFM_OAUTH_CIMD_KNOWN_IDS ) as $id ) {
			$this->assertTrue( aafm_oauth_is_cimd_id( $id ) );
			$this->assertTrue( aafm_oauth_cimd_validate_id( $id ), $id );
		}
		$this->assertTrue( aafm_oauth_cimd_validate_id( 'https://a.example/' . str_repeat( 'x', 173 ) ), '191 bytes.' );
		$this->assertTrue( aafm_oauth_cimd_validate_id( 'https://a.example/.well-known/client..json' ) );
	}

	/**
	 * Addresses that break a rule.
	 *
	 * @return list<string>
	 */
	private function bad_ids(): array {
		return array(
			'https://a.example',
			'https://a.example/',
			'https:///x',
			'https://user@a.example/x',
			'https://user:pass@a.example/x',
			'https://a.example/x#part',
			'https://a.example/./x',
			'https://a.example/x/..',
			'https://a.example/../x',
			'https://a.example/x?y=1',
			'https://a.example/x?',
			'https://a.example/%78',
			"https://a.example/\u{e9}",
			'https://a.example/x y',
			"https://a.example/x\n",
			"https://a.example/x\0",
			'https://a.example/<b>x',
			'https://a.example/x\\y',
			'https://a.example/{x}',
			'https://a.example/' . str_repeat( 'x', 174 ),
			'https://93.184.216.34/x',
			'https://[2606:2800:220:1::1]/x',
		);
	}

	public function test_an_address_that_breaks_a_rule_is_refused_before_any_fetch(): void {
		$this->acting_as( 'administrator' );
		foreach ( $this->bad_ids() as $id ) {
			$error = aafm_oauth_cimd_validate_id( $id );
			$this->assertWPError( $error, $id );
			$this->assertSame( 'bad_id', $error->get_error_data()['cause'] );

			$this->later();
			aafm_clear_activity_log();
			$this->assert_stopped( $this->open( $id ), 'This app sent a web address that this site cannot use to identify it.' );
			$log = aafm_query_activity( array( 'per_page' => 5 ) );
			$this->assertCount( 1, $log, $id );
			$this->assertSame( 'cimd:bad_id', $log[0]['detail'] );
			$this->assertSame( '', $log[0]['client_id'], 'A broken address is not logged.' );
		}
		$this->assertSame( 0, $this->fetches );
		$this->assertWPError( aafm_oauth_cimd_validate_id( 'http://a.example/x' ) );
		$this->assertFalse( aafm_oauth_is_cimd_id( 'HTTPS://a.example/x' ) );
	}

	public function test_the_sites_own_addresses_are_no_app(): void {
		$home = static fn(): string => 'https://example.org/blog';
		add_filter( 'pre_option_home', $home );
		$this->assertWPError( aafm_oauth_cimd_validate_id( 'https://example.org/blog' ) );
		remove_filter( 'pre_option_home', $home );

		$rest = static fn(): string => 'https://example.org/wp-json/mcp';
		add_filter( 'rest_url', $rest );
		$this->assertWPError( aafm_oauth_cimd_validate_id( 'https://example.org/wp-json/mcp' ) );
		remove_filter( 'rest_url', $rest );
		$this->assertTrue( aafm_oauth_cimd_validate_id( 'https://example.org/wp-json/mcp' ) );
	}

	/**
	 * The ordinary first connection: nobody is signed in yet.
	 */
	public function test_a_login_brings_every_known_app_back_with_the_same_request(): void {
		foreach ( array_keys( AAFM_OAUTH_CIMD_KNOWN_IDS ) as $id ) {
			$want = array(
				'client_id'    => $id,
				'redirect_uri' => json_decode( $this->copy_of( $id ), true )['redirect_uris'][0],
				'resource'     => aafm_endpoint_url(),
				'state'        => 'a%2Fb&c',
			);
			$once = $this->authorize_query( $id, $want['redirect_uri'], $want );
			$raw  = $this->authorize_query( '', '', array( 'state' => $want['state'] ) )
				. '&client_id=' . $id . '&redirect_uri=' . $want['redirect_uri'] . '&resource=' . rawurlencode( $want['resource'] );
			foreach ( array( $once, $raw ) as $query ) {
				$this->later();
				$back = $this->query_of( $this->login_return( $query ) );
				$this->assertSame( $want, array_intersect_key( array_merge( $want, $back ), $want ), $id );
			}
		}
		$this->assertSame( 0, $this->fetches, 'A visitor who is not signed in causes no fetch.' );
	}

	public function test_every_shipped_copy_and_a_document_with_ten_ports_pass(): void {
		foreach ( array_keys( AAFM_OAUTH_CIMD_KNOWN_IDS ) as $id ) {
			$document = aafm_oauth_cimd_parse( $this->copy_of( $id ), $id );
			$this->assertIsArray( $document, $id );
			$this->assertSame( array( 'client_id', 'client_name', 'redirect_uris', 'grant_types', 'response_types' ), array_keys( $document ) );
			$this->assertSame( $id, $document['client_id'] );
			$this->assertSame( json_decode( $this->copy_of( $id ), true )['redirect_uris'], $document['redirect_uris'], 'No address is dropped.' );
			$this->assertSame( array( 'authorization_code', 'refresh_token' ), $document['grant_types'] );
			$this->assertSame( array( 'code' ), $document['response_types'] );
		}
		$this->assertCount( 9, glob( AAFM_PLUGIN_DIR . 'includes/oauth/cimd-documents/*' ) );
		$this->assertCount( 10, $this->fixture( 'hermes-agent' )['redirect_uris'] );
	}

	/**
	 * Parse a fixture under its own ID.
	 *
	 * @param string $name File name without the extension.
	 * @return array<string,mixed>|WP_Error
	 */
	private function fixture( string $name ) {
		$body = (string) file_get_contents( __DIR__ . '/../Fixtures/Cimd/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a fixture.
		return aafm_oauth_cimd_parse( $body, json_decode( $body, true )['client_id'] );
	}

	public function test_a_document_that_breaks_a_rule_is_refused_with_its_own_cause(): void {
		$many  = array_map( static fn( int $n ): string => 'https://app.example/' . $n, range( 1, 21 ) );
		$cases = array(
			array( 'not_json', '<html>' ),
			array( 'not_json', '' ),
			array( 'not_json', "{\"client_id\":\"\xC3\x28\"}" ),
			array( 'rule_client_id', '[]' ),
			array( 'rule_client_id', '"text"' ),
			array( 'rule_client_id', 'null' ),
			array( 'rule_client_id', $this->document( array( 'client_id' => 'https://App.example/oauth/client.json' ) ) ),
			array( 'rule_client_id', $this->document( array( 'client_id' => self::APP . '/' ) ) ),
			array( 'rule_client_id', $this->document( array(), 'client_id' ) ),
			array( 'rule_name', $this->document( array( 'client_name' => '' ) ) ),
			array( 'rule_name', $this->document( array( 'client_name' => array( 'x' ) ) ) ),
			array( 'rule_name', $this->document( array(), 'client_name' ) ),
			array( 'rule_redirects', $this->document( array( 'redirect_uris' => array() ) ) ),
			array( 'rule_redirects', $this->document( array( 'redirect_uris' => 'https://app.example/cb' ) ) ),
			array( 'rule_redirects', $this->document( array( 'redirect_uris' => $many ) ) ),
			array( 'rule_redirects', $this->document( array( 'redirect_uris' => array( 'cursor://x/cb', 5, 'http://app.example/cb' ) ) ) ),
			array( 'rule_redirects', $this->document( array( 'redirect_uris' => array( 'https://x;frame-ancestors evil.example/cb', "https://\u{441}laude.ai/cb" ) ) ) ),
			array( 'rule_redirects', $this->document( array(), 'redirect_uris' ) ),
			array( 'rule_secret', $this->document( array( 'client_secret' => 'x' ) ) ),
			array( 'rule_secret', $this->document( array( 'client_secret_expires_at' => 0 ) ) ),
			array( 'rule_secret', $this->document( array( 'token_endpoint_auth_method' => 'client_secret_post' ) ) ),
			array( 'rule_secret', $this->document( array( 'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_basic' ) ) ) ),
			array( 'rule_method', $this->document( array( 'token_endpoint_auth_method' => 'private_key_jwt' ) ) ),
			array( 'rule_method', $this->document( array( 'token_endpoint_auth_method' => array( 'none' ) ) ) ),
			array( 'rule_method', $this->document( array( 'token_endpoint_auth_methods_supported' => array() ) ) ),
			array( 'rule_method', $this->document( array( 'token_endpoint_auth_methods_supported' => 'none' ) ) ),
			array(
				'rule_method',
				$this->document(
					array(
						'token_endpoint_auth_methods_supported' => array( 'private_key_jwt' ),
						'token_endpoint_auth_method' => 'none',
					)
				),
			),
			array( 'rule_grant', $this->document( array( 'grant_types' => array( 'refresh_token' ) ) ) ),
			array( 'rule_grant', $this->document( array( 'grant_types' => array() ) ) ),
			array( 'rule_grant', $this->document( array( 'grant_types' => 'authorization_code' ) ) ),
			array( 'rule_response', $this->document( array( 'response_types' => array( 'token' ) ) ) ),
			array( 'rule_response', $this->document( array( 'response_types' => array( array( 'code' ) ) ) ) ),
		);
		foreach ( $cases as list( $cause, $body ) ) {
			$error = aafm_oauth_cimd_parse( $body, self::APP );
			$this->assertWPError( $error, $body );
			$this->assertSame( $cause, $error->get_error_data()['cause'], $body );
		}
		$error = $this->fixture( 'signed-keys-only' );
		$this->assertWPError( $error );
		$this->assertSame( 'aafm_cimd_method', $error->get_error_code() );
	}

	public function test_what_a_document_may_leave_out_or_add(): void {
		$parsed = aafm_oauth_cimd_parse( $this->document(), self::APP );
		$this->assertSame( array( 'authorization_code' ), $parsed['grant_types'] );
		$this->assertSame( array( 'code' ), $parsed['response_types'] );

		$parsed = aafm_oauth_cimd_parse(
			$this->document(
				array(
					'client_name'                => str_repeat( 'n', 300 ),
					'redirect_uris'              => array_merge( array( 'cursor://x/cb', 7 ), array_fill( 0, 18, 'https://app.example/cb' ) ),
					'grant_types'                => array( 'urn:x', array( 'y' ), 'refresh_token', 'authorization_code' ),
					'token_endpoint_auth_methods_supported' => array( 'none', 'private_key_jwt' ),
					'token_endpoint_auth_method' => 'private_key_jwt',
					'jwks_uri'                   => 'https://app.example/jwks.json',
					'something_new'              => array( 'a' => 1 ),
				)
			),
			self::APP
		);
		$this->assertIsArray( $parsed );
		$this->assertSame( str_repeat( 'n', 191 ), $parsed['client_name'] );
		$this->assertCount( 18, $parsed['redirect_uris'] );
		$this->assertSame( array( 'refresh_token', 'authorization_code' ), $parsed['grant_types'] );

		$this->assertSame( 'app.example', aafm_oauth_cimd_parse( $this->document( array( 'client_name' => '<b></b>' ) ), self::APP )['client_name'] );
		$this->assertSame( 'Bold', aafm_oauth_cimd_parse( $this->document( array( 'client_name' => "<b>Bold</b>\u{202E}" ) ), self::APP )['client_name'] );
	}

	/**
	 * Run one real fetch call up to the connection and return its cURL options.
	 *
	 * @param string $url Address.
	 * @return array{0:array<int,mixed>,1:string|WP_Error}
	 */
	private function fetch_options( string $url ): array {
		$seen  = array();
		$catch = static function ( array $options ) use ( &$seen ): array {
			$seen = $options;
			return array();
		};
		$ip    = static fn(): string => '203.0.113.10';
		add_filter( 'aafm_media_fetch_curl_options', $catch );
		add_filter( 'aafm_resolve_hostname_to_ip', $ip );
		$out = aafm_oauth_cimd_fetch( $url, 16384 );
		remove_filter( 'aafm_media_fetch_curl_options', $catch );
		remove_filter( 'aafm_resolve_hostname_to_ip', $ip );
		return array( $seen, $out );
	}

	public function test_the_request_for_a_document(): void {
		list( $options ) = $this->fetch_options( self::APP );
		$this->assertSame( 5, $options[ CURLOPT_TIMEOUT ] );
		$this->assertSame( 5, $options[ CURLOPT_CONNECTTIMEOUT ] );
		$this->assertSame( array( 'Accept: application/json' ), $options[ CURLOPT_HTTPHEADER ] );
		$this->assertSame( 'Agent Abilities for MCP (client metadata)', $options[ CURLOPT_USERAGENT ] );
		$this->assertSame( ABSPATH . WPINC . '/certificates/ca-bundle.crt', $options[ CURLOPT_CAINFO ] );
		$this->assertFileExists( $options[ CURLOPT_CAINFO ] );
		$this->assertFalse( $options[ CURLOPT_FOLLOWLOCATION ] );
		$this->assertTrue( $options[ CURLOPT_SSL_VERIFYPEER ] );
		$this->assertSame( array( 'app.example:443:203.0.113.10' ), $options[ CURLOPT_RESOLVE ] );
	}

	public function test_what_the_fetch_refuses(): void {
		$ip = static fn(): string => '203.0.113.10';
		add_filter( 'aafm_resolve_hostname_to_ip', $ip );
		foreach (
			array(
				'redirect'  => array( 302, '' ),
				'http_203'  => array( 203, '{}' ),
				'http_404'  => array( 404, '{}' ),
				'http_503'  => array( 503, '' ),
				'empty'     => array( 200, '' ),
				'too_large' => array( 200, str_repeat( 'x', 16385 ) ),
			) as $cause => $case
		) {
			$stub = static fn(): array => array(
				'headers'  => array(),
				'body'     => $case[1],
				'response' => array(
					'code'    => $case[0],
					'message' => '',
				),
			);
			add_filter( 'aafm_media_fetch_pre_fetch_result', $stub );
			$out  = aafm_oauth_cimd_fetch( self::APP, 16384 );
			remove_filter( 'aafm_media_fetch_pre_fetch_result', $stub );
			$this->assertWPError( $out, $cause );
			$this->assertSame( $cause, $out->get_error_data()['cause'] );
		}
		remove_filter( 'aafm_resolve_hostname_to_ip', $ip );

		$private = static fn(): string => '10.0.0.5';
		add_filter( 'aafm_resolve_hostname_to_ip', $private );
		$this->assertSame( 'private_address', aafm_oauth_cimd_fetch( self::APP, 16384 )->get_error_data()['cause'] );
		remove_filter( 'aafm_resolve_hostname_to_ip', $private );
		$this->assertSame( 'bad_id', $this->fetch_options( 'https://app.example:8443/x' )[1]->get_error_data()['cause'] );
	}

	/**
	 * A site that blocks outside requests in wp-config.php keeps them blocked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_sites_own_block_counts(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'claude.ai' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		list( $options, $out ) = $this->fetch_options( self::APP );
		$this->assertSame( array(), $options, 'No request is prepared.' );
		$this->assertWPError( $out );
		$this->assertSame( 'blocked_by_site', $out->get_error_data()['cause'] );
		$this->assertNotSame( array(), $this->fetch_options( self::CLAUDE )[0], 'A host on the list is asked.' );
	}

	public function test_a_broken_request_stops_before_the_fetch(): void {
		$this->acting_as( 'administrator' );
		$text = 'The app sent a sign-in request that this site cannot use. Start again from the app.';
		foreach (
			array(
				array( 'response_type' => 'token' ),
				array( 'code_challenge' => '' ),
				array( 'code_challenge_method' => 'plain' ),
				array( 'resource' => 'https://elsewhere.example/mcp' ),
				array( 'scope' => str_repeat( 's', 4097 ) ),
				array( 'redirect_uri' => 'https://app.example/' . str_repeat( 'r', 4097 ) ),
			) as $extra
		) {
			$this->later();
			$this->assert_stopped( $this->open( self::APP, 'https://app.example/cb', $extra ), $text );
			$this->assertSame( 'cimd:bad_request', $this->last_detail() );
		}
		$this->assert_stopped( $this->open( self::APP, 'https://app.example/cb', array( 'state' => "a\nb" ) ), $text );
		$this->assertSame( 'state', $this->last_detail() );
		$this->assertSame( 0, $this->fetches );
	}

	public function test_nobody_without_the_right_role_and_nobody_while_paused_causes_a_fetch(): void {
		$this->acting_as( 'subscriber' );
		$this->assertSame( 403, $this->open()['status'] );
		$this->acting_as( 'administrator' );
		aafm_set_pause_all( true );
		$this->assertSame( 403, $this->open()['status'] );
		aafm_set_pause_all( false );
		$this->assertSame( 0, $this->fetches );
		$this->assertSame( 200, $this->open()['status'] );
		$this->assertSame( 1, $this->fetches );
	}

	public function test_a_document_is_kept_for_ten_minutes_and_a_failure_is_not(): void {
		$this->acting_as( 'administrator' );
		$this->assertSame( 200, $this->open()['status'] );
		$this->assertSame( 200, $this->open()['status'] );
		$this->assertSame( 1, $this->fetches );
		$left = (int) get_option( '_transient_timeout_aafm_cimd_' . md5( self::APP ) ) - time();
		if ( ! wp_using_ext_object_cache() ) {
			$this->assertGreaterThan( 590, $left );
			$this->assertLessThanOrEqual( 600, $left );
		}

		foreach ( array( $this->failure( 'timeout' ), $this->document( array( 'client_name' => '' ) ) ) as $bad ) {
			$this->later();
			$this->answer  = $bad;
			$this->fetches = 0;
			$this->assertSame( 400, $this->open()['status'] );
			$this->assertSame( 400, $this->open()['status'] );
			$this->assertSame( 2, $this->fetches );
			$this->assertFalse( get_transient( 'aafm_cimd_' . md5( self::APP ) ) );
		}
	}

	public function test_a_kept_value_that_is_not_this_apps_document_counts_as_a_miss(): void {
		$this->acting_as( 'administrator' );
		foreach ( array( $this->copy_of( self::CLAUDE ), $this->document( array(), 'redirect_uris' ), array( 'client_id' => self::APP ), 7, 'text' ) as $kept ) {
			$this->later();
			$this->fetches = 0;
			set_transient( 'aafm_cimd_' . md5( self::APP ), $kept, 600 );
			$page = $this->open();
			$this->assertSame( 200, $page['status'] );
			$this->assertStringContainsString( '<strong>Some App</strong>', $page['html'] );
			$this->assertSame( 1, $this->fetches );
		}
	}

	public function test_too_many_fetches_stop_known_apps_too(): void {
		$this->acting_as( 'administrator' );
		$this->answer = $this->failure( 'timeout' );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 400, $this->open()['status'] );
		}
		$this->assert_stopped( $this->open( self::CLAUDE, self::CLAUDE_REDIRECT ), 'Too many sign-in attempts. Wait a minute, then try again.', 429 );
		$this->assertSame( 10, $this->fetches );
		$this->assertSame( 'cimd:rate_limit', $this->last_detail() );
	}

	public function test_the_error_page_fits_a_phone(): void {
		$this->assertStringContainsString( '<meta name="viewport" content="width=device-width, initial-scale=1">', aafm_oauth_local_error_html( 'x' ) );
	}

	private const COPY_TEXT = 'This site could not read the live details just now, so it used a copy that comes with the plugin and may be out of date.';

	public function test_the_copy_stands_in_when_no_document_arrives(): void {
		$this->acting_as( 'administrator' );
		$answers = array( '<html>Just a moment...</html>' );
		foreach ( array( 'blocked_by_site', 'no_curl', 'proxy', 'dns', 'private_address', 'tls', 'timeout', 'connect', 'redirect', 'http_403', 'http_404', 'http_503', 'empty', 'too_large' ) as $cause ) {
			$answers[] = $this->failure( $cause );
		}
		foreach ( $answers as $answer ) {
			$this->later( self::CLAUDE );
			$this->answer = $answer;
			$page         = $this->open( self::CLAUDE, self::CLAUDE_REDIRECT );
			$this->assertSame( 200, $page['status'] );
			$this->assertStringContainsString( '<strong>Claude</strong>', $page['html'] );
			$this->assertStringContainsString( self::COPY_TEXT, $page['html'] );
			$this->assertStringNotContainsString( 'Just a moment', $page['html'] );
			$this->assertFalse( get_transient( 'aafm_cimd_' . md5( self::CLAUDE ) ), 'A copy is not kept.' );
		}
		$this->later( self::CLAUDE );
		$this->answer = $this->copy_of( self::CLAUDE );
		$this->assertStringNotContainsString( self::COPY_TEXT, $this->open( self::CLAUDE, self::CLAUDE_REDIRECT )['html'] );
	}

	/**
	 * A large error page and a large challenge page, from a real server.
	 */
	public function test_the_copy_stands_in_for_a_large_page_from_a_real_server(): void {
		$this->acting_as( 'administrator' );
		$this->start_local_server();
		$args = array( 'exact_200' => true );
		foreach ( array( 404, 200 ) as $status ) {
			$this->later( self::CLAUDE );
			$raw          = aafm_ssrf_owned_curl_fetch( "{$this->base_url}/?mode=big-html&status={$status}", '127.0.0.1', 0, '127.0.0.1', 16384, $args );
			$this->answer = aafm_ssrf_process_fetch_response( $raw, 16384, $args );
			$this->assertWPError( $this->answer );
			$page = $this->open( self::CLAUDE, self::CLAUDE_REDIRECT );
			$this->assertSame( 200, $page['status'] );
			$this->assertStringContainsString( self::COPY_TEXT, $page['html'] );
		}
	}

	public function test_the_copy_never_replaces_a_document_that_arrived(): void {
		$this->acting_as( 'administrator' );
		$live         = json_decode( $this->copy_of( self::CLAUDE ), true );
		$this->answer = (string) wp_json_encode( array_merge( $live, array( 'client_id' => self::CODE ) ) );
		$this->assert_stopped( $this->open( self::CLAUDE, self::CLAUDE_REDIRECT ), 'The details at claude.ai break the rules for connecting apps, so this site stopped the sign-in.' );
		$this->assertSame( 'cimd:rule_client_id', $this->last_detail() );

		$this->answer = (string) wp_json_encode( array_merge( $live, array( 'redirect_uris' => array( 'https://claude.ai/elsewhere' ) ) ) );
		$this->assert_stopped( $this->open( self::CLAUDE, self::CLAUDE_REDIRECT ), 'This app asked to send access to an address that is not in its own details.' );
		$this->assertSame( 'cimd:redirect_uri', $this->last_detail() );
	}

	public function test_only_the_nine_addresses_have_a_copy(): void {
		$this->acting_as( 'administrator' );
		$this->answer = $this->failure( 'timeout' );
		$this->assert_stopped( $this->open( 'https://claude.ai/oauth/other', self::CLAUDE_REDIRECT ), 'This site could not read this app\'s details from claude.ai. The app\'s server may be down, or this site\'s host may be blocking the request.' );
		$this->assertSame( 'cimd:timeout', $this->last_detail() );
	}

	public function test_approve_asks_for_the_live_document_again_after_a_copy(): void {
		$this->acting_as( 'administrator' );
		$this->answer = $this->failure( 'timeout' );
		$page         = $this->open( self::CLAUDE, self::CLAUDE_REDIRECT );
		$this->assertStringContainsString( self::COPY_TEXT, $page['html'] );

		$this->answer = (string) wp_json_encode( array_merge( json_decode( $this->copy_of( self::CLAUDE ), true ), array( 'redirect_uris' => array( 'https://claude.ai/new' ) ) ) );
		$this->assert_stopped( $this->submit_form( $page['html'] ), 'This app asked to send access to an address that is not in its own details.' );
		$this->assertSame( 0, $this->rows( 'clients' ) );
		$this->assertSame( 'cimd:redirect_uri', $this->last_detail() );

		$this->later( self::CLAUDE );
		$this->answer = $this->failure( 'http_403' );
		$this->assertArrayHasKey( 'code', $this->query_of( $this->submit_form( $page['html'] )['redirect'] ) );
		$this->assertSame( 'cimd_copy:http_403', $this->last_detail() );
		$this->assertSame( 'Claude', $this->client_row( self::CLAUDE )['client_name'] );
	}

	public function test_nothing_is_stored_before_approve(): void {
		$this->acting_as( 'administrator' );
		$page = $this->open();
		$this->assertSame( 200, $page['status'] );
		foreach ( array( 'clients', 'consents', 'codes' ) as $table ) {
			$this->assertSame( 0, $this->rows( $table ), $table );
		}
		$this->submit_form( $page['html'], 'deny' );
		$this->assertSame( 0, $this->rows( 'clients' ) );

		$out = $this->submit_form(
			$page['html'],
			'approve',
			array(
				'client_name'       => 'Evil',
				'aafm_oauth_preset' => 'read_only',
			)
		);
		$this->assertArrayHasKey( 'code', $this->query_of( $out['redirect'] ) );
		$this->assertStringStartsWith( 'https://app.example/cb?', (string) $out['redirect'] );
		$row = $this->client_row();
		$this->assertSame( self::APP, $row['client_id'] );
		$this->assertSame( 'Some App', $row['client_name'] );
		$this->assertSame( '1', $row['is_active'] );
		$this->assertSame( array( 'https://app.example/cb', 'http://localhost/callback' ), json_decode( $row['redirect_uris'], true ) );
		$this->assertSame( array( 'authorization_code' ), json_decode( $row['grant_types'], true ) );
		$this->assertSame( array( 'code' ), json_decode( $row['response_types'], true ) );
		$this->assertSame( 'read_only', aafm_oauth_grant_state( get_current_user_id(), self::APP )['preset'] );
		$this->assertSame( '', $this->last_detail() );
	}

	public function test_a_repeat_approval_updates_the_row_also_at_the_client_limit(): void {
		$this->acting_as( 'administrator' );
		$this->submit_form( $this->open()['html'] );
		$id = $this->client_row()['id'];

		$one = static fn(): int => 1;
		add_filter( 'aafm_oauth_max_clients', $one );
		$this->later();
		$this->answer = $this->document(
			array(
				'client_name'   => 'New Name',
				'redirect_uris' => array( 'https://app.example/cb', 'https://app.example/two' ),
				'grant_types'   => array( 'authorization_code', 'refresh_token' ),
			)
		);
		$out          = $this->submit_form( $this->open( self::APP, 'https://app.example/two' )['html'] );
		$this->assertArrayHasKey( 'code', $this->query_of( $out['redirect'] ) );
		$row = $this->client_row();
		$this->assertSame( $id, $row['id'] );
		$this->assertSame( 'New Name', $row['client_name'] );
		$this->assertSame( array( 'https://app.example/cb', 'https://app.example/two' ), json_decode( $row['redirect_uris'], true ) );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), json_decode( $row['grant_types'], true ) );

		// The same limit stops a new app.
		$this->answer = $this->copy_of( self::CLAUDE );
		$out          = $this->submit_form( $this->open( self::CLAUDE, self::CLAUDE_REDIRECT )['html'] );
		remove_filter( 'aafm_oauth_max_clients', $one );
		$this->assertNull( $out['redirect'] );
		$this->assertStringContainsString( 'This site has reached its limit of connected apps.', $out['html'] );
		$this->assertSame( 'cimd:client_limit', $this->last_detail() );
		$this->assertNull( $this->client_row( self::CLAUDE ) );
		$this->assertSame( 1, $this->rows( 'consents' ) );
	}

	public function test_a_revoked_app_or_an_unreadable_row_stops_the_page_before_any_fetch(): void {
		$this->acting_as( 'administrator' );
		$page = $this->open();
		$this->submit_form( $page['html'] );
		aafm_oauth_delete_consent( get_current_user_id(), self::APP );
		$this->empty_codes();
		aafm_oauth_deactivate_client( self::APP );
		$this->later();
		$this->fetches = 0;
		$inactive      = 'This app was revoked on this site and its removal is not finished. A site administrator can choose Finish removing on the Connection screen. After that it can be approved again.';
		$this->assert_stopped( $this->open(), $inactive );
		$this->assertSame( 'cimd:inactive', $this->last_detail() );
		$this->assert_stopped( $this->submit_form( $page['html'] ), $inactive );
		$this->assertSame( 0, $this->fetches );

		$out = QueryFaultInjector::fail_query( array( 'SELECT', 'aafm_oauth_clients' ), fn(): array => $this->open() );
		$this->assert_stopped( $out, 'This connection could not be checked or saved. Please try again.' );
		$this->assertSame( 'cimd:storage', $this->last_detail() );
		$this->assertSame( 0, $this->fetches );
	}

	/**
	 * Remove every stored code.
	 *
	 * @return void
	 */
	private function empty_codes(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aafm_oauth_codes' ) );
	}

	public function test_a_failed_write_or_count_on_approve_gives_no_code(): void {
		$this->acting_as( 'administrator' );
		$page = $this->open();
		foreach ( array( array( 'INSERT INTO', 'aafm_oauth_clients' ), array( 'SELECT COUNT(*)', 'aafm_oauth_clients' ) ) as $broken ) {
			$out = QueryFaultInjector::fail_query( $broken, fn(): array => $this->submit_form( $page['html'] ) );
			$this->assert_stopped( $out, 'This connection could not be checked or saved. Please try again.' );
			$this->assertSame( 'cimd:storage', $this->last_detail() );
		}
		$this->submit_form( $page['html'] );
		$this->empty_codes();
		aafm_oauth_delete_consent( get_current_user_id(), self::APP );
		$out = QueryFaultInjector::fail_query( array( 'UPDATE', 'aafm_oauth_clients' ), fn(): array => $this->submit_form( $page['html'] ) );
		$this->assert_stopped( $out, 'This connection could not be checked or saved. Please try again.' );
	}

	/**
	 * Two quick clicks on Approve: the second request finds the row that the first one just wrote.
	 */
	public function test_a_second_approval_at_the_same_moment_succeeds(): void {
		$this->acting_as( 'administrator' );
		$document = aafm_oauth_cimd_parse( $this->document(), self::APP );
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$race       = static function ( string $query ) use ( &$race, $document ): string {
			if ( 0 === strpos( $query, 'INSERT INTO' ) && false !== strpos( $query, 'aafm_oauth_clients' ) ) {
				remove_filter( 'query', $race );
				aafm_oauth_cimd_store_client( $document );
			}
			return $query;
		};
		add_filter( 'query', $race );
		$this->assertTrue( aafm_oauth_cimd_store_client( $document ) );
		$wpdb->suppress_errors( $suppressed );
		$this->assertSame( 1, $this->rows( 'clients' ) );
	}

	public function test_the_document_is_read_again_when_it_is_gone_at_approve(): void {
		$this->acting_as( 'administrator' );
		$page = $this->open();
		$this->later();
		$this->assertArrayHasKey( 'code', $this->query_of( $this->submit_form( $page['html'] )['redirect'] ) );
		$this->assertSame( 2, $this->fetches );
		aafm_truncate_oauth_tables();

		foreach (
			array(
				'This site could not read this app\'s details from app.example.' => $this->failure( 'connect' ),
				'This app asked to send access to an address that is not in its own details.' => $this->document( array( 'redirect_uris' => array( 'https://app.example/other' ) ) ),
			) as $text => $answer
		) {
			$this->later();
			$this->answer = $answer;
			$this->assert_stopped( $this->submit_form( $page['html'], 'approve', array( 'client_name' => 'Some App' ) ), $text );
			$this->assertSame( 0, $this->rows( 'clients' ) );
		}
	}

	public function test_only_the_stored_spelling_gets_through_the_approval_page(): void {
		$this->acting_as( 'administrator' );
		$this->assertTrue( aafm_oauth_client_id_is_exact( self::APP ), 'No row yet.' );
		$this->submit_form( $this->open()['html'] );
		$this->empty_codes();
		$this->later();
		$this->fetches = 0;

		$this->assertTrue( aafm_oauth_client_id_is_exact( self::APP ) );
		$this->assertFalse( aafm_oauth_client_id_is_exact( 'https://app.example/OAuth/client.json' ) );
		$this->assertFalse( aafm_oauth_client_id_is_exact( "https://app.example/o\u{e1}uth/client.json" ) );
		$this->assertNull( QueryFaultInjector::fail_query( 'SELECT client_id FROM', static fn(): ?bool => aafm_oauth_client_id_is_exact( self::APP ) ) );

		$out = $this->open( 'https://app.example/OAuth/client.json' );
		$this->assertNull( $out['redirect'] );
		$this->assertStringContainsString( 'This connection could not be checked or saved. Please try again.', $out['html'] );
		$this->assertSame( 'cimd:storage', $this->last_detail() );

		// Capitals in the scheme do not make it a registered app with an approval.
		$out = $this->open( 'HTTPS://app.example/oauth/client.json' );
		$this->assertNull( $out['redirect'] );
		$this->assertSame( 400, $out['status'] );
		$this->assertSame( 0, $this->rows( 'codes' ) );
		$this->assertSame( 0, $this->fetches );
	}

	public function test_the_port_of_a_loopback_address_is_ignored_and_nothing_else(): void {
		$listed = array( 'http://localhost/callback', 'http://127.0.0.1:33418/', 'http://[::1]/oauth_callback', 'https://app.example/cb', 'http://localhost/q?a=1' );
		foreach (
			array(
				'http://localhost/callback',
				'http://localhost:54321/callback',
				'http://127.0.0.1:50000/',
				'http://127.0.0.1/',
				'http://[::1]:5/oauth_callback',
				'https://app.example/cb',
				'http://localhost:9/q?a=1',
			) as $uri
		) {
			$this->assertTrue( aafm_oauth_redirect_uri_allowed( $uri, $listed, true ), $uri );
			$this->assertSame( in_array( $uri, $listed, true ), aafm_oauth_redirect_uri_allowed( $uri, $listed, false ), $uri );
		}
		foreach (
			array(
				'',
				'http://127.0.0.1:54321/callback',
				'http://localhost:54321/callback/',
				'http://localhost:54321/callback?x=1',
				'http://localhost:54321/callback#x',
				'http://localhost:54321/',
				'http://localhost:9/q?a=2',
				'http://localhost:99999/callback',
				'http://localhost:80@evil.example/callback',
				'http://localhost.evil.example:80/callback',
				'http://user@localhost:80/callback',
				'https://localhost:54321/callback',
				'https://app.example:8443/cb',
				'http://app.example/cb',
				"http://localhost:54321/callback\n",
			) as $uri
		) {
			$this->assertFalse( aafm_oauth_redirect_uri_allowed( $uri, $listed, true ), $uri );
		}
	}

	public function test_the_code_is_bound_to_the_port_that_was_asked_for(): void {
		$this->acting_as( 'administrator' );
		$out = $this->submit_form( $this->open( self::APP, 'http://localhost:54321/callback' )['html'] );
		$this->assertStringStartsWith( 'http://localhost:54321/callback?', (string) $out['redirect'] );
		global $wpdb;
		$this->assertSame( 'http://localhost:54321/callback', $wpdb->get_var( $wpdb->prepare( 'SELECT redirect_uri FROM %i', $wpdb->prefix . 'aafm_oauth_codes' ) ) );

		$this->later();
		$this->assertNull( $this->open( self::APP, 'http://127.0.0.1:54321/callback' )['redirect'] );
		$this->assertSame( 'cimd:redirect_uri', $this->last_detail() );
	}

	public function test_a_registered_app_keeps_its_exact_port(): void {
		$this->acting_as( 'administrator' );
		$client = aafm_oauth_register_client( array( 'redirect_uris' => array( 'http://localhost:7000/cb' ) ) )['client_id'];
		$this->assertSame( 200, $this->open( $client, 'http://localhost:7000/cb' )['status'] );
		$this->assertSame( 400, $this->open( $client, 'http://localhost:7001/cb' )['status'] );
	}

	public function test_state_comes_back_byte_for_byte(): void {
		$this->acting_as( 'administrator' );
		$this->assert_state_comes_back_unchanged( self::APP, 'https://app.example/cb' );
	}

	public function test_an_earlier_approval_never_skips_the_page(): void {
		$this->acting_as( 'administrator' );
		$this->submit_form( $this->open()['html'], 'approve', array( 'aafm_oauth_preset' => 'read_only' ) );
		$this->empty_codes();
		$this->later();
		$this->answer = $this->document( array( 'redirect_uris' => array( 'https://app.example/cb', 'http://localhost/callback', 'https://app.example/added' ) ) );
		foreach ( array( 'https://app.example/cb', 'http://localhost:40001/callback', 'https://app.example/added' ) as $redirect ) {
			$page = $this->open( self::APP, $redirect );
			$this->assertNull( $page['redirect'], $redirect );
			$this->assertSame( 200, $page['status'] );
			$this->assertStringContainsString( 'You approved this app before. It keeps the same access: Read only.', $page['html'] );
			$this->assertStringNotContainsString( 'aafm_oauth_preset', $page['html'] );
		}
		$this->assertSame( 0, $this->rows( 'codes' ) );

		$this->submit_form( $page['html'], 'approve', array( 'aafm_oauth_preset' => 'custom' ) );
		$this->assertSame( 'read_only', aafm_oauth_grant_state( get_current_user_id(), self::APP )['preset'], 'A posted preset changes nothing.' );
	}

	public function test_a_registered_app_with_an_approval_still_gets_its_code_at_once(): void {
		$this->acting_as( 'administrator' );
		$client = aafm_oauth_register_client( array( 'redirect_uris' => array( 'https://app.example/cb' ) ) )['client_id'];
		aafm_oauth_record_consent( get_current_user_id(), $client );
		$this->assertArrayHasKey( 'code', $this->query_of( $this->open( $client )['redirect'] ) );
	}

	/**
	 * Change the current user's consent row.
	 *
	 * @param string              $id   Client ID.
	 * @param array<string,mixed> $data Columns.
	 * @return void
	 */
	private function set_grant( string $id, array $data ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'aafm_oauth_consents',
			$data,
			array(
				'client_id'  => $id,
				'wp_user_id' => get_current_user_id(),
			)
		);
	}

	public function test_a_paused_connection_stays_refused_and_an_ended_one_is_renewed_by_an_owner(): void {
		$this->acting_as( 'administrator' );
		$this->submit_form( $this->open()['html'], 'approve', array( 'aafm_oauth_preset' => 'read_only' ) );
		$this->set_grant( self::APP, array( 'paused_at' => '2026-10-01 00:00:00' ) );
		$this->later();
		$fetches = $this->fetches;
		$out     = $this->open();
		$this->assertSame( 403, $out['status'] );
		$this->assertStringContainsString( 'The site owner has paused this connection.', $out['html'] );
		$this->assertSame( $fetches, $this->fetches, 'A paused connection causes no fetch.' );

		$this->set_grant(
			self::APP,
			array(
				'paused_at'  => null,
				'expires_at' => '2026-10-01 00:00:00',
			)
		);
		$this->assertStringContainsString( 'This connection ended. Approving renews it with the same access: Read only.', $this->open()['html'] );

		$this->acting_as( 'editor' );
		$this->submit_form( $this->open()['html'] );
		$this->set_grant( self::APP, array( 'expires_at' => '2026-10-01 00:00:00' ) );
		$this->later();
		$fetches = $this->fetches;
		$out     = $this->open();
		$this->assertSame( 403, $out['status'] );
		$this->assertStringContainsString( 'This connection has ended. Ask the site owner to renew it.', $out['html'] );
		$this->assertSame( $fetches, $this->fetches, 'Nor does an ended one that this user cannot renew.' );
	}

	public function test_a_connection_paused_while_the_document_is_read_is_refused(): void {
		$this->acting_as( 'administrator' );
		$this->submit_form( $this->open()['html'] );
		$this->empty_codes();
		$this->later();
		add_filter(
			'aafm_oauth_cimd_pre_fetch',
			function ( $body ) {
				$this->set_grant( self::APP, array( 'paused_at' => '2026-10-01 00:00:00' ) );
				return $body;
			},
			11
		);
		$out = $this->open();
		$this->assertSame( 403, $out['status'] );
		$this->assertStringContainsString( 'The site owner has paused this connection.', $out['html'] );
	}

	public function test_the_page_says_where_the_details_come_from(): void {
		$this->acting_as( 'administrator' );
		$from  = 'This app\'s details come from app.example. This site has not reviewed it. Approve it only if you started this connection and recognise where it is sending access.';
		$local = 'If you approve, access goes to a program on this computer.';
		$html  = html_entity_decode( $this->open()['html'], ENT_QUOTES );
		$this->assertStringContainsString( $from, $html );
		$this->assertStringNotContainsString( $local, $html );
		$html = html_entity_decode( $this->open( self::APP, 'http://localhost:9/callback' )['html'], ENT_QUOTES );
		$this->assertStringContainsString( $from . ' ' . $local, $html );
	}

	private const ADMIN_TEXT = 'You already have a connection called Some App. This is a new, separate connection. The access level, limits, pause and allowed abilities set for the old one do not apply to this one. If you no longer need the old connection, revoke it on the Connection screen. Any app can use this name, so check where it is sending access.';
	private const USER_TEXT  = 'If you no longer need the old connection, ask a site administrator to revoke it.';

	/**
	 * A registered app that the current user approved.
	 *
	 * @param string $name App name.
	 * @return string Client ID.
	 */
	private function older( string $name ): string {
		$id = aafm_oauth_register_client(
			array(
				'redirect_uris' => array( 'https://old.example/cb' ),
				'client_name'   => $name,
			)
		)['client_id'];
		aafm_oauth_record_consent( get_current_user_id(), $id, 'read_only' );
		return $id;
	}

	public function test_an_older_connection_with_the_same_name_is_pointed_out_and_left_alone(): void {
		global $wpdb;
		$this->acting_as( 'administrator' );
		$this->assertStringNotContainsString( 'You already have a connection called', $this->open()['html'] );
		$old = $this->older( 'some app (my-site)' );
		$this->set_grant( $old, array( 'paused_at' => '2026-10-01 00:00:00' ) );
		update_option(
			'aafm_ability_allowlist_overrides',
			array(
				array(
					'scope_type'        => 'oauth_client',
					'scope_id'          => $old,
					'allowed_abilities' => array(),
				),
			)
		);
		$before = array(
			$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'aafm_oauth_consents' ), ARRAY_A ),
			$this->client_row( $old ),
			get_option( 'aafm_ability_allowlist_overrides' ),
		);

		$page = $this->open();
		$this->assertStringContainsString( self::ADMIN_TEXT, $page['html'] );
		$this->assertStringNotContainsString( self::USER_TEXT, $page['html'] );
		$this->submit_form( $page['html'], 'approve', array( 'aafm_oauth_preset' => 'content_editor' ) );
		$this->assertSame( 'content_editor', aafm_oauth_grant_state( get_current_user_id(), self::APP )['preset'] );
		$this->assertSame(
			$before,
			array(
				$wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %s', $wpdb->prefix . 'aafm_oauth_consents', $old ), ARRAY_A ),
				$this->client_row( $old ),
				get_option( 'aafm_ability_allowlist_overrides' ),
			)
		);
		$this->assertStringNotContainsString( 'You already have a connection called', $this->open()['html'], 'Not on a repeat approval.' );
	}

	public function test_when_an_older_connection_counts(): void {
		$user = $this->acting_as( 'administrator' );
		$has  = static fn( string $name ): ?bool => aafm_oauth_has_older_connection( $user, self::CLAUDE, $name );
		$this->assertFalse( $has( 'Claude' ) );
		$old  = $this->older( 'Claude Code' );
		$this->assertFalse( $has( 'Claude' ), 'Another app whose name starts the same.' );
		$this->assertTrue( $has( 'claude code' ) );
		$this->set_grant( $old, array( 'expires_at' => '2026-10-01 00:00:00' ) );
		$this->assertTrue( $has( 'Claude Code' ), 'An ended one counts.' );
		$this->assertFalse( aafm_oauth_has_older_connection( $user, $old, 'Claude Code' ), 'The app itself does not.' );
		$this->assertFalse( $has( 'Claude%' ) );
		aafm_oauth_deactivate_client( $old );
		$this->assertFalse( $has( 'Claude Code' ), 'A revoked one does not.' );
		$this->assertNull( QueryFaultInjector::fail_query( 'aafm_oauth_consents', static fn(): ?bool => $has( 'Claude Code' ) ) );
	}

	public function test_another_users_connection_is_never_mentioned(): void {
		$this->acting_as( 'editor' );
		$this->older( 'Some App' );
		$html = $this->open()['html'];
		$this->assertStringContainsString( self::USER_TEXT, $html );
		$this->assertStringNotContainsString( 'revoke it on the Connection screen', $html );
		$this->acting_as( 'administrator' );
		$this->assertStringNotContainsString( 'You already have a connection called', $this->open()['html'] );
	}

	public function test_a_registered_app_gets_no_name_warning_and_a_failed_read_stops_the_page(): void {
		$this->acting_as( 'administrator' );
		$this->older( 'Some App' );
		$client = aafm_oauth_register_client(
			array(
				'redirect_uris' => array( 'https://app.example/cb' ),
				'client_name'   => 'Some App',
			)
		)['client_id'];
		$this->assertStringNotContainsString( 'You already have a connection called', $this->open( $client )['html'] );

		$out = QueryFaultInjector::fail_query( 'INNER JOIN', fn(): array => $this->open() );
		$this->assertSame( 500, $out['status'] );
		$this->assertStringContainsString( 'This connection could not be checked. Please try again.', $out['html'] );
	}

	public function test_a_sign_in_is_found_by_host_and_by_connection(): void {
		$this->acting_as( 'administrator' );
		$this->submit_form( $this->open()['html'] );
		$this->assertCount( 1, aafm_query_activity( array( 'q' => 'app.example' ) ) );
		$rows = aafm_query_activity( array( 'conn' => self::APP ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( self::APP, $rows[0]['client_id'] );
		$this->assertStringNotContainsString( 'client_', $rows[0]['arg_keys'], 'The mangled form is left out.' );
		$this->assertSame( array(), aafm_query_activity( array( 'conn' => self::CLAUDE ) ) );
		$this->assertArrayNotHasKey( 'conn', aafm_activity_filters_normalize( array( 'conn' => 'https://app.example/x?y' ) ) );
		$this->assertSame( 'Some App (app.example)', aafm_activity_connection_label( $rows[0], array( self::APP => 'Some App' ) ) );
		$this->assertSame( 'app.example', aafm_activity_connection_label( $rows[0], array() ), 'The log cannot tell a removed app from one that was refused before anybody approved it.' );
	}

	public function test_the_short_form_of_an_id(): void {
		$this->assertSame( 'app.example', aafm_oauth_client_short_id( self::APP ) );
		$this->assertSame( 'abc123de', aafm_oauth_client_short_id( 'abc123def456abc123def456abc12345' ) );
	}

	public function test_every_cause_shows_its_own_text_and_no_other(): void {
		$add   = 'Remove this connection in the app and add it again. If the app lets you choose, pick automatic registration.';
		$off   = 'If that does not help, a site administrator can turn off "Let apps identify themselves with a web address" on the Connection screen, under Token lifetimes and client registration, and leave Dynamic client registration on. Apps that can register themselves will then do that. Wait ten minutes before you add the connection again, because the app may still remember the old setting.';
		$texts = array(
			'aafm_cimd_bad_id'       => 'This app sent a web address that this site cannot use to identify it.',
			'aafm_cimd_off'          => 'This site does not let apps identify themselves with a web address.',
			'aafm_cimd_unreachable'  => 'This site could not read this app\'s details from app.example. The app\'s server may be down, or this site\'s host may be blocking the request.',
			'aafm_cimd_bad_document' => 'The details at app.example break the rules for connecting apps, so this site stopped the sign-in.',
			'aafm_cimd_method'       => 'This app needs a sign-in method that this site does not support.',
			'aafm_cimd_redirect'     => 'This app asked to send access to an address that is not in its own details.',
			'aafm_cimd_busy'         => 'Too many sign-in attempts. Wait a minute, then try again.',
			'aafm_cimd_inactive'     => 'This app was revoked on this site and its removal is not finished. A site administrator can choose Finish removing on the Connection screen. After that it can be approved again.',
			'aafm_cimd_limit'        => 'This site has reached its limit of connected apps. A site administrator can revoke apps that are no longer used.',
			'aafm_cimd_storage'      => 'This connection could not be checked or saved. Please try again.',
			'invalid_request'        => 'The app sent a sign-in request that this site cannot use. Start again from the app.',
		);
		$codes = array(
			'bad_id'       => 'aafm_cimd_bad_id',
			'switched_off' => 'aafm_cimd_off',
			'rule_method'  => 'aafm_cimd_method',
			'redirect_uri' => 'aafm_cimd_redirect',
			'rate_limit'   => 'aafm_cimd_busy',
			'inactive'     => 'aafm_cimd_inactive',
			'client_limit' => 'aafm_cimd_limit',
			'storage'      => 'aafm_cimd_storage',
			'bad_request'  => 'invalid_request',
		);
		foreach ( array( 'blocked_by_site', 'no_curl', 'proxy', 'dns', 'private_address', 'tls', 'timeout', 'connect', 'redirect', 'http_404', 'empty', 'not_json', 'too_large' ) as $cause ) {
			$codes[ $cause ] = 'aafm_cimd_unreachable';
		}
		foreach ( array( 'rule_client_id', 'rule_name', 'rule_redirects', 'rule_secret', 'rule_grant', 'rule_response' ) as $cause ) {
			$codes[ $cause ] = 'aafm_cimd_bad_document';
		}
		foreach ( $codes as $cause => $code ) {
			$error = aafm_oauth_cimd_error( $cause, self::APP );
			$this->assertSame( $code, $error->get_error_code(), $cause );
			$this->assertSame( $cause, $error->get_error_data()['cause'] );
			$this->assertFalse( aafm_oauth_error_is_redirectable( $error ) );
			$html  = html_entity_decode( aafm_oauth_local_error_html( $error->get_error_message(), aafm_oauth_local_error_help( $error ) ), ENT_QUOTES );
			$shown = array_keys( array_filter( $texts, static fn( string $text ): bool => false !== strpos( $html, $text ) ) );
			$this->assertSame( array( $code ), $shown, $cause );
			$this->assertSame( in_array( $code, array( 'aafm_cimd_bad_id', 'aafm_cimd_off', 'aafm_cimd_unreachable', 'aafm_cimd_bad_document', 'aafm_cimd_method', 'aafm_cimd_redirect' ), true ), false !== strpos( $html, $add ), $cause );
			$this->assertSame( in_array( $code, array( 'aafm_cimd_bad_id', 'aafm_cimd_unreachable', 'aafm_cimd_bad_document', 'aafm_cimd_method', 'aafm_cimd_redirect' ), true ), false !== strpos( $html, $off ), $cause );
			$this->assertStringNotContainsString( 'Its registration may have been deleted', $html );
			$this->assertStringNotContainsString( 'Gemini', $html );
		}
	}

	/**
	 * One request to the token endpoint.
	 *
	 * @param array<string,string> $fields Form fields.
	 * @return array<string,mixed> Body.
	 */
	private function token( array $fields ): array {
		$request = new \WP_REST_Request( 'POST', '/agent-abilities-for-mcp/oauth/token' );
		$request->set_body_params( $fields );
		$before           = $_SERVER;
		$_SERVER['HTTPS'] = 'on'; // As in authorize(): the token belongs to the https address of the site.
		$response         = 'refresh_token' === $fields['grant_type'] ? aafm_oauth_rest_token_refresh( $request ) : aafm_oauth_rest_token_authorization_code( $request );
		$_SERVER          = $before;
		return (array) $response->get_data();
	}

	/**
	 * Fields that redeem the code of an approval.
	 *
	 * @param string|null $location Where the approval sent the browser.
	 * @param string      $redirect Redirect address of the request.
	 * @return array<string,string>
	 */
	private function code_fields( ?string $location, string $redirect ): array {
		return array(
			'grant_type'    => 'authorization_code',
			'code'          => $this->query_of( $location )['code'],
			'redirect_uri'  => $redirect,
			'client_id'     => self::APP,
			'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
		);
	}

	/**
	 * Fields that trade a refresh token.
	 *
	 * @param string $token Refresh token.
	 * @return array<string,string>
	 */
	private function refresh_fields( string $token ): array {
		return array(
			'grant_type'    => 'refresh_token',
			'refresh_token' => $token,
			'client_id'     => self::APP,
		);
	}

	/**
	 * Sign in once: page, approval, token.
	 *
	 * @param string $redirect Redirect address.
	 * @return array<string,mixed> Token response.
	 */
	private function sign_in( string $redirect ): array {
		$tokens = $this->token( $this->code_fields( $this->submit_form( $this->open( self::APP, $redirect )['html'] )['redirect'], $redirect ) );
		$this->assertArrayHasKey( 'access_token', $tokens );
		return $tokens;
	}

	/**
	 * Whether an access token still works.
	 *
	 * @param string $token Access token.
	 * @return bool
	 */
	private function works( string $token ): bool {
		return false !== aafm_oauth_validate_access_token( $token );
	}

	/**
	 * Two laptops with the same app and the same account share one connection, but not one sign-in.
	 */
	public function test_two_devices_with_one_app_do_not_disturb_each_other(): void {
		$this->acting_as( 'administrator' );
		$one = $this->sign_in( 'http://localhost:1111/callback' );
		$two = $this->sign_in( 'http://localhost:2222/callback' );
		$this->assertSame( 1, $this->rows( 'consents' ) );
		$this->assertTrue( $this->works( $one['access_token'] ) );
		$this->assertTrue( $this->works( $two['access_token'] ) );

		$next = $this->token( $this->refresh_fields( $one['refresh_token'] ) );
		$this->assertArrayHasKey( 'access_token', $next );
		$this->assertTrue( $this->works( $two['access_token'] ), 'A refresh leaves the other device alone.' );

		$this->assertSame( 'invalid_grant', $this->token( $this->refresh_fields( $one['refresh_token'] ) )['error'], 'A used refresh token.' );
		$this->assertFalse( $this->works( $next['access_token'] ), 'Its own line ends.' );
		$this->assertTrue( $this->works( $two['access_token'] ) );
		$two = $this->token( $this->refresh_fields( $two['refresh_token'] ) );
		$this->assertArrayHasKey( 'access_token', $two, 'The other device still refreshes.' );

		aafm_oauth_revoke_client_tokens( self::APP );
		$this->assertFalse( $this->works( $two['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->token( $this->refresh_fields( $two['refresh_token'] ) )['error'] );
	}

	/**
	 * Off stops new approvals. What an owner approved before keeps working until it runs out or is revoked.
	 */
	public function test_the_switch_stops_new_approvals_and_nothing_else(): void {
		$this->acting_as( 'administrator' );
		$redirect = 'https://app.example/cb';
		$tokens   = $this->sign_in( $redirect );
		$code     = $this->code_fields( $this->submit_form( $this->open()['html'] )['redirect'], $redirect );
		$page     = $this->open()['html'];
		$fetches  = $this->fetches;
		$rows     = array( $this->rows( 'codes' ), $this->rows( 'consents' ) );
		$off      = 'This site does not let apps identify themselves with a web address.';

		update_option( 'aafm_oauth_cimd_enabled', '0' );
		foreach ( array( $this->open(), $this->submit_form( $page ), $this->open( 'https://other.example/oauth/client.json' ) ) as $out ) {
			$this->assertSame( 400, $out['status'] );
			$this->assertNull( $out['redirect'] );
			$this->assertStringContainsString( $off, $out['html'] );
			$this->assertSame( 'cimd:switched_off', $this->last_detail() );
		}
		$this->assertSame( $fetches, $this->fetches, 'Nobody is asked for a document.' );
		$this->assertSame( $rows, array( $this->rows( 'codes' ), $this->rows( 'consents' ) ) );

		$this->assertTrue( $this->works( $tokens['access_token'] ) );
		$this->assertArrayHasKey( 'access_token', $this->token( $code ), 'A code that was already given out.' );
		$next = $this->token( $this->refresh_fields( $tokens['refresh_token'] ) );
		$this->assertArrayHasKey( 'access_token', $next );
		aafm_oauth_revoke_client_tokens( self::APP );
		$this->assertFalse( $this->works( $next['access_token'] ) );

		update_option( 'aafm_oauth_cimd_enabled', '1' );
		$this->assertSame( 200, $this->open()['status'] );
		$this->later();
		self::commit_transaction(); // The token code commits, so the switch was stored as off for good.
	}

	/**
	 * Apps are told about it from the result of the site's own check only.
	 */
	public function test_a_sign_in_works_unannounced_and_never_changes_the_announcement(): void {
		$this->acting_as( 'administrator' );
		delete_option( 'aafm_oauth_cimd_health' );
		$this->assertFalse( aafm_oauth_cimd_advertised() );
		$this->assertSame( 200, $this->open()['status'] );
		$this->assertFalse( aafm_option_row( 'aafm_oauth_cimd_health' )['found'] );

		$this->checked();
		$before       = aafm_option_row( 'aafm_oauth_cimd_health' );
		$this->answer = $this->failure( 'dns' );
		$this->later();
		$this->assertSame( 400, $this->open()['status'] );
		$this->assertSame( 200, $this->open( self::CLAUDE, self::CLAUDE_REDIRECT )['status'], 'From the copy.' );
		$this->assertSame( $before, aafm_option_row( 'aafm_oauth_cimd_health' ) );
		$this->assertTrue( aafm_oauth_cimd_advertised() );
	}

	public function test_only_the_stored_spelling_trades_a_code_or_a_refresh_token(): void {
		$this->acting_as( 'administrator' );
		$redirect = 'https://app.example/cb';
		$code     = $this->code_fields( $this->submit_form( $this->open()['html'] )['redirect'], $redirect );
		$others   = array( 'https://app.example/OAuth/client.json', "https://app.example/o\u{e1}uth/client.json", 'HTTPS://app.example/oauth/client.json' );

		foreach ( array( 'code', 'refresh' ) as $grant ) {
			foreach ( $others as $other ) {
				$this->assertSame( 'invalid_grant', $this->token( array( 'client_id' => $other ) + $code )['error'], $grant . ' ' . $other );
			}
			$failed = QueryFaultInjector::fail_query( 'SELECT client_id FROM', fn(): array => $this->token( $code ) );
			$this->assertSame( array( 'error', 'error_description' ), array_keys( $failed ) );
			$this->assertSame( 'server_error', $failed['error'], 'A failed read says nothing about the code or the token.' );

			$tokens = $this->token( $code );
			$this->assertArrayHasKey( 'access_token', $tokens, 'Nothing was used up: ' . $grant );
			$code = $this->refresh_fields( $tokens['refresh_token'] );
		}
	}

	/**
	 * The IDs of these apps are public, so a stranger with an invented token must not leave a row that
	 * reads like a failing connection. The ID that was sent stays in the arguments, as for any request.
	 */
	public function test_a_refused_refresh_names_only_the_app_the_token_belongs_to(): void {
		$this->acting_as( 'administrator' );
		$tokens = $this->sign_in( 'https://app.example/cb' );
		$other  = str_repeat( 'ab', 16 );
		$cases  = array(
			'an invented token'           => array( array( 'refresh_token' => 'invented' ), '' ),
			'an invented token, a secret' => array(
				array(
					'refresh_token' => 'invented',
					'client_secret' => 'x',
				),
				'',
			),
			'an invented ID as well'      => array(
				array(
					'refresh_token' => 'invented',
					'client_id'     => $other,
				),
				'',
			),
			'a real token, a secret'      => array( array( 'client_secret' => 'x' ), self::APP ),
			'a real token of another app' => array( array( 'client_id' => $other ), self::APP ),
		);
		foreach ( $cases as $label => list( $fields, $column ) ) {
			aafm_clear_activity_log();
			$this->assertArrayHasKey( 'error', $this->token( $fields + $this->refresh_fields( $tokens['refresh_token'] ) ), $label );
			$row = aafm_query_activity( array( 'per_page' => 1 ) )[0];
			$this->assertSame( array( 'oauth:refresh', 'denied', $column ), array( $row['ability'], $row['status'], $row['client_id'] ), $label );
			$this->assertSame( isset( $fields['client_id'] ), false !== strpos( $row['arg_keys'], 'client_' . $other ), $label );
		}

		$fresh = $this->token( $this->refresh_fields( $tokens['refresh_token'] ) );
		$this->assertArrayHasKey( 'access_token', $fresh, 'No refusal used the token up.' );
		aafm_clear_activity_log();
		$this->assertArrayHasKey( 'error', $this->token( $this->refresh_fields( $tokens['refresh_token'] ) ) );
		$this->assertSame( self::APP, aafm_query_activity( array( 'per_page' => 1 ) )[0]['client_id'], 'A used token that comes back still names its app.' );
	}

	/**
	 * Send one admin request.
	 *
	 * @param callable             $handler The AJAX callback.
	 * @param array<string,string> $fields  Form fields.
	 * @return bool Whether it answered success.
	 */
	private function admin_post( callable $handler, array $fields ): bool {
		// phpcs:disable WordPress.Security.NonceVerification -- a snapshot, and the request this test sends.
		$before          = array( $_POST, $_REQUEST );
		$fields['nonce'] = wp_create_nonce( 'aafm_admin' );
		$_POST           = wp_slash( $fields );
		$_REQUEST        = $_POST;
		// phpcs:enable
		$this->intercept_die();
		$json = $this->run_handler( $handler );
		$this->reset_ajax_harness();
		list( $_POST, $_REQUEST ) = $before;
		return (bool) ( $json['success'] ?? false );
	}

	/**
	 * Press Revoke, or Finish removing, for an app.
	 *
	 * @param string $id Client ID.
	 * @return bool
	 */
	private function revoke( string $id = self::APP ): bool {
		return $this->admin_post( 'aafm_ajax_oauth_revoke_client', array( 'client_id' => $id ) );
	}

	/**
	 * The Registered clients list.
	 *
	 * @return string
	 */
	private function clients_list(): string {
		ob_start();
		aafm_render_clients_card( aafm_connection_clients_data() );
		return (string) ob_get_clean();
	}

	public function test_a_revoked_app_is_forgotten_and_needs_a_new_approval(): void {
		$this->acting_as( 'administrator' );
		$tokens = $this->sign_in( 'https://app.example/cb' );
		$this->submit_form( $this->open()['html'] ); // A code nobody has traded yet.
		$this->assertTrue( $this->revoke() );
		foreach ( array( 'clients', 'consents', 'codes' ) as $table ) {
			$this->assertSame( 0, $this->rows( $table ), $table );
		}
		$this->assertFalse( $this->works( $tokens['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->token( $this->refresh_fields( $tokens['refresh_token'] ) )['error'] );

		$page = $this->open();
		$this->assertSame( 200, $page['status'] );
		$this->assertStringContainsString( 'name="aafm_oauth_preset"', $page['html'], 'A first approval again.' );
		$new = $this->sign_in( 'https://app.example/cb' );
		$this->assertTrue( $this->works( $new['access_token'] ) );
		$this->assertFalse( $this->works( $tokens['access_token'] ), 'The old tokens stay dead.' );
		$this->assertSame( 'invalid_grant', $this->token( $this->refresh_fields( $tokens['refresh_token'] ) )['error'] );
		$this->assertTrue( $this->works( $new['access_token'] ) );
	}

	public function test_a_repeat_page_left_open_gives_no_access_after_a_revoke(): void {
		$user     = $this->acting_as( 'administrator' );
		$removals = array(
			'the app'            => fn(): bool => $this->revoke(),
			'only this approval' => static fn(): bool => aafm_oauth_delete_consent( $user, self::APP ),
		);
		foreach ( $removals as $what => $remove ) {
			$this->submit_form( $this->open()['html'], 'approve', array( 'aafm_oauth_preset' => 'read_only' ) );
			$old = $this->open()['html'];
			$this->assertStringContainsString( 'It keeps the same access: Read only.', $old );
			$this->assertTrue( $remove(), $what );
			$this->empty_codes();
			$clients = $this->rows( 'clients' );

			$page = $this->submit_form( $old );
			$this->assertNull( $page['redirect'], $what );
			$this->assertSame( 200, $page['status'], $what );
			$this->assertStringContainsString( 'name="aafm_oauth_preset"', $page['html'], $what );
			$this->assertStringNotContainsString( 'You approved this app before.', $page['html'], $what );
			$this->assertSame( $clients, $this->rows( 'clients' ), $what );
			$this->assertSame( 0, $this->rows( 'consents' ), $what );
			$this->assertSame( 0, $this->rows( 'codes' ), $what );

			// The page that came back works like any first approval, and Deny on the old one still denies.
			$this->assertSame( 'access_denied', $this->query_of( $this->submit_form( $old, 'deny' )['redirect'] )['error'] ?? null );
			$this->submit_form( $page['html'], 'approve', array( 'aafm_oauth_preset' => 'content_editor' ) );
			$this->assertSame( 'content_editor', aafm_oauth_grant_state( $user, self::APP )['preset'], $what );
			aafm_oauth_delete_consent( $user, self::APP );
		}
	}

	public function test_a_removal_that_failed_half_way_keeps_the_app_out_until_it_is_finished(): void {
		global $wpdb;
		$this->acting_as( 'administrator' );
		$inactive = 'This app was revoked on this site and its removal is not finished.';
		foreach (
			array(
				'UPDATE `' . $wpdb->prefix . 'aafm_oauth_access_tokens`',
				'DELETE FROM `' . $wpdb->prefix . 'aafm_oauth_codes`',
				'DELETE FROM `' . $wpdb->prefix . 'aafm_oauth_consents`',
				'DELETE FROM `' . $wpdb->prefix . 'aafm_oauth_clients`',
			) as $broken
		) {
			$this->later();
			$tokens = $this->sign_in( 'https://app.example/cb' );
			$this->submit_form( $this->open()['html'] );
			$this->assertStringNotContainsString( 'Finish removing', $this->clients_list() );

			$this->assertFalse( QueryFaultInjector::fail_query( $broken, fn(): bool => $this->revoke() ), $broken );
			$out = $this->open();
			$this->assertNull( $out['redirect'] );
			$this->assertStringContainsString( $inactive, $out['html'], $broken );
			$this->assertFalse( $this->works( $tokens['access_token'] ), $broken );
			$this->assertMatchesRegularExpression( '~<button[^>]*aafm-revoke-client"[^>]*data-client-id="' . preg_quote( self::APP, '~' ) . '"[^>]*>Finish removing</button>~', $this->clients_list() );

			$this->assertTrue( $this->revoke(), 'Finish removing.' );
			$this->assertNull( $this->client_row() );
			$page = $this->open();
			$this->assertStringContainsString( 'name="aafm_oauth_preset"', $page['html'] );
		}
	}

	public function test_a_registered_app_keeps_its_row_after_a_revoke(): void {
		$this->acting_as( 'administrator' );
		$id = $this->older( 'Registered' );
		$this->assertTrue( $this->revoke( $id ) );
		$this->assertSame( '0', $this->client_row( $id )['is_active'] );
		$this->assertSame( 1, $this->rows( 'consents' ) );
		$list = $this->clients_list();
		$this->assertStringContainsString( '>Revoked</span>', $list );
		$this->assertStringNotContainsString( 'aafm-revoke-client', $list );
	}

	public function test_only_the_stored_spelling_revokes_an_app(): void {
		$this->acting_as( 'administrator' );
		$tokens = $this->sign_in( 'https://app.example/cb' );
		foreach ( array( 'https://app.example/OAuth/client.json', "https://app.example/o\u{e1}uth/client.json", 'HTTPS://app.example/oauth/client.json' ) as $other ) {
			$this->assertFalse( $this->revoke( $other ), $other );
		}
		$this->assertFalse( QueryFaultInjector::fail_query( 'SELECT client_id FROM', fn(): bool => $this->revoke() ) );
		$this->assertSame( '1', $this->client_row()['is_active'] );
		$this->assertTrue( $this->works( $tokens['access_token'] ) );
	}

	/**
	 * Save the ability allowlist.
	 *
	 * @param array<string,mixed> $scopes scope_id => allowed abilities.
	 * @return bool
	 */
	private function save_allowlist( array $scopes ): bool {
		$rows = array();
		foreach ( $scopes as $id => $allowed ) {
			$rows[] = array(
				'scope_type'        => 'editor' === $id ? 'role' : 'oauth_client',
				'scope_id'          => $id,
				'allowed_abilities' => $allowed,
			);
		}
		return $this->admin_post( 'aafm_ajax_save_allowlist', array( 'allowlist_json' => (string) wp_json_encode( $rows ) ) );
	}

	public function test_an_allowlist_scope_outlives_a_revoke_and_applies_again(): void {
		$user    = $this->acting_as( 'administrator' );
		$allowed = static fn( string $ability ): bool => aafm_ability_allowed_for_principal( $ability, $user, self::APP );
		$this->sign_in( 'https://app.example/cb' );
		$this->assertTrue( $this->save_allowlist( array( self::APP => array( 'aafm/get-posts' ) ) ) );
		$this->assertTrue( $allowed( 'aafm/get-posts' ) );
		$this->assertFalse( $allowed( 'aafm/get-pages' ) );
		$this->assertTrue( $this->revoke() );

		ob_start();
		aafm_render_allowlist_section();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '>Removed app (app.example)<', $html );
		$this->assertStringContainsString( '>' . self::APP . '</code>', $html, 'Two apps can share a host.' );
		$this->assertStringContainsString( 'data-scope-id="' . self::APP . '"', $html );

		$this->assertTrue(
			$this->save_allowlist(
				array(
					self::APP => array( 'aafm/get-posts' ),
					'editor'  => 'all',
				)
			),
			'An unrelated change can still be saved.'
		);
		$this->sign_in( 'https://app.example/cb' );
		$this->assertTrue( $allowed( 'aafm/get-posts' ) );
		$this->assertFalse( $allowed( 'aafm/get-pages' ), 'The old limit is back.' );

		$this->assertTrue( $this->save_allowlist( array( 'editor' => 'all' ) ) );
		$this->assertTrue( $this->revoke() );
		$this->assertFalse( $this->save_allowlist( array( self::APP => 'all' ) ), 'A removed app without a scope is no choice.' );
	}

	public function test_the_allowlist_takes_only_the_stored_spelling(): void {
		$this->acting_as( 'administrator' );
		delete_option( 'aafm_ability_allowlist_overrides' );
		$this->submit_form( $this->open()['html'] );
		foreach ( array( 'https://app.example/OAuth/client.json', "https://app.example/o\u{e1}uth/client.json", 'HTTPS://app.example/oauth/client.json' ) as $other ) {
			$this->assertFalse( $this->save_allowlist( array( $other => 'all' ) ), $other );
		}
		$this->assertFalse( QueryFaultInjector::fail_query( array( 'SELECT client_id', 'aafm_oauth_clients' ), fn(): bool => $this->save_allowlist( array( self::APP => 'all' ) ) ) );
		$this->assertTrue( $this->save_allowlist( array( self::APP => 'all' ) ) );
	}
}

<?php
/**
 * Tests for the OAuth dynamic client registry.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\OAuth;

use AAFM\Tests\TestCase;
use WP_Error;

/**
 * Verifies client registration validates redirect URIs and persists a public client.
 */
class ClientsTest extends TestCase {

	/**
	 * Read a client row back by its public client_id.
	 *
	 * The WordPress test suite rewrites plugin `CREATE TABLE` to its `TEMPORARY`
	 * form, so each DB test must call aafm_install_oauth_tables() first and then
	 * select the row back - the temporary table is invisible to `SHOW TABLES`.
	 *
	 * @param string $client_id The public client identifier.
	 * @return array<string,mixed>|null
	 */
	private function fetch_client( string $client_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is an internal constant.
				"SELECT * FROM {$wpdb->prefix}aafm_oauth_clients WHERE client_id = %s",
				$client_id
			),
			ARRAY_A
		);
		return $row;
	}

	/**
	 * A valid https redirect registers and persists a row with a 32-hex client_id.
	 */
	public function test_registers_valid_client(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array(
				'redirect_uris' => array( 'https://app.example/cb' ),
				'client_name'   => 'Test',
			)
		);

		$this->assertIsArray( $res );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $res['client_id'] );

		$row = $this->fetch_client( $res['client_id'] );
		$this->assertNotNull( $row );
		$this->assertSame( $res['client_id'], $row['client_id'] );
		$this->assertSame( 'Test', $row['client_name'] );
	}

	/**
	 * Only authorization_code+refresh_token and the `code` response type are implemented, so
	 * unknown client-supplied grant_types/response_types must be filtered out at registration -
	 * not stored or echoed back. The return value and the stored row both carry the filtered set.
	 */
	/**
	 * The created_at column is UTC even when the database session clock is not (its default is the
	 * server's local time, which the admin display and the abandoned-client reaper would misread).
	 */
	public function test_created_at_is_written_in_utc_whatever_the_database_clock(): void {
		aafm_install_oauth_tables();
		global $wpdb;
		$zone = (string) $wpdb->get_var( 'SELECT @@session.time_zone' );
		$wpdb->query( "SET time_zone = '+07:00'" );
		try {
			$res = aafm_oauth_register_client( array( 'redirect_uris' => array( 'https://app.example/cb' ) ) );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $zone ) );
		}
		$this->assertIsArray( $res );
		$row = $this->fetch_client( $res['client_id'] );
		$this->assertLessThan( 120, abs( time() - strtotime( $row['created_at'] . ' UTC' ) ) );
	}

	public function test_filters_unknown_grant_and_response_types(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array(
				'redirect_uris'  => array( 'https://app.example/cb' ),
				'grant_types'    => array( 'authorization_code', 'client_credentials', 'password' ),
				'response_types' => array( 'code', 'token', 'id_token' ),
			)
		);

		$this->assertIsArray( $res );
		$this->assertSame( array( 'authorization_code' ), $res['grant_types'], 'unknown grant types are filtered out.' );
		$this->assertSame( array( 'code' ), $res['response_types'], 'unknown response types are filtered out.' );

		$row = $this->fetch_client( $res['client_id'] );
		$this->assertNotNull( $row );
		$this->assertSame( array( 'authorization_code' ), json_decode( (string) $row['grant_types'], true ), 'the filtered set is what gets persisted.' );
		$this->assertSame( array( 'code' ), json_decode( (string) $row['response_types'], true ) );
	}

	/**
	 * When a client supplies ONLY unsupported grant types, registration falls back to the default
	 * supported set rather than persisting an empty list.
	 */
	public function test_falls_back_to_default_grant_types_when_all_unsupported(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array(
				'redirect_uris' => array( 'https://app.example/cb' ),
				'grant_types'   => array( 'client_credentials' ),
			)
		);

		$this->assertIsArray( $res );
		$this->assertSame( array( 'authorization_code', 'refresh_token' ), $res['grant_types'] );
	}

	/**
	 * A plain http non-localhost redirect is rejected.
	 */
	public function test_rejects_insecure_redirect(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'http://app.example/cb' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * The http://localhost host is accepted under the loopback exception.
	 */
	public function test_accepts_http_localhost_redirect(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'http://localhost/cb' ) )
		);

		$this->assertIsArray( $res );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $res['client_id'] );
	}

	/**
	 * The http://127.0.0.1 host is accepted under the loopback exception.
	 */
	public function test_accepts_http_loopback_ip_redirect(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'http://127.0.0.1/cb' ) )
		);

		$this->assertIsArray( $res );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $res['client_id'] );
	}

	public function test_accepts_http_ipv6_loopback_redirect_and_no_other_bracketed_host(): void {
		$this->assertTrue( aafm_oauth_validate_redirect_uri( 'http://[::1]:5/cb' ) );
		$this->assertTrue( aafm_oauth_validate_redirect_uri( 'http://[::1]/cb' ) );
		foreach ( array( 'http://[::2]/cb', 'http://[localhost]/cb', 'http://[::ffff:10.0.0.1]/cb', 'http://::1/cb', 'http://[::1].evil.example/cb' ) as $uri ) {
			$this->assertFalse( aafm_oauth_validate_redirect_uri( $uri ), $uri );
		}
	}

	/**
	 * The host goes into the security policy of the approval page and onto the page itself, so it holds
	 * only the characters of a host name.
	 */
	public function test_refuses_an_address_with_a_broken_host_or_a_character_that_cannot_be_seen(): void {
		foreach (
			array(
				'https://x;frame-ancestors evil.example/cb',
				'https://x;frame-ancestors/cb',
				'https://x,y.example/cb',
				"https://x'y.example/cb",
				'https://%61pp.example/cb',
				'https://app.example\\.evil.example/cb',
				"https://\u{441}laude.ai/cb",
				"https://caf\u{e9}.example/caf\u{e9}",
				'https://app.example/a b',
				"https://app.example/a\u{a0}b",
				"https://app.example/a\u{3000}b",
				"https://app.example/a\u{200b}b",
				"https://app.example/a\u{202e}b",
				"https://app.example/a\u{2028}b",
				"https://app.example/a\u{85}b",
				"https://app.example/\u{e9}\r\nX-Other: 1",
				"https://app.example/\u{e9}\0",
				'https://app.example/a\\b',
				'https://app.example/cb?a=b c',
				'https://app.example/cb?a=b\\c',
				"https://app.example/caf\xE9",
				"https://app.example/\xC0\xAF",
			) as $uri
		) {
			$this->assertFalse( aafm_oauth_validate_redirect_uri( $uri ), $uri );
			$this->assertWPError( aafm_oauth_register_client( array( 'redirect_uris' => array( 'https://app.example/cb', $uri ) ) ), $uri );
		}
	}

	public function test_accepts_every_ordinary_address(): void {
		$uris = array(
			'https://app.example',
			'https://App.Example:8443/cb',
			'https://app_1.example./cb',
			'https://xn--laude-0ye.ai/cb',
			'https://203.0.113.10/cb',
			'https://[2001:db8::1]:8443/cb',
			"https://app.example/caf\u{e9}?x=\u{e9}",
			"https://app.example/\u{65e5}\u{672c}/\u{1f600}",
			'https://app.example/a%2Fb%20c/%C3%A9?next=%2Fx%3Fy%3D1&z=~!$\'(),;:@[]',
			'http://[::1]:5/cb',
			'http://127.0.0.1:33418/',
			'http://localhost:54321/callback?a=1',
		);
		foreach ( AAFM_OAUTH_CIMD_KNOWN_IDS as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin.
			$uris = array_merge( $uris, json_decode( (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/oauth/cimd-documents/' . $file ), true )['redirect_uris'] );
		}
		foreach ( $uris as $uri ) {
			$this->assertTrue( aafm_oauth_validate_redirect_uri( $uri ), $uri );
		}
	}

	/**
	 * A javascript: scheme redirect is rejected.
	 */
	public function test_rejects_javascript_scheme(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'javascript:alert(1)' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * The data: and file: scheme redirects are rejected.
	 */
	public function test_rejects_data_and_file_schemes(): void {
		aafm_install_oauth_tables();

		$data = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'data:text/html,<h1>x</h1>' ) )
		);
		$this->assertInstanceOf( WP_Error::class, $data );

		$file = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'file:///etc/passwd' ) )
		);
		$this->assertInstanceOf( WP_Error::class, $file );
	}

	/**
	 * A redirect URI carrying a fragment is rejected.
	 */
	public function test_rejects_fragment(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'https://app.example/cb#section' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * A redirect URI carrying userinfo is rejected.
	 */
	public function test_rejects_userinfo(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'https://user:pass@app.example/cb' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * A redirect URI carrying a CRLF sequence is rejected.
	 *
	 * The wp_parse_url() call strips control characters before parsing, so the host
	 * would validate clean while the raw string we persist still carries the CR/LF -
	 * a header-splitting / open-redirect seed. Registration must reject it outright.
	 */
	public function test_rejects_crlf_in_redirect_uri(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( "https://app.example/cb\r\nLocation: https://evil.com" ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * A redirect URI carrying a bare tab or newline control char is rejected.
	 */
	public function test_rejects_bare_control_chars_in_redirect_uri(): void {
		aafm_install_oauth_tables();

		$tab = aafm_oauth_register_client(
			array( 'redirect_uris' => array( "https://app.example/cb\tpath" ) )
		);
		$this->assertInstanceOf( WP_Error::class, $tab );

		$newline = aafm_oauth_register_client(
			array( 'redirect_uris' => array( "https://app.example/cb\npath" ) )
		);
		$this->assertInstanceOf( WP_Error::class, $newline );
	}

	/**
	 * A redirect URI containing a wildcard is rejected.
	 */
	public function test_rejects_wildcard(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'https://*.app.example/cb' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * More than ten redirect URIs is rejected.
	 */
	public function test_rejects_too_many_redirect_uris(): void {
		aafm_install_oauth_tables();

		$uris = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$uris[] = 'https://app.example/cb' . $i;
		}

		$res = aafm_oauth_register_client( array( 'redirect_uris' => $uris ) );

		$this->assertInstanceOf( WP_Error::class, $res );
	}

	/**
	 * A missing or empty redirect_uris list is rejected.
	 */
	public function test_rejects_empty_redirect_uris(): void {
		aafm_install_oauth_tables();

		$missing = aafm_oauth_register_client( array( 'client_name' => 'No URIs' ) );
		$this->assertInstanceOf( WP_Error::class, $missing );

		$empty = aafm_oauth_register_client( array( 'redirect_uris' => array() ) );
		$this->assertInstanceOf( WP_Error::class, $empty );
	}

	/**
	 * Note: aafm_oauth_client_is_deactivated() used to read a client_id with no
	 * row at all as "not deactivated" - the same verdict as a confirmed-active row - so an access
	 * token whose owning client was deleted (a partial table clear, a manual repair, a race with
	 * the abandoned-client reaper) kept authenticating. Every live gate calling this function must
	 * see a missing row, an empty client id, and any non-1 is_active value all deny alike; only a
	 * row confirmed is_active = 1 must return false.
	 */
	public function test_is_deactivated_denies_a_client_id_with_no_row(): void {
		aafm_install_oauth_tables();

		$this->assertTrue(
			aafm_oauth_client_is_deactivated( 'never-registered-client' ),
			'A client id with no row at all must deny, not be treated as active.'
		);
	}

	/**
	 * An empty client id denies for the same reason: there is nothing to positively authorize.
	 */
	public function test_is_deactivated_denies_an_empty_client_id(): void {
		aafm_install_oauth_tables();

		$this->assertTrue( aafm_oauth_client_is_deactivated( '' ) );
	}

	/**
	 * A confirmed active row (is_active = 1) is the only case that resolves false.
	 */
	public function test_is_deactivated_is_false_only_for_a_confirmed_active_row(): void {
		aafm_install_oauth_tables();

		$res = aafm_oauth_register_client(
			array( 'redirect_uris' => array( 'https://app.example/cb' ) )
		);
		$this->assertIsArray( $res );

		$this->assertFalse( aafm_oauth_client_is_deactivated( $res['client_id'] ) );
	}
}

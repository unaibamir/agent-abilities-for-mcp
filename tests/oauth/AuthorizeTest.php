<?php
/**
 * Tests for the OAuth authorization endpoint: param validation, consent storage,
 * and the standalone consent-screen render.
 *
 * The init handler reads superglobals and calls auth_redirect()/status_header()/exit,
 * which cannot run in-process, so the testable logic lives in pure helpers exercised
 * here: aafm_oauth_validate_authorize_params(), the consent-row reader/writer, and the
 * consent-page renderer.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\OAuth;

use AAFM\Tests\Support\AuthorizeRequests;
use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;
use WP_Error;

/**
 * Verifies authorize-request validation, consent persistence, and the consent render.
 */
class AuthorizeTest extends TestCase {
	use AuthorizeRequests;

	/**
	 * Install the OAuth tables before each test (they are TEMPORARY under the suite).
	 */
	public function set_up(): void {
		parent::set_up();
		aafm_install_oauth_tables();
		// OAuth is now OFF by default; these authorize-flow tests exercise the enabled surface, so
		// turn it on explicitly. DCR is on by default. The disabled-path tests override.
		update_option( 'aafm_oauth_enabled', '1' );
		// The authorize choke point writes an OAuth lifecycle audit row on success.
		aafm_install_activity_log();
	}

	/**
	 * Register a public client and return its client_id.
	 *
	 * @param string $redirect The single redirect URI to register.
	 * @return string
	 */
	private function register_client( string $redirect = 'https://app.example/cb' ): string {
		$result = aafm_oauth_register_client(
			array(
				'redirect_uris' => array( $redirect ),
				'client_name'   => 'Test Client',
			)
		);
		$this->assertIsArray( $result );
		return (string) $result['client_id'];
	}

	/**
	 * A valid set of authorize params for the given client/redirect.
	 *
	 * @param string $client_id Registered client_id.
	 * @param string $redirect  Registered redirect URI.
	 * @return array<string,string>
	 */
	private function valid_params( string $client_id, string $redirect = 'https://app.example/cb' ): array {
		return array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect,
			'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			'code_challenge_method' => 'S256',
			'state'                 => 'xyz',
			'scope'                 => '',
			'resource'              => '',
		);
	}

	/**
	 * Missing code_challenge is rejected: PKCE is mandatory.
	 */
	/**
	 * The consent screen counts each preset's reach from the abilities registry. On init:10 a plugin
	 * that registers its abilities from a later init callback (Yoast's read tools) is not in it yet,
	 * so the screen showed fewer than the grant row and tools/list. wp_loaded runs after every init
	 * callback.
	 */
	public function test_authorize_runs_after_every_init_callback(): void {
		$this->assertFalse( has_action( 'init', 'aafm_oauth_handle_authorize' ), 'Not on init, where the registry can still be incomplete.' );
		$this->assertNotFalse( has_action( 'wp_loaded', 'aafm_oauth_handle_authorize' ) );
	}

	public function test_missing_code_challenge_is_error(): void {
		$client = $this->register_client();
		$params = $this->valid_params( $client );
		unset( $params['code_challenge'] );

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	/**
	 * A code_challenge_method other than S256 is rejected (no plain).
	 */
	public function test_non_s256_method_is_error(): void {
		$client                          = $this->register_client();
		$params                          = $this->valid_params( $client );
		$params['code_challenge_method'] = 'plain';

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	/**
	 * A response_type other than "code" is a redirectable OAuth error.
	 */
	public function test_bad_response_type_is_redirectable_error(): void {
		$client                  = $this->register_client();
		$params                  = $this->valid_params( $client );
		$params['response_type'] = 'token';

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertTrue( aafm_oauth_error_is_redirectable( $result ) );
	}

	/**
	 * An unknown client_id is a NON-redirectable (local) error.
	 */
	public function test_unknown_client_is_local_error(): void {
		$params              = $this->valid_params( 'does_not_exist' );
		$params['client_id'] = 'does_not_exist';

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertFalse( aafm_oauth_error_is_redirectable( $result ) );
	}

	/**
	 * A client the site deleted lands on a page that says how to fix it: the MCP URL and the
	 * remove-the-app step. The handler ends in exit, so the page is built by the same two helpers it
	 * calls and the call site is pinned by source.
	 */
	public function test_unknown_client_error_page_tells_the_user_how_to_fix_it(): void {
		$error = aafm_oauth_validate_authorize_params( $this->valid_params( 'does_not_exist' ) );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'invalid_client', $error->get_error_code() );

		ob_start();
		echo aafm_oauth_local_error_html( $error->get_error_message(), aafm_oauth_local_error_help( $error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes every value; this only captures it.
		$page = (string) ob_get_clean();

		$this->assertStringContainsString( 'This app is no longer registered with this site.', $page );
		$this->assertStringContainsString( aafm_endpoint_url(), $page, 'The page shows the MCP URL to add the app back with.' );
		$this->assertStringContainsString( 'remove the app', $page );

		$source = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/oauth/authorize.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading plugin source.
		$this->assertStringContainsString( 'aafm_oauth_render_local_error( 400, $valid->get_error_message(), aafm_oauth_local_error_help( $valid ) )', $source, 'The authorize handler passes the help.' );
	}

	public function test_other_local_errors_get_no_unknown_client_help(): void {
		$client                 = $this->register_client();
		$params                 = $this->valid_params( $client );
		$params['redirect_uri'] = 'https://elsewhere.example/cb';
		$error                  = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertNotSame( 'invalid_client', $error->get_error_code() );
		$this->assertSame( '', aafm_oauth_local_error_help( $error ) );
	}

	/**
	 * A redirect_uri not in the client's registered set is a NON-redirectable error.
	 */
	public function test_unregistered_redirect_is_local_error(): void {
		$client                 = $this->register_client();
		$params                 = $this->valid_params( $client );
		$params['redirect_uri'] = 'https://evil.example/cb';

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertFalse( aafm_oauth_error_is_redirectable( $result ) );
	}

	/**
	 * With no resource param, the normalized resource defaults to the MCP endpoint.
	 */
	public function test_absent_resource_defaults_to_endpoint(): void {
		$client = $this->register_client();
		$params = $this->valid_params( $client );

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertIsArray( $result );
		$this->assertSame( aafm_endpoint_url(), $result['resource'] );
	}

	/**
	 * A resource that equals the MCP endpoint exactly is accepted.
	 */
	public function test_matching_resource_is_accepted(): void {
		$client             = $this->register_client();
		$params             = $this->valid_params( $client );
		$params['resource'] = aafm_endpoint_url();

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertIsArray( $result );
		$this->assertSame( aafm_endpoint_url(), $result['resource'] );
	}

	/**
	 * A resource that differs from the MCP endpoint is rejected with invalid_target.
	 */
	public function test_mismatched_resource_is_invalid_target(): void {
		$client             = $this->register_client();
		$params             = $this->valid_params( $client );
		$params['resource'] = 'https://other.example/mcp';

		$result = aafm_oauth_validate_authorize_params( $params );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_target', $result->get_error_code() );
		$this->assertTrue( aafm_oauth_error_is_redirectable( $result ) );
	}

	/**
	 * Recording then reading consent returns true; a different client returns false.
	 */
	public function test_record_and_read_consent(): void {
		$client = $this->register_client();
		$user   = self::factory()->user->create();

		$this->assertFalse( aafm_oauth_has_consent( $user, $client ) );

		aafm_oauth_record_consent( $user, $client );

		$this->assertTrue( aafm_oauth_has_consent( $user, $client ) );
		$this->assertFalse( aafm_oauth_has_consent( $user, 'some_other_client' ) );
	}

	/**
	 * A failed query leaves the PREVIOUS query's row sitting in
	 * $wpdb->last_result, so a consent check built on a bare $wpdb->get_var() could not tell "this
	 * query itself failed" apart from "the previous query found something". At the live
	 * authorization-code redemption call site, the query immediately before the consent check is
	 * the code lookup, which just found a real row - so a failed consent read there used to inherit
	 * that unrelated, non-null value and report consent as granted. This reproduces the shape in
	 * isolation: plant a positive scalar result from an unrelated query, then force the consent
	 * SELECT itself to fail via one of $wpdb->query()'s two no-flush failure paths (the `query`
	 * filter returning empty - see aafm_wpdb_scalar()'s docblock), and prove the failure is
	 * reported honestly rather than silently answered from the stale prior row.
	 */
	public function test_has_consent_fails_closed_when_the_read_fails_after_a_positive_prior_query(): void {
		$client = $this->register_client();
		$user   = self::factory()->user->create();

		global $wpdb;
		// Plants a real, non-null row in $wpdb->last_result - the exact shape a preceding, genuinely
		// successful OAuth lookup leaves behind.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'SELECT 1' );

		list( $view, $has ) = QueryFaultInjector::fail_query(
			'aafm_oauth_consents',
			static function () use ( $user, $client ) {
				return array( aafm_oauth_consent_view( $user, $client ), aafm_oauth_has_consent( $user, $client ) );
			}
		);

		$this->assertFalse( $view['ok'], 'the read itself failed and must be reported as such, not silently answered from a stale prior query' );
		$this->assertFalse( $has, 'a failed read must fail closed, never certify stale data as consent' );
	}

	/**
	 * Recording consent twice for the same pair stays a single row (idempotent upsert).
	 */
	public function test_record_consent_is_idempotent(): void {
		$client = $this->register_client();
		$user   = self::factory()->user->create();

		aafm_oauth_record_consent( $user, $client );
		aafm_oauth_record_consent( $user, $client );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is an internal constant.
				"SELECT COUNT(*) FROM {$wpdb->prefix}aafm_oauth_consents WHERE wp_user_id = %d AND client_id = %s",
				$user,
				$client
			)
		);
		$this->assertSame( 1, $count );
	}

	/**
	 * A code minted with the forced endpoint resource persists that exact string.
	 *
	 * The authorize flow forces resource => aafm_endpoint_url() at the mint call, and
	 * the D1 token validator later audience-checks that exact string. This locks the
	 * audience carry-forward contract at the storage boundary: read the stored row
	 * back by the code's SHA-256 hash and assert the persisted resource is the
	 * endpoint URL byte-for-byte.
	 */
	public function test_minted_code_persists_endpoint_resource(): void {
		$client   = $this->register_client();
		$user     = self::factory()->user->create();
		$endpoint = aafm_endpoint_url();

		$raw = aafm_oauth_mint_code(
			array(
				'client_id'      => $client,
				'wp_user_id'     => $user,
				'redirect_uri'   => 'https://app.example/cb',
				'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
				'resource'       => $endpoint,
			)
		);
		$this->assertIsString( $raw );

		$hash = hash( 'sha256', $raw );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored_resource = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is an internal constant.
				"SELECT resource FROM {$wpdb->prefix}aafm_oauth_codes WHERE code_hash = %s",
				$hash
			)
		);

		$this->assertSame( $endpoint, $stored_resource );
	}

	/**
	 * Capture the redirect target of a function that ends in wp_redirect() + exit,
	 * the same short-circuit idiom run_authorize_get() below uses for the full init
	 * handler, scoped here to a single redirect-issuing helper instead.
	 *
	 * @param callable $callback The redirecting call, invoked with no arguments.
	 * @return string The captured Location target.
	 */
	private function capture_redirect( callable $callback ): string {
		$captured = '';
		$catch    = static function ( $location ) use ( &$captured ) {
			$captured = (string) $location;
			throw new \RuntimeException( 'aafm_test_redirect' );
		};
		add_filter( 'wp_redirect', $catch, 1 );

		// Both redirect builders emit raw header() calls before wp_redirect(). Under the
		// CLI test SAPI headers are already "sent" (bootstrap printed), so header() would
		// raise a warning the suite escalates to an exception before the wp_redirect
		// filter ever runs - the same trap run_authorize_get() below works around.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test harness only: demotes the CLI "headers already sent" warning so the redirect capture runs.
		set_error_handler(
			static function ( $errno, $errstr ) {
				return str_contains( $errstr, 'Cannot modify header information' );
			},
			E_WARNING
		);

		try {
			$callback();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			restore_error_handler();
			remove_filter( 'wp_redirect', $catch, 1 );
		}
		return $captured;
	}

	/**
	 * RFC 9207 §2: an authorization server supporting the spec MUST include iss in
	 * authorization responses. §2.3 requires the value be single-sourced with the
	 * issuer the AS metadata publishes, so this pins both at once - a future change
	 * to one without the other fails here.
	 */
	public function test_authorization_response_carries_iss_matching_the_metadata_issuer(): void {
		$client = $this->register_client();
		$user   = self::factory()->user->create();
		$valid  = $this->valid_params( $client );

		$location = $this->capture_redirect(
			static function () use ( $valid, $user ) {
				aafm_oauth_issue_code_and_redirect( $valid, $user );
			}
		);

		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		$this->assertArrayHasKey( 'iss', $query, 'RFC 9207 section 2 requires iss on the authorization response.' );
		$this->assertSame(
			aafm_oauth_authorization_server_metadata()['issuer'],
			$query['iss'],
			'iss must be single-sourced with the published issuer or a validating client rejects a legitimate response.'
		);
	}

	/**
	 * RFC 9207 §2 explicitly extends the iss requirement to error responses ("In
	 * authorization responses to the client, including error responses, an
	 * authorization server supporting this specification MUST indicate its identity
	 * by including the iss parameter"). aafm_oauth_redirect_error() is the function
	 * that builds that redirect, so it carries iss too.
	 */
	public function test_error_redirect_also_carries_iss(): void {
		$location = $this->capture_redirect(
			static function () {
				aafm_oauth_redirect_error( 'https://app.example/cb', 'access_denied', 'xyz' );
			}
		);

		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		$this->assertArrayHasKey( 'iss', $query, 'RFC 9207 section 2 requires iss on error redirects too.' );
		$this->assertSame( aafm_oauth_authorization_server_metadata()['issuer'], $query['iss'] );
	}

	/**
	 * Drive the full init handler for one authorize GET, capturing the first redirect
	 * or any rendered output without letting it exit the process.
	 *
	 * The handler calls wp_redirect()/wp_safe_redirect() and then exit on every
	 * terminal branch. wp_safe_redirect() routes through the `wp_redirect` filter, so
	 * we short-circuit there: record the target and throw to unwind before exit. Output
	 * branches (the consent screen) never redirect, so they are captured via the buffer.
	 *
	 * Every terminal branch ends in exit, which would kill the test process, so both
	 * are short-circuited with a throw that unwinds the stack:
	 *   - redirects route through the `wp_redirect` filter (records target, throws);
	 *   - the consent screen and every local error page call status_header(), so that
	 *     filter records the HTTP code and throws.
	 * The consent path sets 200; failure pages set 400/403/404/429, so the captured
	 * status cleanly distinguishes "reached consent" from any error branch without
	 * depending on output that exit() would otherwise discard.
	 *
	 * @param array<string,string> $params Authorize query params to place in $_GET.
	 * @return array{redirect:?string,status:?int} Captured redirect target and HTTP status.
	 */
	private function run_authorize_get( array $params ): array {
		$captured = array(
			'redirect' => null,
			'status'   => null,
		);

		$catch_redirect = static function ( $location ) use ( &$captured ) {
			$captured['redirect'] = (string) $location;
			throw new \RuntimeException( 'aafm_test_redirect' );
		};
		$catch_status   = static function ( $header, $code ) use ( &$captured ) {
			$captured['status'] = (int) $code;
			throw new \RuntimeException( 'aafm_test_status' );
		};
		add_filter( 'wp_redirect', $catch_redirect, 1 );
		add_filter( 'status_header', $catch_status, 1, 2 );

		// The route marker selects this handler; valid_params() omits it by design.
		$params['aafm_oauth'] = 'authorize';

		// Snapshot the request superglobals so unrelated tests that run after this one
		// keep the harness-seeded REQUEST_URI etc. (restored byte-for-byte below).
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- snapshot only, restored verbatim in the finally block.
		$prev_get    = $_GET;
		$prev_server = $_SERVER;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test harness seeds the request.
		$_GET                      = $params;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/?' . http_build_query( $params );
		// The handler requires HTTPS in a production environment (the test env type).
		// Present the request as TLS so the realistic FORCE_SSL_ADMIN scenario is
		// exercised: is_ssl() true is exactly the condition under which the old
		// auth_redirect() gate looped.
		$_SERVER['HTTPS'] = 'on';

		// The consent and error branches emit raw header() calls before status_header().
		// Under the CLI test SAPI headers are already "sent" (bootstrap printed), so
		// header() would raise a warning the suite escalates to an exception before our
		// status_header capture runs. Demote that one warning so execution reaches the
		// status_header filter; real requests send headers cleanly.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test harness only: demotes the CLI "headers already sent" warning so the status_header capture runs.
		set_error_handler(
			static function ( $errno, $errstr ) {
				return str_contains( $errstr, 'Cannot modify header information' );
			},
			E_WARNING
		);

		ob_start();
		try {
			aafm_oauth_handle_authorize();
		} catch ( \RuntimeException $e ) {
			// Expected: a capture filter threw to unwind before the handler's exit.
			unset( $e );
		} finally {
			ob_end_clean();
			restore_error_handler();
			remove_filter( 'wp_redirect', $catch_redirect, 1 );
			remove_filter( 'status_header', $catch_status, 1 );
			$_GET    = $prev_get;
			$_SERVER = $prev_server;
		}

		return array(
			'redirect' => $captured['redirect'],
			'status'   => $captured['status'],
		);
	}

	/**
	 * Drive the full init handler for one authorize POST (the "Approve" submission),
	 * capturing the first redirect or status the same way run_authorize_get() does.
	 *
	 * @param array<string,string> $params Authorize params, already merged with a valid nonce
	 *                                       and the 'approve' decision.
	 * @return array{redirect:?string,status:?int} Captured redirect target and HTTP status.
	 */
	private function run_authorize_post( array $params ): array {
		$captured = array(
			'redirect' => null,
			'status'   => null,
		);

		$catch_redirect = static function ( $location ) use ( &$captured ) {
			$captured['redirect'] = (string) $location;
			throw new \RuntimeException( 'aafm_test_redirect' );
		};
		$catch_status   = static function ( $header, $code ) use ( &$captured ) {
			$captured['status'] = (int) $code;
			throw new \RuntimeException( 'aafm_test_status' );
		};
		add_filter( 'wp_redirect', $catch_redirect, 1 );
		add_filter( 'status_header', $catch_status, 1, 2 );

		$params['aafm_oauth'] = 'authorize';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- snapshot only, restored verbatim in the finally block.
		$prev_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- snapshot only, restored verbatim in the finally block.
		$prev_get    = $_GET;
		$prev_server = $_SERVER;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- test harness seeds the request.
		$_POST                     = $params;
		$_GET                      = array( 'aafm_oauth' => 'authorize' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/?aafm_oauth=authorize';
		$_SERVER['HTTPS']          = 'on';

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- test harness only: demotes the CLI "headers already sent" warning so the status_header capture runs.
		set_error_handler(
			static function ( $errno, $errstr ) {
				return str_contains( $errstr, 'Cannot modify header information' );
			},
			E_WARNING
		);

		ob_start();
		try {
			aafm_oauth_handle_authorize();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			ob_end_clean();
			restore_error_handler();
			remove_filter( 'wp_redirect', $catch_redirect, 1 );
			remove_filter( 'status_header', $catch_status, 1 );
			$_POST   = $prev_post;
			$_GET    = $prev_get;
			$_SERVER = $prev_server;
		}

		return array(
			'redirect' => $captured['redirect'],
			'status'   => $captured['status'],
		);
	}

	/**
	 * A failed consent write must not let the approve submission mint and
	 * redirect a code. Before the fix, aafm_oauth_record_consent() discarded $wpdb->replace()'s
	 * result, so the approval carried on regardless and handed back a code that redemption would
	 * later refuse as invalid_grant, after the client was already told approval succeeded.
	 */
	public function test_approve_does_not_issue_a_code_when_the_consent_write_fails(): void {
		$this->acting_as( 'administrator' );
		$user   = get_current_user_id();
		$client = $this->register_client();

		global $wpdb;
		$params                        = $this->valid_params( $client );
		$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client );
		$params['aafm_oauth_decision'] = 'approve';
		$result                        = QueryFaultInjector::break_query_with_real_error(
			'INSERT INTO `' . $wpdb->prefix . 'aafm_oauth_consents`',
			function () use ( $params ) {
				return $this->run_authorize_post( $params );
			}
		);

		$this->assertNull( $result['redirect'], 'A failed consent write must not redirect back to the client with a code.' );
		$this->assertSame( 500, $result['status'], 'A failed consent write must render a local error, not proceed.' );
		$this->assertFalse( aafm_oauth_has_consent( $user, $client ), 'The consent write failed as injected; no row should exist.' );
	}

	/**
	 * A LOGGED-OUT request to the authorize endpoint is sent to wp-login, with the
	 * authorize URL carried as redirect_to so the user returns after signing in.
	 *
	 * This is the regression test for the FORCE_SSL_ADMIN loop. The handler must NOT
	 * call core auth_redirect() (which validates the secure_auth cookie scoped to
	 * /wp-admin and never sent on "/"); it must gate on is_user_logged_in() and send a
	 * genuinely logged-out user to wp_login_url(). Full real-HTTPS cookie-scheme
	 * behavior is an integration concern; this unit test proves the branch logic that
	 * the bug broke: logged-out goes to login.
	 */
	public function test_logged_out_request_redirects_to_login(): void {
		wp_set_current_user( 0 );
		$client = $this->register_client();

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		$this->assertNotNull( $result['redirect'], 'A logged-out user must be redirected.' );
		$this->assertStringContainsString( 'wp-login.php', (string) $result['redirect'] );
		$this->assertStringContainsString( 'redirect_to=', (string) $result['redirect'] );
		// The return target is the authorize URL, so sign-in lands back on this flow.
		$this->assertStringContainsString( rawurlencode( 'aafm_oauth=authorize' ), (string) $result['redirect'] );
	}

	/**
	 * 1.7.2 bug #9: the logged-out redirect builds its return-to URL from
	 * sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ). sanitize_text_field() strips
	 * EVERY percent-encoded octet (/%[a-f0-9]{2}/i) from the string - documented in WordPress core's
	 * own _sanitize_text_fields() as "Remove percent-encoded characters" - so a normal, already
	 * percent-encoded query string (exactly what http_build_query() produces for redirect_uri here)
	 * gets its %3A/%2F octets stripped before it is ever placed after redirect_to=. A logged-out
	 * first connection - the ordinary dynamic-client-registration case - comes back from wp-login
	 * with a mangled redirect_uri and hard-breaks with a local 400 invalid_redirect_uri.
	 *
	 * RED against the current code: the round-tripped redirect_uri param inside redirect_to comes
	 * back with its %XX octets stripped, so it never equals the client's real, registered
	 * 'https://app.example/cb'.
	 */
	public function test_logged_out_redirect_preserves_a_percent_encoded_redirect_uri(): void {
		wp_set_current_user( 0 );
		$client = $this->register_client();

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		$this->assertNotNull( $result['redirect'], 'A logged-out user must be redirected.' );

		// redirect_to carries the full authorize URL (percent-encoded once by wp_login_url()) that
		// the user returns to after signing in; parse_str() undoes that one layer of encoding.
		$outer_query = array();
		parse_str( (string) wp_parse_url( (string) $result['redirect'], PHP_URL_QUERY ), $outer_query );
		$this->assertArrayHasKey( 'redirect_to', $outer_query );

		// The authorize URL's OWN query string must still carry an intact, correctly percent-encoded
		// redirect_uri - the exact value the client registered - not one whose %XX octets were
		// stripped on the way through REQUEST_URI.
		$return_query = array();
		parse_str( (string) wp_parse_url( (string) $outer_query['redirect_to'], PHP_URL_QUERY ), $return_query );

		$this->assertArrayHasKey(
			'redirect_uri',
			$return_query,
			'The redirect_uri param must survive the wp-login round-trip in the return-to URL.'
		);
		$this->assertSame(
			'https://app.example/cb',
			$return_query['redirect_uri'] ?? null,
			'A percent-encoded redirect_uri must round-trip intact through the logged-out wp-login redirect, not have its %XX octets silently stripped.'
		);
	}

	/**
	 * A LOGGED-IN user with the required capability PROCEEDS to the consent screen
	 * instead of being bounced to login.
	 *
	 * This is the guard that proves the loop is fixed: under the old auth_redirect()
	 * gate a fully logged-in user was still redirected to wp-login on a FORCE_SSL_ADMIN
	 * site because the secure_auth cookie is absent on "/". With the is_user_logged_in()
	 * gate the same user reaches the consent screen and never redirects. The consent
	 * render sets a 200 status; any failure branch (HTTPS/cap/nonce/disabled/rate) sets
	 * a 4xx, so 200 with no redirect proves the gate passed.
	 */
	public function test_logged_in_user_reaches_consent_screen(): void {
		$this->acting_as( 'administrator' );
		$client = $this->register_client();

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		$this->assertNull( $result['redirect'], 'A logged-in user must not be redirected to login.' );
		$this->assertSame( 200, $result['status'], 'A logged-in user must reach the 200 consent screen, not an error page.' );
	}

	/**
	 * A bare Subscriber cannot mint an MCP token: the authorize capability floor defaults to
	 * `edit_posts` (contributor and up), not `read`, so a subscriber-level account is denied at
	 * the capability gate (a local 403) and never reaches consent.
	 */
	public function test_subscriber_is_denied_by_the_capability_floor(): void {
		$this->acting_as( 'subscriber' );
		$client = $this->register_client();

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		$this->assertNull( $result['redirect'], 'A capability denial is local; it must never redirect to the client.' );
		$this->assertSame( 403, $result['status'], 'A subscriber must be refused by the default edit_posts floor.' );
	}

	/**
	 * An Author (who has edit_posts) clears the default capability floor and reaches consent.
	 */
	public function test_author_clears_the_capability_floor(): void {
		$this->acting_as( 'author' );
		$client = $this->register_client();

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		$this->assertNull( $result['redirect'] );
		$this->assertSame( 200, $result['status'], 'An edit_posts-capable user must reach the consent screen.' );
	}

	/**
	 * The capability floor is filterable: lowering it to `read` via aafm_oauth_min_capability
	 * lets a subscriber through again, proving the default is a policy choice, not a hard gate.
	 */
	public function test_capability_floor_is_filterable(): void {
		$this->acting_as( 'subscriber' );
		$client = $this->register_client();

		$lower = static function (): string {
			return 'read';
		};
		add_filter( 'aafm_oauth_min_capability', $lower );

		$result = $this->run_authorize_get( $this->valid_params( $client ) );

		remove_filter( 'aafm_oauth_min_capability', $lower );

		$this->assertSame( 200, $result['status'], 'Lowering the floor to read must let a subscriber reach consent.' );
	}

	/**
	 * The consent page renders a self-contained, escaped, script-free document.
	 */
	public function test_consent_render_is_escaped_and_self_contained(): void {
		$view = array(
			'client_name'   => '<script>alert(1)</script>',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '<input type="hidden" name="_wpnonce" value="abc123" />',
			'hidden_inputs' => array(
				'<input type="hidden" name="response_type" value="code" />',
				'<input type="hidden" name="client_id" value="abc" />',
			),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		// Document shell and form.
		$this->assertStringContainsString( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( 'method="post"', $html );

		// The stylesheet is linked (not inlined) and both decision buttons are emitted.
		$this->assertStringContainsString( 'assets/consent.css', $html );
		$this->assertStringNotContainsString( '<style', $html );
		$this->assertStringContainsString( 'value="approve"', $html );
		$this->assertStringContainsString( 'value="deny"', $html );

		// Keyboard focus indicator (WCAG 2.4.7): the buttons paint a visible ring on:
		// focus-visible. The admin ring token is not enqueued on this standalone page,
		// so the consent stylesheet carries its own focus rule.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled static asset from disk in a test, not a remote URL.
		$consent_css = (string) file_get_contents( AAFM_PLUGIN_DIR . 'assets/consent.css' );
		$this->assertStringContainsString( '.aafm-btn:focus-visible', $consent_css );

		// The agent user login is shown in the "acting as" note.
		$this->assertStringContainsString( 'mcp-agent', $html );

		// The honest risk is stated plainly: the agent acts as the user's WordPress
		// account. The redesign reframes the old red scare line as this calm note, but
		// the truthful "acts as your account" message must remain.
		$this->assertStringContainsString( 'as your WordPress account', $html );
		$this->assertStringContainsString( 'It can do what your account is permitted to do, nothing more.', $html );

		// The governance guarantees (the plugin's differentiator) are surfaced as trust
		// signals, so the consent screen argues the safety case rather than only warning.
		$this->assertStringContainsString( 'Off by default.', $html );
		$this->assertStringContainsString( 'Deletes go to Trash.', $html );

		// No script tag anywhere: the page is CSP-clean and self-contained.
		$this->assertStringNotContainsString( '<script', $html );

		// The malicious client_name comes back HTML-escaped, never as a raw tag.
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	/**
	 * The consent page reveals WHERE the grant is sent (the redirect host) and flags the app as
	 * unverified, so a phishing client cannot hide its destination behind a benign name. The host
	 * is escaped on output.
	 */
	public function test_consent_render_shows_redirect_host_and_unverified_badge(): void {
		$view = array(
			'client_name'   => 'Totally Legit App',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'redirect_host' => 'evil.attacker.example',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '<input type="hidden" name="_wpnonce" value="abc123" />',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		// The destination host is stated plainly on the card.
		$this->assertStringContainsString( 'Will send access to', $html );
		$this->assertStringContainsString( 'evil.attacker.example', $html );

		// The self-registered app is flagged as unverified.
		$this->assertStringContainsString( 'Unverified app', $html );
		$this->assertStringContainsString( 'registered itself', $html );
	}

	/**
	 * A hostile redirect host is escaped, never emitted as live markup.
	 */
	public function test_consent_render_escapes_the_redirect_host(): void {
		$view = array(
			'client_name'   => 'App',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'redirect_host' => '"><script>alert(1)</script>',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	/**
	 * The connector icon is chosen from the redirect host: a claude.ai redirect gets the Claude
	 * mark, an openai.com redirect gets the OpenAI mark, and each carries its own conn-<vendor>
	 * class. The real vendor hosts (and their genuine subdomains) resolve; the client name plays no
	 * part in the choice.
	 */
	public function test_connector_icon_detects_vendor_from_redirect_host(): void {
		$claude = aafm_oauth_connector_icon( 'My Agent', 'claude.ai' );
		$this->assertStringContainsString( 'conn-claude', $claude );
		$this->assertStringContainsString( '#D97757', $claude, 'The Claude mark is drawn in the Anthropic clay.' );

		$openai = aafm_oauth_connector_icon( 'My Agent', 'chatgpt.com' );
		$this->assertStringContainsString( 'conn-openai', $openai );

		$cursor = aafm_oauth_connector_icon( 'My Agent', 'cursor.com' );
		$this->assertStringContainsString( 'conn-cursor', $cursor );

		$vscode = aafm_oauth_connector_icon( 'My Agent', 'vscode.dev' );
		$this->assertStringContainsString( 'conn-vscode', $vscode );

		// A genuine subdomain of a vendor host still resolves (boundary-checked suffix).
		$this->assertStringContainsString( 'conn-claude', aafm_oauth_connector_icon( 'My Agent', 'app.claude.ai' ) );
		// A host with an explicit port still resolves once the port is stripped.
		$this->assertStringContainsString( 'conn-claude', aafm_oauth_connector_icon( 'My Agent', 'claude.ai:443' ) );
	}

	/**
	 * SECURITY (1.7.2 FIX A): the client-supplied display name NEVER selects the vendor icon. A
	 * self-registered DCR client can name itself anything, so honouring the name would let it paint a
	 * trusted vendor logo on the consent screen and defeat the "Unverified app" warning. With an
	 * unknown redirect host, even a name of "Claude Desktop" or "ChatGPT" gets the neutral plug glyph.
	 */
	public function test_connector_icon_ignores_client_name_for_vendor_selection(): void {
		$this->assertStringContainsString( 'conn-generic', aafm_oauth_connector_icon( 'Claude Desktop', 'proxy.example' ) );
		$this->assertStringContainsString( 'conn-generic', aafm_oauth_connector_icon( 'ChatGPT', 'proxy.example' ) );
		$this->assertStringContainsString( 'conn-generic', aafm_oauth_connector_icon( 'Cursor', 'proxy.example' ) );
	}

	/**
	 * SECURITY (1.7.2 FIX A): a look-alike host that merely CONTAINS a vendor domain as a substring
	 * must NOT win the vendor icon - the old loose strpos() match let exactly these through. Each of
	 * these renders the neutral generic glyph, not the impersonated brand mark.
	 *
	 * @dataProvider provider_impostor_hosts
	 *
	 * @param string $host A look-alike redirect host that must not be granted a vendor icon.
	 */
	public function test_connector_icon_rejects_lookalike_hosts( string $host ): void {
		$icon = aafm_oauth_connector_icon( 'My Agent', $host );
		$this->assertStringContainsString( 'conn-generic', $icon, "Look-alike host {$host} must get the neutral glyph." );
		$this->assertStringNotContainsString( 'conn-claude', $icon );
		$this->assertStringNotContainsString( 'conn-openai', $icon );
		$this->assertStringNotContainsString( 'conn-cursor', $icon );
		$this->assertStringNotContainsString( 'conn-vscode', $icon );
	}

	/**
	 * Look-alike hosts that defeated the old substring match.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function provider_impostor_hosts(): array {
		return array(
			'suffix-attacker-domain'   => array( 'claude.ai.attacker.example' ),
			'prefix-hyphen-openai'     => array( 'evil-openai.com' ),
			'embedded-claude'          => array( 'evilclaude.ai' ),
			'openai-in-path-like-host' => array( 'openai.com.evil.example' ),
			'cursor-substring'         => array( 'notcursor.com' ),
			'vscode-substring'         => array( 'myvscode.dev.evil.example' ),
		);
	}

	/**
	 * The branded connector mark for a real allowlisted host survives the page's wp_kses pass: the
	 * conn-<vendor> class and the vendor stroke colour both reach the rendered output. The consent
	 * page runs the icon through aafm_svg_allowed_html(), so this proves FIX A's KEPT branch was not
	 * over-tightened into stripping the legitimate vendor mark along with the impostor ones.
	 */
	public function test_consent_render_keeps_branded_icon_through_kses(): void {
		$view = array(
			'client_name'   => 'My Agent',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'redirect_host' => 'claude.ai',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'conn-claude', $html, 'The Claude mark class must survive wp_kses in the rendered page.' );
		$this->assertStringContainsString( '#D97757', $html, 'The Claude stroke colour must survive wp_kses.' );
		$this->assertStringNotContainsString( 'conn-generic', $html, 'A real vendor host must not fall back to the neutral glyph.' );
	}

	/**
	 * An unrecognised connector gets the neutral generic plug glyph, never a star. The old star
	 * mark implied a rating/featured status the plugin never confers, so its removal is pinned here.
	 */
	public function test_connector_icon_unknown_returns_generic_not_star(): void {
		$icon = aafm_oauth_connector_icon( 'Some Random App', 'unknown.example' );

		$this->assertStringContainsString( 'conn-generic', $icon );
		// The retired star mark's path data must not reappear.
		$this->assertStringNotContainsString( 'M12 3l1.9 5.4', $icon );
	}

	/**
	 * When the site has a same-origin Customizer Site Icon, the site avatar renders it as an <img>
	 * (decorative, alt="") rather than the initials, and the URL is escaped.
	 */
	public function test_consent_render_uses_site_icon_when_present(): void {
		// Same-origin with the test site's home_url() host, so FIX E's same-origin check passes.
		$icon_url = home_url( '/wp-content/uploads/site-icon.png' );
		$filter   = static function () use ( $icon_url ) {
			return $icon_url;
		};
		add_filter( 'get_site_icon_url', $filter, 10, 0 );

		$view = array(
			'client_name'   => 'App',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		remove_filter( 'get_site_icon_url', $filter, 10 );

		$this->assertStringContainsString( 'avatar site has-icon', $html );
		$this->assertStringContainsString( '<img src="' . esc_url( $icon_url ) . '"', $html );
		$this->assertStringContainsString( 'alt=""', $html );
		// The initials fall-back is not used when an icon is present.
		$this->assertStringNotContainsString( '>ES</span>', $html );
	}

	/**
	 * FIX E (1.7.2): a Site Icon served from an OFF-ORIGIN host (a CDN/offload URL) is blocked by the
	 * consent page's `img-src 'self' data:` CSP, so rendering it would leave the avatar empty. The
	 * page must therefore fall back to the derived initials and emit no <img> for an off-origin icon.
	 */
	public function test_consent_render_falls_back_to_initials_for_off_origin_site_icon(): void {
		$icon_url = 'https://cdn.example.net/offloaded/site-icon.png';
		$filter   = static function () use ( $icon_url ) {
			return $icon_url;
		};
		add_filter( 'get_site_icon_url', $filter, 10, 0 );

		$view = array(
			'client_name'   => 'App',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		remove_filter( 'get_site_icon_url', $filter, 10 );

		// No off-origin <img>; the initials avatar stands in instead.
		$this->assertStringNotContainsString( 'cdn.example.net', $html, 'An off-origin Site Icon must never reach the page.' );
		$this->assertStringContainsString( '<span class="avatar site">ES</span>', $html, 'An off-origin icon falls back to the initials.' );
	}

	/**
	 * With no Site Icon set, the site avatar falls back to the derived initials and emits no <img>.
	 */
	public function test_consent_render_falls_back_to_initials_without_site_icon(): void {
		$view = array(
			'client_name'   => 'App',
			'user_login'    => 'mcp-agent',
			'site_name'     => 'Example Site',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( $view );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<span class="avatar site">ES</span>', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	/**
	 * Both pages are built without the theme, so each one has to say its own language and direction.
	 */
	public function test_the_approval_and_error_pages_follow_the_direction_of_the_site(): void {
		$old = $GLOBALS['wp_locale']->text_direction;
		try {
			foreach ( array( 'ltr', 'rtl' ) as $direction ) {
				$GLOBALS['wp_locale']->text_direction = $direction;
				$html                                 = '<html lang="' . get_bloginfo( 'language' ) . '" dir="' . $direction . '">';
				$this->assertStringContainsString( $html, $this->consent_html() );
				$this->assertStringContainsString( $html, aafm_oauth_local_error_html( 'Wrong address.' ) );
			}
		} finally {
			$GLOBALS['wp_locale']->text_direction = $old;
		}
	}

	public function test_the_consent_page_says_where_an_apps_details_come_from(): void {
		$own = 'This app registered itself and has not been reviewed by anyone.';
		$this->assertStringContainsString( $own, $this->consent_html() );
		$this->assertStringContainsString( $own, $this->consent_html( array( 'client_source' => 'registered' ) ) );

		$html = $this->consent_html(
			array(
				'client_source'  => 'metadata',
				'client_id_host' => 'app.example<script>',
			)
		);
		$this->assertStringContainsString( 'Unverified app<', $html );
		$this->assertStringContainsString( 'details come from app.example&lt;script&gt;.', $html );
		$this->assertStringNotContainsString( $own, $html );
	}

	public function test_a_repeat_approval_names_its_access_and_offers_no_choice(): void {
		$this->acting_as( 'administrator' );
		$html = $this->consent_html( array( 'repeat_label' => 'Read only' ) );
		$this->assertStringContainsString( 'You approved this app before. It keeps the same access: Read only.', $html );
		$this->assertSame( array(), $this->offered( $html ) );
		$this->assertCount( 4, $this->offered( $this->consent_html( array( 'repeat_label' => '' ) ) ) );
	}

	/**
	 * The high-privilege warning shows only when the approving account can administer the site.
	 */
	public function test_consent_render_shows_high_privilege_warning_only_for_admins(): void {
		$base = array(
			'client_name'   => 'App',
			'user_login'    => 'admin',
			'site_name'     => 'Example Site',
			'redirect_host' => 'app.example',
			'action_url'    => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'   => '',
			'hidden_inputs' => array(),
		);

		ob_start();
		aafm_oauth_render_consent_page( array( 'high_privilege' => true ) + $base );
		$admin_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This is an administrator account.', $admin_html );
		$this->assertStringContainsString( 'full administrator access', $admin_html );

		ob_start();
		aafm_oauth_render_consent_page( array( 'high_privilege' => false ) + $base );
		$limited_html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'This is an administrator account.', $limited_html );
	}

	/**
	 * The privilege check flags site administrators and users who can escalate, not a subscriber.
	 */
	public function test_high_privilege_helper_flags_admins_not_subscribers(): void {
		$admin      = get_userdata( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$subscriber = get_userdata( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertTrue( aafm_oauth_user_is_high_privilege( $admin ) );
		$this->assertFalse( aafm_oauth_user_is_high_privilege( $subscriber ) );
	}

	/**
	 * The redirect-origin helper reduces a redirect_uri to scheme://host[:port] and
	 * strips the path and query, so only a bare origin can ever reach the CSP.
	 */
	public function test_redirect_uri_origin_strips_path_and_query(): void {
		$this->assertSame(
			'https://app.example',
			aafm_oauth_redirect_uri_origin( 'https://app.example/cb?foo=bar#frag' )
		);
		// An explicit non-default port is preserved; the path is still dropped.
		$this->assertSame(
			'https://app.example:8443',
			aafm_oauth_redirect_uri_origin( 'https://app.example:8443/callback' )
		);
		// A URI with no scheme/host yields '', which keeps form-action at 'self' only.
		$this->assertSame( '', aafm_oauth_redirect_uri_origin( '/relative/only' ) );
	}

	/**
	 * The consent CSP allows the resulting cross-origin redirect: when the validated
	 * client origin is supplied, form-action carries BOTH 'self' and that origin, never
	 * the path. This is the fix for the form-action redirect block - without the origin
	 * the browser aborts the 302 to the client and the code never arrives.
	 */
	public function test_consent_csp_form_action_includes_validated_client_origin(): void {
		$origin = aafm_oauth_redirect_uri_origin( 'https://app.example/cb' );
		$csp    = aafm_oauth_consent_csp( $origin );

		$this->assertStringContainsString( "form-action 'self' https://app.example;", $csp );
		// The path of the redirect_uri must never leak into the policy.
		$this->assertStringNotContainsString( '/cb', $csp );
		// Every other hardened directive is preserved exactly.
		$this->assertStringContainsString( "default-src 'none';", $csp );
		$this->assertStringContainsString( "style-src 'self';", $csp );
		// img-src carries 'self' (the same-origin Customizer Site Icon) alongside data: (the inline
		// brand + connector SVGs). 'self' is same-origin only, never a wildcard or external host.
		$this->assertStringContainsString( "img-src 'self' data:;", $csp );
		$this->assertStringContainsString( "base-uri 'none';", $csp );
		$this->assertStringContainsString( "frame-ancestors 'none'", $csp );
		// The policy must not be widened to a wildcard form-action source.
		$this->assertStringNotContainsString( '*', $csp );
	}

	/**
	 * When the consent stylesheet is offloaded to a different origin (CDN / separate asset
	 * host via plugins_url), 'self' alone would block it, so the CSP adds exactly that one
	 * asset origin to style-src - never a wildcard, and only when it differs from the page.
	 */
	public function test_consent_csp_allows_offloaded_stylesheet_origin(): void {
		$cdn = static function () {
			return 'https://cdn.example.net/wp-content/plugins/agent-abilities-for-mcp/assets/consent.css';
		};
		add_filter( 'plugins_url', $cdn, 10, 0 );
		$csp = aafm_oauth_consent_csp();
		remove_filter( 'plugins_url', $cdn, 10 );

		// The offloaded origin is whitelisted alongside 'self' so the stylesheet can load.
		$this->assertStringContainsString( "style-src 'self' https://cdn.example.net;", $csp );
		// Only the bare origin - never the path, never a wildcard.
		$this->assertStringNotContainsString( '/consent.css', $csp );
		$this->assertStringNotContainsString( '*', $csp );
	}

	/**
	 * The local error page never redirects to the client, so its form-action stays at
	 * 'self' alone with no client origin appended.
	 */
	public function test_local_error_csp_keeps_form_action_self_only(): void {
		$csp = aafm_oauth_consent_csp();

		$this->assertStringContainsString( "form-action 'self';", $csp );
		$this->assertStringNotContainsString( 'app.example', $csp );
		$this->assertStringNotContainsString( 'https://', $csp );
	}

	/**
	 * L2: the fixed security headers sent on every consent-flow render (the consent screen
	 * itself and its local error pages) include Cache-Control: no-store and Pragma: no-cache
	 * (RFC 6749 section 5.1), so a shared cache or a browser's back/forward cache never
	 * stores a page carrying OAuth flow state (client name, redirect host, PKCE-bound nonce).
	 */
	public function test_consent_security_headers_are_locked(): void {
		$headers = aafm_oauth_consent_security_headers();

		$this->assertSame( 'no-store', $headers['Cache-Control'] );
		$this->assertArrayHasKey(
			'Pragma',
			$headers,
			'Header keys were: ' . wp_json_encode( array_keys( $headers ) )
		);
		$this->assertSame( 'no-cache', $headers['Pragma'] );
		// Locked in alongside Cache-Control so this helper stays the single source of truth
		// for the fixed (non-CSP) consent-flow headers.
		$this->assertSame( 'DENY', $headers['X-Frame-Options'] );
		$this->assertSame( 'no-referrer', $headers['Referrer-Policy'] );
	}

	/**
	 * Number of authorization codes stored.
	 *
	 * @return int
	 */
	private function code_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aafm_oauth_codes' ) );
	}

	/**
	 * An approve POST for a client, carrying the client-bound nonce.
	 *
	 * @param string $client Client id.
	 * @return array{redirect:?string,status:?int}
	 */
	private function approve( string $client ): array {
		$params                        = $this->valid_params( $client );
		$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client );
		$params['aafm_oauth_decision'] = 'approve';
		return $this->run_authorize_post( $params );
	}

	/**
	 * Set columns on the current user's consent row for a client.
	 *
	 * @param int                 $user   User id.
	 * @param string              $client Client id.
	 * @param array<string,mixed> $data   Columns.
	 * @return void
	 */
	private function set_grant( int $user, string $client, array $data ): void {
		global $wpdb;
		aafm_oauth_record_consent( $user, $client );
		$wpdb->update(
			$wpdb->prefix . 'aafm_oauth_consents',
			$data,
			array(
				'wp_user_id' => $user,
				'client_id'  => $client,
			)
		);
	}

	/**
	 * Redeem a code from a captured redirect through the token handler.
	 *
	 * @param string $client   Client id.
	 * @param string $redirect Captured redirect URL carrying the code.
	 * @param string $uri      The app's registered address.
	 * @return array<string,mixed> The token response body.
	 */
	private function redeem( string $client, string $redirect, string $uri = 'https://app.example/cb' ): array {
		$query = array();
		wp_parse_str( (string) wp_parse_url( $redirect, PHP_URL_QUERY ), $query );
		$request = new \WP_REST_Request( 'POST', '/agent-abilities-for-mcp/oauth/token' );
		$request->set_body_params(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => (string) ( $query['code'] ?? '' ),
				'redirect_uri'  => $uri,
				'client_id'     => $client,
				'code_verifier' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
			)
		);
		return (array) aafm_oauth_rest_token_authorization_code( $request )->get_data();
	}

	public function test_a_paused_grant_gets_a_local_page_and_no_code(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->set_grant( $user, $client, array( 'paused_at' => '2026-10-01 00:00:00' ) );
		$codes = $this->code_count();

		$get = $this->run_authorize_get( $this->valid_params( $client ) );
		$this->assertNull( $get['redirect'] );
		$this->assertSame( 403, $get['status'] );

		$post = $this->approve( $client );
		$this->assertNull( $post['redirect'] );
		$this->assertSame( 403, $post['status'] );
		$this->assertSame( $codes, $this->code_count(), 'No code is minted for a paused grant.' );
		$this->assertTrue( aafm_oauth_grant_state( $user, $client )['paused'] );
	}

	public function test_an_expired_grant_cannot_be_renewed_by_a_non_owner(): void {
		$user   = $this->acting_as( 'editor' );
		$client = $this->register_client();
		$this->set_grant( $user, $client, array( 'expires_at' => '2020-01-01 00:00:00' ) );

		$this->assertSame( 403, $this->run_authorize_get( $this->valid_params( $client ) )['status'] );
		$this->assertSame( 403, $this->approve( $client )['status'] );
		$this->assertSame( '2020-01-01 00:00:00', aafm_oauth_grant_state( $user, $client )['expires_at'] );
	}

	public function test_the_authorize_shortcut_does_not_skip_consent_for_an_expired_grant(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->set_grant( $user, $client, array( 'expires_at' => '2020-01-01 00:00:00' ) );
		$codes = $this->code_count();

		$get = $this->run_authorize_get( $this->valid_params( $client ) );
		$this->assertNull( $get['redirect'], 'An expired grant never takes the consent shortcut.' );
		$this->assertSame( 200, $get['status'], 'Its owner sees the consent screen.' );
		$this->assertSame( $codes, $this->code_count() );
	}

	public function test_the_owner_renews_an_expired_grant_with_the_same_access(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->set_grant(
			$user,
			$client,
			array(
				'expires_at'   => '2020-01-01 00:00:00',
				'preset'       => 'read_only',
				'rate_per_min' => 5,
			)
		);

		$post = $this->approve( $client );
		$this->assertNotNull( $post['redirect'] );
		$state = aafm_oauth_grant_state( $user, $client );
		$this->assertNull( $state['expires_at'] );
		$this->assertSame( 'read_only', $state['preset'] );
		$this->assertSame( 5, $state['rate'] );
	}

	public function test_old_tokens_stay_dead_after_the_owner_renews(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->set_grant( $user, $client, array( 'expires_at' => '2020-01-01 00:00:00' ) );
		$old = aafm_oauth_mint_tokens(
			array(
				'wp_user_id' => $user,
				'client_id'  => $client,
				'resource'   => aafm_endpoint_url(),
			)
		);
		$this->assertIsArray( $old );

		$post = $this->approve( $client );
		$this->assertNotNull( $post['redirect'] );
		$this->assertFalse( aafm_oauth_validate_access_token( $old['access_token'] ) );
		$this->assertWPError( aafm_oauth_rotate_refresh( $old['refresh_token'], $client ) );

		$fresh = $this->redeem( $client, (string) $post['redirect'] );
		$this->assertArrayHasKey( 'access_token', $fresh );
		$this->assertSame( $user, aafm_oauth_validate_access_token( (string) $fresh['access_token'] ) );
	}

	public function test_an_unreadable_grant_state_never_reaches_consent_or_a_code(): void {
		global $wpdb;
		$this->acting_as( 'administrator' );
		$client = $this->register_client();
		$codes  = $this->code_count();
		$result = QueryFaultInjector::fail_query(
			'FROM `' . $wpdb->prefix . 'aafm_oauth_consents`',
			fn() => $this->run_authorize_get( $this->valid_params( $client ) )
		);
		$this->assertNull( $result['redirect'] );
		$this->assertSame( 500, $result['status'] );
		$this->assertSame( $codes, $this->code_count() );
	}

	public function test_an_unreadable_consent_row_does_not_let_a_paused_grant_be_approved(): void {
		global $wpdb;
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->set_grant( $user, $client, array( 'paused_at' => '2026-10-01 00:00:00' ) );
		$codes = $this->code_count();

		// Only the first consent SELECT fails; the later write path would succeed.
		$result = QueryFaultInjector::fail_nth_query(
			'SELECT id FROM `' . $wpdb->prefix . 'aafm_oauth_consents`',
			1,
			fn() => $this->approve( $client )
		);
		$this->assertNull( $result['redirect'], 'No code is issued when the consent row cannot be read.' );
		$this->assertSame( 500, $result['status'] );
		$this->assertSame( $codes, $this->code_count() );
		$this->assertTrue( aafm_oauth_grant_state( $user, $client )['paused'], 'The pause is untouched.' );
	}

	public function test_the_consent_nonce_is_bound_to_the_client(): void {
		$user     = $this->acting_as( 'administrator' );
		$client_a = $this->register_client();
		$client_b = $this->register_client();

		$params                        = $this->valid_params( $client_b );
		$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client_a );
		$params['aafm_oauth_decision'] = 'approve';
		$result                        = $this->run_authorize_post( $params );
		$this->assertSame( 403, $result['status'], 'A nonce for client A does not approve client B.' );
		$this->assertFalse( aafm_oauth_has_consent( $user, $client_b ) );
	}

	public function test_a_nonce_minted_for_the_old_action_is_refused_once(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();

		$params                        = $this->valid_params( $client );
		$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent' );
		$params['aafm_oauth_decision'] = 'approve';
		$this->assertSame( 403, $this->run_authorize_post( $params )['status'] );
		$this->assertFalse( aafm_oauth_has_consent( $user, $client ) );

		$this->assertNotNull( $this->approve( $client )['redirect'], 'The next page load carries the new nonce and works.' );
	}

	public function test_approving_with_no_preset_field_behaves_as_before(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$post   = $this->approve( $client );
		$this->assertNotNull( $post['redirect'] );
		$this->assertStringContainsString( 'code=', (string) $post['redirect'] );
		$this->assertSame( aafm_oauth_grant_defaults(), aafm_oauth_grant_state( $user, $client ) );
	}

	public function test_authorize_and_the_consent_post_refuse_while_paused_all(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$codes  = $this->code_count();
		aafm_set_pause_all( true );

		$this->assertSame( 403, $this->run_authorize_get( $this->valid_params( $client ) )['status'] );
		$post = $this->approve( $client );
		$this->assertNull( $post['redirect'] );
		$this->assertSame( 403, $post['status'] );
		$this->assertSame( $codes, $this->code_count() );
		$this->assertFalse( aafm_oauth_has_consent( $user, $client ) );
	}

	/**
	 * Render the consent form's preset fieldset for the current user.
	 *
	 * @param array<string,mixed> $extra View keys over the defaults.
	 * @return string
	 */
	private function consent_html( array $extra = array() ): string {
		ob_start();
		aafm_oauth_render_consent_page(
			array_merge(
				array(
					'client_name'   => 'App',
					'user_login'    => 'someone',
					'site_name'     => 'Site',
					'action_url'    => 'https://site.example/?aafm_oauth=authorize',
					'nonce_field'   => '',
					'hidden_inputs' => array(),
					'presets'       => aafm_oauth_consent_presets(),
				),
				$extra
			)
		);
		return (string) ob_get_clean();
	}

	/**
	 * The preset values offered by the form.
	 *
	 * @param string $html Consent page.
	 * @return list<string>
	 */
	private function offered( string $html ): array {
		preg_match_all( '/name="aafm_oauth_preset" value="([a-z_]+)"/', $html, $m );
		return $m[1];
	}

	public function test_the_consent_form_offers_the_four_presets_with_the_site_default_checked(): void {
		$this->acting_as( 'administrator' );
		$html = $this->consent_html();
		$this->assertSame( array( 'read_only', 'content_editor', 'shop_manager', 'custom' ), $this->offered( $html ) );
		$this->assertStringContainsString( 'value="custom" checked', $html );
		$this->assertSame( 1, substr_count( $html, ' checked>' ) );
	}

	public function test_a_stored_default_preset_is_the_one_checked(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_oauth_default_preset', 'content_editor' );
		aafm_policy_reset_request_state();
		$this->assertStringContainsString( 'value="content_editor" checked', $this->consent_html() );
	}

	public function test_each_option_says_up_to_and_how_many(): void {
		$this->acting_as( 'administrator' );
		update_option( 'aafm_enabled_abilities', array( 'aafm/get-posts', 'aafm/create-post' ) );
		$html = $this->consent_html();
		$read = aafm_preset_count( 'read_only' );
		$this->assertStringContainsString( 'up to ' . $read['allowed'] . ' of the ' . $read['enabled'] . ' abilities you have switched on', $html );
		$this->assertStringNotContainsString( 'none of the abilities', $html );

		// Shop manager includes Content editor, so it reaches none only when nothing it covers is on:
		// here, a permanent delete that only Custom reaches.
		update_option( 'aafm_enabled_abilities', array( 'aafm/delete-post' ) );
		$this->assertSame( 0, aafm_preset_count( 'shop_manager' )['allowed'] );
		$this->assertStringContainsString( '<b>Shop manager</b> <span class="preset-reach">none of the abilities you have switched on</span>', $this->consent_html() );
	}

	public function test_the_chosen_preset_is_stored_on_the_grant(): void {
		$user                          = $this->acting_as( 'administrator' );
		$client                        = $this->register_client();
		$params                        = $this->valid_params( $client );
		$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client );
		$params['aafm_oauth_decision'] = 'approve';
		$params['aafm_oauth_preset']   = 'content_editor';
		$post                          = $this->run_authorize_post( $params );
		$this->assertNotNull( $post['redirect'] );
		$this->assertSame( 'content_editor', aafm_oauth_grant_state( $user, $client )['preset'] );
		$this->assertFalse( aafm_preset_permits( 'content_editor', 'aafm/delete-post' ) );

		$tokens = $this->redeem( $client, (string) $post['redirect'] );
		$this->assertArrayHasKey( 'access_token', $tokens );
		$this->assertSame( $user, aafm_oauth_validate_access_token( (string) $tokens['access_token'] ) );
	}

	public function test_a_tampered_preset_value_falls_back_to_the_site_default_not_to_custom(): void {
		update_option( 'aafm_oauth_default_preset', 'read_only' );
		foreach ( array( 'bogus', array(), "custom\0" ) as $bad ) {
			aafm_policy_reset_request_state();
			$user                          = $this->acting_as( 'administrator' );
			$client                        = $this->register_client();
			$params                        = $this->valid_params( $client );
			$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client );
			$params['aafm_oauth_decision'] = 'approve';
			$params['aafm_oauth_preset']   = $bad;
			$this->assertNotNull( $this->run_authorize_post( $params )['redirect'] );
			$this->assertSame( 'read_only', aafm_oauth_grant_state( $user, $client )['preset'] );
		}
	}

	public function test_a_non_owner_only_sees_presets_at_or_below_the_site_default(): void {
		update_option( 'aafm_oauth_default_preset', 'content_editor' );
		aafm_policy_reset_request_state();
		$user = $this->acting_as( 'editor' );
		$this->assertSame( array( 'read_only', 'content_editor' ), $this->offered( $this->consent_html() ) );
		foreach ( array( 'shop_manager', 'custom' ) as $wider ) {
			$client                        = $this->register_client();
			$params                        = $this->valid_params( $client );
			$params['_wpnonce']            = wp_create_nonce( 'aafm_oauth_consent|' . $client );
			$params['aafm_oauth_decision'] = 'approve';
			$params['aafm_oauth_preset']   = $wider;
			$this->assertNotNull( $this->run_authorize_post( $params )['redirect'] );
			$this->assertSame( 'content_editor', aafm_oauth_grant_state( $user, $client )['preset'] );
		}

		$this->acting_as( 'administrator' );
		$this->assertCount( 4, $this->offered( $this->consent_html() ) );

		delete_option( 'aafm_oauth_default_preset' );
		aafm_policy_reset_request_state();
		$this->acting_as( 'editor' );
		$this->assertCount( 4, $this->offered( $this->consent_html() ) );
	}

	public function test_the_renewal_screen_shows_the_current_access_and_no_picker(): void {
		$this->acting_as( 'administrator' );
		$html = $this->consent_html(
			array(
				'presets'       => array(),
				'renewing'      => true,
				'current_label' => 'Read only',
			)
		);
		$this->assertStringContainsString( 'Approving renews it with the same access: Read only.', $html );
		$this->assertStringNotContainsString( 'name="aafm_oauth_preset"', $html );
	}

	public function test_the_consent_page_still_sends_the_same_csp_and_no_inline_script(): void {
		$this->acting_as( 'administrator' );
		$html = $this->consent_html();
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<style', $html );
		$this->assertStringNotContainsString( ' style=', $html );
		$this->assertStringContainsString( '<fieldset class="presets">', $html );
	}

	/**
	 * An Editor holds unfiltered_html on a single site, so the warning shows, but it must not call
	 * the account an administrator.
	 */
	public function test_an_editor_is_not_called_an_administrator(): void {
		$editor = get_userdata( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( aafm_oauth_user_is_high_privilege( $editor ), 'precondition: the predicate still fires for an Editor.' );
		$this->assertFalse( aafm_oauth_user_is_administrator( $editor ) );
		$base = array(
			'client_name'    => 'App',
			'user_login'     => 'someone',
			'site_name'      => 'Example Site',
			'redirect_host'  => 'app.example',
			'action_url'     => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'    => '',
			'hidden_inputs'  => array(),
			'high_privilege' => true,
		);

		ob_start();
		aafm_oauth_render_consent_page( array( 'is_administrator' => false ) + $base );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'This is an administrator account.', $html );
		$this->assertStringContainsString( 'This account has elevated permissions.', $html );
	}

	public function test_an_administrator_keeps_the_administrator_warning(): void {
		$admin = get_userdata( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( aafm_oauth_user_is_administrator( $admin ) );
		$base = array(
			'client_name'    => 'App',
			'user_login'     => 'someone',
			'site_name'      => 'Example Site',
			'redirect_host'  => 'app.example',
			'action_url'     => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'    => '',
			'hidden_inputs'  => array(),
			'high_privilege' => true,
		);

		ob_start();
		aafm_oauth_render_consent_page( array( 'is_administrator' => true ) + $base );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This is an administrator account.', $html );
	}

	public function test_a_view_without_the_key_keeps_the_administrator_wording(): void {
		$base = array(
			'client_name'    => 'App',
			'user_login'     => 'someone',
			'site_name'      => 'Example Site',
			'redirect_host'  => 'app.example',
			'action_url'     => 'https://site.example/?aafm_oauth=authorize',
			'nonce_field'    => '',
			'hidden_inputs'  => array(),
			'high_privilege' => true,
		);

		ob_start();
		aafm_oauth_render_consent_page( $base );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This is an administrator account.', $html );
	}

	public function test_state_comes_back_byte_for_byte(): void {
		$this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->assert_state_comes_back_unchanged( $client, 'https://app.example/cb' );
	}

	/**
	 * WordPress 7.2 parses markup with the HTML API; older versions use the regular expressions.
	 */
	public function test_state_comes_back_byte_for_byte_with_the_older_markup_filter(): void {
		$this->use_legacy_kses();
		$this->acting_as( 'administrator' );
		$client = $this->register_client();
		$this->assert_state_comes_back_unchanged( $client, 'https://app.example/cb' );
	}

	public function test_an_error_sent_to_the_app_carries_the_unchanged_state(): void {
		$this->acting_as( 'administrator' );
		$client = $this->register_client();
		foreach ( $this->awkward_states() as $state ) {
			$out = $this->query_of(
				$this->authorize(
					$this->authorize_query(
						$client,
						'https://app.example/cb',
						array(
							'response_type' => 'token',
							'state'         => $state,
						)
					)
				)['redirect']
			);
			$this->assertSame( 'unsupported_response_type', $out['error'] ?? null );
			$this->assertSame( $state, $out['state'] ?? null );
		}
	}

	public function test_a_state_that_cannot_be_sent_back_is_refused_and_never_rewritten(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		$text   = 'The app sent a sign-in request that this site cannot use. Start again from the app.';
		foreach ( array( "a\nb", "a\0b", "a\x7fb", "\xC3\x28", str_repeat( 's', 4097 ) ) as $state ) {
			foreach ( array( $user, 0 ) as $who ) {
				wp_set_current_user( $who );
				$out = $this->authorize( $this->authorize_query( $client, 'https://app.example/cb', array( 'state' => $state ) ) );
				$this->assertNull( $out['redirect'] );
				$this->assertSame( 400, $out['status'] );
				$this->assertStringContainsString( $text, $out['html'] );
			}
		}
		wp_set_current_user( $user );
		$this->assertSame( 200, $this->authorize( $this->authorize_query( $client, 'https://app.example/cb', array( 'state' => str_repeat( 's', 4096 ) ) ) )['status'] );
		$this->assertSame( '', $this->form_fields( $this->authorize( $this->authorize_query( $client, 'https://app.example/cb', array( 'state' => '' ) ) . '&state[]=x' )['html'] )['state'] );
	}

	public function test_a_login_on_a_subfolder_site_comes_back_to_the_folder_once(): void {
		$client = $this->register_client();
		$query  = $this->authorize_query( $client, 'https://app.example/cb' );
		$home   = static fn(): string => 'https://example.org/blog';
		add_filter( 'pre_option_home', $home );
		$back   = array();
		foreach ( array( '/blog/', '/blog', '/blogger/', '/' ) as $path ) {
			$url           = $this->login_return( $query, $path );
			$back[ $path ] = (string) wp_parse_url( $url, PHP_URL_PATH );
			$this->assertSame( 'https://app.example/cb', $this->query_of( $url )['redirect_uri'] ?? null );
		}
		remove_filter( 'pre_option_home', $home );
		$this->assertSame(
			array(
				'/blog/'    => '/blog/',
				'/blog'     => '/blog/',
				'/blogger/' => '/blog/blogger/',
				'/'         => '/blog/',
			),
			$back
		);
		$this->assertSame( '/', (string) wp_parse_url( $this->login_return( $query ), PHP_URL_PATH ) );
	}

	/**
	 * The policy also governs the redirect after Approve, and it cannot name a bracketed IPv6 host.
	 */
	public function test_the_policy_lets_the_approval_reach_every_loopback_host(): void {
		$policy = static fn( string $uri ): string => aafm_oauth_consent_csp( aafm_oauth_redirect_uri_origin( $uri ) );
		$this->assertStringContainsString( "form-action 'self' http://localhost:54321;", $policy( 'http://localhost:54321/callback' ) );
		$this->assertStringContainsString( "form-action 'self' http://127.0.0.1:54321;", $policy( 'http://127.0.0.1:54321/callback' ) );
		$this->assertStringContainsString( "form-action 'self' http:;", $policy( 'http://[::1]:54321/oauth_callback' ) );
		$this->assertStringContainsString( "form-action 'self' http:;", $policy( 'http://[::1]/oauth_callback' ) );
		$this->assertStringContainsString( "form-action 'self' https://app.example;", $policy( 'https://app.example/[::1]' ) );
	}

	/**
	 * Rows from before the stricter address check stay in the table. Such an address could add a
	 * directive to the policy of the approval page, so it gets a page of its own, also after an approval.
	 */
	public function test_a_stored_address_that_is_no_longer_accepted_gets_a_local_page(): void {
		$user   = $this->acting_as( 'administrator' );
		$bad    = 'https://x;frame-ancestors evil.example/cb';
		$client = str_repeat( 'ab', 16 );
		aafm_oauth_insert_client(
			array(
				'client_id'      => $client,
				'client_name'    => 'Old App',
				'redirect_uris'  => array( $bad, 'https://app.example/cb' ),
				'grant_types'    => array( 'authorization_code' ),
				'response_types' => array( 'code' ),
			)
		);
		foreach ( array( 'first', 'approved' ) as $when ) {
			$out = $this->authorize( $this->authorize_query( $client, $bad ) );
			$this->assertSame( array( null, 400 ), array( $out['redirect'], $out['status'] ), $when );
			$this->assertStringContainsString( 'This app was registered with an address that this site no longer accepts. Remove the app in your AI client, then add it again.', $out['html'] );
			aafm_oauth_record_consent( $user, $client );
		}
		$this->assertStringStartsWith( 'https://app.example/cb?code=', (string) $this->authorize( $this->authorize_query( $client, 'https://app.example/cb' ) )['redirect'], 'Its other address still works.' );
	}

	/**
	 * Accented letters in the path and query are fine. They leave this site percent-encoded, and only the
	 * plain host gets into the policy of the approval page.
	 */
	public function test_an_address_with_accented_letters_signs_in(): void {
		$this->acting_as( 'administrator' );
		$uri    = "https://app.example/caf\u{e9}?x=\u{e9}";
		$client = $this->register_client( $uri );
		$query  = $this->authorize_query( $client, $uri );
		$this->assertSame( $uri, $this->query_of( $this->login_return( $query ) )['redirect_uri'] ?? null );
		$this->assertStringContainsString( "form-action 'self' https://app.example;", aafm_oauth_consent_csp( aafm_oauth_redirect_uri_origin( $uri ) ) );

		$page = $this->authorize( $query );
		$this->assertSame( 200, $page['status'] );
		$denied = (string) $this->submit_form( $page['html'], 'deny' )['redirect'];
		$this->assertStringStartsWith( 'https://app.example/caf%C3%A9?x=%C3%A9&error=access_denied', $denied );
		$this->assertDoesNotMatchRegularExpression( '/[^\x21-\x7E]/', $denied );

		$back = (string) $this->submit_form( $page['html'] )['redirect'];
		$this->assertStringStartsWith( 'https://app.example/caf%C3%A9?x=%C3%A9&code=', $back );
		$this->assertDoesNotMatchRegularExpression( '/[^\x21-\x7E]/', $back );
		$this->assertArrayHasKey( 'access_token', $this->redeem( $client, $back, $uri ) );
	}

	public function test_a_refused_state_leaves_one_row_that_does_not_hold_it(): void {
		$user   = $this->acting_as( 'administrator' );
		$client = $this->register_client();
		aafm_clear_activity_log();
		$this->authorize( $this->authorize_query( $client, 'https://app.example/cb', array( 'state' => "secret\nstate" ) ) );
		$rows = aafm_query_activity( array( 'per_page' => 5 ) );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'oauth:authorize', $rows[0]['ability'] );
		$this->assertSame( 'denied', $rows[0]['status'] );
		$this->assertSame( 'state', $rows[0]['detail'] );
		$this->assertSame( $client, $rows[0]['client_id'] );
		$this->assertSame( $user, (int) $rows[0]['principal_user_id'] );
		$this->assertStringNotContainsString( 'secret', (string) wp_json_encode( $rows ) );

		aafm_clear_activity_log();
		wp_set_current_user( 0 );
		$this->authorize( $this->authorize_query( $client, 'https://app.example/cb', array( 'state' => "a\nb" ) ) );
		$this->assertSame( array(), aafm_query_activity( array( 'per_page' => 5 ) ), 'A visitor who is not signed in cannot fill the log.' );
	}

	/**
	 * The two addresses in the page that moves on to Google's relay, read the way a browser reads them.
	 *
	 * @param string $html Page HTML.
	 * @return array{refresh:string,link:string}
	 */
	private function onward_addresses( string $html ): array {
		$document = new \DOMDocument();
		$document->loadHTML( $html );
		$refresh = '';
		foreach ( $document->getElementsByTagName( 'meta' ) as $meta ) {
			if ( 'refresh' === $meta->getAttribute( 'http-equiv' ) ) {
				$refresh = $meta->getAttribute( 'content' );
			}
		}
		$this->assertStringStartsWith( '0;url=', $refresh );
		$links = $document->getElementsByTagName( 'a' );
		$this->assertCount( 1, $links );
		return array(
			'refresh' => substr( $refresh, 6 ),
			'link'    => $links->item( 0 )->getAttribute( 'href' ),
		);
	}

	/**
	 * Google's callback redirects once more, to another Google address, and Chrome holds that hop
	 * against the form-action of the page the form was on. So the form's answer is a page that moves on.
	 *
	 * @testWith [""]
	 *           ["-sandbox"]
	 *           ["-test"]
	 * @param string $variant Which of Google's three hosts.
	 */
	public function test_googles_relay_gets_a_page_that_moves_on_for_both_answers( string $variant ): void {
		$this->acting_as( 'administrator' );
		$address = "https://oauth-redirect{$variant}.googleusercontent.com/r/user_bound_custom-mcp-1?a=b&copy;=1&amp;d=\u{e9}'";
		$client  = $this->register_client( $address );
		foreach ( array( '', $this->awkward_states()[1] ) as $state ) {
			foreach ( array( 'approve', 'deny' ) as $decision ) {
				$form = $this->authorize( $this->authorize_query( $client, $address, array( 'state' => $state ) ) );
				$this->assertSame( 200, $form['status'], $address );
				$sent = $this->submit_form( $form['html'], $decision );
				$this->assertNull( $sent['redirect'], $address );
				$this->assertSame( 200, $sent['status'] );

				$to = $this->onward_addresses( $sent['html'] );
				$this->assertSame( $to['refresh'], $to['link'] );
				$query    = $this->query_of( $to['refresh'] );
				$answer   = 'approve' === $decision ? array( 'code' => $query['code'] ?? '' ) : array( 'error' => 'access_denied' );
				$expected = add_query_arg( array_map( 'rawurlencode', $answer + array( 'iss' => set_url_scheme( aafm_oauth_issuer(), 'https' ) ) + ( '' === $state ? array() : array( 'state' => $state ) ) ), $address );
				$this->assertNotSame( '', reset( $answer ) );
				$this->assertSame( wp_sanitize_redirect( $expected ), $to['refresh'], 'Byte for byte what the redirect would carry.' );
				$this->assertSame( $state, $query['state'] ?? '' );

				$this->assertSame( 'text/html; charset=utf-8', $sent['headers']['Content-Type'] ?? null );
				$this->assertSame( 'no-store', $sent['headers']['Cache-Control'] ?? null );
				$this->assertSame( 'no-referrer', $sent['headers']['Referrer-Policy'] ?? null );
				$this->assertSame( aafm_oauth_consent_csp(), $sent['headers']['Content-Security-Policy'] ?? null );
				$this->assertStringStartsWith( "default-src 'none';", $sent['headers']['Content-Security-Policy'] );
				$this->assertStringNotContainsString( 'script', $sent['headers']['Content-Security-Policy'] . $sent['html'] );
				aafm_oauth_delete_consent( get_current_user_id(), $client );
			}
		}
	}

	public function test_an_error_after_the_form_reaches_googles_relay_through_the_page(): void {
		$this->acting_as( 'administrator' );
		$address = 'https://oauth-redirect.googleusercontent.com/r/x';
		$client  = $this->register_client( $address );
		$form    = $this->authorize( $this->authorize_query( $client, $address ) );
		$sent    = $this->submit_form( $form['html'], 'approve', array( 'response_type' => 'token' ) );
		$this->assertNull( $sent['redirect'] );
		$this->assertSame( 'unsupported_response_type', $this->query_of( $this->onward_addresses( $sent['html'] )['refresh'] )['error'] ?? null );
	}

	/**
	 * A site's own wp_redirect filter has the same say as over the redirect, and is asked once.
	 */
	public function test_a_redirect_filter_can_rewrite_or_refuse_the_address_of_googles_relay(): void {
		$url = 'https://oauth-redirect.googleusercontent.com/r/x?code=secret-code&state=a';

		$sent = $this->send_to_app( $url );
		$this->assertSame( array( array( $url, 302 ) ), $sent['filter'] );
		$this->assertSame( $url, $this->onward_addresses( $sent['body'] )['refresh'] );

		$sent = $this->send_to_app( $url, "https://proxy.example/?to=a&b=\u{e9}<" );
		$to   = $this->onward_addresses( $sent['body'] );
		$this->assertSame( 'https://proxy.example/?to=a&b=%C3%A9', $to['refresh'], 'Cleaned after the filter.' );
		$this->assertSame( $to['refresh'], $to['link'] );
		$this->assertStringNotContainsString( 'secret-code', (string) wp_json_encode( array( $sent['body'], $sent['headers'] ) ) );

		$sent = $this->send_to_app( $url, '' );
		$this->assertCount( 1, $sent['filter'] );
		$this->assertSame( array( null, array(), '' ), array( $sent['status'], $sent['headers'], $sent['body'] ), 'A refused address sends nothing.' );

		$sent = $this->send_to_app( 'https://app.example/cb?code=1' );
		$this->assertSame( array( array( 'https://app.example/cb?code=1', 302 ) ), $sent['filter'], 'The ordinary redirect asks once too.' );
		$this->assertSame( 302, $sent['status'] );
		$this->assertSame( 'https://app.example/cb?code=1', $sent['headers']['Location'] ?? null );
	}

	/**
	 * No form was sent, so no form-action applies.
	 */
	public function test_an_earlier_approval_still_redirects_to_googles_relay(): void {
		$this->acting_as( 'administrator' );
		$address = 'https://oauth-redirect.googleusercontent.com/r/x';
		$client  = $this->register_client( $address );
		$query   = $this->authorize_query( $client, $address );
		$this->submit_form( $this->authorize( $query )['html'] );
		$this->assertStringStartsWith( $address . '?code=', (string) $this->authorize( $query )['redirect'] );
	}

	/**
	 * Addresses that are not Google's relay keep the redirect and the policy they had.
	 *
	 * @dataProvider provider_other_addresses
	 * @param string $address Redirect address.
	 * @param string $origin  Its origin.
	 */
	public function test_every_other_address_keeps_the_redirect( string $address, string $origin ): void {
		$this->acting_as( 'administrator' );
		$client = $this->register_client( $address );
		foreach ( array( 'approve', 'deny' ) as $decision ) {
			$form = $this->authorize( $this->authorize_query( $client, $address ) );
			$this->assertSame(
				"default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self' {$origin}; base-uri 'none'; frame-ancestors 'none'",
				$form['headers']['Content-Security-Policy'] ?? null
			);
			$sent = $this->submit_form( $form['html'], $decision );
			$this->assertStringStartsWith( $address . ( 'approve' === $decision ? '?code=' : '?error=access_denied' ), (string) $sent['redirect'] );
			$this->assertSame( '', $sent['html'] );
			aafm_oauth_delete_consent( get_current_user_id(), $client );
		}
	}

	/**
	 * An ordinary app and addresses that only look like Google's relay.
	 *
	 * @return array<string,array{string,string}>
	 */
	public function provider_other_addresses(): array {
		return array(
			'ordinary app' => array( 'https://app.example/cb', 'https://app.example' ),
			'suffix'       => array( 'https://oauth-redirect.googleusercontent.com.evil.test/r/x', 'https://oauth-redirect.googleusercontent.com.evil.test' ),
			'prefix'       => array( 'https://evil-oauth-redirect.googleusercontent.com/r/x', 'https://evil-oauth-redirect.googleusercontent.com' ),
			'sibling'      => array( 'https://x.googleusercontent.com/r/x', 'https://x.googleusercontent.com' ),
			'in the path'  => array( 'https://evil.test/oauth-redirect.googleusercontent.com', 'https://evil.test' ),
			'other port'   => array( 'https://oauth-redirect.googleusercontent.com:8443/r/x', 'https://oauth-redirect.googleusercontent.com:8443' ),
		);
	}
}

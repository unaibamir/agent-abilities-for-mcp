<?php
/**
 * Shared base test case.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests;

use WP_UnitTestCase;

/**
 * Base class for all plugin tests. Resets the enabled-abilities option between tests.
 */
abstract class TestCase extends WP_UnitTestCase {

	/**
	 * Whether this class runs under WordPress's legacy kses parser; see use_legacy_kses().
	 *
	 * @var bool
	 */
	protected $legacy_kses = false;

	/**
	 * Inputs to wp_kses() captured under the legacy pin, keyed by a hash of the call; see use_legacy_kses().
	 *
	 * @var array<string,array{0:string,1:mixed,2:mixed}>
	 */
	private $kses_inputs = array();

	/**
	 * True while the parity check runs wp_kses() itself, so it does not capture its own calls.
	 *
	 * @var bool
	 */
	private $kses_comparing = false;

	/**
	 * Inputs that already matched under both parsers in this process.
	 *
	 * @var array<string,bool>
	 */
	private static $kses_compared = array();

	/**
	 * Ignore the adapter's bundled-copy deprecation notice.
	 *
	 * From 0.7.0 the adapter reports every request that runs it as a library instead of as the
	 * standalone plugin, which is how this plugin ships it. The notice fires once, on the first
	 * test that boots the REST server, so the unexpected-deprecation check would blame an
	 * arbitrary test for it.
	 *
	 * @param string $function_name The deprecated function.
	 * @param string $replacement   The replacement, if any.
	 * @param string $version       The version that deprecated it.
	 * @param string $message       Optional message.
	 */
	public function deprecated_function_run( $function_name, $replacement, $version, $message = '' ) {
		if ( 'WP\\MCP\\Core\\McpAdapter' === $function_name ) {
			return;
		}

		parent::deprecated_function_run( $function_name, $replacement, $version, $message );
	}

	/**
	 * Reset plugin state before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		if ( $this->legacy_kses ) {
			$this->use_legacy_kses();
			// The classes that pin the parser for the whole class are the ones that render the admin.
			// Their wp_kses() inputs are checked against the HTML API parser in tear_down().
			if ( function_exists( 'wp_sanitize_html_kses' ) ) {
				add_filter( 'pre_kses', array( $this, 'capture_kses_input' ), -1000, 3 );
			}
		}
		// The wire tests host this plugin's tools on throwaway servers whose ids start with "aafm-";
		// the default-server guards must treat those like the governed server. WP_UnitTestCase
		// restores the hook table after each test, so nothing here leaks.
		add_filter(
			'aafm_server_is_governed',
			static fn( $governed, $id ): bool => (bool) $governed || 0 === strpos( (string) $id, 'aafm-' ),
			10,
			2
		);
		// Switching OAuth on asks api.wordpress.org whether this site reaches outside addresses. No test
		// may do that for real, so the name resolves to an address the fetch refuses; see the
		// OutsideCheck trait for tests that need an answer.
		add_filter( 'aafm_resolve_hostname_to_ip', static fn( $ip, $host ) => 'api.wordpress.org' === $host ? '127.0.0.1' : $ip, 1, 2 );
		// Policy reads are memoised per request; each test is a fresh request. With
		// AAFM_TEST_POLICY_PATH=batched every test runs as an MCP REST request that WordPress has
		// already routed, so policy reads take the batched path; unset, they take the front-end path.
		// The routing itself happens at the end of this method (see there).
		aafm_policy_reset_request_state();
		aafm_oauth_rest_routing_began( false );
		$this->policy_request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- snapshot, restored as it was.
		$this->policy_query_vars  = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ? $GLOBALS['wp']->query_vars : null;
		// The audited registration wrapper logs every permission check and execute to the
		// custom table, so it must exist before any ability is invoked.
		aafm_install_activity_log();
		aafm_clear_activity_log();
		// Same TRUNCATE reason: no change row may survive into the next test.
		aafm_undo_clear();
		aafm_undo_capture_off( true );
		aafm_undo_age_batch( true );
		aafm_undo_enforce_caps( true );
		delete_option( 'aafm_undo_capture_off' );
		delete_option( 'aafm_enabled_abilities' );
		// A schema upgrade that commits mid-test (DDL) can leave its lock row behind for a minute; the lock
		// would then make the next test's aafm_maybe_upgrade_activity_log() skip its upgrade.
		delete_transient( 'aafm_activity_log_upgrade_lock' );
		delete_transient( 'aafm_oauth_upgrade_lock' );
		// The high-risk floor is off-by-default, and a test that finds it already lifted would assert
		// against a security posture no fresh install has. It needs an explicit reset for the same
		// reason the enabled-abilities option above does: aafm_clear_activity_log() issues a TRUNCATE,
		// which MySQL treats as DDL and implicitly commits, so any option a suite writes in its own
		// set_up before calling it escapes the per-test rollback and lands in the next test.
		delete_option( 'aafm_high_risk_abilities_unlocked' );
		// Read-only mode, off-by-default and escaping the rollback the same way for the same
		// TRUNCATE reason. A suite that leaves it on would silently subtract every write ability
		// from the next test's registered set.
		delete_option( 'aafm_read_only_mode' );
		delete_option( 'aafm_notifications' ); // Same reason: the next test would find alerts switched on.
		delete_option( 'aafm_site_brief' ); // Escapes the per-test rollback for the same TRUNCATE reason as the options above.
		delete_option( 'aafm_default_server_mode' ); // Same TRUNCATE escape as the options above.
		delete_option( 'aafm_default_server_auto_noted' );
		// The 1.10.0 access options escape the rollback for the same TRUNCATE reason.
		delete_option( 'aafm_pause_all' );
		delete_option( 'aafm_oauth_connect_roles' );
		delete_option( 'aafm_trusted_proxy' );
		delete_option( 'aafm_oauth_default_preset' );
		// The 1.13.0 backup gate options and its hourly event escape the rollback for the same TRUNCATE
		// reason: a test that turns the gate on and then resets the plugin commits both, and the next
		// test would read a gate that is on and a check that is scheduled.
		foreach ( array( 'aafm_backup_gate', 'aafm_backup_gate_abilities', 'aafm_backup_gate_accept_remote', 'aafm_backup_gate_accept_size', 'aafm_backup_verify' ) as $backup_option ) {
			delete_option( $backup_option );
		}
		wp_clear_scheduled_hook( 'aafm_backup_verify' );
		// Every test runs as an install that has already stamped its OAuth schema. The suite's database
		// is rebuilt each run, so without this the first install of the run would look brand new and be
		// seeded Administrators only (aafm_seed_fresh_install_defaults()). Fresh-install tests drop the row.
		update_option( 'aafm_oauth_schema_version', AAFM_OAUTH_SCHEMA_VERSION );
		aafm_oauth_current_grant( null, true );
		// The registry catalog is memoized per request; tests mutate the
		// aafm_abilities_registry filter set between cases, so start each one with a
		// fresh build (the next registry read rebuilds).
		if ( function_exists( 'aafm_flush_registry_cache' ) ) {
			aafm_flush_registry_cache();
		}
		// The write-outcome log observer is attached in production from the moment
		// includes/write-contract.php loads, at the earliest possible priority. Recorded here,
		// before the detach, so a test can assert the production priority directly instead of
		// trusting that this fixture's own remove_action() call names the right one.
		// Detached here so the existing suites that count activity-log rows keep counting exactly
		// what 1.7.5 wrote; a case that asserts a write_outcome row attaches the observer itself.
		$this->write_outcome_observer_priority = has_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome' );
		remove_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome', PHP_INT_MIN );
		// Routed last: the option writes above log through the write-outcome observer, and the log
		// row reads the trusted-proxy policy option. Routed first, that read would batch the policy
		// rows and register the batch hooks before the test starts, so a test that plants a row with
		// $wpdb or switches to a front-end request would see this fixture's request instead of its own.
		if ( 'batched' === getenv( 'AAFM_TEST_POLICY_PATH' ) ) {
			$_SERVER['REQUEST_URI'] = self::mcp_rest_path();
			$this->route_as_rest_request();
		}
	}

	/**
	 * The write-outcome log observer's priority as production had it attached, captured in
	 * set_up() before this fixture detaches it. False when the observer was not attached
	 * at all.
	 *
	 * @var int|false
	 */
	protected $write_outcome_observer_priority = false;

	/**
	 * Tear down plugin state after each test.
	 *
	 * WP_UnitTestCase does not unregister post types created mid-test, so a throwaway
	 * `aafm_*` CPT registered in one method leaks into the next and breaks tests that
	 * assert its absence. Unregister those and clear the exposed-types option so every
	 * CPT/admin case starts from a clean registry and a clean allowlist.
	 */
	public function tear_down(): void {
		$kses_diffs = $this->kses_parity_diffs();
		foreach ( array_keys( get_post_types() ) as $type ) {
			// aafm_*: this plugin's own throwaway CPT test fixtures. tribe_*: the real TEC post
			// types TecStubStore::aafm_tec_stub_register_post_types() registers for real (so
			// current_user_can()/map_meta_cap() behavior is genuinely exercised). gd_place: the
			// real GeoDirectory post type GeodirStubStore::aafm_geodir_stub_activate() registers
			// the same way - without this, a public CPT registered once (register_post_type()
			// cannot be "unregistered" between PHP-process-wide class/function definitions) leaks
			// into aafm_eligible_post_types() for every later test in the same process, breaking
			// tests that assume no eligible custom post type is registered.
			if ( 0 === strncmp( $type, 'aafm_', 5 ) || 0 === strncmp( $type, 'tribe_', 6 ) || 'gd_place' === $type ) {
				unregister_post_type( $type );
			}
		}
		delete_option( 'aafm_allowed_post_types' );
		// M16: the resolved-client_id store is a process-wide static (see the file header on
		// aafm_oauth_current_client_id()), so a test that resolves an OAuth bearer must not leak
		// that client_id into an unrelated test's activity-log assertions.
		if ( function_exists( 'aafm_oauth_current_client_id' ) ) {
			aafm_oauth_current_client_id( '' );
		}
		if ( null === $this->policy_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->policy_request_uri;
		}
		if ( null !== $this->policy_query_vars && isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof \WP ) {
			$GLOBALS['wp']->query_vars = $this->policy_query_vars;
		}
		aafm_policy_reset_request_state();
		// The abilities registry is process-wide. A fixture left in it shows up as another plugin's
		// tools on every later test that renders or lists them.
		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				if ( 0 === strncmp( $ability->get_name(), 'aafm-test/', 10 ) ) {
					wp_unregister_ability( $ability->get_name() );
				}
			}
		}
		if ( $this->rest_server_swapped ) {
			$GLOBALS['wp_rest_server'] = $this->saved_rest_server;
			$this->rest_server_swapped = false;
		}
		parent::tear_down();
		// Fail only when there is something to report: an assertion on every test would stop
		// failOnRisky from catching a test that asserts nothing.
		if ( array() !== $kses_diffs ) {
			$this->fail( "WordPress 7.2's HTML API kses changes what this markup means; see use_legacy_kses().\n" . implode( "\n", $kses_diffs ) );
		}
	}

	/**
	 * Whether mcp_spy_server() replaced the global REST server, restored in tear_down().
	 *
	 * @var bool
	 */
	private $rest_server_swapped = false;

	/**
	 * The global REST server mcp_spy_server() replaced.
	 *
	 * @var mixed
	 */
	private $saved_rest_server = null;

	/**
	 * A fresh Spy_REST_Server installed as the global server, with rest_api_init fired on it and the
	 * adapter's MCP route registered, so serve_request() runs the real HTTP path. The adapter creates
	 * its servers once per process, so when its own rest_api_init hook is no longer attached the MCP
	 * route is registered from our server's transport context, the way HttpTransport does it.
	 *
	 * @return \Spy_REST_Server
	 */
	protected function mcp_spy_server(): \Spy_REST_Server {
		if ( ! $this->rest_server_swapped ) {
			$this->saved_rest_server   = $GLOBALS['wp_rest_server'] ?? null;
			$this->rest_server_swapped = true;
		}
		$server                    = new \Spy_REST_Server();
		$GLOBALS['wp_rest_server'] = $server;
		do_action( 'rest_api_init', $server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, fired on the test's own server.
		if ( ! isset( $server->get_routes()[ aafm_mcp_rest_route() ] ) ) {
			$mcp = \WP\MCP\Core\McpAdapter::instance()->get_server( 'aafm-server' );
			$this->assertNotNull( $mcp, 'The plugin registers its MCP server with the adapter.' );
			( new \WP\MCP\Transport\HttpTransport( $mcp->create_transport_context() ) )->register_routes();
		}
		return $server;
	}

	/**
	 * REQUEST_URI as set_up() found it, restored in tear_down().
	 *
	 * @var string|null
	 */
	private $policy_request_uri = null;

	/**
	 * WordPress's parsed query vars as set_up() found them, restored in tear_down().
	 *
	 * @var array<string,mixed>|null
	 */
	private $policy_query_vars = null;

	/**
	 * Make this request one WordPress has routed as REST (core's parsed rest_route, the test
	 * rest_api_loaded() applies), so policy reads take the batched path. Routing implies the parse
	 * and REST routing after it, so parse_request is counted and the REST routing flag is set too.
	 *
	 * @return void
	 */
	protected function route_as_rest_request(): void {
		$GLOBALS['wp']->query_vars['rest_route'] = aafm_mcp_rest_route();
		$GLOBALS['wp_actions']['parse_request']  = max( 1, (int) did_action( 'parse_request' ) );
		aafm_oauth_rest_routing_began( true );
		aafm_policy_reset_request_state();
	}

	/**
	 * The same as mcp_spy_server(), with rest_api_init firing while WordPress is running
	 * parse_request, the way core's rest_api_loaded() (a parse_request callback) builds the server
	 * for a REST request.
	 *
	 * @return \Spy_REST_Server
	 */
	protected function mcp_spy_server_inside_parse_request(): \Spy_REST_Server {
		$GLOBALS['wp_current_filter'][] = 'parse_request';
		try {
			return $this->mcp_spy_server();
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}
	}

	/**
	 * Take this request off the MCP route under either suite setting: no parsed rest_route, no
	 * REQUEST_URI, no parse_request counted and no REST routing flag.
	 *
	 * @return void
	 */
	protected function route_off_mcp(): void {
		$this->use_front_end_policy_path();
		unset( $GLOBALS['wp_actions']['parse_request'] );
		aafm_oauth_rest_routing_began( false );
	}

	/**
	 * The MCP endpoint's pretty REST path.
	 *
	 * @return string
	 */
	protected static function mcp_rest_path(): string {
		$segments = array_filter(
			array( trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ), trim( rest_get_url_prefix(), '/' ) ),
			static function ( string $segment ): bool {
				return '' !== $segment;
			}
		);
		return '/' . implode( '/', $segments ) . aafm_mcp_rest_route();
	}

	/**
	 * Run this test on the front-end policy path (no batched read) under either suite setting.
	 * Only a named front-end pin calls it.
	 *
	 * @return void
	 */
	protected function use_front_end_policy_path(): void {
		unset( $_SERVER['REQUEST_URI'], $GLOBALS['wp']->query_vars['rest_route'] );
		aafm_policy_reset_request_state();
	}

	/**
	 * A tool response body without its `undo` key, for the wire tests that pin the rest of a body
	 * exactly. The key itself is pinned in the change history tests.
	 *
	 * @param mixed $body Structured content.
	 * @return mixed
	 */
	protected function without_undo( $body ) {
		if ( is_array( $body ) ) {
			unset( $body['undo'] );
		}
		return $body;
	}

	/**
	 * Whether the activity log table exists for the current blog.
	 *
	 * The WordPress test suite rewrites every plugin `CREATE TABLE` / `DROP TABLE`
	 * to its `TEMPORARY` form so each test gets an isolated, rolled-back table.
	 * `SHOW TABLES` does not list temporary tables, so existence is probed with a
	 * trivial select instead, which sees the temporary table the same way the
	 * plugin's own queries do.
	 *
	 * @return bool
	 */
	protected function activity_log_table_exists(): bool {
		global $wpdb;
		$table      = $wpdb->prefix . 'aafm_activity_log';
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "SELECT 1 FROM {$table} LIMIT 0" );
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		return '' === $error;
	}

	/**
	 * Run the rest of this test under WordPress's legacy kses parser.
	 *
	 * WordPress 7.2 reimplements wp_kses() with the HTML API and turns it on by default. It serializes the
	 * same markup differently: attributes in another order, quote and named entities in text decoded, no
	 * self-closing slash on a void element. A test whose expected string is the legacy serialization
	 * uses this, so it keeps testing this plugin's logic rather than core's serializer. What the HTML API
	 * parser does to this plugin's output is pinned separately (KsesParserParityTest for admin markup,
	 * Wp72KsesBuilderTest for builder pages). Below 7.2 the filter does not exist and this does nothing.
	 * The hook is removed with every other hook at tear-down.
	 *
	 * A class that sets $legacy_kses renders the admin. On 7.2 set_up() also captures every wp_kses()
	 * input such a test produces, and tear_down() filters each one with both parsers and fails the test
	 * when their tokens differ. So those classes still prove the HTML API parser keeps the meaning of the
	 * admin markup they rendered, with its data in it. A test that calls this method itself feeds agent
	 * input that kses is meant to change; Wp72KsesBuilderTest covers what 7.2 does to that.
	 */
	protected function use_legacy_kses(): void {
		add_filter( 'wp_kses_force_legacy_parser', '__return_true', PHP_INT_MAX );
	}

	/**
	 * Remember one wp_kses() input for the parity check in tear_down().
	 *
	 * @param mixed $content   Markup.
	 * @param mixed $allowed   Allowed HTML.
	 * @param mixed $protocols Allowed protocols.
	 * @return mixed The content, unchanged.
	 */
	public function capture_kses_input( $content, $allowed, $protocols ) {
		if ( ! $this->kses_comparing && is_string( $content ) && '' !== $content ) {
			$key                       = md5( serialize( array( $content, $allowed, $protocols ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a dedupe key, never stored.
			$this->kses_inputs[ $key ] = array( $content, $allowed, $protocols );
		}
		return $content;
	}

	/**
	 * Filter each captured input with both kses parsers and list the ones whose tokens differ.
	 *
	 * An input that already matched earlier in this process is skipped, so a markup string the admin
	 * renders in every test costs one comparison.
	 *
	 * @return list<string> The first 200 bytes of each input the two parsers disagree on.
	 */
	private function kses_parity_diffs(): array {
		$diffs                = array();
		$this->kses_comparing = true;
		foreach ( $this->kses_inputs as $key => $row ) {
			if ( isset( self::$kses_compared[ $key ] ) ) {
				continue;
			}
			list( $content, $allowed, $protocols ) = $row;
			$legacy                                = $this->kses_with_parser( $content, $allowed, $protocols, true );
			$modern                                = $this->kses_with_parser( $content, $allowed, $protocols, false );
			if ( $this->kses_tokens( $legacy ) === $this->kses_tokens( $modern ) ) {
				// Only a match is remembered. A differing input is reported by every test that renders it,
				// so a skip or an earlier failure in the first such test cannot lose it.
				self::$kses_compared[ $key ] = true;
			} else {
				$diffs[] = substr( $content, 0, 200 );
			}
		}
		$this->kses_comparing = false;
		$this->kses_inputs    = array();
		return $diffs;
	}

	/**
	 * Run wp_kses() with one parser forced. The force is a closure, so removing it never removes the
	 * class-wide pin of use_legacy_kses().
	 *
	 * @param string $content   Markup.
	 * @param mixed  $allowed   Allowed HTML.
	 * @param mixed  $protocols Allowed protocols.
	 * @param bool   $legacy    Whether to force the legacy parser.
	 * @return string
	 */
	protected function kses_with_parser( string $content, $allowed, $protocols, bool $legacy ): string {
		$force = static fn(): bool => $legacy;
		add_filter( 'wp_kses_force_legacy_parser', $force, PHP_INT_MAX );
		try {
			return wp_kses( $content, $allowed, $protocols );
		} finally {
			remove_filter( 'wp_kses_force_legacy_parser', $force, PHP_INT_MAX );
		}
	}

	/**
	 * Markup as a serialization-free token list: tag names, attribute names with decoded values in
	 * any order, and decoded text.
	 *
	 * @param string $html Markup.
	 * @return list<string>
	 */
	protected function kses_tokens( string $html ): array {
		$processor = new \WP_HTML_Tag_Processor( $html );
		$out       = array();
		$text      = '';
		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#text' === $type ) {
				$text .= $processor->get_modifiable_text();
				continue;
			}
			if ( '' !== trim( $text ) ) {
				$out[] = 'text:' . (string) preg_replace( '/\s+/', ' ', trim( $text ) );
			}
			$text = '';
			if ( '#tag' !== $type ) {
				$out[] = $type . ':' . $processor->get_modifiable_text();
				continue;
			}
			$name = strtolower( (string) $processor->get_tag() );
			if ( $processor->is_tag_closer() ) {
				$out[] = '/' . $name;
				continue;
			}
			$attributes = array();
			foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $attribute ) {
				$value                    = $processor->get_attribute( $attribute );
				$attributes[ $attribute ] = true === $value ? '' : (string) $value;
			}
			ksort( $attributes );
			$out[] = '<' . $name . ' ' . (string) wp_json_encode( $attributes );
			$inner = trim( $processor->get_modifiable_text() );
			if ( '' !== $inner ) {
				$out[] = 'raw:' . (string) preg_replace( '/\s+/', ' ', $inner );
			}
		}
		if ( '' !== trim( $text ) ) {
			$out[] = 'text:' . (string) preg_replace( '/\s+/', ' ', trim( $text ) );
		}
		return $out;
	}

	/**
	 * Create a post whose content is stored exactly as given, the way a builder page saved by a user who
	 * may post unfiltered HTML is stored.
	 *
	 * The factory saves as the current user, and with no user kses filters the content. WordPress 7.2's
	 * kses rewrites markup its legacy parser kept (quote entities in text, attribute order), which would
	 * change a fixture before the test reads it.
	 *
	 * @param array<string,mixed> $args Post fields.
	 * @return int Post ID.
	 */
	protected function create_unfiltered_post( array $args ): int {
		$filtered = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		kses_remove_filters();
		try {
			return (int) self::factory()->post->create( $args );
		} finally {
			if ( $filtered ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Create a user with a single explicit role and switch to it.
	 *
	 * @param string $role WordPress role slug.
	 * @return int User ID.
	 */
	protected function acting_as( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Run a callback inside a simulated Abilities API init action.
	 *
	 * Core's wp_register_ability()/wp_register_ability_category() refuse to run unless
	 * their gated init action is doing_action(); simulate that by pushing the action
	 * name onto $wp_current_filter - the idiom WP core's own ability test trait uses.
	 * We do NOT call do_action() on the core hook directly: that trips the WPCS
	 * NonPrefixedHooknameFound sniff (Phase 1 carried issue).
	 *
	 * @param string   $action   Action name to simulate.
	 * @param callable $callback Callback to invoke while the action is "running".
	 */
	protected function in_action( string $action, callable $callback ): void {
		global $wp_current_filter;
		$wp_current_filter[] = $action;
		$callback();
		array_pop( $wp_current_filter );
	}

	/**
	 * Enable a set of abilities and register them through the Abilities API init action.
	 *
	 * The recurring two-step idiom across the ability suites: write the enabled-abilities
	 * option, then run aafm_register_enabled_abilities() inside a simulated
	 * wp_abilities_api_init action so the enabled slugs actually register.
	 *
	 * @param string[] $slugs Ability slugs to enable and register.
	 */
	protected function register_enabled( array $slugs ): void {
		update_option( 'aafm_enabled_abilities', $slugs );
		$this->in_action( 'wp_abilities_api_init', 'aafm_register_enabled_abilities' );
	}
}

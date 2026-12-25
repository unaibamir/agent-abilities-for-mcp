<?php
/**
 * Tests for the switch that lets apps identify themselves with a web address, the check whether this
 * site reaches outside addresses, and what apps are told about it.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\OAuth;

use AAFM\Tests\Support\AjaxHarness;
use AAFM\Tests\Support\AuthorizeRequests;
use AAFM\Tests\Support\OutsideCheck;
use AAFM\Tests\Support\QueryFaultInjector;
use AAFM\Tests\TestCase;

final class CimdHealthTest extends TestCase {
	use AjaxHarness;
	use AuthorizeRequests;
	use OutsideCheck;

	private const KEY = 'client_id_metadata_document_supported';

	public function set_up(): void {
		parent::set_up();
		update_option( 'aafm_oauth_enabled', '1' );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		delete_option( 'aafm_oauth_dcr_enabled' );
		delete_option( 'aafm_oauth_cimd_health' );
		$this->checks = 0;
		$this->outside();
	}

	public function tear_down(): void {
		$this->reset_ajax_harness();
		parent::tear_down();
	}

	/**
	 * The stored result.
	 *
	 * @return mixed
	 */
	private function stored() {
		return aafm_option_row( 'aafm_oauth_cimd_health' )['value'];
	}

	public function test_the_document_names_it_only_with_oauth_the_switch_and_a_pass(): void {
		foreach ( array( '1', '0' ) as $oauth ) {
			foreach ( array( '1', '0', null ) as $switch ) {
				foreach ( array( true, false, null ) as $passed ) {
					update_option( 'aafm_oauth_enabled', $oauth );
					delete_option( 'aafm_oauth_cimd_enabled' );
					if ( null !== $switch ) {
						update_option( 'aafm_oauth_cimd_enabled', $switch );
					}
					delete_option( 'aafm_oauth_cimd_health' );
					if ( null !== $passed ) {
						$this->checked( $passed );
					}
					$expected = '1' === $oauth && '0' !== $switch && true === $passed;
					$metadata = aafm_oauth_authorization_server_metadata();
					$this->assertSame( $expected, aafm_oauth_cimd_advertised() );
					$this->assertSame( $expected ? true : 'absent', $metadata[ self::KEY ] ?? 'absent' );
					$this->assertSame( $expected, array_key_exists( self::KEY, $metadata ), 'Absent, never false.' );
					$this->assertSame( array( 'none' ), $metadata['token_endpoint_auth_methods_supported'] );
					$this->assertSame( '1' === $oauth, isset( $metadata['registration_endpoint'] ), 'Registration does not depend on it.' );
				}
			}
		}
		$this->assertSame( 0, $this->checks, 'No answer to an app causes a check.' );
	}

	public function test_nothing_else_in_the_two_documents_changes(): void {
		$before = array( aafm_oauth_authorization_server_metadata(), aafm_oauth_protected_resource_metadata() );
		$this->checked();
		$after = array( aafm_oauth_authorization_server_metadata(), aafm_oauth_protected_resource_metadata() );
		$this->assertTrue( $after[0][ self::KEY ] );
		unset( $after[0][ self::KEY ] );
		$this->assertSame( $before, $after );
		$this->assertSame( array( $before[0]['issuer'] ), $before[1]['authorization_servers'] );
	}

	public function test_registration_can_be_off_while_this_is_announced(): void {
		$this->checked();
		update_option( 'aafm_oauth_dcr_enabled', '0' );
		$metadata = aafm_oauth_authorization_server_metadata();
		$this->assertTrue( $metadata[ self::KEY ] );
		$this->assertArrayNotHasKey( 'registration_endpoint', $metadata );
	}

	public function test_a_result_that_cannot_be_read_or_is_no_result_is_not_announced(): void {
		$this->checked();
		$this->assertFalse( QueryFaultInjector::fail_query( array( 'SELECT option_value', 'aafm_oauth_cimd_health' ), 'aafm_oauth_cimd_advertised' ) );
		$this->assertTrue( aafm_oauth_cimd_advertised(), 'The next request reads it again.' );
		foreach ( array( '1', array(), array( 'ok' => '1' ), array( 'ok' => true ) ) as $value ) {
			update_option( 'aafm_oauth_cimd_health', $value );
			$this->assertFalse( aafm_oauth_cimd_advertised(), (string) wp_json_encode( $value ) );
		}
	}

	/**
	 * A host cache that still holds an old result must not decide, in either direction.
	 */
	public function test_an_old_cache_copy_does_not_decide(): void {
		global $wpdb;
		$plant = static function ( $value ): void {
			$all                           = wp_load_alloptions( true );
			$all['aafm_oauth_cimd_health'] = maybe_serialize( $value );
			wp_cache_set( 'alloptions', $all, 'options' );
		};
		$old   = array(
			'ok'      => true,
			'checked' => time(),
			'cause'   => '',
		);

		$this->checked();
		$wpdb->delete( $wpdb->options, array( 'option_name' => 'aafm_oauth_cimd_health' ) );
		$plant( $old );
		$this->assertSame( $old, get_option( 'aafm_oauth_cimd_health' ), 'Precondition: core sees the old copy.' );
		$this->assertFalse( aafm_oauth_cimd_advertised() );

		$this->outside( 503 );
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		$plant( $old );
		$this->assertFalse( aafm_oauth_cimd_advertised() );

		$this->outside();
		$this->assertTrue( aafm_oauth_cimd_run_check() );
		$plant( array( 'ok' => false ) + $old );
		$this->assertTrue( aafm_oauth_cimd_advertised() );
	}

	public function test_a_pass_does_not_run_out(): void {
		$this->checked( true, YEAR_IN_SECONDS );
		$this->assertTrue( aafm_oauth_cimd_advertised() );
	}

	public function test_the_check_stores_what_it_found(): void {
		$this->assertTrue( aafm_oauth_cimd_run_check() );
		$stored = $this->stored();
		$this->assertSame( array( 'ok', 'checked', 'cause' ), array_keys( $stored ) );
		$this->assertTrue( $stored['ok'] );
		$this->assertSame( '', $stored['cause'] );
		$this->assertEqualsWithDelta( time(), $stored['checked'], 5 );

		foreach (
			array(
				'http_503'  => array( 503, 'x' ),
				'http_204'  => array( 204, '' ),
				'redirect'  => array( 302, '' ),
				'empty'     => array( 200, '' ),
				'too_large' => array( 200, str_repeat( 'x', 65537 ) ),
			) as $cause => $answer
		) {
			$this->outside( ...$answer );
			$this->assertFalse( aafm_oauth_cimd_run_check(), $cause );
			$this->assertFalse( $this->stored()['ok'] );
			$this->assertSame( $cause, $this->stored()['cause'] );
			$this->assertFalse( aafm_oauth_cimd_advertised() );
		}
		$this->outside( 200, str_repeat( 'x', 65536 ) );
		$this->assertTrue( aafm_oauth_cimd_run_check(), 'The list is larger than an app\'s document may be.' );
	}

	/**
	 * It runs at every "Check my connection", and once a day while it fails. Nobody changed a setting.
	 */
	public function test_the_check_adds_nothing_to_the_activity_log(): void {
		aafm_install_activity_log();
		add_action( 'aafm_write_completed', 'aafm_activity_log_write_outcome', PHP_INT_MIN, 2 );
		$before = aafm_activity_count();

		aafm_oauth_cimd_run_check();
		$this->outside( 503, 'x' );
		aafm_oauth_cimd_run_check();
		$this->assertSame( $before, aafm_activity_count() );

		aafm_update_option_verified( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertSame( $before + 1, aafm_activity_count(), 'The switch is a setting and stays logged.' );
	}

	public function test_the_request_goes_to_wordpress_org_and_does_not_name_this_site(): void {
		remove_all_filters( 'aafm_media_fetch_pre_fetch_result' );
		$options = array();
		add_filter(
			'aafm_media_fetch_curl_options',
			static function ( array $seen ) use ( &$options ): array {
				$options = $seen;
				return array();
			}
		);
		aafm_oauth_cimd_run_check();
		$this->assertSame( array( 'api.wordpress.org:443:203.0.113.10' ), $options[ CURLOPT_RESOLVE ] );
		$this->assertSame( 5, $options[ CURLOPT_TIMEOUT ] );
		$this->assertSame( ABSPATH . WPINC . '/certificates/ca-bundle.crt', $options[ CURLOPT_CAINFO ] );
		$this->assertStringNotContainsString( (string) wp_parse_url( home_url(), PHP_URL_HOST ), $options[ CURLOPT_USERAGENT ] );
	}

	public function test_a_result_that_cannot_be_saved_does_not_count_as_a_pass(): void {
		global $wpdb;
		aafm_install_activity_log();
		$passed = QueryFaultInjector::fail_query( array( "INSERT INTO `{$wpdb->options}`", 'aafm_oauth_cimd_health' ), 'aafm_oauth_cimd_run_check' );
		$this->assertFalse( $passed );
		$this->assertFalse( aafm_oauth_cimd_advertised() );
		$this->assertCount( 1, aafm_query_activity( array( 'ability' => 'aafm_oauth_cimd_health' ) ) );
	}

	/**
	 * A site that blocks outside requests in wp-config.php.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_site_that_blocks_outside_requests_fails_the_check(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		$this->assertSame( 'blocked_by_site', $this->stored()['cause'] );
		$this->assertSame( 0, $this->checks );
	}

	/**
	 * A site that lets only WordPress.org through cannot read what an app's own server says, so it is not
	 * announced and apps register themselves. An app that sends its address anyway gets the shipped copy.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_site_that_reaches_only_wordpress_org_is_not_announced(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		define( 'WP_ACCESSIBLE_HOSTS', '*.wordpress.org' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		$this->assertSame( 'blocked_by_site', $this->stored()['cause'] );
		$this->assertFalse( aafm_oauth_cimd_advertised() );
		foreach ( array_keys( AAFM_OAUTH_CIMD_KNOWN_IDS ) as $id ) {
			$document = aafm_oauth_cimd_document( $id );
			$this->assertSame( 'copy', $document['source'], $id );
			$this->assertSame( 'blocked_by_site', $document['cause'] );
			delete_transient( 'aafm_oauth_rl_ip_' . md5( 'cimd|' . aafm_source_ip() ) );
		}
		$this->assertWPError( aafm_oauth_cimd_document( 'https://app.example/oauth/client.json' ) );
		$this->assertSame( 0, $this->checks, 'No request was sent.' );
	}

	/**
	 * A host that somebody allowed says nothing about the apps' own servers.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_site_that_also_allows_an_ordinary_host_is_not_announced(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'api.wordpress.org,example.com' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		$this->assertSame( 'blocked_by_site', $this->stored()['cause'] );
		$this->assertFalse( aafm_oauth_cimd_advertised() );
		$this->assertSame( 0, $this->checks, 'No request was sent.' );
	}

	/**
	 * A block that lets every host through is no block.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_block_with_every_host_allowed_passes_the_check(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		define( 'WP_ACCESSIBLE_HOSTS', '*' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		$this->assertTrue( aafm_oauth_cimd_run_check() );
		$this->assertSame( 1, $this->checks );
	}

	public function test_no_check_while_oauth_or_the_switch_is_off(): void {
		update_option( 'aafm_oauth_enabled', '0' );
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		update_option( 'aafm_oauth_enabled', '1' );
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertFalse( aafm_oauth_cimd_run_check() );
		$this->assertSame( 0, $this->checks );
		$this->assertFalse( $this->stored() );
	}

	public function test_the_daily_clean_up_repeats_an_old_a_failed_and_a_missing_check(): void {
		aafm_install_oauth_tables();
		$cases = array(
			'no result yet'        => array( null, 1 ),
			'a fresh pass'         => array( array( true, HOUR_IN_SECONDS ), 0 ),
			'a pass of six days'   => array( array( true, 6 * DAY_IN_SECONDS ), 0 ),
			'a pass of eight days' => array( array( true, 8 * DAY_IN_SECONDS ), 1 ),
			'a fresh failure'      => array( array( false, 0 ), 1 ),
		);
		foreach ( $cases as $label => list( $result, $expected ) ) {
			delete_option( 'aafm_oauth_cimd_health' );
			if ( null !== $result ) {
				$this->checked( ...$result );
			}
			$this->checks = 0;
			aafm_oauth_cleanup();
			$this->assertSame( $expected, $this->checks, $label );
		}

		foreach ( array( 'aafm_oauth_enabled', 'aafm_oauth_cimd_enabled' ) as $option ) {
			delete_option( 'aafm_oauth_cimd_health' );
			update_option( $option, '0' );
			$this->checks = 0;
			aafm_oauth_cleanup();
			$this->assertSame( 0, $this->checks, $option );
			update_option( $option, '1' );
		}
	}

	public function test_turning_oauth_on_in_settings_checks_once(): void {
		$save = function ( array $fields ): bool {
			$this->post_as( 'administrator', $fields );
			return (bool) ( $this->run_handler( 'aafm_ajax_save_settings' )['success'] ?? false );
		};
		update_option( 'aafm_oauth_enabled', '0' );
		$this->assertTrue( $save( array( 'aafm_oauth_enabled' => '1' ) ) );
		$this->assertSame( 1, $this->checks );
		$this->assertTrue( aafm_oauth_cimd_advertised() );
		$this->assertTrue( $save( array( 'aafm_oauth_enabled' => '1' ) ) );
		$this->assertTrue( $save( array() ) );
		$this->assertSame( 1, $this->checks, 'Not on a save that leaves it on, and not when it goes off.' );

		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertTrue( $save( array( 'aafm_oauth_enabled' => '1' ) ) );
		$this->assertSame( 1, $this->checks, 'Not while the switch is off.' );
	}

	/**
	 * The check waits for another server, so everything else must be stored and logged before it.
	 */
	public function test_a_settings_save_checks_after_everything_else_is_stored(): void {
		aafm_install_activity_log();
		update_option( 'aafm_oauth_enabled', '0' );
		$seen = array();
		add_filter(
			'aafm_resolve_hostname_to_ip',
			static function ( $ip ) use ( &$seen ) {
				$seen = array(
					'mode'      => aafm_notifications_settings()['mode'],
					'read_only' => count( aafm_query_activity( array( 'ability' => 'aafm/read-only-mode' ) ) ),
				);
				return $ip;
			},
			5
		);
		$this->post_as(
			'administrator',
			array(
				'aafm_oauth_enabled'    => '1',
				'aafm_read_only_mode'   => '1',
				'aafm_notify_mode'      => 'digest',
				'aafm_notify_email'     => 'owner@example.com',
				'aafm_notify_risky_run' => '1',
			)
		);
		$json = $this->run_handler( 'aafm_ajax_save_settings' );
		$this->assertTrue( $json['success'], (string) wp_json_encode( $json ) );
		$this->assertSame(
			array(
				'mode'      => 'digest',
				'read_only' => 1,
			),
			$seen
		);
	}

	public function test_turning_oauth_on_in_the_wizard_checks_once(): void {
		update_option( 'aafm_oauth_enabled', '0' );
		foreach ( array( '1', '1', '' ) as $enabled ) {
			$this->post_as( 'administrator', array( 'enabled' => $enabled ) );
			$this->assertTrue( $this->run_handler( 'aafm_ajax_quickconnect_oauth' )['success'] );
			$this->assertSame( 1, $this->checks );
		}
	}

	/**
	 * Run a piece of code that ends in exit up to its status line. The headers of the test process
	 * are already sent, so PHP's complaint about that is dropped.
	 *
	 * @param callable $callback Code.
	 * @return int Status.
	 * @throws \RuntimeException When the code itself throws one.
	 */
	private function status_of( callable $callback ): int {
		$stop   = new \RuntimeException( 'aafm_test_stop' );
		$status = 0;
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$status, $stop ) {
				$status = (int) $code;
				throw $stop;
			},
			1,
			2
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- see the docblock.
		set_error_handler( static fn( $errno, $errstr ) => false !== strpos( $errstr, 'Cannot modify header information' ), E_WARNING );
		try {
			$callback();
		} catch ( \RuntimeException $e ) {
			if ( $e !== $stop ) {
				throw $e;
			}
		} finally {
			restore_error_handler();
			remove_all_filters( 'status_header' );
		}
		return $status;
	}

	/**
	 * Cache plugins that ignore no-store are told not to keep the document.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_root_documents_ask_page_caches_to_stay_out(): void {
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['REQUEST_URI'] = '/some-page/';
		aafm_oauth_maybe_serve_well_known();
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ), 'Other pages stay cacheable.' );
		$_SERVER['REQUEST_URI'] = '/.well-known/oauth-authorization-server';
		$this->assertSame( 200, $this->status_of( 'aafm_oauth_maybe_serve_well_known' ) );
		$this->assertTrue( constant( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * The same for the copies under the REST API.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_rest_copies_ask_page_caches_to_stay_out(): void {
		$_SERVER['HTTPS']          = 'on';
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- core REST server, rebuilt on next use.
		rest_get_server();
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/agent-abilities-for-mcp/oauth/authorization-server' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( constant( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * The same for the approval page.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_approval_page_asks_page_caches_to_stay_out(): void {
		aafm_oauth_handle_authorize();
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->acting_as( 'administrator' );
		$this->assertSame( 400, $this->authorize( '' )['status'] );
		$this->assertTrue( constant( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * A constant a cache plugin or the owner set already is left alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_constant_that_exists_is_left_alone(): void {
		define( 'DONOTCACHEPAGE', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name cache plugins read.
		aafm_oauth_no_page_cache();
		$this->assertFalse( constant( 'DONOTCACHEPAGE' ) );
	}

	/**
	 * Save the card with the switch, as an administrator.
	 *
	 * @param array<string,mixed> $fields POST fields over the stored values.
	 * @return array<string,mixed>
	 */
	private function save_card( array $fields ): array {
		$this->post_as(
			'administrator',
			$fields + array(
				'aafm_oauth_access_ttl'  => '3600',
				'aafm_oauth_refresh_ttl' => '2592000',
				'aafm_oauth_dcr_enabled' => '1',
			)
		);
		return $this->run_handler( 'aafm_ajax_save_oauth_lifetimes' );
	}

	/**
	 * Details of the log rows about the switch, oldest first.
	 *
	 * @return list<string>
	 */
	private function switch_rows(): array {
		return array_reverse( array_column( aafm_query_activity( array( 'ability' => 'aafm/oauth-cimd' ) ), 'detail' ) );
	}

	public function test_the_switch_is_stored_as_one_or_zero_and_logged(): void {
		$json = $this->save_card( array( 'aafm_oauth_cimd_enabled' => '0' ) );
		$this->assertTrue( $json['success'] );
		$this->assertFalse( $json['data']['cimd'] );
		$this->assertSame( '', $json['data']['cimd_status'] );
		$this->assertSame( '0', aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
		$this->assertFalse( aafm_oauth_cimd_enabled() );
		$this->assertSame( 0, $this->checks );

		$json = $this->save_card( array( 'aafm_oauth_cimd_enabled' => '1' ) );
		$this->assertTrue( $json['data']['cimd'] );
		$this->assertStringStartsWith( 'This site tells apps that they can use a web address. Last checked ', $json['data']['cimd_status'] );
		$this->assertSame( '1', aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
		$this->assertSame( 1, $this->checks );
		$this->assertCount( 2, $this->switch_rows() );
		$this->assertStringEndsWith( 'off', $this->switch_rows()[0] );
		$this->assertStringEndsWith( 'on', $this->switch_rows()[1] );

		$this->save_card( array( 'aafm_oauth_cimd_enabled' => '1' ) );
		$this->assertSame( 1, $this->checks, 'An unchanged switch checks nothing.' );
		$this->assertCount( 2, $this->switch_rows() );
	}

	public function test_turning_the_switch_on_while_oauth_is_off_checks_nothing(): void {
		update_option( 'aafm_oauth_enabled', '0' );
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertTrue( $this->save_card( array( 'aafm_oauth_cimd_enabled' => '1' ) )['success'] );
		$this->assertTrue( aafm_oauth_cimd_enabled() );
		$this->assertSame( 0, $this->checks );
	}

	public function test_a_save_without_the_field_leaves_the_switch_alone_and_a_bad_value_is_refused(): void {
		foreach ( array( '0', '1' ) as $stored ) {
			update_option( 'aafm_oauth_cimd_enabled', $stored );
			$this->assertTrue( $this->save_card( array() )['success'] );
			$this->assertSame( $stored, aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
			foreach ( array( '', '2', 'on', array( '0' ) ) as $bad ) {
				$this->assertFalse( $this->save_card( array( 'aafm_oauth_cimd_enabled' => $bad ) )['success'] );
			}
			$this->assertSame( $stored, aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
		}
	}

	public function test_off_is_written_first_and_on_last(): void {
		$fail = array( 'INSERT INTO', 'aafm_oauth_access_ttl' );
		delete_option( 'aafm_oauth_access_ttl' );
		$save = fn( string $on ) => fn() => $this->save_card(
			array(
				'aafm_oauth_access_ttl'   => '1800',
				'aafm_oauth_cimd_enabled' => $on,
			)
		);
		$this->assertFalse( QueryFaultInjector::fail_query( $fail, $save( '0' ) )['success'] );
		$this->assertSame( '0', aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
		$this->assertFalse( QueryFaultInjector::fail_query( $fail, $save( '1' ) )['success'] );
		$this->assertSame( '0', aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
	}

	public function test_a_switch_that_cannot_be_saved_is_reported(): void {
		global $wpdb;
		foreach ( array( '1', '0' ) as $stored ) {
			update_option( 'aafm_oauth_cimd_enabled', $stored );
			$json = QueryFaultInjector::fail_query(
				array( "UPDATE `{$wpdb->options}`", 'aafm_oauth_cimd_enabled' ),
				fn() => $this->save_card( array( 'aafm_oauth_cimd_enabled' => '1' === $stored ? '0' : '1' ) )
			);
			$this->assertFalse( $json['success'] );
			$this->assertStringContainsString( 'Let apps identify themselves with a web address', $json['data']['message'] );
			$this->assertSame( $stored, aafm_option_row( 'aafm_oauth_cimd_enabled' )['value'] );
		}
		$this->assertSame( array(), $this->switch_rows() );
		$this->assertSame( 0, $this->checks );
	}

	public function test_the_status_line_says_what_apps_receive(): void {
		$line = static fn(): string => aafm_connection_lifetimes_data()['cimd_status'];
		$this->assertSame( 'Not checked yet. Choose Check my connection to test it.', $line() );
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), time() - HOUR_IN_SECONDS );
		$this->checked( true, HOUR_IN_SECONDS );
		$this->assertSame( "This site tells apps that they can use a web address. Last checked $when.", $line() );
		$this->checked( false, HOUR_IN_SECONDS );
		$this->assertSame( "This site does not tell apps that they can use a web address, because it could not reach an outside address when it last checked, $when. Choose Check my connection to test again.", $line() );
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->assertSame( '', $line() );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		update_option( 'aafm_oauth_enabled', '0' );
		$this->assertSame( '', $line() );
	}

	public function test_reset_forgets_the_switch_and_the_result_but_not_the_markers(): void {
		aafm_install_activity_log();
		aafm_install_oauth_tables();
		$markers = array( 'aafm_oauth_cimd_default_migrated', 'aafm_oauth_cimd_default_touched' );
		foreach ( $markers as $marker ) {
			update_option( $marker, '1' );
		}
		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$this->checked();
		aafm_reset_plugin();
		$this->assertFalse( aafm_option_row( 'aafm_oauth_cimd_enabled' )['found'] );
		$this->assertFalse( aafm_option_row( 'aafm_oauth_cimd_health' )['found'] );
		$this->assertTrue( aafm_oauth_cimd_enabled(), 'A missing row means on.' );
		foreach ( $markers as $marker ) {
			$this->assertTrue( aafm_option_row( $marker )['found'], $marker );
		}
	}
}

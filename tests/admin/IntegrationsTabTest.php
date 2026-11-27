<?php
/**
 * Wave 4: the Integrations admin tab shell - registered in the tab nav, renders one
 * card per integration with a detected status and the security disclaimer header,
 * reuses the shared design system, and ships zero Dashicons.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;

final class IntegrationsTabTest extends TestCase {

	/**
	 * Expected markup is the legacy kses serialization; see TestCase::use_legacy_kses().
	 *
	 * @var bool
	 */
	protected $legacy_kses = true;

	public function test_tab_is_registered(): void {
		$this->assertArrayHasKey( 'integrations', aafm_admin_tabs() );
	}

	public function test_tab_renders_the_cards_and_the_disclaimer(): void {
		$this->acting_as( 'administrator' );
		// The SEO slices' stubs define WPSEO_VERSION / a RankMath class / an aioseo() function
		// process-wide (none can be undefined), so once those suites run real SEO detection reports
		// active. Pin each per-plugin seam off - the same seam production detection passes through -
		// so the "Not installed" state is deterministic here.
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		// WooProductsTest defines a WooCommerce marker class process-wide (a class cannot be
		// undefined), so once that suite has run real WC detection reports active. Pin the
		// aafm_woocommerce_active seam off - the same seam production detection passes through - so
		// each pinned card's status stays deterministic regardless of test order.
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );

		// Derive the status pill each pinned-off card should render from the real on-disk probe,
		// under the same forced-inactive seams the render passes through - never hardcode
		// "Not installed". This WP test install shares the developer's wp-content, so a host plugin
		// file (e.g. wordpress-seo/wp-seo.php) can be physically present but inactive; that is the
		// CORRECT "installed_inactive" → "Inactive" state. Asserting "Not installed" unconditionally
		// would assert a false premise about this box (it would only hold on a clean install with no
		// host plugin files), not a bug in the tab. Compute the expectation while the seams are
		// still active so it matches what the render observes.
		$expected_pills = array();
		foreach ( array( 'yoast', 'rankmath', 'aioseo', 'woocommerce' ) as $slug ) {
			$status = aafm_integration_status( $slug );
			$this->assertNotSame( 'active', $status, "Forcing {$slug} inactive must defeat any leaked detection stub." );
			$expected_pills[ 'not_installed' === $status ? 'Not installed' : 'Inactive' ] = true;
		}

		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
		remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );

		// One card per integration, reusing the shared component class.
		$this->assertStringContainsString( 'aafm-card', $html );
		foreach ( array( 'Yoast SEO', 'Rank Math', 'All in One SEO', 'ACF', 'WooCommerce' ) as $name ) {
			$this->assertStringContainsString( $name, $html );
		}
		// The security disclaimer appears in the header.
		$this->assertStringContainsString( 'aafm-integrations-disclaimer', $html );
		// Detected status: each pinned-off card renders the status pill the box actually warrants
		// ("Not installed" on a clean install, "Inactive" where the host file is present-but-off).
		foreach ( array_keys( $expected_pills ) as $pill_label ) {
			$this->assertStringContainsString( $pill_label, $html );
		}
		// Zero Dashicons (inline SVG only - the project icon rule).
		$this->assertStringNotContainsString( 'dashicons', $html );
	}

	public function test_inactive_card_shows_the_manifest_count(): void {
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
		remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );

		// The inactive WooCommerce card shows its manifest count so the operator sees what
		// activating the plugin would unlock (27 read + 23 write + 2 destructive of 52). The
		// breakdown is built the same way the renderer builds it (aafm_integration_count_breakdown())
		// rather than a hardcoded "read, write" string, so this stays correct if a destructive
		// ability is ever added to or removed from another integration's manifest.
		$wc = aafm_integration_manifest()['woocommerce'];
		$this->assertStringContainsString( 'aafm-integration-count', $html );
		// An inactive card counts what is saved for it, not what is usable (always 0 there), and
		// carries no .aafm-enabled-num span, so the live save patch cannot overwrite that count.
		$this->assertStringContainsString(
			sprintf(
				'0 saved / %1$d · %2$s',
				$wc['total'],
				aafm_integration_count_breakdown( $wc )
			),
			$html
		);
	}

	/**
	 * Regression guard for the count-header math bug: the header string only interpolated read
	 * and write, so a card with any destructive ability (WooCommerce has two - trashing and
	 * deleting an order) showed "27 read, 23 write" next to a total of 52, silently dropping the
	 * two destructive rows rather than accounting for them. This asserts the arithmetic
	 * independently of aafm_integration_count_breakdown() (so a bug reintroduced inside that
	 * helper itself would still be caught here) and that the word "destructive" actually reaches
	 * the rendered card when the count is non-zero.
	 */
	public function test_woocommerce_card_count_accounts_for_destructive_abilities(): void {
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
		remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );

		$wc = aafm_integration_manifest()['woocommerce'];
		$this->assertGreaterThan( 0, $wc['destructive'], 'This test needs WooCommerce to carry at least one destructive ability to be meaningful.' );
		$this->assertSame( $wc['total'], $wc['read'] + $wc['write'] + $wc['destructive'], 'The manifest tallies must sum to the total.' );

		$wc_open = strpos( $html, 'aafm-integration-woocommerce' );
		$this->assertNotFalse( $wc_open, 'The WooCommerce card should render.' );
		$summary_open  = strpos( $html, '<summary class="aafm-card-head', $wc_open );
		$summary_close = strpos( $html, '</summary>', (int) $summary_open );
		$summary       = substr( $html, (int) $summary_open, (int) $summary_close - (int) $summary_open );

		$this->assertStringContainsString(
			sprintf( '%1$d read, %2$d write, %3$d destructive', $wc['read'], $wc['write'], $wc['destructive'] ),
			$summary,
			'The destructive count must be visible in the card header, not silently dropped from the breakdown.'
		);
	}

	/**
	 * EV-L2: an active Avada or WPBakery card says whether the add-on its add-on tools need is active.
	 */
	public function test_builder_cards_name_their_add_on_state(): void {
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_integration_active_avada', '__return_true' );
		add_filter( 'aafm_integration_active_wpbakery', '__return_true' );
		$render = static function (): string {
			ob_start();
			aafm_render_integrations_tab();
			return (string) ob_get_clean();
		};
		$off    = $render();
		add_filter( 'aafm_templatera_active', '__return_true' );
		add_filter( 'aafm_avada_core_active', '__return_true' );
		$on = $render();
		remove_all_filters( 'aafm_templatera_active' );
		remove_all_filters( 'aafm_avada_core_active' );
		remove_filter( 'aafm_integration_active_avada', '__return_true' );
		remove_filter( 'aafm_integration_active_wpbakery', '__return_true' );
		$this->assertStringContainsString( 'Avada Core: not active. The Avada Slider settings tool needs it.', $off );
		$this->assertStringContainsString( 'Templatera: not active. Templatera templates and references need it.', $off );
		$this->assertStringContainsString( 'Avada Core: active.', $on );
		$this->assertStringContainsString( 'Templatera: active.', $on );
	}

	public function test_active_card_shows_the_real_enabled_count(): void {
		// Regression guard for the count header bug: the enabled tally was hardcoded to the literal
		// 0, so an ACTIVE integration with abilities switched on still read "0 / N". Force WooCommerce
		// active (the same seam production detection passes through), enable a known subset of its
		// abilities, and assert the WooCommerce card header reports that real count - not "0 /".
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		// Flush so the live registry rebuilds WITH the WooCommerce rows: aafm_get_enabled_abilities()
		// only honors enabled names that still exist in the live registry, so the WC abilities must be
		// registered for the enabled subset to count.
		aafm_flush_registry_cache();

		// Enable a known subset of WooCommerce's abilities, derived from the manifest so the test is
		// robust to the catalog growing. Three is enough to prove a NON-ZERO count distinct from total.
		$wc             = aafm_integration_manifest()['woocommerce'];
		$wc_names       = array_column( aafm_integration_ability_manifest()['woocommerce'], 'name' );
		$enabled_subset = array_slice( $wc_names, 0, 3 );
		$this->assertCount( 3, $enabled_subset, 'WooCommerce should expose at least three abilities to enable.' );
		update_option( 'aafm_enabled_abilities', $enabled_subset );

		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		aafm_flush_registry_cache();

		// Slice the WooCommerce card's own <summary> so the assertion can't match another card's count.
		$wc_open = strpos( $html, 'aafm-integration-woocommerce' );
		$this->assertNotFalse( $wc_open, 'The WooCommerce card should render.' );
		$summary_open  = strpos( $html, '<summary class="aafm-card-head', $wc_open );
		$summary_close = strpos( $html, '</summary>', (int) $summary_open );
		$summary       = substr( $html, (int) $summary_open, (int) $summary_close - (int) $summary_open );

		// The header reports the REAL enabled count (3), the total, and the read/write/destructive
		// breakdown - the exact format the fix produces. n is 3 (> 0), proving the count is
		// computed, not the literal 0. The figure is wrapped in its own span so admin.js can
		// patch it after a save (see the Integrations card staleness fix).
		$this->assertStringContainsString(
			sprintf(
				'<span class="aafm-enabled-num">3</span> / %1$d · %2$s',
				$wc['total'],
				aafm_integration_count_breakdown( $wc )
			),
			$summary
		);
		// And it must NOT have regressed to the hardcoded "0 / <total>".
		$this->assertStringNotContainsString(
			sprintf(
				'<span class="aafm-enabled-num">0</span> / %1$d · %2$s',
				$wc['total'],
				aafm_integration_count_breakdown( $wc )
			),
			$summary
		);
	}

	public function test_inactive_card_still_renders_its_ability_rows_disabled(): void {
		// The whole point of the descriptor: an inactive host shows every ability it WOULD expose,
		// fully readable but disabled, so the operator can see what activating the plugin unlocks.
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
		remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );

		// A known WooCommerce ability label and value render even though the host is inactive.
		$this->assertStringContainsString( 'List WooCommerce products', $html );
		$this->assertStringContainsString( 'value="aafm/wc-list-products"', $html );
		// The inactive rows carry the disabled attribute (so they never submit) and aria-disabled.
		$this->assertStringContainsString( 'disabled', $html );
		$this->assertStringContainsString( 'aria-disabled="true"', $html );
		// The old empty-state copy is gone for good - there is always a list now.
		$this->assertStringNotContainsString( 'No abilities are available for this integration yet.', $html );
	}

	public function test_status_helper_reports_not_installed_when_host_files_absent(): void {
		// not_installed is the file-driven branch: with the host inactive AND no candidate host file
		// under WP_PLUGIN_DIR, the helper reports not_installed. Force each active seam off - the same
		// seam production detection passes through - so a leaked in-process stub can never flip
		// detection back to 'active' and mask this branch: the SEO slices define WPSEO_VERSION etc.
		// process-wide and WooProductsTest defines a WC marker class, and neither can be undefined.
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );

		// The expected status is derived from the real on-disk probe, never hardcoded: this WP test
		// install shares the developer's wp-content, so it can physically carry an INACTIVE copy of a
		// host plugin (e.g. wordpress-seo/wp-seo.php is present here). When the file is present,
		// installed_inactive is the CORRECT answer - hardcoding not_installed there would assert a
		// false premise about the environment, not a bug in the helper.
		foreach ( array( 'woocommerce', 'yoast' ) as $slug ) {
			$present = false;
			foreach ( aafm_integration_cards()[ $slug ]['plugins'] as $file ) {
				if ( aafm_integration_plugin_file_exists( $file ) ) {
					$present = true;
					break;
				}
			}
			$status = aafm_integration_status( $slug );
			// With the active seam forced off the status is file-driven, never 'active' - this is the
			// leaked-stub regression this test guards against.
			$this->assertNotSame( 'active', $status, "Forcing {$slug} inactive must defeat any leaked detection stub." );
			$this->assertSame(
				$present ? 'installed_inactive' : 'not_installed',
				$status,
				"The {$slug} status must follow on-disk host-file presence when the host is inactive."
			);
		}

		// Anchor the not_installed branch deterministically, independent of which host plugins happen
		// to be physically installed: an unknown slug has no candidate host files, the degenerate case
		// of "all candidate files absent", so it must always report not_installed.
		$this->assertSame( 'not_installed', aafm_integration_status( 'aafm-no-such-integration' ) );

		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );
	}

	public function test_status_helper_reports_installed_inactive_when_file_present_but_class_absent(): void {
		// installed_inactive is the middle state: a candidate host plugin FILE is present under
		// WP_PLUGIN_DIR but the plugin is not active (its class/function is absent). Rather than
		// lean on whatever happens to live in the test WP install, create the ACF host file as a
		// throwaway fixture so this passes in a clean WordPress and cleans up after itself.
		//
		// The AcfTest fixture defines a get_field stub process-wide (a defined function cannot be
		// undefined), so once that suite has run, real ACF detection reports active and the status
		// helper would say 'active'. Pin the aafm_acf_active seam off - the same seam production
		// detection passes through - so the status falls through to the file-present probe, keeping
		// this status deterministic regardless of test order.
		add_filter( 'aafm_acf_active', '__return_false', 99 );

		// The first candidate host file for the ACF card, e.g. advanced-custom-fields/acf.php.
		$plugin_file = aafm_integration_cards()['acf']['plugins'][0];
		$fixture     = WP_PLUGIN_DIR . '/' . $plugin_file;
		$dir         = dirname( $fixture );
		$created_dir = ! is_dir( $dir );
		if ( $created_dir ) {
			wp_mkdir_p( $dir );
		}
		$pre_existing = file_exists( $fixture );
		if ( ! $pre_existing ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- writing a throwaway local fixture under WP_PLUGIN_DIR, not a remote resource; WP_Filesystem is unavailable in the test harness.
			file_put_contents( $fixture, "<?php\n/* Plugin Name: ACF test fixture */\n" );
		}

		try {
			$this->assertSame( 'installed_inactive', aafm_integration_status( 'acf' ) );
		} finally {
			// Remove only what this test created - never delete a file the install already shipped.
			if ( ! $pre_existing && file_exists( $fixture ) ) {
				wp_delete_file( $fixture );
			}
			if ( $created_dir && is_dir( $dir ) ) {
				rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing the throwaway fixture directory this test created; WP_Filesystem is unavailable in the test harness.
			}
			remove_filter( 'aafm_acf_active', '__return_false', 99 );
		}
	}

	public function test_status_helper_reports_active_when_forced_on(): void {
		add_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		$this->assertSame( 'active', aafm_integration_status( 'woocommerce' ) );
		remove_filter( 'aafm_integration_active_woocommerce', '__return_true' );
	}

	/**
	 * Event Tickets abilities require TEC active too (they're gated
	 * on a parent event), but the card reported a bare 'active' from Event Tickets alone - the
	 * operator could enable abilities that would never actually register. The card must report a
	 * distinct status instead of claiming a readiness the runtime registration gate doesn't grant,
	 * and its checkboxes must render disabled ($disabled derives directly from status !== 'active').
	 */
	public function test_event_tickets_reports_missing_dependency_without_tec(): void {
		// Force TEC off explicitly rather than assuming it's off by default: once any
		// earlier test in this process stubs Tribe__Events__Main, class_exists() (and so
		// aafm_tec_active()) stays true for the rest of the run - classes can't be
		// undefined. The filter override is the only way to get a genuine "TEC absent"
		// read in a shared process, matching the sibling test's symmetric "force it on".
		add_filter( 'aafm_integration_active_tec', '__return_false' );
		add_filter( 'aafm_integration_active_event_tickets', '__return_true' );
		$this->assertSame( 'missing_dependency', aafm_integration_status( 'event_tickets' ) );

		$note = aafm_integration_status_note( 'event_tickets', 'missing_dependency' );
		$this->assertStringContainsString( 'The Events Calendar', $note );

		remove_filter( 'aafm_integration_active_event_tickets', '__return_true' );
		remove_filter( 'aafm_integration_active_tec', '__return_false' );
	}

	public function test_event_tickets_reports_active_with_tec_also_active(): void {
		add_filter( 'aafm_integration_active_event_tickets', '__return_true' );
		add_filter( 'aafm_integration_active_tec', '__return_true' );
		$this->assertSame( 'active', aafm_integration_status( 'event_tickets' ) );
		remove_filter( 'aafm_integration_active_tec', '__return_true' );
		remove_filter( 'aafm_integration_active_event_tickets', '__return_true' );
	}

	public function test_each_card_is_a_collapsed_details_accordion(): void {
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		aafm_flush_registry_cache();
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		aafm_flush_registry_cache();

		// Each integration card is a native <details> accordion that keeps the card classes, and
		// every accordion starts collapsed (no open attribute on the integration <details>).
		$this->assertStringContainsString( '<details class="aafm-card aafm-integration-card', $html );
		$this->assertStringNotContainsString( '<details class="aafm-card aafm-integration-card aafm-integration-woocommerce" open', $html );

		// The summary doubles as the card head: title, status pill, and the count all live in it.
		// Slice the WooCommerce card's <details> and check its own <summary>.
		$wc_open = strpos( $html, 'aafm-integration-woocommerce' );
		$this->assertNotFalse( $wc_open, 'The WooCommerce card should render.' );
		$summary_open = strpos( $html, '<summary class="aafm-card-head', $wc_open );
		$this->assertNotFalse( $summary_open, 'The card head must be a <summary>.' );
		$summary_close = strpos( $html, '</summary>', $summary_open );
		$summary       = substr( $html, $summary_open, $summary_close - $summary_open );
		$this->assertStringContainsString( 'WooCommerce', $summary );
		$this->assertStringContainsString( 'aafm-pill', $summary );
		$this->assertStringContainsString( 'aafm-integration-count', $summary );

		// The status note is re-enabled and renders in the accordion content.
		$this->assertStringContainsString( 'aafm-integration-note', $html );

		// The inner "Abilities X/Y" sub-collapsible is gone - the section accordion replaces it.
		$this->assertStringNotContainsString( 'aafm-abilities-details', $html );
	}

	public function test_each_card_renders_a_search_and_risk_filter(): void {
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );
		add_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_woocommerce_active', '__return_false', 99 );
		remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
		remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
		remove_filter( 'aafm_yoast_active', '__return_false', 99 );

		// Each card carries a per-card filter: a search input plus the All / Read Only / Write group.
		// There are fourteen integration cards (1.7.4 adds Slim SEO, The Events Calendar, Event
		// Tickets, Avada, and GeoDirectory; 1.12.0 adds WPBakery; 1.13.0 adds Page cache, Redirects
		// and Backups), so each control appears fourteen times.
		$this->assertSame( 14, substr_count( $html, 'aafm-integration-filter' ) );
		$this->assertStringContainsString( 'type="search"', $html );
		$this->assertStringContainsString( 'data-filter-risk="all"', $html );
		$this->assertStringContainsString( 'data-filter-risk="read"', $html );
		$this->assertStringContainsString( 'data-filter-risk="write"', $html );
		// Rows carry the data-risk hook the filter matches against.
		$this->assertStringContainsString( 'data-risk=', $html );
	}

	/**
	 * WS-B: a WooCommerce site running below the abilities' required version floor is genuinely
	 * active as a WP plugin - it must NOT get the generic "Not installed"/"Inactive" copy, but a
	 * specific "requires WooCommerce X.Y+" reason naming the version actually detected.
	 */
	public function test_woocommerce_card_shows_below_floor_reason(): void {
		$this->acting_as( 'administrator' );
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- class-only marker stub for the floor test, never shipped.
		}
		add_filter(
			'aafm_woocommerce_version',
			static function () {
				return '9.0.1';
			}
		);
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );

		try {
			$this->assertSame( 'below_floor', aafm_integration_status( 'woocommerce' ) );

			ob_start();
			aafm_render_integrations_tab();
			$html = (string) ob_get_clean();

			$this->assertStringContainsString( 'Update required', $html );
			$this->assertStringContainsString( 'WooCommerce', $html );
			$this->assertStringContainsString( AAFM_WOOCOMMERCE_MIN_VERSION, $html );
			$this->assertStringContainsString( '9.0.1', $html );
		} finally {
			remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
			remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
			remove_filter( 'aafm_yoast_active', '__return_false', 99 );
			remove_all_filters( 'aafm_woocommerce_version' );
		}
	}

	/**
	 * The below-floor status note hardcoded WooCommerce's own
	 * constant and version-reader function for EVERY integration, so a TEC site below its real
	 * floor was told to install a WooCommerce version it likely already had. Must resolve the
	 * minimum and installed version from TEC's own pair instead.
	 */
	public function test_tec_card_shows_its_own_below_floor_reason_not_woocommerces(): void {
		$this->acting_as( 'administrator' );
		aafm_tec_stub_define_globals();
		add_filter(
			'aafm_tec_version',
			static function () {
				return '6.0.0';
			}
		);
		add_filter( 'aafm_yoast_active', '__return_false', 99 );
		add_filter( 'aafm_rankmath_active', '__return_false', 99 );
		add_filter( 'aafm_aioseo_active', '__return_false', 99 );

		try {
			$this->assertSame( 'below_floor', aafm_integration_status( 'tec' ) );

			$note = aafm_integration_status_note( 'tec', 'below_floor' );

			$this->assertStringContainsString( AAFM_TEC_MIN_VERSION, $note );
			$this->assertStringContainsString( '6.0.0', $note );
			$this->assertStringNotContainsString( AAFM_WOOCOMMERCE_MIN_VERSION, $note );
		} finally {
			remove_filter( 'aafm_aioseo_active', '__return_false', 99 );
			remove_filter( 'aafm_rankmath_active', '__return_false', 99 );
			remove_filter( 'aafm_yoast_active', '__return_false', 99 );
			remove_all_filters( 'aafm_tec_version' );
		}
	}

	public function test_an_aioseo_below_its_floor_shows_the_floor_reason(): void {
		$this->acting_as( 'administrator' );
		if ( ! function_exists( 'aioseo' ) ) {
			eval( 'function aioseo() { return \AAFM\Tests\AioseoStubStore::app(); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- a function-only marker stub for tests; never shipped.
		}
		add_filter( 'aafm_aioseo_version', static fn() => '4.9.0' );

		try {
			$this->assertSame( 'below_floor', aafm_integration_status( 'aioseo' ) );

			$note = aafm_integration_status_note( 'aioseo', 'below_floor' );

			$this->assertStringContainsString( AAFM_AIOSEO_MIN_VERSION, $note );
			$this->assertStringContainsString( '4.9.0', $note );
		} finally {
			remove_all_filters( 'aafm_aioseo_version' );
		}
	}

	public function test_tab_has_exactly_one_form_and_no_nested_form(): void {
		// The Wave-0 lesson: never nest a <form>. The tab renders one outer form for the
		// per-ability toggles; any secondary control is a <div> + type="button".
		$this->acting_as( 'administrator' );
		add_filter( 'aafm_integration_active_woocommerce', '__return_true' );
		aafm_flush_registry_cache();
		ob_start();
		aafm_render_integrations_tab();
		$html = (string) ob_get_clean();
		remove_filter( 'aafm_integration_active_woocommerce', '__return_true' );

		$this->assertSame( 1, substr_count( $html, '<form' ), 'The Integrations tab must render exactly one <form>.' );
	}

	public function test_a_card_with_an_ordinary_write_offers_enable_all_writes_and_a_disabled_card_does_not(): void {
		$rows = array(
			array(
				'name'  => 'aafm/demo-read',
				'label' => 'Demo read',
				'risk'  => 'read',
			),
			array(
				'name'  => 'aafm/demo-write',
				'label' => 'Demo write',
				'risk'  => 'write',
			),
		);
		ob_start();
		aafm_render_integration_abilities( 'demo', $rows, array(), array() );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<button[^>]*aafm-enable-writes[^>]*aria-describedby="aafm-write-note-integration-demo"/', $html );

		ob_start();
		aafm_render_integration_abilities( 'demo', $rows, array(), array(), true );
		$this->assertStringNotContainsString( 'aafm-enable-writes', (string) ob_get_clean() );
	}

	public function test_every_bulk_button_refreshes_the_unsaved_dot(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local plugin asset off disk, never a remote URL.
		$js = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		foreach ( array( '#bindEnableReads() {', '#bindEnableWrites() {', '#bindSectionToggles() {', '#bindIntegrationToggles() {', '#bindBridgeBulk() {' ) as $method ) {
			$start = strpos( $js, $method );
			$this->assertNotFalse( $start, $method );
			$body = substr( $js, (int) $start, (int) strpos( $js, "\n\t\t#", (int) $start + 1 ) - (int) $start );
			$this->assertStringContainsString( 'this.#refreshDirty?.();', $body, $method . ' ticks boxes without an event, so it must refresh the dot itself.' );
		}
	}

	public function test_the_status_pill_sits_after_the_name_not_in_the_free_space(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local plugin asset off disk, never a remote URL.
		$css   = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.css' );
		$start = strpos( $css, "\t\tdetails.aafm-integration-card {" );
		$this->assertNotFalse( $start, 'The integration card rule must exist.' );
		$block = substr( $css, (int) $start, (int) strpos( $css, "\n\t\t\t.abilities-count {", (int) $start ) - (int) $start );
		// The shared head rule gives a direct-child pill an auto start margin; next to the count's own
		// auto margin that splits the free space and the pill drifts per row.
		$this->assertStringContainsString( '> .aafm-pill { margin-inline-start: 0; }', $block );
	}

	public function test_the_page_cache_card_confirms_with_its_own_text_not_the_personal_data_line(): void {
		$this->acting_as( 'administrator' );
		$personal = 'personal data';
		$expected = array(
			'site_cache' => 'page cache',
		);
		foreach ( $expected as $slug => $needle ) {
			$text = aafm_integration_toggle_confirm( $slug );
			$this->assertNotSame( '', $text, "{$slug} needs its own confirmation text." );
			$this->assertStringContainsString( $needle, $text );
			$this->assertStringNotContainsString( $personal, $text );
			$this->assertStringNotContainsString( 'customer', $text );
		}
		$this->assertSame( '', aafm_integration_toggle_confirm( 'woocommerce' ), 'A card with no text of its own keeps the shared personal-data line.' );
	}

	public function test_the_page_cache_enable_all_button_carries_its_confirmation_text(): void {
		$this->acting_as( 'administrator' );
		$rows = aafm_integration_ability_manifest()['site_cache'] ?? array();
		$this->assertContains( 'destructive', array_column( $rows, 'risk' ), 'The cache card holds the destructive purge, so the confirmation is raised.' );

		ob_start();
		aafm_render_integration_abilities( 'site_cache', $rows, array(), array(), true );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-has-sensitive="1"', $html );
		$this->assertStringContainsString( 'data-confirm="' . esc_attr( aafm_integration_toggle_confirm( 'site_cache' ) ) . '"', $html );
	}

	public function test_the_bulk_script_prefers_the_cards_own_confirmation_text(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local plugin asset off disk, never a remote URL.
		$js    = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		$start = strpos( $js, '#bindIntegrationToggles() {' );
		$this->assertNotFalse( $start );
		$body = substr( $js, (int) $start, (int) strpos( $js, "\n\t\t#", (int) $start + 1 ) - (int) $start );
		$this->assertStringContainsString( 'btn.dataset.confirm', $body );
	}

	public function test_site_ops_cards_name_a_supported_plugin_not_their_category(): void {
		foreach ( array( 'site_cache', 'site_redirects', 'site_backups' ) as $slug ) {
			$this->assertSame( 'Installed but not active. Activate a supported plugin to use these abilities.', aafm_integration_status_note( $slug, 'installed_inactive' ), $slug );
			$this->assertSame( 'Not installed. Install and activate a supported plugin to expose these abilities here.', aafm_integration_status_note( $slug, 'not_installed' ), $slug );
		}
		$this->assertSame( 'Installed but not active. Activate WooCommerce to use these abilities.', aafm_integration_status_note( 'woocommerce', 'installed_inactive' ) );
	}
}

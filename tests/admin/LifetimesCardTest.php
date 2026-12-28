<?php
/**
 * Tests for the "Token lifetimes and client registration" card.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;

/**
 * Covers aafm_connection_lifetimes_data() and aafm_render_lifetimes_card().
 */
class LifetimesCardTest extends TestCase {

	/**
	 * Expected markup is the legacy kses serialization; see TestCase::use_legacy_kses().
	 *
	 * @var bool
	 */
	protected $legacy_kses = true;

	public function tear_down(): void {
		delete_option( 'aafm_oauth_access_ttl' );
		delete_option( 'aafm_oauth_refresh_ttl' );
		parent::tear_down();
	}

	private function render(): string {
		ob_start();
		aafm_render_lifetimes_card( aafm_connection_lifetimes_data() );
		return (string) ob_get_clean();
	}

	public function test_rendering_the_card_writes_nothing(): void {
		global $wpdb;
		$snapshot = static fn() => $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'aafm\\_%' ORDER BY option_name", ARRAY_A );
		$before   = $snapshot();
		$this->render();
		$this->assertSame( $before, $snapshot() );
	}

	public function test_the_card_shows_the_effective_values_and_the_defaults(): void {
		$data = aafm_connection_lifetimes_data();
		$this->assertSame( 3600, $data['access'] );
		$this->assertSame( 2592000, $data['refresh'] );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/data-ttl="access" data-saved="3600" min="1" step="1" value="1">/', $html );
		$this->assertMatchesRegularExpression( '/data-ttl="refresh" data-saved="2592000" min="1" step="1" value="30">/', $html );
		$this->assertStringContainsString( 'Default: ' . human_time_diff( 0, HOUR_IN_SECONDS ), $html );
		$this->assertStringContainsString( 'Default: ' . human_time_diff( 0, 30 * DAY_IN_SECONDS ), $html );

		update_option( 'aafm_oauth_access_ttl', 1800 );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/data-ttl="access" data-saved="1800" min="1" step="1" value="30">/', $html );
		$this->assertMatchesRegularExpression( '/<option value="60" selected/', $html );
	}

	public function test_the_card_states_the_new_tokens_only_rule_and_the_dcr_consequence(): void {
		$html = $this->render();
		foreach ( array( 'applies to tokens issued from now on', 'does not shorten tokens already issued', 'ends a connection at once', 'Turning this off closes a public endpoint that anyone can reach without logging in' ) as $text ) {
			$this->assertStringContainsStringIgnoringCase( $text, $html );
		}
	}

	public function test_the_switch_for_web_addresses_sits_under_registration(): void {
		update_option( 'aafm_oauth_enabled', '1' );
		delete_option( 'aafm_oauth_cimd_health' );
		update_option( 'aafm_oauth_cimd_enabled', '1' );
		$html = $this->render();
		$this->assertStringContainsString( 'Let apps register themselves. Apps that cannot identify themselves with a web address need this to connect.', $html );
		$this->assertStringContainsString( '<label for="aafm-lifetimes-cimd">Let apps identify themselves with a web address</label>', $html );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" id="aafm-lifetimes-cimd" data-saved="1" aria-describedby="aafm-lifetimes-cimd-help aafm-lifetimes-cimd-status"[^>]*checked=/', $html );
		$this->assertGreaterThan( strpos( $html, 'id="aafm-lifetimes-dcr"' ), strpos( $html, 'id="aafm-lifetimes-cimd"' ) );
		$this->assertStringContainsString( 'Apps such as Claude and ChatGPT can publish their details at a web address, and this site reads them when the approval page opens. If this site cannot reach outside addresses, apps register themselves instead, as long as Dynamic client registration is on. Turning this off stops new approvals this way. Apps you already approved stay connected until you revoke them. An app that signed in this way may need to be removed and added again in the app.', $html );
		$this->assertStringContainsString( ' id="aafm-lifetimes-cimd-status">Not checked yet. Choose Check my connection to test it.</p>', $html );

		update_option( 'aafm_oauth_cimd_enabled', '0' );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/id="aafm-lifetimes-cimd" data-saved="0" aria-describedby="[^"]*">/', $html );
		$this->assertStringContainsString( ' id="aafm-lifetimes-cimd-status" hidden></p>', $html );
	}

	public function test_the_script_asks_before_the_switch_goes_off_and_updates_its_line(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled static asset from disk in a test.
		$js   = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		$text = 'Turning this off stops new approvals this way. Apps you already approved stay connected until you revoke them. An app that signed in this way may need to be removed and added again in the app.';
		$this->assertStringContainsString( "'Turn off \"Let apps identify themselves with a web address\"? $text'", $js );
		$this->assertSame( 2, preg_match_all( '/this\.#setCimdStatus\( (?:json\.)?data\.cimd_status \);/', $js ), 'After Save and after Check my connection.' );
	}

	public function test_it_renders_collapsed_and_the_save_button_starts_disabled(): void {
		$html = $this->render();
		$this->assertMatchesRegularExpression( '/<details class="aafm-card aafm-section aafm-section--collapsible" id="aafm-oauth-lifetimes">/', $html );
		$this->assertStringContainsString( 'id="aafm-lifetimes-save" disabled', $html );
	}
	/**
	 * Focus never drops to the page body after an async action (DESIGN.md, Focus ring and
	 * keyboard): Save comes back enabled and focused, a revoked Application Password row hands focus to its
	 * neighbour's Revoke button or the card heading, and a revoked grant returns focus to the grants
	 * card heading after the page reloads.
	 */
	public function test_async_connection_actions_keep_keyboard_focus(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled static asset from disk in a test.
		$js       = (string) file_get_contents( AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js' );
		$section  = static function ( string $from, string $to ) use ( $js ): string {
			$start = strpos( $js, $from );
			$end   = false === $start ? false : strpos( $js, $to, $start );
			return false === $end ? '' : substr( $js, $start, $end - $start );
		};
		$lifetime = $section( '#bindLifetimesCard() {', '#bindAppPasswordRevoke() {' );
		$this->assertSame( 2, preg_match_all( '/save\.disabled = false;\s*save\.focus\(\);/', $lifetime ) );
		$this->assertStringContainsString( "this.#removeRowKeepingFocus( btn.closest( 'tr' ), '.aafm-revoke-app-password', card );", $js );
		// The grants card is paged on the server, so a grant Revoke reloads the page and a one-use
		// marker puts focus back on the revoked row's card heading after the reload (#focusCardAfterReload()).
		$this->assertStringContainsString( "window.sessionStorage.setItem( 'aafmFocusCard', isGrant ? 'aafm-card-grants' : 'aafm-card-clients' );", $js );
		$this->assertStringContainsString( "window.sessionStorage.removeItem( 'aafmFocusCard' );", $js );
		$this->assertStringContainsString( 'document.querySelector( `#${ card } .aafm-card-head-title` )', $js );
		$helper = $section( '#removeRowKeepingFocus( row, selector, card ) {', '#bindAppPasswordRevoke() {' );
		$this->assertStringContainsString( 'next.focus();', $helper );
		$this->assertStringContainsString( 'heading.tabIndex = -1;', $helper );
	}
}

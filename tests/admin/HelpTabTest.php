<?php
/**
 * Help tab: renders the troubleshooting sections, and the tab router accepts ?tab=help.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Admin;

use AAFM\Tests\TestCase;

final class HelpTabTest extends TestCase {

	/**
	 * Expected markup is the legacy kses serialization; see TestCase::use_legacy_kses().
	 *
	 * @var bool
	 */
	protected $legacy_kses = true;

	public function test_help_tab_renders_section_headings(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'aafm-help', $html );
		$this->assertStringContainsString( 'Connecting', $html );
		$this->assertStringContainsString( 'Authentication', $html );
		$this->assertStringContainsString( 'Abilities &amp; permissions', $html );
		$this->assertStringContainsString( 'Clients, privacy &amp; limits', $html );
	}

	public function test_help_tab_documents_each_known_issue(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// One <details> accordion per documented issue (20 total).
		$this->assertSame( 20, substr_count( $html, '<details class="aafm-help-entry">' ) );

		// Spot-check the load-bearing technical fixes are present and accurate.
		$this->assertStringContainsString( 'rest_route=/agent-abilities-for-mcp/mcp', $html );
		$this->assertStringContainsString( 'SetEnvIf Authorization', $html );
		$this->assertStringContainsString( 'fastcgi_param HTTP_AUTHORIZATION', $html );
		$this->assertStringContainsString( 'NODE_TLS_REJECT_UNAUTHORIZED', $html );
		$this->assertStringContainsString( 'NODE_EXTRA_CA_CERTS', $html );
		$this->assertStringContainsString( 'cmd /c', $html );
		$this->assertStringContainsString( '@automattic/mcp-wordpress-remote', $html );

		// The rate-limit answer points at the shipped Settings control, not the old "not yet" copy.
		$this->assertStringNotContainsString( 'Not in this release', $html );
		$this->assertStringContainsString( 'has a &quot;Rate limit&quot; field, set per minute', $html, 'The field is labelled Rate limit (settings.php).' );
		$this->assertStringContainsString( 'per agent user', $html );
	}

	/**
	 * L13: the term-meta help entry used to claim "Term meta has no field on the Abilities
	 * tab" and code-filter only, but aafm_render_term_meta_keys_selector() renders an
	 * "Exposed term meta keys" / "Denied term meta keys" field under the Taxonomies & Terms
	 * panel. The entry must point at that field, not deny it exists.
	 */
	public function test_help_tab_term_meta_entry_points_at_the_real_field(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Term meta has no field on the Abilities tab', $html );
		$this->assertStringContainsString( 'Exposed term meta keys', $html );
	}

	/**
	 * L14: aafm_rate_limit_consume() (includes/safety.php) keys its transient bucket by
	 * user_id alone, so two connections authenticated as the same agent user share one
	 * budget. The old copy claimed the opposite ("do not eat into each other's budget").
	 */
	public function test_help_tab_rate_limit_entry_says_connections_share_one_budget(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'do not eat into each other', $html );
		$this->assertStringContainsString( 'per agent user, not per connection', $html );
		$this->assertStringContainsString( 'share one budget', $html );
	}

	public function test_help_tab_explains_the_backup_gate(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'What is the backup gate?', $html );
		$this->assertStringContainsString( 'These tools cannot start a backup.', $html );
		$this->assertStringContainsString( 'Verify now', $html );
	}

	public function test_help_tab_documents_the_waf_cdn_unreachable_cluster(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// The #1 support cluster: the request never reaches WordPress (WAF / CDN / cache / redirect).
		$this->assertStringContainsString( '403 / 406 / 429', $html );
		$this->assertStringContainsString( 'Configure AI bot policies', $html );
		$this->assertStringContainsString( 'Edge traffic rules', $html );
		$this->assertStringContainsString( 'ModSecurity', $html );
		$this->assertStringContainsString( 'Zero Trust', $html );
		// Page/edge cache exclusion and the wildcard allow path for the MCP route.
		$this->assertStringContainsString( 'edge cache', $html );
		$this->assertStringContainsString( '/wp-json/agent-abilities-for-mcp/*', $html );
		// Trailing-slash / http->https redirect entry.
		$this->assertStringContainsString( 'trailing slash', $html );
	}

	public function test_help_tab_documents_the_curl_probe(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// The copyable curl initialize probe, with its load-bearing flags and body.
		$this->assertStringContainsString( 'curl -i -X POST', $html );
		$this->assertStringContainsString( '-u &quot;mcp-agent:', $html );
		$this->assertStringContainsString( 'Accept: application/json, text/event-stream', $html );
		$this->assertStringContainsString( '&quot;method&quot;:&quot;initialize&quot;', $html );
		// It is a copyable snippet (reuses the shared copy button).
		$this->assertStringContainsString( 'data-copy="curl -i -X POST', $html );
		// The how-to-read-the-result guidance covers each status it can return.
		$this->assertStringContainsString( 'flush permalinks', $html );
		$this->assertStringContainsString( 'server-side error', $html );
	}

	public function test_help_tab_documents_per_client_setup(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// Per-client guidance covers the web apps and the proxy clients.
		$this->assertStringContainsString( 'ChatGPT:', $html );
		$this->assertStringContainsString( 'Claude:', $html );
		$this->assertStringContainsString( 'Cursor:', $html );
		$this->assertStringContainsString( 'Windsurf:', $html );
		// ChatGPT and Claude follow the readme's paths; ChatGPT needs no Developer mode toggle.
		$this->assertStringContainsString( 'Add custom MCP server', $html );
		$this->assertStringNotContainsString( 'turn on Developer mode', $html );
		$this->assertStringContainsString( 'Customize, then Connectors', $html );
		// The Gemini app line gives the steps and Google's own limit on who can use them.
		// It never blames the transport, which is the same one ChatGPT and Claude use.
		$this->assertStringContainsString( 'In Gemini on the web, open Settings, then Connected Apps. Under Custom apps, paste the endpoint URL, choose Next, and approve the sign-in. Google limits custom apps to adults in the US with a personal Google account.', $html );
		$this->assertStringContainsString( '(ChatGPT, Claude, the Gemini app, and Manus)', $html );
		$this->assertStringNotContainsString( 'streamable HTTP', $html );
		$this->assertStringContainsString( 'Gemini CLI', $html );
	}

	public function test_help_tab_documents_plain_language_security_model(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// The plain-language security model accordion (the differentiator).
		$this->assertStringContainsString( 'No phoning home', $html );
		// Tool results do reach the AI client, and both requests of the web address setting stop with it.
		$this->assertStringContainsString( 'Your AI client receives what its tool calls return.', $html );
		$this->assertStringContainsString( 'Turning that setting off stops both.', $html );
		$this->assertStringContainsString( 'dedicated low-privilege user', $html );
		$this->assertStringContainsString( 'Two locks on every ability', $html );
		// The trash-vs-delete distinction: trash is recoverable, delete (and every media/user
		// removal) is permanent. The copy was reworded to draw this line explicitly.
		$this->assertStringContainsString( 'Trash and permanent delete are different abilities.', $html );
		$this->assertStringContainsString( 'where you can restore it', $html );
		$this->assertStringContainsString( 'every media or user deletion, is permanent', $html );
		$this->assertStringContainsString( 'argument KEYS only', $html );
		// The foreign error code a bridged ability can add to the log is named, with its prefix.
		$this->assertStringContainsString( 'behind a &quot;foreign:&quot; prefix', $html );
		$this->assertStringNotContainsString( 'records only the argument KEYS', $html );
		// The heading claims free text is not logged, not that every value is absent, and the foreign
		// code is described as kept only when it has the key shape, never as trimmed to it.
		$this->assertStringContainsString( 'Tool calls are logged, free text is not.', $html );
		$this->assertStringNotContainsString( 'values are not', $html );
		$this->assertStringNotContainsString( 'trimmed to a short key-shaped string', $html );
		$this->assertStringContainsString( 'kept only when it is a short key-shaped string of letters, digits, underscore and hyphen', $html );
	}

	public function test_help_copy_lines_reuse_the_copy_button_hook(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		// Copyable snippets must carry the shared .aafm-copy class + data-copy payload.
		$this->assertStringContainsString( 'aafm-copy', $html );
		$this->assertStringContainsString( 'data-copy="SetEnvIf Authorization', $html );
	}

	/**
	 * PR #52 follow-up (LESSONS-LEARNED, 2026-06-29): the Help tab's local $inline
	 * wp_kses allowlist has no svg/path/rect or span entries, so aafm_help_copy_line()'s
	 * icon is stripped outright and its label span loses its wrapper (the bare word
	 * survives unwrapped - wp_kses keeps a disallowed tag's inner text - but the icon
	 * and the .aafm-copy-label hook are both gone).
	 *
	 * The svg assertion is scoped to the copy button's OWN icon, not just any <svg> on
	 * the page: aafm_render_help_entry() renders roughly 19 unrelated <summary> icons
	 * through a separate wp_kses() call this fix never touches, so a bare "contains
	 * <svg" assertion would still pass even with the copy button's icon fully stripped.
	 * aafm_icon('copy') is the only icon whose inner shape is a rect at x=9,y=9 sized
	 * 11x11 with a 2px radius (includes/admin/icons.php), so that exact fragment can
	 * only survive if the copy button's icon specifically made it through kses.
	 */
	public function test_help_copy_lines_keep_the_icon_svg_and_label_span(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<rect x="9" y="9" width="11" height="11" rx="2"', $html );
		$this->assertStringContainsString( 'aafm-copy-label', $html );
	}

	public function test_help_entry_escapes_summary_and_filters_body(): void {
		ob_start();
		aafm_render_help_entry( '<script>x</script>', '<p>ok</p><iframe src="x"></iframe>' );
		$html = (string) ob_get_clean();

		// Summary is esc_html'd.
		$this->assertStringNotContainsString( '<script>x</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		// Body is echoed as-is by the helper (caller is responsible for wp_kses),
		// so this proves the helper does not double-escape valid markup.
		$this->assertStringContainsString( '<p>ok</p>', $html );
	}

	public function test_router_accepts_help_tab(): void {
		$this->acting_as( 'administrator' );
		$_GET['tab'] = 'help';

		ob_start();
		aafm_render_admin_page();
		$html = (string) ob_get_clean();

		unset( $_GET['tab'] );

		// The Help nav tab is rendered active, and the help body renders.
		$this->assertStringContainsString( 'aafm-help', $html );
		$this->assertStringContainsString( 'nav-tab-active', $html );
		$this->assertStringContainsString( 'tab=help', $html );
	}

	public function test_router_falls_back_to_dashboard_for_unknown_tab(): void {
		$this->acting_as( 'administrator' );
		$_GET['tab'] = 'bogus';

		ob_start();
		aafm_render_admin_page();
		$html = (string) ob_get_clean();

		unset( $_GET['tab'] );

		// Unknown tab routes to the Dashboard tab, not Help.
		$this->assertStringContainsString( 'aafm-dashboard', $html );
		$this->assertStringNotContainsString( 'aafm-help-entry', $html );
	}

	/**
	 * Settings holds more guardrails than the four the Help entry once listed, so the entry names
	 * no count.
	 */
	public function test_help_guardrails_sentence_does_not_say_four(): void {
		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Optional extra guardrails.', $html );
		$this->assertStringNotContainsString( 'All four', $html );
		$this->assertStringNotContainsString( 'four guardrails', $html );
	}

	public function test_help_401_line_names_membership_lockdown(): void {
		$this->acting_as( 'administrator' );

		ob_start();
		aafm_render_help_tab();
		$html = (string) ob_get_clean();

		$start = strpos( $html, 'reached WordPress but auth failed' );
		$this->assertNotFalse( $start );
		$line = substr( $html, (int) $start, (int) strpos( $html, '</li>', (int) $start ) - (int) $start );
		$this->assertStringContainsString( 'wrong or expired Application Password', $line );
		$this->assertStringContainsString( 'membership', $line );
		$this->assertStringContainsString( 'stops OAuth sign-in, not a correct Application Password', $line, 'Same as the Connection tab and the Doctor: a signed-in request gets through.' );
		$this->assertStringContainsString( '&quot;Check my connection&quot; on the Connection tab', $line );
		$this->assertStringContainsString( 'names the plugins it recognises', $line, 'No promise to name a plugin the Doctor does not know.' );
		$this->assertStringNotContainsString( 'to see which plugin', $line );
	}
}

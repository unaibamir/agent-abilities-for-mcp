<?php
/**
 * Admin settings page: menu, tab routing, Abilities + Activity tabs, AJAX handlers.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * The top-level menu icon: a URL to the shipped monochrome brand mark.
 *
 * A plain URL (rendered by WordPress as an <img> in the menu) avoids inlining the SVG as
 * an encoded data URI, which the source-tree security guard forbids. The mark is the
 * white logo, which reads on both the dark menu and the blue current-item background; the full
 * colored logo lives on the wp.org listing and the website, not here. Falls back to a
 * core Dashicon if the asset is somehow missing so the menu never breaks.
 *
 * @return string An asset URL for the brand icon, or a dashicons-* slug fallback.
 */
function aafm_admin_menu_icon(): string {
	$rel = 'assets/wp-admin-icon.svg';
	if ( ! is_readable( AAFM_PLUGIN_DIR . $rel ) ) {
		return 'dashicons-superhero';
	}
	return AAFM_PLUGIN_URL . $rel;
}

/**
 * Register the admin pages as a dedicated top-level menu, one submenu per tab.
 *
 * @return void
 */
function aafm_register_admin_menu(): void {
	$icon = aafm_admin_menu_icon();

	add_menu_page(
		__( 'Agent Abilities for MCP', 'agent-abilities-for-mcp' ),
		__( 'Agent Abilities for MCP', 'agent-abilities-for-mcp' ),
		'manage_options',
		'agent-abilities-for-mcp',
		'aafm_render_admin_page',
		$icon,
		80
	);

	// One submenu per tab; the Dashboard submenu reuses the parent slug, the rest carry
	// their tab in the slug so the link is admin.php?page=…&tab=… and the parent page renders.
	foreach ( aafm_admin_tabs() as $slug => $label ) {
		$menu_slug = ( 'dashboard' === $slug )
			? 'agent-abilities-for-mcp'
			: 'agent-abilities-for-mcp&tab=' . $slug;
		add_submenu_page(
			'agent-abilities-for-mcp',
			$label,
			$label,
			'manage_options',
			$menu_slug,
			'aafm_render_admin_page'
		);
	}
}

/**
 * Add quick links to the plugin's row on the Plugins screen.
 *
 * Prepends Getting Started / Abilities / Integrations / Settings before WordPress's own
 * row actions (Deactivate), so the most-used destinations are one click from the list.
 *
 * @param array<string,string> $actions The existing row action links, keyed by handle.
 * @return array<string,string> The links with ours prepended.
 */
function aafm_plugin_action_links( array $actions ): array {
	$base = 'admin.php?page=agent-abilities-for-mcp';

	$links = array(
		'aafm-getting-started' => sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( $base ) ),
			esc_html__( 'Getting Started', 'agent-abilities-for-mcp' )
		),
		'aafm-abilities'       => sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( $base . '&tab=abilities' ) ),
			esc_html__( 'Abilities', 'agent-abilities-for-mcp' )
		),
		'aafm-integrations'    => sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( $base . '&tab=integrations' ) ),
			esc_html__( 'Integrations', 'agent-abilities-for-mcp' )
		),
		'aafm-settings'        => sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( $base . '&tab=settings' ) ),
			esc_html__( 'Settings', 'agent-abilities-for-mcp' )
		),
	);

	return array_merge( $links, $actions );
}

/**
 * Highlight the submenu item for the active tab.
 *
 * WordPress matches the current submenu only on the `page` query var, so every tab
 * would otherwise highlight the first item (Dashboard). This returns the same slug
 * `add_submenu_page()` registered for the active tab so the correct item is marked
 * current; for the dashboard, an absent tab, or an unknown tab it returns the bare
 * parent slug.
 *
 * @param string $submenu_file The submenu file WordPress is about to mark current.
 * @return string Tab-aware slug on our page, otherwise the input unchanged.
 */
function aafm_highlight_tab_submenu( $submenu_file ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only menu highlighting, no state change.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
	if ( 'agent-abilities-for-mcp' !== $page ) {
		return $submenu_file;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only menu highlighting, no state change.
	$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'dashboard';
	if ( 'dashboard' === $tab || ! in_array( $tab, array_keys( aafm_admin_tabs() ), true ) ) {
		return 'agent-abilities-for-mcp';
	}

	return 'agent-abilities-for-mcp&tab=' . $tab;
}

/**
 * Enqueue admin assets only on our top-level admin page.
 *
 * @param string $hook Current admin page hook suffix.
 * @return void
 */
function aafm_enqueue_admin_assets( string $hook ): void {
	if ( 'toplevel_page_agent-abilities-for-mcp' !== $hook ) {
		return;
	}
	// Use filemtime() as the cache-buster so ?ver= changes whenever the file changes,
	// defeating both the browser cache and any CDN/Cloudflare edge cache. A fixed
	// AAFM_VERSION string does not change on every deploy, so
	// old asset bytes stay cached across redeploys without this. Fall back to AAFM_VERSION
	// when filemtime() returns false (opcache edge or path anomaly).
	$css_path = AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.css';
	$js_path  = AAFM_PLUGIN_DIR . 'includes/admin/assets/admin.js';
	$css_ver  = filemtime( $css_path );
	$js_ver   = filemtime( $js_path );
	wp_enqueue_style( 'aafm-admin', AAFM_PLUGIN_URL . 'includes/admin/assets/admin.css', array(), (string) ( false !== $css_ver ? $css_ver : AAFM_VERSION ) );
	wp_enqueue_script( 'aafm-admin', AAFM_PLUGIN_URL . 'includes/admin/assets/admin.js', array(), (string) ( false !== $js_ver ? $js_ver : AAFM_VERSION ), true );
	wp_localize_script(
		'aafm-admin',
		'aafmAdmin',
		array(
			'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
			'nonce'            => wp_create_nonce( 'aafm_admin' ),
			// Every row's ability picker (including one added client-side via "Add scope") is
			// built from this one shared, subject-grouped list rather than duplicating the
			// grouping in both PHP and JS - see aafm_allowlist_ability_catalog()'s own docblock.
			'allowlistCatalog' => aafm_allowlist_ability_catalog(),
			'i18n'             => array(
				'saving'                   => __( 'Saving…', 'agent-abilities-for-mcp' ),
				'playbookActive'           => __( 'Active', 'agent-abilities-for-mcp' ),
				/* translators: %s: comma-separated ability names. */
				'playbookChosen'           => __( 'Chosen: %s.', 'agent-abilities-for-mcp' ),
				'playbookChosenNone'       => __( 'No abilities chosen yet.', 'agent-abilities-for-mcp' ),
				'playbookOffNoteOne'       => __( '1 of the abilities you chose is off or needs a plugin that is not active. Agents cannot use it until you turn it on on the Abilities or Integrations tab.', 'agent-abilities-for-mcp' ),
				/* translators: %d: how many chosen abilities agents cannot use yet. */
				'playbookOffNoteMany'      => __( '%d of the abilities you chose are off or need a plugin that is not active. Agents cannot use them until you turn them on on the Abilities or Integrations tab.', 'agent-abilities-for-mcp' ),
				/* translators: %s: playbook title. */
				'playbookEditLabel'        => __( 'Edit %s', 'agent-abilities-for-mcp' ),
				/* translators: %s: playbook title. */
				'playbookDeleteLabel'      => __( 'Delete %s', 'agent-abilities-for-mcp' ),
				'playbookOff'              => __( 'Off', 'agent-abilities-for-mcp' ),
				'playbookEdit'             => __( 'Edit', 'agent-abilities-for-mcp' ),
				'playbookDelete'           => __( 'Delete', 'agent-abilities-for-mcp' ),
				'playbookDeleted'          => __( 'Deleted', 'agent-abilities-for-mcp' ),
				'playbookAdded'            => __( 'Added. It is switched Off until you turn it on.', 'agent-abilities-for-mcp' ),
				'playbookAddedTitle'       => __( 'Already in your playbooks.', 'agent-abilities-for-mcp' ),
				'playbookDiscard'          => __( 'Discard your unsaved changes to this playbook?', 'agent-abilities-for-mcp' ),
				'playbookDeleteConfirm'    => __( 'Delete this playbook? Agents will no longer be able to load it.', 'agent-abilities-for-mcp' ),
				/* translators: %d: how many abilities the playbook names. */
				'playbookUsesOne'          => __( 'Uses %d ability', 'agent-abilities-for-mcp' ),
				/* translators: %d: how many abilities the playbook names. */
				'playbookUsesMany'         => __( 'Uses %d abilities', 'agent-abilities-for-mcp' ),
				/* translators: 1: "Uses N abilities". 2: how many of them are off on this site. */
				'playbookOffOne'           => __( '%1$s, %2$d is off here', 'agent-abilities-for-mcp' ),
				/* translators: 1: "Uses N abilities". 2: how many of them are off on this site. */
				'playbookOffMany'          => __( '%1$s, %2$d are off here', 'agent-abilities-for-mcp' ),
				'saved'                    => __( 'Saved', 'agent-abilities-for-mcp' ),
				'errorSaving'              => __( 'Error saving', 'agent-abilities-for-mcp' ),
				'creating'                 => __( 'Creating…', 'agent-abilities-for-mcp' ),
				'checking'                 => __( 'Checking…', 'agent-abilities-for-mcp' ),
				'cleared'                  => __( 'Cleared', 'agent-abilities-for-mcp' ),
				'error'                    => __( 'Error', 'agent-abilities-for-mcp' ),
				'requestFailed'            => __( 'Request failed.', 'agent-abilities-for-mcp' ),
				'backupVerifyChecking'     => __( 'Checking…', 'agent-abilities-for-mcp' ),
				'backupVerifyFailed'       => __( 'The check could not be run. Reload this page and try again.', 'agent-abilities-for-mcp' ),
				'grantActive'              => __( 'Active', 'agent-abilities-for-mcp' ),
				'grantPaused'              => __( 'Paused', 'agent-abilities-for-mcp' ),
				'grantExpired'             => __( 'Expired', 'agent-abilities-for-mcp' ),
				'grantPause'               => __( 'Pause', 'agent-abilities-for-mcp' ),
				'grantResume'              => __( 'Resume', 'agent-abilities-for-mcp' ),
				/* translators: %s: user login and app name. */
				'grantPauseFor'            => __( 'Pause %s', 'agent-abilities-for-mcp' ),
				/* translators: %s: user login and app name. */
				'grantResumeFor'           => __( 'Resume %s', 'agent-abilities-for-mcp' ),
				'grantNothingChanged'      => __( 'Nothing to save.', 'agent-abilities-for-mcp' ),
				'appPasswordRevokeConfirm' => __( 'Revoke this Application Password? Anything using it stops working right away.', 'agent-abilities-for-mcp' ),
				'pauseAll'                 => __( 'Pause all access', 'agent-abilities-for-mcp' ),
				'resumeAll'                => __( 'Resume all access', 'agent-abilities-for-mcp' ),
				'pauseAllConfirm'          => __( 'Pause all MCP access through this site? Every connected agent is refused until you resume.', 'agent-abilities-for-mcp' ),
				'dcrOffConfirm'            => __( 'Turn off dynamic client registration? Apps can no longer register themselves, so new connections from apps that cannot identify themselves with a web address will fail until you turn it back on.', 'agent-abilities-for-mcp' ),
				'cimdOffConfirm'           => __( 'Turn off "Let apps identify themselves with a web address"? Turning this off stops new approvals this way. Apps you already approved stay connected until you revoke them. An app that signed in this way may need to be removed and added again in the app.', 'agent-abilities-for-mcp' ),
				'settingsNotSaved'         => __( 'Could not save. Your previous settings are still in effect.', 'agent-abilities-for-mcp' ),
				'allowlistEmptied'         => __( 'Saved, but every line was dropped as invalid. The allowlist is now empty, so connections from anywhere are allowed.', 'agent-abilities-for-mcp' ),
				/* translators: %d: number of allowlist lines that were dropped as invalid. */
				'allowlistDropped'         => __( 'Saved. Dropped %d line(s) that were not a valid IP or range. Check the allowlist.', 'agent-abilities-for-mcp' ),
				/* translators: %d: the new agent user's numeric ID. */
				'userCreated'              => __( 'Created user #%d. Now create its Application Password under Users → Profile.', 'agent-abilities-for-mcp' ),
				'editUser'                 => __( 'Edit user', 'agent-abilities-for-mcp' ),
				/* translators: 1: current page number, 2: total number of pages. */
				'pagerStatus'              => __( 'Page %1$s of %2$s', 'agent-abilities-for-mcp' ),
				'loadingPage'              => __( 'Loading…', 'agent-abilities-for-mcp' ),
				'noActivity'               => __( 'No activity recorded yet.', 'agent-abilities-for-mcp' ),
				'noMatches'                => __( 'No entries match these filters.', 'agent-abilities-for-mcp' ),
				'searchTooShort'           => __( 'Type at least 2 characters to search.', 'agent-abilities-for-mcp' ),
				// Activity Log: Live view and summary.
				'liveStopped'              => __( 'Live view stopped.', 'agent-abilities-for-mcp' ),
				'liveTimedOut'             => __( 'Live view paused after 15 minutes. Turn it on again to keep watching.', 'agent-abilities-for-mcp' ),
				'livePage'                 => __( 'Live view only follows page 1.', 'agent-abilities-for-mcp' ),
				'liveFailed'               => __( 'Live view stopped after repeated errors. Reload the page.', 'agent-abilities-for-mcp' ),
				'noCalls'                  => __( 'No calls in the last 7 days.', 'agent-abilities-for-mcp' ),
				'summaryUnavailable'       => __( 'Summary unavailable.', 'agent-abilities-for-mcp' ),
				'liveNeedsRange'           => __( 'Live view needs a date range when a search or user filter is applied.', 'agent-abilities-for-mcp' ),
				/* translators: 1: HTTP status code, 2: number of tools visible in the admin view. */
				'connectionOk'             => __( 'Reachable (HTTP %1$s): %2$s tool(s) in your admin view.', 'agent-abilities-for-mcp' ),
				/* translators: %s: HTTP status code returned by the endpoint. */
				'connectionNoTools'        => __( 'Endpoint answered HTTP %s but did not return a tool list.', 'agent-abilities-for-mcp' ),
				'connectionNoLogin'        => __( 'The endpoint is on a different address, so this test ran without your login.', 'agent-abilities-for-mcp' ),
				'connectionRedirected'     => __( 'The endpoint redirected, so the test stopped before sending your login anywhere else. Run "Check my connection" to see where it goes.', 'agent-abilities-for-mcp' ),
				// Connection Doctor.
				'doctorPass'               => __( 'Pass', 'agent-abilities-for-mcp' ),
				'doctorWarn'               => __( 'Warning', 'agent-abilities-for-mcp' ),
				'doctorFail'               => __( 'Fail', 'agent-abilities-for-mcp' ),
				'doctorSkip'               => __( 'Could not test', 'agent-abilities-for-mcp' ),
				'doctorWhoYou'             => __( 'You can fix this', 'agent-abilities-for-mcp' ),
				'doctorWhoHost'            => __( 'Your host can fix this', 'agent-abilities-for-mcp' ),
				'doctorWhoPlugin'          => __( 'A security or membership plugin may be the cause', 'agent-abilities-for-mcp' ),
				'doctorWhoOther'           => __( 'Another plugin on this site may be the cause', 'agent-abilities-for-mcp' ),
				'doctorCopySnippet'        => __( 'Copy snippet', 'agent-abilities-for-mcp' ),
				'doctorError'              => __( 'The check could not run. Reload the page and try again.', 'agent-abilities-for-mcp' ),
				// Plugins' own tools: review card and read-only starter.
				'bridgeWorking'            => __( 'Working…', 'agent-abilities-for-mcp' ),
				/* translators: 1: how many read tools, 2: plugin name. */
				'bridgeStarterOn'          => __( 'This turns on %1$s read tools from %2$s.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeStarterOnOne'       => __( 'This turns on 1 read tool from %s.', 'agent-abilities-for-mcp' ),
				/* translators: %s: how many of the plugin's tools. */
				'bridgeStarterAlsoOff'     => __( 'It also turns off %s of its tools that are on now.', 'agent-abilities-for-mcp' ),
				'bridgeStarterAlsoOffOne'  => __( 'It also turns off 1 of its tools that is on now.', 'agent-abilities-for-mcp' ),
				/* translators: 1: how many tools, 2: plugin name. */
				'bridgeStarterOffOnly'     => __( 'This turns off %1$s tools from %2$s and turns on none.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeStarterOffOnlyOne'  => __( 'This turns off 1 tool from %s and turns on none.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeStarterNoop'        => __( 'Nothing to change: %s already allows only its read tools.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeStarterNoopNoReads' => __( 'Nothing to change: %s labels none of its tools as read-only, and none of them is on.', 'agent-abilities-for-mcp' ),
				/* translators: 1: how many saved selections, 2: plugin name. */
				'bridgeStarterRemoved'     => __( 'This removes %1$s saved selections from %2$s, for tools that are not on now, so they will not come back on.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeStarterRemovedOne'  => __( 'This removes 1 saved selection from %s, for a tool that is not on now, so it will not come back on.', 'agent-abilities-for-mcp' ),
				/* translators: %s: how many saved selections. */
				'bridgeStarterAlsoRemoved' => __( 'It also removes %s saved selections for tools that are not on now, so they will not come back on.', 'agent-abilities-for-mcp' ),
				'bridgeStarterOneRemoved'  => __( 'It also removes 1 saved selection for a tool that is not on now, so it will not come back on.', 'agent-abilities-for-mcp' ),
				/* translators: %s: how many tools the starter turned off. */
				'bridgeStarterTurnedOff'   => __( 'Tools turned off: %s.', 'agent-abilities-for-mcp' ),
				/* translators: %s: how many saved selections the starter removed. */
				'bridgeStarterRemovedLine' => __( 'Saved selections removed: %s.', 'agent-abilities-for-mcp' ),
				'bridgeStarterReload'      => __( 'Reload the page to update the Unavailable group.', 'agent-abilities-for-mcp' ),
				/* translators: 1: how many tools, 2: plugin name. */
				'bridgeReviewed'           => __( '%1$s tools from %2$s marked as reviewed.', 'agent-abilities-for-mcp' ),
				/* translators: %s: plugin name. */
				'bridgeReviewedOne'        => __( '1 tool from %s marked as reviewed.', 'agent-abilities-for-mcp' ),
				'bridgeReviewedAll'        => __( 'All new tools marked as reviewed.', 'agent-abilities-for-mcp' ),
				'bridgeNothingLeft'        => __( 'Nothing left to review.', 'agent-abilities-for-mcp' ),
				// Needs review inbox.
				'reviewDiscardConfirm'     => __( 'Move this item to the Trash?', 'agent-abilities-for-mcp' ),
				'reviewFailed'             => __( 'That did not work. Reload the page and try again.', 'agent-abilities-for-mcp' ),
				/* translators: %s: comma-separated field names. */
				'undoRevertConfirm'        => __( 'Revert this change? It will put back %s. Notifications, webhooks and anything already read are not recalled.', 'agent-abilities-for-mcp' ),
				'undoRevertGroupConfirm'   => __( 'Revert every change in this group, newest first? A post edited since is skipped and listed. Notifications, webhooks and anything already read are not recalled.', 'agent-abilities-for-mcp' ),
				'undoClearConfirm'         => __( 'Clear all change history? Nothing can be reverted afterwards. This cannot be undone.', 'agent-abilities-for-mcp' ),
				'undoWorking'              => __( 'Working...', 'agent-abilities-for-mcp' ),
				'undoReverted'             => __( 'Reverted.', 'agent-abilities-for-mcp' ),
				'undoRevertedWithDiff'     => __( 'Reverted. WordPress stored these a little differently:', 'agent-abilities-for-mcp' ),
				'undoPillReverted'         => __( 'Reverted', 'agent-abilities-for-mcp' ),
				'undoGroupDone'            => __( 'Group reverted. Reload to see the new state.', 'agent-abilities-for-mcp' ),
				/* translators: %s: how many changes of the group were reverted. */
				'undoGroupPartial'         => __( '%s of the changes were reverted. Not reverted:', 'agent-abilities-for-mcp' ),
				'undoCleared'              => __( 'History cleared.', 'agent-abilities-for-mcp' ),
				'undoEmpty'                => __( 'No changes recorded yet. When an agent edits a post, a term, a custom field or SEO data, the change shows up here.', 'agent-abilities-for-mcp' ),
				/* translators: %s: error message returned by the server. */
				'errorWithMessage'         => __( 'Error: %s', 'agent-abilities-for-mcp' ),
				'errorUnknown'             => __( 'unknown', 'agent-abilities-for-mcp' ),
				'copyCopied'               => __( 'Copied', 'agent-abilities-for-mcp' ),
				'copyFallback'             => __( 'Press Ctrl+C', 'agent-abilities-for-mcp' ),
				'resetConfirm'             => __( 'Reset the plugin to defaults? This clears every setting, your enabled abilities, the whole activity log, the change history, and every OAuth client, token, and consent. Your agent user and any content it created are kept. This cannot be undone.', 'agent-abilities-for-mcp' ),
				'resetWorking'             => __( 'Resetting…', 'agent-abilities-for-mcp' ),
				'resetDone'                => __( 'Reset. Reloading…', 'agent-abilities-for-mcp' ),
				'resetFailed'              => __( 'Reset failed.', 'agent-abilities-for-mcp' ),
				'sectionToggleConfirm'     => __( 'This section includes destructive abilities (trash/delete). Enable all of them?', 'agent-abilities-for-mcp' ),
				'integrationToggleConfirm' => __( 'These abilities can read and change personal data such as customer details and orders. Turn all of them on?', 'agent-abilities-for-mcp' ),
				'revokeClientConfirm'      => __( 'Revoke this client? It is turned off and its active sessions end right away.', 'agent-abilities-for-mcp' ),
				'revokeGrantConfirm'       => __( 'Revoke this grant? The user will have to approve again to reconnect.', 'agent-abilities-for-mcp' ),
				'revokeFailed'             => __( 'Could not revoke. Please try again.', 'agent-abilities-for-mcp' ),
				'revokeReloadLosesEdits'   => __( 'The page reloads afterwards, and your unsaved changes on this tab will be lost.', 'agent-abilities-for-mcp' ),
				'staleTokensConfirm'       => __( 'End every token issued for an old address of this site? Approvals stay, but each app has to be removed and added again with the new address.', 'agent-abilities-for-mcp' ),
				'agentToggleFailed'        => __( 'Could not save. Please try again.', 'agent-abilities-for-mcp' ),
				/* translators: %s: number of abilities matching the current search. */
				'abilitiesSearchCount'     => __( '%s abilities match.', 'agent-abilities-for-mcp' ),
				'abilitiesSearchNone'      => __( 'No abilities match.', 'agent-abilities-for-mcp' ),
				// Ability allowlist picker (Connections tab).
				'allowlistAll'             => __( 'All abilities (no narrowing)', 'agent-abilities-for-mcp' ),
				'allowlistSearch'          => __( 'Search abilities…', 'agent-abilities-for-mcp' ),
				'allowlistZeroSelected'    => __( 'No abilities selected. Saving now will block this scope from every ability.', 'agent-abilities-for-mcp' ),
				/* translators: %s: number of abilities selected in the allowlist picker. */
				'allowlistSelectedCount'   => __( '%s selected', 'agent-abilities-for-mcp' ),
				// A row added client-side (before reload) used to build this
				// label from a hardcoded English template literal instead of these translated
				// strings, which is what every server-rendered row already used.
				/* translators: %s: role display name. */
				'allowlistRoleLabel'       => __( 'Role: %s', 'agent-abilities-for-mcp' ),
				/* translators: %s: OAuth client id or display name. */
				'allowlistConnectionLabel' => __( 'Connection: %s', 'agent-abilities-for-mcp' ),
				'allowlistScope'           => __( 'Scope', 'agent-abilities-for-mcp' ),
				'allowlistAllowedHeading'  => __( 'Allowed abilities', 'agent-abilities-for-mcp' ),
				'allowlistActionHeading'   => __( 'Action', 'agent-abilities-for-mcp' ),
				'allowlistRemove'          => __( 'Remove', 'agent-abilities-for-mcp' ),
				'allowlistSaved'           => __( 'Saved.', 'agent-abilities-for-mcp' ),
				'allowlistSaveFailed'      => __( 'Could not save. Please try again.', 'agent-abilities-for-mcp' ),
				'pagerPrevious'            => __( 'Previous', 'agent-abilities-for-mcp' ),
				'pagerNext'                => __( 'Next', 'agent-abilities-for-mcp' ),
				/* translators: 1: first row number shown, 2: last row number shown, 3: total rows. */
				'oauthPagerCount'          => __( 'Showing %1$s-%2$s of %3$s', 'agent-abilities-for-mcp' ),
				// Quick Connect wizard.
				'qcInProgress'             => __( 'In progress', 'agent-abilities-for-mcp' ),
				'qcNotStarted'             => __( 'Not started', 'agent-abilities-for-mcp' ),
				/* translators: %1$s: current setup step number. */
				'qcStepOf'                 => __( 'Step %1$s of 3', 'agent-abilities-for-mcp' ),
				'qcOauthOn'                => __( 'Copy the URL to turn OAuth on, then continue.', 'agent-abilities-for-mcp' ),
				'qcOauthSaved'             => __( 'OAuth is on. Paste the URL into your agent, then continue.', 'agent-abilities-for-mcp' ),
				'qcOauthOff'               => __( 'OAuth is off. Use the application-password path below, or turn OAuth on.', 'agent-abilities-for-mcp' ),
				'qcUserCreated'            => __( 'mcp-agent created (subscriber)', 'agent-abilities-for-mcp' ),
				'qcMethodOauth'            => __( 'OAuth', 'agent-abilities-for-mcp' ),
				'qcMethodAppPassword'      => __( 'Application password', 'agent-abilities-for-mcp' ),
				'qcOn'                     => __( 'On', 'agent-abilities-for-mcp' ),
				'qcOff'                    => __( 'Off', 'agent-abilities-for-mcp' ),
				// Abilities tab: the one Save button, its dirty pill and its result lines.
				'unsavedChanges'           => __( 'Unsaved changes', 'agent-abilities-for-mcp' ),
				'noChangesToSave'          => __( 'No changes to save.', 'agent-abilities-for-mcp' ),
				/* translators: %s: names of the sections that were not saved, for example "Exposed meta keys (Content) and Exposed user meta keys (Users)". */
				'notSavedSome'             => __( 'Not saved: %s. Everything else was saved.', 'agent-abilities-for-mcp' ),
				/* translators: %s: names of the sections that were not saved, for example "Exposed meta keys (Content)". */
				'notSavedAll'              => __( 'Not saved: %s.', 'agent-abilities-for-mcp' ),
				/* translators: 1: section name, for example "Exposed meta keys". 2: name of the sub-tab the section sits in, for example "Content". */
				'sectionInTab'             => __( '%1$s (%2$s)', 'agent-abilities-for-mcp' ),
				/* translators: %s: the reason the server gave for not saving a section; it has its own final punctuation. */
				'notSavedSection'          => __( 'Not saved: %s', 'agent-abilities-for-mcp' ),
				'notSavedSectionGeneric'   => __( 'Not saved. Your changes are still here.', 'agent-abilities-for-mcp' ),
				'saveNetworkError'         => __( 'Could not save. Check your connection and try again. Your changes are still on the page.', 'agent-abilities-for-mcp' ),
				'saveExpired'              => __( 'Could not save because this page has expired. Copy any unsaved changes, reload the page, and save again.', 'agent-abilities-for-mcp' ),
				'savedCleaned'             => __( 'Saved. Some entries were not accepted and were removed from the list.', 'agent-abilities-for-mcp' ),
				'savedWithNewerEdits'      => __( 'Saved. Changes you made while saving are not saved yet.', 'agent-abilities-for-mcp' ),
				'sectionAbilities'         => __( 'Enabled abilities', 'agent-abilities-for-mcp' ),
				'sectionPostTypes'         => __( 'Exposed content types', 'agent-abilities-for-mcp' ),
				'sectionMetaKeys'          => __( 'Exposed meta keys', 'agent-abilities-for-mcp' ),
				'sectionUserKeys'          => __( 'Exposed user meta keys', 'agent-abilities-for-mcp' ),
				'sectionTermKeys'          => __( 'Exposed term meta keys', 'agent-abilities-for-mcp' ),
			),
		)
	);
}

/**
 * Read the raw persisted enabled-abilities option, sanitized but NOT filtered by registry.
 *
 * The aafm_get_enabled_abilities() accessor intersects the stored option against the live,
 * host-gated registry, so an ability whose host integration is currently inactive is invisible
 * there even though it is still sitting in the option untouched. The save-preservation logic
 * below needs to see those inactive-host entries in order to carry them forward (M9), so it
 * reads the option directly here instead of going through that filtered accessor.
 *
 * @return array<int,string>
 */
function aafm_get_stored_enabled_abilities_raw(): array {
	$normalize = static function ( $value ): array {
		return is_array( $value ) ? array_values( array_filter( array_map( 'strval', $value ) ) ) : array();
	};

	// This list is carried forward into the next save, so when a cache copy disagrees with the row
	// the row is the truth. get_option() reads first, so a failed read's notoptions entry is seen.
	// A save refuses outright when the row cannot be read (aafm_set_enabled_abilities()).
	$stored = get_option( 'aafm_enabled_abilities', array() );
	$row    = aafm_policy_row_if_stale( 'aafm_enabled_abilities' );
	if ( null !== $row ) {
		return $row['ok'] ? $normalize( $row['value'] ) : array();
	}
	return $normalize( $stored );
}

/**
 * Persist the enabled-abilities option: strip any name a floor refuses first, and write an
 * ability_enable_blocked audit row for every one that was actually attempted.
 *
 * This is the single choke point every caller that changes aafm_enabled_abilities must go
 * through - update_option() is never called on this option anywhere else, and no future caller
 * should add a second one. The registration-time floor (aafm_get_enabled_abilities()) already
 * keeps a locked ability out of tools/list, so a locked name reaching the option is inert either
 * way; this exists because the UI is not a trustworthy authorization boundary. "A locked ability
 * has no rendered checkbox, so it can never appear in $_POST" was the exact assumption that
 * shipped the bug this guards against - the Integrations tab's renderer skipped its lock branch
 * and posted one anyway, and it was saved and logged as a genuine enable. Strip and log here, not
 * only at the one call site that happened to notice, so neither gap can come back through a
 * caller that has not been written yet.
 *
 * A name already present in the option before this call is the operator's preserved choice, not
 * a new attempt: aafm_resolve_scoped_enabled_input() and aafm_sanitize_enabled_input() both carry
 * a previously-stored locked name forward (its absence from a POST is the lock hiding the
 * control, not intent to disable it), and this function keeps it stored. The registration floor
 * (aafm_get_enabled_abilities()) is what keeps a locked name out of tools/list, so a stored
 * locked name is inert while locked - and unlocking the category restores exactly the selection
 * that was ticked before, which is the floor's stated promise. Stripping stored names here was a bug:
 * re-locking the category wiped the operator's selection on the very next save. Only a
 * locked name that was NOT already stored is stripped (and logged): it cannot have come from the
 * screen, since the screen rendered no control for it.
 *
 * The optional $persisted by-reference parameter carries out aafm_update_option_verified()'s
 * write-actually-took boolean, so a caller that needs to know whether the write itself persisted -
 * not just the intended set this function always returns - can get at it without a second read.
 * It is a reference parameter rather than a change to the return shape (an array/bool tuple, or a
 * result object) on purpose: this function's return value is already depended on directly as the
 * persisted set by every existing caller and by tests across the suite (HighRiskSaveGuardTest,
 * ReadOnlyModeTest among them), and changing that shape would have broken every one of them for a
 * concern only two callers actually need (aafm_save_abilities_section(),
 * aafm_quickconnect_apply_abilities()). A caller that does not need it simply omits the argument.
 *
 * @param array<int,string> $enabled   Ability names to persist.
 * @param bool|null         $persisted Out param: true when the write verified as actually stored.
 * @param-out bool          $persisted
 * @return array<int,string> The names actually written (newly attempted locked names removed).
 */
function aafm_set_enabled_abilities( array $enabled, ?bool &$persisted = null ): array {
	// The stored list cannot be read this request, so the carry-forward is unknown: write nothing.
	$row = aafm_policy_row_if_stale( 'aafm_enabled_abilities' );
	if ( null !== $row && ! $row['ok'] ) {
		$persisted = false;
		return $enabled;
	}

	$before = aafm_get_stored_enabled_abilities_raw();

	$locked  = array_values( array_filter( $enabled, 'aafm_ability_is_locked' ) );
	$blocked = array_values( array_diff( $locked, $before ) );

	$clean = array_values( array_diff( $enabled, $blocked ) );

	// The read-only floor applies the same preserve-stored rule by risk class rather than by
	// name: an already-stored write is carried forward untouched (there would be nothing to
	// restore when the mode goes off otherwise), and only a write that was NOT already stored is
	// refused, since the screen rendered no control it could have come from.
	if ( aafm_read_only_mode() ) {
		$refused = array();
		foreach ( $clean as $name ) {
			if ( ! aafm_ability_is_read( $name ) && ! in_array( $name, $before, true ) ) {
				$refused[] = $name;
			}
		}
		if ( ! empty( $refused ) ) {
			$clean   = array_values( array_diff( $clean, $refused ) );
			$blocked = array_values( array_merge( $blocked, $refused ) );
		}
	}

	// Verified, not a bare update_option(): a persistent object cache that still disagrees with the
	// database can make a plain write silently no-op (aafm_update_option_verified()'s docblock).
	// This function's return type is the single choke point every caller already depends on for
	// diff logging and for what it reports as the persisted set, so a failed write is not raised as
	// an exception here; a caller that needs to know whether the database actually agreed passes
	// $persisted by reference rather than being handed a silently-optimistic true.
	$persisted = aafm_update_option_verified( 'aafm_enabled_abilities', $clean );

	if ( ! empty( $blocked ) ) {
		aafm_log_blocked_ability_enables( $blocked );
	}

	return $clean;
}

/**
 * Sanitize posted ability toggles down to known registry keys.
 *
 * The result is intersected with the live registry, so a stale, unknown, or smuggled
 * key can never enable anything - only abilities that actually exist are honored.
 *
 * An ability whose host integration is currently inactive is host-gated out of the live
 * registry, so its checkbox never rendered and it can never appear in $posted - a plain
 * intersect would silently wipe it on ANY save, not just an Integrations-tab one (M9). It is
 * unioned back in when it is still a real ability (present in the full, host-independent
 * registry) that was previously enabled, mirroring the orphan handling in
 * aafm_ajax_save_bridged_abilities().
 *
 * A previously-enabled write that read-only mode is currently holding down is carried forward for
 * the same reason: it rendered no checkbox either, so a plain intersect would wipe the operator's
 * whole write selection on the first save made while the mode is on.
 *
 * @param array<string,mixed> $posted The $_POST payload, already unslashed by the caller.
 * @return array<int,string>
 */
function aafm_sanitize_enabled_input( array $posted ): array {
	$known   = array_keys( aafm_get_abilities_registry() );
	$enabled = array();
	if ( isset( $posted['aafm_abilities'] ) && is_array( $posted['aafm_abilities'] ) ) {
		foreach ( $posted['aafm_abilities'] as $name ) {
			$enabled[] = sanitize_text_field( (string) $name );
		}
	}
	$enabled = array_values( array_intersect( $enabled, $known ) );

	$registry_full = aafm_get_abilities_registry_full();
	$carried       = array();
	foreach ( aafm_get_stored_enabled_abilities_raw() as $name ) {
		if ( ! in_array( $name, $known, true ) && isset( $registry_full[ $name ] ) ) {
			$carried[] = $name;
			continue;
		}
		// A write held down by read-only mode rendered no checkbox, so it cannot appear in the POST
		// and its absence is not the operator turning it off. The Abilities tab posts an unscoped,
		// full-replace list, so without this every enabled write would be wiped from the option on
		// the first save made while the mode is on, and turning the mode back off would hand back a
		// blank slate instead of the selection it promised to restore.
		//
		// Both lock reasons are carried. A high-risk-locked name renders no checkbox
		// either, so its absence from a full-replace POST is the lock speaking, not the operator
		// turning it off - and aafm_set_enabled_abilities() keeps a previously-stored locked name
		// on purpose, so dropping it here would wipe the selection the unlock is supposed to
		// restore.
		if ( isset( $registry_full[ $name ] ) && null !== aafm_ability_lock_reason( $name ) ) {
			$carried[] = $name;
		}
	}

	return array_values( array_unique( array_merge( $enabled, $carried ) ) );
}

/**
 * Resolve the final enabled-abilities list for a scoped save.
 *
 * A scoped form (the Integrations tab) only renders toggles for the subjects it owns, so it must
 * NOT replace the whole enabled option. Instead of trusting client-side hidden inputs to carry the
 * off-tab abilities forward, this merges server-side: every persisted ability whose subject is
 * OUTSIDE the posted scope is preserved verbatim, and only the in-scope abilities are taken from
 * the POST. A tampered or missing hidden input for an off-tab ability therefore cannot flip it.
 *
 * When no scope is posted (the Abilities tab), the posted list replaces the option in full - the
 * unchanged legacy behavior.
 *
 * @param array<string,mixed> $posted The $_POST payload, already unslashed by the caller.
 * @return array<int,string> The enabled-abilities list to persist.
 */
function aafm_resolve_scoped_enabled_input( array $posted ): array {
	$posted_enabled = aafm_sanitize_enabled_input( $posted );

	// No scope marker: full replace (Abilities tab).
	if ( ! isset( $posted['aafm_scope'] ) || ! is_array( $posted['aafm_scope'] ) ) {
		return $posted_enabled;
	}

	$scope = array_map(
		static fn( $s ): string => sanitize_key( (string) $s ),
		$posted['aafm_scope']
	);

	$registry      = aafm_get_abilities_registry();
	$registry_full = aafm_get_abilities_registry_full();
	$known         = array_keys( $registry );

	// Persisted abilities OUTSIDE the posted scope are kept from the server, not the POST. Look
	// up "is this real" and "which subject" against the FULL, host-independent registry rather
	// than the live one: an ability whose host integration is currently inactive is host-gated
	// out of the live registry too, so a plain live-registry check would drop it exactly like
	// M9's Abilities-tab bug - it can never have been intentionally toggled off since its
	// checkbox never rendered, so it is always preserved rather than scope-checked.
	//
	// A locked ability is the same story from the other direction: a floor takes its checkbox away
	// while the ability itself is still sitting in the option, so its absence from the POST is the
	// lock speaking, not the operator. Preserve it too, or the first save of the section it lives in
	// discards a choice the operator never got the chance to restate, and lifting the floor later
	// offers a blank slate instead of what was there. Both floors are read through the one lock
	// predicate, so neither can be preserved while the other is quietly dropped.
	$preserved = array();
	foreach ( aafm_get_stored_enabled_abilities_raw() as $name ) {
		if ( ! isset( $registry_full[ $name ] ) ) {
			continue; // Drop truly stale/removed abilities.
		}
		if ( ! in_array( $name, $known, true ) ) {
			$preserved[] = $name; // Inactive-host ability: always preserved.
			continue;
		}
		if ( null !== aafm_ability_lock_reason( $name ) ) {
			$preserved[] = $name; // Locked: its checkbox never rendered, so its absence is not intent.
			continue;
		}
		$subject = (string) ( $registry[ $name ]['subject'] ?? '' );
		if ( ! in_array( $subject, $scope, true ) ) {
			$preserved[] = $name;
		}
	}

	// In-scope abilities come from the POST (only those whose subject is in the scope).
	$in_scope = array();
	foreach ( $posted_enabled as $name ) {
		$subject = (string) ( $registry[ $name ]['subject'] ?? '' );
		if ( in_array( $subject, $scope, true ) ) {
			$in_scope[] = $name;
		}
	}

	return array_values( array_unique( array_merge( $preserved, $in_scope ) ) );
}

/**
 * The result of a section that did not write: ok false, the operator-facing message, no data.
 *
 * @param string $message Message shown next to the section.
 * @return array{ok:bool,message:string,data:array<string,mixed>}
 */
function aafm_section_failed( string $message ): array {
	return array(
		'ok'      => false,
		'message' => $message,
		'data'    => array(),
	);
}

/**
 * The result of a section that was left unwritten because it would add entries (see
 * aafm_ajax_save_abilities_page()). The held flag lets the caller tell it from a failed write.
 *
 * @param string $label Human name of the section, already translated.
 * @return array{ok:bool,message:string,data:array<string,mixed>,held:bool}
 */
function aafm_section_held( string $label ): array {
	return array_merge(
		aafm_section_failed(
			sprintf(
				/* translators: %s: the name of the section that was not saved, for example "Enabled abilities". */
				__( '%s was not saved because another section on this page failed. Fix that section and save again.', 'agent-abilities-for-mcp' ),
				$label
			)
		),
		array( 'held' => true )
	);
}

/**
 * Answer an AJAX save with one section's result, in the shape aafm_save_abilities has always
 * used: the operator message on failure, the section's payload on success.
 *
 * @param array{ok:bool,message:string,data:array<string,mixed>} $result A section result.
 * @return void
 */
function aafm_send_section_result( array $result ): void {
	if ( ! $result['ok'] ) {
		wp_send_json_error( array( 'message' => $result['message'] ) );
	}
	wp_send_json_success( $result['data'] );
}

/**
 * Save the enabled-abilities toggles. The caller owns the nonce and capability checks.
 *
 * The result carries the full persisted enabled list - the server's authoritative answer, not
 * whatever the client had checked - plus the global enabled-ability total, so the card/section
 * headers on either tab can be patched to the real count right after save instead of reading
 * stale until the next page load.
 *
 * @param array<string,mixed> $posted           The $_POST payload, already unslashed by the caller.
 * @param bool                $refuse_additions Write nothing when the posted list adds an ability
 *                                              (set once an earlier section of the request failed).
 * @return array{ok:bool,message:string,data:array<string,mixed>}
 */
function aafm_save_abilities_section( array $posted, bool $refuse_additions = false ): array {
	$label    = __( 'Enabled abilities', 'agent-abilities-for-mcp' );
	$before   = aafm_get_stored_enabled_abilities_raw();
	$resolved = aafm_resolve_scoped_enabled_input( $posted );
	if ( $refuse_additions && array() !== array_diff( $resolved, $before ) ) {
		return aafm_section_held( $label );
	}
	$enabled = aafm_set_enabled_abilities( $resolved, $persisted );

	// The toggle diff is only ever an accurate record of what actually happened once the write is
	// known to have persisted - logging it unconditionally would leave success-style rows for a
	// change a stale persistent object cache silently swallowed (aafm_log_ability_persist_failure()).
	if ( ! $persisted ) {
		aafm_log_ability_persist_failure( 'aafm_enabled_abilities', $label );
		return aafm_section_failed( aafm_switch_not_persisted_message( $label ) );
	}

	aafm_log_ability_toggle_diff( $before, $enabled );

	return array(
		'ok'      => true,
		'message' => '',
		'data'    => array(
			'enabled'               => $enabled,
			'ability_enabled_total' => aafm_enabled_ability_count(),
		),
	);
}

/**
 * AJAX: save the enabled-abilities toggles.
 *
 * The Integrations tab posts here; the Abilities tab runs the same section through aafm_save_abilities_page (same shared option, different
 * scope). The response carries the full persisted enabled list - the server's authoritative
 * answer, not whatever the client had checked - plus the global enabled-ability total, so the
 * card/section headers on either tab can be patched to the real count right after save instead
 * of reading stale until the next page load.
 *
 * @return void
 */
function aafm_ajax_save_abilities(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	aafm_send_section_result( aafm_save_abilities_section( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
}

/**
 * Sanitize posted "exposed content types" down to eligible, opt-in types.
 *
 * The post and page types are always-on (forced by aafm_allowed_post_types()), so they are
 * intentionally dropped here rather than persisted. Every remaining value must clear the
 * eligibility floor, so attachment, revision, private CPTs, and junk can never be stored.
 *
 * @param array<string,mixed> $posted The $_POST payload, already unslashed by the caller.
 * @return list<string>
 */
function aafm_sanitize_allowed_post_types_input( array $posted ): array {
	$types = array();
	if ( isset( $posted['aafm_post_types'] ) && is_array( $posted['aafm_post_types'] ) ) {
		foreach ( $posted['aafm_post_types'] as $type ) {
			$types[] = sanitize_key( (string) $type );
		}
	}
	$types = array_diff( $types, array( 'post', 'page' ) );
	return array_values( array_filter( array_unique( $types ), 'aafm_post_type_is_eligible' ) );
}

/**
 * The stored members of an exposed-list option, read from the database row itself.
 *
 * @param string $option Option name.
 * @return list<string>|null The list (empty when the row is absent or not an array), or null when
 *                           the row could not be read.
 */
function aafm_stored_option_list( string $option ): ?array {
	$views = aafm_read_option_views( $option );
	if ( $views['db_error'] ) {
		return null;
	}
	return ( $views['db_found'] && is_array( $views['db_value'] ) ) ? array_values( array_map( 'strval', $views['db_value'] ) ) : array();
}

/**
 * Write one Activity Log row when an exposed list really changed: its name and how many keys were
 * added and removed, never the keys. The detail column carries identifier-only notes, so the text
 * is a fixed template around a translated label and two integers.
 *
 * @param string                 $option Option name the list is stored in.
 * @param string                 $label  Human name of the list, already translated.
 * @param array<int,string>|null $before The list before the write, or null when that read failed (the
 *                                       change cannot be stated, so no row is written).
 * @param array<int,string>      $after  The list the write certified.
 * @return bool Whether a row was written.
 */
function aafm_log_exposed_list_change( string $option, string $label, ?array $before, array $after ): bool {
	if ( null === $before ) {
		return false;
	}
	$added   = count( array_unique( array_diff( $after, $before ) ) );
	$removed = count( array_unique( array_diff( $before, $after ) ) );
	if ( 0 === $added && 0 === $removed ) {
		return false;
	}
	$user = wp_get_current_user();
	aafm_log_activity(
		array(
			'ability'           => $option,
			'principal_user_id' => (int) $user->ID,
			'principal_login'   => $user->user_login ? (string) $user->user_login : '',
			'status'            => 'success',
			'event_type'        => 'setting_changed',
			'detail'            => sprintf(
				/* translators: 1: list name, 2: number of keys added, 3: number of keys removed. */
				__( '%1$s changed: %2$d added, %3$d removed', 'agent-abilities-for-mcp' ),
				$label,
				$added,
				$removed
			),
		)
	);
	return true;
}

/**
 * Save the exposed-content-types allowlist. The caller owns the nonce and capability checks.
 *
 * @param array<string,mixed> $posted           The $_POST payload, already unslashed by the caller.
 * @param bool                $refuse_additions Write nothing when the list adds a type, or when
 *                                              the stored list cannot be read (set once an earlier
 *                                              section of the request failed).
 * @return array{ok:bool,message:string,data:array<string,mixed>}
 */
function aafm_save_post_types_section( array $posted, bool $refuse_additions = false ): array {
	$label  = __( 'Exposed content types', 'agent-abilities-for-mcp' );
	$types  = aafm_sanitize_allowed_post_types_input( $posted );
	$before = aafm_stored_option_list( 'aafm_allowed_post_types' );
	if ( $refuse_additions && ( null === $before || array() !== array_diff( $types, $before ) ) ) {
		return aafm_section_held( $label );
	}

	// Verified, not a bare update_option(): this option gates which content types an agent can
	// even see, so a stale persistent object cache silently keeping the old list live
	// must be reported as a failed save, not a success.
	if ( ! aafm_update_option_verified( 'aafm_allowed_post_types', $types ) ) {
		aafm_log_ability_persist_failure( 'aafm_allowed_post_types', $label );
		return aafm_section_failed( aafm_switch_not_persisted_message( $label ) );
	}
	aafm_log_exposed_list_change( 'aafm_allowed_post_types', $label, $before, $types );
	return array(
		'ok'      => true,
		'message' => '',
		'data'    => array( 'post_types' => $types ),
	);
}

/**
 * Shared line-by-line sanitizer for a posted meta-key textarea: split on newlines, trim,
 * run through aafm_sanitize_identifier() (never sanitize_key(), which would strip `*`),
 * drop empties, optionally drop hard-blocked keys, and de-duplicate.
 *
 * $hard_block is null for a deny-list field (denied keys are never filtered - denying an
 * already hard-blocked key is a harmless no-op, and the deny list must be able to name
 * anything an admin wants refused). For an allow-list field it is the matching hard-block
 * checker; $exempt_star controls whether the `*` wildcard sentinel skips that check
 * entirely (true for the user/term allow-lists, matching their original behavior) or is
 * still run through it like any other key (false for the post allow-list, its original
 * behavior) - each caller passes exactly what its own inline code decided.
 *
 * @param array<string,mixed> $posted      Raw $_POST payload (slashes handled by the caller).
 * @param string              $field       The $_POST key holding the raw textarea value.
 * @param callable|null       $hard_block  Hard-block checker, or null to skip filtering.
 * @param bool                $exempt_star Whether `*` bypasses $hard_block.
 * @return list<string>
 */
function aafm_sanitize_meta_keys_lines( array $posted, string $field, ?callable $hard_block, bool $exempt_star ): array {
	$raw  = isset( $posted[ $field ] ) ? (string) $posted[ $field ] : '';
	$keys = array();
	foreach ( (array) preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
		$key = aafm_sanitize_identifier( trim( (string) $line ) );
		if ( '' === $key ) {
			continue;
		}
		if ( null !== $hard_block && ! ( $exempt_star && '*' === $key ) && $hard_block( $key ) ) {
			continue;
		}
		$keys[] = $key;
	}
	return array_values( array_unique( $keys ) );
}

/**
 * Sanitize the posted "exposed meta keys" textarea into a clean, de-duplicated allowlist.
 *
 * Splits on newlines, trims each line (meta keys are case-sensitive, so case is preserved;
 * only surrounding whitespace and control chars are stripped via aafm_sanitize_identifier), drops
 * empties, drops any hard-blocked key so a blocked key can never even be stored, de-duplicates,
 * and re-indexes. The read path (aafm_allowed_meta_keys) re-floors anyway; this is best-effort.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled here).
 * @return list<string>
 */
function aafm_sanitize_allowed_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_meta_keys', 'aafm_hard_blocked_meta_key', false );
}

/**
 * Parse the denied-post-meta textarea into a clean list.
 *
 * Mirrors aafm_sanitize_allowed_meta_keys_input() but for the DENY list: it KEEPS the `*`
 * wildcard sentinel (deny-all) and does NOT strip hard-blocked keys - denying an already
 * hard-blocked key is a harmless no-op, and the deny list must be able to name anything an
 * admin wants refused. Splits on newlines, trims, aafm_sanitize_identifier (never sanitize_key,
 * which would strip `*`), drops empties, and de-duplicates.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled by the caller).
 * @return list<string>
 */
function aafm_sanitize_denied_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_deny_meta_keys', null, false );
}

/**
 * Parse the exposed-user-meta textarea into a clean list.
 *
 * Mirrors the allow-list sanitizer but for user meta and KEEPS the `*` wildcard. Splits on
 * newlines, trims, aafm_sanitize_identifier (never sanitize_key, which would strip `*`), drops
 * empties and any hard-blocked user key (best-effort - aafm_allowed_user_meta_keys() re-floors
 * anyway), and de-duplicates.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled by the caller).
 * @return list<string>
 */
function aafm_sanitize_exposed_user_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_exposed_user_meta_keys', 'aafm_hard_blocked_user_meta_key', true );
}

/**
 * Parse the denied-user-meta textarea into a clean list.
 *
 * Like aafm_sanitize_denied_meta_keys_input() but user-scoped: KEEPS `*` (deny-all) and does
 * NOT strip hard-blocked keys. Splits on newlines, trims, aafm_sanitize_identifier, drops empties,
 * de-duplicates.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled by the caller).
 * @return list<string>
 */
function aafm_sanitize_denied_user_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_denied_user_meta_keys', null, false );
}

/**
 * Parse the exposed-term-meta textarea into a clean list.
 *
 * Mirrors aafm_sanitize_exposed_user_meta_keys_input() but term-scoped (the term/post-meta
 * hard-block applies). KEEPS the `*` wildcard, splits on newlines, trims, aafm_sanitize_identifier
 * (never sanitize_key, which would strip `*`), drops empties and any hard-blocked key
 * (best-effort - aafm_allowed_term_meta_keys() re-floors anyway), and de-duplicates.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled by the caller).
 * @return list<string>
 */
function aafm_sanitize_exposed_term_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_exposed_term_meta_keys', 'aafm_hard_blocked_meta_key', true );
}

/**
 * Parse the denied-term-meta textarea into a clean list.
 *
 * Like aafm_sanitize_denied_user_meta_keys_input() but term-scoped: KEEPS `*` (deny-all) and
 * does NOT strip hard-blocked keys. Splits on newlines, trims, aafm_sanitize_identifier, drops
 * empties, de-duplicates.
 *
 * @param array<string,mixed> $posted Raw $_POST payload (slashes handled by the caller).
 * @return list<string>
 */
function aafm_sanitize_denied_term_meta_keys_input( array $posted ): array {
	return aafm_sanitize_meta_keys_lines( $posted, 'aafm_denied_term_meta_keys', null, false );
}

/**
 * Sample up to 50 distinct, non-hard-blocked meta keys present on posts of the allowlisted
 * types - the "Detected on your exposed types" chip source for the selector.
 *
 * One read-only, prepared query (dynamic IN of bound %s placeholders for the exposed types),
 * scoped to the most recent posts of those types via a bounded derived table so the postmeta
 * scan stays bounded on a very large site, filtered against the hard-block, sliced to 50, cached
 * 5 minutes in a best-effort transient. Purely cosmetic: the cache is advisory and the allowlist
 * gate never trusts this list.
 *
 * @return list<string>
 */
function aafm_detected_meta_keys(): array {
	$cached = get_transient( 'aafm_detected_meta_keys' );
	if ( is_array( $cached ) ) {
		return array_values( array_map( 'strval', $cached ) );
	}
	global $wpdb;
	$types = aafm_allowed_post_types();
	if ( empty( $types ) ) {
		return array();
	}
	$ph = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	// $ph is a list of %s placeholders, the type values are bound via prepare() below.
	// Join postmeta against a bounded derived table of the most recent posts of the exposed types
	// rather than every such post. Without the bound, DISTINCT + ORDER BY on postmeta materialise
	// the whole set before the outer LIMIT can trim it, so the LIMIT never bounds the work and the
	// scan is proportional to the entire postmeta table on a very large site. The derived table's
	// own LIMIT caps that scan; on any normal site (far fewer than 5000 posts of the exposed types)
	// the result is identical, matching the "sample" this list has always been. A derived table is
	// used, not an IN (... LIMIT), because a LIMIT inside an IN subquery is not portable across the
	// supported MySQL/MariaDB versions.
	//
	// This used to be a bare $wpdb->get_col(), which hands back the PREVIOUS query's column when
	// this one fails. Routed through aafm_wpdb_col(): a failed read reports no keys rather than a
	// stale, unrelated set - this list is only ever an admin-side suggestion an operator narrows
	// from, never a gate, so the safe direction on failure is the same "suggest nothing" an
	// ineligible post-type list already returns above.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	$view = aafm_wpdb_col( $wpdb->prepare( "SELECT DISTINCT pm.meta_key FROM {$wpdb->postmeta} pm INNER JOIN ( SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($ph) ORDER BY ID DESC LIMIT 5000 ) p ON p.ID = pm.post_id ORDER BY pm.meta_key ASC LIMIT 200", $types ) );
	$rows = $view['ok'] ? $view['value'] : array();
	$keys = array_map( 'strval', (array) $rows );
	$keys = array_values( array_filter( $keys, static fn( string $k ): bool => ! aafm_hard_blocked_meta_key( $k ) ) );
	$keys = array_slice( $keys, 0, 50 );
	set_transient( 'aafm_detected_meta_keys', $keys, 5 * MINUTE_IN_SECONDS );
	return $keys;
}

/**
 * Write a paired exposed/deny option pair through the three-stage sequence that keeps every
 * intermediate state at least as strict as the state before the request, even when the same
 * request narrows BOTH lists at once.
 *
 * The earlier fix (deny always written before exposed) is not direction-aware: it only protects
 * a request that ADDS to deny or REMOVES from exposed. A request that REMOVES a key from deny
 * and REMOVES it from exposed in the same submission (the bundled UI can post both fields
 * together) is a live counter-example: if the exposed write fails after the deny write already
 * dropped the key, the key ends up off deny and still on the old exposed list - reachable, when
 * both edits meant to make it unreachable. The three stages below stay deny-monotonic at every
 * point in between:
 *
 *   1. deny := union(old deny, new deny) - never narrower than either list, so nothing either
 *      side wanted denied is ever briefly undenied.
 *   2. exposed := new exposed - if this fails, deny is still the stage-1 union, which already
 *      denies everything the old or the new state wanted denied.
 *   3. deny := new deny - narrows deny down to what was actually requested; if this fails, deny
 *      simply stays at the stage-1 union instead of reaching its final, narrower value.
 *
 * The "old deny" half of the union is read here, authoritatively, from the database row itself
 * rather than accepted as a caller-supplied snapshot. The getters
 * (aafm_denied_meta_keys() and its user/term siblings) both trust a cache-backed get_option()
 * and strip the `*` deny-all sentinel for display purposes, so a caller-supplied snapshot could
 * either be stale (a persistent cache still answering for a since-changed row) or silently drop
 * a live deny-all - either way the stage-1 union would be built from a narrower list than what
 * is actually stored, and stage 1 could then certify a union that is itself wider than the
 * pre-request state. Reading the raw row directly, sentinel included, keeps the union at least
 * as strict as whatever is really in the database right now.
 *
 * The "old deny" read above must not treat a failed
 * read (db_error) the same as a genuinely empty/absent row - that would build the stage-1 union
 * from an empty old-deny list, silently dropping whatever was actually denied before this
 * request, the same direction of mistake the OAuth migration reads had. This is a WRITE path, not
 * a live authorization read, but the fail-safe direction is the same reasoning as
 * aafm_ability_allowed_for_principal() (includes/allowlist.php): when the existing state cannot be
 * certified, refuse rather than proceed on an assumed-empty state.
 *
 * @param string            $deny_option    Deny-list option name.
 * @param string            $exposed_option Exposed-list option name.
 * @param array<int,string> $new_deny       Requested deny list.
 * @param array<int,string> $new_exposed    Requested exposed list.
 * @return int 0 on full success; 1, 2, or 3 naming the stage that failed to certify.
 */
function aafm_paired_meta_write_three_stage( string $deny_option, string $exposed_option, array $new_deny, array $new_exposed ): int {
	$views = aafm_read_option_views( $deny_option );
	if ( $views['db_error'] ) {
		return 1;
	}
	$old_deny = ( $views['db_found'] && is_array( $views['db_value'] ) ) ? array_map( 'strval', $views['db_value'] ) : array();

	$union = array_values( array_unique( array_merge( $old_deny, $new_deny ) ) );

	if ( ! aafm_update_option_verified( $deny_option, $union ) ) {
		return 1;
	}
	if ( ! aafm_update_option_verified( $exposed_option, $new_exposed ) ) {
		return 2;
	}
	if ( ! aafm_update_option_verified( $deny_option, $new_deny ) ) {
		return 3;
	}
	return 0;
}

/**
 * Save one exposed/deny meta-key pair (post, user or term meta) through the three-stage write.
 * The caller owns the nonce and capability checks.
 *
 * The exposed list and the deny list are persisted together so the UI can never report "Saved"
 * while one of the two writes silently failed. A deny field missing from $posted reads as an
 * empty list, which clears it; aafm_ajax_save_abilities_page() refuses that shape before it gets
 * here.
 *
 * @param string              $kind             'post', 'user' or 'term'.
 * @param array<string,mixed> $posted           The $_POST payload, already unslashed by the caller.
 * @param bool                $refuse_additions Write nothing when the pair would widen: the exposed list
 *                                              gains a key (unless the stored list is already `*`), the
 *                                              deny list loses one (unless the request is `*`), or
 *                                              either stored list cannot be read.
 * @return array{ok:bool,message:string,data:array<string,mixed>}
 */
function aafm_save_meta_pair_section( string $kind, array $posted, bool $refuse_additions = false ): array {
	$kinds   = array(
		'post' => array(
			'exposed_fn'    => 'aafm_sanitize_allowed_meta_keys_input',
			'denied_fn'     => 'aafm_sanitize_denied_meta_keys_input',
			'exposed_opt'   => 'aafm_allowed_meta_keys',
			'denied_opt'    => 'aafm_denied_meta_keys',
			'exposed_label' => __( 'Exposed post meta keys', 'agent-abilities-for-mcp' ),
			'denied_label'  => __( 'Denied post meta keys', 'agent-abilities-for-mcp' ),
			'exposed_key'   => 'meta_keys',
			'denied_key'    => 'deny_meta_keys',
		),
		'user' => array(
			'exposed_fn'    => 'aafm_sanitize_exposed_user_meta_keys_input',
			'denied_fn'     => 'aafm_sanitize_denied_user_meta_keys_input',
			'exposed_opt'   => 'aafm_exposed_user_meta_keys',
			'denied_opt'    => 'aafm_denied_user_meta_keys',
			'exposed_label' => __( 'Exposed user meta keys', 'agent-abilities-for-mcp' ),
			'denied_label'  => __( 'Denied user meta keys', 'agent-abilities-for-mcp' ),
			'exposed_key'   => 'exposed_user_meta_keys',
			'denied_key'    => 'denied_user_meta_keys',
		),
		'term' => array(
			'exposed_fn'    => 'aafm_sanitize_exposed_term_meta_keys_input',
			'denied_fn'     => 'aafm_sanitize_denied_term_meta_keys_input',
			'exposed_opt'   => 'aafm_exposed_term_meta_keys',
			'denied_opt'    => 'aafm_denied_term_meta_keys',
			'exposed_label' => __( 'Exposed term meta keys', 'agent-abilities-for-mcp' ),
			'denied_label'  => __( 'Denied term meta keys', 'agent-abilities-for-mcp' ),
			'exposed_key'   => 'exposed_term_meta_keys',
			'denied_key'    => 'denied_term_meta_keys',
		),
	);
	$c       = $kinds[ $kind ];
	$exposed = $c['exposed_fn']( $posted );
	$denied  = $c['denied_fn']( $posted );

	$before = aafm_stored_option_list( $c['exposed_opt'] );
	if ( $refuse_additions ) {
		$before_denied = aafm_stored_option_list( $c['denied_opt'] );
		// A stored exposed `*` already covers every key the request names, and a requested deny `*`
		// already refuses every key the request drops, so neither set difference is a widening then.
		if (
			null === $before
			|| null === $before_denied
			|| ( ! in_array( '*', $before, true ) && array() !== array_diff( $exposed, $before ) )
			|| ( ! in_array( '*', $denied, true ) && array() !== array_diff( $before_denied, $denied ) )
		) {
			return aafm_section_held( $c['exposed_label'] );
		}
	}

	// Verified, not a bare update_option(): these two options gate which meta an agent can read or
	// write, so a stale persistent object cache silently keeping the old list live
	// must be reported as a failed save, not a success. The three-stage write order keeps every
	// intermediate state at least as strict as before this request, even when it narrows both
	// lists at once.
	$stage = aafm_paired_meta_write_three_stage( $c['denied_opt'], $c['exposed_opt'], $denied, $exposed );
	if ( 1 === $stage ) {
		aafm_log_ability_persist_failure( $c['denied_opt'], $c['denied_label'] );
		return aafm_section_failed( aafm_switch_not_persisted_message( $c['denied_label'] ) );
	}
	if ( 2 === $stage ) {
		aafm_log_ability_persist_failure( $c['exposed_opt'], $c['exposed_label'] );
		return aafm_section_failed( aafm_paired_write_partial_failure_message( $c['denied_label'], $c['exposed_label'] ) );
	}
	// The exposed list landed in stages 0 and 3.
	aafm_log_exposed_list_change( $c['exposed_opt'], $c['exposed_label'], $before, $exposed );
	if ( 3 === $stage ) {
		aafm_log_ability_persist_failure( $c['denied_opt'], $c['denied_label'] );
		return aafm_section_failed( aafm_paired_write_partial_failure_message( $c['exposed_label'], $c['denied_label'] ) );
	}
	if ( 'post' === $kind ) {
		delete_transient( 'aafm_detected_meta_keys' );
	}
	return array(
		'ok'      => true,
		'message' => '',
		'data'    => array(
			$c['exposed_key'] => $exposed,
			$c['denied_key']  => $denied,
		),
	);
}

/**
 * AJAX: save every section of the Abilities tab the request names, in one request.
 *
 * The request lists the sections it carries in aafm_sections[] and each one is written through its
 * own section function. A section that is not named is never read
 * or written. A named section whose fields are missing or the wrong type is refused rather than
 * read as empty (a missing deny field would otherwise clear the deny list); an empty list is sent
 * as a textarea's empty string or as a list field's single empty entry.
 *
 * Sections that only narrow (remove an exposed key, a content type or an ability, add a deny
 * entry, or change nothing) are written first, in the order of the table below. Sections that
 * would widen (add an exposed key, a content type or an ability, or drop a deny entry) are written
 * after them in the same order, the meta pairs (gates) before content types and enabled abilities
 * (doors), and only while every section so far has saved: once any section has not saved, every
 * widening section left is held back (aafm_section_held()). A widening is never written over a
 * narrowing that did not land. A section that both widens and narrows is held whole. A failed
 * section does not stop the narrowing ones. The answer has one result per named section, in table
 * order.
 *
 * @return void
 */
function aafm_ajax_save_abilities_page(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	$posted = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
	$named  = ( isset( $posted['aafm_sections'] ) && is_array( $posted['aafm_sections'] ) ) ? array_map( 'sanitize_key', $posted['aafm_sections'] ) : array();

	$table = array(
		'meta_keys'      => array(
			array(
				'aafm_meta_keys'      => 'is_string',
				'aafm_deny_meta_keys' => 'is_string',
			),
			static fn( array $p, bool $hold ): array => aafm_save_meta_pair_section( 'post', $p, $hold ),
		),
		'user_meta_keys' => array(
			array(
				'aafm_exposed_user_meta_keys' => 'is_string',
				'aafm_denied_user_meta_keys'  => 'is_string',
			),
			static fn( array $p, bool $hold ): array => aafm_save_meta_pair_section( 'user', $p, $hold ),
		),
		'term_meta_keys' => array(
			array(
				'aafm_exposed_term_meta_keys' => 'is_string',
				'aafm_denied_term_meta_keys'  => 'is_string',
			),
			static fn( array $p, bool $hold ): array => aafm_save_meta_pair_section( 'term', $p, $hold ),
		),
		'post_types'     => array(
			array( 'aafm_post_types' => 'is_array' ),
			'aafm_save_post_types_section',
		),
		'abilities'      => array(
			array(
				'aafm_abilities' => 'is_array',
				'aafm_scope'     => 'is_array',
			),
			'aafm_save_abilities_section',
		),
	);

	$results = array();
	$run     = array();
	$failed  = false;
	foreach ( $table as $key => $section ) {
		if ( ! in_array( $key, $named, true ) ) {
			continue;
		}
		$complete = true;
		foreach ( $section[0] as $field => $is_type ) {
			$complete = $complete && isset( $posted[ $field ] ) && $is_type( $posted[ $field ] );
		}
		if ( $complete ) {
			$run[ $key ] = $section[1];
			continue;
		}
		$results[ $key ] = aafm_section_failed( __( 'This section was not saved because the request was incomplete. Reload the page and try again.', 'agent-abilities-for-mcp' ) );
		$failed          = true;
	}

	// Pass 1: every section that does not widen anything is written, in table order. A section that
	// would widen (add an ability, a content type or an exposed key, or drop a deny entry) comes
	// back held and writes nothing, because a narrowing in another section may be what makes the
	// widening safe and that narrowing has not landed yet. A lone section has nothing to wait for
	// and is written as it always was, unless a section that was never written has already failed.
	$defer = count( $run ) > 1;
	foreach ( $run as $key => $section_fn ) {
		$results[ $key ] = $section_fn( $posted, $defer || $failed );
		$failed          = $failed || ( ! $results[ $key ]['ok'] && empty( $results[ $key ]['held'] ) );
	}

	// Pass 2: the widening sections, in table order (gates before doors), but only while every
	// section so far has saved. The first one that does not save holds the rest.
	foreach ( $run as $key => $section_fn ) {
		if ( $failed || empty( $results[ $key ]['held'] ) ) {
			continue;
		}
		$results[ $key ] = $section_fn( $posted, false );
		$failed          = ! $results[ $key ]['ok'];
	}

	$sections = array();
	foreach ( array_keys( $table ) as $key ) {
		if ( isset( $results[ $key ] ) ) {
			$sections[ $key ] = array_diff_key( $results[ $key ], array( 'held' => true ) );
		}
	}

	if ( $failed ) {
		wp_send_json_error( array( 'sections' => $sections ) );
	}
	wp_send_json_success( array( 'sections' => $sections ) );
}

/**
 * Contribute suggested privacy-policy text describing what an exposed content type leaks.
 *
 * Covers every PII surface the plugin can expose once an operator opts into it: content-type
 * fields and their meta keys (the original scope), user data if user abilities are enabled,
 * WooCommerce customer/order data if that integration is enabled (billing/shipping address,
 * phone, and order history - see includes/abilities/woocommerce/customers.php), and ACF field
 * values if that integration is enabled (which read/write directly and bypass the post-meta
 * allowlist entirely - see includes/abilities/acf-integration.php).
 *
 * @return void
 */
function aafm_register_privacy_policy_content(): void {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	$content = wp_kses_post(
		'<p>' . __( 'When an administrator exposes a content type to AI agents through Agent Abilities for MCP, an authenticated agent can read that type\'s title, slug, excerpt, status, permalink, publish/modified dates, and author id. If an administrator also exposes specific meta keys, an agent can read and change those keys\' values on any post it is allowed to edit. Protected keys (those prefixed with an underscore) and authentication-related keys can never be exposed. Only expose content types and meta keys whose values do not hold personal data.', 'agent-abilities-for-mcp' ) . '</p>'
		. '<p>' . __( 'If user abilities are enabled, an agent can read a user\'s display name, email, roles, and post count, plus any exposed user meta. If the WooCommerce integration is enabled, an agent can read and, depending on which abilities are turned on, write customer and order data, including full billing and shipping addresses, phone number, and order/purchase history. If the ACF (or SCF) integration is enabled, an agent can read and write ACF field values directly; ACF fields are a separate surface from the meta-key allowlist above and are not filtered by it.', 'agent-abilities-for-mcp' ) . '</p>'
		. '<p>' . __( 'If the redirect tools are enabled, an agent can read your stored redirects and the addresses visitors requested that were not found, as recorded by your redirect plugin, with query strings removed and anything that looks like a secret token replaced. Not-found addresses can contain personal data that visitors typed into a URL. If the backup tools are enabled, an agent can read the dates, sizes, storage locations and check results of your UpdraftPlus backups, never file names or paths. When a backup tool runs or the backup gate is on, the plugin reads the database backup file on this server to compute a checksum, keeps only the result, and sends nothing anywhere. If the page cache tools are enabled, an agent can ask your cache plugins to purge one post, one URL or the whole cache, and those plugins may send requests of their own. The activity log records, for each tool call, the tool, the acting user and the source IP address, for the number of days set under Settings (30 by default).', 'agent-abilities-for-mcp' ) . '</p>'
		. '<p>' . aafm_privacy_policy_change_history_text() . '</p>'
	);
	wp_add_privacy_policy_content( __( 'Agent Abilities for MCP', 'agent-abilities-for-mcp' ), $content );
}

/**
 * AJAX: clear the activity log.
 *
 * Clearing is itself a security-relevant action - a manage_options user (or an attacker who
 * has reached that capability) can otherwise wipe the audit trail without leaving any trace
 * that it happened. Write one final row into the freshly emptied log recording who cleared it
 * and when, so the log is never completely silent about its own history (L4).
 *
 * @return void
 */
function aafm_ajax_clear_log(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	if ( ! aafm_clear_activity_log() ) {
		wp_send_json_error( array( 'message' => __( 'Could not clear the activity log. Please try again.', 'agent-abilities-for-mcp' ) ) );
	}
	if ( ! aafm_log_activity_cleared_marker() ) {
		wp_send_json_error( array( 'message' => __( 'The activity log was cleared, but the clear could not be recorded. Please try again.', 'agent-abilities-for-mcp' ) ) );
	}
	// The emptied view shows "entries, keeping ..." under its zero count; the server words it.
	wp_send_json_success( array( 'count_note' => aafm_activity_count_note( 0, aafm_log_retention_days() ) ) );
}

/**
 * Write a tamper-evident marker row recording that the activity log was cleared.
 *
 * Shared by the direct "Clear log" action and aafm_reset_plugin() (which also empties the
 * log), so either path leaves the same trace: who cleared it and when. The row says what it is
 * in its event_type, which is the column that exists for that. It also keeps a synthetic
 * ability name that can never collide with a real ability (the ability column is free text,
 * not registry-validated) - not because that is still how the row is identified, but because
 * markers written before schema v5 have no event_type, and keeping the name means an operator's
 * old and new markers still read as the same event.
 *
 * @return bool True when the marker row was actually inserted: a failed
 *              insert here would otherwise leave the freshly emptied log with no tamper
 *              evidence at all while the caller still reported success.
 */
function aafm_log_activity_cleared_marker(): bool {
	$user = wp_get_current_user();
	return aafm_log_activity(
		array(
			'ability'           => 'aafm/activity-log-cleared',
			'principal_user_id' => (int) $user->ID,
			'principal_login'   => $user->user_login ? (string) $user->user_login : '',
			'status'            => 'success',
			'event_type'        => 'log_cleared',
			'detail'            => __( 'Activity log cleared', 'agent-abilities-for-mcp' ),
		)
	) > 0;
}

/**
 * Write one audit row per ability whose enabled state changed.
 *
 * Toggling an ability is what makes it reachable at all, and until now that moment left no trace:
 * only calls were logged, never the enable. After an incident the question is usually "when did
 * this become reachable, and who made it so", and this is the row that answers it. Both directions
 * are recorded, because an ability being switched off is equally part of the timeline.
 *
 * Only changed abilities produce a row, so a re-save with no edits writes nothing and a bulk
 * "enable all" writes one row per ability it actually turned on.
 *
 * @param array<int,string> $before Enabled ability names before the save.
 * @param array<int,string> $after  Enabled ability names after the save.
 * @return int Number of rows written.
 */
function aafm_log_ability_toggle_diff( array $before, array $after ): int {
	$enabled  = array_diff( $after, $before );
	$disabled = array_diff( $before, $after );
	if ( empty( $enabled ) && empty( $disabled ) ) {
		return 0;
	}

	$user    = wp_get_current_user();
	$written = 0;

	$changes = array(
		'ability_enabled'  => $enabled,
		'ability_disabled' => $disabled,
	);

	foreach ( $changes as $event => $names ) {
		foreach ( $names as $name ) {
			$detail = 'ability_enabled' === $event
				/* translators: %s: ability name. */
				? sprintf( __( 'Enabled %s', 'agent-abilities-for-mcp' ), (string) $name )
				/* translators: %s: ability name. */
				: sprintf( __( 'Disabled %s', 'agent-abilities-for-mcp' ), (string) $name );

			aafm_log_activity(
				array(
					'ability'           => (string) $name,
					'principal_user_id' => (int) $user->ID,
					'principal_login'   => $user->user_login ? (string) $user->user_login : '',
					'status'            => 'success',
					'event_type'        => $event,
					'detail'            => $detail,
				)
			);
			++$written;
		}
	}

	return $written;
}

/**
 * Write one audit row per locked ability a save attempted to enable.
 *
 * Called by aafm_set_enabled_abilities() with the locked names it just stripped and that were
 * genuinely new (not already sitting in the option). A locked ability has no rendered checkbox
 * (see aafm_render_ability_row() and aafm_render_integration_ability_row()), so its name arriving
 * here means the request bypassed the UI - a forged POST, a stale cached form, or a bug like the
 * one this replaces: the Integrations tab used to skip the lock branch, save the name, and log it
 * as a real "Enabled" event even though it was never actually reachable. A refused attempt is
 * still security signal, so it is recorded explicitly rather than left silent.
 *
 * The detail names the ACTUAL cause per name. This row exists to record the forged/stale
 * POST event, so a hardcoded "(high-risk locked)" was a false statement whenever the real refusal
 * came from read-only mode. When no reason is supplied it is resolved per name through
 * aafm_ability_lock_reason(), whose read-only-first precedence already answers "which switch is
 * actually holding this down". Native aafm/* names only on that path - a bridged caller passes
 * its own reason explicitly, because aafm_ability_lock_reason() must never see a bridged slug
 * (see its docblock).
 *
 * @param array<int,string> $blocked Locked ability names a save just attempted to enable.
 * @param string|null       $reason  Lock reason for every name ('read_only' or 'high_risk'), or
 *                                   null to resolve per name via aafm_ability_lock_reason().
 * @return int Number of rows written.
 */
function aafm_log_blocked_ability_enables( array $blocked, ?string $reason = null ): int {
	if ( empty( $blocked ) ) {
		return 0;
	}

	$user    = wp_get_current_user();
	$written = 0;

	foreach ( $blocked as $name ) {
		$cause = null === $reason ? aafm_ability_lock_reason( (string) $name ) : $reason;
		if ( 'read_only' === $cause ) {
			/* translators: %s: ability name. */
			$detail = sprintf( __( 'Blocked %s (read-only mode)', 'agent-abilities-for-mcp' ), (string) $name );
		} elseif ( 'high_risk' === $cause ) {
			/* translators: %s: ability name. */
			$detail = sprintf( __( 'Blocked %s (high-risk locked)', 'agent-abilities-for-mcp' ), (string) $name );
		} else {
			// The lock lifted between the strip and this log call, or an unknown reason string:
			// still record the refusal, just without asserting a cause that no longer holds.
			/* translators: %s: ability name. */
			$detail = sprintf( __( 'Blocked %s (locked)', 'agent-abilities-for-mcp' ), (string) $name );
		}

		aafm_log_activity(
			array(
				'ability'           => (string) $name,
				'principal_user_id' => (int) $user->ID,
				'principal_login'   => $user->user_login ? (string) $user->user_login : '',
				'status'            => 'denied',
				'event_type'        => 'ability_enable_blocked',
				'detail'            => $detail,
			)
		);
		++$written;
	}

	return $written;
}

/**
 * AJAX: return one page of activity rows for a given page number and filter set.
 *
 * Server-side paging and filtering so the table never has to load tens of thousands of rows
 * into the DOM. The request is reduced to the known, valid filters by
 * aafm_activity_filters_from_request() (status, user, connection, tool, plugin, dates, search, one
 * row); the page number is clamped to the filtered total. Returns flat row values for the JS
 * renderer plus the paging state it needs to update the pager, and the 7-day summary when the
 * request sets with_summary. Read-only - never touches state.
 *
 * @return void
 */
function aafm_ajax_get_log_page(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
	$posted  = wp_unslash( $_POST );
	$filters = aafm_activity_filters_from_request( is_array( $posted ) ? $posted : array() );
	$filter  = isset( $filters['status'] ) ? (string) $filters['status'] : 'all';

	$per_page    = aafm_activity_page_size();
	$total       = aafm_activity_count_matching( $filters );
	$total_pages = max( 1, (int) ceil( $total / $per_page ) );

	// An array or other non-string value is ignored rather than cast.
	$page = isset( $posted['page'] ) && is_string( $posted['page'] ) ? absint( $posted['page'] ) : 1;
	$page = min( max( 1, $page ), $total_pages );

	$rows = aafm_query_activity(
		array_merge(
			$filters,
			array(
				'per_page' => $per_page,
				'page'     => $page,
			)
		)
	);

	$data = array(
		'rows'        => aafm_activity_rows_data( $rows ),
		'page'        => $page,
		'total_pages' => $total_pages,
		'total'       => $total,
		'count_note'  => aafm_activity_count_note( $total, aafm_log_retention_days() ),
		'filter'      => $filter,
		'filtered'    => array() !== $filters,
	);
	if ( ! empty( $posted['with_summary'] ) ) {
		$data['summary'] = aafm_activity_summary_view( aafm_activity_summary() );
	}
	wp_send_json_success( $data );
}

/**
 * The admin_post handler that streams the activity log as a CSV download.
 *
 * Not AJAX - a browser navigation to admin-post.php so the response can be a file download rather
 * than JSON. Nonce and capability are checked the same way the AJAX handlers on this page are,
 * just via check_admin_referer() (GET-safe) instead of check_ajax_referer(). The actual export is
 * aafm_export_activity_csv(), kept separate so it is testable without a request.
 *
 * @return void
 */
function aafm_handle_export_activity_log(): void {
	// Capability first, then nonce - the WordPress convention, and not just style here: with the
	// nonce checked first, an unauthenticated or under-privileged caller got a nonce failure
	// ("link expired") instead of an authorization failure, which is the wrong refusal reason to
	// show them even though aafm_export_activity_csv() was never reachable either way.
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'aafm_admin' );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
	$request = wp_unslash( $_GET );
	$filters = aafm_activity_filters_from_request( is_array( $request ) ? $request : array() );

	$filename = sanitize_file_name(
		get_bloginfo( 'name' ) . '-activity-log-' . gmdate( 'Y-m-d' ) . '.csv'
	);

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

	aafm_export_activity_csv( $filters );
	exit;
}

/**
 * Column headers for the activity log table, in render order.
 *
 * The single list backing both the server-rendered <thead> and the AJAX row shape's expected
 * column count (see ActivityTabTest), so a future column change cannot silently desync the
 * header from either row renderer - the HTML row builder and the JS renderer fed by
 * aafm_activity_rows_data() both have to produce exactly one cell per entry here.
 *
 * @return array<int,string> Translated column labels, in display order.
 */
function aafm_activity_log_headers(): array {
	return array(
		__( 'Time (UTC)', 'agent-abilities-for-mcp' ),
		__( 'Principal', 'agent-abilities-for-mcp' ),
		__( 'Connection', 'agent-abilities-for-mcp' ),
		__( 'Event', 'agent-abilities-for-mcp' ),
		__( 'Detail', 'agent-abilities-for-mcp' ),
		__( 'Status', 'agent-abilities-for-mcp' ),
		__( 'Duration', 'agent-abilities-for-mcp' ),
		__( 'IP', 'agent-abilities-for-mcp' ),
		__( 'Arg keys', 'agent-abilities-for-mcp' ),
	);
}

/**
 * Normalize activity rows to a flat, JSON-safe shape for the client renderer.
 *
 * The JS builds each table cell with textContent (never innerHTML), so this exposes plain values,
 * not markup - including for the detail column's link. `detail` is the raw text; `detail_link`
 * is null when the detail carries no linkable identifier, or the before/id/url/after parts a
 * renderer can assemble into an anchor without ever concatenating untrusted text into HTML. Only
 * the columns the table shows are exposed; the log holds argument KEYS (never values), a
 * REMOTE_ADDR source IP, and since v5 a short detail string: an allowlisted identifier, a
 * WP_Error code, or a crash's class name and file:line (aafm_build_activity_detail_from_exception()).
 * A code returned by a bridged foreign ability is prefixed `foreign:` and kept only when it is
 * a short key-shaped string, never its message, so there is no free text to strip beyond that.
 *
 * @param array<int,array<string,mixed>> $rows Rows from aafm_query_activity().
 * @return array<int,array{id:int,time:string,time_title:string,principal:string,connection:string,ability:string,detail:string,detail_link:?array<string,mixed>,status:string,variant:string,duration:string,ip:string,arg_keys:string}>
 */
function aafm_activity_rows_data( array $rows ): array {
	$names = aafm_activity_connection_names( array_column( $rows, 'client_id' ) );
	$out   = array();
	foreach ( $rows as $row ) {
		$view               = aafm_activity_row_view( $row, $names );
		$view['time_title'] = aafm_activity_time_title( $view['time'] );
		$out[]              = $view;
	}
	return $out;
}

/**
 * The log time cell's title: the stored UTC time plus the same moment in the site's timezone, so
 * the PHP rows and the script-built rows (paging, Live) show one preformatted value.
 *
 * @param string $utc Stored UTC datetime.
 * @return string '' for an empty value; the value alone when it cannot be read as a date.
 */
function aafm_activity_time_title( string $utc ): string {
	$local = aafm_format_admin_datetime( $utc );
	if ( '' === $local || $local === $utc ) {
		return $utc;
	}
	/* translators: 1: stored UTC date and time, 2: the same moment in the site's timezone. */
	return sprintf( __( '%1$s UTC, %2$s site time', 'agent-abilities-for-mcp' ), $utc, $local );
}

/**
 * The admin tab slugs → labels, shared by menu registration and the page renderer.
 *
 * @return array<string,string>
 */
function aafm_admin_tabs(): array {
	return array(
		'dashboard'    => __( 'Dashboard', 'agent-abilities-for-mcp' ),
		'connection'   => __( 'Connection', 'agent-abilities-for-mcp' ),
		'abilities'    => __( 'Abilities', 'agent-abilities-for-mcp' ),
		'playbooks'    => __( 'Playbooks', 'agent-abilities-for-mcp' ),
		'integrations' => __( 'Integrations', 'agent-abilities-for-mcp' ),
		// Says who made these tools: the other plugins registered them themselves, while the
		// Integrations tab holds tools this plugin ships for them. The label renders twice, in the
		// on-page tab strip and in the wp-admin submenu, so it stays short.
		'bridge'       => __( 'Plugins\' own tools', 'agent-abilities-for-mcp' ),
		'settings'     => __( 'Settings', 'agent-abilities-for-mcp' ),
		'activity'     => __( 'Activity Log', 'agent-abilities-for-mcp' ),
		'changes'      => __( 'Changes', 'agent-abilities-for-mcp' ),
		'help'         => __( 'Help', 'agent-abilities-for-mcp' ),
	);
}

/**
 * Print the page header first on admin_notices, so it stands above every notice on our page.
 *
 * Core fires that hook before the page callback, and only its script moves the notices below a
 * page's heading. Printing the header on the hook gives the right order without a script.
 *
 * @return void
 */
function aafm_print_page_header_above_notices(): void {
	global $hook_suffix;
	if ( 'toplevel_page_agent-abilities-for-mcp' !== $hook_suffix || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	aafm_render_page_header();
	aafm_page_header_printed( true );
}

/**
 * Whether the header is already on the page. Reading it clears it, so one print covers one page.
 *
 * @param bool $set Record that the header was printed.
 * @return bool
 */
function aafm_page_header_printed( bool $set = false ): bool {
	static $printed = false;

	$was     = $printed;
	$printed = $set;
	return $was;
}

/**
 * Render the page header in its own wrapper: logo, title, status pills and support links.
 *
 * @return void
 */
function aafm_render_page_header(): void {
	$adapter_version = aafm_loaded_adapter_version();
	if ( null !== $adapter_version ) {
		$pill_class = 'aafm-pill aafm-pill-success';
		$pill_label = __( 'Endpoint live', 'agent-abilities-for-mcp' );
	} else {
		$pill_class = 'aafm-pill aafm-pill-warn';
		$pill_label = __( 'Adapter not loaded', 'agent-abilities-for-mcp' );
	}

	echo '<div class="wrap aafm-wrap aafm-head-wrap">';

	// Header: title + lede on the left; the status pills and the support links on the right.
	echo '<div class="aafm-page-head">';
	// The logo in its colours for a dark background. Decorative: the name follows in the h1.
	echo wp_kses(
		'<svg class="aafm-page-head-logo" viewBox="0 0 256 256" aria-hidden="true" focusable="false"><path fill="#f0f6fc" d="M21.7 224C17.2 224 14.3 219.3 16.3 215.3L106.3 35.3C107.4 33.3 109.4 32 111.7 32L144.3 32C146.6 32 148.6 33.3 149.7 35.3L239.7 215.3C241.7 219.3 238.8 224 234.3 224L203.7 224C201.4 224 199.4 222.7 198.3 220.7L130.7 85.4C129.6 83.2 126.4 83.2 125.3 85.4L57.7 220.7C56.6 222.7 54.6 224 52.3 224Z"/><path fill="#72aee6" d="M78.1 224C74.4 224 72 220.1 73.6 216.8L117.6 128.8C118.5 127.1 120.2 126 122.1 126L133.9 126C135.8 126 137.5 127.1 138.4 128.8L182.4 216.8C184 220.1 181.6 224 177.9 224L149.1 224C147.2 224 145.5 222.9 144.6 221.2L130.7 193.4C129.6 191.2 126.4 191.2 125.3 193.4L111.4 221.2C110.5 222.9 108.8 224 106.9 224Z"/></svg>',
		aafm_svg_allowed_html()
	);
	echo '<div class="title-wrap">';
	echo '<h1>' . esc_html__( 'Agent Abilities for MCP', 'agent-abilities-for-mcp' ) . '</h1>';
	echo '<p class="aafm-page-lede">' . esc_html__( 'Give an AI agent scoped, audited access to this site. Nothing from this plugin is exposed until you turn it on, and every call to its tools is logged.', 'agent-abilities-for-mcp' ) . '</p>';
	echo '</div>';

	// Two pills, side by side: the site's exposure posture, then the endpoint state. The posture
	// pill states the posture ALWAYS, not only when something is restricted, and it renders here in
	// the page header rather than on the Abilities tab on purpose. That tab lists native abilities
	// only - no WooCommerce, no bridged - and a global switch sitting on a partial list reads as
	// scoped to that list, which is the exact mismatch that produced the 1.5.0 lock bug. This band
	// is the one element on the page whose scope is unambiguously everything.
	$posture = aafm_exposure_posture();
	echo '<div class="aafm-page-head-side">';
	echo '<span class="aafm-page-head-pills">';
	printf(
		'<span class="aafm-status-pill aafm-pill aafm-pill-warn" data-posture="paused"%1$s>%2$s</span>',
		aafm_pause_all() ? '' : ' hidden',
		esc_html__( 'Access paused', 'agent-abilities-for-mcp' )
	);
	// The label stays short (a listing caption quotes it); the title and the screen-reader text say
	// what it means, since "Read + write" alone reads as if everything were exposed.
	$posture_note = __( 'Shows what your settings allow. Only abilities you switched on are exposed through this plugin.', 'agent-abilities-for-mcp' );
	printf(
		'<span class="aafm-status-pill aafm-pill aafm-pill-%1$s" data-posture="%2$s" title="%4$s">%3$s<span class="screen-reader-text"> %5$s</span></span>',
		esc_attr( $posture['variant'] ),
		esc_attr( $posture['state'] ),
		esc_html( $posture['label'] ),
		esc_attr( $posture_note ),
		esc_html( $posture_note )
	);
	printf(
		'<span class="aafm-status-pill %1$s">%2$s</span>',
		esc_attr( $pill_class ),
		esc_html( $pill_label )
	);
	echo '</span>';

	// Support links: quiet and permanent, no admin-wide nag. They sit in the page head under the
	// pills, so the ten tabs below get the whole row (option A, 2026-11-13). Website is the
	// plugin's own home and leads, which keeps the two wordpress.org destinations next to each
	// other rather than split by it. A review helps the plugin's wordpress.org standing; Get Help
	// routes to the support forum. All three open in a new tab.
	//
	// Website reuses the existing chain-link glyph rather than adding an SVG - it is the standard
	// mark for "this goes somewhere else on the web", and the icon set has no globe.
	$ext_links = array(
		array(
			'href'  => 'https://agentabilitieswp.com',
			'icon'  => 'endpoint',
			'label' => __( 'Website', 'agent-abilities-for-mcp' ),
		),
		array(
			'href'  => 'https://wordpress.org/support/plugin/agent-abilities-for-mcp/reviews/#new-post',
			'icon'  => 'star',
			'label' => __( 'Review', 'agent-abilities-for-mcp' ),
		),
		array(
			'href'  => 'https://wordpress.org/support/plugin/agent-abilities-for-mcp/',
			'icon'  => 'lifebuoy',
			'label' => __( 'Get Help', 'agent-abilities-for-mcp' ),
		),
		array(
			'href'  => 'https://www.youtube.com/watch?v=Raih7X4QgP0',
			'icon'  => 'play',
			'label' => __( 'Watch the demo', 'agent-abilities-for-mcp' ),
		),
	);
	echo '<div class="aafm-nav-ext-group">';
	foreach ( $ext_links as $ext ) {
		echo wp_kses(
			sprintf(
				'<a href="%1$s" class="aafm-nav-ext" target="_blank" rel="noopener noreferrer">%2$s %3$s<span class="screen-reader-text">%4$s</span></a>',
				esc_url( $ext['href'] ),
				aafm_icon( $ext['icon'] ),
				esc_html( $ext['label'] ),
				esc_html__( '(opens in a new tab)', 'agent-abilities-for-mcp' )
			),
			aafm_admin_allowed_html()
		);
	}
	echo '</div>';
	echo '</div>'; // .aafm-page-head-side
	echo '</div>'; // .aafm-page-head
	echo '</div>'; // .aafm-head-wrap
}

/**
 * Render the page shell + the active tab.
 *
 * @return void
 */
function aafm_render_admin_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tabs = aafm_admin_tabs();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab routing, no state change.
	$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'dashboard';
	if ( ! isset( $tabs[ $active ] ) ) {
		$active = 'dashboard';
	}

	// Normally the header is already above the notices. Print it here when another plugin emptied
	// admin_notices, or when the hook never ran.
	if ( ! aafm_page_header_printed() ) {
		aafm_render_page_header();
	}

	echo '<div class="wrap aafm-wrap aafm-page-wrap">';

	// Core's script moves admin notices to just after this mark, between the header and the tabs.
	echo '<hr class="wp-header-end">';

	aafm_render_undo_notice();

	echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Plugin sections', 'agent-abilities-for-mcp' ) . '">';
	foreach ( $tabs as $slug => $label ) {
		echo wp_kses(
			sprintf(
				'<a href="%s" class="nav-tab %s" data-tab="%s"%s>%s %s<span class="aafm-dirty-dot" hidden aria-hidden="true"></span><span class="screen-reader-text aafm-dirty-sr" hidden>%s</span></a>',
				esc_url(
					add_query_arg(
						array(
							'page' => 'agent-abilities-for-mcp',
							'tab'  => $slug,
						),
						admin_url( 'admin.php' )
					)
				),
				esc_attr( $active === $slug ? 'nav-tab-active' : '' ),
				esc_attr( $slug ),
				$active === $slug ? ' aria-current="page"' : '',
				aafm_icon( $slug ),
				esc_html( $label ),
				esc_html__( 'Unsaved changes', 'agent-abilities-for-mcp' )
			),
			aafm_admin_allowed_html()
		);
	}
	echo '</nav>';

	switch ( $active ) {
		case 'connection':
			aafm_render_connection_tab();
			break;
		case 'abilities':
			aafm_render_abilities_tab();
			break;
		case 'playbooks':
			aafm_render_playbooks_tab();
			break;
		case 'integrations':
			aafm_render_integrations_tab();
			break;
		case 'bridge':
			aafm_render_bridge_directory();
			break;
		case 'settings':
			aafm_render_settings_tab();
			break;
		case 'activity':
			aafm_render_activity_tab();
			break;
		case 'changes':
			aafm_render_changes_tab();
			break;
		case 'help':
			aafm_render_help_tab();
			break;
		default:
			aafm_render_dashboard_tab();
	}

	// First-run onboarding: a self-gated modal that only renders when setup is neither finished
	// nor permanently dismissed (aafm_quickconnect_should_render()). It never changes state on load.
	aafm_quickconnect_render();

	echo '</div>';
}

/**
 * The ordered subject sub-tabs for the Abilities tab.
 *
 * Keys are the `subject` slugs each ability declares in the registry; values are the
 * display labels. Order here is the order the sub-tabs render in. A subject is only
 * shown if at least one registered ability claims it, so this map can safely list
 * subjects that have no abilities yet.
 *
 * @return array<string,string>
 */
function aafm_abilities_subjects(): array {
	return array(
		'content'    => __( 'Content', 'agent-abilities-for-mcp' ),
		'taxonomies' => __( 'Taxonomies & Terms', 'agent-abilities-for-mcp' ),
		'comments'   => __( 'Comments', 'agent-abilities-for-mcp' ),
		'users'      => __( 'Users', 'agent-abilities-for-mcp' ),
		'media'      => __( 'Media', 'agent-abilities-for-mcp' ),
		'site'       => __( 'Site & structure', 'agent-abilities-for-mcp' ),
	);
}

/**
 * Presentation-only sub-grouping for the single 'site' subject panel.
 *
 * The catalog keeps one 'site' subject (re-subjecting ~28 entries across six files would churn
 * a load-bearing contract the registry, MCP buckets, and tests all assert on). This map is
 * consulted ONLY when rendering the site panel, to split it into readable sub-groups. It never
 * changes any ability's registry subject. Search is mapped here by NAME even though its registry
 * subject is 'content', so the operator finds it where they expect it. Any site-subject ability
 * not listed here falls into a rendered "Other" group, so a future addition is never silently
 * dropped (the AbilitiesSaveTest guard enforces that).
 *
 * @return array<string,array{label:string,abilities:list<string>}> Group slug => label + ability names.
 */
function aafm_site_subgroups(): array {
	return array(
		'site_settings' => array(
			'label'     => __( 'Site settings', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/get-site-settings',
				'aafm/update-site-settings',
				'aafm/get-post-types',
				'aafm/get-taxonomies',
				'aafm/get-site-info',
				'aafm/list-playbooks',
				'aafm/get-playbook',
				'aafm/get-activity-log',
			),
		),
		'plugins'       => array(
			'label'     => __( 'Plugins', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/list-plugins',
			),
		),
		'themes'        => array(
			'label'     => __( 'Themes & styles', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/get-active-theme',
				'aafm/list-themes',
				'aafm/list-templates',
				'aafm/get-template',
				'aafm/update-template',
				'aafm/get-global-styles',
			),
		),
		'blocks'        => array(
			'label'     => __( 'Blocks', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/list-blocks',
				'aafm/list-block-types',
				'aafm/get-block-type',
				'aafm/get-block',
				'aafm/create-block',
				'aafm/update-block',
				'aafm/delete-block',
			),
		),
		'menus'         => array(
			'label'     => __( 'Menus', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/list-menus',
				'aafm/get-menu',
				'aafm/list-menu-items',
				'aafm/create-menu',
				'aafm/update-menu',
				'aafm/delete-menu',
				'aafm/create-menu-item',
				'aafm/update-menu-item',
				'aafm/delete-menu-item',
				'aafm/list-navigations',
				'aafm/update-navigation',
			),
		),
		'search'        => array(
			'label'     => __( 'Site search', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/search-content',
			),
		),
		'site_health'   => array(
			'label'     => __( 'Site health', 'agent-abilities-for-mcp' ),
			'abilities' => array(
				'aafm/site-health-status',
				'aafm/site-list-updates',
				'aafm/site-cron-status',
			),
		),
	);
}

/**
 * Render the Abilities tab: subject sub-tabs, each split Reads then Writes, all OFF by default.
 *
 * This is presentation only. Every checkbox across every sub-tab lives inside the one
 * form, so hidden panels still submit - the saved option stays a flat list of enabled
 * ability names regardless of which sub-tab was visible at save time.
 *
 * @return void
 */
function aafm_render_abilities_tab(): void {
	$registry = aafm_get_abilities_registry();
	$enabled  = aafm_get_enabled_abilities();

	// Bucket the registry by subject so each panel only walks its own abilities.
	$by_subject = array();
	foreach ( $registry as $name => $meta ) {
		$subject                  = (string) ( $meta['subject'] ?? '' );
		$by_subject[ $subject ][] = array( 'name' => (string) $name ) + $meta;
	}

	// Keep only subjects that actually have abilities, in the declared order.
	$subjects = array();
	foreach ( aafm_abilities_subjects() as $slug => $label ) {
		if ( ! empty( $by_subject[ $slug ] ) ) {
			$subjects[ $slug ] = $label;
		}
	}

	// Stats box - sits between the page nav and the sub-tabs, reusing the dashboard .aafm-stat
	// markup. Total reads the single source of truth (core + every integration manifest total),
	// the same function the Dashboard uses, so the two tabs can never disagree. Enabled counts
	// what the operator has turned on, labelled "of N".
	$ability_total   = aafm_available_ability_count();
	$ability_enabled = aafm_enabled_ability_count();
	echo '<div class="aafm-stat-grid aafm-abilities-stats">';
	aafm_render_stat_head( 'aafm-stat-abilities', __( 'Total abilities', 'agent-abilities-for-mcp' ), 'abilities' );
	printf( '<div class="stat-value">%s</div>', esc_html( number_format_i18n( $ability_total ) ) );
	echo '</div>';
	aafm_render_stat_head( 'aafm-stat-enabled', __( 'Enabled', 'agent-abilities-for-mcp' ), 'bolt' );
	// This stat aggregates core abilities plus every integration's total, so unlike the section
	// counts below it cannot be recomputed from this tab's own checkboxes after a save (the
	// integration abilities live on a different page load entirely). It carries its own class
	// so admin.js can set it directly from the AJAX response's authoritative total instead.
	printf(
		'<div class="stat-value"><span class="aafm-stat-enabled-num">%1$s</span> <small>%2$s</small></div>',
		esc_html( number_format_i18n( $ability_enabled ) ),
		esc_html(
			sprintf(
				/* translators: %d: total number of abilities in the catalog. */
				__( 'of %d', 'agent-abilities-for-mcp' ),
				$ability_total
			)
		)
	);
	echo '</div>';
	echo '</div>'; // .aafm-abilities-stats

	// Search field only - not the Bridge tab's whole filter component (no risk pills: the
	// operator asked for a search field, not a search tab, and this tab has a third risk
	// tier - destructive - the two-pill All/Read Only/Write group has no slot for anyway).
	// Reuses .aafm-integration-search for identical styling to the other tabs' search boxes.
	// Kept OUTSIDE the form: the form has a type="submit" Save button, and a search field
	// inside it would let Enter trigger a save instead of filtering.
	echo '<div class="aafm-integration-filter aafm-abilities-search">';
	// A placeholder is not a persistent accessible name - it disappears the
	// moment the field has a value, so a screen reader or voice-control user loses the field's
	// identity mid-search. Same visually-hidden <label for> pattern aafm_render_bridge_filter()
	// already uses for the same control shape.
	printf(
		'<label class="screen-reader-text" for="aafm-abilities-search">%s</label>',
		esc_html__( 'Search abilities', 'agent-abilities-for-mcp' )
	);
	printf(
		'<input type="search" id="aafm-abilities-search" class="aafm-integration-search" placeholder="%s" autocomplete="off">',
		esc_attr__( 'Search abilities…', 'agent-abilities-for-mcp' )
	);
	echo '<span id="aafm-abilities-search-status" class="aafm-muted" role="status" aria-live="polite"></span>';
	echo '</div>';

	echo '<form id="aafm-abilities-form" class="aafm-abilities">';
	wp_nonce_field( 'aafm_admin', 'aafm_nonce' );

	// This form (aafm_save_abilities_page) and the Integrations tab (aafm_save_abilities) both write the enabled list, but
	// each only renders the toggles for the subjects it owns. Declare the core subjects this form
	// owns via aafm_scope[] so the server preserves every persisted ability OUTSIDE that scope (the
	// integration abilities - WooCommerce, Yoast, ACF) from the stored option instead of treating a
	// save here as a full replace that drops them. Mirrors the Integrations form; resolved by
	// aafm_resolve_scoped_enabled_input(). $subjects is already the core subjects that have abilities.
	foreach ( array_keys( $subjects ) as $scope_subject ) {
		printf(
			'<input type="hidden" name="aafm_scope[]" value="%s">',
			esc_attr( (string) $scope_subject )
		);
	}

	$groups = array(
		'reads'  => __( 'Reads', 'agent-abilities-for-mcp' ),
		'writes' => __( 'Writes', 'agent-abilities-for-mcp' ),
	);

	$disclosures = aafm_ability_disclosures();

	// Expand the subject list into the display tabs that actually render. Every subject maps to one
	// display tab using its own slug, except 'site', which is split into the six site groups from
	// aafm_site_subgroups() - each becomes its own top-level chip + panel, taking the place the
	// single "Site & structure" chip used to hold (after 'media'). This is presentation only: no
	// ability's registry subject changes (the catalog-lock tests pin those). Each display tab is
	// { slug, label, rows } where rows are the ability entries to render under it.
	$display_tabs = aafm_abilities_display_tabs( $subjects, $by_subject, $registry );

	// Sub-tab bar - pill style (.aafm-subtabs); .aafm-subject-tab stays the JS hook the
	// toggle binds to and data-subject is the display-tab slug so panel switching keeps working.
	// Full WAI-ARIA tabs pattern: each tab carries a stable id + aria-controls pointing at its
	// panel, roving tabindex (only the active tab is in the tab sequence), and the JS adds
	// Arrow/Home/End handling. Each panel below carries the matching id + aria-labelledby.
	// "All" comes first and is the default view. It is not a second copy of the rows: it shows
	// every subject panel at once under its subject label, so each checkbox still renders once.
	$all_rows = array();
	foreach ( $display_tabs as $tab ) {
		$all_rows = array_merge( $all_rows, $tab['rows'] );
	}
	$first   = 'all';
	$all_tab = array(
		'label' => __( 'All', 'agent-abilities-for-mcp' ),
		'rows'  => $all_rows,
	);
	echo '<div class="aafm-subtabs aafm-subject-tabs" role="tablist" aria-label="' . esc_attr__( 'Ability subjects', 'agent-abilities-for-mcp' ) . '">';
	foreach ( array( 'all' => $all_tab ) + $display_tabs as $slug => $tab ) {
		$is_active = ( $slug === $first );
		$tab_id    = 'aafm-subject-tab-' . $slug;
		$panel_id  = 'aafm-subject-panel-' . $slug;
		printf(
			'<button type="button" class="aafm-subject-tab%1$s" role="tab" id="%2$s" aria-controls="%3$s" aria-selected="%4$s" tabindex="%5$s" data-subject="%6$s">%7$s <span class="count">%8$s</span></button>',
			$is_active ? ' is-active' : '',
			esc_attr( $tab_id ),
			esc_attr( $panel_id ),
			$is_active ? 'true' : 'false',
			$is_active ? '0' : '-1',
			esc_attr( $slug ),
			esc_html( $tab['label'] ),
			esc_html( (string) count( $tab['rows'] ) )
		);
	}
	echo '</div>';

	// The All tab's own panel holds only its bulk controls; the rows are the subject panels below.
	echo '<div class="aafm-subject-all" role="tabpanel" id="aafm-subject-panel-all" aria-labelledby="aafm-subject-tab-all">';
	aafm_render_abilities_bulk_toolbar( 'all', $all_rows );
	// The Total abilities card above counts integration abilities too; say where
	// the difference lives so the two numbers do not look like they disagree.
	$elsewhere = $ability_total - count( $all_rows );
	if ( $elsewhere > 0 ) {
		printf(
			'<p class="aafm-card-desc aafm-subject-all-note">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: number of built-in abilities listed here, 2: number of abilities listed on other tabs. */
					_n( 'All lists the %1$s built-in abilities. The other %2$s is on the Integrations tab.', 'All lists the %1$s built-in abilities. The other %2$s are on the Integrations tab.', $elsewhere, 'agent-abilities-for-mcp' ),
					number_format_i18n( count( $all_rows ) ),
					number_format_i18n( $elsewhere )
				)
			)
		);
	}
	echo '</div>';

	foreach ( $display_tabs as $slug => $tab ) {
		$tab_rows = $tab['rows'];
		// The panel's own heading below is just a count ("27 / 27 enabled"), never the subject name,
		// so the subject label names the group whenever several panels show at once: the All tab
		// and a cross-tab search. admin.js hides it while a single subject tab is open.
		printf(
			'<div class="aafm-subject-panel" data-subject="%1$s" data-subject-label="%2$s" role="tabpanel" id="%3$s" aria-labelledby="%4$s" tabindex="0"><p class="aafm-subject-search-label">%2$s</p>',
			esc_attr( $slug ),
			esc_attr( $tab['label'] ),
			esc_attr( 'aafm-subject-panel-' . $slug ),
			esc_attr( 'aafm-subject-tab-' . $slug )
		);

		// Per-tab count badge: how many of this tab's abilities are enabled.
		$subject_total   = count( $tab_rows );
		$subject_enabled = 0;
		foreach ( $tab_rows as $ability ) {
			if ( in_array( (string) $ability['name'], $enabled, true ) ) {
				++$subject_enabled;
			}
		}
		// H2 so the document outline runs H1 (page title) → H2 (subject group) → H3 (Reads/Writes)
		// → H4 (each ability), with no skipped level. The visible weight is unchanged in CSS.
		// The enabled figure is wrapped in its own span so admin.js can patch just that number
		// after a save, instead of this heading reading stale until the next full page load.
		printf(
			'<h2 class="aafm-subject-heading"><span class="aafm-count-badge"><span class="aafm-enabled-num">%1$s</span> / %2$s</span> %3$s</h2>',
			esc_html( (string) $subject_enabled ),
			esc_html( (string) $subject_total ),
			esc_html__( 'enabled', 'agent-abilities-for-mcp' )
		);

		aafm_render_abilities_bulk_toolbar( $slug, $tab_rows );

		if ( 'content' === $slug ) {
			aafm_render_post_types_selector();
		}

		// Each display tab renders its abilities split Reads then Writes where both exist; a tab
		// with a single risk class renders a flat list (the empty group is skipped). The bare
		// >Reads< / >Writes< text the panel-structure test keys off lives in the group <h3>.
		foreach ( $groups as $group => $heading ) {
			$rows = array();
			foreach ( $tab_rows as $ability ) {
				if ( ( $ability['group'] ?? '' ) === $group ) {
					$rows[] = $ability;
				}
			}
			if ( empty( $rows ) ) {
				continue;
			}

			$group_enabled = 0;
			foreach ( $rows as $ability ) {
				if ( in_array( (string) $ability['name'], $enabled, true ) ) {
					++$group_enabled;
				}
			}

			// Same live-update span as the subject heading above; the group's ability rows are
			// the immediate next sibling (.aafm-ability-list), which is how admin.js finds the
			// checkbox universe to recount after a save.
			printf(
				'<div class="aafm-ability-group-head"><h3>%1$s</h3><span class="aafm-count-badge"><span class="aafm-enabled-num">%2$s</span> / %3$s</span></div>',
				esc_html( $heading ),
				esc_html( (string) $group_enabled ),
				esc_html( (string) count( $rows ) )
			);

			echo '<div class="aafm-card aafm-ability-list">';
			foreach ( $rows as $ability ) {
				aafm_render_ability_row( $ability, $enabled, $disclosures );
			}
			echo '</div>';
		}

		// Rendered after the ability tables as a layout choice - the meta selector belongs below
		// the abilities it governs. No test depends on this placement: the panel-structure test
		// slices to the next subject panel (or the form's save status), not a bare </div>.
		if ( 'content' === $slug ) {
			aafm_render_meta_keys_selector();
		}

		if ( 'users' === $slug ) {
			aafm_render_user_meta_keys_selector();
		}

		if ( 'taxonomies' === $slug ) {
			aafm_render_term_meta_keys_selector();
		}

		echo '</div>';
	}

	echo '<div class="aafm-savebar"><button type="submit" class="aafm-btn aafm-btn-primary">' . esc_html__( 'Save changes', 'agent-abilities-for-mcp' ) . '</button> <span class="aafm-savebar-dirty" role="status"><span class="aafm-pill aafm-pill-warn" hidden>' . esc_html__( 'Unsaved changes', 'agent-abilities-for-mcp' ) . '</span></span> <span class="aafm-save-status" aria-live="polite"></span></div>';
	echo '</form>';

	// Future: per-connection / per-client ability allowlist scoping is a separate roadmapped
	// feature - it would filter $enabled per principal here rather than at render time.
}

/**
 * Echo the bulk controls for a set of ability rows: Enable all / Disable all, Enable all reads and,
 * where it can tick something, Enable all writes.
 *
 * Used once per subject panel and once for the All tab, where `$slug` is 'all' and `$tab_rows` is
 * every row, so the All tab's buttons act on the whole form through the same JS bindings.
 *
 * @param string                         $slug     Display-tab slug, or 'all'.
 * @param array<int,array<string,mixed>> $tab_rows The ability entries the controls act on.
 * @return void
 */
function aafm_render_abilities_bulk_toolbar( string $slug, array $tab_rows ): void {
	// Per-section enable/disable-all control. JS scopes by .aafm-subject-panel[data-subject]
	// (the whole form for 'all') and toggles every checkbox in it; data-has-destructive tells it to confirm before
	// bulk-enabling a section that contains a destructive ability.
	$has_destructive = false;
	foreach ( $tab_rows as $ability ) {
		if ( 'destructive' === (string) ( $ability['risk'] ?? '' ) ) {
			$has_destructive = true;
			break;
		}
	}
	printf(
		'<p class="aafm-section-toggle"><button type="button" class="aafm-btn aafm-btn-secondary aafm-section-toggle-all" data-subject="%1$s"%2$s>%3$s</button> <button type="button" class="aafm-btn aafm-btn-secondary aafm-enable-reads">%4$s</button>%5$s</p>',
		esc_attr( $slug ),
		$has_destructive ? ' data-has-destructive="1"' : '',
		esc_html__( 'Enable all / Disable all', 'agent-abilities-for-mcp' ),
		esc_html__( 'Enable all reads', 'agent-abilities-for-mcp' ),
		wp_kses( aafm_enable_writes_button_html( $slug, $tab_rows ), aafm_admin_allowed_html() )
	);
}

/**
 * The "Enable all writes" button and its caveat, or '' when no row in the set is an ordinary
 * write that can be ticked. Shared by the Abilities and Integrations bulk controls.
 *
 * "Enable all writes" only renders where it can actually do something. A set with no ordinary
 * write row, or one where every write is currently locked (read-only mode on, or the high-risk
 * category shut), would render a button guaranteed to tick nothing - the failure mode that looks
 * exactly like success. aafm_ability_lock_reason() covers both lock causes; the explicit high-risk
 * test covers the UNLOCKED high-risk ability, which the lock predicate lets through but this
 * control still refuses to touch.
 *
 * @param string                         $slug Scope slug, used for the caveat's id.
 * @param array<int,array<string,mixed>> $rows The ability entries the button acts on.
 * @return string Escaped HTML, starting with a space.
 */
function aafm_enable_writes_button_html( string $slug, array $rows ): string {
	foreach ( $rows as $ability ) {
		$write_name = (string) ( $ability['name'] ?? '' );
		if ( 'write' !== (string) ( $ability['risk'] ?? '' ) || aafm_ability_is_high_risk( $write_name ) || aafm_ability_needs_own_switch( $write_name ) || null !== aafm_ability_lock_reason( $write_name ) ) {
			continue;
		}
		// The note is not decoration: "writes" on its own reads as "everything that changes the
		// site", and this control deliberately stops short of deletes and the high-risk category.
		// aria-describedby hangs it off the button so a screen reader announces the caveat with
		// the control rather than only sighted users seeing it.
		return sprintf(
			' <button type="button" class="aafm-btn aafm-btn-secondary aafm-enable-writes" aria-describedby="%1$s">%2$s</button> <span class="aafm-section-toggle-note" id="%1$s">%3$s</span>',
			esc_attr( 'aafm-write-note-' . sanitize_key( $slug ) ),
			esc_html__( 'Enable all writes', 'agent-abilities-for-mcp' ),
			esc_html__( 'Writes only. Deletes and high-risk abilities stay switched off.', 'agent-abilities-for-mcp' )
		);
	}
	return '';
}

/**
 * Render one ability checkbox row.
 *
 * Shared by the flat Reads/Writes view and the site sub-group view so both produce identical
 * markup. The <input> keeps its exact name/value/checked() contract - the save handler and its
 * tests bind to that, not to this markup.
 *
 * @param array<string,mixed>  $ability     The registry entry, with its 'name' key set.
 * @param array<int,string>    $enabled     The enabled ability names.
 * @param array<string,string> $disclosures Disclosure text keyed by ability name.
 * @return void
 */
function aafm_render_ability_row( array $ability, array $enabled, array $disclosures ): void {
	$name = (string) ( $ability['name'] ?? '' );
	$risk = (string) ( $ability['risk'] ?? 'read' );
	$hint = (string) ( $disclosures[ $name ] ?? ( $ability['description'] ?? '' ) );

	// Per-ability id on the title <h4>, used as the checkbox's accessible name via
	// aria-labelledby - otherwise a screen reader announces the bare toggle as just
	// "checkbox". sanitize_key keeps the slug DOM-safe (ability names hold a slash).
	$title_id = 'aafm-ability-title-' . sanitize_key( $name );

	// data-risk is what the "Enable all reads" bulk control scopes on, and it mirrors the attribute
	// the Integrations rows already carry so one JS binding serves both tabs.
	//
	// data-high-risk is the second axis "Enable all writes" has to scope on, and it exists because
	// risk alone cannot express it: every one of the ten built-in high-risk abilities is
	// risk="write" (see aafm_high_risk_abilities_builtin()), so a plain data-risk="write" sweep
	// would tick refunds, order-status changes, coupons and tax rates the moment the operator
	// unlocked the category. While the category is locked there is no checkbox to sweep at all;
	// this attribute covers the unlocked window, which is a supported configuration. Emitted as a
	// server-rendered fact for the same reason data-risk is, rather than guessed from the badge.
	printf(
		'<div class="aafm-ability-row" data-risk="%1$s"%2$s%3$s>',
		esc_attr( $risk ),
		aafm_ability_is_high_risk( $name ) ? ' data-high-risk="1"' : '',
		// The Studio import is never ticked by a bulk control (aafm_ability_needs_own_switch()).
		aafm_ability_needs_own_switch( $name ) ? ' data-own-switch="1"' : ''
	);

	// Presentation only. The security boundary is the subtraction in aafm_get_enabled_abilities();
	// this just stops the screen offering a switch that the registration walk would ignore. Native
	// aafm/* rows only - a bridged ability is registered through its own walk, and this renderer is
	// never called for one (the Bridge tab has its own).
	$lock_reason = aafm_render_ability_toggle_control( $name, $title_id, $enabled );

	echo '<div class="aafm-ability-main"><div class="aafm-ability-title">';
	printf(
		'<h4 id="%1$s">%2$s</h4><span class="aafm-badge aafm-badge-%3$s">%3$s</span>',
		esc_attr( $title_id ),
		esc_html( (string) ( $ability['label'] ?? $name ) ),
		esc_attr( $risk )
	);

	// Read-only badge only on read-risk rows; never on write/destructive. risk === 'read' is the
	// authoritative read-only signal at render time (the catalog carries no annotations.readonly).
	if ( 'read' === $risk ) {
		echo ' <span class="aafm-badge aafm-badge-readonly aafm-readonly-badge">' . esc_html__( 'read-only', 'agent-abilities-for-mcp' ) . '</span>';
	}

	// Membership in the high-risk category does not change when the operator unlocks it, so the
	// badge stays on an unlocked, enabled row too. It marks what the ability can do, not whether
	// the floor is currently in the way.
	if ( aafm_ability_is_high_risk( $name ) ) {
		echo ' <span class="aafm-badge aafm-badge-high-risk">' . esc_html__( 'high-risk', 'agent-abilities-for-mcp' ) . '</span>';
	}

	printf(
		'</div><p class="aafm-ability-hint">%1$s</p>',
		esc_html( $hint )
	);

	if ( null !== $lock_reason ) {
		echo '<p class="aafm-ability-locked-note">' . esc_html( aafm_ability_lock_note( $lock_reason ) ) . '</p>';
	}

	echo '</div></div>';
}

/**
 * Expand the subject list into the ordered display tabs the Abilities tab renders.
 *
 * Each Abilities-tab subject maps to one display tab keyed by its own slug, EXCEPT 'site', which is
 * split into the six groups from aafm_site_subgroups() - each becomes its own display tab (chip +
 * panel), inserted where the single "Site & structure" chip used to sit. This is presentation only:
 * no ability's registry subject changes. A group's rows are pulled from the full registry by name,
 * so an ability mapped in by name from another subject (Search's search-content, registry subject
 * 'content') still lands under its site group. Any site-subject ability no group claims is folded
 * into the Site settings tab, so a future addition is never silently dropped (the AbilitiesSaveTest
 * union guard enforces that).
 *
 * @param array<string,string>                    $subjects   Used Abilities-tab subjects, slug => label, in order.
 * @param array<string,list<array<string,mixed>>> $by_subject Registry rows bucketed by subject (with 'name').
 * @param array<string,array<string,mixed>>       $registry   The full registry, for by-name lookups.
 * @return array<string,array{label:string,rows:list<array<string,mixed>>}> Display tabs, slug => { label, rows }.
 */
function aafm_abilities_display_tabs( array $subjects, array $by_subject, array $registry ): array {
	$site_groups = aafm_site_subgroups();

	// Which site-subject abilities a group has claimed, so the rest fall into Site settings.
	$claimed = array();
	foreach ( $site_groups as $group ) {
		foreach ( $group['abilities'] as $ability_name ) {
			$claimed[ $ability_name ] = true;
		}
	}

	// search-content and any other ability mapped into a site group by name carries a foreign
	// registry subject; it renders under its site group only, never in the flat view of its subject.
	$relocated = array();
	foreach ( $site_groups as $group ) {
		foreach ( $group['abilities'] as $ability_name ) {
			if ( isset( $registry[ $ability_name ] ) && 'site' !== (string) ( $registry[ $ability_name ]['subject'] ?? '' ) ) {
				$relocated[ $ability_name ] = true;
			}
		}
	}

	$tabs = array();
	foreach ( $subjects as $slug => $label ) {
		if ( 'site' !== $slug ) {
			// A plain subject tab: its own rows, minus any relocated into a site group by name.
			$rows = array();
			foreach ( $by_subject[ $slug ] as $ability ) {
				if ( isset( $relocated[ (string) $ability['name'] ] ) ) {
					continue;
				}
				$rows[] = $ability;
			}
			$tabs[ $slug ] = array(
				'label' => $label,
				'rows'  => $rows,
			);
			continue;
		}

		// The 'site' slot expands into one display tab per site group, in map order.
		foreach ( $site_groups as $group_slug => $group ) {
			$rows = array();
			foreach ( $group['abilities'] as $ability_name ) {
				if ( ! isset( $registry[ $ability_name ] ) ) {
					continue;
				}
				$rows[] = array( 'name' => $ability_name ) + $registry[ $ability_name ];
			}

			// Fold any unclaimed site-subject ability into Site settings, so nothing is dropped.
			if ( 'site_settings' === $group_slug ) {
				foreach ( $by_subject['site'] ?? array() as $ability ) {
					$name = (string) ( $ability['name'] ?? '' );
					if ( '' !== $name && ! isset( $claimed[ $name ] ) ) {
						$rows[]           = $ability;
						$claimed[ $name ] = true; // Render once, even if listed twice.
					}
				}
			}

			$tabs[ $group_slug ] = array(
				'label' => (string) $group['label'],
				'rows'  => $rows,
			);
		}
	}

	return $tabs;
}

/**
 * Render the "Exposed content types" opt-in selector inside the Content sub-tab.
 *
 * Lists every eligible (public, non-internal) CPT except post/page (always-on). Each row
 * names the exact fields the agent can read and flags read-only (non map_meta_cap) types,
 * so the operator opts in informed. Saved by the tab's one Save (aafm_save_abilities_page); the
 * stored option is always re-floored on read, so the UI is a convenience, not the gate.
 *
 * @return void
 */
function aafm_render_post_types_selector(): void {
	$eligible = array_values( array_diff( aafm_eligible_post_types(), array( 'post', 'page' ) ) );
	$allowed  = aafm_allowed_post_types();
	$head     = '<div class="aafm-card-head">' . aafm_card_head_html( 'file', __( 'Exposed content types', 'agent-abilities-for-mcp' ) ) . '</div><div class="aafm-card-pad"><p class="aafm-card-desc">' . esc_html__( 'Posts and pages are always available. Any custom content type is off until you turn it on here. The agent can read only these fields of an exposed type: title, slug, excerpt, status, link, dates, author id.', 'agent-abilities-for-mcp' ) . '</p>';

	if ( empty( $eligible ) ) {
		echo '<div class="aafm-card aafm-post-types">' . wp_kses( $head, aafm_admin_allowed_html() );
		aafm_render_notice( 'info', __( 'No custom content types on this site are eligible to expose. Only public, non-internal types can be offered here.', 'agent-abilities-for-mcp' ) );
		echo '</div></div>';
		return;
	}

	// The selector is a plain <div> (never a nested <form>): only the outer abilities <form>
	// may open a form here, and the tab's one Save button saves this section.
	echo '<div id="aafm-post-types-form" class="aafm-card aafm-post-types" data-aafm-section="post_types">' . wp_kses( $head, aafm_admin_allowed_html() );
	echo '<div class="aafm-table-wrap">';
	echo '<table class="widefat striped aafm-post-types-table"><thead><tr>';
	echo '<th scope="col">' . esc_html__( 'Expose', 'agent-abilities-for-mcp' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Type', 'agent-abilities-for-mcp' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'Writes', 'agent-abilities-for-mcp' ) . '</th>';
	echo '<th scope="col">' . esc_html__( 'REST', 'agent-abilities-for-mcp' ) . '</th>';
	echo '</tr></thead><tbody>';

	foreach ( $eligible as $type ) {
		$obj    = get_post_type_object( $type );
		$label  = $obj instanceof WP_Post_Type ? $obj->labels->singular_name : $type;
		$caps   = aafm_type_caps( $type );
		$mapped = $caps['mapped'];
		$rest   = $obj instanceof WP_Post_Type && $obj->show_in_rest;

		printf(
			'<tr><td><label class="aafm-switch"><input type="checkbox" name="aafm_post_types[]" value="%1$s" aria-label="%7$s" %2$s><span class="aafm-switch-track"></span></label></td><td><strong>%3$s</strong> <code>%4$s</code></td><td>%5$s</td><td>%6$s</td></tr>',
			esc_attr( $type ),
			checked( in_array( $type, $allowed, true ), true, false ),
			esc_html( (string) $label ),
			esc_html( $type ),
			$mapped
				? esc_html__( 'Allowed', 'agent-abilities-for-mcp' )
				: '<span class="aafm-badge aafm-badge-read">' . esc_html__( 'read-only (writes need map_meta_cap)', 'agent-abilities-for-mcp' ) . '</span>',
			$rest ? esc_html__( 'yes', 'agent-abilities-for-mcp' ) : esc_html__( 'no', 'agent-abilities-for-mcp' ),
			esc_attr(
				sprintf(
					/* translators: %s: the content type's singular label, e.g. "Product". */
					__( 'Expose %s to agents', 'agent-abilities-for-mcp' ),
					(string) $label
				)
			)
		);
	}

	echo '</tbody></table>';
	echo '</div>'; // .aafm-table-wrap
	aafm_render_notice( 'warning', __( 'Exposed types are still gated by that type\'s capabilities and your low-privilege agent user. Only expose types whose title, slug, and excerpt are not sensitive. For example, a type that stores a person\'s name in the title would make that name readable.', 'agent-abilities-for-mcp' ) );
	echo '<p class="aafm-section-result aafm-post-types-status" hidden></p>';
	echo '</div></div>';
}

/**
 * Shared renderer for a two-textarea (exposed + denied) meta-key selector card.
 *
 * Aafm_render_meta_keys_selector(), aafm_render_user_meta_keys_selector(), and
 * aafm_render_term_meta_keys_selector() are thin wrappers around this: they resolve their
 * own getters, do their own '*' sentinel restore, and hand the result plus their own copy
 * strings and element ids here. Only the post-meta wrapper passes 'detected', rendering the
 * "detected on your exposed types" chip row the user/term wrappers don't have. All three
 * share the same plain <div> (never a nested <form>) and no save control of their own, so the one
 * outer abilities <form> is never closed early.
 *
 * @param array<string,mixed> $cfg {
 *     Render config.
 *     @type string        $container_id        Wrapping <div> id.
 *     @type string        $exposed_title       Card title, above the exposed textarea.
 *     @type string        $exposed_description Paragraph opening the card body.
 *     @type string        $warning             Text for the warning notice between them.
 *     @type string[]      $exposed             Exposed keys ('*' already restored if set).
 *     @type string        $exposed_field_name  Textarea name attribute.
 *     @type string        $exposed_textarea_id Textarea id attribute.
 *     @type string        $exposed_label_id    Id the card title carries, referenced by aria-labelledby.
 *     @type string        $exposed_hint_id     Id the hint paragraph carries.
 *     @type string[]|null $detected            Detected keys to render as chips, or null to
 *                                               skip the whole "detected" section.
 *     @type string        $denied_title        H3 text above the denied textarea.
 *     @type string[]      $denied              Denied keys ('*' already restored if set).
 *     @type string        $denied_field_name   Textarea name attribute.
 *     @type string        $denied_textarea_id  Textarea id attribute.
 *     @type string        $denied_label_id     Id the h3 carries.
 *     @type string        $denied_hint_id      Id the hint paragraph carries.
 *     @type string        $section             Section key the tab's one Save sends, for data-aafm-section.
 *     @type string        $status_class        Class on the hidden section result line.
 * }
 * @return void
 */
function aafm_render_meta_keys_pair( array $cfg ): void {
	echo '<div id="' . esc_attr( $cfg['container_id'] ) . '" class="aafm-card aafm-meta-keys" data-aafm-section="' . esc_attr( $cfg['section'] ) . '">';
	echo '<div class="aafm-card-head">' . wp_kses( aafm_card_head_html( 'tag', $cfg['exposed_title'], $cfg['exposed_label_id'] ), aafm_admin_allowed_html() ) . '</div>';
	echo '<div class="aafm-card-pad">';
	echo '<p class="aafm-card-desc">' . esc_html( $cfg['exposed_description'] ) . '</p>';
	aafm_render_notice( 'warning', $cfg['warning'] );

	printf(
		'<textarea name="%1$s" id="%2$s" rows="6" class="large-text code" aria-labelledby="%3$s" aria-describedby="%4$s">%5$s</textarea>',
		esc_attr( $cfg['exposed_field_name'] ),
		esc_attr( $cfg['exposed_textarea_id'] ),
		esc_attr( $cfg['exposed_label_id'] ),
		esc_attr( $cfg['exposed_hint_id'] ),
		esc_textarea( implode( "\n", $cfg['exposed'] ) )
	);
	echo '<p class="description" id="' . esc_attr( $cfg['exposed_hint_id'] ) . '">' . esc_html__( 'One key per line. * matches any key.', 'agent-abilities-for-mcp' ) . '</p>';

	if ( null !== $cfg['detected'] ) {
		echo '<p class="description">' . esc_html__( 'Detected on your exposed types', 'agent-abilities-for-mcp' ) . '</p>';
		if ( empty( $cfg['detected'] ) ) {
			echo '<p class="description">' . esc_html__( 'Nothing detected yet on the types you expose.', 'agent-abilities-for-mcp' ) . '</p>';
		} else {
			echo '<div class="aafm-meta-chips">';
			foreach ( $cfg['detected'] as $key ) {
				printf(
					'<button type="button" class="aafm-meta-chip" data-key="%1$s">%2$s</button>',
					esc_attr( $key ),
					esc_html( $key )
				);
			}
			echo '</div>';
		}
	}

	// Deny list, below the exposed list. Denied keys always win over the exposed list, even
	// when it uses *. The chip source above writes only into the exposed textarea.
	echo '<h3 id="' . esc_attr( $cfg['denied_label_id'] ) . '">' . esc_html( $cfg['denied_title'] ) . '</h3>';
	printf(
		'<textarea name="%1$s" id="%2$s" rows="4" class="large-text code" aria-labelledby="%3$s" aria-describedby="%4$s">%5$s</textarea>',
		esc_attr( $cfg['denied_field_name'] ),
		esc_attr( $cfg['denied_textarea_id'] ),
		esc_attr( $cfg['denied_label_id'] ),
		esc_attr( $cfg['denied_hint_id'] ),
		esc_textarea( implode( "\n", $cfg['denied'] ) )
	);
	echo '<p class="description" id="' . esc_attr( $cfg['denied_hint_id'] ) . '">' . esc_html__( 'Denied keys win over exposed, even with *. One per line.', 'agent-abilities-for-mcp' ) . '</p>';

	echo '<p class="aafm-section-result ' . esc_attr( $cfg['status_class'] ) . '" hidden></p>';
	echo '</div></div>';
}

/**
 * Render the "Exposed meta keys" opt-in selector inside the Content sub-tab.
 *
 * One key per line in the textarea is the allowlist; chips below offer the meta keys
 * actually detected on the exposed types as one-click adds. Saved by the tab's one Save
 * (aafm_save_abilities_page); the stored allowlist is always re-floored against the
 * hard-block on read, so this UI is a convenience, not the gate. It mirrors the post-types
 * selector exactly: a plain <div> (never a nested <form>) with no save control of its own, so the
 * one outer abilities <form> is never closed early.
 *
 * @return void
 */
function aafm_render_meta_keys_selector(): void {
	$allowed  = aafm_allowed_meta_keys();
	$denied   = aafm_denied_meta_keys();
	$detected = aafm_detected_meta_keys();

	// The getters strip the '*' sentinel, so surface it in the textareas when the wildcard is
	// set - otherwise the box renders empty and a re-save would silently wipe allow-all/deny-all.
	if ( aafm_meta_allow_has_star() ) {
		array_unshift( $allowed, '*' );
	}
	if ( aafm_meta_deny_has_star() ) {
		array_unshift( $denied, '*' );
	}

	aafm_render_meta_keys_pair(
		array(
			'container_id'        => 'aafm-meta-keys-form',
			'exposed_title'       => __( 'Exposed meta keys', 'agent-abilities-for-mcp' ),
			'exposed_description' => __( 'One meta key per line. These are the only meta keys an agent can read or write on a post it can already edit. Everything else stays hidden.', 'agent-abilities-for-mcp' ),
			'warning'             => __( 'Meta can hold private data. Only expose keys whose values are safe for an agent to read and write. Protected keys (anything starting with an underscore) and authentication keys are blocked for good and can\'t be added.', 'agent-abilities-for-mcp' ),
			'exposed'             => $allowed,
			'exposed_field_name'  => 'aafm_meta_keys',
			'exposed_textarea_id' => 'aafm-meta-keys',
			'exposed_label_id'    => 'aafm-meta-keys-label',
			'exposed_hint_id'     => 'aafm-meta-keys-hint',
			'detected'            => $detected,
			'denied_title'        => __( 'Denied meta keys', 'agent-abilities-for-mcp' ),
			'denied'              => $denied,
			'denied_field_name'   => 'aafm_deny_meta_keys',
			'denied_textarea_id'  => 'aafm-deny-meta-keys',
			'denied_label_id'     => 'aafm-deny-meta-keys-label',
			'denied_hint_id'      => 'aafm-deny-meta-keys-hint',
			'section'             => 'meta_keys',
			'status_class'        => 'aafm-meta-keys-status',
		)
	);
}

/**
 * Render the exposed/denied user-meta selector for the Users sub-tab.
 *
 * Mirrors aafm_render_meta_keys_selector() but for user meta: a plain <div> (never a nested
 * <form>) with two textareas (exposed above denied) and no save control of its own, so the one outer
 * abilities <form> is never closed early. The deny list always wins over the exposed list,
 * even when the exposed list uses *.
 *
 * @return void
 */
function aafm_render_user_meta_keys_selector(): void {
	$exposed = aafm_allowed_user_meta_keys();
	$denied  = aafm_denied_user_meta_keys();

	// The getters strip the '*' sentinel, so surface it in the textareas when the wildcard is
	// set - otherwise the box renders empty and a re-save would silently wipe allow-all/deny-all.
	if ( aafm_user_meta_allow_has_star() ) {
		array_unshift( $exposed, '*' );
	}
	if ( aafm_user_meta_deny_has_star() ) {
		array_unshift( $denied, '*' );
	}

	aafm_render_meta_keys_pair(
		array(
			'container_id'        => 'aafm-user-meta-keys-form',
			'exposed_title'       => __( 'Exposed user meta keys', 'agent-abilities-for-mcp' ),
			'exposed_description' => __( 'These are the only user meta keys an agent can read or write on a user it can already edit. Denied keys always win, even when the exposed list uses *.', 'agent-abilities-for-mcp' ),
			'warning'             => __( 'User meta can hold private data. Only expose keys whose values are safe for an agent to read and write. Authentication keys, capabilities, and password keys are blocked for good and cannot be added.', 'agent-abilities-for-mcp' ),
			'exposed'             => $exposed,
			'exposed_field_name'  => 'aafm_exposed_user_meta_keys',
			'exposed_textarea_id' => 'aafm-exposed-user-meta-keys',
			'exposed_label_id'    => 'aafm-exposed-user-meta-keys-label',
			'exposed_hint_id'     => 'aafm-exposed-user-meta-keys-hint',
			'detected'            => null,
			'denied_title'        => __( 'Denied user meta keys', 'agent-abilities-for-mcp' ),
			'denied'              => $denied,
			'denied_field_name'   => 'aafm_denied_user_meta_keys',
			'denied_textarea_id'  => 'aafm-denied-user-meta-keys',
			'denied_label_id'     => 'aafm-denied-user-meta-keys-label',
			'denied_hint_id'      => 'aafm-denied-user-meta-keys-hint',
			'section'             => 'user_meta_keys',
			'status_class'        => 'aafm-user-meta-keys-status',
		)
	);
}

/**
 * Render the exposed/denied term-meta selector for the Taxonomies & Terms sub-tab.
 *
 * Mirrors aafm_render_user_meta_keys_selector() but for term meta: a plain <div> (never a
 * nested <form>) with two textareas (exposed above denied) and no save control of its own, so the
 * one outer abilities <form> is never closed early. The deny list always wins over the exposed
 * list, even when the exposed list uses *.
 *
 * @return void
 */
function aafm_render_term_meta_keys_selector(): void {
	$exposed = aafm_allowed_term_meta_keys();
	$denied  = aafm_denied_term_meta_keys();

	// The getters strip the '*' sentinel, so surface it in the textareas when the wildcard is
	// set - otherwise the box renders empty and a re-save would silently wipe allow-all/deny-all.
	if ( aafm_term_meta_allow_has_star() ) {
		array_unshift( $exposed, '*' );
	}
	if ( aafm_term_meta_deny_has_star() ) {
		array_unshift( $denied, '*' );
	}

	aafm_render_meta_keys_pair(
		array(
			'container_id'        => 'aafm-term-meta-keys-form',
			'exposed_title'       => __( 'Exposed term meta keys', 'agent-abilities-for-mcp' ),
			'exposed_description' => __( 'These are the only term meta keys an agent can read or write on a term it can already edit. Denied keys always win, even when the exposed list uses *.', 'agent-abilities-for-mcp' ),
			'warning'             => __( 'Term meta can hold private data. Only expose keys whose values are safe for an agent to read and write. Protected keys (anything starting with an underscore) and authentication keys are blocked for good and cannot be added.', 'agent-abilities-for-mcp' ),
			'exposed'             => $exposed,
			'exposed_field_name'  => 'aafm_exposed_term_meta_keys',
			'exposed_textarea_id' => 'aafm-exposed-term-meta-keys',
			'exposed_label_id'    => 'aafm-exposed-term-meta-keys-label',
			'exposed_hint_id'     => 'aafm-exposed-term-meta-keys-hint',
			'detected'            => null,
			'denied_title'        => __( 'Denied term meta keys', 'agent-abilities-for-mcp' ),
			'denied'              => $denied,
			'denied_field_name'   => 'aafm_denied_term_meta_keys',
			'denied_textarea_id'  => 'aafm-denied-term-meta-keys',
			'denied_label_id'     => 'aafm-denied-term-meta-keys-label',
			'denied_hint_id'      => 'aafm-denied-term-meta-keys-hint',
			'section'             => 'term_meta_keys',
			'status_class'        => 'aafm-term-meta-keys-status',
		)
	);
}

/**
 * Render the Activity Log tab (includes denials and errors).
 *
 * Every cell renders stored audit data, so each value is escaped on output. The log
 * holds argument KEYS (never values), a REMOTE_ADDR source IP, and since v5 a short
 * detail string: an allowlisted identifier, a WP_Error code, or a crash's class name and
 * file:line. A code returned by a bridged foreign ability is prefixed `foreign:` and kept only
 * when it is a short key-shaped string, never its message, so there is no free text to redact
 * here beyond standard escaping.
 *
 * @return void
 */
function aafm_render_activity_tab(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only filters from the URL; nothing is written.
	$query   = wp_unslash( $_GET );
	$filters = aafm_activity_filters_from_request( is_array( $query ) ? $query : array() );
	$status  = isset( $filters['status'] ) ? (string) $filters['status'] : 'all';

	$per_page = aafm_activity_page_size();
	$rows     = aafm_query_activity( array_merge( $filters, array( 'per_page' => $per_page ) ) );

	$total       = aafm_activity_count_matching( $filters );
	$total_pages = max( 1, (int) ceil( $total / $per_page ) );
	$retention   = aafm_log_retention_days();

	echo '<div class="aafm-activity">';
	wp_nonce_field( 'aafm_admin', 'aafm_log_nonce' );

	aafm_render_activity_summary( aafm_activity_summary() );

	// The controls, filters, table and pager sit in one card, like every other tab's content.
	echo '<section class="aafm-card aafm-log-card">';
	echo '<div class="aafm-card-head">' . wp_kses( aafm_card_head_html( 'activity', __( 'Log entries', 'agent-abilities-for-mcp' ) ), aafm_admin_allowed_html() ) . '</div>';
	echo '<div class="aafm-card-pad">';

	// Status filter - server-side: each button re-queries page 1 with its status (admin.js).
	echo '<div class="aafm-activity-toolbar">';
	echo '<div class="aafm-seg" role="group" aria-label="' . esc_attr__( 'Filter by status', 'agent-abilities-for-mcp' ) . '">';
	$segments = array(
		'all'     => __( 'All', 'agent-abilities-for-mcp' ),
		'success' => __( 'Success', 'agent-abilities-for-mcp' ),
		'error'   => __( 'Errors', 'agent-abilities-for-mcp' ),
		'denied'  => __( 'Denied', 'agent-abilities-for-mcp' ),
		'started' => __( 'Started', 'agent-abilities-for-mcp' ),
	);
	foreach ( $segments as $slug => $label ) {
		$on = $slug === $status;
		printf(
			'<button type="button" class="aafm-seg-btn%1$s" data-filter="%2$s" aria-pressed="%3$s">%4$s</button>',
			$on ? ' is-active on' : '',
			esc_attr( $slug ),
			$on ? 'true' : 'false',
			esc_html( $label )
		);
	}
	echo '</div>';

	// Live count headline plus a plain clarifier describing the retention window.
	$count_note = aafm_activity_count_note( $total, $retention );
	printf(
		'<span class="aafm-activity-count" aria-live="polite"><strong class="aafm-count-num">%1$s</strong> <span class="aafm-count-note">%2$s</span></span>',
		esc_html( number_format_i18n( $total ) ),
		esc_html( $count_note )
	);

	// Export link carries the filter as a query arg so "export what I'm looking at" holds; it
	// starts at "all" (the filter the tab always opens on) and admin.js keeps it in sync with the
	// segmented filter buttons as the operator switches between them.
	$export_url = wp_nonce_url(
		add_query_arg(
			array_merge(
				array(
					'action' => 'aafm_export_log',
					'filter' => $status,
				),
				array_diff_key(
					$filters,
					array(
						'status' => true,
						'max_id' => true,
					)
				)
			),
			admin_url( 'admin-post.php' )
		),
		'aafm_admin'
	);
	printf(
		'<a href="%1$s" class="aafm-btn aafm-btn-secondary" id="aafm-export-log">%2$s</a> ',
		esc_url( $export_url ),
		esc_html__( 'Export CSV', 'agent-abilities-for-mcp' )
	);
	echo '<button type="button" class="aafm-btn aafm-btn-danger" id="aafm-clear-log">' . esc_html__( 'Clear log', 'agent-abilities-for-mcp' ) . '</button> <span class="aafm-clear-status" aria-live="polite"></span>';
	echo '<button type="button" class="aafm-btn aafm-btn-secondary" id="aafm-log-live" aria-pressed="false">' . esc_html__( 'Live', 'agent-abilities-for-mcp' ) . '</button> <span class="aafm-log-live-note" aria-live="polite"></span>';
	echo '</div>';

	aafm_render_activity_filters( $filters );

	if ( isset( $filters['row'] ) ) {
		printf(
			'<p class="aafm-log-row-note">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Showing one entry.', 'agent-abilities-for-mcp' ),
			esc_url( admin_url( 'admin.php?page=agent-abilities-for-mcp&tab=activity' ) ),
			esc_html__( 'Show all', 'agent-abilities-for-mcp' )
		);
	}

	printf(
		'<div class="aafm-table-wrap" id="aafm-log-table-wrap" data-page="1" data-filter="%1$s" data-total-pages="%2$s">',
		esc_attr( $status ),
		esc_attr( (string) $total_pages )
	);
	echo '<table class="widefat striped aafm-log-table"><thead><tr>';
	foreach ( aafm_activity_log_headers() as $header_label ) {
		echo '<th scope="col">' . esc_html( $header_label ) . '</th>';
	}
	echo '</tr></thead><tbody>';

	echo wp_kses( aafm_activity_rows_html( $rows, array() !== $filters ), aafm_admin_allowed_html() );

	echo '</tbody></table>';
	echo '</div>'; // .aafm-table-wrap

	// Pager: Prev / "Page X of Y" / Next. Disabled at the ends; updated by admin.js on filter/page.
	echo '<div class="aafm-pager">';
	echo '<button type="button" class="aafm-btn aafm-btn-secondary aafm-pager-prev" disabled>' . esc_html__( 'Previous', 'agent-abilities-for-mcp' ) . '</button>';
	printf(
		'<span class="aafm-pager-status" aria-live="polite">%s</span>',
		esc_html(
			sprintf(
				/* translators: 1: current page number, 2: total number of pages. */
				__( 'Page %1$s of %2$s', 'agent-abilities-for-mcp' ),
				number_format_i18n( 1 ),
				number_format_i18n( $total_pages )
			)
		)
	);
	printf(
		'<button type="button" class="aafm-btn aafm-btn-secondary aafm-pager-next"%s>%s</button>',
		$total_pages > 1 ? '' : ' disabled',
		esc_html__( 'Next', 'agent-abilities-for-mcp' )
	);
	echo '</div>';

	echo '</div></section>'; // .aafm-card-pad, .aafm-log-card
	echo '</div>';
}

/**
 * The words after the entry count: "entry" or "entries", then what the log keeps.
 *
 * The AJAX page and clear-log responses carry this string for the count they return, so the plural form
 * is chosen by _n() and not by the script.
 *
 * @param int $total     How many entries the count above shows.
 * @param int $retention Days the log keeps entries, 0 for everything.
 * @return string
 */
function aafm_activity_count_note( int $total, int $retention ): string {
	if ( $retention > 0 ) {
		$keeping = sprintf(
			/* translators: %s: number of days of activity the log keeps. */
			_n( 'keeping the last %s day', 'keeping the last %s days', $retention, 'agent-abilities-for-mcp' ),
			number_format_i18n( $retention )
		);
	} else {
		$keeping = __( 'keeping everything', 'agent-abilities-for-mcp' );
	}
	return sprintf(
		/* translators: 1: "entry" or "entries", 2: what the log keeps, for example "keeping the last 30 days". */
		__( '%1$s, %2$s', 'agent-abilities-for-mcp' ),
		_n( 'entry', 'entries', $total, 'agent-abilities-for-mcp' ),
		$keeping
	);
}

/**
 * Number of activity rows shown per page in the admin table.
 *
 * @return int Positive page size, capped at the aafm_query_activity() ceiling (200).
 */
function aafm_activity_page_size(): int {
	$size = (int) apply_filters( 'aafm_activity_page_size', 50 );
	return min( 200, max( 1, $size ) );
}

/**
 * Neutralise a spreadsheet formula prefix in one CSV cell.
 *
 * Every field the log stores is a constrained identifier, so this is defence in depth rather than
 * a live hole. It exists because a CSV export's most likely destination is a spreadsheet, and
 * detail and arg_keys are the widest fields in the table.
 *
 * @param string $value Cell value.
 * @return string
 */
function aafm_csv_cell( string $value ): string {
	return ( '' !== $value && false !== strpbrk( $value[0], "=+-@\t\r" ) ) ? "'" . $value : $value;
}

/**
 * Append one unmistakable CSV row flagging that the export stopped early because a database read
 * failed, rather than because the log was exhausted.
 *
 * A failed page read and "no more rows" both surface as an empty result from
 * aafm_query_activity() - a caller that cannot tell them apart writes a file that LOOKS complete
 * but silently drops every row after the failure. An audit export is evidence; a truncated one
 * that claims completeness is worse than no export at all, so a failure has to be visible in the
 * file itself rather than swallowed. The row content deliberately overflows and skews the normal
 * column shape (a status no real row ever carries, an all-caps message repeated into more than
 * one cell) so it reads as an anomaly at a glance rather than blending into ordinary data.
 *
 * @param resource $out The open php://output stream.
 * @return void
 */
function aafm_write_export_failure_row( $out ): void {
	$message = __( 'EXPORT INCOMPLETE: a database read failed partway through. Rows after this point were NOT exported. Re-run the export.', 'agent-abilities-for-mcp' );
	fputcsv(
		$out,
		array( 'EXPORT INCOMPLETE', 'export_failed', 'EXPORT INCOMPLETE', $message, 'error', '', '', '', '', '', '', '', '' ),
		',',
		'"',
		''
	);
}

/**
 * Stream the activity log to php://output as CSV.
 *
 * Batched at aafm_query_activity()'s existing 200-row page cap rather than pulling the whole
 * table in one query - that cap is a safety property, and routing around it would trade a bounded
 * query for an unbounded one on a table that can hold tens of thousands of rows. Memory stays flat
 * regardless of table size: each page is fetched, written, and released before the next page loads.
 *
 * Every page is bound to a snapshot of the highest row id taken before the first page runs, not
 * just an OFFSET into "however many rows exist right now". Without that bound, a row inserted
 * while the export is mid-run shifts the OFFSET window and the same row can be written twice -
 * nothing is skipped, but a duplicate in a compliance export is still a real defect.
 *
 * A failed read - the id snapshot, or any page - is never treated as "nothing left to export":
 * both aafm_activity_max_id_result() and aafm_query_activity_result() report ok=false
 * separately from a genuine empty result, and either one stops the export and appends an
 * unmistakable failure row via aafm_write_export_failure_row() rather than completing quietly.
 * Headers (admin-post.php's handler) are already sent by the time this runs, so an HTTP-level
 * refusal is not on the table - marking the file itself is the only way to keep the operator from
 * mistaking a truncated download for a complete one.
 *
 * Time limits and connection-abort handling are lifted for the same reason a partial export is
 * dangerous here: an operator relying on a compliance export getting cut off with a file that
 * still looks complete is worse than the request failing outright, so each batch is flushed to
 * the client as soon as it is written rather than held until the whole export finishes.
 *
 * @param array<string,mixed> $filters Filter set matching the tab's current view.
 * @return void
 */
function aafm_export_activity_csv( array $filters = array() ): void {
	$filters = aafm_activity_filters_normalize( $filters );

	$columns = array(
		'created_at',
		'event_type',
		'ability',
		'detail',
		'status',
		'arg_keys',
		'principal_login',
		'principal_user_id',
		'source_ip',
		'client_id',
		'result_count',
		'duration_ms',
		'connection_name',
	);

	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 0 );
	}
	ignore_user_abort( true );

	// php://output is a stream wrapper, not a real filesystem path, so WP_Filesystem (which only
	// targets the real filesystem) cannot write to it - fopen()/fclose() are the correct tool here.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$out = fopen( 'php://output', 'w' );
	if ( false === $out ) {
		return;
	}
	// PHP 8.4 deprecated relying on fputcsv()'s implicit default escape character, so it's passed
	// explicitly here. An empty string is also the RFC 4180-correct behaviour: no escape prefix,
	// just double-doubled quotes around an embedded enclosure character.
	fputcsv( $out, $columns, ',', '"', '' );

	$max_id_view = aafm_activity_max_id_result();
	$max_id      = $max_id_view['value'];

	if ( ! $max_id_view['ok'] ) {
		aafm_write_export_failure_row( $out );
	} else {
		$page = 1;
		while ( true ) {
			$view = aafm_query_activity_result(
				array_merge(
					$filters,
					array(
						'per_page' => 200,
						'page'     => $page,
						'max_id'   => $max_id,
					)
				)
			);
			if ( ! $view['ok'] ) {
				aafm_write_export_failure_row( $out );
				break;
			}

			$rows  = $view['rows'];
			$names = aafm_activity_connection_names( array_column( $rows, 'client_id' ) );
			foreach ( $rows as $row ) {
				$line = array();
				foreach ( $columns as $column ) {
					$cell   = 'connection_name' === $column ? aafm_activity_connection_label( $row, $names ) : (string) ( $row[ $column ] ?? '' );
					$line[] = aafm_csv_cell( 'detail' === $column ? aafm_localize_denied_detail( $cell ) : $cell );
				}
				fputcsv( $out, $line, ',', '"', '' );
			}
			// Testing hook: lets the test suite insert rows between batches to prove the max_id
			// snapshot above keeps them out of this export instead of shifting the OFFSET window.
			do_action( 'aafm_activity_export_batch', $page, $rows );
			flush();

			if ( count( $rows ) < 200 ) {
				break; // A genuinely-short page: the log is exhausted, not a failed read.
			}
			++$page;
		}
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $out );
}

/**
 * Render one page of activity rows as escaped <tr> HTML.
 *
 * Every cell is run through esc_html()/esc_attr(); the log holds argument KEYS (never values),
 * a REMOTE_ADDR source IP, and since v5 a short detail string. The detail is key-shaped:
 * includes/audit/detail.php is an allowlist of field types with no string or text type, and its
 * one non-map writer (aafm_build_activity_detail_from_exception(), for a caught crash) emits only
 * a class name and a file:line. A first-party detail never carries an argument value. A code
 * returned by a bridged foreign ability is prefixed `foreign:` and kept only when it is a short
 * key-shaped string, and a plugin that builds a code from its input can place a short fragment of that
 * input there. Standard escaping is sufficient for all of it. An empty set renders a single "no activity" row so the table never
 * collapses to a bare <tbody>.
 *
 * @param array<int,array<string,mixed>> $rows     Rows from aafm_query_activity().
 * @param bool                           $filtered Whether filters are applied, which changes what an empty table says.
 * @return string Escaped <tr>…</tr> markup.
 */
function aafm_activity_rows_html( array $rows, bool $filtered = false ): string {
	if ( empty( $rows ) ) {
		$empty = $filtered ? __( 'No entries match these filters.', 'agent-abilities-for-mcp' ) : __( 'No activity recorded yet.', 'agent-abilities-for-mcp' );
		return '<tr><td colspan="' . (int) count( aafm_activity_log_headers() ) . '">' . esc_html( $empty ) . '</td></tr>';
	}

	$names = aafm_activity_connection_names( array_column( $rows, 'client_id' ) );
	$html  = '';
	foreach ( $rows as $row ) {
		$v     = aafm_activity_row_view( $row, $names );
		$html .= sprintf(
			// The short columns clip with an ellipsis, so each carries its full text as a title.
			'<tr><td title="%14$s">%1$s</td><td title="%2$s">%2$s</td><td title="%3$s">%3$s</td><td title="%4$s">%4$s</td><td class="aafm-log-detail%12$s" title="%13$s"><span class="aafm-log-detail-text">%5$s</span></td><td><span class="aafm-pill aafm-pill-%6$s aafm-status aafm-status-%7$s">%8$s</span></td><td>%9$s</td><td title="%10$s">%10$s</td><td title="%11$s">%11$s</td></tr>',
			esc_html( $v['time'] ),
			esc_html( $v['principal'] ),
			esc_html( $v['connection'] ),
			esc_html( $v['ability'] ),
			aafm_activity_detail_html( $v['ability'], $v['detail'] ),
			esc_attr( $v['variant'] ),
			esc_attr( $v['status'] ),
			esc_html( $v['status'] ),
			esc_html( $v['duration'] ),
			esc_html( $v['ip'] ),
			esc_html( $v['arg_keys'] ),
			1 === preg_match( '/^\s*[\[{]/', (string) $v['detail'] ) ? ' is-json' : '',
			esc_attr( (string) $v['detail'] ),
			esc_attr( aafm_activity_time_title( $v['time'] ) )
		);
	}
	return $html;
}

/**
 * Locate the single object identifier in a raw detail string and, when the ability's declared
 * link type resolves to a real edit URL, split the detail into the parts either renderer needs
 * to build a link around it.
 *
 * Operates on the RAW (unescaped) detail text - never on an already-escaped one. Matching against
 * esc_html() output is a real bug, not a theoretical one: esc_html() turns an apostrophe into
 * `&#039;`, and `#039` satisfies `/#(\d+)/` just as well as a real id, so an escaped string can
 * match the wrong id entirely (or the right id at the wrong offset). Byte offsets from
 * PREG_OFFSET_CAPTURE are safe to slice with substr() here because the pattern only ever matches
 * ASCII `#` and digits, so a split point can never land inside a multi-byte UTF-8 sequence.
 *
 * The link type comes from the ability's own declaration in aafm_activity_detail_map(), never from
 * pattern-matching the text itself - a string that merely looks like it holds an id is left alone.
 * The activity tab is already manage_options-gated, so linking adds no exposure beyond what the
 * viewer can already reach through the object's own edit screen. A deleted or inaccessible object
 * (get_edit_*_link() returns falsy) is reported as no link, never a dead one.
 *
 * @param string $ability    Ability name from the row.
 * @param string $detail_raw Raw (unescaped) detail text from the log.
 * @return array{before:string,id:int,url:string,after:string}|null Null when there is nothing to link.
 */
function aafm_activity_detail_link( string $ability, string $detail_raw ): ?array {
	$type = aafm_activity_detail_link_type( $ability );
	if ( null === $type || ! preg_match( '/#(\d+)/', $detail_raw, $matches, PREG_OFFSET_CAPTURE ) ) {
		return null;
	}
	$id        = (int) $matches[1][0];
	$offset    = $matches[0][1];
	$match_len = strlen( $matches[0][0] );

	switch ( $type ) {
		case 'post':
			$url = get_edit_post_link( $id );
			break;
		case 'user':
			$url = get_edit_user_link( $id );
			break;
		case 'term':
			$url = aafm_exact_object( 'term', $id ) instanceof WP_Term ? get_edit_term_link( $id ) : null;
			break;
		case 'order':
			// Never hand-build this URL. Under HPOS a WooCommerce order's edit screen is not
			// post.php?post=N, and order rows are exactly where that assumption is likeliest.
			// An order post that does not load exactly gets no link.
			$order = ( function_exists( 'wc_get_order' ) && ( false === aafm_wc_store_is_core( 'order' ) || aafm_exact_object( 'post', $id ) instanceof WP_Post ) ) ? wc_get_order( $id ) : null;
			$url   = ( $order && method_exists( $order, 'get_edit_order_url' ) ) ? $order->get_edit_order_url() : null;
			break;
		default:
			$url = null;
	}

	if ( ! $url ) {
		return null; // Deleted or inaccessible object: plain text, never a dead link.
	}

	return array(
		'before' => substr( $detail_raw, 0, $offset ),
		'id'     => $id,
		'url'    => $url,
		'after'  => substr( $detail_raw, $offset + $match_len ),
	);
}

/**
 * Turn the single object identifier in a detail string into an edit link, when the acting admin
 * can reach it, escaping the rest of the string around it.
 *
 * @param string $ability    Ability name from the row.
 * @param string $detail_raw Raw (unescaped) detail text from the log.
 * @return string Escaped HTML: the detail text, possibly with one linked identifier.
 */
function aafm_activity_detail_html( string $ability, string $detail_raw ): string {
	$link = aafm_activity_detail_link( $ability, $detail_raw );
	if ( null === $link ) {
		return esc_html( $detail_raw );
	}

	return esc_html( $link['before'] )
		. '<a href="' . esc_url( $link['url'] ) . '">#' . (int) $link['id'] . '</a>'
		. esc_html( $link['after'] );
}

/**
 * Render a single troubleshooting entry as a native <details> accordion.
 *
 * The question (summary) and body are pre-built, escaped HTML fragments. Bodies may
 * carry inline <code>, <p>, <ul>/<li>, <strong>, and <a> built by the caller - each
 * passed through wp_kses() with a tight allowed-tags list so nothing else slips in.
 *
 * @param string $summary Plain-text question shown in the <summary>.
 * @param string $body    Pre-escaped HTML body (already run through wp_kses by caller).
 * @return void
 */
function aafm_render_help_entry( string $summary, string $body ): void {
	echo '<details class="aafm-help-entry"><summary>';
	echo wp_kses( aafm_icon( 'help' ), aafm_svg_allowed_html() );
	echo esc_html( $summary ) . '</summary><div class="aafm-help-body">';
	echo wp_kses( $body, aafm_admin_allowed_html() );
	echo '</div></details>';
}

/**
 * Render a copyable single-line code snippet (reuses the .aafm-copy / data-copy JS).
 *
 * @param string $code The exact code line to display and copy.
 * @return string Escaped HTML.
 */
function aafm_help_copy_line( string $code ): string {
	return sprintf(
		'<div class="aafm-help-copy-line"><code>%1$s</code> <button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-copy" data-copy="%2$s">%3$s<span class="aafm-copy-label">%4$s</span></button></div>',
		esc_html( $code ),
		esc_attr( $code ),
		aafm_icon( 'copy' ), // Static literal SVG.
		esc_html__( 'Copy', 'agent-abilities-for-mcp' )
	);
}

/**
 * Render the Help tab: a site-admin troubleshooting reference.
 *
 * This is a backend-findable support page, not developer/CI documentation. Issues are
 * grouped into headed sections; each is a native <details>/<summary> accordion so the
 * page stays scannable with no new JS. Every dynamic string is escaped, and inline
 * markup is whitelisted through wp_kses().
 *
 * @return void
 */
function aafm_render_help_tab(): void {
	// Tight allow-lists for the inline markup used inside accordion bodies.
	// Merges in aafm_svg_allowed_html() (includes/admin/kses.php) rather than
	// hand-rolling a second svg/path/rect list: aafm_help_copy_line()'s icon
	// (aafm_icon('copy')) and the <summary> icons this same tab already renders
	// via that function need the identical allowlist, and a second, divergent
	// copy is exactly how PR #52's gap happened - span and svg/path/rect were
	// simply never added here when the copy button was built.
	$inline = array_merge(
		aafm_svg_allowed_html(),
		array(
			'p'      => array(),
			'code'   => array(),
			'strong' => array(),
			'em'     => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
			'a'      => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
			'div'    => array( 'class' => array() ),
			'span'   => array( 'class' => array() ),
			'button' => array(
				'type'      => array(),
				'class'     => array(),
				'data-copy' => array(),
			),
		)
	);

	echo '<div class="aafm-help">';

	echo '<p class="description aafm-help-intro">' . esc_html__( 'Common connection and permission problems, with the fix for each. Cross-references the Connection tab where a built-in check or generated config already covers the case.', 'agent-abilities-for-mcp' ) . '</p>';

	// Section 1 - Connecting.
	echo '<div class="aafm-acc-group">';
	echo '<h2>' . esc_html__( 'Connecting', 'agent-abilities-for-mcp' ) . '</h2>';

	// 1. Client won't connect / endpoint unreachable.
	aafm_render_help_entry(
		__( 'My client won\'t connect, or the endpoint looks unreachable', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Start on the Connection tab: click "Check my connection". If you connect with an Application Password, also run Step 3 "Check the endpoint is reachable" on the Application Passwords tab, then look at the checks listed under it and confirm "MCP adapter active and compatible" and "MCP REST endpoint registered" both show green.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'The endpoint URL depends on your permalink mode. With pretty permalinks it is the /wp-json/ form; with plain permalinks it is the index.php?rest_route= form. Always copy whatever the Connection tab shows under "Endpoint" rather than typing it by hand:', 'agent-abilities-for-mcp' ) . '</p>'
			. '<ul>'
			. '<li><strong>' . esc_html__( 'Pretty:', 'agent-abilities-for-mcp' ) . '</strong> <code>/wp-json/agent-abilities-for-mcp/mcp</code></li>'
			. '<li><strong>' . esc_html__( 'Plain:', 'agent-abilities-for-mcp' ) . '</strong> <code>index.php?rest_route=/agent-abilities-for-mcp/mcp</code></li>'
			. '</ul>',
			$inline
		)
	);

	// 4. Windows: client config won't start.
	aafm_render_help_entry(
		__( 'The client connects but the AI backend gets blocked (403 / 406 / 429)', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'This is the most common failure, and it is not an auth problem: the JSON-RPC POST never reaches WordPress at all. A CDN, WAF, or managed-host security rule sees automated traffic and rejects it before PHP runs, so you get a 403 (blocked), 406 (request looks like a bot), or 429 (rate limited) instead of a real MCP reply.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p><strong>' . esc_html__( 'Cloudflare:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'in Cloudflare Security Settings use "Configure AI bot policies" to allow the AI client (the older "Block AI bots" switch is deprecated), turn off Bot Fight Mode for this site, and add a WAF skip (allow) rule for the MCP route so it is never challenged or blocked. If the site is behind Cloudflare Zero Trust / Access, exempt the route there too.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p><strong>' . esc_html__( 'WP Engine:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'check Edge traffic rules under Insights, Traffic and Security, Settings, and remove any bot category rule that covers your AI client. If calls fail with HTTP 429 errors, ask WP Engine support to review the limit for your site.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p><strong>' . esc_html__( 'ModSecurity / managed-host rules:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'a generic rule returning 406 or 429 on POSTs from HTTP libraries is common on managed WordPress hosts. Ask the host to allow the MCP route, or add the path to the firewall allowlist.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p>' . esc_html__( 'Add the allow / skip rule for whichever endpoint form your site uses (copy the exact one from the Connection tab):', 'agent-abilities-for-mcp' ) . '</p>'
				. '<ul>'
				. '<li><strong>' . esc_html__( 'Pretty:', 'agent-abilities-for-mcp' ) . '</strong> <code>/wp-json/agent-abilities-for-mcp/*</code></li>'
				. '<li><strong>' . esc_html__( 'Plain:', 'agent-abilities-for-mcp' ) . '</strong> <code>/index.php?rest_route=/agent-abilities-for-mcp/*</code></li>'
				. '</ul>'
				. '<p>' . esc_html__( 'To confirm it is the edge and not WordPress, run the curl probe below: if curl from your own machine gets a 200 but the AI client still fails, the block is on the proxy or IP path the AI backend uses, not on your endpoint.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

		// CDN / WAF: page or edge cache intercepts the REST route.
		aafm_render_help_entry(
			__( 'A page cache or CDN is intercepting the endpoint', 'agent-abilities-for-mcp' ),
			wp_kses(
				'<p>' . esc_html__( 'Full-page caching (a caching plugin) or edge caching (the CDN) can serve a cached or empty response for the MCP route instead of letting the request hit PHP. The symptom is a stale, blank, or HTML response where JSON-RPC was expected.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p>' . esc_html__( 'Exclude the MCP endpoint path from both full-page cache and edge cache. REST routes are dynamic and must never be cached:', 'agent-abilities-for-mcp' ) . '</p>'
				. '<ul>'
				. '<li><code>/wp-json/agent-abilities-for-mcp/*</code> ' . esc_html__( '(pretty permalinks)', 'agent-abilities-for-mcp' ) . '</li>'
				. '<li><code>/index.php?rest_route=/agent-abilities-for-mcp/*</code> ' . esc_html__( '(plain permalinks)', 'agent-abilities-for-mcp' ) . '</li>'
				. '</ul>',
				$inline
			)
		);

		// Connecting: a redirect breaks the POST.
		aafm_render_help_entry(
			__( 'A redirect is breaking the request (trailing slash or http to https)', 'agent-abilities-for-mcp' ),
			wp_kses(
				'<p>' . esc_html__( 'A 301 redirect (adding or removing a trailing slash, or forcing http to https) can drop the POST body or the Authorization header on the way through, so the request that finally reaches WordPress is empty or unauthenticated. This is the request not arriving intact, not a credentials problem.', 'agent-abilities-for-mcp' ) . '</p>'
				. '<p>' . esc_html__( 'Use the exact endpoint URL the Connection tab shows, with the right scheme (https) and no extra trailing slash, so no redirect is triggered. If your server force-redirects http to https, make sure the config URL already starts with https so the POST is never redirected.', 'agent-abilities-for-mcp' ) . '</p>',
				$inline
			)
		);

		// Connecting: self-test with curl (verified against a live endpoint: 200/401/403-406-429/404/5xx).
		aafm_render_help_entry(
			__( 'Test the endpoint yourself with curl', 'agent-abilities-for-mcp' ),
			wp_kses(
				'<p>' . esc_html__( 'This one-liner sends a real MCP "initialize" call to your endpoint with the agent user\'s Application Password. It tells you in one shot whether the endpoint is reachable, whether auth works, and, if it fails, which layer to blame. Replace the host, the username, and the Application Password (the password is the one shown once when you created it; keep its spaces):', 'agent-abilities-for-mcp' ) . '</p>'
				. aafm_help_copy_line( 'curl -i -X POST "https://example.com/wp-json/agent-abilities-for-mcp/mcp" -u "mcp-agent:XXXX XXXX XXXX XXXX XXXX XXXX" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream" -d \'{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl-probe","version":"1.0"}}}\'' )
				. '<p>' . esc_html__( 'If your permalinks are plain, use the index.php form instead:', 'agent-abilities-for-mcp' ) . '</p>'
				. aafm_help_copy_line( 'curl -i -X POST "https://example.com/index.php?rest_route=/agent-abilities-for-mcp/mcp" -u "mcp-agent:XXXX XXXX XXXX XXXX XXXX XXXX" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream" -d \'{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl-probe","version":"1.0"}}}\'' )
				. '<p><strong>' . esc_html__( 'How to read the result (the HTTP status on the first line):', 'agent-abilities-for-mcp' ) . '</strong></p>'
				. '<ul>'
				. '<li><strong>' . esc_html__( '200', 'agent-abilities-for-mcp' ) . '</strong>: ' . esc_html__( 'reachable and authenticated; the body is a JSON-RPC result. Everything is working. If the AI client still fails, the block is on its side (see the 403/406/429 entry above).', 'agent-abilities-for-mcp' ) . '</li>'
				. '<li><strong>' . esc_html__( '401', 'agent-abilities-for-mcp' ) . '</strong>: ' . esc_html__( 'reached WordPress but auth failed: wrong or expired Application Password, or the Authorization header is being stripped (see the Authentication section). A membership or security plugin that keeps the REST API to signed-in members stops OAuth sign-in, not a correct Application Password; "Check my connection" on the Connection tab names the plugins it recognises.', 'agent-abilities-for-mcp' ) . '</li>'
				. '<li><strong>' . esc_html__( '403 / 406 / 429', 'agent-abilities-for-mcp' ) . '</strong>: ' . esc_html__( 'a WAF, CDN, or host security rule is blocking the request before WordPress (see the 403/406/429 entry above).', 'agent-abilities-for-mcp' ) . '</li>'
				. '<li><strong>' . esc_html__( '404', 'agent-abilities-for-mcp' ) . '</strong>: ' . esc_html__( 'the route is not registered for this URL: flush permalinks (Settings → Permalinks → Save) and confirm you copied the endpoint exactly from the Connection tab.', 'agent-abilities-for-mcp' ) . '</li>'
				. '<li><strong>' . esc_html__( '5xx', 'agent-abilities-for-mcp' ) . '</strong>: ' . esc_html__( 'a server-side error: check your PHP error log and the host status.', 'agent-abilities-for-mcp' ) . '</li>'
				. '</ul>',
				$inline
			)
		);

		// 4. Windows: client config won't start.
		aafm_render_help_entry(
			__( 'Windows: my client config won\'t start', 'agent-abilities-for-mcp' ),
			wp_kses(
				'<p>' . esc_html__( 'Windows MCP clients cannot spawn the npx shim by its name alone. The launcher has to be wrapped so the command resolves:', 'agent-abilities-for-mcp' ) . ' <code>cmd /c npx …</code></p>'
				. '<p>' . esc_html__( 'You do not need to hand-edit anything. Switch to the "Windows" tab in Connection → Step 2 and copy the config it generates. It already wraps the launcher correctly.', 'agent-abilities-for-mcp' ) . '</p>',
				$inline
			)
		);

	// 5. Local / staging won't connect (self-signed cert).
	aafm_render_help_entry(
		__( 'My local or staging site won\'t connect (self-signed certificate)', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Local stacks (DDEV, Local, Valet) serve a certificate Node does not trust, so the proxy refuses the TLS handshake. For local testing only, you can tell Node to accept it. The Connection tab already adds this for you when it detects a local site.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'The quickest way, and the least safe, is to add this to the config env block:', 'agent-abilities-for-mcp' ) . '</p>'
			. aafm_help_copy_line( '"NODE_TLS_REJECT_UNAUTHORIZED": "0"' )
			. '<p>' . esc_html__( 'A better way is to point Node at your local CA instead of disabling verification entirely (for example mkcert\'s rootCA.pem):', 'agent-abilities-for-mcp' ) . '</p>'
			. aafm_help_copy_line( '"NODE_EXTRA_CA_CERTS": "/path/to/rootCA.pem"' )
			. aafm_help_copy_line( '"NODE_USE_SYSTEM_CA": "1"' )
			. '<p><strong>' . esc_html__( 'Never use any of these on a production site.', 'agent-abilities-for-mcp' ) . '</strong></p>',
			$inline
		)
	);

	// Browser / OAuth clients: how a client connects without a copied secret.
	aafm_render_help_entry(
		__( 'Connecting a browser or OAuth client', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'There are two ways for an agent to authenticate. Most desktop clients use an Application Password: create one for the agent user under Users → Profile → Application Passwords, then paste the generated config from Connection → Step 2. Keep the password\'s spaces when you copy it.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'OAuth is the other way, and it is off by default. Turn it on under Settings and the agent connects by browser approval instead of a copied secret: you paste your site URL into the client and approve the request in your browser. The Connection tab shows the OAuth card and the endpoint to use once it is enabled.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'For browser-based clients, the plugin already exposes the session and approval headers a browser needs to read across origins (the MCP session id, the protocol version, and the OAuth challenge), so a web client can complete the handshake. If a browser client still cannot read the session header, check that nothing in front of WordPress is stripping CORS response headers.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	echo '</div>';

	// Section 2 - Authentication.
	echo '<div class="aafm-acc-group">';
	echo '<h2>' . esc_html__( 'Authentication', 'agent-abilities-for-mcp' ) . '</h2>';

	// 2. Authorization header diagnostic fails. The lines come from the same helper the Connection
	// Doctor uses, so the two never show different advice.
	$header_snippets = aafm_authorization_header_snippets();
	$apache_lines    = '';
	foreach ( $header_snippets['apache'] as $line ) {
		$apache_lines .= aafm_help_copy_line( $line );
	}
	$nginx_lines = '';
	foreach ( $header_snippets['nginx'] as $line ) {
		$nginx_lines .= aafm_help_copy_line( $line );
	}
	aafm_render_help_entry(
		__( 'The "Authorization header reaches WordPress" diagnostic fails', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Some hosts and reverse proxies strip the Authorization header before it reaches PHP, so the Application Password never arrives and auth silently fails. Forward the header at the web-server layer.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p><strong>' . esc_html__( 'For Apache (.htaccess), use either of these:', 'agent-abilities-for-mcp' ) . '</strong></p>'
			. $apache_lines
			. '<p><strong>' . esc_html__( 'Nginx / FastCGI:', 'agent-abilities-for-mcp' ) . '</strong></p>'
			. $nginx_lines
			. '<p>' . esc_html__( 'After applying, reload the web server and run Check my connection again on the Connection tab.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// 3. Application Passwords option missing.
	aafm_render_help_entry(
		__( 'The Application Passwords option is missing from my profile', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'WordPress core only offers Application Passwords over a secure (https) connection. Behind a TLS-terminating proxy or load balancer, WordPress can see the request as plain HTTP even though the browser is on https, so it hides the option.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'Fix the proxy or HTTPS headers (or your site URL) so WordPress correctly detects https. Forwarding the standard X-Forwarded-Proto header from the proxy is the usual fix.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p><strong>' . esc_html__( 'Do not enable Application Passwords over genuine plaintext HTTP in production. The credential would travel unencrypted.', 'agent-abilities-for-mcp' ) . '</strong></p>',
			$inline
		)
	);

	echo '</div>';

	// Section 3 - Abilities & permissions.
	echo '<div class="aafm-acc-group">';
	echo '<h2>' . esc_html__( 'Abilities & permissions', 'agent-abilities-for-mcp' ) . '</h2>';

	// 6. Agent sees fewer tools than expected.
	aafm_render_help_entry(
		__( 'My agent sees fewer tools than I expected', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'This is intentional least-privilege behaviour. Each connection is filtered by the agent user\'s own capabilities, so the agent only ever sees abilities its role allows: reads need read capabilities; writes need the matching edit, publish, moderate, or manage capabilities.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'To expose more tools, grant the agent user the role or capabilities those abilities require. Granting more widens what the agent can do, so keep it to what the agent genuinely needs.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// 7. Ability enabled but agent still can't use it.
	aafm_render_help_entry(
		__( 'An ability is enabled but the agent still can\'t use it', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Two things both have to be true for an ability to work:', 'agent-abilities-for-mcp' ) . '</p>'
			. '<ul>'
			. '<li>' . esc_html__( 'The ability is turned ON on the Abilities tab. Everything is OFF by default.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li>' . esc_html__( 'The agent user holds the WordPress capability that ability requires.', 'agent-abilities-for-mcp' ) . '</li>'
			. '</ul>'
			. '<p>' . esc_html__( 'If the toggle is on but the agent still gets refused, it is almost always the capability. Check the agent user\'s role.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// Meta governance: the allow/deny model and the * wildcard.
	aafm_render_help_entry(
		__( 'How the exposed and denied meta key lists work (and what * does)', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Meta is locked down by default: until you list a key under "Exposed meta keys" on the Abilities tab, an agent cannot read or write any post meta. Two keys are always off limits no matter what you list: keys starting with an underscore (protected meta) and authentication keys. Those stay blocked even if you try to add them.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'A single * in the exposed list means "allow every key except the ones that are blocked or denied". The order the plugin checks is fixed: blocked keys lose first, then the denied list, then the exposed list (or the * wildcard). So the deny list always wins. A key in "Denied meta keys" stays hidden even when the exposed list is set to *.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'Reading all of a post\'s meta at once follows the same rules. Under a bare *, the "read all meta" ability returns every key the post has that is not blocked or denied. Empty values and keys that hold arrays are left out, so an empty result does not mean the post has no meta.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// Term meta has an admin field, plus an optional filter for setting it in code.
	aafm_render_help_entry(
		__( 'Exposing term (category and tag) meta', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Term meta is off by default. Turn it on under the Taxonomies & Terms panel on the Abilities tab: list the key names you want an agent to read or write in the "Exposed term meta keys" field. A "Denied term meta keys" field is also there if you need to carve out an exception.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'If you would rather set this in code, the same list runs through a filter you can add to (a site-specific plugin or your theme\'s functions.php):', 'agent-abilities-for-mcp' ) . '</p>'
			. aafm_help_copy_line( 'add_filter( \'aafm_allowed_term_meta_keys\', fn( $keys ) => array_merge( $keys, [ \'my_term_color\', \'my_term_icon\' ] ) );' )
			. '<p>' . esc_html__( 'The same protections apply either way: underscore-prefixed and authentication keys are stripped out even if the field or the filter tries to add them.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// Widening the exposed post types.
	aafm_render_help_entry(
		__( 'My custom post type is not available to the agent', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Out of the box an agent can only touch posts and pages. Every other content type is off until you turn it on under "Exposed content types" on the Abilities tab. Only public, non-internal types show up there to choose from.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'If you would rather set this in code, the same list runs through a filter you can add to:', 'agent-abilities-for-mcp' ) . '</p>'
			. aafm_help_copy_line( 'add_filter( \'aafm_allowed_post_types\', fn( $types ) => array_merge( $types, [ \'product\', \'event\' ] ) );' )
			. '<p>' . esc_html__( 'After exposing a type, the agent still needs the WordPress capabilities for that type, and the relevant abilities still have to be turned on.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	echo '</div>';

	// Section 4 - Clients, privacy & limits.
	echo '<div class="aafm-acc-group">';
	echo '<h2>' . esc_html__( 'Clients, privacy & limits', 'agent-abilities-for-mcp' ) . '</h2>';

	// 8. Which AI clients work, and how to set each one up.
	aafm_render_help_entry(
		__( 'Which AI clients work, and how do I set each one up?', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Clients connect in one of two ways. Browser and hosted apps (ChatGPT, Claude, the Gemini app, and Manus) connect over OAuth: you paste the site\'s MCP endpoint URL into the app (a custom MCP server in ChatGPT, a custom connector in Claude, a custom app in Gemini) and approve the sign-in, with no config file to edit. Editors and command-line clients (Claude Code, Cursor, VS Code, Windsurf, and Gemini CLI) either take the endpoint URL directly and sign in over OAuth, or connect through the @automattic/mcp-wordpress-remote proxy with an Application Password. The Connection tab generates both configs. The proxy reads your endpoint URL and the agent user\'s Application Password and builds the auth itself.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<ul>'
			. '<li><strong>' . esc_html__( 'ChatGPT:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'on ChatGPT web, open Plugins, select the plus button, then Add custom MCP server. Name it, paste the endpoint URL under Connection, choose OAuth, tick the risk acknowledgment, select Create as a plugin, and approve the sign-in. You don\'t need to turn on Developer Mode first.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Claude:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'open Customize, then Connectors, choose + Add, then Add custom connector, paste the endpoint URL, and approve the sign-in. The claude.ai web app and Claude Desktop use the same flow.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Claude Code:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'add the server to its MCP config (claude mcp add, or the .mcp.json in your project).', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Cursor:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'add the block to its MCP config (~/.cursor/mcp.json, or Settings → MCP) and reload.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'VS Code:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'save it as .vscode/mcp.json in your workspace (the key is "servers", not "mcpServers").', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Windsurf:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'add it under its MCP config (mcp_config.json) and refresh the server list.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Gemini CLI:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'add it to the mcpServers block in your settings.json.', 'agent-abilities-for-mcp' ) . '</li>'
			. '</ul>'
			. '<p>' . esc_html__( 'For the proxy clients, copy the config straight from Connection → Step 2 instead of building it by hand. On Windows, use that tab\'s "Windows" view (it wraps the launcher in cmd /c); for a local or staging site, it adds the certificate handling. Both are covered in the Connecting section above.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p><strong>' . esc_html__( 'The Gemini app:', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'it connects over OAuth as a custom app. In Gemini on the web, open Settings, then Connected Apps. Under Custom apps, paste the endpoint URL, choose Next, and approve the sign-in. Google limits custom apps to adults in the US with a personal Google account. Gemini CLI can connect: it runs as a proxy client, like Claude Code, and the Connection tab has a ready-made quickstart for it.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// 8b. Plain-language security model (the differentiator).
	aafm_render_help_entry(
		__( 'What can and can\'t this plugin do? (the security model in plain language)', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'The plugin is built to be safe by default. In plain terms:', 'agent-abilities-for-mcp' ) . '</p>'
			. '<ul>'
			. '<li><strong>' . esc_html__( 'No phoning home.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'It never sends your content to an AI provider on its own or contacts a telemetry service, and your credentials never leave the site. The AI client connects in to you, not the other way round. Your site itself contacts outside addresses in three cases. With OAuth and "Let apps identify themselves with a web address" on, it reads the public details of an app that someone is approving, and it checks api.wordpress.org to see whether it can reach outside addresses. Turning that setting off stops both. And if you turn on the "Upload media from URL" ability, which is off by default, it fetches the exact URL your AI client gives it so that file can be added to your media library.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'A dedicated low-privilege user.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'The agent authenticates as its own separate WordPress user via an Application Password, not as you and not as an administrator. You choose that user\'s role, so you set its ceiling.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Two locks on every ability.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'An ability works only if you explicitly enabled it on the Abilities tab AND the agent user\'s capabilities allow it. Nothing is enabled by default, so the agent starts with zero abilities until you turn them on.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Trash and permanent delete are different abilities.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'Trash abilities (trash a post or page) move content to the Trash, where you can restore it, and the Changes tab lets you revert what agents edited in the last 30 days. Delete abilities erase for good and cannot be undone: deleting a post or page outright, and every media or user deletion, is permanent.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Tool calls are logged, free text is not.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'Every call to this plugin\'s tools, including denied ones, is recorded on the Activity Log tab. Refusals before a tool is reached, such as repeated failed sign-ins or blocked addresses, are recorded at most 5 times per address in 10 minutes, and tools another plugin publishes to the MCP Adapter\'s default server are not logged. The arguments column holds the argument KEYS only, never the values, and a separate short identifier-only note holds something like an object id or an error code. When another plugin\'s bridged ability fails, its error code is recorded behind a "foreign:" prefix, kept only when it is a short key-shaped string of letters, digits, underscore and hyphen, and never its message or error data. A plugin that builds that code from its own input can put a short fragment of that input there. You can see what was attempted without the log keeping free-text content.', 'agent-abilities-for-mcp' ) . '</li>'
			. '<li><strong>' . esc_html__( 'Optional extra guardrails.', 'agent-abilities-for-mcp' ) . '</strong> ' . esc_html__( 'The Settings tab adds limits you can turn on, such as a per-minute rate limit, an IP allowlist, a force-to-draft switch and a maximum title length. They are off by default, so you turn on only the ones you want.', 'agent-abilities-for-mcp' ) . '</li>'
			. '</ul>',
			$inline
		)
	);

	// 9. Privacy / what gets logged.
	aafm_render_help_entry(
		__( 'What does the plugin log, and does it call out to anything?', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'The plugin never sends your content or credentials anywhere on its own. Your AI client receives what its tool calls return. The plugin can make four kinds of outbound request, and it emails alerts if you turn them on. The Connection tab\'s checks request this site\'s own address. With OAuth and "Let apps identify themselves with a web address" on, your site reads the public details of an app that someone is approving, from the web address the app gives, and it requests a small public version list from api.wordpress.org to see whether it can reach outside addresses. And only if you turn on the "Upload media from URL" ability, it fetches the URL your AI client supplies so that file can be added to your media library. These show your site\'s IP address, the time and this plugin\'s name to the server that answers.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'The activity log records the argument KEYS of each call (the arguments column never holds the values), a short identifier-only note such as an object id or an error code, and the source IP address of the request. It also records how long a call spent inside the tool, and a denied call records why it was refused. An error code returned by another plugin\'s bridged ability is recorded behind a "foreign:" prefix, kept only when it is a short key-shaped string of letters, digits, underscore and hyphen, and never with its message or error data; a plugin that builds that code from its own input can put a short fragment of that input there. You can clear the log any time from the Activity Log tab. Switch alerts on under Settings, Notifications.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// 10. Rate limiting.
	aafm_render_help_entry(
		__( 'Is there rate limiting?', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'Yes. The Settings tab has a "Rate limit" field, set per minute. Set it to a number and each agent user can make at most that many calls per minute; set it to 0 to turn the limit off. The cap is counted per agent user, not per connection, so two connections signed in as the same agent user share one budget between them.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'On the Connection tab you can also give one OAuth connection a lower limit of its own. Each of its calls still counts against the agent user\'s limit as well.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'Calls that go over the limit are denied, and each denial is written to the Activity Log like any other blocked call, so you can see when a connection is hitting the ceiling.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);

	// 11. The backup gate.
	aafm_render_help_entry(
		__( 'What is the backup gate?', 'agent-abilities-for-mcp' ),
		wp_kses(
			'<p>' . esc_html__( 'The backup gate is a setting on the Settings tab, and it starts off. When it is on, the tools you tick there are refused unless UpdraftPlus has a database backup from the last 24 hours that passed a check. Agents still see those tools, and a refused call says why.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'A small backup is compared with the checksum UpdraftPlus recorded at the moment a gated tool is called. A larger one is checked in the background about once an hour, and the gate stays closed for it until then. The card shows the newest good backup, says when a check is waiting or cannot finish, and has a Verify now button.', 'agent-abilities-for-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'These tools cannot start a backup. Run one in UpdraftPlus or let its schedule do it. Without UpdraftPlus, or on a multisite network, every ticked tool is refused while the gate is on.', 'agent-abilities-for-mcp' ) . '</p>',
			$inline
		)
	);
	echo '</div>';

	echo '</div>';
}

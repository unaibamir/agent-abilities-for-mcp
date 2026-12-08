<?php
/**
 * MCP server registration and tool-name helpers.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Mirror the adapter's McpNameSanitizer for display purposes (connect wizard, diagnostics).
 *
 * CONFIRMED against the vendored 0.5.0 source (Phase 0.5.2): the adapter converts '/' -> '-'
 * and keeps hyphens, producing names in the charset ^[A-Za-z0-9_.-]+$. So `aafm/get-posts`
 * becomes `aafm-get-posts`. Removing the slash is the hard blocker we care about; the few
 * client surfaces that also dislike hyphens (some ChatGPT Apps) are a v1.x follow-up - Claude,
 * Cursor, and Windsurf (our v1 targets) accept hyphenated tool names.
 *
 * @param string $ability_name Ability name, e.g. "aafm/get-posts".
 * @return string Sanitized MCP tool name, e.g. "aafm-get-posts".
 */
function aafm_mcp_tool_name( string $ability_name ): string {
	return str_replace( '/', '-', trim( $ability_name ) );
}

/**
 * Build the registration-time $tools catalog: every enabled ability that exists AND is actually
 * ours.
 *
 * IMPORTANT (corrected on the live path in Phase 2.4): create_server() runs inside
 * mcp_adapter_init at rest_api_init priority 15, and on the adapter's streamable-HTTP
 * transport the Application Password user is NOT resolved yet at that point - the request
 * is still anonymous. So this list can only decide WHICH abilities exist, not which the
 * connection may call. Per-connection capability filtering happens later, at request time,
 * in aafm_filter_mcp_tools_list() on the adapter's `mcp_adapter_tools_list` hook, where the
 * agent user IS resolved. The hard gate remains each ability's own permission_callback at
 * execute time. (See ROADMAP "Carried issues" for the timing correction to Phase 0.5 #2.)
 *
 * A reserved enabled name is only safe to serve when the object registered
 * under it is genuinely this plugin's own. aafm_register_enabled_abilities() (register.php)
 * treats an already-registered name as an idempotent re-fire and skips re-registering it - the
 * right call for a real re-fire, but wrong when a DIFFERENT plugin's ability claimed the name
 * first: wp_get_ability() then resolves to the foreign object, which this function used to admit
 * into the server with none of this plugin's permission, allowlist, rate-limit, or audit
 * chokepoints behind it (those all live on AAFM's own decorated callbacks, never reached).
 *
 * The reservation check first shipped as `instanceof AAFM_Rate_Limited_Ability`, but
 * that class is public and non-final, and `wp_register_ability()` accepts a caller-chosen
 * `ability_class`, so a foreign plugin can preclaim the name using this exact class with its own
 * permissive callbacks and pass a class check. Object identity closes that: the object admitted
 * here must be the SAME object aafm_register_ability_with_log() (register.php) actually returned
 * for this name, not merely an instance of the class it happens to use.
 *
 * The record this check compares against used to be writable through a
 * public setter that trusted whatever object it was handed - forgeable the same way the class
 * check was. AAFM_Registration_Authority (includes/class-aafm-registration-authority.php) now
 * owns that record and never accepts a ready-made object; see its docblock for the mechanism.
 *
 * @param array<int,string>    $enabled Enabled ability names.
 * @param array<string,string> $omitted Receives name => reason for every enabled name left out
 *                                       because it resolved to an object AAFM never registered,
 *                                       so the operator can be told rather than served silently
 *                                       (by reference, appended to, not reset - a caller that
 *                                       does not pass one simply does not get this bookkeeping).
 * @return list<string>
 */
function aafm_build_server_tools( array $enabled, array &$omitted = array() ): array {
	$tools = array();
	foreach ( aafm_ownership_filter_server_tools( $enabled, $omitted ) as $name ) {
		// If a user is resolved, drop abilities this user cannot call. That is whoever is resolved at
		// rest_api_init: in the normal routing order, the approver on an MCP request with an OAuth
		// bearer (aafm_oauth_forget_anonymous_user_on_mcp_route() runs first on rest_api_init); a
		// cookie user; or nobody, including on a site where code built the REST server before the
		// parse. The request-time filter does the real work - belt and suspenders, never
		// advertising more than the catalog.
		if ( is_user_logged_in() && ! aafm_user_can_discover_ability( $name ) ) {
			continue;
		}
		$tools[] = $name;
	}
	return $tools;
}

/**
 * The ownership-only half of aafm_build_server_tools(): every enabled name that resolves to an
 * ability this plugin actually registered, with no discovery-permission check.
 *
 * F2 (1.7.5 deferred): aafm_register_mcp_server() used to run the combined ownership+discovery
 * pass (aafm_build_server_tools()) over the FULL enabled set before the preflight cap, so a site
 * with well over 1,000 enabled bridged abilities and a resolved user invoked every foreign
 * permission callback on ordinary traffic, before the cap ever got a chance to bound the work.
 * Splitting ownership out lets aafm_register_mcp_server() run this cheap, schema-free pass first,
 * cap the result, and only then run the (potentially expensive) discovery check over the
 * already-bounded set.
 *
 * A reserved enabled name is only safe to serve when the object registered
 * under it is genuinely this plugin's own. aafm_register_enabled_abilities() (register.php)
 * treats an already-registered name as an idempotent re-fire and skips re-registering it - the
 * right call for a real re-fire, but wrong when a DIFFERENT plugin's ability claimed the name
 * first: wp_get_ability() then resolves to the foreign object, which this function used to admit
 * into the server with none of this plugin's permission, allowlist, rate-limit, or audit
 * chokepoints behind it (those all live on AAFM's own decorated callbacks, never reached).
 *
 * The reservation check first shipped as `instanceof AAFM_Rate_Limited_Ability`, but
 * that class is public and non-final, and `wp_register_ability()` accepts a caller-chosen
 * `ability_class`, so a foreign plugin can preclaim the name using this exact class with its own
 * permissive callbacks and pass a class check. Object identity closes that: the object admitted
 * here must be the SAME object aafm_register_ability_with_log() (register.php) actually returned
 * for this name, not merely an instance of the class it happens to use.
 *
 * The record this check compares against used to be writable through a
 * public setter that trusted whatever object it was handed - forgeable the same way the class
 * check was. AAFM_Registration_Authority (includes/class-aafm-registration-authority.php) now
 * owns that record and never accepts a ready-made object; see its docblock for the mechanism.
 *
 * @param array<int,string>    $enabled Enabled ability names.
 * @param array<string,string> $omitted Receives name => reason for every enabled name left out
 *                                       because it resolved to an object AAFM never registered,
 *                                       so the operator can be told rather than served silently
 *                                       (by reference, appended to, not reset - a caller that
 *                                       does not pass one simply does not get this bookkeeping).
 * @return list<string>
 */
function aafm_ownership_filter_server_tools( array $enabled, array &$omitted = array() ): array {
	$owned = array();
	foreach ( $enabled as $name ) {
		// wp_has_ability() first: an enabled name with nothing registered (a bridge wrapper whose host
		// plugin is inactive) is ordinary, and wp_get_ability() raises _doing_it_wrong for it.
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability instanceof WP_Ability ) {
			continue;
		}
		// Require the exact object aafm_register_ability_with_log() (register.php) returned for
		// this name, not merely an instance of the class it uses. A class check is forgeable - a
		// caller can pass that same public, non-final class as its own `ability_class` - but a
		// caller cannot hand back the specific object our own wp_register_ability() call produced.
		// An object resolved here that is not that exact instance proves a different plugin's
		// registration won this name, not ours, so admitting it into the server would silently
		// hand it every permission, allowlist, rate-limit, and audit guarantee this plugin's own
		// name implies but never actually enforces for it.
		if ( aafm_remember_registered_ability( $name ) !== $ability ) {
			$omitted[ $name ] = 'name_claimed';
			continue;
		}
		$owned[] = $name;
	}
	return $owned;
}

/**
 * The full set of ability names the server should advertise: native enabled + bridged wrappers.
 *
 * The bridged wrapper names (aafm-bridge/<slug>) are derived from the enabled foreign slugs.
 * aafm_build_server_tools() skips any name with no registered WP_Ability, so a wrapper that
 * failed to register (host plugin inactive) is naturally excluded downstream.
 *
 * @return array<int,string>
 */
function aafm_all_server_ability_names(): array {
	$native  = function_exists( 'aafm_get_enabled_abilities' ) ? aafm_get_enabled_abilities() : array();
	$bridged = array();
	foreach ( aafm_get_enabled_bridged_abilities() as $foreign_slug ) {
		$bridged[] = aafm_bridge_tool_name( $foreign_slug );
	}
	return array_values( array_unique( array_merge( $native, $bridged ) ) );
}

/**
 * Whether the current user passes an ability's UNDECORATED permission callback.
 *
 * Uses the raw callback stashed at registration (aafm_remember_raw_permission) so a
 * list-time visibility check never writes a denied audit row. Unknown abilities (no
 * stashed callback) are treated as not-callable - fail closed. A callback that throws is audited
 * and denied rather than allowed to escape, except when the operator has asked for re-throws.
 *
 * @param string              $ability_name Ability name, e.g. "aafm/trash-post".
 * @param array<string,mixed> $input        Input to pass to the permission callback.
 * @return bool
 * @throws \Throwable When the aafm_rethrow_ability_exceptions filter is on, so a development site
 *                    keeps a crashing permission callback loud instead of silently hiding a tool.
 */
function aafm_user_can_call_ability( string $ability_name, array $input = array() ): bool {
	$permission = aafm_remember_raw_permission( $ability_name );
	if ( ! is_callable( $permission ) ) {
		return false;
	}

	// This is the UNDECORATED callback, so the Throwable guard in the decorated closure
	// (aafm_register_ability_with_log(), register.php) does not cover it. For a bridged wrapper
	// that callback delegates into a foreign ability, and this function runs inside
	// aafm_filter_mcp_tools_list()'s per-tool loop - so one throwing vendor callback would take
	// down the ENTIRE tools/list response, hiding every healthy tool too, not just its own.
	// aafm_user_can_discover_ability() carries the same guard over the one branch that never
	// reaches this function, so every path into the listing loop is covered.
	try {
		return true === $permission( $input );
	} catch ( \Throwable $e ) {
		return aafm_deny_crashed_permission_check( $ability_name, $e );
	}
}

/**
 * Fail closed on a permission callback that threw, and leave a record of why.
 *
 * Shared by both discovery choke points so one throwing vendor callback is handled identically
 * whichever branch reached it.
 *
 * @param string     $ability_name Ability whose permission check crashed.
 * @param \Throwable $e            The caught throwable.
 * @return bool Always false.
 * @throws \Throwable When the aafm_rethrow_ability_exceptions filter is on, so a development site
 *                    keeps a crashing permission callback loud instead of silently hiding a tool.
 */
function aafm_deny_crashed_permission_check( string $ability_name, \Throwable $e ): bool {
	/** This filter is documented in includes/register.php, at the execute-side catch. */
	// A bridged tool's crash stays quiet by default, as on the execute side, so its text never
	// reaches the client.
	if ( apply_filters( 'aafm_rethrow_ability_exceptions', defined( 'WP_DEBUG' ) && WP_DEBUG && 0 !== strpos( $ability_name, 'aafm-bridge/' ), $e ) ) {
		// Worth knowing before turning this on: the callers below are reached from
		// aafm_build_server_tools() as well as from tools/list, and the adapter builds its server
		// inside mcp_adapter_init, which on a web request is hooked on rest_api_init priority 15
		// (McpAdapter::instance(), vendor/wordpress/mcp-adapter/includes/Core/McpAdapter.php:59-64;
		// the init priority 20 branch is WP-CLI only). So on a WP_DEBUG site a throwing cap filter
		// fatals the request that builds the tools, which is a request to the MCP route (or
		// WP-CLI), not other REST traffic. aafm_build_server_tools() walks the
		// permission callbacks behind an is_user_logged_in() gate, so ordinary page loads and
		// anonymous REST requests never reach it and tools/list is the rest. That was true before
		// this guard existed too - the bare `$permission( $input )` propagated identically - but the
		// switch is what makes it a choice, so say so here.
		throw $e;
	}

	// Fail closed, consistent with the not-callable branch in aafm_user_can_call_ability(). Ordinary
	// denials are deliberately not audited (see that function's docblock) because that would write a
	// row per tool per listing - but a crash is not an ordinary denial, and staying silent would
	// hide the tool from discovery with no record anywhere, since the audited tools/call path is
	// then never reached.
	//
	// Once per (ability, failure) per request, though, not once per check. Read that bound
	// literally, because the ability name is half the key: this removes the REPEAT-CHECK
	// multiplier, not the per-ability row. An MCP request runs the loop twice, once when
	// aafm_build_server_tools() builds the server on rest_api_init and again in
	// aafm_filter_mcp_tools_list at tools/list, so the second pass writes nothing; a single pass
	// over the catalog still writes one row per affected ability.
	// Measured with a throwing user_has_cap filter and the whole native catalog
	// enabled: 83 abilities checked, 38 rows written (the other 45 fail closed before they reach
	// the capability check), a second pass in the same request adds zero, and a genuinely
	// different exception on an already-recorded ability still writes its own row.
	//
	// A per-ability row is the deliberate trade. The alternative bound - one row per request,
	// whatever crashed - would hide which abilities a partially broken cap filter takes out, and
	// that is the diagnostic the row exists to carry. What the callers must not do is write a row
	// per CHECK: they run over every enabled ability, and aafm_build_server_tools() does that on
	// every request that builds the tool set (MCP route requests and WP-CLI), so the
	// un-deduped shape was rows-per-ability times passes-per-request with nothing to bound it
	// (the pruner is retention-day based, not size based).
	//
	// The static is request-scoped on php-fpm and mod_php, which is what WordPress almost always
	// runs on. Under a persistent worker SAPI (FrankenPHP worker mode, RoadRunner, Swoole) or
	// inside one long-lived wp CLI process it outlives the request, so a repeat of the byte-identical
	// crash in a LATER request is not re-recorded. Keying it on something request-unique costs more
	// than it buys: the suppressed row would be an exact duplicate of one already in the table.
	static $seen = array();
	$detail      = aafm_build_activity_detail_from_exception( $e );
	$key         = $ability_name . '|' . $detail;
	if ( ! isset( $seen[ $key ] ) ) {
		$seen[ $key ] = true;
		$user         = wp_get_current_user();
		aafm_log_activity(
			array(
				'ability'           => $ability_name,
				'status'            => 'denied',
				'principal_user_id' => (int) $user->ID,
				'principal_login'   => (string) $user->user_login,
				'client_id'         => aafm_oauth_current_client_id(),
				// Its own type, never the 'ability_call' default. This row names a REAL ability,
				// so aafm_agent_call_count()'s synthetic-name exclusions cannot see it - and the
				// callers run on every REST request that carries a logged-in user, with zero MCP
				// traffic needed, so under the default type a throwing vendor cap filter flipped the
				// dashboard's "Make your first call" step and every other consumer of that count
				// with no agent involved.
				'event_type'        => 'permission_check_crashed',
				'detail'            => $detail,
			)
		);
	}

	return false;
}

/**
 * The discovery-time floor shared by every case in aafm_ability_list_permission() below whose
 * per-object edit gate can resolve to edit_posts, edit_others_posts, OR edit_published_posts
 * (a role holding ANY one of the three can execute the real per-object check on the right
 * object) - written out identically eight times below before this existed. True when the
 * caller holds ANY of the three.
 *
 * @return bool
 */
function aafm_can_edit_post_family(): bool {
	return current_user_can( 'edit_posts' )
		|| current_user_can( 'edit_others_posts' )
		|| current_user_can( 'edit_published_posts' );
}

/**
 * Delete counterpart to aafm_can_edit_post_family(): the discovery-time floor for a per-object
 * delete gate that can resolve to delete_posts, delete_others_posts, OR
 * delete_published_posts.
 *
 * @return bool
 */
function aafm_can_delete_post_family(): bool {
	return current_user_can( 'delete_posts' )
		|| current_user_can( 'delete_others_posts' )
		|| current_user_can( 'delete_published_posts' );
}

/**
 * Whether ANY taxonomy matching $tax_args grants the caller $cap_prop (a property name on
 * WP_Taxonomy::$cap, e.g. 'edit_terms' or 'manage_terms'). Shared by the three
 * foreach ( get_taxonomies(...) as $tax_object ) loops in aafm_ability_list_permission() below,
 * which differ only in the taxonomy filter and the capability property they check.
 *
 * @param array<string,mixed> $tax_args  get_taxonomies() args, e.g. array() or array('public'=>true).
 * @param string              $cap_prop  Property name on WP_Taxonomy::$cap to check.
 * @return bool
 */
function aafm_any_taxonomy_grants( array $tax_args, string $cap_prop ): bool {
	foreach ( get_taxonomies( $tax_args, 'objects' ) as $tax_object ) {
		if ( $tax_object instanceof WP_Taxonomy && current_user_can( $tax_object->cap->{$cap_prop} ) ) {
			return true;
		}
	}
	return false;
}

/**
 * An object-INDEPENDENT discovery predicate for abilities whose execute-time
 * permission_callback needs a specific object id from the input.
 *
 * The tools/list visibility check runs with empty input, but several abilities gate
 * on a per-object capability (e.g. edit_post( $id )) that is always false when no id is
 * present. With empty input those tools would be hidden even from a fully capable user,
 * so they become undiscoverable and the agent can never call them. This map returns a
 * coarse, id-free "can this user use this kind of tool at all" check used ONLY for
 * discovery; the per-object permission_callback is left untouched and still runs as the
 * hard EXECUTE-time gate (and still denies + audits on objects the user can't act on).
 *
 * Returns null for abilities that have no per-object branch - those fall back to the
 * normal empty-input callable check, which is already correct for them.
 *
 * Page caps are derived from the 'page' post-type object so the mapping stays correct
 * if the page caps are ever remapped, rather than hardcoding 'edit_pages'/'delete_pages'.
 *
 * @param string $name Ability name, e.g. "aafm/update-post".
 * @return callable():bool|null Discovery predicate, or null when no override is needed.
 */
function aafm_ability_list_permission( string $name ): ?callable {
	switch ( $name ) {
		// Single-item reads: as discoverable as their list siblings get-posts/get-pages,
		// which gate on the generic 'read' capability.
		case 'aafm/get-post':
		case 'aafm/get-page':
			return static fn(): bool => current_user_can( 'read' );

		// aafm/get-user gates on list_users (object-independent), so it needs no case
		// here - it falls through to its real permission_callback with empty input,
		// which is the correct answer (same as the get-users list sibling).

		// aafm/get-site-settings and aafm/update-site-settings both gate on manage_options
		// (object-independent, no per-object branch), so neither needs a case - each falls
		// through to its real permission_callback with empty input, which is the correct
		// answer. Discovery is proven in SiteSettingsTest (an admin sees them, an editor
		// does not). Documented here so a future maintainer doesn't add a redundant case.

		// aafm/get-activity-log gates on manage_options (object-independent, no per-object
		// branch), so it needs no case - it falls through to its real permission_callback
		// with empty input, the correct answer. Proven in ActivityLogTest.

		// All menu abilities (reads AND writes) gate on the object-independent
		// edit_theme_options capability, so none needs a server.php case; proven in MenusTest.
		// WordPress has no per-menu capability, so there is nothing to scope per id - each menu
		// ability falls through to its real permission_callback with empty input, which is the
		// correct discovery answer for reads and writes alike.

		// Block-theme navigation: update-navigation gates per object on edit_post for a wp_navigation
		// post (aafm_perm_navigation_object), which is false with empty input at discovery. Core maps
		// every wp_navigation primitive capability to edit_theme_options (create_initial_post_types()),
		// so that is the floor, the same cap the menu tools above use. list-navigations gates on
		// edit_theme_options directly and needs no case. Proven in NavigationTest.
		case 'aafm/update-navigation':
			return static fn(): bool => current_user_can( 'edit_theme_options' );

		// The FSE family (get-active-theme, list-themes, list-templates, get-template,
		// get-global-styles, and update-template) gates on the same object-independent
		// edit_theme_options capability, so none needs a server.php case either. WordPress has no
		// per-theme or per-template capability, so there is nothing to scope per id; each falls
		// through to its real permission_callback with empty input, the correct discovery answer
		// for the reads and the single write alike. Proven in ThemesTest (an admin discovers
		// update-template, an editor does not).

		// Reusable-block reads/writes: get-block, update-block, and delete-block gate
		// per-object on edit_post/delete_post on the wp_block id (aafm_perm_block_object /
		// aafm_perm_block_delete_object), which is false with empty input at discovery. wp_block is
		// registered with the SAME literal primitive cap names as the built-in post type
		// (edit_posts, edit_others_posts, edit_published_posts, delete_posts, delete_others_posts,
		// delete_published_posts - confirmed in core's create_initial_post_types()), so the floor
		// mirrors update-post/trash-post below exactly: every OR branch map_meta_cap can resolve
		// edit_post/delete_post to for wp_block, never a standalone private-posts arm (wp_block has
		// no author-facing private-status workflow anyway). Refined per-object at execute.
		// list-blocks and create-block gate on the object-independent edit_posts floor directly, so
		// they need no case here (they fall through to aafm_perm_blocks_floor, the correct answer).
		//
		// Per-plugin SEO integrations (Yoast / Rank Math / AIOSEO): every *-get-post / *-update-post
		// / *-get-schema / *-update-schema gates per-object on edit_post($id) (SEO data is post
		// content, via aafm_can_edit_post_object -> aafm_perm_seo_post_object) - false with empty
		// input, so discovery uses the SAME floor that per-object branch can resolve to: edit_posts
		// (author, draft-shaped), edit_others_posts (any other author's post), or
		// edit_published_posts (author's own published/scheduled post). Never a standalone
		// edit_private_posts arm - core only ever pairs that with edit_others_posts, so it adds
		// nothing edit_others_posts doesn't already cover (see the update-page case below for the
		// full citation). Refined per-object at execute. The *-get-head abilities have their own
		// edit_posts-floor permission_callback, so they need no case here: each falls through to that
		// callback with empty input (the per-object edit_post refinement runs inside its execute).
		case 'aafm/yoast-get-post':
		case 'aafm/yoast-update-post':
		case 'aafm/rankmath-get-post':
		case 'aafm/rankmath-update-post':
		case 'aafm/rankmath-get-schema':
		case 'aafm/rankmath-update-schema':
		case 'aafm/aioseo-get-post':
		case 'aafm/aioseo-update-post':
			// Slim SEO gates per-object on the SAME shared aafm_perm_seo_post_object() as the three
			// SEO integrations above (edit_post($id), false with empty input), so it needs the
			// identical discovery floor - added 1.7.4, missed here would leave the ability
			// registered and enabled but silently undiscoverable/uncallable over the real wire.
		case 'aafm/slim-seo-get-post':
		case 'aafm/slim-seo-update-post':
			return static fn(): bool => aafm_can_edit_post_family();

		// The Events Calendar (added 1.7.4): events/venues/organizers each register with their
		// OWN capability_type (tribe_event(s) / tribe_venue(s) / tribe_organizer(s)) and
		// map_meta_cap true, so the per-object edit_tribe_event($id)/edit_tribe_venue($id)/
		// edit_tribe_organizer($id) checks are false with empty input - the same shape as the
		// core update-post case below, just against a different capability family per object
		// type. Each floor is the OR of that type's own edit_{plural}/edit_others_{plural}/
		// edit_published_{plural} caps, mirroring aafm_can_edit_post_family()'s shape exactly.
		// Reads of tickets/attendees for one event (tec-get-tickets, tec-get-ticket,
		// tec-get-attendees) are gated on the PARENT EVENT's per-object cap (Amendment 16), so
		// they share the event floor, not a bare Event Tickets cap. Lists and creates
		// (tec-get-events/-venues/-organizers, tec-create-event/-venue/-organizer) are
		// object-independent and need no case here - each falls through to its real
		// permission_callback with empty input, the correct discovery answer.
		case 'aafm/tec-get-tickets':
		case 'aafm/tec-get-ticket':
		case 'aafm/tec-get-attendees':
			return static fn(): bool => current_user_can( 'edit_tribe_events' )
				|| current_user_can( 'edit_others_tribe_events' )
				|| current_user_can( 'edit_published_tribe_events' );
		case 'aafm/tec-update-event':
			return static fn(): bool => current_user_can( 'edit_tribe_events' )
				|| current_user_can( 'edit_others_tribe_events' )
				|| current_user_can( 'edit_published_tribe_events' );
		case 'aafm/tec-delete-event':
			return static fn(): bool => current_user_can( 'delete_tribe_events' )
				|| current_user_can( 'delete_others_tribe_events' )
				|| current_user_can( 'delete_published_tribe_events' );
		case 'aafm/tec-update-venue':
			return static fn(): bool => current_user_can( 'edit_tribe_venues' )
				|| current_user_can( 'edit_others_tribe_venues' )
				|| current_user_can( 'edit_published_tribe_venues' );
		case 'aafm/tec-update-organizer':
			return static fn(): bool => current_user_can( 'edit_tribe_organizers' )
				|| current_user_can( 'edit_others_tribe_organizers' )
				|| current_user_can( 'edit_published_tribe_organizers' );

		// tec-get-event/-venue/-organizer's real gate (aafm_tec_perm_read_*()) allows anyone who
		// clears the object-independent 'read' floor to read a PUBLISHED object, falling back to
		// the edit family only for a non-published one - mirroring aafm_perm_get_post()'s own
		// aafm_can_read_post_object() convention for core content. The coarse 'read' floor is the
		// correct discovery answer here (same as the core aafm/get-post and aafm/get-page cases
		// above), not the edit family: gating discovery on edit access would hide the tool from a
		// caller who can read every published event/venue/organizer but holds no edit capability
		// at all.
		case 'aafm/tec-get-event':
		case 'aafm/tec-get-venue':
		case 'aafm/tec-get-organizer':
			return static fn(): bool => current_user_can( 'read' );

		// Avada (added 1.7.4) and WPBakery (1.12.0): these gate per-object on
		// aafm_can_edit_post_object() via aafm_perm_avada_post_object() (includes/abilities/avada.php),
		// which resolves the post type's own edit cap, so a post OR a page the caller can edit
		// passes. The floor is therefore the post family OR the page floor update-page already
		// derives from the page post type object (reused, not copied), so a role holding
		// edit_pages without edit_posts still sees the tools it can call.
		// The Studio list gates on manage_options, and runs only while the Studio import is switched on (operator
		// decision B), so discovery checks both: an administrator never sees a list that only answers 403 (review F4).
		case 'aafm/avada-list-studio-items':
			return static fn(): bool => current_user_can( 'manage_options' ) && aafm_avada_studio_approved();

		case 'aafm/avada-get-page-content':
		case 'aafm/avada-replace-text':
		case 'aafm/avada-update-element':
		case 'aafm/avada-insert-element':
		case 'aafm/avada-move-element':
		case 'aafm/avada-remove-element':
		case 'aafm/avada-insert-library-item':
		case 'aafm/avada-update-page-options':
		case 'aafm/wpbakery-get-page-content':
		case 'aafm/wpbakery-replace-text':
		case 'aafm/wpbakery-update-element':
		case 'aafm/wpbakery-insert-element':
		case 'aafm/wpbakery-move-element':
		case 'aafm/wpbakery-remove-element':
		case 'aafm/wpbakery-insert-template':
			return static function (): bool {
				if ( aafm_can_edit_post_family() ) {
					return true;
				}
				$page_floor = aafm_ability_list_permission( 'aafm/update-page' );
				return null !== $page_floor && (bool) $page_floor();
			};
		// The same floor, plus unfiltered_html, which aafm_perm_wpbakery_page_code() requires for every field and
		// aafm_perm_avada_page_css() requires for page CSS.
		case 'aafm/wpbakery-update-page-code':
		case 'aafm/avada-update-page-css':
			return static function (): bool {
				if ( ! current_user_can( 'unfiltered_html' ) ) {
					return false;
				}
				if ( aafm_can_edit_post_family() ) {
					return true;
				}
				$page_floor = aafm_ability_list_permission( 'aafm/update-page' );
				return null !== $page_floor && (bool) $page_floor();
			};

		// GeoDirectory (added 1.7.4, default-off): gd_place registers with the literal
		// 'capability_type' => 'post', so its mapped caps are the SAME primitive names as the
		// built-in post type. geodirectory-get-listings (list) and geodirectory-create-listing
		// (create) are object-independent and need no case here - each falls through to its
		// real permission_callback with empty input, the correct discovery answer.
		//
		// aafm_perm_geodirectory_get() gates on the LITERAL edit_posts
		// capability as an unconditional first check, not the wider edit family, so discovery
		// must match that exact floor - the family() approximation below was showing the tool
		// to a caller (e.g. one holding only edit_others_posts) who could never actually call
		// it. aafm_perm_geodirectory_update() has no such unconditional check - it is purely
		// per-object (current_user_can( 'edit_post', $post->ID )) - so it keeps the same
		// conservative family() approximation used for every other per-object content-edit
		// ability, which can only ever show the tool to a caller who may or may not be able to
		// touch a given object, never to one who is refused regardless of the object.
		case 'aafm/geodirectory-get-listing':
			return static fn(): bool => current_user_can( 'edit_posts' );
		case 'aafm/geodirectory-update-listing':
			return static fn(): bool => aafm_can_edit_post_family();

		// ACF integration, post fields: gates per-object on edit_post($id) (aafm_perm_acf_post ->
		// aafm_can_edit_post_object), false with empty input - same floor as the SEO family above,
		// for the same reason (both delegate to the identical shared content-edit gate).
		// acf-list-field-groups gates on the object-independent edit_posts floor directly, so it
		// needs no case here: it falls through to aafm_perm_acf_list_field_groups with empty input,
		// the correct discovery answer.
		case 'aafm/acf-get-post-fields':
		case 'aafm/acf-update-post-fields':
			return static fn(): bool => aafm_can_edit_post_family();

		// ACF integration, term fields: gates per-object on edit_term($term_id)
		// (aafm_perm_acf_term), NOT edit_post - a genuinely different mechanism from the post-fields
		// case just above, despite the superficial "ACF integration" family resemblance. edit_term
		// resolves through map_meta_cap to the TARGET TAXONOMY's own edit_terms capability (default
		// manage_categories, but a decoupled custom cap on a custom taxonomy), with no
		// author/published/private branching at all - terms have no author or visibility states the
		// way posts do. The taxonomy is unknown at discovery (empty input), so this loops the
		// exposed set, the same shape create-term/update-term and term-meta below use.
		//
		// Deliberately its OWN case, split from term-meta below, rather than sharing
		// that loop: aafm_perm_acf_term() accepts ANY existing term and checks edit_term($id)
		// directly, with NO aafm_validate_taxonomy()-style public-taxonomy restriction - unlike
		// term-meta, which routes every request through aafm_validate_term_meta_request() ->
		// aafm_validate_taxonomy() and IS restricted to public taxonomies. Sharing term-meta's
		// public-only loop was too narrow for ACF term-fields specifically: a role holding a
		// non-public taxonomy's own decoupled edit_terms cap could genuinely execute ACF
		// term-fields on that taxonomy's terms, yet was hidden from the tool. So this loops EVERY
		// registered taxonomy, public or not, matching aafm_perm_acf_term()'s real, broader floor.
		case 'aafm/acf-get-term-fields':
		case 'aafm/acf-update-term-fields':
			return static fn(): bool => aafm_any_taxonomy_grants( array(), 'edit_terms' );

		// ACF integration, user fields: gates per-object on edit_user($id) PLUS the object-
		// independent edit_users floor (aafm_perm_acf_user requires both, mirroring
		// aafm_perm_update_user) - and since edit_users is already required, the self-edit branch
		// of the edit_user meta cap adds nothing beyond it. So edit_users alone is the exact
		// execute-time floor, not an approximation of it; no widening needed here.
		case 'aafm/acf-get-user-fields':
		case 'aafm/acf-update-user-fields':
			return static fn(): bool => current_user_can( 'edit_users' );
		// wc-update-customer writes a user's PII and gates per-object on edit_user($customer_id),
		// which is false with empty input, so discovery uses the object-independent floor
		// (the WooCommerce cap plus edit_users). The per-object permission_callback still
		// re-checks the specific account at execute time.
		case 'aafm/wc-update-customer':
			return static fn(): bool => aafm_wc_perm() && current_user_can( 'edit_users' );
		// WooCommerce integration: every product, product-variation, global product-attribute,
		// order, order-note, order-refund, and customer ability (wc-list-products, wc-get-product,
		// wc-create-product, wc-update-product, wc-delete-product, wc-list-product-variations,
		// wc-get-product-variation, wc-create-product-variation, wc-update-product-variation,
		// wc-delete-product-variation, wc-list-product-attributes,
		// wc-create-product-attribute, wc-update-product-attribute,
		// wc-list-orders, wc-get-order, wc-create-order, wc-update-order, wc-update-order-status,
		// wc-list-order-notes, wc-create-order-note,
		// wc-list-order-refunds, wc-get-order-refund, wc-create-order-refund,
		// wc-list-customers, wc-get-customer, wc-create-customer,
		// wc-list-coupons, wc-get-coupon,
		// wc-create-coupon, wc-update-coupon, wc-list-shipping-zones,
		// wc-get-shipping-zone, wc-create-shipping-zone, wc-update-shipping-zone,
		// wc-list-shipping-methods, wc-get-shipping-method,
		// wc-create-shipping-method, wc-update-shipping-method)
		// gates on the object-independent manage_woocommerce capability, so NONE needs a
		// server.php case - each falls through to its real permission_callback with empty
		// input, the correct discovery answer. Proven in WooProductsTest / WooVariationsTest /
		// WooAttributesTest / WooOrdersTest / WooOrderNotesRefundsTest / WooCustomersTest /
		// WooCouponsTest / WooShippingTest (admin discovers, editor does not).

		case 'aafm/get-block':
		case 'aafm/update-block':
			return static fn(): bool => aafm_can_edit_post_family();
		case 'aafm/delete-block':
			return static fn(): bool => aafm_can_delete_post_family();

		// User writes: update/delete gate per-object on edit_user($id)/delete_user($id),
		// which is false with empty input - so the per-object permission_callback would
		// hide the tool from every capable admin at discovery. Use the object-independent
		// floor (edit_users / delete_users) so a capable admin can SEE the tool; the
		// per-object permission_callback still re-checks the specific user at execute time.
		// create-user gates on create_users (object-independent), so it needs no case and
		// correctly falls through to its real permission_callback with empty input.
		case 'aafm/update-user':
			return static fn(): bool => current_user_can( 'edit_users' );
		case 'aafm/delete-user':
			return static fn(): bool => current_user_can( 'delete_users' );

		// Post writes: the per-object edit_post()/delete_post() (aafm_can_edit_post_object /
		// aafm_can_delete_post_object) refine one of these OR branches - author + draft-shaped
		// status -> edit_posts; ANY other author's post -> edit_others_posts; author's own
		// published/scheduled post -> edit_published_posts (never a standalone edit_private_posts
		// arm; see the update-page case below for the full citation of why). Previously this
		// checked edit_posts alone, hiding update-post/replace-in-post/set-featured-image from a
		// role holding only edit_others_posts or only edit_published_posts even though the
		// per-object check genuinely passes for them on a real post - the same class of mismatch
		// Task 8 fixed for update-page, just never carried over to its sibling here.
		case 'aafm/update-post':
		case 'aafm/replace-in-post':
		case 'aafm/replace-block':
		case 'aafm/set-featured-image':
			return static fn(): bool => aafm_can_edit_post_family();
		case 'aafm/trash-post':
		case 'aafm/delete-post':
			return static fn(): bool => aafm_can_delete_post_family();

		// CPT creation: the type isn't known at discovery time (empty input), and
		// aafm_perm_create_cpt_item checks nothing beyond the type's own bare
		// edit_posts-equivalent cap (create is pre-insert - no author/status branching, no
		// map_meta_cap gate). Previously this checked the literal core 'edit_posts' string,
		// which is wrong for any allowlisted CPT registered with its own capability_type (e.g.
		// 'product' -> edit_products): a role holding edit_products but not literal edit_posts
		// could genuinely create a draft product, yet was hidden from the tool. Fixed by looping
		// every type aafm_validate_post_type() would actually accept (aafm_allowed_post_types() -
		// post/page always-on plus whatever the operator has allowlisted) and checking each
		// type's OWN cap->edit_posts, the same "loop the exposed set" shape create-term/
		// update-term and the term-meta/ACF-term-fields cases below already use for taxonomies.
		case 'aafm/create-cpt-item':
			return static function (): bool {
				foreach ( aafm_allowed_post_types() as $type ) {
					$pto = get_post_type_object( $type );
					if ( $pto instanceof WP_Post_Type && current_user_can( $pto->cap->edit_posts ) ) {
						return true;
					}
				}
				return false;
			};

		// CPT updates: per-object edit (aafm_can_edit_post_object / aafm_writable_type_caps),
		// the identical shape to update-post above, but resolved through EACH exposed type's
		// OWN cap object rather than the literal core primitive names, for the same
		// custom-capability_type reason as create-cpt-item just above. Previously this shared
		// create-cpt-item's bare literal edit_posts check, which was wrong twice over: wrong for
		// a custom capability_type, AND missing the edit_others_posts/edit_published_posts
		// widening every sibling per-object case already got. aafm_writable_type_caps
		// additionally requires map_meta_cap===true before it will return a cap object at all
		// (a non-mapped type's per-object edit_post check degrades to a bare singular primitive
		// with no author/status containment and is refused outright), so the loop below skips
		// any type that fails that same gate - matching the execute-time floor exactly rather
		// than approximating it.
		case 'aafm/update-cpt-item':
			return static function (): bool {
				foreach ( aafm_allowed_post_types() as $type ) {
					$caps = aafm_type_caps( $type );
					if ( ! $caps['mapped'] || ! $caps['object'] instanceof WP_Post_Type ) {
						continue;
					}
					$pto = $caps['object'];
					if ( current_user_can( $pto->cap->edit_posts )
						|| current_user_can( $pto->cap->edit_others_posts )
						|| current_user_can( $pto->cap->edit_published_posts )
					) {
						return true;
					}
				}
				return false;
			};

		// Governed post-meta (get/update/delete + bulk read): all gate on per-object
		// edit_post (reads included - meta can hold private data), so discovery uses the
		// same widened edit_posts/edit_others_posts/edit_published_posts floor as update-post
		// just above, refined per-object at execute time.
		case 'aafm/get-post-meta':
		case 'aafm/get-all-post-meta':
		case 'aafm/update-post-meta':
		case 'aafm/delete-post-meta':
			return static fn(): bool => aafm_can_edit_post_family();

		// Governed user-meta (get/update/delete): all gate per-object on edit_user($id) -
		// reads included, since user meta can hold private data. The user id is unknown at
		// discovery (empty input), so use the object-independent edit_users floor, refined
		// per-object at execute time. Mirrors the post-meta family.
		case 'aafm/get-user-meta':
		case 'aafm/update-user-meta':
		case 'aafm/delete-user-meta':
			return static fn(): bool => current_user_can( 'edit_users' );

		// Page writes: derive edit_pages/delete_pages from the page post-type object.
		case 'aafm/update-page':
			return static function (): bool {
				$pto = get_post_type_object( 'page' );
				if ( ! $pto instanceof WP_Post_Type ) {
					return false;
				}
				// The floor here has to be an OR across every primitive capability
				// map_meta_cap('edit_page', ...) can resolve to for SOME object, not just the
				// author-editing-their-own-page case (cap->edit_posts, which for the page post
				// type object IS the edit_pages capability). A role holding only
				// edit_others_pages can still edit another author's draft/pending page, since
				// that branch adds no other required cap. A role holding only
				// edit_published_pages can still edit a published or scheduled page they
				// authored themselves, again the only cap map_meta_cap adds for that case.
				//
				// Deliberately NO edit_private_pages arm. Verified against core's
				// map_meta_cap('edit_page', ...) (wp-includes/capabilities.php, the edit_post/
				// edit_page branch): a private page the CURRENT USER authored does not get its own
				// branch - 'private' isn't 'publish'/'future'/'trash', so it falls into the same
				// else arm as a draft and adds cap->edit_posts (already covered by the first arm
				// above), never cap->edit_private_posts. edit_private_posts only ever appears
				// paired with edit_others_posts, for SOMEONE ELSE'S private page - so a role
				// holding edit_private_pages ALONE (without edit_others_pages) can never satisfy
				// map_meta_cap for any object, on any branch. Keeping it as a standalone OR arm
				// would show the tool to a role that can never actually call it - the same class of
				// defect this comment used to defend keeping, before that was found to be wrong
				// and corrected. Removal is safe: anyone who also holds
				// edit_others_pages still matches through that arm.
				return current_user_can( $pto->cap->edit_posts )
					|| current_user_can( $pto->cap->edit_others_posts )
					|| current_user_can( $pto->cap->edit_published_posts );
			};
		case 'aafm/trash-page':
		case 'aafm/delete-page':
			return static function (): bool {
				$pto = get_post_type_object( 'page' );
				if ( ! $pto instanceof WP_Post_Type ) {
					return false;
				}
				// Mirrors the update-page floor above, for the delete side: per-object
				// delete_page (aafm_can_delete_post_object) resolves to delete_posts (author,
				// draft-shaped), delete_others_posts (any other author's page), or
				// delete_published_posts (author's own published/scheduled page) - the page
				// post-type object's own cap names for those primitives. Never a standalone
				// delete_private_posts arm, for the identical reason edit_private_pages is
				// excluded above: core only ever pairs it with delete_others_posts. Previously
				// this checked delete_posts alone, hiding trash-page/delete-page from a role
				// holding only delete_others_pages or only delete_published_pages even though the
				// per-object check genuinely passes for them on a real page (mirroring update-page's
				// original defect one field over).
				return current_user_can( $pto->cap->delete_posts )
					|| current_user_can( $pto->cap->delete_others_posts )
					|| current_user_can( $pto->cap->delete_published_posts );
			};

		// create-comment has NO per-object component at all (aafm_perm_create_comment is a bare
		// moderate_comments check - the comment doesn't exist yet and its author is forced to the
		// current user), so moderate_comments is the exact, complete execute-time floor for it.
		// Split into its own case so it stops sharing a closure with the three
		// per-object comment tools below, which genuinely need a different floor.
		case 'aafm/create-comment':
			return static fn(): bool => current_user_can( 'moderate_comments' );

		// moderate-comment/update-comment/delete-comment additionally require
		// current_user_can('edit_comment', $id) beyond moderate_comments. Verified directly
		// against core (wp-includes/capabilities.php, the 'edit_comment' branch of
		// map_meta_cap()): edit_comment resolves to map_meta_cap('edit_post', user, $post->ID) on
		// the comment's PARENT POST - or, if the parent post no longer exists (an orphaned
		// comment), falls back to the single literal primitive map_meta_cap('edit_posts', user)
		// with NO type-specific or author/status branching at all.
		//
		// That parent post is NOT restricted to any allowlist: aafm_exec_create_comment() accepts
		// comment_post_ID for ANY real post get_post() returns, regardless of post_type - so a
		// comment's parent could be of a post type this plugin never exposes for content writes at
		// all. A provably-complete narrowed floor would therefore need to loop EVERY registered
		// post type site-wide (not just aafm_allowed_post_types()), branch per type on whether
		// map_meta_cap is enabled (a non-mapped type collapses to a single literal
		// cap->edit_post primitive, not the edit_posts/edit_others_posts/edit_published_posts OR
		// used everywhere else in this function), AND separately cover the orphaned-comment
		// fallback to literal edit_posts - each piece a real, independent way to get the proof
		// wrong and hide a tool from someone who can genuinely use it, which is a worse defect
		// than the current over-broad state. No built-in WordPress role produces the gap this
		// leaves (Editor and Administrator, the only two with moderate_comments, both already
		// hold edit_posts and edit_others_posts), so this stays a bare moderate_comments check -
		// left alone deliberately rather than narrowed on an incomplete proof, per the same
		// "widen freely, narrow only when provably safe" posture as the rest of this function.
		case 'aafm/moderate-comment':
		case 'aafm/update-comment':
		case 'aafm/delete-comment':
			return static fn(): bool => current_user_can( 'moderate_comments' );

		// Revisions: list/get/restore all gate per-object on edit_post on the parent
		// (aafm_revision_parent_editable -> aafm_can_edit_post_object) - reads included, since a
		// revision can hold content from when the post was private. Discovery uses the same
		// widened edit_posts/edit_others_posts/edit_published_posts floor as update-post above,
		// refined per-object at execute.
		case 'aafm/list-revisions':
		case 'aafm/get-revision':
		case 'aafm/restore-revision':
		case 'aafm/delete-revision':
			return static fn(): bool => aafm_can_edit_post_family();

		// Media writes: the attachment id is unknown at discovery (empty input), so use an
		// object-independent floor. The reads (get-media-item/count-media) need NO case - like
		// get-media they fall through to their object-independent permission_callback. The
		// execute-time permission_callback still enforces per-object edit_post/delete_post on the
		// specific attachment (aafm_perm_update_media / aafm_perm_delete_media check
		// current_user_can('edit_post'|'delete_post', $att_id) DIRECTLY - attachments are a
		// _builtin post type, so they never route through the CPT chokepoint at all). Core
		// registers 'attachment' with capability_type 'post', reusing the same literal primitive
		// names as the built-in post type for edit_posts/edit_others_posts/edit_published_posts and
		// delete_posts/delete_others_posts/delete_published_posts (only create_posts is remapped,
		// to upload_files) - so the floor mirrors update-post/trash-post above, split into its own
		// edit case and delete case since they need different primitives.
		//
		// Previously this checked upload_files as a standalone OR arm. upload_files never appears
		// anywhere in map_meta_cap's resolution of edit_post/delete_post - it only governs whether
		// wp_insert_attachment()/media_handle_upload() will accept a NEW upload, a question the
		// create-side aafm/upload-media ability answers on its own object-independent floor. A role
		// holding upload_files without also holding edit_posts/edit_others_posts/edit_published_posts
		// (default roles never produce this split, but a custom role can) would have been SHOWN
		// update-media/delete-media while genuinely unable to execute either on any attachment - the
		// same "standalone arm that can never resolve" defect already removed from update-page,
		// just in a different family. Removed rather than widened.
		case 'aafm/update-media':
			return static fn(): bool => aafm_can_edit_post_family();
		case 'aafm/delete-media':
			return static fn(): bool => aafm_can_delete_post_family();

		// add-post-terms gates per-object on edit_post on the target post
		// (aafm_perm_add_post_terms -> aafm_can_edit_post_object); the post id is unknown at
		// discovery (empty input), so use the same widened floor as update-post above.
		case 'aafm/add-post-terms':
			return static fn(): bool => aafm_can_edit_post_family();

		// Term writes gate on the TARGET taxonomy's own manage_terms cap (aafm_perm_manage_terms),
		// and the taxonomy is unknown at discovery: with empty input the callback defaults to
		// 'category' and checks manage_categories, which hides both tools from a principal whose
		// only grant is a custom taxonomy's decoupled cap - the one user who can actually call
		// them. Discovery therefore mirrors what the callback accepts across its whole input
		// space: manage_terms on ANY public taxonomy (the same allow-list
		// aafm_validate_taxonomy() enforces). The per-taxonomy callback still runs unchanged as
		// the execute-time gate.
		case 'aafm/create-term':
		case 'aafm/update-term':
			return static fn(): bool => aafm_any_taxonomy_grants( array( 'public' => true ), 'manage_terms' );

		// Term-meta read/write/delete gate per-object on the term (edit_term - the read
		// included, since term meta can hold private data) - the term id is unknown at
		// discovery, so this loops the exposed set the same way the acf-*-term-fields case above
		// does, for the identical reason: edit_term resolves through map_meta_cap to the TARGET
		// TAXONOMY's own edit_terms capability, not edit_posts. Previously this checked edit_posts,
		// which - exactly as documented on the acf-term-fields case above - is neither necessary
		// nor sufficient for edit_terms on a real taxonomy.
		//
		// PUBLIC TAXONOMIES ONLY, unlike acf-term-fields' now-broader loop: every
		// term-meta request routes through aafm_validate_term_meta_request() ->
		// aafm_validate_taxonomy(), which genuinely denies a non-public taxonomy at execute time
		// (aafm_perm_acf_term has no such restriction), so this loop staying public-only still
		// matches its own real, narrower floor exactly.
		case 'aafm/get-term-meta':
		case 'aafm/update-term-meta':
		case 'aafm/delete-term-meta':
			return static fn(): bool => aafm_any_taxonomy_grants( array( 'public' => true ), 'edit_terms' );

		default:
			return null;
	}
}

/**
 * Whether the current user may DISCOVER (see in tools/list) a given ability.
 *
 * Discovery is deliberately decoupled from per-object EXECUTE authorization. For abilities
 * with a per-object permission branch this uses the coarse, id-free predicate from
 * aafm_ability_list_permission() so a capable user can actually see the tool. For every
 * other ability it falls back to the real callback with empty input, which is the correct
 * object-independent check for the general-cap abilities (create-post, get-posts, …).
 *
 * Discovery never grants execution: each ability's permission_callback still runs at
 * execute time and still denies (and audits) on any specific object the user can't touch.
 *
 * A bridged wrapper takes its own path, aafm_user_can_discover_bridged_ability(): the foreign
 * plugin's permission callback often needs an object id that discovery cannot supply.
 *
 * @param string $ability_name Ability name, e.g. "aafm/update-post".
 * @return bool
 * @throws \Throwable When the aafm_rethrow_ability_exceptions filter is on.
 */
function aafm_user_can_discover_ability( string $ability_name ): bool {
	// Allowlist scope check FIRST, before either branch below (228-allowlist-design.md,
	// "Discovery-time chokepoint"): aafm_ability_list_permission() short-circuits past
	// aafm_user_can_call_ability() for every ability with a per-object permission branch
	// (update-post, trash-post, delete-post, and by the same shape most of this plan's own new
	// mapped abilities), so a check placed only inside that function would never run for them.
	// A principal who fails this layer can never discover the tool at all, regardless of which
	// branch would otherwise decide visibility - no audit row, matching the raw-path,
	// no-audit rationale a few lines below for the equivalent bridged-ability case.
	if ( ! aafm_ability_allowed_for_principal( $ability_name, get_current_user_id(), aafm_oauth_current_client_id() ) ) {
		return false;
	}

	$list_permission = aafm_ability_list_permission( $ability_name );
	if ( null !== $list_permission ) {
		// The short-circuit branch needs the same Throwable floor as the fallthrough, and for a
		// closer reason than it looks: every predicate in aafm_ability_list_permission() is a
		// current_user_can() call, which fires map_meta_cap and user_has_cap, and any plugin may hook
		// those. A membership plugin whose user_has_cap callback throws on an unexpected $args shape
		// would take down the whole tools/list response from here, which is verbatim the failure this
		// release exists to stop, just arriving through a native ability instead of a bridged one.
		try {
			return true === $list_permission();
		} catch ( \Throwable $e ) {
			return aafm_deny_crashed_permission_check( $ability_name, $e );
		}
	}
	if ( str_starts_with( $ability_name, AAFM_BRIDGE_NAMESPACE . '/' ) ) {
		return aafm_user_can_discover_bridged_ability( $ability_name );
	}
	return aafm_user_can_call_ability( $ability_name, array() );
}

/**
 * Whether the current user may DISCOVER a bridged wrapper.
 *
 * The probe asks the foreign plugin's own permission callback with empty input. A plugin that
 * guards on an object id (Meta Box, SiteOrigin, Premium Addons, SEOPress, WPForms, WooCommerce,
 * Elementor, ElementsKit) answers no or a WP_Error to that, so the tool used to vanish from
 * tools/list for every role while tools/call still worked. For that one case, an answer of "no"
 * rather than a crash, discovery falls back to an id-free floor: edit_posts by default. The probe
 * cannot tell "no because the id is missing" from "no because the role is wrong", so a role-gated
 * tool also lists for an editor; its call is still refused by the plugin's own check with a denied
 * row. Discovery never grants execution.
 *
 * A callback that crashes, and a foreign ability that is no longer registered, get no floor. The
 * allowlist scope check has already run in the caller.
 *
 * @param string $ability_name Wrapper ability name, for example "aafm-bridge/demo-echo".
 * @return bool
 * @throws \Throwable When the aafm_rethrow_ability_exceptions filter is on.
 */
function aafm_user_can_discover_bridged_ability( string $ability_name ): bool {
	$foreign_slug = aafm_remember_bridge_source( $ability_name );
	if ( null === $foreign_slug ) {
		return false; // This plugin never registered it: fail closed, as aafm_user_can_call_ability() does.
	}

	try {
		$state = aafm_bridge_permission_state( $foreign_slug, array() );
	} catch ( \Throwable $e ) {
		return aafm_deny_crashed_permission_check( $ability_name, $e );
	}

	if ( 'allow' === $state ) {
		return true;
	}
	if ( 'deny' !== $state ) {
		return false; // 'crash' or 'gone': no floor.
	}

	/**
	 * Filters the capability that lets a user discover a bridged tool whose own permission check
	 * needs an object id.
	 *
	 * @since 1.7.8
	 * @param string $capability   Capability the current user must hold. Default 'edit_posts'.
	 * @param string $ability_name Wrapper ability name, for example "aafm-bridge/demo-echo".
	 */
	$capability = apply_filters( 'aafm_bridge_discovery_capability', 'edit_posts', $ability_name );
	if ( ! is_string( $capability ) || '' === $capability ) {
		return false;
	}

	try {
		return current_user_can( $capability );
	} catch ( \Throwable $e ) {
		return aafm_deny_crashed_permission_check( $ability_name, $e );
	}
}

/**
 * Per-connection capability gate for tools/list, applied at request time.
 *
 * The adapter does NOT permission-filter tools/list itself (Phase 0.5.2); it exposes the
 * `mcp_adapter_tools_list` filter (since 0.5.0) which fires while the JSON-RPC method is
 * dispatched - by then the Application Password user IS resolved. We drop any Tool DTO whose
 * backing ability the current user cannot DISCOVER (an object-independent check), so a
 * connection only sees tools it could plausibly use, while the per-object permission_callback
 * still re-checks the specific object at execute time. Non-AAFM tools (no matching enabled
 * ability) are left untouched.
 *
 * @param mixed $tools  Array of Tool DTOs from the adapter.
 * @param mixed $server Adapter server instance (unused).
 * @return mixed Filtered Tool DTOs.
 */
function aafm_filter_mcp_tools_list( $tools, $server = null ) {
	unset( $server );
	if ( ! is_array( $tools ) ) {
		return $tools;
	}

	// Map every server ability - native AND bridged wrappers - to its sanitized MCP tool
	// name once. Bridged wrappers must be gated here too: their raw permission (delegating
	// to the foreign ability) was stashed at registration, so aafm_user_can_discover_ability()
	// resolves the wrapper name and fails closed for an incapable connection. Building the map
	// from natives only would let a wrapper bypass this request-time capability check.
	//
	// Key the map by the name the adapter ACTUALLY gives the tool, not just our sanitized form. The
	// adapter derives a tool's name as McpNameSanitizer::sanitize_name() (which aafm_mcp_tool_name
	// mirrors) and THEN runs it through the mcp_adapter_tool_name filter
	// (RegisterAbilityAsMcpTool::resolve_tool_name). A site that hooks that filter to rename, say,
	// aafm/update-user renames the tool DTO too, so a map built from our sanitized name alone would
	// miss it and leave an enabled admin-only tool ungated in tools/list for an incapable connection.
	// Apply the same filter here so the key matches the DTO's getName().
	$enabled_by_tool_name = array();
	foreach ( aafm_all_server_ability_names() as $ability_name ) {
		$tool_name = aafm_mcp_tool_name( $ability_name );
		$ability   = function_exists( 'wp_get_ability' ) && wp_has_ability( $ability_name ) ? wp_get_ability( $ability_name ) : null;
		if ( $ability instanceof WP_Ability ) {
			/** This filter is defined by the MCP adapter (RegisterAbilityAsMcpTool::resolve_tool_name). */
			$filtered = apply_filters( 'mcp_adapter_tool_name', $tool_name, $ability ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the adapter owns this hook; we apply it to match its tool-name derivation.
			if ( is_string( $filtered ) && '' !== $filtered ) {
				$tool_name = $filtered;
			}
		}
		$enabled_by_tool_name[ $tool_name ] = $ability_name;
	}

	$visible = array();
	foreach ( $tools as $tool ) {
		$tool_name = is_object( $tool ) && method_exists( $tool, 'getName' ) ? (string) $tool->getName() : '';

		// Only gate tools that belong to one of our enabled abilities. Discovery is
		// decoupled from per-object execute authorization (see aafm_user_can_discover_ability):
		// a capable user must SEE per-object tools (update-post, trash-post, …) even though the
		// real permission_callback still re-checks the specific object at execute time.
		if ( isset( $enabled_by_tool_name[ $tool_name ] ) ) {
			if ( ! aafm_user_can_discover_ability( $enabled_by_tool_name[ $tool_name ] ) ) {
				continue;
			}
		}
		$visible[] = $tool;
	}

	return $visible;
}

/**
 * Whether the current request carries an OAuth connection its owner has paused.
 *
 * @return bool
 */
function aafm_connection_is_paused(): bool {
	return (bool) aafm_oauth_current_grant()['paused'];
}

/**
 * The tool error a paused connection gets for every tools/call.
 *
 * A paused connection signs in and lists tools as usual, because clients such as claude.ai discard
 * the body of an HTTP 403 and show a firewall or sign-in error instead of the reason. The refusal
 * therefore comes back as an ordinary tool error with HTTP 200, the way a rate-limit refusal does.
 *
 * @return WP_Error
 */
function aafm_connection_paused_error(): WP_Error {
	return new WP_Error( 'aafm_connection_paused', __( 'This connection is paused by the site owner. It keeps its sign-in and works again as soon as they resume it.', 'agent-abilities-for-mcp' ) );
}

/**
 * The text appended to the server instructions: the playbook index. A paused connection gets nothing.
 * Instructions are read once and clients may keep them for the whole session, so a "paused" line put
 * here would outlive the owner pressing Resume and the server cannot take it back. The pause is
 * reported where it is always current, in the refusal every tool call gets
 * (aafm_connection_paused_error()). A paused connection could not call a playbook tool anyway.
 *
 * @return string
 */
function aafm_server_instructions_addendum(): string {
	if ( aafm_connection_is_paused() ) {
		return '';
	}
	return function_exists( 'aafm_playbook_index' ) ? aafm_playbook_index() : '';
}

/**
 * Transport-level gate: require an authenticated user and enforce the IP allowlist. A paused
 * connection is admitted and refused per tool call (aafm_connection_paused_error()). Per-ability
 * caps do the real work. Named (not inline) so it is unit-testable and PHPStan-visible.
 *
 * @param \WP_REST_Request<array<string,mixed>> $request Incoming request; keys the once-per-request denial row.
 * @return bool
 */
function aafm_transport_permission_callback( $request ) {
	// Every refusal returns false, not a WP_Error. The adapter logs each WP_Error from this callback to
	// error_log, and core calls the callback again once per HTTP method for the Allow header, so one
	// refused request wrote four lines. false becomes core's rest_forbidden with the same 401 or 403;
	// the reason is recorded so aafm_mcp_explain_transport_refusal() can name it in the body.
	if ( ! is_user_logged_in() ) {
		aafm_transport_refusal( $request, 'unauthenticated' );
		return false;
	}

	if ( ! aafm_ip_is_allowed( aafm_source_ip() ) ) {
		// Bounded per source IP, reusing the failed-app-password cap: a caller holding a
		// VALID credential from a blocked address hits this branch on every request, so an
		// uncapped row per denial lets one address flood the 30-day activity table. Only the
		// row is capped - the denial below is returned every time regardless.
		aafm_log_transport_denial( 'ipb', '', '', $request );
		aafm_transport_refusal( $request, 'ip_blocked' );
		return false;
	}

	// A paused connection keeps its login and may list tools, but every tools/call is refused in the
	// ability gate. Resume is instant: nothing was revoked. A paused grant is not stamped as used.
	$grant = aafm_oauth_current_grant();
	if ( $grant['paused'] ) {
		return true;
	}

	// Admitted: only now is the call a use of the grant (refused calls are not stamped).
	if ( '' !== $grant['client_id'] ) {
		aafm_oauth_grant_touch( (int) $grant['user_id'], (string) $grant['client_id'], $grant['last_used_at'] );
	}

	return true;
}

/**
 * Record or read why the transport refused a request, per request object.
 *
 * @param mixed       $request The REST request.
 * @param string|null $reason  unauthenticated or ip_blocked to record; null to read.
 * @return string|null The recorded reason, or null when this request was not refused.
 */
function aafm_transport_refusal( $request, ?string $reason = null ): ?string {
	global $aafm_policy_state;
	if ( ! is_object( $request ) ) {
		return null;
	}
	$recorded = $aafm_policy_state['transport_refusal'] ?? null;
	if ( null !== $reason ) {
		// The object itself is kept, as aafm_log_transport_denial() does, because PHP reuses object ids.
		$aafm_policy_state['transport_refusal'] = array( $request, $reason );
		return $reason;
	}
	return is_array( $recorded ) && $recorded[0] === $request ? $recorded[1] : null;
}

/**
 * Reject a malformed JSON body on the MCP route before the adapter can crash on it: a top-level
 * scalar, or a batch containing non-object elements.
 *
 * The bundled adapter builds an HttpRequestContext whose $body property is typed ?array from
 * WP_REST_Request::get_json_params(). A top-level scalar JSON body (`"x"`, `true`, `1.5`) makes
 * get_json_params() return a scalar, and assigning that to the ?array property throws an uncaught
 * TypeError. The context is built inside the transport's REST permission_callback, BEFORE the auth
 * check, and WP 6.9 has no Throwable guard around a permission_callback, so an UNAUTHENTICATED scalar
 * body is an HTTP 500 plus a PHP fatal on every request. A null body (falsy JSON, or no body) does
 * not trigger it and stays a clean 401. rest_pre_dispatch runs before route matching and the
 * permission callback, so returning a WP_Error here closes the crash before the transport sees the
 * request. Scoped to our MCP route only; every other REST route is left untouched.
 *
 * @param mixed            $result  Short-circuit result (WP_Error/response) or null to continue.
 * @param mixed            $server  The REST server (unused).
 * @param \WP_REST_Request $request The request being dispatched.
 * @return mixed A 400 WP_Error for a scalar body, a JSON-RPC response for a batch with non-object
 *               elements, otherwise $result unchanged.
 */
function aafm_reject_scalar_mcp_body( $result, $server, $request ) {
	unset( $server );

	if ( null !== $result || ! $request instanceof \WP_REST_Request ) {
		return $result;
	}
	if ( 'POST' !== $request->get_method() ) {
		return $result;
	}
	// aafm_is_mcp_route(), core's matcher. A miss here fails OPEN: a route spelling that core still
	// dispatches to the MCP endpoint would skip this guard and reach the transport's ?array-typed
	// context, which is the exact crash the guard exists to close.
	if ( ! aafm_is_mcp_route( $request->get_route() ) ) {
		return $result;
	}

	$body = $request->get_json_params();
	if ( null !== $body && ! is_array( $body ) ) {
		return new WP_Error(
			'aafm_invalid_request_body',
			__( 'The MCP request body must be a JSON object.', 'agent-abilities-for-mcp' ),
			array( 'status' => 400 )
		);
	}

	// The second crash of the same class, one level down. The vendor treats any array with a
	// 0 key as a batch (JsonRpcResponseBuilder::is_batch_request) and feeds each element into
	// process_single_message(array $message), so a non-array element ([1,2,3]) is a TypeError that
	// the transport's blanket Throwable catch converts into a blanket 500 internal_error. JSON-RPC
	// 2.0 ("rpc call with invalid Batch", jsonrpc.org/specification) answers each invalid element
	// with its own {"jsonrpc":"2.0","error":{"code":-32600,"message":"Invalid Request"},"id":null}
	// object instead. The messages are protocol strings, not UI copy, so they are deliberately not
	// translated - the vendor's own error factory does not translate them either.
	if ( is_array( $body ) && isset( $body[0] ) ) {
		$invalid = 0;
		foreach ( $body as $element ) {
			if ( ! is_array( $element ) ) {
				++$invalid;
			}
		}
		if ( 0 === $invalid ) {
			return $result; // Every element is at least array-shaped; the vendor can take it.
		}

		$error = array(
			'jsonrpc' => '2.0',
			'error'   => array(
				'code'    => -32600,
				'message' => 'Invalid Request',
			),
			'id'      => null,
		);

		// All-invalid batch: the spec's own [1,2,3] example - one error object per element,
		// returned as a batch response (HTTP 200, the status the vendor gives every batch).
		if ( count( $body ) === $invalid ) {
			return new WP_REST_Response( array_fill( 0, $invalid, $error ), 200 );
		}

		// Mixed batch: the spec wants the valid elements processed alongside per-element errors,
		// but rest_pre_dispatch cannot half-dispatch a request, so refuse the whole batch with one
		// clean invalid-request error (400, the vendor's status for -32600) rather than let the
		// vendor crash on the invalid element.
		$error['error']['message'] = 'Invalid Request: every batch element must be a JSON object';
		return new WP_REST_Response( $error, 400 );
	}

	return $result;
}

/**
 * Drop the unimplemented `resources` and `prompts` capabilities from the initialize response.
 *
 * The adapter advertises prompts/resources/tools capabilities by default, but this plugin only
 * implements tools - every ability is a tool, and there is no resource or prompt provider. A
 * truthful capability set keeps a client from issuing resources/list or prompts/list calls that
 * could only error. Rebuilds the result with the two unimplemented keys removed, leaving `tools`
 * intact, through whichever shape the adapter passes:
 *
 * - 0.7.0 passes a schema Record and the selected Schema; the result is rebuilt through that
 *   Schema, the way the adapter documents for this filter.
 * - 0.6.1 passes a DTO with toArray() and a static fromArray(); it is rebuilt from its own class.
 *
 * Defensive: any other shape, or a result that cannot be rebuilt, is returned untouched.
 *
 * @param mixed $result The initialize result from the adapter.
 * @param mixed $server The MCP server instance; any server other than this plugin's is left alone.
 * @param mixed $schema The selected schema (0.7.0 and later; absent on 0.6.1).
 * @return mixed The (possibly rebuilt) initialize result.
 */
function aafm_filter_initialize_capabilities( $result, $server = null, $schema = null ) {
	// Only this plugin's server: the adapter's default server, when it exists, keeps the capabilities
	// it advertises. Without a server object (a direct call) the strip applies, as before.
	if ( is_object( $server ) && method_exists( $server, 'get_server_id' ) && 'aafm-server' !== $server->get_server_id() ) {
		return $result;
	}

	if ( ! is_object( $result ) ) {
		return $result;
	}

	$via_schema = is_object( $schema ) && method_exists( $schema, 'fromArray' ) && $result instanceof \JsonSerializable;
	if ( ! $via_schema && ! ( method_exists( $result, 'toArray' ) && method_exists( $result, 'fromArray' ) ) ) {
		return $result;
	}

	try {
		$data = $via_schema ? json_decode( (string) wp_json_encode( $result ), true ) : $result->toArray();
		if ( ! is_array( $data ) || ! isset( $data['capabilities'] ) || ! is_array( $data['capabilities'] ) ) {
			return $result;
		}

		unset( $data['capabilities']['resources'], $data['capabilities']['prompts'] );

		// The playbook index is decided here per request after the transport permission check, so a
		// connection whose rules hide the two playbook tools never sees it. A paused connection gets nothing.
		$addendum = aafm_server_instructions_addendum();
		if ( '' !== $addendum ) {
			$instructions         = isset( $data['instructions'] ) && is_string( $data['instructions'] ) ? $data['instructions'] : '';
			$data['instructions'] = '' !== $instructions ? $instructions . "\n\n" . $addendum : $addendum;
		}

		return $via_schema ? $schema->fromArray( get_class( $result ), $data ) : call_user_func( array( get_class( $result ), 'fromArray' ), $data );
	} catch ( \Throwable $e ) {
		return $result;
	}
}

/**
 * The maximum number of tools (native enabled + bridged) the server will register.
 *
 * The request-time tools/list path runs one real permission check per advertised tool - and for a
 * bridged tool that is a FOREIGN plugin's permission_callback - inside a single loop over the whole
 * catalog (aafm_filter_mcp_tools_list()). That loop has no cost cap of its own, so a pathological
 * enabled+bridged set (thousands of abilities) could drive it into PHP's memory_limit or
 * max_execution_time, an uncatchable fatal that returns a blank/500 the client reads as "not a
 * valid MCP server" with no activity-log row (the fatal dies before rest_post_dispatch). This cap
 * bounds that loop by bounding the catalog: the preflight registers up to this many tools and omits
 * (and logs) the overflow.
 *
 * Deliberately generous. The heaviest real install measured (a full client clone with WooCommerce,
 * ACF, LearnDash, BuddyBoss, and three SEO plugins) exposes 205 abilities in total, and the native
 * catalog ceiling is ~153, so 1000 is several times any real surface and no normal install is ever
 * trimmed - while still bounding the request-time loop to a fixed maximum.
 */
const AAFM_MAX_SERVER_TOOLS = 1000;

/**
 * The option that carries the abilities the last registration pass left OUT of the server, so an
 * admin-side notice can surface them long after the (anonymous, non-admin) MCP request that
 * detected them. Maps ability name => reason code. Absent when nothing was omitted.
 */
const AAFM_OMITTED_ABILITIES_OPTION = 'aafm_omitted_abilities';

/**
 * Depth- and count-bounded measurement walk over one schema value.
 *
 * The whole point of the preflight is to stop an unbounded/pathological schema from exhausting
 * memory or time when the adapter serializes it for tools/list - so the MEASUREMENT itself must
 * never be the thing that fatals on such a schema. This walk is therefore bounded twice over: it
 * descends at most AAFM_SCHEMA_MAX_DEPTH levels (returning a violation the moment it would go
 * deeper) and visits at most AAFM_SCHEMA_MAX_NODES nodes across the whole measurement (the shared
 * &$nodes counter is threaded across the input and output walks by the caller), returning a
 * violation the moment the count is exceeded. Either bound terminates the walk early, so even a
 * reference-cyclic array (which a plain recursive walk would loop on forever) is capped by the
 * node counter and cannot hang or overflow the stack.
 *
 * A "node" is every value visited: each array container, each object container, and each scalar
 * leaf. Objects are walked exactly like arrays here, because a well-formed JSON Schema legitimately
 * contains empty objects - a `"default": {}` value, for instance, decodes to a stdClass, since PHP's
 * `array()` encodes to `[]` and only an object encodes to `{}`. An empty stdClass therefore
 * contributes one node and no children (it passes), and a pathologically deep or large object graph
 * is bounded by exactly the same depth and node caps as an array. The danger this walk was once
 * thought to need a blanket object rejection for - a JsonSerializable whose jsonSerialize() throws,
 * recurses, or allocates unbounded during wp_json_encode() at the byte-size step - is already handled
 * downstream in aafm_schema_bounds_violation() by the try/catch (\Throwable) around wp_json_encode(),
 * the is_string() check on its result, and the AAFM_SCHEMA_MAX_BYTES cap. Only a resource is rejected
 * outright here, because json_encode() cannot represent one and it can never legitimately appear in a
 * schema.
 *
 * @param mixed $value The schema value to measure (array, scalar, object, or resource).
 * @param int   $depth Current recursion depth (callers pass 0).
 * @param int   $nodes Running node count, shared across input+output walks (by reference).
 * @return string|null A violation code ('schema_too_deep' | 'schema_too_many_nodes' |
 *                     'schema_unsafe_value') the moment a bound or a type rule is breached, or null
 *                     when this value and its whole subtree are within bounds.
 */
function aafm_schema_bounds_walk( $value, int $depth, int &$nodes ): ?string {
	if ( $depth > AAFM_SCHEMA_MAX_DEPTH ) {
		return 'schema_too_deep';
	}
	++$nodes;
	if ( $nodes > AAFM_SCHEMA_MAX_NODES ) {
		return 'schema_too_many_nodes';
	}
	// A resource can never appear in a well-formed JSON Schema and json_encode() cannot represent one,
	// so reject it outright. Objects, by contrast, are legitimate: an empty stdClass is how a `{}`
	// default round-trips through PHP. Walk into objects the same way as arrays so depth and node
	// bounds still apply; a throwing/huge JsonSerializable is caught downstream by the wp_json_encode()
	// try/catch and byte cap in aafm_schema_bounds_violation(), not here.
	if ( is_resource( $value ) ) {
		return 'schema_unsafe_value';
	}
	if ( is_array( $value ) || is_object( $value ) ) {
		foreach ( (array) $value as $child ) {
			$violation = aafm_schema_bounds_walk( $child, $depth + 1, $nodes );
			if ( null !== $violation ) {
				return $violation;
			}
		}
	}
	return null;
}

/**
 * Whether an enabled ability's combined input+output schema breaches the registration-time bounds.
 *
 * Runs the bounded walk (aafm_schema_bounds_walk()) over the input schema and then the output
 * schema, sharing a single node budget across both, and only when depth and node count are within
 * bounds does it serialize the pair to measure byte size - so wp_json_encode() never runs on an
 * oversized or pathologically deep structure and cannot itself fatal. A schema that json_encode
 * still refuses (e.g. its own 512-level encoder depth limit, or a value it cannot encode) fails
 * closed as a violation rather than being registered unmeasured.
 *
 * Returns null (no violation) for anything that is not a resolvable WP_Ability: those names are
 * dropped downstream by aafm_build_server_tools() anyway, and it is not this guard's job to
 * second-guess that.
 *
 * @param string $ability_name Ability name, e.g. "aafm/get-posts" or "aafm-bridge/some-slug".
 * @return string|null A violation code ('schema_too_deep' | 'schema_too_many_nodes' |
 *                     'schema_unsafe_value' | 'schema_too_large' | 'schema_unserializable') or null
 *                     when within bounds.
 */
function aafm_schema_bounds_violation( string $ability_name ): ?string {
	$ability = function_exists( 'wp_get_ability' ) && wp_has_ability( $ability_name ) ? wp_get_ability( $ability_name ) : null;
	if ( ! $ability instanceof WP_Ability ) {
		return null;
	}

	// WP_Ability::get_input_schema()/get_output_schema() are declared to return array, so no
	// method_exists/is_array guard is needed here (and PHPStan proves it dead against the stubs).
	$input  = $ability->get_input_schema();
	$output = $ability->get_output_schema();

	$nodes     = 0;
	$violation = aafm_schema_bounds_walk( $input, 0, $nodes );
	if ( null === $violation ) {
		$violation = aafm_schema_bounds_walk( $output, 0, $nodes );
	}
	if ( null !== $violation ) {
		return $violation;
	}

	// Depth and node count are within bounds and the walk has already rejected any object/resource,
	// so the structure is small enough and plain enough to serialize safely. The try/catch is a
	// second line of defence: json_encode() can still throw on a value the walk did not model (a
	// leaked JsonSerializable buried in a way the array walk missed), and a throw here must fail the
	// ability closed as a violation, never escape as the uncatchable fatal the preflight exists to
	// prevent.
	try {
		$serialized = wp_json_encode(
			array(
				'input'  => $input,
				'output' => $output,
			)
		);
	} catch ( \Throwable $e ) {
		return 'schema_unserializable';
	}
	if ( ! is_string( $serialized ) ) {
		return 'schema_unserializable';
	}
	if ( strlen( $serialized ) > AAFM_SCHEMA_MAX_BYTES ) {
		return 'schema_too_large';
	}

	return null;
}

/**
 * Bound the server tool set before it reaches create_server(): drop any ability whose schema
 * breaches the measurement limits, then cap the total to AAFM_MAX_SERVER_TOOLS.
 *
 * Both cost centers this guards are on the tools/list path only and are otherwise unbounded: the
 * per-tool permission loop (bounded here by the tool-count cap) and the adapter's recursive schema
 * serialization (bounded here by the per-schema limits). A breach of either can fatal uncatchably
 * on a constrained host, so the fix is to keep the offending abilities out of the server entirely
 * rather than try to catch a fatal that no try/catch reaches.
 *
 * Schema-violating abilities are skipped BEFORE they consume tool-cap budget, so the cap counts
 * only abilities that will actually register - "register up to the cap" is read literally. Every
 * omission (schema breach OR cap overflow) is recorded so it is never a silent drop.
 *
 * $tools is expected to already be ownership-filtered by the caller (aafm_build_server_tools())
 * before it reaches here: the cap must count only abilities this plugin
 * actually owns, or a foreign name sitting inside the cap spends its budget and is then stripped
 * anyway, stranding an owned ability beyond the cap for nothing. $extra_omitted carries omissions
 * from that earlier ownership pass (name_claimed) so this call's single reconcile records the
 * whole picture in one write rather than the caller reconciling a second time on top of it
 * (see aafm_register_mcp_server()).
 *
 * @param array<int,string>    $tools         Ownership-filtered, enabled native + bridged ability
 *                                              names (order preserved).
 * @param array<string,string> $extra_omitted Ability name => reason for omissions already found
 *                                              before this call (e.g. name_claimed), merged into
 *                                              the single reconcile this function performs.
 * @return list<string> The bounded, still-ordered subset to register.
 */
function aafm_preflight_bound_server_tools( array $tools, array $extra_omitted = array() ): array {
	$omitted = array();
	$kept    = aafm_preflight_partition_server_tools( $tools, $omitted );
	aafm_reconcile_omitted_abilities( array_merge( $extra_omitted, $omitted ) );
	return $kept;
}

/**
 * The pure partition: split an ordered tool list into the kept subset and an omitted map, applying
 * the schema-bounds violations and the tool-count cap. No side effects - it neither persists nor logs
 * anything, so it is safe to call from both the direct (uncached) path and the cached wrapper.
 *
 * @param array<int,string>    $tools   Enabled native + bridged ability names (order preserved).
 * @param array<string,string> $omitted Receives the ability name => reason map (by reference, reset).
 * @return list<string> The bounded, still-ordered subset to register.
 */
function aafm_preflight_partition_server_tools( array $tools, array &$omitted ): array {
	$kept    = array();
	$omitted = array();

	foreach ( $tools as $name ) {
		if ( count( $kept ) >= AAFM_MAX_SERVER_TOOLS ) {
			$omitted[ $name ] = 'tool_cap';
			continue;
		}
		$violation = aafm_schema_bounds_violation( $name );
		if ( null !== $violation ) {
			$omitted[ $name ] = $violation;
			continue;
		}
		$kept[] = $name;
	}

	return $kept;
}

/**
 * The transient key under which a preflight decision is memoised for a given enabled set.
 *
 * Keyed by AAFM_VERSION plus the ordered enabled native+bridged ability-name set, so any change to
 * the set (enable/disable, a bridged-option save that adds or drops a wrapper) - or a plugin version
 * bump - produces a different key and forces a recompute, while a steady state reuses the same key.
 *
 * @param array<int,string> $tools Enabled native + bridged ability names, in order.
 * @return string The transient key.
 */
function aafm_preflight_cache_key( array $tools ): string {
	return 'aafm_preflight_' . md5( AAFM_VERSION . '|' . implode( "\n", $tools ) );
}

/**
 * Cached front end to aafm_preflight_bound_server_tools() for the live registration path.
 *
 * The preflight walks every enabled+bridged ability's input AND output schema and json-encodes the
 * pair to measure it. aafm_register_mcp_server() runs on mcp_adapter_init and walks them on every
 * request that builds the tool set (every MCP request), so on a large install that per-request walk
 * is real, repeated, wasted work whenever the enabled set has not changed. This memoises the decision
 * (the kept list and the omitted map) keyed by aafm_preflight_cache_key(), so the expensive walk runs
 * only on a cache miss - i.e. only when the enabled set (or the plugin version) actually changes.
 *
 * Correctness is preserved two ways: the key changes the instant the enabled set changes (so a
 * different set never reads a stale decision), and the reconcile step still runs on every call
 * - hit or miss - so the persisted omission option, its admin notice, and the one-time activity
 * log stay byte-for-byte identical to the uncached path. Only the measurement walk is skipped on a
 * hit. A modest TTL bounds the one residual staleness window (a foreign plugin altering an ability's
 * schema WITHOUT changing its name), after which the next request recomputes.
 *
 * $tools is expected to already be ownership-filtered by the caller, same as the uncached
 * function above, so the cache key and the cap both key off the owned set rather than the raw
 * enabled set. $extra_omitted (the ownership pass's own name_claimed
 * omissions) is merged in on both the hit and miss branches so every reconcile this function
 * performs is the single, complete one for this pass.
 *
 * @param array<int,string>    $tools         Ownership-filtered, enabled native + bridged ability
 *                                              names, in order.
 * @param array<string,string> $extra_omitted Ability name => reason for omissions already found
 *                                              before this call, merged into the reconcile.
 * @return list<string> The bounded, still-ordered subset to register.
 */
function aafm_preflight_bound_server_tools_cached( array $tools, array $extra_omitted = array() ): array {
	$key    = aafm_preflight_cache_key( $tools );
	$cached = get_transient( $key );
	if ( is_array( $cached ) && isset( $cached['kept'], $cached['omitted'] )
		&& is_array( $cached['kept'] ) && is_array( $cached['omitted'] )
	) {
		// Cache hit: skip the walk, but still reconcile so the option/notice/log reflect the decision
		// (cheap: one autoloaded read + compare, which early-returns when unchanged).
		aafm_reconcile_omitted_abilities( array_merge( $extra_omitted, $cached['omitted'] ) );
		return array_values( array_map( 'strval', $cached['kept'] ) );
	}

	// Cache miss: run the real walk once, reconcile as usual, then memoise the decision for this set.
	$omitted = array();
	$kept    = aafm_preflight_partition_server_tools( $tools, $omitted );
	aafm_reconcile_omitted_abilities( array_merge( $extra_omitted, $omitted ) );

	set_transient(
		$key,
		array(
			'kept'    => $kept,
			'omitted' => $omitted,
		),
		HOUR_IN_SECONDS
	);

	return $kept;
}

/**
 * Persist the current omission set and log each newly-omitted ability, once.
 *
 * Runs on every registration pass (rest_api_init on the web path), so it must not write on a
 * normal install where nothing is omitted: it early-returns whenever the omission set is unchanged
 * from what is stored, so the steady state is one autoloaded read and zero writes. It writes only
 * when the set actually changes - a new breach appears, a breach clears, or a reason changes - and
 * logs an activity row only for abilities that are newly omitted or changed reason, so a stable
 * pathological config does not re-log on every MCP request. When the set goes empty again (the
 * operator fixed the offending ability), the option is deleted so the admin notice clears.
 *
 * @param array<string,string> $omitted Ability name => reason code for this pass (possibly empty).
 * @return void
 */
function aafm_reconcile_omitted_abilities( array $omitted ): void {
	ksort( $omitted );

	$stored = get_option( AAFM_OMITTED_ABILITIES_OPTION, array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}

	if ( $omitted === $stored ) {
		return; // No change: no write, no duplicate log rows.
	}

	if ( array() === $omitted ) {
		aafm_delete_option_cache_safe( AAFM_OMITTED_ABILITIES_OPTION );
		return;
	}

	// Bare update_option() is deliberate here despite the option-cache rule: this option is not a security or configuration
	// decision an operator makes, it is a diagnostic snapshot the plugin recomputes fresh on
	// every registration pass from the real ability set. A stale cache can only make the admin
	// notice this drives lag by one pass; the very next pass above compares against a fresh
	// $stored read and corrects it, so nothing an agent can reach depends on this value being
	// current the instant it is written.
	update_option( AAFM_OMITTED_ABILITIES_OPTION, $omitted, true );

	foreach ( $omitted as $name => $reason ) {
		if ( isset( $stored[ $name ] ) && $stored[ $name ] === $reason ) {
			continue; // Already recorded with this reason; do not re-log.
		}
		aafm_log_activity(
			array(
				'ability'    => (string) $name,
				'status'     => 'denied',
				'event_type' => 'ability_omitted',
				'detail'     => (string) $reason,
			)
		);
	}
}

/**
 * Admin notice naming the abilities the preflight left out of the server, so the operator can fix
 * the offending ability rather than silently lose the tool.
 *
 * Reads the persisted omission set (written by aafm_reconcile_omitted_abilities() during an
 * anonymous MCP request, which is why this cannot just render from request state). Capability-gated
 * to the same manage_options the plugin's own settings screens use, and every dynamic value is
 * escaped. A normal install has no option and renders nothing.
 *
 * @return void
 */
function aafm_notice_omitted_abilities(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$omitted = get_option( AAFM_OMITTED_ABILITIES_OPTION, array() );
	if ( ! is_array( $omitted ) || array() === $omitted ) {
		return;
	}

	$items = array();
	foreach ( $omitted as $name => $reason ) {
		$items[] = sprintf(
			/* translators: 1: ability name, 2: human-readable reason it was left out. */
			esc_html__( '%1$s (%2$s)', 'agent-abilities-for-mcp' ),
			esc_html( (string) $name ),
			esc_html( aafm_omitted_reason_label( (string) $reason ) )
		);
	}

	echo '<div class="notice notice-warning"><p>';
	echo esc_html(
		_n(
			'Agent Abilities for MCP left one ability out of the agent tool list because it exceeded a safety limit:',
			'Agent Abilities for MCP left some abilities out of the agent tool list because they exceeded a safety limit:',
			count( $items ),
			'agent-abilities-for-mcp'
		)
	);
	echo ' ';
	echo wp_kses_post( implode( ', ', $items ) );
	echo '</p></div>';
}

/**
 * Human-readable label for an omission reason code, for the admin notice.
 *
 * @param string $reason One of the reason codes aafm_schema_bounds_violation()/the tool cap emit.
 * @return string A translated, operator-facing explanation.
 */
function aafm_omitted_reason_label( string $reason ): string {
	switch ( $reason ) {
		case 'schema_too_deep':
			return __( 'its schema is nested too deeply', 'agent-abilities-for-mcp' );
		case 'schema_too_many_nodes':
			return __( 'its schema has too many fields', 'agent-abilities-for-mcp' );
		case 'schema_unsafe_value':
			return __( 'its schema contains a value that is not valid JSON', 'agent-abilities-for-mcp' );
		case 'schema_too_large':
			return __( 'its schema is too large', 'agent-abilities-for-mcp' );
		case 'schema_unserializable':
			return __( 'its schema could not be serialized', 'agent-abilities-for-mcp' );
		case 'tool_cap':
			return __( 'the enabled tool limit was reached', 'agent-abilities-for-mcp' );
		case 'name_claimed':
			return __( 'another plugin has already registered a tool under this name', 'agent-abilities-for-mcp' );
		default:
			return __( 'it exceeded a safety limit', 'agent-abilities-for-mcp' );
	}
}

/**
 * Whether this request needs the MCP tool set built.
 *
 * The server and its REST route are created on every request, because the route has to exist for the
 * 401 challenge, the Connection Doctor and the Connection tab. The tools are only needed when the
 * request is served by the MCP route, so every other REST request (the block editor, WooCommerce,
 * other plugins) skips building them. Tools are skipped only on positive evidence that the request is
 * not for the MCP route: when the target is unknown, they are built.
 *
 * The adapter creates the server once per process. Only runtimes that start a fresh process state for
 * every request may skip; anywhere else (WP-CLI, PHPUnit, and long-running workers such as FrankenPHP,
 * Swoole or RoadRunner) a skipped first request would leave later MCP requests with no tools.
 *
 * @param string|null $sapi The PHP runtime name; null reads PHP_SAPI. A parameter so tests can name one.
 * @return bool
 */
function aafm_request_needs_server_tools( ?string $sapi = null ): bool {
	$sapi  = $sapi ?? PHP_SAPI;
	$needs = true;
	$wp    = $GLOBALS['wp'] ?? null;
	if ( ! in_array( $sapi, array( 'fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed', 'cli-server' ), true ) ) {
		// Not a runtime known to serve one request per process state: keep the tools.
		$needs = true;
	} elseif ( did_action( 'parse_request' ) && $wp instanceof WP ) {
		// Core parsed the request, so its target is known: only our own route needs tools. Checked before
		// is_admin(), so a plugin that sets an admin screen during a REST request cannot hide the route.
		$route = $wp->query_vars['rest_route'] ?? '';
		$needs = is_string( $route ) && '' !== $route && aafm_is_mcp_route( untrailingslashit( $route ) );
	} elseif ( is_admin() || wp_doing_cron() ) {
		// wp-admin, admin-ajax, admin-post and cron never parse a request and never serve the MCP route.
		$needs = false;
	}

	/**
	 * Filters whether the MCP tool set is built on this request.
	 *
	 * Return true to build the tools on every request, as versions before 1.13.0 did. Code that calls
	 * rest_do_request() for the MCP route from another kind of request must add this filter before the first
	 * rest_get_server() call.
	 *
	 * @param bool $needs Whether the request needs the tools.
	 */
	return (bool) apply_filters( 'aafm_build_server_tools_for_request', $needs );
}

/**
 * Register the single governed MCP server inside mcp_adapter_init.
 *
 * Phase 0.5.1 confirmed the 13-argument create_server() signature and corrected the
 * transport + error-handler FQCNs against the vendored 0.5.0 source.
 *
 * @param \WP\MCP\Core\McpAdapter $adapter Adapter instance.
 * @return void
 */
function aafm_register_mcp_server( $adapter ): void {
	// Idempotent: the adapter keeps one server per ID and emits an incorrect-usage notice
	// if asked to create a duplicate. Bail if ours already exists so a re-entrant init
	// (or a diagnostics route lookup that re-fires rest_api_init) never trips that notice.
	if ( null !== $adapter->get_server( 'aafm-server' ) ) {
		return;
	}

	// Ownership first, then the preflight bound, then one reconcile.
	// Ownership filtering (aafm_ownership_filter_server_tools()) is a cheap per-name
	// lookup with no schema walk, so running it over the full enabled set here costs nothing worth
	// capping; doing it before the preflight means the tool-count cap only ever spends its budget
	// on abilities this plugin actually owns, instead of a foreign name occupying a slot and then
	// being stripped anyway, stranding an owned ability beyond the cap. The preflight
	// bound then drops any ability whose schema breaches the measurement limits and caps the total
	// tool count over that owned set, so neither the adapter's recursive schema serialization nor
	// the request-time per-tool permission loop can be driven into an uncatchable memory/time
	// fatal by a pathological enabled+bridged set. Both omission sources (name_claimed from
	// ownership, schema/cap from the preflight) are merged into ONE reconcile call rather than the
	// preflight reconciling first and a second pass reconciling again on top of it - the old order
	// meant a stable name_claimed omission produced by ownership was invisible to the preflight's
	// own reconcile, so that first call saw an empty omission map, deleted the stored option, and
	// the second call then recreated it and re-logged the same ability as newly omitted, every
	// request. Omissions are logged and surfaced via aafm_reconcile_omitted_abilities,
	// never silently dropped.
	//
	// F2 (1.7.5 deferred): the ownership pass above used to run through aafm_build_server_tools(),
	// which ALSO runs the discovery-permission check (aafm_user_can_discover_ability()) on every
	// resolved user - so a site with well over 1,000 enabled bridged abilities invoked every
	// foreign permission callback on ordinary authenticated traffic, before the cap ever bounded
	// the work. aafm_ownership_filter_server_tools() is the ownership-only half of that function;
	// the full aafm_build_server_tools() call below now only ever walks the already-bounded,
	// already-owned set, so the discovery check's cost is capped the same way the schema walk is.
	// A request core routed elsewhere gets the server and its route but no tools: nothing on it lists or
	// calls one, and building them costs memory and a permission check per tool on every REST request.
	// The registered set is left unset there, which the Playbooks code reads as "no restriction".
	$tools = array();
	if ( aafm_request_needs_server_tools() ) {
		$claimed = array();
		$owned   = aafm_ownership_filter_server_tools( aafm_all_server_ability_names(), $claimed );
		$bounded = aafm_preflight_bound_server_tools_cached( $owned, $claimed );
		$tools   = aafm_build_server_tools( $bounded );
		aafm_server_registered_abilities( $tools );
	}

	// Per-connection capability gate at request time (the user resolved at registration may be the
	// bearer's approver, a cookie user or nobody; see aafm_build_server_tools()). Priority 5 so it
	// runs before any consumer reordering.
	//
	// A separate plugin's own later-priority mcp_adapter_tools_list callback
	// could still re-add a tool DTO this filter already removed - discovery narrowing here is
	// best-effort, not the real gate. Execution stays authoritative and independent: every call
	// still passes through aafm_user_can_call_ability() at the register.php chokepoint, so a
	// tool restored to the listing this way is refused (and logged) the same as any other call
	// to a hidden tool. Accepted as-is; not raising the priority.
	add_filter( 'mcp_adapter_tools_list', 'aafm_filter_mcp_tools_list', 5, 2 );

	// Advertise only the capabilities we actually implement (tools); strip prompts/resources.
	add_filter( 'mcp_adapter_initialize_response', 'aafm_filter_initialize_capabilities', 10, 3 );

	// Wrap a bridged ability's bare top-level list result under a `data` key (see
	// aafm_filter_bridged_tool_call_result() in bridge.php). The raw-object check is not here: the
	// bridged wrapper makes that call itself, so the Activity Log row matches what the client is
	// told. Accepts 4 args (not 3) so the callback receives the
	// McpTool instance and can classify by backing ability identity rather than by wire tool
	// name alone: a site can rename a tool via mcp_adapter_tool_name, so
	// the wire name is not a reliable bridged/native discriminator on its own.
	add_filter( 'mcp_adapter_tool_call_result', 'aafm_filter_bridged_tool_call_result', 10, 4 );

	// A consumer WP_Error on this filter aborts a call AFTER the adapter's permission fire consumed
	// a rate token but BEFORE execute(); release the aborted call's memo so the next same-ability
	// call consumes fresh instead of reusing the dead call's allow. Last priority so it sees a
	// short-circuit from any consumer registered before it; a same-priority consumer registered later
	// runs after this hook and is not visible here.
	add_filter( 'mcp_adapter_pre_tool_call', 'aafm_release_rate_memo_on_aborted_tool_call', PHP_INT_MAX, 3 );

	// Reject a top-level scalar JSON body before the transport builds its ?array-typed context
	// (which would otherwise fatal, unauthenticated, before the auth check). Runs before route
	// matching and the permission callback, so it fires early enough to close the crash.
	add_filter( 'rest_pre_dispatch', 'aafm_reject_scalar_mcp_body', 10, 3 );

	$adapter->create_server(
		'aafm-server',
		AAFM_MCP_NAMESPACE,
		AAFM_MCP_ROUTE_SEGMENT,
		__( 'Agent Abilities for MCP', 'agent-abilities-for-mcp' ),
		aafm_server_description(),
		AAFM_VERSION,
		array( \WP\MCP\Transport\HttpTransport::class ),
		\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
		\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
		$tools,
		array(),
		array(),
		'aafm_transport_permission_callback'
	);
}

/**
 * The top-level JSON-RPC error code of a single MCP-route response.
 *
 * The route check runs first: rest_post_dispatch fires on every REST request the whole site
 * serves, and aafm_is_mcp_route(), core's matcher, rules out all but the one MCP route before
 * anything is read off $response.
 *
 * @param mixed $response The dispatch result (WP_REST_Response on the REST path).
 * @param mixed $request  The originating request (WP_REST_Request on the REST path).
 * @return int|null The error code, or null for another route, a non-REST response, a batch, or a
 *                  response with no numeric top-level error code.
 */
function aafm_mcp_response_error_code( $response, $request ): ?int {
	$route = $request instanceof WP_REST_Request ? $request->get_route() : '';
	if ( ! aafm_is_mcp_route( $route ) || ! $response instanceof WP_REST_Response ) {
		return null;
	}

	// A batch response is a sequential list of per-message results, so it has no top-level 'error'
	// key and the isset() below already excludes it; this states that intent explicitly. array_is_list()
	// needs PHP 8.1 and the floor is 7.4, so the list check is built by hand.
	$data = $response->get_data();
	// MCP Adapter 0.7.0 and later answers with schema records: a stdClass whose error member is a
	// record object. Only that member is read, so a large tools/list result is never encoded.
	if ( $data instanceof stdClass ) {
		$data = isset( $data->error ) ? array( 'error' => json_decode( (string) wp_json_encode( $data->error ), true ) ) : array();
	}
	if ( ! is_array( $data ) || array() === $data || array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
		return null;
	}

	if ( ! isset( $data['error']['code'] ) || ! is_numeric( $data['error']['code'] ) ) {
		return null;
	}

	return (int) $data['error']['code'];
}

/**
 * Stop four specific JSON-RPC "not found" errors on the MCP route from claiming the
 * session died.
 *
 * The MCP 2025-06-18 spec reserves the transport-level HTTP 404 to mean the session is
 * terminated and the client MUST re-initialize. The bundled adapter's
 * McpErrorFactory::mcp_error_to_http_status() maps five different JSON-RPC error codes to
 * that same 404 in one bucket: -32601 (method not found), -32002 (resource not found),
 * -32003 (tool not found), -32004 (prompt not found), and -32005 (session not found). The
 * first four are ordinary application-level errors an agent can read and correct from
 * within the same session, but the adapter's map tells the client its session is dead
 * regardless. MCP Adapter 0.7.x answers an unknown or switched-off tool with -32602 and
 * HTTP 200, so -32003 only reaches this filter from an older adapter copy that loads
 * first; it stays in the list for that case. There is no filter,
 * hook, or injectable strategy anywhere in the adapter that can change this mapping at the
 * source (confirmed by direct source review; `McpErrorFactory` is a static utility with no
 * DI entry), and editing vendor/ is not an option, so this reshapes the response after
 * dispatch instead.
 *
 * Rewrites ONLY the exact four codes above, from 404 to 200 (the same status the adapter
 * already uses for every other application-level error, e.g. INVALID_PARAMS), leaving the
 * JSON-RPC error body untouched so the client still sees which error occurred. -32005 is
 * deliberately excluded and MUST keep its 404: that is the one code for which the
 * session-terminated signal is correct, and rewriting it would make a client cling to a
 * dead session. This is an explicit allowlist, not "every code except -32005" - a future
 * JSON-RPC error code the adapter maps to 404 stays 404 here until this list is deliberately
 * updated to include it.
 *
 * Applies only to a request that carries Mcp-Session-Id. MCP 2026-07-28 removed sessions and
 * requires HTTP 404 with -32601 for a method the server does not implement, so a request of that
 * revision, which carries no session header, keeps the adapter's status. Every request of a
 * session carries the header after initialize, so no session request loses the rewrite.
 *
 * Scoped narrowly: the MCP route only, read from the request rather than a global, a 404
 * status, and a single (non-batch) JSON-RPC error response. The route comparison is
 * aafm_is_mcp_route(), core's matcher - without it, a request to e.g.
 * `/agent-abilities-for-mcp/MCP` would still reach the adapter and produce the same
 * governed 404, but a stricter comparison here would miss it. A
 * batch response is always a plain list of per-message results, so it has no top-level
 * 'error' key and the code check further down already excludes it on its own; the batch
 * check states that intent explicitly rather than providing protection the next check
 * does not already give. Any miss returns the response untouched.
 *
 * rest_post_dispatch fires on every REST request the whole site serves, not only ours, so
 * the route check runs before anything is even read off $response, since it alone already
 * rules out every request except the one MCP route this filter cares about.
 *
 * @param mixed           $response The dispatch result (WP_REST_Response on the REST path).
 * @param \WP_REST_Server $server   The REST server (unused).
 * @param mixed           $request  The originating request (WP_REST_Request on the REST path).
 * @return mixed The response with its status rewritten to 200 when every condition matches,
 *               the original response untouched otherwise.
 */
function aafm_mcp_filter_governed_error_status( $response, $server, $request ) {
	unset( $server );

	// Allowlist only: method not found, resource not found, tool not found, prompt not
	// found. -32005 (session not found) is deliberately absent from this list.
	$reportable_in_band = array( -32601, -32002, -32003, -32004 );
	$in_session         = $request instanceof WP_REST_Request && null !== $request->get_header( 'mcp-session-id' );
	if ( $in_session && in_array( aafm_mcp_response_error_code( $response, $request ), $reportable_in_band, true ) && 404 === (int) $response->get_status() ) {
		$response->set_status( 200 );
	}

	return $response;
}

/**
 * Say why the transport refused a request: core answers a false permission callback with a bare
 * rest_forbidden, so a blocked address rewrites that 403 body to name the reason. The status stays 403, and the REST shape (not JSON-RPC) keeps the transport outcome log
 * from writing a second row.
 *
 * @param mixed $response The response.
 * @param mixed $server   The REST server.
 * @param mixed $request  The request.
 * @return mixed
 */
function aafm_mcp_explain_transport_refusal( $response, $server, $request ) {
	unset( $server );
	if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 403 !== (int) $response->get_status() ) {
		return $response;
	}
	if ( ! aafm_is_mcp_route( (string) $request->get_route() ) ) {
		return $response;
	}
	$data = $response->get_data();
	if ( ! is_array( $data ) || 'rest_forbidden' !== ( $data['code'] ?? '' ) ) {
		return $response;
	}
	$messages = array(
		'ip_blocked' => array( 'aafm_ip_blocked', __( 'Your network address is not allowed to use this endpoint.', 'agent-abilities-for-mcp' ) ),
	);
	$reason   = aafm_transport_refusal( $request );
	if ( null === $reason || ! isset( $messages[ $reason ] ) ) {
		return $response;
	}
	$response->set_data(
		array(
			'code'    => $messages[ $reason ][0],
			'message' => $messages[ $reason ][1],
			'data'    => array( 'status' => 403 ),
		)
	);
	return $response;
}

/**
 * Give the server/discover response the same capabilities and instructions addendum initialize carries.
 *
 * Clients such as claude.ai and ChatGPT open with server/discover, and the adapter answers it
 * without running the initialize filter, so the playbook index would never reach them and the
 * resources and prompts capabilities aafm_filter_initialize_capabilities() strips would still be
 * advertised. The adapter has no discover filter, so this rewrites the response after dispatch:
 * our MCP route only, a single server/discover request, a successful result.
 *
 * @param mixed $response The response.
 * @param mixed $server   The REST server.
 * @param mixed $request  The request.
 * @return mixed
 */
function aafm_mcp_add_discover_instructions( $response, $server, $request ) {
	unset( $server );
	if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request || 200 !== (int) $response->get_status() ) {
		return $response;
	}
	if ( ! aafm_is_mcp_route( (string) $request->get_route() ) ) {
		return $response;
	}
	$body = $request->get_json_params();
	if ( ! is_array( $body ) || 'server/discover' !== ( $body['method'] ?? null ) ) {
		return $response;
	}
	// The adapter returns schema records, not arrays: read the body as the client does, edit the
	// decoded object, and put it back, so an empty object in the result stays an object.
	$data = json_decode( (string) wp_json_encode( $response->get_data() ) );
	if ( ! $data instanceof \stdClass || ! isset( $data->result ) || ! $data->result instanceof \stdClass ) {
		return $response;
	}
	// Only tools are served, as initialize says.
	if ( isset( $data->result->capabilities ) && $data->result->capabilities instanceof \stdClass ) {
		unset( $data->result->capabilities->resources, $data->result->capabilities->prompts );
	}
	$addendum = aafm_server_instructions_addendum();
	if ( '' !== $addendum ) {
		$instructions               = isset( $data->result->instructions ) && is_string( $data->result->instructions ) ? $data->result->instructions : '';
		$data->result->instructions = '' !== $instructions ? $instructions . "\n\n" . $addendum : $addendum;
	}
	$response->set_data( $data );
	return $response;
}

/**
 * Send Cache-Control: no-store on every MCP route response, refusals and errors included. Core only
 * sends its no-cache headers to logged-in requests, so an anonymous 401 would otherwise carry none.
 *
 * @param mixed $response The response.
 * @param mixed $server   The REST server.
 * @param mixed $request  The request.
 * @return mixed
 */
function aafm_mcp_no_store( $response, $server, $request ) {
	unset( $server );
	if ( $response instanceof WP_REST_Response && $request instanceof WP_REST_Request && aafm_is_mcp_route( (string) $request->get_route() ) ) {
		$response->header( 'Cache-Control', 'no-store' );
	}
	return $response;
}

/**
 * Send Cache-Control: no-store on an MCP response requested with ?_envelope. Core wraps that response
 * in a new one whose own headers are folded into the body, so the header set in rest_post_dispatch
 * never reaches the wire. This runs after core's send_headers() and before the body goes out.
 *
 * It acts only for an enveloped request. Where core sends its logged-in no-cache headers it sends
 * core's full value (which already carries no-store and private) rather than narrowing it to a bare
 * no-store.
 *
 * @param mixed $served  Whether the request was already served; returned unchanged.
 * @param mixed $result  The response.
 * @param mixed $request The request.
 * @param mixed $server  The REST server.
 * @return mixed
 */
function aafm_mcp_no_store_enveloped( $served, $result, $request, $server ) {
	unset( $result );
	// Core's own test for the envelope is isset( $_GET['_envelope'] ); a read-only flag, no state changes.
	if ( ! isset( $_GET['_envelope'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- mirrors core's isset() on the envelope flag.
		return $served;
	}
	if ( $request instanceof WP_REST_Request && is_object( $server ) && method_exists( $server, 'send_header' ) && aafm_is_mcp_route( (string) $request->get_route() ) ) {
		$value = 'no-store';
		// The filter core applies before it sends its logged-in no-cache headers.
		if ( apply_filters( 'rest_send_nocache_headers', is_user_logged_in() ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			$nocache = wp_get_nocache_headers();
			$value   = is_string( $nocache['Cache-Control'] ?? null ) && false !== strpos( $nocache['Cache-Control'], 'no-store' ) ? $nocache['Cache-Control'] : 'no-store';
		}
		$server->send_header( 'Cache-Control', $value );
	}
	return $served;
}

/**
 * Fail an MCP session-establishing response honestly when its session was never persisted.
 *
 * The bundled adapter's SessionManager::create_session()
 * (vendor/wordpress/mcp-adapter/includes/Transport/Infrastructure/SessionManager.php) writes
 * the new session into user meta with update_user_meta() and then returns the session id
 * WITHOUT checking that the write actually succeeded. If that write silently fails - a DB
 * write error, a read-only or write-again object cache, a storage inconsistency - the
 * transport still stamps a valid-looking Mcp-Session-Id on the initialize response. The
 * client "connects", then its very next request echoes that id, the adapter's session lookup
 * misses (the store never held it), and the request 404s with session_not_found. To the user
 * that is "OAuth works, then it won't connect" - one of the in-WordPress causes of that field
 * report, distinct from a CDN/WAF blocking the follow-up at the edge.
 *
 * There is no vendor hook at the create_session write to observe, and editing vendor/ is not
 * an option, so this verifies persistence AFTER dispatch. When an MCP-route response carries
 * an Mcp-Session-Id header and a user is resolved, it reads that user's stored sessions and
 * checks the id is genuinely present:
 *   - present -> the write landed; the response is returned byte-identical (the normal path).
 *   - absent  -> the write silently failed and the session is already dead. Strip the
 *                Mcp-Session-Id header so the client does not cling to a phantom id, and
 *                rewrite the body to a JSON-RPC internal_error (-32603, HTTP 500 - the same
 *                mapping the adapter's McpErrorFactory uses for that code) so the client gets
 *                an honest, retryable error on THIS request instead of a fake success followed
 *                by a mystery disconnect.
 *
 * Timing is load-bearing. The transport adds the Mcp-Session-Id header from its OWN
 * rest_post_dispatch closure at the default priority (10), registered during dispatch (see
 * HttpRequestHandler::add_session_header_to_response()). This guard must therefore run AFTER
 * that closure has stamped the header, so it is registered at priority 11 - and BEFORE
 * aafm_log_mcp_transport_outcome() (also priority 11) so that when it rewrites the body to
 * -32603, the transport logger that follows records a (transport) internal_error row for the
 * failure. A priority of 9 or 10 would run before the header exists and never detect anything.
 *
 * Scope is narrow: the MCP route only (read from the request, case-insensitive like the
 * sibling filters and core's own route matching), a WP_REST_Response actually carrying the
 * session header, and a resolved principal (get_current_user_id() > 0). Any miss returns the
 * response untouched - a persisted session, a header-less response (every non-initialize call,
 * and errors), an anonymous request, and every other REST route the site serves all pass
 * through unchanged. Only initialize ever stamps this header, so the guard is precisely
 * scoped to the one moment create_session() runs.
 *
 * @param mixed $response The dispatch result (WP_REST_Response on the REST path).
 * @param mixed $server   The REST server (unused).
 * @param mixed $request  The originating request (WP_REST_Request on the REST path).
 * @return mixed The response - untouched on the normal path, or rewritten to a -32603 error
 *               with the session header stripped and status 500 when the session was not
 *               persisted.
 */
function aafm_mcp_guard_unpersisted_session( $response, $server, $request ) {
	unset( $server );

	// Route check first: rest_post_dispatch fires on every REST request the whole site serves,
	// and this alone rules out all but the one MCP route. aafm_is_mcp_route(), core's matcher.
	$route = $request instanceof WP_REST_Request ? $request->get_route() : '';
	if ( ! aafm_is_mcp_route( $route ) ) {
		return $response;
	}

	if ( ! $response instanceof WP_REST_Response ) {
		return $response;
	}

	// A batch (list) response bundles multiple per-message JSON-RPC results; rewriting the whole body
	// to a single -32603 error would destroy every sibling result - e.g. a batch that merely INCLUDED
	// an initialize would lose the results of every other call in it. The unpersisted-session rewrite
	// is only coherent for a single initialize response, so a batch is left untouched here, mirroring
	// the batch guard aafm_log_mcp_transport_outcome() already carries. array_is_list() needs PHP 8.1
	// and the floor is 7.4, so the list check is built by hand.
	$batch_data = $response->get_data();
	if ( is_array( $batch_data ) && ( array() === $batch_data || array_keys( $batch_data ) === range( 0, count( $batch_data ) - 1 ) ) ) {
		return $response;
	}

	// The new session id lives ONLY on the response header - the transport unsets it from the
	// body before responding. Read it case-insensitively and keep the exact key found, so a
	// later strip removes the right one whatever its case.
	$session_id = '';
	$header_key = '';
	foreach ( $response->get_headers() as $key => $value ) {
		if ( 0 === strcasecmp( 'Mcp-Session-Id', (string) $key ) ) {
			$session_id = is_array( $value ) ? (string) reset( $value ) : (string) $value;
			$header_key = (string) $key;
			break;
		}
	}
	if ( '' === $session_id ) {
		return $response; // No session header: not a session-establishing response - nothing to verify.
	}

	// Only a resolved principal owns a session store to check against. An anonymous response
	// cannot be verified here, so it passes through rather than being failed on a guess.
	$user_id = get_current_user_id();
	if ( $user_id <= 0 ) {
		return $response;
	}

	// Read the adapter's own session store. The meta key mirrors
	// WP\MCP\Transport\Infrastructure\SessionManager::session_meta_key(), which is private and
	// cannot be called from here; the shape is verified against the bundled adapter copy.
	// Single-site keeps the unsuffixed legacy key. On multisite (0.6.0+), user meta is
	// network-global, so the adapter suffixes the key with the current blog ID
	// ("mcp_adapter_sessions_{blog_id}") to scope a session to the site it was created on -
	// falling back to the unsuffixed key when no positive blog ID is available yet, exactly
	// mirroring SessionManager::session_meta_key_for_blog(). Getting this wrong in the OTHER
	// direction (reading the unsuffixed key on multisite) is the false-positive mirror image of
	// the bug this guard exists to catch: a genuinely persisted session gets reported as failed.
	// MAINTENANCE: re-verify this key shape against SessionManager.php whenever the bundled
	// adapter is updated (same maintenance surface as aafm_adapter_namespace_map()).
	$session_meta_key = 'mcp_adapter_sessions';
	if ( is_multisite() ) {
		$current_blog_id = (int) get_current_blog_id();
		if ( $current_blog_id >= 1 ) {
			$session_meta_key .= '_' . $current_blog_id;
		}
	}
	$sessions = aafm_meta_get( 'user', $user_id, $session_meta_key, true );
	if ( is_array( $sessions ) && isset( $sessions[ $session_id ] ) ) {
		return $response; // Persisted: the normal path. Byte-identical pass-through.
	}

	// The write silently failed: the id the client just received is not in the store, so its
	// next request would 404 session_not_found. Fail honestly on THIS request instead. Strip the
	// header by rewriting the header set (version-agnostic, avoids depending on remove_header()).
	if ( '' !== $header_key ) {
		$headers = $response->get_headers();
		unset( $headers[ $header_key ] );
		$response->set_headers( $headers );
	}

	// Preserve the JSON-RPC request id from the (successful) body so the error still correlates
	// to the initialize call; fall back to null when it is not a well-formed body.
	$data       = $response->get_data();
	$request_id = ( is_array( $data ) && array_key_exists( 'id', $data ) ) ? $data['id'] : null;
	// MCP Adapter 0.7.0 and later hands back the initialize result as a schema record, a stdClass.
	if ( $data instanceof stdClass && isset( $data->id ) && ( is_string( $data->id ) || is_int( $data->id ) ) ) {
		$request_id = $data->id;
	}

	$response->set_data(
		array(
			'jsonrpc' => '2.0',
			'id'      => $request_id,
			'error'   => array(
				'code'    => -32603,
				'message' => __( 'Session could not be persisted; please retry.', 'agent-abilities-for-mcp' ),
			),
		)
	);
	// -32603 (internal_error) maps to HTTP 500 in the adapter's McpErrorFactory; match it.
	$response->set_status( 500 );

	return $response;
}

/**
 * Map a known, reachable JSON-RPC error code to a short, human-readable name.
 *
 * The names are stable identifiers for the activity log's detail column, not UI copy, so they are
 * deliberately not translated (the same posture the adapter's own McpErrorFactory takes with its
 * protocol strings). This is the transport-logging allowlist: the five JSON-RPC standard codes plus
 * only the adapter codes that are actually reachable as a top-level transport error in this
 * tools-only server. A code not in the table returns null, and the caller treats that null as "do
 * not log" - so an arbitrary or unreachable code is dropped rather than recorded as junk.
 *
 * Four adapter codes are deliberately left out:
 *   -32002 resource_not_found and -32004 prompt_not_found - no resources or prompts are registered
 *   (create_server( ... $tools, array(), array() )), so neither can ever be emitted here.
 *   -32021 missing_client_capability - the adapter raises it only when a tool asks the client for
 *   more input (a McpInputRequired result), which no ability-backed tool returns.
 *   -32008 permission_denied - a denied tools/call returns HTTP 200 with isError=true, never a
 *   top-level -32008, and is already logged per-call in register.php. Logging it here would either
 *   double-count or record an unreachable code.
 *
 * The highest-value signal in what remains is -32005 session_not_found (the field-report failure:
 * initialize succeeds, the follow-up tools/list 404s on session lookup). A stale tool name is
 * answered with -32602 by MCP Adapter 0.7.x, so that row reads invalid_params with
 * method:tools/call; -32003 tool_not_found stays in the table for an older adapter copy that
 * loads first.
 *
 * @param int $code The JSON-RPC error code.
 * @return string|null The mapped name, or null when the code is not on the allowlist.
 */
function aafm_mcp_transport_error_name( int $code ): ?string {
	$names = array(
		-32700 => 'parse_error',       // JSON-RPC standard.
		-32600 => 'invalid_request',   // JSON-RPC standard.
		-32601 => 'method_not_found',  // JSON-RPC standard.
		-32602 => 'invalid_params',    // JSON-RPC standard.
		-32603 => 'internal_error',    // JSON-RPC standard.
		-32000 => 'server_error',      // Adapter: generic server error (includes MCP disabled).
		-32001 => 'timeout_error',     // Adapter.
		-32003 => 'tool_not_found',    // Adapter before 0.7: tool not found. 0.7.x answers a stale tool name with -32602.
		-32005 => 'session_not_found', // Adapter: the field-report failure - initialize succeeds, the
										// follow-up call 404s on session lookup.
		-32010 => 'unauthorized',      // Adapter: authentication required.
		-32020 => 'header_mismatch',   // MCP 2026-07-28: a required Mcp-* header is missing or differs from the body.
		-32022 => 'unsupported_protocol_version', // MCP 2026-07-28: the client asked for a revision the adapter does not serve.
	);

	return $names[ $code ] ?? null;
}

/**
 * Log a single (transport) row for an MCP-route JSON-RPC error response, so a failed /mcp request is
 * self-diagnosing after the fact.
 *
 * The problem this closes: activity logging fires per ability invocation (on wp_ability_invoked, i.e.
 * tools/call), so the initialize handshake, tools/list, and session/protocol validation never wrote a
 * row. When a user reports "OAuth works, then it won't connect", an empty log could not tell apart (a)
 * the request never reached WordPress (a CDN/WAF blocked it at the edge) from (b) it reached WordPress
 * and failed session/protocol validation. After this ships, a still-empty log means "never reached
 * WordPress = the front door", and a (transport) row means "reached WP, here is the exact error".
 *
 * Pure observability. This handler only READS the already-built response and writes an audit row; it
 * returns $response untouched and changes no auth, session, or HTTP-status decision.
 * aafm_mcp_filter_governed_error_status() owns the one status rewrite (404 -> 200 for four in-band
 * codes), and that rewrite touches only the HTTP status, never error.code - so reading error.code here
 * is correct whichever order the two rest_post_dispatch handlers run in. Registered at a later priority
 * than the governed-status filter so the http:<status> it records is the FINAL status the client sees.
 *
 * The predicate is a single JSON-RPC error on the MCP route. That deliberately EXCLUDES the routine
 * anonymous 401/403 from the transport permission callback: those return a plain WP_Error, whose body
 * is core's {code,message,data:{status}} shape, not a JSON-RPC {error:{code}} object - so a bare
 * no-bearer 401 (normal noise) never matches, while a bearer-resolved-then-session/protocol failure
 * (the signal) does. Flooding is bounded exactly like the other transport-denial rows: one row per
 * source IP per window through aafm_denial_log_within_cap(), on its own 'tx' bucket, so a client stuck
 * in a reconnect loop cannot grow the 30-day table without limit.
 *
 * @param mixed $response The dispatch result (WP_REST_Response on the REST path).
 * @param mixed $server   The REST server (unused).
 * @param mixed $request  The originating request (WP_REST_Request on the REST path).
 * @return mixed The response, always returned untouched.
 */
function aafm_log_mcp_transport_outcome( $response, $server, $request ) {
	unset( $server );

	$code = aafm_mcp_response_error_code( $response, $request );
	$name = null === $code ? null : aafm_mcp_transport_error_name( $code );

	// Allowlist gate: only log a code that is both known and actually reachable here (see
	// aafm_mcp_transport_error_name() for what is dropped and why). An unmapped code - arbitrary junk,
	// or an adapter code that can never surface as a top-level transport error in this tools-only
	// server - is ignored, so the log carries only diagnosable failures. This runs before the cap so a
	// dropped code never burns this IP's budget.
	if ( null === $name ) {
		return $response;
	}

	// Consume a cap slot only once the row is genuinely going to be written - after every cheaper
	// predicate has passed - so a non-error MCP response never burns this IP's budget.
	if ( ! aafm_denial_log_within_cap( 'tx' ) ) {
		return $response; // Bounded: this IP already used its cap for the current window.
	}

	// The one authentication code (-32010 unauthorized) reads best as 'denied'; every other
	// protocol/session/internal failure on the allowlist is an 'error'. Both are terminal statuses
	// aafm_log_activity() accepts.
	$status = ( -32010 === $code ) ? 'denied' : 'error';

	// Identifier-only detail: the mapped name (always set - the allowlist gate above guarantees it),
	// the raw code so nothing is lost, the final HTTP status, and the JSON-RPC method when it is
	// cheaply available and a clean protocol string. NEVER a token, param value, or any argument
	// content - only the shape of the failure. aafm_sanitize_activity_detail() is the independent
	// last line.
	$detail = $name . ' code:' . $code . ' http:' . (int) $response->get_status();
	$method = aafm_mcp_transport_request_method( $request );
	if ( '' !== $method ) {
		$detail .= ' method:' . $method;
	}

	// Attribute to the resolved principal and OAuth client when they are known (a session/protocol
	// error on a bearer-authenticated request has both). A pre-auth error simply carries user 0 and
	// no client id, which is itself part of the signal.
	$user = wp_get_current_user();
	aafm_log_activity(
		array(
			'ability'           => '(transport)',
			'status'            => $status,
			'principal_user_id' => (int) $user->ID,
			'principal_login'   => (string) $user->user_login,
			'client_id'         => function_exists( 'aafm_oauth_current_client_id' ) ? aafm_oauth_current_client_id() : '',
			'detail'            => $detail,
		)
	);

	return $response;
}

/**
 * Pull the JSON-RPC `method` off an MCP request for the transport-outcome detail, when it is cheaply
 * available and safe to record.
 *
 * The method is a protocol string ('initialize', 'tools/list', 'tools/call', ...), not user content,
 * so it is genuinely useful in the audit detail. It is still attacker-influenced (the body is
 * client-supplied), so it is only accepted when it is a scalar string matching a conservative
 * protocol-name shape and short; anything else is dropped rather than logged. A batch body has no
 * single top-level method, so this returns '' for it (the outcome logger already excludes batch
 * responses anyway).
 *
 * @param mixed $request The originating request.
 * @return string The method name, or '' when absent/unsafe/unavailable.
 */
function aafm_mcp_transport_request_method( $request ): string {
	if ( ! $request instanceof WP_REST_Request ) {
		return '';
	}
	$body = $request->get_json_params();
	if ( ! is_array( $body ) || ! isset( $body['method'] ) || ! is_string( $body['method'] ) ) {
		return '';
	}
	$method = $body['method'];
	// Conservative allowlist: JSON-RPC method names in this protocol are lowercase words joined by
	// '/' (e.g. tools/list), optionally with '.' or '_' - never markup, spaces, or arbitrary text.
	if ( strlen( $method ) > 64 || 1 !== preg_match( '#^[a-zA-Z0-9._/-]+$#', $method ) ) {
		return '';
	}
	return $method;
}

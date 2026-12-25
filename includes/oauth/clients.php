<?php
/**
 * OAuth dynamic client registry.
 *
 * Registers public OAuth clients (token_endpoint_auth_method "none", no secret) and
 * validates their redirect URIs against the strict allowlist the spec requires.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Register a public OAuth client.
 *
 * Validates every redirect URI, generates a client_id (a 32-character hex string,
 * 16 random bytes), and persists the client row. This is a public-client model:
 * there is no client secret to store.
 *
 * @param array<string,mixed> $req {
 *     Registration request.
 *
 *     @type string[] $redirect_uris              Required. 1-10 absolute redirect URIs.
 *     @type string   $client_name                Optional display name.
 *     @type string[] $grant_types                Optional. Defaults to authorization_code + refresh_token.
 *     @type string[] $response_types             Optional. Defaults to code.
 * }
 * @return array{client_id:string,client_name:string,redirect_uris:string[],grant_types:string[],response_types:string[]}|\WP_Error
 */
function aafm_oauth_register_client( array $req ) {
	$redirect_uris = isset( $req['redirect_uris'] ) && is_array( $req['redirect_uris'] )
		? array_values( $req['redirect_uris'] )
		: array();

	if ( empty( $redirect_uris ) ) {
		return new WP_Error(
			'invalid_redirect_uri',
			__( 'At least one redirect URI is required.', 'agent-abilities-for-mcp' )
		);
	}

	if ( count( $redirect_uris ) > 10 ) {
		return new WP_Error(
			'invalid_redirect_uri',
			__( 'A client may register at most 10 redirect URIs.', 'agent-abilities-for-mcp' )
		);
	}

	foreach ( $redirect_uris as $uri ) {
		if ( ! is_string( $uri ) || ! aafm_oauth_validate_redirect_uri( $uri ) ) {
			return new WP_Error(
				'invalid_redirect_uri',
				__( 'A redirect URI is not allowed.', 'agent-abilities-for-mcp' )
			);
		}
	}

	$client_name = isset( $req['client_name'] ) ? aafm_sanitize_identifier( (string) $req['client_name'] ) : '';

	// Only authorization_code + refresh_token (and the `code` response type) are implemented, so
	// filter any client-supplied grant_types/response_types down to that supported set rather than
	// storing and echoing back arbitrary values. An empty result (the client asked for nothing we
	// support) falls back to the default set.
	$supported_grants    = array( 'authorization_code', 'refresh_token' );
	$supported_responses = array( 'code' );

	$grant_types = isset( $req['grant_types'] ) && is_array( $req['grant_types'] )
		? array_values( array_intersect( array_map( 'sanitize_text_field', $req['grant_types'] ), $supported_grants ) )
		: $supported_grants;
	if ( empty( $grant_types ) ) {
		$grant_types = $supported_grants;
	}

	$response_types = isset( $req['response_types'] ) && is_array( $req['response_types'] )
		? array_values( array_intersect( array_map( 'sanitize_text_field', $req['response_types'] ), $supported_responses ) )
		: $supported_responses;
	if ( empty( $response_types ) ) {
		$response_types = $supported_responses;
	}

	$client = array(
		'client_id'      => bin2hex( random_bytes( 16 ) ),
		'client_name'    => $client_name,
		'redirect_uris'  => $redirect_uris,
		'grant_types'    => $grant_types,
		'response_types' => $response_types,
	);
	if ( ! aafm_oauth_insert_client( $client ) ) {
		return new WP_Error(
			'registration_failed',
			__( 'Could not store the client registration.', 'agent-abilities-for-mcp' )
		);
	}

	return $client;
}

/**
 * What a client says about itself, as columns of its row.
 *
 * @param array<string,mixed> $client client_name, redirect_uris, grant_types and response_types, already checked.
 * @return array<string,string>
 */
function aafm_oauth_client_columns( array $client ): array {
	return array(
		'client_name'    => (string) $client['client_name'],
		'redirect_uris'  => (string) wp_json_encode( $client['redirect_uris'] ),
		'grant_types'    => (string) wp_json_encode( $client['grant_types'] ),
		'response_types' => (string) wp_json_encode( $client['response_types'] ),
	);
}

/**
 * Insert the row of a new, active client.
 *
 * @param array<string,mixed> $client client_id and the fields of aafm_oauth_client_columns(), already checked.
 * @return bool
 */
function aafm_oauth_insert_client( array $client ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$inserted = $wpdb->insert(
		$wpdb->prefix . 'aafm_oauth_clients',
		array( 'client_id' => (string) $client['client_id'] ) + aafm_oauth_client_columns( $client ) + array(
			'created_by_ip' => aafm_source_ip(),
			'is_active'     => 1,
			'created_at'    => gmdate( 'Y-m-d H:i:s' ), // The column default is the server's local time.
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
	);
	return false !== $inserted;
}

/**
 * Fetch a single OAuth client row by its public client_id.
 *
 * This used to run a bare $wpdb->get_row(), which hands back the PREVIOUS
 * query's row when the current one fails ($wpdb->query() returning false without clearing
 * last_result - see includes/option-cache.php). A caller saving an allowlist row for client A
 * followed by nonexistent client B could have B's lookup fail and silently inherit A's row,
 * accepting a scope for a client that does not exist. Routed through aafm_wpdb_row() so a failed
 * lookup reports null, the same fail-closed answer a genuinely missing row already gives -
 * "client not found" and "could not check" must be indistinguishable to every caller here, both
 * of which treat null as "cannot accept this client_id".
 *
 * @param string $client_id The public client identifier.
 * @return array{client_id:string,client_name:string,is_active:bool,is_agent_identity:bool}|null
 *               Null when no row exists, or the lookup itself failed.
 */
function aafm_oauth_get_client( string $client_id ): ?array {
	if ( '' === $client_id ) {
		return null;
	}

	global $wpdb;
	$view = aafm_wpdb_row(
		$wpdb->prepare(
			'SELECT client_id, client_name, is_active, is_agent_identity FROM %i WHERE client_id = %s',
			$wpdb->prefix . 'aafm_oauth_clients',
			$client_id
		)
	);

	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return null;
	}
	$row = $view['value'];

	return array(
		'client_id'         => (string) $row['client_id'],
		'client_name'       => (string) $row['client_name'],
		'is_active'         => 1 === (int) $row['is_active'],
		'is_agent_identity' => 1 === (int) $row['is_agent_identity'],
	);
}

/**
 * Flag (or unflag) an OAuth client as an agent-identity connection.
 *
 * Distinct from the existing user-level {@see aafm_agent_user_marker_meta_key()} marker: this is
 * an operator-settable flag on the OAuth client row itself, surfaced on the activity log via
 * {@see aafm_principal_is_agent_identity()}.
 *
 * @param string $client_id The public client identifier.
 * @param bool   $flag      True to flag the client as an agent identity, false to clear it.
 * @return bool True when the client row exists and now carries this flag value (whether or not
 *              the row's value actually changed). False only when no such client exists, or a
 *              real database error occurred.
 */
function aafm_oauth_set_client_agent_identity( string $client_id, bool $flag ): bool {
	if ( '' === $client_id ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$updated = $wpdb->update(
		$wpdb->prefix . 'aafm_oauth_clients',
		array( 'is_agent_identity' => $flag ? 1 : 0 ),
		array( 'client_id' => $client_id ),
		array( '%d' ),
		array( '%s' )
	);

	if ( false === $updated ) {
		return false; // A real database error.
	}
	if ( (int) $updated > 0 ) {
		return true; // The row existed and its value changed.
	}

	// $wpdb->update() also returns 0 when the row exists but already holds this exact value - not
	// a failure, and must not be reported as "client not found" to a caller retrying a toggle or
	// re-submitting a stale tab.
	$existing = aafm_oauth_get_client( $client_id );
	return is_array( $existing );
}

/**
 * Whether a principal (an acting user, an OAuth client, or both) is marked as an agent identity.
 *
 * Two independent sources, either of which is enough: the app-password-user marker
 * {@see aafm_agent_user_marker_meta_key()} this plugin already stamps on a user it created via
 * the dedicated-agent-user flow, and the OAuth client's own {@see aafm_oauth_set_client_agent_identity()}
 * flag. A user id of 0 or an empty/null client id is simply not checked on that side.
 *
 * A request-local static cache keys the client-row lookup by client_id: a caller such as
 * aafm/get-activity-log resolves this per row for up to 200 rows a page, and most of those rows
 * share a handful of client_ids, so this avoids one uncached query per row for the same client.
 * The marker read needs no equivalent cache - core's own object-cache layer already dedupes it.
 *
 * @param int         $user_id         Acting WordPress user id, or 0 when unresolved.
 * @param string|null $oauth_client_id OAuth client id the call is attributed to, or null/'' for none.
 * @return bool
 */
function aafm_principal_is_agent_identity( int $user_id, ?string $oauth_client_id ): bool {
	if ( $user_id > 0 && aafm_meta_get( 'user', $user_id, aafm_agent_user_marker_meta_key(), true ) ) {
		return true;
	}

	if ( null !== $oauth_client_id && '' !== $oauth_client_id ) {
		static $client_cache = array();
		if ( ! array_key_exists( $oauth_client_id, $client_cache ) ) {
			$client_cache[ $oauth_client_id ] = aafm_oauth_get_client( $oauth_client_id );
		}
		$client = $client_cache[ $oauth_client_id ];
		if ( is_array( $client ) && ! empty( $client['is_agent_identity'] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether a client is anything other than a confirmed, currently-active registration, and
 * whether that read could even be completed - one query answering both.
 *
 * Note: aafm_oauth_client_is_deactivated() plus the former
 * aafm_oauth_client_lookup_failed() used to require two separate queries at the two call sites
 * that need to tell a genuine deactivation apart from a read failure - the same query, run
 * twice, with two chances to disagree. If the first read failed and the second succeeded, both
 * callers still reported invalid_grant instead of the server_error the fault deserved. If the
 * first read genuinely found the client missing or deactivated and the second read then failed,
 * a real invalid_grant was reported as server_error instead. One read now answers both
 * questions, the same shape aafm_oauth_consent_view() already uses for the consent check.
 *
 * Used to re-enforce a client's standing AFTER authorize-time, at three live authorization
 * gates - code redemption (rest.php), refresh rotation (tokens.php), and bearer validation
 * (validator.php) - so disabling a compromised client stops its already-issued tokens, its
 * refresh rotation, and the redemption of a code minted before deactivation. A fourth caller,
 * aafm_oauth_validate_access_token() (tokens.php), is NOT a live gate: its own docblock states
 * it lacks RFC 8707 audience binding and exists for token-lifecycle/introspection use only, never
 * as a standalone authorization decision (an earlier docblock here
 * claimed every caller was a live gate, which was true of three but not that fourth).
 *
 * Fails closed in every direction regardless of which caller is asking, because certification
 * reads go through a direct aafm_wpdb_scalar() read instead - see aafm_oauth_deactivate_client()
 * and aafm_oauth_delete_consent() - never through this function: an unreadable clients table
 * denies, and so does a row that is missing entirely rather than
 * confirmed inactive - a client whose row was removed by a partial table
 * clear, a manual repair, or the abandoned-client reaper must not keep authenticating just
 * because there is nothing left to read as "deactivated". Only a row read back with
 * is_active = 1 counts as active; anything else - no row, a non-1 value, or a failed read -
 * denies. The events this denial feeds (aafm_oauth_log_event's 'bearer'/'refresh' 'denied' rows,
 * and the generic invalid_grant responses at code redemption and refresh) are already worded as
 * a plain denial rather than a claim that the client was deactivated, so failing closed here
 * does not misreport a missing row or a database error as a revocation.
 *
 * @param string $client_id The client identifier carried by a code/token row.
 * @return array{ok:bool,deactivated:bool} ok is false when the read itself failed - deactivated
 *              is still the correct fail-closed answer (true) in that case, since every caller
 *              must deny either way; ok exists only so a caller that needs to report the fault
 *              honestly (server_error, not invalid_grant) can tell the two apart. An empty
 *              client id is NOT a read failure - it reports ok=true, deactivated=true, the same
 *              genuine no-client answer this has always given it.
 */
function aafm_oauth_client_deactivation_view( string $client_id ): array {
	if ( '' === $client_id ) {
		return array(
			'ok'          => true,
			'deactivated' => true, // No client id to authorize against: deny, this is a live auth gate.
		);
	}

	$view = aafm_oauth_client_active_row_view( $client_id );

	if ( ! $view['ok'] ) {
		return array(
			'ok'          => false,
			'deactivated' => true, // Unreadable table: fail closed, this is a live auth gate.
		);
	}

	if ( null === $view['value'] ) {
		return array(
			'ok'          => true,
			'deactivated' => true, // No row: nothing to positively authorize against, fail closed.
		);
	}

	return array(
		'ok'          => true,
		'deactivated' => 1 !== (int) $view['value'],
	);
}

/**
 * Whether a client is anything other than a confirmed, currently-active registration.
 *
 * Fails closed (denies) on a read failure - callers that need to tell a genuine deactivation
 * apart from "could not be checked" use aafm_oauth_client_deactivation_view() directly instead,
 * the way refresh rotation (tokens.php) and code redemption (rest.php) do.
 *
 * @param string $client_id The client identifier carried by a code/token row.
 * @return bool True unless a client row is read back and confirmed active (is_active = 1).
 */
function aafm_oauth_client_is_deactivated( string $client_id ): bool {
	return aafm_oauth_client_deactivation_view( $client_id )['deactivated'];
}

/**
 * The raw is_active read aafm_oauth_client_deactivation_view() runs, factored out so it stays a
 * single query per decision without reaching into that function's internals.
 *
 * @param string $client_id The client identifier to look up. Caller-validated non-empty.
 * @return array{ok:bool,value:mixed} Same shape as aafm_wpdb_scalar().
 */
function aafm_oauth_client_active_row_view( string $client_id ): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT is_active FROM %i WHERE client_id = %s',
			$wpdb->prefix . 'aafm_oauth_clients',
			$client_id
		)
	);
}

/**
 * Count active registered OAuth clients, with a failure signal a live abuse-control
 * decision can act on.
 *
 * Backs the DCR soft cap (aafm_oauth_rest_register()): the count itself is not enough there,
 * because a query failure and a genuine count of 0 both leave `count` at 0, and casting a
 * failed read to 0 read an unreadable cap as spare capacity and let the public registration
 * route grow the clients table without bound during an outage. Counts only is_active = 1 rows (a revoked
 * client no longer counts against the cap).
 *
 * An earlier version of this docblock claimed a not-yet-installed table
 * reads the same as a real empty table - `ok` true, `count` 0. It does not, and never did: the
 * query below goes through aafm_wpdb_scalar(), which returns `ok` false on ANY failed query,
 * a missing table included, exactly like any other unreadable table. So the DCR soft cap
 * (aafm_oauth_rest_register()) correctly answers `temporarily_unavailable` (HTTP 503) before
 * the clients table has ever been created, the same fail-closed response as any other read
 * failure - it does not read a not-yet-installed table as "0 clients, plenty of room". Only
 * {@see aafm_oauth_count_active_clients()} below, the display-only wrapper, folds that failure
 * into a bare 0 - and it is explicitly not safe for a live gate for exactly that reason.
 *
 * @return array{ok:bool,count:int} `ok` false only on a genuine query failure; `count` is the
 *              confirmed active-client count when `ok` is true, and always 0 when it is not -
 *              a caller enforcing a cap must check `ok`, not just `count`.
 */
function aafm_oauth_count_active_clients_view(): array {
	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_clients';

	$suppressed = $wpdb->suppress_errors();
	$view       = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_active = 1', $table ) );
	$wpdb->suppress_errors( $suppressed );

	return array(
		'ok'    => $view['ok'],
		'count' => $view['ok'] ? max( 0, (int) $view['value'] ) : 0,
	);
}

/**
 * Whether the site already has as many active clients as it takes.
 *
 * @return bool|null Null when the count could not be read; a caller must then refuse a new client too.
 */
function aafm_oauth_client_limit_reached(): ?bool {
	/**
	 * Soft cap on active clients. Filterable so a large fleet can lift it deliberately.
	 *
	 * @param int $max Maximum active clients. Default AAFM_OAUTH_MAX_ACTIVE_CLIENTS.
	 */
	$max = (int) apply_filters( 'aafm_oauth_max_clients', AAFM_OAUTH_MAX_ACTIVE_CLIENTS );
	if ( $max <= 0 ) {
		return false;
	}
	$active = aafm_oauth_count_active_clients_view();
	return $active['ok'] ? $active['count'] >= $max : null;
}

/**
 * Count active registered OAuth clients.
 *
 * Display-only convenience wrapper around {@see aafm_oauth_count_active_clients_view()}:
 * tolerates any read failure, including a not-yet-installed table, by reporting 0. Not safe
 * for a live abuse-control decision - a caller enforcing a cap must use
 * aafm_oauth_count_active_clients_view() instead, so a failed read denies rather than reading
 * as "no active clients, plenty of room".
 *
 * @return int Non-negative count of active clients, or 0 when the count could not be read.
 */
function aafm_oauth_count_active_clients(): int {
	return aafm_oauth_count_active_clients_view()['count'];
}

/**
 * Validate a single redirect URI against the registration allowlist.
 *
 * Enforces: non-empty and at most 2048 bytes; valid UTF-8 without a space, a control or format
 * character or a backslash; no wildcard anywhere; no fragment and no userinfo component; a plain
 * ASCII host; and a scheme of exactly https, or http only when the host is a loopback address
 * (localhost, 127.0.0.1, ::1). The scheme is matched against an explicit allowlist so odd-parsing
 * values such as "javascript:alert(1)" cannot slip through.
 *
 * @param string $uri Candidate redirect URI.
 * @return bool True when the URI is allowed.
 */
function aafm_oauth_validate_redirect_uri( string $uri ): bool {
	if ( '' === $uri || strlen( $uri ) > 2048 ) {
		return false;
	}

	// Checked on the exact bytes we store. wp_parse_url() strips control characters (CR, LF, TAB, NUL, …)
	// before parsing, so the host would validate clean while the raw string still carries them - a
	// header-splitting / open-redirect seed. Browsers read a backslash as a slash. Other letters may
	// stand in the path and query, and wp_redirect() percent-encodes them. Broken UTF-8 does not match.
	if ( 1 !== preg_match( '/\A[^\p{Z}\p{Cc}\p{Cf}\x5C]+\z/u', $uri ) ) {
		return false;
	}

	// Wildcards are never permitted in a registered redirect URI.
	if ( false !== strpos( $uri, '*' ) ) {
		return false;
	}

	$parts = wp_parse_url( $uri );
	if ( ! is_array( $parts ) ) {
		return false;
	}

	// No fragment and no userinfo (user:pass@) components.
	if ( isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return false;
	}

	$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
	$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';

	// A host name, an IPv4 address or a bracketed IPv6 address. The host goes into the policy header of
	// the approval page, where a ";" would start a directive of the app's own. A foreign letter could
	// pass for a known name on that page; such a domain has an xn-- form.
	if ( 1 !== preg_match( '/\A(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])\z/', $host ) ) {
		return false;
	}

	if ( 'https' === $scheme ) {
		return true;
	}

	// Plain http is allowed only for loopback hosts (native-app / local-dev clients).
	if ( 'http' === $scheme ) {
		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ); // wp_parse_url() keeps the brackets.
	}

	return false;
}

/**
 * List every registered OAuth client for the admin management table.
 *
 * Each row carries the stored client fields plus a live count of its active,
 * unexpired access tokens (a correlated COUNT against the access-tokens table).
 * redirect_uris is decoded from its stored JSON to a string array; a malformed or
 * non-array value decodes to an empty array so the caller never has to guard it.
 * Ordered newest first. Read-only, prepared queries against the plugin's own tables.
 *
 * Both reads below used to go through a bare $wpdb->get_results(), which
 * always returns $wpdb->last_result after calling query() regardless of whether that call
 * succeeded (wp-includes/class-wpdb.php) - so a failed query here could hand back an EARLIER,
 * unrelated query's rows rather than the empty result the `! is_array()` guard expected. Routed
 * through aafm_wpdb_results(), which checks $wpdb->query()'s own return value, so a genuine
 * failure now falls into the same "tolerate a not-yet-installed table" empty-list path a failure
 * was always meant to take, instead of silently displaying stale rows or stale counts.
 *
 * @return array<int,array{client_id:string,client_name:string,redirect_uris:string[],created_at:string,is_active:bool,active_tokens:int,is_agent_identity:bool}>
 */
function aafm_oauth_list_clients(): array {
	global $wpdb;
	$clients_table = $wpdb->prefix . 'aafm_oauth_clients';
	$tokens_table  = $wpdb->prefix . 'aafm_oauth_access_tokens';
	$now           = gmdate( 'Y-m-d H:i:s', time() );

	// Read-only listing for the admin table: tolerate a not-yet-installed table
	// (a brand-new install before activation finishes) by returning an empty list
	// instead of surfacing a DB error.
	$suppressed = $wpdb->suppress_errors();
	$view       = aafm_wpdb_results( $wpdb->prepare( 'SELECT client_id, client_name, redirect_uris, created_at, is_active, is_agent_identity FROM %i ORDER BY created_at DESC, id DESC', $clients_table ) );
	$wpdb->suppress_errors( $suppressed );

	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return array();
	}
	$rows = $view['value'];

	// One grouped pass over the tokens table builds a client_id => active-token-count map, so
	// the listing never runs a COUNT per client (an N+1 that scanned the token table once per row).
	$suppressed = $wpdb->suppress_errors();
	$count_view = aafm_wpdb_results(
		$wpdb->prepare(
			'SELECT client_id, COUNT(*) AS active_tokens FROM %i WHERE is_active = 1 AND ( expires_at IS NULL OR expires_at > %s ) GROUP BY client_id',
			$tokens_table,
			$now
		)
	);
	$wpdb->suppress_errors( $suppressed );

	$counts = array();
	if ( $count_view['ok'] && is_array( $count_view['value'] ) ) {
		foreach ( $count_view['value'] as $count_row ) {
			$counts[ (string) $count_row['client_id'] ] = (int) $count_row['active_tokens'];
		}
	}

	$out = array();
	foreach ( $rows as $row ) {
		$decoded = json_decode( (string) $row['redirect_uris'], true );
		$uris    = is_array( $decoded ) ? array_values( array_filter( $decoded, 'is_string' ) ) : array();

		$out[] = array(
			'client_id'         => (string) $row['client_id'],
			'client_name'       => (string) $row['client_name'],
			'redirect_uris'     => $uris,
			'created_at'        => (string) $row['created_at'],
			'is_active'         => 1 === (int) $row['is_active'],
			'active_tokens'     => $counts[ (string) $row['client_id'] ] ?? 0,
			'is_agent_identity' => 1 === (int) $row['is_agent_identity'],
		);
	}

	return $out;
}

/**
 * List every active OAuth grant (consent) for the admin management table.
 *
 * Joins the consents table to the clients table for the client display name and keeps only
 * consents whose client is still active: revoking a client leaves its consent rows in place, and
 * listing them showed people under Active grants for an app that can no longer connect. Each
 * row is built by aafm_oauth_build_grant_row(), which resolves the WordPress user. A consent is
 * skipped only when its user is certainly gone, meaning a query that ran found no row (a deleted
 * account has nothing to show or revoke). A consent whose user fails to load for any other reason
 * stays in the list with its ids, blank names, no roles and is_high_privilege and
 * is_administrator true, so a live grant never drops out of the table. Ordered newest first.
 * Read-only, prepared query.
 *
 * Also reads each user's CURRENT role and privilege level, not a value stored at
 * consent time - the token table keeps no such snapshot, and none is added here. A
 * token always acts with whatever capabilities the identity holds right now, so a
 * live read is the only honest thing to show: the 1.7.4 security assessment (S4)
 * noted that an operator has no visibility into what a grant currently means if the
 * connected identity's role changed after they approved it. is_high_privilege reuses
 * aafm_oauth_user_is_high_privilege() (authorize.php), the same check that drives the
 * consent screen's own administrator warning, so "high privilege" means the same
 * thing in both places.
 *
 * Each row also carries the grant's per-connection state (aafm_oauth_grant_from_row()).
 *
 * The Active grants card reads one page at a time through aafm_oauth_grants_page(), and its row
 * actions read one grant through aafm_oauth_get_grant(). This full listing stays for any caller
 * that needs every row.
 *
 * @return array<int,array{user_id:int,user_display:string,user_login:string,client_id:string,client_name:string,granted_at:string,user_roles:list<string>,is_high_privilege:bool,is_administrator:bool,paused:bool,expired:bool,expires_at:?string,preset:string,rate:int,last_used_at:?string,last_used_ip:string}>
 */
function aafm_oauth_list_grants(): array {
	global $wpdb;

	// Read-only listing for the admin table: tolerate a not-yet-installed table
	// by returning an empty list instead of surfacing a DB error. Both table names are
	// bound as %i identifiers. Routed through aafm_wpdb_results() rather than a bare
	// get_results() - see aafm_oauth_list_clients()'s docblock for why a failed query must not
	// be allowed to return an earlier, unrelated query's rows here.
	$suppressed = $wpdb->suppress_errors();
	$view       = aafm_wpdb_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the column list is one of two fixed lists.
			'SELECT ' . aafm_oauth_grant_select_columns() . ' FROM %i c INNER JOIN %i cl ON cl.client_id = c.client_id AND cl.is_active = 1 ORDER BY c.granted_at DESC, c.id DESC',
			$wpdb->prefix . 'aafm_oauth_consents',
			$wpdb->prefix . 'aafm_oauth_clients'
		)
	);
	$wpdb->suppress_errors( $suppressed );

	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return array();
	}

	$out = array();
	foreach ( $view['value'] as $row ) {
		$grant = aafm_oauth_build_grant_row( $row );
		if ( null !== $grant ) {
			$out[] = $grant;
		}
	}

	return $out;
}

/**
 * The columns every grant read selects. In the update window, before the installer adds the v9
 * columns, the reads list without them so the table never errors; the missing fields read as
 * their defaults.
 *
 * @return string Fixed SQL column list for a consents table aliased c and a clients table aliased cl.
 */
function aafm_oauth_grant_select_columns(): string {
	$columns = 'c.wp_user_id, c.client_id, c.granted_at, cl.client_name';
	return aafm_oauth_grant_columns_absent() ? $columns : $columns . ', c.paused_at, c.expires_at, c.last_used_at, c.last_used_ip, c.preset, c.rate_per_min';
}

/**
 * One grant row for the admin table, built from a consents row joined to its client.
 *
 * The user and their privilege are read inside the checked-read scope, so a caps load that fails
 * shows the fallback row (ids only, blank names, no roles, high privilege) instead of a real
 * account with no role.
 *
 * @param array<string,mixed> $row Consents row with client_name and any of the v9 columns.
 * @return array{user_id:int,user_display:string,user_login:string,client_id:string,client_name:string,granted_at:string,user_roles:list<string>,is_high_privilege:bool,is_administrator:bool,paused:bool,expired:bool,expires_at:?string,preset:string,rate:int,last_used_at:?string,last_used_ip:string}|null
 *         Null only when the user is certainly gone.
 */
function aafm_oauth_build_grant_row( array $row ): ?array {
	$user_id = (int) $row['wp_user_id'];
	$state   = aafm_oauth_grant_from_row( $row );
	$loaded  = aafm_with_checked_reads(
		static function () use ( $user_id ): array {
			$user = aafm_exact_object( 'user', $user_id );
			if ( ! $user instanceof WP_User ) {
				return array( 'user' => null );
			}
			return array(
				'user'              => $user,
				'user_roles'        => array_values( array_map( 'strval', $user->roles ) ),
				'is_high_privilege' => function_exists( 'aafm_oauth_user_is_high_privilege' ) && aafm_oauth_user_is_high_privilege( $user ),
				'is_administrator'  => function_exists( 'aafm_oauth_user_is_administrator' ) && aafm_oauth_user_is_administrator( $user ),
			);
		},
		aafm_generic_error()
	);
	$user    = is_wp_error( $loaded ) ? null : $loaded['user'];
	if ( ! $user instanceof WP_User ) {
		if ( ! is_wp_error( $loaded ) && aafm_object_absent( 'user', $user_id ) ) {
			return null; // The account is certainly gone; nothing to display or revoke.
		}
		return array(
			'user_id'           => $user_id,
			'user_display'      => '',
			'user_login'        => '',
			'client_id'         => (string) $row['client_id'],
			'client_name'       => (string) $row['client_name'],
			'granted_at'        => (string) $row['granted_at'],
			'user_roles'        => array(),
			'is_high_privilege' => true,
			'is_administrator'  => true,
		) + $state;
	}

	return array(
		'user_id'           => $user_id,
		'user_display'      => (string) $user->display_name,
		'user_login'        => (string) $user->user_login,
		'client_id'         => (string) $row['client_id'],
		'client_name'       => (string) $row['client_name'],
		'granted_at'        => (string) $row['granted_at'],
		'user_roles'        => $loaded['user_roles'],
		'is_high_privilege' => $loaded['is_high_privilege'],
		'is_administrator'  => $loaded['is_administrator'],
	) + $state;
}

/**
 * The FROM clause the paged grant reads share: active clients only, existing users only. The count
 * and the page rows run the same clause, so the total always matches what the pages hold. Both are
 * INNER JOINs: a LEFT JOIN with the active condition in ON would keep revoked consents as rows
 * with no client. The users join reads the global users table, so on multisite a user who is not
 * a member of the current site is still listed (get_users() would drop them).
 *
 * @return string Prepared SQL fragment.
 */
function aafm_oauth_active_grants_from(): string {
	global $wpdb;
	return $wpdb->prepare(
		'FROM %i c INNER JOIN %i cl ON cl.client_id = c.client_id AND cl.is_active = 1 INNER JOIN %i u ON u.ID = c.wp_user_id',
		$wpdb->prefix . 'aafm_oauth_consents',
		$wpdb->prefix . 'aafm_oauth_clients',
		$wpdb->users
	);
}

/**
 * Whether any grant exists for an active client. A failed read answers false (display only).
 *
 * @return bool
 */
function aafm_oauth_has_active_grant(): bool {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the fragment is prepared by aafm_oauth_active_grants_from().
	$view = aafm_wpdb_scalar( 'SELECT 1 ' . aafm_oauth_active_grants_from() . ' LIMIT 1' );
	$wpdb->suppress_errors( $suppressed );
	return $view['ok'] && null !== $view['value'];
}

/**
 * One page of grants for the Active grants card, newest first.
 *
 * $page is clamped to [1, pages]; zero grants is one empty page. The page's users are loaded in
 * one batch inside the checked-read scope (a failed load caches nothing, and each row then loads
 * its own user), and each row is built by aafm_oauth_build_grant_row(), so rows have the
 * aafm_oauth_list_grants() shape. A failed read is an empty first page (display only).
 *
 * @param int $page     Requested page, 1-based. Any value is accepted and clamped.
 * @param int $per_page Rows per page.
 * @return array{rows:list<array<string,mixed>>,total:int,page:int,pages:int}
 */
function aafm_oauth_grants_page( int $page, int $per_page = 50 ): array {
	global $wpdb;
	$per_page = max( 1, $per_page );
	$from     = aafm_oauth_active_grants_from();
	$empty    = array(
		'rows'  => array(),
		'total' => 0,
		'page'  => 1,
		'pages' => 1,
	);

	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the fragment is prepared by aafm_oauth_active_grants_from().
	$count = aafm_wpdb_scalar( 'SELECT COUNT(*) ' . $from );
	$wpdb->suppress_errors( $suppressed );
	if ( ! $count['ok'] || (int) $count['value'] <= 0 ) {
		return $empty;
	}

	$total = (int) $count['value'];
	$pages = (int) ceil( $total / $per_page );
	$page  = min( max( 1, $page ), $pages );

	$suppressed = $wpdb->suppress_errors();
	$view       = aafm_wpdb_results(
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column list and a fragment prepared by aafm_oauth_active_grants_from(); LIMIT and OFFSET are bound here.
		$wpdb->prepare( 'SELECT ' . aafm_oauth_grant_select_columns() . ' ' . $from . ' ORDER BY c.granted_at DESC, c.id DESC LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page )
	);
	$wpdb->suppress_errors( $suppressed );
	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return $empty;
	}

	$ids = array_map( static fn( array $row ): int => (int) $row['wp_user_id'], $view['value'] );
	aafm_with_checked_reads(
		static function () use ( $ids ): array {
			cache_users( $ids );
			return array();
		},
		aafm_generic_error()
	);

	$rows = array();
	foreach ( $view['value'] as $row ) {
		$grant = aafm_oauth_build_grant_row( $row );
		if ( null !== $grant ) {
			$rows[] = $grant;
		}
	}

	return array(
		'rows'  => $rows,
		'total' => $total,
		'page'  => $page,
		'pages' => $pages,
	);
}

/**
 * One grant, by user and client, from any page: the Connection tab's Save, Pause and Revoke act
 * on a single grant without loading the listing. Same predicate and row shape as the paged read.
 *
 * @param string $client_id OAuth client id.
 * @param int    $user_id   Approving user.
 * @return array<string,mixed>|null Null when there is no such grant on an active client, or on a failed read.
 */
function aafm_oauth_get_grant( string $client_id, int $user_id ): ?array {
	global $wpdb;
	if ( '' === $client_id || $user_id <= 0 ) {
		return null;
	}
	$suppressed = $wpdb->suppress_errors();
	$view       = aafm_wpdb_row(
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed column list and a fragment prepared by aafm_oauth_active_grants_from().
		$wpdb->prepare( 'SELECT ' . aafm_oauth_grant_select_columns() . ' ' . aafm_oauth_active_grants_from() . ' WHERE c.client_id = %s AND c.wp_user_id = %d', $client_id, $user_id )
	);
	$wpdb->suppress_errors( $suppressed );
	return $view['ok'] && is_array( $view['value'] ) ? aafm_oauth_build_grant_row( $view['value'] ) : null;
}

/**
 * Deactivate an OAuth client by its public client_id (sets is_active = 0).
 *
 * Locks the client out immediately: deactivation is re-enforced at code redemption,
 * refresh rotation, and bearer validation. Revoking the client's live tokens is the
 * caller's separate step (aafm_oauth_revoke_client_tokens()).
 *
 * @param string $client_id The public client identifier.
 * @return bool True when the client is confirmed deactivated after this call.
 */
function aafm_oauth_deactivate_client( string $client_id ): bool {
	if ( '' === $client_id ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_clients';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			'UPDATE %i SET is_active = 0 WHERE client_id = %s AND is_active = 1',
			$table,
			$client_id
		)
	);

	// Certify against a fresh read rather than trusting the UPDATE's own affected-row count: a
	// real SQL failure and "already inactive, nothing to update" both leave that count at zero,
	// so casting it straight to a bool collapsed the two and let a failed
	// revoke still report the client as deactivated.
	//
	// A direct aafm_wpdb_scalar() read here, not aafm_oauth_client_is_deactivated():
	// that helper is also the live token-validation guard (tokens.php, validator.php),
	// where the safe direction on a read failure is to ASSUME deactivated and reject the token.
	// Certification needs the opposite bias - a read failure here must NOT count as "confirmed
	// deactivated," or a client whose deactivating UPDATE and confirming SELECT both fail the
	// same way (an unreadable database) still reports a clean revoke.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$view = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT is_active FROM %i WHERE client_id = %s', $table, $client_id ) );

	return $view['ok'] && null !== $view['value'] && 0 === (int) $view['value'];
}

/**
 * Delete a single user's consent (grant) for one client.
 *
 * After this, the user must re-approve the client to reconnect. Revoking the
 * matching tokens is the caller's separate step (aafm_oauth_revoke_user_client_tokens()).
 *
 * @param int    $user_id   The WordPress user id whose grant is removed.
 * @param string $client_id The client the grant is for.
 * @return bool True when the consent is confirmed gone after this call.
 */
function aafm_oauth_delete_consent( int $user_id, string $client_id ): bool {
	if ( $user_id <= 0 || '' === $client_id ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_consents';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete(
		$table,
		array(
			'wp_user_id' => $user_id,
			'client_id'  => $client_id,
		),
		array( '%d', '%s' )
	);

	// Certify against a fresh read (see aafm_oauth_deactivate_client()) rather than trusting
	// $wpdb->delete()'s own affected-row count, for the same reason: a real SQL failure and "no
	// matching row" both leave that count at zero.
	//
	// A direct aafm_wpdb_scalar() read here, not aafm_oauth_has_consent():
	// that helper also gates whether the authorize screen skips asking for consent again, where the
	// safe direction on a read failure is to ASSUME no consent and show the screen. Certification
	// needs the opposite bias - a read failure must not count as "confirmed gone," or a delete whose
	// DELETE and confirming SELECT both fail the same way still reports the grant revoked while the
	// row, and the bearer tokens it backs, survive.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$view = aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT id FROM %i WHERE wp_user_id = %d AND client_id = %s',
			$table,
			$user_id,
			$client_id
		)
	);

	return $view['ok'] && null === $view['value'];
}

/**
 * Delete every consent (grant) a single user holds, across every client.
 *
 * Used when a WordPress user is deleted (see aafm_oauth_cleanup_deleted_user() in
 * tokens.php): the user is gone, so every client they ever approved becomes an
 * orphaned grant, not just one. Unlike aafm_oauth_delete_consent(), this is not
 * scoped to a single client_id - it clears the user's whole consent history in
 * one query, on the same certify-against-a-fresh-read discipline as the
 * single-client version.
 *
 * Errors are suppressed around both the delete and the certifying read (restored immediately
 * after), the same discipline the read-only listings above already follow - a not-yet-installed
 * or otherwise unreadable consents table must not print a raw wpdb error block, which is what
 * happens uncorrected: this runs unconditionally on 'deleted_user', including in the PHPUnit
 * fixtures where the OAuth tables are never installed.
 *
 * @param int $user_id The WordPress user id whose consents are removed.
 * @return bool True when the user is confirmed to hold no consent rows after this call.
 */
function aafm_oauth_delete_all_user_consents( int $user_id ): bool {
	if ( $user_id <= 0 ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_consents';

	$suppressed = $wpdb->suppress_errors();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->delete( $table, array( 'wp_user_id' => $user_id ), array( '%d' ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$view = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT id FROM %i WHERE wp_user_id = %d', $table, $user_id ) );

	$wpdb->suppress_errors( $suppressed );

	return $view['ok'] && null === $view['value'];
}

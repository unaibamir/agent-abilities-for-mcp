<?php
/**
 * OAuth access and refresh tokens.
 *
 * Mints access/refresh token pairs and stores only their SHA-256 hashes - the
 * raw values are returned once and never persisted in clear. Refresh tokens
 * rotate on every use: redeeming a refresh token deactivates it and issues a
 * fresh pair whose refresh_parent_id links back to the consumed row.
 *
 * Replaying a consumed (inactive) refresh token triggers reuse detection: the
 * entire lineage - every row reachable up the parent links and down the child
 * links - is revoked, so a stolen-then-replayed token kills the live session.
 *
 * Every secret is matched by a DB lookup on an indexed SHA-256 hex column
 * (WHERE token_hash = %s), never by an in-PHP comparison of raw values.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Default access-token lifetime, in seconds. The live value is the
 * aafm_oauth_access_ttl option; this is only its fallback.
 */
if ( ! defined( 'AAFM_OAUTH_ACCESS_TTL' ) ) {
	define( 'AAFM_OAUTH_ACCESS_TTL', 3600 );
}

/**
 * Default refresh-token lifetime, in seconds (30 days). The live value is the
 * aafm_oauth_refresh_ttl option; this is only its fallback.
 */
if ( ! defined( 'AAFM_OAUTH_REFRESH_TTL' ) ) {
	define( 'AAFM_OAUTH_REFRESH_TTL', 2592000 );
}

/**
 * Hard cap on chain-revocation traversal hops, guarding against any pathological
 * loop in the parent/child links. It also bounds the maximum lineage length that
 * a single reuse-detection pass will revoke, not just the anti-infinite-loop guard.
 */
if ( ! defined( 'AAFM_OAUTH_CHAIN_MAX_HOPS' ) ) {
	define( 'AAFM_OAUTH_CHAIN_MAX_HOPS', 1000 );
}

/**
 * Run one transaction-control statement (START TRANSACTION, COMMIT, ROLLBACK, or SAVEPOINT) and
 * report whether it actually succeeded, using $wpdb->query()'s own return value.
 *
 * Both OAuth grant pipelines (aafm_oauth_rotate_refresh() below and
 * aafm_oauth_rest_token_authorization_code(), oauth/rest.php) used to fire these statements and
 * discard the result outright. $wpdb->query() returns false on failure and an integer (often 0,
 * since a transaction-control statement affects no rows) on success - a successful call must not
 * be compared against a falsy check like `! $wpdb->query(...)`, only against the literal `false`
 * that marks failure. A failed START TRANSACTION means nothing downstream is actually wrapped; a
 * failed COMMIT means the pipeline cannot tell whether what it just did persisted; a failed
 * ROLLBACK means the stated recovery ("the old row stays usable", "the chain was revoked") did
 * not happen. All three need the same one-line check, so it lives here once rather than being
 * reinvented at each site.
 *
 * Every production ROLLBACK call site discarded this return value outright,
 * so a rollback that itself failed (the recovery the surrounding comment promised - "the old row
 * stays usable", "the code stays redeemable" - not actually happening) went completely unobserved.
 * Every ROLLBACK call site now checks it and fires 'aafm_oauth_rollback_failed' when it is false,
 * so an operator can hook it rather than the failure vanishing silently.
 *
 * @param string $sql The literal transaction-control statement to run.
 * @return bool True when the statement itself succeeded.
 */
function aafm_oauth_txn( string $sql ): bool {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- transaction-control statements take no user input; every caller passes a fixed literal.
	return false !== $wpdb->query( $sql );
}

/**
 * Mint an access/refresh token pair and store only their hashes.
 *
 * Access token is prefixed `aafm_oat_`; the refresh token has no prefix. Both
 * raw values are returned to the caller once and never stored in clear - only
 * their SHA-256 hashes are persisted, alongside the binding context.
 *
 * @param array<string,mixed> $ctx {
 *     Token binding context.
 *
 *     @type string $client_id         The public client identifier.
 *     @type int    $wp_user_id        The authenticated WordPress user.
 *     @type string $resource          The resource indicator the token is scoped to.
 *     @type string $scope             The requested OAuth scope, persisted for audit/narrowing (may be '').
 *     @type int    $refresh_parent_id The id of the refresh row this pair rotated from (0 for a fresh mint).
 * }
 * @return array{access_token:string,refresh_token:string,expires_in:int}|\WP_Error The token pair,
 *         or a WP_Error when a lifetime row could not be read or the token row could not be persisted
 *         (so callers never hand out phantom tokens).
 */
function aafm_oauth_mint_tokens( array $ctx ) {
	// keep in sync with aafm_oauth_resolve_current_user()'s prefix (AAFM_OAUTH_ACCESS_TOKEN_PREFIX in validator.php, which loads after this file).
	$access_raw  = 'aafm_oat_' . bin2hex( random_bytes( 32 ) );
	$refresh_raw = bin2hex( random_bytes( 32 ) );

	$ttls = array(
		'aafm_oauth_access_ttl'  => (int) AAFM_OAUTH_ACCESS_TTL,
		'aafm_oauth_refresh_ttl' => (int) AAFM_OAUTH_REFRESH_TTL,
	);
	// An array or an object is not a stored lifetime, and is 0.
	$lifetime = static function ( $stored ): int {
		return is_array( $stored ) || is_object( $stored ) ? 0 : (int) $stored;
	};
	foreach ( $ttls as $option => $default ) {
		$raw             = get_option( $option, $default );
		$ttls[ $option ] = $lifetime( $raw );
		// A cache copy that disagrees with the row takes the shorter lifetime; an unreadable row
		// issues no token. The mint runs only from REST routes, after plugins_loaded; the
		// function_exists() checks keep a test that loads tokens.php alone working.
		$row = function_exists( 'aafm_policy_row_if_stale' ) ? aafm_policy_row_if_stale( $option ) : null;
		if ( null !== $row ) {
			if ( ! $row['ok'] ) {
				return new WP_Error( 'server_error', __( 'The access token could not be issued.', 'agent-abilities-for-mcp' ) );
			}
			$ttls[ $option ] = min( $ttls[ $option ], $row['found'] ? $lifetime( $row['value'] ) : $default );
		}
		if ( $raw !== $default ) {
			continue;
		}
		// The constant may be a failed read's default: a shorter stored lifetime wins, and an
		// unreadable row issues no token.
		$row = function_exists( 'aafm_policy_row' ) ? aafm_policy_row( $option ) : aafm_option_row( $option );
		if ( ! $row['ok'] ) {
			return new WP_Error( 'server_error', __( 'The access token could not be issued.', 'agent-abilities-for-mcp' ) );
		}
		if ( $row['found'] && $lifetime( $row['value'] ) < $ttls[ $option ] ) {
			$ttls[ $option ] = $lifetime( $row['value'] );
		}
	}
	$access_ttl  = $ttls['aafm_oauth_access_ttl'];
	$refresh_ttl = $ttls['aafm_oauth_refresh_ttl'];

	$now = time();

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$inserted = $wpdb->insert(
		$wpdb->prefix . 'aafm_oauth_access_tokens',
		array(
			'token_hash'         => hash( 'sha256', $access_raw ),
			'refresh_hash'       => hash( 'sha256', $refresh_raw ),
			'refresh_parent_id'  => isset( $ctx['refresh_parent_id'] ) ? (int) $ctx['refresh_parent_id'] : 0,
			'client_id'          => isset( $ctx['client_id'] ) ? (string) $ctx['client_id'] : '',
			'wp_user_id'         => isset( $ctx['wp_user_id'] ) ? (int) $ctx['wp_user_id'] : 0,
			'resource'           => isset( $ctx['resource'] ) ? (string) $ctx['resource'] : '',
			'scope'              => isset( $ctx['scope'] ) ? (string) $ctx['scope'] : '',
			'expires_at'         => gmdate( 'Y-m-d H:i:s', $now + $access_ttl ),
			'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', $now + $refresh_ttl ),
			'is_active'          => 1,
			'created_at'         => gmdate( 'Y-m-d H:i:s', $now ), // The column default is the server's local time.
		),
		array( '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
	);

	// A failed insert means there is no persisted token row - never return a token pair for it,
	// or the client gets a successful token response it can never use.
	if ( false === $inserted ) {
		return new WP_Error( 'server_error', __( 'The access token could not be issued.', 'agent-abilities-for-mcp' ) );
	}

	return array(
		'access_token'  => $access_raw,
		'refresh_token' => $refresh_raw,
		'expires_in'    => $access_ttl,
	);
}

/**
 * Validate an access token and return the user it belongs to.
 *
 * Delegates the token lookup to aafm_oauth_get_access_token_row() so the active/unexpired predicate
 * lives in exactly one place, then re-enforces client deactivation - matching the live request path
 * in validator.php. A token validates only when it is active, unexpired, AND its owning client has
 * not been deactivated; so disabling a compromised client invalidates its live access tokens here
 * too, not just on the REST path. A grant past its end date, or one whose state cannot be read,
 * does not validate either, matching the resolver's step 10b.
 *
 * WARNING: this does NOT perform the RFC 8707 audience binding that the live request path enforces
 * (aafm_oauth_resolve_current_user compares the token's resource against aafm_endpoint_url() before
 * resolving a user). It answers only "is this token active, unexpired, and its client still enabled",
 * so it MUST NEVER be used as a standalone authorization decision on the request path - a token
 * minted for a different audience would validate here. Use aafm_oauth_resolve_current_user() for any
 * real auth decision. This helper exists for token-lifecycle/introspection use (and tests) only.
 *
 * @param string $raw The raw access token presented by the client.
 * @return int|false The wp_user_id on success, or false when expired, inactive, deactivated, or unknown.
 */
function aafm_oauth_validate_access_token( string $raw ) {
	$row = aafm_oauth_get_access_token_row( $raw );
	if ( null === $row ) {
		return false;
	}

	// Re-enforce client deactivation: a token already in a client's hands keeps working unless its
	// owning client is re-checked, so a deactivated client's live tokens must stop validating.
	if ( aafm_oauth_client_is_deactivated( (string) ( $row['client_id'] ?? '' ) ) ) {
		return false;
	}

	// Same per-connection rule as the resolver: an expired or uncertifiable grant does not validate.
	if ( 'ok' !== aafm_oauth_grant_gate( (int) $row['wp_user_id'], (string) ( $row['client_id'] ?? '' ) ) ) {
		return false;
	}

	return (int) $row['wp_user_id'];
}

/**
 * Redeem a refresh token, rotating it for a fresh access/refresh pair.
 *
 * On a valid, active refresh token whose refresh_expires_at is in the future and
 * whose client_id matches: the old row is marked inactive and a new pair is
 * minted carrying the same wp_user_id/resource, with the new row's
 * refresh_parent_id chained to the old row's id.
 *
 * On replay of an already-consumed (inactive) refresh token, reuse detection
 * fires: the whole lineage is revoked (see aafm_oauth_revoke_chain()) and a
 * WP_Error is returned. Expired, unknown, or wrong-client tokens also return a
 * WP_Error without touching other rows.
 *
 * @param string $raw       The raw refresh token presented at the token endpoint.
 * @param string $client_id The client_id presented at the token endpoint.
 * @return array{access_token:string,refresh_token:string,expires_in:int}|\WP_Error
 */
function aafm_oauth_rotate_refresh( string $raw, string $client_id ) {
	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	$lookup = aafm_wpdb_row(
		$wpdb->prepare(
			'SELECT * FROM %i WHERE refresh_hash = %s',
			$table,
			hash( 'sha256', $raw )
		)
	);

	// A failed SELECT and a genuinely unknown token both used to read as $row === null,
	// reported to the client as "your refresh token is invalid" either way - telling a client
	// presenting a perfectly usable token that its grant was rejected when this pipeline could not
	// even look it up. aafm_oauth_rest_token_refresh() already maps any code other than
	// 'invalid_grant' to a 500 server_error, so returning that code here is enough to fix the
	// client-visible response.
	if ( ! $lookup['ok'] ) {
		return new WP_Error(
			'server_error',
			__( 'The refresh token could not be looked up.', 'agent-abilities-for-mcp' )
		);
	}

	$row = $lookup['value'];

	// Unknown refresh token: nothing to rotate, nothing to revoke.
	if ( ! is_array( $row ) ) {
		return new WP_Error(
			'invalid_grant',
			__( 'The refresh token is invalid.', 'agent-abilities-for-mcp' )
		);
	}

	// Reuse detection: a known refresh token that is already inactive means it
	// was consumed by an earlier rotation and is now being replayed. Treat the
	// replay as a compromise signal and revoke the entire lineage.
	if ( 0 === (int) $row['is_active'] ) {
		$chain_revoked = aafm_oauth_revoke_chain( (int) $row['id'] );

		// The request is denied either way - a replayed refresh token never rotates - but
		// the message must not claim the chain was revoked when aafm_oauth_revoke_chain() could
		// not certify that it was.
		return new WP_Error(
			'invalid_grant',
			$chain_revoked
				? __( 'The refresh token has already been used; the token chain has been revoked.', 'agent-abilities-for-mcp' )
				: __( 'The refresh token has already been used.', 'agent-abilities-for-mcp' )
		);
	}

	// Wrong client for an otherwise-valid token: reject without rotating.
	if ( (string) $row['client_id'] !== $client_id ) {
		return new WP_Error(
			'invalid_grant',
			__( 'The refresh token was issued to a different client.', 'agent-abilities-for-mcp' )
		);
	}

	// Deactivated client: refuse rotation so disabling a compromised client stops it from
	// rolling its tokens forward. is_active is otherwise only checked at authorize-time.
	$client_view = aafm_oauth_client_deactivation_view( $client_id );
	if ( $client_view['deactivated'] ) {
		// A failed read fails closed (denies), but that
		// is an operational fault, not a genuine "this client was disabled" finding - telling the
		// client the latter when it is really the former misreports the cause.
		// aafm_oauth_client_deactivation_view() answers both from the one read, replacing
		// the query-per-decision pair this site used to run.
		if ( ! $client_view['ok'] ) {
			return new WP_Error(
				'server_error',
				__( 'The client could not be checked.', 'agent-abilities-for-mcp' )
			);
		}
		return new WP_Error(
			'invalid_grant',
			__( 'The client is no longer active.', 'agent-abilities-for-mcp' )
		);
	}

	// The ID equals the one on the token (above), so this fails only when the client row carries another
	// spelling or could not be read. Neither says anything about the token.
	if ( ! aafm_oauth_client_id_is_exact( $client_id ) ) {
		return new WP_Error( 'server_error', __( 'The client could not be checked.', 'agent-abilities-for-mcp' ) );
	}

	// A grant past its end date cannot roll its tokens forward. A paused grant can: Resume must not need a new sign-in.
	$gate = aafm_oauth_grant_gate( (int) $row['wp_user_id'], $client_id );
	if ( 'unknown' === $gate ) {
		return new WP_Error( 'server_error', __( 'The connection could not be checked.', 'agent-abilities-for-mcp' ) );
	}
	if ( 'expired' === $gate ) {
		return new WP_Error( 'invalid_grant', __( 'This connection has expired. Approve it again to reconnect.', 'agent-abilities-for-mcp' ) );
	}
	if ( ! aafm_oauth_user_still_may_connect( (int) $row['wp_user_id'] ) ) {
		return new WP_Error( 'invalid_grant', __( 'This account can no longer connect apps.', 'agent-abilities-for-mcp' ) );
	}

	// A token minted for an address this endpoint no longer has (a permalink change, an http to
	// https move) would only mint another pair the bearer check refuses. Refuse it unconsumed; ending
	// the old tokens stays the owner's click.
	if ( ! aafm_oauth_resource_is_this_endpoint( (string) $row['resource'] ) ) {
		return new WP_Error(
			'invalid_grant',
			__( 'The refresh token was issued for an address this site no longer uses. Add the connector again with the current address.', 'agent-abilities-for-mcp' )
		);
	}

	// Expired refresh token: reject without rotating. The PHP string compare is
	// safe because 'Y-m-d H:i:s' is a fixed-width, zero-padded, lexicographically
	// ordered datetime format.
	if ( gmdate( 'Y-m-d H:i:s', time() ) >= (string) $row['refresh_expires_at'] ) {
		return new WP_Error(
			'invalid_grant',
			__( 'The refresh token has expired.', 'agent-abilities-for-mcp' )
		);
	}

	// Consume the old refresh row and mint the successor as one atomic unit.
	//
	// Wrap both in a transaction so a crash between consume and mint can't leave
	// the row consumed without a persisted successor (which would lock the user
	// out). This relies on the access-tokens table being InnoDB: get_charset_collate()
	// sets only charset/collation, so the engine is pinned separately - the CREATE
	// declares ENGINE=InnoDB and aafm_oauth_enforce_lifecycle_engine() (schema.php)
	// converts a pre-existing MyISAM table and warns if it cannot. On a non-transactional
	// engine START/ROLLBACK is a no-op and the atomicity below would be lost.
	// KNOWN BOUND, and the sentence that used to sit here claimed the opposite. It said the WP
	// test harness wraps each test in its own transaction so this nested START/COMMIT is
	// "effectively a no-op there". It is not. MySQL and MariaDB have no nested transactions:
	// issuing START TRANSACTION while one is open IMPLICITLY COMMITS the open one
	// (dev.mysql.com/doc/refman/8.4/en/commit.html, "Statements That Cause an Implicit Commit").
	// So under the harness this commits the harness's wrapper, and in production it would commit
	// any transaction another component happens to be holding on the shared $wpdb connection,
	// leaving that component's later ROLLBACK with nothing to undo.
	//
	// Not fixed here on purpose. A correct fix needs to know whether a transaction is already
	// open, and neither MySQL nor $wpdb exposes that portably, so it would mean this plugin
	// growing its own transaction-nesting manager on top of a platform that deliberately has
	// none. That is the reimplementing-platform-mechanics habit the delegation audit exists to
	// stop, and the trigger needs another component to hold an open transaction across a REST
	// dispatch. Stating the bound is the honest half; building the manager is not this
	// release's change to make.
	// If the transaction itself never started, nothing below is actually wrapped - refuse
	// the rotation rather than run the consume+mint pair unprotected.
	if ( ! aafm_oauth_txn( 'START TRANSACTION' ) ) {
		return aafm_generic_error();
	}

	// Single-winner gate: deactivate the row only while it is still active. Under
	// a concurrent race two presentations of the same refresh token both reach
	// here, but exactly one UPDATE flips is_active 1 -> 0 and affects a row; the
	// loser affects none. $wpdb->update() returns the affected-row count (or false
	// on error). Anything other than exactly one consumed row means we did not win
	// the race (or the query failed) - roll back and reject without minting.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$consumed = $wpdb->update(
		$table,
		array( 'is_active' => 0 ),
		array(
			'id'        => (int) $row['id'],
			'is_active' => 1,
		),
		array( '%d' ),
		array( '%d', '%d' )
	);

	if ( 1 !== $consumed ) {
		// A failed ROLLBACK does not change this response - the token is being rejected either
		// way - but it does mean the row may still be locked/consumed against a connection that
		// never actually released it; there is nothing further this function can do about that,
		// since it cannot force a rollback to succeed. Fire an action so that failure is
		// never silent, rather than discarding the return value outright.
		if ( ! aafm_oauth_txn( 'ROLLBACK' ) ) {
			do_action( 'aafm_oauth_rollback_failed', 'rotate_refresh_consume', (int) $row['id'] );
		}

		// $wpdb->update() returns false on a genuine query failure and an integer (0 when the
		// single-winner gate lost the race, because the token was already consumed by a concurrent
		// request) on success - both used to collapse into the same invalid_grant response. Losing
		// the race is a real grant-validity answer; the query itself failing is this pipeline's own
		// fault and must not be told to the client as "your token is invalid".
		if ( false === $consumed ) {
			return new WP_Error(
				'server_error',
				__( 'The refresh token could not be consumed.', 'agent-abilities-for-mcp' )
			);
		}

		return new WP_Error(
			'invalid_grant',
			__( 'The refresh token is invalid.', 'agent-abilities-for-mcp' )
		);
	}

	$new = aafm_oauth_mint_tokens(
		array(
			'client_id'         => (string) $row['client_id'],
			'wp_user_id'        => (int) $row['wp_user_id'],
			'resource'          => (string) $row['resource'],
			// Carry the original grant's scope forward so a rotated token never silently widens.
			'scope'             => isset( $row['scope'] ) ? (string) $row['scope'] : '',
			'refresh_parent_id' => (int) $row['id'],
		)
	);

	// If the new pair did not persist, roll back the rotation so the old refresh row stays
	// usable rather than committing a consumed parent with no child.
	if ( is_wp_error( $new ) ) {
		// Fire an action on a failed rollback rather than discarding the return value -
		// the stated recovery ("the old refresh row stays usable") is not established otherwise.
		if ( ! aafm_oauth_txn( 'ROLLBACK' ) ) {
			do_action( 'aafm_oauth_rollback_failed', 'rotate_refresh_mint', (int) $row['id'] );
		}
		return $new;
	}

	// A failed COMMIT means this pipeline cannot tell whether the consumption and the new
	// pair actually persisted together. Reporting the minted tokens anyway would risk handing the
	// caller a refresh token whose own row never committed - refuse instead of claiming success
	// for a write this function cannot confirm landed.
	if ( ! aafm_oauth_txn( 'COMMIT' ) ) {
		return aafm_generic_error();
	}

	return $new;
}

/**
 * The app a refresh token was issued to, used up or not. For the log only.
 *
 * @param string $raw The raw refresh token.
 * @return string Client ID, or '' when no stored token matches or the read failed.
 */
function aafm_oauth_refresh_token_client( string $raw ): string {
	global $wpdb;
	return (string) aafm_wpdb_scalar( $wpdb->prepare( 'SELECT client_id FROM %i WHERE refresh_hash = %s', $wpdb->prefix . 'aafm_oauth_access_tokens', hash( 'sha256', $raw ) ) )['value'];
}

/**
 * Revoke an access or refresh token (RFC 7009 style).
 *
 * Accepts either an access token (prefixed `aafm_oat_`) or a refresh token (no
 * prefix). The value is hashed and matched against token_hash OR refresh_hash;
 * the matching row is marked inactive.
 *
 * This used to discard $wpdb->query()'s own return value and derive success
 * purely from $wpdb->rows_affected - a genuine query failure and "no matching active token"
 * (an unknown token, an already-revoked one, or an expired one that some other path already
 * deactivated) both left rows_affected at 0, and the REST caller reported the identical 200
 * either way. RFC 7009 requires concealing whether a TOKEN is valid, never whether the SERVER
 * could complete the request - so this now returns null on a genuine query failure, distinct
 * from false ("ran fine, matched nothing").
 *
 * @param string $raw The raw token presented for revocation.
 * @return bool|null True when a row was found and revoked, false when the query ran but matched
 *                    nothing, null when the query itself failed and revocation cannot be
 *                    confirmed either way.
 */
function aafm_oauth_revoke_token( string $raw ): ?bool {
	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';
	$hash  = hash( 'sha256', $raw );

	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$result = $wpdb->query(
		$wpdb->prepare(
			'UPDATE %i
			 SET is_active = 0
			 WHERE ( token_hash = %s OR refresh_hash = %s )
			   AND is_active = 1',
			$table,
			$hash,
			$hash
		)
	);
	$wpdb->suppress_errors( $suppressed );

	if ( false === $result ) {
		return null;
	}

	return (int) $wpdb->rows_affected > 0;
}

/**
 * Revoke every active token issued to a client (admin "Revoke client" action).
 *
 * Deactivates all of the client's still-active access/refresh rows in one prepared
 * UPDATE, so a deactivated client's already-issued sessions stop validating at once.
 *
 * @param string $client_id The public client identifier.
 * @return int Number of token rows deactivated, or -1 when the query itself failed and the
 *              count cannot be trusted - a caller must not read -1 as "nothing to revoke".
 */
function aafm_oauth_revoke_client_tokens( string $client_id ): int {
	if ( '' === $client_id ) {
		return 0;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$result = $wpdb->query(
		$wpdb->prepare(
			'UPDATE %i SET is_active = 0 WHERE client_id = %s AND is_active = 1',
			$table,
			$client_id
		)
	);
	$wpdb->suppress_errors( $suppressed );

	return false === $result ? -1 : (int) $wpdb->rows_affected;
}

/**
 * Revoke every active token a single user holds for one client (admin "Revoke grant").
 *
 * Scoped to that user+client pair, so other users' sessions with the same client and
 * the user's sessions with other clients are untouched.
 *
 * @param int    $user_id   The WordPress user id whose tokens are revoked.
 * @param string $client_id The client the tokens belong to.
 * @return int Number of token rows deactivated, or -1 when the query itself failed and the
 *              count cannot be trusted - a caller must not read -1 as "nothing to revoke".
 */
function aafm_oauth_revoke_user_client_tokens( int $user_id, string $client_id ): int {
	if ( $user_id <= 0 || '' === $client_id ) {
		return 0;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$result = $wpdb->query(
		$wpdb->prepare(
			'UPDATE %i SET is_active = 0 WHERE wp_user_id = %d AND client_id = %s AND is_active = 1',
			$table,
			$user_id,
			$client_id
		)
	);
	$wpdb->suppress_errors( $suppressed );

	return false === $result ? -1 : (int) $wpdb->rows_affected;
}

/**
 * Whether a client still has any active token row, regardless of expiry.
 *
 * Used by the admin "Revoke client" handler to certify a full revocation against the tokens
 * table directly, rather than trusting aafm_oauth_revoke_client_tokens()'s own affected-row
 * count: a real SQL failure and "nothing left to revoke" both leave that count at zero,
 * so the count alone cannot tell the handler whether the client is actually
 * clear. Deliberately ignores expires_at - a still-flagged-active row is what a caller
 * elsewhere would treat as live, so it is what this check treats as live too.
 *
 * The count read goes through aafm_wpdb_scalar() rather than a bare get_var():
 * a get_var() read that itself failed used to cast straight to `(int) null > 0 === false`
 * - a database this function cannot read reported the exact same "no active tokens" answer as a
 * database it genuinely found none in. This function has exactly one caller shape (a revoke
 * handler certifying full revocation), so the correct bias for that failure is the opposite one:
 * a read that could not run must count as "still has active tokens," or a revoke whose UPDATE and
 * confirming COUNT both fail the same way still reports success while a live bearer token survives.
 *
 * @param string $client_id The public client identifier.
 * @return bool True when the client is confirmed to have at least one active token, OR when the
 *              confirming read itself failed and cannot rule that out.
 */
function aafm_oauth_client_has_active_tokens( string $client_id ): bool {
	if ( '' === $client_id ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$count = aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE client_id = %s AND is_active = 1',
			$table,
			$client_id
		)
	);

	return ! $count['ok'] || (int) $count['value'] > 0;
}

/**
 * Whether a single user still has any active token row for one client, regardless of expiry.
 *
 * Same purpose as aafm_oauth_client_has_active_tokens(), scoped to the admin "Revoke grant"
 * action, including the same fail-closed bias on a read failure (see that function's docblock).
 *
 * @param int    $user_id   The WordPress user id.
 * @param string $client_id The public client identifier.
 * @return bool True when the pair is confirmed to have at least one active token, OR when the
 *              confirming read itself failed and cannot rule that out.
 */
function aafm_oauth_user_client_has_active_tokens( int $user_id, string $client_id ): bool {
	if ( $user_id <= 0 || '' === $client_id ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$count = aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE wp_user_id = %d AND client_id = %s AND is_active = 1',
			$table,
			$user_id,
			$client_id
		)
	);

	return ! $count['ok'] || (int) $count['value'] > 0;
}

/**
 * Revoke an entire refresh-token lineage, given any one row id in it.
 *
 * Each rotation links child.refresh_parent_id = parent.id, so the lineage is a simple chain.
 * From the seed row we walk UP the parent links to the root (read-only), then walk DOWN from
 * there, deactivating every row BEFORE reading its children. After this runs, no token anywhere
 * in the lineage validates - which is the whole point of reuse detection.
 *
 * Three prior shapes of this
 * function - a one-shot walk, a one-shot walk plus a single post-UPDATE re-check, and a DOWN
 * walk repeated until a pass converges - were each verified by execution against a real
 * concurrent rotation and each still left a window open. All three collected ids first and only
 * deactivated them in one final UPDATE at the end; convergence was declared before anything was
 * actually deactivated, so a successor minted after the last stable read was invisible no matter
 * how many times the read was repeated. This is structural, not a missing case,
 * and no amount of re-reading closes it - only deactivating each node before moving past it does.
 *
 * The DOWN walk below deactivates a node with an UNCONDITIONAL `UPDATE ... WHERE id = %d` -
 * deliberately NOT `AND is_active = 1` - before it ever reads that node's children. Skipping an
 * already-inactive row as an "optimization" would reopen exactly the hole this fix exists to
 * close: an already-consumed row can still be the parent a concurrent rotation is, right now,
 * mid-transaction, about to mint a child for. Against a per-node deactivation there are only two
 * outcomes, and both are safe:
 *
 * - This UPDATE commits first: aafm_oauth_rotate_refresh()'s minting gate
 *   (`UPDATE ... WHERE id = %d AND is_active = 1`, run inside its own transaction) then matches
 *   zero rows, that rotation rolls back, and no successor is ever minted.
 * - A rotation is already mid-transaction and holds the row's lock: this UPDATE blocks on that
 *   lock until the rotation commits (INSERTing its successor row) or rolls back. Either way, by
 *   the time this UPDATE proceeds the outcome is already durably decided, and the very next
 *   statement - the SELECT for this node's children - runs after that, so a committed successor
 *   is always visible to it.
 *
 * The InnoDB row lock taken by an ordinary UPDATE is what does the synchronization; no explicit
 * lock or bounded retry is needed. This depends on the access-tokens table actually being InnoDB
 * (aafm_oauth_enforce_lifecycle_engine() in schema.php pins and converts it) and on
 * aafm_oauth_rotate_refresh()'s consume-then-mint pair staying inside one transaction, which it
 * already refuses to proceed without (see its own comment).
 *
 * A read or write that itself fails (not merely "found nothing") stops the walk at that point,
 * the same way reaching a genuine boundary does, but does not silently mask the incompleteness:
 * every node already deactivated stays deactivated - partial revocation is strictly safer than
 * none, and is now the natural result of deactivating as the walk goes rather than a special
 * case bolted onto a collect-then-deactivate design.
 *
 * @param int $seed_id Any row id belonging to the lineage to revoke.
 * @return bool True when the UP walk and the DOWN walk both completed within
 *              AAFM_OAUTH_CHAIN_MAX_HOPS with no query failure. False when any of that is not the
 *              case - some rows in the lineage may remain active and the caller must not report
 *              the chain as fully revoked.
 */
function aafm_oauth_revoke_chain( int $seed_id ): bool {
	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	$ids = array( $seed_id );

	// A cap hit means the lineage (or the concurrent-rotation churn encountered while walking
	// it) was longer than AAFM_OAUTH_CHAIN_MAX_HOPS allows - surface that rather than silently
	// truncating the revocation, so an operator can investigate (and the cap can be raised).
	$cap_hit = false;

	// A read or write that itself failed (not merely "found nothing" / "matched no row") stops
	// the walk early, the same way reaching a genuine boundary does, but the run as a whole is
	// no longer certified complete.
	$read_failed = false;

	// Walk UP: follow refresh_parent_id toward the root, read-only. refresh_parent_id is set
	// once at mint time and never changes afterward - only is_active does - so this snapshot
	// read is safe to run ahead of the DOWN walk's deactivations below.
	$cursor = $seed_id;
	for ( $hop = 0; $hop < AAFM_OAUTH_CHAIN_MAX_HOPS; $hop++ ) {
		$parent = aafm_wpdb_scalar(
			$wpdb->prepare(
				'SELECT refresh_parent_id FROM %i WHERE id = %d',
				$table,
				$cursor
			)
		);

		if ( ! $parent['ok'] ) {
			$read_failed = true;
			break;
		}

		$parent_id = null === $parent['value'] ? 0 : (int) $parent['value'];
		if ( $parent_id <= 0 || in_array( $parent_id, $ids, true ) ) {
			break;
		}

		$ids[]  = $parent_id;
		$cursor = $parent_id;

		// Reached the last allowed hop with the chain still extending upward.
		if ( AAFM_OAUTH_CHAIN_MAX_HOPS - 1 === $hop ) {
			$cap_hit = true;
		}
	}

	// Walk DOWN from every id the UP walk reached - even a partial set, if the UP walk stopped
	// early on a read failure or the hop cap, since deactivating whatever is already known is
	// strictly safer than deactivating nothing. Each node is deactivated FIRST, then its
	// children are read (see this function's own docblock for why the order is load-bearing).
	// The schema has no UNIQUE constraint on refresh_parent_id (schema.php), so a manually
	// edited or otherwise corrupted row could in principle branch; a queue, not a single-child
	// assumption, revokes every branch it finds.
	$seen  = array_fill_keys( $ids, true );
	$queue = $ids;
	$hops  = 0;

	while ( ! empty( $queue ) ) {
		if ( $hops >= AAFM_OAUTH_CHAIN_MAX_HOPS ) {
			$cap_hit = true;
			break;
		}
		++$hops;
		$current = array_shift( $queue );

		// Unconditional on purpose - see the docblock's "UNCONDITIONAL" paragraph above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deactivated = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET is_active = 0 WHERE id = %d', $table, $current )
		);

		if ( false === $deactivated ) {
			$read_failed = true;
			break;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->query(
			$wpdb->prepare( 'SELECT id FROM %i WHERE refresh_parent_id = %d', $table, $current )
		);

		if ( false === $result ) {
			$read_failed = true;
			break;
		}

		$child_ids = wp_list_pluck( (array) $wpdb->last_result, 'id' );

		foreach ( $child_ids as $child_id ) {
			$child_id = (int) $child_id;
			if ( $child_id > 0 && ! isset( $seen[ $child_id ] ) ) {
				$seen[ $child_id ] = true;
				$ids[]             = $child_id;
				$queue[]           = $child_id;
			}
		}
	}

	// A cap hit means the traversal could not be certified complete - either the lineage is longer
	// than AAFM_OAUTH_CHAIN_MAX_HOPS, or concurrent rotations kept extending it - and the remainder
	// may stay active. Fire an action so this is never silent: an operator can hook it to log,
	// alert, or schedule a follow-up sweep, or raise the cap. The seed id and the number of rows
	// found so far are passed so the handler can investigate.
	if ( $cap_hit ) {
		do_action( 'aafm_oauth_chain_revocation_capped', $seed_id, count( $ids ) );
	}

	if ( $read_failed ) {
		// Surface the incomplete traversal the same way a cap hit is surfaced, under its own
		// action name so a handler can tell the two apart.
		do_action( 'aafm_oauth_chain_revocation_failed', $seed_id, count( $ids ) );
	}

	return ! $cap_hit && ! $read_failed;
}

/**
 * Revoke every active token a single user holds, across every client.
 *
 * Used when a WordPress user is deleted (see aafm_oauth_cleanup_deleted_user() below).
 * Same purpose as aafm_oauth_revoke_user_client_tokens(), scoped to the whole user
 * rather than one client pair.
 *
 * Errors are suppressed around the query (restored immediately after) so a not-yet-installed
 * or otherwise unreadable table never prints a raw wpdb error block - the same discipline
 * aafm_oauth_delete_all_user_consents() and the read-only listings in clients.php already
 * follow. The return value distinguishes a failed query from a clean no-op: $wpdb->rows_affected
 * is not read when the query itself returned false, because a real SQL failure and "nothing to
 * revoke" both leave that count at zero (the same shape aafm_oauth_deactivate_client() and
 * aafm_oauth_delete_consent() already guard against with a certifying re-read).
 *
 * @param int $user_id The WordPress user id whose tokens are revoked.
 * @return int Number of token rows deactivated, or -1 when the query itself failed and the
 *              count cannot be trusted - a caller must not read -1 as "nothing to revoke".
 */
function aafm_oauth_revoke_user_tokens( int $user_id ): int {
	if ( $user_id <= 0 ) {
		return 0;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$result = $wpdb->query(
		$wpdb->prepare(
			'UPDATE %i SET is_active = 0 WHERE wp_user_id = %d AND is_active = 1',
			$table,
			$user_id
		)
	);
	$wpdb->suppress_errors( $suppressed );

	return false === $result ? -1 : (int) $wpdb->rows_affected;
}

/**
 * Whether a single user still has any active token row, for any client.
 *
 * Same fail-closed certification bias as aafm_oauth_user_client_has_active_tokens(),
 * scoped to the whole user. Used to certify aafm_oauth_revoke_user_tokens().
 *
 * @param int $user_id The WordPress user id.
 * @return bool True when the user is confirmed to have at least one active token, OR when
 *              the confirming read itself failed and cannot rule that out.
 */
function aafm_oauth_user_has_active_tokens( int $user_id ): bool {
	if ( $user_id <= 0 ) {
		return false;
	}

	global $wpdb;
	$table = $wpdb->prefix . 'aafm_oauth_access_tokens';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$count = aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT COUNT(*) FROM %i WHERE wp_user_id = %d AND is_active = 1',
			$table,
			$user_id
		)
	);

	return ! $count['ok'] || (int) $count['value'] > 0;
}

/**
 * Every audience bearer validation can accept on this site, so the old-address check below agrees
 * with it exactly.
 *
 * Validation (validator.php) compares a token's stored resource with aafm_endpoint_url() using
 * hash_equals(), on the REST request. That URL is built from the home address, and core upgrades it
 * to https when the request itself is https. So a REST request accepts the endpoint in the home
 * address's own scheme and, for an http home, the https form too; nothing else. The URL computed
 * on this screen cannot stand in for it: in wp-admin, FORCE_SSL_ADMIN or an https admin page makes
 * core return the https form even when REST requests over http expect http.
 *
 * @return list<string> Exact endpoint URLs.
 */
function aafm_oauth_accepted_audiences(): array {
	$endpoint = aafm_endpoint_url();
	$home     = wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME );
	return array_values( array_unique( array( set_url_scheme( $endpoint, 'https' ), set_url_scheme( $endpoint, 'http' === $home ? 'http' : 'https' ) ) ) );
}

/**
 * Whether bearer validation can accept a token minted for this resource: the same hash_equals()
 * comparison validator.php makes, against every audience aafm_oauth_accepted_audiences() names.
 * Byte for byte, so a case or trailing-space variant is not accepted, as it is not in validation.
 *
 * @param string $resource_url Stored token resource.
 * @return bool
 */
function aafm_oauth_audience_accepted( string $resource_url ): bool {
	foreach ( aafm_oauth_accepted_audiences() as $audience ) {
		if ( hash_equals( $audience, $resource_url ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Ids of the active token rows bearer validation would reject for their audience: tokens minted
 * for an old address of this site. Null when the read failed.
 *
 * @return list<int>|null
 */
function aafm_oauth_stale_token_ids(): ?array {
	global $wpdb;
	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$view = aafm_wpdb_results( $wpdb->prepare( 'SELECT id, resource FROM %i WHERE is_active = 1', $wpdb->prefix . 'aafm_oauth_access_tokens' ) );
	$wpdb->suppress_errors( $suppressed );
	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return null;
	}
	$ids = array();
	foreach ( $view['value'] as $row ) {
		if ( ! aafm_oauth_audience_accepted( (string) $row['resource'] ) ) {
			$ids[] = (int) $row['id'];
		}
	}
	return $ids;
}

/**
 * Count active token rows minted for an old address of this site: rows bearer validation rejects
 * for their audience (aafm_oauth_audience_accepted()), so they can never authenticate again.
 *
 * Display only: a failed read counts as 0.
 *
 * @return int
 */
function aafm_oauth_stale_token_count(): int {
	global $wpdb;
	// One row per distinct audience, grouped on its bytes so a case or trailing-space variant of an
	// accepted address stays its own group, as aafm_oauth_audience_accepted() compares it.
	$suppressed = $wpdb->suppress_errors();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$view = aafm_wpdb_results( $wpdb->prepare( 'SELECT CAST(resource AS BINARY) AS audience, COUNT(*) AS n FROM %i WHERE is_active = 1 GROUP BY CAST(resource AS BINARY)', $wpdb->prefix . 'aafm_oauth_access_tokens' ) );
	$wpdb->suppress_errors( $suppressed );
	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return 0;
	}
	$count = 0;
	foreach ( $view['value'] as $row ) {
		if ( ! aafm_oauth_audience_accepted( (string) $row['audience'] ) ) {
			$count += (int) $row['n'];
		}
	}
	return $count;
}

/**
 * Deactivate every active token row minted for an old address (the rows
 * aafm_oauth_stale_token_count() counts). Tokens validation accepts and consent rows are never
 * touched, so a person who approved an app keeps the approval and only reconnects.
 *
 * @return int Rows deactivated, or -1 when a read or an update failed or a checked recount still
 *             finds a stale active row. A caller must not read -1 as "nothing to deactivate".
 */
function aafm_oauth_revoke_stale_tokens(): int {
	global $wpdb;
	$ids = aafm_oauth_stale_token_ids();
	if ( null === $ids ) {
		return -1;
	}
	$changed = 0;
	foreach ( array_chunk( $ids, 500 ) as $chunk ) {
		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %d placeholder per id, all bound here.
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_active = 0 WHERE is_active = 1 AND id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'aafm_oauth_access_tokens' ), $chunk ) ) );
		$wpdb->suppress_errors( $suppressed );
		if ( false === $result ) {
			return -1;
		}
		$changed += (int) $wpdb->rows_affected;
	}
	$left = aafm_oauth_stale_token_ids();
	return null === $left || array() !== $left ? -1 : $changed;
}

/**
 * Clean up a deleted WordPress user's OAuth grants: consents, tokens and codes.
 *
 * Hooked on 'deleted_user' rather than 'delete_user': it fires only once WordPress has
 * finished acting on the deletion, never pre-emptively for one a later step in the same
 * request might still abort. Both wp_delete_user() and the network-wide wpmu_delete_user()
 * fire it with the same ( $id, $reassign, $user ) signature at the very end (verified by
 * reading wp-admin/includes/user.php and wp-admin/includes/ms.php), so one hook covers
 * single-site deletion and a full network deletion alike.
 *
 * On a multisite subsite, wp_delete_user() does NOT delete the account - core's own
 * docblock says so - it calls remove_user_from_blog() for the current site instead, then
 * still fires 'deleted_user' regardless. So on that path this cleanup runs for a user whose
 * network account survives, wp_user_id still resolves to a real WP_User with ID > 0. That
 * is deliberately fine, not a bug: the action fired specifically because the user's
 * membership on THIS site just ended, so a grant recorded in THIS site's OAuth tables is
 * exactly as reasonable to clear as it is for the true-deletion case.
 *
 * Deliberately does NOT separately hook 'remove_user_from_blog': that fires on a plain
 * "Remove" from a subsite's Users list, which calls remove_user_from_blog() directly
 * without going through wp_delete_user(), so 'deleted_user' never fires for it and this
 * cleanup never runs for it either. Left alone on purpose: the account stays fully live,
 * capability checks already read live state per request and deny the moment the role on
 * this site is gone (verified in the 1.7.4 security assessment, S4), and clearing the
 * grant here would mean a later re-add to the site loses a connection that a plain
 * membership toggle should arguably preserve.
 *
 * Scoped to the current site's own tables (the $wpdb->prefix in effect when the hook fires),
 * the same scope every other function in this file uses. On wpmu_delete_user() this only
 * reaches the tables of whichever site is the current blog at the moment the network admin
 * request runs - not every site in the network the user may separately have connected on.
 * Sweeping every site would need a switch_to_blog() loop this plugin has no other precedent
 * for, and a grant left on another site is exactly as inert as the general case this finding
 * already established (a deleted user's id never resolves to a logged-in identity again), so
 * it is left as a known, named gap rather than an unannounced one.
 *
 * A failed cleanup is logged through the existing OAuth audit trail and never blocks, aborts
 * or reports an error back into the user-deletion request: deleting a user is a core operation
 * this plugin has no standing to veto, and the fail-safe reasoning above means a leftover row
 * is a hygiene issue, not a live credential.
 *
 * @param int $user_id The id of the WordPress user that was just deleted.
 * @return void
 */
function aafm_oauth_cleanup_deleted_user( int $user_id ): void {
	if ( $user_id <= 0 ) {
		return;
	}

	$consents_gone  = aafm_oauth_delete_all_user_consents( $user_id );
	$tokens_revoked = aafm_oauth_revoke_user_tokens( $user_id );
	$codes_revoked  = aafm_oauth_revoke_user_codes( $user_id );

	// The -1 sentinel from a failed revoke query is checked directly, rather than trusted to
	// surface only through the certifying reads below: those still catch it in the common case
	// where every OAuth table shares the same fate, but a table-by-table failure (the tokens
	// table gone while consents and codes are fine, say) would otherwise revoke nothing while
	// reporting the write as clean, the same silent-failure shape aafm_oauth_delete_all_user_consents()
	// closes with its own certifying read.
	$clean = $consents_gone
		&& $tokens_revoked >= 0
		&& $codes_revoked >= 0
		&& ! aafm_oauth_user_has_active_tokens( $user_id )
		&& ! aafm_oauth_user_has_pending_codes( $user_id );

	if ( ! $clean && function_exists( 'aafm_oauth_log_event' ) ) {
		aafm_oauth_log_event( 'revoke', 'error', array( 'user_id' => $user_id ) );
	}
}

<?php
/**
 * Apps that identify themselves with the web address of a document (OAuth Client ID Metadata
 * Documents, CIMD).
 *
 * The client_id is an https address. The document there names the app and its redirect addresses.
 * It is fetched only for a signed-in user who may connect apps, checked, and kept for ten minutes.
 * Nothing is stored in the client table before that user approves. The ID is public and any program
 * can send it, so an earlier approval never skips the approval page.
 *
 * The plugin ships the public documents of a few well-known apps. A copy is used only when no
 * document arrives from the app's own server, never in place of one that arrives and breaks a rule.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

// The apps whose document ships with the plugin: client ID => file in cimd-documents/. Every other
// valid ID works the same way, without a copy. bin/check-cimd-copies.sh compares them with the live ones.
const AAFM_OAUTH_CIMD_KNOWN_IDS = array(
	'https://claude.ai/oauth/mcp-oauth-client-metadata'   => 'claude.json',
	'https://claude.ai/oauth/claude-code-client-metadata' => 'claude-code.json',
	'https://chatgpt.com/oauth/client.json'               => 'chatgpt.json',
	'https://chatgpt.com/oauth/codex/client.json'         => 'codex.json',
	'https://vscode.dev/oauth/client-metadata.json'       => 'vscode.json',
	'https://github.com/copilot/cli/client-metadata.json' => 'copilot-cli.json',
	'https://antigravity.google/oauth/client-metadata.json' => 'antigravity.json',
	'https://goose-docs.ai/oauth/client-metadata.json'    => 'goose.json',
	'https://zed.dev/oauth/client-metadata.json'          => 'zed.json',
);

// A small public list. WordPress contacts this host already, so no new company sees the site.
const AAFM_OAUTH_CIMD_CHECK_URL = 'https://api.wordpress.org/core/stable-check/1.0/';

/**
 * Whether apps may identify themselves with a web address. On without a stored row; off when the row
 * cannot be read. Off stops new approvals only.
 *
 * @return bool
 */
function aafm_oauth_cimd_enabled(): bool {
	return aafm_oauth_option_is_on( 'aafm_oauth_cimd_enabled', '1' );
}

/**
 * The last result of aafm_oauth_cimd_run_check(), from the database row: an old cache copy must not
 * decide what apps are told.
 *
 * @return array{ok:bool,checked:int,cause:string}|null Null when there is none or it cannot be read.
 */
function aafm_oauth_cimd_health(): ?array {
	$health = aafm_option_row( 'aafm_oauth_cimd_health' )['value'];
	return is_array( $health ) && is_bool( $health['ok'] ?? null ) && is_int( $health['checked'] ?? null ) && is_string( $health['cause'] ?? null ) ? $health : null;
}

/**
 * Whether the discovery document tells apps that they can use a web address. A pass does not run
 * out, so a site without WP-Cron keeps telling them.
 *
 * @return bool
 */
function aafm_oauth_cimd_advertised(): bool {
	return aafm_oauth_enabled() && aafm_oauth_cimd_enabled() && true === ( aafm_oauth_cimd_health()['ok'] ?? false );
}

/**
 * Find out whether this site reaches outside addresses, and store the answer. Does nothing while
 * OAuth or the switch is off. Never call it while answering an app.
 *
 * @return bool True when the check passed and the result is stored.
 */
function aafm_oauth_cimd_run_check(): bool {
	if ( ! aafm_oauth_enabled() || ! aafm_oauth_cimd_enabled() ) {
		return false;
	}
	// A site with WP_HTTP_BLOCK_EXTERNAL often lets WordPress.org and a few other hosts through, and the
	// apps' own servers stay blocked. So ask WordPress first about a reserved name that nobody has a
	// reason to allow; that sends nothing.
	$cause = aafm_oauth_cimd_site_blocks( 'https://app.invalid/' ) ? 'blocked_by_site' : '';
	if ( '' === $cause ) {
		$body  = aafm_oauth_cimd_fetch( AAFM_OAUTH_CIMD_CHECK_URL, 64 * KB_IN_BYTES );
		$cause = is_wp_error( $body ) ? (string) ( $body->get_error_data()['cause'] ?? 'connect' ) : '';
	}
	$health = array(
		'ok'      => '' === $cause,
		'checked' => time(),
		'cause'   => $cause,
	);
	if ( ! aafm_update_option_verified( 'aafm_oauth_cimd_health', $health ) ) {
		aafm_log_ability_persist_failure( 'aafm_oauth_cimd_health', __( 'The result of the check for outside addresses', 'agent-abilities-for-mcp' ) );
		return false;
	}
	return $health['ok'];
}

/**
 * Store the starting value of the switch, once: on, or off when the owner had closed registration.
 *
 * It waits for aafm_oauth_dcr_adopt_on_by_default(), which turns on a registration switch that was
 * only off by an old default. An off that is still there afterwards was the owner's own choice. The
 * two markers have the same reason as there: a marker that cannot be saved must not make this run
 * again over a later choice. A row that cannot be read changes nothing; the next request tries again.
 *
 * Runs on plugins_loaded at priority 2, before helpers.php is loaded.
 *
 * @return void
 */
function aafm_oauth_cimd_adopt_default(): void {
	$rows = array();
	foreach ( array( 'aafm_oauth_cimd_default_migrated', 'aafm_oauth_cimd_default_touched', 'aafm_oauth_dcr_default_on_migrated', 'aafm_oauth_dcr_default_on_touched', 'aafm_oauth_dcr_enabled', 'aafm_oauth_cimd_enabled' ) as $option ) {
		$rows[ $option ] = aafm_read_option_views( $option );
		if ( $rows[ $option ]['db_error'] ) {
			return;
		}
		if ( 0 === strpos( $option, 'aafm_oauth_cimd_default_' ) && '1' === (string) $rows[ $option ]['db_value'] ) {
			return;
		}
	}
	if ( '1' !== (string) $rows['aafm_oauth_dcr_default_on_migrated']['db_value'] && '1' !== (string) $rows['aafm_oauth_dcr_default_on_touched']['db_value'] ) {
		return;
	}

	$registration = $rows['aafm_oauth_dcr_enabled'];
	$closed       = $registration['db_found'] && in_array( $registration['db_value'], AAFM_OAUTH_OFF_VALUES, true );
	if ( ! $rows['aafm_oauth_cimd_enabled']['db_found'] && ! aafm_update_option_verified( 'aafm_oauth_cimd_enabled', $closed ? '0' : '1' ) ) {
		return;
	}
	aafm_persist_operator_switch( 'aafm_oauth_cimd_default_touched', true );
	if ( ! aafm_update_option_verified( 'aafm_oauth_cimd_default_migrated', '1' ) ) {
		aafm_log_ability_persist_failure( 'aafm_oauth_cimd_default_migrated', __( 'The marker for the web address default', 'agent-abilities-for-mcp' ) );
	}
}

/**
 * Whether a client ID is the web address of a document, and not an ID this site gave out.
 *
 * @param string $client_id Client ID.
 * @return bool
 */
function aafm_oauth_is_cimd_id( string $client_id ): bool {
	return 0 === strpos( $client_id, 'https://' );
}

/**
 * The host of an ID that is a web address.
 *
 * @param string $client_id Client ID.
 * @return string
 */
function aafm_oauth_cimd_host( string $client_id ): string {
	return (string) wp_parse_url( $client_id, PHP_URL_HOST );
}

/**
 * The short form of a client ID for lists and the log: the host of a web address, else the first
 * eight characters.
 *
 * @param string $client_id Client ID.
 * @return string
 */
function aafm_oauth_client_short_id( string $client_id ): string {
	return aafm_oauth_is_cimd_id( $client_id ) ? aafm_oauth_cimd_host( $client_id ) : substr( $client_id, 0, 8 );
}

/**
 * The local error for one cause. Never redirectable, and it never repeats anything the app or its
 * server sent except the host of the ID.
 *
 * @param string $cause     Why the sign-in stopped.
 * @param string $client_id Client ID.
 * @return \WP_Error
 */
function aafm_oauth_cimd_error( string $cause, string $client_id ): WP_Error {
	if ( 'bad_request' === $cause ) {
		return aafm_oauth_bad_request_error( $cause );
	}
	$codes = array(
		'bad_id'       => array( 'aafm_cimd_bad_id', __( 'This app sent a web address that this site cannot use to identify it.', 'agent-abilities-for-mcp' ) ),
		'switched_off' => array( 'aafm_cimd_off', __( 'This site does not let apps identify themselves with a web address.', 'agent-abilities-for-mcp' ) ),
		'rule_method'  => array( 'aafm_cimd_method', __( 'This app needs a sign-in method that this site does not support.', 'agent-abilities-for-mcp' ) ),
		'redirect_uri' => array( 'aafm_cimd_redirect', __( 'This app asked to send access to an address that is not in its own details.', 'agent-abilities-for-mcp' ) ),
		'rate_limit'   => array( 'aafm_cimd_busy', __( 'Too many sign-in attempts. Wait a minute, then try again.', 'agent-abilities-for-mcp' ) ),
		'inactive'     => array( 'aafm_cimd_inactive', __( 'This app was revoked on this site and its removal is not finished. A site administrator can choose Finish removing on the Connection screen. After that it can be approved again.', 'agent-abilities-for-mcp' ) ),
		'client_limit' => array( 'aafm_cimd_limit', __( 'This site has reached its limit of connected apps. A site administrator can revoke apps that are no longer used.', 'agent-abilities-for-mcp' ) ),
		'storage'      => array( 'aafm_cimd_storage', __( 'This connection could not be checked or saved. Please try again.', 'agent-abilities-for-mcp' ) ),
	);
	if ( isset( $codes[ $cause ] ) ) {
		return aafm_oauth_local_error( $codes[ $cause ][0], $codes[ $cause ][1], $cause );
	}
	if ( aafm_oauth_cimd_nothing_arrived( $cause ) ) {
		/* translators: %s: host name of the app's server, for example claude.ai. */
		$message = __( 'This site could not read this app\'s details from %s. The app\'s server may be down, or this site\'s host may be blocking the request.', 'agent-abilities-for-mcp' );
		return aafm_oauth_local_error( 'aafm_cimd_unreachable', sprintf( $message, aafm_oauth_cimd_host( $client_id ) ), $cause );
	}
	/* translators: %s: host name of the app's server, for example claude.ai. */
	$message = __( 'The details at %s break the rules for connecting apps, so this site stopped the sign-in.', 'agent-abilities-for-mcp' );
	return aafm_oauth_local_error( 'aafm_cimd_bad_document', sprintf( $message, aafm_oauth_cimd_host( $client_id ) ), $cause );
}

/**
 * Whether a cause means that no document arrived, as opposed to one that breaks a rule. Only then
 * may a shipped copy stand in.
 *
 * @param string $cause Cause of a failed fetch or a refused document.
 * @return bool
 */
function aafm_oauth_cimd_nothing_arrived( string $cause ): bool {
	return 0 === strpos( $cause, 'http_' )
		|| in_array( $cause, array( 'blocked_by_site', 'no_curl', 'proxy', 'dns', 'private_address', 'tls', 'timeout', 'connect', 'redirect', 'empty', 'not_json', 'too_large' ), true );
}

/**
 * Check a client ID that is a web address, exactly as the app sent it. Every table compares and
 * stores this string, so an address that WordPress would rewrite is refused, never cleaned.
 *
 * @param string $raw_client_id Raw unslashed value.
 * @return true|\WP_Error
 */
function aafm_oauth_cimd_validate_id( string $raw_client_id ) {
	$parts = wp_parse_url( $raw_client_id );
	$host  = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
	$path  = is_array( $parts ) ? (string) ( $parts['path'] ?? '' ) : '';
	if (
		aafm_oauth_is_cimd_id( $raw_client_id )
		&& strlen( $raw_client_id ) <= 191 // The size of client_id in every table.
		&& 1 === preg_match( '/\A[^\x00-\x20\x7F-\xFF%?#]+\z/', $raw_client_id )
		&& '' !== $host
		&& false === filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP )
		&& ! isset( $parts['user'] )
		&& ! isset( $parts['pass'] )
		&& '' !== trim( $path, '/' )
		&& 1 !== preg_match( '~/\.{1,2}(?:/|\z)~', $path )
		&& sanitize_text_field( $raw_client_id ) === $raw_client_id
		&& esc_url_raw( $raw_client_id ) === $raw_client_id
		&& ! in_array( $raw_client_id, array( aafm_oauth_issuer(), aafm_endpoint_url() ), true )
	) {
		return true;
	}
	return aafm_oauth_cimd_error( 'bad_id', $raw_client_id );
}

/**
 * Read a client document and check it. Unknown fields are ignored.
 *
 * @param string $body      The document as it arrived.
 * @param string $client_id The ID it was asked for under.
 * @return array{client_id:string,client_name:string,redirect_uris:list<string>,grant_types:list<string>,response_types:list<string>}|\WP_Error
 */
function aafm_oauth_cimd_parse( string $body, string $client_id ) {
	$document = json_decode( $body, true );
	if ( JSON_ERROR_NONE !== json_last_error() ) {
		return aafm_oauth_cimd_error( 'not_json', $client_id );
	}
	if ( ! is_array( $document ) || ( $document['client_id'] ?? null ) !== $client_id ) {
		return aafm_oauth_cimd_error( 'rule_client_id', $client_id );
	}

	$name = $document['client_name'] ?? null;
	if ( ! is_string( $name ) || '' === $name ) {
		return aafm_oauth_cimd_error( 'rule_name', $client_id );
	}
	$name = mb_substr( aafm_sanitize_plain_text( $name ), 0, 191 );

	// The strings of a list field, or null when the document does not have the field.
	$strings = static function ( string $field ) use ( $document ): ?array {
		if ( ! isset( $document[ $field ] ) ) {
			return null;
		}
		return is_array( $document[ $field ] ) ? array_values( array_filter( $document[ $field ], 'is_string' ) ) : array();
	};

	// One address of a kind this site does not support must not lock out the whole app; the address
	// a request names is checked on its own.
	$redirect_uris = array_values( array_filter( $strings( 'redirect_uris' ) ?? array(), 'aafm_oauth_validate_redirect_uri' ) );
	if ( array() === $redirect_uris || count( $document['redirect_uris'] ) > 20 ) {
		return aafm_oauth_cimd_error( 'rule_redirects', $client_id );
	}

	// The list wins over the single value, and neither means "none" (draft-ietf-oauth-client-id-metadata-document-03, 5).
	$methods = $strings( 'token_endpoint_auth_methods_supported' ) ?? array( $document['token_endpoint_auth_method'] ?? 'none' );
	if (
		array_key_exists( 'client_secret', $document )
		|| array_key_exists( 'client_secret_expires_at', $document )
		|| array() !== array_intersect( array( 'client_secret_basic', 'client_secret_post', 'client_secret_jwt' ), array_filter( $methods, 'is_string' ) )
	) {
		return aafm_oauth_cimd_error( 'rule_secret', $client_id );
	}
	if ( ! in_array( 'none', $methods, true ) ) {
		return aafm_oauth_cimd_error( 'rule_method', $client_id );
	}

	$grant_types = array_values( array_intersect( $strings( 'grant_types' ) ?? array( 'authorization_code' ), array( 'authorization_code', 'refresh_token' ) ) );
	if ( ! in_array( 'authorization_code', $grant_types, true ) ) {
		return aafm_oauth_cimd_error( 'rule_grant', $client_id );
	}
	$response_types = array_values( array_intersect( $strings( 'response_types' ) ?? array( 'code' ), array( 'code' ) ) );
	if ( array() === $response_types ) {
		return aafm_oauth_cimd_error( 'rule_response', $client_id );
	}

	return array(
		'client_id'      => $client_id,
		'client_name'    => '' !== $name ? $name : aafm_oauth_cimd_host( $client_id ),
		'redirect_uris'  => $redirect_uris,
		'grant_types'    => $grant_types,
		'response_types' => $response_types,
	);
}

/**
 * Whether WordPress blocks this site's requests to an address (WP_HTTP_BLOCK_EXTERNAL). Sends nothing.
 *
 * @param string $url Address.
 * @return bool
 */
function aafm_oauth_cimd_site_blocks( string $url ): bool {
	return ( new WP_Http() )->block_request( $url );
}

/**
 * Ask an app's server for its document. The site's own block on outside requests counts here too,
 * and the certificate is checked with the file WordPress uses for its own requests.
 *
 * @param string $url       Address, already checked by aafm_oauth_cimd_validate_id().
 * @param int    $max_bytes Size cap.
 * @return string|\WP_Error The body, or an error with array( 'cause' => string ) as its data.
 */
function aafm_oauth_cimd_fetch( string $url, int $max_bytes ) {
	if ( aafm_oauth_cimd_site_blocks( $url ) ) {
		return new WP_Error( 'aafm_fetch_failed', __( 'The URL could not be fetched.', 'agent-abilities-for-mcp' ), array( 'cause' => 'blocked_by_site' ) );
	}
	return aafm_ssrf_safe_fetch_url(
		$url,
		array(
			'max_bytes'  => $max_bytes,
			'timeout'    => 5,
			'user_agent' => 'Agent Abilities for MCP (client metadata)',
			'accept'     => 'application/json',
			'exact_200'  => true,
			'cainfo'     => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
		)
	);
}

/**
 * The checked document of an app: kept from the last ten minutes, live, or the shipped copy.
 *
 * A failure is never kept, the rate limit bounds the requests instead. A copy is not kept either, so
 * the next request tries the live document again.
 *
 * @param string $client_id Client ID that passed aafm_oauth_cimd_validate_id().
 * @return array{client_id:string,client_name:string,redirect_uris:list<string>,grant_types:list<string>,response_types:list<string>,source:string,cause:string}|\WP_Error
 *         `source` is 'live' or 'copy'; `cause` says why a copy was used, '' for a live document.
 */
function aafm_oauth_cimd_document( string $client_id ) {
	$live = array(
		'source' => 'live',
		'cause'  => '',
	);
	$key  = 'aafm_cimd_' . md5( $client_id );
	// The body is kept, not the parsed result, so whatever a cache hands back goes through every rule again.
	$kept     = get_transient( $key );
	$document = is_string( $kept ) ? aafm_oauth_cimd_parse( $kept, $client_id ) : null;
	if ( is_array( $document ) ) {
		return $document + $live;
	}

	if ( ! aafm_oauth_rate_ok( 'cimd', 10, 60 ) ) {
		return aafm_oauth_cimd_error( 'rate_limit', $client_id );
	}
	/**
	 * Test seam: answers in place of the request. Nothing in the plugin uses it.
	 *
	 * @param string|\WP_Error|null $body      A body, or an error with a cause. Null asks the app's server.
	 * @param string                $client_id The app's address.
	 */
	$body = apply_filters( 'aafm_oauth_cimd_pre_fetch', null, $client_id );
	if ( null === $body ) {
		$body = aafm_oauth_cimd_fetch( $client_id, 16384 );
	}

	$document = is_wp_error( $body ) ? $body : aafm_oauth_cimd_parse( (string) $body, $client_id );
	if ( is_array( $document ) ) {
		set_transient( $key, $body, 10 * MINUTE_IN_SECONDS );
		return $document + $live;
	}

	$cause = (string) ( $document->get_error_data()['cause'] ?? 'connect' );
	if ( isset( AAFM_OAUTH_CIMD_KNOWN_IDS[ $client_id ] ) && aafm_oauth_cimd_nothing_arrived( $cause ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin.
		$copy = aafm_oauth_cimd_parse( (string) file_get_contents( __DIR__ . '/cimd-documents/' . AAFM_OAUTH_CIMD_KNOWN_IDS[ $client_id ] ), $client_id );
		if ( is_array( $copy ) ) {
			return $copy + array(
				'source' => 'copy',
				'cause'  => $cause,
			);
		}
	}
	return aafm_oauth_cimd_error( $cause, $client_id );
}

/**
 * Whether the stored spelling of a client ID is the given one. The tables ignore letter case and
 * accents, so a lookup can find the row of another spelling.
 *
 * @param string $client_id Client ID as it was sent.
 * @return bool|null True when no row matches or the stored ID is identical, false when it differs, null when the read failed.
 */
function aafm_oauth_client_id_is_exact( string $client_id ): ?bool {
	global $wpdb;
	$view = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT client_id FROM %i WHERE client_id = %s', $wpdb->prefix . 'aafm_oauth_clients', $client_id ) );
	return $view['ok'] ? null === $view['value'] || hash_equals( (string) $view['value'], $client_id ) : null;
}

/**
 * Whether the stored client row lets an app continue: none yet, or an active one under exactly this ID.
 *
 * @param string $client_id Client ID.
 * @return bool|\WP_Error True when there is an active row, false when there is none.
 */
function aafm_oauth_cimd_check_row( string $client_id ) {
	$active = aafm_oauth_client_active_row_view( $client_id );
	if ( ! $active['ok'] || ! aafm_oauth_client_id_is_exact( $client_id ) ) {
		return aafm_oauth_cimd_error( 'storage', $client_id );
	}
	if ( null === $active['value'] ) {
		return false;
	}
	return 1 === (int) $active['value'] ? true : aafm_oauth_cimd_error( 'inactive', $client_id );
}

/**
 * Store an app's document as its client row. Called only when the user approves.
 *
 * @param array{client_id:string,client_name:string,redirect_uris:list<string>,grant_types:list<string>,response_types:list<string>} $document Checked document.
 * @return true|\WP_Error
 */
function aafm_oauth_cimd_store_client( array $document ) {
	global $wpdb;
	$client_id = $document['client_id'];
	$exists    = aafm_oauth_cimd_check_row( $client_id );
	if ( is_wp_error( $exists ) ) {
		return $exists;
	}

	if ( $exists ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update( $wpdb->prefix . 'aafm_oauth_clients', aafm_oauth_client_columns( $document ), array( 'client_id' => $client_id ), '%s', '%s' );
		return false === $updated ? aafm_oauth_cimd_error( 'storage', $client_id ) : true;
	}

	$full = aafm_oauth_client_limit_reached();
	if ( false !== $full ) {
		return aafm_oauth_cimd_error( null === $full ? 'storage' : 'client_limit', $client_id );
	}
	// A second click on Approve can lose the race to the row; the first one stored the same document.
	if ( ! aafm_oauth_insert_client( $document ) && true !== aafm_oauth_cimd_check_row( $client_id ) ) {
		return aafm_oauth_cimd_error( 'storage', $client_id );
	}
	return true;
}

/**
 * Forget an app that uses a web address: every approval of it, then its row. A registered app keeps
 * an inactive row after a revoke, but the next registration gets a new ID; this app would come back
 * under the same one and stay locked out for good.
 *
 * Call it only once the row is inactive and no token and no code is left. When a step fails the
 * inactive row stays, so the app stays out until the removal is run again.
 *
 * @param string $client_id Client ID.
 * @return bool True when a fresh read shows that nothing is left.
 */
function aafm_oauth_forget_client( string $client_id ): bool {
	global $wpdb;
	foreach ( array( 'aafm_oauth_consents', 'aafm_oauth_clients' ) as $suffix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . $suffix, array( 'client_id' => $client_id ), '%s' );
		$left = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE client_id = %s', $wpdb->prefix . $suffix, $client_id ) );
		if ( ! $left['ok'] || 0 !== (int) $left['value'] ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether a request may send access to an address.
 *
 * For an app with a document the port of a loopback address does not count, on either side: a
 * program on the user's computer listens on whatever port is free (RFC 8252, 7.3). Everything else
 * must match exactly.
 *
 * @param string   $requested         The address in the request.
 * @param string[] $registered        The app's addresses.
 * @param bool     $any_loopback_port Whether to ignore the port of a loopback address.
 * @return bool
 */
function aafm_oauth_redirect_uri_allowed( string $requested, array $registered, bool $any_loopback_port ): bool {
	if ( '' !== $requested && in_array( $requested, $registered, true ) ) {
		return true;
	}
	if ( ! $any_loopback_port || ! aafm_oauth_validate_redirect_uri( $requested ) ) {
		return false;
	}
	$without_port = static fn( string $uri ): string => (string) preg_replace( '~\A(http://(?:localhost|127\.0\.0\.1|\[::1\])):\d+(?=[/?]|\z)~', '$1', $uri );
	return in_array( $without_port( $requested ), array_map( $without_port, $registered ), true );
}

/**
 * Validate an authorize request whose client ID is a web address. The order matters: everything that
 * can be checked without a request to the app's server comes first. Every error stays on this site,
 * because no redirect address is trusted before the document is read.
 *
 * @param array<string,string> $params Parameters from aafm_oauth_read_authorize_params(); `state` is already checked.
 * @return array<string,mixed>|\WP_Error The parameters aafm_oauth_validate_authorize_params() returns, and the `document`.
 */
function aafm_oauth_cimd_validate_authorize_params( array $params ) {
	$client_id = $params['client_id'];
	if ( ! aafm_oauth_cimd_enabled() ) {
		return aafm_oauth_cimd_error( 'switched_off', $client_id );
	}
	$valid_id = aafm_oauth_cimd_validate_id( $client_id );
	if ( is_wp_error( $valid_id ) ) {
		return $valid_id;
	}
	$resource = aafm_oauth_check_authorize_fields( $params );
	if ( is_wp_error( $resource ) || aafm_oauth_field_too_long( $params['redirect_uri'] ) || aafm_oauth_field_too_long( $params['scope'] ) ) {
		return aafm_oauth_cimd_error( 'bad_request', $client_id );
	}
	$row = aafm_oauth_cimd_check_row( $client_id );
	if ( is_wp_error( $row ) ) {
		return $row;
	}
	$grant = aafm_oauth_usable_grant( get_current_user_id(), $client_id );
	if ( is_wp_error( $grant ) ) {
		return $grant;
	}
	$document = aafm_oauth_cimd_document( $client_id );
	if ( is_wp_error( $document ) ) {
		return $document;
	}
	if ( ! aafm_oauth_redirect_uri_allowed( $params['redirect_uri'], $document['redirect_uris'], true ) ) {
		return aafm_oauth_cimd_error( 'redirect_uri', $client_id );
	}
	return array(
		'client_name' => $document['client_name'],
		'resource'    => $resource,
		'document'    => $document,
	) + $params;
}

/**
 * Whether this user already approved another active app under the same name. A registered copy of the
 * same app carries its own limits, and they do not follow it to a new ID.
 *
 * Only the user's own approvals count. The name counts when it is equal, or when the stored one goes
 * on with " (", because some apps add the site's name in brackets.
 *
 * @param int    $user_id     The approving user.
 * @param string $client_id   The new app's ID.
 * @param string $client_name The new app's name.
 * @return bool|null Null when the read failed.
 */
function aafm_oauth_has_older_connection( int $user_id, string $client_id, string $client_name ): ?bool {
	global $wpdb;
	$view = aafm_wpdb_scalar(
		$wpdb->prepare(
			'SELECT 1 FROM %i c INNER JOIN %i cl ON cl.client_id = c.client_id AND cl.is_active = 1 WHERE c.wp_user_id = %d AND c.client_id <> %s AND ( cl.client_name = %s OR cl.client_name LIKE %s ) LIMIT 1',
			$wpdb->prefix . 'aafm_oauth_consents',
			$wpdb->prefix . 'aafm_oauth_clients',
			$user_id,
			$client_id,
			$client_name,
			$wpdb->esc_like( $client_name . ' (' ) . '%'
		)
	);
	return $view['ok'] ? null !== $view['value'] : null;
}

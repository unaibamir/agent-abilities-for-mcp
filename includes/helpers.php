<?php
/**
 * Shared validation, redaction, pagination, and error helpers.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Validate a post type against the eligibility floor AND the default-deny allowlist.
 *
 * @param string $type Requested post type.
 * @return string|WP_Error Sanitized type, or error if not allowed.
 */
function aafm_validate_post_type( string $type ) {
	$type = sanitize_key( $type );

	// The hard floor (public, non-internal) runs first and is independent of the allowlist -
	// it rejects attachment/revision/internal types even if one is forced into the option.
	if ( ! aafm_post_type_is_eligible( $type ) ) {
		return new WP_Error( 'aafm_invalid_post_type', __( 'Unsupported post type.', 'agent-abilities-for-mcp' ) );
	}

	// Then default-deny: only types the operator has explicitly exposed (post/page always-on).
	if ( ! in_array( $type, aafm_allowed_post_types(), true ) ) {
		return new WP_Error( 'aafm_post_type_not_allowed', __( 'This content type is not exposed to agents.', 'agent-abilities-for-mcp' ) );
	}

	return $type;
}

/**
 * The hard eligibility floor for an exposed content type, independent of the allowlist.
 *
 * Reads the RESOLVED WP_Post_Type object rather than get_post_types(['public'=>true]),
 * which wrongly includes the built-in `attachment` type. post/page are built-in but are
 * our shipped surface, so they are allowed by explicit special-case. Every internal type
 * (revision, nav_menu_item, wp_block, wp_template, …) is caught by public===false and/or
 * _builtin===true; `attachment` is the lone public-but-internal case, caught by _builtin.
 *
 * @param string $type Post type slug.
 * @return bool True when the type may be exposed at all.
 */
function aafm_post_type_is_eligible( string $type ): bool {
	$type = sanitize_key( $type );
	if ( in_array( $type, array( 'post', 'page' ), true ) ) {
		return true;
	}
	$obj = get_post_type_object( $type );
	return $obj instanceof WP_Post_Type && true === $obj->public && false === $obj->_builtin;
}

/**
 * Every registered post type that clears the eligibility floor.
 *
 * Includes post/page (they are eligible); the admin selector excludes those two because
 * they are always-on. Used to populate the "Exposed content types" UI and to intersect
 * posted allowlist input down to real, eligible types.
 *
 * @return list<string>
 */
function aafm_eligible_post_types(): array {
	$types = get_post_types( array(), 'names' );
	return array_values( array_filter( $types, 'aafm_post_type_is_eligible' ) );
}

/**
 * The default-deny post-type allowlist: post/page always-on, every other eligible type
 * opt-in via the aafm_allowed_post_types option (admin selector) or the matching filter.
 *
 * The eligibility floor is applied AFTER the option read AND after the filter, so neither
 * a junk option value nor a rogue filter can slip an ineligible type (attachment, revision,
 * a private CPT) into the exposed set. post/page are merged in unconditionally to preserve
 * the shipped, reviewed surface.
 *
 * @return list<string>
 */
function aafm_allowed_post_types(): array {
	$stored = get_option( 'aafm_allowed_post_types', array() );
	$stored = is_array( $stored ) ? array_map( 'sanitize_key', $stored ) : array();
	// A cache copy that disagrees with the row exposes only what both hold; an unreadable row
	// exposes no opt-in type.
	$row = aafm_policy_row_if_stale( 'aafm_allowed_post_types' );
	if ( null !== $row ) {
		$stored = $row['ok'] && is_array( $row['value'] ) ? array_values( array_intersect( $stored, array_map( 'sanitize_key', $row['value'] ) ) ) : array();
	}

	$allowed = array_merge( array( 'post', 'page' ), $stored );
	$allowed = array_values( array_unique( array_filter( $allowed, 'aafm_post_type_is_eligible' ) ) );

	/**
	 * Filters the post types exposed to AI agents.
	 *
	 * Values are re-floored after this filter, so adding an ineligible type is a no-op.
	 *
	 * @param list<string> $allowed Eligible, exposed post-type slugs.
	 */
	$allowed = apply_filters( 'aafm_allowed_post_types', $allowed );

	return array_values( array_filter( array_map( 'sanitize_key', (array) $allowed ), 'aafm_post_type_is_eligible' ) );
}

/**
 * Resolve the post types a cross-type search may touch: the requested set intersected with
 * the exposed allowlist (never wider). An empty/omitted request means the whole allowlist.
 *
 * @param array<int, string> $requested Caller-supplied post types (may be empty).
 * @return list<string>
 */
function aafm_resolve_search_post_types( array $requested ): array {
	$allowed = aafm_allowed_post_types();
	if ( empty( $requested ) ) {
		return $allowed;
	}
	return array_values( array_intersect( array_map( 'sanitize_key', $requested ), $allowed ) );
}

/**
 * For each requested key, every listed entry and every stored meta_key spelling that the database
 * treats as the same key, compared under the meta_key column collation of the post, term and user
 * meta tables.
 *
 * One query for the whole batch. Per table, the requested keys and the listed entries are each
 * carried through CONCAT() with a meta_key value from an empty read of that table, so both take
 * the column's collation, not the connection's. The list branch joins the keys with the entries,
 * and the row branch joins the keys with the stored rows, distinct by bytes: a plain DISTINCT
 * would collapse the spellings under the collation and could hand back only a harmless one. Every
 * value comes back as bytes, so tables with different collations still union.
 *
 * ponytail: no memo. One call costs one query, whatever the batch size, and only a key or list
 * outside [A-Za-z0-9_-] makes one. Validating a key makes at most four (hard block, deny list, and
 * the allowlist's two floors), so the allowlist loops cost O(N) per post. Add a request memo on
 * the list branch only if a profile shows it. The row branch reads stored rows and must never be
 * memoised across a write.
 *
 * @param string[] $keys    The trimmed meta keys.
 * @param string[] $entries The listed keys to compare with them.
 * @return array<int, string[]>|null The matches per key, in the order of $keys, or null when the
 *                                   query failed.
 */
function aafm_meta_key_collation_matches( array $keys, array $entries ): ?array {
	global $wpdb;

	$keys    = array_values( array_map( 'strval', $keys ) );
	$entries = array_values( array_map( 'strval', $entries ) );
	$out     = array_fill( 0, count( $keys ), array() );
	if ( array() === $keys ) {
		return $out;
	}

	$parts = array();
	$args  = array();
	foreach ( array( $wpdb->postmeta, $wpdb->termmeta, $wpdb->usermeta ) as $table ) {
		$requested      = "SELECT 0 AS i, CONCAT( IFNULL( mk.meta_key, '' ), %s ) AS k FROM ( SELECT 1 AS one ) AS dk LEFT JOIN ( SELECT meta_key FROM %i LIMIT 0 ) AS mk ON 1 = 1" . str_repeat( ' UNION ALL SELECT %d, %s', count( $keys ) - 1 );
		$requested_args = array( $keys[0], $table );
		foreach ( array_slice( $keys, 1, null, true ) as $index => $key ) {
			$requested_args[] = $index;
			$requested_args[] = $key;
		}

		if ( array() !== $entries ) {
			$listed  = "SELECT CONCAT( IFNULL( me.meta_key, '' ), %s ) AS k FROM ( SELECT 1 AS one ) AS de LEFT JOIN ( SELECT meta_key FROM %i LIMIT 0 ) AS me ON 1 = 1" . str_repeat( ' UNION ALL SELECT %s', count( $entries ) - 1 );
			$parts[] = "( SELECT q.i AS i, CAST( e.k AS BINARY ) AS aafm_gate_match FROM ( {$requested} ) AS q JOIN ( {$listed} ) AS e ON e.k = q.k )";
			$args    = array_merge( $args, $requested_args, array( $entries[0], $table ), array_slice( $entries, 1 ) );
		}
		$parts[] = "( SELECT DISTINCT q.i AS i, CAST( m.meta_key AS BINARY ) AS aafm_gate_match FROM ( {$requested} ) AS q JOIN %i AS m ON m.meta_key = q.k )";
		$args    = array_merge( $args, $requested_args, array( $table ) );
	}

	$sql = implode( ' UNION ALL ', $parts );
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only placeholders and fixed SQL.
	$view = aafm_wpdb_results( $wpdb->prepare( $sql, $args ) );
	if ( ! $view['ok'] ) {
		return null;
	}
	foreach ( (array) $view['value'] as $row ) {
		$out[ (int) $row['i'] ][] = (string) $row['aafm_gate_match'];
	}
	return $out;
}

/**
 * The hard block for a whole list of keys at once: for each key, whether it is permanently blocked
 * from agent access in the post floor (post and term meta) or the user floor.
 *
 * Three checks, and any one refuses. (a) The trimmed key against the list after strtolower(),
 * is_protected_meta(), and the capabilities pattern (plus user_level for users),
 * case-insensitive. (b) The meta_key column compares under a collation that also ignores accents,
 * trailing spaces and some invisible characters, so every key that holds anything outside
 * [A-Za-z0-9_-], or every key once a listed entry does, goes into one query that says which
 * entries and which stored spellings the database treats as that key, and (a) runs on each of
 * them. A failed query refuses every key it covered. (c) For those same keys, (a) also runs on the
 * key reduced to [A-Za-z0-9_-] after remove_accents() with the en_US map, for a per-blog key no row
 * carries yet; that reduction is best effort. A key and a list of only [A-Za-z0-9_-] skip (b) and
 * (c): the collations WordPress installs equate no two such strings strtolower() keeps apart.
 *
 * @param string[] $keys  Meta keys.
 * @param string   $scope 'post' for the post and term meta floor, 'user' for the user meta floor.
 * @return bool[] Whether each key is blocked, in the order of $keys.
 */
function aafm_hard_blocked_meta_keys( array $keys, string $scope = 'post' ): array {
	global $wpdb;

	if ( 'user' === $scope ) {
		$builtin = array(
			'session_tokens',
			'_application_passwords',
			'wp_capabilities',
			'wp_user_level',
			'default_password_nonce',
			'_password_reset_key',
			'_password_reset_time',
			'two_factor_enabled',
			'_two_factor_provider',
			'_two_factor_totp_key',
			'two_factor_secret',
			'_two_factor_backup_codes',
			'webauthn_credentials',
			$wpdb->prefix . 'capabilities',
			$wpdb->prefix . 'user_level',
		);
		/**
		 * Filters EXTRA user-meta keys to hard-block. Built-ins are re-merged after, so this
		 * can only add blocks, never remove them.
		 *
		 * @param list<string> $extra Extra keys to block.
		 */
		$extra   = (array) apply_filters( 'aafm_hard_blocked_user_meta_keys', array() );
		$subtype = 'user';
		// The MCP adapter's session store is mcp_adapter_sessions, or mcp_adapter_sessions_{blog_id}
		// on multisite (see aafm_mcp_guard_unpersisted_session() in server.php). An agent reading it
		// could resume another session.
		$pattern = '/^(?:' . preg_quote( $wpdb->prefix, '/' ) . '\d*_?(capabilities|user_level)|mcp_adapter_sessions(?:_\d+)?)$/i';
	} else {
		$builtin = array_merge(
			array(
				'session_tokens',
				'_application_passwords',
				'wp_capabilities',
				'wp_user_level',
				'wp_user-settings',
				'wp_user-settings-time',
				'default_password_nonce',
				'_password_reset_key',
				'community-events-location',
				'_new_email',
				$wpdb->prefix . 'capabilities',
				$wpdb->prefix . 'user_level',
			),
			// Every page-builder ownership marker (includes/page-builder-guard.php) is blocked
			// outright from the generic meta abilities, not merely left off the operator's
			// allowlist: a caller who cleared a marker through update-post-meta or
			// delete-post-meta would otherwise pass aafm_exec_update_post()'s ownership check on
			// the next call. `_elementor_data` and `_fl_builder_data` are already protected by
			// their leading underscore; `et_pb_use_builder`, `fusion_builder_status` and
			// `fusion_builder_converted` are not. The whole marker map comes in, which is harmless
			// for term meta, and keeps any marker added through aafm_page_builder_markers covered.
			array_keys( aafm_page_builder_markers() ),
			// The Bricks mode and area keys: the leading underscore is not enough, since
			// is_protected_meta() is filterable and a site can unprotect them.
			aafm_page_builder_bricks_keys(),
			// The Colibri key, whose value decides ownership: an agent that dropped its `json`
			// entry would pass the guard on the next call.
			aafm_page_builder_colibri_keys(),
			// Thrive Architect, Droip and Brizy keep the layout in a key of its own that core does
			// not protect. The marker refuses a content write; this refuses a rewrite of the layout.
			aafm_page_builder_layout_keys()
		);
		/**
		 * Filters EXTRA meta keys to hard-block. Built-ins are re-merged after, so this
		 * can only add blocks, never remove them.
		 *
		 * @param list<string> $extra Extra keys to block.
		 */
		$extra   = (array) apply_filters( 'aafm_hard_blocked_meta_keys', array() );
		$subtype = 'post';
		// Thrive Architect reads its own keys through tve_get_post_meta(), which unserializes the
		// value a second time and adds "_{template}" to the key on a landing page (3.9.3
		// inc/functions.php:2967-2984). A serialized string written there as plain text would be
		// built into objects by Thrive, so the meta tools keep out of every key it reads that way.
		$pattern = '/^(?:' . preg_quote( $wpdb->prefix, '/' ) . '\d*_?capabilities|tve_.+|thrive_(?:tcb_post_fonts|icon_pack)(?:_.+)?)$/i';
	}
	$blocked = array_merge( $builtin, array_map( 'strval', $extra ) );
	$lower   = array_map( 'strtolower', $blocked );

	// Check (a).
	$blocks = static function ( string $candidate ) use ( $lower, $subtype, $pattern ): bool {
		return is_protected_meta( $candidate, $subtype )
			|| in_array( strtolower( $candidate ), $lower, true )
			|| (bool) preg_match( $pattern, $candidate );
	};

	$plain_list = 1 === preg_match( '/^[A-Za-z0-9_-]*\z/', implode( '', $blocked ) );
	$result     = array();
	$slow       = array();
	foreach ( array_values( $keys ) as $index => $raw ) {
		$key              = trim( (string) $raw );
		$result[ $index ] = '' === $key || $blocks( $key );
		if ( ! $result[ $index ] && ( ! $plain_list || 1 !== preg_match( '/^[A-Za-z0-9_-]*\z/', $key ) ) ) {
			$slow[ $index ] = $key;
		}
	}
	if ( array() === $slow ) {
		return $result;
	}

	// Checks (b) and (c), one query for every key that needs them.
	$matches  = aafm_meta_key_collation_matches( array_values( $slow ), $blocked );
	$position = 0;
	foreach ( $slow as $index => $key ) {
		$hits             = null === $matches ? null : $matches[ $position ];
		$result[ $index ] = null === $hits
			|| array() !== array_filter( $hits, $blocks )
			|| $blocks( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', remove_accents( $key, 'en_US' ) ) );
		++$position;
	}
	return $result;
}

/**
 * Whether a meta key is permanently blocked from agent access (even if allowlisted).
 *
 * Blocks protected (`_`-prefixed) meta, the auth-sensitive denylist stolen from
 * easy-mcp-ai's User_Meta_Auth_Guard, and this install's capability/user-level keys.
 * The aafm_hard_blocked_meta_keys filter may ADD keys; the built-ins are re-merged
 * after it, so a filter can never unblock one.
 *
 * @param string $key Meta key.
 * @return bool
 */
function aafm_hard_blocked_meta_key( string $key ): bool {
	return aafm_hard_blocked_meta_keys( array( $key ), 'post' )[0];
}

/**
 * Shared engine behind aafm_allowed_meta_keys(), aafm_allowed_term_meta_keys(), and
 * aafm_allowed_user_meta_keys(). The three scopes share the read/floor/strip/dedupe shape but
 * differ in two DELIBERATE, security-relevant ways this function keeps as explicit parameters
 * rather than flattening:
 *
 * - $pre_filter_floor: post-meta hard-block-floors the option value BEFORE handing it to the
 *   filter as the filter's own default (so a filter reading its $default argument never sees a
 *   blocked key); term-meta and user-meta skip this pre-floor and pass the raw option straight
 *   through, because their filter result is unioned with the option afterward anyway (see next
 *   point), making a pre-floor on the base redundant rather than protective for them. The floor
 *   is the full hard block, so the default can also lose an entry only checks (b) and (c) block,
 *   such as an accented spelling of a blocked key, which 1.7.5 passed on.
 * - $filter_replaces: post-meta's filter result REPLACES the base outright, so a legacy or
 *   rogue filter that returns an unrelated array (or empty) can shrink or clear the whole
 *   allowlist. Term-meta and user-meta instead UNION the filter result with the option base
 *   (`array_merge($base, $filtered)`), so their filter can only ADD keys - a filter returning
 *   [] is a no-op, option ∪ [] = option, and the admin's list can never be shrunk by a filter.
 *
 * Every caller passes exactly what its own current behavior is; this function does not pick a
 * "more correct" default for either flag.
 *
 * @param string           $option_name       The exposed/allowed option name for this scope.
 * @param non-empty-string $filter_tag The apply_filters() tag for this scope.
 * @param callable         $hard_block        The scope's hard-block checker, string $key -> bool.
 * @param bool             $pre_filter_floor  Whether to hard-block-floor the option value before it is
 *                                            passed to the filter as the filter's default.
 * @param bool             $filter_replaces   True: the filter's return value replaces the base
 *                                            (post-meta's shape). False: the filter's return value is
 *                                            UNIONed with the base (term-meta/user-meta's shape).
 * @return list<string>
 */
function aafm_scoped_allowed_meta_keys( string $option_name, string $filter_tag, callable $hard_block, bool $pre_filter_floor, bool $filter_replaces ): array {
	// Both floors check the whole list at once through the scope's list-form hard block, so a
	// floor pass costs at most one query however long the list is. Any other checker is asked
	// once per entry.
	$scopes    = array(
		'aafm_hard_blocked_meta_key'      => 'post',
		'aafm_hard_blocked_user_meta_key' => 'user',
	);
	$unblocked = static function ( array $keys ) use ( $hard_block, $scopes ): array {
		$keys    = array_values( $keys );
		$blocked = is_string( $hard_block ) && isset( $scopes[ $hard_block ] )
			? aafm_hard_blocked_meta_keys( $keys, $scopes[ $hard_block ] )
			: array_map( $hard_block, $keys );
		$kept    = array();
		foreach ( $keys as $index => $key ) {
			if ( ! $blocked[ $index ] ) {
				$kept[] = $key;
			}
		}
		return $kept;
	};

	$stored = get_option( $option_name, array() );
	$stored = is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	// A cache copy that disagrees with the row allows only what both hold; an unreadable row allows
	// nothing.
	$row = aafm_policy_row_if_stale( $option_name );
	if ( null !== $row ) {
		$stored = $row['ok'] && is_array( $row['value'] ) ? array_values( array_intersect( $stored, array_map( 'strval', $row['value'] ) ) ) : array();
	}

	if ( $pre_filter_floor ) {
		$stored = $unblocked( $stored );
	}

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $filter_tag is always one of the three fixed, already-prefixed, already-documented tags each caller below passes literally (aafm_allowed_meta_keys, aafm_allowed_term_meta_keys, aafm_allowed_user_meta_keys); this is parameterization across three known call sites, not a genuinely dynamic hook name.
	$filtered = (array) apply_filters( $filter_tag, $stored );
	$filtered = array_map( 'strval', $filtered );

	$merged = $filter_replaces ? $filtered : array_merge( $stored, $filtered );

	$candidates = array_filter(
		array_map( 'strval', $merged ),
		static function ( string $k ): bool {
			return '' !== $k && '*' !== $k;
		}
	);
	return array_values( array_unique( $unblocked( $candidates ) ) );
}

/**
 * Shared engine behind aafm_denied_meta_keys(), aafm_denied_term_meta_keys(), and
 * aafm_denied_user_meta_keys(): read the deny option, string-coerce, strip empties and the
 * `*` sentinel (surfaced separately by the matching *_deny_has_star() function), de-dupe. No
 * filter and no hard-block floor here in any scope - denying an already-blocked key is a
 * harmless no-op, so there is nothing to re-check.
 *
 * @param string $option_name The denied-keys option name for this scope.
 * @return list<string>
 */
function aafm_scoped_denied_meta_keys( string $option_name ): array {
	$stored = aafm_scoped_deny_option_raw( $option_name );
	if ( null === $stored ) {
		// The deny list could not be read: `*` refuses every key (aafm_validate_scoped_meta_key()).
		return array( '*' );
	}
	$stored = array_map( 'strval', $stored );

	return array_values(
		array_unique(
			array_filter(
				$stored,
				static function ( string $k ): bool {
					return '' !== $k && '*' !== $k;
				}
			)
		)
	);
}

/**
 * A deny option's raw value, read so a failed read can never answer "nothing denied".
 *
 * A non-empty array from get_option() is returned as it is, and any other answer except the exact
 * default gives the empty list. That default, array(), is what a missing row and a failed read both
 * produce, so the row is read from the database: an unreadable row gives null, a stored array is
 * returned, anything else is the empty list.
 *
 * @param string $option_name The denied-keys option name for a scope.
 * @return array<mixed>|null Null when the row could not be read.
 */
function aafm_scoped_deny_option_raw( string $option_name ): ?array {
	// An array is a stored deny list and a scalar reads as empty, as in 1.7.5; an object denies
	// every key.
	$shaped = static function ( $value ): array {
		return is_array( $value ) ? $value : ( is_object( $value ) ? array( '*' ) : array() );
	};

	$stored = get_option( $option_name, array() );
	if ( array() !== $stored ) {
		$stored = $shaped( $stored );
	} else {
		$row = aafm_policy_row( $option_name );
		if ( ! $row['ok'] ) {
			return null;
		}
		$stored = $row['found'] ? $shaped( $row['value'] ) : array();
	}

	// A cache copy that disagrees with the row denies what either holds; an unreadable row denies
	// every key.
	$row = aafm_policy_row_if_stale( $option_name );
	if ( null !== $row ) {
		if ( ! $row['ok'] ) {
			return null;
		}
		$stored = array_merge( $stored, $row['found'] ? $shaped( $row['value'] ) : array() );
	}

	return $stored;
}

/**
 * Shared engine behind the three *_deny_has_star() functions: whether a deny option's raw value
 * carries the `*` deny-all sentinel. An unreadable deny option counts as deny-all.
 *
 * @param string $option_name The denied-keys option name for a scope.
 * @return bool
 */
function aafm_scoped_deny_has_star( string $option_name ): bool {
	$raw = aafm_scoped_deny_option_raw( $option_name );
	return null === $raw || in_array( '*', array_map( 'strval', $raw ), true );
}

/**
 * One option's row read straight from the database: no object cache read or write, no option
 * filter, no memo.
 *
 * The policy switches call it when get_option() gave their permissive default, because a failed
 * per-option SELECT gives that same default and leaves a notoptions entry that a persistent object
 * cache keeps. `found` is true for any row, a stored empty string included.
 *
 * @param string $option Option name.
 * @return array{ok:bool,found:bool,value:mixed} ok is false when the query failed; value is the
 *                                               unserialized option_value, or false with no row.
 */
function aafm_option_row( string $option ): array {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberately bypassing the object cache: the question is what the row holds.
	$row   = aafm_wpdb_row( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1", $option ) );
	$found = $row['ok'] && null !== $row['value'];

	return array(
		'ok'    => $row['ok'],
		'found' => $found,
		'value' => $found ? maybe_unserialize( $row['value']['option_value'] ) : false,
	);
}

/**
 * One option's row, returned only when every cache copy core could answer the option from agrees
 * with it. The option pre-checks call it before their first write, because update_option() decides
 * "nothing changed" from get_option(), which answers from a cache copy before the row.
 *
 * Reads the row through aafm_option_row(), then the per-option entry, the alloptions entry and
 * notoptions, first forced and then unforced. Under a persistent cache a forced read goes to the
 * backend and an unforced one answers from the request's own copy, which get_option() reads and
 * which a failed backend leaves in place. The unforced reads come last, because a forced hit
 * refreshes that copy. Nothing is written to any cache.
 *
 * A row that cannot be read refuses. With no row, any cached value refuses and a notoptions entry
 * agrees. With a row, a notoptions entry refuses, and so does any cached value that
 * aafm_option_value_matches() says differs from it. A cached false still matches a stored '',
 * because core's own update_option( $name, false ) leaves exactly that.
 *
 * @param string $option Option name.
 * @return array{ok:bool,found:bool,value:mixed}|null The row, or null to refuse.
 */
function aafm_option_row_if_cache_agrees( string $option ): ?array {
	$row = aafm_option_row( $option );
	if ( ! $row['ok'] ) {
		return null;
	}

	$cached = array();
	$not    = false;
	foreach ( array( true, false ) as $force ) {
		// Reset before every read: the Redis drop-in returns false on an exception without setting
		// $found, so a flag left over from an earlier read would count a failed read as a cached false.
		$found  = false;
		$single = wp_cache_get( $option, 'options', $force, $found );
		if ( $found ) {
			$cached[] = maybe_unserialize( $single );
		}
		$all = wp_cache_get( 'alloptions', 'options', $force );
		if ( is_array( $all ) && array_key_exists( $option, $all ) ) {
			$cached[] = maybe_unserialize( $all[ $option ] );
		}
		$notoptions = wp_cache_get( 'notoptions', 'options', $force );
		$not        = $not || ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) );
	}

	if ( ! $row['found'] ) {
		return array() === $cached ? $row : null;
	}
	if ( $not ) {
		return null;
	}
	foreach ( $cached as $value ) {
		if ( ! aafm_option_value_matches( $value, $row['value'] ) ) {
			return null;
		}
	}
	return $row;
}

/**
 * The policy options: every option a policy read decides from. aafm_policy_row() reads them all
 * in one query.
 *
 * @return list<string>
 */
function aafm_policy_options(): array {
	return array(
		'aafm_enabled_abilities',
		'aafm_enabled_bridged_abilities',
		'aafm_high_risk_abilities_unlocked',
		'aafm_oauth_enabled',
		'aafm_oauth_dcr_enabled',
		'aafm_oauth_cimd_enabled',
		'aafm_allowed_post_types',
		'aafm_allowed_meta_keys',
		'aafm_exposed_term_meta_keys',
		'aafm_exposed_user_meta_keys',
		'aafm_denied_meta_keys',
		'aafm_denied_term_meta_keys',
		'aafm_denied_user_meta_keys',
		'aafm_read_only_mode',
		'aafm_undo_capture_off',
		'aafm_block_guard_strict',
		'aafm_rate_limit_per_min',
		'aafm_ip_allowlist',
		'aafm_force_draft',
		'aafm_max_title_len',
		'aafm_log_retention_days',
		'aafm_oauth_access_ttl',
		'aafm_oauth_refresh_ttl',
		'default_role',
		'aafm_ability_allowlist_overrides',
		'aafm_delete_data_on_uninstall',
		'aafm_default_server_mode',
		'aafm_pause_all',
		'aafm_oauth_connect_roles',
		'aafm_trusted_proxy',
		'aafm_oauth_default_preset',
		// 1.13.0 backup gate: the switch, its tool list, the two acceptance switches and the stored verdicts.
		'aafm_backup_gate',
		'aafm_backup_gate_abilities',
		'aafm_backup_gate_accept_remote',
		'aafm_backup_gate_accept_size',
		'aafm_backup_verify',
	);
}

/**
 * Whether this request reads policy through the batched row: an admin or cron request, or a REST
 * request (MCP included) once WordPress has routed it as REST, by REST_REQUEST or core's own parsed
 * rest_route (the empty() test rest_api_loaded() applies). The request path is never read. The
 * batch lives only in a process that serves one request (HTTP, admin, cron). A WP-CLI command
 * batches for the whole process only when it sets one of the terms named above (for example
 * `wp cron event run` defines DOING_CRON, and `--context=admin` makes is_admin() true); the MCP
 * adapter's STDIO server in the default context sets none, so it keeps no batch and no memo and
 * reads policy as 9626307 did.
 *
 * A "no" is never kept, and a later read in the same request decides again. A read before
 * WordPress routes a REST request and a front-end page load read policy as 9626307 did (no
 * stale-copy check), and so do the OAuth authorize request and the root /.well-known/ documents,
 * which are not REST-routed; their /wp-json/ copies are REST routes and batch. A "yes" is kept for
 * the request and registers the memo's hooks.
 *
 * @return bool
 */
function aafm_policy_batch_allowed(): bool {
	global $aafm_policy_state;
	if ( ! empty( $aafm_policy_state['batch_allowed'] ) ) {
		return true;
	}

	$allowed = ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		|| is_admin()
		|| ( defined( 'DOING_CRON' ) && DOING_CRON ) // @phpstan-ignore-line The constant, not wp_doing_cron(): the decision fires no filter.
		|| ( isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP && ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) );
	if ( ! $allowed ) {
		return false;
	}

	$aafm_policy_state['batch_allowed'] = true;
	if ( ! has_action( 'shutdown', 'aafm_policy_reset_request_state' ) ) {
		add_action( 'added_option', 'aafm_policy_forget_row' );
		add_action( 'updated_option', 'aafm_policy_forget_row' );
		add_action( 'deleted_option', 'aafm_policy_forget_row' );
		add_action( 'shutdown', 'aafm_policy_reset_request_state' );
	}
	return true;
}

/**
 * One policy option's row. On a batched request the first call reads every policy option in one
 * failure-aware query and keeps the rows for the rest of the request; a failed query is kept too,
 * so every later policy read in the request fails closed. A write to a policy option drops its
 * entry, and the next read of it reads the row alone. Any other option, or any other request, is
 * aafm_option_row().
 *
 * @param string $option Option name.
 * @return array{ok:bool,found:bool,value:mixed}
 */
function aafm_policy_row( string $option ): array {
	global $aafm_policy_state, $wpdb;
	$options = aafm_policy_options();
	if ( ! in_array( $option, $options, true ) || ! aafm_policy_batch_allowed() ) {
		return aafm_option_row( $option );
	}

	// A failed batch fails every later policy read closed for the rest of the request, on any blog.
	if ( ! empty( $aafm_policy_state['failed'] ) ) {
		return array(
			'ok'    => false,
			'found' => false,
			'value' => false,
		);
	}

	// Rows are kept per blog, so a switch_to_blog() never serves one site's row to another.
	$blog = get_current_blog_id();
	if ( isset( $aafm_policy_state['rows'][ $blog ][ $option ] ) ) {
		return $aafm_policy_state['rows'][ $blog ][ $option ];
	}
	if ( isset( $aafm_policy_state['batched'][ $blog ] ) ) {
		$aafm_policy_state['rows'][ $blog ][ $option ] = aafm_option_row( $option );
		return $aafm_policy_state['rows'][ $blog ][ $option ];
	}

	$aafm_policy_state['batched'][ $blog ] = true;

	$placeholders = implode( ', ', array_fill( 0, count( $options ), '%s' ) );
	$sql          = "SELECT option_name, option_value FROM $wpdb->options WHERE option_name IN ({$placeholders})";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds only the table name and generated %s placeholders; the object cache is bypassed on purpose, the question is what the rows hold.
	$view = aafm_wpdb_results( $wpdb->prepare( $sql, $options ) );

	$aafm_policy_state['failed'] = ! $view['ok'];

	$stored = array();
	foreach ( $view['ok'] ? (array) $view['value'] : array() as $row ) {
		$stored[ (string) $row['option_name'] ] = $row['option_value'];
	}
	foreach ( $options as $name ) {
		$found = $view['ok'] && array_key_exists( $name, $stored );

		$aafm_policy_state['rows'][ $blog ][ $name ] = array(
			'ok'    => $view['ok'],
			'found' => $found,
			'value' => $found ? maybe_unserialize( $stored[ $name ] ) : false,
		);
	}

	return $aafm_policy_state['rows'][ $blog ][ $option ];
}

/**
 * A policy option's row when the cache copy core's get_option() answered from disagrees with it,
 * or when the row could not be read; null when they agree, or when this request does not batch.
 *
 * The copy is found in core's order with runtime reads only (no forced fetch): the alloptions
 * entry, then the notoptions entry, then the per-option entry. No copy means get_option() read the
 * row itself, which agrees. A notoptions entry agrees only with no row; a value copy agrees only
 * with a found row that aafm_option_value_matches() says is equal.
 *
 * @param string $option Option name.
 * @return array{ok:bool,found:bool,value:mixed}|null
 */
function aafm_policy_row_if_stale( string $option ): ?array {
	if ( ! aafm_policy_batch_allowed() ) {
		return null;
	}
	$row = aafm_policy_row( $option );
	if ( ! $row['ok'] ) {
		return $row;
	}

	$alloptions = wp_cache_get( 'alloptions', 'options' );
	if ( is_array( $alloptions ) && isset( $alloptions[ $option ] ) ) {
		$agrees = $row['found'] && aafm_option_value_matches( maybe_unserialize( $alloptions[ $option ] ), $row['value'] );
		return $agrees ? null : $row;
	}
	$notoptions = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
		return $row['found'] ? $row : null;
	}
	$single = wp_cache_get( $option, 'options' );
	$agrees = false === $single || ( $row['found'] && aafm_option_value_matches( maybe_unserialize( $single ), $row['value'] ) );

	return $agrees ? null : $row;
}

/**
 * Forget this request's policy rows and whether it batches. Hooked on shutdown once a request
 * batches, so a persistent worker starts each request cold.
 *
 * @return void
 */
function aafm_policy_reset_request_state(): void {
	global $aafm_policy_state;
	$aafm_policy_state = array();
}

/**
 * Drop one policy option's row when core writes the option, so a save and a read in one request
 * agree. Hooked on core's option write actions once a request batches.
 *
 * @param string $option Option name.
 * @return void
 */
function aafm_policy_forget_row( $option ): void {
	global $aafm_policy_state;
	unset( $aafm_policy_state['rows'][ get_current_blog_id() ][ (string) $option ] );
}

/**
 * A transient counter's value. With no external object cache, a failed read never restarts the
 * count: a transient get_transient() did not answer is read from its row, where an unreadable row
 * gives null and no row gives 0. With one, a miss and a failed backend both read 0.
 *
 * @param string $transient Transient name.
 * @return int|null Null when the count cannot be read.
 */
function aafm_transient_count( string $transient ): ?int {
	$raw = get_transient( $transient );
	if ( false !== $raw || wp_using_ext_object_cache() ) {
		return (int) $raw;
	}
	$row = aafm_option_row( '_transient_' . $transient );
	if ( ! $row['ok'] ) {
		return null;
	}
	return $row['found'] ? (int) $row['value'] : 0;
}

/**
 * Shared engine behind the three *_allow_has_star() functions: whether an option's RAW value
 * (not the filtered getter, which strips the sentinel) carries the `*` wildcard.
 *
 * @param string $option_name The option to read.
 * @return bool
 */
function aafm_scoped_meta_has_star( string $option_name ): bool {
	$has_star = static function ( $raw ): bool {
		return is_array( $raw ) && in_array( '*', array_map( 'strval', $raw ), true );
	};

	// A cache copy that disagrees with the row carries the wildcard only when the row does too.
	$star = $has_star( get_option( $option_name, array() ) );
	$row  = aafm_policy_row_if_stale( $option_name );
	if ( null !== $row ) {
		$star = $star && $row['ok'] && $has_star( $row['value'] );
	}
	return $star;
}

/**
 * Shared engine behind aafm_validate_meta_key(), aafm_validate_term_meta_key(), and
 * aafm_validate_user_meta_key(): the absolute precedence chain hard-block -> deny -> allow/`*`,
 * identical across all three scopes except which hard-block/deny/allow callables and error
 * code/message apply. Hard-block is computed FIRST so every reject is the same generic error -
 * no oracle distinguishing the reject reason.
 *
 * @param string   $key           Requested meta key.
 * @param callable $hard_block    string $key -> bool.
 * @param callable $deny_has_star (): bool.
 * @param callable $denied_keys   (): list<string>.
 * @param callable $allow_has_star (): bool.
 * @param callable $allowed_keys  (): list<string>.
 * @param string   $error_code    WP_Error code on rejection.
 * @param string   $error_message Translated WP_Error message on rejection.
 * @return string|WP_Error
 */
function aafm_validate_scoped_meta_key( string $key, callable $hard_block, callable $deny_has_star, callable $denied_keys, callable $allow_has_star, callable $allowed_keys, string $error_code, string $error_message ) {
	$key   = trim( (string) $key );
	$error = new WP_Error( $error_code, $error_message );
	if ( '' === $key
		|| '*' === $key         // floor 1: the sentinel is never addressable.
		|| $hard_block( $key )  // floor 1 (absolute).
		|| $deny_has_star()     // floor 2: deny-all kill switch.
	) {
		return $error;
	}

	// Floor 2, explicit deny, with the hard block's three checks: (a) strtolower() membership; for
	// a key or entry outside [A-Za-z0-9_-], (b) every entry and stored spelling the database treats
	// as this key, with a failed query refusing, and (c) the en_US ASCII reduction.
	$denied = array_values( array_map( 'strval', $denied_keys() ) );
	if ( in_array( '*', $denied, true ) ) { // The getter strips a stored `*`, so this is a deny list that could not be read.
		return $error;
	}
	$lower  = array_map( 'strtolower', $denied );
	$denies = static function ( string $candidate ) use ( $lower ): bool {
		return in_array( strtolower( $candidate ), $lower, true );
	};
	if ( $denies( $key ) ) {
		return $error;
	}
	if ( array() !== $denied && 1 !== preg_match( '/^[A-Za-z0-9_-]*\z/', $key . implode( '', $denied ) ) ) {
		$matches = aafm_meta_key_collation_matches( array( $key ), $denied );
		if ( null === $matches || array() !== array_filter( $matches[0], $denies ) || $denies( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', remove_accents( $key, 'en_US' ) ) ) ) {
			return $error;
		}
	}

	if ( ! $allow_has_star() && ! in_array( $key, $allowed_keys(), true ) ) { // floor 3, byte-exact.
		return $error;
	}
	return $key;
}

/**
 * Default-deny meta-key allowlist. Default empty; opt-in via the aafm_allowed_meta_keys
 * option (admin textarea) or the matching filter. Hard-blocked keys are stripped AFTER the
 * option read AND after the filter, so neither a junk write nor a rogue filter exposes one.
 *
 * @return list<string>
 */
function aafm_allowed_meta_keys(): array {
	return aafm_scoped_allowed_meta_keys( 'aafm_allowed_meta_keys', 'aafm_allowed_meta_keys', 'aafm_hard_blocked_meta_key', true, true );
}

/**
 * The list of explicitly DENIED post-meta keys. Deny always beats allow (including allow-`*`).
 *
 * Read from the aafm_denied_meta_keys option, string-coerced, with empties and the `*`
 * sentinel dropped (the star is surfaced separately via aafm_meta_deny_has_star()). Unlike the
 * allow getter this does NOT re-floor against the hard-block: denying an already-blocked key is
 * a harmless no-op, and re-flooring would be pointless work.
 *
 * @return list<string>
 */
function aafm_denied_meta_keys(): array {
	return aafm_scoped_denied_meta_keys( 'aafm_denied_meta_keys' );
}

/**
 * Whether the post-meta ALLOW option carries the `*` wildcard (allow-all-but-blocked-or-denied).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_meta_allow_has_star(): bool {
	return aafm_scoped_meta_has_star( 'aafm_allowed_meta_keys' );
}

/**
 * Whether the post-meta DENY option carries the `*` wildcard (deny-all kill switch).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_meta_deny_has_star(): bool {
	return aafm_scoped_deny_has_star( 'aafm_denied_meta_keys' );
}

/**
 * Validate a meta key against the absolute precedence chain: hard-block -> deny -> allow/`*`.
 *
 * A key is exposed only when ALL hold (computed hard-block FIRST so every reject is the same
 * generic error - no oracle distinguishing the reject reason):
 *   - it is non-empty and NOT hard-blocked (floor 1, absolute - survives `*` and explicit allow);
 *   - the deny-`*` kill switch is off AND the key is not in the explicit deny list (floor 2);
 *   - the allow-`*` wildcard is set OR the key is in the explicit allow list (floor 3).
 *
 * @param string $key Requested meta key.
 * @return string|WP_Error
 */
function aafm_validate_meta_key( string $key ) {
	return aafm_validate_scoped_meta_key(
		$key,
		'aafm_hard_blocked_meta_key',
		'aafm_meta_deny_has_star',
		'aafm_denied_meta_keys',
		'aafm_meta_allow_has_star',
		'aafm_allowed_meta_keys',
		'aafm_meta_key_not_allowed',
		__( 'This meta key is not available to agents.', 'agent-abilities-for-mcp' )
	);
}

/**
 * Native abilities whose removals bypass the Trash and cannot be undone.
 *
 * The registry's own risk annotation cannot answer this. Every ability here is
 * risk "destructive", but so are aafm/trash-post, aafm/trash-page and
 * aafm/delete-block, whose removals ARE recoverable, and so are two abilities
 * that delete nothing at all. Recoverability is a separate axis from risk, and
 * this is where it is recorded.
 *
 * aafm/delete-* and aafm/trash-* are a deliberate two-ability split, so this
 * list is a description of what the plugin already does, never a licence to
 * change it. DeleteGuaranteeTest fails if a destructive ability is ever added
 * without being classified on this axis, so a new permanent delete cannot
 * quietly inherit the recoverable side.
 *
 * Deliberately NOT filterable. Anything destructive that this list does not name
 * already resolves to permanent (see aafm_enabled_can_delete_permanently), so a
 * hook to add to it would buy nothing; the two filters that exist are on the
 * lists that soften the warning, where silence has to mean the safe answer.
 *
 * @return list<string>
 */
function aafm_permanent_delete_abilities(): array {
	return array(
		'aafm/delete-post',
		'aafm/delete-page',
		'aafm/delete-comment',
		'aafm/delete-media',
		'aafm/delete-user',
		'aafm/delete-revision',
		'aafm/delete-menu',
		'aafm/delete-menu-item',
		'aafm/delete-post-meta',
		'aafm/delete-term-meta',
		'aafm/delete-user-meta',
		'aafm/wc-delete-product',
		'aafm/wc-delete-product-variation',
	);
}

/**
 * Destructive abilities whose removals are recoverable.
 *
 * Kept beside aafm_permanent_delete_abilities() so the classification test can
 * prove every destructive ability sits on exactly one side.
 *
 * @return list<string>
 */
function aafm_recoverable_delete_abilities(): array {
	$slugs = array(
		'aafm/trash-post',
		'aafm/trash-page',
		'aafm/delete-block',
		'aafm/tec-delete-event',
		// Refuses unless the post keeps at least two revisions (type support, wp_revisions_enabled() and a limit other
		// than 1, which core would prune the restore point to), so a saved removal always has the revision
		// restore-revision brings back; a Grid Builder template keeps none and is refused.
		'aafm/wpbakery-remove-element',
		// The same rule for Avada: refuses before writing unless the post type keeps revisions, revisions are on and the
		// limit is not 1, so a form or an off canvas panel (no revisions) is refused and a saved removal always has the
		// revision restore-revision brings back.
		'aafm/avada-remove-element',
		// Undoing a create moves the post to the Trash, and it refuses when the Trash is off.
		'aafm/undo-change',
		// Removes cached copies of pages only; each page is rebuilt on its next visit and no content is removed.
		'aafm/site-purge-site-cache',
	);

	/**
	 * Filters the abilities whose removals are recoverable.
	 *
	 * The escape hatch for a destructive ability added through the
	 * aafm_abilities_registry filter. Without it such an ability resolves to
	 * permanent, because that is the only honest default for an implementation
	 * this plugin did not write. Declaring it here is a claim about that
	 * ability's own behaviour, and it softens what the consent screen tells a
	 * site owner, so only add a slug whose removals really are undoable.
	 *
	 * @param list<string> $slugs Ability names whose removals are recoverable.
	 */
	return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'aafm_recoverable_delete_abilities', $slugs ) ) ) );
}

/**
 * Destructive abilities that remove nothing at all.
 *
 * Risk and removal are not the same question. aafm/create-user is destructive
 * because it can overwrite an existing account's password, and
 * aafm/update-site-settings because it overwrites options; neither deletes
 * anything, so recoverability does not apply to either and neither should make
 * the consent screen warn about permanent removals.
 *
 * This used to live only inside DeleteGuaranteeTest, which was fine while the
 * test was the only reader. The runtime classifier needs the same answer now,
 * and two copies of one fact drift, so the list moved here and the test reads
 * it back.
 *
 * @return list<string>
 */
function aafm_non_removal_destructive_abilities(): array {
	$slugs = array(
		'aafm/create-user',
		'aafm/update-site-settings',
		// Overwrites WPBakery's site-wide settings in place; previous is the way back, nothing is removed.
		'aafm/wpbakery-update-settings',
		// Overwrites Avada's Global Options array in place; previous is the way back, nothing is removed.
		'aafm/avada-update-global-options',
		// Overwrites one Avada layout's sections and conditions in place; previous is the way back, nothing is removed.
		'aafm/avada-update-layout',
	);

	/**
	 * Filters the destructive abilities that remove nothing.
	 *
	 * The companion escape hatch to aafm_recoverable_delete_abilities: same
	 * purpose, for an ability that performs no removal in the first place rather
	 * than a reversible one.
	 *
	 * @param list<string> $slugs Ability names that delete nothing.
	 */
	return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'aafm_non_removal_destructive_abilities', $slugs ) ) ) );
}

/**
 * The risk annotations that mean "this ability removes nothing".
 *
 * The registry's whole vocabulary is three values - read, write, destructive -
 * verified against every literal in includes/ and against all 153 rows of the
 * live catalog. These are the two that do not remove.
 *
 * The delete guarantee tests membership of THIS list rather than testing for
 * 'destructive', and the direction is the point. Matching the dangerous value
 * was a denylist, and a denylist only covers what its author thought of: a
 * third party who writes 'destrutive', or invents 'permanent-delete' because it
 * sounds stronger, sailed straight through it and kept the Trash promise while
 * deleting for good. Naming the safe values instead means a typo, an invented
 * word, a case difference and a stray space all land on the safe side of the
 * question, which is the permanent side.
 *
 * Deliberately not filterable. A hook here would let a third party re-open the
 * hole this closes by declaring its own value safe wholesale; the two
 * slug-scoped filters above are the sanctioned way for an author to say
 * something weaker about one specific ability.
 *
 * @return list<string>
 */
function aafm_non_destructive_risk_values(): array {
	return array( 'read', 'write' );
}

/**
 * Whether anything the operator has switched on can remove content for good.
 *
 * Reads the ENABLED set, not the catalog, so the answer describes this site as
 * configured right now. aafm_get_enabled_abilities() has already applied the
 * read-only and high-risk floors, so a site in read-only mode correctly answers
 * false: nothing there can delete anything at all.
 *
 * A bridged ability counts whenever the host plugin annotates it destructive.
 * Its implementation belongs to that plugin, so we cannot promise its removals
 * land anywhere recoverable, and claiming otherwise is the defect this guards.
 *
 * The same rule now covers a native ability added through the
 * aafm_abilities_registry filter. The three classification lists name
 * abilities this plugin ships, so a third-party destructive one appeared in none
 * of them, and reading that silence as "not a permanent delete" reproduced the
 * original false promise through a door the lists cannot see. Unknown plus
 * destructive therefore resolves to permanent, and the two filters above are how
 * an author who knows better says so.
 *
 * The risk check is an ALLOWLIST: only a recognised non-destructive annotation
 * (aafm_non_destructive_risk_values) clears the warning. Everything else lands
 * on permanent together - 'destructive', a blank value, no annotation at all, a
 * typo like 'destrutive', an invented word like 'permanent-delete'. Asking
 * whether the value is known-safe rather than whether it is known-dangerous is
 * what stops a misspelling from reading as a promise.
 *
 * All of those resolve the same way for one reason: the two ways of being wrong
 * are not worth the same. Promising "removals are recoverable" about an ability
 * that deletes for good is a false reassurance, while warning about permanence
 * on a site where nothing permanent is enabled is a false alarm. On the screen
 * where someone is about to hand over an access token, the reassurance is the
 * far more expensive mistake, and it is the reason B-08 exists. The remedy for
 * the false alarm is also good: annotate risk with a recognised value, which the
 * Abilities API expects anyway, or use one of the two filters. Every ability
 * this plugin ships declares one, so this can only ever fire for a third-party
 * row.
 *
 * Deliberately scoped to this one question. catalog.php defaults a missing risk
 * to 'write' and the integration manifest defaults it to 'read', which does not
 * agree with failing closed here - those feed different decisions, and
 * rationalising all three is its own job, not a thing to do on the way past.
 *
 * @return bool
 */
function aafm_enabled_can_delete_permanently(): bool {
	$permanent   = aafm_permanent_delete_abilities();
	$recoverable = aafm_recoverable_delete_abilities();
	$non_removal = aafm_non_removal_destructive_abilities();
	$registry    = aafm_get_abilities_registry();

	foreach ( aafm_get_enabled_abilities() as $name ) {
		// Checked before the risk annotation rather than folded into it: these thirteen are
		// classified by hand precisely because the annotation cannot answer this question, so a
		// wrong or missing risk on one of them must not be able to drop it off the permanent side.
		if ( in_array( $name, $permanent, true ) ) {
			return true;
		}
		if ( in_array( $name, $recoverable, true ) || in_array( $name, $non_removal, true ) ) {
			continue;
		}
		// Membership of the safe list, not absence from a dangerous one. Only a recognised
		// non-destructive annotation clears the warning; 'destructive', a blank, a missing key, a
		// typo and an invented value all fall through to permanent together, because none of them
		// is positive evidence that the ability removes nothing.
		$risk = (string) ( $registry[ $name ]['risk'] ?? '' );
		if ( ! in_array( $risk, aafm_non_destructive_risk_values(), true ) ) {
			return true;
		}
	}

	if ( ! function_exists( 'aafm_get_enabled_bridged_abilities' ) || ! function_exists( 'wp_has_ability' ) ) {
		return false;
	}

	foreach ( aafm_get_enabled_bridged_abilities() as $slug ) {
		// wp_has_ability() first: an enabled slug whose host plugin is inactive is an ordinary
		// state, and wp_get_ability() would raise _doing_it_wrong for it on every consent render.
		if ( ! wp_has_ability( $slug ) ) {
			continue;
		}
		$ability = wp_get_ability( $slug );
		if ( ! $ability instanceof WP_Ability ) {
			continue;
		}
		if ( ! empty( aafm_bridge_risk( $ability )['destructive'] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * The delete guarantee, worded to match what this site can actually do.
 *
 * The consent screen and the Quick Connect wizard both used to state "Deletes go
 * to Trash. Removals are recoverable, not permanent" unconditionally, while
 * thirteen native abilities and any destructive bridged one delete outright. A
 * site owner reading that sentence is forty seconds from approving a token, so
 * it has to be true of the configuration they are approving.
 *
 * @return array{0:string,1:string,2:string} Bold lead, description, short chip label.
 */
function aafm_delete_guarantee(): array {
	if ( aafm_enabled_can_delete_permanently() ) {
		return array(
			__( 'Some removals are permanent.', 'agent-abilities-for-mcp' ),
			__( 'Abilities that bypass the Trash say so in their own description.', 'agent-abilities-for-mcp' ),
			__( 'Some removals are permanent', 'agent-abilities-for-mcp' ),
		);
	}

	return array(
		__( 'Deletes go to Trash.', 'agent-abilities-for-mcp' ),
		__( 'Removals are recoverable, not permanent.', 'agent-abilities-for-mcp' ),
		__( 'Deletes go to Trash', 'agent-abilities-for-mcp' ),
	);
}

/**
 * Coerce + sanitize a meta value for writing. Scalar-only: arrays/objects are refused so
 * the agent can never store a serialized structure. Strings are plain-text sanitized (meta
 * is not rendered as post content). The plain-text-sanitized value is then run through
 * sanitize_meta() ONCE as a PROBE, purely to check that a registered sanitize_post_meta_{$key}
 * callback cannot coerce a scalar into an array/object; the probe's return value is discarded,
 * never stored or forwarded. WordPress's own update_metadata() (the shared engine behind
 * update_post_meta(), wp-includes/meta.php) already runs sanitize_meta( $meta_key, $meta_value,
 * 'post', $subtype ) on the value again at write time - that write-time call is the only one
 * whose output is ever stored, so a cumulative or non-idempotent callback still runs exactly
 * once against the stored value. Running the probe re-invokes the callback an extra time but
 * cannot double-apply it to what gets written. aafm_meta_set() (write-contract.php) independently
 * recomputes the same canonical form afterward to confirm the write landed.
 *
 * The probe used to pass the literal string 'post' as the object subtype
 * regardless of the post's real type. sanitize_meta() only checks the subtype-specific
 * sanitize_{type}_meta_{key}_for_{subtype} hook when a subtype is given (wp-includes/meta.php),
 * so a sanitize_callback registered via register_post_meta() for a non-'post' type (a page, a
 * custom post type) was invisible to this probe - a scalar-to-array coercion registered for that
 * type would sail through undetected. $post_type is now the caller's real post type.
 *
 * "the caller's real post type" is not necessarily what update_metadata()
 * itself resolves at write time - core resolves the write-time subtype through
 * get_object_subtype( 'post', $object_id ), which is filterable via get_object_subtype_post
 * (wp-includes/meta.php). A caller that already has the object id should pass
 * get_object_subtype( 'post', $id ) rather than the raw get_post_type() result, so a site
 * filtering that hook is honoured here the same way it is at write time. A create-path caller
 * has no id yet and passes the intended post type instead - see aafm_validate_write_enrichment().
 *
 * @param string $key       Meta key (already validated/allowlisted by the caller).
 * @param mixed  $value     Raw value from input.
 * @param string $post_type The post's real object subtype (get_object_subtype( 'post', $id )
 *                           where an id exists), or the intended post type on a create where it
 *                           does not yet. Defaults to 'post' for callers that do not yet know it
 *                           (matches this function's earlier behavior).
 * @return mixed|WP_Error Sanitized scalar, or error if non-scalar.
 */
function aafm_sanitize_meta_value( string $key, $value, string $post_type = 'post' ) {
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'aafm_meta_value_invalid', __( 'Only text, number, or boolean meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	if ( is_string( $value ) ) {
		$value = aafm_sanitize_plain_text( $value );
	}
	$probe = sanitize_meta( $key, $value, 'post', $post_type );
	if ( ! is_scalar( $probe ) ) {
		return new WP_Error( 'aafm_meta_value_invalid', __( 'Only text, number, or boolean meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	return $value;
}

/**
 * Default-deny term-meta allowlist (option-backed, with the legacy filter layered on as a
 * UNION). Empty by default - opt-in via the aafm_exposed_term_meta_keys option (admin textarea)
 * and/or the aafm_allowed_term_meta_keys filter (Wave-4 SEO integrations populate the filter).
 *
 * Merge order (must not change): option base -> filter UNION -> re-floor the merged set against
 * the post-meta hard-block (shared) -> strip the `*` sentinel -> de-dupe. The option base is
 * passed as the filter's default, then array_merge'd back, so the filter can only ADD keys - a
 * legacy or malicious filter that returns [] yields option ∪ [] = option and can never shrink an
 * admin's exposed list, and a filter that adds a protected/auth key is a no-op (re-floored after).
 *
 * @return list<string>
 */
function aafm_allowed_term_meta_keys(): array {
	return aafm_scoped_allowed_meta_keys( 'aafm_exposed_term_meta_keys', 'aafm_allowed_term_meta_keys', 'aafm_hard_blocked_meta_key', false, false );
}

/**
 * The list of explicitly DENIED term-meta keys. Deny always beats exposed (including exposed-`*`).
 *
 * Read from the aafm_denied_term_meta_keys option, string-coerced, with empties and the `*`
 * sentinel dropped (the star is surfaced separately via aafm_term_meta_deny_has_star()). Does
 * NOT re-floor against the hard-block: denying an already-blocked key is a harmless no-op.
 *
 * @return list<string>
 */
function aafm_denied_term_meta_keys(): array {
	return aafm_scoped_denied_meta_keys( 'aafm_denied_term_meta_keys' );
}

/**
 * Whether the term-meta EXPOSED option carries the `*` wildcard (allow-all-but-blocked-or-denied).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_term_meta_allow_has_star(): bool {
	return aafm_scoped_meta_has_star( 'aafm_exposed_term_meta_keys' );
}

/**
 * Whether the term-meta DENY option carries the `*` wildcard (deny-all kill switch).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_term_meta_deny_has_star(): bool {
	return aafm_scoped_deny_has_star( 'aafm_denied_term_meta_keys' );
}

/**
 * Validate a term-meta key against the absolute precedence chain: hard-block -> deny -> allow/`*`.
 *
 * Mirrors aafm_validate_meta_key() but term-scoped (reuses the post-agnostic hard-block floor,
 * aafm_hard_blocked_meta_key). A key is exposed only when ALL hold (hard-block computed FIRST so
 * every reject is the same generic error - no oracle distinguishing the reject reason):
 *   - it is non-empty and NOT hard-blocked (floor 1, absolute - survives `*` and explicit allow);
 *   - the deny-`*` kill switch is off AND the key is not in the explicit deny list (floor 2);
 *   - the allow-`*` wildcard is set OR the key is in the explicit allow list (floor 3).
 *
 * @param string $key Requested term-meta key.
 * @return string|WP_Error
 */
function aafm_validate_term_meta_key( string $key ) {
	return aafm_validate_scoped_meta_key(
		$key,
		'aafm_hard_blocked_meta_key',
		'aafm_term_meta_deny_has_star',
		'aafm_denied_term_meta_keys',
		'aafm_term_meta_allow_has_star',
		'aafm_allowed_term_meta_keys',
		'aafm_term_meta_key_not_allowed',
		__( 'This term meta key is not available to agents.', 'agent-abilities-for-mcp' )
	);
}

/**
 * Coerce + sanitize a term-meta value for writing. Scalar-only: arrays/objects are refused
 * so the agent can never store a serialized structure. Strings are plain-text sanitized. The
 * plain-text-sanitized value is then run through sanitize_meta() ONCE as a PROBE, purely to
 * check that a registered sanitize_term_meta_{$key} callback cannot coerce a scalar into an
 * array/object; the probe's return value is discarded, never stored or forwarded - see
 * aafm_sanitize_meta_value()'s docblock for why the actual write-time sanitize_meta() call
 * inside update_metadata() must remain the only one whose output is ever stored.
 *
 * The probe used to pass the literal string 'term' as the object subtype,
 * which is never a real taxonomy name, so a sanitize_callback registered via
 * register_term_meta( $taxonomy, ... ) for ANY taxonomy was always invisible to this probe. Now
 * takes the real taxonomy the same way aafm_sanitize_meta_value() takes the real post type.
 *
 * A term's taxonomy is filterable at write time via get_object_subtype_term
 * (wp-includes/meta.php's get_object_subtype()), so a caller that already has the term id should
 * pass get_object_subtype( 'term', $term_id ) rather than the raw, requested taxonomy - see
 * aafm_sanitize_meta_value()'s matching note.
 *
 * @param string $key      Term-meta key (already validated/allowlisted by the caller).
 * @param mixed  $value    Raw value from input.
 * @param string $taxonomy The term's real object subtype (get_object_subtype( 'term', $term_id )
 *                          where a term id exists). Defaults to '' for callers that do not yet
 *                          know it; that only ever matches a generic (non-subtype) sanitizer.
 * @return mixed|WP_Error Sanitized scalar, or error if non-scalar.
 */
function aafm_sanitize_term_meta_value( string $key, $value, string $taxonomy = '' ) {
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'aafm_term_meta_value_invalid', __( 'Only text, number, or boolean term meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	if ( is_string( $value ) ) {
		$value = aafm_sanitize_plain_text( $value );
	}
	$probe = sanitize_meta( $key, $value, 'term', $taxonomy );
	if ( ! is_scalar( $probe ) ) {
		return new WP_Error( 'aafm_term_meta_value_invalid', __( 'Only text, number, or boolean term meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	return $value;
}

/**
 * Hard-block a user-meta key. Refuses, for EVERYONE in v1 (no allowlist can re-admit any of
 * these): empty keys; protected ('user' subtype) keys; the auth-key denylist adopted from
 * easy-mcp-ai (session tokens, application passwords, password-reset, and 2FA/passkey keys);
 * and the capability/user-level keys, including the multisite per-blog forms
 * ({$prefix}_capabilities / {$prefix}2_user_level). The aafm_hard_blocked_user_meta_keys
 * filter may ADD blocks, never remove them (built-ins are re-merged after). This is the
 * CVE-class control - a leak of any of these keys is an account-takeover primitive.
 *
 * Mirrors aafm_hard_blocked_meta_key() but is user-scoped (the 'user' protected subtype and
 * the user-specific auth/2FA denylist differ from the post-meta floor).
 *
 * @param string $key Meta key.
 * @return bool
 */
function aafm_hard_blocked_user_meta_key( string $key ): bool {
	return aafm_hard_blocked_meta_keys( array( $key ), 'user' )[0];
}

/**
 * Default-deny user-meta allowlist (option-backed, with the legacy filter layered on as a
 * UNION). Empty by default - opt-in via the aafm_exposed_user_meta_keys option (admin textarea)
 * and/or the aafm_allowed_user_meta_keys filter.
 *
 * Merge order (must not change): option base -> filter UNION -> re-floor the merged set against
 * the user hard-block -> strip the `*` sentinel -> de-dupe. The option base is passed as the
 * filter's default, then array_merge'd back, so the filter can only ADD keys - a legacy or
 * malicious filter that returns [] yields option ∪ [] = option and can never shrink an admin's
 * exposed list, and a filter that adds a protected/auth key is a no-op (re-floored after).
 *
 * @return list<string>
 */
function aafm_allowed_user_meta_keys(): array {
	return aafm_scoped_allowed_meta_keys( 'aafm_exposed_user_meta_keys', 'aafm_allowed_user_meta_keys', 'aafm_hard_blocked_user_meta_key', false, false );
}

/**
 * The list of explicitly DENIED user-meta keys. Deny always beats exposed (including exposed-`*`).
 *
 * Read from the aafm_denied_user_meta_keys option, string-coerced, with empties and the `*`
 * sentinel dropped (the star is surfaced separately via aafm_user_meta_deny_has_star()). Does
 * NOT re-floor against the hard-block: denying an already-blocked key is a harmless no-op.
 *
 * @return list<string>
 */
function aafm_denied_user_meta_keys(): array {
	return aafm_scoped_denied_meta_keys( 'aafm_denied_user_meta_keys' );
}

/**
 * Whether the user-meta EXPOSED option carries the `*` wildcard (allow-all-but-blocked-or-denied).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_user_meta_allow_has_star(): bool {
	return aafm_scoped_meta_has_star( 'aafm_exposed_user_meta_keys' );
}

/**
 * Whether the user-meta DENY option carries the `*` wildcard (deny-all kill switch).
 *
 * Reads the RAW option, not the filtered getter (the getter strips the sentinel).
 *
 * @return bool
 */
function aafm_user_meta_deny_has_star(): bool {
	return aafm_scoped_deny_has_star( 'aafm_denied_user_meta_keys' );
}

/**
 * The fixed v1 allowlist of site settings agents may read and write.
 *
 * It deliberately EXCLUDES every takeover/lockout-class key - siteurl, home, admin_email,
 * default_role, users_can_register - because changing any of them could take over or lock
 * out the whole site. A filter may NARROW this set (remove keys) but can never ADD one:
 * the filtered result is intersected with the fixed base AFTER the filter runs, so a rogue
 * filter cannot widen the list to ANY option outside the base - not just the takeover-class
 * keys the old array_diff() stripped, but template, active_plugins, or anything else.
 *
 * The last three (1.12.0) set the static homepage. The write validates them as one state; see
 * aafm_static_homepage_checked().
 *
 * @return list<string>
 */
function aafm_allowed_site_settings(): array {
	$base = array( 'blogname', 'blogdescription', 'timezone_string', 'date_format', 'time_format', 'start_of_week', 'posts_per_page', 'show_on_front', 'page_on_front', 'page_for_posts' );

	/**
	 * Filters the site settings exposed to AI agents. The set can only be NARROWED - the
	 * result is intersected with the fixed base after this filter, so adding any key
	 * outside it is a no-op.
	 *
	 * @param list<string> $base The fixed v1 allowlist.
	 */
	$filtered = (array) apply_filters( 'aafm_allowed_site_settings', $base );

	return array_values( array_intersect( $base, array_map( 'strval', $filtered ) ) );
}

/**
 * Validate a user-meta key against the absolute precedence chain: hard-block -> deny -> allow/`*`.
 *
 * Mirrors aafm_validate_meta_key() but user-scoped (the user hard-block + error code differ).
 * A key is exposed only when ALL hold (hard-block computed FIRST so every reject is the same
 * generic error - no oracle):
 *   - it is non-empty and NOT hard-blocked (floor 1, absolute - a user auth/capability key can
 *     never be re-admitted by `*` or an explicit exposed entry);
 *   - the deny-`*` kill switch is off AND the key is not in the explicit deny list (floor 2);
 *   - the exposed-`*` wildcard is set OR the key is in the exposed list (floor 3).
 *
 * @param string $key Requested user-meta key.
 * @return string|WP_Error
 */
function aafm_validate_user_meta_key( string $key ) {
	return aafm_validate_scoped_meta_key(
		$key,
		'aafm_hard_blocked_user_meta_key',
		'aafm_user_meta_deny_has_star',
		'aafm_denied_user_meta_keys',
		'aafm_user_meta_allow_has_star',
		'aafm_allowed_user_meta_keys',
		'aafm_user_meta_key_not_allowed',
		__( 'This user meta key is not available to agents.', 'agent-abilities-for-mcp' )
	);
}

/**
 * Coerce + sanitize a user-meta value for writing. Scalar-only: arrays/objects are refused
 * so the agent can never store a serialized structure. Strings are plain-text sanitized. The
 * plain-text-sanitized value is then run through sanitize_meta() ONCE as a PROBE, purely to
 * check that a registered sanitize_user_meta_{$key} callback cannot coerce a scalar into an
 * array/object; the probe's return value is discarded, never stored or forwarded - see
 * aafm_sanitize_meta_value()'s docblock for why the actual write-time sanitize_meta() call
 * inside update_metadata() must remain the only one whose output is ever stored.
 *
 * Mirrors aafm_sanitize_term_meta_value() but is user-scoped.
 *
 * The fail-closed read concern does not apply to this function: unlike a
 * post type or a taxonomy, a user object's subtype is not caller-supplied - core's own
 * get_object_subtype( 'user', $user_id ) (wp-includes/meta.php) resolves to the literal string
 * 'user' for any user that exists, never ''.
 *
 * That resolution is still filterable, via get_object_subtype_user, the same
 * way get_object_subtype_post and get_object_subtype_term are - a site remapping a user's
 * subtype for its own register_meta() scoping was invisible to the hardcoded 'user' literal this
 * probe used to pass. $object_subtype now defaults to 'user' (this function's earlier
 * behavior for a caller that has not resolved it) but a caller that already has the user id
 * should pass get_object_subtype( 'user', $user_id ) instead, exactly as aafm_sanitize_meta_value()
 * and aafm_sanitize_term_meta_value() already do for their object types.
 *
 * @param string $key            User-meta key (already validated/allowlisted by the caller).
 * @param mixed  $value          Raw value from input.
 * @param string $object_subtype The user's real object subtype (get_object_subtype( 'user',
 *                                $user_id )). Defaults to 'user', the value core resolves for
 *                                any user absent a get_object_subtype_user filter.
 * @return mixed|WP_Error Sanitized scalar, or error if non-scalar.
 */
function aafm_sanitize_user_meta_value( string $key, $value, string $object_subtype = 'user' ) {
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'aafm_user_meta_value_invalid', __( 'Only text, number, or boolean user meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	if ( is_string( $value ) ) {
		$value = aafm_sanitize_plain_text( $value );
	}
	$probe = sanitize_meta( $key, $value, 'user', $object_subtype );
	if ( ! is_scalar( $probe ) ) {
		return new WP_Error( 'aafm_user_meta_value_invalid', __( 'Only text, number, or boolean user meta values are supported.', 'agent-abilities-for-mcp' ) );
	}
	return $value;
}

/**
 * Shared term-meta gate: the term must be readable (exists in a public-allowlisted
 * taxonomy) AND the key must clear the hard-block + allowlist. Write/delete callbacks add
 * the per-object edit_term check on top of this (see the ability permission callbacks).
 * Callers act on the returned key, the one the gate validated, never the raw input.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{taxonomy: string, key: string}|WP_Error The validated taxonomy and key, or error.
 */
function aafm_validate_term_meta_request( array $input ) {
	$taxonomy = aafm_validate_taxonomy( isset( $input['taxonomy'] ) ? (string) $input['taxonomy'] : 'category' );
	if ( is_wp_error( $taxonomy ) ) {
		return $taxonomy;
	}
	$term_id = isset( $input['term_id'] ) ? absint( $input['term_id'] ) : 0;
	if ( $term_id < 1 || ! aafm_exact_object( 'term', $term_id, $taxonomy ) instanceof WP_Term ) {
		return aafm_generic_error();
	}
	$key = aafm_validate_term_meta_key( isset( $input['meta_key'] ) ? (string) $input['meta_key'] : '' );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	return array(
		'taxonomy' => $taxonomy,
		'key'      => $key,
	);
}

/**
 * Resolve a post type's cap object and whether it uses core's meta-cap mapping.
 *
 * The Tier-1 cap keys (edit_post, delete_post, publish_posts, read_private_posts) are
 * guaranteed present on ->cap across every registration style. `mapped` reflects
 * map_meta_cap: when false, per-object edit_post/delete_post checks degrade to a bare
 * singular primitive with no author/status containment - the footgun the write gates refuse.
 *
 * @param string $type Post type slug.
 * @return array{object: ?WP_Post_Type, mapped: bool}
 */
function aafm_type_caps( string $type ): array {
	$obj = get_post_type_object( $type );
	return array(
		'object' => $obj instanceof WP_Post_Type ? $obj : null,
		'mapped' => $obj instanceof WP_Post_Type && (bool) $obj->map_meta_cap,
	);
}

/**
 * Whether the current user may READ a single object of its type through the content abilities.
 *
 * Type must clear the floor AND the allowlist. Public-status objects use the cap-free fast
 * path (matches the list reads). A non-public status is readable only on a map_meta_cap type,
 * via that type's own per-object edit cap; non-mapped non-public reads are denied.
 *
 * @param WP_Post $post Target object.
 * @return bool
 */
function aafm_can_read_post_object( WP_Post $post ): bool {
	if ( is_wp_error( aafm_validate_post_type( $post->post_type ) ) ) {
		return false;
	}
	if ( in_array( $post->post_status, get_post_stati( array( 'public' => true ) ), true ) ) {
		return true;
	}
	$caps = aafm_type_caps( $post->post_type );
	if ( ! $caps['mapped'] || ! $caps['object'] instanceof WP_Post_Type ) {
		return false;
	}
	return aafm_user_can_checked( (string) $caps['object']->cap->edit_post, $post->ID );
}

/**
 * Whether the current user may EDIT a single object through the content abilities: true or
 * false, or null when a metadata load in the capability check failed. The same rule as
 * aafm_can_edit_post_object(), for a caller that counts a failed check apart from a denial.
 *
 * @param WP_Post $post Target object.
 * @return bool|null
 */
function aafm_can_edit_post_object_state( WP_Post $post ): ?bool {
	$caps = aafm_writable_type_caps( $post );
	return null === $caps ? false : aafm_user_can_checked_state( (string) $caps->cap->edit_post, $post->ID );
}

/**
 * Whether the current user may EDIT a single object through the content abilities.
 *
 * Type must clear the floor AND the allowlist AND be map_meta_cap===true (Q5 write-safety).
 * For a non-mapped type the write is refused outright rather than trusting a degraded
 * per-object cap that can fail OPEN. For post/page (mapped) this resolves to today's
 * current_user_can( 'edit_post'/'edit_page', $id ) - zero behaviour change. False when a
 * metadata load in the check failed; see aafm_can_edit_post_object_state().
 *
 * @param WP_Post $post Target object.
 * @return bool
 */
function aafm_can_edit_post_object( WP_Post $post ): bool {
	return true === aafm_can_edit_post_object_state( $post );
}

/**
 * The tool a content type has of its own for one verb, or '' when it has none.
 *
 * Pages, products, events, venues, organizers and GeoDirectory listings have dedicated tools. A generic post tool must not reach them while that tool
 * is off, or switching it off would not mean what the owner expects. A tool missing from the live
 * registry counts as none, so a theme's own `product` type on a site without WooCommerce is not held
 * by a tool that cannot exist there.
 *
 * @param string $post_type Post type.
 * @param string $verb      One of update, trash, delete.
 * @return string Ability name, or ''.
 */
function aafm_type_own_tool( string $post_type, string $verb ): string {
	$map = array(
		'page'            => array(
			'update' => 'aafm/update-page',
			'trash'  => 'aafm/trash-page',
			'delete' => 'aafm/delete-page',
		),
		'post'            => array(
			'update' => 'aafm/update-post',
			'trash'  => 'aafm/trash-post',
			'delete' => 'aafm/delete-post',
		),
		'product'         => array(
			'update' => 'aafm/wc-update-product',
			'trash'  => 'aafm/wc-delete-product',
			'delete' => 'aafm/wc-delete-product',
		),
		// The Events Calendar's delete tool trashes, so it holds trash only; GeoDirectory and the
		// venue and organizer types have an update tool and nothing else.
		'tribe_events'    => array(
			'update' => 'aafm/tec-update-event',
			'trash'  => 'aafm/tec-delete-event',
		),
		'tribe_venue'     => array( 'update' => 'aafm/tec-update-venue' ),
		'tribe_organizer' => array( 'update' => 'aafm/tec-update-organizer' ),
		'gd_place'        => array( 'update' => 'aafm/geodirectory-update-listing' ),
	);
	$tool = $map[ $post_type ][ $verb ] ?? '';
	return '' !== $tool && isset( aafm_get_abilities_registry()[ $tool ] ) ? $tool : '';
}

/**
 * Whether a generic post tool may reach this object, given the object type's own tool.
 *
 * True for the tool's home type, so a post tool never depends on its own switch. Otherwise true when
 * the type has no tool of its own, or when that tool is enabled and allowed for this principal (the
 * same role, connection and preset narrowing the call itself passes through).
 *
 * @param WP_Post $post      Target object.
 * @param string  $verb      One of update, trash, delete.
 * @param string  $home_type The calling tool's own type ('post'), or '' to check every type.
 * @return bool
 */
function aafm_post_tool_reach_allowed( WP_Post $post, string $verb, string $home_type = 'post' ): bool {
	if ( $post->post_type === $home_type ) {
		return true;
	}
	$own = aafm_type_own_tool( $post->post_type, $verb );
	if ( '' === $own ) {
		return true;
	}
	return aafm_is_ability_enabled( $own )
		&& aafm_ability_allowed_for_principal( $own, get_current_user_id(), aafm_oauth_current_client_id() );
}

/**
 * Whether a denied call was refused by the reach rule rather than by a WordPress capability.
 *
 * Used only to label the Activity Log row; it never decides access.
 *
 * @param string              $name  Ability name.
 * @param array<string,mixed> $input The call's input.
 * @return bool
 */
function aafm_post_tool_reach_refused( string $name, array $input ): bool {
	$tools = array(
		'aafm/update-post'     => array( 'update', 'post' ),
		'aafm/replace-in-post' => array( 'update', 'post' ),
		'aafm/replace-block'   => array( 'update', 'post' ),
		'aafm/trash-post'      => array( 'trash', 'post' ),
		'aafm/delete-post'     => array( 'delete', 'post' ),
		'aafm/update-cpt-item' => array( 'update', '' ),
	);
	if ( ! isset( $tools[ $name ] ) ) {
		return false;
	}
	$id   = isset( $input['post_id'] ) && is_numeric( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
	$post = $id ? aafm_exact_object( 'post', $id ) : null;
	if ( ! $post instanceof WP_Post ) {
		return false;
	}
	// A user the capability check also refuses is labelled for that, since turning the type's own
	// tool on would not let the call through.
	$capable = 'update' === $tools[ $name ][0] ? aafm_can_edit_post_object( $post ) : aafm_can_delete_post_object( $post );
	return $capable && ! aafm_post_tool_reach_allowed( $post, $tools[ $name ][0], $tools[ $name ][1] );
}

/**
 * Whether the current user may remove a single object through the content abilities -
 * covers both trashing and permanent deletion. The delete_post meta-cap gate is the same
 * for either path, so the trash/page abilities and the permanent delete-post/delete-page
 * abilities share this check.
 *
 * Same floor + allowlist + map_meta_cap gate as edit; uses the type's own delete cap.
 *
 * @param WP_Post $post Target object.
 * @return bool
 */
function aafm_can_delete_post_object( WP_Post $post ): bool {
	$caps = aafm_writable_type_caps( $post );
	return null !== $caps && aafm_user_can_checked( (string) $caps->cap->delete_post, $post->ID );
}

/**
 * Whether the current user has a capability on one object, with the metadata map_meta_cap()
 * reads for it loaded failure-aware: true or false, or null when a load failed.
 *
 * Core's map_meta_cap() decides some post capabilities from metadata: a trashed post's own
 * `_wp_trash_meta_status`, and an attachment parent's through get_post_status(). A map_meta_cap
 * filter can decide a user or term capability from that object's metadata too; WooCommerce reads
 * a target user's roles. Core reads an empty value when such a load fails, which can grant more
 * than the stored data allows. This runs current_user_can() inside aafm_with_checked_reads() and
 * returns null when a load failed. On a healthy database the answer is the one current_user_can()
 * gives.
 *
 * With $object_type 'user', the user is first loaded exactly inside the same scope, because
 * building a WP_User loads its metadata. A user that does not load gives null unless a query finds
 * its row absent; a user whose row is certainly absent is checked as before.
 *
 * Never call inside an aafm_with_checked_reads() build: scopes do not nest.
 *
 * @param string $cap         Capability.
 * @param int    $object_id   Post, comment, user or term id the capability is checked on.
 * @param string $object_type 'user' when $object_id is a user; '' otherwise.
 * @return bool|null
 */
function aafm_user_can_checked_state( string $cap, int $object_id, string $object_type = '' ): ?bool {
	$result = aafm_with_checked_reads(
		static function () use ( $cap, $object_id, $object_type ): array {
			if ( 'user' === $object_type && ! aafm_exact_object( 'user', $object_id ) instanceof WP_User && ! aafm_object_absent( 'user', $object_id ) ) {
				return array( 'can' => null );
			}
			return array( 'can' => current_user_can( $cap, $object_id ) );
		},
		aafm_generic_error()
	);
	return is_wp_error( $result ) ? null : $result['can'];
}

/**
 * Whether the current user has a capability on one object, false when a metadata load failed.
 * See aafm_user_can_checked_state().
 *
 * Never call inside an aafm_with_checked_reads() build: scopes do not nest.
 *
 * @param string $cap         Capability.
 * @param int    $object_id   Post, comment, user or term id the capability is checked on.
 * @param string $object_type 'user' when $object_id is a user; '' otherwise.
 * @return bool
 */
function aafm_user_can_checked( string $cap, int $object_id, string $object_type = '' ): bool {
	return true === aafm_user_can_checked_state( $cap, $object_id, $object_type );
}

/**
 * Load the metadata of a list of posts into the cache inside a checked-read scope: the one query
 * WP_Query runs with update_post_meta_cache on, for a list whose rows are then checked one by one.
 * When the query fails nothing is cached, and each later capability check loads its own post's
 * metadata in its own scope.
 *
 * Never call inside an aafm_with_checked_reads() build: scopes do not nest.
 *
 * @param int[] $post_ids Post ids.
 */
function aafm_prime_post_meta_checked( array $post_ids ): void {
	aafm_with_checked_reads(
		static function () use ( $post_ids ): array {
			update_postmeta_cache( $post_ids );
			return array();
		},
		aafm_generic_error()
	);
}

/**
 * Shared write-eligibility resolver: returns the cap object only when the post's type is
 * exposed (floor + allowlist) AND map_meta_cap===true. Null means "refuse the write".
 *
 * @param WP_Post $post Target object.
 * @return WP_Post_Type|null
 */
function aafm_writable_type_caps( WP_Post $post ): ?WP_Post_Type {
	if ( is_wp_error( aafm_validate_post_type( $post->post_type ) ) ) {
		return null;
	}
	$caps = aafm_type_caps( $post->post_type );
	if ( ! $caps['mapped'] || ! $caps['object'] instanceof WP_Post_Type ) {
		return null;
	}
	return $caps['object'];
}

/**
 * Validate a taxonomy against the public allow-list.
 *
 * @param string $taxonomy Requested taxonomy.
 * @return string|WP_Error Sanitized taxonomy, or error if not allowed.
 */
function aafm_validate_taxonomy( string $taxonomy ) {
	$taxonomy = sanitize_key( $taxonomy );
	$allowed  = get_taxonomies( array( 'public' => true ), 'names' );
	if ( ! in_array( $taxonomy, $allowed, true ) ) {
		return new WP_Error( 'aafm_invalid_taxonomy', __( 'Unsupported taxonomy.', 'agent-abilities-for-mcp' ) );
	}
	return $taxonomy;
}

/**
 * Validate a list of term IDs for a single taxonomy, returning the sanitized IDs.
 *
 * Enforces, in order: the taxonomy clears the public allow-list (aafm_validate_taxonomy);
 * the current (agent) user holds that taxonomy's assign_terms cap; every ID is a positive
 * integer; every ID is an EXISTING term that belongs to THIS taxonomy (rejects nonexistent
 * and cross-taxonomy IDs). Pure - performs no writes - so the caller can validate the whole
 * enrichment payload before mutating anything.
 *
 * @param string           $taxonomy Requested taxonomy slug.
 * @param array<int,mixed> $term_ids Candidate term IDs.
 * @return list<int>|WP_Error Sanitized, validated IDs, or a generic error on any failure.
 */
function aafm_validate_term_ids_for_taxonomy( string $taxonomy, array $term_ids ) {
	$tax = aafm_validate_taxonomy( $taxonomy );
	if ( is_wp_error( $tax ) ) {
		return $tax;
	}

	$tax_object = get_taxonomy( $tax );
	if ( ! $tax_object instanceof WP_Taxonomy
		|| ! current_user_can( (string) $tax_object->cap->assign_terms ) ) {
		return aafm_generic_error();
	}

	$clean = array();
	foreach ( $term_ids as $raw ) {
		$id = absint( $raw );
		if ( $id < 1 ) {
			return aafm_generic_error();
		}
		$term = aafm_exact_object( 'term', $id, $tax );
		if ( ! $term instanceof WP_Term ) {
			return aafm_generic_error();
		}
		$clean[] = $id;
	}

	return $clean;
}

/**
 * Validate a featured-media id: it must resolve to a real attachment post.
 *
 * Edit access to the PARENT post is already enforced by the calling ability's
 * permission gate (create holds edit_posts/publish_posts; update runs
 * aafm_can_edit_post_object), and set_post_thumbnail writes _thumbnail_id on that
 * parent - so the only new check here is that the id is genuinely an attachment.
 *
 * @param mixed $attachment_id Candidate attachment id.
 * @return int|WP_Error The sanitized attachment id, or a generic error.
 */
function aafm_validate_featured_attachment_id( $attachment_id ) {
	$id  = absint( $attachment_id );
	$att = $id ? aafm_exact_object( 'post', $id ) : null;
	// Must be a real attachment AND an image - the dedicated set-featured-image ability
	// also requires wp_attachment_is_image(), so this enrichment path agrees with it and
	// rejects non-image attachments (PDFs, audio, video, etc.).
	if ( ! $att instanceof WP_Post || 'attachment' !== $att->post_type || ! wp_attachment_is_image( $id ) ) {
		return aafm_generic_error();
	}
	return $id;
}

/**
 * Validate + pre-sanitize a meta write payload.
 *
 * Each key passes aafm_validate_meta_key() (allow-list AND hard-block floor); each value
 * passes aafm_sanitize_meta_value() (scalar-only). Returns a key => sanitized-value map
 * ready for update_post_meta(), or a generic error on the first bad key/value so the caller
 * can reject the whole write before mutating. Both the key failure and the value failure
 * collapse to the same non-distinguishing generic error (mirrors aafm_exec_update_post_meta
 * and the helpers.php meta-key doctrine: a caller cannot tell "blocked" from "not allowlisted"
 * from "non-scalar value").
 *
 * @param array<string,mixed> $meta      Raw meta object from input.
 * @param string              $post_type The post's real (or, for a create, about-to-be-assigned)
 *                                       post type. Threaded through to
 *                                       aafm_sanitize_meta_value() so its coercion-to-array probe
 *                                       is not blind to a sanitize_callback registered for a
 *                                       non-'post' post type.
 * @return array<string,mixed>|WP_Error Sanitized key=>value map, or error.
 */
function aafm_validate_meta_payload( array $meta, string $post_type = 'post' ) {
	$clean = array();
	foreach ( $meta as $raw_key => $raw_value ) {
		$key = aafm_validate_meta_key( (string) $raw_key );
		if ( is_wp_error( $key ) ) {
			return aafm_generic_error();
		}
		$value = aafm_sanitize_meta_value( $key, $raw_value, $post_type );
		if ( is_wp_error( $value ) ) {
			return aafm_generic_error();
		}
		$clean[ $key ] = $value;
	}
	return $clean;
}

/**
 * Validate the optional write-enrichment fields (terms, featured_media, meta) up front.
 *
 * Returns a normalized bundle of ALREADY-VALIDATED data ready for
 * aafm_apply_write_enrichment(), or the first WP_Error. Absent fields are normalized to
 * empty so the apply step is a no-op for them. Validating everything here - before any row
 * is mutated - is what makes the write reject bad input cleanly: a bad taxonomy/term/
 * attachment/meta key aborts the whole call rather than half-applying. ('slug' is NOT handled
 * here; it is folded into the postarr by the create/update path so it lands in the same atomic
 * row write.)
 *
 * @param array<string,mixed> $input     Raw ability input.
 * @param string              $post_type The target post's real (create: about-to-be-assigned)
 *                                       post type, threaded through to aafm_validate_meta_payload()
 *                                       - see its docblock.
 * @return array{terms:array<string,list<int>>,featured_media:int,meta:array<string,mixed>}|WP_Error
 */
function aafm_validate_write_enrichment( array $input, string $post_type = 'post' ) {
	$bundle = array(
		'terms'          => array(),
		'featured_media' => 0,
		'meta'           => array(),
	);

	if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
		foreach ( $input['terms'] as $taxonomy => $term_ids ) {
			$ids = aafm_validate_term_ids_for_taxonomy( (string) $taxonomy, is_array( $term_ids ) ? $term_ids : array() );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			$bundle['terms'][ sanitize_key( (string) $taxonomy ) ] = $ids;
		}
	}

	if ( isset( $input['featured_media'] ) ) {
		$att = aafm_validate_featured_attachment_id( $input['featured_media'] );
		if ( is_wp_error( $att ) ) {
			return $att;
		}
		$bundle['featured_media'] = $att;
	}

	if ( isset( $input['meta'] ) && is_array( $input['meta'] ) ) {
		$meta = aafm_validate_meta_payload( $input['meta'], $post_type );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}
		$bundle['meta'] = $meta;
	}

	return $bundle;
}

/**
 * Apply a PRE-VALIDATED enrichment bundle to an existing post.
 *
 * This step is NOT transactional and does NOT roll back the post row. Because every value in
 * the bundle was already checked by aafm_validate_write_enrichment(), the apply cannot fail
 * ON BAD INPUT - there is no malformed taxonomy/term/attachment/meta left to reject. It can
 * still encounter a late, environmental failure (a save_post hook, or a TOCTOU race that
 * deletes a just-validated term), and when it does the post row stays written: the create/
 * update has already committed the core fields before this runs.
 *
 * A failed enrichment write does not fail the call: the post is already saved, so each field
 * reports its own outcome instead, and re-calling the write retries it. Terms report the
 * wp_set_post_terms() result per taxonomy, the featured image the _thumbnail_id row read after
 * set_post_thumbnail(), and meta goes through aafm_meta_set_group(), one status per key.
 *
 * @param int                                                                              $post_id Target post id.
 * @param array{terms:array<string,list<int>>,featured_media:int,meta:array<string,mixed>} $bundle  Validated bundle.
 * @return array<string,mixed> {terms?: {taxonomy: status}, featured_media?: status, meta?: {key: status}},
 *                             holding only the parts the bundle carried; empty when it carried none.
 */
function aafm_apply_write_enrichment( int $post_id, array $bundle ): array {
	$outcome = array();

	if ( array() !== $bundle['terms'] ) {
		$terms = array();
		foreach ( $bundle['terms'] as $taxonomy => $ids ) {
			// Replace, not append ($append=false): the documented contract is that `terms`
			// REPLACES existing terms for that taxonomy.
			$set                         = wp_set_post_terms( $post_id, $ids, $taxonomy );
			$terms[ (string) $taxonomy ] = ( is_wp_error( $set ) || false === $set ) ? AAFM_WRITE_REFUSED : AAFM_WRITE_WRITTEN;
		}
		$outcome['terms'] = (object) $terms;
	}

	if ( $bundle['featured_media'] > 0 ) {
		// set_post_thumbnail() returns false both for a failure and for the image already being
		// the thumbnail, and true both for a write a filter vetoed and for the delete it makes when
		// the image cannot render. So the status comes from the _thumbnail_id row read after the
		// call: a failed read is unconfirmed, a row that does not hold the id is refused.
		$set = set_post_thumbnail( $post_id, $bundle['featured_media'] );
		$row = aafm_meta_row( 'post', $post_id, '_thumbnail_id' );
		if ( ! $row['ok'] ) {
			$outcome['featured_media'] = AAFM_WRITE_UNCONFIRMED;
		} elseif ( ! $row['exists'] || ! aafm_stored_id_matches( $row['value'], $bundle['featured_media'] ) ) {
			$outcome['featured_media'] = AAFM_WRITE_REFUSED;
		} else {
			$outcome['featured_media'] = false !== $set ? AAFM_WRITE_WRITTEN : AAFM_WRITE_UNCHANGED;
		}
	}

	if ( array() !== $bundle['meta'] ) {
		$group = aafm_meta_set_group( 'post', $post_id, $bundle['meta'], (string) get_object_subtype( 'post', $post_id ) );
		$meta  = array();
		foreach ( array_keys( $bundle['meta'] ) as $key ) {
			$key          = (string) $key;
			$meta[ $key ] = is_wp_error( $group ) ? AAFM_WRITE_REFUSED : $group['keys'][ $key ]['status'];
		}
		// An object, so a map keyed '0' or '1' encodes as a JSON object, never a list.
		$outcome['meta'] = (object) $meta;
	}

	return $outcome;
}

/**
 * Validate a post status against a strict allow-list.
 *
 * Blocks 'any' and prevents a non-privileged caller from widening visibility to
 * private/draft/etc.
 *
 * @param string $status           Requested status.
 * @param bool   $can_read_private Whether the caller may read non-public statuses.
 * @return string|WP_Error Sanitized status, or error if not allowed.
 */
function aafm_validate_post_status( string $status, bool $can_read_private ) {
	$status = sanitize_key( $status );

	// Public statuses come from core (covers custom public statuses), not a hardcoded list.
	$public_statuses  = array_values( get_post_stati( array( 'public' => true ) ) );
	$private_statuses = array( 'draft', 'pending', 'future', 'private' );

	if ( in_array( $status, $public_statuses, true ) ) {
		return $status;
	}
	if ( in_array( $status, $private_statuses, true ) && $can_read_private ) {
		return $status;
	}
	// 'any', 'trash', 'auto-draft', 'inherit', and unknown values are always rejected -
	// this is the no-`status=any`-widening guard.
	return new WP_Error( 'aafm_invalid_status', __( 'Unsupported or unauthorized post status.', 'agent-abilities-for-mcp' ) );
}

/**
 * Whether a list of this status and type must be limited to the current user's own items.
 *
 * The read_private_posts capability admits draft, pending and future, but WordPress only lets a
 * user see other people's unpublished items when they may edit them. A list therefore keeps
 * someone else's draft, pending or scheduled item only for a user holding that type's
 * edit_others_posts.
 * The private status keeps its meaning: read_private_posts is exactly the capability for it.
 *
 * @param string       $status Validated status.
 * @param WP_Post_Type $type   Post type object.
 * @return bool
 */
function aafm_status_needs_own_posts_only( string $status, WP_Post_Type $type ): bool {
	return in_array( $status, array( 'draft', 'pending', 'future' ), true )
		&& ! current_user_can( (string) $type->cap->edit_others_posts );
}

/**
 * Whether a requested status requires this content type's publish capability to set.
 *
 * Mirrors core's own gate: WP_REST_Posts_Controller::handle_status_param() requires
 * publish_posts for 'publish', 'future', AND 'private' alike - WordPress has no separate
 * "set post private" capability, the post-edit screen only offers the Private radio when
 * current_user_can( $post_type_object->cap->publish_posts ) (wp-admin/includes/meta-boxes.php,
 * post_submit_meta_box()). 'future' is scheduling, not a public status in core's own registry
 * (get_post_stati()), which is why a plain public-status check misses it; it is listed
 * explicitly here for that reason. A custom public status another plugin registers
 * (register_post_status( 'featured', array( 'public' => true ) )) is also treated as
 * publish-equivalent via core's public-status registry - core's own REST handling leaves an
 * unrecognized custom status ungated (falls to its `default` case), so gating it here is a
 * deliberate strengthening, not a widening. 'draft' and 'pending' need no extra authority:
 * every caller reaching this function already cleared at least edit_posts.
 *
 * @param string        $status          Requested status (raw; sanitized here).
 * @param string[]|null $public_statuses The caller's already-computed public-status list
 *                                       (from get_post_stati(array('public'=>true))), when it
 *                                       has one. Pass it through to avoid recomputing the same
 *                                       core lookup more than once in the same request. Null
 *                                       (the default) computes it here, unchanged from before.
 * @return bool True when the status requires the type's publish capability.
 */
function aafm_status_requires_publish_cap( string $status, ?array $public_statuses = null ): bool {
	$status = sanitize_key( $status );
	if ( in_array( $status, array( 'future', 'private' ), true ) ) {
		return true;
	}
	if ( null === $public_statuses ) {
		$public_statuses = array_values( get_post_stati( array( 'public' => true ) ) );
	}
	return in_array( $status, $public_statuses, true );
}

/**
 * A post's GMT date as core REST reports it: WordPress stores a zero GMT date on a draft until it
 * is published, so a zero value is reported as the GMT form of the local date instead.
 *
 * @param string $gmt   Stored GMT date.
 * @param string $local Stored local date.
 * @return string
 */
function aafm_post_gmt_date( string $gmt, string $local ): string {
	return '0000-00-00 00:00:00' === $gmt ? get_gmt_from_date( $local ) : $gmt;
}

/**
 * Reduce a post to a safe, public-facing shape.
 *
 * @param WP_Post $post Post object.
 * @return array<string,mixed>
 */
function aafm_redact_post( WP_Post $post ): array {
	$shape = array(
		'id'           => (int) $post->ID,
		'title'        => get_the_title( $post ),
		'status'       => $post->post_status,
		'type'         => $post->post_type,
		'slug'         => $post->post_name,
		'excerpt'      => has_excerpt( $post ) ? get_the_excerpt( $post ) : '',
		'link'         => (string) get_permalink( $post ),
		'author_id'    => (int) $post->post_author,
		'date_gmt'     => aafm_post_gmt_date( $post->post_date_gmt, $post->post_date ),
		'modified_gmt' => aafm_post_gmt_date( $post->post_modified_gmt, $post->post_modified ),
	);

	if ( 'page' === $post->post_type ) {
		$shape['parent_id'] = (int) $post->post_parent;
		$shape['template']  = aafm_page_template_value( $post );
	}

	$lang = aafm_wpml_post_language( (int) $post->ID );
	if ( null !== $lang ) {
		$shape['lang'] = $lang;
	}

	return $shape;
}

/**
 * Collect a post's terms grouped by taxonomy, restricted to public taxonomies
 * registered for the post's type. Empty taxonomies are omitted.
 *
 * @param WP_Post $post Post object.
 * @return array<string,array<int,array<string,mixed>>>
 */
function aafm_post_terms_grouped( WP_Post $post ): array {
	$grouped    = array();
	$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );

	foreach ( $taxonomies as $tax_name => $tax ) {
		if ( ! ( $tax instanceof WP_Taxonomy ) || ! $tax->public ) {
			continue;
		}
		$terms = get_the_terms( $post, $tax_name );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			continue;
		}
		$grouped[ $tax_name ] = array_map(
			static function ( WP_Term $term ): array {
				return array(
					'id'   => (int) $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				);
			},
			$terms
		);
	}

	return $grouped;
}

/**
 * JSON-schema property fragment describing the enriched rich-post output shape.
 * Shared by every read getter's output_schema so the contract stays in one place.
 * Defined here in helpers.php (loaded before posts.php/pages.php/search.php) so
 * every ability file can reference it regardless of include order.
 *
 * @return array<string,mixed>
 */
function aafm_rich_post_output_properties(): array {
	return array(
		'id'              => array( 'type' => 'integer' ),
		'title'           => array( 'type' => 'string' ),
		'status'          => array( 'type' => 'string' ),
		'type'            => array( 'type' => 'string' ),
		'slug'            => array( 'type' => 'string' ),
		'lang'            => array(
			'type'        => 'string',
			'description' => __( 'WPML language code of this item. Present only when WPML is active.', 'agent-abilities-for-mcp' ),
		),
		'link'            => array( 'type' => 'string' ),
		'parent_id'       => array(
			'type'        => 'integer',
			'description' => __( 'Pages only: the parent page id, 0 for none.', 'agent-abilities-for-mcp' ),
		),
		'template'        => array(
			'type'        => 'string',
			'description' => __( 'Pages only: the page template (a file name on a classic theme, a template slug on a block theme), or "default".', 'agent-abilities-for-mcp' ),
		),
		'author_id'       => array( 'type' => 'integer' ),
		'author'          => array(
			'type'       => array( 'object', 'null' ),
			'properties' => array(
				'id'           => array( 'type' => 'integer' ),
				'display_name' => array( 'type' => 'string' ),
			),
		),
		'date_gmt'        => array( 'type' => 'string' ),
		'modified_gmt'    => array( 'type' => 'string' ),
		'content'         => array(
			'type'        => 'string',
			'description' => __( 'Present on single-post reads and when include_content=true; omitted for password-protected posts.', 'agent-abilities-for-mcp' ),
		),
		'content_length'  => array(
			'type'        => 'integer',
			'description' => __( 'Byte length of the raw stored content (strlen of post_content), present even when include_content is false so a caller can preflight size before a full fetch. Reported as 0 for a password-protected post, regardless of its real length.', 'agent-abilities-for-mcp' ),
		),
		'excerpt'         => array( 'type' => 'string' ),
		'excerpt_is_auto' => array(
			'type'        => 'boolean',
			'description' => __( 'True when the excerpt was generated by WordPress from the post body because the post has no excerpt of its own. False when the author wrote one, or for a password-protected post.', 'agent-abilities-for-mcp' ),
		),
		'terms'           => array(
			'type'                 => 'object',
			'additionalProperties' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer' ),
						'name' => array( 'type' => 'string' ),
						'slug' => array( 'type' => 'string' ),
					),
				),
			),
		),
		'featured_image'  => array(
			'type'       => array( 'object', 'null' ),
			'properties' => array(
				'id'  => array( 'type' => 'integer' ),
				'url' => array( 'type' => 'string' ),
				'alt' => array( 'type' => 'string' ),
			),
		),
		'meta'            => array(
			'type'                 => 'object',
			'additionalProperties' => true,
		),
	);
}

/**
 * Assemble the enriched, agent-facing post shape: the lean redactor base plus
 * content, excerpt, terms, author, featured image, and allowlisted meta.
 *
 * Read access is the caller's responsibility - every getter that calls this has
 * already cleared its permission_callback. This helper only shapes data.
 *
 * SECURITY: a password-protected post never exposes its body here - no raw or
 * rendered `content`, and no body-derived excerpt (Tasks 2-3). The single-post
 * read gate does not inspect post_password, so this is the chokepoint.
 *
 * Note: rendered output is best-effort - an MCP request has no full post context
 * (no setup_postdata / loop), so a third-party the_content filter that reads
 * get_the_ID()/$GLOBALS['post'] may behave oddly; content_format=raw returns the
 * deterministic stored markup.
 *
 * @param WP_Post             $post    Post object.
 * @param array<string,mixed> $options {
 *     Optional. Assembly options.
 *     @type string $content_format  'rendered' (default) or 'raw'.
 *     @type bool   $include_content Whether to include the heavy `content` field. Default true.
 * }
 * @return array<string,mixed>
 */
function aafm_rich_post( WP_Post $post, array $options = array() ): array {
	// Checked before anything below reads the post's metadata, so any metadata the capability
	// decision reads is loaded failure-aware. The meta values shaped below are read as in 1.7.5,
	// as pure reads.
	$can_edit_meta = aafm_can_edit_post_object( $post );
	$shape         = aafm_redact_post( $post );

	$format          = isset( $options['content_format'] ) && 'raw' === $options['content_format'] ? 'raw' : 'rendered';
	$include_content = ! array_key_exists( 'include_content', $options ) || (bool) $options['include_content'];

	// SECURITY: a password-protected post must never expose its body - not the raw
	// stored markup, not the rendered HTML, and not a body-derived excerpt. The
	// single-post read gate (aafm_can_read_post_object) admits any public-status
	// post without inspecting post_password, so this is the only place the body is
	// withheld. Mirrors the precedent in comments.php (gate on empty password).
	$is_protected = '' !== (string) $post->post_password;

	// Computed unconditionally, independent of include_content/content_format, so a caller can
	// preflight size before a full fetch even when include_content=false - the whole point of
	// this field. Reports 0 for a protected post rather than the real length, so it can never
	// become a side channel that leaks how much content a caller who cannot read it holds.
	$shape['content_length'] = $is_protected ? 0 : strlen( (string) $post->post_content );

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, applied so blocks/shortcodes render.
	$rendered = $is_protected ? '' : (string) apply_filters( 'the_content', $post->post_content );

	// A protected post returns no excerpt at all: a manual excerpt is often a teaser of the
	// protected body, and the auto-excerpt would be derived from it.
	$shape['excerpt_is_auto'] = false;
	if ( $is_protected ) {
		$shape['excerpt'] = '';
	} elseif ( has_excerpt( $post ) ) {
		$shape['excerpt'] = get_the_excerpt( $post );
	} else {
		$shape['excerpt_is_auto'] = true;
		// Delegate to core's own auto-excerpt mechanism (get_the_excerpt() -> core's
		// wp_trim_excerpt(), hooked on the get_the_excerpt filter) instead of hand-rolling it.
		// Reaching this branch already proves the post is not protected (the branch above
		// catches that case), so the "protected post placeholder" objection that keeps
		// get_the_excerpt() out of that branch does not apply here. get_the_excerpt( $post )
		// takes the post explicitly and threads it through get_the_content( '', false, $post ),
		// which only falls back to the global $post when its OWN argument is null - verified
		// against core source, and pinned by
		// RichPostTest::test_rich_post_auto_excerpt_belongs_to_the_passed_post_not_the_global().
		// That guarantee covers get_the_content()'s own fallback specifically, not every filter
		// wp_trim_excerpt() goes on to run: its apply_filters( 'the_content', $text ) pass still
		// executes core's own prepend_attachment(), which reads $GLOBALS['post'] with no argument
		// of its own. See this function's own top-level note above on that general class of risk -
		// unchanged by this delegation, since $rendered already ran the identical filter chain.
		// This also picks up excerpt_length/excerpt_more and strip_shortcodes()/
		// excerpt_remove_blocks()/excerpt_remove_footnotes() for free, none of which the
		// previous wp_trim_words( wp_strip_all_tags( $rendered ), 55 ) expression respected.
		$shape['excerpt'] = get_the_excerpt( $post );
	}

	if ( $include_content && ! $is_protected ) {
		$shape['content'] = 'raw' === $format ? (string) $post->post_content : $rendered;
	}

	// Cast an empty map so it encodes to "{}" per the declared object schema, never "[]".
	// A populated map is already string-keyed and encodes correctly, so it is left as an
	// array and stays array-accessible for callers. Cast here rather than inside
	// aafm_post_terms_grouped(), which is contracted to return array.
	$grouped        = aafm_post_terms_grouped( $post );
	$shape['terms'] = array() === $grouped ? (object) array() : $grouped;

	$author          = aafm_exact_object( 'user', (int) $post->post_author );
	$shape['author'] = $author instanceof WP_User
		? array(
			'id'           => (int) $author->ID,
			'display_name' => $author->display_name,
		)
		: null;

	$thumb_id                = aafm_exact_object( 'post', $post->ID ) instanceof WP_Post ? get_post_thumbnail_id( $post->ID ) : false;
	$shape['featured_image'] = $thumb_id
		? array(
			'id'  => (int) $thumb_id,
			'url' => (string) wp_get_attachment_url( $thumb_id ),
			'alt' => (string) aafm_meta_get( 'post', $thumb_id, '_wp_attachment_image_alt', true ),
		)
		: null;

	// SECURITY: the allowlisted post-meta block mirrors the data the dedicated
	// aafm/get-post-meta ability exposes, and that ability gates on edit_post. The
	// content reads (get-post/get-posts/get-pages) only gate on a read capability, so
	// surfacing allowlisted meta here unconditionally would leak editor-only meta to
	// any authenticated reader. Gate the block on the same per-object edit check the
	// meta ability uses; readers who cannot edit this post get no meta block at all.
	//
	// Edit permission is a DIFFERENT axis from the operator's meta
	// exposure policy, and this loop used to iterate aafm_allowed_meta_keys() directly -
	// the raw allow list, with no deny/deny-`*`/hard-block applied. An editable post with
	// an explicitly denied key, or a site with the deny-`*` kill switch on, still had that
	// key returned here even though the dedicated meta-reading abilities correctly refuse
	// it. Every candidate key now goes through aafm_validate_meta_key(), the same
	// chokepoint the bulk reader (aafm_exec_get_all_post_meta(), meta.php) already uses,
	// so hard-block/deny/deny-`*` are honoured here exactly as they are everywhere else.
	$meta = array();
	if ( $can_edit_meta ) {
		foreach ( aafm_allowed_meta_keys() as $meta_key ) {
			if ( ! is_string( aafm_validate_meta_key( (string) $meta_key ) ) ) {
				continue; // hard-blocked, denied, or deny-`*`: never surfaced here either.
			}
			$value = aafm_meta_get( 'post', $post->ID, (string) $meta_key, true );
			// Skip empty strings (absent keys) and never expose non-scalar blobs.
			if ( is_scalar( $value ) && '' !== $value ) {
				$meta[ $meta_key ] = $value;
			}
		}
	}
	// Same empty-map contract as terms above: the meta allowlist is empty by default, so
	// this is the common case on a stock install, not an edge case.
	$shape['meta'] = array() === $meta ? (object) array() : $meta;

	return $shape;
}

/**
 * Reduce a user to id, display name, email, roles, and post count.
 *
 * Email IS part of the shape by a locked decision (47- line 144): user reads expose
 * email by default, gated upstream by list_users + audited. Login and the password
 * hash are NEVER returned. Pass $post_count to use a pre-computed count (e.g. batched
 * via count_many_users_posts() over the whole listing) and avoid a per-user COUNT(*).
 * When null, the count is resolved individually - fine for single-user shapes.
 *
 * @param WP_User|false $user       User object.
 * @param int|null      $post_count Pre-computed post count, or null to resolve here.
 * @return array<string,mixed>|object
 */
function aafm_redact_user( $user, ?int $post_count = null ) {
	if ( ! $user instanceof WP_User ) {
		// Unreachable backstop, deliberately kept. This function has exactly two production
		// callers and neither can pass a non-WP_User: users.php:263 sits inside a foreach that
		// `continue`s on anything that is not a WP_User, and aafm_rich_user() below delegates
		// here only after its own instanceof guard has already returned. The reachable
		// get_userdata() call sites (users.php:412 and :647) enter through aafm_rich_user(),
		// not through this function, so its guard is the one that actually fires - see the
		// matching comment there. Kept anyway: a bare array() would encode as [] against the
		// 'user' => object declarations (users.php:170, :322, :465) if either caller's guard
		// were ever removed, while (object) array() encodes as {}. The native return type
		// widens from array to none so this branch can return a stdClass; PHP 7.4 has no union
		// return types to declare it precisely.
		return (object) array();
	}
	return array(
		'id'           => (int) $user->ID,
		'display_name' => $user->display_name,
		// LOCKED 2026-06-17: email is exposed by default in user reads, gated upstream
		// by list_users + audited (47- line 144). Login and password hash are NEVER returned.
		'email'        => $user->user_email,
		'roles'        => array_values( $user->roles ),
		'post_count'   => null !== $post_count ? $post_count : (int) count_user_posts( $user->ID ),
	);
}

/**
 * Rich single-user payload: the lean redacted shape PLUS registration date and bio.
 *
 * Intentionally NOT folded into aafm_redact_user(): that stays lean for the get-users
 * LIST. Login and password hash are never exposed (the lean redactor already omits them).
 *
 * @param WP_User|false $user       User object.
 * @param int|null      $post_count Pre-resolved post count, or null to compute.
 * @return array<string,mixed>|object
 */
function aafm_rich_user( $user, ?int $post_count = null ) {
	if ( ! $user instanceof WP_User ) {
		// Same reasoning as aafm_redact_user() above, and the same two genuinely reachable call
		// sites: users.php:412 and users.php:647 both pass get_userdata()'s result straight into
		// aafm_rich_user() with no instanceof guard, so a bare array() here would encode as []
		// against a declared object schema on an ordinary WP_User|false result, not just a
		// hypothetical future regression.
		return (object) array();
	}
	// $user is a real WP_User here, so aafm_redact_user() takes its non-empty branch and always
	// returns a plain array - the union return type only exists for that function's own
	// unreachable guard.
	/**
	 * Narrow the type so the array writes below type-check.
	 *
	 * @var array<string,mixed> $base
	 */
	$base               = aafm_redact_user( $user, $post_count );
	$base['registered'] = $user->user_registered;
	$base['bio']        = (string) aafm_meta_get( 'user', $user->ID, 'description', true );
	return $base;
}

/**
 * Reduce a comment to a safe shape - no email, no IP.
 *
 * @param WP_Comment|null $comment Comment object.
 * @return array<string,mixed>
 */
function aafm_redact_comment( $comment ): array {
	if ( ! $comment instanceof WP_Comment ) {
		return array();
	}
	return array(
		'id'          => (int) $comment->comment_ID,
		'post_id'     => (int) $comment->comment_post_ID,
		'author_name' => $comment->comment_author,
		'content'     => $comment->comment_content,
		'status'      => aafm_comment_status_string( $comment ),
		'date_gmt'    => $comment->comment_date_gmt,
		'parent'      => (int) $comment->comment_parent,
	);
}

/**
 * Wraps wp_get_comment_status(), naming WordPress's own 'post-trashed' value instead of silently
 * degrading to boolean false.
 *
 * When a post is trashed, wp_trash_post_comments() sets every one of its comments'
 * comment_approved to the literal string 'post-trashed', regardless of what the comment's own
 * status was beforehand. Core's own wp_get_comment_status() has no branch for that value and
 * falls through to `return false;`, so aafm_redact_comment() would emit `status: false` where
 * every other path emits a string - a wire-shape inconsistency an agent has no principled way to
 * interpret (is it "unknown"? "moderation failed"? there's no way to tell from a bare false).
 * 'post-trashed' is accurate (the comment itself was never trashed, its parent post was) and
 * matches the literal WordPress already uses internally, so it costs nothing to hand back
 * verbatim instead of inventing a new vocabulary. Every other status value core recognizes
 * passes through unchanged.
 *
 * @param WP_Comment|int $comment Comment object or id.
 * @return string
 */
function aafm_comment_status_string( $comment ): string {
	$status = wp_get_comment_status( $comment );
	if ( false !== $status ) {
		return (string) $status;
	}

	$comment_object = $comment instanceof WP_Comment ? $comment : aafm_exact_object( 'comment', (int) $comment );
	if ( $comment_object instanceof WP_Comment && 'post-trashed' === $comment_object->comment_approved ) {
		return 'post-trashed';
	}

	// wp_get_comment_status() can also fall through to false for a comment_approved value core
	// does not recognize at all (not one of 1/0/spam/trash/post-trashed) - e.g. a custom value a
	// third-party plugin wrote. Report it verbatim rather than fabricating a status string with no
	// basis, still keeping the wire type a string per the schema. 'unknown' is the last resort for
	// a comment that cannot be resolved at all; since 1.6.2, moderate-comment errors before
	// reaching it when the comment vanished mid-write, so no first-party path surfaces it today.
	return $comment_object instanceof WP_Comment ? (string) $comment_object->comment_approved : 'unknown';
}

/**
 * Reduce a term to a safe, public-facing shape.
 *
 * @param WP_Term $term Term object.
 * @return array<string,mixed>
 */
function aafm_redact_term( WP_Term $term ): array {
	return array(
		'id'          => (int) $term->term_id,
		'name'        => $term->name,
		'slug'        => $term->slug,
		'taxonomy'    => $term->taxonomy,
		'parent'      => (int) $term->parent,
		'count'       => (int) $term->count,
		'description' => $term->description,
	);
}

/**
 * Reduce an attachment to a safe inventory shape (public URL/alt/mime/dims only).
 *
 * @param WP_Post $attachment Attachment post.
 * @return array<string,mixed>
 */
function aafm_redact_media( WP_Post $attachment ): array {
	$meta = wp_get_attachment_metadata( $attachment->ID );
	return array(
		'id'        => (int) $attachment->ID,
		'title'     => get_the_title( $attachment ),
		'mime_type' => $attachment->post_mime_type,
		'url'       => (string) wp_get_attachment_url( $attachment->ID ),
		'alt'       => (string) aafm_meta_get( 'post', $attachment->ID, '_wp_attachment_image_alt', true ),
		'width'     => isset( $meta['width'] ) ? (int) $meta['width'] : null,
		'height'    => isset( $meta['height'] ) ? (int) $meta['height'] : null,
	);
}

/**
 * Build the RICH single-item media payload: the lean redact_media fields PLUS
 * caption, description, GMT date, byte filesize, parent id, and a per-size map.
 *
 * Intentionally NOT folded into aafm_redact_media(): that redactor stays lean for
 * the get-media LIST, which must not carry this extra weight. As with the lean
 * shape, the absolute server file path and uploader PII are never exposed - only
 * the public URL(s).
 *
 * @param WP_Post $attachment Attachment post.
 * @return array<string,mixed>
 */
function aafm_media_item_payload( WP_Post $attachment ): array {
	$base = aafm_redact_media( $attachment );
	$meta = wp_get_attachment_metadata( $attachment->ID );

	// Filesize in bytes: prefer the value already in attachment metadata, else stat
	// the file. wp_filesize() returns 0 if the path is unreadable; never expose the path.
	$filesize = isset( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
	if ( 0 === $filesize ) {
		$path     = get_attached_file( $attachment->ID );
		$filesize = is_string( $path ) && '' !== $path ? (int) wp_filesize( $path ) : 0;
	}

	// Per-size map: each registered intermediate size plus 'full', resolved to a
	// public { url, width, height }. Sizes that don't exist for this attachment are skipped.
	$sizes = array();
	foreach ( array_merge( get_intermediate_image_sizes(), array( 'full' ) ) as $size ) {
		$src = wp_get_attachment_image_src( $attachment->ID, $size );
		if ( is_array( $src ) && ! empty( $src[0] ) ) {
			$sizes[ $size ] = array(
				'url'    => (string) $src[0],
				'width'  => (int) $src[1],
				'height' => (int) $src[2],
			);
		}
	}

	return array_merge(
		$base,
		array(
			'caption'     => (string) $attachment->post_excerpt,
			'description' => (string) $attachment->post_content,
			'date_gmt'    => (string) $attachment->post_date_gmt,
			'filesize'    => $filesize,
			'parent'      => (int) $attachment->post_parent,
			// wp_get_attachment_image_src() never returns a truthy value for a non-image
			// attachment (PDF, zip, audio), so $sizes stays array() and encodes as [] for every
			// non-image while an image encodes as {} - the same class as issue #81. Nothing
			// rejects this today because the three 'media' => object output schemas in media.php
			// declare it as a bare type:object with no nested properties, but fix it anyway: the
			// moment anyone adds a 'sizes' property to that schema, this becomes a live violation.
			'sizes'       => array() === $sizes ? (object) $sizes : $sizes,
		)
	);
}

/**
 * Reduce a revision to a safe, metadata-only shape. Deliberately omits post_content,
 * excerpt, and link - the plugin never exposes raw bodies; revision diffs/content are a
 * post-launch change-history concern.
 *
 * @param WP_Post $revision Revision post.
 * @return array<string,mixed>
 */
function aafm_redact_revision( WP_Post $revision ): array {
	return array(
		'id'           => (int) $revision->ID,
		'post_id'      => (int) $revision->post_parent,
		'author_id'    => (int) $revision->post_author,
		'date_gmt'     => aafm_post_gmt_date( $revision->post_date_gmt, $revision->post_date ),
		'modified_gmt' => aafm_post_gmt_date( $revision->post_modified_gmt, $revision->post_modified ),
		'title'        => get_the_title( $revision ),
	);
}

/**
 * Build the get-revision payload: the lean metadata shape plus the revision's body
 * content, excerpt, and an optional diff. This is intentionally NOT folded into
 * aafm_redact_revision(): that redactor stays metadata-only for list-revisions, which
 * must never carry body content.
 *
 * SECURITY: when the parent post is password-protected, the body, excerpt, and diff are
 * withheld - the metadata shape still returns, but content is '' for both rendered and
 * content_format=raw, and diff is null. This matches aafm_rich_post()'s chokepoint for
 * live content getters so a protected body can't leak through revision history. For a
 * normal (non-protected) post the Wave-1 enrichment is unchanged.
 *
 * Note: rendered output is best-effort - an MCP request has no full post context
 * (no setup_postdata / loop), so a third-party the_content filter that reads
 * get_the_ID()/$GLOBALS['post'] may behave oddly; content_format=raw returns the
 * deterministic stored markup.
 *
 * @param WP_Post             $revision The validated revision (belongs to its parent).
 * @param array<string,mixed> $input    Validated input: content_format, with_diff.
 * @return array<string,mixed>
 */
function aafm_get_revision_payload( WP_Post $revision, array $input ): array {
	$format = isset( $input['content_format'] ) ? (string) $input['content_format'] : 'rendered';
	$raw    = (string) $revision->post_content;

	// The password lives on the parent post, not the revision. A revision of a
	// password-protected post must not expose its body/excerpt (rendered or raw) or a
	// body-revealing diff. The edit_post gate does not inspect post_password, so this is
	// the chokepoint.
	$parent       = aafm_exact_object( 'post', (int) $revision->post_parent );
	$is_protected = ! $parent instanceof WP_Post || '' !== (string) $parent->post_password;

	if ( $is_protected ) {
		$content = '';
	} elseif ( 'raw' === $format ) {
		$content = $raw;
	} else {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, applied so blocks/shortcodes render.
		$content = (string) apply_filters( 'the_content', $raw );
	}

	$payload            = aafm_redact_revision( $revision );
	$payload['content'] = $content;
	$payload['excerpt'] = $is_protected ? '' : (string) $revision->post_excerpt;
	$payload['diff']    = null;
	if ( ! $is_protected && ! empty( $input['with_diff'] ) ) {
		$current_content = $parent instanceof WP_Post ? (string) $parent->post_content : '';
		// wp_text_diff returns '' when there is no difference; we surface that empty string
		// (a string, not null) so the agent can tell "no change" from "not requested".
		$payload['diff'] = (string) wp_text_diff( $raw, $current_content );
	}

	return $payload;
}

/**
 * Resolve a revision id, enforcing that it is a real revision of $post_id.
 *
 * @param int $revision_id Candidate revision id.
 * @param int $post_id     Expected parent post id.
 * @return WP_Post|WP_Error The revision, or a generic error if it is not a revision of $post_id.
 */
function aafm_validate_revision( int $revision_id, int $post_id ) {
	$revision = $revision_id && aafm_exact_object( 'post', $revision_id ) instanceof WP_Post ? wp_get_post_revision( $revision_id ) : null;
	if ( ! $revision instanceof WP_Post || (int) $revision->post_parent !== $post_id ) {
		return aafm_generic_error();
	}
	return $revision;
}

/**
 * Run a paged list query whose found_posts is the real total even on a page past the last one.
 *
 * Core skips its count when the page holds no rows and leaves found_posts at 0, so a caller paging
 * to the end by total would read the whole collection as empty. Call it where the query's own
 * scoping filters are attached: the one-row probe must see the same WHERE.
 *
 * @param array<string,mixed> $args WP_Query args with no_found_rows false.
 * @return WP_Query
 */
function aafm_paged_query( array $args ): WP_Query {
	$query = new WP_Query( $args );
	if ( array() === $query->posts && (int) ( $args['paged'] ?? 1 ) > 1 ) {
		$probe              = new WP_Query(
			array_merge(
				$args,
				array(
					'paged'          => 1,
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			)
		);
		$query->found_posts = (int) $probe->found_posts;
	}
	return $query;
}

/**
 * Bound page/per_page arguments.
 *
 * The page is clamped to AAFM_LIST_PAGE_MAX server-side, matching the `maximum` every list
 * tool's `page` arg declares - so the bound holds even for a caller that reaches this helper
 * without schema validation.
 *
 * @param array<string,mixed> $input Raw input.
 * @param int                 $max   Maximum allowed per_page.
 * @return array{per_page:int,page:int}
 */
function aafm_paginate_args( array $input, int $max = 50 ): array {
	$per_page = isset( $input['per_page'] ) ? (int) $input['per_page'] : 10;
	$page     = isset( $input['page'] ) ? (int) $input['page'] : 1;
	return array(
		'per_page' => min( $max, max( 1, $per_page ) ),
		'page'     => min( AAFM_LIST_PAGE_MAX, max( 1, $page ) ),
	);
}

/**
 * The `page` + `per_page` input-schema property pair every list-shaped ability declares
 * alongside the runtime clamping aafm_paginate_args() already centralizes.
 *
 * The description text is call-site-owned (it varies by ability, e.g. "Number of posts
 * per page..." vs "Number of coupons per page..."), so this only centralizes the
 * `type`/`minimum`/`maximum` shape every call site repeated identically.
 *
 * `$per_page_first` preserves each ability's original property order in the JSON schema
 * a client sees over `tools/list`: most abilities declared `page` first, but get-comments,
 * get-pending-comments, get-media, get-users, and wc-list-coupons declared `per_page`
 * first, so this refactor must not silently reorder those five.
 *
 * @param int    $max                  Maximum allowed per_page for this ability.
 * @param string $per_page_description Translated description for the per_page property.
 * @param string $page_description     Translated description for the page property.
 * @param bool   $per_page_first       Whether to emit `per_page` before `page`, matching
 *                                     that ability's original property order.
 * @return array{page:array<string,mixed>,per_page:array<string,mixed>}
 */
function aafm_pagination_schema_props( int $max, string $per_page_description, string $page_description, bool $per_page_first = false ): array {
	$page = array(
		'type'        => 'integer',
		'minimum'     => 1,
		'maximum'     => AAFM_LIST_PAGE_MAX,
		'description' => $page_description,
	);

	$per_page = array(
		'type'        => 'integer',
		'minimum'     => 1,
		'maximum'     => $max,
		'description' => $per_page_description,
	);

	return $per_page_first
		? array(
			'per_page' => $per_page,
			'page'     => $page,
		)
		: array(
			'page'     => $page,
			'per_page' => $per_page,
		);
}

/**
 * A stable usort(): pairs every item with its original position and tie-breaks on it, so the
 * result matches what PHP 8's stable usort() would produce even on this plugin's PHP 7.4 floor
 * (usort() only became stable in PHP 8.0). Without this, a tie on this plugin's floor could
 * reorder output between requests, or - for a caller that slices the result afterward - return
 * a genuinely different SET of items, not merely a different order.
 *
 * @param array<int|string,mixed> $items      Items to sort. Keys are not preserved.
 * @param callable                $comparator ( $a, $b ): int, same contract as usort()'s own
 *                                             comparator. Only called to break non-ties; when it
 *                                             returns 0 this function tie-breaks on original
 *                                             position instead of leaving the order to chance.
 * @return list<mixed>
 */
function aafm_stable_sort( array $items, callable $comparator ): array {
	$paired = array_map(
		static function ( $item, $index ): array {
			return array( $item, $index );
		},
		$items,
		array_keys( $items )
	);
	usort(
		$paired,
		static function ( array $a, array $b ) use ( $comparator ): int {
			$cmp = $comparator( $a[0], $b[0] );
			if ( 0 !== $cmp ) {
				return $cmp;
			}
			return $a[1] <=> $b[1];
		}
	);
	return array_column( $paired, 0 );
}

/**
 * A single generic error returned to callers - never leaks internal detail.
 *
 * @return WP_Error
 */
function aafm_generic_error(): WP_Error {
	return new WP_Error( 'aafm_error', __( 'The request could not be completed.', 'agent-abilities-for-mcp' ) );
}

/**
 * The post-field sibling of aafm_meta_set()'s canonical check: whether a post-field write (post_title,
 * post_content, post_excerpt, post_status, and so on) landed as intended, judged against the
 * field's CANONICAL stored form rather than the plugin's own pre-write intent.
 *
 * Core's own wp_insert_post()/wp_update_post() run the whole $postarr through sanitize_post( $postarr, 'db' )
 * (wp-includes/post.php), which for a post_-prefixed field applies the pre_{$field} then
 * {$field_no_prefix}_save_pre filters - verified by reading sanitize_post_field()'s 'db' branch
 * against this plugin's WP floor. That is exactly where kses_init() attaches wp_filter_post_kses()
 * to content_save_pre/excerpt_save_pre (and wp_filter_kses() to title_save_pre, alongside core's
 * unconditional `trim` on the same hook) whenever the acting user lacks unfiltered_html, and where
 * a vendor plugin can hook its own normalization. Both of those save-time filters expect and
 * return SLASHED data (wp_filter_kses()/wp_filter_post_kses() strip and re-add slashes
 * internally), matching how the real write always runs with wp_slash() applied first, so this
 * mirrors the exact pipeline: slash the intended value, sanitize it at 'db' context, then unslash
 * the result before comparing it to a fresh, cache-busted read. A legitimate normalization no
 * longer reports as an error; a genuine veto (a filter reverting to the OLD value) still differs
 * from the canonical NEW value and is still caught.
 *
 * On a CREATE, core's own sanitize_post( $postarr, 'db' ) inside
 * wp_insert_post() runs before the row exists and before an ID is assigned - $postarr['ID'] is
 * unset, and sanitize_post() defaults that to 0 (wp-includes/post.php) before calling
 * sanitize_post_field() for every field. Recomputing the expected value with the newly assigned,
 * positive $post_id instead of the 0 the real write actually sanitized with can disagree with an
 * ID-sensitive registered filter and falsely reject (and, for GeoDirectory's create path, delete)
 * an otherwise valid create. $sanitize_context_id lets a create-path caller supply the same
 * context (0) the real write used; it defaults to $post_id, matching every existing update-path
 * caller, which already sanitizes with the real, existing id and is unaffected by this parameter.
 *
 * The in-process replay above used to miss one concrete, legitimate
 * normalization: core's own wpdb layer transcodes emoji into their entity-encoded form for a
 * title/content/excerpt column stored on a non-utf8mb4 charset (wp_encode_emoji(), applied
 * directly inside wp_insert_post()/wp_update_post(), wp-includes/post.php, on the already-slashed
 * $data array - AFTER sanitize_post_field() has run and BEFORE the wp_insert_post_data filter and
 * the final wp_unslash()). Replaying sanitize_post_field() alone never saw that step, so a
 * genuinely successful emoji-title write reported as an unconfirmed one - on GeoDirectory's create
 * path, that false failure rolled back and deleted a valid listing. This now applies the same
 * charset check and wp_encode_emoji() call, in the same position in the pipeline, to the replayed
 * value before unslashing it, so the replay matches what core actually stores.
 *
 * A second, more general concern was raised in the same round: a save-time filter could in
 * principle be stateful (an incrementing counter, current-time-dependent output) and legitimately
 * return a different value on this same-process replay than it did during the real write.
 * Deliberately NOT accommodated by a fallback that accepts any change away from $old: an existing,
 * intentional test (GeodirectoryTest::test_create_rolls_back_and_errors_when_the_title_write_is_vetoed)
 * feeds a wp_insert_post_data filter that rewrites the title to a fixed THIRD value, neither the
 * old one nor the requested one - exactly what such a fallback cannot tell apart from a legitimate
 * stateful sanitizer, and exactly the shape of veto this function exists to catch for a post field
 * (unlike a meta write's update_*_metadata short-circuit, which can only block a write outright,
 * never redirect it to an attacker/filter-chosen replacement value - see
 * the retired meta confirmer's own change-detection fallback, which was safe for that reason).
 * Accepted, undressed residual: a genuinely non-deterministic save-time sanitizer registered by
 * some other plugin could still misreport here. No concrete instance of one exists in this
 * codebase's own write paths, and weakening detection to accommodate a hypothetical one would
 * reopen the exact veto class this function is relied on to catch.
 *
 * Mirrors the retired meta confirmer's own fix - the
 * "nothing asked" branch below used to compare $intended against $old directly (their raw forms),
 * which cannot tell "$old is already canonical, so resubmitting it is a genuine no-op" apart from
 * "$old is NOT canonical, so resubmitting it should still trigger the same canonicalization a
 * changed value would". A persistence veto that instead left storage at the old, non-canonical
 * value used to read as a confirmed no-op purely because the caller's literal input matched what
 * was already stored. Replaying $old through the exact same pipeline this function already runs
 * for $intended closes that; a value already in canonical form, the overwhelmingly common case, is
 * unaffected, since replaying an idempotent sanitizer against an already-canonical value
 * reproduces it exactly.
 *
 * @param int      $post_id             Post id, already saved (used for the read-back).
 * @param string   $field               Post field name (post_title, post_content, post_excerpt,
 *                                      post_status, ...).
 * @param string   $intended            The unslashed value the write attempted to persist.
 * @param string   $old                 The field's value, read BEFORE the write ran. '' on a
 *                                      CREATE, where the field never previously existed. Used only
 *                                      to short-circuit a genuine no-op resubmission; see below.
 * @param int|null $sanitize_context_id The id to recompute the canonical form with. Defaults to
 *                                      $post_id (an update, where the row already existed at
 *                                      sanitize time). Pass 0 for a create, matching what core's
 *                                      own sanitize_post( $postarr, 'db' ) actually used before
 *                                      the row was inserted.
 * @return bool
 */
function aafm_post_field_write_confirmed( int $post_id, string $field, string $intended, string $old, ?int $sanitize_context_id = null ): bool {
	global $wpdb;

	clean_post_cache( $post_id );
	$context_id = $sanitize_context_id ?? $post_id;
	$expected   = aafm_post_field_canonical_replay( $field, $intended, $context_id );

	// get_post_field() cannot tell "the field is genuinely empty" apart
	// from "the read meant to confirm it failed" - get_post() (wp-includes/post.php) returns
	// null on a failed query exactly the same way it does on a real cache miss with no matching
	// row, and get_post_field() maps that null to '' just like it maps a real empty field to ''.
	// A clearing write (post_title/content/excerpt -> "") is indistinguishable from an
	// unconfirmable read, so a failed confirming read used to certify as a successful clear. Read
	// through the same {ok,value} wpdb helper this codebase already uses everywhere else a
	// failed/stale query result must not be mistaken for a real value (aafm_wpdb_row(), see
	// option-cache.php), so a failed read fails the write instead of certifying it.
	$view = aafm_wpdb_row( $wpdb->prepare( 'SELECT %i AS value FROM %i WHERE ID = %d', $field, $wpdb->posts, $post_id ) );
	if ( ! $view['ok'] || ! is_array( $view['value'] ) ) {
		return false;
	}
	$stored = is_scalar( $view['value']['value'] ) ? (string) $view['value']['value'] : '';
	if ( $stored === $expected ) {
		return true;
	}

	// $old itself must survive the same replay unchanged before a resubmission of it counts
	// as "nothing asked" - see the docblock above.
	$old_is_canonical = aafm_post_field_canonical_replay( $field, $old, $context_id ) === $old;

	// A genuine no-op resubmission (the caller asked to "change" the field to
	// the value it already held) used to be accepted on that basis alone, without checking that
	// storage actually stayed at $old. That missed a wp_insert_post_data filter that redirects an
	// unchanged resubmission to some THIRD value - a real, unrequested change the caller must
	// know about, not a successful no-op. Requiring $stored === $old too closes that.
	return $old_is_canonical && $intended === $old && $stored === $old;
}

/**
 * Replay a single post-field value through the exact pipeline core's own
 * wp_insert_post()/wp_update_post() applies before storage: sanitize_post_field() at 'db' context,
 * then, for the three charset-sensitive fields, the same emoji-encoding step core runs before its
 * final wp_unslash(). Factored out of aafm_post_field_write_confirmed() so it can replay both
 * $intended (the real change-detection read) and $old (the canonical-no-op check) through
 * one identical pipeline rather than keeping two copies of it in sync by hand.
 *
 * @param string $field      Post field name (post_title, post_content, post_excerpt, post_status, ...).
 * @param string $value      The unslashed value to replay.
 * @param int    $context_id The id to sanitize with - see aafm_post_field_write_confirmed()'s own
 *                            $sanitize_context_id parameter.
 * @return string The value as core itself would store it.
 */
function aafm_post_field_canonical_replay( string $field, string $value, int $context_id ): string {
	$sanitized = sanitize_post_field( $field, wp_slash( $value ), $context_id, 'db' );
	// This helper is only ever called for string post fields (post_title, post_content,
	// post_excerpt, post_status); sanitize_post_field()'s broader return type (it also handles
	// int and array-of-int fields) is guarded here rather than widening this function's contract.
	$sanitized = is_scalar( $sanitized ) ? (string) $sanitized : '';

	// Match core's own post-sanitize, pre-unslash emoji/charset step for the three fields it
	// actually applies to - see aafm_post_field_write_confirmed()'s docblock for the exact
	// pipeline position.
	if ( in_array( $field, array( 'post_title', 'post_content', 'post_excerpt' ), true ) ) {
		global $wpdb;
		$charset = $wpdb->get_col_charset( $wpdb->posts, $field );
		if ( 'utf8' === $charset || 'utf8mb3' === $charset ) {
			$sanitized = wp_encode_emoji( $sanitized );
		}
	}

	return wp_unslash( $sanitized );
}

/**
 * Whether WordPress will move trashed content to the Trash instead of deleting it.
 *
 * Core's wp_trash_post()/wp_trash_comment() force a permanent, unrecoverable delete
 * when EMPTY_TRASH_DAYS is 0 or falsy. The trash abilities advertise "recoverable,
 * never permanently deleted", so they consult this before trashing and refuse when
 * the Trash is off rather than silently destroy content.
 *
 * @return bool True when the Trash is enabled (content is recoverable).
 */
function aafm_trash_is_enabled(): bool {
	$enabled = defined( 'EMPTY_TRASH_DAYS' ) && EMPTY_TRASH_DAYS;

	/**
	 * Filters whether the plugin treats the Trash as enabled.
	 *
	 * @param bool $enabled True when EMPTY_TRASH_DAYS is truthy.
	 */
	return (bool) apply_filters( 'aafm_trash_is_enabled', $enabled );
}

/**
 * The error returned when a trash ability is asked to act on a Trash-disabled site.
 *
 * @return WP_Error
 */
function aafm_trash_disabled_error(): WP_Error {
	return new WP_Error(
		'aafm_trash_disabled',
		__( 'Trash is disabled on this site, so this content cannot be moved to the Trash. Refusing to permanently delete it.', 'agent-abilities-for-mcp' )
	);
}

/**
 * Resolve a wp_block post by id, or null when the id is not a reusable block.
 *
 * The wp_block post type is behind Reusable Blocks / synced patterns. It is NOT in the
 * content post-type allowlist, so resolving it here (rather than through the shared
 * content helpers, which fail closed for non-allowlisted types) keeps the block abilities
 * self-contained while staying fail-closed: anything that is not genuinely a wp_block
 * returns null.
 *
 * @param int $id Candidate block id.
 * @return WP_Post|null
 */
function aafm_get_block_object( int $id ): ?WP_Post {
	$post = aafm_exact_object( 'post', $id );
	return ( $post instanceof WP_Post && 'wp_block' === $post->post_type ) ? $post : null;
}

/**
 * Lean reusable-block shape for LIST endpoints - no markup (payload guard).
 *
 * @param WP_Post|null $block Block post.
 * @return array<string,mixed>
 */
function aafm_redact_block( $block ): array {
	if ( ! $block instanceof WP_Post ) {
		return array();
	}
	return array(
		'id'       => (int) $block->ID,
		'title'    => $block->post_title,
		'slug'     => $block->post_name,
		'status'   => $block->post_status,
		'modified' => aafm_post_gmt_date( $block->post_modified_gmt, $block->post_modified ),
	);
}

/**
 * Rich single-block shape: the lean redactor PLUS the raw block markup and creation date.
 *
 * Intentionally NOT folded into aafm_redact_block(): the list stays lean. The content is the
 * stored block markup (Gutenberg delimiters preserved) - the point of a reusable block.
 *
 * @param WP_Post|null $block Block post.
 * @return array<string,mixed>
 */
function aafm_rich_block( $block ): array {
	if ( ! $block instanceof WP_Post ) {
		return array();
	}
	$base            = aafm_redact_block( $block );
	$base['content'] = $block->post_content;
	$base['date']    = aafm_post_gmt_date( $block->post_date_gmt, $block->post_date );
	return $base;
}

/**
 * JSON-schema property fragment describing the rich single-block output shape.
 * Mirrors what aafm_rich_block() actually returns - every key, with its type - so the
 * create/get/update-block output_schema declares the full shape in one place rather than
 * under-describing it as just id + content.
 *
 * @return array<string,mixed>
 */
function aafm_rich_block_output_properties(): array {
	return array(
		'id'       => array( 'type' => 'integer' ),
		'title'    => array( 'type' => 'string' ),
		'slug'     => array( 'type' => 'string' ),
		'status'   => array( 'type' => 'string' ),
		'modified' => array( 'type' => 'string' ),
		'content'  => array( 'type' => 'string' ),
		'date'     => array( 'type' => 'string' ),
	);
}

/**
 * Safe shape for a nav menu (a wp_term in the nav_menu taxonomy).
 *
 * Returns id, name, slug, the item count - the same metadata the admin Menus screen shows in
 * its dropdown - plus two disclosure fields (register 1.5): this taxonomy-backed menu API can
 * only ever touch the CLASSIC theme-location mechanism (nav_menu_locations), never a block
 * theme's core/navigation block, which reads from the separate wp_navigation post type instead.
 * A menu this API creates or edits is real and correct, but on a block theme it is invisible on
 * the front end until a human wires it into a template - and even on a classic theme, a freshly
 * created menu is never auto-assigned anywhere. attached_theme_locations names the location
 * slugs (if any) currently pointing at this menu id (get_nav_menu_locations(), a theme_mod read,
 * not a query); registered_theme_locations lists every location slug the active theme has
 * declared (get_registered_nav_menus()) - empty on a theme that registers none, itself a signal
 * that classic locations do not apply here. Neither call writes anything; this is disclosure
 * only, not the wiring itself. No taxonomy internals (term_taxonomy_id, parent, …) leak.
 *
 * @param mixed $menu A WP_Term in the nav_menu taxonomy (as returned by the nav-menu API).
 * @return array<string,mixed>
 */
function aafm_redact_menu( $menu ): array {
	if ( ! $menu instanceof WP_Term ) {
		return array();
	}
	$locations = get_nav_menu_locations();
	$attached  = array();
	foreach ( $locations as $location => $menu_id ) {
		if ( (int) $menu_id === (int) $menu->term_id ) {
			$attached[] = (string) $location;
		}
	}
	return array(
		'id'                         => (int) $menu->term_id,
		'name'                       => $menu->name,
		'slug'                       => $menu->slug,
		'count'                      => (int) $menu->count,
		'attached_theme_locations'   => $attached,
		'registered_theme_locations' => array_keys( get_registered_nav_menus() ),
	);
}

/**
 * JSON-schema property fragment for one menu in the list-menus output.
 * Mirrors what aafm_redact_menu() returns - every key, with its type - so the list-menus
 * output_schema can describe its array element shape instead of leaving it open.
 *
 * @return array<string,mixed>
 */
function aafm_menu_output_properties(): array {
	return array(
		'id'                         => array( 'type' => 'integer' ),
		'name'                       => array( 'type' => 'string' ),
		'slug'                       => array( 'type' => 'string' ),
		'count'                      => array( 'type' => 'integer' ),
		'attached_theme_locations'   => array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		),
		'registered_theme_locations' => array(
			'type'  => 'array',
			'items' => array( 'type' => 'string' ),
		),
	);
}

/**
 * Safe shape for a single nav menu item (the decorated post object the nav-menu API returns).
 *
 * Exposes only what an agent needs to understand a menu link: its id, title, URL, and the
 * object it points at (type/object/object_id), plus the hierarchy fields (parent, order).
 * The URL runs through esc_url_raw() so only a clean, allowed-scheme URL is ever handed back.
 * No author, no raw post fields - the decorated object carries the whole underlying post, so
 * the redactor whitelists the menu-relevant keys rather than passing it through.
 *
 * @param mixed $item A decorated nav menu item object (from wp_get_nav_menu_items()).
 * @return array<string,mixed>
 */
function aafm_redact_menu_item( $item ): array {
	if ( ! is_object( $item ) ) {
		return array();
	}
	return array(
		'id'        => isset( $item->ID ) ? (int) $item->ID : 0,
		'title'     => isset( $item->title ) ? (string) $item->title : '',
		'url'       => isset( $item->url ) ? esc_url_raw( (string) $item->url ) : '',
		'type'      => isset( $item->type ) ? (string) $item->type : '',
		'object'    => isset( $item->object ) ? (string) $item->object : '',
		'object_id' => isset( $item->object_id ) ? (int) $item->object_id : 0,
		'parent'    => isset( $item->menu_item_parent ) ? (int) $item->menu_item_parent : 0,
		'order'     => isset( $item->menu_order ) ? (int) $item->menu_order : 0,
	);
}

/**
 * JSON-schema property fragment for one menu item in the list-menu-items output.
 * Mirrors what aafm_redact_menu_item() returns - every key, with its type - so the
 * list-menu-items output_schema can describe its array element shape instead of leaving it open.
 *
 * @return array<string,mixed>
 */
function aafm_menu_item_output_properties(): array {
	return array(
		'id'        => array( 'type' => 'integer' ),
		'title'     => array( 'type' => 'string' ),
		'url'       => array( 'type' => 'string' ),
		'type'      => array( 'type' => 'string' ),
		'object'    => array( 'type' => 'string' ),
		'object_id' => array( 'type' => 'integer' ),
		'parent'    => array( 'type' => 'integer' ),
		'order'     => array(
			'type'        => 'integer',
			'description' => __( 'For an item list-menu-items shows, its place in the menu, numbered 1 to N, the same number list-menu-items, create-menu-item and update-menu-item give it. It is not the stored position that update-menu-item\'s position sets, which can start at 0 and have gaps. An item the list leaves out, such as a draft or one whose target is gone, shows its stored position instead.', 'agent-abilities-for-mcp' ),
		),
	);
}

/**
 * JSON-schema property fragment for one block template in the list-templates output.
 * Mirrors what aafm_redact_template() returns - every key, with its type - so the list-templates
 * output_schema can describe its array element shape instead of leaving it open.
 *
 * @return array<string,mixed>
 */
function aafm_template_output_properties(): array {
	return array(
		'id'     => array( 'type' => 'string' ),
		'slug'   => array( 'type' => 'string' ),
		'title'  => array( 'type' => 'string' ),
		'type'   => array( 'type' => 'string' ),
		'source' => array( 'type' => 'string' ),
	);
}

/**
 * JSON-schema property fragment for the rich single-template output (get/update-template).
 * The lean template shape PLUS the block markup, so the get/update-template output_schema declares
 * the full shape rather than under-describing it.
 *
 * @return array<string,mixed>
 */
function aafm_rich_template_output_properties(): array {
	$base            = aafm_template_output_properties();
	$base['content'] = array( 'type' => 'string' );
	return $base;
}

/**
 * The operator-facing explanation for a switch that did not persist.
 *
 * @param string $label Human name of the switch, already translated.
 * @return string
 */
function aafm_switch_not_persisted_message( string $label ): string {
	return sprintf(
		/* translators: %s: the name of the setting, for example "Read-only mode". */
		__( '%s could not be changed: the site\'s persistent object cache is still returning the old value. Flush the object cache (Redis, Memcached, or your host\'s cache) and save again.', 'agent-abilities-for-mcp' ),
		$label
	);
}

/**
 * The operator-facing explanation when a paired write persisted its restrictive half but not
 * its permissive half, so the operator can see exactly what state the site is left in rather
 * than a generic "could not be changed" that implies nothing at all was saved.
 *
 * @param string $saved_label  Human name of the half that persisted, already translated.
 * @param string $failed_label Human name of the half that did not, already translated.
 * @return string
 */
function aafm_paired_write_partial_failure_message( string $saved_label, string $failed_label ): string {
	return sprintf(
		/* translators: 1: name of the value that saved, 2: name of the value that could not be. */
		__( '%1$s was saved, but %2$s could not be changed: the site\'s persistent object cache is still returning the old value. The site is now stricter than requested. Flush the object cache (Redis, Memcached, or your host\'s cache) and save again.', 'agent-abilities-for-mcp' ),
		$saved_label,
		$failed_label
	);
}

/**
 * The operator-facing explanation for a partial save where two INDEPENDENT writes were both
 * attempted and exactly one failed, but - unlike aafm_paired_write_partial_failure_message() -
 * whether that leaves the site stricter or wider than requested depends on the old value of the
 * one that failed, not on which half saved. Used where both halves of a pair are written in the
 * same (e.g. both restrictive) direction, so a failure of either one simply keeps its own old
 * value rather than guaranteeing a narrower net result (gate review, 1.7.4 final round).
 *
 * @param string $saved_label  Human name of the value that persisted, already translated.
 * @param string $failed_label Human name of the value that did not, already translated.
 * @return string
 */
function aafm_mixed_write_partial_failure_message( string $saved_label, string $failed_label ): string {
	return sprintf(
		/* translators: 1: name of the value that saved, 2: name of the value that could not be. */
		__( '%1$s was saved, but %2$s could not be changed: the site\'s persistent object cache is still returning the old value. Some of your changes did not take, so re-check your settings rather than assuming this save either fully applied or fully failed. Flush the object cache (Redis, Memcached, or your host\'s cache) and save again.', 'agent-abilities-for-mcp' ),
		$saved_label,
		$failed_label
	);
}

/**
 * Render SEO head markup for a post inside a throwaway singular query, then put every global the
 * render touched back exactly as it was.
 *
 * Rank Math and AIOSEO only emit their head by echoing against the queried object, so this points
 * both main-query globals at a singular query for the post, runs the_post() on it, and buffers
 * $render. Before that it snapshots, in locals, whether each query and post-data global existed and
 * what it held, and afterwards it restores exactly that: a global that was absent is unset again,
 * and the global $post goes back to what it was, never to a state rebuilt from the main query.
 * wp_reset_postdata() would rebuild it, and so clobber the $post of a secondary loop in progress.
 *
 * The buffer unwind closes only buffers opened after entry, on success and on a throw, and stops
 * at the first one it cannot close: a hook can open a buffer without the removable flag, and
 * ob_end_clean() then returns false without lowering the level, so looping on it would never end.
 * The result is decided by buffer level: every buffer above the entry level is returned, joined in
 * the order opened, so a render that leaves a buffer open returns all of its output, and one that
 * closes the scope's own buffer and opens another returns that buffer's output. Past a missing post
 * or a throw, it is '' only when the level ends at or below entry, or a buffer above it cannot be
 * closed.
 *
 * @param int      $post_id Post to render against.
 * @param callable $render  Zero-arg callback that echoes the head.
 * @return string The output of every buffer left above the entry level; '' when the post does not
 *                exist, the render threw, the level ends at or below entry, or a buffer cannot be
 *                closed.
 */
function aafm_with_seo_render_scope( int $post_id, callable $render ): string {
	$post = aafm_exact_object( 'post', $post_id );
	if ( ! $post instanceof WP_Post ) {
		return '';
	}

	// The two main-query globals, plus every global WP_Query::the_post() and setup_postdata() write.
	$names = array( 'wp_query', 'wp_the_query', 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );
	$saved = array();
	foreach ( $names as $name ) {
		if ( array_key_exists( $name, $GLOBALS ) ) {
			$saved[ $name ] = $GLOBALS[ $name ];
		}
	}

	// The buffer depth on entry, so the catch below never closes a buffer the caller already had open.
	$saved_ob_level = ob_get_level();

	$rendered = '';
	try {
		$temp_query = new WP_Query(
			array(
				'p'                      => $post_id,
				'post_type'              => $post->post_type,
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
			)
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- temporary, restored in finally.
		$GLOBALS['wp_query'] = $temp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- temporary, restored in finally.
		$GLOBALS['wp_the_query'] = $temp_query;
		if ( $temp_query->have_posts() ) {
			$temp_query->the_post();
		}

		ob_start();
		$render();

		// A head hook can leave a buffer open or close one too many. Collect and close every buffer
		// above the entry level, innermost first, and join them in the order they were opened. At or
		// below the entry level the scope's own buffer is gone, so there is nothing of the head to
		// return and the caller's buffers are not ours to read.
		$parts = array();
		while ( ob_get_level() > $saved_ob_level ) {
			$parts[] = (string) ob_get_contents();
			if ( ! ob_end_clean() ) {
				break;
			}
		}
		$rendered = ob_get_level() > $saved_ob_level ? '' : implode( '', array_reverse( $parts ) );
	} catch ( \Throwable $e ) {
		while ( ob_get_level() > $saved_ob_level ) {
			if ( ! ob_end_clean() ) {
				break;
			}
		}
		$rendered = '';
	} finally {
		foreach ( $names as $name ) {
			if ( array_key_exists( $name, $saved ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restoring a core global's snapshot.
				$GLOBALS[ $name ] = $saved[ $name ];
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}
	}

	return $rendered;
}

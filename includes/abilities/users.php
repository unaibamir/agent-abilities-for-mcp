<?php
/**
 * User read + write abilities. The reads are the most PII-sensitive in the catalog:
 * enumeration is gated behind list_users (the cap WP itself requires to view the user
 * list) and the output is reduced to a safe whitelist with no login or password hash.
 *
 * The writes (create/update/delete-user) are the most security-sensitive in the whole
 * catalog. create-user forces the site default role server-side - never a caller-chosen
 * role, so an agent can never mint an admin. update-user gates any role change behind
 * promote_users and refuses to demote the sole remaining administrator. delete-user
 * requires a reassign target and refuses to delete the current user or the last admin.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Generated-password length (characters) for create-user when the caller supplies none.
 * wp_generate_password() with this length and special characters yields a strong default.
 */
const AAFM_GENERATED_PASSWORD_LENGTH = 24;

/**
 * The logical name of the named lock that serializes the last-administrator guard across the
 * demote (update-user) and delete (delete-user) critical sections. Hoisted to a constant so the
 * two call sites share one literal and can never drift to different lock names (which would let a
 * concurrent demote and delete slip past each other's check). The value is the established
 * 'last_admin' lock name (kept stable for the existing tests that acquire it by that literal).
 */
const AAFM_LAST_ADMIN_LOCK = 'last_admin';

add_filter( 'aafm_abilities_registry', 'aafm_register_users_definitions' );

/**
 * Contribute the user read definition to the registry.
 *
 * @param array<string,array<string,mixed>> $registry Registry.
 * @return array<string,array<string,mixed>>
 */
function aafm_register_users_definitions( array $registry ): array {
	$registry['aafm/get-users']   = array(
		'label'        => __( 'Get users', 'agent-abilities-for-mcp' ),
		'description'  => __( 'List users: id, display name, email, roles, and post count. Response includes total (the full match count). Gated by the list-users capability. Never login or password.', 'agent-abilities-for-mcp' ),
		'group'        => 'reads',
		'risk'         => 'read',
		'subject'      => 'users',
		'args_builder' => 'aafm_args_get_users',
	);
	$registry['aafm/get-user']    = array(
		'label'        => __( 'Get user', 'agent-abilities-for-mcp' ),
		'description'  => __( 'Read one user by id: id, display name, email, roles, post count, registration date, and bio. Never login or password.', 'agent-abilities-for-mcp' ),
		'group'        => 'reads',
		'risk'         => 'read',
		'subject'      => 'users',
		'args_builder' => 'aafm_args_get_user',
	);
	$registry['aafm/create-user'] = array(
		'label'        => __( 'Create user', 'agent-abilities-for-mcp' ),
		'description'  => __( 'Create a new user with the site default role, or subscriber when the default is administrator or a role the caller cannot assign (never a caller-chosen role). Requires the create-users capability.', 'agent-abilities-for-mcp' ),
		'group'        => 'writes',
		'risk'         => 'destructive',
		'subject'      => 'users',
		'args_builder' => 'aafm_args_create_user',
	);
	$registry['aafm/update-user'] = array(
		'label'        => __( 'Update user', 'agent-abilities-for-mcp' ),
		'description'  => __( 'Edit a user\'s display name, name, or email by id. Changing a role needs the promote-users capability and never demotes the last administrator.', 'agent-abilities-for-mcp' ),
		'group'        => 'writes',
		'risk'         => 'write',
		'subject'      => 'users',
		'args_builder' => 'aafm_args_update_user',
	);
	$registry['aafm/delete-user'] = array(
		'label'        => __( 'Delete user', 'agent-abilities-for-mcp' ),
		'description'  => __( 'Permanently delete a user and reassign their content to another user. Never deletes you or the last administrator. Requires the delete-users capability. On multisite this removes the user from the current site only; the network account and its logins remain.', 'agent-abilities-for-mcp' ),
		'group'        => 'writes',
		'risk'         => 'destructive',
		'subject'      => 'users',
		'args_builder' => 'aafm_args_delete_user',
	);
	return $registry;
}

/**
 * Args for aafm/get-users.
 *
 * @return array<string,mixed>
 */
function aafm_args_get_users(): array {
	return array(
		'label'               => aafm_ability_label( 'aafm/get-users' ),
		'description'         => aafm_ability_description( 'aafm/get-users' ),
		'category'            => 'aafm-reads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array_merge(
				array(
					'role'   => array(
						'type'        => 'string',
						'description' => __( 'Filter to users holding exactly this role slug (for example administrator or editor). An unrecognized slug simply matches no one; it is not validated against a list of real roles.', 'agent-abilities-for-mcp' ),
					),
					'search' => array(
						'type'        => 'string',
						'description' => __( 'Free-text search wrapped in wildcards and matched against login, nicename, display name, email, and URL.', 'agent-abilities-for-mcp' ),
					),
				),
				aafm_pagination_schema_props(
					AAFM_LIST_PER_PAGE_MAX,
					__( 'Number of users per page, clamped to the 1-50 range regardless of the value requested. Defaults to 10 when omitted.', 'agent-abilities-for-mcp' ),
					__( '1-based page number for pagination. Defaults to 1.', 'agent-abilities-for-mcp' ),
					true
				)
			),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'users' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'object' ),
				),
				'total' => array( 'type' => 'integer' ),
			),
		),
		'execute_callback'    => 'aafm_exec_get_users',
		'permission_callback' => 'aafm_perm_list_users',
		'meta'                => array(
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		),
	);
}

/**
 * Args for aafm/get-user.
 *
 * @return array<string,mixed>
 */
function aafm_args_get_user(): array {
	return array(
		'label'               => aafm_ability_label( 'aafm/get-user' ),
		'description'         => aafm_ability_description( 'aafm/get-user' ),
		'category'            => 'aafm-reads',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(
				'user_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the user to read. An unknown ID returns a generic error rather than confirming which IDs exist.', 'agent-abilities-for-mcp' ),
				),
			),
			'required'             => array( 'user_id' ),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'user' => array( 'type' => 'object' ),
			),
		),
		'execute_callback'    => 'aafm_exec_get_user',
		'permission_callback' => 'aafm_perm_list_users',
		'meta'                => array(
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		),
	);
}

/**
 * Execute aafm/get-user.
 *
 * Returns the rich single-user shape (the redacted whitelist plus registration date
 * and bio) for one user by id. Email is exposed by the locked decision; login and the
 * password hash never are. An unknown id degrades to a generic error.
 *
 * @param array<string,mixed> $input Validated input.
 * @return array<string,mixed>|WP_Error
 */
function aafm_exec_get_user( array $input ) {
	$id   = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
	$user = $id ? aafm_exact_object( 'user', $id ) : null;
	if ( ! $user instanceof WP_User ) {
		return aafm_generic_error();
	}
	return array( 'user' => aafm_rich_user( $user ) );
}

/**
 * Permission for user enumeration: list_users.
 *
 * This is the capability WordPress itself gates the user-list screen behind. A
 * caller without it (subscriber, author, etc.) is denied, and the denial is
 * audited by the registration wrapper before any user record is read.
 *
 * @return bool
 */
function aafm_perm_list_users(): bool {
	return current_user_can( 'list_users' );
}

/**
 * Execute aafm/get-users.
 *
 * Lists users redacted to id, display name, email, roles, and post count. Login,
 * password hash, registration date, IP, capabilities, and meta are never
 * returned - only the safe whitelist produced by aafm_redact_user().
 *
 * @param array<string,mixed> $input Validated input.
 * @return array<string,mixed>
 */
function aafm_exec_get_users( array $input ): array {
	$paging = aafm_paginate_args( $input, AAFM_LIST_PER_PAGE_MAX );
	$args   = array(
		'number'      => $paging['per_page'],
		'paged'       => $paging['page'],
		'fields'      => 'all',
		// Ask WP_User_Query for the full match count so the response can report total for paging.
		'count_total' => true,
	);

	if ( ! empty( $input['role'] ) ) {
		$args['role'] = sanitize_key( (string) $input['role'] );
	}
	if ( ! empty( $input['search'] ) ) {
		$args['search'] = '*' . sanitize_text_field( (string) $input['search'] ) . '*';
	}

	// Run the query directly (not get_users(), which discards the total) so total_users is available.
	$query = new WP_User_Query( $args );
	$users = $query->get_results();

	// Resolve every user's post count in ONE batched query instead of a COUNT(*)
	// per row. count_many_users_posts() uses the same defaults as count_user_posts()
	// (post_type 'post', all statuses), so the numbers match the per-user path.
	$user_ids = array_map(
		static fn( $user ): int => $user instanceof WP_User ? (int) $user->ID : 0,
		$users
	);
	$counts   = count_many_users_posts( array_values( array_filter( $user_ids ) ) );

	$redacted = array();
	foreach ( $users as $user ) {
		if ( ! $user instanceof WP_User ) {
			continue;
		}
		$count      = isset( $counts[ $user->ID ] ) ? (int) $counts[ $user->ID ] : 0;
		$redacted[] = aafm_redact_user( $user, $count );
	}

	return array(
		'users' => $redacted,
		'total' => (int) $query->get_total(),
	);
}

/**
 * Args for aafm/create-user.
 *
 * Closed schema: username + email required; display_name/first_name/last_name/password
 * optional. There is deliberately NO role field - the role is forced to the site default
 * server-side so an agent can never request an elevated role.
 *
 * @return array<string,mixed>
 */
function aafm_args_create_user(): array {
	return array(
		'label'               => aafm_ability_label( 'aafm/create-user' ),
		'description'         => aafm_ability_description( 'aafm/create-user' ),
		'category'            => 'aafm-writes',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(
				'username'     => array(
					'type'        => 'string',
					'minLength'   => 1,
					'description' => __( 'Login name for the new account. Sanitized to a valid WordPress username; the account is refused if the username is already taken.', 'agent-abilities-for-mcp' ),
				),
				'email'        => array(
					'type'        => 'string',
					'format'      => 'email',
					'description' => __( 'Email address for the new account. Must be a valid address that is not already registered to another user.', 'agent-abilities-for-mcp' ),
				),
				'display_name' => array(
					'type'        => 'string',
					'description' => __( 'Public display name for the new user. Sanitized as plain text; defaults to the username when omitted.', 'agent-abilities-for-mcp' ),
				),
				'first_name'   => array(
					'type'        => 'string',
					'description' => __( 'First name. Sanitized as plain text; omit to leave it blank.', 'agent-abilities-for-mcp' ),
				),
				'last_name'    => array(
					'type'        => 'string',
					'description' => __( 'Last name. Sanitized as plain text; omit to leave it blank.', 'agent-abilities-for-mcp' ),
				),
				'password'     => array(
					'type'        => 'string',
					'description' => __( 'Password for the new account. Omit it, or send an empty string, to have WordPress generate a strong random password instead of setting one yourself.', 'agent-abilities-for-mcp' ),
				),
			),
			'required'             => array( 'username', 'email' ),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'user' => array( 'type' => 'object' ),
			),
		),
		'execute_callback'    => 'aafm_exec_create_user',
		'permission_callback' => 'aafm_perm_create_user',
		'meta'                => array(
			'annotations' => array(
				'readonly'    => false,
				'destructive' => true,
			),
		),
	);
}

/**
 * Permission for aafm/create-user: the create_users capability.
 *
 * Object-independent (no per-object branch), so discovery can fall through to this
 * callback with empty input - it is the correct answer at both discovery and execute.
 *
 * @return bool
 */
function aafm_perm_create_user(): bool {
	return current_user_can( 'create_users' );
}

/**
 * Execute aafm/create-user.
 *
 * Creates a user with the SITE DEFAULT role only. The role is read from the
 * default_role option, never from caller input, so an agent can never mint an
 * administrator. A duplicate username or email is refused. A strong password is
 * generated when none is supplied. Uses core wp_insert_user().
 *
 * @param array<string,mixed> $input Validated input.
 * @return array<string,mixed>|WP_Error
 */
function aafm_exec_create_user( array $input ) {
	$username = sanitize_user( (string) ( $input['username'] ?? '' ), true );
	$email    = sanitize_email( (string) ( $input['email'] ?? '' ) );
	if ( '' === $username || ! is_email( $email ) ) {
		return aafm_generic_error();
	}
	if ( username_exists( $username ) || email_exists( $email ) ) {
		// Named only for a caller who may list users anyway; for anyone else it stays generic, so
		// create-user never answers "does this person have an account".
		if ( ! current_user_can( 'list_users' ) ) {
			return aafm_generic_error();
		}
		return new WP_Error(
			'aafm_user_exists',
			username_exists( $username )
				? __( 'A user with that username already exists, so no user was created.', 'agent-abilities-for-mcp' )
				: __( 'A user with that email address already exists, so no user was created.', 'agent-abilities-for-mcp' ),
			array( 'status' => 409 )
		);
	}

	$password = isset( $input['password'] ) && '' !== (string) $input['password']
		? (string) $input['password']
		: wp_generate_password( AAFM_GENERATED_PASSWORD_LENGTH, true );

	// Invariant: an agent can never mint a privileged account here. The role is forced to the
	// site default and never caller-chosen - but the default_role option is itself attacker- or
	// misconfiguration-controlled, so trusting it blindly breaks the invariant (a site whose
	// default_role is 'administrator' would mint admins). Resolve it against what the CURRENT
	// user may actually hand out: it must be a real role, never 'administrator', and present in
	// get_editable_roles() (which honors the editable_roles filter). Anything else floors to
	// subscriber. get_option()'s fallback only fires when the option is ABSENT, and an empty
	// string would create a roleless user, so the empty-string floor stays too.
	// The role is get_option()'s answer. A cache copy that disagrees with the row, an unreadable
	// row, or a value that is not a role name refuses: roles have no order, so neither side can be
	// picked as the safer one.
	$default_role = get_option( 'default_role', 'subscriber' );
	if ( is_array( $default_role ) || is_object( $default_role ) || null !== aafm_policy_row_if_stale( 'default_role' ) ) {
		return aafm_generic_error();
	}
	$default_role = (string) $default_role;
	$default_role = '' !== $default_role ? $default_role : 'subscriber';

	// get_editable_roles() lives in wp-admin/includes/user.php, not loaded in a REST/MCP
	// request - pull it in (mirrors the delete path's require below).
	if ( ! function_exists( 'get_editable_roles' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	$editable_roles = get_editable_roles();
	if ( 'administrator' === $default_role
		|| null === get_role( $default_role )
		|| empty( $editable_roles[ $default_role ] )
	) {
		$default_role = 'subscriber';
	}

	$userdata = array(
		'user_login'   => $username,
		'user_email'   => $email,
		'user_pass'    => $password,
		'role'         => $default_role,
		// WordPress drops percent codes from names itself, but only after its fallback for an empty one.
		'display_name' => aafm_sanitize_identifier( (string) ( $input['display_name'] ?? $username ) ),
		'first_name'   => aafm_sanitize_plain_text( (string) ( $input['first_name'] ?? '' ) ),
		'last_name'    => aafm_sanitize_plain_text( (string) ( $input['last_name'] ?? '' ) ),
	);

	$result = wp_insert_user( $userdata );
	if ( is_wp_error( $result ) ) {
		return aafm_generic_error();
	}

	return aafm_user_write_response( (int) $result );
}

/**
 * Build the {user: ...} response create-user and update-user return after their write, so a
 * failed read fails the call instead of returning an empty or zeroed field.
 *
 * The post count the response carries comes from count_user_posts(), which reads 0 when its query
 * fails, so the same count query runs first through a failure-aware reader, and a failure is the
 * error. The user is then read and the response built inside a checked-read scope: loading a
 * WP_User loads its metadata, so a failed load there, and any later metadata read such as the
 * bio, is the error too. A result that is not a WP_User is the error. A healthy database answers
 * exactly as before.
 *
 * @param int $user_id The user just written.
 * @return array<string,mixed>|WP_Error
 */
function aafm_user_write_response( int $user_id ) {
	global $wpdb;

	$where = get_posts_by_author_sql( array( 'post' ), true, $user_id, false );
	$sql   = "SELECT COUNT(*) FROM %i {$where}";
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $where is core's own get_posts_by_author_sql() output, the clause count_user_posts() uses.
	$count = aafm_wpdb_scalar( $wpdb->prepare( $sql, $wpdb->posts ) );
	if ( ! $count['ok'] ) {
		return aafm_generic_error();
	}

	$missing  = false;
	$response = aafm_with_checked_reads(
		static function () use ( $user_id, &$missing ): array {
			$user = aafm_exact_object( 'user', $user_id );
			if ( ! $user instanceof WP_User ) {
				$missing = true;
				return array();
			}
			return array( 'user' => aafm_rich_user( $user ) );
		},
		aafm_generic_error()
	);
	return $missing ? aafm_generic_error() : $response;
}

/**
 * Args for aafm/update-user.
 *
 * Closed schema: user_id required; display_name/first_name/last_name/email/role optional.
 * A role change is honored only for a caller who can promote_users, and never demotes the
 * last administrator (enforced in the execute callback).
 *
 * @return array<string,mixed>
 */
function aafm_args_update_user(): array {
	return array(
		'label'               => aafm_ability_label( 'aafm/update-user' ),
		'description'         => aafm_ability_description( 'aafm/update-user' ),
		'category'            => 'aafm-writes',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(
				'user_id'      => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the user to edit. The caller needs the edit-users capability plus edit access to this specific user.', 'agent-abilities-for-mcp' ),
				),
				'display_name' => array(
					'type'        => 'string',
					'description' => __( 'New public display name. Sanitized as plain text; omit to leave the current value unchanged.', 'agent-abilities-for-mcp' ),
				),
				'first_name'   => array(
					'type'        => 'string',
					'description' => __( 'New first name. Sanitized as plain text; omit to leave the current value unchanged.', 'agent-abilities-for-mcp' ),
				),
				'last_name'    => array(
					'type'        => 'string',
					'description' => __( 'New last name. Sanitized as plain text; omit to leave the current value unchanged.', 'agent-abilities-for-mcp' ),
				),
				'email'        => array(
					'type'        => 'string',
					'format'      => 'email',
					'description' => __( 'New email address, applied immediately via wp_update_user rather than WordPress\'s usual pending-email confirmation step. Must be a valid address.', 'agent-abilities-for-mcp' ),
				),
				'role'         => array(
					'type'        => 'string',
					'description' => __( 'New role slug to assign. Only honored when the caller holds the promote-users capability, can promote this specific user, and the role is one they are allowed to hand out; otherwise the whole update is rejected, not just the role change. A change that would demote the site\'s last remaining administrator is always refused.', 'agent-abilities-for-mcp' ),
				),
			),
			'required'             => array( 'user_id' ),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'user' => array( 'type' => 'object' ),
			),
		),
		'execute_callback'    => 'aafm_exec_update_user',
		'permission_callback' => 'aafm_perm_update_user',
		'meta'                => array(
			'annotations' => array(
				'readonly'    => false,
				'destructive' => false,
			),
		),
	);
}

/**
 * Permission for aafm/update-user: edit_users AND per-object edit_user on the id.
 *
 * The object-independent edit_users floor is required first, matching create-user and
 * delete-user. Without it, edit_user(self) is true for every user, so a low-privileged
 * agent could reach this ability on its OWN account and change its email through
 * wp_update_user(), bypassing WordPress's pending-email confirmation flow. A legitimate
 * edit_users holder is unaffected. The per-object edit_user check still gates the target.
 *
 * Returns false with empty input (no id), so discovery uses the object-independent
 * edit_users floor in server.php; this per-object check still runs at execute time.
 *
 * @param array<string,mixed> $input Validated input.
 * @return bool
 */
function aafm_perm_update_user( array $input ): bool {
	$id = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
	return $id > 0 && current_user_can( 'edit_users' ) && aafm_user_can_checked( 'edit_user', $id, 'user' );
}

/**
 * Count the site's administrators, capped at a small ceiling.
 *
 * @param int $max Stop counting at this many (2 is enough to answer "is this the last admin").
 * @return int Number of administrators, up to $max.
 */
function aafm_count_administrators( int $max = 2 ): int {
	// The default ceiling is 2: the only question every caller asks is "is this the LAST
	// administrator?", and finding 2 already answers "no" - counting the rest is wasted work.
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'fields' => 'ID',
			'number' => $max,
		)
	);
	return count( $admins );
}

/**
 * Run a callback inside a process-wide critical section keyed by name, using a MySQL named
 * lock so concurrent requests serialize.
 *
 * In this plugin the sole caller passes AAFM_LAST_ADMIN_LOCK: it serializes the last-
 * administrator guard shared by update-user (role demote) and delete-user, so a concurrent
 * demote and delete cannot both pass the "is this the last admin?" pre-check and orphan the
 * site. The helper itself is generic - the name parameter is what scopes the lock.
 *
 * The last-admin guards are a check-then-mutate pair; without serialization two concurrent
 * demote/delete calls can both pass the count check and orphan the site (no administrator).
 * GET_LOCK gives a cross-connection advisory lock so the check and the mutation run as one
 * critical section. If the lock can't be acquired (timeout, or a backend without GET_LOCK such
 * as SQLite), the callback still runs - the pre-check remains as the best-effort floor, so this
 * never makes the guard weaker than before, only stronger when the lock is available.
 *
 * @template T
 * @param string       $name     Logical lock name (namespaced internally).
 * @param callable():T $callback The critical section.
 * @return T The callback's return value.
 */
function aafm_with_named_lock( string $name, callable $callback ) {
	global $wpdb;
	$lock     = 'aafm_' . md5( $name );
	$acquired = false;

	// A bare $wpdb->get_var() used to sit here, which hands back the PREVIOUS query's value when
	// this one fails - a stale truthy '1' left over from an earlier, successful GET_LOCK() call
	// could then be misread as "acquired" for a lock this call never actually took. Routed through
	// aafm_wpdb_scalar() so a failed check falls through to $acquired staying false, the same
	// best-effort "run the callback unlocked" path a genuine timeout already takes (see the
	// docblock above): this can only ever make the lock weaker, never falsely stronger.
	$view = aafm_wpdb_scalar( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 ) );
	if ( $view['ok'] && '1' === (string) $view['value'] ) {
		$acquired = true;
	}

	try {
		return $callback();
	} finally {
		if ( $acquired ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}

/**
 * Execute aafm/update-user.
 *
 * Edits the safe profile fields by id. A role change is honored ONLY when the caller can
 * promote_users (the admin cap WP gates the role dropdown behind) and the target role is
 * a real role. Reviewer note M2: a role change that would demote the SOLE remaining
 * administrator is refused - a lockout is as damaging as deleting the last admin. Uses
 * core wp_update_user().
 *
 * @param array<string,mixed> $input Validated input.
 * @return array<string,mixed>|WP_Error
 */
function aafm_exec_update_user( array $input ) {
	$id   = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
	$role = null;
	if ( isset( $input['role'] ) ) {
		// A role assignment must clear every gate WP core enforces in wp-admin and the REST
		// users controller - not just the global promote_users cap. Core additionally requires
		// the per-target promote_user meta cap (so a delegated manager can only promote users
		// they may edit) AND membership in get_editable_roles() (so the editable_roles filter
		// can forbid a role - e.g. block a user-manager from handing out administrator). Without
		// both, promote_users alone would let an agent assign any existing role, including one
		// the site has deliberately put out of reach.
		// The gate runs before the target is loaded. promote_user loads the target inside its own
		// checked scope, so no earlier unchecked load can leave it with an empty set of roles.
		$role = sanitize_key( (string) $input['role'] );
		if ( null === get_role( $role )
			|| ! current_user_can( 'promote_users' )
			|| ! aafm_user_can_checked( 'promote_user', $id, 'user' )
		) {
			return aafm_generic_error();
		}
		// get_editable_roles() lives in wp-admin/includes/user.php, which is not loaded in a
		// REST/MCP request - pull it in (mirrors the delete path's require below and core's own
		// guard in WP_REST_Users_Controller::check_role_update()).
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}
		$editable_roles = get_editable_roles();
		if ( empty( $editable_roles[ $role ] ) ) {
			return aafm_generic_error();
		}
	}

	// The target's roles decide the last-admin guard below, so it is loaded inside the
	// checked-read scope: a caps load that fails refuses instead of reading as no role.
	$loaded = aafm_with_checked_reads(
		static fn(): array => array( 'user' => $id ? aafm_exact_object( 'user', $id ) : null ),
		aafm_generic_error()
	);
	$target = is_wp_error( $loaded ) ? null : $loaded['user'];
	if ( ! $target instanceof WP_User ) {
		return aafm_generic_error();
	}

	$data = array( 'ID' => $id );
	foreach ( array( 'display_name', 'first_name', 'last_name' ) as $field ) {
		if ( isset( $input[ $field ] ) ) {
			$data[ $field ] = aafm_sanitize_identifier( (string) $input[ $field ] );
		}
	}
	if ( isset( $input['email'] ) ) {
		$email = sanitize_email( (string) $input['email'] );
		if ( ! is_email( $email ) ) {
			return aafm_generic_error();
		}
		$data['user_email'] = $email;
	}

	$demotes_admin = false;
	if ( null !== $role ) {
		$data['role']  = $role;
		$demotes_admin = 'administrator' !== $role && in_array( 'administrator', (array) $target->roles, true );
	}

	// A demote of an administrator runs inside a critical section: the last-admin check and the
	// write are serialized against concurrent demote/delete calls so two of them can't both
	// pass the pre-check and leave the site with no administrator. A non-admin-affecting edit
	// takes the plain path. The check is also re-run inside the lock, and the result re-verified
	// after the write, rolling the admin role back if the demote left zero admins.
	$writer = static function () use ( $data, $id, $demotes_admin ) {
		if ( $demotes_admin && aafm_count_administrators() <= 1 ) {
			return aafm_last_administrator_error( 'role' );
		}

		$result = wp_update_user( $data );
		if ( is_wp_error( $result ) ) {
			return aafm_generic_error();
		}

		// Defense in depth: if this write somehow left the site admin-less, restore the role.
		if ( $demotes_admin && aafm_count_administrators() < 1 ) {
			$restored = aafm_exact_object( 'user', $id );
			if ( $restored instanceof WP_User ) {
				$restored->set_role( 'administrator' );
			}
			return aafm_generic_error();
		}

		return aafm_user_write_response( $id );
	};

	return $demotes_admin
		? aafm_with_named_lock( AAFM_LAST_ADMIN_LOCK, $writer )
		: $writer();
}

/**
 * The refusal for a change that would leave the site with no administrator.
 *
 * Reaching this means the caller already passed the delete_users gate (or edit_user on the target for a
 * demote), so it can read the user list and the administrator count; naming the reason shows it nothing
 * new and tells it what to do next.
 *
 * @param string $change 'role' for a demotion, 'delete' for a deletion.
 * @return WP_Error
 */
function aafm_last_administrator_error( string $change ): WP_Error {
	return new WP_Error(
		'aafm_last_administrator',
		'delete' === $change
			? __( 'This is the site\'s last administrator, so it was not deleted. Give another user the administrator role first.', 'agent-abilities-for-mcp' )
			: __( 'This is the site\'s last administrator, so its role was not changed. Give another user the administrator role first.', 'agent-abilities-for-mcp' ),
		array( 'status' => 400 )
	);
}

/**
 * Args for aafm/delete-user.
 *
 * Closed schema: user_id required; reassign_to optional IN THE SCHEMA so the execute body
 * can refuse a missing target with the orphaned-content message rather than a bare schema
 * rejection. The reassign is mandatory in practice - the execute callback rejects when it
 * is absent.
 *
 * @return array<string,mixed>
 */
function aafm_args_delete_user(): array {
	return array(
		'label'               => aafm_ability_label( 'aafm/delete-user' ),
		'description'         => aafm_ability_description( 'aafm/delete-user' ),
		'category'            => 'aafm-writes',
		'input_schema'        => array(
			'type'                 => 'object',
			'properties'           => array(
				'user_id'     => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of the user to permanently delete. Refused for the caller\'s own account and for the site\'s last remaining administrator.', 'agent-abilities-for-mcp' ),
				),
				'reassign_to' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'ID of an existing user to reassign the deleted user\'s content to. Not marked required by the schema, but the delete is refused without it: it must be given, must exist, and must differ from the user being deleted.', 'agent-abilities-for-mcp' ),
				),
			),
			'required'             => array( 'user_id' ),
			'additionalProperties' => false,
		),
		'output_schema'       => array(
			'type'       => 'object',
			'properties' => array(
				'deleted'           => array(
					'type'        => 'boolean',
					'description' => __( 'True when the account was permanently deleted (single-site). False on multisite, where core only removes the user from the current site.', 'agent-abilities-for-mcp' ),
				),
				'removed_from_site' => array(
					'type'        => 'boolean',
					'description' => __( 'Present on multisite: the user was removed from the current site, but the network account and its logins still exist.', 'agent-abilities-for-mcp' ),
				),
			),
		),
		'execute_callback'    => 'aafm_exec_delete_user',
		'permission_callback' => 'aafm_perm_delete_user',
		'meta'                => array(
			'annotations' => array(
				'readonly'    => false,
				'destructive' => true,
			),
		),
	);
}

/**
 * Permission for aafm/delete-user: delete_users AND per-object delete_user on the id.
 *
 * Returns false with empty input (no id), so discovery uses the object-independent
 * delete_users floor in server.php; this per-object check still runs at execute time.
 *
 * @param array<string,mixed> $input Validated input.
 * @return bool
 */
function aafm_perm_delete_user( array $input ): bool {
	$id = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
	return $id > 0 && current_user_can( 'delete_users' ) && aafm_user_can_checked( 'delete_user', $id, 'user' );
}

/**
 * Execute aafm/delete-user.
 *
 * Permanently removes a user via core wp_delete_user(), reassigning their content to
 * another existing user. Three guards: a reassign target is mandatory and must exist and
 * differ from the victim; the current user can never delete themselves; the last
 * administrator can never be deleted (a lockout guard). Uses wp_delete_user() - never raw
 * SQL - which lives in wp-admin/includes/user.php. On multisite that core function only
 * removes the user from the current site, so the return says removed_from_site instead
 * of claiming a deletion.
 *
 * @param array<string,mixed> $input Validated input.
 * @return array<string,mixed>|WP_Error
 */
function aafm_exec_delete_user( array $input ) {
	$id       = isset( $input['user_id'] ) ? absint( $input['user_id'] ) : 0;
	$reassign = isset( $input['reassign_to'] ) ? absint( $input['reassign_to'] ) : 0;
	// The victim's roles decide the last-admin guard below, so it is loaded inside the
	// checked-read scope: a caps load that fails refuses instead of reading as no role.
	$loaded = aafm_with_checked_reads(
		static fn(): array => array( 'user' => $id ? aafm_exact_object( 'user', $id ) : null ),
		aafm_generic_error()
	);
	$victim = is_wp_error( $loaded ) ? null : $loaded['user'];
	if ( ! $victim instanceof WP_User ) {
		// Named only when the database certainly holds no such user and the caller may list users;
		// a failed load, or a caller who may not see who exists, gets the generic refusal.
		if ( ! is_wp_error( $loaded ) && $id && current_user_can( 'list_users' ) && aafm_object_absent( 'user', $id ) ) {
			return new WP_Error(
				'aafm_user_not_found',
				__( 'No user has that id, so nothing was deleted.', 'agent-abilities-for-mcp' ),
				array( 'status' => 404 )
			);
		}
		return aafm_generic_error();
	}

	// Never delete the current user.
	if ( get_current_user_id() === $id ) {
		return new WP_Error(
			'aafm_cannot_delete_self',
			__( 'You cannot delete your own account, so nothing was deleted.', 'agent-abilities-for-mcp' ),
			array( 'status' => 400 )
		);
	}

	// The reassign target is mandatory, must exist, and must not be the victim.
	$target = $reassign && $reassign !== $id ? aafm_exact_object( 'user', $reassign ) : null;
	if ( ! $target instanceof WP_User ) {
		// A target the database certainly does not hold is named; a load that failed for any other reason
		// is not a statement about the user, so it keeps the generic refusal.
		if ( $reassign && $reassign !== $id && ! aafm_object_absent( 'user', $reassign ) ) {
			return aafm_generic_error();
		}
		return new WP_Error(
			'aafm_reassign_required',
			__( 'Pass reassign_to as the id of another existing user who takes over this user\'s content, so nothing was deleted.', 'agent-abilities-for-mcp' ),
			array( 'status' => 400 )
		);
	}

	$victim_is_admin = in_array( 'administrator', (array) $victim->roles, true );

	// Deleting an administrator runs inside the same last-admin critical section as the demote
	// path, so the count check and wp_delete_user() are serialized against concurrent calls and
	// two of them can't both pass the pre-check and orphan the site. A non-admin delete takes
	// the plain path. The check is re-run inside the lock.
	$deleter = static function () use ( $id, $reassign, $victim_is_admin ) {
		if ( $victim_is_admin && aafm_count_administrators() <= 1 ) {
			return aafm_last_administrator_error( 'delete' );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		$ok = wp_delete_user( $id, $reassign );
		if ( ! $ok ) {
			return aafm_generic_error();
		}

		// On multisite, core's wp_delete_user() only calls remove_user_from_blog() for the
		// current site: the network account, its other-site memberships, and its application
		// passwords all survive and keep authenticating. Report exactly that instead of a
		// deletion that never happened. Escalating to wpmu_delete_user() is deliberately NOT
		// done here - a per-site ability must never erase a network account.
		if ( is_multisite() ) {
			return array(
				'deleted'           => false,
				'removed_from_site' => true,
			);
		}

		return array( 'deleted' => true );
	};

	return $victim_is_admin
		? aafm_with_named_lock( AAFM_LAST_ADMIN_LOCK, $deleter )
		: $deleter();
}

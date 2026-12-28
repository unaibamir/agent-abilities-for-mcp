<?php
/**
 * The Connection tab's OAuth and Application Passwords tabs and their cards.
 *
 * Each card is a data function that returns plain arrays (what a REST route would serve) plus a
 * renderer that takes only that data.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Data for the "Registered clients" card.
 *
 * @return array{title:string,rule:string,count:int,rows:list<array<string,mixed>>,empty:array{title:string,hint:string}}
 */
function aafm_connection_clients_data(): array {
	$rows = array_values( aafm_oauth_list_clients() );
	return array(
		'title' => __( 'Registered clients', 'agent-abilities-for-mcp' ),
		'rule'  => sprintf(
			/* translators: %s: how long an unapproved registration is kept, for example "1 week". */
			__( 'A registration nobody approved is deleted automatically after %s. An app someone approved is kept until you revoke it.', 'agent-abilities-for-mcp' ),
			human_time_diff( 0, aafm_oauth_client_reap_ttl() )
		),
		'count' => count( $rows ),
		'rows'  => $rows,
		'empty' => array(
			'title' => __( 'No registered clients yet', 'agent-abilities-for-mcp' ),
			'hint'  => __( 'When an AI app registers over OAuth, it shows up here.', 'agent-abilities-for-mcp' ),
		),
	);
}

/**
 * Data for the "Active grants" card: one server page of aafm_oauth_grants_page() rows, each plus
 * its status, and the total that page was counted against. The page comes from the read-only
 * grants_page query argument, read as an integer the way PHP casts it (so "2junk" opens page 2); a
 * value with no leading positive whole number clamps to the first page and a number past the end
 * clamps to the last.
 *
 * @return array{title:string,rule:string,count:int,rows:list<array<string,mixed>>,page:int,pages:int,per_page:int,stale_tokens:int,empty:array{title:string,hint:string}}
 */
function aafm_connection_grants_data(): array {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only paging input, cast to an int and clamped by aafm_oauth_grants_page().
	$requested = isset( $_GET['grants_page'] ) && is_scalar( $_GET['grants_page'] ) ? (int) wp_unslash( $_GET['grants_page'] ) : 1;
	$per_page  = 50;
	$page      = aafm_oauth_grants_page( $requested, $per_page );
	$rows      = array_map( 'aafm_connection_grant_with_status', $page['rows'] );
	return array(
		'title'        => __( 'Active grants', 'agent-abilities-for-mcp' ),
		'rule'         => __( 'Each row is one person who approved one app. Revoking signs that app out for that person at once.', 'agent-abilities-for-mcp' ),
		'count'        => $page['total'],
		'rows'         => $rows,
		'page'         => $page['page'],
		'pages'        => $page['pages'],
		'per_page'     => $per_page,
		'stale_tokens' => aafm_oauth_stale_token_count(),
		'empty'        => array(
			'title' => __( 'No active grants yet', 'agent-abilities-for-mcp' ),
			'hint'  => __( 'When someone approves an AI app, the approval shows up here.', 'agent-abilities-for-mcp' ),
		),
	);
}

/**
 * A grant row plus the status the card and the grant AJAX answer show.
 *
 * @param array<string,mixed> $row Grant row.
 * @return array<string,mixed>
 */
function aafm_connection_grant_with_status( array $row ): array {
	$row['status'] = $row['expired'] ? 'expired' : ( $row['paused'] ? 'paused' : 'active' );
	return $row;
}

/**
 * The Active grants card's own address for one page, ending at the card.
 *
 * @param int $page Page number.
 * @return string Unescaped URL.
 */
function aafm_connection_grants_page_url( int $page ): string {
	return add_query_arg(
		array(
			'page'        => 'agent-abilities-for-mcp',
			'tab'         => 'connection',
			'grants_page' => $page,
		),
		admin_url( 'admin.php' )
	) . '#aafm-card-grants';
}

/**
 * A card's title with its row count, when there is anything to count.
 *
 * @param array{title:string,count:int} $data Card data.
 * @return string
 */
function aafm_connection_card_title( array $data ): string {
	if ( 0 === $data['count'] ) {
		return $data['title'];
	}
	return sprintf( '%1$s (%2$s)', $data['title'], number_format_i18n( $data['count'] ) );
}

/**
 * The empty state a card shows when it has no rows.
 *
 * @param array{title:string,hint:string} $text   Empty-state text.
 * @param bool                            $hidden Render it hidden, for a script to reveal.
 * @return string Escaped HTML.
 */
function aafm_connection_empty_state( array $text, bool $hidden = false ): string {
	return sprintf( '<div class="aafm-empty-state"%3$s><strong>%1$s</strong><br>%2$s</div>', esc_html( $text['title'] ), esc_html( $text['hint'] ), $hidden ? ' hidden' : '' );
}

/**
 * Render the "Registered clients" card.
 *
 * @param array{title:string,rule:string,count:int,rows:list<array<string,mixed>>,empty:array{title:string,hint:string}} $data aafm_connection_clients_data().
 * @return void
 */
function aafm_render_clients_card( array $data ): void {
	ob_start();
	if ( array() === $data['rows'] ) {
		echo aafm_connection_empty_state( $data['empty'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
	} else {
		echo '<div class="aafm-table-wrap">';
		echo '<table class="widefat striped aafm-oauth-table aafm-clients-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Client', 'agent-abilities-for-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Client ID', 'agent-abilities-for-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Redirect URIs', 'agent-abilities-for-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Created', 'agent-abilities-for-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Active tokens', 'agent-abilities-for-mcp' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'agent-abilities-for-mcp' ) . '</th>';
		printf(
			'<th scope="col"><span title="%1$s">%2$s</span></th>',
			esc_attr__( 'Marks this client as an AI agent connection rather than an ordinary human client, surfaced on the activity log.', 'agent-abilities-for-mcp' ),
			esc_html__( 'Agent', 'agent-abilities-for-mcp' )
		);
		echo '<th scope="col">' . esc_html__( 'Action', 'agent-abilities-for-mcp' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $data['rows'] as $client ) {
			$full_id  = $client['client_id'];
			$is_cimd  = aafm_oauth_is_cimd_id( $full_id );
			$short_id = $is_cimd ? aafm_oauth_client_short_id( $full_id ) : ( strlen( $full_id ) > 14 ? substr( $full_id, 0, 14 ) . '…' : $full_id );
			$name     = '' !== $client['client_name'] ? $client['client_name'] : __( '(unnamed client)', 'agent-abilities-for-mcp' );

			printf( '<tr data-client-row="%s">', esc_attr( $full_id ) );
			printf( '<td>%1$s%2$s</td>', esc_html( $name ), aafm_connection_app_host_html( $full_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
			// The cell cannot hold a full client id without breaking the table layout, so the
			// column stays truncated; a copy control carries the full id.
			echo '<td>';
			echo wp_kses(
				sprintf(
					'<span class="aafm-field-mono aafm-client-id-cell"><code title="%1$s">%2$s</code><button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-copy" data-copy="%1$s" aria-label="%5$s">%3$s<span class="aafm-copy-label">%4$s</span></button></span>',
					esc_attr( $full_id ),
					esc_html( $short_id ),
					aafm_icon( 'copy' ),
					esc_html__( 'Copy', 'agent-abilities-for-mcp' ),
					esc_attr__( 'Copy the full client ID', 'agent-abilities-for-mcp' )
				),
				aafm_admin_allowed_html()
			);
			echo '</td>';

			echo '<td>';
			if ( empty( $client['redirect_uris'] ) ) {
				echo '<span class="aafm-muted">' . esc_html__( 'None', 'agent-abilities-for-mcp' ) . '</span>';
			} else {
				$links = array();
				foreach ( $client['redirect_uris'] as $uri ) {
					$links[] = '<a href="' . esc_url( $uri ) . '" target="_blank" rel="noreferrer noopener">' . esc_html( $uri ) . '</a>';
				}
				echo wp_kses( implode( '<br>', $links ), aafm_admin_allowed_html() );
			}
			echo '</td>';

			printf( '<td>%s</td>', esc_html( aafm_format_admin_datetime( $client['created_at'] ) ) );
			printf( '<td class="aafm-client-tokens">%s</td>', esc_html( number_format_i18n( $client['active_tokens'] ) ) );

			echo '<td class="aafm-status-cell">';
			if ( $client['is_active'] ) {
				echo '<span class="aafm-pill aafm-pill-success">' . esc_html__( 'Active', 'agent-abilities-for-mcp' ) . '</span>';
			} else {
				echo '<span class="aafm-pill aafm-pill-neutral">' . esc_html__( 'Revoked', 'agent-abilities-for-mcp' ) . '</span>';
			}
			echo '</td>';

			printf(
				'<td><label class="aafm-switch"><input type="checkbox" class="aafm-client-agent-toggle" data-client-id="%1$s" aria-label="%3$s"%2$s><span class="aafm-switch-track"></span></label></td>',
				esc_attr( $full_id ),
				checked( ! empty( $client['is_agent_identity'] ), true, false ),
				esc_attr__( 'Agent identity', 'agent-abilities-for-mcp' )
			);

			echo '<td>';
			// An inactive app with a web address is a removal that failed half way; the same action finishes it.
			if ( $client['is_active'] || $is_cimd ) {
				printf(
					'<button type="button" class="aafm-btn aafm-btn-secondary aafm-revoke-client" data-client-id="%s">%s</button>',
					esc_attr( $full_id ),
					$client['is_active'] ? esc_html__( 'Revoke', 'agent-abilities-for-mcp' ) : esc_html__( 'Finish removing', 'agent-abilities-for-mcp' )
				);
			} else {
				echo '<span class="aafm-muted">' . esc_html__( 'Revoked', 'agent-abilities-for-mcp' ) . '</span>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '</div>';
	}
	aafm_render_section(
		array(
			'id'          => 'aafm-card-clients',
			'icon'        => 'groups',
			'title'       => aafm_connection_card_title( $data ),
			'description' => $data['rule'],
			'body'        => (string) ob_get_clean(),
		)
	);
}

/**
 * The line under an app's name that tells two apps with one name apart, or '' for a registered app.
 *
 * @param string $client_id OAuth client id.
 * @return string Escaped HTML.
 */
function aafm_connection_app_host_html( string $client_id ): string {
	if ( ! aafm_oauth_is_cimd_id( $client_id ) ) {
		return '';
	}
	/* translators: %s: host name of the web address the app uses as its ID, for example claude.ai. */
	return '<br><span class="aafm-muted aafm-app-host">' . esc_html( sprintf( __( 'Identified by %s', 'agent-abilities-for-mcp' ), aafm_oauth_client_short_id( $client_id ) ) ) . '</span>';
}

/**
 * The status pill for one grant.
 *
 * @param string $status 'active', 'paused' or 'expired'.
 * @return string Escaped HTML.
 */
function aafm_connection_grant_pill( string $status ): string {
	$pills = array(
		'active'  => array( 'aafm-pill-success', __( 'Active', 'agent-abilities-for-mcp' ) ),
		'paused'  => array( 'aafm-pill-warn', __( 'Paused', 'agent-abilities-for-mcp' ) ),
		'expired' => array( 'aafm-pill-neutral', __( 'Expired', 'agent-abilities-for-mcp' ) ),
	);
	$pill  = $pills[ $status ] ?? $pills['active'];
	return sprintf( '<span class="aafm-pill %1$s">%2$s</span>', esc_attr( $pill[0] ), esc_html( $pill[1] ) );
}

/**
 * Render the "Active grants" card.
 *
 * The "Current role" column reads each identity's LIVE role (aafm_oauth_grants_page()), never a
 * value captured at approval: a token acts with whatever the identity can do right now.
 *
 * @param array{title:string,rule:string,count:int,rows:list<array<string,mixed>>,page:int,pages:int,per_page:int,stale_tokens:int,empty:array{title:string,hint:string}} $data aafm_connection_grants_data().
 * @return void
 */
function aafm_render_grants_card( array $data ): void {
	ob_start();
	if ( $data['stale_tokens'] > 0 ) {
		echo '<div class="aafm-stale-tokens">';
		aafm_render_notice(
			'warning',
			sprintf(
				/* translators: %s: number of token rows. */
				_n(
					'%s token was issued for an old address of this site, so it can no longer connect. To connect again, each person who approved that app has to remove the connector and add it again with the address below. Ending old tokens removes no one\'s approval.',
					'%s tokens were issued for an old address of this site, so they can no longer connect. To connect again, each person who approved those apps has to remove the connector and add it again with the address below. Ending old tokens removes no one\'s approval.',
					$data['stale_tokens'],
					'agent-abilities-for-mcp'
				),
				number_format_i18n( $data['stale_tokens'] )
			)
		);
		echo wp_kses( aafm_help_copy_line( aafm_endpoint_url() ), aafm_admin_allowed_html() );
		printf(
			'<p><button type="button" class="aafm-btn aafm-btn-secondary aafm-revoke-stale-tokens">%1$s</button> <span class="aafm-stale-tokens-status" role="status" tabindex="-1"></span></p>',
			esc_html__( 'End old tokens', 'agent-abilities-for-mcp' )
		);
		echo '</div>';
	}
	if ( array() === $data['rows'] ) {
		echo aafm_connection_empty_state( $data['empty'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
	} else {
		$role_names_map = wp_roles()->get_names();
		$tomorrow       = (string) wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		$site_limit     = aafm_rate_limit_per_min();
		$preset_options = array();
		foreach ( aafm_access_presets() as $slug => $preset ) {
			$count                   = aafm_preset_count( 'custom' === $slug ? '' : $slug );
			$preset_options[ $slug ] = sprintf(
				/* translators: 1: preset name, 2: abilities it reaches, 3: abilities switched on. */
				__( '%1$s (up to %2$d of %3$d)', 'agent-abilities-for-mcp' ),
				$preset['label'],
				$count['allowed'],
				$count['enabled']
			);
		}

		// The same pager above and below the table, so a keyboard user reaches Next before the rows.
		$pager = static function ( string $label ) use ( $data ): string {
			if ( $data['pages'] <= 1 ) {
				return '';
			}
			$first = ( $data['page'] - 1 ) * $data['per_page'] + 1;
			$html  = '<nav class="aafm-pager aafm-grants-pager" aria-label="' . esc_attr( $label ) . '">';
			$html .= sprintf(
				'<span class="aafm-pager-status">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: first row shown, 2: last row shown, 3: total grants. */
						__( 'Showing %1$s to %2$s of %3$s', 'agent-abilities-for-mcp' ),
						number_format_i18n( $first ),
						number_format_i18n( $first + count( $data['rows'] ) - 1 ),
						number_format_i18n( $data['count'] )
					)
				)
			);
			if ( $data['page'] > 1 ) {
				$html .= sprintf(
					'<a class="aafm-btn aafm-btn-secondary aafm-btn-sm" href="%1$s" aria-label="%3$s">%2$s</a>',
					esc_url( aafm_connection_grants_page_url( $data['page'] - 1 ) ),
					esc_html__( 'Previous', 'agent-abilities-for-mcp' ),
					/* translators: 1: target page number, 2: total pages. Starts with the visible word "Previous". */
					esc_attr( sprintf( __( 'Previous page, %1$s of %2$s', 'agent-abilities-for-mcp' ), number_format_i18n( $data['page'] - 1 ), number_format_i18n( $data['pages'] ) ) )
				);
			}
			if ( $data['page'] < $data['pages'] ) {
				$html .= sprintf(
					'<a class="aafm-btn aafm-btn-secondary aafm-btn-sm" href="%1$s" aria-label="%3$s">%2$s</a>',
					esc_url( aafm_connection_grants_page_url( $data['page'] + 1 ) ),
					esc_html__( 'Next', 'agent-abilities-for-mcp' ),
					/* translators: 1: target page number, 2: total pages. Starts with the visible word "Next". */
					esc_attr( sprintf( __( 'Next page, %1$s of %2$s', 'agent-abilities-for-mcp' ), number_format_i18n( $data['page'] + 1 ), number_format_i18n( $data['pages'] ) ) )
				);
			}
			return $html . '</nav>';
		};
		echo $pager( __( 'Active grants pages', 'agent-abilities-for-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		echo '<div class="aafm-table-wrap">';
		// Paged on the server: admin.js leaves a data-aafm-server-paged table to the page links.
		echo '<table class="widefat striped aafm-oauth-table aafm-grants-table" data-aafm-server-paged="1"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'User', 'agent-abilities-for-mcp' ) . '</th>';
		printf(
			'<th scope="col"><span title="%1$s">%2$s</span></th>',
			esc_attr__( "The user's role right now, not necessarily what it was when they approved this connection. A token always acts with whatever this identity can currently do.", 'agent-abilities-for-mcp' ),
			esc_html__( 'Current role', 'agent-abilities-for-mcp' )
		);
		foreach ( array( __( 'App', 'agent-abilities-for-mcp' ), __( 'Access', 'agent-abilities-for-mcp' ), __( 'Last used', 'agent-abilities-for-mcp' ), __( 'Ends', 'agent-abilities-for-mcp' ), __( 'Limit', 'agent-abilities-for-mcp' ), __( 'Status', 'agent-abilities-for-mcp' ), __( 'Actions', 'agent-abilities-for-mcp' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $data['rows'] as $grant ) {
			$client_name = '' !== $grant['client_name'] ? $grant['client_name'] : __( '(unnamed client)', 'agent-abilities-for-mcp' );
			/* translators: 1: user login, 2: app name. */
			$who    = sprintf( _x( '%1$s, %2$s', 'OAuth grant: user login, app name', 'agent-abilities-for-mcp' ), $grant['user_login'], $client_name );
			$preset = '' === $grant['preset'] ? 'custom' : $grant['preset'];
			$ends   = null === $grant['expires_at'] ? '' : get_date_from_gmt( $grant['expires_at'], 'Y-m-d' );
			$rate   = $grant['rate'] > 0 ? (string) $grant['rate'] : '';

			printf(
				'<tr data-grant-row="%1$s|%2$s">',
				esc_attr( (string) $grant['user_id'] ),
				esc_attr( $grant['client_id'] )
			);
			printf(
				'<td>%1$s <span class="aafm-muted">(%2$s)</span></td>',
				esc_html( $grant['user_display'] ),
				esc_html( $grant['user_login'] )
			);

			echo '<td>';
			$role_names = array_map(
				static function ( $role_slug ) use ( $role_names_map ) {
					return isset( $role_names_map[ $role_slug ] ) ? translate_user_role( $role_names_map[ $role_slug ] ) : (string) $role_slug;
				},
				(array) $grant['user_roles']
			);
			$role_label = ! empty( $role_names ) ? implode( ', ', $role_names ) : __( 'No role', 'agent-abilities-for-mcp' );
			if ( ! empty( $grant['is_high_privilege'] ) ) {
				printf(
					'<span class="aafm-pill aafm-pill-warn" title="%1$s">%2$s</span>',
					esc_attr(
						! empty( $grant['is_administrator'] )
							? __( 'This connection currently acts with full administrator access.', 'agent-abilities-for-mcp' )
							: __( 'This connection acts with elevated permissions.', 'agent-abilities-for-mcp' )
					),
					esc_html( $role_label )
				);
			} else {
				echo esc_html( $role_label );
			}
			echo '</td>';

			printf( '<td>%1$s%2$s</td>', esc_html( $client_name ), aafm_connection_app_host_html( $grant['client_id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.

			/* translators: %s: user login and app name. */
			printf( '<td><select class="aafm-grant-preset" data-aafm-saved="%1$s" aria-label="%2$s">', esc_attr( $preset ), esc_attr( sprintf( __( 'Access for %s', 'agent-abilities-for-mcp' ), $who ) ) );
			foreach ( $preset_options as $slug => $label ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( $slug, $preset, false ), esc_html( $label ) );
			}
			echo '</select></td>';

			if ( null === $grant['last_used_at'] ) {
				echo '<td><span class="aafm-muted">' . esc_html__( 'Never', 'agent-abilities-for-mcp' ) . '</span></td>';
			} else {
				printf( '<td class="aafm-grant-last-used">%1$s<br><span class="aafm-muted">%2$s</span></td>', esc_html( aafm_format_admin_datetime( $grant['last_used_at'] ) ), esc_html( $grant['last_used_ip'] ) );
			}

			printf(
				'<td><input type="date" class="aafm-grant-expires" min="%1$s" value="%2$s" data-aafm-saved="%2$s" aria-label="%3$s"></td>',
				esc_attr( $tomorrow ),
				esc_attr( $ends ),
				/* translators: %s: user login and app name. */
				esc_attr( sprintf( __( 'End date for %s', 'agent-abilities-for-mcp' ), $who ) )
			);
			printf(
				'<td><input type="number" min="1" max="10000" step="1" class="aafm-grant-rate small-text" placeholder="%1$s" value="%2$s" data-aafm-saved="%2$s" aria-label="%3$s"></td>',
				esc_attr__( 'inherit', 'agent-abilities-for-mcp' ),
				esc_attr( $rate ),
				/* translators: %s: user login and app name. */
				esc_attr( sprintf( __( 'Calls a minute for %s', 'agent-abilities-for-mcp' ), $who ) )
			);
			echo '<td class="aafm-status-cell">' . aafm_connection_grant_pill( $grant['status'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.

			echo '<td class="aafm-grant-actions">';
			printf(
				'<button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-grant-save" data-user-id="%1$s" data-client-id="%2$s" aria-label="%3$s">%4$s</button> ',
				esc_attr( (string) $grant['user_id'] ),
				esc_attr( $grant['client_id'] ),
				/* translators: %s: user login and app name. */
				esc_attr( sprintf( __( 'Save changes for %s', 'agent-abilities-for-mcp' ), $who ) ),
				esc_html__( 'Save', 'agent-abilities-for-mcp' )
			);
			printf(
				'<button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-grant-pause" data-user-id="%1$s" data-client-id="%2$s" data-paused="%3$s" data-who="%6$s" aria-label="%4$s">%5$s</button> ',
				esc_attr( (string) $grant['user_id'] ),
				esc_attr( $grant['client_id'] ),
				$grant['paused'] ? '1' : '0',
				/* translators: %s: user login and app name. */
				esc_attr( sprintf( $grant['paused'] ? __( 'Resume %s', 'agent-abilities-for-mcp' ) : __( 'Pause %s', 'agent-abilities-for-mcp' ), $who ) ),
				$grant['paused'] ? esc_html__( 'Resume', 'agent-abilities-for-mcp' ) : esc_html__( 'Pause', 'agent-abilities-for-mcp' ),
				esc_attr( $who )
			);
			printf(
				'<button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-revoke-grant" data-user-id="%1$s" data-client-id="%2$s" aria-label="%3$s">%4$s</button>',
				esc_attr( (string) $grant['user_id'] ),
				esc_attr( $grant['client_id'] ),
				/* translators: %s: user login and app name. */
				esc_attr( sprintf( _x( 'Revoke %s', 'OAuth grant button label', 'agent-abilities-for-mcp' ), $who ) ),
				esc_html__( 'Revoke', 'agent-abilities-for-mcp' )
			);
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '</div>';
		// One message line for the whole table: a refused save names its app here, so no row grows taller.
		echo '<p class="aafm-grants-msg" role="status" aria-live="polite" hidden></p>';
		echo $pager( __( 'Active grants pages, below the table', 'agent-abilities-for-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		echo '<p class="aafm-card-desc">' . esc_html__( 'Access presets only narrow what you have switched on under Abilities. They never add anything.', 'agent-abilities-for-mcp' );
		if ( $site_limit > 0 ) {
			/* translators: %d: the site-wide calls-a-minute limit. */
			echo ' ' . esc_html( sprintf( __( 'A connection limit cannot go above the site limit (%d).', 'agent-abilities-for-mcp' ), $site_limit ) );
		}
		echo '</p>';
		if ( array() !== array_filter( array_column( $data['rows'], 'client_id' ), 'aafm_oauth_is_cimd_id' ) ) {
			echo '<p class="aafm-card-desc">' . esc_html__( 'Every device that uses an app identified by a web address with the same account shares one connection. Revoking it disconnects all of them.', 'agent-abilities-for-mcp' ) . '</p>';
		}
	}
	aafm_render_section(
		array(
			'id'          => 'aafm-card-grants',
			'icon'        => 'recent',
			'title'       => aafm_connection_card_title( $data ),
			'description' => $data['rule'],
			'body'        => (string) ob_get_clean(),
		)
	);
}

/**
 * Render the OAuth and Application Passwords tabs and both panels.
 *
 * @param bool $oauth_on Whether OAuth is enabled; it decides which tab starts selected and whether
 *                       the OAuth panel lists clients and grants.
 * @return void
 */
function aafm_render_connection_tabs( bool $oauth_on ): void {
	$tabs   = array(
		'oauth'         => __( 'OAuth', 'agent-abilities-for-mcp' ),
		'app-passwords' => __( 'Application Passwords', 'agent-abilities-for-mcp' ),
	);
	$active = $oauth_on ? 'oauth' : 'app-passwords';

	echo '<div class="aafm-conn-tabs aafm-subtabs" role="tablist" aria-label="' . esc_attr__( 'How agents connect', 'agent-abilities-for-mcp' ) . '">';
	foreach ( $tabs as $slug => $label ) {
		printf(
			'<button type="button" role="tab" class="aafm-conn-tab%1$s" id="aafm-conn-tab-%2$s" aria-controls="aafm-conn-panel-%2$s" aria-selected="%3$s" tabindex="%4$s" data-conn-tab="%2$s">%5$s</button>',
			$slug === $active ? ' is-active' : '',
			esc_attr( $slug ),
			$slug === $active ? 'true' : 'false',
			$slug === $active ? '0' : '-1',
			esc_html( $label )
		);
	}
	echo '</div>';

	$panel = static function ( string $slug, string $extra_class ) use ( $active ): void {
		printf(
			'<div role="tabpanel" class="aafm-conn-panel%3$s" id="aafm-conn-panel-%1$s" aria-labelledby="aafm-conn-tab-%1$s" data-conn-panel="%1$s"%2$s>',
			esc_attr( $slug ),
			$slug === $active ? '' : ' hidden',
			esc_attr( $extra_class )
		);
	};

	$panel( 'oauth', '' );
	echo '<div class="aafm-oauth-manage">';
	wp_nonce_field( 'aafm_admin', 'aafm_oauth_admin_nonce' );
	aafm_render_lifetimes_card( aafm_connection_lifetimes_data() );
	if ( $oauth_on ) {
		aafm_render_clients_card( aafm_connection_clients_data() );
		aafm_render_grants_card( aafm_connection_grants_data() );
	}
	echo '</div>'; // .aafm-oauth-manage
	echo '</div>'; // OAuth panel.

	// The class stays on the panel: admin.js scopes the Step 1 to 3 controls to it.
	$panel( 'app-passwords', ' aafm-app-password-fallback' );
	aafm_render_app_password_steps();
	echo '</div>'; // Application Passwords panel.
}

/**
 * The allowed token lifetimes, in seconds: access 5 minutes to 24 hours, refresh 1 hour to 90 days.
 *
 * @return array{access:array{0:int,1:int},refresh:array{0:int,1:int}}
 */
function aafm_oauth_ttl_bounds(): array {
	return array(
		'access'  => array( 5 * MINUTE_IN_SECONDS, DAY_IN_SECONDS ),
		'refresh' => array( HOUR_IN_SECONDS, 90 * DAY_IN_SECONDS ),
	);
}

/**
 * A stored lifetime as the database holds it, or the default when there is no usable row.
 *
 * @param string $option   Lifetime option name.
 * @param int    $fallback Default lifetime in seconds.
 * @return int
 */
function aafm_oauth_stored_ttl( string $option, int $fallback ): int {
	$row = aafm_option_row( $option );
	return $row['ok'] && $row['found'] && is_scalar( $row['value'] ) ? (int) $row['value'] : $fallback;
}

/**
 * Data for the "Token lifetimes and client registration" card.
 *
 * @return array{access:int,refresh:int,access_default:int,refresh_default:int,bounds:array{access:array{0:int,1:int},refresh:array{0:int,1:int}},dcr:bool,cimd:bool,cimd_status:string,oauth_enabled:bool}
 */
function aafm_connection_lifetimes_data(): array {
	return array(
		'access'          => aafm_oauth_stored_ttl( 'aafm_oauth_access_ttl', (int) AAFM_OAUTH_ACCESS_TTL ),
		'refresh'         => aafm_oauth_stored_ttl( 'aafm_oauth_refresh_ttl', (int) AAFM_OAUTH_REFRESH_TTL ),
		'access_default'  => (int) AAFM_OAUTH_ACCESS_TTL,
		'refresh_default' => (int) AAFM_OAUTH_REFRESH_TTL,
		'bounds'          => aafm_oauth_ttl_bounds(),
		'dcr'             => aafm_oauth_dcr_enabled(),
		'cimd'            => aafm_oauth_cimd_enabled(),
		'cimd_status'     => aafm_connection_cimd_status(),
		'oauth_enabled'   => aafm_oauth_enabled(),
	);
}

/**
 * What apps are told right now about identifying themselves with a web address.
 *
 * @return string One line, or '' while OAuth or the switch is off.
 */
function aafm_connection_cimd_status(): string {
	if ( ! aafm_oauth_enabled() || ! aafm_oauth_cimd_enabled() ) {
		return '';
	}
	$health = aafm_oauth_cimd_health();
	if ( null === $health ) {
		return __( 'Not checked yet. Choose Check my connection to test it.', 'agent-abilities-for-mcp' );
	}
	$text = $health['ok']
		/* translators: %s: date and time of the last check. */
		? __( 'This site tells apps that they can use a web address. Last checked %s.', 'agent-abilities-for-mcp' )
		/* translators: %s: date and time of the last check. */
		: __( 'This site does not tell apps that they can use a web address, because it could not reach an outside address when it last checked, %s. Choose Check my connection to test again.', 'agent-abilities-for-mcp' );
	return sprintf( $text, aafm_format_admin_datetime( gmdate( 'Y-m-d H:i:s', $health['checked'] ) ) );
}

/**
 * The number input and unit select for one lifetime. The unit is the largest that divides the
 * seconds evenly.
 *
 * @param string $kind    'access' or 'refresh'.
 * @param string $label   Row label.
 * @param int    $seconds Stored lifetime.
 * @param int    $fallback Default lifetime.
 * @return string Escaped HTML.
 */
function aafm_connection_ttl_row( string $kind, string $label, int $seconds, int $fallback ): string {
	$units = array(
		DAY_IN_SECONDS    => __( 'days', 'agent-abilities-for-mcp' ),
		HOUR_IN_SECONDS   => __( 'hours', 'agent-abilities-for-mcp' ),
		MINUTE_IN_SECONDS => __( 'minutes', 'agent-abilities-for-mcp' ),
	);
	$unit  = MINUTE_IN_SECONDS;
	foreach ( array_keys( $units ) as $size ) {
		if ( $seconds > 0 && 0 === $seconds % $size ) {
			$unit = $size;
			break;
		}
	}
	// ponytail: a stored value that is not a whole number of minutes shows rounded; saving the card rewrites it.
	$options = '';
	foreach ( $units as $size => $name ) {
		$options .= sprintf( '<option value="%1$d"%2$s>%3$s</option>', $size, selected( $size, $unit, false ), esc_html( $name ) );
	}
	$id = 'aafm-oauth-' . $kind . '-ttl';
	return sprintf(
		'<div class="aafm-set-row"><div class="aafm-set-label"><label for="%1$s">%2$s</label></div><div class="aafm-set-control"><input type="number" id="%1$s" class="small-text aafm-ttl-value" data-ttl="%3$s" data-saved="%4$d" min="1" step="1" value="%5$d"> <select class="aafm-ttl-unit" data-ttl="%3$s" aria-label="%6$s">%7$s</select><p class="help">%8$s</p></div></div>',
		esc_attr( $id ),
		esc_html( $label ),
		esc_attr( $kind ),
		$seconds,
		(int) round( $seconds / $unit ),
		/* translators: %s: which lifetime, for example "Access token lifetime". */
		esc_attr( sprintf( __( '%s unit', 'agent-abilities-for-mcp' ), $label ) ),
		$options,
		/* translators: %s: the default lifetime, for example "1 hour". */
		esc_html( sprintf( __( 'Default: %s', 'agent-abilities-for-mcp' ), human_time_diff( 0, $fallback ) ) )
	);
}

/**
 * Render the "Token lifetimes and client registration" card, collapsed.
 *
 * @param array<string,mixed> $data aafm_connection_lifetimes_data().
 * @return void
 */
function aafm_render_lifetimes_card( array $data ): void {
	$body  = aafm_connection_ttl_row( 'access', __( 'Access token lifetime', 'agent-abilities-for-mcp' ), (int) $data['access'], (int) $data['access_default'] );
	$body .= aafm_connection_ttl_row( 'refresh', __( 'Refresh token lifetime', 'agent-abilities-for-mcp' ), (int) $data['refresh'], (int) $data['refresh_default'] );
	$body .= sprintf(
		'<div class="aafm-set-row"><div class="aafm-set-label" id="aafm-lifetimes-dcr-title">%1$s</div><div class="aafm-set-control"><label class="aafm-switch"><input type="checkbox" id="aafm-lifetimes-dcr" data-saved="%2$s" aria-labelledby="aafm-lifetimes-dcr-title aafm-lifetimes-dcr-desc"%3$s><span class="aafm-switch-track"></span></label> <label for="aafm-lifetimes-dcr" id="aafm-lifetimes-dcr-desc">%4$s</label><p class="help">%5$s</p></div></div>',
		esc_html__( 'Dynamic client registration', 'agent-abilities-for-mcp' ),
		$data['dcr'] ? '1' : '0',
		checked( (bool) $data['dcr'], true, false ),
		esc_html__( 'Let apps register themselves. Apps that cannot identify themselves with a web address need this to connect.', 'agent-abilities-for-mcp' ),
		esc_html__( 'Turning this off closes a public endpoint that anyone can reach without logging in. New connections from apps that register themselves fail until you turn it back on.', 'agent-abilities-for-mcp' )
	);
	$body .= sprintf(
		'<div class="aafm-set-row"><div class="aafm-set-label"><label for="aafm-lifetimes-cimd">%1$s</label></div><div class="aafm-set-control"><label class="aafm-switch"><input type="checkbox" id="aafm-lifetimes-cimd" data-saved="%2$s" aria-describedby="aafm-lifetimes-cimd-help aafm-lifetimes-cimd-status"%3$s><span class="aafm-switch-track"></span></label><p class="help" id="aafm-lifetimes-cimd-help">%4$s</p><p class="help" id="aafm-lifetimes-cimd-status"%5$s>%6$s</p></div></div>',
		esc_html__( 'Let apps identify themselves with a web address', 'agent-abilities-for-mcp' ),
		$data['cimd'] ? '1' : '0',
		checked( (bool) $data['cimd'], true, false ),
		esc_html__( 'Apps such as Claude and ChatGPT can publish their details at a web address, and this site reads them when the approval page opens. If this site cannot reach outside addresses, apps register themselves instead, as long as Dynamic client registration is on. Turning this off stops new approvals this way. Apps you already approved stay connected until you revoke them. An app that signed in this way may need to be removed and added again in the app.', 'agent-abilities-for-mcp' ),
		'' === $data['cimd_status'] ? ' hidden' : '',
		esc_html( $data['cimd_status'] )
	);
	$body .= sprintf(
		'<p class="aafm-lifetimes-actions"><button type="button" class="aafm-btn aafm-btn-primary" id="aafm-lifetimes-save" disabled>%1$s</button> <span class="aafm-lifetimes-status" role="status"></span></p>',
		esc_html__( 'Save', 'agent-abilities-for-mcp' )
	);
	aafm_render_section(
		array(
			'id'          => 'aafm-oauth-lifetimes',
			'icon'        => 'clock',
			'collapsible' => true,
			'open'        => false,
			'title'       => __( 'Token lifetimes and client registration', 'agent-abilities-for-mcp' ),
			'description' => __( 'Applies to tokens issued from now on. Lowering a lifetime does not shorten tokens already issued; Revoke on the grants card below ends a connection at once.', 'agent-abilities-for-mcp' ),
			'body'        => $body,
		)
	);
}

/**
 * AJAX: save the token lifetimes, the dynamic client registration switch and the switch for apps
 * that identify themselves with a web address.
 *
 * Restrictive first: closing a way in is written before anything else and opening it after
 * everything else certified. A page loaded before an update does not send the last switch, which
 * then stays as it is.
 *
 * @return void
 */
function aafm_ajax_save_oauth_lifetimes(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; each value is type-checked and matched against a strict pattern below.
	$whole   = static function ( string $key ): ?int {
		$raw = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null;
		return is_string( $raw ) && 1 === preg_match( '/\A[1-9][0-9]{0,9}\z/', $raw ) ? (int) $raw : null;
	};
	$access  = $whole( 'aafm_oauth_access_ttl' );
	$refresh = $whole( 'aafm_oauth_refresh_ttl' );
	$dcr_raw = isset( $_POST['aafm_oauth_dcr_enabled'] ) ? wp_unslash( $_POST['aafm_oauth_dcr_enabled'] ) : null;

	$cimd_before = aafm_oauth_cimd_enabled();
	$cimd_raw    = isset( $_POST['aafm_oauth_cimd_enabled'] ) ? wp_unslash( $_POST['aafm_oauth_cimd_enabled'] ) : ( $cimd_before ? '1' : '0' );
	// phpcs:enable
	$bounds = aafm_oauth_ttl_bounds();
	if ( null === $access || null === $refresh || $access < $bounds['access'][0] || $access > $bounds['access'][1] || $refresh < $bounds['refresh'][0] || $refresh > $bounds['refresh'][1] || $access >= $refresh || ! in_array( $dcr_raw, array( '0', '1' ), true ) || ! in_array( $cimd_raw, array( '0', '1' ), true ) ) {
		wp_send_json_error( array( 'message' => __( 'Use whole numbers. The access token lifetime runs from 5 minutes to 24 hours, the refresh token lifetime from 1 hour to 90 days, and the access token must be shorter than the refresh token.', 'agent-abilities-for-mcp' ) ) );
	}
	$dcr_on     = '1' === $dcr_raw;
	$dcr_before = aafm_oauth_dcr_enabled();
	if ( ! $dcr_on && $dcr_before ) {
		if ( ! aafm_update_option_verified( 'aafm_oauth_dcr_enabled', '0' ) ) {
			wp_send_json_error( array( 'message' => aafm_switch_not_persisted_message( __( 'Dynamic client registration', 'agent-abilities-for-mcp' ) ) ) );
		}
		aafm_log_setting_change( 'aafm/oauth-dcr', __( 'Dynamic client registration turned off', 'agent-abilities-for-mcp' ) );
	}
	if ( '0' === $cimd_raw && $cimd_before ) {
		if ( ! aafm_update_option_verified( 'aafm_oauth_cimd_enabled', '0' ) ) {
			wp_send_json_error( array( 'message' => aafm_switch_not_persisted_message( __( 'Let apps identify themselves with a web address', 'agent-abilities-for-mcp' ) ) ) );
		}
		aafm_log_setting_change( 'aafm/oauth-cimd', __( 'App details by web address turned off', 'agent-abilities-for-mcp' ) );
	}
	$lifetimes = array(
		'aafm_oauth_access_ttl'  => array( $access, (int) AAFM_OAUTH_ACCESS_TTL, __( 'Access token lifetime', 'agent-abilities-for-mcp' ) ),
		'aafm_oauth_refresh_ttl' => array( $refresh, (int) AAFM_OAUTH_REFRESH_TTL, __( 'Refresh token lifetime', 'agent-abilities-for-mcp' ) ),
	);
	foreach ( $lifetimes as $option => $lifetime ) {
		list( $new, $default, $label ) = $lifetime;
		$old                           = aafm_oauth_stored_ttl( $option, $default ); // The database value, not the cache.
		if ( $old === $new ) {
			continue;
		}
		if ( ! aafm_update_option_verified( $option, $new ) ) {
			wp_send_json_error( array( 'message' => aafm_switch_not_persisted_message( $label ) ) );
		}
		aafm_log_setting_change(
			'aafm/oauth-lifetimes',
			sprintf(
				/* translators: 1: which lifetime, 2: old value, 3: new value. */
				__( '%1$s changed from %2$s to %3$s', 'agent-abilities-for-mcp' ),
				$label,
				human_time_diff( 0, $old ),
				human_time_diff( 0, $new )
			)
		);
	}
	if ( $dcr_on && ! $dcr_before ) {
		if ( ! aafm_update_option_verified( 'aafm_oauth_dcr_enabled', '1' ) ) {
			wp_send_json_error( array( 'message' => aafm_paired_write_partial_failure_message( __( 'The token lifetimes', 'agent-abilities-for-mcp' ), __( 'Dynamic client registration', 'agent-abilities-for-mcp' ) ) ) );
		}
		aafm_log_setting_change( 'aafm/oauth-dcr', __( 'Dynamic client registration turned on', 'agent-abilities-for-mcp' ) );
	}
	if ( '1' === $cimd_raw && ! $cimd_before ) {
		if ( ! aafm_update_option_verified( 'aafm_oauth_cimd_enabled', '1' ) ) {
			wp_send_json_error( array( 'message' => aafm_paired_write_partial_failure_message( __( 'The token lifetimes', 'agent-abilities-for-mcp' ), __( 'Let apps identify themselves with a web address', 'agent-abilities-for-mcp' ) ) ) );
		}
		aafm_log_setting_change( 'aafm/oauth-cimd', __( 'App details by web address turned on', 'agent-abilities-for-mcp' ) );
		aafm_oauth_cimd_run_check();
	}
	wp_send_json_success( aafm_connection_lifetimes_data() );
}

/**
 * One grant row as the Active grants card shows it, from any page, or null when there is no such
 * grant on an active client.
 *
 * @param int    $user_id   Approving user.
 * @param string $client_id OAuth client id.
 * @return array<string,mixed>|null
 */
function aafm_connection_grant_row( int $user_id, string $client_id ): ?array {
	$row = aafm_oauth_get_grant( $client_id, $user_id );
	return null === $row ? null : aafm_connection_grant_with_status( $row );
}

/**
 * AJAX: deactivate every token issued for an old address of this site (owner click only). The
 * answer states how many token rows were deactivated. Consent rows are never touched.
 *
 * @return void
 */
function aafm_ajax_revoke_stale_tokens(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	$ended = aafm_oauth_revoke_stale_tokens();
	if ( $ended < 0 ) {
		aafm_log_setting_change( 'aafm/oauth-stale-tokens', __( 'Could not end the tokens issued for an old site address', 'agent-abilities-for-mcp' ), false );
		wp_send_json_error( array( 'message' => __( 'Could not end the old tokens. Please try again.', 'agent-abilities-for-mcp' ) ) );
	}
	/* translators: %d: number of token rows. */
	aafm_log_setting_change( 'aafm/oauth-stale-tokens', sprintf( _n( 'Ended %d token issued for an old site address', 'Ended %d tokens issued for an old site address', $ended, 'agent-abilities-for-mcp' ), $ended ) );
	wp_send_json_success(
		array(
			'deactivated' => $ended,
			'message'     => sprintf(
				/* translators: %s: number of token rows. */
				_n( 'Ended %s token issued for an old address of this site.', 'Ended %s tokens issued for an old address of this site.', $ended, 'agent-abilities-for-mcp' ),
				number_format_i18n( $ended )
			) . ( $ended > 0 ? ' ' . __( 'Reload the page to update the Active tokens counts.', 'agent-abilities-for-mcp' ) : '' ),
		)
	);
}

/**
 * AJAX: change one grant's pause, access preset, end date or rate override.
 *
 * Each field is optional; an absent field is left alone. preset, expires and rate must arrive with
 * the value the browser last saw (expect_*), and nothing is written when the stored value has moved,
 * so a stale tab cannot undo another admin's change.
 *
 * @return void
 */
function aafm_ajax_oauth_update_grant(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; every caller type-checks the raw value, so an array is refused, never cast.
	$field = static function ( string $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null;
	};
	// phpcs:enable
	$user_id = is_string( $field( 'user_id' ) ) ? absint( $field( 'user_id' ) ) : 0;
	$client  = is_string( $field( 'client_id' ) ) ? sanitize_text_field( $field( 'client_id' ) ) : '';
	// The grant must be one the Active grants card lists (an active client, an existing user), so
	// nothing is written to a consent whose client was revoked and the answer always carries the row.
	if ( $user_id <= 0 || '' === $client || null === aafm_connection_grant_row( $user_id, $client ) ) {
		wp_send_json_error( array( 'message' => __( 'Missing grant.', 'agent-abilities-for-mcp' ) ) );
	}
	$refuse  = __( 'That value is not allowed.', 'agent-abilities-for-mcp' );
	$changes = array();
	$logs    = array();

	$paused = $field( 'paused' );
	if ( null !== $paused ) {
		if ( ! in_array( $paused, array( '0', '1' ), true ) ) {
			wp_send_json_error( array( 'message' => $refuse ) );
		}
		$changes['paused'] = '1' === $paused;
		$logs[]            = $changes['paused'] ? __( 'Connection paused', 'agent-abilities-for-mcp' ) : __( 'Connection resumed', 'agent-abilities-for-mcp' );
	}
	$state = aafm_oauth_grant_state( $user_id, $client );
	if ( null === $state ) {
		wp_send_json_error( array( 'message' => $refuse ) );
	}
	// ponytail: the baseline compare happens in PHP before the UPDATE, a window of milliseconds; a
	// compare-and-set in the UPDATE's WHERE is the upgrade if two admins ever collide that tightly.
	$moved    = __( 'This connection was changed in another tab or by another admin. Reload the page to see the current settings.', 'agent-abilities-for-mcp' );
	$baseline = static function ( string $key, string $current ) use ( $field, $moved ): void {
		$expected = $field( 'expect_' . $key );
		if ( ! is_string( $expected ) || $expected !== $current ) {
			wp_send_json_error( array( 'message' => $moved ) );
		}
	};

	$preset = $field( 'preset' );
	if ( null !== $preset ) {
		if ( ! is_string( $preset ) || ! isset( aafm_access_presets()[ $preset ] ) ) {
			wp_send_json_error( array( 'message' => $refuse ) );
		}
		$baseline( 'preset', '' === $state['preset'] ? 'custom' : $state['preset'] );
		$changes['preset'] = aafm_preset_normalize( $preset );
		/* translators: %s: access preset name, for example "Read only". */
		$logs[] = sprintf( __( 'Access preset changed to %s', 'agent-abilities-for-mcp' ), aafm_access_presets()[ $preset ]['label'] );
	}

	$day = $field( 'expires' );
	if ( null !== $day ) {
		$baseline( 'expires', null === $state['expires_at'] ? '' : get_date_from_gmt( $state['expires_at'], 'Y-m-d' ) );
		if ( '' === $day ) {
			$changes['expires_at'] = null;
			$logs[]                = __( 'End date removed', 'agent-abilities-for-mcp' );
		} else {
			$valid = aafm_activity_valid_date( $day );
			$utc   = null === $valid ? '' : get_gmt_from_date( $valid . ' 23:59:59' );
			if ( '' === $utc || $utc <= gmdate( 'Y-m-d H:i:s' ) ) {
				wp_send_json_error( array( 'message' => __( 'Pick a date in the future. To stop a connection now, pause or revoke it.', 'agent-abilities-for-mcp' ) ) );
			}
			$changes['expires_at'] = $utc;
			/* translators: %s: the end date, Y-m-d. */
			$logs[] = sprintf( __( 'End date set to %s', 'agent-abilities-for-mcp' ), $valid );
		}
	}

	$rate = $field( 'rate' );
	if ( null !== $rate ) {
		$baseline( 'rate', $state['rate'] > 0 ? (string) $state['rate'] : '' );
		if ( '' === $rate ) {
			$changes['rate'] = 0;
			$logs[]          = __( 'Rate limit override removed', 'agent-abilities-for-mcp' );
		} elseif ( is_string( $rate ) && 1 === preg_match( '/\A[1-9][0-9]{0,4}\z/', $rate ) && (int) $rate <= 10000 ) {
			$changes['rate'] = (int) $rate;
			/* translators: %d: calls per minute. */
			$logs[] = sprintf( __( 'Rate limit set to %d a minute', 'agent-abilities-for-mcp' ), (int) $rate );
		} else {
			wp_send_json_error( array( 'message' => __( 'Use a whole number from 1 to 10,000 calls a minute, or leave it empty to use the site limit.', 'agent-abilities-for-mcp' ) ) );
		}
	}

	if ( array() === $changes ) {
		wp_send_json_error( array( 'message' => __( 'Nothing to change.', 'agent-abilities-for-mcp' ) ) );
	}
	if ( ! aafm_oauth_grant_update( $user_id, $client, $changes ) ) {
		wp_send_json_error( array( 'message' => __( 'The change did not take. Reload the page and try again.', 'agent-abilities-for-mcp' ) ) );
	}
	foreach ( $logs as $detail ) {
		aafm_log_setting_change( 'aafm/oauth-grant', $detail . sprintf( ' (user ID %1$d, app %2$s)', $user_id, aafm_oauth_client_short_id( $client ) ) );
	}
	wp_send_json_success( aafm_connection_grant_row( $user_id, $client ) );
}

/**
 * Data for the Application Passwords card: the passwords of the agent users this plugin created.
 *
 * @return array{title:string,rule:string,available:bool,unavailable:string,users:list<array{user_id:int,login:string,passwords:list<array{uuid:string,name:string,created:int,last_used:?int,last_ip:string}>}>,empty:array{title:string,hint:string}}
 */
function aafm_connection_app_passwords_data(): array {
	$users = array();
	foreach ( aafm_created_agent_users() as $user_id ) {
		$user = aafm_exact_object( 'user', (int) $user_id );
		if ( ! $user instanceof WP_User ) {
			continue;
		}
		$passwords = array();
		foreach ( WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $item ) {
			$passwords[] = array(
				'uuid'      => (string) $item['uuid'],
				'name'      => (string) $item['name'],
				'created'   => (int) $item['created'],
				'last_used' => empty( $item['last_used'] ) ? null : (int) $item['last_used'],
				'last_ip'   => (string) ( $item['last_ip'] ?? '' ),
			);
		}
		$users[] = array(
			'user_id'   => (int) $user->ID,
			'login'     => (string) $user->user_login,
			'passwords' => $passwords,
		);
	}
	$doctor = aafm_doctor_check_app_passwords();
	return array(
		'title'       => __( 'Application Passwords', 'agent-abilities-for-mcp' ),
		'rule'        => __( 'Application Passwords on the agent users this plugin created. Revoke any you no longer use.', 'agent-abilities-for-mcp' ),
		'available'   => 'pass' === $doctor['status'],
		'unavailable' => 'pass' === $doctor['status'] ? '' : (string) $doctor['detail'],
		'users'       => $users,
		'empty'       => array(
			'title' => __( 'No Application Passwords yet', 'agent-abilities-for-mcp' ),
			'hint'  => __( 'Create the agent user in Step 1 below, then add an Application Password on its profile (Users, Profile, Application Passwords).', 'agent-abilities-for-mcp' ),
		),
	);
}

/**
 * Render the Application Passwords card.
 *
 * @param array<string,mixed> $data aafm_connection_app_passwords_data().
 * @return void
 */
function aafm_render_app_passwords_card( array $data ): void {
	$body = '';
	if ( ! $data['available'] ) {
		$body .= '<p class="aafm-app-passwords-off">' . esc_html( $data['unavailable'] ) . '</p>';
	}
	$listed = 0;
	foreach ( $data['users'] as $user ) {
		if ( array() === $user['passwords'] ) {
			continue;
		}
		$listed += count( $user['passwords'] );
		$body   .= '<h4>' . esc_html( $user['login'] ) . '</h4>';
		$body   .= '<div class="aafm-table-wrap"><table class="widefat striped aafm-oauth-table aafm-app-passwords-table"><thead><tr>';
		foreach ( array( __( 'Name', 'agent-abilities-for-mcp' ), __( 'Created', 'agent-abilities-for-mcp' ), __( 'Last used', 'agent-abilities-for-mcp' ), __( 'IP', 'agent-abilities-for-mcp' ), __( 'Action', 'agent-abilities-for-mcp' ) ) as $heading ) {
			$body .= '<th>' . esc_html( $heading ) . '</th>';
		}
		$body .= '</tr></thead><tbody>';
		foreach ( $user['passwords'] as $item ) {
			$never = '<span class="aafm-muted">' . esc_html__( 'Never', 'agent-abilities-for-mcp' ) . '</span>';
			$body .= sprintf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td><button type="button" class="aafm-btn aafm-btn-secondary aafm-btn-sm aafm-revoke-app-password" data-user-id="%5$d" data-uuid="%6$s" aria-label="%7$s">%8$s</button></td></tr>',
				esc_html( $item['name'] ),
				esc_html( aafm_format_admin_datetime( gmdate( 'Y-m-d H:i:s', $item['created'] ) ) ),
				null === $item['last_used'] ? $never : esc_html( aafm_format_admin_datetime( gmdate( 'Y-m-d H:i:s', $item['last_used'] ) ) ),
				'' === $item['last_ip'] ? $never : esc_html( $item['last_ip'] ),
				$user['user_id'],
				esc_attr( $item['uuid'] ),
				/* translators: %s: Application Password name. */
				esc_attr( sprintf( _x( 'Revoke %s', 'Application Password button label', 'agent-abilities-for-mcp' ), $item['name'] ) ),
				esc_html__( 'Revoke', 'agent-abilities-for-mcp' )
			);
		}
		$body .= '</tbody></table></div>';
	}
	$body .= aafm_connection_empty_state( $data['empty'], $listed > 0 );
	$body .= sprintf(
		'<p class="aafm-card-desc">%1$s <a href="%2$s">%3$s</a></p>',
		esc_html__( 'Passwords on other accounts are managed on each user\'s profile.', 'agent-abilities-for-mcp' ),
		esc_url( admin_url( 'users.php' ) ),
		esc_html__( 'Users', 'agent-abilities-for-mcp' )
	);
	aafm_render_section(
		array(
			'id'          => 'aafm-card-app-passwords',
			'class'       => 'aafm-app-passwords-card',
			'icon'        => 'key',
			'title'       => $data['title'],
			'description' => $data['rule'],
			'body'        => $body,
		)
	);
}

/**
 * AJAX: revoke one Application Password of a plugin-created agent user.
 *
 * @return void
 */
function aafm_ajax_revoke_app_password(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; both values are type-checked, the uuid by wp_is_uuid().
	$raw_user = isset( $_POST['user_id'] ) ? wp_unslash( $_POST['user_id'] ) : null;
	$uuid     = isset( $_POST['uuid'] ) ? wp_unslash( $_POST['uuid'] ) : null;
	// phpcs:enable
	$user_id = is_string( $raw_user ) ? absint( $raw_user ) : 0;
	if ( $user_id <= 0 || ! is_string( $uuid ) || ! wp_is_uuid( $uuid ) || ! in_array( $user_id, array_map( 'intval', aafm_created_agent_users() ), true ) || ! aafm_user_can_checked( 'delete_app_password', $user_id, 'user' ) ) {
		wp_send_json_error( array( 'message' => __( 'That Application Password cannot be revoked here.', 'agent-abilities-for-mcp' ) ) );
	}
	$deleted = WP_Application_Passwords::delete_application_password( $user_id, $uuid );
	if ( is_wp_error( $deleted ) || null !== WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) ) {
		wp_send_json_error( array( 'message' => __( 'Could not revoke the Application Password. Please try again.', 'agent-abilities-for-mcp' ) ) );
	}
	/* translators: %d: user ID. */
	aafm_log_setting_change( 'aafm/app-password-revoked', sprintf( __( 'Application Password revoked (user ID %d)', 'agent-abilities-for-mcp' ), $user_id ) );
	wp_send_json_success(
		array(
			'user_id' => $user_id,
			'uuid'    => $uuid,
		)
	);
}

/**
 * The warning shown at the top of the Connection tab; hidden while access is not paused, so the
 * script can reveal it without a reload.
 *
 * @return void
 */
function aafm_render_pause_all_notice(): void {
	echo '<div class="aafm-pause-all-notice"' . ( aafm_pause_all() ? '' : ' hidden' ) . '>';
	aafm_render_notice( 'warning', __( 'All MCP access through this site is paused. Agents get a refusal until you resume it below.', 'agent-abilities-for-mcp' ) );
	echo '</div>';
}

/**
 * Render the "Pause all access" card.
 *
 * @return void
 */
function aafm_render_pause_all_card(): void {
	$paused = aafm_pause_all();
	aafm_render_section(
		array(
			'id'          => 'aafm-card-pause-all',
			'icon'        => 'pause',
			'title'       => __( 'Pause all access', 'agent-abilities-for-mcp' ),
			'description' => __( 'Stops all MCP access through this site at once: this plugin\'s endpoint and the MCP adapter\'s default server, for OAuth apps and Application Passwords alike. Nothing is deleted; resume to carry on. Application Passwords still work with the rest of the WordPress REST API; this switch does not close that.', 'agent-abilities-for-mcp' ),
			'body'        => sprintf(
				'<p><button type="button" class="aafm-btn %1$s" id="aafm-pause-all" aria-pressed="%2$s">%3$s</button> <span class="aafm-pause-all-status" role="status"></span></p>',
				$paused ? 'aafm-btn-primary' : 'aafm-btn-secondary',
				$paused ? 'true' : 'false',
				$paused ? esc_html__( 'Resume all access', 'agent-abilities-for-mcp' ) : esc_html__( 'Pause all access', 'agent-abilities-for-mcp' )
			),
		)
	);
}

/**
 * AJAX: turn pause-all on or off.
 *
 * @return void
 */
function aafm_ajax_set_pause_all(): void {
	check_ajax_referer( 'aafm_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'agent-abilities-for-mcp' ) ), 403 );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified above; only '0' or '1' is accepted.
	$raw = isset( $_POST['paused'] ) ? wp_unslash( $_POST['paused'] ) : null;
	if ( ! in_array( $raw, array( '0', '1' ), true ) ) {
		wp_send_json_error( array( 'message' => __( 'That value is not allowed.', 'agent-abilities-for-mcp' ) ) );
	}
	$on     = '1' === $raw;
	$before = aafm_pause_all();
	if ( ! aafm_set_pause_all( $on ) ) {
		wp_send_json_error( array( 'message' => aafm_switch_not_persisted_message( __( 'Pause all access', 'agent-abilities-for-mcp' ) ) ) );
	}
	if ( $before !== $on ) {
		aafm_log_setting_change( 'aafm/pause-all-access', $on ? __( 'All access paused', 'agent-abilities-for-mcp' ) : __( 'All access resumed', 'agent-abilities-for-mcp' ) );
	}
	wp_send_json_success( array( 'paused' => $on ) );
}

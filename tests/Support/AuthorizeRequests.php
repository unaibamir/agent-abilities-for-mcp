<?php
/**
 * Drives the whole authorize handler the way a browser does: the raw query string goes in, and the
 * page or the redirect comes out.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Support;

trait AuthorizeRequests {

	/**
	 * Send one request to the authorize handler. Every branch of it ends in exit, so the request is
	 * unwound with an exception: at the redirect, at the status line of an error page (the page is then
	 * built from the arguments the handler passed), behind the form of the approval page, or where
	 * the address goes to Google's relay (the page is then sent by a process of its own, see
	 * send_to_app()). `headers` holds what the handler tried to send.
	 *
	 * @param string                    $query Raw query string without the route marker.
	 * @param array<string,string>|null $post  Form fields for a POST, null for a GET.
	 * @param string                    $path  Path of the request address.
	 * @return array{redirect:?string,status:?int,html:string,headers:array<string,string>}
	 * @throws \RuntimeException When the handler itself throws one.
	 */
	protected function authorize( string $query, ?array $post = null, string $path = '/' ): array {
		$out      = array(
			'redirect' => null,
			'status'   => null,
			'html'     => '',
			'headers'  => array(),
		);
		$stop     = new \RuntimeException( 'aafm_test_stop' );
		$redirect = function ( $location ) use ( &$out, $stop ) {
			if ( ! in_array( 'wp_redirect', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'function' ), true ) ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the filter without the redirect: the page for Google's relay.
				$sent           = $this->send_to_app( (string) $location );
				$out['status']  = $sent['status'];
				$out['html']    = $sent['body'];
				$out['headers'] = $sent['headers'];
				throw $stop;
			}
			$out['redirect'] = wp_sanitize_redirect( (string) $location );
			throw $stop;
		};
		$status   = static function ( $header, $code ) use ( &$out, $stop ) {
			$out['status'] = (int) $code;
			if ( 200 === (int) $code ) {
				return $header;
			}
			foreach ( debug_backtrace() as $frame ) { // phpcs:ignore PHPCompatibility.FunctionUse.ArgumentFunctionsReportCurrentValue, WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- reads the arguments of the error page call.
				if ( 'aafm_oauth_render_local_error' === $frame['function'] ) {
					$out['html'] = aafm_oauth_local_error_html( $frame['args'][1], $frame['args'][2] ?? '' );
				}
			}
			throw $stop;
		};
		$footer   = static function ( $translation, $text ) use ( $stop ) {
			if ( 'Secured by Agent Abilities for MCP' === $text ) {
				throw $stop;
			}
			return $translation;
		};
		add_filter( 'wp_redirect', $redirect, 1 );
		add_filter( 'status_header', $status, 1, 2 );
		add_filter( 'gettext_agent-abilities-for-mcp', $footer, 1, 2 );

		// phpcs:disable WordPress.Security.NonceVerification -- snapshot, restored below.
		$before = array( $_GET, $_POST, $_SERVER );
		// phpcs:enable
		$query = 'aafm_oauth=authorize' . ( '' === $query ? '' : '&' . $query );
		$get   = array();
		parse_str( $query, $get );
		$_GET                      = wp_slash( $get );
		$_POST                     = wp_slash( (array) $post );
		$_SERVER['REQUEST_METHOD'] = null === $post ? 'GET' : 'POST';
		$_SERVER['REQUEST_URI']    = wp_slash( $path . '?' . $query );
		$_SERVER['HTTPS']          = 'on';

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the test process has already sent its headers.
		set_error_handler(
			static function ( $errno, $errstr ) use ( &$out ) {
				if ( false === strpos( $errstr, 'Cannot modify header information' ) ) {
					return false;
				}
				foreach ( debug_backtrace() as $frame ) { // phpcs:ignore PHPCompatibility.FunctionUse.ArgumentFunctionsReportCurrentValue, WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- reads the header that could not be sent.
					if ( 'header' === $frame['function'] && false !== strpos( $frame['args'][0], ': ' ) ) {
						list( $name, $value )    = explode( ': ', $frame['args'][0], 2 );
						$out['headers'][ $name ] = $value;
					}
				}
				return true;
			},
			E_WARNING
		);
		ob_start();
		try {
			aafm_oauth_handle_authorize();
		} catch ( \RuntimeException $e ) {
			if ( $e !== $stop ) {
				throw $e;
			}
		} finally {
			$page = (string) ob_get_clean();
			restore_error_handler();
			remove_filter( 'wp_redirect', $redirect, 1 );
			remove_filter( 'status_header', $status, 1 );
			remove_filter( 'gettext_agent-abilities-for-mcp', $footer, 1 );
			list( $_GET, $_POST, $_SERVER ) = $before;
		}
		if ( 200 === $out['status'] && '' !== $page ) {
			$out['html'] = $page;
		}
		return $out;
	}

	/**
	 * What aafm_oauth_send_to_app() really sends for a POST. It ends in exit, so it runs in a process of
	 * its own.
	 *
	 * @param string      $url      Address of the app with the answer.
	 * @param string|null $filtered What a wp_redirect filter returns, null to leave the address alone.
	 * @return array{status:?int,headers:array<string,string>,filter:list<array{string,int}>,body:string}
	 */
	protected function send_to_app( string $url, ?string $filtered = null ): array {
		$arguments = array( PHP_BINARY, dirname( __DIR__ ) . '/Fixtures/send-to-app.php', ABSPATH, $url );
		if ( null !== $filtered ) {
			$arguments[] = $filtered;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- fixed script, escaped arguments.
		$output = (string) shell_exec( implode( ' ', array_map( 'escapeshellarg', $arguments ) ) . ' 2>&1' );
		$sent   = json_decode( trim( $output ), true );
		$this->assertIsArray( $sent, $output );
		return $sent;
	}

	/**
	 * A valid authorize query, every value percent-encoded once.
	 *
	 * @param string               $client_id Client ID.
	 * @param string               $redirect  Redirect address.
	 * @param array<string,string> $extra     Fields to add or replace.
	 * @return string
	 */
	protected function authorize_query( string $client_id, string $redirect, array $extra = array() ): string {
		return http_build_query(
			array_merge(
				array(
					'response_type'         => 'code',
					'client_id'             => $client_id,
					'redirect_uri'          => $redirect,
					'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
					'code_challenge_method' => 'S256',
					'state'                 => 'xyz',
				),
				$extra
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * The fields the approval form posts when nothing in it is changed, read the way a browser reads them.
	 *
	 * @param string $html Page HTML.
	 * @return array<string,string>
	 */
	protected function form_fields( string $html ): array {
		$document = new \DOMDocument();
		$quiet    = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $quiet );
		$fields = array();
		foreach ( $document->getElementsByTagName( 'input' ) as $input ) {
			if ( 'hidden' === $input->getAttribute( 'type' ) || $input->hasAttribute( 'checked' ) ) {
				$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
			}
		}
		return $fields;
	}

	/**
	 * Send the form of a drawn approval page.
	 *
	 * @param string               $html     Page HTML.
	 * @param string               $decision 'approve' or 'deny'.
	 * @param array<string,string> $extra    Fields to add or replace.
	 * @return array{redirect:?string,status:?int,html:string,headers:array<string,string>}
	 */
	protected function submit_form( string $html, string $decision = 'approve', array $extra = array() ): array {
		return $this->authorize( '', array_merge( $this->form_fields( $html ), array( 'aafm_oauth_decision' => $decision ), $extra ) );
	}

	/**
	 * The query of an address.
	 *
	 * @param string|null $url Address.
	 * @return array<string,string>
	 */
	protected function query_of( ?string $url ): array {
		$query = array();
		parse_str( (string) wp_parse_url( (string) $url, PHP_URL_QUERY ), $query );
		return $query;
	}

	/**
	 * The address the login page sends the user back to, after WordPress's own redirect cleaning.
	 *
	 * @param string $query Raw authorize query.
	 * @param string $path  Path of the request address.
	 * @return string
	 */
	protected function login_return( string $query, string $path = '/' ): string {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$out = $this->authorize( $query, null, $path );
		wp_set_current_user( $user );
		$this->assertStringContainsString( 'wp-login.php', (string) $out['redirect'] );
		return wp_sanitize_redirect( $this->query_of( $out['redirect'] )['redirect_to'] ?? '' );
	}

	/**
	 * Values of `state` that sanitizing, escaping or the login page could change.
	 *
	 * @return list<string>
	 */
	protected function awkward_states(): array {
		return array(
			'vscode://x/cb?nonce=a%2Fb%3D&w=1',
			"&amp; &lt;b> <i>t</i> \"q\" 'q' a+b  two \u{e9} {x} ;// \$|^` %0a end\\",
		);
	}

	/**
	 * Send every awkward `state` through the page, the form, both answers and the login page, and
	 * expect the identical string back each time.
	 *
	 * @param string $client_id Client ID.
	 * @param string $redirect  Redirect address.
	 * @return void
	 */
	protected function assert_state_comes_back_unchanged( string $client_id, string $redirect ): void {
		foreach ( $this->awkward_states() as $state ) {
			$query = $this->authorize_query( $client_id, $redirect, array( 'state' => $state ) );
			$page  = $this->authorize( $query );
			$this->assertSame( 200, $page['status'], $state );
			$this->assertSame( $state, $this->form_fields( $page['html'] )['state'] ?? null, 'The form.' );

			$back = $this->authorize( (string) wp_parse_url( $this->login_return( $query ), PHP_URL_QUERY ) );
			$this->assertSame( $state, $this->form_fields( $back['html'] )['state'] ?? null, 'The form after a login.' );

			$denied = $this->query_of( $this->submit_form( $page['html'], 'deny' )['redirect'] );
			$this->assertSame( 'access_denied', $denied['error'] ?? null );
			$this->assertSame( $state, $denied['state'] ?? null, 'Deny.' );

			$approved = $this->query_of( $this->submit_form( $page['html'] )['redirect'] );
			$this->assertArrayHasKey( 'code', $approved );
			$this->assertSame( $state, $approved['state'] ?? null, 'Approve.' );
			aafm_oauth_delete_consent( get_current_user_id(), $client_id );
		}

		// Characters a browser leaves as they are in an address.
		$raw  = $this->authorize_query( $client_id, $redirect, array( 'state' => '' ) );
		$back = $this->query_of( $this->login_return( $raw . '&state={"a":[1]}\\^`|$;//x' ) );
		$this->assertSame( '{"a":[1]}\\^`|$;//x', $back['state'] ?? null, 'The login page, unencoded.' );
	}
}

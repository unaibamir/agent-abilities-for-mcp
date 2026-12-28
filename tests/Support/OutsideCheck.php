<?php
/**
 * Answers the plugin's check of api.wordpress.org in place of the network.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Support;

trait OutsideCheck {

	/**
	 * How often api.wordpress.org was asked for.
	 *
	 * @var int
	 */
	protected int $checks = 0;

	/**
	 * Answer every check from now on.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body Body.
	 * @return void
	 */
	protected function outside( int $code = 200, string $body = '{"7.2":"latest"}' ): void {
		remove_all_filters( 'aafm_media_fetch_pre_fetch_result' );
		remove_all_filters( 'aafm_resolve_hostname_to_ip' );
		add_filter(
			'aafm_resolve_hostname_to_ip',
			function ( $ip, $host ) {
				$this->assertSame( 'api.wordpress.org', $host, 'The check asks no other host.' );
				++$this->checks;
				return '203.0.113.10';
			},
			10,
			2
		);
		add_filter(
			'aafm_media_fetch_pre_fetch_result',
			static fn(): array => array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
			)
		);
	}

	/**
	 * Store a result of the check.
	 *
	 * @param bool $ok  Whether it passed.
	 * @param int  $age Seconds since it ran.
	 * @return void
	 */
	protected function checked( bool $ok = true, int $age = 0 ): void {
		update_option(
			'aafm_oauth_cimd_health',
			array(
				'ok'      => $ok,
				'checked' => time() - $age,
				'cause'   => $ok ? '' : 'connect',
			)
		);
	}
}

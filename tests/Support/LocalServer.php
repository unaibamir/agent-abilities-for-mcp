<?php
/**
 * A real `php -S` server on a free local port, serving tests/Fixtures/SsrfLocalServer/router.php.
 *
 * @package AgentAbilitiesForMCP
 */

declare( strict_types=1 );

namespace AAFM\Tests\Support;

trait LocalServer {

	/**
	 * The running local `php -S` fixture server, or null before start_local_server() is called.
	 *
	 * @var resource|null
	 */
	private $server_process;

	/**
	 * Base URL of the running local fixture server (e.g. "http://127.0.0.1:54321").
	 *
	 * @var string
	 */
	protected string $base_url = '';

	/**
	 * Stop the server after each test.
	 *
	 * @after
	 */
	public function stop_local_server(): void {
		if ( is_resource( $this->server_process ) ) {
			proc_terminate( $this->server_process );
			proc_close( $this->server_process );
			$this->server_process = null;
		}
	}

	/**
	 * Starts a real `php -S` server on a free local port serving router.php, and waits (bounded)
	 * until it actually accepts a connection before returning - a fixed short sleep would be
	 * flaky under load.
	 */
	protected function start_local_server(): void {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		if ( false === $socket ) {
			$this->markTestSkipped( "Could not reserve a local port: $errstr" );
		}
		$name = stream_socket_get_name( $socket, false );
		$port = (int) substr( (string) $name, strrpos( (string) $name, ':' ) + 1 );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test-only: a plain TCP probe socket to find a free local port, not a WP file operation.

		$router = __DIR__ . '/../Fixtures/SsrfLocalServer/router.php';
		$cmd    = array( PHP_BINARY, '-S', "127.0.0.1:{$port}", $router );
		$proc   = proc_open( $cmd, array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- test-only: spawns the local `php -S` fixture server these tests fetch against; never runs on a live site.
		if ( ! is_resource( $proc ) ) {
			$this->markTestSkipped( 'Could not start the local test server.' );
		}
		$this->server_process = $proc;
		$this->base_url       = "http://127.0.0.1:{$port}";

		$deadline = microtime( true ) + 3.0;
		while ( microtime( true ) < $deadline ) {
			$conn = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- test-only: polling for the server socket to accept; a connection refusal here is expected and retried.
			if ( false !== $conn ) {
				fclose( $conn ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- test-only: closes the probe connection, not a WP file operation.
				return;
			}
			usleep( 50000 );
		}
		$this->markTestSkipped( 'The local test server never started accepting connections.' );
	}
}

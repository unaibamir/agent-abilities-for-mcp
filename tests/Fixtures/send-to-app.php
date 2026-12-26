<?php
/**
 * Runs the real aafm_oauth_send_to_app() to its exit and prints what it sent as JSON. It ends the
 * process, so the tests cannot run it in their own. WordPress's own redirect and escaping functions
 * are loaded; there is no database and no site.
 *
 * Usage: php send-to-app.php <WordPress path> <address> [filter value for wp_redirect]
 *
 * @package AgentAbilitiesForMCP
 */

// phpcs:disable -- a stand-in for WordPress, run only by the tests.
error_reporting( E_ALL & ~E_DEPRECATED );
define( 'ABSPATH', $argv[1] );
define( 'WPINC', 'wp-includes' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'WP_DEBUG', false );
define( 'AAFM_PLUGIN_FILE', dirname( __DIR__, 2 ) . '/agent-abilities-for-mcp.php' );
$_SERVER['REQUEST_METHOD'] = 'POST';

function esc_html__( $text ) {
	return esc_html( $text );
}
function get_bloginfo() {
	return 'en-US';
}
function is_rtl() {
	return false;
}
function home_url() {
	return 'https://example.org';
}
function plugins_url() {
	return 'https://example.org/x.css';
}
foreach ( array( 'compat-utf8', 'compat', 'utf8', 'load', 'plugin', 'functions', 'formatting', 'kses', 'http', 'pluggable' ) as $file ) {
	if ( file_exists( ABSPATH . "wp-includes/$file.php" ) ) {
		require_once ABSPATH . "wp-includes/$file.php";
	}
}
require dirname( __DIR__, 2 ) . '/includes/oauth/authorize.php';

$sent = array(
	'status'  => null,
	'headers' => array(),
	'filter'  => array(),
);
add_filter( 'pre_option_blog_charset', static function () {
	return 'UTF-8';
} );
add_filter( 'status_header', static function ( $header, $code ) use ( &$sent ) {
	$sent['status'] = $code;
	return $header;
}, 10, 2 );
add_filter( 'wp_redirect', static function ( $location, $status ) use ( &$sent, $argv ) {
	$sent['filter'][] = array( $location, $status );
	return $argv[3] ?? $location;
}, 10, 2 );

// The command line keeps no list of headers. Once output has started, each header() call warns and
// the warning tells which header it was.
echo "\n";
flush();
set_error_handler( static function ( $number, $message ) use ( &$sent ) {
	foreach ( debug_backtrace() as $frame ) {
		if ( 'header' === $frame['function'] && false !== strpos( $message, 'Cannot modify header' ) ) {
			list( $name, $value )     = explode( ': ', $frame['args'][0], 2 );
			$sent['headers'][ $name ] = $value;
			return true;
		}
	}
	return false;
} );
ob_start();
register_shutdown_function( static function () use ( &$sent ) {
	$sent['body'] = (string) ob_get_clean();
	echo json_encode( $sent );
} );
aafm_oauth_send_to_app( $argv[2] );

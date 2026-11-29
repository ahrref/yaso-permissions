<?php
/**
 * Loads the disposable WordPress built by tests/local/setup.sh. Never run against a real site:
 * the tests change settings and rules, and create and delete content.
 */

$yaso_root = getenv( 'YASO_WP_ROOT' ) ?: '/tmp/yaso-test/site';
if ( ! is_file( $yaso_root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Test site not found. Run tests/local/setup.sh first (or set YASO_WP_ROOT).\n" );
	exit( 1 );
}
// Always test the working tree, not a stale copy.
if ( '0' !== getenv( 'YASO_SYNC' ) ) {
	exec( 'bash ' . escapeshellarg( dirname( __DIR__ ) . '/local/sync.sh' ) . ' 2>&1', $yaso_out, $yaso_rc );
	if ( 0 !== $yaso_rc ) {
		fwrite( STDERR, implode( "\n", $yaso_out ) . "\n" );
		exit( 1 );
	}
}
$_SERVER['HTTP_HOST']   = '127.0.0.1:8980';
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
$_SERVER['REQUEST_URI'] = '/';

require $yaso_root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if ( ! is_plugin_active( 'yaso-permissions/yaso-permissions.php' ) && class_exists( 'GFAPI' ) ) {
	activate_plugin( 'yaso-permissions/yaso-permissions.php' );
}
require __DIR__ . '/class-yaso-test-case.php';

<?php
/**
 * Loads WordPress for CLI test scripts.
 *
 * Env: VT_WP_ROOT  path to the WordPress root (the folder with wp-load.php)
 *      VT_HOST     host name of the site (default: localhost)
 *
 * Run with the site's PHP and DB socket, e.g.
 *   php -d mysqli.default_socket=/path/to/mysqld.sock tests/php/<script>.php
 *
 * @package Vantage
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
$vt_root = getenv( 'VT_WP_ROOT' );
if ( ! $vt_root || ! file_exists( rtrim( $vt_root, '/' ) . '/wp-load.php' ) ) {
	fwrite( STDERR, "Set VT_WP_ROOT to the WordPress root (the folder with wp-load.php).\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST'] = getenv( 'VT_HOST' ) ? getenv( 'VT_HOST' ) : 'localhost';
define( 'WP_USE_THEMES', false );
require rtrim( $vt_root, '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

/** Run as the first administrator (needed by form-plugin APIs). */
function vt_test_as_admin() {
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
	if ( $admins ) {
		wp_set_current_user( $admins[0]->ID );
	}
}

$vt_fails = 0;
/**
 * Print PASS/FAIL for one check.
 *
 * @param string $label  What was checked.
 * @param bool   $ok     Result.
 * @param string $detail Shown in brackets.
 */
function vt_check( $label, $ok, $detail = '' ) {
	global $vt_fails;
	if ( ! $ok ) {
		$vt_fails++;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ), $label, ( '' !== $detail ? '  [' . $detail . ']' : '' ), "\n";
}

/** Print the summary line and exit non-zero on failure. */
function vt_done() {
	global $vt_fails;
	echo $vt_fails ? "$vt_fails FAILED\n" : "ALL PASSED\n";
	exit( $vt_fails ? 1 : 0 );
}

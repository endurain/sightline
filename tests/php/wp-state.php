<?php
/**
 * Small state changes for browser tests (dev sites only).
 *
 * Usage:
 *   php tests/php/wp-state.php get <option>
 *   php tests/php/wp-state.php set <option> <value>
 *   php tests/php/wp-state.php delete <option>
 *   php tests/php/wp-state.php plugin-on|plugin-off <plugin file, e.g. wp-consent-api/wp-consent-api.php>
 *   php tests/php/wp-state.php plugin-active <plugin file>
 *
 * Only vantage_* options can be written.
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
$cmd = isset( $argv[1] ) ? $argv[1] : '';
$arg = isset( $argv[2] ) ? $argv[2] : '';
if ( in_array( $cmd, array( 'set', 'delete' ), true ) && 0 !== strpos( $arg, 'vantage_' ) ) {
	fwrite( STDERR, "Only vantage_* options.\n" );
	exit( 2 );
}
switch ( $cmd ) {
	case 'get':
		echo wp_json_encode( get_option( $arg, null ) ), "\n";
		break;
	case 'set':
		update_option( $arg, isset( $argv[3] ) ? $argv[3] : '' );
		echo "ok\n";
		break;
	case 'delete':
		delete_option( $arg );
		echo "ok\n";
		break;
	case 'plugin-on':
		vt_test_as_admin();
		$r = activate_plugin( $arg );
		echo is_wp_error( $r ) ? $r->get_error_message() : 'ok', "\n";
		break;
	case 'plugin-off':
		deactivate_plugins( $arg );
		echo "ok\n";
		break;
	case 'plugin-active':
		echo is_plugin_active( $arg ) ? "1\n" : "0\n";
		break;
	default:
		exit( 2 );
}

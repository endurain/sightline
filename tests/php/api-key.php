<?php
/**
 * Test helper for AI-endpoint keys and the call log.
 *
 * Usage: php tests/php/api-key.php create <name> [rows] -> {"id":..,"key":..}
 *        ("rows" allows per-conversion paths for the key)
 *        php tests/php/api-key.php revoke <id>
 *        php tests/php/api-key.php rows <id> on|off
 *        php tests/php/api-key.php log             -> last 20 log entries
 *        php tests/php/api-key.php summary         -> Vantage_Reports::summary() for comparison
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
$cmd = isset( $argv[1] ) ? $argv[1] : '';
if ( 'create' === $cmd ) {
	echo wp_json_encode( Vantage_API_Keys::create( isset( $argv[2] ) ? $argv[2] : 'test', isset( $argv[3] ) && 'rows' === $argv[3] ) ), "\n";
} elseif ( 'revoke' === $cmd ) {
	echo Vantage_API_Keys::revoke( (string) $argv[2] ) ? "revoked\n" : "not found\n";
} elseif ( 'rows' === $cmd ) {
	echo Vantage_API_Keys::set_rows( (string) $argv[2], 'on' === $argv[3] ) ? "ok\n" : "not found\n";
} elseif ( 'log' === $cmd ) {
	echo wp_json_encode( array_slice( Vantage_MCP::recent_calls(), 0, 20 ) ), "\n";
} elseif ( 'summary' === $cmd ) {
	echo wp_json_encode( Vantage_Reports::summary( array() ) ), "\n";
}

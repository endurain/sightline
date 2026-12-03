<?php
/**
 * Child process for pepper-state checks: wp-config's VANTAGE_PEPPER can only
 * be defined once per process, so each case runs here.
 *
 * Usage: php tests/php/pepper-probe.php none|same|different|same-nodb|drop-refused
 * Prints JSON { check, candidates, ... }. The real pepper option is restored.
 *
 * @package Vantage
 */

$mode = isset( $argv[1] ) ? $argv[1] : 'none';
require __DIR__ . '/bootstrap.php';

$db  = get_option( 'vantage_pepper' );
$out = array( 'mode' => $mode );
if ( 'same' === $mode || 'same-nodb' === $mode ) {
	define( 'VANTAGE_PEPPER', $db );
} elseif ( 'different' === $mode || 'drop-refused' === $mode ) {
	define( 'VANTAGE_PEPPER', str_repeat( 'f', 64 ) );
}
try {
	if ( 'same-nodb' === $mode ) {
		$out['drop'] = Vantage_Pepper::drop_db_copy(); // 'both' -> allowed
	}
	if ( 'drop-refused' === $mode ) {
		$out['drop'] = Vantage_Pepper::drop_db_copy(); // 'mismatch' -> refused
		$out['still_stored'] = (bool) get_option( 'vantage_pepper' );
	}
	$out['check']      = Vantage_Pepper::check();
	$out['candidates'] = count( Vantage_Pepper::candidates() );
	$out['active_is_db'] = hash_equals( (string) $db, Vantage_Pepper::get() );
} finally {
	if ( false === get_option( 'vantage_pepper' ) ) {
		add_option( 'vantage_pepper', $db, '', 'no' );
	}
}
echo wp_json_encode( $out ), "\n";

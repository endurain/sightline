<?php
/**
 * Prints, as JSON, the stored touches (UTMs, referrer, landing URL) for each
 * visitor id given. Used by browser tests to check what reached the DB.
 *
 * Usage: php tests/php/touches-for.php <anon_id> [<anon_id> ...]
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$t   = $wpdb->prefix . 'vt_';
$out = array();
foreach ( array_slice( $argv, 1 ) as $anon ) {
	$out[ $anon ] = $wpdb->get_results( $wpdb->prepare( "SELECT tc.utm_source, tc.utm_term, tc.click_ids, tc.referrer, tc.landing_url FROM {$t}touches tc JOIN {$t}visitors v ON v.id = tc.visitor_id WHERE v.anon_id = %s ORDER BY tc.id", $anon ), ARRAY_A );
}
echo wp_json_encode( $out ), "\n";

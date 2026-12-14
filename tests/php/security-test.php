<?php
/**
 * Fixes from the 2026-12-08 security review (#34), on the real DB sink:
 *   - /collect doesn't return the internal visitor id (#72)
 *   - a new visitor id's first request writes no daily-cap row; later
 *     requests do, and the cap of 100 touches a day still holds (#74)
 *   - a sink that doesn't say whether the visitor is new is capped as before
 *   - the per-IP rate limit counts IPv6 by /64 network (#74)
 *
 * Test traffic is tagged vt_selftest and removed by cleanup-selftest.php.
 * Usage: php tests/php/security-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

global $wpdb;
$home    = home_url( '/' );
$ua      = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$collect = function ( $anon, $n, $tag ) use ( $home, $ua ) {
	$touches = array();
	for ( $i = 0; $i < $n; $i++ ) {
		// Distinct sources, so no touch is dropped as a duplicate.
		$touches[] = array( 'utm_source' => 'sec' . $tag . '_' . $i, 'landing_url' => $home . '?vt_selftest=1', 'time' => gmdate( 'c' ) );
	}
	$req = new WP_REST_Request( 'POST', '/vantage/v1/collect' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_header( 'origin', untrailingslashit( $home ) );
	$req->set_header( 'user_agent', $ua );
	$req->set_body( wp_json_encode( array( 'anon_id' => $anon, 'touches' => $touches ) ) );
	return rest_do_request( $req );
};
$cap_rows = function ( $anon ) use ( $wpdb ) {
	$key = '_transient_vt_cap_' . md5( $anon . gmdate( 'Ymd' ) );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $key ) );
};

/* ---- #72: no visitor id in the response ---- */
$anon = wp_generate_uuid4();
$r    = $collect( $anon, 20, 'a' );
$d    = $r->get_data();
vt_check( 'collect: accepted', 200 === $r->get_status() && 20 === $d['inserted'], wp_json_encode( $d ) );
vt_check( 'collect: no visitor_id in the response (#72)', ! array_key_exists( 'visitor_id', $d ), wp_json_encode( $d ) );

/* ---- #74: no cap row for a new id's first request ---- */
vt_check( 'new id, first request: no daily-cap row written', 0 === $cap_rows( $anon ), (string) $cap_rows( $anon ) );
$fresh = array();
for ( $i = 0; $i < 5; $i++ ) {
	$fresh[] = wp_generate_uuid4();
	$collect( end( $fresh ), 1, 'f' . $i );
}
vt_check( '5 made-up ids: no cap rows', 0 === array_sum( array_map( $cap_rows, $fresh ) ) );

$r = $collect( $anon, 20, 'b' );
vt_check( 'known id: cap row written', 1 === $cap_rows( $anon ) && 20 === $r->get_data()['inserted'] );
for ( $i = 0; $i < 4; $i++ ) {
	$r = $collect( $anon, 20, 'c' . $i );
}
vt_check( 'cap: 100 counted touches accepted', 20 === $r->get_data()['inserted'], wp_json_encode( $r->get_data() ) );
$r = $collect( $anon, 5, 'd' );
vt_check( 'cap: the next request is refused', 0 === $r->get_data()['inserted'] && 5 === $r->get_data()['rejected'], wp_json_encode( $r->get_data() ) );

/* ---- a sink without "new": capped as before ---- */
$plain = new class() implements Vantage_Sink {
	public function record( $anon_id, array $touches ) {
		return array( 'visitor_id' => 1, 'inserted' => count( $touches ) );
	}
	public function record_conversion( $anon_id, $hashed_email, array $conversion ) {
		return array( 'visitor_id' => 1, 'conversion_id' => 1 );
	}
};
$use_plain = function () use ( $plain ) {
	return $plain;
};
add_filter( 'vantage_sink', $use_plain );
$other = wp_generate_uuid4();
$collect( $other, 3, 'p' );
remove_filter( 'vantage_sink', $use_plain );
vt_check( 'sink without "new": cap row written (counted as before)', 1 === $cap_rows( $other ) );
delete_transient( 'vt_cap_' . md5( $other . gmdate( 'Ymd' ) ) );

/* ---- #74: IPv6 rate limit by /64 ---- */
$s = array( 'Vantage_REST', 'rate_subject' );
vt_check( 'rate key: IPv4 unchanged', '203.0.113.7' === call_user_func( $s, '203.0.113.7' ) );
vt_check( 'rate key: same IPv6 /64, same key', call_user_func( $s, '2001:db8:1:2::1' ) === call_user_func( $s, '2001:db8:1:2:ffff:abcd:1234:5678' ) );
vt_check( 'rate key: written differently, same key', call_user_func( $s, '2001:db8:1:2::1' ) === call_user_func( $s, '2001:0DB8:0001:0002:0000:0000:0000:0009' ) );
vt_check( 'rate key: other /64, other key', call_user_func( $s, '2001:db8:1:2::1' ) !== call_user_func( $s, '2001:db8:1:3::1' ) );
vt_check( 'rate key: junk kept as it is', 'not-an-ip' === call_user_func( $s, 'not-an-ip' ) && 'zz::zz' === call_user_func( $s, 'zz::zz' ) );

delete_transient( 'vt_cap_' . md5( $anon . gmdate( 'Ymd' ) ) );
vt_done();

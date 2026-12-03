<?php
/**
 * Server-side ingestion rules, with a recording sink (nothing written to the DB):
 *   - /collect rejects bodies over 64 KB with 413, before parsing
 *   - form submissions need a UUID v4 visitor id, like /collect (#30)
 *   - a sink that implements only Vantage_Sink still works (#58)
 *   - logged-in staff get no capture script, only the opt-out marker
 *
 * Usage: php tests/php/ingest-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

/** Sink that records calls instead of writing. */
class VT_Ingest_Sink implements Vantage_Sink {
	public $touches     = array();
	public $conversions = array();
	public function record( $anon_id, array $touches ) {
		$this->touches[] = array( $anon_id, $touches );
		return array( 'visitor_id' => 1, 'inserted' => count( $touches ) );
	}
	public function record_conversion( $anon_id, $hashed_email, array $conversion ) {
		$this->conversions[] = $anon_id;
		return true;
	}
}
$sink = new VT_Ingest_Sink();
add_filter( 'vantage_sink', function () use ( $sink ) {
	return $sink;
} );

/* ---- /collect body cap ---- */
$home    = home_url( '/' );
$ua      = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$collect = function ( $body ) use ( $home, $ua ) {
	$req = new WP_REST_Request( 'POST', '/vantage/v1/collect' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_header( 'origin', untrailingslashit( $home ) );
	$req->set_header( 'user_agent', $ua );
	$req->set_body( $body );
	return rest_do_request( $req );
};
$touch = array( 'utm_source' => 'ingesttest', 'landing_url' => $home . '?vt_selftest=1', 'time' => gmdate( 'c' ) );
$anon  = wp_generate_uuid4();

$r = $collect( wp_json_encode( array( 'anon_id' => $anon, 'touches' => array( $touch ) ) ) );
vt_check( 'normal body accepted', 200 === $r->get_status() && 1 === count( $sink->touches ), (string) $r->get_status() );

$big = wp_json_encode( array( 'anon_id' => $anon, 'touches' => array( $touch ), 'pad' => str_repeat( 'x', 70000 ) ) );
$r   = $collect( $big );
vt_check( 'body over 64 KB rejected with 413', 413 === $r->get_status(), (string) $r->get_status() );
vt_check( '... and nothing recorded', 1 === count( $sink->touches ) );

$edge = wp_json_encode( array( 'anon_id' => $anon, 'touches' => array( $touch ) ) );
$edge = substr( $edge, 0, -1 ) . ',"pad":"' . str_repeat( 'x', 65536 - strlen( $edge ) - 9 ) . '"}';
$r    = $collect( $edge );
vt_check( 'body of exactly 64 KB accepted', 65536 === strlen( $edge ) && 200 === $r->get_status(), strlen( $edge ) . ' bytes, ' . $r->get_status() );

/* ---- form path: UUID v4 only (#30) ---- */
$submit = function ( $id ) {
	Vantage_Forms::on_ninja(
		array(
			'form_id' => 1,
			'extra'   => array( 'vt_anon_id' => $id ),
			'fields'  => array( array( 'type' => 'email', 'value' => 'ingest@example.com' ) ),
		)
	);
};
$cases = array(
	array( 'valid UUID v4 accepted', wp_generate_uuid4(), true ),
	array( 'upper-case UUID accepted (normalized)', strtoupper( wp_generate_uuid4() ), true ),
	array( 'short id rejected', 'abc123', false ),
	array( 'UUID v1 rejected', 'a8098c1a-f86e-11da-bd1a-00112444be1e', false ),
	array( '64-char junk rejected', str_repeat( 'a', 64 ), false ),
	array( 'markup rejected', '<script>x</script>', false ),
	array( 'missing id rejected', '', false ),
);
foreach ( $cases as $c ) {
	$before = count( $sink->conversions );
	$submit( $c[1] );
	$got = count( $sink->conversions ) > $before;
	vt_check( 'form id: ' . $c[0], $got === $c[2] );
	if ( $got && $c[2] ) {
		vt_check( '... stored lower-case', end( $sink->conversions ) === strtolower( $c[1] ) );
	}
}

/* ---- a custom sink written before 0.11.0 (#58) ---- */
// VT_Ingest_Sink implements only Vantage_Sink: it must still load (it did, or
// this file would have died above) and a form without consent must not error.
$before = count( $sink->conversions );
Vantage_Forms::on_ninja(
	array(
		'form_id' => 1,
		'extra'   => array( 'vt_ctx' => wp_json_encode( array( 'utm_source' => 'ingest', 'landing_url' => $home ) ) ),
		'fields'  => array( array( 'type' => 'email', 'value' => 'ingest@example.com' ) ),
	)
);
vt_check( 'pre-0.11 sink: no-consent form is skipped quietly (sink has no cookieless support)', count( $sink->conversions ) === $before );

/* ---- staff exclusion ---- */
$enqueue = function () {
	// Reset between runs. The iframe script depends on capture, and WordPress
	// reports a dependency of anything queued as "enqueued", so drop it too.
	foreach ( array( 'vantage-capture', 'vantage-iframe-attribution', 'vantage-optout' ) as $h ) {
		wp_dequeue_script( $h );
	}
	Vantage_Capture::enqueue();
	return array( wp_script_is( 'vantage-capture', 'enqueued' ), wp_script_is( 'vantage-optout', 'enqueued' ) );
};

wp_set_current_user( 0 );
list( $cap, $opt ) = $enqueue();
vt_check( 'logged out: capture loaded, no marker', $cap && ! $opt );

vt_test_as_admin();
list( $cap, $opt ) = $enqueue();
vt_check( 'administrator: no capture, opt-out marker', ! $cap && $opt );

$sub_id = wp_insert_user( array( 'user_login' => 'vt_test_sub_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $sub_id );
list( $cap, $opt ) = $enqueue();
vt_check( 'subscriber (a customer): still captured', $cap && ! $opt );

add_filter( 'vantage_exclude_user', '__return_true' );
list( $cap, $opt ) = $enqueue();
vt_check( 'vantage_exclude_user filter can exclude anyone', ! $cap && $opt );
remove_filter( 'vantage_exclude_user', '__return_true' );

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $sub_id );

vt_done();

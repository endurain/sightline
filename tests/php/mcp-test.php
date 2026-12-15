<?php
/**
 * AI endpoint rules that the client test can't reach on an http dev site:
 * HTTPS enforcement, key format / storage, and the per-key setting for
 * per-conversion paths (#81).
 *
 * Usage: php tests/php/mcp-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

$made = Vantage_API_Keys::create( 'mcp-test ' . time() );
$call = function () use ( $made ) {
	$r = new WP_REST_Request( 'POST', '/vantage/v1/mcp' );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_header( 'authorization', 'Bearer ' . $made['key'] );
	$r->set_body( '{"jsonrpc":"2.0","id":1,"method":"ping"}' );
	return rest_do_request( $r )->get_status();
};

add_filter( 'vantage_mcp_allow_http', '__return_false' );
vt_check( 'plain http on a production site: 403', 403 === $call() );
remove_filter( 'vantage_mcp_allow_http', '__return_false' );
vt_check( 'plain http on a local site: allowed', 200 === $call() );

$stored = wp_json_encode( get_option( Vantage_API_Keys::OPTION ) );
vt_check( 'plaintext key is not stored', false === strpos( $stored, $made['key'] ) );
vt_check( 'key format vtk_ + 40 hex', (bool) preg_match( '/^vtk_[0-9a-f]{40}$/', $made['key'] ) );
vt_check( 'verify: right key', null !== Vantage_API_Keys::verify( $made['key'] ) );
vt_check( 'verify: one character off', null === Vantage_API_Keys::verify( substr( $made['key'], 0, -1 ) . ( 'a' === substr( $made['key'], -1 ) ? 'b' : 'a' ) ) );
vt_check( 'verify: truncated', null === Vantage_API_Keys::verify( substr( $made['key'], 0, 20 ) ) );
vt_check( 'verify: the stored hash itself is not a key', null === Vantage_API_Keys::verify( hash( 'sha256', $made['key'] ) ) );
vt_check( 'verify: empty', null === Vantage_API_Keys::verify( '' ) );
vt_check( 'new key: per-conversion paths off by default', ! Vantage_API_Keys::allows_rows( Vantage_API_Keys::verify( $made['key'] ) ) );
vt_check( 'set_rows on', Vantage_API_Keys::set_rows( $made['id'], true ) && Vantage_API_Keys::allows_rows( Vantage_API_Keys::verify( $made['key'] ) ) );
vt_check( 'set_rows off', Vantage_API_Keys::set_rows( $made['id'], false ) && ! Vantage_API_Keys::allows_rows( Vantage_API_Keys::verify( $made['key'] ) ) );
vt_check( 'set_rows: unknown key', ! Vantage_API_Keys::set_rows( 'nope', true ) );
vt_check( 'key saved before the setting (no flag): off', ! Vantage_API_Keys::allows_rows( array( 'id' => 'x', 'hash' => 'y' ) ) );
$allowed = Vantage_API_Keys::create( 'mcp-test rows ' . time(), true );
vt_check( 'create with rows: allowed', Vantage_API_Keys::allows_rows( Vantage_API_Keys::verify( $allowed['key'] ) ) );
Vantage_API_Keys::revoke( $allowed['id'] );
vt_check( 'revoke', Vantage_API_Keys::revoke( $made['id'] ) && null === Vantage_API_Keys::verify( $made['key'] ) );

vt_done();

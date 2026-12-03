<?php
/**
 * Prints, as JSON, what Vantage stored for a test campaign (utm_source): the
 * visitors with a touch from it (cookieless flag, conversions, email hash)
 * and the visit counts for it, split by consent.
 *
 * Usage: php tests/php/cookieless-for.php <utm_source>
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$t   = $wpdb->prefix . 'vt_';
$src = isset( $argv[1] ) ? $argv[1] : '';
$out = array( 'visitors' => array(), 'visits' => array( 'with' => 0, 'without' => 0 ) );
// phpcs:disable WordPress.DB
$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT visitor_id FROM {$t}touches WHERE utm_source = %s", $src ) );
foreach ( $ids as $id ) {
	$v = $wpdb->get_row( $wpdb->prepare( "SELECT cookieless, hashed_email FROM {$t}visitors WHERE id = %d", $id ) );
	$out['visitors'][] = array(
		'cookieless'  => $v && '1' === $v->cookieless,
		'email_hash'  => $v && ! empty( $v->hashed_email ),
		'conversions' => $wpdb->get_col( $wpdb->prepare( "SELECT form_type FROM {$t}conversions WHERE visitor_id = %d", $id ) ),
		'touches'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t}touches WHERE visitor_id = %d", $id ) ),
	);
}
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT consented, SUM(visits) n FROM {$t}entries WHERE utm_source = %s GROUP BY consented", $src ) ) as $r ) {
	$out['visits'][ '1' === $r->consented ? 'with' : 'without' ] = (int) $r->n;
}
// phpcs:enable WordPress.DB
echo wp_json_encode( $out ), "\n";

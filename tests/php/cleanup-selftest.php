<?php
/**
 * Deletes test traffic: every visitor with a touch whose landing URL contains
 * `vt_selftest`, plus their touches and conversions. Prints the table counts after.
 *
 * Usage: php tests/php/cleanup-selftest.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$t   = $wpdb->prefix . 'vt_';
$ids = array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT visitor_id FROM {$t}touches WHERE landing_url LIKE '%vt\\_selftest%'" ) );
if ( $ids ) {
	$in = implode( ',', $ids );
	$wpdb->query( "DELETE FROM {$t}conversions WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
	$wpdb->query( "DELETE FROM {$t}touches WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
	$wpdb->query( "DELETE FROM {$t}visitors WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
}
printf(
	"removed %d test visitors; now %d visitors / %d touches / %d conversions\n",
	count( $ids ),
	$wpdb->get_var( "SELECT COUNT(*) FROM {$t}visitors" ),
	$wpdb->get_var( "SELECT COUNT(*) FROM {$t}touches" ),
	$wpdb->get_var( "SELECT COUNT(*) FROM {$t}conversions" )
);

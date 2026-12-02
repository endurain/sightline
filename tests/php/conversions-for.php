<?php
/**
 * Prints, as JSON, what Vantage stored for each visitor id given on the command
 * line: conversion count and form types, whether an email hash is attached, and
 * the campaigns on their touches. Used by the browser tests to check the DB.
 *
 * Usage: php tests/php/conversions-for.php <anon_id> [<anon_id> ...]
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$t   = $wpdb->prefix . 'vt_';
$out = array();
foreach ( array_slice( $argv, 1 ) as $anon ) {
	$v = $wpdb->get_row( $wpdb->prepare( "SELECT id, hashed_email FROM {$t}visitors WHERE anon_id = %s", $anon ) );
	if ( ! $v ) {
		$out[ $anon ] = null;
		continue;
	}
	$out[ $anon ] = array(
		'conversions' => array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT form_type FROM {$t}conversions WHERE visitor_id = %d", $v->id ) ) ),
		'email_hash'  => ! empty( $v->hashed_email ),
		'campaigns'   => $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT utm_campaign FROM {$t}touches WHERE visitor_id = %d AND utm_campaign IS NOT NULL", $v->id ) ),
	);
}
echo wp_json_encode( $out ), "\n";

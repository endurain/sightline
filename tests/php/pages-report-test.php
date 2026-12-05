<?php
/**
 * Top converting pages (Vantage_Reports::pages, #68):
 *   - pages ranked by conversions sent from them, ties by page name
 *   - query strings ignored, "/x" and "/x/" one page, "/" for the home page
 *   - a form on another host keeps that host; no page recorded is its own row
 *   - people stitched across devices count once; distinct forms counted
 *   - top last-touch channel per page; the channel filter applies
 *   - conversions outside the range are left out
 *   - title and link for pages on this site
 *
 * Writes its own visitors with dates in 2001 and deletes them after.
 *
 * Usage: php tests/php/pages-report-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;

$v_t = Vantage_Schema::table( 'visitors' );
$t_t = Vantage_Schema::table( 'touches' );
$c_t = Vantage_Schema::table( 'conversions' );
$ids = array();

/** One visitor row; returns its id. */
function vt_pr_visitor( $hash = null ) {
	global $wpdb, $v_t, $ids;
	$wpdb->insert( $v_t, array( 'anon_id' => wp_generate_uuid4(), 'hashed_email' => $hash, 'first_seen' => '2001-03-01 09:00:00', 'last_seen' => '2001-03-01 09:00:00' ) );
	$ids[] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
}
function vt_pr_touch( $vid, $source, $medium, $time ) {
	global $wpdb, $t_t;
	$wpdb->insert( $t_t, array( 'visitor_id' => $vid, 'utm_source' => $source, 'utm_medium' => $medium, 'landing_url' => home_url( '/?vt_selftest=1' ), 'touch_time' => $time ) );
}
function vt_pr_conv( $vid, $form_id, $page, $time ) {
	global $wpdb, $c_t;
	$wpdb->insert( $c_t, array( 'visitor_id' => $vid, 'form_id' => $form_id, 'form_type' => 'cf7', 'page_url' => $page, 'conversion_time' => $time ) );
}

$form_page = get_page_by_path( 'vantage-form-test' );
$range     = array( 'start' => '2001-03-01', 'end' => '2001-03-02' );

try {
	$a = vt_pr_visitor();
	vt_pr_touch( $a, 'google', 'cpc', '2001-03-01 10:00:00' );
	vt_pr_conv( $a, '1', home_url( '/vantage-form-test/?x=1' ), '2001-03-01 11:00:00' );

	// One person on two devices: three conversions, two of them on /pricing.
	$hash = str_repeat( 'b', 64 );
	$b1   = vt_pr_visitor( $hash );
	$b2   = vt_pr_visitor( $hash );
	vt_pr_touch( $b1, 'newsletter', 'email', '2001-03-01 10:00:00' );
	vt_pr_conv( $b1, '1', home_url( '/vantage-form-test' ), '2001-03-01 12:00:00' );
	vt_pr_conv( $b2, '2', home_url( '/pricing/' ), '2001-03-01 13:00:00' );
	vt_pr_conv( $b1, '2', home_url( '/pricing' ), '2001-03-01 13:30:00' );

	$c = vt_pr_visitor();
	vt_pr_touch( $c, 'google', 'cpc', '2001-03-01 10:00:00' );
	vt_pr_conv( $c, '2', home_url( '/vantage-form-test/' ), '2001-03-01 14:00:00' );

	$d = vt_pr_visitor();
	vt_pr_conv( $d, '1', null, '2001-03-01 15:00:00' );

	$e = vt_pr_visitor();
	vt_pr_touch( $e, 'google', 'cpc', '2001-03-01 10:00:00' );
	vt_pr_conv( $e, '9', 'https://www.otherhost.example/signup/', '2001-03-02 10:00:00' );

	$g = vt_pr_visitor();
	vt_pr_touch( $g, 'google', 'cpc', '2001-03-01 10:00:00' );
	vt_pr_conv( $g, '1', home_url( '/' ), '2001-03-02 11:00:00' );

	// Outside the range: must not count.
	$f = vt_pr_visitor();
	vt_pr_touch( $f, 'google', 'cpc', '2001-03-05 10:00:00' );
	vt_pr_conv( $f, '2', home_url( '/pricing/' ), '2001-03-05 11:00:00' );

	$r    = Vantage_Reports::pages( $range );
	$rows = $r['rows'];
	$by   = array();
	foreach ( $rows as $row ) {
		$by[ $row['page'] ] = $row;
	}
	$order = implode( ', ', wp_list_pluck( $rows, 'page' ) );

	vt_check( 'total conversions in range', 8 === $r['conversions'], (string) $r['conversions'] );
	vt_check( 'ranked by conversions, ties by page name', '/vantage-form-test, /pricing, (page not recorded), /, otherhost.example/signup' === $order, $order );
	vt_check( 'ranks are 1..n', array( 1, 2, 3, 4, 5 ) === wp_list_pluck( $rows, 'rank' ) );
	vt_check( 'pages_total counts every page', 5 === $r['meta']['pages_total'], (string) $r['meta']['pages_total'] );

	$top = isset( $by['/vantage-form-test'] ) ? $by['/vantage-form-test'] : array();
	vt_check( 'query string and trailing slash folded into one page', $top && 3 === $top['conversions'], wp_json_encode( $top ) );
	vt_check( 'share of all conversions', $top && 0.375 === $top['share'], $top ? (string) $top['share'] : '' );
	vt_check( 'people and distinct forms', $top && 3 === $top['people'] && 2 === $top['forms'], $top ? $top['people'] . ' people, ' . $top['forms'] . ' forms' : '' );
	vt_check( 'top last-touch channel', $top && array( 'channel' => 'google / cpc', 'conversions' => 2 ) === $top['top_last_touch'], $top ? wp_json_encode( $top['top_last_touch'] ) : '' );
	vt_check( 'title and link for a page on this site',
		$top && $form_page && get_the_title( $form_page ) === $top['title'] && home_url( '/vantage-form-test' ) === $top['url'],
		$top ? $top['title'] . ' ' . $top['url'] : '' );

	vt_check( 'stitched person counts once per page', isset( $by['/pricing'] ) && 1 === $by['/pricing']['people'] && 2 === $by['/pricing']['conversions'], isset( $by['/pricing'] ) ? wp_json_encode( $by['/pricing'] ) : 'missing' );
	vt_check( 'home page is "/"', isset( $by['/'] ) && null !== $by['/']['title'] && home_url( '/' ) === $by['/']['url'], isset( $by['/'] ) ? wp_json_encode( $by['/'] ) : 'missing' );
	vt_check( 'no page recorded: own row, no title or link', isset( $by[ Vantage_Reports::NO_PAGE ] ) && null === $by[ Vantage_Reports::NO_PAGE ]['url'] && Vantage_Reports::NO_TOUCH === $by[ Vantage_Reports::NO_PAGE ]['top_last_touch']['channel'] );
	vt_check( 'another host keeps its host, no www, no link', isset( $by['otherhost.example/signup'] ) && null === $by['otherhost.example/signup']['url'] );

	$fr = Vantage_Reports::pages( $range + array( 'channel' => 'google / cpc' ) );
	vt_check( 'channel filter: only those people\'s conversions', 4 === $fr['conversions'] && '/vantage-form-test' === $fr['rows'][0]['page'] && 2 === $fr['rows'][0]['conversions'],
		$fr['conversions'] . ': ' . implode( ', ', wp_list_pluck( $fr['rows'], 'page' ) ) );

	$empty = Vantage_Reports::pages( array( 'start' => '2001-04-01', 'end' => '2001-04-01' ) );
	vt_check( 'empty range: no rows, zero total', array() === $empty['rows'] && 0 === $empty['conversions'] && 0 === $empty['meta']['pages_total'] );

	$rest = rest_do_request( new WP_REST_Request( 'GET', '/vantage/v1/reports/pages' ) );
	vt_check( 'REST: admin only', in_array( $rest->get_status(), array( 401, 403 ), true ), (string) $rest->get_status() );
	vt_test_as_admin();
	$req = new WP_REST_Request( 'GET', '/vantage/v1/reports/pages' );
	$req->set_query_params( $range );
	$rest = rest_do_request( $req );
	vt_check( 'REST: same rows as the report', 200 === $rest->get_status() && wp_list_pluck( $rest->get_data()['rows'], 'page' ) === wp_list_pluck( $rows, 'page' ), (string) $rest->get_status() );
} finally {
	if ( $ids ) {
		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:disable WordPress.DB
		$wpdb->query( "DELETE FROM `$t_t` WHERE visitor_id IN ($in)" );
		$wpdb->query( "DELETE FROM `$c_t` WHERE visitor_id IN ($in)" );
		$wpdb->query( "DELETE FROM `$v_t` WHERE id IN ($in)" );
		// phpcs:enable WordPress.DB
	}
}

vt_done();

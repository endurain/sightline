<?php
/**
 * Demo data (Settings > Seed demo data), on a throwaway table prefix so the
 * site's own data is untouched:
 *   - about 4% of seeded visitors are cookieless converters: one touch, one
 *     conversion on the landing page a few minutes later, an email hash
 *   - visit counts: every touch of a consenting visitor is a visit with
 *     consent; a cookieless visitor's touch is a visit without consent
 *   - the reports show them: conversions without consent in the summary,
 *     a consent split in the visits report; the journey stats (touches per
 *     conversion, days to convert, paths, first touch) leave them out
 *   - clear() empties every table, counts included
 *
 * Usage: php tests/php/seeder-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;

$orig    = $wpdb->prefix;
$tp      = $orig . 'vts_';
$tables  = array( 'visitors', 'touches', 'conversions', 'entries' );
$real_vs = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Vantage_Schema::table( 'visitors' ) . '`' ); // phpcs:ignore WordPress.DB

$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "CREATE TABLE `{$tp}options` LIKE `{$orig}options`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "INSERT INTO `{$tp}options` SELECT * FROM `{$orig}options` WHERE option_name IN ('siteurl','home','blogname','timezone_string','gmt_offset')" ); // phpcs:ignore WordPress.DB
try {
	$wpdb->set_prefix( $tp );
	wp_cache_flush();
	Vantage_Schema::install();
	$v = Vantage_Schema::table( 'visitors' );
	$t = Vantage_Schema::table( 'touches' );
	$c = Vantage_Schema::table( 'conversions' );
	$e = Vantage_Schema::table( 'entries' );

	$made = Vantage_Seeder::seed( 600 );
	vt_check( 'seeded the requested number of visitors', 600 === $made && 600 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$v`" ), (string) $made ); // phpcs:ignore WordPress.DB

	// phpcs:ignore WordPress.DB
	$cl = $wpdb->get_results(
		"SELECT v.id, v.hashed_email, v.first_seen, v.last_seen,
		        (SELECT COUNT(*) FROM `$t` WHERE visitor_id = v.id) AS touches,
		        (SELECT COUNT(*) FROM `$c` WHERE visitor_id = v.id) AS convs,
		        (SELECT landing_url FROM `$t` WHERE visitor_id = v.id LIMIT 1) AS landing,
		        (SELECT page_url FROM `$c` WHERE visitor_id = v.id LIMIT 1) AS page,
		        (SELECT TIMESTAMPDIFF(SECOND, v.first_seen, conversion_time) FROM `$c` WHERE visitor_id = v.id LIMIT 1) AS secs
		   FROM `$v` v WHERE v.cookieless = 1",
		ARRAY_A
	);
	$n = count( $cl );
	vt_check( 'about 4% are cookieless converters', $n >= 8 && $n <= 50, $n . ' of 600' );
	$shape = array_filter(
		$cl,
		function ( $r ) {
			return '1' !== $r['touches'] || '1' !== $r['convs'] || 64 !== strlen( (string) $r['hashed_email'] )
				|| $r['landing'] !== $r['page'] || (int) $r['secs'] < 60 || (int) $r['secs'] > 900;
		}
	);
	vt_check( 'each: one touch, one conversion on the landing page within 15 minutes, email hash', $n > 0 && ! $shape, wp_json_encode( array_slice( array_values( $shape ), 0, 2 ) ) );
	$multi = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT visitor_id FROM `$t` GROUP BY visitor_id HAVING COUNT(*) > 1) x" ); // phpcs:ignore WordPress.DB
	vt_check( 'consenting visitors still have multi-touch journeys', $multi > 100, (string) $multi );

	// phpcs:ignore WordPress.DB
	$with      = (int) $wpdb->get_var( "SELECT SUM(visits) FROM `$e` WHERE consented = 1" );
	$without   = (int) $wpdb->get_var( "SELECT SUM(visits) FROM `$e` WHERE consented = 0" ); // phpcs:ignore WordPress.DB
	$consented = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$t` t JOIN `$v` v ON v.id = t.visitor_id WHERE v.cookieless = 0" ); // phpcs:ignore WordPress.DB
	$all       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$t`" ); // phpcs:ignore WordPress.DB
	vt_check( 'counts: a visit with consent for each consenting touch only', $with === $consented, "$with vs $consented of $all touches" );
	vt_check( 'counts: cookieless touches are visits without consent (plus ~60% extra)', $without >= $n + (int) ( 0.4 * $consented ) && $without <= $n + (int) ( 0.8 * $consented ), "$without without, $n cookieless" );

	$range = array( 'start' => wp_date( 'Y-m-d', time() - 95 * DAY_IN_SECONDS ), 'end' => wp_date( 'Y-m-d' ) );
	$s     = Vantage_Reports::summary( $range );
	vt_check( 'summary: conversions without consent = the cookieless converters', $n === (int) $s['conversions_without_consent'], (string) $s['conversions_without_consent'] );
	$vis = Vantage_Reports::visits( $range );
	vt_check( 'visits report: totals match the counts', $vis['totals']['visits'] === $with + $without && $vis['totals']['without_consent'] === $without, wp_json_encode( $vis['totals'] ) );

	// Journey stats leave out conversions without consent (one touch by
	// design): removing those conversions must not change them at all.
	vt_check( 'summary: journey stats count only conversions with consent', $s['journey_conversions'] === $s['conversions'] - $n, wp_json_encode( array( $s['conversions'], $s['journey_conversions'] ) ) );
	$wpdb->query( "DELETE c FROM `$c` c JOIN `$v` v ON v.id = c.visitor_id WHERE v.cookieless = 1" ); // phpcs:ignore WordPress.DB
	$s2   = Vantage_Reports::summary( $range );
	$keys = array( 'avg_touches_to_convert', 'median_days_to_convert', 'top_paths', 'top_first_touch', 'journey_conversions' );
	$same = array_filter(
		$keys,
		function ( $k ) use ( $s, $s2 ) {
			return $s[ $k ] !== $s2[ $k ];
		}
	);
	vt_check( 'summary: touches per conversion, days, paths, first touch unaffected by them', ! $same && $s2['conversions'] === $s['conversions'] - $n, implode( ',', $same ) . ' ' . wp_json_encode( array_intersect_key( $s, array_flip( $keys ) ) ) );

	Vantage_Seeder::clear();
	$left = 0;
	foreach ( $tables as $short ) {
		$left += (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Vantage_Schema::table( $short ) . '`' ); // phpcs:ignore WordPress.DB
	}
	vt_check( 'clear() empties every table, counts included', 0 === $left, (string) $left );
} finally {
	foreach ( $tables as $short ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$tp}vt_{$short}`" ); // phpcs:ignore WordPress.DB
	}
	$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
	$wpdb->set_prefix( $orig );
	wp_cache_flush();
}
vt_check( 'real tables untouched', $real_vs === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Vantage_Schema::table( 'visitors' ) . '`' ) ); // phpcs:ignore WordPress.DB

vt_done();

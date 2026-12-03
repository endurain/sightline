<?php
/**
 * Phase 6 server side:
 *   - retention: deletes only rows older than the window, keeps visitors that
 *     still have data, removes emptied visitors, loops past one batch, and
 *     refuses to run if real (non-test) data is older than the test window
 *   - erasure + export through WordPress's privacy tools: both devices of a
 *     person found, other people untouched, email never in the export
 *   - pepper: state detection (#31) incl. the upgrade case, erasure under a
 *     mismatched wp-config pepper
 *   - uninstall: removes tables, options, transients and cron on a throwaway
 *     table prefix; "keep data" keeps them
 *   - consent settings reach capture.js; WP Consent API registration
 *
 * Usage: php tests/php/data-rights-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$vt = Vantage_Schema::table( 'visitors' );
$tt = Vantage_Schema::table( 'touches' );
$ct = Vantage_Schema::table( 'conversions' );
$home = home_url( '/' );
$now  = current_time( 'mysql', true );
$old  = '2020-01-15 12:00:00';

/** Make a test visitor with touches (and conversions) at given times. */
function vt_dr_visitor( $touch_times, $conv_times = array(), $hash = null, $last_seen = null ) {
	global $wpdb, $vt, $tt, $ct, $home;
	$wpdb->insert( $vt, array( 'anon_id' => wp_generate_uuid4(), 'hashed_email' => $hash, 'first_seen' => min( array_merge( $touch_times, $conv_times ) ), 'last_seen' => $last_seen ? $last_seen : max( array_merge( $touch_times, $conv_times ) ) ) );
	$id = (int) $wpdb->insert_id;
	foreach ( $touch_times as $t ) {
		$wpdb->insert( $tt, array( 'visitor_id' => $id, 'utm_source' => 'dr_test', 'landing_url' => $home . '?vt_selftest=1', 'touch_time' => $t ) );
	}
	foreach ( $conv_times as $t ) {
		$wpdb->insert( $ct, array( 'visitor_id' => $id, 'form_type' => 'test', 'page_url' => $home . 'c/?vt_selftest=1', 'conversion_time' => $t ) );
	}
	return $id;
}
function vt_dr_count( $table, $vid ) {
	global $wpdb, $vt;
	$col = $table === $vt ? 'id' : 'visitor_id';
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE $col = %d", $vid ) ); // phpcs:ignore WordPress.DB
}
function vt_dr_totals() {
	global $wpdb, $vt, $tt, $ct;
	return array( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$vt`" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$tt`" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$ct`" ) );
}

/* ================= Retention ================= */
$days   = 365;
$cutoff = Vantage_Retention::cutoff( $days );
$real_old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$tt` WHERE touch_time < %s AND landing_url NOT LIKE %s", $cutoff, '%vt\_selftest%' ) )
	+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$ct` WHERE conversion_time < %s AND (page_url IS NULL OR page_url NOT LIKE %s)", $cutoff, '%vt\_selftest%' ) );
if ( $real_old ) {
	vt_check( 'retention: SKIPPED, this site has real data older than ' . $days . ' days that the test would delete', false, (string) $real_old );
} else {
	$before = vt_dr_totals();
	$a = vt_dr_visitor( array( $old, $old, $now ) );                 // old + recent touches
	$b = vt_dr_visitor( array( $old ), array( $old ) );              // everything old
	$c = vt_dr_visitor( array( $old ), array( $now ), null, $now );  // old touch, recent conversion
	// More old touches than one delete batch, to prove the loop.
	$big = vt_dr_visitor( array( $old ) );
	$vals = array();
	for ( $i = 0; $i < Vantage_Retention::BATCH + 50; $i++ ) {
		$vals[] = $wpdb->prepare( '(%d,%s,%s,%s)', $big, 'dr_bulk', $home . '?vt_selftest=1', $old );
	}
	$wpdb->query( "INSERT INTO `$tt` (visitor_id, utm_source, landing_url, touch_time) VALUES " . implode( ',', $vals ) ); // phpcs:ignore WordPress.DB

	$zero = Vantage_Retention::run( 0 );
	vt_check( 'retention: "keep everything" deletes nothing', 0 === $zero['touches'] + $zero['conversions'] + $zero['visitors'] && vt_dr_count( $tt, $big ) === Vantage_Retention::BATCH + 51 );

	$r = Vantage_Retention::run( $days );
	vt_check( 'retention: old touches deleted, recent kept', 1 === vt_dr_count( $tt, $a ) && 1 === vt_dr_count( $vt, $a ) );
	vt_check( 'retention: visitor with nothing left deleted', 0 === vt_dr_count( $vt, $b ) + vt_dr_count( $tt, $b ) + vt_dr_count( $ct, $b ) );
	vt_check( 'retention: recent conversion keeps its visitor', 1 === vt_dr_count( $vt, $c ) && 1 === vt_dr_count( $ct, $c ) && 0 === vt_dr_count( $tt, $c ) );
	vt_check( 'retention: deletes past one batch (' . ( Vantage_Retention::BATCH + 51 ) . ' rows)', 0 === vt_dr_count( $tt, $big ) && 0 === vt_dr_count( $vt, $big ), wp_json_encode( $r ) );
	vt_check( 'retention: counts reported', $r['touches'] === Vantage_Retention::BATCH + 51 + 2 + 1 + 1 && 1 === $r['conversions'] && 2 === $r['visitors'], wp_json_encode( $r ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM `$ct` WHERE visitor_id IN (%d,%d)", $a, $c ) ); // phpcs:ignore WordPress.DB
	$wpdb->query( $wpdb->prepare( "DELETE FROM `$tt` WHERE visitor_id IN (%d,%d)", $a, $c ) ); // phpcs:ignore WordPress.DB
	$wpdb->query( $wpdb->prepare( "DELETE FROM `$vt` WHERE id IN (%d,%d)", $a, $c ) ); // phpcs:ignore WordPress.DB
	vt_check( 'retention: real data untouched', vt_dr_totals() === $before, wp_json_encode( array( $before, vt_dr_totals() ) ) );
}

$saved_days = get_option( Vantage_Retention::OPTION );
wp_clear_scheduled_hook( Vantage_Retention::CRON_HOOK );
vt_check( 'retention: only offered values accepted', false === Vantage_Retention::set_days( 42 ) );
Vantage_Retention::set_days( 395 );
vt_check( 'retention: setting a window schedules the daily job', 395 === Vantage_Retention::days() && false !== wp_next_scheduled( Vantage_Retention::CRON_HOOK ) );
Vantage_Retention::set_days( 0 );
vt_check( 'retention: "keep everything" unschedules it', false === wp_next_scheduled( Vantage_Retention::CRON_HOOK ) );
if ( false === $saved_days ) {
	delete_option( Vantage_Retention::OPTION );
} else {
	Vantage_Retention::set_days( (int) $saved_days );
}

/* ================= Erasure and export ================= */
Vantage_Pepper::get(); // make sure the fingerprint exists before any probe
$email   = 'erase-me+vt_selftest@example.com';
$hash    = Vantage_Pepper::hash_email( $email );
$other   = Vantage_Pepper::hash_email( 'keep-me+vt_selftest@example.com' );
$dev1    = vt_dr_visitor( array( $now, $now ), array( $now ), $hash );
$dev2    = vt_dr_visitor( array( $now ), array( $now ), $hash );     // same person, phone
$keep    = vt_dr_visitor( array( $now ), array( $now ), $other );

$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
vt_check( 'erasure: registered with WordPress privacy tools', isset( $erasers['vantage']['callback'], $exporters['vantage']['callback'] ) );

$exp  = call_user_func( $exporters['vantage']['callback'], $email, 1 );
$json = wp_json_encode( $exp );
vt_check( 'export: both devices, their visits and submissions', 2 + 3 + 2 === count( $exp['data'] ) && true === $exp['done'], (string) count( $exp['data'] ) );
vt_check( 'export: valid WordPress item shape', isset( $exp['data'][0]['group_id'], $exp['data'][0]['item_id'], $exp['data'][0]['data'][0]['name'] ) );
vt_check( 'export: no email or hash in the output', false === stripos( $json, 'erase-me' ) && false === strpos( $json, $hash ) );
$none = call_user_func( $exporters['vantage']['callback'], 'nobody+vt_selftest@example.com', 1 );
vt_check( 'export: unknown email returns nothing', array() === $none['data'] );

$res = call_user_func( $erasers['vantage']['callback'], '  Erase-Me+VT_selftest@Example.com ', 1 );
vt_check( 'erase: case and spaces ignored, items removed', true === $res['items_removed'] && false === $res['items_retained'] && true === $res['done'] && is_array( $res['messages'] ) );
vt_check( 'erase: both devices gone (visitors, touches, conversions)', 0 === vt_dr_count( $vt, $dev1 ) + vt_dr_count( $tt, $dev1 ) + vt_dr_count( $ct, $dev1 ) + vt_dr_count( $vt, $dev2 ) + vt_dr_count( $tt, $dev2 ) + vt_dr_count( $ct, $dev2 ) );
vt_check( 'erase: other people untouched', 1 === vt_dr_count( $vt, $keep ) && 1 === vt_dr_count( $tt, $keep ) && 1 === vt_dr_count( $ct, $keep ) );
$again = call_user_func( $erasers['vantage']['callback'], $email, 1 );
vt_check( 'erase: running again finds nothing', false === $again['items_removed'] );
vt_check( 'erase: empty email is a no-op', array() === Vantage_Erasure::visitor_ids( '' ) );

// A person recorded under the database pepper, erased while wp-config holds a
// different one (the mismatch case): erasure still finds them.
$under_db = Vantage_Pepper::hash_email( 'old-pepper+vt_selftest@example.com', Vantage_Pepper::stored() );
$od       = vt_dr_visitor( array( $now ), array(), $under_db );

/* ================= Pepper states (child processes) ================= */
$php   = PHP_BINARY;
$flags = '-d error_reporting=E_ERROR' . ( getenv( 'VT_DB_SOCKET' ) ? ' -d mysqli.default_socket=' . escapeshellarg( getenv( 'VT_DB_SOCKET' ) ) : '' );
$probe = function ( $mode ) use ( $php, $flags ) {
	return json_decode( (string) shell_exec( escapeshellarg( $php ) . ' ' . $flags . ' ' . escapeshellarg( __DIR__ . '/pepper-probe.php' ) . ' ' . escapeshellarg( $mode ) ), true );
};
$p = $probe( 'none' );
vt_check( 'pepper: database only', 'database' === $p['check'] && 1 === $p['candidates'], wp_json_encode( $p ) );
$p = $probe( 'same' );
vt_check( 'pepper: wp-config + same database copy = "both"', 'both' === $p['check'] && 1 === $p['candidates'] && $p['active_is_db'], wp_json_encode( $p ) );
$p = $probe( 'same-nodb' );
vt_check( 'pepper: database copy removed once wp-config matches', true === $p['drop'] && 'constant' === $p['check'], wp_json_encode( $p ) );
vt_check( 'pepper: probe restored the database copy', (bool) get_option( 'vantage_pepper' ) );
$p = $probe( 'different' );
vt_check( 'pepper: different wp-config value detected', 'mismatch' === $p['check'] && 2 === $p['candidates'] && ! $p['active_is_db'], wp_json_encode( $p ) );
$p = $probe( 'drop-refused' );
vt_check( 'pepper: database copy NOT removable on a mismatch', false === $p['drop'] && $p['still_stored'], wp_json_encode( $p ) );

// Erasure under a mismatched pepper, in a child process.
$code = 'define("VANTAGE_PEPPER", str_repeat("f", 64)); require ' . var_export( __DIR__ . '/bootstrap.php', true ) . '; echo wp_json_encode( Vantage_Erasure::erase_email( "old-pepper+vt_selftest@example.com" ) );';
$tmp  = tempnam( sys_get_temp_dir(), 'vtpp' ) . '.php';
file_put_contents( $tmp, '<?php ' . $code );
$er = json_decode( (string) shell_exec( escapeshellarg( $php ) . ' ' . $flags . ' ' . escapeshellarg( $tmp ) ), true );
unlink( $tmp );
vt_check( 'erase under a mismatched wp-config pepper still finds the person', isset( $er['visitors'] ) && 1 === $er['visitors'] && 0 === vt_dr_count( $vt, $od ), wp_json_encode( $er ) );

// "changed": the fingerprint no longer matches (original pepper lost).
$fp = get_option( Vantage_Pepper::CHECK_OPTION );
update_option( Vantage_Pepper::CHECK_OPTION, str_repeat( '0', 16 ) );
vt_check( 'pepper: a lost original is detected as "changed"', 'changed' === Vantage_Pepper::check() );
Vantage_Pepper::accept_current();
vt_check( 'pepper: accepting the current one clears it', 'database' === Vantage_Pepper::check() );
update_option( Vantage_Pepper::CHECK_OPTION, $fp );
vt_check( 'pepper: fingerprint reveals nothing usable (not the pepper, not a hash of it)', $fp !== substr( Vantage_Pepper::stored(), 0, 16 ) && $fp !== substr( hash( 'sha256', Vantage_Pepper::stored() ), 0, 16 ) && 16 === strlen( $fp ) );

// Upgrade case: no fingerprint yet, wp-config already different. The
// fingerprint must come from the database copy, so the mismatch shows.
$code = 'define("VANTAGE_PEPPER", str_repeat("e", 64)); require ' . var_export( __DIR__ . '/bootstrap.php', true ) . '; $fp = get_option("vantage_pepper_check"); delete_option("vantage_pepper_check"); Vantage_Pepper::get(); $ok = get_option("vantage_pepper_check") === Vantage_Pepper::fingerprint( get_option("vantage_pepper") ); update_option("vantage_pepper_check", $fp); echo $ok ? "1" : "0";';
$tmp  = tempnam( sys_get_temp_dir(), 'vtpp' ) . '.php';
file_put_contents( $tmp, '<?php ' . $code );
$up = trim( (string) shell_exec( escapeshellarg( $php ) . ' ' . $flags . ' ' . escapeshellarg( $tmp ) ) );
unlink( $tmp );
vt_check( 'pepper: on upgrade the fingerprint records the pepper that made the existing hashes', '1' === $up, $up );
wp_cache_flush();
vt_check( 'pepper: fingerprint unchanged after the probes', get_option( Vantage_Pepper::CHECK_OPTION ) === $fp );

$wpdb->query( $wpdb->prepare( "DELETE FROM `$ct` WHERE visitor_id = %d", $keep ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( "DELETE FROM `$tt` WHERE visitor_id = %d", $keep ) ); // phpcs:ignore WordPress.DB
$wpdb->query( $wpdb->prepare( "DELETE FROM `$vt` WHERE id = %d", $keep ) ); // phpcs:ignore WordPress.DB

/* ================= Consent settings ================= */
$sm = get_option( Vantage_Consent::OPT_MODE );
$sc = get_option( Vantage_Consent::OPT_CATEGORY );
delete_option( Vantage_Consent::OPT_MODE );
delete_option( Vantage_Consent::OPT_CATEGORY );
vt_check( 'consent: default is auto / statistics / full without consent', array( 'mode' => 'auto', 'category' => 'statistics', 'without' => 'full', 'api' => false ) === Vantage_Consent::client_config(), wp_json_encode( Vantage_Consent::client_config() ) );
update_option( Vantage_Consent::OPT_MODE, 'bogus' );
vt_check( 'consent: unknown mode falls back to auto', 'auto' === Vantage_Consent::mode() );
vt_check( 'consent: registered with the WP Consent API', true === apply_filters( 'wp_consent_api_registered_' . plugin_basename( VANTAGE_FILE ), false ) );
foreach ( array( Vantage_Consent::OPT_MODE => $sm, Vantage_Consent::OPT_CATEGORY => $sc ) as $k => $v ) {
	if ( false === $v ) {
		delete_option( $k );
	} else {
		update_option( $k, $v );
	}
}

/* ================= Uninstall (throwaway table prefix) ================= */
$orig_prefix = $wpdb->prefix;
$tp          = $orig_prefix . 'vtu_';
$opts        = $orig_prefix . 'options';
$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "CREATE TABLE `{$tp}options` LIKE `$opts`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "INSERT INTO `{$tp}options` SELECT * FROM `$opts` WHERE option_name IN ('siteurl','home','blogname','cron')" ); // phpcs:ignore WordPress.DB
$tables = function () use ( $wpdb, $tp ) {
	return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tp . 'vt_' ) . '%' ) );
};
$fill = function ( $keep ) {
	Vantage_Schema::install();
	update_option( 'vantage_pepper', 'x' );
	update_option( 'vantage_api_keys', array( 'k' ) );
	update_option( 'vantage_retention_days', 395 );
	update_option( 'vantagex_not_ours', 'stay' );
	set_transient( 'vt_rl_test', 1, 60 );
	set_transient( 'vantage_new_key_1', 'k', 60 );
	wp_schedule_event( time() + 3600, 'daily', 'vantage_retention' );
	wp_schedule_single_event( time() + 60, 'vantage_pii_scrub' );
	if ( $keep ) {
		update_option( 'vantage_keep_data', 1 );
	}
};
$names = function () use ( $wpdb, $tp ) {
	return $wpdb->get_col( "SELECT option_name FROM `{$tp}options` WHERE option_name LIKE '%vantage%' OR option_name LIKE '%vt\\_%'" ); // phpcs:ignore WordPress.DB
};
try {
	$wpdb->set_prefix( $tp );
	wp_cache_flush();
	$fill( false );
	$made = count( $tables() );
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', 'vantage/vantage.php' );
	}
	include dirname( __DIR__, 2 ) . '/uninstall.php';
	wp_cache_flush();
	$left = $names();
	vt_check( 'uninstall: tables dropped', 4 === $made && array() === $tables(), $made . ' made' );
	vt_check( 'uninstall: vantage options and transients removed, others kept', array( 'vantagex_not_ours' ) === $left && 'stay' === get_option( 'vantagex_not_ours' ) && false !== get_option( 'blogname' ), implode( ',', $left ) );
	vt_check( 'uninstall: scheduled jobs cleared', false === wp_next_scheduled( 'vantage_retention' ) && false === wp_next_scheduled( 'vantage_pii_scrub' ) );

	$fill( true );
	Vantage_Uninstall::run_site();
	wp_cache_flush();
	vt_check( 'uninstall with "keep data": tables and settings kept', 4 === count( $tables() ) && 395 === (int) get_option( 'vantage_retention_days' ) && 'x' === get_option( 'vantage_pepper' ) );
	vt_check( 'uninstall with "keep data": scheduled jobs still cleared', false === wp_next_scheduled( 'vantage_retention' ) );
} finally {
	foreach ( $tables() as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS `$t`" ); // phpcs:ignore WordPress.DB
	}
	$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
	$wpdb->set_prefix( $orig_prefix );
	wp_cache_flush();
}
vt_check( 'uninstall test: real tables untouched', 4 === count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orig_prefix . 'vt_' ) . '%' ) ) ) && (bool) get_option( 'vantage_pepper' ) );

vt_done();

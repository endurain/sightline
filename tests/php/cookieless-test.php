<?php
/**
 * Tracking visitors without consent, server side (real DB, cleaned up after):
 *   - /hit counts visits per hour and source: no id, no URL, referrer host only,
 *     repeats add to one row, bots / other sites / "nothing" setting ignored
 *   - visits report: channels classified like touches, consent split, filters
 *   - forms: a vt_ctx campaign without a visitor id becomes a cookieless
 *     visitor with one touch and the conversion (CF7-style $_POST, Fluent's
 *     data string, Ninja's extra); invalid, foreign or switched-off ctx records
 *     nothing; a real visitor id wins over ctx
 *   - summary counts conversions without consent; erasure finds them by email
 *   - retention deletes old visit counts
 *   - upgrade from schema 1 (throwaway table prefix): column and table added,
 *     existing rows kept
 *
 * Usage: php tests/php/cookieless-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;

$e_t   = Vantage_Schema::table( 'entries' );
$v_t   = Vantage_Schema::table( 'visitors' );
$t_t   = Vantage_Schema::table( 'touches' );
$c_t   = Vantage_Schema::table( 'conversions' );
$home  = home_url( '/' );
$ua    = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$tag   = 'vt_cl' . wp_rand( 10000, 99999 );
$saved = get_option( Vantage_Consent::OPT_WITHOUT, null );
$made  = array(); // visitor ids to delete

$hit = function ( array $body, $origin = null, $agent = null ) use ( $home, $ua ) {
	$req = new WP_REST_Request( 'POST', '/vantage/v1/hit' );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_header( 'origin', null === $origin ? untrailingslashit( $home ) : $origin );
	$req->set_header( 'user_agent', null === $agent ? $ua : $agent );
	$req->set_body( wp_json_encode( $body ) );
	return rest_do_request( $req );
};
$rows = function ( $source ) use ( $wpdb, $e_t ) {
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$e_t` WHERE utm_source = %s", $source ), ARRAY_A ); // phpcs:ignore WordPress.DB
};
$new_visitors = function ( $since_id ) use ( $wpdb, $v_t ) {
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$v_t` WHERE id > %d", $since_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
};

try {
	delete_option( Vantage_Consent::OPT_WITHOUT ); // default: full

	/* ================= /hit ================= */
	$r  = $hit( array( 'utm_source' => $tag, 'utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'click' => 'gclid', 'referrer' => 'https://www.google.com/search?q=private+words&email=a@b.co', 'consent' => false ) );
	$rs = $rows( $tag );
	vt_check( 'hit: accepted (200)', 200 === $r->get_status(), (string) $r->get_status() );
	vt_check( 'hit: one row, 1 visit, without consent', 1 === count( $rs ) && '1' === $rs[0]['visits'] && '0' === $rs[0]['consented'], wp_json_encode( $rs ) );
	vt_check( 'hit: referrer kept as host only (no path or query)', $rs && 'www.google.com' === $rs[0]['ref_host'], $rs ? (string) $rs[0]['ref_host'] : '' );
	vt_check( 'hit: hour precision only', $rs && ':00:00' === substr( $rs[0]['hour'], -6 ), $rs ? $rs[0]['hour'] : '' );
	$cols = $wpdb->get_col( "SHOW COLUMNS FROM `$e_t`" ); // phpcs:ignore WordPress.DB
	vt_check( 'entries table has no id, IP or URL column', array() === array_intersect( $cols, array( 'anon_id', 'visitor_id', 'ip', 'landing_url', 'referrer', 'user_agent' ) ), implode( ',', $cols ) );

	$hit( array( 'utm_source' => $tag, 'utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'click' => 'gclid', 'referrer' => 'https://www.google.com/other', 'consent' => false ) );
	$rs = $rows( $tag );
	vt_check( 'hit: a repeat adds to the same row (2 visits)', 1 === count( $rs ) && '2' === $rs[0]['visits'], wp_json_encode( $rs ) );

	$hit( array( 'utm_source' => $tag, 'utm_medium' => 'cpc', 'utm_campaign' => 'spring', 'click' => 'gclid', 'referrer' => 'https://www.google.com/', 'consent' => true ) );
	$rs = $rows( $tag );
	vt_check( 'hit: with consent counted in its own row', 2 === count( $rs ), (string) count( $rs ) );

	$hit( array( 'utm_source' => $tag . 'b', 'click' => 'not_a_click_id', 'referrer' => $home . 'some/page', 'consent' => false ) );
	$rs = $rows( $tag . 'b' );
	vt_check( 'hit: unknown click key dropped, own-site referrer stored as none', 1 === count( $rs ) && null === $rs[0]['click_key'] && null === $rs[0]['ref_host'], wp_json_encode( $rs ) );

	$hit( array( 'utm_source' => $tag . 'bot' ), null, 'Googlebot/2.1 (+http://www.google.com/bot.html)' );
	vt_check( 'hit: bot not counted', array() === $rows( $tag . 'bot' ) );
	$r = $hit( array( 'utm_source' => $tag . 'x' ), 'https://evil.example' );
	vt_check( 'hit: other site refused (403), not counted', 403 === $r->get_status() && array() === $rows( $tag . 'x' ), (string) $r->get_status() );

	update_option( Vantage_Consent::OPT_WITHOUT, 'none' );
	$hit( array( 'utm_source' => $tag . 'n', 'consent' => false ) );
	$hit( array( 'utm_source' => $tag . 'n', 'consent' => true ) );
	$rs = $rows( $tag . 'n' );
	vt_check( 'setting "nothing": only visits with consent counted', 1 === count( $rs ) && '1' === $rs[0]['consented'], wp_json_encode( $rs ) );
	delete_option( Vantage_Consent::OPT_WITHOUT );

	/* ================= visits report ================= */
	$h = '2001-01-01 10:00:00';
	$add = function ( $d, $consent, $n ) use ( $h ) {
		for ( $i = 0; $i < $n; $i++ ) {
			Vantage_Entries::count( Vantage_Entries::clean( $d ), $consent, $h );
		}
	};
	$add( array( 'click' => 'gclid' ), false, 3 );
	$add( array( 'click' => 'gclid' ), true, 1 );
	$add( array( 'referrer' => 'https://www.google.com/' ), false, 2 );
	$add( array( 'utm_source' => 'Facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'c1' ), true, 2 );
	$add( array(), false, 1 );
	$rep  = Vantage_Reports::visits( array( 'start' => '2001-01-01', 'end' => '2001-01-01' ) );
	$by   = array();
	foreach ( $rep['rows'] as $row ) {
		$by[ $row['channel'] ] = $row;
	}
	vt_check( 'visits report: click id, referrer, UTMs and direct classified like touches', isset( $by['google / cpc'], $by['google / organic'], $by['facebook / paid'], $by['(direct)'] ) && 4 === count( $by ), implode( ',', array_keys( $by ) ) );
	vt_check( 'visits report: consent split per channel', isset( $by['google / cpc'] ) && 4 === $by['google / cpc']['visits'] && 1 === $by['google / cpc']['with_consent'] && 3 === $by['google / cpc']['without_consent'] && 0.25 === $by['google / cpc']['consent_rate'], wp_json_encode( $by['google / cpc'] ?? null ) );
	vt_check( 'visits report: totals', 9 === $rep['totals']['visits'] && 3 === $rep['totals']['with_consent'] && 0.3333 === $rep['totals']['consent_rate'], wp_json_encode( $rep['totals'] ) );
	$rep = Vantage_Reports::visits( array( 'start' => '2001-01-01', 'end' => '2001-01-01', 'channel' => 'google / organic' ) );
	vt_check( 'visits report: channel filter', 1 === count( $rep['rows'] ) && 2 === $rep['totals']['visits'], wp_json_encode( $rep['totals'] ) );
	$rep = Vantage_Reports::visits( array( 'start' => '2001-01-01', 'end' => '2001-01-01', 'group_by' => 'campaign', 'campaign' => 'c1' ) );
	vt_check( 'visits report: campaign grouping and filter', 1 === count( $rep['rows'] ) && 'facebook / paid · c1' === $rep['rows'][0]['channel'], wp_json_encode( $rep['rows'] ) );
	$rep = Vantage_Reports::visits( array( 'start' => '2001-01-02', 'end' => '2001-01-02' ) );
	vt_check( 'visits report: other days not included', 0 === $rep['totals']['visits'] );

	/* ================= forms: vt_ctx ================= */
	$max  = (int) $wpdb->get_var( "SELECT MAX(id) FROM `$v_t`" ); // phpcs:ignore WordPress.DB
	$ctx  = wp_json_encode(
		array(
			'utm_source'   => $tag,
			'utm_medium'   => 'email',
			'utm_campaign' => 'launch@example.com',
			'click_ids'    => array( 'gclid' => 'abc' ),
			'referrer'     => 'https://mail.google.com/mail/u/0/#inbox',
			'landing_url'  => $home . 'offer/?utm_source=' . $tag . '&email=pat@example.com&vt_selftest=1',
			'time'         => '1999-01-01T00:00:00Z',
		)
	);
	$email = $tag . '@example.com';
	$submit = function ( array $post, $mail ) {
		$_POST = $post;
		Vantage_Forms::on_elementor( new VT_CL_Record( $mail ), null );
		$_POST = array();
	};

	$submit( array( 'vt_ctx' => wp_slash( $ctx ), 'post_id' => '7' ), $email );
	$nv = $new_visitors( $max );
	$v  = $nv ? $nv[0] : null;
	if ( $v ) {
		$made[] = (int) $v['id'];
	}
	$touches = $v ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$t_t` WHERE visitor_id = %d", $v['id'] ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB
	$convs   = $v ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$c_t` WHERE visitor_id = %d", $v['id'] ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB
	vt_check( 'ctx form: one new visitor, marked cookieless, email hashed', 1 === count( $nv ) && '1' === $v['cookieless'] && Vantage_Pepper::hash_email( $email ) === $v['hashed_email'], wp_json_encode( $nv ) );
	vt_check( 'ctx form: one touch with the landing campaign', 1 === count( $touches ) && $tag === $touches[0]['utm_source'] && 'email' === $touches[0]['utm_medium'], wp_json_encode( $touches ) );
	vt_check( 'ctx form: one conversion, at the touch time (client time ignored)', 1 === count( $convs ) && $touches && $convs[0]['conversion_time'] === $touches[0]['touch_time'] && '1999' !== substr( $touches[0]['touch_time'], 0, 4 ), wp_json_encode( $convs ) );
	$t0 = $touches ? $touches[0] : array( 'landing_url' => '', 'utm_campaign' => '', 'referrer' => '' );
	vt_check( 'ctx form: personal data rules applied (email in campaign / URL removed, referrer path only)', false === strpos( $t0['landing_url'] . $t0['utm_campaign'], '@' ) && false === strpos( (string) $t0['referrer'], '#' ), $t0['utm_campaign'] . ' ' . $t0['landing_url'] . ' ' . $t0['referrer'] );

	// Fluent posts everything as one url-encoded string; Ninja sends extra.
	$max2 = (int) $wpdb->get_var( "SELECT MAX(id) FROM `$v_t`" ); // phpcs:ignore WordPress.DB
	$_POST = array( 'data' => wp_slash( http_build_query( array( 'email' => $email, 'vt_ctx' => $ctx ) ) ) );
	Vantage_Forms::on_fluent( 1, array( 'email' => $email ), (object) array( 'id' => 3 ) );
	$_POST = array();
	Vantage_Forms::on_ninja( array( 'form_id' => 2, 'fields' => array( array( 'type' => 'email', 'value' => $email ) ), 'extra' => array( 'vt_ctx' => $ctx ) ) );
	$nv   = $new_visitors( $max2 );
	$made = array_merge( $made, array_map( 'intval', wp_list_pluck( $nv, 'id' ) ) );
	$types = $nv ? $wpdb->get_col( "SELECT form_type FROM `$c_t` WHERE visitor_id IN (" . implode( ',', array_map( 'intval', wp_list_pluck( $nv, 'id' ) ) ) . ') ORDER BY id' ) : array(); // phpcs:ignore WordPress.DB
	vt_check( 'ctx form: Fluent and Ninja paths credited too', array( 'fluentforms', 'ninjaforms' ) === $types, implode( ',', $types ) );

	$max3 = (int) $wpdb->get_var( "SELECT MAX(id) FROM `$v_t`" ); // phpcs:ignore WordPress.DB
	$bad  = array(
		'foreign landing page' => wp_json_encode( array( 'utm_source' => $tag, 'landing_url' => 'https://evil.example/' ) ),
		'not JSON'             => 'utm_source=' . $tag,
		'over 8 KB'            => wp_json_encode( array( 'utm_source' => $tag, 'landing_url' => $home, 'pad' => str_repeat( 'x', 9000 ) ) ),
		'JSON scalar'          => '"' . $tag . '"',
	);
	foreach ( $bad as $why => $b ) {
		$submit( array( 'vt_ctx' => wp_slash( $b ) ), $email );
	}
	$submit( array(), $email );
	$nv = $new_visitors( $max3 );
	vt_check( 'ctx form: foreign, invalid, oversized or missing ctx records nothing', array() === $nv, count( $nv ) . ' visitors' );

	update_option( Vantage_Consent::OPT_WITHOUT, 'count' );
	$submit( array( 'vt_ctx' => wp_slash( $ctx ) ), $email );
	update_option( Vantage_Consent::OPT_WITHOUT, 'none' );
	$submit( array( 'vt_ctx' => wp_slash( $ctx ) ), $email );
	delete_option( Vantage_Consent::OPT_WITHOUT );
	$nv = $new_visitors( $max3 );
	vt_check( 'ctx form: settings "count only" and "nothing" ignore ctx (server decides)', array() === $nv, count( $nv ) . ' visitors' );

	$anon = wp_generate_uuid4();
	$submit( array( 'vt_anon_id' => $anon, 'vt_ctx' => wp_slash( $ctx ) ), $email );
	$nv = $new_visitors( $max3 );
	$made = array_merge( $made, array_map( 'intval', wp_list_pluck( $nv, 'id' ) ) );
	vt_check( 'visitor id and ctx: the visitor id wins (no cookieless visitor)', 1 === count( $nv ) && $anon === $nv[0]['anon_id'] && '0' === $nv[0]['cookieless'], wp_json_encode( $nv ) );

	/* ================= summary, erasure ================= */
	$today = wp_date( 'Y-m-d' );
	$all   = Vantage_Reports::summary( array( 'start' => $today, 'end' => $today ) );
	$real  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$c_t` c JOIN `$v_t` v ON v.id = c.visitor_id WHERE v.cookieless = 1 AND c.conversion_time >= %s", get_gmt_from_date( $today . ' 00:00:00' ) ) ); // phpcs:ignore WordPress.DB
	vt_check( 'summary: conversions without consent counted', $real >= 3 && $real === $all['conversions_without_consent'], $all['conversions_without_consent'] . ' vs ' . $real );

	$er = Vantage_Erasure::erase_email( $email );
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$v_t` WHERE hashed_email = %s", Vantage_Pepper::hash_email( $email ) ) ); // phpcs:ignore WordPress.DB
	vt_check( 'erasure: finds and deletes the visitors without consent too', 0 === $left && $er['visitors'] >= 4, wp_json_encode( $er ) );

	/* ================= retention ================= */
	$oldest = $wpdb->get_var( "SELECT MIN(touch_time) FROM `$t_t`" ); // phpcs:ignore WordPress.DB
	if ( $oldest && $oldest < Vantage_Retention::cutoff( 3650 ) ) {
		vt_check( 'retention: skipped, real data older than 10 years', false, $oldest );
	} else {
		$out  = Vantage_Retention::run( 3650 );
		$gone = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$e_t` WHERE hour < '2002-01-01'" ); // phpcs:ignore WordPress.DB
		vt_check( 'retention: old visit counts deleted', 0 === $gone && $out['entries'] >= 5 && count( $rows( $tag ) ) === 2, wp_json_encode( $out ) );
	}
} finally {
	if ( null === $saved ) {
		delete_option( Vantage_Consent::OPT_WITHOUT );
	} else {
		update_option( Vantage_Consent::OPT_WITHOUT, $saved );
	}
	$wpdb->query( $wpdb->prepare( "DELETE FROM `$e_t` WHERE utm_source LIKE %s OR hour < '2002-01-01'", $wpdb->esc_like( 'vt_cl' ) . '%' ) ); // phpcs:ignore WordPress.DB
	if ( $made ) {
		$in = implode( ',', array_map( 'intval', $made ) );
		$wpdb->query( "DELETE FROM `$c_t` WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM `$t_t` WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DELETE FROM `$v_t` WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB
	}
}

/* ================= upgrade from schema 1 (throwaway prefix) ================= */
$orig = $wpdb->prefix;
$tp   = $orig . 'vtg_';
$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "CREATE TABLE `{$tp}options` LIKE `{$orig}options`" ); // phpcs:ignore WordPress.DB
$wpdb->query( "INSERT INTO `{$tp}options` SELECT * FROM `{$orig}options` WHERE option_name IN ('siteurl','home','blogname')" ); // phpcs:ignore WordPress.DB
try {
	$wpdb->set_prefix( $tp );
	wp_cache_flush();
	$cc = $wpdb->get_charset_collate();
	// Schema 1, as shipped in 0.1.0 to 0.10.0.
	$wpdb->query( "CREATE TABLE `{$tp}vt_visitors` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, anon_id char(36) NOT NULL, hashed_email char(64) DEFAULT NULL, first_seen datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY anon_id (anon_id), KEY hashed_email (hashed_email)) $cc" ); // phpcs:ignore WordPress.DB
	$wpdb->query( "CREATE TABLE `{$tp}vt_touches` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, visitor_id bigint(20) unsigned NOT NULL, utm_source varchar(191) DEFAULT NULL, utm_medium varchar(191) DEFAULT NULL, utm_campaign varchar(191) DEFAULT NULL, utm_term varchar(191) DEFAULT NULL, utm_content varchar(191) DEFAULT NULL, click_ids text DEFAULT NULL, referrer text DEFAULT NULL, landing_url text DEFAULT NULL, touch_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY visitor_id (visitor_id), KEY touch_time (touch_time), KEY utm_source (utm_source)) $cc" ); // phpcs:ignore WordPress.DB
	$wpdb->query( "CREATE TABLE `{$tp}vt_conversions` (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, visitor_id bigint(20) unsigned NOT NULL, form_id varchar(191) DEFAULT NULL, form_type varchar(64) DEFAULT NULL, page_url text DEFAULT NULL, conversion_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY visitor_id (visitor_id), KEY conversion_time (conversion_time)) $cc" ); // phpcs:ignore WordPress.DB
	$wpdb->insert( "{$tp}vt_visitors", array( 'anon_id' => '11111111-2222-4333-8444-555555555555', 'hashed_email' => str_repeat( 'a', 64 ) ) );
	$wpdb->insert( "{$tp}vt_touches", array( 'visitor_id' => 1, 'utm_source' => 'old' ) );
	update_option( 'vantage_db_version', '1' );

	Vantage_Schema::install();

	$cols = $wpdb->get_col( "SHOW COLUMNS FROM `{$tp}vt_visitors`" ); // phpcs:ignore WordPress.DB
	$old  = $wpdb->get_row( "SELECT * FROM `{$tp}vt_visitors`", ARRAY_A ); // phpcs:ignore WordPress.DB
	vt_check( 'upgrade 1 -> 2: cookieless column added, existing visitor kept with 0', in_array( 'cookieless', $cols, true ) && $old && '0' === $old['cookieless'] && str_repeat( 'a', 64 ) === $old['hashed_email'], wp_json_encode( $old ) );
	vt_check( 'upgrade 1 -> 2: entries table created, touches kept', 1 === count( $wpdb->get_col( "SHOW TABLES LIKE '{$tp}vt\\_entries'" ) ) && 'old' === $wpdb->get_var( "SELECT utm_source FROM `{$tp}vt_touches`" ) ); // phpcs:ignore WordPress.DB
	vt_check( 'upgrade 1 -> 2: version recorded', VANTAGE_DB_VERSION === get_option( 'vantage_db_version' ), (string) get_option( 'vantage_db_version' ) );
	Vantage_Entries::count( Vantage_Entries::clean( array( 'utm_source' => 'u' ) ), false );
	vt_check( 'upgrade 1 -> 2: counting works on the upgraded tables', '1' === $wpdb->get_var( "SELECT visits FROM `{$tp}vt_entries`" ) ); // phpcs:ignore WordPress.DB
} finally {
	foreach ( array( 'visitors', 'touches', 'conversions', 'entries' ) as $short ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$tp}vt_{$short}`" ); // phpcs:ignore WordPress.DB
	}
	$wpdb->query( "DROP TABLE IF EXISTS `{$tp}options`" ); // phpcs:ignore WordPress.DB
	$wpdb->set_prefix( $orig );
	wp_cache_flush();
}
vt_check( 'upgrade test: real tables untouched', '2' === get_option( 'vantage_db_version' ) && 2000 <= (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$v_t`" ) ); // phpcs:ignore WordPress.DB

vt_done();

/** Stand-in for Elementor's Form_Record (the form path that reads $_POST). */
class VT_CL_Record {
	private $mail;
	public function __construct( $mail ) {
		$this->mail = $mail;
	}
	public function get( $k ) {
		return 'fields' === $k ? array( 'email' => array( 'type' => 'email', 'value' => $this->mail ) ) : null;
	}
	public function get_form_settings( $k ) {
		return 'cl';
	}
}

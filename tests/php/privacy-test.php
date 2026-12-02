<?php
/**
 * No personal data in stored URLs or campaign values (#32):
 *   - Vantage_Privacy::clean_url / clean_value rules, incl. tricky inputs
 *   - /collect stores cleaned touches (recording sink; nothing written)
 *   - form conversions store a cleaned page URL
 *   - the background scrub cleans rows stored before 0.8.4 (test rows only)
 *
 * Usage: php tests/php/privacy-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

/* ---- rules ---- */
$url_cases = array(
	// [ input, keep_query, expected ]
	array( 'https://ex.com/p?utm_source=news&email=jane%40ex.com&utm_campaign=spring', true, 'https://ex.com/p?utm_source=news&utm_campaign=spring' ),
	array( 'https://ex.com/p?EMAIL=a@b.co', true, 'https://ex.com/p' ),
	array( 'https://ex.com/p?ref=jane%2Bnews%40gmail.com&x=1', true, 'https://ex.com/p?x=1' ),
	array( 'https://ex.com/p?q=jane+doe@ex.co.uk', true, 'https://ex.com/p' ),
	array( 'https://ex.com/thanks?order=12&key=wc_order_abc', true, 'https://ex.com/thanks?order=12' ),
	array( 'https://ex.com/?utm_source=hs&_hsenc=p2ANqtz&_hsmi=99', true, 'https://ex.com/?utm_source=hs' ),
	array( 'https://ex.com/?mc_cid=abc&mc_eid=def', true, 'https://ex.com/?mc_cid=abc' ),
	array( 'https://ex.com/cb#access_token=secret&id_token=x', true, 'https://ex.com/cb' ),
	array( 'https://ex.com/unsubscribe/jane%40ex.com/confirm', true, 'https://ex.com/unsubscribe/[email]/confirm' ),
	array( 'https://ex.com/p?name=Jane&first_name=J&phone=555', true, 'https://ex.com/p' ),
	array( 'https://ex.com/p?gclid=Cj0K&utm_medium=cpc', true, 'https://ex.com/p?gclid=Cj0K&utm_medium=cpc' ),
	array( 'https://ex.com/p?flag&utm_source=a', true, 'https://ex.com/p?flag&utm_source=a' ),
	array( 'https://www.google.com/search?q=jane%40ex.com', false, 'https://www.google.com/search' ),
	array( 'https://mail.example.org/inbox?user=jane', false, 'https://mail.example.org/inbox' ),
	array( 'android-app://com.google.android.gm/', false, 'android-app://com.google.android.gm/' ),
	array( 'https://ex.com/', true, 'https://ex.com/' ),
	array( '', true, '' ),
	array( null, true, null ),
);
foreach ( $url_cases as $c ) {
	$got = Vantage_Privacy::clean_url( $c[0], $c[1] );
	vt_check( 'clean_url ' . var_export( $c[0], true ), $got === $c[2], var_export( $got, true ) );
}
$value_cases = array(
	array( 'jane@ex.com', '[email]' ),
	array( 'newsletter-jane.doe+x@mail.ex.co.uk-week2', '[email]-week2' ), // the whole prefix is a valid local part
	array( 'spring_sale', 'spring_sale' ),
	array( '@handle', '@handle' ),
	array( 'a@b', 'a@b' ),
	array( null, null ),
);
foreach ( $value_cases as $c ) {
	$got = Vantage_Privacy::clean_value( $c[0] );
	vt_check( 'clean_value ' . var_export( $c[0], true ), $got === $c[1], var_export( $got, true ) );
}
vt_check( 'clean_url is idempotent', Vantage_Privacy::clean_url( 'https://ex.com/u/[email]?a=1' ) === 'https://ex.com/u/[email]?a=1' );

/* ---- ingestion paths (recording sink) ---- */
class VT_Privacy_Sink implements Vantage_Sink {
	public $touches     = array();
	public $conversions = array();
	public function record( $anon_id, array $touches ) {
		$this->touches = array_merge( $this->touches, $touches );
		return array( 'visitor_id' => 1, 'inserted' => count( $touches ) );
	}
	public function record_conversion( $anon_id, $hashed_email, array $conversion ) {
		$this->conversions[] = $conversion;
		return true;
	}
}
$sink = new VT_Privacy_Sink();
add_filter( 'vantage_sink', function () use ( $sink ) {
	return $sink;
} );

$home = home_url( '/' );
$req  = new WP_REST_Request( 'POST', '/vantage/v1/collect' );
$req->set_header( 'content-type', 'application/json' );
$req->set_header( 'origin', untrailingslashit( $home ) );
$req->set_header( 'user_agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' );
$req->set_body( wp_json_encode( array(
	'anon_id' => wp_generate_uuid4(),
	'touches' => array( array(
		'utm_source'  => 'newsletter',
		'utm_term'    => 'jane@ex.com',
		'click_ids'   => array( 'gclid' => 'abc-jane@ex.com' ),
		'referrer'    => 'http://mail.example.org/read?msg=1&to=jane@ex.com',
		'landing_url' => $home . '?utm_source=newsletter&email=jane%40ex.com&_hsenc=tok&vt_selftest=1#access_token=x',
		'time'        => gmdate( 'c' ),
	) ),
) ) );
$res = rest_do_request( $req );
$t   = $sink->touches ? $sink->touches[0] : array();
vt_check( '/collect accepted', 200 === $res->get_status(), (string) $res->get_status() );
vt_check( '/collect: landing cleaned', isset( $t['landing_url'] ) && $t['landing_url'] === $home . '?utm_source=newsletter&vt_selftest=1', $t['landing_url'] ?? '' );
vt_check( '/collect: referrer host+path only', isset( $t['referrer'] ) && 'http://mail.example.org/read' === $t['referrer'], $t['referrer'] ?? '' );
vt_check( '/collect: utm_term email replaced', isset( $t['utm_term'] ) && '[email]' === $t['utm_term'], $t['utm_term'] ?? '' );
vt_check( '/collect: click id email replaced', isset( $t['click_ids'] ) && false === strpos( $t['click_ids'], '@' ), $t['click_ids'] ?? '' );

$_SERVER['HTTP_REFERER'] = $home . 'contact/?email=jane%40ex.com&utm_source=x';
Vantage_Forms::on_ninja( array(
	'form_id' => 1,
	'extra'   => array( 'vt_anon_id' => wp_generate_uuid4() ),
	'fields'  => array( array( 'type' => 'email', 'value' => 'jane@ex.com' ) ),
) );
$c = $sink->conversions ? $sink->conversions[0] : array();
vt_check( 'form conversion: page URL cleaned', isset( $c['page_url'] ) && $c['page_url'] === $home . 'contact/?utm_source=x', $c['page_url'] ?? '' );

/* ---- background scrub of old rows (test rows only; state restored) ---- */
global $wpdb;
$vt = Vantage_Schema::table( 'visitors' );
$tt = Vantage_Schema::table( 'touches' );
$ct = Vantage_Schema::table( 'conversions' );
$wpdb->insert( $vt, array( 'anon_id' => wp_generate_uuid4(), 'first_seen' => current_time( 'mysql', true ), 'last_seen' => current_time( 'mysql', true ) ) );
$vid = (int) $wpdb->insert_id;
$max_t = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM `$tt`" );
$max_c = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM `$ct`" );
$wpdb->insert( $tt, array( 'visitor_id' => $vid, 'utm_source' => 'old', 'utm_term' => 'bob@ex.com', 'referrer' => 'https://x.org/a?b=c', 'landing_url' => $home . '?email=bob%40ex.com&vt_selftest=1#t', 'touch_time' => current_time( 'mysql', true ) ) );
$tid = (int) $wpdb->insert_id;
$wpdb->insert( $ct, array( 'visitor_id' => $vid, 'form_type' => 'test', 'page_url' => $home . 'c/?phone=555&vt_selftest=1', 'conversion_time' => current_time( 'mysql', true ) ) );
$cid = (int) $wpdb->insert_id;

$saved = get_option( Vantage_Privacy::CURSOR_OPTION );
update_option( Vantage_Privacy::CURSOR_OPTION, array( 'touches' => $max_t, 'conversions' => $max_c, 'done' => false ), false );
$state = Vantage_Privacy::scrub_batch();
wp_clear_scheduled_hook( Vantage_Privacy::CRON_HOOK );
$row  = $wpdb->get_row( $wpdb->prepare( "SELECT utm_term, referrer, landing_url FROM `$tt` WHERE id = %d", $tid ), ARRAY_A );
$crow = $wpdb->get_var( $wpdb->prepare( "SELECT page_url FROM `$ct` WHERE id = %d", $cid ) );
vt_check( 'scrub: old touch cleaned', '[email]' === $row['utm_term'] && 'https://x.org/a' === $row['referrer'] && $row['landing_url'] === $home . '?vt_selftest=1', wp_json_encode( $row ) );
vt_check( 'scrub: old conversion cleaned', $crow === $home . 'c/?vt_selftest=1', (string) $crow );
vt_check( 'scrub: finishes', ! empty( $state['done'] ) );

$wpdb->delete( $ct, array( 'id' => $cid ) );
$wpdb->delete( $tt, array( 'id' => $tid ) );
$wpdb->delete( $vt, array( 'id' => $vid ) );
if ( false === $saved ) {
	delete_option( Vantage_Privacy::CURSOR_OPTION );
} else {
	update_option( Vantage_Privacy::CURSOR_OPTION, $saved, false );
}

vt_done();

<?php
/**
 * Form field names (Vantage_Fields): which names get which value.
 *   - defaults: standard utm_* (last touch) and click ids, Vantage's vt_* names
 *   - the customer's names: saved cleaned (bad characters, vt_* names,
 *     duplicates, too many: refused with a reason), and they win over a
 *     built-in name
 *   - standard names can be switched off; vt_* names always stay
 *   - iframe parameters: short list, customer names added once
 *   - the browser config carries the same map
 * Restores the options afterwards.
 *
 * Usage: php tests/php/fields-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

$saved = array(
	Vantage_Fields::OPT_MAP      => get_option( Vantage_Fields::OPT_MAP, null ),
	Vantage_Fields::OPT_STANDARD => get_option( Vantage_Fields::OPT_STANDARD, null ),
);
try {
	delete_option( Vantage_Fields::OPT_MAP );
	delete_option( Vantage_Fields::OPT_STANDARD );

	/* ---- defaults ---- */
	$n = Vantage_Fields::names();
	vt_check( 'default: utm_source..utm_content carry the last touch', 'last_utm_source' === $n['utm_source'] && 'last_utm_campaign' === $n['utm_campaign'] && 'last_utm_content' === $n['utm_content'], wp_json_encode( array_slice( $n, 0, 5 ) ) );
	vt_check( 'default: click ids by their own name', 'click_gclid' === $n['gclid'] && 'click_fbclid' === $n['fbclid'] && 'click_msclkid' === $n['msclkid'] );
	vt_check( 'default: Vantage\'s own names', 'first_utm_source' === $n['vt_first_utm_source'] && 'last_utm_campaign' === $n['vt_last_utm_campaign'] && 'first_landing' === $n['vt_first_landing'] );
	$values = Vantage_Fields::values();
	vt_check( 'every built-in name points at a known value', ! array_diff( array_unique( array_values( $n ) ), array_keys( $values ) ), implode( ',', array_diff( array_unique( array_values( $n ) ), array_keys( $values ) ) ) );
	vt_check( 'default iframe parameters: own first/last + standard source/medium/campaign', array( 'vt_first_utm_source', 'vt_first_utm_medium', 'vt_first_utm_campaign', 'vt_last_utm_source', 'vt_last_utm_medium', 'vt_last_utm_campaign', 'utm_source', 'utm_medium', 'utm_campaign' ) === Vantage_Fields::iframe_params(), implode( ',', Vantage_Fields::iframe_params() ) );

	/* ---- saving the customer's names ---- */
	$r = Vantage_Fields::sanitize_map(
		array(
			'first_utm_source'  => 'Original_Source, original-source2',
			'last_utm_campaign' => "lead_campaign\nbad name! <script>",
			'first_utm_medium'  => "vt_sneaky\nOrig_Medium",
			'last_utm_medium'   => 'Lead Source',
			'last_utm_source'   => 'ORIGINAL_SOURCE',
			'nonsense_key'      => 'whatever',
			'click_gclid'       => implode( ',', array_map( function ( $i ) { return 'g' . $i; }, range( 1, 12 ) ) ),
		)
	);
	$m = $r['map'];
	vt_check( 'saved: valid names kept, in order', array( 'Original_Source', 'original-source2' ) === $m['first_utm_source'] && array( 'lead_campaign' ) === $m['last_utm_campaign'] && array( 'Orig_Medium' ) === $m['first_utm_medium'], wp_json_encode( $m ) );
	$why = implode( ' | ', $r['rejected'] );
	vt_check( 'refused: bad characters (with a reason)', false !== strpos( $why, 'bad name! <script> (letters' ) && ! preg_grep( '/[<!]/', array_merge( ...array_values( $m ) ) ), $why );
	vt_check( 'refused: vt_ names are reserved', false !== strpos( $why, 'vt_sneaky (vt_' ), $why );
	vt_check( 'a name with a space is refused whole, not split into two names', false !== strpos( $why, 'Lead Source (letters' ) && ! in_array( 'Lead', (array) ( $m['last_utm_medium'] ?? array() ), true ), $why );
	vt_check( 'refused: a name already used for another value (any case)', false !== strpos( $why, 'ORIGINAL_SOURCE (already used for First touch source)' ) && ! isset( $m['last_utm_source'] ), $why );
	vt_check( 'ignored: unknown values', ! isset( $m['nonsense_key'] ) );
	vt_check( 'refused: more than 10 names for one value', 10 === count( $m['click_gclid'] ) && false !== strpos( $why, 'g11 (too many' ), (string) count( $m['click_gclid'] ) );

	/* ---- customer names in use ---- */
	update_option(
		Vantage_Fields::OPT_MAP,
		array(
			'first_utm_source'  => array( 'Original_Source', 'utm_source' ), // takes utm_source over from the default
			'last_utm_campaign' => array( 'lead_campaign' ),
			'first_utm_medium'  => array( 'bad name!', 'vt_first_utm_source' ), // tampered option: ignored
		)
	);
	$n = Vantage_Fields::names();
	vt_check( 'customer name filled with its value', 'first_utm_source' === $n['Original_Source'] && 'last_utm_campaign' === $n['lead_campaign'] );
	vt_check( 'customer name wins over a standard name', 'first_utm_source' === $n['utm_source'], $n['utm_source'] );
	vt_check( 'invalid or vt_ names in a tampered option are ignored', ! isset( $n['bad name!'] ) && 'first_utm_source' === $n['vt_first_utm_source'] );
	$p = Vantage_Fields::iframe_params();
	vt_check( 'iframe: customer names added once, after the defaults', array_slice( $p, -2 ) === array( 'Original_Source', 'lead_campaign' ) && 1 === count( array_keys( $p, 'utm_source', true ) ) && 11 === count( $p ), implode( ',', $p ) );

	/* ---- standard names off ---- */
	update_option( Vantage_Fields::OPT_STANDARD, 0 );
	$n = Vantage_Fields::names();
	vt_check( 'standard off: utm_medium and click ids not filled; vt_ and customer names still are', ! isset( $n['utm_medium'] ) && ! isset( $n['gclid'] ) && isset( $n['vt_last_utm_medium'] ) && isset( $n['Original_Source'] ) && 'first_utm_source' === $n['utm_source'] );
	$p = Vantage_Fields::iframe_params();
	vt_check( 'standard off: iframe gets own names and customer names only', ! in_array( 'utm_medium', $p, true ) && in_array( 'utm_source', $p, true ) && in_array( 'vt_first_utm_source', $p, true ), implode( ',', $p ) );

	/* ---- browser config ---- */
	$c = Vantage_Fields::client_config();
	vt_check( 'browser config carries the same name map', $c['names'] === Vantage_Fields::names() );
	vt_check( 'iframe config carries the parameter list', Vantage_Iframe::client_config()['params'] === Vantage_Fields::iframe_params() );
} finally {
	foreach ( $saved as $k => $v ) {
		if ( null === $v ) {
			delete_option( $k );
		} else {
			update_option( $k, $v );
		}
	}
}

vt_done();

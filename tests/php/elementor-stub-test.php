<?php
/**
 * Elementor Pro can't be installed without a license, so this calls
 * Vantage_Forms::on_elementor() with a stand-in for Elementor's Form_Record and a
 * recording sink (nothing is written to the DB).
 *
 * Usage: php tests/php/elementor-stub-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

/** Stand-in for ElementorPro\Modules\Forms\Classes\Form_Record. */
class VT_Fake_Elementor_Record {
	/**
	 * @param string $k Key.
	 * @return mixed
	 */
	public function get( $k ) {
		return 'fields' === $k ? array(
			'name'  => array( 'id' => 'name', 'type' => 'text', 'value' => 'Pat' ),
			'other' => array( 'id' => 'other', 'type' => 'text', 'value' => 'not@this.one' ),
			'email' => array( 'id' => 'email', 'type' => 'email', 'value' => 'el@example.com' ),
		) : null;
	}
	/**
	 * @param string $k Key.
	 * @return mixed
	 */
	public function get_form_settings( $k ) {
		return 'id' === $k ? 'a1b2c3d' : null;
	}
}

/** Sink that records calls instead of writing. */
class VT_Recording_Sink implements Vantage_Sink {
	public $got = array();
	public function record( $anon_id, array $touches ) {
		return true;
	}
	public function record_conversion( $anon_id, $hashed_email, array $conversion ) {
		$this->got[] = compact( 'anon_id', 'hashed_email', 'conversion' );
		return true;
	}
}

$rec = new VT_Recording_Sink();
add_filter( 'vantage_sink', function () use ( $rec ) {
	return $rec;
} );

$_POST                   = array( 'vt_anon_id' => '11111111-2222-4333-8444-555555555555', 'post_id' => '42' );
$_SERVER['HTTP_REFERER'] = home_url( '/contact/' );
Vantage_Forms::on_elementor( new VT_Fake_Elementor_Record(), null );

vt_check( 'one conversion recorded', 1 === count( $rec->got ), count( $rec->got ) . ' calls' );
$c = $rec->got ? $rec->got[0] : array( 'hashed_email' => null, 'conversion' => array( 'form_id' => null, 'form_type' => null ) );
vt_check( 'email picked by field type, hashed', Vantage_Pepper::hash_email( 'el@example.com' ) === $c['hashed_email'] );
vt_check( 'form id is post:widget', '42:a1b2c3d' === $c['conversion']['form_id'], (string) $c['conversion']['form_id'] );
vt_check( 'form type elementor', 'elementor' === $c['conversion']['form_type'] );

// No visitor id: nothing recorded.
$rec->got = array();
$_POST    = array( 'post_id' => '42' );
Vantage_Forms::on_elementor( new VT_Fake_Elementor_Record(), null );
vt_check( 'no vt_anon_id -> nothing recorded', 0 === count( $rec->got ) );

vt_done();

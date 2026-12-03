<?php
/**
 * Erasure and export requests for one person (GDPR / CCPA style).
 *
 * Hooks into WordPress's own privacy tools (Tools > Export Personal Data and
 * Tools > Erase Personal Data), which take an email address, verify the
 * request with the person and log it. Vantage never stores the email, so it
 * hashes the address the same way conversions do and finds every visitor row
 * with that hash (one per device that submitted a form).
 *
 * Found and removed: those visitor rows, all their touches and conversions.
 * Not reachable: visits on a device the person never submitted a form from
 * (nothing links them to the email), and the copy in the person's own browser
 * storage (they can clear it themselves).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Erasure {

	const GROUP = 'vantage';

	public static function init() {
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['vantage'] = array(
			'eraser_friendly_name' => 'Vantage marketing attribution',
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['vantage'] = array(
			'exporter_friendly_name' => 'Vantage marketing attribution',
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Visitor row ids whose hash matches this email (under every pepper that
	 * may have made stored hashes, see Vantage_Pepper::candidates()).
	 *
	 * @param string $email Email address.
	 * @return int[]
	 */
	public static function visitor_ids( $email ) {
		global $wpdb;
		$hashes = array();
		foreach ( Vantage_Pepper::candidates() as $pepper ) {
			$h = Vantage_Pepper::hash_email( $email, $pepper );
			if ( $h ) {
				$hashes[] = $h;
			}
		}
		if ( ! $hashes ) {
			return array();
		}
		$v  = Vantage_Schema::table( 'visitors' );
		$in = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM `$v` WHERE hashed_email IN ($in)", $hashes ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Delete everything Vantage holds for this email.
	 *
	 * @param string $email Email address.
	 * @return array { visitors, touches, conversions }
	 */
	public static function erase_email( $email ) {
		global $wpdb;
		$out = array( 'visitors' => 0, 'touches' => 0, 'conversions' => 0 );
		$ids = self::visitor_ids( $email );
		if ( ! $ids ) {
			return $out;
		}
		$in                 = implode( ',', array_map( 'intval', $ids ) );
		$t                  = Vantage_Schema::table( 'touches' );
		$c                  = Vantage_Schema::table( 'conversions' );
		$v                  = Vantage_Schema::table( 'visitors' );
		$out['touches']     = (int) $wpdb->query( "DELETE FROM `$t` WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB
		$out['conversions'] = (int) $wpdb->query( "DELETE FROM `$c` WHERE visitor_id IN ($in)" ); // phpcs:ignore WordPress.DB
		$out['visitors']    = (int) $wpdb->query( "DELETE FROM `$v` WHERE id IN ($in)" ); // phpcs:ignore WordPress.DB
		return $out;
	}

	/**
	 * WordPress eraser callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (all done in one).
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$n = self::erase_email( $email );
		$messages = array();
		if ( $n['visitors'] ) {
			$messages[] = sprintf(
				'Vantage deleted %d visitor record(s), %d visit(s) and %d form submission record(s). Visits from devices this person never submitted a form on cannot be linked to the email and were not found.',
				$n['visitors'],
				$n['touches'],
				$n['conversions']
			);
		}
		return array(
			'items_removed'  => $n['visitors'] > 0,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * WordPress exporter callback: what Vantage holds about this person.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (all done in one).
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$items = array();
		$ids   = self::visitor_ids( $email );
		if ( $ids ) {
			$in = implode( ',', array_map( 'intval', $ids ) );
			$v  = Vantage_Schema::table( 'visitors' );
			$t  = Vantage_Schema::table( 'touches' );
			$c  = Vantage_Schema::table( 'conversions' );
			foreach ( $wpdb->get_results( "SELECT id, first_seen, last_seen FROM `$v` WHERE id IN ($in) ORDER BY id", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$items[] = self::item( 'visitor-' . $r['id'], 'Visitor record (one per device)', array( 'First seen (UTC)' => $r['first_seen'], 'Last seen (UTC)' => $r['last_seen'] ) );
			}
			foreach ( $wpdb->get_results( "SELECT id, touch_time, utm_source, utm_medium, utm_campaign, utm_term, utm_content, referrer, landing_url FROM `$t` WHERE visitor_id IN ($in) ORDER BY touch_time", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$items[] = self::item(
					'touch-' . $r['id'],
					'Visit',
					array(
						'Time (UTC)'   => $r['touch_time'],
						'Source'       => $r['utm_source'],
						'Medium'       => $r['utm_medium'],
						'Campaign'     => $r['utm_campaign'],
						'Term'         => $r['utm_term'],
						'Content'      => $r['utm_content'],
						'Referrer'     => $r['referrer'],
						'Landing page' => $r['landing_url'],
					)
				);
			}
			foreach ( $wpdb->get_results( "SELECT id, conversion_time, form_type, form_id, page_url FROM `$c` WHERE visitor_id IN ($in) ORDER BY conversion_time", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				$items[] = self::item( 'conversion-' . $r['id'], 'Form submission', array( 'Time (UTC)' => $r['conversion_time'], 'Form' => trim( $r['form_type'] . ' ' . $r['form_id'] ), 'Page' => $r['page_url'] ) );
			}
		}
		return array( 'data' => $items, 'done' => true );
	}

	/**
	 * @param string $id    Item id.
	 * @param string $label What it is.
	 * @param array  $pairs name => value (empty values left out).
	 * @return array
	 */
	private static function item( $id, $label, array $pairs ) {
		$data = array( array( 'name' => 'Record', 'value' => $label ) );
		foreach ( $pairs as $name => $value ) {
			if ( null !== $value && '' !== $value ) {
				$data[] = array( 'name' => $name, 'value' => $value );
			}
		}
		return array(
			'group_id'          => self::GROUP,
			'group_label'       => 'Marketing attribution (Vantage)',
			'group_description' => 'Campaign visits and form submissions Vantage linked to this email. The email itself is not stored, only a one-way hash.',
			'item_id'           => 'vantage-' . $id,
			'data'              => $data,
		);
	}
}

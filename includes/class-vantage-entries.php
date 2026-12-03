<?php
/**
 * Cookieless visit counting.
 *
 *   POST /wp-json/vantage/v1/hit
 *   body: { utm_source, utm_medium, utm_campaign, click, referrer, consent }
 *
 * capture.js sends one hit when someone enters the site (a campaign link, a
 * link from another site, or a direct visit; not internal clicks, reloads or
 * back/forward), with or without consent. Nothing is stored in the browser and
 * no id is sent, so no consent is needed for it. The server keeps counts only:
 * one row per hour and source with a number of visits. It keeps no IP, no URL
 * and no time finer than the hour. The referrer is reduced to its host.
 *
 * Same checks as /collect: this site's Origin, the per-IP rate limit, bots
 * and prefetches dropped. A script can still inflate counts, like any
 * analytics counter; the user guide says so.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Entries {

	const MAX_BODY = 4096;

	/** Click id keys, same list as /collect. */
	const CLICK_KEYS = array( 'gclid', 'wbraid', 'gbraid', 'dclid', 'fbclid', 'msclkid', 'ttclid', 'li_fat_id', 'twclid', 'epik', 'sccid' );

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			Vantage_REST::NAMESPACE,
			'/hit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'hit' ),
				'permission_callback' => array( 'Vantage_REST', 'permission' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function hit( $request ) {
		$ok = function ( $extra = array() ) {
			$r = new WP_REST_Response( array( 'ok' => true ) + $extra, 200 );
			$r->header( 'Cache-Control', 'no-store' );
			return $r;
		};
		if ( Vantage_Bots::is_bot( $request->get_header( 'user_agent' ) ) || Vantage_Bots::is_prefetch( $request ) ) {
			return $ok( array( 'ignored' => 'bot' ) );
		}
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'Request body too large.' ), 413 );
		}
		$p = $request->get_json_params();
		if ( ! is_array( $p ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'JSON body required.' ), 400 );
		}
		$consented = ! empty( $p['consent'] );
		// The server decides too: a cached page may carry an older setting.
		if ( ! $consented && 'none' === Vantage_Consent::without() ) {
			return $ok( array( 'ignored' => 'no consent' ) );
		}
		self::count( self::clean( $p ), $consented );
		return $ok();
	}

	/**
	 * Reduce a hit to the stored dimensions.
	 *
	 * @param array $p Raw hit.
	 * @return array
	 */
	public static function clean( array $p ) {
		$field = function ( $key ) use ( $p ) {
			if ( ! isset( $p[ $key ] ) || ! is_scalar( $p[ $key ] ) ) {
				return null;
			}
			$v = substr( (string) Vantage_Privacy::clean_value( sanitize_text_field( (string) $p[ $key ] ) ), 0, 191 );
			return '' === $v ? null : $v;
		};
		$click = isset( $p['click'] ) && is_scalar( $p['click'] ) ? sanitize_key( (string) $p['click'] ) : '';
		$host  = '';
		if ( isset( $p['referrer'] ) && is_scalar( $p['referrer'] ) ) {
			$host = strtolower( (string) wp_parse_url( trim( (string) $p['referrer'] ), PHP_URL_HOST ) );
			$host = substr( preg_replace( '/[^a-z0-9.\-]/', '', $host ), 0, 191 );
		}
		// A referrer from this site is internal navigation, never an entry
		// source (capture.js doesn't send those; a crafted one counts as direct).
		if ( '' !== $host && in_array( $host, Vantage_REST::allowed_hosts(), true ) ) {
			$host = '';
		}
		return array(
			'utm_source'   => $field( 'utm_source' ),
			'utm_medium'   => $field( 'utm_medium' ),
			'utm_campaign' => $field( 'utm_campaign' ),
			'click_key'    => in_array( $click, self::CLICK_KEYS, true ) ? $click : null,
			'ref_host'     => '' === $host ? null : $host,
		);
	}

	/**
	 * Add one visit to its hour/source row.
	 *
	 * @param array  $d         Cleaned dimensions.
	 * @param bool   $consented Did the visitor consent to tracking?
	 * @param string $hour      Override (tests): 'Y-m-d H:00:00' GMT.
	 */
	public static function count( array $d, $consented, $hour = null ) {
		global $wpdb;
		$t    = Vantage_Schema::table( 'entries' );
		$hour = $hour ? $hour : gmdate( 'Y-m-d H:00:00' );
		$c    = $consented ? 1 : 0;
		$dims = md5( wp_json_encode( array( $d['utm_source'], $d['utm_medium'], $d['utm_campaign'], $d['click_key'], $d['ref_host'], $c ) ) );
		// prepare() turns null into '', so NULLIF puts NULL back (cleaned values
		// are never '').
		// phpcs:ignore WordPress.DB
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `$t` (hour, dims, utm_source, utm_medium, utm_campaign, click_key, ref_host, consented, visits)
				 VALUES (%s, %s, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), %d, 1)
				 ON DUPLICATE KEY UPDATE visits = visits + 1",
				$hour,
				$dims,
				$d['utm_source'],
				$d['utm_medium'],
				$d['utm_campaign'],
				$d['click_key'],
				$d['ref_host'],
				$c
			)
		);
	}
}

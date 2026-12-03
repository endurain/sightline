<?php
/**
 * Consent mode (issue #33, register #21).
 *
 * Where the law requires consent before tracking (EU/UK and others), capture
 * must wait until the visitor agrees. The decision happens in the browser,
 * because pages are served from full-page caches and the server can't know
 * each visitor's choice. This class only passes settings to capture.js.
 *
 * Modes (option vantage_consent_mode):
 *   auto     (default) follow the WP Consent API when it's installed (most
 *            consent banners report through it: Complianz, CookieYes, ...);
 *            without it, capture runs as before
 *   require  never capture until consent is given, through the WP Consent API
 *            or the JavaScript signal (window.vantageConsent / vantage:consent)
 *   off      ignore consent signals (the site owner has decided none is needed)
 *
 * Before consent capture.js stores nothing in the browser and sends no
 * visitor id. If consent is withdrawn it deletes what it stored in the browser.
 * Data already on the server stays until retention or an erasure request
 * removes it.
 *
 * Without consent (option vantage_without_consent), nothing that needs it:
 *   full     (default) count the visit (Vantage_Entries: no id, no storage) and,
 *            on the page the visitor landed on, put that page's campaign in a
 *            hidden vt_ctx form field and the CRM fields, so a form submitted
 *            there is credited to it (one touch, no history)
 *   count    count the visit only
 *   none     nothing at all
 * Crediting a submission links a campaign to a person's email without consent,
 * so it rests on legitimate interest; the user guide says so.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Consent {

	const OPT_MODE     = 'vantage_consent_mode';
	const OPT_CATEGORY = 'vantage_consent_category';
	const MODES        = array( 'auto', 'require', 'off' );
	const CATEGORIES   = array( 'statistics', 'marketing' );
	const OPT_WITHOUT  = 'vantage_without_consent';
	const WITHOUT      = array( 'full', 'count', 'none' );

	public static function init() {
		// Tell the WP Consent API this plugin respects it (otherwise it lists
		// Vantage as non-compliant in Site Health).
		add_filter( 'wp_consent_api_registered_' . plugin_basename( VANTAGE_FILE ), '__return_true' );
		add_action( 'init', array( __CLASS__, 'register_cookies' ) );
	}

	/** @return string auto | require | off */
	public static function mode() {
		$m = get_option( self::OPT_MODE, 'auto' );
		return in_array( $m, self::MODES, true ) ? $m : 'auto';
	}

	/** @return string WP Consent API category Vantage waits for. */
	public static function category() {
		$c = get_option( self::OPT_CATEGORY, 'statistics' );
		return in_array( $c, self::CATEGORIES, true ) ? $c : 'statistics';
	}

	/** @return string full | count | none: what happens for visitors without consent. */
	public static function without() {
		$w = get_option( self::OPT_WITHOUT, 'full' );
		return in_array( $w, self::WITHOUT, true ) ? $w : 'full';
	}

	/** @return bool Is the WP Consent API plugin active? */
	public static function api_active() {
		return function_exists( 'wp_has_consent' );
	}

	/**
	 * Config for capture.js. Same for every visitor (cache-safe).
	 *
	 * @return array
	 */
	public static function client_config() {
		return array(
			'mode'     => self::mode(),
			'category' => self::category(),
			'without'  => self::without(),
			// The WP Consent API's script prints after capture.js; this tells
			// capture.js to wait for the page's scripts before deciding. Not a
			// script dependency on purpose: if any plugin deregistered that
			// script, WordPress would silently drop capture.js with it.
			'api'      => self::api_active(),
		);
	}

	/**
	 * Describe Vantage's cookies to consent banners that list them.
	 */
	public static function register_cookies() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		$cat = self::category();
		wp_add_cookie_info( 'vt_anon', 'Vantage', $cat, '1 year', 'Random visitor id that links visits and form submissions for marketing attribution.', 'Pseudonymous id' );
		wp_add_cookie_info( 'vt_touches', 'Vantage', $cat, '1 year', 'Campaigns and referring sites for this visitor (localStorage; a cookie only when storage is blocked).' );
		wp_add_cookie_info( 'vt_sent', 'Vantage', $cat, '1 year', 'How many campaign visits have been sent to the site (localStorage).' );
		wp_add_cookie_info( 'vt_optout', 'Vantage', 'functional', '1 year', 'Marks site staff so their visits are not counted (localStorage).' );
	}
}

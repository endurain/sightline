<?php
/**
 * Front-end enqueue of the capture script.
 *
 * The JS itself has no WordPress coupling. All WordPress-specific values
 * (endpoint URL) are passed in as window.VantageConfig via
 * wp_localize_script, so the same capture.js lifts into the headless/hosted
 * world unchanged.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Capture {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'exclude_from_optimizers' ), 10, 2 );
		add_filter( 'wp_inline_script_attributes', array( __CLASS__, 'exclude_inline_from_optimizers' ) );
	}

	/**
	 * Logged-in staff are not visitors: their clicks and test submissions would
	 * skew the reports. Default: anyone who can edit posts. Customers and
	 * subscribers are still tracked.
	 *
	 * @return bool
	 */
	public static function exclude_current_user() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user = wp_get_current_user();
		/**
		 * Filter whether this logged-in user is excluded from capture.
		 *
		 * @param bool    $exclude Default: user can edit_posts.
		 * @param WP_User $user    Current user.
		 */
		return (bool) apply_filters( 'vantage_exclude_user', user_can( $user, 'edit_posts' ), $user );
	}

	public static function enqueue() {
		if ( self::exclude_current_user() ) {
			// No capture, and mark this browser so later logged-out visits by the
			// same person are skipped too (capture.js checks the marker). Static
			// text, and logged-in pages aren't served from page caches.
			wp_register_script( 'vantage-optout', false, array(), VANTAGE_VERSION, true );
			wp_enqueue_script( 'vantage-optout' );
			wp_add_inline_script( 'vantage-optout', "try{localStorage.setItem('vt_optout','1')}catch(e){document.cookie='vt_optout=1; path=/; max-age=31536000; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'')}" );
			return;
		}

		wp_enqueue_script(
			'vantage-capture',
			VANTAGE_URL . 'assets/js/capture.js',
			array(),
			VANTAGE_VERSION,
			true
		);

		// Config injected as window.VantageConfig. No nonce: the page may be
		// served from a full-page cache, so nothing per-visitor goes in here.
		// endpoint is used by
		// the Phase 2 transport; harmless to expose now.
		wp_localize_script(
			'vantage-capture',
			'VantageConfig',
			/**
			 * Filter the capture config (window.VantageConfig).
			 *
			 * @param array $config Config passed to capture.js.
			 */
			apply_filters(
				'vantage_capture_config',
				array(
					'endpoint'             => esc_url_raw( rest_url( 'vantage/v1/collect' ) ),
					// Cookieless visit counter (counts visitors without consent too).
					'hitEndpoint'          => esc_url_raw( rest_url( 'vantage/v1/hit' ) ),
					'debug'                => (bool) ( defined( 'WP_DEBUG' ) && WP_DEBUG ),
					'iframe'               => Vantage_Iframe::client_config(),
					// Form field / URL parameter names to fill, and with what.
					'fields'               => Vantage_Fields::client_config(),
					/**
					 * Filter extra referrer hosts that are steps inside a visit
					 * (checkout, booking, sign-in), added to capture.js's
					 * built-in list (PayPal, Stripe, Google/Apple/Microsoft sign-in).
					 * Subdomains match. Example: array( 'calendly.com', 'myshopify.com' ).
					 *
					 * @param string[] $hosts Hostnames.
					 */
					// Query parameters capture.js drops from URLs before storing (#32).
					'piiParams'            => Vantage_Privacy::pii_params(),
					// Wait for consent before capturing (#33).
					'consent'              => Vantage_Consent::client_config(),
					'extraIgnoreReferrers' => array_values( array_filter( array_map( 'strval', (array) apply_filters( 'vantage_ignore_referrers', array() ) ) ) ),
				)
			)
		);

		// Iframe form attribution (Phase 3 pass 2): only when the toggle is on.
		if ( Vantage_Iframe::enabled() ) {
			wp_enqueue_script(
				'vantage-iframe-attribution',
				VANTAGE_URL . 'assets/js/iframe-attribution.js',
				array( 'vantage-capture' ),
				VANTAGE_VERSION,
				true
			);
		}
	}

	/**
	 * Attributes that tell page optimizers to leave capture alone (risk #1).
	 * "Delay JavaScript until interaction" (WP Rocket, LiteSpeed, Perfmatters)
	 * would otherwise skip every visitor who leaves without scrolling or
	 * clicking: exactly the non-converters the traffic view is about.
	 *   nowprocket: WP Rocket   data-no-optimize / data-no-defer: LiteSpeed
	 *   data-cfasync="false": Cloudflare Rocket Loader   data-noptimize: Autoptimize
	 *
	 * @return string
	 */
	public static function optimizer_attributes() {
		return 'nowprocket data-no-optimize="1" data-no-defer="1" data-noptimize="1" data-cfasync="false"';
	}

	/**
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function exclude_from_optimizers( $tag, $handle ) {
		if ( in_array( $handle, array( 'vantage-capture', 'vantage-iframe-attribution' ), true ) && false === strpos( $tag, 'nowprocket' ) ) {
			$tag = preg_replace( '/<script\b/', '<script ' . self::optimizer_attributes(), $tag, 1 );
		}
		return $tag;
	}

	/**
	 * Same for the inline window.VantageConfig block.
	 *
	 * @param array $attributes Inline script attributes.
	 * @return array
	 */
	public static function exclude_inline_from_optimizers( $attributes ) {
		if ( isset( $attributes['id'] ) && 0 === strpos( (string) $attributes['id'], 'vantage-' ) ) {
			$attributes['nowprocket']       = true;
			$attributes['data-no-optimize'] = '1';
			$attributes['data-no-defer']    = '1';
			$attributes['data-noptimize']   = '1';
			$attributes['data-cfasync']     = 'false';
		}
		return $attributes;
	}
}

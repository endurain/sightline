<?php
/**
 * Which form fields and iframe URL parameters Vantage fills, and with what.
 *
 * Vantage adapts to the customer's names; it never asks them to rename. A
 * field gets a value when its name is one of:
 *
 *   1. the customer's own names, mapped in Settings > Form fields
 *      (e.g. first touch source -> Original_Source)
 *   2. the standard names, unless switched off: utm_source ... utm_content
 *      with the LAST touch (what those names mean in GA4, HubSpot and plain
 *      URL-reading scripts, so an existing field keeps its meaning), and click
 *      ids (gclid, fbclid, ...) with the latest one seen
 *   3. Vantage's own names (vt_first_utm_source, ...), always
 *
 * A customer name overrides a built-in one. Nothing is ever overwritten: the
 * browser fills only empty fields and adds only URL parameters that aren't
 * there yet (capture.js, iframe-attribution.js).
 *
 * Iframe URLs have length limits, so they get only: Vantage's first/last
 * source, medium and campaign, the standard utm_source / utm_medium /
 * utm_campaign, and the customer's names.
 *
 * Same config for every visitor (page-cache safe).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Fields {

	const OPT_MAP      = 'vantage_field_map';
	const OPT_STANDARD = 'vantage_fields_standard';

	/** Limits: names per value, names in all. */
	const MAX_PER_VALUE = 10;
	const MAX_NAMES     = 60;

	/**
	 * Values Vantage can fill, in settings order: key => label.
	 *
	 * @return array
	 */
	public static function values() {
		$v = array();
		foreach ( array( 'first' => 'First touch', 'last' => 'Last touch' ) as $t => $tl ) {
			foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $p ) {
				$v[ $t . '_utm_' . $p ] = $tl . ' ' . $p;
			}
			$v[ 'first' === $t ? 'first_landing' : 'last_referrer' ] = 'first' === $t ? 'First touch landing page' : 'Last touch referrer';
		}
		$v['touch_count'] = 'Number of touches';
		foreach ( Vantage_Entries::CLICK_KEYS as $k ) {
			$v[ 'click_' . $k ] = 'Click id ' . $k . ' (latest)';
		}
		return $v;
	}

	/**
	 * Vantage's own names: name => value key.
	 *
	 * @return array
	 */
	public static function own_names() {
		$n = array();
		foreach ( array( 'first', 'last' ) as $t ) {
			foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $p ) {
				$n[ 'vt_' . $t . '_utm_' . $p ] = $t . '_utm_' . $p;
			}
		}
		$n['vt_first_landing'] = 'first_landing';
		$n['vt_last_referrer'] = 'last_referrer';
		$n['vt_touch_count']   = 'touch_count';
		return $n;
	}

	/**
	 * Standard names: name => value key.
	 *
	 * @return array
	 */
	public static function standard_names() {
		$n = array();
		foreach ( array( 'source', 'medium', 'campaign', 'term', 'content' ) as $p ) {
			$n[ 'utm_' . $p ] = 'last_utm_' . $p;
		}
		foreach ( Vantage_Entries::CLICK_KEYS as $k ) {
			$n[ $k ] = 'click_' . $k;
		}
		return $n;
	}

	public static function standard_on() {
		return (bool) get_option( self::OPT_STANDARD, 1 );
	}

	/**
	 * The customer's mapping: value key => names.
	 *
	 * @return array
	 */
	public static function custom() {
		$m = get_option( self::OPT_MAP, array() );
		return is_array( $m ) ? $m : array();
	}

	/**
	 * A valid field / parameter name: letters, digits, _ and -, starting with
	 * a letter or _, up to 100 characters. Also safe in a CSS selector.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function valid_name( $name ) {
		return is_string( $name ) && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_\-]{0,99}$/', $name );
	}

	/**
	 * Names Vantage uses for itself (the visitor id, the no-consent campaign
	 * field) or reserves (vt_*): never mapped by a customer.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function reserved( $name ) {
		return 0 === stripos( $name, 'vt_' );
	}

	/**
	 * Clean a posted mapping.
	 *
	 * @param array $raw value key => comma- or newline-separated names.
	 * @return array { map: value key => names, rejected: string[] with reasons }
	 */
	public static function sanitize_map( $raw ) {
		$values   = self::values();
		$map      = array();
		$seen     = array();
		$rejected = array();
		$total    = 0;
		foreach ( (array) $raw as $key => $text ) {
			if ( ! isset( $values[ $key ] ) || ! is_string( $text ) ) {
				continue;
			}
			// Commas or new lines only: a name typed with a space ("Lead Source")
			// is refused, not split into two names that would fill other fields.
			foreach ( preg_split( '/[,\r\n]+/', $text ) as $name ) {
				$name = trim( $name );
				if ( '' === $name ) {
					continue;
				}
				if ( ! self::valid_name( $name ) ) {
					$rejected[] = $name . ' (letters, digits, _ and - only, starting with a letter)';
				} elseif ( self::reserved( $name ) ) {
					$rejected[] = $name . ' (vt_ names are Vantage\'s own)';
				} elseif ( isset( $seen[ strtolower( $name ) ] ) ) {
					$rejected[] = $name . ' (already used for ' . $values[ $seen[ strtolower( $name ) ] ] . ')';
				} elseif ( ( isset( $map[ $key ] ) && count( $map[ $key ] ) >= self::MAX_PER_VALUE ) || $total >= self::MAX_NAMES ) {
					$rejected[] = $name . ' (too many names)';
				} else {
					$map[ $key ][]               = $name;
					$seen[ strtolower( $name ) ] = $key;
					$total++;
				}
			}
		}
		return array( 'map' => $map, 'rejected' => $rejected );
	}

	/**
	 * Every name filled, with its value: name => value key. Customer names
	 * win over built-in ones.
	 *
	 * @return array
	 */
	public static function names() {
		$n = self::own_names();
		if ( self::standard_on() ) {
			$n = self::standard_names() + $n;
		}
		$values = self::values();
		foreach ( self::custom() as $key => $list ) {
			if ( ! isset( $values[ $key ] ) ) {
				continue;
			}
			foreach ( (array) $list as $name ) {
				if ( self::valid_name( $name ) && ! self::reserved( $name ) ) {
					$n[ $name ] = $key;
				}
			}
		}
		return $n;
	}

	/**
	 * Parameters added to iframe form URLs, in order.
	 *
	 * @return string[]
	 */
	public static function iframe_params() {
		$p = array();
		foreach ( array( 'first', 'last' ) as $t ) {
			foreach ( array( 'source', 'medium', 'campaign' ) as $part ) {
				$p[] = 'vt_' . $t . '_utm_' . $part;
			}
		}
		if ( self::standard_on() ) {
			array_push( $p, 'utm_source', 'utm_medium', 'utm_campaign' );
		}
		foreach ( self::custom() as $list ) {
			foreach ( (array) $list as $name ) {
				if ( self::valid_name( $name ) && ! self::reserved( $name ) && ! in_array( $name, $p, true ) ) {
					$p[] = $name;
				}
			}
		}
		return $p;
	}

	/**
	 * Config handed to the browser (window.VantageConfig.fields).
	 *
	 * @return array
	 */
	public static function client_config() {
		return array( 'names' => self::names() );
	}
}

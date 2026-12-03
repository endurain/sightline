<?php
/**
 * Pepper management and email hashing.
 *
 * The pepper is a secret added to an email before hashing, so the stored
 * identifier cannot be reversed by brute force. Raw emails are NEVER stored.
 *
 * Storage priority:
 *   1. VANTAGE_PEPPER constant (wp-config) if the host allows editing it.
 *      Strongest isolation: the secret is not in the database.
 *   2. Otherwise an autoload=no option. Works on locked-down managed hosts
 *      (WP Engine, etc.) that forbid wp-config edits. The honest trade-off is
 *      that the pepper then lives in the same database as the hashes; the
 *      hosted version (Phase 7) removes this by hashing server-side.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Pepper {

	const OPTION       = 'vantage_pepper';
	const CHECK_OPTION = 'vantage_pepper_check';

	/**
	 * Get the active pepper, generating and storing one on first use.
	 *
	 * @return string
	 */
	public static function get() {
		if ( defined( 'VANTAGE_PEPPER' ) && VANTAGE_PEPPER ) {
			$pepper = (string) VANTAGE_PEPPER;
		} else {
			$pepper = get_option( self::OPTION );
			if ( ! $pepper ) {
				$pepper = self::generate();
				// autoload = 'no' keeps it out of the big autoloaded options blob.
				add_option( self::OPTION, $pepper, '', 'no' );
			}
		}
		// Remember which pepper made the stored hashes (first use only), so a
		// later change can be detected. See check(). On a site upgrading from
		// before 0.10.0 the database copy made the existing hashes, even if
		// wp-config now defines a different one.
		if ( false === get_option( self::CHECK_OPTION ) ) {
			$made = get_option( self::OPTION );
			add_option( self::CHECK_OPTION, self::fingerprint( $made ? $made : $pepper ), '', 'yes' );
		}
		return $pepper;
	}

	/**
	 * Ensure a pepper exists (called on activation).
	 */
	public static function ensure() {
		self::get();
	}

	/**
	 * Where the pepper currently lives: 'constant', 'database', or 'missing'.
	 *
	 * @return string
	 */
	public static function status() {
		if ( defined( 'VANTAGE_PEPPER' ) && VANTAGE_PEPPER ) {
			return 'constant';
		}
		return get_option( self::OPTION ) ? 'database' : 'missing';
	}

	/**
	 * Generate a cryptographically strong pepper.
	 *
	 * @return string 64 hex chars.
	 */
	public static function generate() {
		if ( function_exists( 'random_bytes' ) ) {
			try {
				return bin2hex( random_bytes( 32 ) );
			} catch ( \Exception $e ) {
				// Fall through to the WP fallback below.
			}
		}
		return wp_generate_password( 64, true, true );
	}

	/**
	 * Hash an email into a stable identifier. The raw email is normalized,
	 * hashed, and must then be discarded by the caller. Never stored.
	 *
	 * @param string      $email  Raw email address.
	 * @param string|null $pepper Pepper to use; default the active one.
	 * @return string|null  64-char hex identifier, or null if email is empty.
	 */
	public static function hash_email( $email, $pepper = null ) {
		$normalized = strtolower( trim( (string) $email ) );
		if ( '' === $normalized ) {
			return null;
		}
		return hash_hmac( 'sha256', $normalized, null === $pepper ? self::get() : (string) $pepper );
	}

	/* ---- Moving the pepper to wp-config (#31) and detecting a change ---- */

	/**
	 * A short one-way fingerprint of a pepper. Reveals nothing usable about
	 * the pepper; only tells two peppers apart.
	 *
	 * @param string $pepper Pepper.
	 * @return string 16 hex chars.
	 */
	public static function fingerprint( $pepper ) {
		return substr( hash_hmac( 'sha256', 'vantage-pepper-check', (string) $pepper ), 0, 16 );
	}

	/** @return string|null The database copy, if any. */
	public static function stored() {
		$p = get_option( self::OPTION );
		return $p ? (string) $p : null;
	}

	/**
	 * Every pepper that may have made stored hashes: the active one, plus the
	 * database copy when wp-config defines a different one. Erasure checks all.
	 *
	 * @return string[]
	 */
	public static function candidates() {
		$list = array( self::get() );
		$db   = self::stored();
		if ( $db && ! hash_equals( $list[0], $db ) ) {
			$list[] = $db;
		}
		return $list;
	}

	/**
	 * State for the settings page.
	 *
	 *   database   only in the database (works; wp-config recommended)
	 *   constant   only in wp-config (recommended setup)
	 *   both       in wp-config, same value still in the database (copy can go)
	 *   mismatch   wp-config and the database differ: new hashes don't match old
	 *   changed    the pepper differs from the one that made the stored hashes,
	 *              and that one is no longer on this site
	 *
	 * @return string
	 */
	public static function check() {
		$const  = ( defined( 'VANTAGE_PEPPER' ) && VANTAGE_PEPPER ) ? (string) VANTAGE_PEPPER : null;
		$db     = self::stored();
		$active = self::get();
		$fp     = get_option( self::CHECK_OPTION );
		if ( $const && $db && ! hash_equals( $const, $db ) ) {
			return 'mismatch';
		}
		if ( $fp && ! hash_equals( (string) $fp, self::fingerprint( $active ) ) ) {
			return 'changed';
		}
		if ( $const ) {
			return $db ? 'both' : 'constant';
		}
		return 'database';
	}

	/**
	 * Delete the database copy once wp-config holds the same value.
	 *
	 * @return bool
	 */
	public static function drop_db_copy() {
		if ( 'both' !== self::check() ) {
			return false;
		}
		return delete_option( self::OPTION );
	}

	/**
	 * Accept the current pepper after a change that can't be undone (the old
	 * one is lost). Hashes made before can no longer be matched to an email.
	 */
	public static function accept_current() {
		update_option( self::CHECK_OPTION, self::fingerprint( self::get() ), true );
	}
}

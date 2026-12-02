<?php
/**
 * Keeps personal data out of stored URLs and campaign values (issue #32,
 * register #20).
 *
 * People put emails and names in URLs: email platforms add the subscriber's
 * address or a per-contact token to links, forms redirect to ?email=..., shops
 * put order keys in thank-you URLs. Vantage's promise is "no personal data
 * stored", so before anything is stored:
 *   - landing / page URLs: the #fragment is dropped, and so is every query
 *     parameter that names a person, carries a secret, or has an email in it;
 *     an email in the path becomes [email]
 *   - referrers: only scheme, host and path are kept (reports use the host)
 *   - UTM values and click ids: an email inside becomes [email]
 *
 * capture.js applies the same rules in the browser (list passed in its config),
 * so browser storage and CRM fields are clean too; the server is authoritative.
 *
 * Not caught: names or phone numbers inside free text, or under parameter
 * names not on the list (filter vantage_pii_params to add site-specific ones).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Privacy {

	/** An email address anywhere in a string. */
	const EMAIL_RE = '/[A-Z0-9._%+\-]+@[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)*\.[A-Z]{2,}/i';

	const CURSOR_OPTION = 'vantage_pii_scrub';
	const CRON_HOOK     = 'vantage_pii_scrub';
	const BATCH         = 500;

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'scrub_batch' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_scrub' ) );
	}

	/**
	 * Query parameter names (lower-case) that are always dropped.
	 *
	 * @return string[]
	 */
	public static function pii_params() {
		$p = array(
			// A person.
			'email', 'e', 'em', 'mail', 'email_address', 'emailaddress', 'user_email', 'useremail',
			'name', 'fname', 'lname', 'first_name', 'firstname', 'last_name', 'lastname', 'full_name', 'fullname',
			'phone', 'tel', 'telephone', 'mobile', 'cell', 'phone_number',
			'address', 'address1', 'address2', 'street', 'zip', 'zipcode', 'postcode', 'postal_code',
			'dob', 'birthday', 'birthdate', 'ssn',
			'user', 'username', 'login', 'user_login', 'userid', 'user_id',
			// Email-platform per-contact tokens (each identifies one subscriber).
			'mc_eid', '_hsenc', '_hsmi', '_kx', 'mkt_tok', 'vgo_ee', 'ml_subscriber', 'ml_subscriber_hash', 'sib_id', 'ck_subscriber_id',
			// Secrets.
			'password', 'pass', 'pwd', 'passwd', 'token', 'access_token', 'id_token', 'refresh_token',
			'auth', 'key', 'api_key', 'apikey', 'secret', 'code', 'session', 'sid', 'sessionid', 'otp',
		);
		/**
		 * Filter the query parameters stripped from stored URLs.
		 *
		 * @param string[] $p Lower-case parameter names.
		 */
		return array_values( array_unique( array_map( 'strtolower', (array) apply_filters( 'vantage_pii_params', $p ) ) ) );
	}

	/**
	 * Replace any email inside a value with [email].
	 *
	 * @param string|null $v Value.
	 * @return string|null
	 */
	public static function clean_value( $v ) {
		if ( null === $v || '' === $v ) {
			return $v;
		}
		return preg_replace( self::EMAIL_RE, '[email]', (string) $v );
	}

	/**
	 * @param string $v Raw (possibly encoded) URL component.
	 * @return bool
	 */
	private static function has_email( $v ) {
		return (bool) preg_match( self::EMAIL_RE, rawurldecode( str_replace( '+', ' ', $v ) ) );
	}

	/**
	 * Clean a URL for storage.
	 *
	 * @param string|null $url        URL.
	 * @param bool        $keep_query False drops the whole query (referrers).
	 * @return string|null
	 */
	public static function clean_url( $url, $keep_query = true ) {
		if ( null === $url || '' === $url ) {
			return $url;
		}
		$url = (string) $url;

		// Fragment: never needed for attribution, and where OAuth tokens live.
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}

		$query = '';
		$q     = strpos( $url, '?' );
		if ( false !== $q ) {
			$query = substr( $url, $q + 1 );
			$url   = substr( $url, 0, $q );
		}

		// Path: an email in any segment (e.g. /unsubscribe/jane@x.com).
		$url = preg_replace_callback(
			'~(?<=/)[^/]+~',
			function ( $m ) {
				return self::has_email( $m[0] ) ? '[email]' : $m[0];
			},
			$url
		);

		if ( ! $keep_query || '' === $query ) {
			return $url;
		}

		$drop = self::pii_params();
		$keep = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$eq  = strpos( $pair, '=' );
			$key = strtolower( rawurldecode( str_replace( '+', ' ', false === $eq ? $pair : substr( $pair, 0, $eq ) ) ) );
			$val = false === $eq ? '' : substr( $pair, $eq + 1 );
			if ( in_array( $key, $drop, true ) || self::has_email( $key ) || self::has_email( $val ) ) {
				continue;
			}
			$keep[] = $pair;
		}
		return $keep ? $url . '?' . implode( '&', $keep ) : $url;
	}

	/* ---- One-time scrub of rows stored before 0.8.4 ---- */

	/** Start the background scrub once (and resume it if it stalled). */
	public static function maybe_schedule_scrub() {
		$state = get_option( self::CURSOR_OPTION );
		if ( is_array( $state ) && ! empty( $state['done'] ) ) {
			return;
		}
		if ( ! is_array( $state ) ) {
			update_option( self::CURSOR_OPTION, array( 'touches' => 0, 'conversions' => 0, 'done' => false ), false );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK );
		}
	}

	/**
	 * Clean the next batch of stored rows; reschedules itself until done.
	 *
	 * @return array State after this batch.
	 */
	public static function scrub_batch() {
		global $wpdb;
		$state = get_option( self::CURSOR_OPTION );
		if ( ! is_array( $state ) ) {
			$state = array( 'touches' => 0, 'conversions' => 0, 'done' => false );
		}
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		$t    = Vantage_Schema::table( 'touches' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, utm_source, utm_medium, utm_campaign, utm_term, utm_content, click_ids, referrer, landing_url FROM `$t` WHERE id > %d ORDER BY id LIMIT %d", (int) $state['touches'], self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $rows as $r ) {
			$new = array(
				'utm_source'   => self::clean_value( $r['utm_source'] ),
				'utm_medium'   => self::clean_value( $r['utm_medium'] ),
				'utm_campaign' => self::clean_value( $r['utm_campaign'] ),
				'utm_term'     => self::clean_value( $r['utm_term'] ),
				'utm_content'  => self::clean_value( $r['utm_content'] ),
				'click_ids'    => self::clean_value( $r['click_ids'] ),
				'referrer'     => self::clean_url( $r['referrer'], false ),
				'landing_url'  => self::clean_url( $r['landing_url'] ),
			);
			$changed = array();
			foreach ( $new as $k => $v ) {
				if ( $v !== $r[ $k ] ) {
					$changed[ $k ] = $v;
				}
			}
			if ( $changed ) {
				$wpdb->update( $t, $changed, array( 'id' => (int) $r['id'] ) );
			}
			$state['touches'] = (int) $r['id'];
		}
		$touches_done = count( $rows ) < self::BATCH;

		$c     = Vantage_Schema::table( 'conversions' );
		$crows = $wpdb->get_results( $wpdb->prepare( "SELECT id, page_url FROM `$c` WHERE id > %d ORDER BY id LIMIT %d", (int) $state['conversions'], self::BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		foreach ( $crows as $r ) {
			$clean = self::clean_url( $r['page_url'] );
			if ( $clean !== $r['page_url'] ) {
				$wpdb->update( $c, array( 'page_url' => $clean ), array( 'id' => (int) $r['id'] ) );
			}
			$state['conversions'] = (int) $r['id'];
		}
		$state['done'] = $touches_done && count( $crows ) < self::BATCH;

		update_option( self::CURSOR_OPTION, $state, false );
		if ( ! $state['done'] ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		}
		return $state;
	}
}

<?php
/**
 * Sink interface.
 *
 * A "sink" is where captured touches go. v1's default sink is the local
 * WordPress database. The hosted version (Phase 7) swaps in a sink that POSTs
 * to a central API, with zero change to the capture/ingestion code. The REST
 * controller only ever talks to a sink, never to the database directly.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Vantage_Sink {

	/**
	 * Persist a batch of touches for one anonymous visitor.
	 *
	 * @param string $anon_id Opaque first-party visitor id.
	 * @param array  $touches Array of sanitized touch arrays.
	 * @return array { visitor_id:int, inserted:int, new?:bool } "new": the visitor was created by this call (optional; if missing, the daily cap is counted as for a known visitor)
	 */
	public function record( $anon_id, array $touches );

	/**
	 * Persist a conversion and attach the hashed identity to the visitor.
	 * The raw email is NEVER passed here; only its hash (or null).
	 *
	 * @param string      $anon_id      Opaque first-party visitor id.
	 * @param string|null $hashed_email HMAC of the email, or null if none found.
	 * @param array       $conversion   { form_id, form_type, page_url, time }
	 * @return array { visitor_id:int, conversion_id:int }
	 */
	public function record_conversion( $anon_id, $hashed_email, array $conversion );
}

/**
 * Optional (0.11.0): a sink that can also take conversions from visitors
 * without consent. Separate from Vantage_Sink on purpose: adding a method to
 * that interface would be a fatal error for any custom sink written against it
 * (#58). Sinks without it simply don't receive these conversions.
 */
interface Vantage_Cookieless_Sink {

	/**
	 * Persist a conversion from a visitor without consent: no visitor id in
	 * the browser, only the page the form was on (one touch). The sink makes
	 * its own visitor record, marked cookieless.
	 *
	 * @param array       $touch        Sanitized touch (as from /collect).
	 * @param string|null $hashed_email HMAC of the email, or null.
	 * @param array       $conversion   { form_id, form_type, page_url, time }
	 * @return array { visitor_id:int, conversion_id:int }
	 */
	public function record_cookieless( array $touch, $hashed_email, array $conversion );
}

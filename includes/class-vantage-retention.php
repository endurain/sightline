<?php
/**
 * Data retention: delete visits and conversions older than a set window.
 *
 * Option vantage_retention_days: 0 (default) keeps everything. Otherwise a
 * daily job deletes touches and conversions older than the window, then
 * visitors with nothing left. Deletes run in batches so a large first purge
 * can't time out or lock the tables for long; if rows remain, the job runs
 * again a minute later.
 *
 * A conversion inside the window keeps its visitor, but that visitor's touches
 * from before the window are gone, so its path starts at the window's edge.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Retention {

	const OPTION    = 'vantage_retention_days';
	const CRON_HOOK = 'vantage_retention';
	const BATCH     = 5000;
	const MAX_LOOPS = 20; // 100k rows per table per run.

	/** Choices offered in Settings: days => label. 0 = keep everything. */
	const CHOICES = array(
		0    => 'Keep everything',
		90   => '3 months',
		180  => '6 months',
		395  => '13 months',
		730  => '2 years',
		1095 => '3 years',
	);

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
	}

	/** @return int Days to keep; 0 = forever. */
	public static function days() {
		$d = (int) get_option( self::OPTION, 0 );
		return $d > 0 ? $d : 0;
	}

	/**
	 * @param int $days Days (0 = forever). Values not offered are rejected.
	 * @return bool
	 */
	public static function set_days( $days ) {
		$days = (int) $days;
		if ( ! array_key_exists( $days, self::CHOICES ) ) {
			return false;
		}
		update_option( self::OPTION, $days, false );
		self::maybe_schedule();
		return true;
	}

	/** Daily while a window is set; unscheduled otherwise. */
	public static function maybe_schedule() {
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( self::days() && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		} elseif ( ! self::days() && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * GMT cutoff: rows before this are deleted.
	 *
	 * @param int $days Days.
	 * @return string MySQL datetime (GMT).
	 */
	public static function cutoff( $days ) {
		return gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
	}

	/**
	 * Delete everything older than the window.
	 *
	 * @param int|null $days Override (tests); default the saved setting.
	 * @return array { touches, conversions, visitors, entries, done }
	 */
	public static function run( $days = null ) {
		global $wpdb;
		$days = null === $days ? self::days() : (int) $days;
		$out  = array( 'touches' => 0, 'conversions' => 0, 'visitors' => 0, 'entries' => 0, 'done' => true );
		if ( $days <= 0 ) {
			return $out;
		}
		$cutoff = self::cutoff( $days );
		$t      = Vantage_Schema::table( 'touches' );
		$c      = Vantage_Schema::table( 'conversions' );
		$v      = Vantage_Schema::table( 'visitors' );
		$e      = Vantage_Schema::table( 'entries' );

		$out['touches']     = self::delete_loop( $wpdb->prepare( "DELETE FROM `$t` WHERE touch_time < %s LIMIT %d", $cutoff, self::BATCH ) ); // phpcs:ignore WordPress.DB
		$out['conversions'] = self::delete_loop( $wpdb->prepare( "DELETE FROM `$c` WHERE conversion_time < %s LIMIT %d", $cutoff, self::BATCH ) ); // phpcs:ignore WordPress.DB
		// Visitors with no touches and no conversions left. last_seen guards a
		// visitor created a moment ago whose first touch is still being written.
		$out['visitors'] = self::delete_loop(
			$wpdb->prepare(
				"DELETE FROM `$v` WHERE last_seen < %s
				 AND NOT EXISTS (SELECT 1 FROM `$t` WHERE `$t`.visitor_id = `$v`.id)
				 AND NOT EXISTS (SELECT 1 FROM `$c` WHERE `$c`.visitor_id = `$v`.id)
				 LIMIT %d", // phpcs:ignore WordPress.DB
				$cutoff,
				self::BATCH
			)
		);

		// Visit counts (no person in them, but the same window keeps reports consistent).
		$out['entries'] = self::delete_loop( $wpdb->prepare( "DELETE FROM `$e` WHERE hour < %s LIMIT %d", $cutoff, self::BATCH ) ); // phpcs:ignore WordPress.DB

		$cap         = self::BATCH * self::MAX_LOOPS;
		$out['done'] = ! ( $out['touches'] >= $cap || $out['conversions'] >= $cap || $out['visitors'] >= $cap || $out['entries'] >= $cap );
		if ( ! $out['done'] ) {
			// More to delete: run again shortly (WP ignores a duplicate within 10 min).
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
		update_option( 'vantage_retention_last', array( 'time' => gmdate( 'c' ), 'days' => $days ) + $out, false );
		return $out;
	}

	/**
	 * Run a LIMITed DELETE until it removes fewer than a batch.
	 *
	 * @param string $sql Prepared DELETE ... LIMIT BATCH.
	 * @return int Rows deleted.
	 */
	private static function delete_loop( $sql ) {
		global $wpdb;
		$total = 0;
		for ( $i = 0; $i < self::MAX_LOOPS; $i++ ) {
			$n = (int) $wpdb->query( $sql ); // phpcs:ignore WordPress.DB
			$total += $n;
			if ( $n < self::BATCH ) {
				break;
			}
		}
		return $total;
	}
}

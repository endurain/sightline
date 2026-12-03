<?php
/**
 * Removes everything Vantage created when the plugin is deleted (not when it
 * is deactivated). Called from uninstall.php; a class so tests can run it
 * against a throwaway table prefix.
 *
 * Removed: the three vt_ tables, every vantage_* option (settings, pepper, API
 * keys, logs), vt_* / vantage_* transients and scheduled jobs. Unless the
 * owner ticked "Keep data when the plugin is deleted" (vantage_keep_data):
 * then only scheduled jobs are cleared.
 *
 * Not removed: a VANTAGE_PEPPER line in wp-config.php (the owner added it and
 * must remove it), and the copy in visitors' browsers (expires on its own).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Uninstall {

	const KEEP_OPTION = 'vantage_keep_data';
	const CRON_HOOKS  = array( 'vantage_retention', 'vantage_pii_scrub' );

	/** Run for every site on a multisite network, or the one site. */
	public static function run() {
		if ( is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
				switch_to_blog( $id );
				self::run_site();
				restore_current_blog();
			}
		} else {
			self::run_site();
		}
	}

	/** Clean up the current site. */
	public static function run_site() {
		global $wpdb;
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		if ( get_option( self::KEEP_OPTION ) ) {
			return;
		}
		foreach ( array( 'touches', 'conversions', 'visitors', 'entries' ) as $short ) {
			$table = $wpdb->prefix . 'vt_' . $short;
			$wpdb->query( "DROP TABLE IF EXISTS `$table`" ); // phpcs:ignore WordPress.DB
		}
		$like = array(
			$wpdb->esc_like( 'vantage_' ) . '%',
			$wpdb->esc_like( '_transient_vt_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_vt_' ) . '%',
			$wpdb->esc_like( '_transient_vantage_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_vantage_' ) . '%',
		);
		foreach ( $like as $pattern ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ); // phpcs:ignore WordPress.DB
		}
		wp_cache_flush();
	}
}

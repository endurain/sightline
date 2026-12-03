<?php
/**
 * Activation / deactivation.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Activator {

	/**
	 * On activation: build the tables and make sure a pepper exists.
	 */
	public static function activate() {
		Vantage_Schema::install();
		Vantage_Pepper::ensure();
	}

	/**
	 * On deactivation: keep data and schema (teardown happens only on delete,
	 * see uninstall.php), but stop scheduled jobs. They are scheduled again on
	 * the first page load after reactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Vantage_Retention::CRON_HOOK );
		wp_clear_scheduled_hook( Vantage_Privacy::CRON_HOOK );
	}
}

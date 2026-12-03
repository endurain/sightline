<?php
/**
 * Runs when the plugin is deleted from Plugins > Installed Plugins.
 * See includes/class-vantage-uninstall.php for what is removed.
 *
 * @package Vantage
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-vantage-uninstall.php';
Vantage_Uninstall::run();

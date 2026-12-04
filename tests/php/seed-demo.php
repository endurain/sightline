<?php
/**
 * Seeds demo data (Settings > Seed demo data) when the site has none, for the
 * dashboard test on a fresh site (CI). Does nothing if visitors exist.
 *
 * Usage: php tests/php/seed-demo.php [visitors, default 2000]
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
global $wpdb;
$have = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Vantage_Schema::table( 'visitors' ) . '`' ); // phpcs:ignore WordPress.DB
if ( $have ) {
	echo "already has $have visitors, not seeding\n";
	exit( 0 );
}
$n = Vantage_Seeder::seed( isset( $argv[1] ) ? max( 1, (int) $argv[1] ) : 2000 );
echo "seeded $n visitors\n";

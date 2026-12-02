<?php
/**
 * Regenerates includes/data/crawler-patterns.php from crawler-user-agents.json
 * (https://github.com/monperrus/crawler-user-agents, MIT; also on npm as
 * "crawler-user-agents"). Afterwards run tests/php/bots-test.php: any new pattern
 * that matches a real browser goes into Vantage_Bots::LIST_EXCLUDE.
 *
 * Usage: php tools/generate-crawler-patterns.php <crawler-user-agents.json> <version>
 *
 * @package Vantage
 */

if ( 'cli' !== PHP_SAPI || $argc < 3 ) {
	fwrite( STDERR, "Usage: php tools/generate-crawler-patterns.php <crawler-user-agents.json> <version>\n" );
	exit( 2 );
}
$data = json_decode( (string) file_get_contents( $argv[1] ), true );
if ( ! is_array( $data ) ) {
	fwrite( STDERR, "Not a JSON list.\n" );
	exit( 1 );
}
$lines = array();
foreach ( $data as $entry ) {
	if ( isset( $entry['pattern'] ) && is_string( $entry['pattern'] ) && '' !== $entry['pattern'] ) {
		$lines[] = "\t'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $entry['pattern'] ) . "',";
	}
}
$version = preg_replace( '/[^0-9A-Za-z.\-]/', '', $argv[2] );
$out     = "<?php\n/**\n * Crawler user-agent patterns (regular expressions), generated from\n * crawler-user-agents {$version} by Martin Monperrus, MIT License\n * (https://github.com/monperrus/crawler-user-agents). See crawler-patterns-LICENSE.\n * Regenerate: see docs/DEV_NOTES.md (\"Bot list\"). Do not edit by hand.\n *\n * @package Vantage\n */\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn array(\n" . implode( "\n", $lines ) . "\n);\n";
file_put_contents( dirname( __DIR__ ) . '/includes/data/crawler-patterns.php', $out );
echo count( $lines ), " patterns written\n";

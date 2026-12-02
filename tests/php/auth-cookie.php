<?php
/**
 * Prints a short-lived (10 minute) front-end login cookie for the first
 * administrator, as JSON {name, value}, so browser tests can load pages as staff.
 * Dev sites only: the cookie logs the browser in.
 *
 * Usage: php tests/php/auth-cookie.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
if ( ! $admins ) {
	exit( 1 );
}
echo wp_json_encode(
	array(
		'name'  => LOGGED_IN_COOKIE,
		'value' => wp_generate_auth_cookie( $admins[0]->ID, time() + 600, 'logged_in' ),
	)
), "\n";

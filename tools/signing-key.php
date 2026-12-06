<?php
/**
 * Makes the release signing key (Ed25519). Run once, by the owner, on their
 * own machine. Never in CI, never on GitHub.
 *
 *   php tools/signing-key.php <secret-key-file>
 *
 * Writes the secret key to <secret-key-file> (readable by you only; refuses to
 * overwrite) and prints the public key. The public key goes in
 * Vantage_Updater::$public_keys. Keep the secret file out of every repo and
 * back it up (a password manager is a good place). Whoever has it can sign
 * updates that every site with Vantage will install.
 *
 * @package Vantage
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
$file = isset( $argv[1] ) ? $argv[1] : '';
if ( '' === $file ) {
	fwrite( STDERR, "Usage: php tools/signing-key.php <secret-key-file>\n" );
	exit( 2 );
}
if ( file_exists( $file ) ) {
	fwrite( STDERR, "$file already exists; not overwriting it.\n" );
	exit( 1 );
}
if ( preg_match( '#/wp-content/plugins/|/\.git/#', realpath( dirname( $file ) ) . '/' ) ) {
	fwrite( STDERR, "Put the secret key outside the plugin and any git repo.\n" );
	exit( 1 );
}
$pair   = sodium_crypto_sign_keypair();
$secret = base64_encode( sodium_crypto_sign_secretkey( $pair ) );
$public = base64_encode( sodium_crypto_sign_publickey( $pair ) );
$old    = umask( 077 );
$ok     = file_put_contents( $file, $secret . "\n", LOCK_EX );
umask( $old );
if ( false === $ok ) {
	fwrite( STDERR, "Could not write $file\n" );
	exit( 1 );
}
chmod( $file, 0600 );
echo "Secret key written to $file (keep it safe, never commit it).\n";
echo "Public key (goes in Vantage_Updater::\$public_keys):\n$public\n";

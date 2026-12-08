<?php
/**
 * Signs a published release so sites will install it. Run by the owner, on
 * their own machine, after .github/workflows/release.yml has published vX.Y.Z.
 *
 *   php tools/sign-release.php vX.Y.Z <secret-key-file>
 *
 * Needs the GitHub CLI (gh), logged in with write access to the repo.
 *   1. downloads vantage-X.Y.Z.zip and its .sha256 from the release
 *   2. checks the zip matches the .sha256 and has vantage/vantage.php at X.Y.Z
 *   3. checks the key is one the plugin accepts (Vantage_Updater::$public_keys
 *      in the released zip itself)
 *   4. signs { plugin, version, sha256 } and uploads vantage-X.Y.Z.zip.sig
 *
 * Adding the .sig doesn't change the zip: the version still means the same zip.
 * Until the .sig is there, sites aren't offered the release.
 *
 * @package Vantage
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' ); // Lets us load the updater class for message() only.
define( 'HOUR_IN_SECONDS', 3600 );
require dirname( __DIR__ ) . '/includes/class-vantage-updater.php';

/** Print and stop. */
function vt_die( $msg ) {
	fwrite( STDERR, $msg . "\n" );
	exit( 1 );
}

/** Run a command, stop on failure. */
function vt_run( $cmd ) {
	exec( $cmd . ' 2>&1', $out, $code );
	if ( 0 !== $code ) {
		vt_die( "Failed: $cmd\n" . implode( "\n", $out ) );
	}
	return implode( "\n", $out );
}

$tag  = isset( $argv[1] ) ? $argv[1] : '';
$file = isset( $argv[2] ) ? $argv[2] : '';
if ( ! preg_match( '/^v(\d+\.\d+\.\d+)$/', $tag, $m ) || '' === $file ) {
	vt_die( 'Usage: php tools/sign-release.php vX.Y.Z <secret-key-file>' );
}
$version = $m[1];
$secret  = is_readable( $file ) ? base64_decode( trim( file_get_contents( $file ) ), true ) : false;
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	vt_die( "No valid secret key in $file" );
}
$public = base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) );

$repo = Vantage_Updater::REPO;
$zip  = "vantage-$version.zip";
$dir  = sys_get_temp_dir() . '/vantage-sign-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir, 0700 );
vt_run( 'gh release download ' . escapeshellarg( $tag ) . ' -R ' . escapeshellarg( $repo ) . ' -D ' . escapeshellarg( $dir ) . ' -p ' . escapeshellarg( $zip ) . ' -p ' . escapeshellarg( "$zip.sha256" ) );

$sha  = hash_file( 'sha256', "$dir/$zip" );
$want = strtok( trim( file_get_contents( "$dir/$zip.sha256" ) ), ' ' );
if ( ! hash_equals( $want, $sha ) ) {
	vt_die( "The zip doesn't match its .sha256 ($sha vs $want). Not signing." );
}
$main = vt_run( 'unzip -p ' . escapeshellarg( "$dir/$zip" ) . ' vantage/vantage.php' );
if ( ! preg_match( "/define\( 'VANTAGE_VERSION', '" . preg_quote( $version, '/' ) . "' \);/", $main ) ) {
	vt_die( "vantage/vantage.php in the zip isn't version $version. Not signing." );
}
$cls = vt_run( 'unzip -p ' . escapeshellarg( "$dir/$zip" ) . ' vantage/includes/class-vantage-updater.php' );
if ( false === strpos( $cls, "'" . $public . "'" ) ) {
	vt_die( "This key's public key ($public) isn't in the released plugin's Vantage_Updater::\$public_keys. Sites would refuse it. Not signing." );
}

$manifest = array(
	'plugin'    => 'vantage',
	'version'   => $version,
	'sha256'    => $sha,
	'signature' => base64_encode( sodium_crypto_sign_detached( Vantage_Updater::message( $version, $sha ), $secret ) ),
);
file_put_contents( "$dir/$zip.sig", json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
vt_run( 'gh release upload ' . escapeshellarg( $tag ) . ' -R ' . escapeshellarg( $repo ) . ' ' . escapeshellarg( "$dir/$zip.sig" ) );
array_map( 'unlink', glob( "$dir/*" ) );
rmdir( $dir );
echo "Signed and uploaded $zip.sig (sha256 $sha). Sites will be offered $version at their next update check (within 12 hours).\n";

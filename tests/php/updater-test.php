<?php
/**
 * Signed updates from GitHub releases (Vantage_Updater, #71). All HTTP is
 * mocked (pre_http_request); nothing goes to GitHub or wordpress.org.
 *   - with no public key, nothing is offered and GitHub isn't even asked
 *   - a signed release shows up in WordPress's own update data (the real
 *     wp_update_plugins()), with the GitHub zip as the package
 *   - not offered: no .sig, another key's signature, a broken signature, a
 *     signature for another version, an asset hosted elsewhere, an older
 *     version (listed as no update, so the auto-update toggle works)
 *   - GitHub down: nothing offered, and it isn't asked again for an hour
 *   - requests send "Vantage/x.y.z" as user agent, not the site address
 *   - installing: the signed zip passes; a changed download, a package from
 *     anywhere else, or no signed release is refused; other plugins untouched
 *   - tools/signing-key.php: secret file readable by the owner only, never
 *     overwritten, never inside the plugin
 *
 * Usage: php tests/php/updater-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

$vt_keys = new ReflectionProperty( 'Vantage_Updater', 'public_keys' );
$vt_keys->setAccessible( true );
$vt_saved_keys = $vt_keys->getValue();
$vt_saved_tr   = get_site_transient( 'update_plugins' );

$pair  = sodium_crypto_sign_keypair();
$other = sodium_crypto_sign_keypair();
$base  = Vantage_Updater::basename();
$repo  = 'https://github.com/' . Vantage_Updater::REPO;
$api   = 'https://api.github.com/repos/' . Vantage_Updater::REPO . '/releases/latest';
$zip   = 'PK fake zip ' . bin2hex( random_bytes( 16 ) );

/** Signed manifest JSON. */
function vt_manifest( $version, $sha, $secret, $signed_version = null ) {
	$sv = null === $signed_version ? $version : $signed_version;
	return wp_json_encode( array(
		'plugin'    => 'vantage',
		'version'   => $version,
		'sha256'    => $sha,
		'signature' => base64_encode( sodium_crypto_sign_detached( Vantage_Updater::message( $sv, $sha ), $secret ) ),
	) );
}

// Mocked web: URL => array( code, body ). Records every request.
$vt_web  = array();
$vt_reqs = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$vt_web, &$vt_reqs ) {
	$vt_reqs[] = array( 'url' => $url, 'ua' => isset( $args['user-agent'] ) ? $args['user-agent'] : '' );
	if ( false !== strpos( $url, 'api.wordpress.org/plugins/update-check' ) ) {
		$r = array( 200, wp_json_encode( array( 'plugins' => array(), 'translations' => array(), 'no_update' => array() ) ) );
	} elseif ( isset( $vt_web[ $url ] ) ) {
		$r = $vt_web[ $url ];
	} else {
		$r = array( 404, 'not found' );
	}
	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		file_put_contents( $args['filename'], $r[1] );
	}
	return array( 'headers' => array(), 'body' => $r[1], 'response' => array( 'code' => $r[0], 'message' => '' ), 'cookies' => array(), 'filename' => isset( $args['filename'] ) ? $args['filename'] : null );
}, 10, 3 );

/** Publish a fake release: tag, zip asset, optional .sig. */
function vt_release( $version, $sig_body, $sig_url = null ) {
	global $vt_web, $repo, $api, $zip;
	$tag    = 'v' . $version;
	$dl     = $repo . '/releases/download/' . $tag . '/';
	$assets = array( array( 'name' => "vantage-$version.zip", 'browser_download_url' => $dl . "vantage-$version.zip" ) );
	$vt_web = array( $dl . "vantage-$version.zip" => array( 200, $zip ) );
	if ( null !== $sig_body ) {
		$u        = $sig_url ? $sig_url : $dl . "vantage-$version.zip.sig";
		$assets[] = array( 'name' => "vantage-$version.zip.sig", 'browser_download_url' => $u );
		$vt_web[ $u ] = array( 200, $sig_body );
	}
	$vt_web[ $api ] = array( 200, wp_json_encode( array( 'tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'assets' => $assets ) ) );
	delete_site_transient( Vantage_Updater::CACHE );
	return $dl . "vantage-$version.zip";
}

/** Run WordPress's real update check and return what it says about Vantage. */
function vt_wp_check() {
	global $base;
	delete_site_transient( 'update_plugins' );
	wp_clean_plugins_cache( false );
	wp_update_plugins();
	$t = get_site_transient( 'update_plugins' );
	return array(
		'response'  => isset( $t->response[ $base ] ) ? $t->response[ $base ] : null,
		'no_update' => isset( $t->no_update[ $base ] ) ? $t->no_update[ $base ] : null,
	);
}

$sha = hash( 'sha256', $zip );
try {
	$data = get_plugins();
	vt_check( 'plugin header has Update URI (wordpress.org will not update it)', isset( $data[ $base ]['UpdateURI'] ) && $repo === $data[ $base ]['UpdateURI'], $data[ $base ]['UpdateURI'] ?? '' );

	vt_check( 'shipped with at least one valid public key (else updates are silently off)', $vt_saved_keys && array_reduce( $vt_saved_keys, function ( $ok, $k ) { $b = base64_decode( $k, true ); return $ok && false !== $b && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $b ); }, true ), (string) count( $vt_saved_keys ) );

	/* No key: fail closed. */
	$vt_keys->setValue( null, array() );
	vt_release( '9.9.1', vt_manifest( '9.9.1', $sha, sodium_crypto_sign_secretkey( $pair ) ) );
	$vt_reqs = array();
	vt_check( 'no public key: nothing offered, GitHub not asked', null === Vantage_Updater::check() && ! array_filter( $vt_reqs, function ( $r ) { return false !== strpos( $r['url'], 'github' ); } ) );

	$vt_keys->setValue( null, array( base64_encode( sodium_crypto_sign_publickey( $pair ) ) ) );

	/* Signed release: offered through WordPress's own update check. */
	$pkg     = vt_release( '9.9.1', vt_manifest( '9.9.1', $sha, sodium_crypto_sign_secretkey( $pair ) ) );
	$vt_reqs = array();
	$w       = vt_wp_check();
	vt_check( 'signed release offered in WordPress update data', $w['response'] && '9.9.1' === $w['response']->new_version && $pkg === $w['response']->package, wp_json_encode( $w['response'] ) );
	$gh = array_values( array_filter( $vt_reqs, function ( $r ) { return false !== strpos( $r['url'], 'github' ); } ) );
	vt_check( 'GitHub asked with user agent "Vantage/' . VANTAGE_VERSION . '", no site address', $gh && array_reduce( $gh, function ( $ok, $r ) { return $ok && 'Vantage/' . VANTAGE_VERSION === $r['ua'] && false === strpos( $r['ua'], home_url() ); }, true ), wp_json_encode( wp_list_pluck( $gh, 'ua' ) ) );
	$vt_reqs = array();
	Vantage_Updater::check();
	vt_check( 'result cached: GitHub not asked again', ! $vt_reqs, (string) count( $vt_reqs ) );

	/* Install path. */
	$file = Vantage_Updater::pre_download( false, $pkg, null, array( 'plugin' => $base ) );
	vt_check( 'install: signed zip passes, file is the zip', is_string( $file ) && file_exists( $file ) && file_get_contents( $file ) === $zip, is_wp_error( $file ) ? $file->get_error_message() : '' );
	if ( is_string( $file ) ) {
		wp_delete_file( $file );
	}
	$vt_web[ $pkg ] = array( 200, $zip . 'tampered' );
	$tmp_before     = glob( get_temp_dir() . '*.tmp' );
	$bad            = Vantage_Updater::pre_download( false, $pkg, null, array( 'plugin' => $base ) );
	vt_check( 'install: changed download refused, temp file removed', is_wp_error( $bad ) && 'vantage_update_mismatch' === $bad->get_error_code() && glob( get_temp_dir() . '*.tmp' ) == $tmp_before, is_wp_error( $bad ) ? $bad->get_error_code() : gettype( $bad ) );
	$vt_web[ $pkg ] = array( 200, $zip );
	$wporg          = Vantage_Updater::pre_download( false, 'https://downloads.wordpress.org/plugin/vantage.9.9.1.zip', null, array( 'plugin' => $base ) );
	vt_check( 'install: package from anywhere else refused', is_wp_error( $wporg ) && 'vantage_update_unsigned' === $wporg->get_error_code() );
	vt_check( 'install: other plugins untouched', false === Vantage_Updater::pre_download( false, 'https://x.test/a.zip', null, array( 'plugin' => 'akismet/akismet.php' ) ) );
	vt_check( 'install: a reply from another filter is kept', 'other' === Vantage_Updater::pre_download( 'other', $pkg, null, array( 'plugin' => $base ) ) );

	/* Not offered. */
	$pk  = sodium_crypto_sign_secretkey( $pair );
	$ok2 = sodium_crypto_sign_secretkey( $other );
	$not = array(
		'no .sig'                       => function () { vt_release( '9.9.2', null ); },
		'signed by another key'         => function () use ( $sha, $ok2 ) { vt_release( '9.9.2', vt_manifest( '9.9.2', $sha, $ok2 ) ); },
		'signature for another version' => function () use ( $sha, $pk ) { vt_release( '9.9.2', vt_manifest( '9.9.2', $sha, $pk, '9.9.0' ) ); },
		'old signed release re-tagged as newer (downgrade)' => function () use ( $sha, $pk ) { vt_release( '9.9.2', vt_manifest( '9.9.0', $sha, $pk ) ); },
		'.sig hosted elsewhere'      => function () use ( $sha, $pk ) { vt_release( '9.9.2', vt_manifest( '9.9.2', $sha, $pk ), 'https://evil.test/vantage-9.9.2.zip.sig' ); },
	);
	foreach ( $not as $label => $publish ) {
		$publish();
		$w = vt_wp_check();
		vt_check( 'not offered: ' . $label, null === $w['response'], $w['response'] ? $w['response']->new_version : '' );
	}
	$m          = json_decode( vt_manifest( '9.9.2', $sha, sodium_crypto_sign_secretkey( $pair ) ), true );
	$s          = base64_decode( $m['signature'] );
	$s[5]       = chr( ord( $s[5] ) ^ 1 );
	$m['signature'] = base64_encode( $s );
	vt_release( '9.9.2', wp_json_encode( $m ) );
	$w = vt_wp_check();
	vt_check( 'not offered: one bit of the signature changed', null === $w['response'] );
	$pkg2 = vt_release( '9.9.2', vt_manifest( '9.9.2', $sha, sodium_crypto_sign_secretkey( $other ) ) );
	$x    = Vantage_Updater::pre_download( false, $pkg2, null, array( 'plugin' => $base ) );
	vt_check( 'install: release signed by another key refused', is_wp_error( $x ) && 'vantage_update_unsigned' === $x->get_error_code() );

	vt_release( '0.1.0', vt_manifest( '0.1.0', $sha, sodium_crypto_sign_secretkey( $pair ) ) );
	$w = vt_wp_check();
	vt_check( 'older signed release: listed as no update (auto-update toggle works)', null === $w['response'] && $w['no_update'] && '0.1.0' === $w['no_update']->new_version );

	/* GitHub down. */
	vt_release( '9.9.3', vt_manifest( '9.9.3', $sha, sodium_crypto_sign_secretkey( $pair ) ) );
	$vt_web[ $api ] = array( 500, 'oops' );
	vt_check( 'GitHub error: nothing offered', null === Vantage_Updater::check() );
	$vt_web[ $api ] = array( 200, '{}' );
	$vt_reqs        = array();
	vt_check( 'GitHub error: not asked again within the hour', null === Vantage_Updater::check() && ! $vt_reqs );
	$t = get_option( '_site_transient_timeout_' . Vantage_Updater::CACHE );
	vt_check( 'GitHub error: retried after an hour, not six', $t && $t - time() <= HOUR_IN_SECONDS + 5, (string) ( $t - time() ) );

	/* Key tool. */
	$php  = escapeshellarg( PHP_BINARY );
	$tool = escapeshellarg( dirname( __DIR__, 2 ) . '/tools/signing-key.php' );
	$kf   = get_temp_dir() . 'vt-key-' . bin2hex( random_bytes( 4 ) );
	exec( "$php $tool " . escapeshellarg( $kf ) . ' 2>&1', $out, $code );
	$pub = trim( end( $out ) );
	$sec = file_exists( $kf ) ? base64_decode( trim( file_get_contents( $kf ) ), true ) : '';
	vt_check( 'signing-key: secret file mode 600, printed key matches it', 0 === $code && '0600' === substr( sprintf( '%o', fileperms( $kf ) ), -4 ) && $sec && base64_encode( sodium_crypto_sign_publickey_from_secretkey( $sec ) ) === $pub, implode( ' | ', $out ) );
	vt_check( 'signing-key: secret not in the output', $sec && false === strpos( implode( "\n", $out ), base64_encode( $sec ) ) );
	$before = file_get_contents( $kf );
	exec( "$php $tool " . escapeshellarg( $kf ) . ' 2>&1', $o2, $c2 );
	vt_check( 'signing-key: refuses to overwrite', 0 !== $c2 && file_get_contents( $kf ) === $before );
	wp_delete_file( $kf );
	$in = dirname( __DIR__, 2 ) . '/vt-key-test';
	exec( "$php $tool " . escapeshellarg( $in ) . ' 2>&1', $o3, $c3 );
	vt_check( 'signing-key: refuses a path inside the plugin', 0 !== $c3 && ! file_exists( $in ) );
	if ( file_exists( $in ) ) {
		unlink( $in );
	}
} finally {
	$vt_keys->setValue( null, $vt_saved_keys );
	delete_site_transient( Vantage_Updater::CACHE );
	set_site_transient( 'update_plugins', $vt_saved_tr );
}

vt_done();

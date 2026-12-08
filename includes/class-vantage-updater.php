<?php
/**
 * Updates from the plugin's GitHub releases, through WordPress's own Updates
 * screen and auto-updates. Only signed releases are installed.
 *
 * How it works:
 *   - The plugin header `Update URI: https://github.com/endurain/sightline`
 *     tells WordPress not to take updates for this plugin from wordpress.org
 *     and to ask the `update_plugins_github.com` filter instead.
 *   - check(): reads the latest release from the GitHub API. A release is
 *     offered only if it has the zip plus `vantage-X.Y.Z.zip.sig`, a small
 *     JSON manifest (plugin, version, SHA-256 of the zip) signed with the
 *     owner's Ed25519 key. The key is kept off GitHub; the matching public
 *     key is in self::$public_keys. So someone who takes over the GitHub
 *     account can publish a release, but sites won't install it.
 *   - pre_download(): before WordPress installs any package for this plugin
 *     (from us or from anywhere else), downloads it, checks its SHA-256
 *     against the signed manifest again, and refuses anything else.
 *
 * Privacy: requests to GitHub send a generic user agent ("Vantage/x.y.z"),
 * not the site's address. Nothing about the site or its data is sent.
 *
 * Releasing: see "Releases and rollback" in CLAUDE.md (sign with
 * tools/sign-release.php after the release workflow publishes).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signed self-update from GitHub releases.
 */
class Vantage_Updater {

	const REPO         = 'endurain/sightline';
	const CACHE        = 'vantage_update_release';
	const CACHE_OK     = 6 * HOUR_IN_SECONDS;
	const CACHE_FAIL   = HOUR_IN_SECONDS;
	const SIG_MAX      = 4096;
	const MESSAGE_HEAD = 'vantage-release-v1';

	/**
	 * Ed25519 public keys (base64) whose signatures are accepted. More than one
	 * only while rotating keys. Empty means no update is ever offered.
	 *
	 * @var string[]
	 */
	protected static $public_keys = array(
		'/GegJaVFRseQjI9m+wdv6r8nApZ2wUhorU1Vvxt0ED4=', // Owner's release key, made 2026-12-08.
	);

	/** Hook in. */
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'offer' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'pre_download' ), 10, 4 );
	}

	/** This plugin's file as WordPress names it, e.g. vantage/vantage.php. */
	public static function basename() {
		return plugin_basename( VANTAGE_FILE );
	}

	/**
	 * The exact bytes that are signed. Also used by tools/sign-release.php.
	 *
	 * @param string $version X.Y.Z.
	 * @param string $sha256  Lowercase hex SHA-256 of the zip.
	 * @return string
	 */
	public static function message( $version, $sha256 ) {
		return self::MESSAGE_HEAD . "\nvantage\n" . $version . "\n" . $sha256;
	}

	/**
	 * Is this manifest signed by one of our keys, for this version?
	 *
	 * @param mixed  $manifest Decoded .sig JSON.
	 * @param string $version  The version the release says it is.
	 * @return bool
	 */
	public static function verify_manifest( $manifest, $version ) {
		if ( ! is_array( $manifest ) || ! self::$public_keys ) {
			return false;
		}
		foreach ( array( 'plugin', 'version', 'sha256', 'signature' ) as $k ) {
			if ( ! isset( $manifest[ $k ] ) || ! is_string( $manifest[ $k ] ) ) {
				return false;
			}
		}
		if ( 'vantage' !== $manifest['plugin'] || $version !== $manifest['version'] || ! preg_match( '/^[0-9a-f]{64}$/', $manifest['sha256'] ) ) {
			return false;
		}
		$sig = base64_decode( $manifest['signature'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) ) {
			return false;
		}
		$msg = self::message( $manifest['version'], $manifest['sha256'] );
		foreach ( self::$public_keys as $b64 ) {
			$key = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			if ( false === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
				continue;
			}
			try {
				if ( sodium_crypto_sign_verify_detached( $sig, $msg, $key ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	/**
	 * The latest signed release, or null (none, unsigned, or GitHub unreachable).
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array|null { version, package, url, notes, manifest }
	 */
	public static function check( $fresh = false ) {
		if ( ! self::$public_keys ) {
			return null;
		}
		$cached = $fresh ? false : get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return isset( $cached['version'] ) ? $cached : null;
		}
		$info = self::fetch();
		set_site_transient( self::CACHE, $info ? $info : array( 'none' => time() ), $info ? self::CACHE_OK : self::CACHE_FAIL );
		return $info;
	}

	/** Ask GitHub. */
	protected static function fetch() {
		$args = array(
			'timeout'    => 10,
			'user-agent' => 'Vantage/' . VANTAGE_VERSION,
			'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
		);
		$res  = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', $args );
		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$rel = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $rel ) || ! empty( $rel['draft'] ) || ! empty( $rel['prerelease'] ) || ! isset( $rel['tag_name'], $rel['assets'] ) || ! is_array( $rel['assets'] )
			|| ! preg_match( '/^v(\d+\.\d+\.\d+)$/', (string) $rel['tag_name'], $m ) ) {
			return null;
		}
		$version = $m[1];
		$prefix  = 'https://github.com/' . self::REPO . '/releases/download/' . $rel['tag_name'] . '/';
		$zip     = 'vantage-' . $version . '.zip';
		$urls    = array();
		foreach ( $rel['assets'] as $a ) {
			if ( isset( $a['name'], $a['browser_download_url'] ) && in_array( $a['name'], array( $zip, $zip . '.sig' ), true )
				&& $prefix . $a['name'] === $a['browser_download_url'] ) {
				$urls[ $a['name'] ] = $a['browser_download_url'];
			}
		}
		if ( ! isset( $urls[ $zip ], $urls[ $zip . '.sig' ] ) ) {
			return null; // Not signed (yet): never offered.
		}
		$args['limit_response_size'] = self::SIG_MAX;
		$sig = wp_remote_get( $urls[ $zip . '.sig' ], $args );
		if ( is_wp_error( $sig ) || 200 !== wp_remote_retrieve_response_code( $sig ) ) {
			return null;
		}
		$manifest = json_decode( wp_remote_retrieve_body( $sig ), true );
		if ( ! self::verify_manifest( $manifest, $version ) ) {
			return null;
		}
		return array(
			'version'  => $version,
			'package'  => $urls[ $zip ],
			'url'      => 'https://github.com/' . self::REPO . '/releases/tag/' . $rel['tag_name'],
			'manifest' => $manifest,
		);
	}

	/**
	 * Filter update_plugins_github.com: the update WordPress should know about.
	 *
	 * @param array|false $update      From other filters.
	 * @param array       $plugin_data Headers.
	 * @param string      $plugin_file Plugin file.
	 * @return array|false
	 */
	public static function offer( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}
		$info = self::check();
		if ( ! $info ) {
			return $update;
		}
		return array(
			'slug'         => dirname( self::basename() ),
			'version'      => $info['version'],
			'url'          => $info['url'],
			'package'      => $info['package'],
			'requires_php' => '7.4',
		);
	}

	/**
	 * Filter upgrader_pre_download: for this plugin, install only a zip whose
	 * SHA-256 is in a manifest signed by our key, for the version on offer.
	 *
	 * @param mixed       $reply      False to let WordPress download.
	 * @param string      $package    Package URL.
	 * @param WP_Upgrader $upgrader   Upgrader.
	 * @param array       $hook_extra Has 'plugin' for plugin updates.
	 * @return mixed Path of the checked zip, or WP_Error.
	 */
	public static function pre_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $reply;
		}
		$info = self::check();
		if ( ! $info || $package !== $info['package'] || ! self::verify_manifest( $info['manifest'], $info['version'] ) ) {
			return new WP_Error( 'vantage_update_unsigned', __( 'Vantage update refused: this package is not a signed Vantage release.', 'vantage' ) );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! hash_equals( $info['manifest']['sha256'], (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'vantage_update_mismatch', __( 'Vantage update refused: the download does not match the signed release.', 'vantage' ) );
		}
		return $file;
	}
}

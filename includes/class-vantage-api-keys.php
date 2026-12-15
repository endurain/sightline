<?php
/**
 * API keys for the AI assistant endpoint (MCP).
 *
 * - A key is 160 random bits, shown once when created and never stored: only
 *   its SHA-256 is kept (a random key needs no slow hash or salt), plus a short
 *   prefix so people can tell keys apart in the list.
 * - One key per assistant or person, each revocable on its own.
 * - Keys are used only to authenticate; they are never used to sign anything.
 * - Per-conversion paths (list_conversions) are off unless allowed for the
 *   key ('rows'): the other tools return aggregates only, and a row per
 *   conversion is pseudonymous personal data leaving the site for the
 *   assistant's provider, so the site owner opts in per key (#81).
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_API_Keys {

	const OPTION = 'vantage_api_keys';
	const PREFIX = 'vtk_';

	/**
	 * All keys (without secrets), newest first.
	 *
	 * @return array[] Each: id, name, prefix, hash, created, created_by, last_used, rows.
	 */
	public static function all() {
		$keys = get_option( self::OPTION, array() );
		return is_array( $keys ) ? array_values( $keys ) : array();
	}

	/**
	 * @param array[] $keys Keys.
	 */
	private static function save( array $keys ) {
		update_option( self::OPTION, array_values( $keys ), false );
	}

	/**
	 * Create a key. Returns the plaintext key: the only time it exists.
	 *
	 * @param string $name Label, e.g. "Claude desktop (Pat)".
	 * @param bool   $rows Allow per-conversion paths (list_conversions).
	 * @return array{id:string,key:string}
	 */
	public static function create( $name, $rows = false ) {
		$name = substr( sanitize_text_field( (string) $name ), 0, 80 );
		if ( '' === $name ) {
			$name = 'Unnamed key';
		}
		$key    = self::PREFIX . bin2hex( random_bytes( 20 ) );
		$id     = bin2hex( random_bytes( 6 ) );
		$keys   = self::all();
		array_unshift(
			$keys,
			array(
				'id'         => $id,
				'name'       => $name,
				'prefix'     => substr( $key, 0, 10 ),
				'hash'       => hash( 'sha256', $key ),
				'created'    => gmdate( 'c' ),
				'created_by' => get_current_user_id(),
				'last_used'  => null,
				'rows'       => (bool) $rows,
			)
		);
		self::save( $keys );
		return array( 'id' => $id, 'key' => $key );
	}

	/**
	 * @param string $id Key id.
	 * @return bool True if a key was removed.
	 */
	public static function revoke( $id ) {
		$keys = self::all();
		$left = array_filter(
			$keys,
			function ( $k ) use ( $id ) {
				return $k['id'] !== (string) $id;
			}
		);
		if ( count( $left ) === count( $keys ) ) {
			return false;
		}
		self::save( $left );
		return true;
	}

	/**
	 * Allow or stop per-conversion paths for a key.
	 *
	 * @param string $id   Key id.
	 * @param bool   $rows Allowed?
	 * @return bool True if the key was found.
	 */
	public static function set_rows( $id, $rows ) {
		$keys  = self::all();
		$found = false;
		foreach ( $keys as &$k ) {
			if ( $k['id'] === (string) $id ) {
				$k['rows'] = (bool) $rows;
				$found     = true;
			}
		}
		unset( $k );
		if ( $found ) {
			self::save( $keys );
		}
		return $found;
	}

	/**
	 * May this key read per-conversion paths? Keys made before this setting have no
	 * flag and count as not allowed.
	 *
	 * @param array $key Key record.
	 * @return bool
	 */
	public static function allows_rows( array $key ) {
		return ! empty( $key['rows'] );
	}

	/**
	 * Find the key matching a presented secret (constant-time compare).
	 *
	 * @param string $presented Key from the request.
	 * @return array|null Key record.
	 */
	public static function verify( $presented ) {
		$presented = trim( (string) $presented );
		if ( 0 !== strpos( $presented, self::PREFIX ) || strlen( $presented ) !== strlen( self::PREFIX ) + 40 ) {
			return null;
		}
		$hash  = hash( 'sha256', $presented );
		$match = null;
		foreach ( self::all() as $k ) {
			if ( hash_equals( (string) $k['hash'], $hash ) ) {
				$match = $k;
			}
		}
		return $match;
	}

	/**
	 * Record use (at most once a minute per key, to limit option writes).
	 *
	 * @param string $id Key id.
	 */
	public static function touch( $id ) {
		$keys = self::all();
		foreach ( $keys as &$k ) {
			if ( $k['id'] === $id ) {
				if ( ! empty( $k['last_used'] ) && strtotime( $k['last_used'] ) > time() - 60 ) {
					return;
				}
				$k['last_used'] = gmdate( 'c' );
			}
		}
		unset( $k );
		self::save( $keys );
	}
}

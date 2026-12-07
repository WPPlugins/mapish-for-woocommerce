<?php
/**
 * Encrypts the Mapish API key before it is stored in the database.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Authenticated encryption (XSalsa20-Poly1305 secretbox) with a key derived from the site's salts.
 *
 * Define MAPISH_ENCRYPTION_KEY (at least 32 characters) in wp-config.php to use a key that does not
 * depend on the salts. Changing the salts or that constant makes the stored key unreadable; the
 * plugin then asks for a reconnect.
 */
final class Crypto {

	const FORMAT = 'v1:';

	/**
	 * 32-byte key for this site.
	 *
	 * @return string
	 */
	private static function key() {
		if ( defined( 'MAPISH_ENCRYPTION_KEY' ) && is_string( MAPISH_ENCRYPTION_KEY ) && strlen( MAPISH_ENCRYPTION_KEY ) >= 32 ) {
			$material = MAPISH_ENCRYPTION_KEY;
		} else {
			$material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		}
		return hash_hkdf( 'sha256', $material, 32, 'mapish-connection-key-v1' );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plain Secret.
	 * @return string Stored form: "v1:" + hex(nonce . ciphertext).
	 */
	public static function encrypt( $plain ) {
		$nonce  = random_bytes( 24 );
		$cipher = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );
		return self::FORMAT . bin2hex( $nonce . $cipher );
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param mixed $stored Stored form.
	 * @return string|null Null when missing, damaged or encrypted with another key.
	 */
	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::FORMAT ) ) {
			return null;
		}
		$hex = substr( $stored, strlen( self::FORMAT ) );
		if ( '' === $hex || ! ctype_xdigit( $hex ) || 0 !== strlen( $hex ) % 2 ) {
			return null;
		}
		$raw = hex2bin( $hex );
		if ( false === $raw || strlen( $raw ) < 24 + 16 ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::key() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return false === $plain ? null : $plain;
	}
}

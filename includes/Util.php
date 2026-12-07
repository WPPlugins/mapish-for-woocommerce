<?php
/**
 * Small helpers.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helpers shared by the sync and connect code.
 */
final class Util {

	/**
	 * Random UUID v4.
	 *
	 * @return string
	 */
	public static function uuid4() {
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		$h    = bin2hex( $b );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Random string from an alphabet, using a CSPRNG.
	 *
	 * @param int    $length   Length.
	 * @param string $alphabet Allowed characters.
	 * @return string
	 */
	public static function random_string( $length, $alphabet ) {
		$max = strlen( $alphabet ) - 1;
		$out = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}
		return $out;
	}

	/**
	 * Mapish external id for a product.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public static function external_id( $product_id ) {
		return 'wc-' . (int) $product_id;
	}

	/**
	 * Product id from a Mapish external id, or 0.
	 *
	 * @param mixed $external_id External id.
	 * @return int
	 */
	public static function product_id_from_external( $external_id ) {
		if ( is_string( $external_id ) && preg_match( '/^wc-([1-9][0-9]{0,18})$/', $external_id, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * UTC timestamp in the API's date-time format.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	public static function iso( $ts ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $ts );
	}

	/**
	 * Fresh dirty-mark value. Unique per write so clearing it after a send never wipes a newer change.
	 *
	 * @return string
	 */
	public static function mark() {
		return time() . '.' . bin2hex( random_bytes( 6 ) );
	}
}

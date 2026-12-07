<?php
/**
 * Small sync state values.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the scan flag, back-off count, status paging, the events cursor and last reconcile time in one option (not autoloaded).
 */
final class State {

	const OPTION = 'mapish_sync_state';

	const KEYS = array( 'needs_scan', 'backoff', 'status_since', 'status_cursor', 'status_started', 'last_reconcile', 'events_cursor', 'events_at', 'held_at' );

	/**
	 * All values.
	 *
	 * @return array
	 */
	public static function all() {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? array_intersect_key( $s, array_flip( self::KEYS ) ) : array();
	}

	/**
	 * One value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Value when unset.
	 * @return mixed
	 */
	public static function get( $key, $fallback = null ) {
		$s = self::all();
		return array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
	}

	/**
	 * Set one value.
	 *
	 * @param string $key   Key, one of self::KEYS.
	 * @param mixed  $value Scalar value.
	 */
	public static function set( $key, $value ) {
		if ( ! in_array( $key, self::KEYS, true ) || ! is_scalar( $value ) ) {
			return;
		}
		$s         = self::all();
		$s[ $key ] = $value;
		update_option( self::OPTION, $s, false );
	}
}

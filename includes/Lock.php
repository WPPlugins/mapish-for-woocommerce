<?php
/**
 * Atomic, expiring locks stored in the options table.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses INSERT IGNORE so exactly one process owns a lock, whichever of the scheduler, a button or a
 * hook starts the job first.
 */
final class Lock {

	const NAMES = array( 'mapish_lock_flush', 'mapish_lock_reconcile', 'mapish_lock_status', 'mapish_lock_photos', 'mapish_lock_events' );

	/**
	 * Try to take a lock.
	 *
	 * @param string $name Option name, one of self::NAMES.
	 * @param int    $ttl  Seconds before a stuck lock can be taken over.
	 * @return string|null Token to release with, or null when someone else holds it.
	 */
	public static function acquire( $name, $ttl ) {
		if ( ! in_array( $name, self::NAMES, true ) ) {
			return null;
		}
		$token = bin2hex( random_bytes( 16 ) );
		$value = ( time() + max( 1, (int) $ttl ) ) . ':' . $token;
		if ( self::insert( $name, $value ) ) {
			return $token;
		}
		$current = self::read( $name );
		if ( null === $current ) {
			return self::insert( $name, $value ) ? $token : null;
		}
		$expires = (int) strtok( $current, ':' );
		if ( $expires > time() ) {
			return null;
		}
		// Stale: delete exactly the value we saw, then compete again for the insert.
		self::delete_exact( $name, $current );
		return self::insert( $name, $value ) ? $token : null;
	}

	/**
	 * Release a lock taken with acquire().
	 *
	 * @param string $name  Option name.
	 * @param string $token Token from acquire().
	 */
	public static function release( $name, $token ) {
		$current = self::read( $name );
		if ( null === $current ) {
			return;
		}
		$parts = explode( ':', $current, 2 );
		if ( isset( $parts[1] ) && hash_equals( $parts[1], (string) $token ) ) {
			self::delete_exact( $name, $current );
		}
	}

	/**
	 * Insert the lock row if it does not exist.
	 *
	 * @param string $name  Option name.
	 * @param string $value Expiry and token.
	 * @return bool True when this call created the row.
	 */
	private static function insert( $name, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock; the options API has no insert-if-absent.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) );
		self::flush_cache( $name );
		return 1 === (int) $rows;
	}

	/**
	 * Read the lock row straight from the database.
	 *
	 * @param string $name Option name.
	 * @return string|null
	 */
	private static function read( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock state must bypass the object cache.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Delete the lock row only if it still holds the given value.
	 *
	 * @param string $name  Option name.
	 * @param string $value Exact value.
	 */
	private static function delete_exact( $name, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-delete for the lock.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $value ) );
		self::flush_cache( $name );
	}

	/**
	 * Drop cached copies so get_option() never sees a stale lock.
	 *
	 * @param string $name Option name.
	 */
	private static function flush_cache( $name ) {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}
}

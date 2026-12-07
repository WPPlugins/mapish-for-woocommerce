<?php
/**
 * Product meta used by the sync.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Util;

/**
 * Meta keys on products. All are written with update_post_meta so a product is never re-saved
 * (which would fire WooCommerce hooks again).
 */
final class Meta {

	const SYNC         = '_mapish_sync';
	const ITEM_ID      = '_mapish_item_id';
	const HASH         = '_mapish_hash';
	const STATUS       = '_mapish_status';
	const ERROR        = '_mapish_error';
	const NOTE         = '_mapish_note';
	const PENDING      = '_mapish_pending';
	const HELD         = '_mapish_held';
	const KEPT         = '_mapish_kept';
	const DIRTY        = '_mapish_dirty';
	const STOCK_DIRTY  = '_mapish_stock_dirty';
	const PHOTOS       = '_mapish_photos';
	const PHOTOS_SIG   = '_mapish_photos_sig';
	const PHOTOS_DIRTY = '_mapish_photos_dirty';

	/**
	 * Keys that describe the link to Mapish. Removed on disconnect. The business's own choice
	 * (_mapish_sync) is kept.
	 */
	const REMOTE_KEYS = array( '_mapish_item_id', '_mapish_hash', '_mapish_status', '_mapish_error', '_mapish_note', '_mapish_pending', '_mapish_held', '_mapish_kept', '_mapish_dirty', '_mapish_stock_dirty', '_mapish_photos', '_mapish_photos_sig', '_mapish_photos_dirty' );

	/**
	 * Every key the plugin writes. Used by uninstall when the business asked for data to be deleted.
	 */
	const ALL_KEYS = array( '_mapish_sync', '_mapish_item_id', '_mapish_hash', '_mapish_status', '_mapish_error', '_mapish_note', '_mapish_pending', '_mapish_held', '_mapish_kept', '_mapish_dirty', '_mapish_stock_dirty', '_mapish_photos', '_mapish_photos_sig', '_mapish_photos_dirty' );

	/**
	 * Mark a product as changed so the next run sends it.
	 *
	 * @param int $product_id Product id.
	 */
	public static function mark_dirty( $product_id ) {
		update_post_meta( (int) $product_id, self::DIRTY, Util::mark() );
	}

	/**
	 * Mark a product's stock as changed.
	 *
	 * @param int $product_id Product id.
	 */
	public static function mark_stock_dirty( $product_id ) {
		update_post_meta( (int) $product_id, self::STOCK_DIRTY, Util::mark() );
	}

	/**
	 * Clear a dirty mark only if it still has the value that was read before the send.
	 *
	 * @param int    $product_id Product id.
	 * @param string $key        self::DIRTY or self::STOCK_DIRTY.
	 * @param string $value      Value read before sending.
	 */
	public static function clear_mark( $product_id, $key, $value ) {
		delete_post_meta( (int) $product_id, $key, (string) $value );
	}

	/**
	 * Mapish item id stored on a product.
	 *
	 * @param int $product_id Product id.
	 * @return string Empty when none.
	 */
	public static function item_id( $product_id ) {
		$v = get_post_meta( (int) $product_id, self::ITEM_ID, true );
		return is_string( $v ) && \Mapish\Plugin\Settings::is_uuid( $v ) ? strtolower( $v ) : '';
	}

	/**
	 * Forget the Mapish link on a product (after the item was removed there).
	 *
	 * @param int  $product_id Product id.
	 * @param bool $removed    Record that the item was removed.
	 */
	public static function forget_remote( $product_id, $removed ) {
		$product_id = (int) $product_id;
		foreach ( array( self::ITEM_ID, self::HASH, self::ERROR, self::NOTE, self::PENDING, self::HELD, self::KEPT, self::PHOTOS, self::PHOTOS_SIG, self::PHOTOS_DIRTY ) as $key ) {
			delete_post_meta( $product_id, $key );
		}
		if ( $removed ) {
			update_post_meta( $product_id, self::STATUS, 'removed' );
		} else {
			delete_post_meta( $product_id, self::STATUS );
		}
	}

	/**
	 * Product that holds a Mapish item id.
	 *
	 * @param string $item_id Mapish item id.
	 * @return int Product id or 0.
	 */
	public static function product_for_item( $item_id ) {
		global $wpdb;
		if ( ! \Mapish\Plugin\Settings::is_uuid( $item_id ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup by meta value; the result changes with every sync run.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::ITEM_ID, strtolower( $item_id ) ) );
		return $id ? (int) $id : 0;
	}
}

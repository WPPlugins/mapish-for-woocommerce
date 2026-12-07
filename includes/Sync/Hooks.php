<?php
/**
 * Product change hooks.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Connection;
use Mapish\Plugin\Settings;

/**
 * Notes which products changed. Nothing is sent from here: the queue sends changes in batches a
 * few seconds later, so saving a product never waits on Mapish.
 */
final class Hooks {

	/**
	 * Add the hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'product_changed' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product_changed' ), 20, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'stock_changed' ), 20, 1 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_status_changed' ), 20, 3 );
		add_action( 'trashed_post', array( __CLASS__, 'product_removed' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'product_removed' ), 10, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'product_changed' ), 10, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'status_changed' ), 20, 3 );
		add_action( 'update_option_woocommerce_notify_low_stock_amount', array( __CLASS__, 'low_stock_setting_changed' ), 10, 0 );
	}

	/**
	 * The site-wide low-stock level changed: send every product again so Mapish uses the new level.
	 */
	public static function low_stock_setting_changed() {
		if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		State::set( 'needs_scan', true );
		Scheduler::soon( 'mapish_flush_items', 20 );
	}

	/**
	 * Product saved, created or restored.
	 *
	 * @param int $product_id Product id.
	 */
	public static function product_changed( $product_id ) {
		$product = self::watched( $product_id );
		if ( null === $product ) {
			return;
		}
		Meta::mark_dirty( $product->get_id() );
		if ( Connection::can_write() ) {
			Scheduler::soon( 'mapish_flush_items', 20 );
		}
	}

	/**
	 * A product went live or stopped being live without a WooCommerce save: a scheduled product
	 * that WordPress publishes on time, or a status changed by another tool. Trash has its own
	 * hook. product_changed() sends a live product and removes one that is no longer live.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $post       Post.
	 */
	public static function status_changed( $new_status, $old_status, $post ) {
		if ( $new_status === $old_status || 'trash' === $new_status || ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		self::product_changed( $post->ID );
	}

	/**
	 * Stock count changed.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function stock_changed( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		self::stock( $product->get_id() );
	}

	/**
	 * Stock status changed.
	 *
	 * @param int    $product_id Product id.
	 * @param string $status     New status.
	 * @param mixed  $product    Product.
	 */
	public static function stock_status_changed( $product_id, $status = '', $product = null ) {
		self::stock( $product instanceof \WC_Product ? $product->get_id() : $product_id );
	}

	/**
	 * Product trashed or about to be deleted: take it off Mapish.
	 *
	 * @param int $post_id Post id.
	 */
	public static function product_removed( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) || ! Connection::is_connected() ) {
			return;
		}
		$item_id = Meta::item_id( $post_id );
		if ( '' !== $item_id ) {
			Scheduler::remove_later( $item_id, 20 );
		}
	}

	/**
	 * Mark stock as changed.
	 *
	 * @param int $product_id Product id.
	 */
	private static function stock( $product_id ) {
		$product = self::watched( $product_id );
		if ( null === $product ) {
			return;
		}
		Meta::mark_stock_dirty( $product->get_id() );
		if ( Connection::can_write() ) {
			Scheduler::soon( 'mapish_flush_stock', 20 );
		}
	}

	/**
	 * The product, when the sync is on and this product is (or was) on Mapish.
	 *
	 * @param int $product_id Product id.
	 * @return \WC_Product|null
	 */
	private static function watched( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || 'product' !== get_post_type( $product_id ) || ! Connection::is_connected() ) {
			return null;
		}
		$settings = Settings::get();
		if ( ! $settings['sync_enabled'] ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		if ( ! Payload::in_scope( $product, $settings ) && '' === Meta::item_id( $product_id ) ) {
			return null;
		}
		return $product;
	}
}

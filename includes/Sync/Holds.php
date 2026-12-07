<?php
/**
 * Held price changes: what Mapish decided and how the product list says it.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Log;

/**
 * Mapish holds a price change of five times or more (or a fifth or less) until the business owner
 * decides in the Mapish business portal. The plugin never changes the website's own price. It only
 * remembers the hold and the decision so the product can say what happened.
 */
final class Holds {

	const EXPIRE_DAYS = 14;
	const CHECK_HOOK  = 'mapish_check_held';
	const CHECK_EVERY = 900; // Seconds between checks while any item is held.

	/**
	 * Held record of a product: new price, when it was held and whether the log line was written.
	 *
	 * @param int $product_id Product id.
	 * @return array Empty when none.
	 */
	public static function held( $product_id ) {
		$v = get_post_meta( (int) $product_id, Meta::HELD, true );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * The product's price change went to Mapish and was held.
	 *
	 * @param int    $product_id Product id.
	 * @param string $new_price  The price that was sent.
	 */
	public static function note_sent( $product_id, $new_price ) {
		update_post_meta(
			(int) $product_id,
			Meta::HELD,
			array(
				'old'    => '',
				'new'    => (string) $new_price,
				'at'     => time(),
				'logged' => 0,
			)
		);
		delete_post_meta( (int) $product_id, Meta::KEPT );
		Scheduler::soon( self::CHECK_HOOK, 20 );
	}

	/**
	 * Forget a hold without a log line (a new item replaces it).
	 *
	 * @param int $product_id Product id.
	 */
	public static function forget( $product_id ) {
		delete_post_meta( (int) $product_id, Meta::HELD );
		delete_post_meta( (int) $product_id, Meta::KEPT );
	}

	/**
	 * Take in what Mapish says about one item: a new hold, or the end of one.
	 *
	 * @param int    $product_id  Product id.
	 * @param array  $item        Item from Mapish.
	 * @param bool   $was_pending The product was marked as held before this read.
	 * @param string $reason      Reason text from the rejection event, if any.
	 */
	public static function apply( $product_id, array $item, $was_pending, $reason = '' ) {
		$product_id = (int) $product_id;
		$held       = self::held( $product_id );
		$price      = self::money( isset( $item['price'] ) ? $item['price'] : null );

		// Mapish says exactly where the held price stands in `price_check`. Older versions of the
		// API have no such field; the guesses below are only for them.
		if ( array_key_exists( 'price_check', $item ) && ( null === $item['price_check'] || is_array( $item['price_check'] ) ) ) {
			self::apply_check( $product_id, $item['price_check'], $held, $was_pending );
			return;
		}

		if ( ! empty( $item['pending_change'] ) && is_array( $item['pending_change'] ) ) {
			$fields = isset( $item['pending_change']['fields'] ) && is_array( $item['pending_change']['fields'] ) ? $item['pending_change']['fields'] : array();
			$new    = self::money( isset( $fields['price'] ) ? $fields['price'] : null );
			if ( '' === $new && isset( $held['new'] ) ) {
				$new = (string) $held['new'];
			}
			if ( empty( $held['logged'] ) || ! isset( $held['new'] ) || ! self::same( $held['new'], $new ) ) {
				$at = isset( $item['pending_change']['submitted_at'] ) && is_string( $item['pending_change']['submitted_at'] ) ? strtotime( $item['pending_change']['submitted_at'] ) : false;
				update_post_meta(
					$product_id,
					Meta::HELD,
					array(
						'old'    => $price,
						'new'    => $new,
						'at'     => $at ? (int) $at : ( isset( $held['at'] ) ? (int) $held['at'] : time() ),
						'logged' => 1,
					)
				);
				delete_post_meta( $product_id, Meta::KEPT );
				Log::add(
					'info',
					'price_held',
					array(
						'id' => $product_id,
						'o'  => $price,
						'n'  => $new,
					)
				);
			}
			return;
		}

		if ( ! $held && ! $was_pending ) {
			return;
		}

		// The hold is over. Did the new price go live, or did Mapish keep the old one?
		$site = self::site_price( $product_id );
		$new  = isset( $held['new'] ) ? (string) $held['new'] : $site;
		delete_post_meta( $product_id, Meta::HELD );
		if ( '' === $price ) {
			return;
		}
		if ( self::same( $price, $new ) || self::same( $price, $site ) ) {
			delete_post_meta( $product_id, Meta::KEPT );
			Log::add(
				'info',
				'price_approved',
				array(
					'id' => $product_id,
					'n'  => $price,
				)
			);
			return;
		}
		$at      = isset( $held['at'] ) ? (int) $held['at'] : 0;
		$expired = false !== stripos( $reason, (string) self::EXPIRE_DAYS . ' days' ) || ( $at && time() - $at >= self::EXPIRE_DAYS * DAY_IN_SECONDS - HOUR_IN_SECONDS );
		update_post_meta(
			$product_id,
			Meta::KEPT,
			array(
				'k'    => $expired ? 'expired' : 'kept',
				'old'  => $price,
				'site' => $site,
			)
		);
		Log::add(
			'info',
			$expired ? 'price_expired' : 'price_kept',
			array(
				'id' => $product_id,
				'o'  => $price,
			)
		);
	}

	/**
	 * Take in the `price_check` of an item (null, or status waiting, approved, kept or expired).
	 *
	 * @param int        $product_id  Product id.
	 * @param array|null $check       The price_check object, or null when no hold is in force.
	 * @param array      $held        Held record stored for the product.
	 * @param bool       $was_pending The product was marked as held before this read.
	 */
	private static function apply_check( $product_id, $check, array $held, $was_pending ) {
		$status = is_array( $check ) && isset( $check['status'] ) && is_string( $check['status'] ) ? $check['status'] : '';
		$known  = $held || $was_pending;
		$old    = is_array( $check ) ? self::money( isset( $check['old_price'] ) ? $check['old_price'] : null ) : '';
		$new    = is_array( $check ) ? self::money( isset( $check['new_price'] ) ? $check['new_price'] : null ) : '';

		if ( 'waiting' === $status ) {
			if ( empty( $held['logged'] ) || ! isset( $held['new'] ) || ! self::same( $held['new'], $new ) ) {
				$at = isset( $check['submitted_at'] ) && is_string( $check['submitted_at'] ) ? strtotime( $check['submitted_at'] ) : false;
				update_post_meta(
					$product_id,
					Meta::HELD,
					array(
						'old'    => $old,
						'new'    => $new,
						'at'     => $at ? (int) $at : ( isset( $held['at'] ) ? (int) $held['at'] : time() ),
						'logged' => 1,
					)
				);
				delete_post_meta( $product_id, Meta::KEPT );
				Log::add(
					'info',
					'price_held',
					array(
						'id' => $product_id,
						'o'  => $old,
						'n'  => $new,
					)
				);
			}
			return;
		}

		delete_post_meta( $product_id, Meta::HELD );
		if ( 'approved' === $status ) {
			delete_post_meta( $product_id, Meta::KEPT );
			if ( $known ) {
				Log::add(
					'info',
					'price_approved',
					array(
						'id' => $product_id,
						'n'  => $new,
					)
				);
			}
			return;
		}
		if ( 'kept' !== $status && 'expired' !== $status ) {
			// No hold in force: a newer normal price replaced it, or the item was removed.
			return;
		}
		$sent = isset( $check['submitted_at'] ) && is_string( $check['submitted_at'] ) ? $check['submitted_at'] : '';
		$site = self::site_price( $product_id );
		$have = get_post_meta( $product_id, Meta::KEPT, true );
		if ( is_array( $have ) && isset( $have['sub'] ) && '' !== $sent && $have['sub'] === $sent ) {
			return; // Already told.
		}
		if ( ! $known && ! self::same( $site, $new ) ) {
			return; // An old outcome the website has moved on from.
		}
		update_post_meta(
			$product_id,
			Meta::KEPT,
			array(
				'k'    => $status,
				'old'  => $old,
				'site' => $site,
				'sub'  => $sent,
			)
		);
		Log::add(
			'info',
			'expired' === $status ? 'price_expired' : 'price_kept',
			array(
				'id' => $product_id,
				'o'  => $old,
			)
		);
	}

	/**
	 * What to say about a product's price change.
	 *
	 * @param int $product_id Product id.
	 * @return array Empty, or array( 'type' => held|kept|expired, 'old' => string, 'site' => string ).
	 *               A kept or expired note shows until the website price changes again.
	 */
	public static function state( $product_id ) {
		$product_id = (int) $product_id;
		if ( 'yes' === get_post_meta( $product_id, Meta::PENDING, true ) ) {
			return array(
				'type' => 'held',
				'old'  => '',
				'site' => '',
			);
		}
		$k = get_post_meta( $product_id, Meta::KEPT, true );
		if ( ! is_array( $k ) || ! isset( $k['k'], $k['old'], $k['site'] ) || ! in_array( $k['k'], array( 'kept', 'expired' ), true ) ) {
			return array();
		}
		$site = self::site_price( $product_id );
		if ( '' === $site || ! self::same( $site, $k['site'] ) ) {
			return array();
		}
		return array(
			'type' => $k['k'],
			'old'  => (string) $k['old'],
			'site' => $site,
		);
	}

	/**
	 * Ids of products with a held price change.
	 *
	 * @param int $limit Most to return.
	 * @return int[]
	 */
	public static function held_ids( $limit = 25 ) {
		$ids = get_posts(
			array(
				'post_type'     => 'product',
				'post_status'   => 'any',
				'fields'        => 'ids',
				'numberposts'   => max( 1, (int) $limit ),
				'no_found_rows' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only products with a held price; the list is short.
				'meta_key'      => Meta::PENDING,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same lookup.
				'meta_value'    => 'yes',
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Job handler: read held items from Mapish, and come back in 15 minutes while any is still held.
	 */
	public static function check() {
		Status::refresh_held( 0, true );
		self::ensure_check();
	}

	/**
	 * Schedule the 15-minute check while any item is held. With none held nothing is scheduled and
	 * the normal hourly and nightly checks carry on.
	 */
	public static function ensure_check() {
		if ( \Mapish\Plugin\Connection::is_connected() && self::held_ids( 1 ) ) {
			Scheduler::soon( self::CHECK_HOOK, self::CHECK_EVERY );
		}
	}

	/**
	 * The price shown on the website now, as a two-decimal string.
	 *
	 * @param int $product_id Product id.
	 * @return string Empty when none.
	 */
	public static function site_price( $product_id ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) $product_id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return '';
		}
		$p = Payload::price( $product );
		return null === $p ? '' : (string) $p;
	}

	/**
	 * Two-decimal string for a price value.
	 *
	 * @param mixed $value Price.
	 * @return string Empty when not a number.
	 */
	private static function money( $value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return '';
		}
		$m = Payload::money( $value );
		return null === $m ? '' : (string) $m;
	}

	/**
	 * Are two prices the same amount?
	 *
	 * @param mixed $a Price.
	 * @param mixed $b Price.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		return is_numeric( $a ) && is_numeric( $b ) && abs( (float) $a - (float) $b ) < 0.005;
	}
}

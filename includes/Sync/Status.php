<?php
/**
 * Brings Mapish item statuses back to the products.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Api;
use Mapish\Plugin\Connection;
use Mapish\Plugin\Lock;
use Mapish\Plugin\Log;
use Mapish\Plugin\Settings;
use Mapish\Plugin\Util;

/**
 * Hourly: reads the connection and the items changed since the last run, and stores each item's
 * status, held price change and photo checks on its product.
 */
final class Status {

	const LOCK      = 'mapish_lock_status';
	const PAGES     = 40;
	const STATUSES  = array( 'pending_review', 'active', 'sold_out', 'expired', 'rejected', 'removed' );
	const BEGINNING = '2000-01-01T00:00:00Z';

	/**
	 * Refresh the connection and item statuses.
	 *
	 * @return bool True when the refresh finished.
	 */
	public static function refresh() {
		if ( ! Connection::is_connected() ) {
			return false;
		}
		$token = Lock::acquire( self::LOCK, 300 );
		if ( null === $token ) {
			return false;
		}
		try {
			return self::run();
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Refresh body. Runs while holding the lock.
	 *
	 * @return bool
	 */
	private static function run() {
		$me = Api::request( 'GET', '/me' );
		if ( ! $me['ok'] || ! is_array( $me['data'] ) ) {
			return false;
		}
		Connection::apply_me( $me['data'] );
		if ( 'connected' !== Connection::status() ) {
			return false;
		}

		$since = (string) State::get( 'status_since', self::BEGINNING );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $since ) ) {
			$since = self::BEGINNING;
		}
		$cursor  = (string) State::get( 'status_cursor', '' );
		$started = (int) State::get( 'status_started', 0 );
		if ( '' === $cursor || ! $started ) {
			$cursor  = '';
			$started = time();
		}

		$changed = 0;
		for ( $page = 0; $page < self::PAGES; $page++ ) {
			$query = array(
				'updated_since' => $since,
				'limit'         => Api::PAGE_SIZE,
			);
			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}
			$r = Api::request( 'GET', '/items', array( 'query' => $query ) );
			if ( ! $r['ok'] || ! is_array( $r['data'] ) ) {
				return false;
			}
			$data = isset( $r['data']['data'] ) && is_array( $r['data']['data'] ) ? $r['data']['data'] : array();
			foreach ( $data as $item ) {
				if ( is_array( $item ) ) {
					$changed += self::apply_item( $item );
				}
			}
			$next   = isset( $r['data']['next_cursor'] ) && is_string( $r['data']['next_cursor'] ) ? $r['data']['next_cursor'] : '';
			$cursor = preg_match( '/^[A-Za-z0-9._~=-]{1,512}$/', $next ) ? $next : '';
			if ( '' === $cursor ) {
				break;
			}
		}

		if ( '' !== $cursor ) {
			// More pages: carry on shortly from here.
			State::set( 'status_cursor', $cursor );
			State::set( 'status_started', $started );
			Scheduler::soon( 'mapish_refresh_status', 30 );
		} else {
			State::set( 'status_cursor', '' );
			State::set( 'status_started', 0 );
			State::set( 'status_since', Util::iso( $started - 300 ) );
		}
		if ( $changed ) {
			Log::add( 'info', 'status_refreshed', array( 'n' => $changed ) );
		}
		return '' === $cursor;
	}

	/**
	 * Store one item's status on its product.
	 *
	 * @param array  $item   Item from GET /items.
	 * @param string $reason Reason from a rejection event, when one was read.
	 * @return int 1 when something changed.
	 */
	public static function apply_item( array $item, $reason = '' ) {
		$product_id = Util::product_id_from_external( isset( $item['external_id'] ) ? $item['external_id'] : '' );
		if ( ! $product_id || 'product' !== get_post_type( $product_id ) ) {
			return 0;
		}
		$item_id = isset( $item['id'] ) && Settings::is_uuid( $item['id'] ) ? strtolower( $item['id'] ) : '';
		$status  = isset( $item['status'] ) && in_array( $item['status'], self::STATUSES, true ) ? $item['status'] : '';
		if ( '' === $item_id || '' === $status ) {
			return 0;
		}
		$local = Meta::item_id( $product_id );
		if ( '' !== $local && $local !== $item_id ) {
			return 0;
		}
		if ( '' === $local && '' === (string) get_post_meta( $product_id, Meta::HASH, true ) ) {
			return 0; // Only a product this site has sent takes an item id from Mapish.
		}
		if ( '' === $local && ! Payload::in_scope( wc_get_product( $product_id ), Settings::get() ) ) {
			return 0; // Only products the business chose take an item from Mapish.
		}
		if ( 'removed' === $status ) {
			if ( $local === $item_id ) {
				Meta::forget_remote( $product_id, true );
				return 1;
			}
			return 0;
		}

		$before = array(
			$local,
			(string) get_post_meta( $product_id, Meta::STATUS, true ),
			(string) get_post_meta( $product_id, Meta::NOTE, true ),
			(string) get_post_meta( $product_id, Meta::PENDING, true ),
		);

		$note  = isset( $item['review_note'] ) && is_string( $item['review_note'] ) ? substr( sanitize_text_field( $item['review_note'] ), 0, 300 ) : '';
		$check = array_key_exists( 'price_check', $item ) && ( null === $item['price_check'] || is_array( $item['price_check'] ) );
		if ( $check ) {
			$pending = is_array( $item['price_check'] ) && isset( $item['price_check']['status'] ) && 'waiting' === $item['price_check']['status'] ? 'yes' : '';
		} else {
			$pending = ! empty( $item['pending_change'] ) ? 'yes' : '';
		}
		$after   = array( $item_id, $status, $note, $pending );
		$photos  = self::apply_photos( $product_id, $item );
		$decided = $check && is_array( $item['price_check'] ) && isset( $item['price_check']['status'] ) && in_array( $item['price_check']['status'], array( 'kept', 'expired' ), true );
		if ( $before[3] !== $pending || '' !== $pending || $decided ) {
			Holds::apply( $product_id, $item, '' !== $before[3], (string) $reason );
		}
		if ( $before === $after ) {
			return $photos;
		}
		if ( '' === $local ) {
			update_post_meta( $product_id, Meta::ITEM_ID, $item_id );
		}
		update_post_meta( $product_id, Meta::STATUS, $status );
		if ( '' !== $note ) {
			update_post_meta( $product_id, Meta::NOTE, $note );
		} else {
			delete_post_meta( $product_id, Meta::NOTE );
		}
		if ( '' !== $pending ) {
			update_post_meta( $product_id, Meta::PENDING, 'yes' );
		} else {
			delete_post_meta( $product_id, Meta::PENDING );
		}
		return 1;
	}

	/**
	 * Read the items that are held and store their latest state. Used when the product list or a
	 * product screen opens, and by the 15-minute check. Asks Mapish about held items only and at
	 * most once a minute unless forced.
	 *
	 * @param int  $only_id Product id to read, or 0 for every held item.
	 * @param bool $force   Ignore the one-minute gap.
	 * @return int Products changed.
	 */
	public static function refresh_held( $only_id = 0, $force = false ) {
		if ( ! Connection::is_connected() || 'connected' !== Connection::status() ) {
			return 0;
		}
		if ( ! $force && time() - (int) State::get( 'held_at', 0 ) < 60 ) {
			return 0;
		}
		$ids = Holds::held_ids( 25 );
		if ( $only_id ) {
			$ids = in_array( (int) $only_id, $ids, true ) ? array( (int) $only_id ) : array();
		}
		if ( ! $ids ) {
			return 0;
		}
		$token = Lock::acquire( self::LOCK, 120 );
		if ( null === $token ) {
			return 0;
		}
		State::set( 'held_at', time() );
		$changed = 0;
		try {
			foreach ( $ids as $id ) {
				$item_id = Meta::item_id( $id );
				if ( '' === $item_id ) {
					continue;
				}
				$r = Api::request( 'GET', '/items/' . rawurlencode( $item_id ), array( 'timeout' => 8 ) );
				if ( $r['ok'] && is_array( $r['data'] ) ) {
					$changed += self::apply_item( $r['data'] );
				} elseif ( ! $r['ok'] && 404 !== $r['status'] ) {
					break;
				}
			}
		} finally {
			Lock::release( self::LOCK, $token );
		}
		return $changed;
	}

	/**
	 * Store the photo checks Mapish reports for an item.
	 *
	 * @param int   $product_id Product id.
	 * @param array $item       Item from Mapish.
	 * @return int 1 when something changed.
	 */
	private static function apply_photos( $product_id, array $item ) {
		if ( empty( $item['photos'] ) || ! is_array( $item['photos'] ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( $item['photos'] as $photo ) {
			if ( is_array( $photo ) && isset( $photo['id'], $photo['status'] ) && is_string( $photo['id'] ) && is_string( $photo['status'] ) ) {
				$changed |= Photos::set_status( $product_id, $photo['id'], $photo['status'] );
			}
		}
		return (int) $changed;
	}
}

<?php
/**
 * Sends changes to Mapish in batches.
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
use WP_Error;

/**
 * Item, stock and removal jobs share one lock so they never run at the same time.
 */
final class Queue {

	const CHUNK       = 100;
	const MAX_PER_RUN = 500;
	const STOCK_CHUNK = 500;
	const LOCK        = 'mapish_lock_flush';
	const LOCK_TTL    = 900;

	/**
	 * Send changed products.
	 */
	public static function flush_items() {
		if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		$token = Lock::acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			Scheduler::soon( 'mapish_flush_items', 30 );
			return;
		}
		try {
			self::run_items();
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Send changed stock levels.
	 */
	public static function flush_stock() {
		if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		$token = Lock::acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			Scheduler::soon( 'mapish_flush_stock', 30 );
			return;
		}
		try {
			self::run_stock();
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Remove one item from Mapish (product trashed, deleted or taken out of the sync).
	 *
	 * @param mixed $item_id Mapish item id.
	 */
	public static function remove_item( $item_id ) {
		if ( ! Settings::is_uuid( $item_id ) || ! Connection::can_write() ) {
			return;
		}
		$item_id = strtolower( $item_id );
		$token   = Lock::acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			Scheduler::remove_later( $item_id, 30 );
			return;
		}
		try {
			$settings   = Settings::get();
			$product_id = Meta::product_for_item( $item_id );
			if ( $product_id && $settings['sync_enabled'] ) {
				$product = wc_get_product( $product_id );
				if ( $product instanceof \WC_Product && Payload::should_sync( $product, $settings ) ) {
					// Restored and listable again: keep the item and send the product instead.
					Meta::mark_dirty( $product_id );
					Scheduler::soon( 'mapish_flush_items', 5 );
					return;
				}
			}
			$r = Api::request( 'DELETE', '/items/' . rawurlencode( $item_id ) );
			if ( $r['ok'] || 404 === $r['status'] ) {
				if ( $product_id ) {
					Meta::forget_remote( $product_id, true );
				}
				Log::add( 'info', 'removed', array( 'n' => 1 ) );
			} elseif ( self::retryable( $r ) ) {
				Scheduler::remove_later( $item_id, max( 30, (int) $r['retry_after'] ) );
			}
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Check every listable product against Mapish without changing anything.
	 *
	 * @return array|WP_Error Summary.
	 */
	public static function dry_run() {
		if ( ! Connection::is_connected() || in_array( Connection::status(), array( 'reconnect_needed', Connection::SITE_MOVED ), true ) ) {
			return new WP_Error( 'mapish_not_connected', __( 'Connect to Mapish first.', 'mapish-for-woocommerce' ) );
		}
		$settings = Settings::get();
		$summary  = array(
			'checked'  => 0,
			'outcomes' => array(
				'created'         => 0,
				'updated'         => 0,
				'unchanged'       => 0,
				'held_for_review' => 0,
				'failed'          => 0,
			),
			'errors'   => array(),
			'skipped'  => array(),
			'more'     => false,
		);

		$ids   = self::scope_ids( $settings );
		$items = array();
		$pids  = array();
		foreach ( $ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$reason = Payload::ineligible_reason( $product );
			if ( '' !== $reason ) {
				$summary['skipped'][ $reason ] = isset( $summary['skipped'][ $reason ] ) ? $summary['skipped'][ $reason ] + 1 : 1;
				continue;
			}
			if ( count( $items ) >= self::MAX_PER_RUN ) {
				$summary['more'] = true;
				break;
			}
			$items[] = Payload::build( $product, $settings );
			$pids[]  = $product_id;
		}

		foreach ( array_chunk( array_keys( $items ), self::CHUNK ) as $keys ) {
			$body = array();
			foreach ( $keys as $k ) {
				$body[] = $items[ $k ];
			}
			$r = Api::request(
				'POST',
				'/items/batch',
				array(
					'query' => array( 'dry_run' => 'true' ),
					'body'  => array( 'items' => $body ),
				)
			);
			if ( ! $r['ok'] ) {
				if ( 403 === $r['status'] && 'plan_required' === $r['code'] ) {
					return new WP_Error( 'mapish_plan_required', __( 'Business connections need an active paid Mapish plan.', 'mapish-for-woocommerce' ) );
				}
				if ( 429 === $r['status'] ) {
					return new WP_Error( 'mapish_rate_limited', __( 'Mapish asked us to slow down. Try the check again in a few minutes.', 'mapish-for-woocommerce' ) );
				}
				return new WP_Error( 'mapish_dry_run_failed', __( 'Mapish could not check the products. Try again later.', 'mapish-for-woocommerce' ) );
			}
			$results = self::results_by_index( $r['data'] );
			foreach ( $keys as $i => $k ) {
				++$summary['checked'];
				$res     = isset( $results[ $i ] ) ? $results[ $i ] : null;
				$outcome = $res ? $res['outcome'] : 'failed';
				if ( ! isset( $summary['outcomes'][ $outcome ] ) ) {
					$outcome = 'failed';
				}
				++$summary['outcomes'][ $outcome ];
				if ( 'failed' === $outcome && count( $summary['errors'] ) < 50 ) {
					$summary['errors'][] = array(
						'product_id' => $pids[ $k ],
						'error'      => $res ? self::error_text( $res ) : 'no_result',
					);
				}
			}
		}
		Log::add( 'info', 'dry_run', array( 'n' => $summary['checked'] ) );
		return $summary;
	}

	/**
	 * Item job body. Runs while holding the lock.
	 */
	private static function run_items() {
		$settings = Settings::get();
		if ( State::get( 'needs_scan' ) ) {
			self::mark_many( array_merge( self::scope_ids( $settings ), self::linked_ids() ) );
			State::set( 'needs_scan', false );
		}

		$rows = self::dirty_rows( Meta::DIRTY, self::MAX_PER_RUN + 1 );
		$more = count( $rows ) > self::MAX_PER_RUN;
		$rows = array_slice( $rows, 0, self::MAX_PER_RUN, true );

		$sends      = array();
		$deletes    = array();
		$stock_soon = false;
		$status     = false;
		$sent       = 0;
		$failed     = 0;

		foreach ( $rows as $product_id => $mark ) {
			$product = wc_get_product( $product_id );
			$item_id = Meta::item_id( $product_id );
			$ok      = $product instanceof \WC_Product && Payload::should_sync( $product, $settings );
			if ( ! $ok ) {
				if ( '' !== $item_id ) {
					$deletes[] = array( $product_id, $item_id, $mark );
					continue;
				}
				if ( $product instanceof \WC_Product && Payload::in_scope( $product, $settings ) ) {
					update_post_meta( $product_id, Meta::ERROR, 'skip:' . Payload::ineligible_reason( $product ) );
				} else {
					delete_post_meta( $product_id, Meta::ERROR );
				}
				Meta::clear_mark( $product_id, Meta::DIRTY, $mark );
				continue;
			}
			$item = Payload::build( $product, $settings );
			$hash = Payload::hash( $item );
			if ( '' !== $item_id && hash_equals( (string) get_post_meta( $product_id, Meta::HASH, true ), $hash ) ) {
				Photos::queue_if_changed( $product_id, $product );
				Meta::clear_mark( $product_id, Meta::DIRTY, $mark );
				continue;
			}
			$sends[] = array(
				'id'   => $product_id,
				'mark' => $mark,
				'item' => $item,
				'hash' => $hash,
			);
		}

		$removed = 0;
		foreach ( $deletes as $d ) {
			list( $product_id, $item_id, $mark ) = $d;

			$r = Api::request( 'DELETE', '/items/' . rawurlencode( $item_id ) );
			if ( $r['ok'] || 404 === $r['status'] ) {
				Meta::forget_remote( $product_id, true );
				++$removed;
			} elseif ( self::retryable( $r ) ) {
				Scheduler::at( 'mapish_flush_items', time() + max( 1, (int) $r['retry_after'] ) );
				self::log_items( $sent, $failed, $removed );
				return;
			} elseif ( in_array( $r['status'], array( 401, 403 ), true ) ) {
				self::log_items( $sent, $failed, $removed );
				return;
			} else {
				update_post_meta( $product_id, Meta::ERROR, $r['code'] );
			}
			Meta::clear_mark( $product_id, Meta::DIRTY, $mark );
		}

		foreach ( array_chunk( $sends, self::CHUNK ) as $chunk ) {
			$r = Api::request( 'POST', '/items/batch', array( 'body' => array( 'items' => wp_list_pluck( $chunk, 'item' ) ) ) );
			if ( ! $r['ok'] ) {
				if ( self::retryable( $r ) ) {
					Scheduler::at( 'mapish_flush_items', time() + max( 1, (int) $r['retry_after'] ) );
					self::log_items( $sent, $failed, $removed );
					return;
				}
				if ( in_array( $r['status'], array( 401, 403 ), true ) ) {
					self::log_items( $sent, $failed, $removed );
					return;
				}
				// The whole batch was refused (too large or invalid): note it on each product.
				foreach ( $chunk as $row ) {
					update_post_meta( $row['id'], Meta::ERROR, $r['code'] );
					Meta::clear_mark( $row['id'], Meta::DIRTY, $row['mark'] );
					++$failed;
				}
				continue;
			}

			$results = self::results_by_index( $r['data'] );
			foreach ( $chunk as $i => $row ) {
				$product_id = $row['id'];
				$res        = isset( $results[ $i ] ) ? $results[ $i ] : null;
				$outcome    = $res ? $res['outcome'] : '';
				$new_id     = $res && isset( $res['item_id'] ) && Settings::is_uuid( $res['item_id'] ) ? strtolower( $res['item_id'] ) : '';

				if ( in_array( $outcome, array( 'created', 'updated', 'unchanged', 'held_for_review' ), true ) ) {
					if ( '' !== $new_id ) {
						update_post_meta( $product_id, Meta::ITEM_ID, $new_id );
					}
					update_post_meta( $product_id, Meta::HASH, $row['hash'] );
					delete_post_meta( $product_id, Meta::ERROR );
					// Newer API: the row carries the item status (for example pending_review for a new item
					// waiting for an admin). Older API: a created item is live.
					$row_status = ( $res && isset( $res['status'] ) && is_string( $res['status'] ) ) ? sanitize_key( $res['status'] ) : '';
					if ( '' !== $row_status && in_array( $row_status, Status::STATUSES, true ) ) {
						update_post_meta( $product_id, Meta::STATUS, $row_status );
					} elseif ( 'created' === $outcome ) {
						update_post_meta( $product_id, Meta::STATUS, 'active' );
					}
					// PENDING is a held change (such as a large price move), not the item status.
					if ( 'created' === $outcome ) {
						delete_post_meta( $product_id, Meta::PENDING );
						Holds::forget( $product_id );
					} elseif ( 'held_for_review' === $outcome ) {
						update_post_meta( $product_id, Meta::PENDING, 'yes' );
						Holds::note_sent( $product_id, isset( $row['item']['price'] ) ? $row['item']['price'] : '' );
					}
					if ( '' === (string) get_post_meta( $product_id, Meta::STATUS, true ) ) {
						$status = true;
					}
					$fresh = wc_get_product( $product_id );
					if ( $fresh instanceof \WC_Product ) {
						Photos::queue_if_changed( $product_id, $fresh );
					}
					// Upserts replace the item, so a count-less product's availability is sent again.
					if ( in_array( $outcome, array( 'created', 'updated' ), true ) ) {
						$product = wc_get_product( $product_id );
						if ( $product instanceof \WC_Product && ! Payload::tracks_count( $product ) && 'outofstock' === $product->get_stock_status() ) {
							Meta::mark_stock_dirty( $product_id );
							$stock_soon = true;
						}
					}
					++$sent;
				} else {
					update_post_meta( $product_id, Meta::ERROR, $res ? self::error_text( $res ) : 'no_result' );
					++$failed;
				}
				Meta::clear_mark( $product_id, Meta::DIRTY, $row['mark'] );
			}
		}

		self::log_items( $sent, $failed, $removed );
		if ( $stock_soon ) {
			Scheduler::soon( 'mapish_flush_stock', 5 );
		}
		if ( $status ) {
			Scheduler::soon( 'mapish_refresh_status', 60 );
		}
		if ( $more ) {
			Scheduler::soon( 'mapish_flush_items', 5 );
		}
	}

	/**
	 * Stock job body. Runs while holding the lock.
	 */
	private static function run_stock() {
		$settings = Settings::get();
		$rows     = self::dirty_rows( Meta::STOCK_DIRTY, self::STOCK_CHUNK + 1 );
		$more     = count( $rows ) > self::STOCK_CHUNK;
		$rows     = array_slice( $rows, 0, self::STOCK_CHUNK, true );
		$send     = array();
		$items    = false;

		foreach ( $rows as $product_id => $mark ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product || ! Payload::should_sync( $product, $settings ) ) {
				// Not listable: the item job takes it off Mapish if it is there.
				Meta::clear_mark( $product_id, Meta::STOCK_DIRTY, $mark );
				continue;
			}
			if ( '' === Meta::item_id( $product_id ) ) {
				// Not on Mapish yet: send the whole product, which carries the stock.
				Meta::mark_dirty( $product_id );
				Meta::clear_mark( $product_id, Meta::STOCK_DIRTY, $mark );
				$items = true;
				continue;
			}
			$send[] = array(
				'id'   => $product_id,
				'mark' => $mark,
				'row'  => array_merge( array( 'external_id' => Util::external_id( $product_id ) ), Payload::stock_row( $product ) ),
			);
		}

		if ( $send ) {
			$r = Api::request( 'POST', '/stock/batch', array( 'body' => array( 'rows' => wp_list_pluck( $send, 'row' ) ) ) );
			if ( ! $r['ok'] ) {
				if ( self::retryable( $r ) ) {
					Scheduler::at( 'mapish_flush_stock', time() + max( 1, (int) $r['retry_after'] ) );
					return;
				}
				if ( in_array( $r['status'], array( 401, 403 ), true ) ) {
					return;
				}
				foreach ( $send as $row ) {
					update_post_meta( $row['id'], Meta::ERROR, 'stock:' . $r['code'] );
					Meta::clear_mark( $row['id'], Meta::STOCK_DIRTY, $row['mark'] );
				}
			} else {
				$results = self::results_by_index( $r['data'] );
				$done    = 0;
				foreach ( $send as $i => $row ) {
					$res = isset( $results[ $i ] ) ? $results[ $i ] : null;
					if ( $res && 'failed' !== $res['outcome'] ) {
						++$done;
					} elseif ( $res && isset( $res['error']['code'] ) && 'not_found' === $res['error']['code'] ) {
						// Mapish no longer has the item: create it again.
						Meta::forget_remote( $row['id'], false );
						Meta::mark_dirty( $row['id'] );
						$items = true;
					} else {
						update_post_meta( $row['id'], Meta::ERROR, 'stock:' . ( $res ? self::error_text( $res ) : 'no_result' ) );
					}
					Meta::clear_mark( $row['id'], Meta::STOCK_DIRTY, $row['mark'] );
				}
				if ( $done ) {
					Log::add( 'info', 'stock_sent', array( 'n' => $done ) );
				}
			}
		}

		if ( $items ) {
			Scheduler::soon( 'mapish_flush_items', 5 );
		}
		if ( $more ) {
			Scheduler::soon( 'mapish_flush_stock', 5 );
		}
	}

	/**
	 * Published product ids the business chose for Mapish.
	 *
	 * @param array $settings Settings.
	 * @return int[]
	 */
	public static function scope_ids( array $settings ) {
		global $wpdb;
		switch ( $settings['scope'] ) {
			case 'all':
				// Every product type, so variable and grouped products are listed with their reason
				// (Payload::skip_reason) instead of being left out without a word.
				$ids = wc_get_products(
					array(
						'status' => 'publish',
						'limit'  => -1,
						'return' => 'ids',
					)
				);
				break;
			case 'categories':
				$ids = $settings['categories'] ? get_objects_in_term( $settings['categories'], 'product_cat' ) : array();
				break;
			default:
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup for a background job; no API returns posts by meta value without loading them.
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'yes'", Meta::SYNC ) );
		}
		$ids = is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
		sort( $ids );
		return $ids;
	}

	/**
	 * Product ids that are linked to a Mapish item.
	 *
	 * @return int[]
	 */
	public static function linked_ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Background job; result changes on every run.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", Meta::ITEM_ID ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Mark many products dirty, skipping ones already marked.
	 *
	 * @param int[] $ids Product ids.
	 */
	private static function mark_many( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is only %d placeholders, one per id.
			$have = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ($in)", array_merge( array( Meta::DIRTY ), $chunk ) ) );
			$todo = array_diff( $chunk, array_map( 'intval', (array) $have ) );
			foreach ( $todo as $product_id ) {
				Meta::mark_dirty( $product_id );
			}
		}
	}

	/**
	 * Products with a dirty mark, oldest first.
	 *
	 * @param string $key   Meta key.
	 * @param int    $limit Maximum rows.
	 * @return array product id => mark value
	 */
	public static function dirty_rows( $key, $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Work queue read; must see the latest marks.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id ASC LIMIT %d", $key, (int) $limit ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['post_id'] ] = (string) $row['meta_value'];
		}
		return $out;
	}

	/**
	 * BatchResult rows by zero-based index.
	 *
	 * @param mixed $data Response body.
	 * @return array
	 */
	private static function results_by_index( $data ) {
		$out = array();
		if ( is_array( $data ) && isset( $data['results'] ) && is_array( $data['results'] ) ) {
			foreach ( $data['results'] as $res ) {
				if ( is_array( $res ) && isset( $res['index'], $res['outcome'] ) && is_int( $res['index'] ) && is_string( $res['outcome'] ) ) {
					$out[ $res['index'] ] = $res;
				}
			}
		}
		return $out;
	}

	/**
	 * Short error text for a failed row: code and the first field.
	 *
	 * @param array $res Result row.
	 * @return string
	 */
	private static function error_text( array $res ) {
		$err  = isset( $res['error'] ) && is_array( $res['error'] ) ? $res['error'] : array();
		$code = isset( $err['code'] ) && is_string( $err['code'] ) ? sanitize_key( $err['code'] ) : 'failed';
		if ( isset( $err['errors'][0]['field'] ) && is_string( $err['errors'][0]['field'] ) ) {
			$code .= ':' . substr( preg_replace( '/[^A-Za-z0-9_.\[\]]/', '', $err['errors'][0]['field'] ), 0, 40 );
		}
		return $code;
	}

	/**
	 * Should the job try again later?
	 *
	 * @param array $r Result.
	 * @return bool
	 */
	private static function retryable( array $r ) {
		return 429 === $r['status'] || 0 === $r['status'] || $r['status'] >= 500;
	}

	/**
	 * Log what an item run did.
	 *
	 * @param int $sent    Items accepted.
	 * @param int $failed  Items refused.
	 * @param int $removed Items removed.
	 */
	private static function log_items( $sent, $failed, $removed ) {
		if ( $sent ) {
			Log::add( 'info', 'batch_sent', array( 'n' => $sent ) );
		}
		if ( $failed ) {
			Log::add( 'warning', 'items_failed', array( 'n' => $failed ) );
		}
		if ( $removed ) {
			Log::add( 'info', 'removed', array( 'n' => $removed ) );
		}
	}
}

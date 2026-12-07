<?php
/**
 * Daily full check.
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
 * Re-checks every product, and removes items on Mapish whose product is gone or no longer chosen.
 */
final class Reconcile {

	const LOCK  = 'mapish_lock_reconcile';
	const PAGES = 100;

	// Most removals one daily check schedules; the rest wait for the next check.
	const MAX_REMOVALS = 200;

	/**
	 * Run the check.
	 */
	public static function run() {
		if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		$token = Lock::acquire( self::LOCK, 1800 );
		if ( null === $token ) {
			return;
		}
		try {
			State::set( 'needs_scan', true );
			Queue::flush_items();
			self::remove_strays();
			Events::poll( true );
			State::set( 'last_reconcile', time() );
			Log::add( 'info', 'reconcile_done' );
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Queue removal of items whose product no longer belongs on Mapish.
	 */
	private static function remove_strays() {
		$settings = Settings::get();
		$cursor   = '';
		$delay    = 5;
		$removals = 0;
		for ( $page = 0; $page < self::PAGES; $page++ ) {
			$query = array( 'limit' => Api::PAGE_SIZE );
			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}
			$r = Api::request( 'GET', '/items', array( 'query' => $query ) );
			if ( ! $r['ok'] || ! is_array( $r['data'] ) ) {
				return;
			}
			$data = isset( $r['data']['data'] ) && is_array( $r['data']['data'] ) ? $r['data']['data'] : array();
			foreach ( $data as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! Settings::is_uuid( $item['id'] ) ) {
					continue;
				}
				if ( isset( $item['status'] ) && 'removed' === $item['status'] ) {
					continue;
				}
				$product_id = Util::product_id_from_external( isset( $item['external_id'] ) ? $item['external_id'] : '' );
				if ( ! $product_id ) {
					continue; // Not one of ours.
				}
				$product = wc_get_product( $product_id );
				$keep    = $product instanceof \WC_Product && Payload::should_sync( $product, $settings );
				if ( ! $keep ) {
					Scheduler::remove_later( $item['id'], $delay );
					$delay += 2;
					if ( ++$removals >= self::MAX_REMOVALS ) {
						Log::add( 'warning', 'removals_capped', array( 'n' => $removals ) );
						return;
					}
				}
			}
			$next   = isset( $r['data']['next_cursor'] ) && is_string( $r['data']['next_cursor'] ) ? $r['data']['next_cursor'] : '';
			$cursor = preg_match( '/^[A-Za-z0-9._~=-]{1,512}$/', $next ) ? $next : '';
			if ( '' === $cursor ) {
				return;
			}
		}
	}
}

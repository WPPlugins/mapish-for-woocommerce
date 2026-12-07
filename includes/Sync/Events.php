<?php
/**
 * Reads Mapish events (statuses, held changes, photo checks) and stores them on the products.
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

/**
 * Polls GET /events with a stored cursor. This plugin has no inbound endpoint: it asks Mapish when
 * the nightly check runs and when the plugin page opens. For each event about an item or a photo
 * it reads that item and stores its status, held price change and photo checks.
 */
final class Events {

	const LOCK     = 'mapish_lock_events';
	const LOCK_TTL = 300;
	const PAGES    = 10;
	const ITEMS    = 50;
	const MIN_GAP  = 60; // Seconds between polls when the page is opened often.
	const SCOPE    = 'events:read';
	const TYPES    = array( 'item.approved', 'item.rejected', 'item.held', 'item.sold_out', 'item.expired', 'photo.approved', 'photo.rejected' );

	/**
	 * Read new events.
	 *
	 * @param bool $force Ignore the minimum gap between polls.
	 * @return int Products changed.
	 */
	public static function poll( $force = false ) {
		if ( ! Connection::is_connected() || 'connected' !== Connection::status() || ! self::allowed() ) {
			return 0;
		}
		if ( ! $force && time() - (int) State::get( 'events_at', 0 ) < self::MIN_GAP ) {
			return 0;
		}
		$token = Lock::acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			return 0;
		}
		try {
			return self::run();
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Does the connection have the scope to read events? Connections made before the scope existed
	 * rely on the hourly status check until they are reconnected.
	 *
	 * @return bool
	 */
	public static function allowed() {
		$c = Connection::data();
		return is_array( $c ) && isset( $c['scopes'] ) && is_array( $c['scopes'] ) && in_array( self::SCOPE, $c['scopes'], true );
	}

	/**
	 * Poll body. Runs while holding the lock.
	 *
	 * @return int
	 */
	private static function run() {
		State::set( 'events_at', time() );
		$cursor = (string) State::get( 'events_cursor', '' );
		if ( '' !== $cursor && ! preg_match( '/^[A-Za-z0-9._~=-]{1,512}$/', $cursor ) ) {
			$cursor = '';
		}
		$items = array();
		$me    = false;
		for ( $page = 0; $page < self::PAGES; $page++ ) {
			$query = array( 'limit' => Api::PAGE_SIZE );
			if ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}
			$r = Api::request( 'GET', '/events', array( 'query' => $query ) );
			if ( ! $r['ok'] || ! is_array( $r['data'] ) ) {
				break; // The cursor stays where it was; the next poll tries again.
			}
			$data = isset( $r['data']['data'] ) && is_array( $r['data']['data'] ) ? $r['data']['data'] : array();
			foreach ( $data as $event ) {
				if ( ! is_array( $event ) || ! isset( $event['type'] ) || ! is_string( $event['type'] ) ) {
					continue;
				}
				$payload = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
				if ( in_array( $event['type'], self::TYPES, true ) ) {
					$id = self::item_ref( $payload );
					if ( '' !== $id ) {
						$items[ $id ] = isset( $payload['reason'] ) && is_string( $payload['reason'] ) ? substr( sanitize_text_field( $payload['reason'] ), 0, 200 ) : '';
					}
				} elseif ( 0 === strpos( $event['type'], 'connection.' ) ) {
					$me = true;
				}
			}
			$next = isset( $r['data']['next_cursor'] ) && is_string( $r['data']['next_cursor'] ) ? $r['data']['next_cursor'] : '';
			if ( ! preg_match( '/^[A-Za-z0-9._~=-]{1,512}$/', $next ) ) {
				break; // Last page. The cursor stays so the next poll starts after the last event read.
			}
			$cursor = $next;
			State::set( 'events_cursor', $cursor );
		}

		$changed = 0;
		if ( $me ) {
			$r = Api::request( 'GET', '/me' );
			if ( $r['ok'] && is_array( $r['data'] ) ) {
				Connection::apply_me( $r['data'] );
			}
		}
		$n = 0;
		foreach ( $items as $ref => $reason ) {
			if ( ++$n > self::ITEMS ) {
				Scheduler::soon( 'mapish_refresh_status', 30 ); // The hourly scan picks up the rest.
				break;
			}
			$r = Api::request( 'GET', '/items/' . rawurlencode( (string) $ref ) );
			if ( $r['ok'] && is_array( $r['data'] ) ) {
				$changed += Status::apply_item( $r['data'], $reason );
			} elseif ( ! $r['ok'] && 404 !== $r['status'] ) {
				break;
			}
		}
		if ( $changed ) {
			Log::add( 'info', 'events_applied', array( 'n' => $changed ) );
		}
		return $changed;
	}

	/**
	 * Mapish item id named in an event.
	 *
	 * @param array $data Event data.
	 * @return string Item id, or empty.
	 */
	private static function item_ref( array $data ) {
		foreach ( array( 'item_id', 'item' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && Settings::is_uuid( $data[ $key ] ) ) {
				return strtolower( $data[ $key ] );
			}
			if ( isset( $data[ $key ]['id'] ) && is_string( $data[ $key ]['id'] ) && Settings::is_uuid( $data[ $key ]['id'] ) ) {
				return strtolower( $data[ $key ]['id'] );
			}
		}
		return '';
	}
}

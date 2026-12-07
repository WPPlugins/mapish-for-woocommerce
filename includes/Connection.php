<?php
/**
 * The stored connection to Mapish.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One connection per site, kept in the mapish_connection option (not autoloaded). The API key is
 * stored encrypted; only its public id part is kept in clear for display.
 */
final class Connection {

	const OPTION = 'mapish_connection';

	const KEY_PATTERN = '/^mpk_live_[a-z0-9]{8}_[A-Za-z0-9]{43}$/';

	const STATUSES = array( 'connected', 'reconnect_needed', 'plan_required', 'paused' );

	// Reported by status() when the key was stored on another site address (a staging copy, say).
	const SITE_MOVED = 'site_moved';

	/**
	 * Raw stored record.
	 *
	 * @return array|null
	 */
	public static function data() {
		$c = get_option( self::OPTION, null );
		return is_array( $c ) && ! empty( $c['key'] ) ? $c : null;
	}

	/**
	 * Is a connection stored (whatever its state)?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return null !== self::data();
	}

	/**
	 * One of connected, reconnect_needed, plan_required, paused, site_moved, disconnected.
	 *
	 * @return string
	 */
	public static function status() {
		$c = self::data();
		if ( null === $c ) {
			return 'disconnected';
		}
		if ( ! self::same_site( $c ) ) {
			return self::SITE_MOVED;
		}
		return isset( $c['status'] ) && in_array( $c['status'], self::STATUSES, true ) ? $c['status'] : 'reconnect_needed';
	}

	/**
	 * This site's address (host, port and path), hashed. It is stored with the key, so a copy of
	 * the database on another address, such as a staging or development copy, never uses the key.
	 *
	 * @return string
	 */
	public static function site_id() {
		$home = wp_parse_url( (string) get_option( 'home' ) );
		$home = is_array( $home ) ? $home : array();
		$host = isset( $home['host'] ) ? strtolower( $home['host'] ) : '';
		$port = isset( $home['port'] ) ? ':' . (int) $home['port'] : '';
		$path = isset( $home['path'] ) ? untrailingslashit( $home['path'] ) : '';
		return hash( 'sha256', $host . $port . $path );
	}

	/**
	 * Was the key stored on this site's address? A record without an address is treated like a
	 * copy: nothing is sent until a site administrator connects again here.
	 *
	 * @param array $c Stored record.
	 * @return bool
	 */
	private static function same_site( array $c ) {
		return isset( $c['site'] ) && is_string( $c['site'] ) && '' !== $c['site'] && hash_equals( $c['site'], self::site_id() );
	}

	/**
	 * Is this a copy of the site on another address? Then nothing is sent and the key is never
	 * revoked from here, because the original site still uses it.
	 *
	 * @return bool
	 */
	public static function site_moved() {
		return self::SITE_MOVED === self::status();
	}

	/**
	 * Can the plugin send real changes right now?
	 *
	 * @return bool
	 */
	public static function can_write() {
		$c = self::data();
		return null !== $c && 'connected' === self::status();
	}

	/**
	 * Save a new key, replacing any previous connection.
	 *
	 * @param string $key           API key.
	 * @param string $connection_id Connection id from Mapish, if known.
	 * @param int    $user_id       Who connected.
	 * @return string|null The previous key (to revoke), if there was one and it belongs to this site.
	 */
	public static function store_key( $key, $connection_id, $user_id ) {
		$previous = self::site_moved() ? null : self::key();
		$record   = array(
			'key'           => Crypto::encrypt( $key ),
			'key_id'        => substr( $key, 0, 17 ),
			'connection_id' => Settings::is_uuid( $connection_id ) ? strtolower( $connection_id ) : '',
			'site'          => self::site_id(),
			'status'        => 'connected',
			'mode'          => 'live',
			'remote_status' => '',
			'pause_reason'  => '',
			'business'      => array(
				'id'   => '',
				'name' => '',
			),
			'locations'     => array(),
			'scopes'        => array(),
			'limits'        => array(),
			'connected_at'  => time(),
			'connected_by'  => (int) $user_id,
			'checked_at'    => 0,
		);
		update_option( self::OPTION, $record, false );
		return $previous;
	}

	/**
	 * The decrypted API key.
	 *
	 * @return string|null
	 */
	public static function key() {
		$c = self::data();
		if ( null === $c ) {
			return null;
		}
		$key = Crypto::decrypt( $c['key'] );
		return ( is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) ) ? $key : null;
	}

	/**
	 * Change the local status and log it when it changes.
	 *
	 * @param string $status One of self::STATUSES.
	 */
	public static function set_status( $status ) {
		$c = self::data();
		if ( null === $c || ! in_array( $status, self::STATUSES, true ) || self::site_moved() ) {
			return;
		}
		$before      = self::status();
		$c['status'] = $status;
		update_option( self::OPTION, $c, false );
		if ( $before === $status ) {
			return;
		}
		if ( 'connected' === $status ) {
			Log::add( 'info', 'resumed' );
			Sync\Scheduler::soon( 'mapish_flush_items', 5 );
			Sync\Scheduler::soon( 'mapish_flush_stock', 10 );
		} else {
			Log::add( 'warning', $status );
		}
	}

	/**
	 * Apply what GET /me returned.
	 *
	 * @param array $me Response body.
	 */
	public static function apply_me( array $me ) {
		$c = self::data();
		if ( null === $c ) {
			return;
		}
		if ( isset( $me['id'] ) && Settings::is_uuid( $me['id'] ) ) {
			$c['connection_id'] = strtolower( $me['id'] );
		}
		if ( isset( $me['business'] ) && is_array( $me['business'] ) ) {
			$c['business'] = array(
				'id'   => isset( $me['business']['id'] ) && Settings::is_uuid( $me['business']['id'] ) ? strtolower( $me['business']['id'] ) : '',
				'name' => isset( $me['business']['name'] ) ? substr( sanitize_text_field( (string) $me['business']['name'] ), 0, 120 ) : '',
			);
		}
		$locations = array();
		if ( isset( $me['locations'] ) && is_array( $me['locations'] ) ) {
			foreach ( $me['locations'] as $loc ) {
				if ( is_array( $loc ) && isset( $loc['id'] ) && Settings::is_uuid( $loc['id'] ) ) {
					$locations[] = array(
						'id'   => strtolower( $loc['id'] ),
						'name' => isset( $loc['name'] ) ? substr( sanitize_text_field( (string) $loc['name'] ), 0, 120 ) : '',
					);
				}
			}
		}
		$c['locations'] = $locations;
		$c['scopes']    = isset( $me['scopes'] ) && is_array( $me['scopes'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', $me['scopes'] ) ) ) : array();
		$remote         = isset( $me['status'] ) ? sanitize_key( (string) $me['status'] ) : '';
		$reason         = isset( $me['pause_reason'] ) && is_string( $me['pause_reason'] ) ? sanitize_key( $me['pause_reason'] ) : '';

		$c['remote_status'] = $remote;
		$c['pause_reason']  = $reason;
		$c['limits']        = array();
		if ( isset( $me['limits'] ) && is_array( $me['limits'] ) ) {
			$c['limits'] = array(
				'plan'         => isset( $me['limits']['plan'] ) ? substr( sanitize_text_field( (string) $me['limits']['plan'] ), 0, 40 ) : '',
				'synced_items' => isset( $me['limits']['synced_items'] ) ? (int) $me['limits']['synced_items'] : 0,
			);
		}
		$c['checked_at'] = time();
		update_option( self::OPTION, $c, false );

		// Drop chosen locations that are no longer on the connection.
		$settings = Settings::get();
		if ( $settings['location_ids'] ) {
			$valid = wp_list_pluck( $locations, 'id' );
			$keep  = array_values( array_intersect( $settings['location_ids'], $valid ) );
			if ( $keep !== $settings['location_ids'] ) {
				Settings::update( array( 'location_ids' => $keep ) );
			}
		}

		if ( 'revoked' === $remote ) {
			self::set_status( 'reconnect_needed' );
		} elseif ( 'paused' === $remote ) {
			self::set_status( 'plan_required' === $reason ? 'plan_required' : 'paused' );
		} elseif ( in_array( $remote, array( 'active', 'pending_review' ), true ) ) {
			self::set_status( 'connected' );
		}
	}

	/**
	 * Forget the connection on this site.
	 */
	public static function forget() {
		delete_option( self::OPTION );
	}
}

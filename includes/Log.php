<?php
/**
 * Short activity log shown on the Mapish settings screen.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the last 100 events as codes plus a few numbers or short labels. Never stores keys, codes
 * from the connect flow, or customer data.
 */
final class Log {

	const OPTION = 'mapish_log';
	const MAX    = 100;

	/**
	 * Record an event.
	 *
	 * @param string $level info, warning or error.
	 * @param string $event Event code (see describe()).
	 * @param array  $data  Small scalar values.
	 */
	public static function add( $level, $event, array $data = array() ) {
		$clean = array();
		foreach ( $data as $k => $v ) {
			if ( is_int( $v ) || is_float( $v ) ) {
				$clean[ sanitize_key( $k ) ] = $v;
			} elseif ( is_string( $v ) ) {
				$clean[ sanitize_key( $k ) ] = substr( sanitize_text_field( $v ), 0, 160 );
			}
		}
		$log = get_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				't'     => time(),
				'level' => in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info',
				'event' => sanitize_key( $event ),
				'data'  => $clean,
			)
		);
		update_option( self::OPTION, array_slice( $log, 0, self::MAX ), false );
	}

	/**
	 * Recent entries, newest first.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function recent( $limit = 50 ) {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? array_slice( $log, 0, max( 1, (int) $limit ) ) : array();
	}

	/**
	 * Human-readable text for an entry.
	 *
	 * @param array $entry Log entry.
	 * @return string Plain text (escape on output).
	 */
	public static function describe( array $entry ) {
		$d = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();
		$n = isset( $d['n'] ) ? (int) $d['n'] : 0;
		$s = isset( $d['s'] ) ? (string) $d['s'] : '';
		switch ( isset( $entry['event'] ) ? $entry['event'] : '' ) {
			case 'connected':
				/* translators: %s: business name on Mapish. */
				return sprintf( __( 'Connected to Mapish as %s.', 'mapish-for-woocommerce' ), $s );
			case 'disconnected':
				return __( 'Disconnected from Mapish. The key was revoked.', 'mapish-for-woocommerce' );
			case 'disconnected_local':
				return __( 'Disconnected on this site. Mapish could not be reached to revoke the key; revoke it in the Mapish business portal.', 'mapish-for-woocommerce' );
			case 'disconnected_copy':
				return __( 'Disconnected on this copy of the site. The key was not revoked, because the original site still uses it.', 'mapish-for-woocommerce' );
			case 'connect_failed':
				/* translators: 1: reason in plain words, 2: short error code. */
				return sprintf( __( 'Connecting to Mapish failed: %1$s (%2$s).', 'mapish-for-woocommerce' ), Admin\Labels::code_text( $s ), $s );
			case 'reconnect_needed':
				return __( 'Mapish did not accept the key. Connect again to keep syncing.', 'mapish-for-woocommerce' );
			case 'key_unreadable':
				return __( 'The stored key could not be read on this site (the security keys may have changed). Connect again.', 'mapish-for-woocommerce' );
			case 'plan_required':
				return __( 'Sync paused: business connections need an active paid Mapish plan.', 'mapish-for-woocommerce' );
			case 'paused':
				return __( 'Sync paused: the connection is paused on Mapish.', 'mapish-for-woocommerce' );
			case 'resumed':
				return __( 'The connection is active again. Sync resumed.', 'mapish-for-woocommerce' );
			case 'sync_on':
				return __( 'Sync switched on.', 'mapish-for-woocommerce' );
			case 'sync_off':
				return __( 'Sync switched off.', 'mapish-for-woocommerce' );
			case 'batch_sent':
				/* translators: %d: number of products. */
				return sprintf( _n( 'Sent %d product to Mapish.', 'Sent %d products to Mapish.', $n, 'mapish-for-woocommerce' ), $n );
			case 'items_failed':
				/* translators: %d: number of products. */
				return sprintf( _n( 'Mapish could not accept %d product. See the product list for details.', 'Mapish could not accept %d products. See the product list for details.', $n, 'mapish-for-woocommerce' ), $n );
			case 'stock_sent':
				/* translators: %d: number of stock updates. */
				return sprintf( _n( 'Sent %d stock update.', 'Sent %d stock updates.', $n, 'mapish-for-woocommerce' ), $n );
			case 'removed':
				/* translators: %d: number of items. */
				return sprintf( _n( 'Removed %d item from Mapish.', 'Removed %d items from Mapish.', $n, 'mapish-for-woocommerce' ), $n );
			case 'rate_limited':
				/* translators: %d: seconds. */
				return sprintf( _n( 'Mapish asked to slow down. Trying again in %d second.', 'Mapish asked to slow down. Trying again in %d seconds.', $n, 'mapish-for-woocommerce' ), $n );
			case 'server_error':
				/* translators: %d: seconds. */
				return sprintf( _n( 'Mapish could not be reached. Trying again in %d second.', 'Mapish could not be reached. Trying again in %d seconds.', $n, 'mapish-for-woocommerce' ), $n );
			case 'request_rejected':
				/* translators: 1: reason in plain words, 2: short error code. */
				return sprintf( __( 'Mapish rejected a request: %1$s (%2$s).', 'mapish-for-woocommerce' ), Admin\Labels::code_text( $s ), $s );
			case 'status_refreshed':
				/* translators: %d: number of items. */
				return sprintf( _n( 'Checked item status: %d item changed.', 'Checked item status: %d items changed.', $n, 'mapish-for-woocommerce' ), $n );
			case 'events_applied':
				/* translators: %d: number of products. */
				return sprintf( _n( 'Read news from Mapish: %d product changed.', 'Read news from Mapish: %d products changed.', $n, 'mapish-for-woocommerce' ), $n );
			case 'price_held':
				/* translators: 1: product id, 2: price Mapish shows, 3: new price that is waiting. */
				return sprintf( __( 'Product %1$d: price change held by Mapish, %2$s → %3$s. The old price stays live until the business owner decides in the Mapish business portal.', 'mapish-for-woocommerce' ), isset( $d['id'] ) ? (int) $d['id'] : 0, isset( $d['o'] ) ? (string) $d['o'] : '', isset( $d['n'] ) ? (string) $d['n'] : '' );
			case 'price_approved':
				/* translators: 1: product id, 2: price now on Mapish. */
				return sprintf( __( 'Product %1$d: price change approved. Mapish now shows %2$s.', 'mapish-for-woocommerce' ), isset( $d['id'] ) ? (int) $d['id'] : 0, isset( $d['n'] ) ? (string) $d['n'] : '' );
			case 'price_kept':
				/* translators: 1: product id, 2: price Mapish kept. */
				return sprintf( __( 'Product %1$d: Mapish kept the old price (%2$s). Your website price was not changed.', 'mapish-for-woocommerce' ), isset( $d['id'] ) ? (int) $d['id'] : 0, isset( $d['o'] ) ? (string) $d['o'] : '' );
			case 'price_expired':
				/* translators: 1: product id, 2: price Mapish kept. */
				return sprintf( __( 'Product %1$d: not approved in 14 days. The price change was dropped and Mapish kept the old price (%2$s).', 'mapish-for-woocommerce' ), isset( $d['id'] ) ? (int) $d['id'] : 0, isset( $d['o'] ) ? (string) $d['o'] : '' );
			case 'photos_sent':
				/* translators: %d: number of products. */
				return sprintf( _n( 'Updated the photos of %d product on Mapish.', 'Updated the photos of %d products on Mapish.', $n, 'mapish-for-woocommerce' ), $n );
			case 'reconcile_done':
				return __( 'Nightly check finished.', 'mapish-for-woocommerce' );
			case 'removals_capped':
				/* translators: %d: number of items. */
				return sprintf( _n( 'The daily check queued %d item for removal and left the rest for the next check.', 'The daily check queued %d items for removal and left the rest for the next check.', $n, 'mapish-for-woocommerce' ), $n );
			case 'dry_run':
				/* translators: %d: number of products. */
				return sprintf( _n( 'Dry run checked %d product. Nothing was changed.', 'Dry run checked %d products. Nothing was changed.', $n, 'mapish-for-woocommerce' ), $n );
			default:
				return __( 'Event recorded.', 'mapish-for-woocommerce' );
		}
	}
}

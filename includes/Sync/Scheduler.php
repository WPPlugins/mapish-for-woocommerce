<?php
/**
 * Background jobs through Action Scheduler (bundled with WooCommerce).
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
 * All jobs are in the "mapish" group.
 */
final class Scheduler {

	const GROUP = 'mapish';

	const HOOKS = array( 'mapish_flush_items', 'mapish_flush_stock', 'mapish_remove_item', 'mapish_reconcile', 'mapish_refresh_status', 'mapish_flush_photos', 'mapish_check_held' );

	/**
	 * Hook the job handlers.
	 */
	public static function register() {
		add_action( 'mapish_flush_items', array( Queue::class, 'flush_items' ), 10, 0 );
		add_action( 'mapish_flush_stock', array( Queue::class, 'flush_stock' ), 10, 0 );
		add_action( 'mapish_remove_item', array( Queue::class, 'remove_item' ), 10, 1 );
		add_action( 'mapish_reconcile', array( Reconcile::class, 'run' ), 10, 0 );
		add_action( 'mapish_refresh_status', array( Status::class, 'refresh' ), 10, 0 );
		add_action( 'mapish_flush_photos', array( Photos::class, 'flush' ), 10, 0 );
		add_action( 'mapish_check_held', array( Holds::class, 'check' ), 10, 0 );
	}

	/**
	 * Is a job already waiting to run (not counting one that is running now)?
	 *
	 * @param string $hook Hook.
	 * @param array  $args Arguments, or null for any.
	 * @return bool
	 */
	private static function pending( $hook, $args = null ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		$query = array(
			'hook'     => $hook,
			'group'    => self::GROUP,
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);
		if ( null !== $args ) {
			$query['args'] = $args;
		}
		return (bool) as_get_scheduled_actions( $query, 'ids' );
	}

	/**
	 * Run a job soon, unless one is already waiting.
	 *
	 * @param string $hook  Hook.
	 * @param int    $delay Seconds from now.
	 */
	public static function soon( $hook, $delay = 5 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! in_array( $hook, self::HOOKS, true ) ) {
			return;
		}
		if ( self::pending( $hook ) ) {
			return;
		}
		as_schedule_single_action( time() + max( 0, (int) $delay ), $hook, array(), self::GROUP );
	}

	/**
	 * Run a job at a set time, replacing any waiting run (used for back-off).
	 *
	 * @param string $hook Hook.
	 * @param int    $ts   Unix time.
	 */
	public static function at( $hook, $ts ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! in_array( $hook, self::HOOKS, true ) ) {
			return;
		}
		self::cancel_pending( $hook );
		as_schedule_single_action( (int) $ts, $hook, array(), self::GROUP );
	}

	/**
	 * Remove an item from Mapish later.
	 *
	 * @param string $item_id Mapish item id.
	 * @param int    $delay   Seconds from now.
	 */
	public static function remove_later( $item_id, $delay = 20 ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! Settings::is_uuid( $item_id ) ) {
			return;
		}
		$args = array( strtolower( $item_id ) );
		if ( self::pending( 'mapish_remove_item', $args ) ) {
			return;
		}
		as_schedule_single_action( time() + max( 0, (int) $delay ), 'mapish_remove_item', $args, self::GROUP );
	}

	/**
	 * Daily reconcile and hourly status refresh, while connected and syncing.
	 */
	public static function ensure_recurring() {
		Holds::ensure_check(); // Every 15 minutes while any price change is held.
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! Connection::is_connected() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		// as_next_scheduled_action() also counts a run in progress, which reschedules itself.
		if ( false === as_next_scheduled_action( 'mapish_reconcile', null, self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'mapish_reconcile', array(), self::GROUP );
		}
		if ( false === as_next_scheduled_action( 'mapish_refresh_status', null, self::GROUP ) ) {
			as_schedule_recurring_action( time() + 10 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 'mapish_refresh_status', array(), self::GROUP );
		}
	}

	/**
	 * Stop syncing jobs. Removals already waiting still run so deleted products leave Mapish.
	 */
	public static function clear_pending() {
		foreach ( array( 'mapish_flush_items', 'mapish_flush_stock', 'mapish_flush_photos', 'mapish_reconcile', 'mapish_refresh_status', 'mapish_check_held' ) as $hook ) {
			self::cancel_pending( $hook );
		}
	}

	/**
	 * Remove every job (deactivate, disconnect, uninstall).
	 */
	public static function clear_all() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		foreach ( self::HOOKS as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Cancel waiting runs of one hook (any arguments).
	 *
	 * @param string $hook Hook.
	 */
	private static function cancel_pending( $hook ) {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		as_unschedule_all_actions( $hook, array(), self::GROUP );
	}
}

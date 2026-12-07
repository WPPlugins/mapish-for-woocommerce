<?php
/**
 * Uninstall: always remove the key and scheduled jobs; remove settings, the log and product data
 * only when the business chose "Delete ... when the plugin is deleted". On a multisite network every
 * site is cleaned, so no site keeps a working key.
 *
 * The disconnect request hides the items on Mapish: they return on reconnect within 30 days, are archived
 * for 30 more, then deleted.
 *
 * @package Mapish
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! defined( 'MAPISH_PLUGIN_VERSION' ) ) {
	define( 'MAPISH_PLUGIN_VERSION', '1.1.0' );
}
if ( ! defined( 'MAPISH_PLUGIN_FILE' ) ) {
	define( 'MAPISH_PLUGIN_FILE', __DIR__ . '/mapish-for-woocommerce.php' );
}
if ( ! defined( 'MAPISH_PLUGIN_DIR' ) ) {
	define( 'MAPISH_PLUGIN_DIR', __DIR__ . '/' );
}
require_once __DIR__ . '/includes/autoload.php';

/**
 * Clean the current site.
 *
 * @return bool True when this site keeps nothing back (no settings, or it chose to delete its data).
 */
function mapish_uninstall_site() {
	$settings = get_option( 'mapish_settings', array() );
	$delete   = is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );
	$keeps    = is_array( $settings ) && ! empty( $settings ) && ! $delete;

	// Revoke the key on Mapish first (best effort), so a deleted plugin leaves no working key
	// behind. On a copy of the site (another address) the key is only forgotten here.
	if ( false !== get_option( 'mapish_connection', false ) && class_exists( '\Mapish\Plugin\Connect' ) ) {
		\Mapish\Plugin\Connect::disconnect();
	}

	// The key and connect attempts are always removed: they are secrets and useless without the plugin.
	delete_option( 'mapish_connection' );
	delete_option( 'mapish_oauth_pending' );
	delete_option( 'mapish_sync_state' );
	foreach ( array( 'mapish_lock_flush', 'mapish_lock_reconcile', 'mapish_lock_status', 'mapish_lock_photos', 'mapish_lock_events' ) as $lock ) {
		delete_option( $lock );
	}

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'mapish_flush_items', 'mapish_flush_stock', 'mapish_remove_item', 'mapish_reconcile', 'mapish_refresh_status', 'mapish_flush_photos', 'mapish_check_held' ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	// Sync bookkeeping on products is removed either way. The "Show on Mapish" choice stays unless the business asked to delete data.
	foreach ( array( '_mapish_item_id', '_mapish_hash', '_mapish_status', '_mapish_error', '_mapish_note', '_mapish_pending', '_mapish_held', '_mapish_kept', '_mapish_dirty', '_mapish_stock_dirty', '_mapish_photos', '_mapish_photos_sig', '_mapish_photos_dirty' ) as $meta ) {
		delete_post_meta_by_key( $meta );
	}

	if ( $delete ) {
		delete_option( 'mapish_settings' );
		delete_option( 'mapish_log' );
		delete_post_meta_by_key( '_mapish_sync' );
	}
	return ! $keeps;
}

// User meta is shared by the whole network, so it is removed once, and only when no site kept its data.
$mapish_clear_users = true;
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $mapish_site_id ) {
		switch_to_blog( (int) $mapish_site_id );
		$mapish_clear_users = mapish_uninstall_site() && $mapish_clear_users;
		restore_current_blog();
	}
} else {
	$mapish_clear_users = mapish_uninstall_site();
}

if ( $mapish_clear_users ) {
	delete_metadata( 'user', 0, 'mapish_last_dry_run', '', true );
	delete_metadata( 'user', 0, 'mapish_dismissed_notice', '', true );
}

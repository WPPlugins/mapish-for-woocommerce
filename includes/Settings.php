<?php
/**
 * Plugin settings.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings stored in the mapish_settings option. Sync is off until an administrator turns it on.
 */
final class Settings {

	const OPTION = 'mapish_settings';

	const SCOPES = array( 'selected', 'categories', 'all' );

	const CATEGORIES = array(
		'coffee',
		'hot_food',
		'snack',
		'drink',
		'groceries',
		'car_care',
		'vehicle',
		'cars',
		'suvs',
		'utes_vans',
		'ev_hybrid',
		'motorbikes',
		'trucks',
		'rental_economy',
		'rental_compact',
		'rental_suv',
		'rental_people_mover',
		'rental_van',
		'rental_luxury',
		'plumbing',
		'electrical',
		'building',
		'painting',
		'garden',
		'cleaning',
		'farm',
		'repairs',
		'personal_care',
		'other',
	);

	/**
	 * Keys whose change means every product has to be checked again.
	 */
	const RESCAN_KEYS = array( 'sync_enabled', 'scope', 'categories', 'location_ids', 'category_map', 'default_category', 'send_description', 'send_link' );

	/**
	 * Defaults. Nothing is sent to Mapish until sync_enabled is switched on.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'sync_enabled'             => false,
			'scope'                    => 'selected',
			'categories'               => array(),
			'location_ids'             => array(),
			'category_map'             => array(),
			'default_category'         => 'other',
			'send_description'         => true,
			'send_link'                => true,
			'delete_data_on_uninstall' => false,
		);
	}

	/**
	 * Current settings merged over the defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return self::sanitize( array_merge( self::defaults(), $stored ) );
	}

	/**
	 * Change some settings.
	 *
	 * @param array $patch Keys to change.
	 */
	public static function update( array $patch ) {
		$old = self::get();
		$new = self::sanitize( array_merge( $old, array_intersect_key( $patch, self::defaults() ) ) );
		update_option( self::OPTION, $new, false );

		$rescan = false;
		foreach ( self::RESCAN_KEYS as $key ) {
			if ( $old[ $key ] !== $new[ $key ] ) {
				$rescan = true;
				break;
			}
		}
		if ( $rescan && $new['sync_enabled'] ) {
			Sync\State::set( 'needs_scan', true );
			Sync\Scheduler::soon( 'mapish_flush_items', 5 );
			Sync\Scheduler::ensure_recurring();
		}
		if ( ! $new['sync_enabled'] && $old['sync_enabled'] ) {
			Sync\Scheduler::clear_pending();
		}
		if ( $old['sync_enabled'] !== $new['sync_enabled'] ) {
			Log::add( 'info', $new['sync_enabled'] ? 'sync_on' : 'sync_off' );
		}
	}

	/**
	 * Clean every value against its allowed shape.
	 *
	 * @param array $s Raw settings.
	 * @return array
	 */
	public static function sanitize( array $s ) {
		$d   = self::defaults();
		$out = array();

		$out['sync_enabled']             = true === $s['sync_enabled'] || 1 === $s['sync_enabled'] || '1' === $s['sync_enabled'];
		$out['scope']                    = in_array( $s['scope'], self::SCOPES, true ) ? $s['scope'] : $d['scope'];
		$out['send_description']         = (bool) $s['send_description'];
		$out['send_link']                = (bool) $s['send_link'];
		$out['delete_data_on_uninstall'] = (bool) $s['delete_data_on_uninstall'];
		$out['default_category']         = in_array( $s['default_category'], self::CATEGORIES, true ) ? $s['default_category'] : 'other';

		$cats = array();
		foreach ( (array) $s['categories'] as $term_id ) {
			$term_id = absint( $term_id );
			if ( $term_id > 0 ) {
				$cats[] = $term_id;
			}
		}
		$cats = array_values( array_unique( $cats ) );
		sort( $cats );
		$out['categories'] = $cats;

		$locs = array();
		foreach ( (array) $s['location_ids'] as $id ) {
			$id = strtolower( (string) $id );
			if ( self::is_uuid( $id ) ) {
				$locs[] = $id;
			}
		}
		$locs = array_values( array_unique( $locs ) );
		sort( $locs );
		$out['location_ids'] = $locs;

		$map = array();
		foreach ( (array) $s['category_map'] as $term_id => $category ) {
			$term_id = absint( $term_id );
			if ( $term_id > 0 && is_string( $category ) && in_array( $category, self::CATEGORIES, true ) ) {
				$map[ $term_id ] = $category;
			}
		}
		ksort( $map );
		$out['category_map'] = $map;

		return $out;
	}

	/**
	 * UUID check (any version).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_uuid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value );
	}
}

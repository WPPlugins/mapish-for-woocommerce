<?php
/**
 * Sends product pictures to Mapish.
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
 * The product's main image and gallery images (up to five) are uploaded once each. What was sent
 * is kept in product meta, so a picture is never sent twice and a picture the business removes is
 * removed from Mapish too. Photos run through Mapish's automatic photo check before they show.
 */
final class Photos {

	const MAX      = 5;
	const MAX_SIZE = 8388608; // 8 MB, the limit on Mapish.
	const TYPES    = array( 'image/jpeg', 'image/png', 'image/webp' );
	const LOCK     = 'mapish_lock_photos';
	const LOCK_TTL = 900;
	const PER_RUN  = 15;

	/**
	 * Pictures the product has now: main image first, then the gallery, no repeats, at most five.
	 *
	 * @param \WC_Product $product Product.
	 * @return array List of array( 'a' => attachment id, 'f' => fingerprint ).
	 */
	public static function wanted( $product ) {
		$ids = array_merge( array( (int) $product->get_image_id() ), array_map( 'intval', $product->get_gallery_image_ids() ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( $id < 1 || isset( $out[ $id ] ) || 'attachment' !== get_post_type( $id ) ) {
				continue;
			}
			$path       = get_attached_file( $id );
			$size       = is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0;
			$out[ $id ] = array(
				'a' => $id,
				'f' => $id . '-' . $size,
			);
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return array_values( $out );
	}

	/**
	 * Short fingerprint of the pictures a product has now.
	 *
	 * @param array $wanted Result of wanted().
	 * @return string
	 */
	public static function signature( array $wanted ) {
		return hash( 'sha256', implode( ',', wp_list_pluck( $wanted, 'f' ) ) );
	}

	/**
	 * What was sent for a product.
	 *
	 * @param int $product_id Product id.
	 * @return array List of array( 'a', 'f', 'p' photo id or '', 's' status, 'e' error code ).
	 */
	public static function sent( $product_id ) {
		$v   = get_post_meta( (int) $product_id, Meta::PHOTOS, true );
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $e ) {
			if ( is_array( $e ) && isset( $e['a'], $e['f'] ) ) {
				$out[] = array(
					'a' => (int) $e['a'],
					'f' => (string) $e['f'],
					'p' => isset( $e['p'] ) && Settings::is_uuid( $e['p'] ) ? strtolower( $e['p'] ) : '',
					's' => isset( $e['s'] ) && is_string( $e['s'] ) ? sanitize_key( $e['s'] ) : 'checking',
					'e' => isset( $e['e'] ) && is_string( $e['e'] ) ? sanitize_key( $e['e'] ) : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Queue a picture run when the product's pictures differ from what was sent.
	 *
	 * @param int         $product_id Product id.
	 * @param \WC_Product $product    Product.
	 */
	public static function queue_if_changed( $product_id, $product ) {
		if ( '' === Meta::item_id( $product_id ) || ! $product instanceof \WC_Product ) {
			return;
		}
		$wanted = self::wanted( $product );
		$sig    = self::signature( $wanted );
		if ( get_post_meta( $product_id, Meta::PHOTOS_SIG, true ) === $sig ) {
			return;
		}
		if ( ! $wanted && ! self::sent( $product_id ) ) {
			update_post_meta( $product_id, Meta::PHOTOS_SIG, $sig ); // Nothing to send and nothing to remove.
			return;
		}
		update_post_meta( $product_id, Meta::PHOTOS_DIRTY, \Mapish\Plugin\Util::mark() );
		Scheduler::soon( 'mapish_flush_photos', 10 );
	}

	/**
	 * Picture job. Sends and removes pictures for a few products per run.
	 */
	public static function flush() {
		if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
			return;
		}
		$token = Lock::acquire( self::LOCK, self::LOCK_TTL );
		if ( null === $token ) {
			Scheduler::soon( 'mapish_flush_photos', 30 );
			return;
		}
		try {
			self::run();
		} finally {
			Lock::release( self::LOCK, $token );
		}
	}

	/**
	 * Job body. Runs while holding the lock.
	 */
	private static function run() {
		$rows = Queue::dirty_rows( Meta::PHOTOS_DIRTY, self::PER_RUN + 1 );
		$more = count( $rows ) > self::PER_RUN;
		$rows = array_slice( $rows, 0, self::PER_RUN, true );
		$n    = 0;
		foreach ( $rows as $product_id => $mark ) {
			$result = self::sync_product( (int) $product_id );
			if ( 'stop' === $result ) {
				return;
			}
			if ( 'retry' === $result ) {
				return; // A retry is already scheduled.
			}
			Meta::clear_mark( $product_id, Meta::PHOTOS_DIRTY, $mark );
			++$n;
		}
		if ( $n ) {
			Log::add( 'info', 'photos_sent', array( 'n' => $n ) );
		}
		if ( $more ) {
			Scheduler::soon( 'mapish_flush_photos', 5 );
		}
	}

	/**
	 * Make Mapish's pictures for one product match the website's.
	 *
	 * @param int $product_id Product id.
	 * @return string done, retry (try again later) or stop (key or plan problem).
	 */
	private static function sync_product( $product_id ) {
		$item_id = Meta::item_id( $product_id );
		if ( '' === $item_id ) {
			return 'done';
		}
		$product = wc_get_product( $product_id );
		$ok      = $product instanceof \WC_Product && Payload::should_sync( $product, Settings::get() );
		$wanted  = $ok ? self::wanted( $product ) : array();
		$by_att  = array();
		foreach ( $wanted as $w ) {
			$by_att[ $w['a'] ] = $w['f'];
		}

		// Pictures the website no longer has go first, which also frees room under the limit of five.
		$kept = array();
		foreach ( self::sent( $product_id ) as $e ) {
			if ( isset( $by_att[ $e['a'] ] ) && $by_att[ $e['a'] ] === $e['f'] ) {
				$kept[] = $e;
				continue;
			}
			if ( '' !== $e['p'] ) {
				$r = Api::request( 'DELETE', '/items/' . rawurlencode( $item_id ) . '/photos/' . rawurlencode( $e['p'] ) );
				if ( ! $r['ok'] && 404 !== $r['status'] ) {
					update_post_meta( $product_id, Meta::PHOTOS, array_merge( $kept, array( $e ), array_slice( self::sent( $product_id ), count( $kept ) + 1 ) ) );
					return self::failed( $r );
				}
			}
		}
		update_post_meta( $product_id, Meta::PHOTOS, $kept );

		$have = array();
		foreach ( $kept as $e ) {
			$have[ $e['a'] ] = true;
		}
		$live = count( array_filter( wp_list_pluck( $kept, 'p' ) ) );
		foreach ( $wanted as $i => $w ) {
			if ( isset( $have[ $w['a'] ] ) ) {
				continue;
			}
			if ( $live >= self::MAX ) {
				break;
			}
			$entry = self::upload( $item_id, $w, $i + 1 );
			if ( is_array( $entry ) ) {
				$kept[] = $entry;
				if ( '' !== $entry['p'] ) {
					++$live;
				}
				update_post_meta( $product_id, Meta::PHOTOS, $kept );
				continue;
			}
			if ( 'gone' === $entry ) {
				// Mapish no longer has the item: send the product again, which creates it.
				Meta::forget_remote( $product_id, false );
				Meta::mark_dirty( $product_id );
				Scheduler::soon( 'mapish_flush_items', 5 );
				return 'done';
			}
			return $entry; // Retry or stop.
		}
		update_post_meta( $product_id, Meta::PHOTOS_SIG, self::signature( $wanted ) );
		return 'done';
	}

	/**
	 * Upload one picture.
	 *
	 * @param string $item_id  Mapish item id.
	 * @param array  $w        Entry from wanted().
	 * @param int    $position Position 1 to 5.
	 * @return array|string Entry to store, or gone, retry or stop.
	 */
	private static function upload( $item_id, array $w, $position ) {
		$entry = array(
			'a' => $w['a'],
			'f' => $w['f'],
			'p' => '',
			's' => 'skipped',
			'e' => '',
		);
		$path  = self::local_file( get_attached_file( $w['a'] ) );
		if ( '' === $path ) {
			$entry['e'] = 'file_missing';
			return $entry;
		}
		// The type is read from the file itself, not from its name or the media library record.
		$mime = (string) wp_get_image_mime( $path );
		if ( ! in_array( $mime, self::TYPES, true ) ) {
			$entry['e'] = 'type_not_allowed';
			return $entry;
		}
		if ( filesize( $path ) > self::MAX_SIZE ) {
			$entry['e'] = 'too_large';
			return $entry;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a local media file, not a URL.
		$data = file_get_contents( $path );
		if ( ! is_string( $data ) || '' === $data ) {
			$entry['e'] = 'file_missing';
			return $entry;
		}
		$r = Api::request(
			'POST',
			'/items/' . rawurlencode( $item_id ) . '/photos',
			array(
				'file'    => array(
					'data'   => $data,
					'name'   => wp_basename( $path ),
					'type'   => $mime,
					'fields' => array( 'position' => (string) max( 1, min( self::MAX, (int) $position ) ) ),
				),
				'timeout' => 30,
			)
		);
		if ( $r['ok'] && is_array( $r['data'] ) && isset( $r['data']['id'] ) && Settings::is_uuid( $r['data']['id'] ) ) {
			$entry['p'] = strtolower( $r['data']['id'] );
			$entry['s'] = isset( $r['data']['status'] ) && in_array( $r['data']['status'], array( 'checking', 'approved', 'rejected' ), true ) ? $r['data']['status'] : 'checking';
			return $entry;
		}
		if ( 404 === $r['status'] ) {
			return 'gone';
		}
		if ( 409 === $r['status'] || 413 === $r['status'] || 422 === $r['status'] ) {
			$entry['e'] = '' !== $r['code'] ? $r['code'] : 'refused';
			return $entry; // Not sent again until the picture changes.
		}
		return self::failed( $r );
	}

	/**
	 * The real path of a media file, only when it is inside the uploads folder and readable.
	 *
	 * @param mixed $path Path from the media library.
	 * @return string Real path, or empty.
	 */
	private static function local_file( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}
		$real = realpath( $path );
		$base = realpath( wp_get_upload_dir()['basedir'] );
		if ( false === $real || false === $base ) {
			return '';
		}
		$real = wp_normalize_path( $real );
		$base = trailingslashit( wp_normalize_path( $base ) );
		if ( 0 !== strpos( $real, $base ) || ! is_file( $real ) || ! is_readable( $real ) ) {
			return '';
		}
		return $real;
	}

	/**
	 * Decide what a failed call means for the job.
	 *
	 * @param array $r Result.
	 * @return string retry or stop.
	 */
	private static function failed( array $r ) {
		if ( 429 === $r['status'] || 0 === $r['status'] || $r['status'] >= 500 ) {
			Scheduler::at( 'mapish_flush_photos', time() + max( 1, (int) $r['retry_after'] ) );
			return 'retry';
		}
		return 'stop';
	}

	/**
	 * Store the result of Mapish's photo check.
	 *
	 * @param int    $product_id Product id.
	 * @param string $photo_id   Mapish photo id.
	 * @param string $status     checking, approved or rejected.
	 * @return int 1 when something changed.
	 */
	public static function set_status( $product_id, $photo_id, $status ) {
		if ( ! Settings::is_uuid( $photo_id ) || ! in_array( $status, array( 'checking', 'approved', 'rejected' ), true ) ) {
			return 0;
		}
		$list    = self::sent( $product_id );
		$changed = 0;
		foreach ( $list as $k => $e ) {
			if ( strtolower( $photo_id ) === $e['p'] && $e['s'] !== $status ) {
				$list[ $k ]['s'] = $status;
				$changed         = 1;
			}
		}
		if ( $changed ) {
			update_post_meta( (int) $product_id, Meta::PHOTOS, $list );
		}
		return $changed;
	}

	/**
	 * Does the product have a picture Mapish did not accept?
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public static function has_rejected( $product_id ) {
		foreach ( self::sent( $product_id ) as $e ) {
			if ( 'rejected' === $e['s'] || ( 'skipped' === $e['s'] && '' !== $e['e'] ) ) {
				return true;
			}
		}
		return false;
	}
}

<?php
/**
 * Translated labels.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every label is a literal string so translation tools can find it.
 */
final class Labels {

	/**
	 * Mapish category name.
	 *
	 * @param string $category Category code.
	 * @return string
	 */
	public static function category( $category ) {
		switch ( $category ) {
			case 'coffee':
				return __( 'Coffee', 'mapish-for-woocommerce' );
			case 'hot_food':
				return __( 'Hot food', 'mapish-for-woocommerce' );
			case 'snack':
				return __( 'Snacks', 'mapish-for-woocommerce' );
			case 'drink':
				return __( 'Drinks', 'mapish-for-woocommerce' );
			case 'groceries':
				return __( 'Groceries', 'mapish-for-woocommerce' );
			case 'car_care':
				return __( 'Car care', 'mapish-for-woocommerce' );
			case 'vehicle':
				return __( 'Vehicle parts and accessories', 'mapish-for-woocommerce' );
			case 'cars':
				return __( 'Cars', 'mapish-for-woocommerce' );
			case 'suvs':
				return __( 'SUVs', 'mapish-for-woocommerce' );
			case 'utes_vans':
				return __( 'Utes and vans', 'mapish-for-woocommerce' );
			case 'ev_hybrid':
				return __( 'Electric and hybrid', 'mapish-for-woocommerce' );
			case 'motorbikes':
				return __( 'Motorbikes', 'mapish-for-woocommerce' );
			case 'trucks':
				return __( 'Trucks', 'mapish-for-woocommerce' );
			case 'rental_economy':
				return __( 'Rental: economy', 'mapish-for-woocommerce' );
			case 'rental_compact':
				return __( 'Rental: compact', 'mapish-for-woocommerce' );
			case 'rental_suv':
				return __( 'Rental: SUV', 'mapish-for-woocommerce' );
			case 'rental_people_mover':
				return __( 'Rental: people mover', 'mapish-for-woocommerce' );
			case 'rental_van':
				return __( 'Rental: van', 'mapish-for-woocommerce' );
			case 'rental_luxury':
				return __( 'Rental: luxury', 'mapish-for-woocommerce' );
			case 'plumbing':
				return __( 'Plumbing', 'mapish-for-woocommerce' );
			case 'electrical':
				return __( 'Electrical', 'mapish-for-woocommerce' );
			case 'building':
				return __( 'Building', 'mapish-for-woocommerce' );
			case 'painting':
				return __( 'Painting', 'mapish-for-woocommerce' );
			case 'garden':
				return __( 'Garden', 'mapish-for-woocommerce' );
			case 'cleaning':
				return __( 'Cleaning', 'mapish-for-woocommerce' );
			case 'farm':
				return __( 'Farm', 'mapish-for-woocommerce' );
			case 'repairs':
				return __( 'Repairs', 'mapish-for-woocommerce' );
			case 'personal_care':
				return __( 'Personal care', 'mapish-for-woocommerce' );
			default:
				return __( 'Other', 'mapish-for-woocommerce' );
		}
	}

	/**
	 * Item status on Mapish.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	public static function item_status( $status ) {
		switch ( $status ) {
			case 'active':
				return __( 'Live on Mapish', 'mapish-for-woocommerce' );
			case 'pending_review':
				return __( 'Waiting for review', 'mapish-for-woocommerce' );
			case 'sold_out':
				return __( 'Sold out', 'mapish-for-woocommerce' );
			case 'expired':
			case 'removed':
				return __( 'Hidden', 'mapish-for-woocommerce' );
			default:
				// Includes rejected items and products that were never sent.
				return __( 'Not sent', 'mapish-for-woocommerce' );
		}
	}

	/**
	 * Note under a product's status for a held price change.
	 *
	 * @return string
	 */
	public static function price_check() {
		return __( 'Waiting for your approval in the Mapish business portal', 'mapish-for-woocommerce' );
	}

	/**
	 * Note under a product when Mapish kept the old price.
	 *
	 * @param string $old  Price Mapish kept.
	 * @param string $site Price on the website.
	 * @return string
	 */
	public static function price_kept( $old, $site ) {
		/* translators: 1: price Mapish kept, 2: price on the website. */
		return sprintf( __( 'Mapish kept the old price (%1$s). Your website shows %2$s.', 'mapish-for-woocommerce' ), $old, $site );
	}

	/**
	 * Note under a product when a held price was not approved in 14 days.
	 *
	 * @param string $old Price Mapish kept.
	 * @return string
	 */
	public static function price_expired( $old ) {
		/* translators: %s: price Mapish kept. */
		return sprintf( __( 'Not approved in 14 days. Mapish kept the old price (%s).', 'mapish-for-woocommerce' ), $old );
	}

	/**
	 * Plain note for a product's price check state, without the portal link.
	 *
	 * @param array $state Result of Holds::state().
	 * @return string Empty when there is nothing to say or the price is waiting (see price_check()).
	 */
	public static function price_state( array $state ) {
		if ( empty( $state['type'] ) ) {
			return '';
		}
		if ( 'kept' === $state['type'] ) {
			return self::price_kept( $state['old'], $state['site'] );
		}
		if ( 'expired' === $state['type'] ) {
			return self::price_expired( $state['old'] );
		}
		return '';
	}

	/**
	 * Link to the Price checks page of the Mapish business portal, where the owner decides.
	 *
	 * @return string
	 */
	public static function price_check_url() {
		return \Mapish\Plugin\Api::portal() . '/integrations/price-checks';
	}

	/**
	 * Short note about a product's photos.
	 *
	 * @param array $photos Result of Photos::sent().
	 * @return string Empty when there is nothing to say.
	 */
	public static function photo_note( array $photos ) {
		$checking = 0;
		$refused  = 0;
		$codes    = array();
		foreach ( $photos as $p ) {
			if ( 'checking' === $p['s'] && '' !== $p['p'] ) {
				++$checking;
			} elseif ( 'rejected' === $p['s'] || ( 'skipped' === $p['s'] && '' !== $p['e'] ) ) {
				++$refused;
				if ( '' !== $p['e'] ) {
					$codes[ $p['e'] ] = true;
				}
			}
		}
		if ( $refused ) {
			if ( isset( $codes['photo_limit_reached'] ) ) {
				return __( 'Mapish takes up to 5 photos per item. Extra photos were not sent.', 'mapish-for-woocommerce' );
			}
			/* translators: %d: number of photos. */
			$text = sprintf( _n( '%d photo was not accepted', '%d photos were not accepted', $refused, 'mapish-for-woocommerce' ), $refused );
			$why  = array_intersect( array_keys( $codes ), array( 'file_missing', 'type_not_allowed', 'too_large' ) );
			if ( 1 === count( $codes ) && 1 === count( $why ) ) {
				/* translators: 1: "2 photos were not accepted", 2: reason in plain words. */
				$text = sprintf( __( '%1$s: %2$s', 'mapish-for-woocommerce' ), $text, self::code_text( reset( $why ) ) );
			}
			return $text;
		}
		if ( $checking ) {
			/* translators: %d: number of photos. */
			return sprintf( _n( '%d photo is being checked', '%d photos are being checked', $checking, 'mapish-for-woocommerce' ), $checking );
		}
		return '';
	}

	/**
	 * Why a product is not sent.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function skip_reason( $reason ) {
		switch ( $reason ) {
			case 'not_published':
				return __( 'Not published', 'mapish-for-woocommerce' );
			case 'hidden':
				return __( 'Hidden on your website', 'mapish-for-woocommerce' );
			case 'password':
				return __( 'Password protected', 'mapish-for-woocommerce' );
			case 'unsupported_type':
				return __( 'Only simple and external products can be shown', 'mapish-for-woocommerce' );
			case 'title_short':
				return __( 'Name is too short', 'mapish-for-woocommerce' );
			case 'bad_price':
				return __( 'Price is not valid', 'mapish-for-woocommerce' );
			default:
				return __( 'Not sent', 'mapish-for-woocommerce' );
		}
	}

	/**
	 * Plan name from the plan code Mapish sends (for example station_gold becomes Gold).
	 *
	 * @param string $code Plan code.
	 * @return string
	 */
	public static function plan( $code ) {
		$name = preg_replace( '/^(station|business)_/', '', strtolower( (string) $code ) );
		if ( 'free' === $name ) {
			return __( 'Free', 'mapish-for-woocommerce' );
		}
		return ucwords( str_replace( '_', ' ', $name ) );
	}

	/**
	 * Connection status.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	public static function connection_status( $status ) {
		switch ( $status ) {
			case 'connected':
				return __( 'Connected', 'mapish-for-woocommerce' );
			case 'reconnect_needed':
				return __( 'Reconnect needed', 'mapish-for-woocommerce' );
			case 'plan_required':
				return __( 'Paused: needs an active paid Mapish plan', 'mapish-for-woocommerce' );
			case 'paused':
				return __( 'Paused by Mapish', 'mapish-for-woocommerce' );
			case 'site_moved':
				return __( 'Off: this site address is not the one that was connected', 'mapish-for-woocommerce' );
			default:
				return __( 'Not connected', 'mapish-for-woocommerce' );
		}
	}

	/**
	 * Plain sentence for an error code from Mapish, used in the activity log.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function code_text( $code ) {
		switch ( $code ) {
			case 'plan_limit_reached':
			case 'item_limit_reached':
			case 'limit_reached':
				return __( 'your plan\'s item limit is reached', 'mapish-for-woocommerce' );
			case 'plan_required':
				return __( 'a paid plan is needed', 'mapish-for-woocommerce' );
			case 'validation_failed':
			case 'invalid_request':
			case 'payload_too_large':
				return __( 'the data was not accepted', 'mapish-for-woocommerce' );
			case 'photo_limit_reached':
				return __( 'Mapish takes up to 5 photos per item, so extra photos were not sent', 'mapish-for-woocommerce' );
			case 'file_missing':
				return __( 'the picture file was not found', 'mapish-for-woocommerce' );
			case 'type_not_allowed':
				return __( 'this picture type is not allowed', 'mapish-for-woocommerce' );
			case 'too_large':
				return __( 'the picture is too large', 'mapish-for-woocommerce' );
			case 'rate_limited':
				return __( 'too many requests', 'mapish-for-woocommerce' );
			case 'bad_token_response':
				return __( 'Mapish sent an unexpected answer', 'mapish-for-woocommerce' );
			default:
				return __( 'not accepted', 'mapish-for-woocommerce' );
		}
	}

	/**
	 * Text for an error stored on a product (code, optionally ":field").
	 *
	 * @param string $error Stored error.
	 * @return string
	 */
	public static function product_error( $error ) {
		if ( 0 === strpos( $error, 'skip:' ) ) {
			return self::skip_reason( substr( $error, 5 ) );
		}
		$stock = 0 === strpos( $error, 'stock:' );
		if ( $stock ) {
			$error = substr( $error, 6 );
		}
		$parts = explode( ':', $error, 2 );
		$field = isset( $parts[1] ) ? $parts[1] : '';
		switch ( $parts[0] ) {
			case 'validation_failed':
				$text = __( 'Mapish could not accept this product', 'mapish-for-woocommerce' );
				break;
			case 'duplicate':
			case 'conflict':
				$text = __( 'Mapish already has an item with this product id', 'mapish-for-woocommerce' );
				break;
			case 'plan_limit_reached':
			case 'item_limit_reached':
			case 'limit_reached':
				$text = __( 'Your Mapish plan\'s item limit is reached. Hide some items on Mapish to make room.', 'mapish-for-woocommerce' );
				break;
			case 'plan_required':
				$text = __( 'Your Mapish business plan is not active.', 'mapish-for-woocommerce' );
				break;
			case 'photo_limit_reached':
				$text = __( 'Mapish takes up to 5 photos per item. Extra photos were not sent.', 'mapish-for-woocommerce' );
				break;
			case 'invalid_request':
			case 'payload_too_large':
				$text = __( 'Mapish could not accept this product', 'mapish-for-woocommerce' );
				break;
			default:
				$text = $stock ? __( 'Stock update was not accepted', 'mapish-for-woocommerce' ) : __( 'Update was not accepted', 'mapish-for-woocommerce' );
		}
		if ( '' !== $field ) {
			/* translators: 1: error message, 2: field name */
			$text = sprintf( __( '%1$s (field: %2$s)', 'mapish-for-woocommerce' ), $text, $field );
		}
		return $text;
	}
}

<?php
/**
 * Turns a WooCommerce product into a Mapish item.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Util;

/**
 * Builds the item body for POST /items/batch and the row for POST /stock/batch.
 */
final class Payload {

	const MONEY = '/^[0-9]{1,8}(\.[0-9]{1,2})?$/';

	const TYPES = array( 'simple', 'external' );

	/**
	 * Has the business chosen to show this product on Mapish?
	 *
	 * @param \WC_Product $product  Product.
	 * @param array       $settings Settings.
	 * @return bool
	 */
	public static function in_scope( $product, array $settings ) {
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		switch ( $settings['scope'] ) {
			case 'all':
				return true;
			case 'categories':
				return (bool) array_intersect( array_map( 'intval', $product->get_category_ids() ), $settings['categories'] );
			default:
				return 'yes' === get_post_meta( $product->get_id(), Meta::SYNC, true );
		}
	}

	/**
	 * Why a product cannot be listed, or an empty string when it can.
	 *
	 * @param \WC_Product $product Product.
	 * @return string not_published, hidden, password, unsupported_type, title_short or bad_price.
	 */
	public static function ineligible_reason( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return 'unsupported_type';
		}
		if ( ! in_array( $product->get_type(), self::TYPES, true ) ) {
			return 'unsupported_type';
		}
		if ( 'publish' !== $product->get_status() ) {
			return 'not_published';
		}
		if ( 'hidden' === $product->get_catalog_visibility() ) {
			return 'hidden';
		}
		if ( '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
			return 'password';
		}
		if ( self::length( self::title( $product ) ) < 2 ) {
			return 'title_short';
		}
		$price = self::price( $product );
		if ( null !== $price && ! preg_match( self::MONEY, $price ) ) {
			return 'bad_price';
		}
		return '';
	}

	/**
	 * In scope and listable.
	 *
	 * @param \WC_Product $product  Product.
	 * @param array       $settings Settings.
	 * @return bool
	 */
	public static function should_sync( $product, array $settings ) {
		return self::in_scope( $product, $settings ) && '' === self::ineligible_reason( $product );
	}

	/**
	 * Item body for POST /items/batch.
	 *
	 * @param \WC_Product $product  Product.
	 * @param array       $settings Settings.
	 * @return array
	 */
	public static function build( $product, array $settings ) {
		$id      = $product->get_id();
		$price   = self::price( $product );
		$regular = null;
		$starts  = null;
		$ends    = null;
		$kind    = 'item';

		if ( null !== $price && $product->is_on_sale() ) {
			$reg = self::money( wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ) );
			if ( null !== $reg && preg_match( self::MONEY, $reg ) && (float) $reg > (float) $price ) {
				$kind    = 'special';
				$regular = $reg;
				$from    = $product->get_date_on_sale_from();
				$to      = $product->get_date_on_sale_to();
				$starts  = $from ? Util::iso( $from->getTimestamp() ) : null;
				$ends    = $to ? Util::iso( $to->getTimestamp() ) : null;
			}
		}

		$item = array(
			'external_id'    => Util::external_id( $id ),
			'item_type'      => 'product',
			'kind'           => $kind,
			'title'          => self::cut( self::title( $product ), 120 ),
			'description'    => $settings['send_description'] ? self::description( $product ) : null,
			'category'       => 'other',
			'category_other' => null,
			'price'          => $price,
			'regular_price'  => $regular,
			'starts_at'      => $starts,
			'ends_at'        => $ends,
			'website_url'    => null,
			'stock_quantity' => null,
			'low_stock_at'   => null,
		);

		list( $item['category'], $item['category_other'] ) = self::category( $product, $settings );

		$currency = get_woocommerce_currency();
		if ( is_string( $currency ) && preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$item['currency'] = $currency;
		}

		if ( $settings['send_link'] ) {
			$url = get_permalink( $id );
			if ( is_string( $url ) && 0 === strpos( $url, 'https://' ) && strlen( $url ) <= 500 ) {
				$item['website_url'] = esc_url_raw( $url );
			}
		}

		if ( self::tracks_count( $product ) ) {
			$item['stock_quantity'] = max( 0, (int) $product->get_stock_quantity() );
			$item['low_stock_at']   = max( 1, (int) wc_get_low_stock_amount( $product ) );
		}

		if ( $settings['location_ids'] ) {
			$item['location_ids'] = $settings['location_ids'];
		}
		return $item;
	}

	/**
	 * Hash of everything except the stock count, which is sent on its own.
	 *
	 * @param array $item Item body.
	 * @return string
	 */
	public static function hash( array $item ) {
		unset( $item['stock_quantity'] );
		return hash( 'sha256', (string) wp_json_encode( $item ) );
	}

	/**
	 * Row for POST /stock/batch (without external_id).
	 *
	 * @param \WC_Product $product Product.
	 * @return array
	 */
	public static function stock_row( $product ) {
		if ( self::tracks_count( $product ) ) {
			return array( 'quantity' => max( 0, (int) $product->get_stock_quantity() ) );
		}
		return array( 'availability' => 'outofstock' === $product->get_stock_status() ? 'sold_out' : 'in_stock' );
	}

	/**
	 * Is the stock count meaningful (managed and no backorders)?
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function tracks_count( $product ) {
		return $product->managing_stock() && ! $product->backorders_allowed();
	}

	/**
	 * Price people buying pay, as shown on the website (with or without tax per the website's settings).
	 *
	 * @param \WC_Product $product Product.
	 * @return string|null
	 */
	public static function price( $product ) {
		if ( '' === (string) $product->get_price() ) {
			return null;
		}
		return self::money( wc_get_price_to_display( $product ) );
	}

	/**
	 * Two-decimal string.
	 *
	 * @param mixed $value Number.
	 * @return string|null
	 */
	public static function money( $value ) {
		if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return (string) wc_format_decimal( $value, 2 );
	}

	/**
	 * Plain-text title.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	private static function title( $product ) {
		return self::plain( $product->get_name() );
	}

	/**
	 * Short description, or the start of the full one.
	 *
	 * @param \WC_Product $product Product.
	 * @return string|null
	 */
	private static function description( $product ) {
		$text = self::plain( strip_shortcodes( (string) $product->get_short_description() ) );
		if ( '' === $text ) {
			$text = self::plain( strip_shortcodes( (string) $product->get_description() ) );
		}
		if ( '' === $text ) {
			return null;
		}
		return self::cut( $text, 500 );
	}

	/**
	 * Mapish category for the product, and the website's own words when it is "other".
	 *
	 * @param \WC_Product $product  Product.
	 * @param array       $settings Settings.
	 * @return array {category, category_other}
	 */
	private static function category( $product, array $settings ) {
		$ids      = array_map( 'intval', $product->get_category_ids() );
		$category = $settings['default_category'];
		foreach ( $ids as $term_id ) {
			if ( isset( $settings['category_map'][ $term_id ] ) ) {
				$category = $settings['category_map'][ $term_id ];
				break;
			}
		}
		if ( 'other' !== $category ) {
			return array( $category, null );
		}
		$default = (int) get_option( 'default_product_cat', 0 );
		foreach ( $ids as $term_id ) {
			if ( $term_id === $default ) {
				continue;
			}
			$term = get_term( $term_id, 'product_cat' );
			if ( $term instanceof \WP_Term ) {
				$name = self::cut( self::plain( $term->name ), 40 );
				if ( '' !== $name ) {
					return array( 'other', $name );
				}
			}
		}
		return array( 'other', null );
	}

	/**
	 * Strip tags and entities and collapse white space.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	/**
	 * Cut to a number of characters, ending with an ellipsis when cut.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		if ( self::length( $text ) <= $max ) {
			return $text;
		}
		$short = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max - 1, 'UTF-8' ) : substr( $text, 0, $max - 1 );
		return rtrim( $short ) . "\u{2026}";
	}

	/**
	 * Character length.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}
}

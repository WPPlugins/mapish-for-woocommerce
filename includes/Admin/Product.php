<?php
/**
 * Product edit box, product list column and bulk actions.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Connection;
use Mapish\Plugin\Settings;
use Mapish\Plugin\Sync\Holds;
use Mapish\Plugin\Sync\Hooks;
use Mapish\Plugin\Sync\Meta;
use Mapish\Plugin\Sync\Status;

/**
 * Lets the business choose products one by one and shows each product's Mapish status.
 */
final class Product {

	const NONCE = 'mapish_product_nonce';

	/**
	 * Add the hooks.
	 */
	public static function register() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'columns' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
		add_action( 'current_screen', array( __CLASS__, 'on_screen' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * The product list and product edit screens read held price changes from Mapish when they
	 * open (at most once a minute, held items only), so a decision shows without waiting.
	 *
	 * @param \WP_Screen $screen Current screen.
	 */
	public static function on_screen( $screen ) {
		if ( ! $screen instanceof \WP_Screen || ! Connection::is_connected() ) {
			return;
		}
		if ( 'edit-product' === $screen->id ) {
			Status::refresh_held();
			Holds::ensure_check();
		} elseif ( 'product' === $screen->id && 'post' === $screen->base ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read only; the id is cast to an integer.
			$id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;
			if ( $id ) {
				Status::refresh_held( $id );
			}
		}
	}

	/**
	 * Column width on the product list.
	 *
	 * @param string $hook Admin page.
	 */
	public static function assets( $hook ) {
		if ( 'edit.php' === $hook && Connection::is_connected() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'edit-product' === $screen->id ) {
				wp_enqueue_style( 'mapish-admin', plugins_url( 'assets/admin.css', MAPISH_PLUGIN_FILE ), array(), MAPISH_PLUGIN_VERSION );
			}
		}
	}

	/**
	 * "Show on Mapish" box and status in the General tab.
	 */
	public static function field() {
		global $post;
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- edit_product is a WooCommerce capability.
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_product', $post->ID ) ) {
			return;
		}
		echo '<div class="options_group">';
		wp_nonce_field( 'mapish_product_' . $post->ID, self::NONCE );
		woocommerce_wp_checkbox(
			array(
				'id'          => Meta::SYNC,
				'label'       => __( 'Show on Mapish', 'mapish-for-woocommerce' ),
				'description' => __( 'Send this product to Mapish (used when the Mapish setting is "Only products I tick").', 'mapish-for-woocommerce' ),
				'value'       => 'yes' === get_post_meta( $post->ID, Meta::SYNC, true ) ? 'yes' : 'no',
				'cbvalue'     => 'yes',
			)
		);
		if ( Connection::is_connected() ) {
			echo '<p class="form-field"><label>' . esc_html__( 'Mapish status', 'mapish-for-woocommerce' ) . '</label><span class="mapish-status-text">' . self::status_html( $post->ID ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}
		echo '</div>';
	}

	/**
	 * Save the box.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public static function save( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$id = $product->get_id();
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'mapish_product_' . $id ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- edit_product is a WooCommerce capability.
		if ( ! current_user_can( 'edit_product', $id ) ) {
			return;
		}
		if ( isset( $_POST[ Meta::SYNC ] ) && 'yes' === sanitize_key( wp_unslash( $_POST[ Meta::SYNC ] ) ) ) {
			$product->update_meta_data( Meta::SYNC, 'yes' );
		} else {
			$product->delete_meta_data( Meta::SYNC );
		}
	}

	/**
	 * Add the Mapish column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		if ( ! Connection::is_connected() ) {
			return $columns;
		}
		$columns['mapish'] = __( 'Mapish', 'mapish-for-woocommerce' );
		return $columns;
	}

	/**
	 * Column content.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product id.
	 */
	public static function column( $column, $post_id ) {
		if ( 'mapish' !== $column ) {
			return;
		}
		$status = (string) get_post_meta( $post_id, Meta::STATUS, true );
		$error  = (string) get_post_meta( $post_id, Meta::ERROR, true );
		echo '<span class="mapish-col mapish-col-' . esc_attr( '' !== $status ? $status : 'none' ) . '">' . esc_html( Labels::item_status( $status ) ) . '</span>';
		// One short line under the badge: the most important thing first.
		$state = Holds::state( $post_id );
		$line  = '';
		if ( '' !== $error ) {
			$line = '<small class="mapish-col-error">' . esc_html( Labels::product_error( $error ) ) . '</small>';
		} elseif ( ! empty( $state['type'] ) && 'held' === $state['type'] ) {
			$line = '<small>' . self::price_check_link() . '</small>';
		} elseif ( ! empty( $state['type'] ) ) {
			$line = '<small>' . esc_html( Labels::price_state( $state ) ) . '</small>';
		} else {
			$photo_note = Labels::photo_note( \Mapish\Plugin\Sync\Photos::sent( $post_id ) );
			$note       = (string) get_post_meta( $post_id, Meta::NOTE, true );
			if ( '' !== $photo_note ) {
				$line = '<small>' . esc_html( $photo_note ) . '</small>';
			} elseif ( '' !== $note ) {
				$line = '<small>' . esc_html( $note ) . '</small>';
			}
		}
		if ( '' !== $line ) {
			echo '<br>' . wp_kses(
				$line,
				array(
					'small' => array( 'class' => true ),
					'a'     => array(
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
				)
			);
		}
	}

	/**
	 * Bulk actions on the product list.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( ! Connection::is_connected() ) {
			return $actions;
		}
		$actions['mapish_add']    = __( 'Show on Mapish', 'mapish-for-woocommerce' );
		$actions['mapish_remove'] = __( 'Stop showing on Mapish', 'mapish-for-woocommerce' );
		return $actions;
	}

	/**
	 * Run a bulk action. WordPress has already checked the list nonce.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Action.
	 * @param array  $ids      Product ids.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $ids ) {
		if ( 'mapish_add' !== $action && 'mapish_remove' !== $action ) {
			return $redirect;
		}
		$done = 0;
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- edit_product is a WooCommerce capability.
			if ( ! $id || 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_product', $id ) ) {
				continue;
			}
			if ( 'mapish_add' === $action ) {
				update_post_meta( $id, Meta::SYNC, 'yes' );
			} else {
				delete_post_meta( $id, Meta::SYNC );
			}
			Hooks::product_changed( $id );
			++$done;
		}
		return add_query_arg(
			array(
				'mapish_bulk'      => $done,
				'mapish_bulk_done' => 'mapish_add' === $action ? 'add' : 'remove',
			),
			remove_query_arg( array( 'mapish_bulk', 'mapish_bulk_done' ), $redirect )
		);
	}

	/**
	 * Result of a bulk action, on the product list only.
	 */
	public static function bulk_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; values are a count and a fixed word.
		if ( ! $screen || 'edit-product' !== $screen->id || ! isset( $_GET['mapish_bulk'], $_GET['mapish_bulk_done'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$n = absint( $_GET['mapish_bulk'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$add  = 'add' === sanitize_key( wp_unslash( $_GET['mapish_bulk_done'] ) );
		$text = $add
			/* translators: %d: number of products. */
			? sprintf( _n( '%d product will be shown on Mapish.', '%d products will be shown on Mapish.', $n, 'mapish-for-woocommerce' ), $n )
			/* translators: %d: number of products. */
			: sprintf( _n( '%d product will be taken off Mapish.', '%d products will be taken off Mapish.', $n, 'mapish-for-woocommerce' ), $n );
		$settings = Settings::get();
		if ( 'selected' !== $settings['scope'] ) {
			$text .= ' ' . __( 'Note: the Mapish setting is not "Only products I tick", so these boxes have no effect until you change it.', 'mapish-for-woocommerce' );
		} elseif ( ! $settings['sync_enabled'] ) {
			$text .= ' ' . __( 'Sync is off, so nothing is sent until you turn it on in WooCommerce > Mapish.', 'mapish-for-woocommerce' );
		}
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Link to the Price checks page of the Mapish business portal.
	 *
	 * @return string Escaped HTML.
	 */
	private static function price_check_link() {
		return '<a href="' . esc_url( Labels::price_check_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( Labels::price_check() ) . '</a>';
	}

	/**
	 * Status for the edit screen, as escaped HTML.
	 *
	 * @param int $post_id Product id.
	 * @return string
	 */
	private static function status_html( $post_id ) {
		$parts = array( esc_html( Labels::item_status( (string) get_post_meta( $post_id, Meta::STATUS, true ) ) ) );
		$state = Holds::state( $post_id );
		if ( ! empty( $state['type'] ) && 'held' === $state['type'] ) {
			$parts[] = self::price_check_link();
		} elseif ( ! empty( $state['type'] ) ) {
			$parts[] = esc_html( Labels::price_state( $state ) );
		}
		$error = (string) get_post_meta( $post_id, Meta::ERROR, true );
		if ( '' !== $error ) {
			$parts[] = esc_html( Labels::product_error( $error ) );
		}
		$photo_note = Labels::photo_note( \Mapish\Plugin\Sync\Photos::sent( $post_id ) );
		if ( '' !== $photo_note ) {
			$parts[] = esc_html( $photo_note );
		}
		$note = (string) get_post_meta( $post_id, Meta::NOTE, true );
		if ( '' !== $note ) {
			$parts[] = esc_html( $note );
		}
		return implode( ' — ', $parts );
	}
}

<?php
/**
 * Plugin bootstrap.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the plugin into WordPress and WooCommerce.
 */
final class Plugin {

	/**
	 * Called from the main plugin file.
	 */
	public static function boot() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'init' ), 20 );
	}

	/**
	 * Register hooks once WooCommerce is loaded.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		Sync\Scheduler::register();
		Sync\Hooks::register();
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );
		if ( is_admin() ) {
			Admin\Page::register();
			Admin\Product::register();
		}
	}

	/**
	 * The plugin does not touch orders or checkout, so it works with every WooCommerce storage mode.
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MAPISH_PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MAPISH_PLUGIN_FILE, true );
		}
	}

	/**
	 * Activation: store default settings (sync off). Nothing is sent anywhere.
	 */
	public static function activate() {
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
	}

	/**
	 * Deactivation: stop all scheduled jobs. Settings and the connection stay until uninstall.
	 */
	public static function deactivate() {
		Sync\Scheduler::clear_all();
	}

	/**
	 * Suggested text for the site's privacy policy.
	 */
	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<p>' . esc_html__( 'This site uses Mapish for WooCommerce to show selected products, prices, specials and stock levels on Mapish (mapish.app), a map of local sales and specials.', 'mapish-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Only product information chosen by the business is sent: name, short description, category, price, sale price and dates, currency, stock level, low-stock level, the product page link and up to five product photos (with the photo file name). Mapish checks photos automatically before they show. No customer, order or visitor data is sent.', 'mapish-for-woocommerce' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Mapish privacy policy:', 'mapish-for-woocommerce' ) . ' <a href="https://mapish.app/privacy">https://mapish.app/privacy</a></p>';
		wp_add_privacy_policy_content( __( 'Mapish for WooCommerce', 'mapish-for-woocommerce' ), wp_kses_post( $content ) );
	}
}

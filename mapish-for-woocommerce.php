<?php
/**
 * Plugin Name:       Mapish for WooCommerce
 * Plugin URI:        https://mapish.app
 * Description:       Show your WooCommerce products, sale prices and stock levels on Mapish, the map of sales and specials near you. Needs a paid Mapish business plan.
 * Version:           1.1.2
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            APPSTECH LIMITED
 * Author URI:        https://appstech.co.nz
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mapish-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Mapish
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MAPISH_PLUGIN_VERSION', '1.1.2' );
define( 'MAPISH_PLUGIN_FILE', __FILE__ );
define( 'MAPISH_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once MAPISH_PLUGIN_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( '\Mapish\Plugin\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Mapish\Plugin\Plugin', 'deactivate' ) );

\Mapish\Plugin\Plugin::boot();

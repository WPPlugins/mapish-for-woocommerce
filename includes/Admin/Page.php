<?php
/**
 * WooCommerce > Mapish settings screen.
 *
 * @package Mapish
 */

namespace Mapish\Plugin\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Mapish\Plugin\Api;
use Mapish\Plugin\Connect;
use Mapish\Plugin\Connection;
use Mapish\Plugin\Log;
use Mapish\Plugin\Settings;
use Mapish\Plugin\Sync\Meta;
use Mapish\Plugin\Sync\Queue;
use Mapish\Plugin\Sync\Scheduler;
use Mapish\Plugin\Sync\State;
use Mapish\Plugin\Sync\Status;

/**
 * Connect, settings, checks and the activity log. Every form posts to admin-post.php with a nonce.
 * Users with manage_woocommerce choose products and run checks; connecting, disconnecting,
 * pasting a key and the delete-on-uninstall choice need a site administrator (manage_options).
 */
final class Page {

	const SLUG      = 'mapish';
	const CAP       = 'manage_woocommerce';
	const OWNER_CAP = 'manage_options';

	const MESSAGES = array( 'connected', 'cancelled', 'disconnected', 'disconnected_local', 'disconnected_copy', 'saved', 'dry_run_done', 'sync_queued', 'not_ready', 'refreshed', 'refreshed_paused', 'refresh_failed', 'site_moved', 'bad_state', 'wrong_user', 'expired', 'bad_code', 'token_failed', 'bad_key', 'plan_required', 'key_rejected', 'not_connected', 'rate_limited', 'dry_run_failed' );

	/**
	 * Screen hook suffix.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Add the hooks.
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mapish_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_mapish_connect_callback', array( __CLASS__, 'handle_callback' ) );
		add_action( 'admin_post_mapish_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_mapish_key', array( __CLASS__, 'handle_key' ) );
		add_action( 'admin_post_mapish_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_mapish_action', array( __CLASS__, 'handle_action' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MAPISH_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Submenu under WooCommerce.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page( 'woocommerce', __( 'Mapish', 'mapish-for-woocommerce' ), __( 'Mapish', 'mapish-for-woocommerce' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Stylesheet and script on this screen only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'mapish-admin', plugins_url( 'assets/admin.css', MAPISH_PLUGIN_FILE ), array(), MAPISH_PLUGIN_VERSION );
		wp_enqueue_script( 'mapish-admin', plugins_url( 'assets/admin.js', MAPISH_PLUGIN_FILE ), array(), MAPISH_PLUGIN_VERSION, true );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		if ( current_user_can( self::CAP ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'mapish-for-woocommerce' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Screen URL.
	 *
	 * @param string $msg Message code.
	 * @return string
	 */
	public static function url( $msg = '' ) {
		$args = array( 'page' => self::SLUG );
		if ( '' !== $msg ) {
			$args['mapish_msg'] = $msg;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Start connecting: send the user to the Mapish business portal.
	 */
	public static function handle_connect() {
		self::require_owner();
		check_admin_referer( 'mapish_connect' );
		$url  = Connect::begin( get_current_user_id() );
		$host = wp_parse_url( Api::portal(), PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * The portal sends the user back here with a code (or with error=access_denied).
	 */
	public static function handle_callback() {
		self::require_owner();
		// No nonce: the return address is shown to the portal. The one-time state stands in for it:
		// only the administrator who started connecting holds it, and it works once (Connect::begin).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( isset( $_GET['error'] ) ) {
			self::back( Connect::cancel( $state, get_current_user_id() ) ? 'cancelled' : 'bad_state' );
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$r = Connect::complete( $code, $state, get_current_user_id() );
		self::back( true === $r ? 'connected' : self::error_msg( $r ) );
	}

	/**
	 * Disconnect.
	 */
	public static function handle_disconnect() {
		self::require_owner();
		check_admin_referer( 'mapish_disconnect' );
		$copy    = Connection::site_moved();
		$revoked = Connect::disconnect();
		self::back( $copy ? 'disconnected_copy' : ( $revoked ? 'disconnected' : 'disconnected_local' ) );
	}

	/**
	 * Connect with a pasted key.
	 */
	public static function handle_key() {
		self::require_owner();
		check_admin_referer( 'mapish_key' );
		$key = isset( $_POST['mapish_key'] ) ? sanitize_text_field( wp_unslash( $_POST['mapish_key'] ) ) : '';
		$r   = Connect::connect_with_key( $key, get_current_user_id() );
		self::back( true === $r ? 'connected' : self::error_msg( $r ) );
	}

	/**
	 * Save settings.
	 */
	public static function handle_save() {
		self::require_cap();
		check_admin_referer( 'mapish_save' );
		$post    = wp_unslash( $_POST );
		$current = Settings::get();
		$owner   = current_user_can( self::OWNER_CAP );
		$conn    = Connection::data();
		$valid   = $conn && isset( $conn['locations'] ) && is_array( $conn['locations'] ) ? wp_list_pluck( $conn['locations'], 'id' ) : array();
		$chosen  = isset( $post['location_ids'] ) ? array_map( 'sanitize_text_field', (array) $post['location_ids'] ) : array();
		$patch   = array(
			// Turning the sync on or off and choosing which products go are for site administrators.
			// A shop manager's save keeps both as they are.
			'sync_enabled'             => $owner ? ( isset( $post['sync_enabled'] ) && '1' === $post['sync_enabled'] ) : $current['sync_enabled'],
			'scope'                    => $owner ? ( isset( $post['scope'] ) ? sanitize_key( $post['scope'] ) : 'selected' ) : $current['scope'],
			'categories'               => isset( $post['categories'] ) ? array_map( 'absint', (array) $post['categories'] ) : array(),
			// Only locations on this connection can be chosen.
			'location_ids'             => array_values( array_intersect( $chosen, $valid ) ),
			'default_category'         => isset( $post['default_category'] ) ? sanitize_key( $post['default_category'] ) : 'other',
			'send_description'         => isset( $post['send_description'] ),
			'send_link'                => isset( $post['send_link'] ),
			'delete_data_on_uninstall' => $owner ? isset( $post['delete_data_on_uninstall'] ) : $current['delete_data_on_uninstall'],
			'category_map'             => array(),
		);
		if ( isset( $post['category_map'] ) && is_array( $post['category_map'] ) ) {
			foreach ( $post['category_map'] as $term_id => $category ) {
				$category = sanitize_key( (string) $category );
				if ( '' !== $category ) {
					$patch['category_map'][ absint( $term_id ) ] = $category;
				}
			}
		}
		Settings::update( $patch );
		self::back( 'saved' );
	}

	/**
	 * Check products, sync now, refresh status.
	 */
	public static function handle_action() {
		self::require_cap();
		check_admin_referer( 'mapish_action' );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( Connection::site_moved() ) {
			self::back( 'site_moved' ); // A copy of the site never talks to Mapish with the original key.
		}
		switch ( $do ) {
			case 'dry_run':
				$r = Queue::dry_run();
				if ( is_wp_error( $r ) ) {
					self::back( self::error_msg( $r ) );
				}
				update_user_meta(
					get_current_user_id(),
					'mapish_last_dry_run',
					array(
						't'       => time(),
						'summary' => $r,
					)
				);
				self::back( 'dry_run_done' );
				break;
			case 'sync_now':
				if ( ! Connection::can_write() || ! Settings::get()['sync_enabled'] ) {
					self::back( 'not_ready' );
				}
				State::set( 'needs_scan', true );
				Scheduler::soon( 'mapish_flush_items', 0 );
				Scheduler::ensure_recurring();
				self::back( 'sync_queued' );
				break;
			case 'refresh':
				$ok = Status::refresh();
				if ( ! $ok && in_array( Connection::status(), array( 'plan_required', 'paused' ), true ) ) {
					self::back( 'refreshed_paused' );
				}
				self::back( $ok ? 'refreshed' : 'refresh_failed' );
				break;
		}
		self::back( '' );
	}

	/**
	 * Stop unless the user may manage the business. Each handler checks its own nonce right after.
	 */
	private static function require_cap() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to change the Mapish settings.', 'mapish-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Stop unless the user is a site administrator (connect, disconnect, key, uninstall choice).
	 */
	private static function require_owner() {
		if ( ! current_user_can( self::OWNER_CAP ) ) {
			wp_die( esc_html__( 'Only a site administrator can connect or disconnect this website.', 'mapish-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirect back to the screen with a message.
	 *
	 * @param string $msg Message code.
	 */
	private static function back( $msg ) {
		wp_safe_redirect( self::url( in_array( $msg, self::MESSAGES, true ) ? $msg : '' ) );
		exit;
	}

	/**
	 * Message code for a WP_Error from Connect or Queue.
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private static function error_msg( $error ) {
		$code = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
		$code = 0 === strpos( $code, 'mapish_' ) ? substr( $code, 7 ) : $code;
		return in_array( $code, self::MESSAGES, true ) ? $code : 'token_failed';
	}

	/**
	 * Text for a message code.
	 *
	 * @param string $msg Code.
	 * @return array {text, type}
	 */
	private static function message( $msg ) {
		switch ( $msg ) {
			case 'connected':
				return array( __( 'Connected to Mapish.', 'mapish-for-woocommerce' ), 'success' );
			case 'cancelled':
				return array( __( 'Connecting was cancelled. Nothing was changed.', 'mapish-for-woocommerce' ), 'info' );
			case 'disconnected':
				return array( __( 'Disconnected. Mapish has revoked the key for this website.', 'mapish-for-woocommerce' ), 'success' );
			case 'disconnected_local':
				return array( __( 'Disconnected on this site. Mapish could not be reached, so also remove the connection in your Mapish business account.', 'mapish-for-woocommerce' ), 'warning' );
			case 'disconnected_copy':
				return array( __( 'Disconnected on this copy of the site. The key was not revoked, because the original site still uses it.', 'mapish-for-woocommerce' ), 'success' );
			case 'saved':
				return array( __( 'Settings saved.', 'mapish-for-woocommerce' ), 'success' );
			case 'dry_run_done':
				return array( __( 'Check finished. The results are below. Nothing was changed.', 'mapish-for-woocommerce' ), 'success' );
			case 'sync_queued':
				return array( __( 'Sync started. Products are sent in the background over the next few minutes.', 'mapish-for-woocommerce' ), 'success' );
			case 'not_ready':
				return array( __( 'Turn on "Send products to Mapish" and make sure the connection is active first.', 'mapish-for-woocommerce' ), 'warning' );
			case 'refreshed':
				return array( __( 'Status refreshed.', 'mapish-for-woocommerce' ), 'success' );
			case 'refreshed_paused':
				return array( __( 'Status refreshed. Syncing is paused; see the connection details below.', 'mapish-for-woocommerce' ), 'warning' );
			case 'site_moved':
				return array( __( 'Nothing was sent. This site address is not the one that was connected, so this site does not talk to Mapish.', 'mapish-for-woocommerce' ), 'warning' );
			case 'refresh_failed':
				return array( __( 'Could not refresh the status. See the activity log below.', 'mapish-for-woocommerce' ), 'warning' );
			case 'wrong_user':
				return array( __( 'Connecting must be finished by the same user who started it.', 'mapish-for-woocommerce' ), 'error' );
			case 'expired':
				return array( __( 'The connect link expired. Please connect again.', 'mapish-for-woocommerce' ), 'error' );
			case 'bad_key':
				return array( __( 'That does not look like a Mapish key. Keys start with mpk_live_.', 'mapish-for-woocommerce' ), 'error' );
			case 'plan_required':
				return array( __( 'Business connections need an active paid Mapish plan.', 'mapish-for-woocommerce' ), 'error' );
			case 'key_rejected':
				return array( __( 'Mapish did not accept that key.', 'mapish-for-woocommerce' ), 'error' );
			case 'not_connected':
				return array( __( 'Connect to Mapish first.', 'mapish-for-woocommerce' ), 'error' );
			case 'rate_limited':
				return array( __( 'Mapish asked us to slow down. Try again in a few minutes.', 'mapish-for-woocommerce' ), 'warning' );
			case 'dry_run_failed':
				return array( __( 'Mapish could not check the products. Try again later.', 'mapish-for-woocommerce' ), 'error' );
			default:
				return array( __( 'Connecting did not finish. Please try again.', 'mapish-for-woocommerce' ), 'error' );
		}
	}

	/**
	 * Render the screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		\Mapish\Plugin\Sync\Events::poll(); // Read new item and photo results when the page opens.
		$settings = Settings::get();
		$conn     = Connection::data();
		$status   = Connection::status();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; the value is checked against a fixed list.
		$msg = isset( $_GET['mapish_msg'] ) ? sanitize_key( wp_unslash( $_GET['mapish_msg'] ) ) : '';
		?>
		<div class="wrap mapish-wrap">
			<?php self::render_hero( $settings, $conn, $status ); ?>
			<hr class="wp-header-end">
			<?php
			if ( in_array( $msg, self::MESSAGES, true ) ) {
				list( $text, $type ) = self::message( $msg );
				printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
			}
			if ( null !== $conn ) {
				self::render_stats();
			}
			?>
			<div class="mapish-layout">
				<div class="mapish-main">
					<?php
					self::render_connection( $conn, $status );
					if ( null !== $conn ) {
						self::render_settings( $settings, $conn );
						self::render_tools( $settings );
					}
					?>
				</div>
				<div class="mapish-side">
					<?php self::render_log(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * What the picture at the top shows: sending, connected with the sync off, paused, or not connected.
	 *
	 * @param array      $settings Settings.
	 * @param array|null $conn     Connection.
	 * @param string     $status   Status.
	 * @return string live, ready, paused or off.
	 */
	private static function flow_state( array $settings, $conn, $status ) {
		if ( null === $conn ) {
			return 'off';
		}
		if ( 'connected' !== $status ) {
			return 'paused';
		}
		return ! empty( $settings['sync_enabled'] ) ? 'live' : 'ready';
	}

	/**
	 * Top of the screen: name, status and the product flow picture.
	 *
	 * @param array      $settings Settings.
	 * @param array|null $conn     Connection.
	 * @param string     $status   Status.
	 */
	private static function render_hero( array $settings, $conn, $status ) {
		$state = self::flow_state( $settings, $conn, $status );
		$pin   = plugins_url( 'assets/mapish-pin.webp', MAPISH_PLUGIN_FILE );
		switch ( $state ) {
			case 'live':
				$tag  = __( 'Sending', 'mapish-for-woocommerce' );
				$note = __( 'Changes to your products are sent to Mapish within a few minutes.', 'mapish-for-woocommerce' );
				break;
			case 'ready':
				$tag  = __( 'Sync off', 'mapish-for-woocommerce' );
				$note = __( 'Connected. Nothing is sent until you turn on the sync.', 'mapish-for-woocommerce' );
				break;
			case 'paused':
				$tag  = __( 'Paused', 'mapish-for-woocommerce' );
				$note = __( 'Nothing is sent right now. See the connection details below.', 'mapish-for-woocommerce' );
				break;
			default:
				$tag  = __( 'Not connected', 'mapish-for-woocommerce' );
				$note = __( 'Nothing is sent until you connect, choose products and turn on the sync.', 'mapish-for-woocommerce' );
		}
		$inputs  = array(
			array( 'products', 'green', __( 'Products', 'mapish-for-woocommerce' ) ),
			array( 'tag', 'gold', __( 'Sale prices', 'mapish-for-woocommerce' ) ),
			array( 'chart-bar', 'mint', __( 'Stock', 'mapish-for-woocommerce' ) ),
			array( 'format-image', 'sky', __( 'Photos', 'mapish-for-woocommerce' ) ),
		);
		$outputs = array(
			array( 'location-alt', 'green', __( 'On the map', 'mapish-for-woocommerce' ) ),
			array( 'megaphone', 'gold', __( 'Specials', 'mapish-for-woocommerce' ) ),
			array( 'groups', 'mint', __( 'People nearby', 'mapish-for-woocommerce' ) ),
		);
		?>
		<section class="mapish-hero mapish-is-<?php echo esc_attr( $state ); ?>" aria-labelledby="mapish-title">
			<div class="mapish-hero-text">
				<p class="mapish-brand" aria-hidden="true">
					<img src="<?php echo esc_url( $pin ); ?>" alt="" width="40" height="47">
					<span class="mapish-wordmark"><span class="mapish-wm-map">Map</span><span class="mapish-wm-bang">!</span><span class="mapish-wm-sh">sh</span></span>
				</p>
				<h1 id="mapish-title" class="mapish-kicker"><?php esc_html_e( 'Mapish for WooCommerce', 'mapish-for-woocommerce' ); ?></h1>
				<p class="mapish-headline"><?php esc_html_e( 'Your products and specials, live on the map.', 'mapish-for-woocommerce' ); ?></p>
				<p class="mapish-lede"><?php esc_html_e( 'Show your products, specials and stock levels on Mapish, the map of sales and specials near you. Business connections need a paid Mapish business plan.', 'mapish-for-woocommerce' ); ?></p>
				<div class="mapish-hero-meta">
					<span class="mapish-pill"><span class="mapish-pill-dot" aria-hidden="true"></span><?php echo esc_html( Labels::connection_status( null === $conn ? '' : $status ) ); ?></span>
					<?php if ( null !== $conn && '' !== $conn['business']['name'] ) : ?>
						<span class="mapish-hero-biz"><?php echo esc_html( $conn['business']['name'] ); ?></span>
					<?php endif; ?>
					<a class="mapish-help" href="<?php echo esc_url( Api::docs() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Help and setup guide', 'mapish-for-woocommerce' ); ?><span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'mapish-for-woocommerce' ); ?></span></a>
				</div>
				<p class="mapish-hero-note"><?php echo esc_html( $note ); ?></p>
			</div>
			<div class="mapish-board" aria-hidden="true">
				<svg class="mapish-wires" focusable="false"></svg>
				<div class="mapish-lane mapish-lane-in">
					<?php foreach ( $inputs as $node ) : ?>
						<span class="mapish-node mapish-c-<?php echo esc_attr( $node[1] ); ?>"><span class="dashicons dashicons-<?php echo esc_attr( $node[0] ); ?>"></span><span class="mapish-node-label"><?php echo esc_html( $node[2] ); ?></span></span>
					<?php endforeach; ?>
				</div>
				<div class="mapish-hub">
					<span class="mapish-ring mapish-ring-1"></span>
					<span class="mapish-ring mapish-ring-2"></span>
					<span class="mapish-ring mapish-ring-3"></span>
					<span class="mapish-ring mapish-ring-4"></span>
					<span class="mapish-core">
						<img src="<?php echo esc_url( $pin ); ?>" alt="" width="34" height="40">
						<span class="mapish-core-tag"><?php echo esc_html( $tag ); ?></span>
					</span>
				</div>
				<div class="mapish-lane mapish-lane-out">
					<?php foreach ( $outputs as $node ) : ?>
						<span class="mapish-node mapish-c-<?php echo esc_attr( $node[1] ); ?>"><span class="dashicons dashicons-<?php echo esc_attr( $node[0] ); ?>"></span><span class="mapish-node-label"><?php echo esc_html( $node[2] ); ?></span></span>
					<?php endforeach; ?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Product counts for the tiles, read from the product meta the sync keeps.
	 *
	 * @return array {sent, live, review, held, problems}
	 */
	private static function counts() {
		$counts = wp_cache_get( 'counts', 'mapish' );
		if ( is_array( $counts ) ) {
			return $counts;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- One grouped count over several meta values, which WP_Query cannot do in one query; cached for a minute below.
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM( pm.meta_key = %s AND pm.meta_value <> '' ) AS sent, SUM( pm.meta_key = %s AND pm.meta_value = %s ) AS live, SUM( pm.meta_key = %s AND pm.meta_value = %s ) AS review, SUM( pm.meta_key = %s AND pm.meta_value = %s ) AS held, SUM( pm.meta_key = %s AND pm.meta_value <> '' ) AS problems FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key IN ( %s, %s, %s, %s ) AND p.post_type = %s AND p.post_status <> %s",
				Meta::ITEM_ID,
				Meta::STATUS,
				'active',
				Meta::STATUS,
				'pending_review',
				Meta::PENDING,
				'yes',
				Meta::ERROR,
				Meta::ITEM_ID,
				Meta::STATUS,
				Meta::PENDING,
				Meta::ERROR,
				'product',
				'trash'
			),
			ARRAY_A
		);
		$counts = array();
		foreach ( array( 'sent', 'live', 'review', 'held', 'problems' ) as $key ) {
			$counts[ $key ] = is_array( $row ) && isset( $row[ $key ] ) ? (int) $row[ $key ] : 0;
		}
		wp_cache_set( 'counts', $counts, 'mapish', MINUTE_IN_SECONDS );
		return $counts;
	}

	/**
	 * Tiles with the product counts.
	 */
	private static function render_stats() {
		$c   = self::counts();
		$pct = $c['sent'] > 0 ? (int) round( 100 * min( $c['live'], $c['sent'] ) / $c['sent'] ) : 0;
		?>
		<ul class="mapish-stats">
			<li class="mapish-stat mapish-stat-live">
				<span class="mapish-stat-num" data-mapish-count="<?php echo esc_attr( $c['live'] ); ?>"><?php echo esc_html( number_format_i18n( $c['live'] ) ); ?></span>
				<span class="mapish-stat-label"><?php echo esc_html( Labels::item_status( 'active' ) ); ?></span>
				<span class="mapish-meter" aria-hidden="true"><span style="width: <?php echo esc_attr( $pct ); ?>%"></span></span>
				<span class="mapish-stat-sub">
					<?php
					/* translators: 1: number of products live on Mapish, 2: number of products sent to Mapish */
					echo esc_html( sprintf( __( '%1$s of %2$s sent products', 'mapish-for-woocommerce' ), number_format_i18n( $c['live'] ), number_format_i18n( $c['sent'] ) ) );
					?>
				</span>
			</li>
			<li class="mapish-stat mapish-stat-review<?php echo esc_attr( $c['review'] > 0 ? '' : ' is-zero' ); ?>">
				<span class="mapish-stat-num" data-mapish-count="<?php echo esc_attr( $c['review'] ); ?>"><?php echo esc_html( number_format_i18n( $c['review'] ) ); ?></span>
				<span class="mapish-stat-label"><?php echo esc_html( Labels::item_status( 'pending_review' ) ); ?></span>
			</li>
			<li class="mapish-stat mapish-stat-held<?php echo esc_attr( $c['held'] > 0 ? '' : ' is-zero' ); ?>">
				<span class="mapish-stat-num" data-mapish-count="<?php echo esc_attr( $c['held'] ); ?>"><?php echo esc_html( number_format_i18n( $c['held'] ) ); ?></span>
				<span class="mapish-stat-label"><?php esc_html_e( 'Price checks', 'mapish-for-woocommerce' ); ?></span>
				<?php if ( $c['held'] > 0 ) : ?>
					<a class="mapish-stat-sub" href="<?php echo esc_url( Labels::price_check_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( Labels::price_check() ); ?></a>
				<?php endif; ?>
			</li>
			<li class="mapish-stat mapish-stat-problems<?php echo esc_attr( $c['problems'] > 0 ? '' : ' is-zero' ); ?>">
				<span class="mapish-stat-num" data-mapish-count="<?php echo esc_attr( $c['problems'] ); ?>"><?php echo esc_html( number_format_i18n( $c['problems'] ) ); ?></span>
				<span class="mapish-stat-label"><?php esc_html_e( 'Need attention', 'mapish-for-woocommerce' ); ?></span>
				<?php if ( $c['problems'] > 0 ) : ?>
					<a class="mapish-stat-sub" href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>"><?php esc_html_e( 'See the Mapish column in the product list', 'mapish-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</li>
		</ul>
		<?php
	}

	/**
	 * Card heading with its step number (0 for no number).
	 *
	 * @param int    $step  Step number.
	 * @param string $title Heading.
	 * @param bool   $done  Whether the step is done.
	 */
	private static function card_head( $step, $title, $done ) {
		?>
		<div class="mapish-card-head">
			<?php if ( $step > 0 ) : ?>
				<span class="<?php echo esc_attr( $done ? 'mapish-step is-done' : 'mapish-step' ); ?>" aria-hidden="true"><?php echo esc_html( number_format_i18n( $step ) ); ?></span>
			<?php else : ?>
				<span class="mapish-step mapish-step-icon dashicons dashicons-backup" aria-hidden="true"></span>
			<?php endif; ?>
			<h2><?php echo esc_html( $title ); ?></h2>
		</div>
		<?php
	}

	/**
	 * Nonce and referer fields for one form. Same field names as
	 * wp_nonce_field(), so check_admin_referer() reads them, but with no id
	 * attribute: this screen has several forms and ids must be unique.
	 *
	 * @param string $action Nonce action.
	 */
	private static function nonce_field( $action ) {
		?>
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $action ) ); ?>">
		<?php
		wp_referer_field();
	}

	/**
	 * Connection card.
	 *
	 * @param array|null $conn   Connection.
	 * @param string     $status Status.
	 */
	private static function render_connection( $conn, $status ) {
		$post = admin_url( 'admin-post.php' );
		?>
		<section class="mapish-card mapish-card-connection" id="mapish-connection">
			<?php self::card_head( 1, __( 'Connection', 'mapish-for-woocommerce' ), null !== $conn && 'connected' === $status ); ?>
			<?php if ( null === $conn && ! current_user_can( self::OWNER_CAP ) ) : ?>
				<p><?php esc_html_e( 'Not connected. Ask a site administrator to connect this website to Mapish.', 'mapish-for-woocommerce' ); ?></p>
			<?php elseif ( null === $conn ) : ?>
				<div class="mapish-split">
					<div class="mapish-split-main">
						<p><?php esc_html_e( 'You will sign in to your Mapish business account, choose which of your locations show these products, and come back here. Nothing is sent until you turn on the sync below.', 'mapish-for-woocommerce' ); ?></p>
						<form method="post" action="<?php echo esc_url( $post ); ?>">
							<input type="hidden" name="action" value="mapish_connect">
							<?php self::nonce_field( 'mapish_connect' ); ?>
							<?php submit_button( __( 'Connect to Mapish', 'mapish-for-woocommerce' ), 'primary mapish-cta', '', false ); ?>
						</form>
						<details class="mapish-details">
							<summary><?php esc_html_e( 'Cannot use the sign-in step? Paste a key instead', 'mapish-for-woocommerce' ); ?></summary>
							<p><?php esc_html_e( 'Create a key in your Mapish business account under Business connections, then paste it here. It is stored encrypted and never shown again.', 'mapish-for-woocommerce' ); ?></p>
							<form method="post" action="<?php echo esc_url( $post ); ?>" class="mapish-key-form">
								<input type="hidden" name="action" value="mapish_key">
								<?php self::nonce_field( 'mapish_key' ); ?>
								<label for="mapish-key" class="screen-reader-text"><?php esc_html_e( 'Mapish key', 'mapish-for-woocommerce' ); ?></label>
								<input type="password" id="mapish-key" name="mapish_key" class="regular-text" autocomplete="off" spellcheck="false" placeholder="mpk_live_">
								<?php submit_button( __( 'Connect with key', 'mapish-for-woocommerce' ), 'secondary', '', false ); ?>
							</form>
						</details>
					</div>
					<ol class="mapish-how">
						<li><?php esc_html_e( 'Sign in to your Mapish business account.', 'mapish-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Choose which of your locations show these products.', 'mapish-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Pick products, check them, then turn on the sync.', 'mapish-for-woocommerce' ); ?></li>
					</ol>
				</div>
			<?php else : ?>
				<div class="mapish-split">
					<table class="mapish-facts">
						<tr><th scope="row"><?php esc_html_e( 'Status', 'mapish-for-woocommerce' ); ?></th><td><span class="mapish-status mapish-status-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( Labels::connection_status( $status ) ); ?></span></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Business', 'mapish-for-woocommerce' ); ?></th><td><?php echo esc_html( '' !== $conn['business']['name'] ? $conn['business']['name'] : __( 'Not loaded yet', 'mapish-for-woocommerce' ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Locations', 'mapish-for-woocommerce' ); ?></th><td><?php echo esc_html( $conn['locations'] ? implode( ', ', wp_list_pluck( $conn['locations'], 'name' ) ) : __( 'None', 'mapish-for-woocommerce' ) ); ?></td></tr>
						<?php if ( ! empty( $conn['limits']['plan'] ) ) : ?>
							<tr><th scope="row"><?php esc_html_e( 'Plan', 'mapish-for-woocommerce' ); ?></th><td><?php echo esc_html( Labels::plan( $conn['limits']['plan'] ) ); ?></td></tr>
						<?php endif; ?>
						<tr><th scope="row"><?php esc_html_e( 'Key', 'mapish-for-woocommerce' ); ?></th><td><code><?php echo esc_html( $conn['key_id'] . '…' ); ?></code></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Connected', 'mapish-for-woocommerce' ); ?></th><td><?php echo esc_html( self::when( $conn['connected_at'] ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Last checked', 'mapish-for-woocommerce' ); ?></th><td><?php echo esc_html( $conn['checked_at'] ? self::when( $conn['checked_at'] ) : __( 'Never', 'mapish-for-woocommerce' ) ); ?></td></tr>
					</table>
					<div class="mapish-split-side">
						<?php if ( 'plan_required' === $status ) : ?>
							<p><a class="button button-primary" href="<?php echo esc_url( Api::portal() . '/plans' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Choose a Mapish plan', 'mapish-for-woocommerce' ); ?></a></p>
						<?php endif; ?>
						<?php if ( Connection::SITE_MOVED === $status ) : ?>
							<p><?php esc_html_e( 'The connection was made on another site address, so this copy sends nothing and keeps the original site working. To list this site instead, connect again: that creates a new key for this address.', 'mapish-for-woocommerce' ); ?></p>
						<?php endif; ?>
						<div class="mapish-row">
							<?php if ( in_array( $status, array( 'reconnect_needed', Connection::SITE_MOVED ), true ) && current_user_can( self::OWNER_CAP ) ) : ?>
								<form method="post" action="<?php echo esc_url( $post ); ?>">
									<input type="hidden" name="action" value="mapish_connect">
									<?php self::nonce_field( 'mapish_connect' ); ?>
									<?php submit_button( __( 'Reconnect', 'mapish-for-woocommerce' ), 'primary', '', false ); ?>
								</form>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( $post ); ?>">
								<input type="hidden" name="action" value="mapish_action">
								<input type="hidden" name="do" value="refresh">
								<?php self::nonce_field( 'mapish_action' ); ?>
								<?php submit_button( __( 'Refresh status', 'mapish-for-woocommerce' ), 'secondary', '', false ); ?>
							</form>
						</div>
						<?php if ( current_user_can( self::OWNER_CAP ) ) : ?>
						<details class="mapish-details mapish-danger">
							<summary><?php esc_html_e( 'Disconnect', 'mapish-for-woocommerce' ); ?></summary>
							<?php if ( Connection::SITE_MOVED === $status ) : ?>
								<p><?php esc_html_e( 'On this copy, disconnecting only forgets the key here. The original site keeps its connection.', 'mapish-for-woocommerce' ); ?></p>
							<?php else : ?>
								<p><?php esc_html_e( 'Disconnecting revokes the key and stops all updates. Your items are hidden on Mapish at once. They come back if you connect again within 30 days. After that they are archived for 30 more days, then deleted.', 'mapish-for-woocommerce' ); ?></p>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( $post ); ?>">
								<input type="hidden" name="action" value="mapish_disconnect">
								<?php self::nonce_field( 'mapish_disconnect' ); ?>
								<?php submit_button( __( 'Yes, disconnect', 'mapish-for-woocommerce' ), 'delete', '', false ); ?>
							</form>
						</details>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Settings form.
	 *
	 * @param array $settings Settings.
	 * @param array $conn     Connection.
	 */
	private static function render_settings( array $settings, array $conn ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 200,
				'orderby'    => 'name',
			)
		);
		$terms = is_array( $terms ) ? $terms : array();
		?>
		<section class="mapish-card mapish-card-settings">
			<?php self::card_head( 2, __( 'What to show on Mapish', 'mapish-for-woocommerce' ), ! empty( $settings['sync_enabled'] ) ); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mapish_save">
				<?php self::nonce_field( 'mapish_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Sync', 'mapish-for-woocommerce' ); ?></th>
						<td>
							<label class="mapish-switch"><input type="checkbox" name="sync_enabled" value="1" <?php checked( $settings['sync_enabled'] ); ?> <?php disabled( ! current_user_can( self::OWNER_CAP ) ); ?>> <span><?php esc_html_e( 'Send products to Mapish', 'mapish-for-woocommerce' ); ?></span></label>
							<p class="description"><?php esc_html_e( 'Off until you turn it on. New items are checked by Mapish before they show.', 'mapish-for-woocommerce' ); ?></p>
							<?php if ( ! current_user_can( self::OWNER_CAP ) ) : ?>
								<p class="description"><?php esc_html_e( 'Only a site administrator can turn the sync on or off or change which products are sent.', 'mapish-for-woocommerce' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Products', 'mapish-for-woocommerce' ); ?></th>
						<td>
							<fieldset class="mapish-choices">
								<legend class="screen-reader-text"><?php esc_html_e( 'Products', 'mapish-for-woocommerce' ); ?></legend>
								<label class="mapish-choice"><input type="radio" name="scope" value="selected" <?php checked( 'selected', $settings['scope'] ); ?> <?php disabled( ! current_user_can( self::OWNER_CAP ) ); ?>> <span><?php esc_html_e( 'Only products I tick (the "Show on Mapish" box on each product)', 'mapish-for-woocommerce' ); ?></span></label>
								<label class="mapish-choice"><input type="radio" name="scope" value="categories" <?php checked( 'categories', $settings['scope'] ); ?> <?php disabled( ! current_user_can( self::OWNER_CAP ) ); ?>> <span><?php esc_html_e( 'Products in the categories ticked below', 'mapish-for-woocommerce' ); ?></span></label>
								<label class="mapish-choice"><input type="radio" name="scope" value="all" <?php checked( 'all', $settings['scope'] ); ?> <?php disabled( ! current_user_can( self::OWNER_CAP ) ); ?>> <span><?php esc_html_e( 'All published products', 'mapish-for-woocommerce' ); ?></span></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Simple and external products are supported. Hidden, draft and password-protected products are never sent.', 'mapish-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<?php if ( $terms ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Website categories', 'mapish-for-woocommerce' ); ?></th>
						<td>
							<div class="mapish-map-wrap">
							<table class="mapish-map">
								<thead><tr><th><?php esc_html_e( 'Send', 'mapish-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Website category', 'mapish-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Mapish category', 'mapish-for-woocommerce' ); ?></th></tr></thead>
								<tbody>
								<?php foreach ( $terms as $term ) : ?>
									<?php $tid = (int) $term->term_id; ?>
									<tr>
										<td><input type="checkbox" name="categories[]" value="<?php echo esc_attr( $tid ); ?>" id="mapish-cat-<?php echo esc_attr( $tid ); ?>" <?php checked( in_array( $tid, $settings['categories'], true ) ); ?>></td>
										<td><label for="mapish-cat-<?php echo esc_attr( $tid ); ?>"><?php echo esc_html( $term->name ); ?></label></td>
										<td>
											<select name="category_map[<?php echo esc_attr( $tid ); ?>]" aria-label="<?php echo esc_attr( $term->name ); ?>">
												<option value=""><?php esc_html_e( 'Use the default', 'mapish-for-woocommerce' ); ?></option>
												<?php foreach ( Settings::CATEGORIES as $cat ) : ?>
													<option value="<?php echo esc_attr( $cat ); ?>" <?php selected( isset( $settings['category_map'][ $tid ] ) ? $settings['category_map'][ $tid ] : '', $cat ); ?>><?php echo esc_html( Labels::category( $cat ) ); ?></option>
												<?php endforeach; ?>
											</select>
										</td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
							</div>
							<p class="description"><?php esc_html_e( 'The "Send" boxes are used when "Products in the categories ticked below" is chosen.', 'mapish-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="mapish-default-cat"><?php esc_html_e( 'Default Mapish category', 'mapish-for-woocommerce' ); ?></label></th>
						<td>
							<select id="mapish-default-cat" name="default_category">
								<?php foreach ( Settings::CATEGORIES as $cat ) : ?>
									<option value="<?php echo esc_attr( $cat ); ?>" <?php selected( $settings['default_category'], $cat ); ?>><?php echo esc_html( Labels::category( $cat ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<?php if ( $conn['locations'] ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Locations', 'mapish-for-woocommerce' ); ?></th>
						<td>
							<fieldset class="mapish-checks">
								<legend class="screen-reader-text"><?php esc_html_e( 'Locations', 'mapish-for-woocommerce' ); ?></legend>
								<?php foreach ( $conn['locations'] as $loc ) : ?>
									<label><input type="checkbox" name="location_ids[]" value="<?php echo esc_attr( $loc['id'] ); ?>" <?php checked( in_array( $loc['id'], $settings['location_ids'], true ) ); ?>> <?php echo esc_html( $loc['name'] ); ?></label>
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Leave all unticked to show products at every location on this connection.', 'mapish-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Details sent', 'mapish-for-woocommerce' ); ?></th>
						<td>
							<fieldset class="mapish-checks">
								<legend class="screen-reader-text"><?php esc_html_e( 'Details sent', 'mapish-for-woocommerce' ); ?></legend>
								<label><input type="checkbox" name="send_description" value="1" <?php checked( $settings['send_description'] ); ?>> <?php esc_html_e( 'Short description', 'mapish-for-woocommerce' ); ?></label>
								<label><input type="checkbox" name="send_link" value="1" <?php checked( $settings['send_link'] ); ?>> <?php esc_html_e( 'Link to the product page (HTTPS sites only)', 'mapish-for-woocommerce' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Name, category, price, sale price and dates, currency and stock level are always sent. No customer or order data is ever sent.', 'mapish-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<?php if ( current_user_can( self::OWNER_CAP ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall', 'mapish-for-woocommerce' ); ?></th>
						<td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete these settings and the activity log when the plugin is deleted', 'mapish-for-woocommerce' ); ?></label></td>
					</tr>
					<?php endif; ?>
				</table>
				<?php submit_button( __( 'Save settings', 'mapish-for-woocommerce' ), 'primary', '' ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * Check and sync buttons, and the last check's results.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_tools( array $settings ) {
		$post = admin_url( 'admin-post.php' );
		$last = get_user_meta( get_current_user_id(), 'mapish_last_dry_run', true );
		$has  = is_array( $last ) && isset( $last['summary']['outcomes'] ) && is_array( $last['summary']['outcomes'] );
		?>
		<section class="mapish-card mapish-card-tools">
			<?php self::card_head( 3, __( 'Check and sync', 'mapish-for-woocommerce' ), $has ); ?>
			<p><?php esc_html_e( 'Check products asks Mapish to test every product that would be sent, without saving anything. Use it before turning on the sync.', 'mapish-for-woocommerce' ); ?></p>
			<div class="mapish-row">
				<form method="post" action="<?php echo esc_url( $post ); ?>">
					<input type="hidden" name="action" value="mapish_action">
					<input type="hidden" name="do" value="dry_run">
					<?php self::nonce_field( 'mapish_action' ); ?>
					<?php submit_button( __( 'Check products', 'mapish-for-woocommerce' ), 'secondary', '', false ); ?>
				</form>
				<?php if ( $settings['sync_enabled'] && Connection::can_write() ) : ?>
					<form method="post" action="<?php echo esc_url( $post ); ?>">
						<input type="hidden" name="action" value="mapish_action">
						<input type="hidden" name="do" value="sync_now">
						<?php self::nonce_field( 'mapish_action' ); ?>
						<?php submit_button( __( 'Sync all now', 'mapish-for-woocommerce' ), 'secondary', '', false ); ?>
					</form>
				<?php endif; ?>
			</div>
			<?php if ( $has ) : ?>
				<?php $s = $last['summary']; ?>
				<h3 class="mapish-subhead">
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Last check: %s', 'mapish-for-woocommerce' ), self::when( isset( $last['t'] ) ? $last['t'] : 0 ) ) );
					?>
				</h3>
				<ul class="mapish-results mapish-result-grid">
					<li class="mapish-r-good"><strong><?php echo esc_html( number_format_i18n( (int) $s['outcomes']['created'] ) ); ?></strong><span><?php esc_html_e( 'Would be added', 'mapish-for-woocommerce' ); ?></span></li>
					<li class="mapish-r-good"><strong><?php echo esc_html( number_format_i18n( (int) $s['outcomes']['updated'] ) ); ?></strong><span><?php esc_html_e( 'Would be updated', 'mapish-for-woocommerce' ); ?></span></li>
					<li class="mapish-r-calm"><strong><?php echo esc_html( number_format_i18n( (int) $s['outcomes']['unchanged'] ) ); ?></strong><span><?php esc_html_e( 'Already up to date', 'mapish-for-woocommerce' ); ?></span></li>
					<li class="mapish-r-wait"><strong><?php echo esc_html( number_format_i18n( (int) $s['outcomes']['held_for_review'] ) ); ?></strong><span><?php esc_html_e( 'Price change would wait for your approval', 'mapish-for-woocommerce' ); ?></span></li>
					<li class="mapish-r-bad"><strong><?php echo esc_html( number_format_i18n( (int) $s['outcomes']['failed'] ) ); ?></strong><span><?php esc_html_e( 'Would be refused', 'mapish-for-woocommerce' ); ?></span></li>
					<?php foreach ( (array) $s['skipped'] as $reason => $count ) : ?>
						<li class="mapish-r-calm"><strong><?php echo esc_html( number_format_i18n( (int) $count ) ); ?></strong><span>
						<?php
						/* translators: %s: reason, for example "Not published" */
						echo esc_html( sprintf( __( 'Not sent: %s', 'mapish-for-woocommerce' ), Labels::skip_reason( (string) $reason ) ) );
						?>
						</span></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( ! empty( $s['more'] ) ) : ?>
					<p class="description"><?php esc_html_e( 'Only the first 500 products were checked.', 'mapish-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $s['errors'] ) ) : ?>
					<table class="widefat striped mapish-results mapish-errors">
						<thead><tr><th><?php esc_html_e( 'Product', 'mapish-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Problem', 'mapish-for-woocommerce' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( (array) $s['errors'] as $err ) : ?>
							<?php $pid = isset( $err['product_id'] ) ? (int) $err['product_id'] : 0; ?>
							<tr>
								<td><a href="<?php echo esc_url( (string) get_edit_post_link( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a></td>
								<td><?php echo esc_html( Labels::product_error( isset( $err['error'] ) ? (string) $err['error'] : '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Activity log.
	 */
	private static function render_log() {
		$entries = Log::recent( 30 );
		?>
		<section class="mapish-card mapish-activity">
			<?php self::card_head( 0, __( 'Activity', 'mapish-for-woocommerce' ), false ); ?>
			<?php if ( ! $entries ) : ?>
				<p class="mapish-empty"><?php esc_html_e( 'Nothing yet.', 'mapish-for-woocommerce' ); ?></p>
			<?php else : ?>
				<ol class="mapish-log">
				<?php foreach ( $entries as $entry ) : ?>
					<?php $t = isset( $entry['t'] ) ? (int) $entry['t'] : 0; ?>
					<li class="mapish-level-<?php echo esc_attr( isset( $entry['level'] ) ? $entry['level'] : 'info' ); ?>">
						<time datetime="<?php echo esc_attr( $t ? gmdate( 'c', $t ) : '' ); ?>"><?php echo esc_html( self::when( $t ) ); ?></time>
						<span><?php echo esc_html( Log::describe( $entry ) ); ?></span>
					</li>
				<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Date and time in the site's format and time zone.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function when( $ts ) {
		return $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts ) : '';
	}
}

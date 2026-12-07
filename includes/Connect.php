<?php
/**
 * Connect and disconnect.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Connect uses the authorization code flow with PKCE (S256). The business owner signs in to the Mapish
 * business portal, picks the locations, and is sent back here with a one-time code. The code, a
 * verifier only this site knows, and the exact redirect URI are exchanged for an API key.
 */
final class Connect {

	const PENDING     = 'mapish_oauth_pending';
	const SCOPES      = 'items:read items:write stock:write locations:read events:read';
	const TTL         = 600;
	const MAX_PENDING = 10;
	const PKCE_CHARS  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';
	const STATE_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

	/**
	 * Start connecting: remember a verifier and state, and return the portal URL to send the user to.
	 *
	 * @param int $user_id User who is connecting.
	 * @return string Portal URL.
	 */
	public static function begin( $user_id ) {
		$verifier = Util::random_string( 64, self::PKCE_CHARS );
		$state    = Util::random_string( 43, self::STATE_CHARS );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE (RFC 7636) requires base64url of the SHA-256 digest; no code is encoded.
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );

		// No nonce in the return address, because the portal sees it. The one-time state below,
		// held for this user only, is what protects the callback (see Admin\Page::handle_callback).
		$redirect_uri = add_query_arg( 'action', 'mapish_connect_callback', admin_url( 'admin-post.php' ) );

		$pending = self::pending();
		$now     = time();
		foreach ( $pending as $k => $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['expires'] ) || $entry['expires'] < $now ) {
				unset( $pending[ $k ] );
			}
		}
		uasort(
			$pending,
			function ( $a, $b ) {
				return $a['expires'] - $b['expires'];
			}
		);
		$excess = count( $pending ) - self::MAX_PENDING + 1;
		if ( $excess > 0 ) {
			$pending = array_slice( $pending, $excess, null, true );
		}
		$pending[ hash( 'sha256', $state ) ] = array(
			'user'         => (int) $user_id,
			'verifier'     => Crypto::encrypt( $verifier ),
			'redirect_uri' => $redirect_uri,
			'expires'      => $now + self::TTL,
		);
		update_option( self::PENDING, $pending, false );

		return add_query_arg(
			rawurlencode_deep(
				array(
					'response_type'         => 'code',
					'client_id'             => Api::CLIENT_ID,
					'redirect_uri'          => $redirect_uri,
					'site_url'              => self::site_origin( $redirect_uri ),
					'state'                 => $state,
					'code_challenge'        => $challenge,
					'code_challenge_method' => 'S256',
					'scope'                 => self::SCOPES,
				)
			),
			Api::portal() . '/connect/wordpress'
		);
	}

	/**
	 * Scheme, host and port of an address. Sent as the site address so the portal can check the
	 * return address is on this site.
	 *
	 * @param string $uri Address.
	 * @return string Origin, such as https://example.com.
	 */
	private static function site_origin( $uri ) {
		$parts  = wp_parse_url( $uri );
		$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . ( isset( $parts['host'] ) ? $parts['host'] : '' );
		if ( ! empty( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}
		return $origin;
	}

	/**
	 * Take a connect attempt out of the list, so its state can be used only once.
	 *
	 * @param string $state State from the return address.
	 * @return array|null The attempt, or null when there is none.
	 */
	private static function take( $state ) {
		$pending = self::pending();
		$hash    = hash( 'sha256', $state );
		$entry   = null;
		foreach ( $pending as $k => $v ) {
			if ( is_string( $k ) && hash_equals( $k, $hash ) ) {
				$entry = $v;
				unset( $pending[ $k ] );
				break;
			}
		}
		if ( $pending ) {
			update_option( self::PENDING, $pending, false );
		} else {
			delete_option( self::PENDING );
		}
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * The business cancelled on the portal: use up the attempt it started.
	 *
	 * @param mixed $state   State from the return address.
	 * @param int   $user_id Current user.
	 * @return bool True when the state belonged to an attempt this user started.
	 */
	public static function cancel( $state, $user_id ) {
		if ( ! is_string( $state ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $state ) ) {
			return false;
		}
		$entry = self::take( $state );
		return null !== $entry && (int) $entry['user'] === (int) $user_id;
	}

	/**
	 * Finish connecting with the code and state the portal sent back.
	 *
	 * @param mixed $code    Authorization code.
	 * @param mixed $state   State.
	 * @param int   $user_id Current user.
	 * @return true|WP_Error
	 */
	public static function complete( $code, $state, $user_id ) {
		if ( ! is_string( $state ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $state ) ) {
			return new WP_Error( 'mapish_bad_state', __( 'The connect link was not valid. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}

		// Take the entry out before anything else so a state can be used only once.
		$entry = self::take( $state );

		if ( ! is_array( $entry ) ) {
			return new WP_Error( 'mapish_bad_state', __( 'The connect link was not valid or was already used. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}
		if ( (int) $entry['user'] !== (int) $user_id ) {
			return new WP_Error( 'mapish_wrong_user', __( 'Connecting must be finished by the same user who started it.', 'mapish-for-woocommerce' ) );
		}
		if ( (int) $entry['expires'] < time() ) {
			return new WP_Error( 'mapish_expired', __( 'The connect link expired. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}
		if ( ! is_string( $code ) || ! preg_match( '/^[A-Za-z0-9_-]{20,128}$/', $code ) ) {
			return new WP_Error( 'mapish_bad_code', __( 'Mapish did not send a valid code. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}
		$verifier = Crypto::decrypt( $entry['verifier'] );
		if ( null === $verifier ) {
			return new WP_Error( 'mapish_bad_state', __( 'The connect link could not be checked. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}

		$r = Api::token( $code, $verifier, (string) $entry['redirect_uri'] );
		if ( ! $r['ok'] ) {
			Log::add( 'error', 'connect_failed', array( 's' => $r['code'] ) );
			return new WP_Error( 'mapish_token_failed', __( 'Mapish did not accept the connection. Start again from the Mapish settings screen.', 'mapish-for-woocommerce' ) );
		}
		$data = is_array( $r['data'] ) ? $r['data'] : array();
		$key  = isset( $data['access_token'] ) ? (string) $data['access_token'] : '';
		if ( ! preg_match( Connection::KEY_PATTERN, $key ) || ! isset( $data['token_type'] ) || 'bearer' !== strtolower( (string) $data['token_type'] ) ) {
			Log::add( 'error', 'connect_failed', array( 's' => 'bad_token_response' ) );
			return new WP_Error( 'mapish_token_failed', __( 'Mapish sent an unexpected answer. Try again later.', 'mapish-for-woocommerce' ) );
		}

		return self::finish( $key, isset( $data['connection_id'] ) ? (string) $data['connection_id'] : '', $user_id );
	}

	/**
	 * Connect with a key created in the Mapish business portal (for sites that cannot use the
	 * redirect, for example behind a firewall).
	 *
	 * @param mixed $key     Pasted key.
	 * @param int   $user_id Current user.
	 * @return true|WP_Error
	 */
	public static function connect_with_key( $key, $user_id ) {
		$key = is_string( $key ) ? trim( $key ) : '';
		if ( ! preg_match( Connection::KEY_PATTERN, $key ) ) {
			return new WP_Error( 'mapish_bad_key', __( 'That does not look like a Mapish key. Keys start with mpk_live_.', 'mapish-for-woocommerce' ) );
		}
		$check = Api::request(
			'GET',
			'/me',
			array(
				'key'          => $key,
				'side_effects' => false,
			)
		);
		if ( ! $check['ok'] ) {
			Log::add( 'error', 'connect_failed', array( 's' => $check['code'] ) );
			if ( 403 === $check['status'] && 'plan_required' === $check['code'] ) {
				return new WP_Error( 'mapish_plan_required', __( 'Business connections need an active paid Mapish plan.', 'mapish-for-woocommerce' ) );
			}
			return new WP_Error( 'mapish_key_rejected', __( 'Mapish did not accept that key.', 'mapish-for-woocommerce' ) );
		}
		$id = is_array( $check['data'] ) && isset( $check['data']['id'] ) ? (string) $check['data']['id'] : '';
		return self::finish( $key, $id, $user_id );
	}

	/**
	 * Store the new key, revoke the one it replaces, and load the connection details.
	 *
	 * @param string $key           API key.
	 * @param string $connection_id Connection id.
	 * @param int    $user_id       Current user.
	 * @return true
	 */
	private static function finish( $key, $connection_id, $user_id ) {
		$previous = Connection::store_key( $key, $connection_id, $user_id );
		if ( is_string( $previous ) && ! hash_equals( $previous, $key ) ) {
			Api::request(
				'DELETE',
				'/me',
				array(
					'key'          => $previous,
					'side_effects' => false,
				)
			);
		}

		$me = Api::request( 'GET', '/me' );
		if ( $me['ok'] && is_array( $me['data'] ) ) {
			Connection::apply_me( $me['data'] );
		}
		$c = Connection::data();
		Log::add( 'info', 'connected', array( 's' => isset( $c['business']['name'] ) ? $c['business']['name'] : '' ) );

		if ( Settings::get()['sync_enabled'] ) {
			Sync\State::set( 'needs_scan', true );
			Sync\Scheduler::soon( 'mapish_flush_items', 5 );
			Sync\Scheduler::ensure_recurring();
		}
		return true;
	}

	/**
	 * Disconnect: revoke the key on Mapish (best effort), then forget it here. Mapish hides the
	 * items at once: they return on reconnect within 30 days, are archived for 30 more, then deleted.
	 *
	 * @return bool True when Mapish confirmed the key was revoked.
	 */
	public static function disconnect() {
		$revoked = false;
		$copy    = Connection::site_moved();
		$key     = $copy ? null : Connection::key();
		if ( null !== $key ) {
			$r       = Api::request(
				'DELETE',
				'/me',
				array(
					'key'          => $key,
					'side_effects' => false,
				)
			);
			$revoked = $r['ok'] || 401 === $r['status'];
		}
		Connection::forget();
		delete_option( self::PENDING );
		delete_option( Sync\State::OPTION );
		Sync\Scheduler::clear_all();
		foreach ( Sync\Meta::REMOTE_KEYS as $meta_key ) {
			delete_post_meta_by_key( $meta_key );
		}
		if ( $copy ) {
			Log::add( 'info', 'disconnected_copy' );
		} else {
			Log::add( $revoked ? 'info' : 'warning', $revoked ? 'disconnected' : 'disconnected_local' );
		}
		return $revoked;
	}

	/**
	 * Pending connect attempts.
	 *
	 * @return array
	 */
	private static function pending() {
		$p = get_option( self::PENDING, array() );
		return is_array( $p ) ? $p : array();
	}
}

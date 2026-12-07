<?php
/**
 * HTTP client for the Mapish Partner API.
 *
 * @package Mapish
 */

namespace Mapish\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every request goes to the fixed Mapish hosts over HTTPS. Test hosts can be set with
 * MAPISH_API_BASE / MAPISH_PORTAL_BASE only on local, development or (HTTPS) staging sites.
 */
final class Api {

	const BASE      = 'https://api.mapish.app/partner/v1';
	const PORTAL    = 'https://business.mapish.app';
	const CLIENT_ID = 'mapish-wordpress';
	const MAX_BYTES = 2097152;
	const PAGE_SIZE = 100; // Most items GET /items returns per page.

	/**
	 * API base URL.
	 *
	 * @return string
	 */
	public static function base() {
		if ( defined( 'MAPISH_API_BASE' ) && self::override_allowed( MAPISH_API_BASE ) ) {
			return untrailingslashit( MAPISH_API_BASE );
		}
		return self::BASE;
	}

	/**
	 * Help and setup guide URL (the docs site that goes with the API base in use).
	 * MAPISH_DOCS_BASE can set the docs site on local, development or staging sites.
	 *
	 * @return string
	 */
	public static function docs() {
		$override = defined( 'MAPISH_DOCS_BASE' ) && self::override_allowed( MAPISH_DOCS_BASE ) ? MAPISH_DOCS_BASE : '';
		return self::docs_url( self::base(), $override );
	}

	/**
	 * Help and setup guide URL for an API base.
	 *
	 * @param string $api_base API base URL.
	 * @param string $override Docs site set by MAPISH_DOCS_BASE, or empty.
	 * @return string
	 */
	public static function docs_url( $api_base, $override = '' ) {
		if ( '' !== $override ) {
			return untrailingslashit( $override ) . '/wordpress/';
		}
		return 'https://developer' . self::env_suffix( $api_base ) . '.mapish.app/wordpress/';
	}

	/**
	 * Business portal base URL. MAPISH_PORTAL_BASE sets it on local, development or staging sites;
	 * otherwise it follows the API host (production, pre-production or development).
	 *
	 * @return string
	 */
	public static function portal() {
		if ( defined( 'MAPISH_PORTAL_BASE' ) && self::override_allowed( MAPISH_PORTAL_BASE ) ) {
			return untrailingslashit( MAPISH_PORTAL_BASE );
		}
		return self::portal_url( self::base() );
	}

	/**
	 * Business portal base URL for an API base.
	 *
	 * @param string $api_base API base URL.
	 * @return string
	 */
	public static function portal_url( $api_base ) {
		return 'https://business' . self::env_suffix( $api_base ) . '.mapish.app';
	}

	/**
	 * Which Mapish environment an API address belongs to.
	 *
	 * @param string $api_base API base URL.
	 * @return string Empty for production, "-preprod" or "-dev". Unknown hosts are production.
	 */
	private static function env_suffix( $api_base ) {
		$host = wp_parse_url( (string) $api_base, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( $host ) : '';
		if ( 'api-preprod.mapish.app' === $host || 'preprod.mapish.app' === $host ) {
			return '-preprod';
		}
		if ( 'dev.mapish.app' === $host || ( strlen( $host ) > 15 && '-dev.mapish.app' === substr( $host, -15 ) ) ) {
			return '-dev';
		}
		return '';
	}

	/**
	 * Is a test host allowed on this site?
	 *
	 * @param mixed $url Candidate base URL.
	 * @return bool
	 */
	private static function override_allowed( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$env = wp_get_environment_type();
		if ( in_array( $env, array( 'local', 'development' ), true ) ) {
			// Plain http only to a test server on this machine or its private test network.
			return 'https' === $parts['scheme'] || ( 'http' === $parts['scheme'] && self::local_host( $parts['host'] ) );
		}
		return 'staging' === $env && 'https' === $parts['scheme'];
	}

	/**
	 * Is the host on this machine or a private test network: localhost, a loopback address, a
	 * name ending in .localhost or .test, or a one-word name such as a container's?
	 *
	 * @param string $host Host from wp_parse_url().
	 * @return bool
	 */
	private static function local_host( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		if ( in_array( $host, array( 'localhost', '::1' ), true ) || preg_match( '/^127(\.[0-9]{1,3}){3}$/', $host ) ) {
			return true;
		}
		// One word starting with a letter, so it can never be read as a numeric address.
		if ( preg_match( '/^[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/', $host ) ) {
			return true;
		}
		return (bool) preg_match( '/\.(localhost|test)$/', $host );
	}

	/**
	 * User-Agent sent with every request.
	 *
	 * @return string
	 */
	public static function user_agent() {
		return sprintf(
			'Mapish-for-WooCommerce/%s (WordPress/%s; WooCommerce/%s)',
			MAPISH_PLUGIN_VERSION,
			get_bloginfo( 'version' ),
			defined( 'WC_VERSION' ) ? WC_VERSION : '0'
		);
	}

	/**
	 * Exchange an authorization code for an API key.
	 *
	 * @param string $code         Code from the portal.
	 * @param string $verifier     PKCE verifier.
	 * @param string $redirect_uri Redirect URI used in the authorize step.
	 * @return array Result (see request()).
	 */
	public static function token( $code, $verifier, $redirect_uri ) {
		$response = wp_remote_post(
			self::base() . '/oauth/token',
			array(
				'timeout'             => 20,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => self::user_agent(),
				'headers'             => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/x-www-form-urlencoded',
				),
				'body'                => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'code_verifier' => $verifier,
					'redirect_uri'  => $redirect_uri,
					'client_id'     => self::CLIENT_ID,
				),
			)
		);
		return self::parse( $response );
	}

	/**
	 * Call the Partner API with the stored key.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path after the base, starting with a slash.
	 * @param array  $opts   query (array), body (array), file (array: data, name, type, fields; sent as
	 *                       multipart/form-data), key (string, use instead of the stored key),
	 *                       side_effects (bool, default true), timeout (int).
	 * @return array {ok, status, data, code, retry_after}
	 */
	public static function request( $method, $path, array $opts = array() ) {
		$opts = array_merge(
			array(
				'query'        => array(),
				'body'         => null,
				'file'         => null,
				'key'          => null,
				'side_effects' => true,
				'timeout'      => 25,
			),
			$opts
		);

		$key = null === $opts['key'] ? Connection::key() : $opts['key'];
		if ( ! is_string( $key ) || ! preg_match( Connection::KEY_PATTERN, $key ) ) {
			if ( $opts['side_effects'] && Connection::is_connected() ) {
				if ( 'reconnect_needed' !== Connection::status() ) {
					Log::add( 'error', 'key_unreadable' );
				}
				Connection::set_status( 'reconnect_needed' );
			}
			return self::result( false, 0, null, 'no_key', 0 );
		}
		if ( Connection::site_moved() && hash_equals( (string) Connection::key(), $key ) ) {
			return self::result( false, 0, null, 'site_moved', 0 );
		}

		$url = self::base() . $path;
		if ( $opts['query'] ) {
			$url = add_query_arg( rawurlencode_deep( $opts['query'] ), $url );
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $key,
			'Accept'        => 'application/json',
		);
		if ( in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			$headers['Idempotency-Key'] = Util::uuid4();
		}
		$args = array(
			'method'              => $method,
			'timeout'             => max( 5, min( 30, (int) $opts['timeout'] ) ),
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => self::MAX_BYTES,
			'user-agent'          => self::user_agent(),
			'headers'             => $headers,
		);
		if ( null !== $opts['body'] ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $opts['body'] );
		} elseif ( is_array( $opts['file'] ) ) {
			$boundary                        = 'mapish' . str_replace( '-', '', Util::uuid4() );
			$args['headers']['Content-Type'] = 'multipart/form-data; boundary=' . $boundary;
			$args['body']                    = self::multipart( $boundary, $opts['file'] );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			// One retry for a dropped connection, with the same Idempotency-Key.
			$response = wp_remote_request( $url, $args );
		}
		$result = self::parse( $response );

		if ( $opts['side_effects'] ) {
			self::side_effects( $result );
		}
		return $result;
	}

	/**
	 * Build a multipart/form-data body with one file and some text fields.
	 *
	 * @param string $boundary Boundary string.
	 * @param array  $file     data, name, type and fields.
	 * @return string
	 */
	private static function multipart( $boundary, array $file ) {
		$eol  = "\r\n";
		$body = '';
		foreach ( isset( $file['fields'] ) && is_array( $file['fields'] ) ? $file['fields'] : array() as $name => $value ) {
			$body .= '--' . $boundary . $eol . 'Content-Disposition: form-data; name="' . preg_replace( '/[^a-z0-9_]/i', '', (string) $name ) . '"' . $eol . $eol . $value . $eol;
		}
		$name  = preg_replace( '/[^A-Za-z0-9._-]/', '_', (string) $file['name'] );
		$type  = preg_replace( '/[^a-z0-9.+\/-]/i', '', (string) $file['type'] );
		$body .= '--' . $boundary . $eol . 'Content-Disposition: form-data; name="file"; filename="' . $name . '"' . $eol . 'Content-Type: ' . $type . $eol . $eol . $file['data'] . $eol;
		return $body . '--' . $boundary . '--' . $eol;
	}

	/**
	 * Turn a WordPress HTTP response into a result array.
	 *
	 * @param array|\WP_Error $response Response.
	 * @return array
	 */
	private static function parse( $response ) {
		if ( is_wp_error( $response ) ) {
			return self::result( false, 0, null, 'transport', 0 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = '' === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			$data = null;
		}
		$code = '';
		if ( $status < 200 || $status >= 300 ) {
			if ( is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ) {
				$code = sanitize_key( $data['code'] );
			} elseif ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$code = sanitize_key( $data['error'] );
			} else {
				$code = 'http_' . $status;
			}
		}
		$retry = 0;
		if ( 429 === $status || 503 === $status ) {
			$header = wp_remote_retrieve_header( $response, 'retry-after' );
			$retry  = is_numeric( $header ) ? (int) $header : 60;
			$retry  = max( 1, min( 3600, $retry ) );
		}
		return self::result( $status >= 200 && $status < 300, $status, $data, $code, $retry );
	}

	/**
	 * Result array.
	 *
	 * @param bool       $ok          2xx.
	 * @param int        $status      HTTP status, 0 when the request failed.
	 * @param array|null $data        Decoded JSON.
	 * @param string     $code        Error code.
	 * @param int        $retry_after Seconds to wait before trying again.
	 * @return array
	 */
	private static function result( $ok, $status, $data, $code, $retry_after ) {
		return array(
			'ok'          => $ok,
			'status'      => $status,
			'data'        => $data,
			'code'        => $code,
			'retry_after' => $retry_after,
		);
	}

	/**
	 * Update the connection state from an error, and work out back-off times.
	 *
	 * @param array $result Result (retry_after is filled in for server errors).
	 */
	private static function side_effects( array &$result ) {
		$status = $result['status'];
		if ( $result['ok'] ) {
			if ( Sync\State::get( 'backoff', 0 ) ) {
				Sync\State::set( 'backoff', 0 );
			}
			return;
		}
		if ( 401 === $status ) {
			Connection::set_status( 'reconnect_needed' );
		} elseif ( 403 === $status && 'plan_required' === $result['code'] ) {
			Connection::set_status( 'plan_required' );
		} elseif ( 403 === $status && 'connection_paused' === $result['code'] ) {
			Connection::set_status( 'paused' );
		} elseif ( 429 === $status ) {
			Log::add( 'warning', 'rate_limited', array( 'n' => $result['retry_after'] ) );
		} elseif ( 0 === $status || $status >= 500 ) {
			$n = (int) Sync\State::get( 'backoff', 0 );
			if ( $result['retry_after'] < 1 ) {
				$result['retry_after'] = (int) min( 3600, 60 * pow( 2, min( $n, 6 ) ) );
			}
			Sync\State::set( 'backoff', $n + 1 );
			Log::add( 'warning', 'server_error', array( 'n' => $result['retry_after'] ) );
		} elseif ( $status >= 400 && ! in_array( $status, array( 404, 409 ), true ) ) {
			Log::add( 'error', 'request_rejected', array( 's' => $result['code'] ) );
		}
	}
}

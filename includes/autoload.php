<?php
/**
 * Class autoloader for the Mapish\Plugin namespace.
 *
 * @package Mapish
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'MAPISH_AUTOLOADER_LOADED' ) ) {
	define( 'MAPISH_AUTOLOADER_LOADED', true );

	spl_autoload_register(
		static function ( $class_name ) {
			$prefix = 'Mapish\\Plugin\\';
			if ( 0 !== strpos( $class_name, $prefix ) ) {
				return;
			}
			$relative = substr( $class_name, strlen( $prefix ) );
			if ( ! preg_match( '/^[A-Za-z]+(\\\\[A-Za-z]+)*$/', $relative ) ) {
				return;
			}
			$file = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
}

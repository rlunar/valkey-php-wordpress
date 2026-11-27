<?php
/**
 * PSR-4 autoloader for Valkey\ObjectCache. The drop-in loads before plugins and before
 * any Composer autoloader, so the plugin does not depend on vendor/ at runtime.
 *
 * @package Valkey\ObjectCache
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Valkey\\ObjectCache\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

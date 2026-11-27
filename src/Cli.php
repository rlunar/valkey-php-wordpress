<?php
/**
 * WP-CLI commands: wp valkey status|enable|disable|flush.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Manage the Valkey object cache.
 */
final class Cli {

	/**
	 * Show connection, server and drop-in status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function status( array $args, array $assoc_args ): void {
		$dropin = DropIn::create();
		$info   = array(
			'drop_in'      => $dropin->status(),
			'drop_in_name' => $dropin->installed_name(),
		);
		$cache  = $GLOBALS['wp_object_cache'] ?? null;
		if ( $cache instanceof ObjectCache ) {
			$info += $cache->info();
		} else {
			$info['status'] = 'not active (drop-in not loaded)';
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$config = $info['config'] ?? array();
		unset( $info['config'] );
		$rows = array();
		foreach ( $info as $key => $value ) {
			$rows[] = array(
				'key'   => $key,
				'value' => is_scalar( $value ) || null === $value ? (string) var_export( $value, true ) : (string) wp_json_encode( $value ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- CLI output.
			);
		}
		foreach ( (array) $config as $key => $value ) {
			$rows[] = array(
				'key'   => 'config.' . $key,
				'value' => (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES ),
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Install the drop-in (wp-content/object-cache.php). Does not flush Valkey.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Replace another plugin's object-cache.php.
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function enable( array $args, array $assoc_args ): void {
		if ( ! extension_loaded( 'valkey_glide' ) ) {
			\WP_CLI::error( 'The valkey_glide PHP extension is not loaded.' );
		}
		try {
			DropIn::create()->install( isset( $assoc_args['force'] ) );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::success( 'Object cache enabled. Run `wp valkey status` to check the connection.' );
	}

	/**
	 * Remove the drop-in. Does not flush Valkey.
	 */
	public function disable(): void {
		try {
			DropIn::create()->remove();
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::success( 'Object cache disabled.' );
	}

	/**
	 * Count keys (cluster-wide SCAN), for the whole prefix or one group.
	 *
	 * ## OPTIONS
	 *
	 * [--group=<group>]
	 * : Only this group (all blogs).
	 *
	 * [--sample=<n>]
	 * : How many key names to print.
	 * ---
	 * default: 10
	 * ---
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function keys( array $args, array $assoc_args ): void {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! $cache instanceof ObjectCache ) {
			\WP_CLI::error( 'The Valkey object cache is not active.' );
		}
		$pattern = $cache->pattern( $assoc_args['group'] ?? null );
		$result  = $cache->scan_keys( $pattern, (int) ( $assoc_args['sample'] ?? 10 ) );
		if ( null === $result ) {
			\WP_CLI::error( 'Scan failed: ' . (string) $cache->error() );
		}
		\WP_CLI::line( sprintf( '%d keys match %s', $result['count'], $pattern ) );
		foreach ( $result['sample'] as $name ) {
			\WP_CLI::line( '  ' . $name );
		}
	}

	/**
	 * Flush the cache, or one group.
	 *
	 * ## OPTIONS
	 *
	 * [--group=<group>]
	 * : Only this group (all blogs for non-global groups).
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function flush( array $args, array $assoc_args ): void {
		$ok = isset( $assoc_args['group'] ) ? wp_cache_flush_group( (string) $assoc_args['group'] ) : wp_cache_flush();
		if ( ! $ok ) {
			\WP_CLI::error( 'Flush failed. See `wp valkey status`.' );
		}
		\WP_CLI::success( isset( $assoc_args['group'] ) ? 'Group flushed.' : 'Cache flushed.' );
	}
}

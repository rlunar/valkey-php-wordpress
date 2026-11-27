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
	 * List servers with role, zone, version, memory and eviction.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function nodes( array $args, array $assoc_args ): void {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! $cache instanceof ObjectCache ) {
			\WP_CLI::error( 'The Valkey object cache is not active.' );
		}
		$nodes = $cache->nodes();
		if ( null === $nodes ) {
			\WP_CLI::error( 'Could not read node information: ' . (string) $cache->error() );
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $nodes, array( 'address', 'role', 'zone', 'version', 'maxmemory_policy', 'used_memory', 'maxmemory', 'evicted_keys' ) );
		foreach ( Health::findings( $cache, $nodes ) as $finding ) {
			\WP_CLI::line( strtoupper( $finding['status'] ) . ': ' . $finding['message'] );
		}
	}

	/**
	 * Switch from Redis Object Cache (rhubarbgroup/redis-cache) to Valkey Object Cache.
	 *
	 * Uses the existing WP_REDIS_* settings (host, port, password, prefix, timeouts, ...).
	 * The key layout differs, so the cache starts cold. Redis Object Cache is deactivated
	 * without running its deactivation hook, which would FLUSHDB the whole database.
	 *
	 * ## OPTIONS
	 *
	 * [--delete-old-keys]
	 * : Delete the keys Redis Object Cache wrote (SCAN + UNLINK of its key pattern). They have no TTL
	 * unless WP_REDIS_MAXTTL was set, so they otherwise stay until evicted.
	 *
	 * [--dry-run]
	 * : Show what would happen.
	 *
	 * @subcommand migrate-from-redis-cache
	 *
	 * @param list<string>         $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function migrate_from_redis_cache( array $args, array $assoc_args ): void {
		if ( ! extension_loaded( 'valkey_glide' ) ) {
			\WP_CLI::error( 'The valkey_glide PHP extension is not loaded.' );
		}
		$dry        = isset( $assoc_args['dry-run'] );
		$plugin     = 'redis-cache/redis-cache.php';
		$dropin     = DropIn::create();
		$current    = $dropin->installed_name();
		$roc_dropin = str_starts_with( $current, 'Redis Object Cache' );

		if ( DropIn::STATUS_FOREIGN === $dropin->status() && ! $roc_dropin ) {
			\WP_CLI::error( sprintf( 'wp-content/object-cache.php belongs to "%s", not Redis Object Cache. Remove it first.', $current ) );
		}

		// Old keys: "{salt}{prefix}:{group}:{key}" where salt = trim(WP_REDIS_PREFIX) and prefix is
		// trim($table_prefix, '_-:$') on single sites, "" for global groups and the blog ID otherwise on
		// multisite (redis-cache object-cache.php fast_build_key()). Multisite blog keys use the same
		// layout as ours, so only the global pattern is deleted there.
		$salt   = trim( defined( 'WP_REDIS_PREFIX' ) ? (string) WP_REDIS_PREFIX : (string) getenv( 'WP_REDIS_PREFIX' ) );
		$prefix = is_multisite() ? '' : trim( (string) $GLOBALS['table_prefix'], '_-:$' );
		if ( 1 === preg_match( '/^(\d+|g)$/', $prefix ) ) {
			\WP_CLI::error( sprintf( 'Old keys would look like Valkey Object Cache keys (table prefix "%s"); not deleting them. Flush the database instead if it is dedicated to this site.', $prefix ) );
		}
		$patterns = array( KeySpace::glob_escape( $salt . $prefix ) . ':*' );

		\WP_CLI::line( 'Plan:' );
		\WP_CLI::line( '  1. Deactivate Redis Object Cache without its deactivation hook (that hook runs FLUSHDB).' );
		\WP_CLI::line( '  2. Install the Valkey drop-in' . ( $roc_dropin ? ', replacing Redis Object Cache\'s.' : '.' ) );
		\WP_CLI::line( '  3. ' . ( isset( $assoc_args['delete-old-keys'] ) ? 'Delete old keys matching: ' . implode( ', ', $patterns ) : 'Leave old keys (use --delete-old-keys to remove ' . implode( ', ', $patterns ) . ').' ) );

		$cache = Bootstrap::create(); // Our client; this process still runs Redis Object Cache's drop-in.
		$info  = $cache->info();
		if ( 'connected' !== $info['status'] ) {
			\WP_CLI::error( 'Valkey Object Cache cannot connect with the current settings: ' . (string) $info['error'] );
		}
		\WP_CLI::line( sprintf( 'Valkey Object Cache connects to %s %s (%s); ignored settings: %s', $info['server'], $info['version'], $info['mode'], array() === $info['ignored_config'] ? 'none' : implode( ', ', $info['ignored_config'] ) ) );
		foreach ( $patterns as $pattern ) {
			$found = $cache->scan_keys( $pattern, 0 );
			\WP_CLI::line( sprintf( '  %s: %d keys', $pattern, (int) ( $found['count'] ?? 0 ) ) );
		}
		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing changed.' );
			return;
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active( $plugin ) || is_plugin_active_for_network( $plugin ) ) {
			deactivate_plugins( $plugin, true, is_multisite() ); // Silent: skip its FLUSHDB deactivation hook.
			\WP_CLI::line( 'Deactivated Redis Object Cache.' );
		}
		try {
			$dropin->install( $roc_dropin );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::line( 'Installed the Valkey drop-in.' );

		if ( isset( $assoc_args['delete-old-keys'] ) ) {
			$delete = static function () use ( $cache, $patterns ): bool {
				$ok = true;
				foreach ( $patterns as $pattern ) {
					$ok = $cache->delete_matching( $pattern ) && $ok;
				}
				return $ok;
			};
			if ( ! $delete() ) {
				\WP_CLI::warning( 'Deleting old keys failed: ' . (string) $cache->error() );
			}
			// This process still runs Redis Object Cache's drop-in and may write more keys before it
			// exits (e.g. the doing_cron transient), so delete once more at the very end.
			add_action(
				'shutdown',
				static function () use ( $delete ): void {
					$delete();
				},
				PHP_INT_MAX
			);
			\WP_CLI::line( 'Deleted old keys.' );
		}
		\WP_CLI::success( 'Migrated. Run `wp valkey status` in a new command to check the Valkey drop-in.' );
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

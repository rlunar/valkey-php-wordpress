<?php
/**
 * Creates the object cache for this request (called by the drop-in's wp_cache_init()).
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

use Valkey\ObjectCache\Connection\Factory;

/**
 * Wiring.
 */
final class Bootstrap {

	/**
	 * Build the cache. Invalid configuration never breaks the site: the cache starts
	 * runtime-only and reports why in WP-CLI and Site Health.
	 */
	public static function create(): ObjectCache {
		$table_prefix = isset( $GLOBALS['table_prefix'] ) && is_string( $GLOBALS['table_prefix'] ) ? $GLOBALS['table_prefix'] : 'wp_';
		$blog_id      = isset( $GLOBALS['blog_id'] ) ? max( 1, (int) $GLOBALS['blog_id'] ) : 1;

		try {
			$config = Config::from_environment( null, rtrim( $table_prefix, '_' ) );
		} catch ( \Throwable $e ) {
			return new ObjectCache( null, null, new KeySpace( rtrim( $table_prefix, '_' ), $blog_id ), new Serializer(), 'configuration: ' . $e->getMessage() );
		}

		$wp_version = isset( $GLOBALS['wp_version'] ) && is_string( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '';
		$factory    = new Factory( $config, 'WordPress/' . $wp_version );

		return new ObjectCache(
			$config,
			$factory,
			new KeySpace( $config->prefix, $blog_id ),
			new Serializer( $config->serializer ),
			null,
			'primary' !== $config->read_from && self::needs_read_your_writes()
		);
	}

	/**
	 * Requests that write, or show what was just written, read from primaries even when
	 * replica / AZ-affinity reads are configured: admin, WP-CLI, cron, and non-GET requests.
	 */
	public static function needs_read_your_writes(): bool {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || is_admin() ) { // Both are defined in load.php, before the cache starts.
			return true;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- runs before wp_unslash() exists; compared against fixed values only.
		return ! in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true );
	}
}

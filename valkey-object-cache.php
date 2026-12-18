<?php
/**
 * Plugin Name:       Valkey Object Cache
 * Plugin URI:        https://github.com/rlunar/valkey-php-wordpress
 * Description:       Persistent object cache for Valkey, built on Valkey GLIDE PHP: cluster-aware multi-key operations, AZ-affinity reads, cluster scan, IAM and mTLS.
 * Version:           0.1.0
 * Requires at least: 6.1
 * Requires PHP:      8.2
 * Author:            The Valkey contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       valkey-object-cache
 *
 * @package Valkey\ObjectCache
 */

defined( 'ABSPATH' ) || exit;

define( 'VALKEY_OBJECT_CACHE_VERSION', '0.1.0' );
define( 'VALKEY_OBJECT_CACHE_FILE', __FILE__ );
define( 'VALKEY_OBJECT_CACHE_DIR', __DIR__ );

require_once __DIR__ . '/src/autoload.php';
require_once __DIR__ . '/src/functions.php';

\Valkey\ObjectCache\SiteHealth::register();

// Deactivating the plugin turns the persistent cache off: remove our drop-in (never flushes Valkey).
register_deactivation_hook(
	__FILE__,
	static function ( $network_wide ): void {
		\Valkey\ObjectCache\DropIn::on_deactivate( (bool) $network_wide );
	}
);

if ( is_admin() ) {
	\Valkey\ObjectCache\Admin::register();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'valkey', \Valkey\ObjectCache\Cli::class );
}

if ( ! extension_loaded( 'valkey_glide' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Valkey Object Cache needs the valkey_glide PHP extension (Valkey GLIDE PHP 1.2.0 or later). The persistent cache stays off until it is installed.', 'valkey-object-cache' )
			);
		}
	);
}

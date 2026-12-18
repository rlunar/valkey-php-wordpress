<?php
/**
 * Plugin Name: Valkey Object Cache Drop-In
 * Plugin URI:  https://github.com/rlunar/valkey-php-wordpress
 * Description: Persistent object cache for Valkey through Valkey GLIDE PHP. Installed by the Valkey Object Cache plugin.
 * Version:     0.1.0
 * License:     GPL-2.0-or-later
 *
 * Copied to wp-content/object-cache.php by `wp valkey enable`.
 *
 * When WP_VALKEY_DISABLED is set, the valkey_glide extension is missing, or the plugin
 * files are not found, this file defines nothing and WordPress uses its built-in runtime cache.
 *
 * @package Valkey\ObjectCache
 */

defined( 'ABSPATH' ) || exit;

$valkey_object_cache_disabled = defined( 'WP_VALKEY_DISABLED' ) ? (bool) WP_VALKEY_DISABLED : in_array( strtolower( (string) getenv( 'WP_VALKEY_DISABLED' ) ), array( '1', 'true', 'yes', 'on' ), true );
$valkey_object_cache_dir      = defined( 'WP_VALKEY_PLUGIN_DIR' ) ? (string) WP_VALKEY_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins/valkey-object-cache';

if ( $valkey_object_cache_disabled || ! extension_loaded( 'valkey_glide' ) || ! is_readable( $valkey_object_cache_dir . '/src/autoload.php' ) ) {
	unset( $valkey_object_cache_disabled, $valkey_object_cache_dir );
	return;
}
require_once $valkey_object_cache_dir . '/src/autoload.php';
unset( $valkey_object_cache_disabled, $valkey_object_cache_dir );

/**
 * The cache instance.
 */
function valkey_object_cache(): \Valkey\ObjectCache\ObjectCache {
	return $GLOBALS['wp_object_cache'];
}

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- the signatures and semantics are core's (wp-includes/cache.php).

function wp_cache_init() {
	$GLOBALS['wp_object_cache'] = \Valkey\ObjectCache\Bootstrap::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the drop-in owns this global, as in core's cache.php.
}

function wp_cache_supports( $feature ) {
	return in_array( $feature, array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ), true );
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
	return valkey_object_cache()->add( $key, $data, $group, (int) $expire );
}

function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
	return valkey_object_cache()->add_multiple( $data, $group, (int) $expire );
}

function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
	return valkey_object_cache()->replace( $key, $data, $group, (int) $expire );
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	return valkey_object_cache()->set( $key, $data, $group, (int) $expire );
}

function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
	return valkey_object_cache()->set_multiple( $data, $group, (int) $expire );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	return valkey_object_cache()->get( $key, $group, $force, $found );
}

function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
	return valkey_object_cache()->get_multiple( $keys, $group, $force );
}

function wp_cache_delete( $key, $group = '' ) {
	return valkey_object_cache()->delete( $key, $group );
}

function wp_cache_delete_multiple( array $keys, $group = '' ) {
	return valkey_object_cache()->delete_multiple( $keys, $group );
}

function wp_cache_incr( $key, $offset = 1, $group = '' ) {
	return valkey_object_cache()->incr( $key, $offset, $group );
}

function wp_cache_decr( $key, $offset = 1, $group = '' ) {
	return valkey_object_cache()->decr( $key, $offset, $group );
}

function wp_cache_flush() {
	return valkey_object_cache()->flush();
}

function wp_cache_flush_runtime() {
	return valkey_object_cache()->flush_runtime();
}

function wp_cache_flush_group( $group ) {
	return valkey_object_cache()->flush_group( $group );
}

function wp_cache_close() {
	return valkey_object_cache()->close();
}

function wp_cache_add_global_groups( $groups ) {
	valkey_object_cache()->add_global_groups( $groups );
}

function wp_cache_add_non_persistent_groups( $groups ) {
	valkey_object_cache()->add_non_persistent_groups( $groups );
}

function wp_cache_switch_to_blog( $blog_id ) {
	valkey_object_cache()->switch_to_blog( $blog_id );
}

function wp_cache_reset() {
	_deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );
	return false;
}

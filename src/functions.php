<?php
/**
 * Public helpers for plugins and themes. They return false (never throw) when the Valkey
 * object cache is not active or the server does not support the command.
 *
 * @package Valkey\ObjectCache
 */

defined( 'ABSPATH' ) || exit;

use Valkey\ObjectCache\ObjectCache;

/**
 * Take a named lock (SET NX EX). Use the returned token with valkey_cache_unlock().
 *
 *     $token = valkey_cache_lock( 'import-feed', 60 );
 *     if ( false !== $token ) {
 *         try { do_import(); } finally { valkey_cache_unlock( 'import-feed', $token ); }
 *     }
 *
 * @param string $name Lock name.
 * @param int    $ttl  Seconds until the lock expires by itself.
 * @return string|false Token, or false when the lock is already held or Valkey is unavailable.
 */
function valkey_cache_lock( string $name, int $ttl = 30 ) {
	$cache = $GLOBALS['wp_object_cache'] ?? null;
	return $cache instanceof ObjectCache ? $cache->lock( $name, $ttl ) : false;
}

/**
 * Release a lock only if the token still owns it (DELIFEQ, Valkey 9.0+).
 *
 * @param string $name  Lock name.
 * @param string $token Token from valkey_cache_lock().
 */
function valkey_cache_unlock( string $name, string $token ): bool {
	$cache = $GLOBALS['wp_object_cache'] ?? null;
	return $cache instanceof ObjectCache && $cache->unlock( $name, $token );
}

/**
 * Compare-and-set a cache value (SET IFEQ, Valkey 8.1+): store $data only if the cached value
 * is still $expected. For counters and optimistic updates without WATCH/MULTI or Lua.
 *
 * @param int|string $key      Key.
 * @param mixed      $expected Value read earlier.
 * @param mixed      $data     New value.
 * @param string     $group    Group.
 * @param int        $expire   Seconds, 0 for none.
 */
function valkey_cache_cas( $key, $expected, $data, string $group = '', int $expire = 0 ): bool {
	$cache = $GLOBALS['wp_object_cache'] ?? null;
	return $cache instanceof ObjectCache && $cache->cas( $key, $expected, $data, $group, $expire );
}

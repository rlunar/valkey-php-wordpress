<?php
/**
 * Object cache contract checks against a real Valkey, run inside WordPress:
 *
 *   wp eval-file wp-content/plugins/valkey-object-cache/tests/integration/contract.php
 *
 * Exits non-zero on the first failing group of checks. Uses only the public wp_cache_* API
 * (plus info() for round-trip counts), so it also documents the behaviour WordPress relies on.
 *
 * @package Valkey\ObjectCache
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions -- CLI test script.

use Valkey\ObjectCache\ObjectCache;

$vkoc_failures = 0;
$vkoc_checks   = 0;

$check = static function ( string $name, bool $ok, string $detail = '' ) use ( &$vkoc_failures, &$vkoc_checks ): void {
	++$vkoc_checks;
	if ( ! $ok ) {
		++$vkoc_failures;
	}
	WP_CLI::line( sprintf( '%s %s%s', $ok ? '  ok  ' : '  FAIL', $name, '' === $detail ? '' : ' (' . $detail . ')' ) );
};
$fresh = static function (): void {
	wp_cache_flush_runtime(); // Next reads must come from Valkey.
};
$calls = static function (): int {
	global $wp_object_cache;
	return $wp_object_cache->calls();
};

global $wp_object_cache;
if ( ! $wp_object_cache instanceof ObjectCache ) {
	WP_CLI::error( 'The Valkey drop-in is not active.' );
}
$info = $wp_object_cache->info();
WP_CLI::line( sprintf( 'Valkey Object Cache contract: %s %s, mode=%s, read_from=%s', $info['server'], $info['version'], $info['mode'], $info['read_from'] ) );
$check( 'connected', 'connected' === $info['status'], (string) $info['error'] );

$g = 'vkoc-test-' . getmypid();

// --- types round-trip through Valkey ---
$object    = new stdClass();
$object->a = array( 1, 2 );
$values    = array(
	'int'    => 42,
	'zero'   => 0,
	'str'    => '42',
	'empty'  => '',
	'false'  => false,
	'null'   => null,
	'float'  => 1.25,
	'array'  => array( 'x' => array( true ) ),
	'object' => $object,
);
foreach ( $values as $k => $v ) {
	wp_cache_set( $k, $v, $g );
}
$fresh();
foreach ( $values as $k => $v ) {
	$found = null;
	$got   = wp_cache_get( $k, $g, false, $found );
	$check( "type $k", true === $found && $got == $v && get_debug_type( $got ) === get_debug_type( $v ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- objects compare by value.
}
$found = null;
$check( 'missing key: false + found=false', false === wp_cache_get( 'nope', $g, false, $found ) && false === $found );

// --- objects are copies ---
$o = wp_cache_get( 'object', $g );
$o->a = 'changed';
$check( 'runtime returns copies', array( 1, 2 ) === wp_cache_get( 'object', $g )->a );

// --- add / replace ---
$check( 'add new', true === wp_cache_add( 'a1', 'x', $g ) );
$fresh();
$check( 'add existing (Valkey NX)', false === wp_cache_add( 'a1', 'y', $g ) && 'x' === wp_cache_get( 'a1', $g ) );
$check( 'replace missing', false === wp_cache_replace( 'r1', 'x', $g ) );
$check( 'replace existing', true === wp_cache_replace( 'a1', 'z', $g ) );
$fresh();
$check( 'replace persisted', 'z' === wp_cache_get( 'a1', $g ) );

// --- expiry ---
wp_cache_set( 'ttl', 'soon', $g, 1 );
sleep( 2 );
$fresh();
$check( 'expired after TTL', false === wp_cache_get( 'ttl', $g ) );

// --- multi-key: one round trip each ---
$batch = array();
for ( $i = 0; $i < 100; $i++ ) {
	$batch[ "m$i" ] = "v$i";
}
$before = $calls();
$set    = wp_cache_set_multiple( $batch, $g );
$check( 'set_multiple 100 keys in 1 call', 1 === $calls() - $before && 100 === count( array_filter( $set ) ), ( $calls() - $before ) . ' calls' );
$fresh();
$before = $calls();
$got    = wp_cache_get_multiple( array_keys( $batch ), $g );
$check( 'get_multiple 100 keys in 1 call', 1 === $calls() - $before && $got === $batch, ( $calls() - $before ) . ' calls' );
$before = $calls();
$set    = wp_cache_set_multiple( $batch, $g, 60 );
$check( 'set_multiple with TTL in 1 pipeline', 1 === $calls() - $before && 100 === count( array_filter( $set ) ) );
$added = wp_cache_add_multiple(
	array(
		'm0'  => 'dup',
		'new' => 'n',
	),
	$g
);
$check( 'add_multiple respects existing', false === $added['m0'] && true === $added['new'] );
$fresh();
$deleted = wp_cache_delete_multiple( array( 'm0', 'm1', 'never' ), $g );
$check( 'delete_multiple per-key results', true === $deleted['m0'] && true === $deleted['m1'] && false === $deleted['never'] );

// --- incr / decr ---
$check( 'incr missing -> false', false === wp_cache_incr( 'counter', 1, $g ) );
wp_cache_set( 'counter', 5, $g );
$check( 'incr', 8 === wp_cache_incr( 'counter', 3, $g ) );
$check( 'decr floors at 0', 0 === wp_cache_decr( 'counter', 20, $g ) );
$fresh();
$check( 'counter persisted', 0 === wp_cache_get( 'counter', $g ) );

// --- non-persistent groups ---
wp_cache_add_non_persistent_groups( array( $g . '-np' ) );
wp_cache_set( 'k', 'v', $g . '-np' );
$check( 'non-persistent in runtime', 'v' === wp_cache_get( 'k', $g . '-np' ) );
$fresh();
$check( 'non-persistent not in Valkey', false === wp_cache_get( 'k', $g . '-np' ) );

// --- blog scope ---
wp_cache_add_global_groups( array( $g . '-global' ) );
wp_cache_set( 'k', 'blog1', $g );
wp_cache_set( 'k', 'shared', $g . '-global' );
wp_cache_switch_to_blog( 2 );
$fresh();
$check( 'other blog does not see blog 1 key', false === wp_cache_get( 'k', $g ) );
$check( 'global group shared across blogs', 'shared' === wp_cache_get( 'k', $g . '-global' ) );
wp_cache_switch_to_blog( get_current_blog_id() );

// --- flush_group ---
wp_cache_set( 'x', 1, $g . '-a' );
wp_cache_set( 'x', 1, $g . '-b' );
$check( 'flush_group returns true', true === wp_cache_flush_group( $g . '-a' ) );
$fresh();
$check( 'flushed group gone', false === wp_cache_get( 'x', $g . '-a' ) );
$check( 'other group kept', 1 === wp_cache_get( 'x', $g . '-b' ) );

// --- supports ---
$features = array( 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' );
$check( 'wp_cache_supports all six', array( true ) === array_values( array_unique( array_map( 'wp_cache_supports', $features ) ) ) && ! wp_cache_supports( 'nonsense' ) );

// --- salted helpers (core compat, WordPress 6.9+) ---
if ( function_exists( 'wp_cache_set_salted' ) ) {
	wp_cache_set_salted( 'q', array( 1 ), $g, 'salt-1' );
	$fresh();
	$check( 'salted: same salt hits', array( 1 ) === wp_cache_get_salted( 'q', $g, 'salt-1' ) );
	$check( 'salted: new salt misses', false === wp_cache_get_salted( 'q', $g, 'salt-2' ) );
}

// --- invalid keys ---
$check( 'empty key rejected', false === @wp_cache_set( '', 'x', $g ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- _doing_it_wrong notice expected.

// --- generation flush mode: flush_group is one HINCRBY, old keys are unreachable ---
if ( 'generation' === $info['flush'] ) {
	wp_cache_set( 'gk', 'old', $g . '-gen' );
	$before = $calls();
	wp_cache_flush_group( $g . '-gen' );
	$check( 'generation: flush_group is 1 call', 1 === $calls() - $before, ( $calls() - $before ) . ' calls' );
	$fresh();
	$check( 'generation: flushed value unreachable', false === wp_cache_get( 'gk', $g . '-gen' ) );
	wp_cache_set( 'gk', 'new', $g . '-gen' );
	$fresh();
	$check( 'generation: new value readable', 'new' === wp_cache_get( 'gk', $g . '-gen' ) );
}

// --- locks (SET NX EX + DELIFEQ) and compare-and-set (SET IFEQ) ---
if ( function_exists( 'valkey_cache_lock' ) ) {
	$lock  = $g . '-lock';
	$token = valkey_cache_lock( $lock, 30 );
	$check( 'lock: acquired', is_string( $token ) );
	$check( 'lock: second acquire fails', false === valkey_cache_lock( $lock, 30 ) );
	$check( 'lock: wrong token cannot unlock', false === valkey_cache_unlock( $lock, 'not-the-token' ) );
	$check( 'lock: owner unlocks', true === valkey_cache_unlock( $lock, (string) $token ) );
	$check( 'lock: free again', is_string( $token2 = valkey_cache_lock( $lock, 30 ) ) && valkey_cache_unlock( $lock, $token2 ) );
	$check( 'lock: survives wp_cache_flush_group', ( function () use ( $lock, $g ): bool {
		$t = valkey_cache_lock( $lock, 30 );
		wp_cache_flush_group( $g );
		$held = false === valkey_cache_lock( $lock, 30 );
		valkey_cache_unlock( $lock, (string) $t );
		return $held;
	} )() );

	wp_cache_set( 'cas', array( 'v' => 1 ), $g );
	$check( 'cas: matching value swaps', true === valkey_cache_cas( 'cas', array( 'v' => 1 ), array( 'v' => 2 ), $g ) );
	$check( 'cas: stale value refused', false === valkey_cache_cas( 'cas', array( 'v' => 1 ), array( 'v' => 3 ), $g ) );
	$fresh();
	$check( 'cas: stored value is the swapped one', array( 'v' => 2 ) === wp_cache_get( 'cas', $g ) );
}

// --- cleanup (group flushes only; never flush the whole database from a test) ---
foreach ( array( $g, $g . '-b', $g . '-global' ) as $group ) {
	wp_cache_flush_group( $group );
}

$info = $wp_object_cache->info();
$check( 'no errors during run', null === $info['error'], (string) $info['error'] );
WP_CLI::line( sprintf( '%d checks, %d failed, %d Valkey calls, %.1f ms', $vkoc_checks, $vkoc_failures, $info['calls'], $info['time_ms'] ) );
if ( $vkoc_failures > 0 ) {
	WP_CLI::halt( 1 );
}

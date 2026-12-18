<?php
/**
 * WordPress object cache backed by Valkey through GLIDE.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

use Valkey\ObjectCache\Connection\Factory;

/**
 * Implements the contract of core's WP_Object_Cache (wp-includes/class-wp-object-cache.php)
 * with a per-request runtime cache in front of Valkey.
 *
 * Failure model: the first connection or command error switches the rest of the request to
 * runtime-only caching (no writes, no reads from Valkey) and is logged once. The site keeps
 * working without the persistent cache instead of failing the request.
 */
class ObjectCache {

	/**
	 * Runtime cache, keyed by the full Valkey key (so blogs never mix).
	 *
	 * @var array<string,mixed>
	 */
	public array $cache = array();

	/**
	 * Hits served by this request (runtime or Valkey).
	 *
	 * @var int
	 */
	public int $cache_hits = 0;

	/**
	 * Misses in this request.
	 *
	 * @var int
	 */
	public int $cache_misses = 0;

	/**
	 * Global groups (group => true), public for core's wp_cache_switch_to_blog_fallback().
	 *
	 * @var array<string,bool>
	 */
	public array $global_groups = array();

	/**
	 * Groups kept in the runtime cache only.
	 *
	 * @var array<string,bool>
	 */
	private array $non_persistent = array();

	/**
	 * Lazily created GLIDE client.
	 *
	 * @var \ValkeyGlide|\ValkeyGlideCluster|null
	 */
	private \ValkeyGlide|\ValkeyGlideCluster|null $client = null;

	/**
	 * The first error of this request, once the cache went runtime-only.
	 *
	 * @var ?string
	 */
	private ?string $error = null;

	/**
	 * Commands the server rejected as unknown, remembered for the life of the PHP worker
	 * process so older servers are probed once, not on every call (GLIDE logs each error reply).
	 *
	 * @var array<string,bool>
	 */
	private static array $unsupported = array();

	/**
	 * Generation counters (generation flush mode), loaded on first use in the request.
	 *
	 * @var ?array<string,int>
	 */
	private ?array $generations = null;

	/**
	 * Commands sent and time spent waiting on Valkey.
	 *
	 * @var array{calls:int,time:float}
	 */
	private array $io = array(
		'calls' => 0,
		'time'  => 0.0,
	);

	/**
	 * Constructor.
	 *
	 * @param ?Config    $config     Settings, or null when they were invalid (runtime-only).
	 * @param Factory    $factory    Client factory.
	 * @param KeySpace   $keys       Key builder.
	 * @param Serializer $serializer Value codec.
	 * @param ?string    $boot_error Why the cache starts runtime-only.
	 * @param bool       $primary_only Read from primaries in this request (read-your-writes).
	 * @param string     $backoff    'skip': another worker saw Valkey fail moments ago, start runtime-only
	 *                               without logging; 'probe': try Valkey and clear the marker on success.
	 */
	public function __construct(
		private readonly ?Config $config,
		private readonly ?Factory $factory,
		private readonly KeySpace $keys,
		private readonly Serializer $serializer,
		?string $boot_error = null,
		private readonly bool $primary_only = false,
		private string $backoff = '',
	) {
		if ( null !== $boot_error ) {
			$this->fail( $boot_error );
		} elseif ( 'skip' === $backoff ) {
			$this->error = 'backoff: Valkey failed in another request moments ago (WP_VALKEY_BACKOFF_SECONDS)';
		}
		if ( null !== $config ) {
			$this->add_global_groups( $config->global_groups );
			$this->add_non_persistent_groups( $config->ignored_groups );
		}
	}

	/**
	 * Add data if the key does not exist yet.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Data.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds, 0 for none.
	 */
	public function add( $key, $data, $group = 'default', $expire = 0 ): bool {
		if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
			return false;
		}
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		$id    = $this->id( $key, $group );
		if ( array_key_exists( $id, $this->cache ) ) {
			return false;
		}
		if ( $this->persistent( $group ) ) {
			$result = $this->call( fn( $c ) => $c->set( $id, $this->serializer->encode( $data ), $this->set_options( (int) $expire, 'NX' ) ) );
			if ( true !== $result ) {
				return false; // Exists in Valkey (or Valkey failed and this request is now runtime-only).
			}
		}
		$this->cache[ $id ] = $this->copy( $data );
		return true;
	}

	/**
	 * Add several values.
	 *
	 * @param array<int|string,mixed> $data   Key => value.
	 * @param string                  $group  Group.
	 * @param int                     $expire Seconds.
	 * @return array<int|string,bool>
	 */
	public function add_multiple( array $data, $group = '', $expire = 0 ): array {
		return $this->write_multiple( $data, $group, (int) $expire, 'NX' );
	}

	/**
	 * Replace data only if the key exists.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Data.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds.
	 */
	public function replace( $key, $data, $group = 'default', $expire = 0 ): bool {
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		$id    = $this->id( $key, $group );
		if ( $this->persistent( $group ) ) {
			$result = $this->call( fn( $c ) => $c->set( $id, $this->serializer->encode( $data ), $this->set_options( (int) $expire, 'XX' ) ) );
			if ( true !== $result ) {
				return false;
			}
		} elseif ( ! array_key_exists( $id, $this->cache ) ) {
			return false;
		}
		$this->cache[ $id ] = $this->copy( $data );
		return true;
	}

	/**
	 * Set data.
	 *
	 * @param int|string $key    Key.
	 * @param mixed      $data   Data.
	 * @param string     $group  Group.
	 * @param int        $expire Seconds.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ): bool {
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		$id    = $this->id( $key, $group );
		if ( $this->persistent( $group ) ) {
			$result = $this->call( fn( $c ) => $c->set( $id, $this->serializer->encode( $data ), $this->set_options( (int) $expire ) ) );
			if ( true !== $result && null === $this->error ) {
				return false;
			}
		}
		$this->cache[ $id ] = $this->copy( $data );
		return true;
	}

	/**
	 * Set several values: one MSET without expiry, one pipeline with expiry.
	 * In cluster mode GLIDE splits both by slot.
	 *
	 * @param array<int|string,mixed> $data   Key => value.
	 * @param string                  $group  Group.
	 * @param int                     $expire Seconds.
	 * @return array<int|string,bool>
	 */
	public function set_multiple( array $data, $group = '', $expire = 0 ): array {
		return $this->write_multiple( $data, $group, (int) $expire, null );
	}

	/**
	 * Get data.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 * @param bool       $force Skip the runtime cache.
	 * @param ?bool      $found Set to whether the key was found.
	 * @return mixed|false
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$found = false;
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		$id    = $this->id( $key, $group );

		if ( array_key_exists( $id, $this->cache ) && ( ! $force || ! $this->persistent( $group ) ) ) {
			$found = true;
			++$this->cache_hits;
			return $this->copy( $this->cache[ $id ] );
		}
		if ( ! $this->persistent( $group ) ) {
			++$this->cache_misses;
			return false;
		}

		$stored = $this->call( fn( $c ) => $c->get( $id ) );
		if ( ! is_string( $stored ) ) {
			++$this->cache_misses;
			return false;
		}
		[ $ok, $value ] = $this->serializer->decode( $stored );
		if ( ! $ok ) {
			++$this->cache_misses;
			return false;
		}
		$found = true;
		++$this->cache_hits;
		$this->cache[ $id ] = $value;
		return $this->copy( $value );
	}

	/**
	 * Get several values with one MGET (split by slot in cluster mode).
	 *
	 * @param array<int|string> $keys  Keys.
	 * @param string            $group Group.
	 * @param bool              $force Skip the runtime cache.
	 * @return array<int|string,mixed>
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ): array {
		$group  = $this->group( $group );
		$result = array();
		$fetch  = array(); // Valkey key => cache key.

		foreach ( $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) {
				$result[ $key ] = false;
				continue;
			}
			$id = $this->id( $key, $group );
			if ( array_key_exists( $id, $this->cache ) && ( ! $force || ! $this->persistent( $group ) ) ) {
				$result[ $key ] = $this->copy( $this->cache[ $id ] );
				++$this->cache_hits;
				continue;
			}
			$result[ $key ] = false;
			if ( $this->persistent( $group ) ) {
				$fetch[ $id ] = $key;
			} else {
				++$this->cache_misses;
			}
		}

		if ( array() !== $fetch ) {
			$ids    = array_keys( $fetch );
			$values = $this->call( fn( $c ) => $c->mget( $ids ) );
			foreach ( $ids as $i => $id ) {
				$stored = is_array( $values ) ? ( $values[ $i ] ?? false ) : false;
				$key    = $fetch[ $id ];
				if ( is_string( $stored ) ) {
					[ $ok, $value ] = $this->serializer->decode( $stored );
					if ( $ok ) {
						$this->cache[ $id ] = $value;
						$result[ $key ]     = $this->copy( $value );
						++$this->cache_hits;
						continue;
					}
				}
				++$this->cache_misses;
			}
		}
		return $result;
	}

	/**
	 * Delete a key.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 */
	public function delete( $key, $group = 'default' ): bool {
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group   = $this->group( $group );
		$id      = $this->id( $key, $group );
		$runtime = array_key_exists( $id, $this->cache );
		unset( $this->cache[ $id ] );
		if ( ! $this->persistent( $group ) ) {
			return $runtime;
		}
		$deleted = $this->call( fn( $c ) => $c->unlink( $id ) );
		return is_int( $deleted ) ? $deleted > 0 : $runtime;
	}

	/**
	 * Delete several keys with one UNLINK (split by slot in cluster mode).
	 *
	 * @param array<int|string> $keys  Keys.
	 * @param string            $group Group.
	 * @return array<int|string,bool>
	 */
	public function delete_multiple( array $keys, $group = '' ): array {
		$group  = $this->group( $group );
		$result = array();
		$ids    = array();
		foreach ( $keys as $key ) {
			if ( ! $this->valid_key( $key ) ) {
				$result[ $key ] = false;
				continue;
			}
			$id             = $this->id( $key, $group );
			$result[ $key ] = array_key_exists( $id, $this->cache );
			unset( $this->cache[ $id ] );
			$ids[ $id ] = $key;
		}
		if ( array() !== $ids && $this->persistent( $group ) ) {
			// One pipeline, one UNLINK per key: exact per-key results in a single round trip
			// (GLIDE sends each node its part of the pipeline in cluster mode).
			$id_list = array_keys( $ids );
			$replies = $this->call(
				function ( $c ) use ( $id_list ) {
					$c->pipeline();
					foreach ( $id_list as $id ) {
						$c->unlink( $id );
					}
					return $c->exec();
				}
			);
			foreach ( $id_list as $i => $id ) {
				$result[ $ids[ $id ] ] = $result[ $ids[ $id ] ] || ( is_array( $replies ) && (int) ( $replies[ $i ] ?? 0 ) > 0 );
			}
		}
		return $result;
	}

	/**
	 * Increment a numeric value (core semantics: missing key -> false, result never below 0).
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Offset.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function incr( $key, $offset = 1, $group = 'default' ) {
		return $this->add_offset( $key, (int) $offset, $group );
	}

	/**
	 * Decrement a numeric value.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Offset.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	public function decr( $key, $offset = 1, $group = 'default' ) {
		return $this->add_offset( $key, - (int) $offset, $group );
	}

	/**
	 * Remove everything: every key under the prefix (default), the whole database (FLUSHDB), or one generation bump.
	 */
	public function flush(): bool {
		$this->cache = array();
		if ( null !== $this->error || null === $this->config ) {
			return false;
		}
		if ( $this->generation_mode() ) {
			return $this->bump_generation( '_all' );
		}
		if ( Config::FLUSH_PREFIX === $this->config->flush ) {
			return $this->unlink_matching( $this->keys->prefix_pattern() );
		}
		$cluster = Config::MODE_CLUSTER === $this->config->mode;
		return true === $this->call( fn( $c ) => $cluster ? $c->flushDB( 'allPrimaries', true ) : $c->flushDB( true ) );
	}

	/**
	 * Clear the runtime cache only.
	 */
	public function flush_runtime(): bool {
		$this->cache = array();
		return true;
	}

	/**
	 * Remove a group. Non-global groups are removed for every blog of a network, like core.
	 * Generation mode: one HINCRBY (O(1); old keys are never read again and expire).
	 * Other modes: SCAN + batched UNLINK (cluster-wide scan; does not block the server).
	 *
	 * @param string $group Group.
	 */
	public function flush_group( $group ): bool {
		$group  = $this->group( $group );
		$prefix = $this->keys->group_prefix( $group );
		foreach ( array_keys( $this->cache ) as $id ) {
			if ( str_starts_with( (string) $id, $prefix ) || $this->keys->in_group_any_blog( (string) $id, $group ) ) {
				unset( $this->cache[ $id ] );
			}
		}
		if ( ! $this->persistent( $group ) ) {
			return true;
		}
		if ( $this->generation_mode() ) {
			return $this->bump_generation( KeySpace::encode( $group ) );
		}
		return $this->unlink_matching( $this->keys->group_pattern( $group, true ) );
	}

	/**
	 * Mark groups as global.
	 *
	 * @param string|array<string> $groups Groups.
	 */
	public function add_global_groups( $groups ): void {
		$groups = array_values( array_map( 'strval', (array) $groups ) );
		$this->keys->add_global_groups( $groups );
		foreach ( $groups as $group ) {
			$this->global_groups[ $group ] = true;
		}
	}

	/**
	 * Keep groups in the runtime cache only.
	 *
	 * @param string|array<string> $groups Groups.
	 */
	public function add_non_persistent_groups( $groups ): void {
		foreach ( (array) $groups as $group ) {
			$this->non_persistent[ (string) $group ] = true;
		}
	}

	/**
	 * Switch the blog scope (multisite).
	 *
	 * @param int $blog_id Blog ID.
	 */
	public function switch_to_blog( $blog_id ): void {
		$this->keys->switch_to_blog( (int) $blog_id );
	}

	/**
	 * Persistent clients stay open for the next request in this worker.
	 */
	public function close(): bool {
		if ( null !== $this->client && null !== $this->config && ! $this->config->persistent ) {
			$this->client->close();
			$this->client = null;
		}
		return true;
	}

	/**
	 * Print stats (core's WP_Object_Cache::stats() format).
	 */
	public function stats(): void {
		printf(
			'<p><strong>Cache Hits:</strong> %d<br /><strong>Cache Misses:</strong> %d<br /><strong>Valkey calls:</strong> %d (%.2f ms)</p>',
			(int) $this->cache_hits,
			(int) $this->cache_misses,
			(int) $this->io['calls'],
			(float) $this->io['time'] * 1000
		);
	}

	/**
	 * Take a lock: SET NX EX on a key outside groups and generations.
	 *
	 * @param string $name Lock name.
	 * @param int    $ttl  Seconds until the lock expires on its own.
	 * @return string|false Token to pass to unlock(), or false when the lock is held.
	 */
	public function lock( string $name, int $ttl = 30 ) {
		$token = bin2hex( random_bytes( 16 ) );
		$id    = $this->keys->lock_key( $name );
		$ok    = $this->call(
			fn( $c ) => $c->set(
				$id,
				$token,
				array(
					'NX',
					'EX' => max( 1, $ttl ),
				)
			)
		);
		return true === $ok ? $token : false;
	}

	/**
	 * Release a lock only if this caller still owns it (DELIFEQ, Valkey 9.0+). A slow request
	 * whose lock expired and was taken by another request cannot delete the new owner's lock.
	 *
	 * @param string $name  Lock name.
	 * @param string $token Token from lock().
	 */
	public function unlock( string $name, string $token ): bool {
		$id = $this->keys->lock_key( $name );
		if ( empty( self::$unsupported['DELIFEQ'] ) ) {
			$deleted = $this->call( fn( $c ) => $c->delIfEq( $id, $token ), true );
			if ( null !== $deleted ) {
				return true === $deleted;
			}
			if ( null !== $this->error ) {
				return false;
			}
			self::$unsupported['DELIFEQ'] = true;
		}
		// Valkey before 9.0 has no DELIFEQ: the same compare-and-delete as a one-key script.
		$script = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
		return 1 === $this->call( fn( $c ) => $c->eval( $script, array( $id, $token ), 1 ) );
	}

	/**
	 * Compare-and-set (SET ... IFEQ, Valkey 8.1+): write $new only if the stored value is $expected.
	 *
	 * @param int|string $key      Key.
	 * @param mixed      $expected Current value.
	 * @param mixed      $data     New value.
	 * @param string     $group    Group.
	 * @param int        $expire   Seconds.
	 */
	public function cas( $key, $expected, $data, $group = 'default', $expire = 0 ): bool {
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		if ( ! $this->persistent( $group ) || ! empty( self::$unsupported['IFEQ'] ) ) {
			return false;
		}
		$id      = $this->id( $key, $group );
		$options = array( 'IFEQ' => $this->serializer->encode( $expected ) );
		$ttl     = $this->ttl( (int) $expire );
		if ( $ttl > 0 ) {
			$options['EX'] = $ttl;
		}
		$result = $this->call( fn( $c ) => $c->set( $id, $this->serializer->encode( $data ), $options ), true );
		if ( null === $result && null === $this->error ) {
			self::$unsupported['IFEQ'] = true; // Valkey before 8.1 rejects SET ... IFEQ.
		}
		$ok = true === $result;
		if ( $ok ) {
			$this->cache[ $id ] = $this->copy( $data );
		} else {
			unset( $this->cache[ $id ] );
		}
		return $ok;
	}

	/**
	 * Count keys matching a pattern (cluster-wide SCAN), for maintenance commands.
	 *
	 * @param string $pattern     Glob pattern.
	 * @param int    $sample_size How many key names to return.
	 * @return array{count:int,sample:list<string>}|null Null when Valkey is unavailable.
	 */
	public function scan_keys( string $pattern, int $sample_size = 10 ): ?array {
		$found  = 0;
		$sample = array();
		$ok     = $this->call(
			function ( $c ) use ( $pattern, $sample_size, &$found, &$sample ) {
				$take = static function ( $batch ) use ( $sample_size, &$found, &$sample ): void {
					if ( ! is_array( $batch ) ) {
						return;
					}
					$found += count( $batch );
					foreach ( $batch as $name ) {
						if ( count( $sample ) < $sample_size ) {
							$sample[] = (string) $name;
						}
					}
				};
				if ( $c instanceof \ValkeyGlideCluster ) {
					$cursor = new \ClusterScanCursor();
					do {
						$take( $c->scan( $cursor, $pattern, 1000 ) );
						$cursor = new \ClusterScanCursor( $cursor->getNextCursor() );
					} while ( ! $cursor->isFinished() );
					return true;
				}
				$iterator = null;
				do {
					$take( $c->scan( $iterator, $pattern, 1000 ) );
				} while ( is_string( $iterator ) && '0' !== $iterator );
				return true;
			}
		);
		return true === $ok ? array(
			'count'  => $found,
			'sample' => $sample,
		) : null;
	}

	/**
	 * Delete every key matching a pattern (cluster-wide SCAN + batched UNLINK), for maintenance.
	 *
	 * @param string $pattern Glob pattern.
	 */
	public function delete_matching( string $pattern ): bool {
		return $this->unlink_matching( $pattern );
	}

	/**
	 * Key patterns for maintenance (current blog scope unless $all_blogs).
	 *
	 * @param ?string $group     Group, or null for everything under the prefix.
	 * @param bool    $all_blogs All blogs for non-global groups.
	 */
	public function pattern( ?string $group = null, bool $all_blogs = true ): string {
		return null === $group ? $this->keys->prefix_pattern() : $this->keys->group_pattern( $this->group( $group ), $all_blogs );
	}

	/**
	 * Per-node facts for Site Health, the admin page and `wp valkey nodes`.
	 *
	 * GLIDE returns multi-node INFO as a flat list alternating [host => port] and the INFO array.
	 *
	 * @return list<array{address:string,role:string,zone:string,version:string,maxmemory_policy:string,maxmemory:int,used_memory:int,evicted_keys:int}>|null
	 */
	public function nodes(): ?array {
		if ( null !== $this->error || null === $this->config ) {
			return null;
		}
		$sections = array( 'server', 'memory', 'stats', 'replication' );
		if ( Config::MODE_CLUSTER === $this->config->mode ) {
			$reply   = $this->call( fn( $c ) => $c->info( 'allNodes', ...$sections ) );
			$entries = array();
			if ( is_array( $reply ) ) {
				$reply = array_values( $reply );
				$size  = count( $reply );
				for ( $i = 0; $i + 1 < $size; $i += 2 ) {
					$address = is_array( $reply[ $i ] ) ? (string) array_key_first( $reply[ $i ] ) . ':' . (string) reset( $reply[ $i ] ) : (string) $reply[ $i ];
					if ( is_array( $reply[ $i + 1 ] ) ) {
						$entries[ $address ] = $reply[ $i + 1 ];
					}
				}
			}
		} else {
			$reply   = $this->call( fn( $c ) => $c->info( ...$sections ) );
			$server  = $this->config->servers[0];
			$entries = is_array( $reply ) ? array( $server['host'] . ':' . $server['port'] => $reply ) : array();
			// Standalone replicas are listed by the primary (slaveN: ip=..,port=..); ask each one directly.
			foreach ( is_array( $reply ) ? $reply : array() as $field => $value ) {
				if ( ! preg_match( '/^slave\d+$/', (string) $field ) || ! preg_match( '/ip=([^,]+),port=(\d+)/', (string) $value, $m ) ) {
					continue;
				}
				$entries[ $m[1] . ':' . $m[2] ] = $this->replica_info( $m[1], (int) $m[2], $sections );
			}
		}
		if ( null !== $this->error() ) { // call() may have failed above.
			return null;
		}
		$nodes = array();
		foreach ( $entries as $address => $i ) {
			if ( ! is_array( $i ) ) {
				continue;
			}
			$nodes[] = array(
				'address'          => (string) $address,
				'role'             => 'master' === ( $i['role'] ?? '' ) ? 'primary' : 'replica',
				'zone'             => (string) ( $i['availability_zone'] ?? '' ),
				'version'          => (string) ( $i['valkey_version'] ?? $i['redis_version'] ?? '' ),
				'maxmemory_policy' => (string) ( $i['maxmemory_policy'] ?? '' ),
				'maxmemory'        => (int) ( $i['maxmemory'] ?? 0 ),
				'used_memory'      => (int) ( $i['used_memory'] ?? 0 ),
				'evicted_keys'     => (int) ( $i['evicted_keys'] ?? 0 ),
			);
		}
		usort( $nodes, static fn( $a, $b ): int => array( $a['role'], $a['address'] ) <=> array( $b['role'], $b['address'] ) );
		return $nodes;
	}

	/**
	 * INFO from one standalone replica, through a short-lived client (diagnostics only).
	 *
	 * @param string       $host     Replica address.
	 * @param int          $port     Port.
	 * @param list<string> $sections INFO sections.
	 * @return ?array<string,mixed>
	 */
	private function replica_info( string $host, int $port, array $sections ): ?array {
		if ( null === $this->factory ) {
			return null;
		}
		try {
			$client = $this->factory->create_for_node( $host, $port );
			$info   = $client->info( ...$sections );
			$client->close();
			return is_array( $info ) ? $info : null;
		} catch ( \Throwable $e ) {
			return null; // Diagnostics must not fail the request.
		}
	}

	/**
	 * Configuration in use (null when the configuration was invalid).
	 */
	public function config(): ?Config {
		return $this->config;
	}

	/**
	 * Diagnostics for WP-CLI and Site Health.
	 *
	 * @return array<string,mixed>
	 */
	public function info(): array {
		$server = null;
		$keys   = null;
		if ( null === $this->error && null !== $this->config ) {
			$cluster = Config::MODE_CLUSTER === $this->config->mode;
			$server  = $this->call( fn( $c ) => $cluster ? $c->info( 'randomNode', 'server' ) : $c->info( 'server' ) );
			$keys    = $this->call( fn( $c ) => $cluster ? $c->dbSize( 'allPrimaries' ) : $c->dbSize() );
		}
		$server = is_array( $server ) ? $server : array();
		return array(
			'status'         => null === $this->error ? 'connected' : ( str_starts_with( $this->error, 'backoff:' ) ? 'runtime-only (backoff)' : 'runtime-only' ),
			'error'          => $this->error,
			'server'         => $server['server_name'] ?? null,
			'version'        => $server['valkey_version'] ?? $server['redis_version'] ?? null,
			'mode'           => $this->config?->mode,
			'keys'           => is_int( $keys ) ? $keys : null,
			'flush'          => $this->config?->flush,
			'generations'    => $this->generation_mode() ? $this->generations() : null,
			'read_from'      => $this->primary_only ? 'primary (read-your-writes request)' : $this->config?->read_from,
			'client_az'      => $this->config?->client_az,
			'glide'          => false === phpversion( 'valkey_glide' ) ? null : phpversion( 'valkey_glide' ),
			'hits'           => $this->cache_hits,
			'misses'         => $this->cache_misses,
			'calls'          => $this->io['calls'],
			'time_ms'        => round( $this->io['time'] * 1000, 2 ),
			'config'         => $this->config?->redacted(),
			'ignored_config' => $this->config->ignored_settings ?? array(),
		);
	}

	/**
	 * Stats shown by Query Monitor's object cache panel (scalar values only; no server calls).
	 *
	 * @return array<string,int|float|string>
	 */
	public function getStats(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by Query Monitor.
		return array(
			'cache_hits'     => $this->cache_hits,
			'cache_misses'   => $this->cache_misses,
			'valkey_calls'   => $this->io['calls'],
			'valkey_time_ms' => round( $this->io['time'] * 1000, 2 ),
			'mode'           => (string) $this->config?->mode,
			'read_from'      => $this->primary_only ? 'primary (read-your-writes)' : (string) $this->config?->read_from,
			'flush'          => (string) $this->config?->flush,
			'glide'          => (string) phpversion( 'valkey_glide' ),
			'status'         => null === $this->error ? 'connected' : ( str_starts_with( $this->error, 'backoff:' ) ? 'runtime-only (backoff)' : 'runtime-only' ),
		);
	}

	/**
	 * Commands sent to Valkey in this request (no server call, unlike info()).
	 */
	public function calls(): int {
		return $this->io['calls'];
	}

	/**
	 * The error that switched this request to runtime-only, if any.
	 */
	public function error(): ?string {
		return $this->error;
	}

	// ------------------------------------------------------------------ internals

	/**
	 * Shared implementation of add_multiple() (NX) and set_multiple() (no condition).
	 *
	 * @param array<int|string,mixed> $data      Key => value.
	 * @param string                  $group     Group.
	 * @param int                     $expire    Seconds.
	 * @param ?string                 $condition NX or null.
	 * @return array<int|string,bool>
	 */
	private function write_multiple( array $data, $group, int $expire, ?string $condition ): array {
		$group  = $this->group( $group );
		$result = array();
		$batch  = array(); // Valkey key => [cache key, encoded value, original value].

		foreach ( $data as $key => $value ) {
			if ( ! $this->valid_key( $key ) ) {
				$result[ $key ] = false;
				continue;
			}
			$id = $this->id( $key, $group );
			if ( 'NX' === $condition && ( array_key_exists( $id, $this->cache ) || ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) ) ) {
				$result[ $key ] = false;
				continue;
			}
			$batch[ $id ] = array( $key, $value );
		}

		if ( array() !== $batch && $this->persistent( $group ) ) {
			$options = $this->set_options( $expire, $condition );
			if ( null === $options ) {
				$pairs = array();
				foreach ( $batch as $id => [ , $value ] ) {
					$pairs[ $id ] = $this->serializer->encode( $value );
				}
				$ok      = true === $this->call( fn( $c ) => $c->mset( $pairs ) );
				$replies = array_fill( 0, count( $pairs ), $ok );
			} else {
				$replies = $this->call(
					function ( $c ) use ( $batch, $options ) {
						$c->pipeline();
						foreach ( $batch as $id => [ , $value ] ) {
							$c->set( $id, $this->serializer->encode( $value ), $options );
						}
						return $c->exec();
					}
				);
			}
			$i = 0;
			foreach ( $batch as $id => [ $key, $value ] ) {
				$ok = is_array( $replies ) && true === ( $replies[ $i++ ] ?? false );
				if ( $ok ) {
					$this->cache[ $id ] = $this->copy( $value );
				} else {
					unset( $this->cache[ $id ] ); // Never trust a half-written batch.
				}
				$result[ $key ] = $ok;
			}
			return $result;
		}

		foreach ( $batch as $id => [ $key, $value ] ) {
			$this->cache[ $id ] = $this->copy( $value );
			$result[ $key ]     = true;
		}
		return $result;
	}

	/**
	 * Shared incr/decr.
	 *
	 * @param int|string $key    Key.
	 * @param int        $offset Signed offset.
	 * @param string     $group  Group.
	 * @return int|false
	 */
	private function add_offset( $key, int $offset, $group ) {
		if ( ! $this->valid_key( $key ) ) {
			return false;
		}
		$group = $this->group( $group );
		$id    = $this->id( $key, $group );

		if ( ! $this->persistent( $group ) ) {
			if ( ! array_key_exists( $id, $this->cache ) ) {
				return false;
			}
			$value              = max( 0, ( is_numeric( $this->cache[ $id ] ) ? (int) $this->cache[ $id ] : 0 ) + $offset );
			$this->cache[ $id ] = $value;
			return $value;
		}

		$exists = array_key_exists( $id, $this->cache ) || (int) $this->call( fn( $c ) => $c->exists( $id ) ) > 0;
		if ( ! $exists ) {
			return false;
		}
		$value = $this->call( fn( $c ) => $c->incrBy( $id, $offset ) );
		if ( ! is_int( $value ) ) {
			if ( null !== $this->error ) {
				return false;
			}
			// Not stored as an integer (e.g. legacy or serialized value): read, compute, write.
			$current = $this->get( $key, $group, true );
			$value   = ( is_numeric( $current ) ? (int) $current : 0 ) + $offset;
			$value   = max( 0, $value );
			$this->set( $key, $value, $group );
			return $value;
		}
		if ( $value < 0 ) {
			$value = 0;
			$this->call( fn( $c ) => $c->set( $id, '0', array( 'KEEPTTL' => true ) ) );
		}
		$this->cache[ $id ] = $value;
		return $value;
	}

	/**
	 * Valkey key for a cache entry; adds the generation segment in generation mode.
	 *
	 * @param int|string $key   Key.
	 * @param string     $group Group.
	 */
	private function id( int|string $key, string $group ): string {
		if ( $this->generation_mode() && $this->persistent( $group ) ) {
			$g = $this->generations();
			return $this->keys->generational_key( $key, $group, ( $g['_all'] ?? 0 ) . '.' . ( $g[ KeySpace::encode( $group ) ] ?? 0 ) );
		}
		return $this->keys->key( $key, $group );
	}

	/**
	 * Whether flushes bump generation counters.
	 */
	private function generation_mode(): bool {
		return null !== $this->config && Config::FLUSH_GENERATION === $this->config->flush;
	}

	/**
	 * Generation counters, read once per request with HGETALL.
	 *
	 * @return array<string,int>
	 */
	private function generations(): array {
		if ( null === $this->generations ) {
			$this->generations = array();
			$key               = $this->keys->generations_key();
			$all               = $this->call( fn( $c ) => $c->hGetAll( $key ) );
			if ( is_array( $all ) ) {
				foreach ( $all as $field => $value ) {
					$this->generations[ (string) $field ] = (int) $value;
				}
			}
		}
		return $this->generations;
	}

	/**
	 * Increment one generation counter (flush_group: the group; flush: "_all").
	 *
	 * @param string $field Hash field.
	 */
	private function bump_generation( string $field ): bool {
		$this->generations();
		$key   = $this->keys->generations_key();
		$value = $this->call( fn( $c ) => $c->hIncrBy( $key, $field, 1 ) );
		if ( ! is_int( $value ) ) {
			return false;
		}
		$this->generations[ $field ] = $value;
		return true;
	}

	/**
	 * SCAN for a pattern and UNLINK in batches.
	 *
	 * @param string $pattern Glob pattern.
	 */
	private function unlink_matching( string $pattern ): bool {
		if ( null !== $this->error || null === $this->config ) {
			return false;
		}
		$ok = $this->call(
			function ( $c ) use ( $pattern ) {
				if ( $c instanceof \ValkeyGlideCluster ) {
					$cursor = new \ClusterScanCursor();
					do {
						$batch = $c->scan( $cursor, $pattern, 1000 );
						if ( is_array( $batch ) && array() !== $batch ) {
							$c->unlink( $batch );
						}
						// Check the NEW cursor: the old one reports finished after every call.
						$cursor = new \ClusterScanCursor( $cursor->getNextCursor() );
					} while ( ! $cursor->isFinished() );
					return true;
				}
				$iterator = null;
				do {
					$batch = $c->scan( $iterator, $pattern, 1000 );
					if ( is_array( $batch ) && array() !== $batch ) {
						$c->unlink( $batch );
					}
				} while ( is_string( $iterator ) && '0' !== $iterator );
				return true;
			}
		);
		return true === $ok;
	}

	/**
	 * SET options for an expiry and an optional NX/XX condition; null when no option applies.
	 *
	 * @param int     $expire    Seconds.
	 * @param ?string $condition NX, XX or null.
	 * @return ?array<int|string,mixed>
	 */
	private function set_options( int $expire, ?string $condition = null ): ?array {
		$ttl = $this->ttl( $expire );
		$opt = array();
		if ( null !== $condition ) {
			$opt[] = $condition;
		}
		if ( $ttl > 0 ) {
			$opt['EX'] = $ttl;
		}
		return array() === $opt ? null : $opt;
	}

	/**
	 * Effective expiry with WP_VALKEY_MAXTTL applied.
	 *
	 * @param int $expire Seconds, 0 = none.
	 */
	private function ttl( int $expire ): int {
		$expire = max( 0, $expire );
		if ( 0 === $expire && $this->generation_mode() ) {
			$expire = (int) $this->config?->orphan_ttl; // Old generations must expire on their own.
		}
		$max = $this->config->max_ttl ?? 0;
		if ( $max > 0 && ( 0 === $expire || $expire > $max ) ) {
			return $max;
		}
		return $expire;
	}

	/**
	 * Run a command; on error switch the request to runtime-only and return null.
	 *
	 * @param callable(\ValkeyGlide|\ValkeyGlideCluster):mixed $command  Command.
	 * @param bool                                             $tolerant Server error replies (e.g. a command
	 *                                                                   an older Valkey does not know) return
	 *                                                                   null without failing the request.
	 * @return mixed
	 */
	private function call( callable $command, bool $tolerant = false ): mixed {
		$client = $this->client();
		if ( null === $client ) {
			return null;
		}
		$start = microtime( true );
		try {
			$client->clearLastError();
			$result = $command( $client );
			if ( false === $result ) {
				$error = $client->getLastError();
				if ( null !== $error && '' !== $error && ! self::is_value_error( $error ) ) {
					if ( $tolerant && self::is_server_reply_error( $error ) ) {
						return null;
					}
					$this->fail( $error );
					return null;
				}
			}
			if ( 'probe' === $this->backoff && null !== $this->config ) {
				$this->backoff = '';
				@unlink( $this->config->backoff_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- another worker may have removed it.
			}
			return $result;
		} catch ( \Throwable $e ) {
			if ( $tolerant && self::is_server_reply_error( $e->getMessage() ) ) {
				return null;
			}
			$this->fail( $e->getMessage() );
			return null;
		} finally {
			++$this->io['calls'];
			$this->io['time'] += microtime( true ) - $start;
		}
	}

	/**
	 * The client, created on first use.
	 *
	 * @return \ValkeyGlide|\ValkeyGlideCluster|null
	 */
	private function client(): \ValkeyGlide|\ValkeyGlideCluster|null {
		if ( null !== $this->error || null === $this->factory ) {
			return null;
		}
		if ( null === $this->client ) {
			try {
				$this->client = $this->factory->create( $this->primary_only );
			} catch ( \Throwable $e ) {
				$this->fail( 'connect: ' . $e->getMessage() );
				return null;
			}
		}
		return $this->client;
	}

	/**
	 * Switch to runtime-only for the rest of the request and log once.
	 *
	 * @param string $message Error.
	 */
	private function fail( string $message ): void {
		if ( null !== $this->error ) {
			return;
		}
		$this->error = $message;
		// Tell the other workers on this host to skip Valkey for a few seconds (see Bootstrap).
		if ( null !== $this->config && $this->config->backoff_seconds > 0 && ! str_starts_with( $message, 'configuration:' ) ) {
			@touch( $this->config->backoff_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_touch -- best effort; runs before WP_Filesystem exists.
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one line per failing request, no secrets.
		error_log( 'Valkey Object Cache: ' . $message . ' (using the runtime cache for the rest of this request)' );
		if ( function_exists( 'do_action' ) ) {
			do_action( 'valkey_object_cache_error', $message );
		}
	}

	/**
	 * Errors about a value (not the connection) that callers handle, e.g. INCRBY on a non-integer.
	 *
	 * @param string $error Error message.
	 */
	private static function is_value_error( string $error ): bool {
		return str_contains( $error, 'not an integer' ) || str_contains( $error, 'WRONGTYPE' );
	}

	/**
	 * Error replies from the server about the command itself (unknown command, syntax),
	 * as opposed to connection problems.
	 *
	 * @param string $error Error message.
	 */
	private static function is_server_reply_error( string $error ): bool {
		return 1 === preg_match( '/unknown command|syntax error|ERR |wrong number of arguments/i', $error );
	}

	/**
	 * Whether a group is stored in Valkey in this request.
	 *
	 * @param string $group Group.
	 */
	private function persistent( string $group ): bool {
		return null === $this->error && ! isset( $this->non_persistent[ $group ] );
	}

	/**
	 * Default group.
	 *
	 * @param mixed $group Group.
	 */
	private function group( $group ): string {
		$group = (string) $group;
		return '' === $group ? 'default' : $group;
	}

	/**
	 * Core rejects empty and non-scalar keys (WordPress 6.1+).
	 *
	 * @param mixed $key Key.
	 */
	private function valid_key( $key ): bool {
		if ( is_int( $key ) || ( is_string( $key ) && '' !== trim( $key ) ) ) {
			return true;
		}
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( __METHOD__, 'Cache key must be an integer or a non-empty string.', '6.1.0' );
		}
		return false;
	}

	/**
	 * Objects are copied in and out of the runtime cache, like core.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function copy( $value ) {
		return is_object( $value ) ? clone $value : $value;
	}
}

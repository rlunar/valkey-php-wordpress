<?php
/**
 * Checks shared by Site Health, the admin page and WP-CLI.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Turns the cache state and per-node facts into findings.
 */
final class Health {

	public const GOOD        = 'good';
	public const RECOMMENDED = 'recommended';
	public const CRITICAL    = 'critical';

	/**
	 * Findings for the current cache.
	 *
	 * @param ?ObjectCache                    $cache Cache, or null when the drop-in is not loaded.
	 * @param ?list<array<string,int|string>> $nodes From ObjectCache::nodes() (null: unavailable).
	 * @return list<array{status:string,message:string}>
	 */
	public static function findings( ?ObjectCache $cache, ?array $nodes ): array {
		$out = array();
		if ( null === $cache ) {
			return array( self::item( self::RECOMMENDED, 'The Valkey drop-in is not loaded. Run `wp valkey enable` or use Tools > Valkey Object Cache.' ) );
		}
		$error = $cache->error();
		if ( null !== $error ) {
			return array( self::item( self::CRITICAL, 'Not connected; this request used the runtime cache only: ' . $error ) );
		}
		$config = $cache->config();
		if ( null === $config || null === $nodes || array() === $nodes ) {
			return array( self::item( self::RECOMMENDED, 'Connected, but the servers did not report their state (INFO).' ) );
		}

		// Availability zones: AZ-affinity reads only stay in-zone if a node reports this zone.
		$zones = array_values( array_unique( array_filter( array_column( $nodes, 'zone' ) ) ) );
		sort( $zones );
		if ( str_starts_with( $config->read_from, 'az_affinity' ) ) {
			$in_zone = array_filter( $nodes, static fn( $n ): bool => $n['zone'] === $config->client_az && ( 'primary' !== $n['role'] || 'az_affinity' !== $config->read_from ) );
			if ( array() === $zones ) {
				$out[] = self::item( self::CRITICAL, sprintf( 'WP_VALKEY_READ_FROM=%s, but no node reports an availability zone (set availability-zone on each Valkey 8.0+ node). Reads go to other zones.', $config->read_from ) );
			} elseif ( array() === $in_zone ) {
				$out[] = self::item( self::CRITICAL, sprintf( 'No node in zone "%s" can serve reads for %s; nodes report: %s. Check WP_VALKEY_CLIENT_AZ (az_affinity reads replicas only; az_affinity_replicas_and_primary also uses an in-zone primary).', (string) $config->client_az, $config->read_from, implode( ', ', $zones ) ) );
			} else {
				$out[] = self::item( self::GOOD, sprintf( '%d node(s) in this web server\'s zone (%s) serve reads.', count( $in_zone ), (string) $config->client_az ) );
			}
		} elseif ( count( $zones ) > 1 ) {
			$out[] = self::item( self::RECOMMENDED, sprintf( 'Nodes run in %d zones (%s) but reads use %s. AZ-affinity reads (WP_VALKEY_READ_FROM=az_affinity, WP_VALKEY_CLIENT_AZ) avoid cross-zone round trips and transfer charges.', count( $zones ), implode( ', ', $zones ), $config->read_from ) );
		}

		// Eviction: a cache should evict, never refuse writes.
		$noeviction = array_filter( $nodes, static fn( $n ): bool => 'primary' === $n['role'] && 'noeviction' === $n['maxmemory_policy'] );
		if ( array() !== $noeviction ) {
			$out[] = self::item(
				Config::FLUSH_GENERATION === $config->flush ? self::CRITICAL : self::RECOMMENDED,
				'maxmemory-policy is noeviction on ' . implode( ', ', array_column( $noeviction, 'address' ) ) . ': writes fail when memory is full. Use allkeys-lru or allkeys-lfu for a cache' . ( Config::FLUSH_GENERATION === $config->flush ? ' (generation flush relies on eviction and TTLs to drop old generations).' : '.' )
			);
		}
		$evicted = array_sum( array_column( $nodes, 'evicted_keys' ) );
		if ( $evicted > 0 ) {
			$out[] = self::item( self::RECOMMENDED, sprintf( '%d keys evicted since the servers started: the cache is smaller than the working set.', $evicted ) );
		}

		$versions = array_values( array_unique( array_filter( array_column( $nodes, 'version' ) ) ) );
		if ( count( $versions ) > 1 ) {
			$out[] = self::item( self::RECOMMENDED, 'Nodes run different versions: ' . implode( ', ', $versions ) . '.' );
		}

		if ( Config::FLUSH_DATABASE === $config->flush ) {
			$out[] = self::item( self::RECOMMENDED, 'WP_VALKEY_FLUSH=database: wp_cache_flush() (core updates, many plugins, the Flush button) runs FLUSHDB and empties the whole database, including other sites and apps that share it. Use prefix (the default) or generation unless this database holds only this site.' );
		}

		// Transport security: a password over plain TCP, or TLS that does not check whose server it is.
		if ( ! $config->tls && ( null !== $config->password || null !== $config->username ) ) {
			$out[] = self::item( self::RECOMMENDED, 'The Valkey password is sent without TLS. Turn on TLS (WP_VALKEY_TLS, tls:// addresses) unless the connection never leaves this host.' );
		} elseif ( $config->tls && ! $config->tls_verify ) {
			$out[] = self::item( self::RECOMMENDED, 'TLS is on but the server certificate is not verified (WP_VALKEY_TLS_VERIFY=false), so another host could pose as Valkey and receive the password. For a private CA, set WP_VALKEY_TLS_CA_FILE and remove WP_VALKEY_TLS_VERIFY.' );
		}

		$ignored = $config->ignored_settings;
		if ( array() !== $ignored ) {
			$out[] = self::item( self::RECOMMENDED, 'These settings have no effect with Valkey Object Cache: ' . implode( ', ', $ignored ) . '.' );
		}

		if ( array() === array_filter( $out, static fn( $f ): bool => self::GOOD !== $f['status'] ) ) {
			$out[] = self::item( self::GOOD, sprintf( 'Connected to %d node(s), %s %s.', count( $nodes ), 'cluster' === $config->mode ? 'cluster' : 'standalone', implode( ', ', $versions ) ) );
		}
		return $out;
	}

	/**
	 * Worst status of a list of findings.
	 *
	 * @param list<array{status:string,message:string}> $findings Findings.
	 */
	public static function worst( array $findings ): string {
		$statuses = array_column( $findings, 'status' );
		if ( in_array( self::CRITICAL, $statuses, true ) ) {
			return self::CRITICAL;
		}
		return in_array( self::RECOMMENDED, $statuses, true ) ? self::RECOMMENDED : self::GOOD;
	}

	/**
	 * One finding.
	 *
	 * @param string $status  Status.
	 * @param string $message Message (plain text).
	 * @return array{status:string,message:string}
	 */
	private static function item( string $status, string $message ): array {
		return array(
			'status'  => $status,
			'message' => $message,
		);
	}
}

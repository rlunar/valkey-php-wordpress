<?php
/**
 * Configuration from WP_VALKEY_* constants, environment variables, and (for migration)
 * the Redis Object Cache WP_REDIS_* constants.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Immutable, validated settings for one request.
 */
final class Config {

	public const MODE_STANDALONE = 'standalone';
	public const MODE_CLUSTER    = 'cluster';

	public const FLUSH_DATABASE = 'database';
	public const FLUSH_PREFIX   = 'prefix';
	/** Flush by bumping generation counters: O(1), no SCAN, no FLUSHDB; old keys expire. */
	public const FLUSH_GENERATION = 'generation';

	/** Map of WP_VALKEY_READ_FROM values to GLIDE read strategies (resolved in the factory). */
	public const READ_FROM = array( 'primary', 'prefer_replica', 'az_affinity', 'az_affinity_replicas_and_primary', 'az_affinity_all_nodes' );

	/**
	 * Settings read from WP_REDIS_* when no WP_VALKEY_* value exists, and the ones that are ignored.
	 */
	private const REDIS_FALLBACK = array( 'HOST', 'PORT', 'SCHEME', 'PASSWORD', 'USERNAME', 'DATABASE', 'PREFIX', 'TIMEOUT', 'READ_TIMEOUT', 'MAXTTL', 'IGBINARY', 'GLOBAL_GROUPS', 'IGNORED_GROUPS', 'DISABLED', 'CLUSTER' );
	private const REDIS_IGNORED  = array( 'SHARDS', 'SENTINEL', 'SERVERS', 'SERIALIZER', 'CLIENT' );

	/**
	 * Settings.
	 *
	 * @param string                            $mode               standalone or cluster.
	 * @param list<array{host:string,port:int}> $servers            Seed addresses.
	 * @param bool                              $tls                Connect with TLS.
	 * @param bool                              $tls_verify         Verify the server certificate.
	 * @param ?string                           $username           ACL user.
	 * @param ?string                           $password           Password or ACL password.
	 * @param ?array<string,mixed>              $iam                IAM config (cluster_name, region, service, refresh_interval).
	 * @param int                               $database           Database number (cluster needs Valkey 9.0 + cluster-databases).
	 * @param string                            $prefix             Key prefix (no trailing colon).
	 * @param string                            $read_from          One of READ_FROM.
	 * @param ?string                           $client_az          Availability zone of this client (required for AZ strategies).
	 * @param int                               $timeout_ms         Request timeout.
	 * @param int                               $connect_timeout_ms Connection timeout.
	 * @param bool                              $persistent         Keep the client across requests in a PHP-FPM worker.
	 * @param string                            $serializer         php or igbinary.
	 * @param int                               $max_ttl            Upper bound for expirations in seconds (0 = none).
	 * @param string                            $flush              database, prefix or generation.
	 * @param list<string>                      $global_groups      Extra global groups.
	 * @param list<string>                      $ignored_groups     Groups kept in the runtime cache only.
	 * @param bool                              $disabled           Kill switch.
	 * @param list<string>                      $ignored_settings   WP_REDIS_* constants that have no effect here.
	 * @param int                               $orphan_ttl         Generation mode: TTL for values written without one.
	 * @param ?array<string,mixed>              $otel               OpenTelemetry: traces_endpoint, metrics_endpoint, sample_percentage, flush_interval_ms.
	 * @param int                               $backoff_seconds    After a connection error or timeout, start requests runtime-only for this long (0: off).
	 * @param int                               $backoff_probe      During backoff, one request in this many still tries Valkey.
	 * @param ?string                           $tls_ca_file        PEM file with the CA certificate(s) to verify the server against (default: system roots).
	 */
	public function __construct(
		public readonly string $mode,
		public readonly array $servers,
		public readonly bool $tls,
		public readonly bool $tls_verify,
		public readonly ?string $username,
		public readonly ?string $password,
		public readonly ?array $iam,
		public readonly int $database,
		public readonly string $prefix,
		public readonly string $read_from,
		public readonly ?string $client_az,
		public readonly int $timeout_ms,
		public readonly int $connect_timeout_ms,
		public readonly bool $persistent,
		public readonly string $serializer,
		public readonly int $max_ttl,
		public readonly string $flush,
		public readonly array $global_groups,
		public readonly array $ignored_groups,
		public readonly bool $disabled,
		public readonly array $ignored_settings = array(),
		public readonly int $orphan_ttl = 86400,
		public readonly ?array $otel = null,
		public readonly int $backoff_seconds = 5,
		public readonly int $backoff_probe = 20,
		public readonly ?string $tls_ca_file = null,
	) {}

	/**
	 * Build from the environment of this request.
	 *
	 * @param ?callable(string):mixed $lookup Returns the raw value of a setting name (constant or env), or null.
	 * @param string                  $default_prefix Prefix to use when none is configured (normally $table_prefix).
	 * @throws \InvalidArgumentException When a value is invalid.
	 */
	public static function from_environment( ?callable $lookup = null, string $default_prefix = 'wp_' ): self {
		$lookup ??= static function ( string $name ): mixed {
			if ( defined( $name ) ) {
				return constant( $name );
			}
			$env = getenv( $name );
			return false === $env || '' === $env ? null : $env;
		};

		$get = static function ( string $suffix ) use ( $lookup ): mixed {
			$value = $lookup( 'WP_VALKEY_' . $suffix );
			if ( null === $value && in_array( $suffix, self::REDIS_FALLBACK, true ) ) {
				$value = $lookup( 'WP_REDIS_' . $suffix );
			}
			return $value;
		};

		$ignored = array();
		foreach ( self::REDIS_IGNORED as $name ) {
			if ( null !== $lookup( 'WP_REDIS_' . $name ) ) {
				$ignored[] = 'WP_REDIS_' . $name;
			}
		}

		// Seeds: WP_VALKEY_SERVERS (list or comma string) > WP_REDIS_CLUSTER (list) > HOST/PORT/SCHEME.
		$seeds = $lookup( 'WP_VALKEY_SERVERS' ) ?? $lookup( 'WP_REDIS_CLUSTER' );
		$mode  = (string) ( $get( 'MODE' ) ?? ( null !== $lookup( 'WP_REDIS_CLUSTER' ) ? self::MODE_CLUSTER : self::MODE_STANDALONE ) );
		$tls   = self::bool( $get( 'TLS' ) ?? ( 'tls' === strtolower( (string) $get( 'SCHEME' ) ) ) );

		$servers = array();
		if ( null !== $seeds ) {
			foreach ( is_array( $seeds ) ? $seeds : explode( ',', (string) $seeds ) as $seed ) {
				$parsed    = self::parse_address( (string) $seed, $tls );
				$tls       = $tls || $parsed['tls'];
				$servers[] = array(
					'host' => $parsed['host'],
					'port' => $parsed['port'],
				);
			}
		} else {
			$servers[] = array(
				'host' => (string) ( $get( 'HOST' ) ?? '127.0.0.1' ),
				'port' => (int) ( $get( 'PORT' ) ?? 6379 ),
			);
		}

		$password = $get( 'PASSWORD' );
		$username = $get( 'USERNAME' );
		if ( is_array( $password ) ) { // Redis Object Cache style [ user, password ].
			$username = $password[0] ?? $username;
			$password = $password[1] ?? null;
		}

		$iam = $get( 'IAM' );
		if ( is_string( $iam ) ) {
			$iam = json_decode( $iam, true );
		}

		$read_from = strtolower( (string) ( $get( 'READ_FROM' ) ?? 'primary' ) );
		$client_az = $get( 'CLIENT_AZ' );
		$client_az = null === $client_az || '' === trim( (string) $client_az ) ? null : trim( (string) $client_az );

		// Timeouts: WP_VALKEY_* are milliseconds; WP_REDIS_* are seconds.
		// 250 ms: cache commands take well under 1 ms; during a primary failover every request that
		// waits the full timeout ties up a PHP worker (M5 soak: 1 s caused queueing and a 6.8 s p99).
		$timeout = $lookup( 'WP_VALKEY_TIMEOUT_MS' ) ?? self::seconds_to_ms( $lookup( 'WP_REDIS_READ_TIMEOUT' ) ) ?? 250;
		$connect = $lookup( 'WP_VALKEY_CONNECT_TIMEOUT_MS' ) ?? self::seconds_to_ms( $lookup( 'WP_REDIS_TIMEOUT' ) ) ?? 1000;

		// CA file: WP_VALKEY_TLS_CA_FILE, or the cafile of Redis Object Cache's WP_REDIS_SSL_CONTEXT.
		$tls_ca      = $lookup( 'WP_VALKEY_TLS_CA_FILE' );
		$ssl_context = $lookup( 'WP_REDIS_SSL_CONTEXT' );
		if ( null === $tls_ca && is_array( $ssl_context ) && isset( $ssl_context['cafile'] ) ) {
			$tls_ca = $ssl_context['cafile'];
		}
		$tls_ca = null === $tls_ca || '' === trim( (string) $tls_ca ) ? null : trim( (string) $tls_ca );

		$serializer = strtolower( (string) ( $lookup( 'WP_VALKEY_SERIALIZER' ) ?? ( self::bool( $lookup( 'WP_REDIS_IGBINARY' ) ) ? 'igbinary' : 'php' ) ) );

		$config = new self(
			mode: $mode,
			servers: $servers,
			tls: $tls,
			tls_verify: self::bool( $get( 'TLS_VERIFY' ) ?? true ),
			username: null === $username || '' === $username ? null : (string) $username,
			password: null === $password || '' === $password ? null : (string) $password,
			iam: is_array( $iam ) ? $iam : null,
			database: (int) ( $get( 'DATABASE' ) ?? 0 ),
			prefix: rtrim( (string) ( $get( 'PREFIX' ) ?? self::salt( $lookup ) . $default_prefix ), ':' ),
			read_from: $read_from,
			client_az: $client_az,
			timeout_ms: (int) $timeout,
			connect_timeout_ms: (int) $connect,
			persistent: self::bool( $get( 'PERSISTENT' ) ?? true ),
			serializer: $serializer,
			max_ttl: (int) ( $get( 'MAXTTL' ) ?? 0 ),
			// Default prefix: only this site's keys. FLUSHDB would also empty other sites and apps sharing the database.
			flush: strtolower( (string) ( $get( 'FLUSH' ) ?? self::FLUSH_PREFIX ) ),
			global_groups: self::groups( $get( 'GLOBAL_GROUPS' ) ),
			ignored_groups: self::groups( $get( 'IGNORED_GROUPS' ) ),
			disabled: self::bool( $get( 'DISABLED' ) ?? false ),
			ignored_settings: $ignored,
			orphan_ttl: (int) ( $get( 'ORPHAN_TTL' ) ?? 86400 ),
			otel: self::otel( $get ),
			backoff_seconds: (int) ( $get( 'BACKOFF_SECONDS' ) ?? 5 ),
			backoff_probe: (int) ( $get( 'BACKOFF_PROBE' ) ?? 20 ),
			tls_ca_file: $tls_ca,
		);
		$config->validate();
		return $config;
	}

	/**
	 * Reject settings GLIDE would reject later, with a clear message.
	 *
	 * @throws \InvalidArgumentException When a value is invalid.
	 */
	public function validate(): void {
		if ( ! in_array( $this->mode, array( self::MODE_STANDALONE, self::MODE_CLUSTER ), true ) ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_MODE must be "standalone" or "cluster".' );
		}
		if ( array() === $this->servers ) {
			throw new \InvalidArgumentException( 'No Valkey server configured.' );
		}
		if ( ! in_array( $this->read_from, self::READ_FROM, true ) ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_READ_FROM must be one of: ' . implode( ', ', self::READ_FROM ) . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( str_starts_with( $this->read_from, 'az_affinity' ) && null === $this->client_az ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_READ_FROM=' . $this->read_from . ' needs WP_VALKEY_CLIENT_AZ (the zone this web server runs in).' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( null !== $this->iam && ( ! $this->tls || null === $this->username ) ) {
			throw new \InvalidArgumentException( 'IAM authentication needs TLS and WP_VALKEY_USERNAME.' );
		}
		if ( null !== $this->tls_ca_file && ! $this->tls ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_TLS_CA_FILE is set but TLS is off: set WP_VALKEY_TLS or use tls:// addresses.' );
		}
		if ( null !== $this->tls_ca_file && ! is_readable( $this->tls_ca_file ) ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_TLS_CA_FILE ' . $this->tls_ca_file . ' is not a readable file.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( ! in_array( $this->serializer, array( 'php', 'igbinary' ), true ) ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_SERIALIZER must be "php" or "igbinary".' );
		}
		if ( ! in_array( $this->flush, array( self::FLUSH_DATABASE, self::FLUSH_PREFIX, self::FLUSH_GENERATION ), true ) ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_FLUSH must be "database", "prefix" or "generation".' );
		}
		if ( self::FLUSH_GENERATION === $this->flush && $this->orphan_ttl < 1 ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_ORPHAN_TTL must be at least 1 second in generation mode.' );
		}
		if ( $this->backoff_seconds < 0 || $this->backoff_probe < 1 ) {
			throw new \InvalidArgumentException( 'WP_VALKEY_BACKOFF_SECONDS must be >= 0 and WP_VALKEY_BACKOFF_PROBE >= 1.' );
		}
		if ( null !== $this->otel ) {
			$sample = (int) ( $this->otel['sample_percentage'] ?? 1 );
			if ( $sample < 0 || $sample > 100 ) {
				throw new \InvalidArgumentException( 'WP_VALKEY_OTEL_SAMPLE must be 0-100.' );
			}
		}
		if ( $this->database < 0 || $this->timeout_ms < 1 || $this->connect_timeout_ms < 1 || $this->max_ttl < 0 ) {
			throw new \InvalidArgumentException( 'Database, timeouts and WP_VALKEY_MAXTTL must not be negative.' );
		}
	}

	/**
	 * File shared by the PHP workers of this host that marks a recent connection failure.
	 */
	public function backoff_file(): string {
		$id = md5( (string) json_encode( array( $this->mode, $this->servers, $this->database, $this->prefix ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- runs before WordPress is loaded.
		return rtrim( sys_get_temp_dir(), '/' ) . '/valkey-object-cache-' . $id . '.down';
	}

	/**
	 * Settings with secrets removed, for diagnostics.
	 *
	 * @return array<string,mixed>
	 */
	public function redacted(): array {
		$values             = get_object_vars( $this );
		$values['password'] = null === $this->password ? null : '••••••••';
		if ( null !== $this->iam ) {
			$values['iam'] = array_intersect_key( $this->iam, array_flip( array( 'cluster_name', 'region', 'service' ) ) );
		}
		if ( null !== $this->otel ) {
			foreach ( array( 'traces_endpoint', 'metrics_endpoint' ) as $field ) {
				if ( is_string( $this->otel[ $field ] ?? null ) ) {
					$values['otel'][ $field ] = self::redact_url( $this->otel[ $field ] );
				}
			}
		}
		return $values;
	}

	/**
	 * Hide the parts of a URL that can carry credentials: user info, query string and fragment.
	 *
	 * @param string $url URL.
	 */
	public static function redact_url( string $url ): string {
		$url = (string) preg_replace( '#^([a-z][a-z0-9+.-]*://)[^/@?\#]*@#i', '$1••••@', $url );
		return (string) preg_replace( '#[?\#].*$#s', '?••••', $url );
	}

	/**
	 * Parse "host", "host:port", "tls://host:port", "[::1]:6379".
	 *
	 * @param string $address  Address.
	 * @param bool   $tls      TLS default.
	 * @return array{host:string,port:int,tls:bool}
	 * @throws \InvalidArgumentException When the address is empty.
	 */
	public static function parse_address( string $address, bool $tls = false ): array {
		$address = trim( $address );
		if ( preg_match( '#^(tcp|tls|rediss?|valkeys?)://#i', $address, $m ) ) {
			$scheme  = strtolower( $m[1] );
			$tls     = $tls || in_array( $scheme, array( 'tls', 'rediss', 'valkeys' ), true );
			$address = substr( $address, strlen( $m[0] ) );
		}
		$address = explode( '/', $address, 2 )[0];
		$port    = 6379;
		if ( preg_match( '/^\[([^\]]+)\](?::(\d+))?$/', $address, $m ) ) {
			$host = $m[1];
			$port = isset( $m[2] ) ? (int) $m[2] : $port;
		} elseif ( substr_count( $address, ':' ) === 1 ) {
			[ $host, $p ] = explode( ':', $address );
			$port         = (int) $p;
		} else {
			$host = $address;
		}
		if ( '' === $host ) {
			throw new \InvalidArgumentException( 'Empty Valkey server address.' );
		}
		return array(
			'host' => $host,
			'port' => $port,
			'tls'  => $tls,
		);
	}

	/**
	 * OpenTelemetry settings, or null when no endpoint is set.
	 *
	 * @param callable(string):mixed $get Setting lookup (suffix after WP_VALKEY_).
	 * @return ?array<string,mixed>
	 */
	private static function otel( callable $get ): ?array {
		$endpoint = $get( 'OTEL_ENDPOINT' );
		$traces   = $get( 'OTEL_TRACES_ENDPOINT' ) ?? $endpoint;
		$metrics  = $get( 'OTEL_METRICS_ENDPOINT' ) ?? $endpoint;
		if ( null === $traces && null === $metrics ) {
			return null;
		}
		return array(
			'traces_endpoint'   => null === $traces ? null : (string) $traces,
			'metrics_endpoint'  => null === $metrics ? null : (string) $metrics,
			'sample_percentage' => (int) ( $get( 'OTEL_SAMPLE' ) ?? 1 ),
			'flush_interval_ms' => (int) ( $get( 'OTEL_FLUSH_INTERVAL_MS' ) ?? 5000 ),
		);
	}

	/**
	 * WP_CACHE_KEY_SALT, the core convention for telling sites apart in a shared cache. Used only when
	 * no explicit prefix is set; without it, two sites with the same $table_prefix on one Valkey
	 * database would read each other's cache.
	 *
	 * @param callable(string):mixed $lookup Setting lookup.
	 */
	private static function salt( callable $lookup ): string {
		$salt = $lookup( 'WP_CACHE_KEY_SALT' );
		return is_scalar( $salt ) ? trim( (string) $salt ) : '';
	}

	/**
	 * Interpret constants and env strings as booleans.
	 *
	 * @param mixed $value Value.
	 */
	private static function bool( mixed $value ): bool {
		if ( is_string( $value ) ) {
			return in_array( strtolower( $value ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return (bool) $value;
	}

	/**
	 * Seconds (WP_REDIS_* style) to milliseconds.
	 *
	 * @param mixed $seconds Seconds or null.
	 */
	private static function seconds_to_ms( mixed $seconds ): ?int {
		return null === $seconds ? null : max( 1, (int) round( (float) $seconds * 1000 ) );
	}

	/**
	 * Group list from an array or comma string.
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function groups( mixed $value ): array {
		if ( null === $value ) {
			return array();
		}
		$list = is_array( $value ) ? $value : explode( ',', (string) $value );
		return array_values( array_filter( array_map( static fn( $g ): string => trim( (string) $g ), $list ), static fn( string $g ): bool => '' !== $g ) );
	}
}

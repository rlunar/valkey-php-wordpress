<?php
/**
 * Builds a GLIDE client from Config.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Connection;

use Valkey\ObjectCache\Config;

/**
 * Creates ValkeyGlide (standalone) or ValkeyGlideCluster clients.
 *
 * Every client is lazy (no connection until the first command, so pages served from the
 * runtime cache never connect), identifies itself with CLIENT SETINFO, and is persistent
 * by default so PHP-FPM workers keep the connection and cluster topology across requests.
 */
final class Factory {

	public const LIB_NAME = 'valkey-object-cache';

	/**
	 * Constructor.
	 *
	 * @param Config $config         Settings.
	 * @param string $client_tag     CLIENT SETINFO tag, e.g. "WordPress/7.1.5".
	 */
	public function __construct( private readonly Config $config, private readonly string $client_tag = 'WordPress' ) {}

	/**
	 * Create the client.
	 *
	 * @param bool $primary_only Ignore WP_VALKEY_READ_FROM and read from primaries (read-your-writes).
	 * @return \ValkeyGlide|\ValkeyGlideCluster
	 * @throws \ValkeyGlideException When GLIDE rejects the configuration.
	 */
	public function create( bool $primary_only = false ): \ValkeyGlide|\ValkeyGlideCluster {
		$c         = $this->config;
		$read_from = $primary_only ? \ValkeyGlide::READ_FROM_PRIMARY : self::read_from( $c->read_from );
		$client_az = \ValkeyGlide::READ_FROM_PRIMARY === $read_from ? null : $c->client_az;

		$common = array(
			'addresses'          => $c->servers,
			'use_tls'            => $c->tls,
			'credentials'        => $this->credentials(),
			'read_from'          => $read_from,
			'request_timeout'    => $c->timeout_ms,
			'reconnect_strategy' => array(
				'num_of_retries' => 3,
				'factor'         => 100,
				'exponent_base'  => 2,
				'jitter_percent' => 20,
			),
			'client_az'          => $client_az,
			'advanced_config'    => $this->advanced_config(),
			'lazy_connect'       => true,
			'database_id'        => $c->database > 0 ? $c->database : null,
			// Stop waiting on a failing server: open after half the commands in 10 s fail, from 5 errors.
			// A request stops using Valkey after its first error, so a worker sees about one error per
			// request; with 20 the breaker never opened before a cluster failover finished (M5 soak).
			'circuit_breaker'    => array(
				'window_size_ms'         => 10000,
				'failure_rate_threshold' => 0.5,
				'min_errors'             => 5,
				'open_timeout_ms'        => 5000,
				'count_timeouts'         => true,
				'consecutive_successes'  => 3,
			),
			'lib_name'           => self::LIB_NAME,
			'client_info_tag'    => self::sanitize_tag( $this->client_tag ),
		);
		$common = array_filter( $common, static fn( $v ): bool => null !== $v );

		if ( Config::MODE_CLUSTER === $c->mode ) {
			return new \ValkeyGlideCluster( ...$common, persistent: $c->persistent );
		}

		$client = new \ValkeyGlide();
		// Standalone replica / AZ reads need the replicas: with one seed address, discover the
		// primary and every replica from it (GLIDE's default uses only the listed addresses).
		if ( \ValkeyGlide::READ_FROM_PRIMARY !== $read_from && 1 === count( $c->servers ) ) {
			$common['node_discovery_mode'] = \ValkeyGlide::NODE_DISCOVERY_MODE_DISCOVER_ALL;
		}
		if ( $c->persistent ) {
			$common['persistent_id'] = 'vkoc-' . ( $primary_only ? 'p' : 'r' );
		}
		$client->connect( ...$common );
		return $client;
	}

	/**
	 * A short-lived standalone client for one node (diagnostics: INFO from a replica).
	 *
	 * @param string $host Node address.
	 * @param int    $port Port.
	 * @throws \ValkeyGlideException When the node cannot be reached.
	 */
	public function create_for_node( string $host, int $port ): \ValkeyGlide {
		$args   = array_filter(
			array(
				'addresses'           => array(
					array(
						'host' => $host,
						'port' => $port,
					),
				),
				'use_tls'             => $this->config->tls,
				'credentials'         => $this->credentials(),
				'request_timeout'     => $this->config->timeout_ms,
				'advanced_config'     => $this->advanced_config(),
				'node_discovery_mode' => \ValkeyGlide::NODE_DISCOVERY_MODE_STATIC, // This node only, no role check.
				'lib_name'            => self::LIB_NAME,
			),
			static fn( $v ): bool => null !== $v
		);
		$client = new \ValkeyGlide();
		$client->connect( ...$args );
		return $client;
	}

	/**
	 * Credentials array for GLIDE.
	 *
	 * @return ?array<string,mixed>
	 */
	private function credentials(): ?array {
		$c = $this->config;
		if ( null !== $c->iam ) {
			$iam = array(
				\ValkeyGlide::IAM_CONFIG_CLUSTER_NAME     => (string) ( $c->iam['cluster_name'] ?? '' ),
				\ValkeyGlide::IAM_CONFIG_REGION           => (string) ( $c->iam['region'] ?? '' ),
				\ValkeyGlide::IAM_CONFIG_SERVICE          => 'memorydb' === strtolower( (string) ( $c->iam['service'] ?? '' ) )
					? \ValkeyGlide::IAM_SERVICE_MEMORYDB
					: \ValkeyGlide::IAM_SERVICE_ELASTICACHE,
				\ValkeyGlide::IAM_CONFIG_REFRESH_INTERVAL => (int) ( $c->iam['refresh_interval'] ?? 300 ),
			);
			return array(
				'username'  => (string) $c->username,
				'iamConfig' => $iam,
			);
		}
		if ( null === $c->password ) {
			return null;
		}
		$credentials = array( 'password' => $c->password );
		if ( null !== $c->username ) {
			$credentials['username'] = $c->username;
		}
		return $credentials;
	}

	/**
	 * Connection timeout and TLS settings.
	 *
	 * @return array<string,mixed>
	 */
	private function advanced_config(): array {
		$advanced = array( 'connection_timeout' => $this->config->connect_timeout_ms );
		if ( $this->config->tls && ! $this->config->tls_verify ) {
			$advanced['tls_config'] = array( 'use_insecure_tls' => true );
		} elseif ( $this->config->tls && null !== $this->config->tls_ca_file ) {
			// Verify against this CA instead of the system roots (private or self-managed CAs).
			$pem = (string) file_get_contents( $this->config->tls_ca_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file; runs before WP_Filesystem exists.
			if ( '' !== $pem ) {
				$advanced['tls_config'] = array( 'root_certs' => $pem );
			}
		}
		if ( null !== $this->config->otel ) {
			$advanced['otel'] = OtelConfig::from_settings( $this->config->otel );
		}
		return $advanced;
	}

	/**
	 * GLIDE read strategy for a WP_VALKEY_READ_FROM value.
	 *
	 * @param string $name Value from Config::READ_FROM.
	 */
	public static function read_from( string $name ): int {
		return match ( $name ) {
			'prefer_replica'                   => \ValkeyGlide::READ_FROM_PREFER_REPLICA,
			'az_affinity'                      => \ValkeyGlide::READ_FROM_AZ_AFFINITY,
			'az_affinity_replicas_and_primary' => \ValkeyGlide::READ_FROM_AZ_AFFINITY_REPLICAS_AND_PRIMARY,
			'az_affinity_all_nodes'            => \ValkeyGlide::READ_FROM_AZ_AFFINITY_ALL_NODES,
			default                            => \ValkeyGlide::READ_FROM_PRIMARY,
		};
	}

	/**
	 * CLIENT SETINFO allows printable ASCII except space and parentheses.
	 *
	 * @param string $tag Tag.
	 */
	public static function sanitize_tag( string $tag ): string {
		return (string) preg_replace( '/[^\x21-\x27\x2A-\x7E]/', '', $tag );
	}
}

<?php
/**
 * Config parsing, defaults, WP_REDIS_* fallback and validation.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Valkey\ObjectCache\Config;

final class ConfigTest extends TestCase {

	/**
	 * Build a config from a fake set of constants.
	 *
	 * @param array<string,mixed> $values Constants.
	 */
	private function config( array $values ): Config {
		return Config::from_environment( static fn( string $name ): mixed => $values[ $name ] ?? null, 'wp' );
	}

	public function test_defaults(): void {
		$c = $this->config( array() );
		$this->assertSame( Config::MODE_STANDALONE, $c->mode );
		$this->assertSame( array( array( 'host' => '127.0.0.1', 'port' => 6379 ) ), $c->servers );
		$this->assertSame( 'wp', $c->prefix );
		$this->assertSame( 'primary', $c->read_from );
		$this->assertTrue( $c->persistent );
		$this->assertSame( Config::FLUSH_PREFIX, $c->flush );
		$this->assertFalse( $c->tls );
		$this->assertSame( 250, $c->timeout_ms );
	}

	public function test_cluster_seeds_with_tls_scheme(): void {
		$c = $this->config(
			array(
				'WP_VALKEY_MODE'    => 'cluster',
				'WP_VALKEY_SERVERS' => 'tls://a.example:7000, b.example:7001',
			)
		);
		$this->assertSame( Config::MODE_CLUSTER, $c->mode );
		$this->assertTrue( $c->tls );
		$this->assertSame( array( 'host' => 'b.example', 'port' => 7001 ), $c->servers[1] );
	}

	public function test_redis_object_cache_constants_are_used_and_ignored_ones_reported(): void {
		$c = $this->config(
			array(
				'WP_REDIS_HOST'         => 'valkey',
				'WP_REDIS_PORT'         => 6380,
				'WP_REDIS_PASSWORD'     => array( 'app', 's3cret' ),
				'WP_REDIS_PREFIX'       => 'site:',
				'WP_REDIS_READ_TIMEOUT' => 0.5,
				'WP_REDIS_IGBINARY'     => true,
				'WP_REDIS_SENTINEL'     => 'mymaster',
			)
		);
		$this->assertSame( array( array( 'host' => 'valkey', 'port' => 6380 ) ), $c->servers );
		$this->assertSame( 'app', $c->username );
		$this->assertSame( 's3cret', $c->password );
		$this->assertSame( 'site', $c->prefix );
		$this->assertSame( 500, $c->timeout_ms );
		$this->assertSame( 'igbinary', $c->serializer );
		$this->assertSame( array( 'WP_REDIS_SENTINEL' ), $c->ignored_settings );
	}

	public function test_valkey_constants_win_over_redis_ones(): void {
		$c = $this->config(
			array(
				'WP_VALKEY_HOST' => 'new',
				'WP_REDIS_HOST'  => 'old',
			)
		);
		$this->assertSame( 'new', $c->servers[0]['host'] );
	}

	public function test_redacted_hides_password(): void {
		$c = $this->config( array( 'WP_VALKEY_PASSWORD' => 'hunter2' ) );
		$this->assertStringNotContainsString( 'hunter2', (string) json_encode( $c->redacted() ) );
	}

	/**
	 * OpenTelemetry endpoints lose user info and query strings in diagnostics.
	 */
	public function test_redacted_hides_otel_credentials(): void {
		$c   = $this->config( array( 'WP_VALKEY_OTEL_ENDPOINT' => 'https://user:s3cret@otel.example:4318/v1?api_key=k3y' ) );
		$out = (string) json_encode( $c->redacted(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->assertStringNotContainsString( 's3cret', $out );
		$this->assertStringNotContainsString( 'k3y', $out );
		$this->assertStringContainsString( 'https://••••@otel.example:4318/v1?••••', $out );
		$this->assertSame( 'file:///tmp/otel', Config::redact_url( 'file:///tmp/otel' ) );
	}

	/**
	 * Invalid settings.
	 *
	 * @return array<string,array{0:array<string,mixed>,1:string}>
	 */
	public static function invalid(): array {
		return array(
			'az without zone'  => array( array( 'WP_VALKEY_READ_FROM' => 'az_affinity' ), 'WP_VALKEY_CLIENT_AZ' ),
			'unknown read'     => array( array( 'WP_VALKEY_READ_FROM' => 'nearest' ), 'WP_VALKEY_READ_FROM' ),
			'iam without tls'  => array( array( 'WP_VALKEY_IAM' => '{"cluster_name":"c"}', 'WP_VALKEY_USERNAME' => 'u' ), 'IAM' ),
			'bad mode'         => array( array( 'WP_VALKEY_MODE' => 'sentinel' ), 'WP_VALKEY_MODE' ),
			'bad serializer'   => array( array( 'WP_VALKEY_SERIALIZER' => 'json' ), 'WP_VALKEY_SERIALIZER' ),
		);
	}

	/**
	 * Invalid settings throw with a message naming the setting.
	 *
	 * @param array<string,mixed> $values   Constants.
	 * @param string              $mentions Expected text.
	 */
	#[DataProvider( 'invalid' )]
	public function test_invalid_settings_throw( array $values, string $mentions ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( $mentions );
		$this->config( $values );
	}

	public function test_generation_mode_and_otel_settings(): void {
		$c = $this->config(
			array(
				'WP_VALKEY_FLUSH'         => 'generation',
				'WP_VALKEY_ORPHAN_TTL'    => '3600',
				'WP_VALKEY_OTEL_ENDPOINT' => 'grpc://collector:4317',
				'WP_VALKEY_OTEL_SAMPLE'   => '5',
			)
		);
		$this->assertSame( Config::FLUSH_GENERATION, $c->flush );
		$this->assertSame( 3600, $c->orphan_ttl );
		$this->assertSame( 'grpc://collector:4317', $c->otel['traces_endpoint'] ?? null );
		$this->assertSame( 'grpc://collector:4317', $c->otel['metrics_endpoint'] ?? null );
		$this->assertSame( 5, $c->otel['sample_percentage'] ?? null );
		$this->assertNull( $this->config( array() )->otel );
	}

	public function test_parse_address_variants(): void {
		$this->assertSame( array( 'host' => '::1', 'port' => 7000, 'tls' => false ), Config::parse_address( '[::1]:7000' ) );
		$this->assertSame( array( 'host' => 'h', 'port' => 6379, 'tls' => true ), Config::parse_address( 'valkeys://h' ) );
		$this->assertSame( array( 'host' => 'h', 'port' => 1, 'tls' => false ), Config::parse_address( 'tcp://h:1/0' ) );
	}

	public function test_tls_ca_file(): void {
		$ca = (string) tempnam( sys_get_temp_dir(), 'vkoc-ca' );
		file_put_contents( $ca, "-----BEGIN CERTIFICATE-----\n" );
		try {
			$c = $this->config(
				array(
					'WP_VALKEY_SERVERS'     => 'tls://valkey:6379',
					'WP_VALKEY_TLS_CA_FILE' => " $ca ",
				)
			);
			$this->assertSame( $ca, $c->tls_ca_file );
			$this->assertTrue( $c->tls_verify );
			$redis = $this->config(
				array(
					'WP_VALKEY_TLS'        => true,
					'WP_REDIS_SSL_CONTEXT' => array( 'cafile' => $ca ),
				)
			);
			$this->assertSame( $ca, $redis->tls_ca_file );
		} finally {
			unlink( $ca );
		}
		$this->assertNull( $this->config( array() )->tls_ca_file );
	}

	/** @return array<string,array{array<string,mixed>,string}> */
	public static function invalid_tls_ca(): array {
		return array(
			'without TLS'  => array( array( 'WP_VALKEY_TLS_CA_FILE' => __FILE__ ), 'TLS is off' ),
			'missing file' => array(
				array(
					'WP_VALKEY_TLS'         => true,
					'WP_VALKEY_TLS_CA_FILE' => '/nonexistent/ca.pem',
				),
				'not a readable file',
			),
		);
	}

	/** @param array<string,mixed> $values Constants. */
	#[DataProvider( 'invalid_tls_ca' )]
	public function test_invalid_tls_ca_file( array $values, string $message ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );
		$this->config( $values );
	}

	public function test_cache_key_salt_prefixes_the_table_prefix(): void {
		$this->assertSame( 'site-a:wp', $this->config( array( 'WP_CACHE_KEY_SALT' => ' site-a: ' ) )->prefix );
		$this->assertSame( 'wp', $this->config( array( 'WP_CACHE_KEY_SALT' => array( 'not', 'scalar' ) ) )->prefix );
		$explicit = $this->config(
			array(
				'WP_CACHE_KEY_SALT' => 'site-a:',
				'WP_VALKEY_PREFIX'  => 'shop',
			)
		);
		$this->assertSame( 'shop', $explicit->prefix );
	}
}

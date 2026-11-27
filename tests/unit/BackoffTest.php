<?php
/**
 * Shared backoff marker after connection failures.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Valkey\ObjectCache\Bootstrap;
use Valkey\ObjectCache\Config;

final class BackoffTest extends TestCase {

	/**
	 * Config with a unique prefix so each test has its own marker file.
	 *
	 * @param array<string,mixed> $values Settings.
	 */
	private function config( array $values = array() ): Config {
		$values += array( 'WP_VALKEY_PREFIX' => 'test' . bin2hex( random_bytes( 4 ) ) );
		return Config::from_environment( static fn( string $n ): mixed => $values[ $n ] ?? null, 'wp' );
	}

	public function test_no_marker_means_normal_request(): void {
		$this->assertSame( '', Bootstrap::backoff( $this->config() ) );
	}

	public function test_fresh_marker_probes_or_skips(): void {
		$c = $this->config( array( 'WP_VALKEY_BACKOFF_PROBE' => 1 ) );
		touch( $c->backoff_file() );
		$this->assertSame( 'probe', Bootstrap::backoff( $c ) ); // 1 in 1 probes.
		$c2 = $this->config( array( 'WP_VALKEY_BACKOFF_PROBE' => 1000000 ) );
		touch( $c2->backoff_file() );
		$this->assertSame( 'skip', Bootstrap::backoff( $c2 ) );
		unlink( $c->backoff_file() );
		unlink( $c2->backoff_file() );
	}

	public function test_expired_marker_is_ignored(): void {
		$c = $this->config( array( 'WP_VALKEY_BACKOFF_SECONDS' => 5 ) );
		touch( $c->backoff_file(), time() - 6 );
		$this->assertSame( '', Bootstrap::backoff( $c ) );
		unlink( $c->backoff_file() );
	}

	public function test_disabled(): void {
		$c = $this->config( array( 'WP_VALKEY_BACKOFF_SECONDS' => 0 ) );
		touch( $c->backoff_file() );
		$this->assertSame( '', Bootstrap::backoff( $c ) );
		unlink( $c->backoff_file() );
	}

	public function test_marker_is_per_configuration(): void {
		$this->assertNotSame( $this->config()->backoff_file(), $this->config()->backoff_file() );
	}
}

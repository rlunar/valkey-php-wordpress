<?php
/**
 * Drop-in ownership survives a repository move; other drop-ins stay foreign.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Valkey\ObjectCache\DropIn;

final class DropInTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/vkoc-dropin-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->dir . '/*' ) ?: array() );
		rmdir( $this->dir );
	}

	private function write( string $name, string $uri, string $version ): string {
		$file = $this->dir . '/' . $name;
		file_put_contents( $file, "<?php\n/**\n * Plugin Name: Test Drop-In\n * Plugin URI:  {$uri}\n * Version:     {$version}\n */\n" );
		return $file;
	}

	private function dropin( string $installed_uri, string $installed_version = '0.1.0' ): DropIn {
		$source = $this->write( 'source.php', 'https://github.com/rlunar/valkey-php-wordpress', '0.1.0' );
		$target = $this->write( 'object-cache.php', $installed_uri, $installed_version );
		return new DropIn( $source, $target );
	}

	/** @return array<string,array{string}> */
	public static function own_uris(): array {
		return array(
			'current home' => array( 'https://github.com/rlunar/valkey-php-wordpress' ),
			'valkey-io'    => array( 'https://github.com/valkey-io/valkey-wordpress' ),
		);
	}

	#[DataProvider( 'own_uris' )]
	public function test_own_drop_in_is_valid( string $uri ): void {
		$this->assertSame( DropIn::STATUS_VALID, $this->dropin( $uri )->status() );
	}

	#[DataProvider( 'own_uris' )]
	public function test_own_older_drop_in_is_outdated( string $uri ): void {
		$this->assertSame( DropIn::STATUS_OUTDATED, $this->dropin( $uri, '0.0.9' )->status() );
	}

	public function test_other_drop_in_is_foreign(): void {
		$this->assertSame( DropIn::STATUS_FOREIGN, $this->dropin( 'https://wordpress.org/plugins/redis-cache/' )->status() );
	}

	public function test_missing_drop_in(): void {
		$source = $this->write( 'source.php', 'https://github.com/rlunar/valkey-php-wordpress', '0.1.0' );
		$this->assertSame( DropIn::STATUS_MISSING, ( new DropIn( $source, $this->dir . '/none.php' ) )->status() );
	}

	public function test_shipped_drop_in_uri_is_recognised(): void {
		$root   = dirname( __DIR__, 2 );
		$dropin = new DropIn( $root . '/drop-in/object-cache.php', $root . '/drop-in/object-cache.php' );
		$this->assertSame( DropIn::STATUS_VALID, $dropin->status() );
	}

	public function test_deactivation_removes_own_drop_in(): void {
		$dropin = $this->dropin( 'https://github.com/rlunar/valkey-php-wordpress', '0.0.9' );
		$this->assertTrue( DropIn::on_deactivate( false, $dropin ) );
		$this->assertSame( DropIn::STATUS_MISSING, $dropin->status() );
	}

	public function test_deactivation_keeps_foreign_drop_in(): void {
		$dropin = $this->dropin( 'https://wordpress.org/plugins/redis-cache/' );
		$this->assertFalse( DropIn::on_deactivate( true, $dropin ) );
		$this->assertSame( DropIn::STATUS_FOREIGN, $dropin->status() );
	}

	public function test_deactivation_without_drop_in_is_a_no_op(): void {
		$source = $this->write( 'source.php', 'https://github.com/rlunar/valkey-php-wordpress', '0.1.0' );
		$this->assertFalse( DropIn::on_deactivate( false, new DropIn( $source, $this->dir . '/none.php' ) ) );
	}
}

<?php
/**
 * Plugin header and version stay consistent.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PluginHeaderTest extends TestCase {

	/** @return array<string,string> */
	private function header(): array {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/valkey-object-cache.php' );
		preg_match_all( '/^\s*\*\s*([A-Za-z ]+):\s*(.+)$/m', $source, $m, PREG_SET_ORDER );
		$fields = array();
		foreach ( $m as $row ) {
			$fields[ trim( $row[1] ) ] = trim( $row[2] );
		}
		return $fields;
	}

	public function test_required_header_fields(): void {
		$h = $this->header();
		$this->assertSame( 'Valkey Object Cache', $h['Plugin Name'] );
		$this->assertSame( '8.2', $h['Requires PHP'] );
		$this->assertSame( '6.1', $h['Requires at least'] );
		$this->assertSame( 'GPL-2.0-or-later', $h['License'] );
		$this->assertSame( 'valkey-object-cache', $h['Text Domain'] );
	}

	public function test_version_constant_matches_header(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/valkey-object-cache.php' );
		$this->assertMatchesRegularExpression(
			"/define\\( 'VALKEY_OBJECT_CACHE_VERSION', '" . preg_quote( $this->header()['Version'], '/' ) . "' \\);/",
			$source
		);
	}
}

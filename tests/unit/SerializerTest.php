<?php
/**
 * Type-preserving encoding and Redis Object Cache compatibility.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Valkey\ObjectCache\Serializer;

final class SerializerTest extends TestCase {

	/**
	 * Values that must round-trip with the same type.
	 *
	 * @return array<string,array{0:mixed}>
	 */
	public static function values(): array {
		$object      = new \stdClass();
		$object->a   = 1;
		return array(
			'int'          => array( 42 ),
			'negative int' => array( -7 ),
			'zero'         => array( 0 ),
			'numeric str'  => array( '42' ),
			'empty str'    => array( '' ),
			'false'        => array( false ),
			'true'         => array( true ),
			'null'         => array( null ),
			'float'        => array( 1.5 ),
			'array'        => array( array( 'a' => array( 1, 2 ) ) ),
			'object'       => array( $object ),
			'binary'       => array( "\0P not a marker" ),
		);
	}

	/**
	 * Round trip.
	 *
	 * @param mixed $value Value.
	 */
	#[DataProvider( 'values' )]
	public function test_round_trip_preserves_type( mixed $value ): void {
		$s              = new Serializer();
		[ $ok, $copy ]  = $s->decode( $s->encode( $value ) );
		$this->assertTrue( $ok );
		$this->assertEquals( $value, $copy );
		$this->assertSame( get_debug_type( $value ), get_debug_type( $copy ) );
	}

	public function test_integers_are_stored_raw_for_incrby(): void {
		$this->assertSame( '42', ( new Serializer() )->encode( 42 ) );
	}

	public function test_reads_redis_object_cache_values(): void {
		$s = new Serializer();
		$this->assertSame( array( true, 5 ), $s->decode( '5' ) );
		$this->assertSame( array( true, 'plain text' ), $s->decode( 'plain text' ) );
		$this->assertSame( array( true, array( 1 ) ), $s->decode( serialize( array( 1 ) ) ) );
		$this->assertSame( array( true, false ), $s->decode( 'b:0;' ) );
	}

	public function test_corrupt_data_is_a_miss(): void {
		$this->assertFalse( ( new Serializer() )->decode( "\0Pa:1:{" )[0] );
	}
}

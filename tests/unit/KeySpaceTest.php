<?php
/**
 * Key layout.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Valkey\ObjectCache\KeySpace;

final class KeySpaceTest extends TestCase {

	public function test_blog_scope_and_global_groups(): void {
		$k = new KeySpace( 'wp', 1 );
		$k->add_global_groups( array( 'users' ) );
		$this->assertSame( 'wp:1:posts:42', $k->key( 42, 'posts' ) );
		$this->assertSame( 'wp:g:users:42', $k->key( 42, 'users' ) );
		$k->switch_to_blog( 7 );
		$this->assertSame( 'wp:7:posts:42', $k->key( 42, 'posts' ) );
		$this->assertSame( 'wp:g:users:42', $k->key( 42, 'users' ) );
	}

	public function test_groups_with_colons_never_collide(): void {
		$k = new KeySpace( 'wp' );
		$this->assertNotSame( $k->key( 'b:c', 'a' ), $k->key( 'c', 'a:b' ) );
		$this->assertSame( 'wp:1:a%3Ab:c', $k->key( 'c', 'a:b' ) );
		$this->assertSame( 'wp:1:100%25:x', $k->key( 'x', '100%' ) );
	}

	public function test_patterns_escape_glob_characters(): void {
		$k = new KeySpace( 'shop*' );
		$this->assertSame( 'shop\*:1:posts:*', $k->group_pattern( 'posts' ) );
		$this->assertSame( 'shop\*:*:posts:*', $k->group_pattern( 'posts', true ) );
		$this->assertSame( 'shop\*:*', $k->prefix_pattern() );
	}

	public function test_generational_and_lock_keys(): void {
		$k = new KeySpace( 'wp' );
		$this->assertSame( 'wp:1:posts:2.5:42', $k->generational_key( 42, 'posts', '2.5' ) );
		$this->assertSame( 'wp:gens', $k->generations_key() );
		$this->assertSame( 'wp:lock:import', $k->lock_key( 'import' ) );
		$this->assertStringStartsWith( $k->group_prefix( 'posts' ), $k->generational_key( 1, 'posts', '0.0' ) );
	}

	public function test_in_group_any_blog(): void {
		$k = new KeySpace( 'a:b' );
		$k->add_global_groups( array( 'users' ) );
		$this->assertTrue( $k->in_group_any_blog( 'a:b:3:posts:1', 'posts' ) );
		$this->assertFalse( $k->in_group_any_blog( 'a:b:3:postsx:1', 'posts' ) );
		$this->assertFalse( $k->in_group_any_blog( 'a:b:g:users:1', 'users' ) );
	}
}

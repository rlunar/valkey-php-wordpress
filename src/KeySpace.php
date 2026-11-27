<?php
/**
 * Key layout: {prefix}:{scope}:{group}:{key}
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Builds Valkey keys for WordPress cache entries.
 *
 * - scope is "g" for global groups and the blog ID otherwise ("1" on single sites).
 * - The group is percent-encoded for "%" and ":", so different (group, key) pairs never
 *   produce the same Valkey key. The key itself is the last segment and is used as is.
 * - No hash tags: keys spread over all slots; GLIDE splits multi-key commands per slot.
 */
final class KeySpace {

	/**
	 * Groups shared by all sites of a network.
	 *
	 * @var array<string,true>
	 */
	private array $global_groups = array();

	/**
	 * Constructor.
	 *
	 * @param string $prefix  Key prefix.
	 * @param int    $blog_id Current blog.
	 */
	public function __construct( private readonly string $prefix, private int $blog_id = 1 ) {}

	/**
	 * Mark groups as global.
	 *
	 * @param list<string> $groups Groups.
	 */
	public function add_global_groups( array $groups ): void {
		foreach ( $groups as $group ) {
			$this->global_groups[ (string) $group ] = true;
		}
	}

	/**
	 * Whether a group is global.
	 *
	 * @param string $group Group.
	 */
	public function is_global( string $group ): bool {
		return isset( $this->global_groups[ $group ] );
	}

	/**
	 * Global groups, in insertion order.
	 *
	 * @return list<string>
	 */
	public function global_groups(): array {
		return array_keys( $this->global_groups );
	}

	/**
	 * Switch the scope of non-global groups.
	 *
	 * @param int $blog_id Blog ID.
	 */
	public function switch_to_blog( int $blog_id ): void {
		$this->blog_id = $blog_id;
	}

	/**
	 * Current blog.
	 */
	public function blog_id(): int {
		return $this->blog_id;
	}

	/**
	 * Valkey key for a cache entry.
	 *
	 * @param int|string $key   Cache key.
	 * @param string     $group Group (already defaulted to "default").
	 */
	public function key( int|string $key, string $group ): string {
		return $this->group_prefix( $group ) . $key;
	}

	/**
	 * Valkey key with a generation segment (generation flush mode):
	 * {prefix}:{scope}:{group}:{site generation}.{group generation}:{key}
	 *
	 * @param int|string $key        Cache key.
	 * @param string     $group      Group.
	 * @param string     $generation e.g. "0.3".
	 */
	public function generational_key( int|string $key, string $group, string $generation ): string {
		return $this->group_prefix( $group ) . $generation . ':' . $key;
	}

	/**
	 * Hash holding the generation counters (field "_all" for flush(), encoded group names for flush_group()).
	 */
	public function generations_key(): string {
		return $this->prefix . ':gens';
	}

	/**
	 * Lock key: outside groups and generations, so flushes never release a lock.
	 *
	 * @param string $name Lock name.
	 */
	public function lock_key( string $name ): string {
		return $this->prefix . ':lock:' . $name;
	}

	/**
	 * Prefix shared by every key of a group in the current scope, ending with ":".
	 *
	 * @param string $group Group.
	 */
	public function group_prefix( string $group ): string {
		$scope = $this->is_global( $group ) ? 'g' : (string) $this->blog_id;
		return $this->prefix . ':' . $scope . ':' . self::encode( $group ) . ':';
	}

	/**
	 * Whether a key belongs to a non-global group in any blog scope (runtime flush of a group).
	 *
	 * @param string $id    Valkey key.
	 * @param string $group Group.
	 */
	public function in_group_any_blog( string $id, string $group ): bool {
		if ( $this->is_global( $group ) || ! str_starts_with( $id, $this->prefix . ':' ) ) {
			return false;
		}
		$parts = explode( ':', substr( $id, strlen( $this->prefix ) + 1 ), 3 );
		return 3 === count( $parts ) && ctype_digit( $parts[0] ) && self::encode( $group ) === $parts[1];
	}

	/**
	 * SCAN pattern for every key of a group: current scope, or all blogs for non-global groups.
	 *
	 * @param string $group     Group.
	 * @param bool   $all_blogs Match every blog (multisite flush of a non-global group).
	 */
	public function group_pattern( string $group, bool $all_blogs = false ): string {
		$scope = $this->is_global( $group ) ? 'g' : ( $all_blogs ? '*' : (string) $this->blog_id );
		return self::glob_escape( $this->prefix ) . ':' . $scope . ':' . self::glob_escape( self::encode( $group ) ) . ':*';
	}

	/**
	 * SCAN pattern for every key under the prefix.
	 */
	public function prefix_pattern(): string {
		return self::glob_escape( $this->prefix ) . ':*';
	}

	/**
	 * Percent-encode the characters that would make segments ambiguous.
	 *
	 * @param string $segment Segment.
	 */
	public static function encode( string $segment ): string {
		return strtr(
			$segment,
			array(
				'%' => '%25',
				':' => '%3A',
			)
		);
	}

	/**
	 * Escape glob metacharacters for SCAN MATCH.
	 *
	 * @param string $value Literal.
	 */
	public static function glob_escape( string $value ): string {
		return (string) preg_replace( '/([\\\\*?\[\]])/', '\\\\$1', $value );
	}
}

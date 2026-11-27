<?php
/**
 * Value encoding. GLIDE stores strings only, so the plugin serializes.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Type-preserving encoding:
 *
 * - int            -> decimal string, so INCRBY/DECRBY work on it atomically.
 * - everything else -> "\0P" + serialize(), or "\0I" + igbinary_serialize().
 *
 * Decoding also understands values written by Redis Object Cache (no marker): integers,
 * PHP-serialized strings and plain strings. Its key layout differs ({salt}{blog prefix}:group:key),
 * so after a migration the cache starts cold except where the layouts coincide (multisite
 * non-global groups); decoding old values keeps those hits correct instead of corrupt.
 */
final class Serializer {

	private const MARK_PHP      = "\0P";
	private const MARK_IGBINARY = "\0I";

	/**
	 * Use igbinary for new values.
	 *
	 * @var bool
	 */
	private bool $igbinary;

	/**
	 * Constructor.
	 *
	 * @param string $format php or igbinary (falls back to php when the extension is missing).
	 */
	public function __construct( string $format = 'php' ) {
		$this->igbinary = 'igbinary' === $format && function_exists( 'igbinary_serialize' );
	}

	/**
	 * Encode a value for storage.
	 *
	 * @param mixed $value Value.
	 */
	public function encode( mixed $value ): string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( $this->igbinary ) {
			return self::MARK_IGBINARY . (string) igbinary_serialize( $value );
		}
		return self::MARK_PHP . serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- cache values are arbitrary PHP values, like core's cache.
	}

	/**
	 * Decode a stored value. Returns [found, value]; found is false for undecodable data,
	 * which callers treat as a cache miss.
	 *
	 * @param string $stored Stored string.
	 * @return array{0:bool,1:mixed}
	 */
	public function decode( string $stored ): array {
		if ( str_starts_with( $stored, self::MARK_PHP ) ) {
			return self::unserialize_checked( substr( $stored, 2 ) );
		}
		if ( str_starts_with( $stored, self::MARK_IGBINARY ) ) {
			if ( ! function_exists( 'igbinary_unserialize' ) ) {
				return array( false, null );
			}
			$data  = substr( $stored, 2 );
			$value = @igbinary_unserialize( $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- corrupt data is a miss.
			return array( false !== $value || igbinary_serialize( false ) === $data, $value );
		}
		if ( preg_match( '/^-?(0|[1-9][0-9]*)$/', $stored ) && (string) (int) $stored === $stored ) {
			return array( true, (int) $stored );
		}
		// Legacy (Redis Object Cache) values: PHP-serialized or raw strings.
		if ( 1 === preg_match( '/^(?:[aOsCE]:\d+:|[idb]:[^;]*;$|N;$)/', $stored ) ) {
			return self::unserialize_checked( $stored );
		}
		return array( true, $stored );
	}

	/**
	 * Unserialize, distinguishing a stored false from a failure.
	 *
	 * @param string $data Serialized data.
	 * @return array{0:bool,1:mixed}
	 */
	private static function unserialize_checked( string $data ): array {
		if ( 'b:0;' === $data ) {
			return array( true, false );
		}
		$value = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- same trust model as core's object cache; corrupt data is a miss.
		return array( false !== $value, $value );
	}
}

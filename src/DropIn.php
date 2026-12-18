<?php
/**
 * Installs and removes wp-content/object-cache.php.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Drop-in lifecycle. Never overwrites another plugin's drop-in unless forced, and never
 * flushes Valkey on enable/disable (other sites or apps may share the database).
 */
final class DropIn {

	public const STATUS_MISSING  = 'missing';
	public const STATUS_VALID    = 'valid';
	public const STATUS_OUTDATED = 'outdated';
	public const STATUS_FOREIGN  = 'foreign';

	/**
	 * Plugin URI headers that mark a drop-in as ours: the current home, and the planned
	 * valkey-io home, so moving the repository never turns installed drop-ins "foreign".
	 * Keep every URI ever shipped in the drop-in header in this list.
	 */
	private const PLUGIN_URIS = array(
		'https://github.com/rlunar/valkey-php-wordpress',
		'https://github.com/valkey-io/valkey-wordpress',
	);

	/**
	 * Constructor.
	 *
	 * @param string $source Bundled drop-in.
	 * @param string $target wp-content/object-cache.php.
	 */
	public function __construct( private readonly string $source, private readonly string $target ) {}

	/**
	 * Default paths.
	 */
	public static function create(): self {
		return new self( dirname( __DIR__ ) . '/drop-in/object-cache.php', WP_CONTENT_DIR . '/object-cache.php' );
	}

	/**
	 * State of wp-content/object-cache.php.
	 */
	public function status(): string {
		if ( ! is_file( $this->target ) ) {
			return self::STATUS_MISSING;
		}
		$installed = self::headers( $this->target );
		if ( ! in_array( $installed['uri'] ?? '', self::PLUGIN_URIS, true ) ) {
			return self::STATUS_FOREIGN;
		}
		return ( $installed['version'] ?? '' ) === ( self::headers( $this->source )['version'] ?? '' ) ? self::STATUS_VALID : self::STATUS_OUTDATED;
	}

	/**
	 * Name of the installed drop-in, for messages.
	 */
	public function installed_name(): string {
		return is_file( $this->target ) ? ( self::headers( $this->target )['name'] ?? 'unknown' ) : '';
	}

	/**
	 * Copy the bundled drop-in.
	 *
	 * @param bool $force Replace another plugin's drop-in.
	 * @throws \RuntimeException When the file cannot be written or another drop-in is present.
	 */
	public function install( bool $force = false ): void {
		if ( self::STATUS_FOREIGN === $this->status() && ! $force ) {
			throw new \RuntimeException( sprintf( 'wp-content/object-cache.php belongs to "%s". Disable that plugin first, or use --force.', $this->installed_name() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( ! wp_is_file_mod_allowed( 'valkey_object_cache_dropin' ) ) {
			throw new \RuntimeException( 'DISALLOW_FILE_MODS is set: copy drop-in/object-cache.php to wp-content/object-cache.php at deploy time instead.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		$tmp = $this->target . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( ! @copy( $this->source, $tmp ) || ! @rename( $tmp, $this->target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace; error reported below.
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			throw new \RuntimeException( 'Could not write ' . $this->target . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			opcache_invalidate( $this->target, true );
		}
	}

	/**
	 * Remove the drop-in if it is ours.
	 *
	 * @throws \RuntimeException When the drop-in belongs to another plugin or cannot be removed.
	 */
	public function remove(): void {
		$status = $this->status();
		if ( self::STATUS_MISSING === $status ) {
			return;
		}
		if ( self::STATUS_FOREIGN === $status ) {
			throw new \RuntimeException( sprintf( 'wp-content/object-cache.php belongs to "%s"; not removing it.', $this->installed_name() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
		if ( ! @unlink( $this->target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- error reported below.
			throw new \RuntimeException( 'Could not remove ' . $this->target . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text; escaped where displayed (Admin::notices uses esc_html).
		}
	}

	/**
	 * Deactivation (and uninstall): remove our drop-in, so a deactivated plugin no longer serves the
	 * cache. On multisite the drop-in serves every site, so only a network-wide deactivation removes it.
	 * Never flushes Valkey; leaves another plugin's drop-in and deploy-managed files (DISALLOW_FILE_MODS) alone.
	 *
	 * @param bool  $network_wide Deactivated for the whole network (multisite).
	 * @param ?self $dropin       Drop-in to act on (default: wp-content/object-cache.php).
	 * @return bool Whether the drop-in was removed.
	 */
	public static function on_deactivate( bool $network_wide = false, ?self $dropin = null ): bool {
		if ( ( function_exists( 'is_multisite' ) && is_multisite() && ! $network_wide )
			|| ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'valkey_object_cache_dropin' ) ) ) {
			return false;
		}
		$dropin ??= self::create();
		if ( ! in_array( $dropin->status(), array( self::STATUS_VALID, self::STATUS_OUTDATED ), true ) ) {
			return false;
		}
		try {
			$dropin->remove();
		} catch ( \RuntimeException $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- no screen to report to during deactivation.
			error_log( 'Valkey Object Cache: ' . $e->getMessage() );
			return false;
		}
		return true;
	}

	/**
	 * Read the header block of a drop-in.
	 *
	 * @param string $file File.
	 * @return array{name?:string,uri?:string,version?:string}
	 */
	private static function headers( string $file ): array {
		$head = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$map  = array(
			'name'    => 'Plugin Name',
			'uri'     => 'Plugin URI',
			'version' => 'Version',
		);
		$out  = array();
		foreach ( $map as $key => $label ) {
			if ( preg_match( '/^[\s\*#@]*' . preg_quote( $label, '/' ) . ':(.*)$/mi', $head, $m ) ) {
				$out[ $key ] = trim( $m[1] );
			}
		}
		return $out;
	}
}

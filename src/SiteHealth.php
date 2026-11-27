<?php
/**
 * Site Health integration.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Adds Valkey to core's object cache suggestions, a status test and a debug info section.
 */
final class SiteHealth {

	/**
	 * Register filters.
	 */
	public static function register(): void {
		// Core's suggestion lists only APCu, Redis, Relay, Memcache(d) (class-wp-site-health.php).
		add_filter(
			'site_status_available_object_cache_services',
			static function ( $services ) {
				$services   = (array) $services;
				$services[] = 'Valkey (GLIDE)';
				return $services;
			}
		);
		add_filter(
			'site_status_tests',
			static function ( $tests ) {
				$tests['direct']['valkey_object_cache'] = array(
					'label' => __( 'Valkey object cache', 'valkey-object-cache' ),
					'test'  => array( self::class, 'test' ),
				);
				return $tests;
			}
		);
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * The Site Health test.
	 *
	 * @return array<string,mixed>
	 */
	public static function test(): array {
		$cache    = self::cache();
		$dropin   = DropIn::create()->status();
		$findings = DropIn::STATUS_VALID === $dropin || null !== $cache
			? Health::findings( $cache, $cache?->nodes() )
			: array(
				array(
					'status'  => Health::RECOMMENDED,
					'message' => sprintf( 'Drop-in status: %s. Run `wp valkey enable` or use Tools > Valkey Object Cache.', $dropin ),
				),
			);
		$status   = Health::worst( $findings );
		$labels   = array(
			Health::GOOD        => __( 'Valkey object cache is working', 'valkey-object-cache' ),
			Health::RECOMMENDED => __( 'Valkey object cache needs attention', 'valkey-object-cache' ),
			Health::CRITICAL    => __( 'Valkey object cache has a problem', 'valkey-object-cache' ),
		);
		$html     = '';
		foreach ( $findings as $finding ) {
			$html .= '<p>' . esc_html( $finding['message'] ) . '</p>';
		}
		return array(
			'label'       => $labels[ $status ],
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Performance', 'valkey-object-cache' ),
				'color' => Health::CRITICAL === $status ? 'red' : 'blue',
			),
			'description' => $html,
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( Admin::url() ), esc_html__( 'Open Valkey Object Cache', 'valkey-object-cache' ) ),
			'test'        => 'valkey_object_cache',
		);
	}

	/**
	 * Site Health > Info section (copied into support requests; no secrets).
	 *
	 * @param array<string,mixed> $info Sections.
	 * @return array<string,mixed>
	 */
	public static function debug_information( $info ) {
		$cache  = self::cache();
		$fields = array(
			'drop_in' => array(
				'label' => 'Drop-in',
				'value' => DropIn::create()->status(),
			),
			'glide'   => array(
				'label' => 'Valkey GLIDE PHP',
				'value' => (string) phpversion( 'valkey_glide' ),
			),
		);
		if ( null !== $cache ) {
			foreach ( $cache->info() as $key => $value ) {
				if ( in_array( $key, array( 'config', 'hits', 'misses', 'calls', 'time_ms' ), true ) ) {
					continue;
				}
				$fields[ $key ] = array(
					'private' => in_array( $key, array( 'server', 'error' ), true ),
					'label'   => $key,
					'value'   => is_scalar( $value ) || null === $value ? (string) var_export( $value, true ) : (string) wp_json_encode( $value ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- debug output.
				);
			}
			// Private fields stay on the screen but are left out of "Copy site info to clipboard".
			$private = array( 'servers', 'username', 'password', 'iam', 'otel' );
			foreach ( (array) $cache->config()?->redacted() as $key => $value ) {
				$fields[ 'config_' . $key ] = array(
					'label'   => 'config.' . $key,
					'value'   => (string) wp_json_encode( $value ),
					'private' => in_array( $key, $private, true ),
				);
			}
		}
		$info['valkey-object-cache'] = array(
			'label'  => 'Valkey Object Cache',
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The active cache, if it is ours.
	 */
	private static function cache(): ?ObjectCache {
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		return $cache instanceof ObjectCache ? $cache : null;
	}
}

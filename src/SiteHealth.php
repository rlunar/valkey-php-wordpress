<?php
/**
 * Site Health integration.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache;

/**
 * Adds Valkey to core's object cache suggestions and a status test.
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
	}

	/**
	 * The test result.
	 *
	 * @return array<string,mixed>
	 */
	public static function test(): array {
		$dropin = DropIn::create()->status();
		$cache  = $GLOBALS['wp_object_cache'] ?? null;
		$result = array(
			'label'       => __( 'Valkey object cache is working', 'valkey-object-cache' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'valkey-object-cache' ),
				'color' => 'blue',
			),
			'description' => '',
			'test'        => 'valkey_object_cache',
		);

		if ( DropIn::STATUS_VALID !== $dropin || ! $cache instanceof ObjectCache ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Valkey object cache is not active', 'valkey-object-cache' );
			$result['description'] = '<p>' . esc_html(
				sprintf(
					/* translators: %s: drop-in status */
					__( 'Drop-in status: %s. Run `wp valkey enable`.', 'valkey-object-cache' ),
					$dropin
				)
			) . '</p>';
			return $result;
		}

		$info = $cache->info();
		if ( null !== $info['error'] ) {
			$result['status']      = 'critical';
			$result['label']       = __( 'Valkey object cache is not connected', 'valkey-object-cache' );
			$result['description'] = '<p>' . esc_html( (string) $info['error'] ) . '</p>';
			return $result;
		}

		$result['description'] = '<p>' . esc_html(
			sprintf(
				/* translators: 1: server name, 2: version, 3: mode, 4: GLIDE version */
				__( 'Connected to %1$s %2$s (%3$s) with Valkey GLIDE PHP %4$s.', 'valkey-object-cache' ),
				(string) ( $info['server'] ?? 'unknown' ),
				(string) ( $info['version'] ?? '' ),
				(string) ( $info['mode'] ?? '' ),
				(string) ( $info['glide'] ?? '' )
			)
		) . '</p>';
		if ( array() !== $info['ignored_config'] ) {
			$result['status']       = 'recommended';
			$result['description'] .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: constant names */
					__( 'These settings have no effect with Valkey Object Cache: %s', 'valkey-object-cache' ),
					implode( ', ', (array) $info['ignored_config'] )
				)
			) . '</p>';
		}
		return $result;
	}
}

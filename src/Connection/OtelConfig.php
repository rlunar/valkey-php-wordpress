<?php
/**
 * OpenTelemetry settings in the shape GLIDE reads.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Connection;

/**
 * GLIDE's C extension reads advanced_config['otel'] by calling getTraces(), getMetrics() and
 * getFlushIntervalMs() on an object (valkey_glide_otel.c), and getEndpoint() /
 * getSamplePercentage() on what they return. GLIDE ships PHP classes for this
 * (ValkeyGlide\OpenTelemetry\*), but a phpize/make install does not install them, so the
 * plugin provides objects with the same getters.
 *
 * GLIDE initialises OpenTelemetry once per PHP process; later configurations are ignored.
 */
final class OtelConfig {

	/**
	 * Constructor.
	 *
	 * @param ?OtelSignal $traces            Traces exporter.
	 * @param ?OtelSignal $metrics           Metrics exporter.
	 * @param int         $flush_interval_ms Export interval.
	 */
	public function __construct(
		private readonly ?OtelSignal $traces,
		private readonly ?OtelSignal $metrics,
		private readonly int $flush_interval_ms,
	) {}

	/**
	 * From Config::$otel.
	 *
	 * @param array<string,mixed> $settings traces_endpoint, metrics_endpoint, sample_percentage, flush_interval_ms.
	 */
	public static function from_settings( array $settings ): self {
		$sample = (int) ( $settings['sample_percentage'] ?? 1 );
		return new self(
			isset( $settings['traces_endpoint'] ) ? new OtelSignal( (string) $settings['traces_endpoint'], $sample ) : null,
			isset( $settings['metrics_endpoint'] ) ? new OtelSignal( (string) $settings['metrics_endpoint'], $sample ) : null,
			max( 1, (int) ( $settings['flush_interval_ms'] ?? 5000 ) )
		);
	}

	/**
	 * Traces exporter.
	 */
	public function getTraces(): ?OtelSignal { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by GLIDE.
		return $this->traces;
	}

	/**
	 * Metrics exporter.
	 */
	public function getMetrics(): ?OtelSignal { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by GLIDE.
		return $this->metrics;
	}

	/**
	 * Export interval in milliseconds.
	 */
	public function getFlushIntervalMs(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by GLIDE.
		return $this->flush_interval_ms;
	}
}

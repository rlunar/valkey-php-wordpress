<?php
/**
 * One OpenTelemetry exporter (traces or metrics) in the shape GLIDE reads.
 *
 * @package Valkey\ObjectCache
 */

namespace Valkey\ObjectCache\Connection;

/**
 * Endpoint examples: grpc://collector:4317, http://collector:4318/v1/traces, file:///tmp/glide-spans.json
 */
final class OtelSignal {

	/**
	 * Constructor.
	 *
	 * @param string $endpoint          Exporter endpoint.
	 * @param int    $sample_percentage Share of commands traced (traces only), 0-100.
	 */
	public function __construct( private readonly string $endpoint, private readonly int $sample_percentage = 1 ) {}

	/**
	 * Endpoint.
	 */
	public function getEndpoint(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by GLIDE.
		return $this->endpoint;
	}

	/**
	 * Sample percentage.
	 */
	public function getSamplePercentage(): int { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- name read by GLIDE.
		return $this->sample_percentage;
	}
}

<?php
/**
 * Inventory anomaly and staleness detector.
 *
 * @package StockOps\Inventory
 */

declare(strict_types=1);

namespace StockOps\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates feed freshness, quantity swings, duplicate rows, and missing-row safety flags.
 */
final class AnomalyDetector {

	/**
	 * Check whether a feed timestamp exceeds the supplier freshness limit.
	 *
	 * @param string|null $source_timestamp_utc UTC timestamp from feed or file.
	 * @param int         $freshness_limit_hours Maximum allowed age in hours.
	 * @param int|null    $now_unix              Optional reference timestamp for deterministic tests.
	 */
	public function is_stale( ?string $source_timestamp_utc, int $freshness_limit_hours, ?int $now_unix = null ): bool {
		if ( null === $source_timestamp_utc || '' === trim( $source_timestamp_utc ) ) {
			return false;
		}

		$ts = strtotime( $source_timestamp_utc . ' UTC' );
		if ( false === $ts ) {
			return false;
		}

		$now       = $now_unix ?? time();
		$age_hours = ( $now - $ts ) / 3600;

		return $age_hours > max( 1, $freshness_limit_hours );
	}

	/**
	 * Check whether proposed stock changes exceed the configured swing percentage threshold.
	 *
	 * @param int|null $live_stock      Current WooCommerce stock.
	 * @param int      $proposed_stock  Calculated target stock.
	 * @param int      $swing_pct       Configured threshold percentage (e.g., 50).
	 */
	public function is_large_swing( ?int $live_stock, int $proposed_stock, int $swing_pct ): bool {
		if ( null === $live_stock || $swing_pct <= 0 ) {
			return false;
		}

		$diff = abs( $proposed_stock - $live_stock );
		if ( 0 === $diff ) {
			return false;
		}

		if ( 0 === $live_stock ) {
			// Flag large jumps from 0 (e.g. >= 20 units) if swing threshold is strict.
			return $diff >= 20;
		}

		$pct_change = ( $diff / abs( $live_stock ) ) * 100;
		return $pct_change >= $swing_pct;
	}
}

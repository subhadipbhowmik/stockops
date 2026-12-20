<?php
/**
 * Inventory pool calculator implementing The Deciding Test and multi-warehouse rules.
 *
 * @package StockOps\Inventory
 */

declare(strict_types=1);

namespace StockOps\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * Pure calculation engine for per-pool available stock, Deciding Test conflict detection,
 * and independent-pool aggregation.
 */
final class StockCalculator {

	/**
	 * Calculate available stock for a single independent physical source pool.
	 * Formula: max(0, ConfirmedQty - UncountedLocalSales - SafetyBuffer).
	 *
	 * @param int $confirmed_qty   Reported quantity from the authoritative feed.
	 * @param int $uncounted_sales Net unconfirmed local sales for this pool.
	 * @param int $safety_buffer   Buffer units held back.
	 */
	public function calculate_pool_available( int $confirmed_qty, int $uncounted_sales, int $safety_buffer ): int {
		return max( 0, $confirmed_qty - max( 0, $uncounted_sales ) - max( 0, $safety_buffer ) );
	}

	/**
	 * Evaluate a single authoritative supplier feed row against previous baseline & uncounted sales.
	 * Implements "The Deciding Test":
	 *  - Reported 3, sold 1, same file (3) repeated -> keeps 2 (uncounted_sales deducted).
	 *  - Reported 3, sold 1, next file shows 2 WITHOUT sale confirmation -> hold for review (`unconfirmed_sale`).
	 *  - Confirmed new balance of 2 (uncounted_sales == 0) -> stays at 2.
	 *
	 * @param array<string, mixed> $input Evaluation inputs.
	 * @return array<string, mixed>
	 */
	public function evaluate_deciding_test( array $input ): array {
		$reported_qty       = max( 0, (int) ( $input['reported_qty'] ?? 0 ) );
		$uncounted_sales    = max( 0, (int) ( $input['uncounted_sales'] ?? 0 ) );
		$safety_buffer      = max( 0, (int) ( $input['safety_buffer'] ?? 0 ) );
		$current_hash       = (string) ( $input['file_hash'] ?? '' );
		$prev_qty           = isset( $input['prev_reported_qty'] ) ? (int) $input['prev_reported_qty'] : null;
		$prev_hash          = (string) ( $input['prev_file_hash'] ?? '' );
		$sale_confirmed     = ! empty( $input['sale_confirmed'] );

		$flags              = array();
		$requires_confirm   = false;
		$if_counted_qty     = $this->calculate_pool_available( $reported_qty, 0, $safety_buffer );
		$if_uncounted_qty   = $this->calculate_pool_available( $reported_qty, $uncounted_sales, $safety_buffer );
		$same_file_repeated = ( '' !== $current_hash && $current_hash === $prev_hash );

		if ( $same_file_repeated ) {
			$flags[] = 'old_file_repeated';
		}

		if ( $sale_confirmed || 0 === $uncounted_sales ) {
			$available = $if_counted_qty;
			$reason    = sprintf(
				/* translators: 1: reported qty, 2: safety buffer, 3: resulting available qty */
				__( 'Confirmed supplier qty %1$d − Buffer %2$d = %3$d.', 'stockops' ),
				$reported_qty,
				$safety_buffer,
				$available
			);
		} elseif ( $same_file_repeated || ( null !== $prev_qty && $reported_qty >= $prev_qty ) ) {
			// Same old file or unchanged/higher qty: supplier has NOT counted our local sale(s).
			$available = $if_uncounted_qty;
			$reason    = sprintf(
				/* translators: 1: reported qty, 2: uncounted sales, 3: buffer, 4: available */
				__( 'Reported %1$d − Uncounted Sales %2$d − Buffer %3$d = %4$d (supplier has not confirmed local sale).', 'stockops' ),
				$reported_qty,
				$uncounted_sales,
				$safety_buffer,
				$available
			);
		} else {
			// Lower reported qty (e.g. 3 -> 2) without proof that supplier counted our sale:
			// Must hold for review; never restore sold copy and never blindly subtract twice.
			$flags[]          = 'unconfirmed_sale';
			$requires_confirm = true;
			$available        = $if_uncounted_qty;
			$reason           = sprintf(
				/* translators: 1: previous qty, 2: new reported qty, 3: uncounted sales, 4: keep qty, 5: double-deducted qty */
				__( 'Hold for review: previous qty %1$d dropped to %2$d while %3$d local sale(s) remain unconfirmed. Confirm if supplier counted sale (%4$d) or not yet counted (%5$d).', 'stockops' ),
				$prev_qty ?? $reported_qty,
				$reported_qty,
				$uncounted_sales,
				$if_counted_qty,
				$if_uncounted_qty
			);
		}

		return array(
			'available'               => $available,
			'if_sale_counted'         => $if_counted_qty,
			'if_sale_uncounted'       => $if_uncounted_qty,
			'requires_confirmation'   => $requires_confirm,
			'flags'                   => array_values( array_unique( $flags ) ),
			'reason'                  => $reason,
		);
	}

	/**
	 * Aggregate available stock across multiple physical source pools.
	 * Uses ONLY the single authoritative feed per pool and sums independent pools only.
	 *
	 * @param array<int, array<string, mixed>> $pool_entries Each item: pool_id, pool_name, supplier_id, authoritative_supplier_id, available.
	 * @return array{total: int, pools_used: array<int, array<string, mixed>>, ignored_non_authoritative: int[], has_pool_discrepancy: bool}
	 */
	public function aggregate_pools( array $pool_entries ): array {
		$by_pool = array();

		foreach ( $pool_entries as $entry ) {
			$pool_id = (int) ( $entry['pool_id'] ?? 0 );
			if ( $pool_id <= 0 ) {
				continue;
			}
			$by_pool[ $pool_id ][] = $entry;
		}

		$total          = 0;
		$pools_used     = array();
		$ignored        = array();
		$discrepancy    = false;

		foreach ( $by_pool as $pool_id => $entries ) {
			$chosen      = null;
			$auth_id     = (int) ( $entries[0]['authoritative_supplier_id'] ?? 0 );
			$avail_values = array();

			foreach ( $entries as $entry ) {
				$supp_id        = (int) ( $entry['supplier_id'] ?? 0 );
				$avail_values[] = (int) ( $entry['available'] ?? 0 );

				if ( $auth_id > 0 && $supp_id === $auth_id ) {
					$chosen = $entry;
				}
			}

			// Fallback to first entry if pool had no explicit authority set yet.
			if ( null === $chosen ) {
				$chosen = $entries[0];
			}

			$chosen_supp_id = (int) ( $chosen['supplier_id'] ?? 0 );
			foreach ( $entries as $entry ) {
				$supp_id = (int) ( $entry['supplier_id'] ?? 0 );
				if ( $supp_id !== $chosen_supp_id ) {
					$ignored[] = $supp_id;
				}
			}

			if ( count( array_unique( $avail_values ) ) > 1 ) {
				$discrepancy = true;
			}

			$pool_avail   = max( 0, (int) ( $chosen['available'] ?? 0 ) );
			$total       += $pool_avail;
			$pools_used[] = $chosen;
		}

		return array(
			'total'                     => $total,
			'pools_used'                => $pools_used,
			'ignored_non_authoritative' => array_values( array_unique( $ignored ) ),
			'has_pool_discrepancy'      => $discrepancy,
		);
	}
}

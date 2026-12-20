<?php
/**
 * Validates supplier feed completeness before evaluation (partial-file and malformed-CSV protection).
 *
 * @package StockOps\Ingestion
 */

declare(strict_types=1);

namespace StockOps\Ingestion;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks incomplete, empty, or truncated feeds before any stock proposal is created.
 */
final class FeedValidator {

	/**
	 * Validate structural integrity, mapped headers, and row-count baseline.
	 *
	 * @param array<string, mixed> $inspection        Output of CsvStreamParser::inspect_file().
	 * @param array<string, string> $column_map       Supplier column map.
	 * @param int                  $previous_row_count Row count from previous valid run.
	 * @param int                  $min_row_ratio_pct Minimum percentage of previous rows required.
	 * @return array{valid: bool, reason: string}
	 */
	public function validate(
		array $inspection,
		array $column_map,
		int $previous_row_count = 0,
		int $min_row_ratio_pct = 50
	): array {
		if ( ! empty( $inspection['unclosed_quotes'] ) ) {
			return array(
				'valid'  => false,
				'reason' => __( 'Truncated feed detected (unclosed CSV quotes). Run blocked without changing stock.', 'stockops' ),
			);
		}

		$headers = array_map(
			static fn( string $h ): string => strtolower( trim( $h ) ),
			(array) ( $inspection['headers'] ?? array() )
		);

		if ( empty( $headers ) ) {
			return array(
				'valid'  => false,
				'reason' => __( 'Feed file contains no column headers. Run blocked.', 'stockops' ),
			);
		}

		$id_col  = strtolower( trim( (string) ( $column_map['identifier_col'] ?? '' ) ) );
		$qty_col = strtolower( trim( (string) ( $column_map['qty_col'] ?? '' ) ) );

		if ( '' === $id_col || ! in_array( $id_col, $headers, true ) ) {
			return array(
				'valid'  => false,
				'reason' => sprintf(
					/* translators: %s: expected identifier column name */
					__( 'Mapped identifier column "%s" is missing from feed headers. Run blocked.', 'stockops' ),
					(string) ( $column_map['identifier_col'] ?? '' )
				),
			);
		}

		if ( '' === $qty_col || ! in_array( $qty_col, $headers, true ) ) {
			return array(
				'valid'  => false,
				'reason' => sprintf(
					/* translators: %s: expected quantity column name */
					__( 'Mapped quantity column "%s" is missing from feed headers. Run blocked.', 'stockops' ),
					(string) ( $column_map['qty_col'] ?? '' )
				),
			);
		}

		$total_rows     = (int) ( $inspection['total_data_rows'] ?? 0 );
		$malformed_rows = (int) ( $inspection['malformed_rows'] ?? 0 );

		if ( $total_rows <= 0 ) {
			return array(
				'valid'  => false,
				'reason' => __( 'Feed file contains zero data rows. Run blocked.', 'stockops' ),
			);
		}

		if ( $malformed_rows > 0 ) {
			return array(
				'valid'  => false,
				'reason' => sprintf(
					/* translators: %d: number of malformed rows */
					__( 'Partial or malformed CSV detected (%d rows do not match header column count). Run blocked to protect stock.', 'stockops' ),
					$malformed_rows
				),
			);
		}

		if ( $previous_row_count >= 5 && $min_row_ratio_pct > 0 ) {
			$min_required = (int) ceil( ( $previous_row_count * $min_row_ratio_pct ) / 100 );
			if ( $total_rows < $min_required ) {
				return array(
					'valid'  => false,
					'reason' => sprintf(
						/* translators: 1: current row count, 2: previous row count, 3: minimum required percentage */
						__( 'Possible partial file blocked: received %1$d rows vs. previous baseline of %2$d rows (minimum threshold %3$d%%).', 'stockops' ),
						$total_rows,
						$previous_row_count,
						$min_row_ratio_pct
					),
				);
			}
		}

		return array(
			'valid'  => true,
			'reason' => '',
		);
	}
}

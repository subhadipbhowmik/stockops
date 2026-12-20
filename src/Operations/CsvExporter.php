<?php
/**
 * Formula-safe CSV exporter for Review Queue, Run History, and Audit Logs.
 *
 * @package StockOps\Operations
 */

declare(strict_types=1);

namespace StockOps\Operations;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Streams sanitized CSV downloads for StockOps operational reports.
 */
final class CsvExporter {

	/**
	 * Output CSV download and exit cleanly.
	 *
	 * @param string $report One of: review, runs, audit.
	 */
	public function stream_download( string $report ): void {
		$filename = sprintf( 'stockops-%s-%s.csv', sanitize_key( $report ), gmdate( 'Ymd-His' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV directly to php://output.
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			exit;
		}

		// UTF-8 BOM for spreadsheet compatibility.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writing BOM to php://output stream.
		fwrite( $out, "\xEF\xBB\xBF" );

		match ( $report ) {
			'runs'  => $this->write_runs_csv( $out ),
			'audit' => $this->write_audit_csv( $out ),
			default => $this->write_review_csv( $out ),
		};

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output stream.
		fclose( $out );
		exit;
	}

	/**
	 * Stream a ready-to-upload sample supplier CSV built from real store SKUs (or example SKUs).
	 */
	public function stream_sample_csv(): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="stockops-sample-feed.csv"' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV directly to php://output.
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			exit;
		}

		$this->put_safe_row( $out, array( 'sku', 'qty' ) );

		$rows_written = 0;
		if ( function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products(
				array(
					'limit'  => 5,
					'status' => 'publish',
				)
			);
			foreach ( $products as $prod ) {
				if ( ! $prod instanceof \WC_Product ) {
					continue;
				}
				$sku = $prod->get_sku();
				if ( '' === $sku ) {
					continue;
				}
				$cur = $prod->get_stock_quantity();
				$qty = null !== $cur ? max( 1, (int) $cur + 2 ) : 10;
				$this->put_safe_row( $out, array( $sku, (string) $qty ) );
				++$rows_written;
			}
		}

		if ( 0 === $rows_written ) {
			$this->put_safe_row( $out, array( '00101-KEY', '15' ) );
			$this->put_safe_row( $out, array( '00102-HUB', '10' ) );
			$this->put_safe_row( $out, array( '00103-STD', '7' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing php://output stream.
		fclose( $out );
		exit;
	}

	/**
	 * Write review queue rows.
	 *
	 * @param resource $out Output stream.
	 */
	private function write_review_csv( $out ): void {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );
		$t_supp   = SchemaManager::table( 'suppliers' );
		$t_pools  = SchemaManager::table( 'source_pools' );

		$this->put_safe_row(
			$out,
			array(
				'ID',
				'Run ID',
				'Product ID',
				'Supplier',
				'Pool',
				'Expected Live Stock',
				'Proposed Stock',
				'Uncounted Sales',
				'Safety Buffer',
				'Flags',
				'Reason',
				'Status',
				'Evaluated At (UTC)',
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table export.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, s.name AS supplier_name, p.name AS pool_name
				FROM %i r
				LEFT JOIN %i s ON s.id = r.supplier_id
				LEFT JOIN %i p ON p.id = r.pool_id
				ORDER BY r.id DESC
				LIMIT 5000',
				$t_review,
				$t_supp,
				$t_pools
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$flags = json_decode( (string) ( $row['flags_json'] ?? '[]' ), true );
			$this->put_safe_row(
				$out,
				array(
					(string) $row['id'],
					(string) $row['run_id'],
					(string) $row['product_id'],
					(string) ( $row['supplier_name'] ?? '' ),
					(string) ( $row['pool_name'] ?? '' ),
					null !== $row['expected_live_stock'] ? (string) $row['expected_live_stock'] : '',
					(string) $row['proposed_stock'],
					(string) $row['uncounted_sales'],
					(string) $row['safety_buffer'],
					is_array( $flags ) ? implode( ', ', $flags ) : '',
					(string) $row['calculation_reason'],
					(string) $row['status'],
					(string) $row['evaluated_at'],
				)
			);
		}
	}

	/**
	 * Write run history rows.
	 *
	 * @param resource $out Output stream.
	 */
	private function write_runs_csv( $out ): void {
		global $wpdb;
		$t_runs = SchemaManager::table( 'feed_runs' );
		$t_supp = SchemaManager::table( 'suppliers' );

		$this->put_safe_row(
			$out,
			array(
				'Run ID',
				'Supplier',
				'Status',
				'File Hash',
				'Source Timestamp (UTC)',
				'Total Rows',
				'Matched Rows',
				'Flagged Rows',
				'Error Message',
				'Started At (UTC)',
				'Finished At (UTC)',
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table export.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, s.name AS supplier_name
				FROM %i r
				LEFT JOIN %i s ON s.id = r.supplier_id
				ORDER BY r.id DESC
				LIMIT 2000',
				$t_runs,
				$t_supp
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$this->put_safe_row(
				$out,
				array(
					(string) $row['id'],
					(string) ( $row['supplier_name'] ?? '' ),
					(string) $row['status'],
					(string) $row['file_hash'],
					(string) ( $row['source_timestamp'] ?? '' ),
					(string) $row['total_rows'],
					(string) $row['matched_rows'],
					(string) $row['flagged_rows'],
					Security::redact_text( (string) ( $row['error_message'] ?? '' ) ),
					(string) $row['started_at'],
					(string) ( $row['finished_at'] ?? '' ),
				)
			);
		}
	}

	/**
	 * Write audit log rows.
	 *
	 * @param resource $out Output stream.
	 */
	private function write_audit_csv( $out ): void {
		$logger = new AuditLogger();
		$rows   = $logger->list_logs( '', 5000, 0 );

		$this->put_safe_row(
			$out,
			array(
				'Audit ID',
				'Review Item ID',
				'Run ID',
				'Product ID',
				'Operator ID',
				'Previous Stock',
				'New Stock',
				'Result',
				'Inputs Snapshot (Redacted)',
				'Created At (UTC)',
			)
		);

		foreach ( $rows as $row ) {
			$this->put_safe_row(
				$out,
				array(
					(string) $row['id'],
					(string) ( $row['review_item_id'] ?? '' ),
					(string) ( $row['run_id'] ?? '' ),
					(string) ( $row['product_id'] ?? '' ),
					(string) $row['operator_id'],
					null !== $row['previous_stock'] ? (string) $row['previous_stock'] : '',
					null !== $row['new_stock'] ? (string) $row['new_stock'] : '',
					(string) $row['result'],
					(string) ( $row['inputs_json'] ?? '' ),
					(string) $row['created_at'],
				)
			);
		}
	}

	/**
	 * Escape every cell against CSV formula injection and write row.
	 *
	 * @param resource $out   Output stream.
	 * @param string[] $cells Row cells.
	 */
	private function put_safe_row( $out, array $cells ): void {
		$escaped = array_map(
			static fn( string $cell ): string => Security::escape_csv_cell( $cell ),
			$cells
		);
		fputcsv( $out, $escaped, ',', '"', '\\' );
	}
}

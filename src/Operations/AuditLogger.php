<?php
/**
 * Immutable audit logger for StockOps stock changes and blocked/stale events.
 *
 * @package StockOps\Operations
 */

declare(strict_types=1);

namespace StockOps\Operations;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Persists and queries redacted audit log records.
 */
final class AuditLogger {

	/**
	 * Append an immutable entry to stockops_audit_logs.
	 *
	 * @param array<string, mixed> $entry Audit entry fields.
	 */
	public function log( array $entry ): int {
		global $wpdb;
		$table = SchemaManager::table( 'audit_logs' );

		$inputs = is_array( $entry['inputs'] ?? null )
			? Security::redact_array( $entry['inputs'] )
			: array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps table.
		$wpdb->insert(
			$table,
			array(
				'review_item_id' => isset( $entry['review_item_id'] ) ? absint( $entry['review_item_id'] ) : null,
				'run_id'         => isset( $entry['run_id'] ) ? absint( $entry['run_id'] ) : null,
				'product_id'     => isset( $entry['product_id'] ) ? absint( $entry['product_id'] ) : null,
				'operator_id'    => absint( $entry['operator_id'] ?? 0 ),
				'previous_stock' => isset( $entry['previous_stock'] ) ? (int) $entry['previous_stock'] : null,
				'new_stock'      => isset( $entry['new_stock'] ) ? (int) $entry['new_stock'] : null,
				'inputs_json'    => (string) wp_json_encode( $inputs ),
				'result'         => sanitize_key( (string) ( $entry['result'] ?? 'committed' ) ),
				'created_at'     => Security::current_utc(),
			),
			array( '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Query recent audit logs with pagination and optional result filter.
	 *
	 * @param string $result_filter Optional result filter.
	 * @param int    $limit         Max rows.
	 * @param int    $offset        Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function list_logs( string $result_filter = '', int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$table = SchemaManager::table( 'audit_logs' );

		if ( '' !== $result_filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE result = %s ORDER BY id DESC LIMIT %d OFFSET %d',
					$table,
					sanitize_key( $result_filter ),
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
					$table,
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count audit log entries matching optional filter.
	 *
	 * @param string $result_filter Optional result filter.
	 */
	public function count_logs( string $result_filter = '' ): int {
		global $wpdb;
		$table = SchemaManager::table( 'audit_logs' );

		if ( '' !== $result_filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE result = %s',
					$table,
					sanitize_key( $result_filter )
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}
}

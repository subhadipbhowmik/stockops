<?php
/**
 * Repository for supplier profiles and column mappings.
 *
 * @package StockOps\Suppliers
 */

declare(strict_types=1);

namespace StockOps\Suppliers;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Handles CRUD operations for supplier feed configurations.
 */
final class SupplierRepository {

	/**
	 * Allowed feed types.
	 */
	public const FEED_TYPES = array(
		'upload_csv',
		'upload_tsv',
		'https_csv',
		'https_tsv',
	);

	/**
	 * Allowed schedule intervals.
	 */
	public const SCHEDULES = array(
		'manual',
		'hourly',
		'twicedaily',
		'daily',
	);

	/**
	 * Return all suppliers joined with pool info.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;
		$t_supp  = SchemaManager::table( 'suppliers' );
		$t_pools = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.*, p.name AS pool_name, p.pool_key, p.authoritative_supplier_id
				FROM %i s
				LEFT JOIN %i p ON p.id = s.pool_id
				ORDER BY s.name ASC, s.id ASC',
				$t_supp,
				$t_pools
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return all active suppliers.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_active(): array {
		global $wpdb;
		$t_supp  = SchemaManager::table( 'suppliers' );
		$t_pools = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.*, p.name AS pool_name, p.pool_key, p.authoritative_supplier_id
				FROM %i s
				LEFT JOIN %i p ON p.id = s.pool_id
				WHERE s.is_active = 1
				ORDER BY s.name ASC, s.id ASC',
				$t_supp,
				$t_pools
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find a supplier by ID (with pool metadata).
	 *
	 * @param int $id Supplier ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$t_supp  = SchemaManager::table( 'suppliers' );
		$t_pools = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps tables.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT s.*, p.name AS pool_name, p.pool_key, p.authoritative_supplier_id
				FROM %i s
				LEFT JOIN %i p ON p.id = s.pool_id
				WHERE s.id = %d',
				$t_supp,
				$t_pools,
				$id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Return all suppliers assigned to a specific physical source pool.
	 *
	 * @param int $pool_id Pool ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_by_pool( int $pool_id ): array {
		global $wpdb;
		$t_supp = SchemaManager::table( 'suppliers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE pool_id = %d ORDER BY id ASC',
				$t_supp,
				$pool_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create a supplier profile and return its ID.
	 *
	 * @param array<string, mixed> $data Sanitized supplier attributes.
	 */
	public function create( array $data ): int {
		global $wpdb;
		$table = SchemaManager::table( 'suppliers' );
		$now   = Security::current_utc();

		$normalized = $this->normalize_data( $data );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps table.
		$wpdb->insert(
			$table,
			array(
				'pool_id'               => $normalized['pool_id'],
				'name'                  => $normalized['name'],
				'feed_type'             => $normalized['feed_type'],
				'feed_url'              => $normalized['feed_url'],
				'column_map_json'       => $normalized['column_map_json'],
				'schedule_interval'     => $normalized['schedule_interval'],
				'safety_buffer'         => $normalized['safety_buffer'],
				'freshness_limit_hours' => $normalized['freshness_limit_hours'],
				'swing_threshold_pct'   => $normalized['swing_threshold_pct'],
				'min_row_ratio_pct'     => $normalized['min_row_ratio_pct'],
				'auto_commit_clean'     => $normalized['auto_commit_clean'],
				'is_active'             => $normalized['is_active'],
				'last_success_at'       => null,
				'created_at'            => $now,
				'updated_at'            => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		$supplier_id = (int) $wpdb->insert_id;

		if ( $supplier_id > 0 ) {
			$pools = new PoolRepository();
			$pool  = $pools->find( $normalized['pool_id'] );
			if ( null !== $pool && empty( $pool['authoritative_supplier_id'] ) ) {
				$pools->set_authoritative_supplier( $normalized['pool_id'], $supplier_id );
			}
		}

		return $supplier_id;
	}

	/**
	 * Update an existing supplier profile.
	 *
	 * @param int                  $id   Supplier ID.
	 * @param array<string, mixed> $data Updated attributes.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;
		$table      = SchemaManager::table( 'suppliers' );
		$normalized = $this->normalize_data( $data );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$updated = $wpdb->update(
			$table,
			array(
				'pool_id'               => $normalized['pool_id'],
				'name'                  => $normalized['name'],
				'feed_type'             => $normalized['feed_type'],
				'feed_url'              => $normalized['feed_url'],
				'column_map_json'       => $normalized['column_map_json'],
				'schedule_interval'     => $normalized['schedule_interval'],
				'safety_buffer'         => $normalized['safety_buffer'],
				'freshness_limit_hours' => $normalized['freshness_limit_hours'],
				'swing_threshold_pct'   => $normalized['swing_threshold_pct'],
				'min_row_ratio_pct'     => $normalized['min_row_ratio_pct'],
				'auto_commit_clean'     => $normalized['auto_commit_clean'],
				'is_active'             => $normalized['is_active'],
				'updated_at'            => Security::current_utc(),
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Update only a supplier's saved column map JSON.
	 *
	 * @param int                  $id  Supplier ID.
	 * @param array<string, mixed> $map Column mapping configuration.
	 */
	public function update_column_map( int $id, array $map ): bool {
		global $wpdb;
		$table = SchemaManager::table( 'suppliers' );

		$clean_map = $this->sanitize_column_map( $map );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$updated   = $wpdb->update(
			$table,
			array(
				'column_map_json' => (string) wp_json_encode( $clean_map ),
				'updated_at'      => Security::current_utc(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Record latest successful run timestamp for a supplier.
	 *
	 * @param int    $id       Supplier ID.
	 * @param string $utc_time UTC datetime string.
	 */
	public function mark_success( int $id, string $utc_time ): bool {
		global $wpdb;
		$table = SchemaManager::table( 'suppliers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$updated = $wpdb->update(
			$table,
			array(
				'last_success_at' => $utc_time,
				'updated_at'      => $utc_time,
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Delete a supplier profile and clear pool authority if it held it.
	 *
	 * @param int $id Supplier ID.
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$table = SchemaManager::table( 'suppliers' );

		$supplier = $this->find( $id );
		if ( null === $supplier ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$deleted = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		if ( false !== $deleted && $deleted > 0 ) {
			if ( (int) ( $supplier['authoritative_supplier_id'] ?? 0 ) === $id ) {
				$pools      = new PoolRepository();
				$pool_id    = (int) $supplier['pool_id'];
				$remaining  = $this->find_by_pool( $pool_id );
				$next_auth  = ! empty( $remaining ) ? (int) $remaining[0]['id'] : null;
				$pools->set_authoritative_supplier( $pool_id, $next_auth );
			}
			return true;
		}

		return false;
	}

	/**
	 * Decode a supplier's column map JSON with safe defaults.
	 *
	 * @param array<string, mixed> $supplier Supplier row.
	 * @return array<string, string>
	 */
	public function decode_column_map( array $supplier ): array {
		$defaults = array(
			'identifier_type' => 'sku',
			'identifier_col'  => 'sku',
			'qty_col'         => 'qty',
			'timestamp_col'   => '',
			'order_ref_col'   => '',
			'pool_col'        => '',
			'delimiter'       => '',
		);

		$raw = json_decode( (string) ( $supplier['column_map_json'] ?? '{}' ), true );
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		return array_merge( $defaults, $this->sanitize_column_map( $raw ) );
	}

	/**
	 * Return the total_rows of the supplier's most recent completed/pending_review run (for partial-file guard).
	 *
	 * @param int $supplier_id Supplier ID.
	 */
	public function get_previous_valid_row_count( int $supplier_id, int $exclude_run_id = 0 ): int {
		global $wpdb;
		$t_runs = SchemaManager::table( 'feed_runs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT total_rows FROM %i
				WHERE supplier_id = %d
					AND id != %d
					AND status IN ('pending_review', 'completed')
					AND total_rows > 0
				ORDER BY id DESC
				LIMIT 1",
				$t_runs,
				$supplier_id,
				$exclude_run_id
			)
		);

		return null !== $count ? (int) $count : 0;
	}

	/**
	 * Sanitize and normalize supplier input fields.
	 *
	 * @param array<string, mixed> $data Raw supplier input.
	 * @return array<string, mixed>
	 */
	private function normalize_data( array $data ): array {
		$feed_type = (string) ( $data['feed_type'] ?? 'upload_csv' );
		if ( ! in_array( $feed_type, self::FEED_TYPES, true ) ) {
			$feed_type = 'upload_csv';
		}

		$schedule = (string) ( $data['schedule_interval'] ?? 'manual' );
		if ( ! in_array( $schedule, self::SCHEDULES, true ) ) {
			$schedule = 'manual';
		}

		$column_map = is_array( $data['column_map'] ?? null )
			? $this->sanitize_column_map( $data['column_map'] )
			: $this->sanitize_column_map(
				is_string( $data['column_map_json'] ?? null ) ? (array) json_decode( (string) $data['column_map_json'], true ) : array()
			);

		return array(
			'pool_id'               => max( 1, absint( $data['pool_id'] ?? 1 ) ),
			'name'                  => sanitize_text_field( (string) ( $data['name'] ?? '' ) ),
			'feed_type'             => $feed_type,
			'feed_url'              => ! empty( $data['feed_url'] ) ? esc_url_raw( trim( (string) $data['feed_url'] ), array( 'https' ) ) : '',
			'column_map_json'       => (string) wp_json_encode( $column_map ),
			'schedule_interval'     => $schedule,
			'safety_buffer'         => max( 0, (int) ( $data['safety_buffer'] ?? 0 ) ),
			'freshness_limit_hours' => max( 1, (int) ( $data['freshness_limit_hours'] ?? 48 ) ),
			'swing_threshold_pct'   => max( 1, min( 1000, (int) ( $data['swing_threshold_pct'] ?? 50 ) ) ),
			'min_row_ratio_pct'     => max( 0, min( 100, (int) ( $data['min_row_ratio_pct'] ?? 50 ) ) ),
			'auto_commit_clean'     => ! empty( $data['auto_commit_clean'] ) ? 1 : 0,
			'is_active'             => isset( $data['is_active'] ) ? ( ! empty( $data['is_active'] ) ? 1 : 0 ) : 1,
		);
	}

	/**
	 * Sanitize column mapping structure.
	 *
	 * @param array<mixed> $raw Raw map values.
	 * @return array<string, string>
	 */
	private function sanitize_column_map( array $raw ): array {
		$allowed_types = array( 'sku', 'supplier_code', 'gtin', 'isbn' );
		$id_type       = sanitize_key( (string) ( $raw['identifier_type'] ?? 'sku' ) );
		if ( ! in_array( $id_type, $allowed_types, true ) ) {
			$id_type = 'sku';
		}

		$delimiter = (string) ( $raw['delimiter'] ?? '' );
		if ( ! in_array( $delimiter, array( '', ',', "\t", ';', '|', 'tab' ), true ) ) {
			$delimiter = '';
		}
		if ( 'tab' === $delimiter ) {
			$delimiter = "\t";
		}

		return array(
			'identifier_type' => $id_type,
			'identifier_col'  => sanitize_text_field( (string) ( $raw['identifier_col'] ?? 'sku' ) ),
			'qty_col'         => sanitize_text_field( (string) ( $raw['qty_col'] ?? 'qty' ) ),
			'timestamp_col'   => sanitize_text_field( (string) ( $raw['timestamp_col'] ?? '' ) ),
			'order_ref_col'   => sanitize_text_field( (string) ( $raw['order_ref_col'] ?? '' ) ),
			'pool_col'        => sanitize_text_field( (string) ( $raw['pool_col'] ?? '' ) ),
			'delimiter'       => $delimiter,
		);
	}
}

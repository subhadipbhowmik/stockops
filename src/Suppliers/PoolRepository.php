<?php
/**
 * Repository for physical source pools (shared warehouses / origins).
 *
 * @package StockOps\Suppliers
 */

declare(strict_types=1);

namespace StockOps\Suppliers;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Handles CRUD operations for physical source pools.
 */
final class PoolRepository {

	/**
	 * Return all source pools ordered by name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;
		$table = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY name ASC, id ASC', $table ),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Return all pools along with supplier counts and authoritative supplier name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all_with_counts(): array {
		global $wpdb;
		$t_pools = SchemaManager::table( 'source_pools' );
		$t_supp  = SchemaManager::table( 'suppliers' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.*, COUNT(s.id) AS supplier_count, auth.name AS authoritative_supplier_name
				FROM %i p
				LEFT JOIN %i s ON s.pool_id = p.id
				LEFT JOIN %i auth ON auth.id = p.authoritative_supplier_id
				GROUP BY p.id
				ORDER BY p.name ASC, p.id ASC',
				$t_pools,
				$t_supp,
				$t_supp
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Find a pool by ID.
	 *
	 * @param int $id Pool ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$table = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find a pool by unique pool_key.
	 *
	 * @param string $pool_key Pool key slug.
	 * @return array<string, mixed>|null
	 */
	public function find_by_key( string $pool_key ): ?array {
		global $wpdb;
		$table = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE pool_key = %s', $table, $pool_key ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Create a new pool or return an existing one with a matching key.
	 *
	 * @param string $name     Display name.
	 * @param string $pool_key Optional unique key slug.
	 */
	public function create_or_get( string $name, string $pool_key = '' ): int {
		global $wpdb;
		$table = SchemaManager::table( 'source_pools' );

		$clean_name = sanitize_text_field( $name );
		if ( '' === $clean_name ) {
			$clean_name = __( 'Default Warehouse Pool', 'stockops' );
		}

		$clean_key = sanitize_title( '' !== $pool_key ? $pool_key : $clean_name );
		if ( '' === $clean_key ) {
			$clean_key = 'pool-' . wp_generate_password( 6, false, false );
		}

		$existing = $this->find_by_key( $clean_key );
		if ( null !== $existing ) {
			return (int) $existing['id'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps table.
		$wpdb->insert(
			$table,
			array(
				'pool_key'                  => $clean_key,
				'name'                      => $clean_name,
				'authoritative_supplier_id' => null,
				'created_at'                => Security::current_utc(),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Set the authoritative supplier ID for a pool.
	 *
	 * @param int      $pool_id     Pool ID.
	 * @param int|null $supplier_id Supplier ID or null to clear.
	 */
	public function set_authoritative_supplier( int $pool_id, ?int $supplier_id ): bool {
		global $wpdb;
		$table = SchemaManager::table( 'source_pools' );

		if ( null === $supplier_id || $supplier_id <= 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
			$result = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET authoritative_supplier_id = NULL WHERE id = %d',
					$table,
					$pool_id
				)
			);
			return false !== $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$result = $wpdb->update(
			$table,
			array( 'authoritative_supplier_id' => $supplier_id ),
			array( 'id' => $pool_id ),
			array( '%d' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Update pool display name.
	 *
	 * @param int    $pool_id Pool ID.
	 * @param string $name    New name.
	 */
	public function rename( int $pool_id, string $name ): bool {
		global $wpdb;
		$table      = SchemaManager::table( 'source_pools' );
		$clean_name = sanitize_text_field( $name );
		if ( '' === $clean_name ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$result = $wpdb->update(
			$table,
			array( 'name' => $clean_name ),
			array( 'id' => $pool_id ),
			array( '%s' ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Delete a pool only if no suppliers reference it.
	 *
	 * @param int $pool_id Pool ID.
	 */
	public function delete_if_empty( int $pool_id ): bool {
		global $wpdb;
		$t_supp  = SchemaManager::table( 'suppliers' );
		$t_pools = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE pool_id = %d', $t_supp, $pool_id )
		);

		if ( $count > 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table.
		$deleted = $wpdb->delete( $t_pools, array( 'id' => $pool_id ), array( '%d' ) );
		return false !== $deleted && $deleted > 0;
	}
}

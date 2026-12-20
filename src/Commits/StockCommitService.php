<?php
/**
 * Concurrency-safe WooCommerce stock commit service.
 *
 * @package StockOps\Commits
 */

declare(strict_types=1);

namespace StockOps\Commits;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;
use StockOps\Ingestion\PrivateStorage;
use StockOps\Operations\AuditLogger;
use StockOps\Orders\OrderEventRecorder;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies concurrency locks, live stock compare-and-swap, and recent order events
 * before writing stock changes through WooCommerce CRUD APIs.
 */
final class StockCommitService {

	/**
	 * Safely commit a single approved review item.
	 *
	 * @param int $review_item_id Review item ID.
	 * @param int $operator_id    Operator WP User ID (0 for scheduled/system).
	 * @return array{status: string, message: string, product_id?: int}
	 */
	public function commit_item( int $review_item_id, int $operator_id = 0 ): array {
		global $wpdb;

		$t_review = SchemaManager::table( 'review_items' );
		$logger   = new AuditLogger();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$item = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				$t_review,
				$review_item_id
			),
			ARRAY_A
		);

		if ( ! is_array( $item ) ) {
			return array(
				'status'  => 'not_found',
				'message' => __( 'Review item not found.', 'stockops' ),
			);
		}

		// Idempotent retry protection: never re-apply an already committed item.
		if ( 'committed' === $item['status'] ) {
			return array(
				'status'     => 'already_committed',
				'product_id' => (int) $item['product_id'],
				'message'    => __( 'Review item was already committed; skipped duplicate write.', 'stockops' ),
			);
		}

		$product_id = (int) $item['product_id'];

		if ( ! Security::is_write_allowed( $product_id ) ) {
			$logger->log(
				array(
					'review_item_id' => $review_item_id,
					'run_id'         => (int) $item['run_id'],
					'product_id'     => $product_id,
					'operator_id'    => $operator_id,
					'previous_stock' => $item['expected_live_stock'],
					'new_stock'      => null,
					'inputs'         => array( 'reason' => 'Read-only mode or external stock owner blocked write' ),
					'result'         => 'blocked',
				)
			);

			return array(
				'status'     => 'blocked',
				'product_id' => $product_id,
				'message'    => __( 'Stock writes are currently disabled (Read-Only mode or external inventory owner active).', 'stockops' ),
			);
		}

		// Atomic status claim prevents duplicate batch execution.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic status claim on custom StockOps table.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'committing' WHERE id = %d AND status = 'approved'",
				$t_review,
				$review_item_id
			)
		);

		if ( 1 !== $claimed ) {
			return array(
				'status'     => 'skipped',
				'product_id' => $product_id,
				'message'    => __( 'Review item is not in approved state or is already being committed.', 'stockops' ),
			);
		}

		$lock = $this->acquire_product_lock( $product_id );
		if ( ! $lock['acquired'] ) {
			// Revert claim so operator/retry can re-attempt safely later, and refuse unguarded write.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
			$wpdb->update(
				$t_review,
				array( 'status' => 'approved' ),
				array( 'id' => $review_item_id ),
				array( '%s' ),
				array( '%d' )
			);

			$logger->log(
				array(
					'review_item_id' => $review_item_id,
					'run_id'         => (int) $item['run_id'],
					'product_id'     => $product_id,
					'operator_id'    => $operator_id,
					'previous_stock' => $item['expected_live_stock'],
					'new_stock'      => null,
					'inputs'         => array( 'reason' => 'Concurrency lock unavailable' ),
					'result'         => 'blocked',
				)
			);

			return array(
				'status'     => 'lock_unavailable',
				'product_id' => $product_id,
				'message'    => __( 'Write disabled because concurrent stock updates could not be locked.', 'stockops' ),
			);
		}

		try {
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $product_id );
			}
			clean_post_cache( $product_id );

			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
				$wpdb->update(
					$t_review,
					array( 'status' => 'rejected' ),
					array( 'id' => $review_item_id ),
					array( '%s' ),
					array( '%d' )
				);

				return array(
					'status'     => 'error',
					'product_id' => $product_id,
					'message'    => __( 'WooCommerce product no longer exists.', 'stockops' ),
				);
			}

			// Shared parent variable guard at commit time as well.
			if ( $product->is_type( 'variable' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
				$wpdb->update(
					$t_review,
					array( 'status' => 'pending' ),
					array( 'id' => $review_item_id ),
					array( '%s' ),
					array( '%d' )
				);

				return array(
					'status'     => 'blocked',
					'product_id' => $product_id,
					'message'    => __( 'Variable parent stock cannot be auto-committed; returned to review.', 'stockops' ),
				);
			}

			$live_qty      = $product->get_stock_quantity();
			$live_int      = null !== $live_qty ? (int) $live_qty : 0;
			$expected_live = null !== $item['expected_live_stock'] ? (int) $item['expected_live_stock'] : null;

			$orders       = new OrderEventRecorder();
			$new_events   = $orders->has_new_events_since(
				$product_id,
				(int) $item['pool_id'],
				(string) $item['evaluated_at']
			);

			// Compare-and-swap check: detect checkout during approval!
			if ( $new_events || ( null !== $expected_live && $live_int !== $expected_live ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
				$wpdb->update(
					$t_review,
					array(
						'status'     => 'stale_conflict',
						'decided_by' => $operator_id > 0 ? $operator_id : null,
						'decided_at' => Security::current_utc(),
					),
					array( 'id' => $review_item_id ),
					array( '%s', '%d', '%s' ),
					array( '%d' )
				);

				$logger->log(
					array(
						'review_item_id' => $review_item_id,
						'run_id'         => (int) $item['run_id'],
						'product_id'     => $product_id,
						'operator_id'    => $operator_id,
						'previous_stock' => $live_int,
						'new_stock'      => $live_int,
						'inputs'         => array(
							'expected_live_stock' => $expected_live,
							'actual_live_stock'   => $live_int,
							'new_order_events'    => $new_events,
							'proposed_stock'      => (int) $item['proposed_stock'],
						),
						'result'         => 'rejected_stale',
					)
				);

				return array(
					'status'     => 'stale_conflict',
					'product_id' => $product_id,
					'message'    => sprintf(
						/* translators: 1: expected stock, 2: actual live stock */
						__( 'Stale proposal rejected: live stock changed from %1$d to %2$d during approval.', 'stockops' ),
						$expected_live ?? 0,
						$live_int
					),
				);
			}

			$target_qty = max( 0, (int) $item['proposed_stock'] );
			if ( ! $product->managing_stock() ) {
				$product->set_manage_stock( true );
				$product->save();
			}

			$updated_stock = wc_update_product_stock( $product, $target_qty, 'set' );
			if ( is_wp_error( $updated_stock ) || false === $updated_stock ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
				$wpdb->update(
					$t_review,
					array( 'status' => 'approved' ),
					array( 'id' => $review_item_id ),
					array( '%s' ),
					array( '%d' )
				);

				$logger->log(
					array(
						'review_item_id' => $review_item_id,
						'run_id'         => (int) $item['run_id'],
						'product_id'     => $product_id,
						'operator_id'    => $operator_id,
						'previous_stock' => $live_int,
						'new_stock'      => null,
						'inputs'         => array( 'error' => 'wc_update_product_stock failed' ),
						'result'         => 'error',
					)
				);

				return array(
					'status'     => 'error',
					'product_id' => $product_id,
					'message'    => __( 'WooCommerce failed to update product stock.', 'stockops' ),
				);
			}

			$now = Security::current_utc();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
			$wpdb->update(
				$t_review,
				array(
					'status'     => 'committed',
					'decided_by' => $operator_id > 0 ? $operator_id : null,
					'decided_at' => $now,
				),
				array( 'id' => $review_item_id ),
				array( '%s', '%d', '%s' ),
				array( '%d' )
			);

			$logger->log(
				array(
					'review_item_id' => $review_item_id,
					'run_id'         => (int) $item['run_id'],
					'product_id'     => $product_id,
					'operator_id'    => $operator_id,
					'previous_stock' => $live_int,
					'new_stock'      => $target_qty,
					'inputs'         => array(
						'uncounted_sales' => (int) $item['uncounted_sales'],
						'safety_buffer'   => (int) $item['safety_buffer'],
						'reason'          => (string) $item['calculation_reason'],
					),
					'result'         => 'committed',
				)
			);

			/**
			 * Fires after StockOps safely commits a stock update to WooCommerce.
			 *
			 * @param int $review_item_id Review item ID.
			 * @param int $product_id     Product ID.
			 * @param int $live_int       Previous stock quantity.
			 * @param int $target_qty     New stock quantity.
			 */
			do_action( 'stockops_after_commit', $review_item_id, $product_id, $live_int, $target_qty );

			return array(
				'status'     => 'committed',
				'product_id' => $product_id,
				'message'    => sprintf(
					/* translators: 1: previous stock, 2: new stock */
					__( 'Stock safely updated from %1$d to %2$d.', 'stockops' ),
					$live_int,
					$target_qty
				),
			);
		} finally {
			$this->release_product_lock( $lock );
		}
	}

	/**
	 * Acquire file + MySQL advisory lock (when running on MySQL) for a product ID.
	 *
	 * @param int $product_id Product ID.
	 * @return array{acquired: bool, file_handle: resource|null, mysql_lock_name: string|null}
	 */
	private function acquire_product_lock( int $product_id ): array {
		PrivateStorage::ensure_protected_directory();
		$lock_file = PrivateStorage::locks_dir() . '/product-' . $product_id . '.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $lock_file, 'c+' );
		if ( false === $handle ) {
			return array(
				'acquired'        => false,
				'file_handle'     => null,
				'mysql_lock_name' => null,
			);
		}

		$locked = false;
		for ( $i = 0; $i < 10; $i++ ) {
			if ( flock( $handle, LOCK_EX | LOCK_NB ) ) {
				$locked = true;
				break;
			}
			usleep( 100000 );
		}

		if ( ! $locked ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Advisory lock file handle.
			fclose( $handle );
			return array(
				'acquired'        => false,
				'file_handle'     => null,
				'mysql_lock_name' => null,
			);
		}

		$mysql_lock = null;
		if ( ! $this->is_sqlite_db() ) {
			global $wpdb;
			$lock_name = 'stockops_prod_' . $product_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock for concurrency protection.
			$got       = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock_name ) );
			if ( '1' !== (string) $got && 1 !== (int) $got ) {
				flock( $handle, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Advisory lock file handle.
				fclose( $handle );
				return array(
					'acquired'        => false,
					'file_handle'     => null,
					'mysql_lock_name' => null,
				);
			}
			$mysql_lock = $lock_name;
		}

		return array(
			'acquired'        => true,
			'file_handle'     => $handle,
			'mysql_lock_name' => $mysql_lock,
		);
	}

	/**
	 * Release acquired product locks.
	 *
	 * @param array{acquired: bool, file_handle: resource|null, mysql_lock_name: string|null} $lock Lock descriptor.
	 */
	private function release_product_lock( array $lock ): void {
		if ( ! empty( $lock['mysql_lock_name'] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release MySQL advisory lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock['mysql_lock_name'] ) );
		}

		if ( is_resource( $lock['file_handle'] ?? null ) ) {
			flock( $lock['file_handle'], LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Advisory lock file handle.
			fclose( $lock['file_handle'] );
		}
	}

	/**
	 * Detect whether WordPress is currently running on SQLite (e.g., WordPress Studio).
	 */
	private function is_sqlite_db(): bool {
		global $wpdb;
		return ( $wpdb instanceof \WP_SQLite_DB ) || defined( 'SQLITE_DB_DROPIN_VERSION' );
	}
}

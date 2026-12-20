<?php
/**
 * Orchestrates feed run evaluation, Review Queue proposals, sale confirmation resolution, and recalculation.
 *
 * @package StockOps\Review
 */

declare(strict_types=1);

namespace StockOps\Review;

use StockOps\Commits\StockCommitService;
use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;
use StockOps\Ingestion\CsvStreamParser;
use StockOps\Ingestion\FeedValidator;
use StockOps\Ingestion\PrivateStorage;
use StockOps\Inventory\AnomalyDetector;
use StockOps\Inventory\StockCalculator;
use StockOps\Mapping\ProductMatcher;
use StockOps\Operations\AlertNotifier;
use StockOps\Operations\AuditLogger;
use StockOps\Orders\OrderEventRecorder;
use StockOps\Suppliers\PoolRepository;
use StockOps\Suppliers\SupplierRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates feed staging, evaluation into Review Queue, and operator actions.
 */
final class ReviewQueueService {

	/**
	 * Create a new feed run record.
	 *
	 * @param int         $supplier_id      Supplier ID.
	 * @param string      $file_hash        SHA-256 hash.
	 * @param string      $file_path_rel    Relative filename inside private storage.
	 * @param string|null $source_timestamp Optional UTC source timestamp.
	 */
	public function create_run( int $supplier_id, string $file_hash, string $file_path_rel = '', ?string $source_timestamp = null ): int {
		global $wpdb;
		$table = SchemaManager::table( 'feed_runs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps runs table.
		$wpdb->insert(
			$table,
			array(
				'supplier_id'      => $supplier_id,
				'file_hash'        => $file_hash,
				'file_path_rel'    => $file_path_rel,
				'source_timestamp' => $source_timestamp,
				'status'           => 'queued',
				'total_rows'       => 0,
				'matched_rows'     => 0,
				'flagged_rows'     => 0,
				'error_message'    => null,
				'started_at'       => Security::current_utc(),
				'finished_at'      => null,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Validate feed file structure and completeness; blocks partial or corrupt feeds.
	 *
	 * @param int $run_id Feed run ID.
	 * @return array{ok: bool, total_rows?: int, reason?: string}
	 */
	public function start_and_validate_run( int $run_id ): array {
		global $wpdb;

		$run = $this->get_run( $run_id );
		if ( null === $run ) {
			return array(
				'ok'     => false,
				'reason' => __( 'Feed run record not found.', 'stockops' ),
			);
		}

		$suppliers = new SupplierRepository();
		$supplier  = $suppliers->find( (int) $run['supplier_id'] );
		if ( null === $supplier ) {
			$this->mark_run_failed( $run_id, 'failed', __( 'Supplier profile no longer exists.', 'stockops' ) );
			return array(
				'ok'     => false,
				'reason' => __( 'Supplier profile no longer exists.', 'stockops' ),
			);
		}

		$abs_path = PrivateStorage::resolve_path( (string) ( $run['file_path_rel'] ?? '' ) );
		if ( null === $abs_path ) {
			$msg = __( 'Feed file could not be read from private storage.', 'stockops' );
			$this->mark_run_failed( $run_id, 'failed', $msg, $supplier );
			return array(
				'ok'     => false,
				'reason' => $msg,
			);
		}

		$col_map    = $suppliers->decode_column_map( $supplier );
		$parser     = new CsvStreamParser();
		$delimiter  = $parser->resolve_delimiter( (string) $supplier['feed_type'], $col_map['delimiter'] );
		$inspection = $parser->inspect_file( $abs_path, $col_map, $delimiter );

		$prev_rows = $suppliers->get_previous_valid_row_count( (int) $supplier['id'], $run_id );
		$validator = new FeedValidator();
		$check     = $validator->validate(
			$inspection,
			$col_map,
			$prev_rows,
			(int) ( $supplier['min_row_ratio_pct'] ?? 50 )
		);

		if ( ! $check['valid'] ) {
			$this->mark_run_failed( $run_id, 'blocked', $check['reason'], $supplier );
			return array(
				'ok'     => false,
				'reason' => $check['reason'],
			);
		}

		$t_runs = SchemaManager::table( 'feed_runs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
		$wpdb->update(
			$t_runs,
			array(
				'status'     => 'parsing',
				'total_rows' => (int) $inspection['total_data_rows'],
			),
			array( 'id' => $run_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		return array(
			'ok'         => true,
			'total_rows' => (int) $inspection['total_data_rows'],
		);
	}

	/**
	 * Parse and stage a chunk of feed rows idempotently.
	 *
	 * @param int $run_id Run ID.
	 * @param int $offset 0-based data row offset.
	 * @param int $limit  Chunk size.
	 * @return array{processed: int, has_more: bool}
	 */
	public function parse_batch( int $run_id, int $offset, int $limit = 200 ): array {
		global $wpdb;

		$run = $this->get_run( $run_id );
		if ( null === $run || in_array( $run['status'], array( 'blocked', 'failed' ), true ) ) {
			return array(
				'processed' => 0,
				'has_more'  => false,
			);
		}

		$suppliers = new SupplierRepository();
		$supplier  = $suppliers->find( (int) $run['supplier_id'] );
		$abs_path  = PrivateStorage::resolve_path( (string) ( $run['file_path_rel'] ?? '' ) );
		if ( null === $supplier || null === $abs_path ) {
			return array(
				'processed' => 0,
				'has_more'  => false,
			);
		}

		$col_map   = $suppliers->decode_column_map( $supplier );
		$parser    = new CsvStreamParser();
		$delimiter = $parser->resolve_delimiter( (string) $supplier['feed_type'], $col_map['delimiter'] );
		$chunk     = $parser->read_chunk( $abs_path, $col_map, $offset, $limit, $delimiter );

		$t_rows    = SchemaManager::table( 'feed_rows' );
		$matcher   = new ProductMatcher();
		$processed = 0;
		$detected_ts = null;

		foreach ( $chunk['rows'] as $row ) {
			$line_no = (int) $row['row_number'];

			// Idempotency guard on batch retry: skip rows already staged for this run + line_number.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps staging table.
			$existing = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE run_id = %d AND line_number = %d',
					$t_rows,
					$run_id,
					$line_no
				)
			);
			if ( null !== $existing ) {
				continue;
			}

			if ( null === $detected_ts && ! empty( $row['raw_timestamp'] ) ) {
				$ts = strtotime( (string) $row['raw_timestamp'] );
				if ( false !== $ts ) {
					$detected_ts = gmdate( 'Y-m-d H:i:s', $ts );
				}
			}

			if ( empty( $row['is_valid'] ) ) {
				$row_status = 'invalid';
				$product_id = null;
			} else {
				$match      = $matcher->match( (string) $row['raw_identifier'], (string) $row['identifier_type'] );
				$row_status = $match['status'];
				$product_id = $match['product_id'];
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps runs table.
		$wpdb->insert(
				$t_rows,
				array(
					'run_id'          => $run_id,
					'line_number'     => $line_no,
					'raw_identifier'  => (string) $row['raw_identifier'],
					'identifier_type' => (string) $row['identifier_type'],
					'product_id'      => $product_id,
					'reported_qty'    => (int) $row['reported_qty'],
					'order_ref'       => '' !== $row['order_ref'] ? (string) $row['order_ref'] : null,
					'pool_override'   => '' !== $row['pool_override'] ? (string) $row['pool_override'] : null,
					'row_status'      => $row_status,
					'processed_batch' => 1,
				),
				array( '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d' )
			);

			++$processed;
		}

		if ( null !== $detected_ts && empty( $run['source_timestamp'] ) ) {
			$t_runs = SchemaManager::table( 'feed_runs' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
			$wpdb->update(
				$t_runs,
				array( 'source_timestamp' => $detected_ts ),
				array( 'id' => $run_id ),
				array( '%s' ),
				array( '%d' )
			);
		}

		return array(
			'processed' => $processed,
			'has_more'  => (bool) $chunk['has_more'],
		);
	}

	/**
	 * Evaluate all staged rows of a run and populate Review Queue items.
	 *
	 * @param int $run_id Feed run ID.
	 * @return array{ok: bool, review_items_created: int, matched_rows: int, flagged_rows: int}
	 */
	public function evaluate_run( int $run_id ): array {
		global $wpdb;

		$run = $this->get_run( $run_id );
		if ( null === $run || in_array( $run['status'], array( 'blocked', 'failed' ), true ) ) {
			return array(
				'ok'                   => false,
				'review_items_created' => 0,
				'matched_rows'         => 0,
				'flagged_rows'         => 0,
			);
		}

		$suppliers = new SupplierRepository();
		$supplier  = $suppliers->find( (int) $run['supplier_id'] );
		if ( null === $supplier ) {
			return array(
				'ok'                   => false,
				'review_items_created' => 0,
				'matched_rows'         => 0,
				'flagged_rows'         => 0,
			);
		}

		$t_runs   = SchemaManager::table( 'feed_runs' );
		$t_rows   = SchemaManager::table( 'feed_rows' );
		$t_review = SchemaManager::table( 'review_items' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
		$wpdb->update(
			$t_runs,
			array( 'status' => 'evaluating' ),
			array( 'id' => $run_id ),
			array( '%s' ),
			array( '%d' )
		);

		// Avoid duplicating review items if evaluate_run is retried.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$existing_review_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE run_id = %d',
				$t_review,
				$run_id
			)
		);
		if ( $existing_review_count > 0 ) {
			return array(
				'ok'                   => true,
				'review_items_created' => $existing_review_count,
				'matched_rows'         => (int) $run['matched_rows'],
				'flagged_rows'         => (int) $run['flagged_rows'],
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps staging table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY line_number ASC', $t_rows, $run_id ),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();

		// Detect duplicate raw identifiers or duplicate product IDs within the same feed file.
		$id_counts   = array();
		$prod_counts = array();
		foreach ( $rows as $row ) {
			$raw_id = (string) $row['raw_identifier'];
			if ( '' !== $raw_id ) {
				$id_counts[ $raw_id ] = ( $id_counts[ $raw_id ] ?? 0 ) + 1;
			}
			$pid = (int) ( $row['product_id'] ?? 0 );
			if ( $pid > 0 ) {
				$prod_counts[ $pid ] = ( $prod_counts[ $pid ] ?? 0 ) + 1;
			}
		}

		$calculator     = new StockCalculator();
		$anomaly        = new AnomalyDetector();
		$order_recorder = new OrderEventRecorder();
		$pools_repo     = new PoolRepository();

		$supplier_id = (int) $supplier['id'];
		$pool_id     = (int) $supplier['pool_id'];
		$is_stale    = $anomaly->is_stale(
			$run['source_timestamp'] ? (string) $run['source_timestamp'] : null,
			(int) $supplier['freshness_limit_hours']
		);

		$matched_count  = 0;
		$flagged_count  = 0;
		$created_items  = 0;
		$seen_products  = array();
		$auto_approve   = array();
		$now_utc        = Security::current_utc();

		foreach ( $rows as $row ) {
			$pid = (int) ( $row['product_id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}

			if ( isset( $seen_products[ $pid ] ) ) {
				// Already evaluated duplicate product in this file; skip second insertion.
				continue;
			}
			$seen_products[ $pid ] = true;

			$product = wc_get_product( $pid );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			++$matched_count;
			$live_qty = $product->get_stock_quantity();
			$live_int = null !== $live_qty ? (int) $live_qty : 0;

			$flags = array();
			if ( $is_stale ) {
				$flags[] = 'stale_feed';
			}

			// Check duplicate ID / duplicate product in file or DB matcher duplicate.
			$is_dup = 'duplicate' === $row['row_status']
				|| ( $id_counts[ (string) $row['raw_identifier'] ] ?? 0 ) > 1
				|| ( $prod_counts[ $pid ] ?? 0 ) > 1;
			if ( $is_dup ) {
				$flags[] = 'duplicate_id';
			}

			if ( 'shared_parent' === $row['row_status'] ) {
				$flags[] = 'shared_parent_stock';
				$this->insert_review_item(
					array(
						'run_id'              => $run_id,
						'supplier_id'         => $supplier_id,
						'pool_id'             => $pool_id,
						'product_id'          => $pid,
						'expected_live_stock' => $live_int,
						'proposed_stock'      => $live_int,
						'uncounted_sales'     => 0,
						'safety_buffer'       => (int) $supplier['safety_buffer'],
						'pool_breakdown'      => array(),
						'flags'               => $flags,
						'calculation_reason'  => __( 'Matched a variable parent product sharing stock across variations. Review variations individually; live stock preserved.', 'stockops' ),
						'evaluated_at'        => $now_utc,
						'status'              => 'pending',
					)
				);
				++$created_items;
				++$flagged_count;
				continue;
			}

			// Check explicit order reference confirmation if supplied in CSV.
			$order_ref_confirmed = false;
			if ( ! empty( $row['order_ref'] ) ) {
				$order_ref_confirmed = $order_recorder->confirm_by_order_ref(
					(string) $row['order_ref'],
					$pid,
					$pool_id,
					$supplier_id
				);
			}

			$unconfirmed_info = $order_recorder->get_unconfirmed_sales_for_pool( $pid, $pool_id );
			$prev_state       = $this->get_supplier_product_state( $supplier_id, $pid );

			$eval = $calculator->evaluate_deciding_test(
				array(
					'reported_qty'      => (int) $row['reported_qty'],
					'uncounted_sales'   => $unconfirmed_info['net_qty'],
					'safety_buffer'     => (int) $supplier['safety_buffer'],
					'file_hash'         => (string) $run['file_hash'],
					'prev_reported_qty' => null !== $prev_state ? (int) $prev_state['last_reported_qty'] : null,
					'prev_file_hash'    => null !== $prev_state ? (string) $prev_state['last_file_hash'] : '',
					'sale_confirmed'    => $order_ref_confirmed,
				)
			);

			$flags = array_values( array_unique( array_merge( $flags, (array) $eval['flags'] ) ) );

			// Update supplier-product baseline ONLY when there is no ambiguous unconfirmed sale conflict.
			if ( empty( $eval['requires_confirmation'] ) ) {
				$this->upsert_supplier_product_state(
					$supplier_id,
					$pid,
					(int) $row['reported_qty'],
					(string) $run['file_hash'],
					$run['source_timestamp'] ? (string) $run['source_timestamp'] : null,
					$run_id
				);
			}

			// Aggregate across all physical source pools for this product!
			$pool_entries = $this->collect_product_pool_entries(
				$pid,
				$supplier,
				(int) $eval['available'],
				(int) $row['reported_qty'],
				$eval['reason'],
				$pools_repo,
				$suppliers,
				$calculator,
				$order_recorder
			);

			$agg = $calculator->aggregate_pools( $pool_entries );

			if ( ! empty( $agg['has_pool_discrepancy'] ) ) {
				$flags[] = 'pool_discrepancy';
			}

			$proposed_stock = (int) $agg['total'];

			if ( $anomaly->is_large_swing( $live_int, $proposed_stock, (int) $supplier['swing_threshold_pct'] ) ) {
				$flags[] = 'large_swing';
			}

			$flags = array_values( array_unique( $flags ) );

			$reason_parts = array( (string) $eval['reason'] );
			if ( count( $agg['pools_used'] ) > 1 ) {
				$pool_desc = array();
				foreach ( $agg['pools_used'] as $p_used ) {
					$pool_desc[] = sprintf( '%s: %d', (string) $p_used['pool_name'], (int) $p_used['available'] );
				}
				$reason_parts[] = sprintf(
					/* translators: %s: pool totals breakdown */
					__( 'Independent pools summed (%s).', 'stockops' ),
					implode( ' + ', $pool_desc )
				);
			}
			if ( ! empty( $agg['ignored_non_authoritative'] ) ) {
				$reason_parts[] = __( 'Shared warehouse pool deduplicated to authoritative feed only.', 'stockops' );
			}

			$breakdown = array(
				'current_supplier_eval'     => $eval,
				'unconfirmed_event_ids'     => $unconfirmed_info['event_ids'],
				'unconfirmed_order_ids'     => $unconfirmed_info['order_ids'],
				'reported_qty'              => (int) $row['reported_qty'],
				'pools_used'                => $agg['pools_used'],
				'ignored_non_authoritative' => $agg['ignored_non_authoritative'],
			);

			// Only allow clean auto-approval if explicitly opted in AND zero warning flags exist.
			$blocking_flags = array_diff( $flags, array( 'old_file_repeated' ) );
			$is_clean       = empty( $blocking_flags ) && empty( $eval['requires_confirmation'] );
			$should_auto    = $is_clean && ! empty( $supplier['auto_commit_clean'] ) && Security::is_write_allowed( $pid );

			$review_id = $this->insert_review_item(
				array(
					'run_id'              => $run_id,
					'supplier_id'         => $supplier_id,
					'pool_id'             => $pool_id,
					'product_id'          => $pid,
					'expected_live_stock' => $live_int,
					'proposed_stock'      => $proposed_stock,
					'uncounted_sales'     => (int) $unconfirmed_info['net_qty'],
					'safety_buffer'       => (int) $supplier['safety_buffer'],
					'pool_breakdown'      => $breakdown,
					'flags'               => $flags,
					'calculation_reason'  => implode( ' ', $reason_parts ),
					'evaluated_at'        => $now_utc,
					'status'              => $should_auto ? 'approved' : 'pending',
				)
			);

			++$created_items;
			if ( ! empty( $blocking_flags ) ) {
				++$flagged_count;
			}
			if ( $should_auto && $review_id > 0 ) {
				$auto_approve[] = $review_id;
			}
		}

		// Surface previously known products from this supplier that were missing from this valid file (NEVER propose zero!).
		$previous_products = $this->get_known_supplier_products( $supplier_id );
		foreach ( $previous_products as $known_pid ) {
			if ( isset( $seen_products[ $known_pid ] ) ) {
				continue;
			}
			$prod = wc_get_product( $known_pid );
			if ( ! $prod instanceof \WC_Product ) {
				continue;
			}
			$live_qty = $prod->get_stock_quantity();
			$live_int = null !== $live_qty ? (int) $live_qty : 0;

			$this->insert_review_item(
				array(
					'run_id'              => $run_id,
					'supplier_id'         => $supplier_id,
					'pool_id'             => $pool_id,
					'product_id'          => $known_pid,
					'expected_live_stock' => $live_int,
					'proposed_stock'      => $live_int,
					'uncounted_sales'     => 0,
					'safety_buffer'       => (int) $supplier['safety_buffer'],
					'pool_breakdown'      => array( 'missing_from_feed' => true ),
					'flags'               => array( 'missing_row' ),
					'calculation_reason'  => __( 'Product was absent from this supplier file. Live stock preserved (missing rows never default to zero).', 'stockops' ),
					'evaluated_at'        => $now_utc,
					'status'              => 'pending',
				)
			);
			++$created_items;
			++$flagged_count;
		}

		$final_status = ( $created_items > 0 && count( $auto_approve ) < $created_items ) ? 'pending_review' : 'completed';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
		$wpdb->update(
			$t_runs,
			array(
				'status'       => $final_status,
				'matched_rows' => $matched_count,
				'flagged_rows' => $flagged_count,
				'finished_at'  => Security::current_utc(),
			),
			array( 'id' => $run_id ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);

		$suppliers->mark_success( $supplier_id, Security::current_utc() );

		if ( ! empty( $auto_approve ) ) {
			$commit_service = new StockCommitService();
			foreach ( $auto_approve as $rid ) {
				$commit_service->commit_item( $rid, 0 );
			}
		}

		return array(
			'ok'                   => true,
			'review_items_created' => $created_items,
			'matched_rows'         => $matched_count,
			'flagged_rows'         => $flagged_count,
		);
	}

	/**
	 * Convenience helper to validate, parse all batches, and evaluate a feed synchronously
	 * (used for small manual uploads or unit/integration testing).
	 *
	 * @param int         $supplier_id      Supplier ID.
	 * @param string      $file_hash        SHA-256 hash.
	 * @param string      $file_path_rel    Relative filename inside private storage.
	 * @param string|null $source_timestamp Optional UTC source timestamp.
	 * @return array<string, mixed>
	 */
	public function run_synchronously( int $supplier_id, string $file_hash, string $file_path_rel, ?string $source_timestamp = null ): array {
		$run_id     = $this->create_run( $supplier_id, $file_hash, $file_path_rel, $source_timestamp );
		$validation = $this->start_and_validate_run( $run_id );

		if ( empty( $validation['ok'] ) ) {
			return array(
				'ok'     => false,
				'run_id' => $run_id,
				'status' => 'blocked',
				'reason' => $validation['reason'] ?? '',
			);
		}

		$offset = 0;
		$limit  = 200;
		do {
			$batch   = $this->parse_batch( $run_id, $offset, $limit );
			$offset += $limit;
		} while ( ! empty( $batch['has_more'] ) );

		$eval = $this->evaluate_run( $run_id );

		return array(
			'ok'                   => (bool) $eval['ok'],
			'run_id'               => $run_id,
			'status'               => 'evaluated',
			'review_items_created' => $eval['review_items_created'],
			'matched_rows'         => $eval['matched_rows'],
			'flagged_rows'         => $eval['flagged_rows'],
		);
	}

	/**
	 * Approve selected review items and optionally commit immediately (or via caller batch).
	 *
	 * @param int[] $review_ids  Review item IDs.
	 * @param int   $operator_id WP user ID.
	 * @param bool  $commit_now  Whether to commit synchronously.
	 * @return array<string, int> Summary counts.
	 */
	public function approve_items( array $review_ids, int $operator_id, bool $commit_now = true ): array {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );

		$counts = array(
			'approved'       => 0,
			'committed'      => 0,
			'stale_conflict' => 0,
			'blocked'        => 0,
			'skipped'        => 0,
		);

		$commit_service = new StockCommitService();

		foreach ( array_unique( array_map( 'absint', $review_ids ) ) as $rid ) {
			if ( $rid <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					SET status = 'approved', decided_by = %d, decided_at = %s
					WHERE id = %d AND status IN ('pending', 'approved')",
					$t_review,
					$operator_id,
					Security::current_utc(),
					$rid
				)
			);

			if ( false === $updated || 0 === $updated ) {
				++$counts['skipped'];
				continue;
			}

			++$counts['approved'];

			if ( $commit_now ) {
				$res    = $commit_service->commit_item( $rid, $operator_id );
				$status = $res['status'];
				if ( 'committed' === $status ) {
					++$counts['committed'];
				} elseif ( 'stale_conflict' === $status ) {
					++$counts['stale_conflict'];
					$this->recalculate_item( $rid );
				} elseif ( in_array( $status, array( 'blocked', 'lock_unavailable' ), true ) ) {
					++$counts['blocked'];
				} else {
					++$counts['skipped'];
				}
			}
		}

		return $counts;
	}

	/**
	 * Reject selected review items without altering live stock.
	 *
	 * @param int[] $review_ids  Review item IDs.
	 * @param int   $operator_id WP user ID.
	 */
	public function reject_items( array $review_ids, int $operator_id ): int {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );
		$rejected = 0;

		foreach ( array_unique( array_map( 'absint', $review_ids ) ) as $rid ) {
			if ( $rid <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
			$affected = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i
					SET status = 'rejected', decided_by = %d, decided_at = %s
					WHERE id = %d AND status IN ('pending', 'approved', 'stale_conflict')",
					$t_review,
					$operator_id,
					Security::current_utc(),
					$rid
				)
			);

			if ( $affected > 0 ) {
				++$rejected;
			}
		}

		return $rejected;
	}

	/**
	 * Resolve an ambiguous `unconfirmed_sale` item by confirming whether the supplier
	 * already counted the pending local sales or has not yet processed them.
	 *
	 * @param int  $review_item_id        Review item ID.
	 * @param bool $supplier_counted_sale True if supplier already deducted the sale(s).
	 * @param int  $operator_id           WP User ID.
	 */
	public function confirm_sale_resolution( int $review_item_id, bool $supplier_counted_sale, int $operator_id ): bool {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$item = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t_review, $review_item_id ),
			ARRAY_A
		);

		if ( ! is_array( $item ) ) {
			return false;
		}

		$breakdown = json_decode( (string) ( $item['pool_breakdown_json'] ?? '{}' ), true );
		$breakdown = is_array( $breakdown ) ? $breakdown : array();
		$eval      = is_array( $breakdown['current_supplier_eval'] ?? null ) ? $breakdown['current_supplier_eval'] : array();
		$event_ids = array_map( 'intval', (array) ( $breakdown['unconfirmed_event_ids'] ?? array() ) );
		$reported  = (int) ( $breakdown['reported_qty'] ?? 0 );

		$product_id  = (int) $item['product_id'];
		$supplier_id = (int) $item['supplier_id'];
		$pool_id     = (int) $item['pool_id'];

		if ( $supplier_counted_sale && ! empty( $event_ids ) ) {
			( new OrderEventRecorder() )->confirm_events_for_pool(
				$event_ids,
				$pool_id,
				$supplier_id,
				'operator',
				$operator_id
			);
		}

		// Recompute pool total with the operator's confirmation choice.
		$suppliers  = new SupplierRepository();
		$supplier   = $suppliers->find( $supplier_id );
		$pools_repo = new PoolRepository();
		$calculator = new StockCalculator();
		$orders     = new OrderEventRecorder();

		$pool_avail = $supplier_counted_sale
			? (int) ( $eval['if_sale_counted'] ?? max( 0, $reported - (int) $item['safety_buffer'] ) )
			: (int) ( $eval['if_sale_uncounted'] ?? max( 0, $reported - (int) $item['uncounted_sales'] - (int) $item['safety_buffer'] ) );

		$new_proposed = $pool_avail;
		if ( null !== $supplier ) {
			$pool_entries = $this->collect_product_pool_entries(
				$product_id,
				$supplier,
				$pool_avail,
				$reported,
				'',
				$pools_repo,
				$suppliers,
				$calculator,
				$orders
			);
			$agg          = $calculator->aggregate_pools( $pool_entries );
			$new_proposed = (int) $agg['total'];
		}

		// Record supplier baseline now that the ambiguity is resolved.
		$run = $this->get_run( (int) $item['run_id'] );
		if ( null !== $run ) {
			$this->upsert_supplier_product_state(
				$supplier_id,
				$product_id,
				$reported,
				(string) $run['file_hash'],
				$run['source_timestamp'] ? (string) $run['source_timestamp'] : null,
				(int) $item['run_id']
			);
		}

		$flags = json_decode( (string) ( $item['flags_json'] ?? '[]' ), true );
		$flags = is_array( $flags ) ? array_values( array_diff( $flags, array( 'unconfirmed_sale' ) ) ) : array();

		$new_reason = $supplier_counted_sale
			? sprintf(
				/* translators: %d: confirmed target stock */
				__( 'Operator confirmed supplier counted pending sale(s). Proposed stock set to %d.', 'stockops' ),
				$new_proposed
			)
			: sprintf(
				/* translators: %d: adjusted target stock */
				__( 'Operator confirmed supplier has NOT counted pending sale(s). Local deduction kept; proposed stock set to %d.', 'stockops' ),
				$new_proposed
			);

		$product   = wc_get_product( $product_id );
		$live_qty  = $product instanceof \WC_Product ? $product->get_stock_quantity() : $item['expected_live_stock'];
		$live_int  = null !== $live_qty ? (int) $live_qty : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$wpdb->update(
			$t_review,
			array(
				'expected_live_stock' => $live_int,
				'proposed_stock'      => $new_proposed,
				'uncounted_sales'     => $supplier_counted_sale ? 0 : (int) $item['uncounted_sales'],
				'flags_json'          => (string) wp_json_encode( $flags ),
				'calculation_reason'  => $new_reason,
				'evaluated_at'        => Security::current_utc(),
				'status'              => 'pending',
			),
			array( 'id' => $review_item_id ),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		( new AuditLogger() )->log(
			array(
				'review_item_id' => $review_item_id,
				'run_id'         => (int) $item['run_id'],
				'product_id'     => $product_id,
				'operator_id'    => $operator_id,
				'previous_stock' => $live_int,
				'new_stock'      => $new_proposed,
				'inputs'         => array(
					'supplier_counted_sale' => $supplier_counted_sale,
					'confirmed_events'      => $event_ids,
				),
				'result'         => 'confirmed_sale',
			)
		);

		return true;
	}

	/**
	 * Recalculate a review item (e.g. after a `stale_conflict`) against live WooCommerce stock
	 * and latest order events.
	 *
	 * @param int $review_item_id Review item ID.
	 */
	public function recalculate_item( int $review_item_id ): bool {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$item = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t_review, $review_item_id ),
			ARRAY_A
		);

		if ( ! is_array( $item ) ) {
			return false;
		}

		$product_id  = (int) $item['product_id'];
		$supplier_id = (int) $item['supplier_id'];
		$pool_id     = (int) $item['pool_id'];

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
		clean_post_cache( $product_id );

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}

		$live_qty = $product->get_stock_quantity();
		$live_int = null !== $live_qty ? (int) $live_qty : 0;

		$breakdown = json_decode( (string) ( $item['pool_breakdown_json'] ?? '{}' ), true );
		$breakdown = is_array( $breakdown ) ? $breakdown : array();
		$reported  = (int) ( $breakdown['reported_qty'] ?? $item['proposed_stock'] );

		$suppliers  = new SupplierRepository();
		$supplier   = $suppliers->find( $supplier_id );
		$orders     = new OrderEventRecorder();
		$calculator = new StockCalculator();
		$pools_repo = new PoolRepository();

		$unconfirmed = $order_recorder_info = $orders->get_unconfirmed_sales_for_pool( $product_id, $pool_id );
		$pool_avail  = $calculator->calculate_pool_available(
			$reported,
			$unconfirmed['net_qty'],
			(int) $item['safety_buffer']
		);

		$proposed = $pool_avail;
		if ( null !== $supplier ) {
			$pool_entries = $this->collect_product_pool_entries(
				$product_id,
				$supplier,
				$pool_avail,
				$reported,
				'',
				$pools_repo,
				$suppliers,
				$calculator,
				$orders
			);
			$agg      = $calculator->aggregate_pools( $pool_entries );
			$proposed = (int) $agg['total'];
		}

		$breakdown['unconfirmed_event_ids'] = $order_recorder_info['event_ids'];
		$breakdown['unconfirmed_order_ids'] = $order_recorder_info['order_ids'];

		$reason = sprintf(
			/* translators: 1: reported qty, 2: uncounted sales, 3: safety buffer, 4: recalculated stock */
			__( 'Recalculated against latest orders: Reported %1$d − Uncounted Sales %2$d − Buffer %3$d = %4$d.', 'stockops' ),
			$reported,
			$unconfirmed['net_qty'],
			(int) $item['safety_buffer'],
			$proposed
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$wpdb->update(
			$t_review,
			array(
				'expected_live_stock' => $live_int,
				'proposed_stock'      => $proposed,
				'uncounted_sales'     => (int) $unconfirmed['net_qty'],
				'pool_breakdown_json' => (string) wp_json_encode( $breakdown ),
				'calculation_reason'  => $reason,
				'evaluated_at'        => Security::current_utc(),
				'status'              => 'pending',
			),
			array( 'id' => $review_item_id ),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		return true;
	}

	/**
	 * Return a feed run row by ID.
	 *
	 * @param int $run_id Run ID.
	 * @return array<string, mixed>|null
	 */
	public function get_run( int $run_id ): ?array {
		global $wpdb;
		$t_runs = SchemaManager::table( 'feed_runs' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t_runs, $run_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Collect pool entries for a product across the current supplier's pool (including peer feeds in shared pool)
	 * plus other independent pools that also supply this product.
	 *
	 * @param int                  $product_id       Product ID.
	 * @param array<string, mixed> $current_supplier Current supplier row.
	 * @param int                  $current_avail    Evaluated available stock for current supplier.
	 * @param int                  $current_reported Current reported qty.
	 * @param string               $current_reason   Evaluation reason.
	 * @param PoolRepository       $pools_repo       Pool repository.
	 * @param SupplierRepository   $suppliers_repo   Supplier repository.
	 * @param StockCalculator      $calculator       Stock calculator.
	 * @param OrderEventRecorder   $orders           Order recorder.
	 * @return array<int, array<string, mixed>>
	 */
	private function collect_product_pool_entries(
		int $product_id,
		array $current_supplier,
		int $current_avail,
		int $current_reported,
		string $current_reason,
		PoolRepository $pools_repo,
		SupplierRepository $suppliers_repo,
		StockCalculator $calculator,
		OrderEventRecorder $orders
	): array {
		global $wpdb;
		$t_state = SchemaManager::table( 'supplier_product_state' );
		$t_supp  = SchemaManager::table( 'suppliers' );
		$t_pools = SchemaManager::table( 'source_pools' );

		$curr_supp_id = (int) $current_supplier['id'];
		$curr_pool_id = (int) $current_supplier['pool_id'];

		$entries = array(
			array(
				'pool_id'                   => $curr_pool_id,
				'pool_name'                 => (string) ( $current_supplier['pool_name'] ?? 'Pool #' . $curr_pool_id ),
				'supplier_id'               => $curr_supp_id,
				'supplier_name'             => (string) $current_supplier['name'],
				'authoritative_supplier_id' => (int) ( $current_supplier['authoritative_supplier_id'] ?? $curr_supp_id ),
				'available'                 => $current_avail,
				'reported_qty'              => $current_reported,
				'reason'                    => $current_reason,
			),
		);

		// Load other active supplier baselines for this product across same or independent pools.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps tables.
		$other_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT st.supplier_id, st.last_reported_qty, s.name AS supplier_name, s.pool_id, s.safety_buffer,
					p.name AS pool_name, p.authoritative_supplier_id
				FROM %i st
				INNER JOIN %i s ON s.id = st.supplier_id AND s.is_active = 1
				INNER JOIN %i p ON p.id = s.pool_id
				WHERE st.product_id = %d AND st.supplier_id != %d',
				$t_state,
				$t_supp,
				$t_pools,
				$product_id,
				$curr_supp_id
			),
			ARRAY_A
		);

		if ( is_array( $other_rows ) ) {
			foreach ( $other_rows as $other ) {
				$o_pool_id  = (int) $other['pool_id'];
				$uncounted  = $orders->get_unconfirmed_sales_for_pool( $product_id, $o_pool_id );
				$o_avail    = $calculator->calculate_pool_available(
					(int) $other['last_reported_qty'],
					$uncounted['net_qty'],
					(int) $other['safety_buffer']
				);

				$entries[] = array(
					'pool_id'                   => $o_pool_id,
					'pool_name'                 => (string) $other['pool_name'],
					'supplier_id'               => (int) $other['supplier_id'],
					'supplier_name'             => (string) $other['supplier_name'],
					'authoritative_supplier_id' => (int) ( $other['authoritative_supplier_id'] ?? 0 ),
					'available'                 => $o_avail,
					'reported_qty'              => (int) $other['last_reported_qty'],
					'reason'                    => '',
				);
			}
		}

		return $entries;
	}

	/**
	 * Fetch prior supplier-product baseline row if present.
	 *
	 * @param int $supplier_id Supplier ID.
	 * @param int $product_id  Product ID.
	 * @return array<string, mixed>|null
	 */
	private function get_supplier_product_state( int $supplier_id, int $product_id ): ?array {
		global $wpdb;
		$t_state = SchemaManager::table( 'supplier_product_state' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps state table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE supplier_id = %d AND product_id = %d',
				$t_state,
				$supplier_id,
				$product_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Upsert supplier-product baseline state.
	 *
	 * @param int         $supplier_id      Supplier ID.
	 * @param int         $product_id       Product ID.
	 * @param int         $reported_qty     Reported quantity.
	 * @param string      $file_hash        File hash.
	 * @param string|null $source_timestamp Source timestamp UTC.
	 * @param int         $run_id           Run ID.
	 */
	private function upsert_supplier_product_state(
		int $supplier_id,
		int $product_id,
		int $reported_qty,
		string $file_hash,
		?string $source_timestamp,
		int $run_id
	): void {
		global $wpdb;
		$t_state = SchemaManager::table( 'supplier_product_state' );
		$now     = Security::current_utc();

		$existing = $this->get_supplier_product_state( $supplier_id, $product_id );
		if ( null === $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps runs table.
		$wpdb->insert(
				$t_state,
				array(
					'supplier_id'           => $supplier_id,
					'product_id'            => $product_id,
					'last_reported_qty'     => $reported_qty,
					'last_file_hash'        => $file_hash,
					'last_source_timestamp' => $source_timestamp,
					'last_seen_run_id'      => $run_id,
					'updated_at'            => $now,
				),
				array( '%d', '%d', '%d', '%s', '%s', '%d', '%s' )
			);
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps state table.
		$wpdb->update(
			$t_state,
			array(
				'last_reported_qty'     => $reported_qty,
				'last_file_hash'        => $file_hash,
				'last_source_timestamp' => $source_timestamp,
				'last_seen_run_id'      => $run_id,
				'updated_at'            => $now,
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%d', '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Return product IDs previously seen for this supplier.
	 *
	 * @param int $supplier_id Supplier ID.
	 * @return int[]
	 */
	private function get_known_supplier_products( int $supplier_id ): array {
		global $wpdb;
		$t_state = SchemaManager::table( 'supplier_product_state' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps state table.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT product_id FROM %i WHERE supplier_id = %d',
				$t_state,
				$supplier_id
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Insert a review queue item row.
	 *
	 * @param array<string, mixed> $data Review item attributes.
	 */
	private function insert_review_item( array $data ): int {
		global $wpdb;
		$t_review = SchemaManager::table( 'review_items' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps runs table.
		$wpdb->insert(
			$t_review,
			array(
				'run_id'              => (int) $data['run_id'],
				'supplier_id'         => (int) $data['supplier_id'],
				'pool_id'             => (int) $data['pool_id'],
				'product_id'          => (int) $data['product_id'],
				'expected_live_stock' => $data['expected_live_stock'],
				'proposed_stock'      => (int) $data['proposed_stock'],
				'uncounted_sales'     => (int) $data['uncounted_sales'],
				'safety_buffer'       => (int) $data['safety_buffer'],
				'pool_breakdown_json' => (string) wp_json_encode( $data['pool_breakdown'] ?? array() ),
				'flags_json'          => (string) wp_json_encode( $data['flags'] ?? array() ),
				'calculation_reason'  => (string) $data['calculation_reason'],
				'evaluated_at'        => (string) $data['evaluated_at'],
				'status'              => (string) $data['status'],
				'decided_by'          => null,
				'decided_at'          => null,
			),
			array( '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Mark a feed run as blocked or failed, log audit record, and trigger alert notification.
	 *
	 * @param int                       $run_id   Run ID.
	 * @param string                    $status   `blocked` or `failed`.
	 * @param string                    $reason   Error/block reason.
	 * @param array<string, mixed>|null $supplier Optional supplier row.
	 */
	public function mark_run_failed( int $run_id, string $status, string $reason, ?array $supplier = null ): void {
		global $wpdb;
		$t_runs = SchemaManager::table( 'feed_runs' );

		$redacted = Security::redact_text( $reason );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
		$wpdb->update(
			$t_runs,
			array(
				'status'        => sanitize_key( $status ),
				'error_message' => $redacted,
				'finished_at'   => Security::current_utc(),
			),
			array( 'id' => $run_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		( new AuditLogger() )->log(
			array(
				'run_id'      => $run_id,
				'operator_id' => get_current_user_id(),
				'inputs'      => array(
					'status' => $status,
					'reason' => $redacted,
				),
				'result'      => 'blocked' === $status ? 'blocked' : 'error',
			)
		);

		if ( null !== $supplier ) {
			( new AlertNotifier() )->notify_run_issue( $supplier, $run_id, $status, $redacted );
		}
	}
}

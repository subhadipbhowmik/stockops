<?php
/**
 * Action Scheduler asynchronous job runner and per-supplier schedule manager.
 *
 * @package StockOps\Jobs
 */

declare(strict_types=1);

namespace StockOps\Jobs;

use StockOps\Commits\StockCommitService;
use StockOps\Core\Database\SchemaManager;
use StockOps\Ingestion\FeedDownloader;
use StockOps\Ingestion\PrivateStorage;
use StockOps\Review\ReviewQueueService;
use StockOps\Suppliers\SupplierRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates chunked feed fetching, parsing, evaluation, commits, and retention cleanup.
 */
final class ActionSchedulerRunner {

	public const GROUP       = 'stockops';
	public const BATCH_SIZE  = 200;
	public const COMMIT_SIZE = 50;

	/**
	 * Register Action Scheduler callbacks.
	 */
	public function register_hooks(): void {
		add_action( 'stockops_fetch_feed', array( $this, 'handle_fetch_feed' ), 10, 1 );
		add_action( 'stockops_parse_feed_batch', array( $this, 'handle_parse_feed_batch' ), 10, 2 );
		add_action( 'stockops_evaluate_run', array( $this, 'handle_evaluate_run' ), 10, 1 );
		add_action( 'stockops_commit_batch', array( $this, 'handle_commit_batch' ), 10, 2 );
		add_action( 'stockops_daily_maintenance', array( $this, 'handle_daily_maintenance' ) );

		add_action( 'init', array( $this, 'ensure_maintenance_schedule' ) );
	}

	/**
	 * Ensure daily retention cleanup job is scheduled once.
	 */
	public function ensure_maintenance_schedule(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		if ( false === as_next_scheduled_action( 'stockops_daily_maintenance', array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'stockops_daily_maintenance', array(), self::GROUP );
		}
	}

	/**
	 * Sync recurring Action Scheduler schedule for a supplier profile.
	 *
	 * @param array<string, mixed> $supplier Supplier row.
	 */
	public function sync_supplier_schedule( array $supplier ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$supplier_id = (int) $supplier['id'];
		$args        = array( 'supplier_id' => $supplier_id );

		as_unschedule_all_actions( 'stockops_fetch_feed', $args, self::GROUP );

		if ( empty( $supplier['is_active'] ) ) {
			return;
		}

		$interval = match ( (string) ( $supplier['schedule_interval'] ?? 'manual' ) ) {
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
			default      => 0,
		};

		if ( $interval > 0 && str_starts_with( (string) ( $supplier['feed_type'] ?? '' ), 'https_' ) ) {
			as_schedule_recurring_action( time() + 60, $interval, 'stockops_fetch_feed', $args, self::GROUP );
		}
	}

	/**
	 * Enqueue an immediate background fetch & parse for an HTTPS supplier feed.
	 *
	 * @param int $supplier_id Supplier ID.
	 */
	public function dispatch_fetch_now( int $supplier_id ): bool {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'stockops_fetch_feed', array( 'supplier_id' => $supplier_id ), self::GROUP );
			return true;
		}

		$this->handle_fetch_feed( $supplier_id );
		return true;
	}

	/**
	 * Enqueue parsing & evaluation for an already stored feed run (uploaded file or retry).
	 *
	 * @param int $run_id Run ID.
	 */
	public function dispatch_run_pipeline( int $run_id ): void {
		$review_service = new ReviewQueueService();
		$validation     = $review_service->start_and_validate_run( $run_id );
		if ( empty( $validation['ok'] ) ) {
			return;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'stockops_parse_feed_batch',
				array(
					'run_id' => $run_id,
					'offset' => 0,
				),
				self::GROUP
			);
			return;
		}

		$offset = 0;
		do {
			$res     = $review_service->parse_batch( $run_id, $offset, self::BATCH_SIZE );
			$offset += self::BATCH_SIZE;
		} while ( ! empty( $res['has_more'] ) );

		$review_service->evaluate_run( $run_id );
	}

	/**
	 * Enqueue approved review items for safe batched commits.
	 *
	 * @param int[] $review_ids  Review item IDs.
	 * @param int   $operator_id WP user ID.
	 */
	public function dispatch_commit_batches( array $review_ids, int $operator_id ): void {
		$clean_ids = array_values( array_unique( array_filter( array_map( 'absint', $review_ids ) ) ) );
		if ( empty( $clean_ids ) ) {
			return;
		}

		foreach ( array_chunk( $clean_ids, self::COMMIT_SIZE ) as $chunk ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action(
					'stockops_commit_batch',
					array(
						'review_ids'  => $chunk,
						'operator_id' => $operator_id,
					),
					self::GROUP
				);
			} else {
				$this->handle_commit_batch( $chunk, $operator_id );
			}
		}
	}

	/**
	 * Action Scheduler callback: fetch HTTPS feed and start parsing.
	 *
	 * @param int $supplier_id Supplier ID.
	 */
	public function handle_fetch_feed( int $supplier_id ): void {
		$suppliers = new SupplierRepository();
		$supplier  = $suppliers->find( $supplier_id );
		if ( null === $supplier || empty( $supplier['is_active'] ) ) {
			return;
		}

		$downloader = new FeedDownloader();
		$download   = $downloader->download( $supplier );

		$review = new ReviewQueueService();
		if ( empty( $download['ok'] ) ) {
			$run_id = $review->create_run( $supplier_id, str_repeat( '0', 64 ) );
			$review->mark_run_failed(
				$run_id,
				'failed',
				(string) ( $download['error'] ?? __( 'Download failed.', 'stockops' ) ),
				$supplier
			);
			return;
		}

		$run_id = $review->create_run(
			$supplier_id,
			(string) $download['file_hash'],
			(string) $download['path_rel'],
			! empty( $download['last_modified'] ) ? (string) $download['last_modified'] : null
		);

		$this->dispatch_run_pipeline( $run_id );
	}

	/**
	 * Action Scheduler callback: parse one chunk and schedule next chunk or evaluation.
	 *
	 * @param int $run_id Run ID.
	 * @param int $offset 0-based row offset.
	 */
	public function handle_parse_feed_batch( int $run_id, int $offset ): void {
		$review = new ReviewQueueService();
		$result = $review->parse_batch( $run_id, $offset, self::BATCH_SIZE );

		if ( ! empty( $result['has_more'] ) ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action(
					'stockops_parse_feed_batch',
					array(
						'run_id' => $run_id,
						'offset' => $offset + self::BATCH_SIZE,
					),
					self::GROUP
				);
				return;
			}
			$this->handle_parse_feed_batch( $run_id, $offset + self::BATCH_SIZE );
			return;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'stockops_evaluate_run', array( 'run_id' => $run_id ), self::GROUP );
		} else {
			$this->handle_evaluate_run( $run_id );
		}
	}

	/**
	 * Action Scheduler callback: evaluate parsed run into Review Queue.
	 *
	 * @param int $run_id Run ID.
	 */
	public function handle_evaluate_run( int $run_id ): void {
		( new ReviewQueueService() )->evaluate_run( $run_id );
	}

	/**
	 * Action Scheduler callback: safely commit approved review item batch.
	 *
	 * @param int[] $review_ids  Review item IDs.
	 * @param int   $operator_id WP User ID.
	 */
	public function handle_commit_batch( array $review_ids, int $operator_id ): void {
		$commit_service = new StockCommitService();
		$review_service = new ReviewQueueService();

		foreach ( $review_ids as $rid ) {
			$res = $commit_service->commit_item( (int) $rid, $operator_id );
			if ( 'stale_conflict' === $res['status'] ) {
				$review_service->recalculate_item( (int) $rid );
			}
		}
	}

	/**
	 * Daily retention cleanup for staging rows, old private feed files, and aged audit logs.
	 */
	public function handle_daily_maintenance(): void {
		global $wpdb;

		$row_days   = max( 7, (int) get_option( 'stockops_feed_row_retention_days', 60 ) );
		$audit_days = max( 30, (int) get_option( 'stockops_audit_retention_days', 365 ) );

		PrivateStorage::purge_expired_files( $row_days );

		$t_runs  = SchemaManager::table( 'feed_runs' );
		$t_rows  = SchemaManager::table( 'feed_rows' );
		$t_audit = SchemaManager::table( 'audit_logs' );

		$row_cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( $row_days * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table cleanup.
		$old_run_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE started_at < %s',
				$t_runs,
				$row_cutoff
			)
		);

		if ( ! empty( $old_run_ids ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $old_run_ids ), '%d' ) );
			$params       = array_merge( array( $t_rows ), array_map( 'intval', $old_run_ids ) );
			$sql          = "DELETE FROM %i WHERE run_id IN ({$placeholders})";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom StockOps table cleanup with fixed integer placeholders.
			$wpdb->query( $wpdb->prepare( $sql, $params ) );
		}

		$audit_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $audit_days * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps table cleanup.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s',
				$t_audit,
				$audit_cutoff
			)
		);
	}
}

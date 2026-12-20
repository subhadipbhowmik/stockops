<?php
/**
 * Database schema installer and versioned upgrade manager.
 *
 * @package StockOps\Core\Database
 */

declare(strict_types=1);

namespace StockOps\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades StockOps custom database tables via dbDelta().
 */
final class SchemaManager {

	/**
	 * Return the full prefixed table name for a StockOps table key.
	 *
	 * @param string $name Short table name without prefix.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'stockops_' . $name;
	}

	/**
	 * Return all StockOps table names.
	 *
	 * @return string[]
	 */
	public static function all_tables(): array {
		return array(
			self::table( 'source_pools' ),
			self::table( 'suppliers' ),
			self::table( 'feed_runs' ),
			self::table( 'feed_rows' ),
			self::table( 'supplier_product_state' ),
			self::table( 'order_events' ),
			self::table( 'order_confirmations' ),
			self::table( 'review_items' ),
			self::table( 'audit_logs' ),
		);
	}

	/**
	 * Run schema installation/migration if stored version differs from current.
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( 'stockops_db_version', '' );
		if ( STOCKOPS_DB_VERSION !== $installed ) {
			self::install();
		}
	}

	/**
	 * Install or upgrade all custom tables idempotently using dbDelta().
	 */
	public static function install(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$charset = $wpdb->get_charset_collate();

		$t_pools    = self::table( 'source_pools' );
		$t_supp     = self::table( 'suppliers' );
		$t_runs     = self::table( 'feed_runs' );
		$t_rows     = self::table( 'feed_rows' );
		$t_state    = self::table( 'supplier_product_state' );
		$t_orders   = self::table( 'order_events' );
		$t_confirms = self::table( 'order_confirmations' );
		$t_review   = self::table( 'review_items' );
		$t_audit    = self::table( 'audit_logs' );

		$sql = "
CREATE TABLE {$t_pools} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	pool_key VARCHAR(100) NOT NULL,
	name VARCHAR(191) NOT NULL,
	authoritative_supplier_id BIGINT(20) UNSIGNED NULL,
	created_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY uniq_pool_key (pool_key),
	KEY idx_auth_supplier (authoritative_supplier_id)
) {$charset};

CREATE TABLE {$t_supp} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	pool_id BIGINT(20) UNSIGNED NOT NULL,
	name VARCHAR(191) NOT NULL,
	feed_type VARCHAR(32) NOT NULL DEFAULT 'upload_csv',
	feed_url TEXT NULL,
	column_map_json LONGTEXT NOT NULL,
	schedule_interval VARCHAR(32) NOT NULL DEFAULT 'manual',
	safety_buffer INT(11) NOT NULL DEFAULT 0,
	freshness_limit_hours INT(11) NOT NULL DEFAULT 48,
	swing_threshold_pct INT(11) NOT NULL DEFAULT 50,
	min_row_ratio_pct INT(11) NOT NULL DEFAULT 50,
	auto_commit_clean TINYINT(1) NOT NULL DEFAULT 0,
	is_active TINYINT(1) NOT NULL DEFAULT 1,
	last_success_at DATETIME NULL,
	created_at DATETIME NOT NULL,
	updated_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	KEY idx_pool_id (pool_id),
	KEY idx_active_schedule (is_active, schedule_interval)
) {$charset};

CREATE TABLE {$t_runs} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	supplier_id BIGINT(20) UNSIGNED NOT NULL,
	file_hash CHAR(64) NOT NULL,
	file_path_rel VARCHAR(255) NULL,
	source_timestamp DATETIME NULL,
	status VARCHAR(32) NOT NULL DEFAULT 'queued',
	total_rows INT(10) UNSIGNED NOT NULL DEFAULT 0,
	matched_rows INT(10) UNSIGNED NOT NULL DEFAULT 0,
	flagged_rows INT(10) UNSIGNED NOT NULL DEFAULT 0,
	error_message TEXT NULL,
	started_at DATETIME NOT NULL,
	finished_at DATETIME NULL,
	PRIMARY KEY  (id),
	KEY idx_supplier_status (supplier_id, status),
	KEY idx_file_hash (file_hash),
	KEY idx_started_at (started_at)
) {$charset};

CREATE TABLE {$t_rows} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	run_id BIGINT(20) UNSIGNED NOT NULL,
	line_number INT(10) UNSIGNED NOT NULL,
	raw_identifier VARCHAR(191) NOT NULL,
	identifier_type VARCHAR(32) NOT NULL DEFAULT 'sku',
	product_id BIGINT(20) UNSIGNED NULL,
	reported_qty INT(11) NOT NULL DEFAULT 0,
	order_ref VARCHAR(100) NULL,
	pool_override VARCHAR(100) NULL,
	row_status VARCHAR(32) NOT NULL DEFAULT 'matched',
	processed_batch TINYINT(1) NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	KEY idx_run_status (run_id, row_status),
	KEY idx_run_product (run_id, product_id),
	KEY idx_raw_identifier (raw_identifier)
) {$charset};

CREATE TABLE {$t_state} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	supplier_id BIGINT(20) UNSIGNED NOT NULL,
	product_id BIGINT(20) UNSIGNED NOT NULL,
	last_reported_qty INT(11) NOT NULL DEFAULT 0,
	last_file_hash CHAR(64) NOT NULL,
	last_source_timestamp DATETIME NULL,
	last_seen_run_id BIGINT(20) UNSIGNED NOT NULL,
	updated_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY uniq_supplier_product (supplier_id, product_id),
	KEY idx_product_id (product_id)
) {$charset};

CREATE TABLE {$t_orders} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	idempotency_key VARCHAR(128) NOT NULL,
	order_id BIGINT(20) UNSIGNED NOT NULL,
	order_item_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	product_id BIGINT(20) UNSIGNED NOT NULL,
	event_type VARCHAR(32) NOT NULL,
	qty_delta INT(11) NOT NULL,
	occurred_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY uniq_idempotency (idempotency_key),
	KEY idx_product_occurred (product_id, occurred_at),
	KEY idx_order_id (order_id)
) {$charset};

CREATE TABLE {$t_confirms} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	order_event_id BIGINT(20) UNSIGNED NOT NULL,
	pool_id BIGINT(20) UNSIGNED NOT NULL,
	supplier_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	confirmed_by VARCHAR(32) NOT NULL DEFAULT 'operator',
	confirmed_by_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	confirmed_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY uniq_event_pool (order_event_id, pool_id),
	KEY idx_pool_id (pool_id)
) {$charset};

CREATE TABLE {$t_review} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	run_id BIGINT(20) UNSIGNED NOT NULL,
	supplier_id BIGINT(20) UNSIGNED NOT NULL,
	pool_id BIGINT(20) UNSIGNED NOT NULL,
	product_id BIGINT(20) UNSIGNED NOT NULL,
	expected_live_stock INT(11) NULL,
	proposed_stock INT(11) NOT NULL DEFAULT 0,
	uncounted_sales INT(11) NOT NULL DEFAULT 0,
	safety_buffer INT(11) NOT NULL DEFAULT 0,
	pool_breakdown_json LONGTEXT NULL,
	flags_json TEXT NULL,
	calculation_reason TEXT NOT NULL,
	evaluated_at DATETIME NOT NULL,
	status VARCHAR(32) NOT NULL DEFAULT 'pending',
	decided_by BIGINT(20) UNSIGNED NULL,
	decided_at DATETIME NULL,
	PRIMARY KEY  (id),
	KEY idx_status_run (status, run_id),
	KEY idx_product_status (product_id, status),
	KEY idx_supplier_pool (supplier_id, pool_id)
) {$charset};

CREATE TABLE {$t_audit} (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	review_item_id BIGINT(20) UNSIGNED NULL,
	run_id BIGINT(20) UNSIGNED NULL,
	product_id BIGINT(20) UNSIGNED NULL,
	operator_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	previous_stock INT(11) NULL,
	new_stock INT(11) NULL,
	inputs_json LONGTEXT NULL,
	result VARCHAR(32) NOT NULL,
	created_at DATETIME NOT NULL,
	PRIMARY KEY  (id),
	KEY idx_product_created (product_id, created_at),
	KEY idx_result_created (result, created_at)
) {$charset};
";

		dbDelta( $sql );
		update_option( 'stockops_db_version', STOCKOPS_DB_VERSION, false );
	}

	/**
	 * Drop all custom StockOps tables (used only when opted in on uninstall).
	 */
	public static function drop_all(): void {
		global $wpdb;

		foreach ( self::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Uninstall cleanup of StockOps custom tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}
}

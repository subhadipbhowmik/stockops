<?php
/**
 * Plugin activation handler.
 *
 * @package StockOps\Core
 */

declare(strict_types=1);

namespace StockOps\Core;

use StockOps\Core\Database\SchemaManager;
use StockOps\Ingestion\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Sets up database tables, capabilities, private storage, and safe default options.
 */
final class Activator {

	/**
	 * Run on plugin activation.
	 */
	public static function activate(): void {
		SchemaManager::install();
		Capabilities::grant_default_caps();
		PrivateStorage::ensure_protected_directory();
		self::seed_default_options();
	}

	/**
	 * Seed default plugin options without overwriting user settings.
	 */
	private static function seed_default_options(): void {
		add_option( 'stockops_read_only_mode', 0 );
		add_option( 'stockops_default_safety_buffer', 0 );
		add_option( 'stockops_default_freshness_hours', 48 );
		add_option( 'stockops_default_swing_pct', 50 );
		add_option( 'stockops_default_min_row_ratio_pct', 50 );
		add_option( 'stockops_alert_email', get_option( 'admin_email', '' ) );
		add_option( 'stockops_enable_email_alerts', 1 );
		add_option( 'stockops_feed_row_retention_days', 60 );
		add_option( 'stockops_audit_retention_days', 365 );
		add_option( 'stockops_custom_identifier_meta_keys', array( '_stockops_supplier_code', '_stockops_gtin', '_stockops_isbn' ) );
		add_option( 'stockops_delete_data_on_uninstall', 0 );
	}
}

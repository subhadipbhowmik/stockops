<?php
/**
 * Clean uninstall script. Only removes data when explicitly opted in by an administrator.
 *
 * @package StockOps
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! (bool) get_option( 'stockops_delete_data_on_uninstall', false ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
if ( ! defined( 'STOCKOPS_DIR' ) ) {
	define( 'STOCKOPS_DIR', __DIR__ . '/' );
}
\StockOps\Autoloader::register();

\StockOps\Core\Database\SchemaManager::drop_all();
\StockOps\Core\Capabilities::revoke_default_caps();
\StockOps\Ingestion\PrivateStorage::purge_all_files();

$stockops_options = array(
	'stockops_db_version',
	'stockops_read_only_mode',
	'stockops_default_safety_buffer',
	'stockops_default_freshness_hours',
	'stockops_default_swing_pct',
	'stockops_default_min_row_ratio_pct',
	'stockops_alert_email',
	'stockops_enable_email_alerts',
	'stockops_feed_row_retention_days',
	'stockops_audit_retention_days',
	'stockops_custom_identifier_meta_keys',
	'stockops_delete_data_on_uninstall',
	'stockops_guide_dismissed',
);

foreach ( $stockops_options as $stockops_opt ) {
	delete_option( $stockops_opt );
}

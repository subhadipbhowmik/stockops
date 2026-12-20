<?php
/**
 * Plugin deactivation handler.
 *
 * @package StockOps\Core
 */

declare(strict_types=1);

namespace StockOps\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Unschedules background recurring actions on deactivation while preserving store data.
 */
final class Deactivator {

	/**
	 * Run on plugin deactivation.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'stockops_fetch_feed', array(), 'stockops' );
			as_unschedule_all_actions( 'stockops_daily_maintenance', array(), 'stockops' );
		}
	}
}

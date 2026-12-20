<?php
/**
 * Main plugin orchestrator.
 *
 * @package StockOps\Core
 */

declare(strict_types=1);

namespace StockOps\Core;

use StockOps\Admin\MenuController;
use StockOps\Admin\RestController;
use StockOps\Admin\SettingsController;
use StockOps\Jobs\ActionSchedulerRunner;
use StockOps\Operations\AlertNotifier;
use StockOps\Orders\OrderEventRecorder;

defined( 'ABSPATH' ) || exit;

/**
 * Boots all StockOps modules and registers WordPress/WooCommerce hooks.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 */
	private static ?self $instance = null;

	/**
	 * Whether modules have already booted.
	 */
	private bool $booted = false;

	/**
	 * Return singleton instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Wire WordPress, WooCommerce, Action Scheduler, REST, and Admin hooks.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Ensure capabilities exist even if plugin was updated without re-activation.
		if ( is_admin() ) {
			$admin = get_role( 'administrator' );
			if ( $admin instanceof \WP_Role && ! $admin->has_cap( Capabilities::MANAGE_SETTINGS ) ) {
				Capabilities::grant_default_caps();
			}
		}

		( new OrderEventRecorder() )->register_hooks();
		( new ActionSchedulerRunner() )->register_hooks();
		( new RestController() )->register_hooks();

		if ( is_admin() ) {
			( new SettingsController() )->register_hooks();
			( new MenuController() )->register_hooks();
			( new AlertNotifier() )->register_admin_notices();
		}
	}
}

<?php
/**
 * Capability definitions and role assignments.
 *
 * @package StockOps\Core
 */

declare(strict_types=1);

namespace StockOps\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Manages StockOps custom capabilities.
 */
final class Capabilities {

	public const MANAGE_SETTINGS  = 'manage_stockops_settings';
	public const MANAGE_SUPPLIERS = 'manage_stockops_suppliers';
	public const REVIEW_QUEUE     = 'review_stockops_queue';
	public const VIEW_LOGS        = 'view_stockops_logs';

	/**
	 * Return all StockOps capabilities.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::MANAGE_SETTINGS,
			self::MANAGE_SUPPLIERS,
			self::REVIEW_QUEUE,
			self::VIEW_LOGS,
		);
	}

	/**
	 * Grant default capabilities to Administrator and Shop Manager roles.
	 */
	public static function grant_default_caps(): void {
		$admin = get_role( 'administrator' );
		if ( $admin instanceof \WP_Role ) {
			foreach ( self::all() as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		$shop_manager = get_role( 'shop_manager' );
		if ( $shop_manager instanceof \WP_Role ) {
			$shop_manager->add_cap( self::MANAGE_SUPPLIERS );
			$shop_manager->add_cap( self::REVIEW_QUEUE );
			$shop_manager->add_cap( self::VIEW_LOGS );
		}
	}

	/**
	 * Remove all StockOps capabilities on full uninstall.
	 */
	public static function revoke_default_caps(): void {
		$roles = wp_roles();
		if ( ! $roles instanceof \WP_Roles ) {
			return;
		}

		foreach ( $roles->role_objects as $role ) {
			foreach ( self::all() as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}

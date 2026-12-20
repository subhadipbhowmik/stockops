<?php
/**
 * WordPress Settings API registration and sanitization for StockOps.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

namespace StockOps\Admin;

use StockOps\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers global StockOps plugin settings.
 */
final class SettingsController {

	public const OPTION_GROUP = 'stockops_settings_group';

	/**
	 * Hook into admin_init and capability filter for options.php.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter(
			'option_page_capability_' . self::OPTION_GROUP,
			static fn(): string => Capabilities::MANAGE_SETTINGS
		);
	}

	/**
	 * Register all global settings with strict sanitization callbacks.
	 */
	public function register_settings(): void {
		$bool_sanitize = static fn( $val ): int => ! empty( $val ) ? 1 : 0;

		register_setting( self::OPTION_GROUP, 'stockops_read_only_mode', array( 'sanitize_callback' => $bool_sanitize ) );
		register_setting( self::OPTION_GROUP, 'stockops_enable_email_alerts', array( 'sanitize_callback' => $bool_sanitize ) );
		register_setting( self::OPTION_GROUP, 'stockops_delete_data_on_uninstall', array( 'sanitize_callback' => $bool_sanitize ) );

		register_setting(
			self::OPTION_GROUP,
			'stockops_default_safety_buffer',
			array( 'sanitize_callback' => static fn( $v ): int => max( 0, absint( $v ) ) )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_default_freshness_hours',
			array( 'sanitize_callback' => static fn( $v ): int => max( 1, absint( $v ) ) )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_default_swing_pct',
			array( 'sanitize_callback' => static fn( $v ): int => max( 1, min( 1000, absint( $v ) ) ) )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_default_min_row_ratio_pct',
			array( 'sanitize_callback' => static fn( $v ): int => max( 0, min( 100, absint( $v ) ) ) )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_alert_email',
			array( 'sanitize_callback' => 'sanitize_email' )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_feed_row_retention_days',
			array( 'sanitize_callback' => static fn( $v ): int => max( 7, absint( $v ) ) )
		);

		register_setting(
			self::OPTION_GROUP,
			'stockops_audit_retention_days',
			array( 'sanitize_callback' => static fn( $v ): int => max( 30, absint( $v ) ) )
		);
	}
}

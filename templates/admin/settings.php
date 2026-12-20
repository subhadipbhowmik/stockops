<?php
/**
 * Clean, plain-English Settings screen for StockOps.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

use StockOps\Admin\SettingsController;

defined( 'ABSPATH' ) || exit;

( static function (): void {
	$external_filter_allows = (bool) apply_filters( 'stockops_allow_stock_writes', true, 0 );
	?>
	<div class="stockops-card">
		<div class="stockops-card-header">
			<h2><?php esc_html_e( 'Settings', 'stockops' ); ?></h2>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( SettingsController::OPTION_GROUP ); ?>

			<div class="stockops-form-grid">
				<div>
					<h3><?php esc_html_e( 'Safety Mode', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label style="font-weight:500;">
							<input type="checkbox" name="stockops_read_only_mode" value="1" <?php checked( (bool) get_option( 'stockops_read_only_mode', false ) ); ?> />
							<?php esc_html_e( 'Pause all live WooCommerce stock updates (Read-Only Mode)', 'stockops' ); ?>
						</label>
						<div class="stockops-help"><?php esc_html_e( 'Use this when testing feeds or if another inventory plugin manages your store stock.', 'stockops' ); ?></div>
					</div>

					<?php if ( ! $external_filter_allows ) : ?>
						<div class="stockops-banner stockops-banner-warning">
							<?php esc_html_e( 'Another installed plugin is currently blocking external stock writes.', 'stockops' ); ?>
						</div>
					<?php endif; ?>

					<h3><?php esc_html_e( 'Default Rules for New Suppliers', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label for="stockops-def-buf"><?php esc_html_e( 'Safety Buffer (Extra units held back)', 'stockops' ); ?></label>
						<input id="stockops-def-buf" type="number" min="0" name="stockops_default_safety_buffer" value="<?php echo esc_attr( (string) get_option( 'stockops_default_safety_buffer', 0 ) ); ?>" />
					</div>
					<div class="stockops-field">
						<label for="stockops-def-fresh"><?php esc_html_e( 'Max Feed Age Before Warning (Hours)', 'stockops' ); ?></label>
						<input id="stockops-def-fresh" type="number" min="1" name="stockops_default_freshness_hours" value="<?php echo esc_attr( (string) get_option( 'stockops_default_freshness_hours', 48 ) ); ?>" />
					</div>
					<div class="stockops-field">
						<label for="stockops-def-swing"><?php esc_html_e( 'Large Change Alert Threshold (%)', 'stockops' ); ?></label>
						<input id="stockops-def-swing" type="number" min="1" name="stockops_default_swing_pct" value="<?php echo esc_attr( (string) get_option( 'stockops_default_swing_pct', 50 ) ); ?>" />
					</div>
					<div class="stockops-field">
						<label for="stockops-def-ratio"><?php esc_html_e( 'Block Partial Files Smaller Than (% of previous file)', 'stockops' ); ?></label>
						<input id="stockops-def-ratio" type="number" min="0" max="100" name="stockops_default_min_row_ratio_pct" value="<?php echo esc_attr( (string) get_option( 'stockops_default_min_row_ratio_pct', 50 ) ); ?>" />
					</div>
				</div>

				<div>
					<h3><?php esc_html_e( 'Email Alerts', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label style="font-weight:500;">
							<input type="checkbox" name="stockops_enable_email_alerts" value="1" <?php checked( (bool) get_option( 'stockops_enable_email_alerts', 1 ) ); ?> />
							<?php esc_html_e( 'Email me if a supplier file fails or gets blocked', 'stockops' ); ?>
						</label>
					</div>
					<div class="stockops-field">
						<label for="stockops-alert-email"><?php esc_html_e( 'Alert Email Address', 'stockops' ); ?></label>
						<input id="stockops-alert-email" type="email" name="stockops_alert_email" value="<?php echo esc_attr( (string) get_option( 'stockops_alert_email', get_option( 'admin_email', '' ) ) ); ?>" />
					</div>

					<h3><?php esc_html_e( 'Cleanup & Uninstall', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label for="stockops-row-ret"><?php esc_html_e( 'Keep Uploaded Feed Files For (Days)', 'stockops' ); ?></label>
						<input id="stockops-row-ret" type="number" min="7" name="stockops_feed_row_retention_days" value="<?php echo esc_attr( (string) get_option( 'stockops_feed_row_retention_days', 60 ) ); ?>" />
					</div>
					<div class="stockops-field">
						<label for="stockops-audit-ret"><?php esc_html_e( 'Keep Change History For (Days)', 'stockops' ); ?></label>
						<input id="stockops-audit-ret" type="number" min="30" name="stockops_audit_retention_days" value="<?php echo esc_attr( (string) get_option( 'stockops_audit_retention_days', 365 ) ); ?>" />
					</div>
					<div class="stockops-field">
						<label style="font-weight:500;">
							<input type="checkbox" name="stockops_delete_data_on_uninstall" value="1" <?php checked( (bool) get_option( 'stockops_delete_data_on_uninstall', false ) ); ?> />
							<?php esc_html_e( 'Remove all StockOps data if the plugin is deleted', 'stockops' ); ?>
						</label>
					</div>
				</div>
			</div>

			<?php submit_button( __( 'Save Settings', 'stockops' ) ); ?>
		</form>
	</div>
	<?php
} )();

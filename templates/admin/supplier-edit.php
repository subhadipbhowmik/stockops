<?php
/**
 * Streamlined Add / Edit Supplier form (4 essential fields upfront, advanced options collapsible).
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$supplier     = $vars['supplier'] ?? null;
	$pools        = (array) ( $vars['pools'] ?? array() );
	$column_map   = (array) ( $vars['column_map'] ?? array() );
	$is_edit      = is_array( $supplier );
	$sup          = $is_edit ? $supplier : array();
	$sid          = (int) ( $sup['id'] ?? 0 );
	$map          = $column_map;
	$use_new_pool = ! $is_edit || empty( $pools );
	?>
	<div class="stockops-card">
		<div class="stockops-card-header">
			<h2>
				<?php
				echo $is_edit
					? esc_html__( 'Edit Supplier', 'stockops' )
					: esc_html__( 'Add New Supplier', 'stockops' );
				?>
			</h2>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=suppliers' ) ); ?>" class="button button-secondary">
				<?php esc_html_e( '<- Back to Suppliers', 'stockops' ); ?>
			</a>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="stockops_save_supplier" />
			<input type="hidden" name="supplier_id" value="<?php echo esc_attr( (string) $sid ); ?>" />
			<?php wp_nonce_field( 'stockops_save_supplier' ); ?>

			<div class="stockops-form-grid">
				<div>
					<h3><?php esc_html_e( '1. Supplier & Feed Source', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label for="stockops-supp-name"><?php esc_html_e( 'Supplier Name', 'stockops' ); ?></label>
						<input id="stockops-supp-name" type="text" name="name" value="<?php echo esc_attr( (string) ( $sup['name'] ?? '' ) ); ?>" required placeholder="e.g., Acme Wholesale" />
					</div>

					<div class="stockops-field">
						<label for="stockops-feed-type"><?php esc_html_e( 'How do you receive stock files?', 'stockops' ); ?></label>
						<select id="stockops-feed-type" name="feed_type">
							<option value="upload_csv" <?php selected( (string) ( $sup['feed_type'] ?? 'upload_csv' ), 'upload_csv' ); ?>><?php esc_html_e( 'Manual CSV Upload (most common)', 'stockops' ); ?></option>
							<option value="upload_tsv" <?php selected( (string) ( $sup['feed_type'] ?? '' ), 'upload_tsv' ); ?>><?php esc_html_e( 'Manual TSV Upload', 'stockops' ); ?></option>
							<option value="https_csv" <?php selected( (string) ( $sup['feed_type'] ?? '' ), 'https_csv' ); ?>><?php esc_html_e( 'Automatic HTTPS CSV Link', 'stockops' ); ?></option>
							<option value="https_tsv" <?php selected( (string) ( $sup['feed_type'] ?? '' ), 'https_tsv' ); ?>><?php esc_html_e( 'Automatic HTTPS TSV Link', 'stockops' ); ?></option>
						</select>
					</div>

					<div id="stockops-feed-url-wrap" class="stockops-field">
						<label for="stockops-feed-url"><?php esc_html_e( 'HTTPS Feed URL', 'stockops' ); ?></label>
						<input id="stockops-feed-url" type="url" name="feed_url" value="<?php echo esc_attr( (string) ( $sup['feed_url'] ?? '' ) ); ?>" placeholder="https://supplier.example.com/stock.csv" />
					</div>

					<div id="stockops-schedule-wrap" class="stockops-field">
						<label for="stockops-schedule"><?php esc_html_e( 'Sync Schedule', 'stockops' ); ?></label>
						<select id="stockops-schedule" name="schedule_interval">
							<option value="manual" <?php selected( (string) ( $sup['schedule_interval'] ?? 'manual' ), 'manual' ); ?>><?php esc_html_e( 'Manual only', 'stockops' ); ?></option>
							<option value="hourly" <?php selected( (string) ( $sup['schedule_interval'] ?? '' ), 'hourly' ); ?>><?php esc_html_e( 'Every hour', 'stockops' ); ?></option>
							<option value="twicedaily" <?php selected( (string) ( $sup['schedule_interval'] ?? '' ), 'twicedaily' ); ?>><?php esc_html_e( 'Twice a day', 'stockops' ); ?></option>
							<option value="daily" <?php selected( (string) ( $sup['schedule_interval'] ?? '' ), 'daily' ); ?>><?php esc_html_e( 'Once a day', 'stockops' ); ?></option>
						</select>
					</div>
				</div>

				<div>
					<h3><?php esc_html_e( '2. Warehouse & File Columns', 'stockops' ); ?></h3>
					<div class="stockops-field">
						<label><?php esc_html_e( 'Warehouse', 'stockops' ); ?></label>
						<div style="display:flex;gap:16px;margin-bottom:8px;">
							<label style="font-weight:400;display:inline-flex;align-items:center;gap:6px;">
								<input type="radio" name="pool_mode" value="new" <?php checked( $use_new_pool ); ?> />
								<?php esc_html_e( 'Separate warehouse (default)', 'stockops' ); ?>
							</label>
							<?php if ( ! empty( $pools ) ) : ?>
								<label style="font-weight:400;display:inline-flex;align-items:center;gap:6px;">
									<input type="radio" name="pool_mode" value="existing" <?php checked( ! $use_new_pool ); ?> />
									<?php esc_html_e( 'Shares an existing warehouse', 'stockops' ); ?>
								</label>
							<?php endif; ?>
						</div>

						<div id="stockops-pool-existing-wrap">
							<select name="pool_id">
								<?php foreach ( $pools as $p ) : ?>
									<option value="<?php echo esc_attr( (string) (int) $p['id'] ); ?>" <?php selected( (int) ( $sup['pool_id'] ?? 0 ), (int) $p['id'] ); ?>>
										<?php echo esc_html( (string) $p['name'] ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<div class="stockops-help"><?php esc_html_e( 'Pick the same warehouse only if another supplier already ships from the exact same physical stock.', 'stockops' ); ?></div>
						</div>

						<div id="stockops-pool-new-wrap" style="display:none;">
							<input type="text" name="new_pool_name" placeholder="<?php esc_attr_e( 'Optional warehouse name (defaults to supplier name)', 'stockops' ); ?>" />
						</div>
					</div>

					<div class="stockops-form-grid">
						<div class="stockops-field">
							<label for="stockops-col-identifier"><?php esc_html_e( 'SKU / Barcode Column Name', 'stockops' ); ?></label>
							<input id="stockops-col-identifier" type="text" name="identifier_col" value="<?php echo esc_attr( (string) ( $map['identifier_col'] ?? 'sku' ) ); ?>" required />
						</div>

						<div class="stockops-field">
							<label for="stockops-col-qty"><?php esc_html_e( 'Quantity Column Name', 'stockops' ); ?></label>
							<input id="stockops-col-qty" type="text" name="qty_col" value="<?php echo esc_attr( (string) ( $map['qty_col'] ?? 'qty' ) ); ?>" required />
						</div>
					</div>

					<div class="stockops-filter-bar" style="margin-top:4px;">
						<input id="stockops-sample-file" type="file" accept=".csv,.tsv,.txt" />
						<button id="stockops-preview-columns-btn" type="button" class="button button-secondary">
							<?php esc_html_e( 'Auto-Detect Columns (5-Row Preview)', 'stockops' ); ?>
						</button>
						<span id="stockops-preview-status" class="stockops-help" style="margin:0;"></span>
					</div>
				</div>
			</div>

			<div id="stockops-preview-table-wrap" class="stockops-table-responsive" style="margin-top:10px;"></div>

			<details class="stockops-details">
				<summary><?php esc_html_e( 'Optional Safety Rules & Advanced Columns (defaults work for most stores)', 'stockops' ); ?></summary>
				<div class="stockops-form-grid" style="margin-top:14px;">
					<div>
						<div class="stockops-field">
							<label for="stockops-id-type"><?php esc_html_e( 'Match WooCommerce Products By', 'stockops' ); ?></label>
							<select id="stockops-id-type" name="identifier_type">
								<option value="sku" <?php selected( (string) ( $map['identifier_type'] ?? 'sku' ), 'sku' ); ?>><?php esc_html_e( 'SKU (leading zeros preserved)', 'stockops' ); ?></option>
								<option value="supplier_code" <?php selected( (string) ( $map['identifier_type'] ?? '' ), 'supplier_code' ); ?>><?php esc_html_e( 'Supplier Code (_stockops_supplier_code)', 'stockops' ); ?></option>
								<option value="gtin" <?php selected( (string) ( $map['identifier_type'] ?? '' ), 'gtin' ); ?>><?php esc_html_e( 'GTIN / UPC / EAN', 'stockops' ); ?></option>
								<option value="isbn" <?php selected( (string) ( $map['identifier_type'] ?? '' ), 'isbn' ); ?>><?php esc_html_e( 'ISBN', 'stockops' ); ?></option>
							</select>
						</div>

						<div class="stockops-field">
							<label for="stockops-delimiter"><?php esc_html_e( 'Delimiter Override', 'stockops' ); ?></label>
							<select id="stockops-delimiter" name="delimiter">
								<option value="" <?php selected( (string) ( $map['delimiter'] ?? '' ), '' ); ?>><?php esc_html_e( 'Auto (CSV comma / TSV tab)', 'stockops' ); ?></option>
								<option value="," <?php selected( (string) ( $map['delimiter'] ?? '' ), ',' ); ?>><?php esc_html_e( 'Comma (,)', 'stockops' ); ?></option>
								<option value="tab" <?php selected( (string) ( $map['delimiter'] ?? '' ), "\t" ); ?>><?php esc_html_e( 'Tab (\t)', 'stockops' ); ?></option>
								<option value=";" <?php selected( (string) ( $map['delimiter'] ?? '' ), ';' ); ?>><?php esc_html_e( 'Semicolon (;)', 'stockops' ); ?></option>
							</select>
						</div>

						<div class="stockops-field">
							<label for="stockops-col-timestamp"><?php esc_html_e( 'Timestamp Column (Optional)', 'stockops' ); ?></label>
							<input id="stockops-col-timestamp" type="text" name="timestamp_col" value="<?php echo esc_attr( (string) ( $map['timestamp_col'] ?? '' ) ); ?>" placeholder="updated_at" />
						</div>

						<div class="stockops-field">
							<label for="stockops-col-order-ref"><?php esc_html_e( 'Confirmed Order ID Column (Optional)', 'stockops' ); ?></label>
							<input id="stockops-col-order-ref" type="text" name="order_ref_col" value="<?php echo esc_attr( (string) ( $map['order_ref_col'] ?? '' ) ); ?>" placeholder="confirmed_order_id" />
						</div>

						<div class="stockops-field">
							<label for="stockops-col-pool"><?php esc_html_e( 'Warehouse Column (Optional)', 'stockops' ); ?></label>
							<input id="stockops-col-pool" type="text" name="pool_col" value="<?php echo esc_attr( (string) ( $map['pool_col'] ?? '' ) ); ?>" placeholder="warehouse" />
						</div>
					</div>

					<div>
						<div class="stockops-form-grid">
							<div class="stockops-field">
								<label for="stockops-buffer"><?php esc_html_e( 'Safety Buffer (Units)', 'stockops' ); ?></label>
								<input id="stockops-buffer" type="number" min="0" name="safety_buffer" value="<?php echo esc_attr( (string) ( $sup['safety_buffer'] ?? get_option( 'stockops_default_safety_buffer', 0 ) ) ); ?>" />
							</div>
							<div class="stockops-field">
								<label for="stockops-freshness"><?php esc_html_e( 'Max Feed Age (Hours)', 'stockops' ); ?></label>
								<input id="stockops-freshness" type="number" min="1" name="freshness_limit_hours" value="<?php echo esc_attr( (string) ( $sup['freshness_limit_hours'] ?? get_option( 'stockops_default_freshness_hours', 48 ) ) ); ?>" />
							</div>
							<div class="stockops-field">
								<label for="stockops-swing"><?php esc_html_e( 'Large Change Alert (%)', 'stockops' ); ?></label>
								<input id="stockops-swing" type="number" min="1" max="1000" name="swing_threshold_pct" value="<?php echo esc_attr( (string) ( $sup['swing_threshold_pct'] ?? get_option( 'stockops_default_swing_pct', 50 ) ) ); ?>" />
							</div>
							<div class="stockops-field">
								<label for="stockops-min-ratio"><?php esc_html_e( 'Block Partial Files Below (%)', 'stockops' ); ?></label>
								<input id="stockops-min-ratio" type="number" min="0" max="100" name="min_row_ratio_pct" value="<?php echo esc_attr( (string) ( $sup['min_row_ratio_pct'] ?? get_option( 'stockops_default_min_row_ratio_pct', 50 ) ) ); ?>" />
							</div>
						</div>

						<div class="stockops-field">
							<label style="font-weight:500;">
								<input type="checkbox" name="make_authoritative" value="1" <?php checked( $is_edit && (int) ( $sup['authoritative_supplier_id'] ?? 0 ) === $sid ); ?> />
								<?php esc_html_e( 'Primary feed if sharing a warehouse', 'stockops' ); ?>
							</label>
						</div>

						<div class="stockops-field">
							<label style="font-weight:500;">
								<input type="checkbox" name="is_active" value="1" <?php checked( ! $is_edit || ! empty( $sup['is_active'] ) ); ?> />
								<?php esc_html_e( 'Active supplier', 'stockops' ); ?>
							</label>
						</div>

						<div class="stockops-field">
							<label style="font-weight:500;">
								<input type="checkbox" name="auto_commit_clean" value="1" <?php checked( ! empty( $sup['auto_commit_clean'] ) ); ?> />
								<?php esc_html_e( 'Auto-update items that have zero warnings (Review Queue is default)', 'stockops' ); ?>
							</label>
						</div>
					</div>
				</div>
			</details>

			<p class="submit">
				<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save Supplier', 'stockops' ); ?></button>
			</p>
		</form>
	</div>
	<?php
} )( $stockops_view_data ?? array() );

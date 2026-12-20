<?php
/**
 * Clean, actionable Inventory Review Queue screen.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$review_items    = (array) ( $vars['review_items'] ?? array() );
	$suppliers       = (array) ( $vars['suppliers'] ?? array() );
	$status_filter   = (string) ( $vars['status_filter'] ?? 'actionable' );
	$supplier_filter = (int) ( $vars['supplier_filter'] ?? 0 );
	$flag_filter     = (string) ( $vars['flag_filter'] ?? '' );

	$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_export_csv&report=review' ), 'stockops_export_csv' );

	$flag_labels = array(
		'unconfirmed_sale'    => __( 'Confirm Recent Sale', 'stockops' ),
		'stale_feed'          => __( 'Old File', 'stockops' ),
		'duplicate_id'        => __( 'Duplicate SKU', 'stockops' ),
		'missing_row'         => __( 'Missing From File', 'stockops' ),
		'large_swing'         => __( 'Large Qty Change', 'stockops' ),
		'shared_parent_stock' => __( 'Shared Parent Stock', 'stockops' ),
		'pool_discrepancy'    => __( 'Warehouse Mismatch', 'stockops' ),
		'old_file_repeated'   => __( 'Unchanged File', 'stockops' ),
	);
	?>
	<div class="stockops-card">
		<div class="stockops-card-header">
			<div>
				<h2><?php esc_html_e( 'Review Queue', 'stockops' ); ?></h2>
				<div class="stockops-help" style="margin:2px 0 0;">
					<?php esc_html_e( 'Check proposed stock changes before they go live. Items with no stock change are hidden by default.', 'stockops' ); ?>
				</div>
			</div>
			<a href="<?php echo esc_url( $export_url ); ?>" class="button button-secondary">
				<?php esc_html_e( 'Export CSV', 'stockops' ); ?>
			</a>
		</div>

		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="stockops-filter-bar">
			<input type="hidden" name="page" value="stockops" />
			<input type="hidden" name="tab" value="review" />

			<select name="status">
				<option value="actionable" <?php selected( $status_filter, 'actionable' ); ?>><?php esc_html_e( 'Needs Attention (Changes & Warnings)', 'stockops' ); ?></option>
				<option value="open" <?php selected( $status_filter, 'open' ); ?>><?php esc_html_e( 'All Open (incl. No Change)', 'stockops' ); ?></option>
				<option value="stale_conflict" <?php selected( $status_filter, 'stale_conflict' ); ?>><?php esc_html_e( 'Checkout Conflicts', 'stockops' ); ?></option>
				<option value="committed" <?php selected( $status_filter, 'committed' ); ?>><?php esc_html_e( 'Approved & Updated', 'stockops' ); ?></option>
				<option value="rejected" <?php selected( $status_filter, 'rejected' ); ?>><?php esc_html_e( 'Rejected', 'stockops' ); ?></option>
			</select>

			<?php if ( ! empty( $suppliers ) ) : ?>
				<select name="supplier_id">
					<option value="0"><?php esc_html_e( 'All Suppliers', 'stockops' ); ?></option>
					<?php foreach ( $suppliers as $sup ) : ?>
						<option value="<?php echo esc_attr( (string) (int) $sup['id'] ); ?>" <?php selected( $supplier_filter, (int) $sup['id'] ); ?>>
							<?php echo esc_html( (string) $sup['name'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>

			<select name="flag">
				<option value=""><?php esc_html_e( 'All Warnings', 'stockops' ); ?></option>
				<option value="unconfirmed_sale" <?php selected( $flag_filter, 'unconfirmed_sale' ); ?>><?php esc_html_e( 'Confirm Recent Sale', 'stockops' ); ?></option>
				<option value="missing_row" <?php selected( $flag_filter, 'missing_row' ); ?>><?php esc_html_e( 'Missing From File', 'stockops' ); ?></option>
				<option value="large_swing" <?php selected( $flag_filter, 'large_swing' ); ?>><?php esc_html_e( 'Large Qty Change', 'stockops' ); ?></option>
				<option value="stale_feed" <?php selected( $flag_filter, 'stale_feed' ); ?>><?php esc_html_e( 'Old File', 'stockops' ); ?></option>
				<option value="duplicate_id" <?php selected( $flag_filter, 'duplicate_id' ); ?>><?php esc_html_e( 'Duplicate SKU', 'stockops' ); ?></option>
				<option value="shared_parent_stock" <?php selected( $flag_filter, 'shared_parent_stock' ); ?>><?php esc_html_e( 'Shared Parent Stock', 'stockops' ); ?></option>
			</select>

			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'stockops' ); ?></button>
		</form>

		<?php if ( empty( $review_items ) ) : ?>
			<div class="stockops-empty-state">
				<h3><?php esc_html_e( 'Nothing needs your attention right now', 'stockops' ); ?></h3>
				<p><?php esc_html_e( 'Upload a supplier stock sheet or run an HTTPS sync to preview new changes.', 'stockops' ); ?></p>
			</div>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="stockops_review_action" />
				<?php wp_nonce_field( 'stockops_review_action' ); ?>

				<div class="stockops-actions-row" style="margin-bottom:12px;">
					<button type="submit" name="review_action" value="approve" class="button button-primary">
						<?php esc_html_e( 'Approve Selected', 'stockops' ); ?>
					</button>
					<button type="submit" name="review_action" value="reject" class="button">
						<?php esc_html_e( 'Reject Selected', 'stockops' ); ?>
					</button>
				</div>

				<div class="stockops-table-responsive">
					<table class="stockops-table">
						<thead>
							<tr>
								<th style="width:28px;"><input id="stockops-select-all" type="checkbox" /></th>
								<th><?php esc_html_e( 'Product', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Supplier', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Stock Change', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Reason', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Status', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Action', 'stockops' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $review_items as $item ) : ?>
								<?php
								$rid        = (int) $item['id'];
								$pid        = (int) $item['product_id'];
								$product    = wc_get_product( $pid );
								$prod_name  = $product instanceof \WC_Product ? $product->get_name() : __( 'Product', 'stockops' ) . ' #' . $pid;
								$prod_sku   = $product instanceof \WC_Product ? $product->get_sku() : '';
								$live_exp   = null !== $item['expected_live_stock'] ? (int) $item['expected_live_stock'] : 0;
								$proposed   = (int) $item['proposed_stock'];
								$delta      = $proposed - $live_exp;
								$flags      = json_decode( (string) ( $item['flags_json'] ?? '[]' ), true );
								$flags      = is_array( $flags ) ? $flags : array();
								$breakdown  = json_decode( (string) ( $item['pool_breakdown_json'] ?? '{}' ), true );
								$eval_data  = is_array( $breakdown['current_supplier_eval'] ?? null ) ? $breakdown['current_supplier_eval'] : array();
								$if_counted = (int) ( $eval_data['if_sale_counted'] ?? $proposed );
								$if_uncount = (int) ( $eval_data['if_sale_uncounted'] ?? $proposed );
								$is_open    = in_array( (string) $item['status'], array( 'pending', 'approved', 'stale_conflict' ), true );
								$has_unconf = in_array( 'unconfirmed_sale', $flags, true );
								?>
								<tr>
									<td>
										<?php if ( $is_open ) : ?>
											<input class="stockops-row-check" type="checkbox" name="review_ids[]" value="<?php echo esc_attr( (string) $rid ); ?>" />
										<?php endif; ?>
									</td>
									<td>
										<strong><?php echo esc_html( $prod_name ); ?></strong>
										<?php if ( '' !== $prod_sku ) : ?>
											<div class="stockops-help">SKU: <code><?php echo esc_html( $prod_sku ); ?></code></div>
										<?php endif; ?>
									</td>
									<td>
										<strong><?php echo esc_html( (string) ( $item['supplier_name'] ?? '' ) ); ?></strong>
										<div class="stockops-help"><?php echo esc_html( (string) ( $item['pool_name'] ?? '' ) ); ?></div>
									</td>
									<td>
										<div class="stockops-stock-delta">
											<span><?php echo esc_html( (string) $live_exp ); ?></span>
											<span>→</span>
											<strong><?php echo esc_html( (string) $proposed ); ?></strong>
											<?php if ( 0 !== $delta ) : ?>
												<span class="stockops-badge <?php echo $delta > 0 ? 'stockops-badge-info' : 'stockops-badge-warning'; ?>">
													<?php echo esc_html( ( $delta > 0 ? '+' : '' ) . $delta ); ?>
												</span>
											<?php else : ?>
												<span class="stockops-badge stockops-badge-neutral"><?php esc_html_e( 'Same', 'stockops' ); ?></span>
											<?php endif; ?>
										</div>
									</td>
									<td>
										<div><?php echo esc_html( (string) $item['calculation_reason'] ); ?></div>
									</td>
									<td>
										<?php if ( 'committed' === $item['status'] ) : ?>
											<span class="stockops-badge stockops-badge-success"><?php esc_html_e( 'Updated', 'stockops' ); ?></span>
										<?php elseif ( 'stale_conflict' === $item['status'] ) : ?>
											<span class="stockops-badge stockops-badge-danger"><?php esc_html_e( 'Checkout Conflict', 'stockops' ); ?></span>
										<?php elseif ( 'rejected' === $item['status'] ) : ?>
											<span class="stockops-badge stockops-badge-neutral"><?php esc_html_e( 'Rejected', 'stockops' ); ?></span>
										<?php endif; ?>

										<?php foreach ( $flags as $flag ) : ?>
											<?php
											if ( 'old_file_repeated' === $flag && 0 === $delta ) {
												continue;
											}
											$label    = $flag_labels[ (string) $flag ] ?? str_replace( '_', ' ', (string) $flag );
											$flag_cls = 'old_file_repeated' === $flag ? 'stockops-badge-info' : 'stockops-badge-warning';
											?>
											<div style="margin-top:4px;">
												<span class="stockops-badge <?php echo esc_attr( $flag_cls ); ?>"><?php echo esc_html( $label ); ?></span>
											</div>
										<?php endforeach; ?>
									</td>
									<td>
										<?php if ( $is_open ) : ?>
											<div class="stockops-actions-row">
												<?php if ( $has_unconf ) : ?>
													<button type="submit" name="review_action" value="confirm_sale_counted" onclick="this.form.single_id.value='<?php echo esc_js( (string) $rid ); ?>'" class="button button-primary button-small">
														<?php
														echo esc_html(
															sprintf(
																/* translators: %d: target stock if supplier counted sale */
																__( 'Yes, Keep %d', 'stockops' ),
																$if_counted
															)
														);
														?>
													</button>
													<button type="submit" name="review_action" value="confirm_sale_uncounted" onclick="this.form.single_id.value='<?php echo esc_js( (string) $rid ); ?>'" class="button button-small">
														<?php
														echo esc_html(
															sprintf(
																/* translators: %d: target stock if supplier did not count sale */
																__( 'No, Set %d', 'stockops' ),
																$if_uncount
															)
														);
														?>
													</button>
												<?php else : ?>
													<button type="submit" name="review_action" value="approve" onclick="this.form.single_id.value='<?php echo esc_js( (string) $rid ); ?>'" class="button button-primary button-small">
														<?php esc_html_e( 'Approve', 'stockops' ); ?>
													</button>
												<?php endif; ?>
												<button type="submit" name="review_action" value="reject" onclick="this.form.single_id.value='<?php echo esc_js( (string) $rid ); ?>'" class="button button-small">
													<?php esc_html_e( 'Reject', 'stockops' ); ?>
												</button>
											</div>
										<?php else : ?>
											<span class="stockops-help">-</span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<input type="hidden" name="single_id" value="0" />
			</form>
		<?php endif; ?>
	</div>
	<?php
} )( $stockops_view_data ?? array() );

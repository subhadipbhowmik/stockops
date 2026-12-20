<?php
/**
 * Simplified Suppliers & Shared Warehouses management screen.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$suppliers = (array) ( $vars['suppliers'] ?? array() );
	$pools     = (array) ( $vars['pools'] ?? array() );

	$feed_type_labels = array(
		'upload_csv' => __( 'CSV File Upload', 'stockops' ),
		'upload_tsv' => __( 'TSV File Upload', 'stockops' ),
		'https_csv'  => __( 'HTTPS CSV Feed', 'stockops' ),
		'https_tsv'  => __( 'HTTPS TSV Feed', 'stockops' ),
	);
	$sample_csv_url = wp_nonce_url(
		admin_url( 'admin-post.php?action=stockops_download_sample_csv' ),
		'stockops_sample_csv'
	);
	?>
	<div class="stockops-card">
		<div class="stockops-card-header">
			<h2><?php esc_html_e( 'Suppliers', 'stockops' ); ?></h2>
			<div class="stockops-actions-row">
				<a href="<?php echo esc_url( $sample_csv_url ); ?>" class="button button-secondary">
					<?php esc_html_e( 'Download Sample CSV', 'stockops' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=supplier-edit' ) ); ?>" class="button button-primary">
					<?php esc_html_e( '+ Add Supplier', 'stockops' ); ?>
				</a>
			</div>
		</div>

		<?php if ( empty( $suppliers ) ) : ?>
			<div class="stockops-empty-state">
				<h3><?php esc_html_e( 'No suppliers added yet', 'stockops' ); ?></h3>
				<p><?php esc_html_e( 'Add a supplier in 30 seconds to upload CSV/TSV stock files or schedule automatic HTTPS updates.', 'stockops' ); ?></p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=supplier-edit' ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Add Your First Supplier', 'stockops' ); ?>
				</a>
			</div>
		<?php else : ?>
			<div class="stockops-table-responsive">
				<table class="stockops-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Supplier', 'stockops' ); ?></th>
							<th><?php esc_html_e( 'Warehouse', 'stockops' ); ?></th>
							<th><?php esc_html_e( 'Feed Source', 'stockops' ); ?></th>
							<th><?php esc_html_e( 'Last Synced', 'stockops' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'stockops' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $suppliers as $sup ) : ?>
							<?php
							$sid       = (int) $sup['id'];
							$is_auth   = (int) ( $sup['authoritative_supplier_id'] ?? 0 ) === $sid;
							$is_https  = str_starts_with( (string) $sup['feed_type'], 'https_' );
							$edit_url  = admin_url( 'admin.php?page=stockops&tab=supplier-edit&supplier_id=' . $sid );
							$run_url   = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_run_supplier_now&supplier_id=' . $sid ), 'stockops_run_supplier_' . $sid );
							$del_url   = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_delete_supplier&supplier_id=' . $sid ), 'stockops_delete_supplier_' . $sid );
							$last_ok   = (string) ( $sup['last_success_at'] ?? '' );
							$last_ts   = '' !== $last_ok ? strtotime( $last_ok . ' UTC' ) : false;
							$type_text = $feed_type_labels[ (string) $sup['feed_type'] ] ?? (string) $sup['feed_type'];
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( (string) $sup['name'] ); ?></strong>
									<?php if ( empty( $sup['is_active'] ) ) : ?>
										<span class="stockops-badge stockops-badge-neutral"><?php esc_html_e( 'Paused', 'stockops' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php echo esc_html( (string) ( $sup['pool_name'] ?? '' ) ); ?>
									<?php if ( ! $is_auth ) : ?>
										<div class="stockops-help"><?php esc_html_e( 'Shared warehouse backup feed (not double-counted)', 'stockops' ); ?></div>
									<?php endif; ?>
								</td>
								<td>
									<?php echo esc_html( $type_text ); ?>
									<?php if ( $is_https && 'manual' !== (string) $sup['schedule_interval'] ) : ?>
										<div class="stockops-help"><?php echo esc_html( ucfirst( (string) $sup['schedule_interval'] ) ); ?></div>
									<?php endif; ?>
								</td>
								<td><?php echo $last_ts ? esc_html( human_time_diff( $last_ts, time() ) . ' ' . __( 'ago', 'stockops' ) ) : '-'; ?></td>
								<td>
									<div class="stockops-actions-row">
										<a href="<?php echo esc_url( $edit_url ); ?>" class="button button-small"><?php esc_html_e( 'Edit', 'stockops' ); ?></a>
										<?php if ( $is_https ) : ?>
											<a href="<?php echo esc_url( $run_url ); ?>" class="button button-primary button-small"><?php esc_html_e( 'Sync Now', 'stockops' ); ?></a>
										<?php endif; ?>
										<a href="<?php echo esc_url( $del_url ); ?>" class="button button-small" onclick="return confirm('<?php echo esc_js( __( 'Delete this supplier profile?', 'stockops' ) ); ?>');"><?php esc_html_e( 'Delete', 'stockops' ); ?></a>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $suppliers ) ) : ?>
		<div class="stockops-two-col">
			<div class="stockops-card">
				<div class="stockops-card-header">
					<h2><?php esc_html_e( 'Upload Supplier Stock File', 'stockops' ); ?></h2>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<input type="hidden" name="action" value="stockops_upload_feed" />
					<?php wp_nonce_field( 'stockops_upload_feed' ); ?>

					<div class="stockops-field">
						<label for="stockops-upload-supplier"><?php esc_html_e( 'Supplier', 'stockops' ); ?></label>
						<select id="stockops-upload-supplier" name="supplier_id" required>
							<?php foreach ( $suppliers as $sup ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $sup['id'] ); ?>">
									<?php echo esc_html( (string) $sup['name'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="stockops-field">
						<label for="stockops-feed-file"><?php esc_html_e( 'CSV / TSV File', 'stockops' ); ?></label>
						<input id="stockops-feed-file" type="file" name="feed_file" accept=".csv,.tsv,.txt" required />
						<div class="stockops-help"><?php esc_html_e( 'Files are checked for errors first and sent to the Review Queue before live stock changes.', 'stockops' ); ?></div>
					</div>

					<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload & Preview Changes', 'stockops' ); ?></button>
				</form>
			</div>

			<?php
			$shared_pools = array_filter(
				$pools,
				static function ( array $pool ) use ( $suppliers ): bool {
					$pid   = (int) $pool['id'];
					$count = count( array_filter( $suppliers, static fn( array $s ): bool => (int) $s['pool_id'] === $pid ) );
					return $count > 1;
				}
			);
			?>
			<div class="stockops-card">
				<div class="stockops-card-header">
					<h2><?php esc_html_e( 'Shared Warehouses', 'stockops' ); ?></h2>
				</div>
				<?php if ( empty( $shared_pools ) ) : ?>
					<p class="stockops-help" style="margin-top:0;">
						<?php esc_html_e( 'Each supplier currently uses its own separate warehouse. If two suppliers ever pull from the same warehouse, assign them to the same warehouse in Edit so StockOps counts that stock only once.', 'stockops' ); ?>
					</p>
				<?php else : ?>
					<p class="stockops-help" style="margin-top:0;">
						<?php esc_html_e( 'Choose which supplier is the primary source for each shared warehouse:', 'stockops' ); ?>
					</p>
					<?php foreach ( $shared_pools as $pool ) : ?>
						<?php
						$pool_id   = (int) $pool['id'];
						$pool_sups = array_filter( $suppliers, static fn( array $s ): bool => (int) $s['pool_id'] === $pool_id );
						?>
						<div style="padding:10px 0;border-top:1px solid #f0f0f1;">
							<strong><?php echo esc_html( (string) $pool['name'] ); ?></strong>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;display:flex;gap:6px;align-items:center;">
								<input type="hidden" name="action" value="stockops_set_pool_authority" />
								<input type="hidden" name="pool_id" value="<?php echo esc_attr( (string) $pool_id ); ?>" />
								<?php wp_nonce_field( 'stockops_set_pool_authority' ); ?>
								<select name="authoritative_supplier_id">
									<?php foreach ( $pool_sups as $ps ) : ?>
										<option value="<?php echo esc_attr( (string) (int) $ps['id'] ); ?>" <?php selected( (int) ( $pool['authoritative_supplier_id'] ?? 0 ), (int) $ps['id'] ); ?>>
											<?php echo esc_html( (string) $ps['name'] ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<button type="submit" class="button button-small"><?php esc_html_e( 'Save', 'stockops' ); ?></button>
							</form>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
	<?php
} )( $stockops_view_data ?? array() );

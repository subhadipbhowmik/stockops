<?php
/**
 * StockOps Overview dashboard with plain-English examples and First-Install Walkthrough.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$suppliers         = (array) ( $vars['suppliers'] ?? array() );
	$pools             = (array) ( $vars['pools'] ?? array() );
	$pending_count     = (int) ( $vars['pending_count'] ?? 0 );
	$blocked_runs      = (int) ( $vars['blocked_runs'] ?? 0 );
	$total_runs        = (int) ( $vars['total_runs'] ?? 0 );
	$last_commit       = (string) ( $vars['last_commit'] ?? '' );
	$recent_runs       = (array) ( $vars['recent_runs'] ?? array() );
	$overdue_suppliers = (array) ( $vars['overdue_suppliers'] ?? array() );
	$guide_dismissed   = ! empty( $vars['guide_dismissed'] );

	$active_suppliers = array_filter( $suppliers, static fn( array $s ): bool => ! empty( $s['is_active'] ) );
	$step1_done       = ! empty( $suppliers );
	$step2_done       = $total_runs > 0;
	$step3_done       = '' !== $last_commit;

	$dismiss_guide_url = wp_nonce_url(
		admin_url( 'admin-post.php?action=stockops_toggle_guide&mode=dismiss' ),
		'stockops_toggle_guide'
	);
	$sample_csv_url = wp_nonce_url(
		admin_url( 'admin-post.php?action=stockops_download_sample_csv' ),
		'stockops_sample_csv'
	);
	?>

	<?php if ( ! $guide_dismissed ) : ?>
		<div class="stockops-guide-card">
			<div style="display:flex;flex-wrap:wrap;align-items:flex-start;justify-content:space-between;gap:12px;">
				<div>
					<h2 style="margin:0 0 6px;font-size:16px;"><?php esc_html_e( 'Welcome to StockOps - What It Does & How It Works', 'stockops' ); ?></h2>
					<p style="margin:0;color:#50575e;font-size:13px;max-width:860px;">
						<?php esc_html_e( 'StockOps safely syncs your WooCommerce product stock from supplier CSV/TSV files or HTTPS links. Unlike regular CSV importers that blindly overwrite your quantities, StockOps protects your store against 3 common inventory mistakes:', 'stockops' ); ?>
					</p>
				</div>
				<a href="<?php echo esc_url( $dismiss_guide_url ); ?>" class="button button-small">
					<?php esc_html_e( 'Hide Guide', 'stockops' ); ?>
				</a>
			</div>

			<div class="stockops-example-grid">
				<div class="stockops-example-box">
					<strong><?php esc_html_e( '1. Protects Recent Store Sales', 'stockops' ); ?></strong>
					<?php esc_html_e( 'Supplier says 5 in stock. You sell 2 in your store. Supplier sends the old file saying 5 again - StockOps keeps 3 instead of resetting to 5.', 'stockops' ); ?>
				</div>
				<div class="stockops-example-box">
					<strong><?php esc_html_e( '2. Stops Double-Counting', 'stockops' ); ?></strong>
					<?php esc_html_e( 'If two suppliers ship from the same warehouse (8 units), put them in one Warehouse Group. StockOps counts 8 once, not 16.', 'stockops' ); ?>
				</div>
				<div class="stockops-example-box">
					<strong><?php esc_html_e( '3. Blocks Broken / Partial Files', 'stockops' ); ?></strong>
					<?php esc_html_e( 'If a CSV cuts off halfway or skips products, StockOps blocks the bad file and never sets missing products to zero.', 'stockops' ); ?>
				</div>
			</div>

			<div class="stockops-guide-steps">
				<div class="stockops-guide-step <?php echo $step1_done ? 'is-done' : ''; ?>">
					<h4>
						<span class="stockops-guide-step-num"><?php echo $step1_done ? '✓' : '1'; ?></span>
						<?php esc_html_e( 'Add a Supplier', 'stockops' ); ?>
					</h4>
					<p><?php esc_html_e( 'Enter the supplier name and pick the SKU and Quantity column names in their file.', 'stockops' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=supplier-edit' ) ); ?>" class="button button-small <?php echo ! $step1_done ? 'button-primary' : ''; ?>">
						<?php echo $step1_done ? esc_html__( 'Add Another', 'stockops' ) : esc_html__( 'Add Supplier ->', 'stockops' ); ?>
					</a>
				</div>

				<div class="stockops-guide-step <?php echo $step2_done ? 'is-done' : ''; ?>">
					<h4>
						<span class="stockops-guide-step-num"><?php echo $step2_done ? '✓' : '2'; ?></span>
						<?php esc_html_e( 'Upload a Stock File', 'stockops' ); ?>
					</h4>
					<p><?php esc_html_e( 'Upload a supplier CSV/TSV (or download a ready-to-test sample CSV built from your store SKUs).', 'stockops' ); ?></p>
					<div class="stockops-actions-row">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=suppliers' ) ); ?>" class="button button-small <?php echo ( $step1_done && ! $step2_done ) ? 'button-primary' : ''; ?>">
							<?php esc_html_e( 'Upload File ->', 'stockops' ); ?>
						</a>
						<a href="<?php echo esc_url( $sample_csv_url ); ?>" class="button button-small">
							<?php esc_html_e( 'Sample CSV', 'stockops' ); ?>
						</a>
					</div>
				</div>

				<div class="stockops-guide-step <?php echo $step3_done ? 'is-done' : ''; ?>">
					<h4>
						<span class="stockops-guide-step-num"><?php echo $step3_done ? '✓' : '3'; ?></span>
						<?php esc_html_e( 'Review & Approve', 'stockops' ); ?>
					</h4>
					<p><?php esc_html_e( 'See Current -> New stock and plain reasons before anything changes in WooCommerce.', 'stockops' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=review' ) ); ?>" class="button button-small <?php echo ( $step2_done && ! $step3_done ) ? 'button-primary' : ''; ?>">
						<?php esc_html_e( 'Review Queue ->', 'stockops' ); ?>
					</a>
				</div>

				<div class="stockops-guide-step <?php echo $step3_done ? 'is-done' : ''; ?>">
					<h4>
						<span class="stockops-guide-step-num">4</span>
						<?php esc_html_e( 'Checkout Safe', 'stockops' ); ?>
					</h4>
					<p><?php esc_html_e( 'If a customer buys an item while you are reviewing, StockOps rejects the outdated update and recalculates.', 'stockops' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=settings' ) ); ?>" class="button button-small">
						<?php esc_html_e( 'Settings ->', 'stockops' ); ?>
					</a>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<div class="stockops-kpi-grid">
		<div class="stockops-kpi-card">
			<div class="stockops-kpi-label"><?php esc_html_e( 'Needs Review', 'stockops' ); ?></div>
			<div class="stockops-kpi-value"><?php echo esc_html( (string) $pending_count ); ?></div>
			<div class="stockops-kpi-sub">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=review' ) ); ?>"><?php esc_html_e( 'Review changes ->', 'stockops' ); ?></a>
			</div>
		</div>

		<div class="stockops-kpi-card">
			<div class="stockops-kpi-label"><?php esc_html_e( 'Active Suppliers', 'stockops' ); ?></div>
			<div class="stockops-kpi-value"><?php echo esc_html( (string) count( $active_suppliers ) ); ?></div>
			<div class="stockops-kpi-sub">
				<?php
				printf(
					/* translators: %d: warehouse group count */
					esc_html__( '%d warehouse group(s)', 'stockops' ),
					count( $pools )
				);
				?>
			</div>
		</div>

		<div class="stockops-kpi-card">
			<div class="stockops-kpi-label"><?php esc_html_e( 'Blocked / Failed Syncs', 'stockops' ); ?></div>
			<div class="stockops-kpi-value"><?php echo esc_html( (string) $blocked_runs ); ?></div>
			<div class="stockops-kpi-sub">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=logs&view=runs' ) ); ?>"><?php esc_html_e( 'View sync history ->', 'stockops' ); ?></a>
			</div>
		</div>

		<div class="stockops-kpi-card">
			<div class="stockops-kpi-label"><?php esc_html_e( 'Last Stock Update', 'stockops' ); ?></div>
			<div class="stockops-kpi-value" style="font-size:15px;padding-top:6px;">
				<?php
				if ( '' !== $last_commit ) {
					$ts = strtotime( $last_commit . ' UTC' );
					echo esc_html( $ts ? human_time_diff( $ts, time() ) . ' ' . __( 'ago', 'stockops' ) : $last_commit );
				} else {
					esc_html_e( 'None yet', 'stockops' );
				}
				?>
			</div>
			<div class="stockops-kpi-sub"><?php esc_html_e( 'Verified before saving', 'stockops' ); ?></div>
		</div>
	</div>

	<?php if ( empty( $suppliers ) ) : ?>
		<div class="stockops-card">
			<div class="stockops-empty-state">
				<h3><?php esc_html_e( 'Ready to try it?', 'stockops' ); ?></h3>
				<p><?php esc_html_e( 'Add a supplier, download a sample CSV with your store SKUs, upload it, and see how the Review Queue works.', 'stockops' ); ?></p>
				<div class="stockops-actions-row" style="justify-content:center;">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=supplier-edit' ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Add Your First Supplier', 'stockops' ); ?>
					</a>
					<a href="<?php echo esc_url( $sample_csv_url ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Download Sample CSV', 'stockops' ); ?>
					</a>
				</div>
			</div>
		</div>
	<?php else : ?>
		<div class="stockops-two-col">
			<div class="stockops-card">
				<div class="stockops-card-header">
					<h2><?php esc_html_e( 'Supplier Status', 'stockops' ); ?></h2>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=suppliers' ) ); ?>" class="button button-secondary button-small">
						<?php esc_html_e( 'Manage Suppliers', 'stockops' ); ?>
					</a>
				</div>

				<div class="stockops-table-responsive">
					<table class="stockops-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Supplier', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Warehouse', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Last Synced', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Status', 'stockops' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							$overdue_ids = array_map( static fn( array $s ): int => (int) $s['id'], $overdue_suppliers );
							foreach ( $suppliers as $sup ) :
								$sid       = (int) $sup['id'];
								$is_active = ! empty( $sup['is_active'] );
								$last_ok   = (string) ( $sup['last_success_at'] ?? '' );
								$last_ts   = '' !== $last_ok ? strtotime( $last_ok . ' UTC' ) : false;
								?>
								<tr>
									<td><strong><?php echo esc_html( (string) $sup['name'] ); ?></strong></td>
									<td><?php echo esc_html( (string) ( $sup['pool_name'] ?? '' ) ); ?></td>
									<td><?php echo $last_ts ? esc_html( human_time_diff( $last_ts, time() ) . ' ' . __( 'ago', 'stockops' ) ) : '-'; ?></td>
									<td>
										<?php if ( ! $is_active ) : ?>
											<span class="stockops-badge stockops-badge-neutral"><?php esc_html_e( 'Paused', 'stockops' ); ?></span>
										<?php elseif ( in_array( $sid, $overdue_ids, true ) ) : ?>
											<span class="stockops-badge stockops-badge-warning"><?php esc_html_e( 'Overdue', 'stockops' ); ?></span>
										<?php elseif ( '' !== $last_ok ) : ?>
											<span class="stockops-badge stockops-badge-success"><?php esc_html_e( 'Healthy', 'stockops' ); ?></span>
										<?php else : ?>
											<span class="stockops-badge stockops-badge-info"><?php esc_html_e( 'Waiting for first file', 'stockops' ); ?></span>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="stockops-card">
				<div class="stockops-card-header">
					<h2><?php esc_html_e( 'Recent Syncs', 'stockops' ); ?></h2>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=logs&view=runs' ) ); ?>" class="button button-secondary button-small">
						<?php esc_html_e( 'See All', 'stockops' ); ?>
					</a>
				</div>

				<?php if ( empty( $recent_runs ) ) : ?>
					<p class="stockops-help"><?php esc_html_e( 'No syncs run yet.', 'stockops' ); ?></p>
				<?php else : ?>
					<table class="stockops-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Supplier', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Result', 'stockops' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $recent_runs as $r ) : ?>
								<?php
								$status_label = match ( (string) $r['status'] ) {
									'completed'      => __( 'Completed', 'stockops' ),
									'pending_review' => __( 'Ready to Review', 'stockops' ),
									'blocked'        => __( 'Blocked (Safe)', 'stockops' ),
									'failed'         => __( 'Failed', 'stockops' ),
									default          => ucfirst( (string) $r['status'] ),
								};
								$badge_cls = match ( (string) $r['status'] ) {
									'completed'         => 'stockops-badge-success',
									'pending_review'    => 'stockops-badge-info',
									'blocked', 'failed' => 'stockops-badge-danger',
									default             => 'stockops-badge-warning',
								};
								?>
								<tr>
									<td><?php echo esc_html( (string) ( $r['supplier_name'] ?? '' ) ); ?></td>
									<td><span class="stockops-badge <?php echo esc_attr( $badge_cls ); ?>"><?php echo esc_html( $status_label ); ?></span></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>
	<?php
} )( $stockops_view_data ?? array() );

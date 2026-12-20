<?php
/**
 * Clean Sync History and Stock Change Log screen.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$log_view   = (string) ( $vars['log_view'] ?? 'runs' );
	$runs       = (array) ( $vars['runs'] ?? array() );
	$audit_logs = (array) ( $vars['audit_logs'] ?? array() );

	$runs_export_url  = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_export_csv&report=runs' ), 'stockops_export_csv' );
	$audit_export_url = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_export_csv&report=audit' ), 'stockops_export_csv' );
	?>
	<div class="stockops-card">
		<div class="stockops-card-header">
			<div class="stockops-actions-row">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=logs&view=runs' ) ); ?>" class="button <?php echo 'runs' === $log_view ? 'button-primary' : 'button-secondary'; ?>">
					<?php esc_html_e( 'Sync History', 'stockops' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=stockops&tab=logs&view=audit' ) ); ?>" class="button <?php echo 'audit' === $log_view ? 'button-primary' : 'button-secondary'; ?>">
					<?php esc_html_e( 'Stock Change Log', 'stockops' ); ?>
				</a>
			</div>
			<a href="<?php echo esc_url( 'audit' === $log_view ? $audit_export_url : $runs_export_url ); ?>" class="button button-secondary">
				<?php esc_html_e( 'Export CSV', 'stockops' ); ?>
			</a>
		</div>

		<?php if ( 'runs' === $log_view ) : ?>
			<?php if ( empty( $runs ) ) : ?>
				<div class="stockops-empty-state">
					<h3><?php esc_html_e( 'No sync history yet', 'stockops' ); ?></h3>
					<p><?php esc_html_e( 'Uploaded files and scheduled supplier syncs appear here.', 'stockops' ); ?></p>
				</div>
			<?php else : ?>
				<div class="stockops-table-responsive">
					<table class="stockops-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Supplier', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Result', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Products Matched', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'When', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Notes', 'stockops' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $runs as $run ) : ?>
								<?php
								$rid          = (int) $run['id'];
								$retry_url    = wp_nonce_url( admin_url( 'admin-post.php?action=stockops_retry_run&run_id=' . $rid ), 'stockops_retry_run_' . $rid );
								$status_label = match ( (string) $run['status'] ) {
									'completed'      => __( 'Completed', 'stockops' ),
									'pending_review' => __( 'Ready to Review', 'stockops' ),
									'blocked'        => __( 'Blocked (Safe)', 'stockops' ),
									'failed'         => __( 'Failed', 'stockops' ),
									default          => ucfirst( (string) $run['status'] ),
								};
								$badge_cls = match ( (string) $run['status'] ) {
									'completed'         => 'stockops-badge-success',
									'pending_review'    => 'stockops-badge-info',
									'blocked', 'failed' => 'stockops-badge-danger',
									default             => 'stockops-badge-warning',
								};
								$started_ts = strtotime( (string) $run['started_at'] . ' UTC' );
								?>
								<tr>
									<td><strong><?php echo esc_html( (string) ( $run['supplier_name'] ?? '' ) ); ?></strong></td>
									<td><span class="stockops-badge <?php echo esc_attr( $badge_cls ); ?>"><?php echo esc_html( $status_label ); ?></span></td>
									<td>
										<?php
										printf(
											/* translators: 1: matched count, 2: total count */
											esc_html__( '%1$d of %2$d rows', 'stockops' ),
											(int) $run['matched_rows'],
											(int) $run['total_rows']
										);
										?>
									</td>
									<td><?php echo $started_ts ? esc_html( human_time_diff( $started_ts, time() ) . ' ' . __( 'ago', 'stockops' ) ) : esc_html( (string) $run['started_at'] ); ?></td>
									<td>
										<?php if ( ! empty( $run['error_message'] ) ) : ?>
											<div class="stockops-help" style="color:#8a1f24;margin:0;"><?php echo esc_html( (string) $run['error_message'] ); ?></div>
										<?php elseif ( (int) $run['flagged_rows'] > 0 ) : ?>
											<div class="stockops-help" style="margin:0;">
												<?php
												printf(
													/* translators: %d: flagged count */
													esc_html__( '%d item(s) flagged for review', 'stockops' ),
													(int) $run['flagged_rows']
												);
												?>
											</div>
										<?php else : ?>
											<span class="stockops-help">-</span>
										<?php endif; ?>
										<?php if ( in_array( (string) $run['status'], array( 'queued', 'parsing', 'evaluating' ), true ) && ! empty( $run['file_path_rel'] ) ) : ?>
											<a href="<?php echo esc_url( $retry_url ); ?>" class="button button-small"><?php esc_html_e( 'Retry', 'stockops' ); ?></a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		<?php else : ?>
			<?php if ( empty( $audit_logs ) ) : ?>
				<div class="stockops-empty-state">
					<h3><?php esc_html_e( 'No stock updates logged yet', 'stockops' ); ?></h3>
					<p><?php esc_html_e( 'Every approved stock update and conflict protection event is recorded here.', 'stockops' ); ?></p>
				</div>
			<?php else : ?>
				<div class="stockops-table-responsive">
					<table class="stockops-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Product', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Stock Change', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Outcome', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Who', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'When', 'stockops' ); ?></th>
								<th><?php esc_html_e( 'Details', 'stockops' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $audit_logs as $log ) : ?>
								<?php
								$lid       = (int) $log['id'];
								$pid       = (int) ( $log['product_id'] ?? 0 );
								$product   = $pid > 0 ? wc_get_product( $pid ) : null;
								$pname     = $product instanceof \WC_Product ? $product->get_name() : ( $pid > 0 ? '#' . $pid : '-' );
								$op_id     = (int) $log['operator_id'];
								$user_obj  = $op_id > 0 ? get_userdata( $op_id ) : false;
								$op_name   = $user_obj instanceof \WP_User ? $user_obj->user_login : __( 'System', 'stockops' );
								$res_label = match ( (string) $log['result'] ) {
									'committed'      => __( 'Updated', 'stockops' ),
									'confirmed_sale' => __( 'Sale Confirmed', 'stockops' ),
									'rejected_stale' => __( 'Skipped (Checkout Conflict)', 'stockops' ),
									'blocked'        => __( 'Blocked (Protected)', 'stockops' ),
									default          => ucfirst( (string) $log['result'] ),
								};
								$res_cls = match ( (string) $log['result'] ) {
									'committed', 'confirmed_sale' => 'stockops-badge-success',
									'rejected_stale'              => 'stockops-badge-warning',
									default                       => 'stockops-badge-danger',
								};
								$ts = strtotime( (string) $log['created_at'] . ' UTC' );
								?>
								<tr>
									<td><strong><?php echo esc_html( $pname ); ?></strong></td>
									<td>
										<?php
										if ( null !== $log['previous_stock'] || null !== $log['new_stock'] ) {
											echo esc_html(
												sprintf(
													'%s → %s',
													null !== $log['previous_stock'] ? (string) (int) $log['previous_stock'] : '-',
													null !== $log['new_stock'] ? (string) (int) $log['new_stock'] : '-'
												)
											);
										} else {
											echo '-';
										}
										?>
									</td>
									<td><span class="stockops-badge <?php echo esc_attr( $res_cls ); ?>"><?php echo esc_html( $res_label ); ?></span></td>
									<td><?php echo esc_html( $op_name ); ?></td>
									<td><?php echo $ts ? esc_html( human_time_diff( $ts, time() ) . ' ' . __( 'ago', 'stockops' ) ) : esc_html( (string) $log['created_at'] ); ?></td>
									<td>
										<button type="button" class="button button-small stockops-toggle-snapshot" data-target="stockops-snap-<?php echo esc_attr( (string) $lid ); ?>">
											<?php esc_html_e( 'Details', 'stockops' ); ?>
										</button>
										<pre id="stockops-snap-<?php echo esc_attr( (string) $lid ); ?>" class="stockops-code-light" style="display:none;"><?php echo esc_html( (string) ( $log['inputs_json'] ?? '{}' ) ); ?></pre>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
} )( $stockops_view_data ?? array() );

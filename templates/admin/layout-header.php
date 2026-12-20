<?php
/**
 * Shared light-themed header & navigation template for StockOps admin pages.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

use StockOps\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

( static function ( array $vars ): void {
	$active_tab    = (string) ( $vars['active_tab'] ?? 'overview' );
	$pending_count = (int) ( $vars['pending_count'] ?? 0 );
	$guide_dismiss = ! empty( $vars['guide_dismissed'] );
	$write_allowed = ! empty( $vars['write_allowed'] );

	$flash = get_transient( 'stockops_flash_' . get_current_user_id() );
	if ( is_array( $flash ) ) {
		delete_transient( 'stockops_flash_' . get_current_user_id() );
	}

	$tabs = array(
		'overview'  => __( 'Overview', 'stockops' ),
		'suppliers' => __( 'Suppliers', 'stockops' ),
		'review'    => __( 'Review Queue', 'stockops' ),
		'logs'      => __( 'History', 'stockops' ),
	);
	if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
		$tabs['settings'] = __( 'Settings', 'stockops' );
	}

	$reopen_guide_url = wp_nonce_url(
		admin_url( 'admin-post.php?action=stockops_toggle_guide&mode=show' ),
		'stockops_toggle_guide'
	);
	?>
	<h1 class="screen-reader-text"><?php esc_html_e( 'StockOps - Supplier Stock Sync for WooCommerce', 'stockops' ); ?></h1>
	<hr class="wp-header-end" />

	<div class="stockops-header-card">
		<div class="stockops-header-top">
			<div class="stockops-brand">
				<span class="stockops-brand-title"><?php esc_html_e( 'StockOps', 'stockops' ); ?></span>
				<span class="stockops-help" style="margin:0;"><?php esc_html_e( 'Supplier Stock Sync for WooCommerce', 'stockops' ); ?></span>
			</div>
			<div class="stockops-header-status">
				<?php if ( $guide_dismiss ) : ?>
					<a href="<?php echo esc_url( $reopen_guide_url ); ?>" class="button button-small">
						<?php esc_html_e( 'Setup Guide', 'stockops' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( $write_allowed ) : ?>
					<span class="stockops-badge stockops-badge-success"><?php esc_html_e( 'Preview Mode: Safe', 'stockops' ); ?></span>
				<?php else : ?>
					<span class="stockops-badge stockops-badge-warning"><?php esc_html_e( 'Read-Only Mode', 'stockops' ); ?></span>
				<?php endif; ?>
			</div>
		</div>

		<nav class="stockops-nav-tabs" aria-label="<?php esc_attr_e( 'StockOps Navigation', 'stockops' ); ?>">
			<?php
			foreach ( $tabs as $slug => $label ) :
				$current = ( $active_tab === $slug ) || ( 'supplier-edit' === $active_tab && 'suppliers' === $slug );
				$url     = add_query_arg(
					array(
						'page' => 'stockops',
						'tab'  => $slug,
					),
					admin_url( 'admin.php' )
				);
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="stockops-nav-tab <?php echo $current ? 'is-active' : ''; ?>">
					<span><?php echo esc_html( $label ); ?></span>
					<?php if ( 'review' === $slug && $pending_count > 0 ) : ?>
						<span class="stockops-count-pill"><?php echo esc_html( (string) $pending_count ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
		</nav>
	</div>

	<?php if ( is_array( $flash ) && ! empty( $flash['message'] ) ) : ?>
		<?php
		$notice_class = match ( (string) ( $flash['type'] ?? 'info' ) ) {
			'error'   => 'notice-error',
			'warning' => 'notice-warning',
			default   => 'notice-success',
		};
		?>
		<div class="notice <?php echo esc_attr( $notice_class ); ?> is-dismissible">
			<p><?php echo esc_html( (string) $flash['message'] ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( ! $write_allowed ) : ?>
		<div class="stockops-banner stockops-banner-warning">
			<strong><?php esc_html_e( 'Read-Only Mode Active:', 'stockops' ); ?></strong>
			<?php esc_html_e( 'Feeds can still be checked and previewed, but WooCommerce product stock will not be modified.', 'stockops' ); ?>
		</div>
	<?php endif; ?>
	<?php
} )( $stockops_view_data ?? array() );

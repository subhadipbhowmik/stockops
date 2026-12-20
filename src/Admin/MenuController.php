<?php
/**
 * WP Admin menu, action handlers, and template renderer for StockOps.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

namespace StockOps\Admin;

use StockOps\Core\Capabilities;
use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;
use StockOps\Ingestion\PrivateStorage;
use StockOps\Jobs\ActionSchedulerRunner;
use StockOps\Operations\AlertNotifier;
use StockOps\Operations\AuditLogger;
use StockOps\Operations\CsvExporter;
use StockOps\Review\ReviewQueueService;
use StockOps\Suppliers\PoolRepository;
use StockOps\Suppliers\SupplierRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce -> StockOps admin page and handles nonce-protected admin actions.
 */
final class MenuController {

	public const MENU_SLUG = 'stockops';

	/**
	 * Register WordPress admin menu, asset hooks, and admin_post handlers.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'admin_post_stockops_save_supplier', array( $this, 'handle_save_supplier' ) );
		add_action( 'admin_post_stockops_delete_supplier', array( $this, 'handle_delete_supplier' ) );
		add_action( 'admin_post_stockops_set_pool_authority', array( $this, 'handle_set_pool_authority' ) );
		add_action( 'admin_post_stockops_upload_feed', array( $this, 'handle_upload_feed' ) );
		add_action( 'admin_post_stockops_run_supplier_now', array( $this, 'handle_run_supplier_now' ) );
		add_action( 'admin_post_stockops_review_action', array( $this, 'handle_review_action' ) );
		add_action( 'admin_post_stockops_retry_run', array( $this, 'handle_retry_run' ) );
		add_action( 'admin_post_stockops_export_csv', array( $this, 'handle_export_csv' ) );
		add_action( 'admin_post_stockops_download_sample_csv', array( $this, 'handle_download_sample_csv' ) );
		add_action( 'admin_post_stockops_toggle_guide', array( $this, 'handle_toggle_guide' ) );
	}

	/**
	 * Register WooCommerce -> StockOps submenu item.
	 */
	public function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'StockOps - Supplier Stock Sync', 'stockops' ),
			__( 'StockOps', 'stockops' ),
			Capabilities::REVIEW_QUEUE,
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue strictly light-themed CSS and progressive JS only on StockOps admin pages.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( 'woocommerce_page_stockops' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'stockops-admin',
			STOCKOPS_URL . 'assets/css/admin.css',
			array(),
			STOCKOPS_VERSION
		);

		wp_enqueue_script(
			'stockops-admin',
			STOCKOPS_URL . 'assets/js/admin.js',
			array(),
			STOCKOPS_VERSION,
			true
		);

		wp_localize_script(
			'stockops-admin',
			'stockopsAdmin',
			array(
				'restBase' => esc_url_raw( rest_url( RestController::NAMESPACE ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'i18n'     => array(
					'loadingPreview' => __( 'Loading 5-row header preview...', 'stockops' ),
					'previewError'   => __( 'Unable to preview feed columns.', 'stockops' ),
					'selectColumn'   => __( '-- Select column --', 'stockops' ),
				),
			)
		);
	}

	/**
	 * Render active StockOps tab template.
	 */
	public function render_page(): void {
		if ( ! current_user_can( Capabilities::REVIEW_QUEUE ) ) {
			wp_die( esc_html__( 'You do not have permission to access StockOps.', 'stockops' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'overview';
		if ( ! in_array( $tab, array( 'overview', 'suppliers', 'supplier-edit', 'review', 'logs', 'settings' ), true ) ) {
			$tab = 'overview';
		}

		if ( 'settings' === $tab && ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$tab = 'overview';
		}

		$stockops_view_data = $this->build_view_data( $tab );

		echo '<div class="wrap stockops-wrap">';
		include STOCKOPS_DIR . 'templates/admin/layout-header.php';
		include STOCKOPS_DIR . 'templates/admin/' . $tab . '.php';
		echo '</div>';
	}

	/**
	 * Handle Add/Edit Supplier submission.
	 */
	public function handle_save_supplier(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_save_supplier' );

		$supplier_id   = isset( $_POST['supplier_id'] ) ? absint( $_POST['supplier_id'] ) : 0;
		$supplier_name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$pool_mode     = isset( $_POST['pool_mode'] ) ? sanitize_key( wp_unslash( (string) $_POST['pool_mode'] ) ) : 'new';

		$pools_repo = new PoolRepository();
		if ( 'new' === $pool_mode ) {
			$new_pool_name = isset( $_POST['new_pool_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['new_pool_name'] ) ) : '';
			if ( '' === $new_pool_name ) {
				$new_pool_name = '' !== $supplier_name
					? sprintf(
						/* translators: %s: supplier name */
						__( '%s Warehouse', 'stockops' ),
						$supplier_name
					)
					: __( 'Primary Warehouse', 'stockops' );
			}
			$pool_id = $pools_repo->create_or_get( $new_pool_name );
		} else {
			$pool_id = isset( $_POST['pool_id'] ) ? absint( $_POST['pool_id'] ) : 0;
			if ( $pool_id <= 0 ) {
				$pool_id = $pools_repo->create_or_get( __( 'Primary Warehouse', 'stockops' ), 'primary-warehouse' );
			}
		}

		$feed_type = isset( $_POST['feed_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['feed_type'] ) ) : 'upload_csv';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately via esc_url_raw().
		$feed_url  = isset( $_POST['feed_url'] ) ? trim( esc_url_raw( wp_unslash( $_POST['feed_url'] ) ) ) : '';

		if ( str_starts_with( $feed_type, 'https_' ) ) {
			$url_check = Security::validate_https_feed_url( $feed_url );
			if ( ! $url_check['valid'] ) {
				$this->redirect_with_notice( 'supplier-edit', 'error', $url_check['error'], array( 'supplier_id' => $supplier_id ) );
			}
			$feed_url = $url_check['url'];
		}

		$payload = array(
			'pool_id'               => $pool_id,
			'name'                  => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '',
			'feed_type'             => $feed_type,
			'feed_url'              => $feed_url,
			'schedule_interval'     => isset( $_POST['schedule_interval'] ) ? sanitize_key( wp_unslash( (string) $_POST['schedule_interval'] ) ) : 'manual',
			'safety_buffer'         => isset( $_POST['safety_buffer'] ) ? absint( $_POST['safety_buffer'] ) : 0,
			'freshness_limit_hours' => isset( $_POST['freshness_limit_hours'] ) ? max( 1, absint( $_POST['freshness_limit_hours'] ) ) : 48,
			'swing_threshold_pct'   => isset( $_POST['swing_threshold_pct'] ) ? max( 1, absint( $_POST['swing_threshold_pct'] ) ) : 50,
			'min_row_ratio_pct'     => isset( $_POST['min_row_ratio_pct'] ) ? min( 100, absint( $_POST['min_row_ratio_pct'] ) ) : 50,
			'auto_commit_clean'     => ! empty( $_POST['auto_commit_clean'] ) ? 1 : 0,
			'is_active'             => ! empty( $_POST['is_active'] ) ? 1 : 0,
			'column_map'            => array(
				'identifier_type' => isset( $_POST['identifier_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['identifier_type'] ) ) : 'sku',
				'identifier_col'  => isset( $_POST['identifier_col'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['identifier_col'] ) ) : 'sku',
				'qty_col'         => isset( $_POST['qty_col'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['qty_col'] ) ) : 'qty',
				'timestamp_col'   => isset( $_POST['timestamp_col'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['timestamp_col'] ) ) : '',
				'order_ref_col'   => isset( $_POST['order_ref_col'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['order_ref_col'] ) ) : '',
				'pool_col'        => isset( $_POST['pool_col'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['pool_col'] ) ) : '',
				'delimiter'       => isset( $_POST['delimiter'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['delimiter'] ) ) : '',
			),
		);

		$repo = new SupplierRepository();
		if ( $supplier_id > 0 ) {
			$repo->update( $supplier_id, $payload );
		} else {
			$supplier_id = $repo->create( $payload );
		}

		if ( ! empty( $_POST['make_authoritative'] ) && $supplier_id > 0 ) {
			$pools_repo->set_authoritative_supplier( $pool_id, $supplier_id );
		}

		$saved = $repo->find( $supplier_id );
		if ( null !== $saved ) {
			( new ActionSchedulerRunner() )->sync_supplier_schedule( $saved );
		}

		$this->redirect_with_notice( 'suppliers', 'success', __( 'Supplier profile saved.', 'stockops' ) );
	}

	/**
	 * Handle supplier deletion.
	 */
	public function handle_delete_supplier(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		$supplier_id = isset( $_GET['supplier_id'] ) ? absint( $_GET['supplier_id'] ) : 0;
		check_admin_referer( 'stockops_delete_supplier_' . $supplier_id );

		if ( function_exists( 'as_unschedule_all_actions' ) && $supplier_id > 0 ) {
			as_unschedule_all_actions( 'stockops_fetch_feed', array( 'supplier_id' => $supplier_id ), ActionSchedulerRunner::GROUP );
		}

		( new SupplierRepository() )->delete( $supplier_id );
		$this->redirect_with_notice( 'suppliers', 'success', __( 'Supplier deleted.', 'stockops' ) );
	}

	/**
	 * Handle changing the authoritative supplier for a shared physical pool.
	 */
	public function handle_set_pool_authority(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_set_pool_authority' );

		$pool_id     = isset( $_POST['pool_id'] ) ? absint( $_POST['pool_id'] ) : 0;
		$supplier_id = isset( $_POST['authoritative_supplier_id'] ) ? absint( $_POST['authoritative_supplier_id'] ) : 0;

		if ( $pool_id > 0 && $supplier_id > 0 ) {
			( new PoolRepository() )->set_authoritative_supplier( $pool_id, $supplier_id );
		}

		$this->redirect_with_notice( 'suppliers', 'success', __( 'Pool authoritative feed updated.', 'stockops' ) );
	}

	/**
	 * Handle manual CSV/TSV file upload and preview run.
	 */
	public function handle_upload_feed(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_upload_feed' );

		$supplier_id = isset( $_POST['supplier_id'] ) ? absint( $_POST['supplier_id'] ) : 0;
		$supplier    = ( new SupplierRepository() )->find( $supplier_id );
		if ( null === $supplier ) {
			$this->redirect_with_notice( 'suppliers', 'error', __( 'Select a valid supplier before uploading.', 'stockops' ) );
		}

		if ( empty( $_FILES['feed_file'] ) || ! is_array( $_FILES['feed_file'] ) ) {
			$this->redirect_with_notice( 'suppliers', 'error', __( 'Please choose a CSV or TSV file to upload.', 'stockops' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside PrivateStorage::save_uploaded_file().
		$stored = PrivateStorage::save_uploaded_file( $_FILES['feed_file'], $supplier_id );
		if ( empty( $stored['ok'] ) ) {
			$this->redirect_with_notice( 'suppliers', 'error', (string) ( $stored['error'] ?? __( 'Upload failed.', 'stockops' ) ) );
		}

		$source_ts = null;
		if ( ! empty( $_POST['source_timestamp'] ) ) {
			$parsed_ts = strtotime( sanitize_text_field( wp_unslash( (string) $_POST['source_timestamp'] ) ) );
			if ( false !== $parsed_ts ) {
				$source_ts = gmdate( 'Y-m-d H:i:s', $parsed_ts );
			}
		}

		$review = new ReviewQueueService();
		$result = $review->run_synchronously(
			$supplier_id,
			(string) $stored['file_hash'],
			(string) $stored['path_rel'],
			$source_ts
		);

		if ( empty( $result['ok'] ) ) {
			$this->redirect_with_notice(
				'logs',
				'error',
				sprintf(
					/* translators: %s: block reason */
					__( 'Feed run blocked: %s', 'stockops' ),
					(string) ( $result['reason'] ?? '' )
				)
			);
		}

		$this->redirect_with_notice(
			'review',
			'success',
			sprintf(
				/* translators: 1: matched rows, 2: review items created */
				__( 'Feed parsed cleanly (%1$d matched products, %2$d review items ready).', 'stockops' ),
				(int) ( $result['matched_rows'] ?? 0 ),
				(int) ( $result['review_items_created'] ?? 0 )
			)
		);
	}

	/**
	 * Trigger immediate HTTPS feed fetch for a supplier.
	 */
	public function handle_run_supplier_now(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		$supplier_id = isset( $_GET['supplier_id'] ) ? absint( $_GET['supplier_id'] ) : 0;
		check_admin_referer( 'stockops_run_supplier_' . $supplier_id );

		$runner = new ActionSchedulerRunner();
		$runner->handle_fetch_feed( $supplier_id );

		$this->redirect_with_notice( 'review', 'success', __( 'Feed fetch executed. Review any generated proposals below.', 'stockops' ) );
	}

	/**
	 * Handle Review Queue single and bulk actions (approve, reject, recalculate, confirm_sale).
	 */
	public function handle_review_action(): void {
		if ( ! current_user_can( Capabilities::REVIEW_QUEUE ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_review_action' );

		$action  = isset( $_POST['review_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['review_action'] ) ) : '';
		$ids     = isset( $_POST['review_ids'] ) && is_array( $_POST['review_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['review_ids'] ) ) : array();
		$single  = isset( $_POST['single_id'] ) ? absint( $_POST['single_id'] ) : 0;
		if ( $single > 0 ) {
			$ids = array( $single );
		}

		$service = new ReviewQueueService();
		$user_id = get_current_user_id();

		if ( 'approve' === $action ) {
			$res = $service->approve_items( $ids, $user_id, true );
			$msg = sprintf(
				/* translators: 1: committed count, 2: stale conflict count, 3: blocked count */
				__( 'Committed %1$d stock update(s). %2$d stale conflict(s) recalculated. %3$d blocked.', 'stockops' ),
				$res['committed'],
				$res['stale_conflict'],
				$res['blocked']
			);
			$this->redirect_with_notice( 'review', $res['stale_conflict'] > 0 || $res['blocked'] > 0 ? 'warning' : 'success', $msg );
		}

		if ( 'reject' === $action ) {
			$count = $service->reject_items( $ids, $user_id );
			$this->redirect_with_notice(
				'review',
				'success',
				sprintf(
					/* translators: %d: rejected count */
					__( 'Rejected %d review item(s). Live stock unchanged.', 'stockops' ),
					$count
				)
			);
		}

		if ( 'recalculate' === $action ) {
			foreach ( $ids as $rid ) {
				$service->recalculate_item( $rid );
			}
			$this->redirect_with_notice( 'review', 'success', __( 'Selected review items recalculated against live stock and recent orders.', 'stockops' ) );
		}

		if ( 'confirm_sale_counted' === $action && $single > 0 ) {
			$service->confirm_sale_resolution( $single, true, $user_id );
			$this->redirect_with_notice( 'review', 'success', __( 'Confirmed supplier counted recent sale(s). Ready to approve.', 'stockops' ) );
		}

		if ( 'confirm_sale_uncounted' === $action && $single > 0 ) {
			$service->confirm_sale_resolution( $single, false, $user_id );
			$this->redirect_with_notice( 'review', 'success', __( 'Confirmed supplier has NOT counted recent sale(s). Deduction retained.', 'stockops' ) );
		}

		$this->redirect_with_notice( 'review', 'warning', __( 'No review items were selected.', 'stockops' ) );
	}

	/**
	 * Retry an interrupted or failed feed run safely without repeating completed rows.
	 */
	public function handle_retry_run(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		$run_id = isset( $_GET['run_id'] ) ? absint( $_GET['run_id'] ) : 0;
		check_admin_referer( 'stockops_retry_run_' . $run_id );

		if ( $run_id > 0 ) {
			( new ActionSchedulerRunner() )->dispatch_run_pipeline( $run_id );
		}

		$this->redirect_with_notice( 'logs', 'success', __( 'Batch retry triggered safely.', 'stockops' ) );
	}

	/**
	 * Stream formula-safe CSV export.
	 */
	public function handle_export_csv(): void {
		if ( ! current_user_can( Capabilities::VIEW_LOGS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_export_csv' );

		$report = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( (string) $_GET['report'] ) ) : 'review';
		( new CsvExporter() )->stream_download( $report );
	}

	/**
	 * Download a ready-to-upload sample CSV using the store's first few product SKUs.
	 */
	public function handle_download_sample_csv(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SUPPLIERS ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_sample_csv' );

		( new CsvExporter() )->stream_sample_csv();
	}

	/**
	 * Dismiss or reopen the First-Install Setup Walkthrough.
	 */
	public function handle_toggle_guide(): void {
		if ( ! current_user_can( Capabilities::REVIEW_QUEUE ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'stockops' ) );
		}
		check_admin_referer( 'stockops_toggle_guide' );

		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( (string) $_GET['mode'] ) ) : 'dismiss';
		update_option( 'stockops_guide_dismissed', 'dismiss' === $mode ? 1 : 0, false );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&tab=overview' ) );
		exit;
	}

	/**
	 * Gather template data for the active tab.
	 *
	 * @param string $tab Active tab slug.
	 * @return array<string, mixed>
	 */
	private function build_view_data( string $tab ): array {
		global $wpdb;

		$pools_repo     = new PoolRepository();
		$suppliers_repo = new SupplierRepository();

		$t_review = SchemaManager::table( 'review_items' );
		$t_runs   = SchemaManager::table( 'feed_runs' );
		$t_audit  = SchemaManager::table( 'audit_logs' );
		$t_supp   = SchemaManager::table( 'suppliers' );
		$t_pools  = SchemaManager::table( 'source_pools' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps review table.
		$pending_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE status IN ('pending', 'stale_conflict')
					AND (proposed_stock != COALESCE(expected_live_stock, -1) OR (flags_json != '[]' AND flags_json != '[\"old_file_repeated\"]'))",
				$t_review
			)
		);

		$data = array(
			'active_tab'       => $tab,
			'pending_count'    => $pending_count,
			'guide_dismissed'  => (bool) get_option( 'stockops_guide_dismissed', false ),
			'write_allowed'    => Security::is_write_allowed(),
			'read_only_option' => (bool) get_option( 'stockops_read_only_mode', false ),
			'pools'            => $pools_repo->all_with_counts(),
			'suppliers'        => $suppliers_repo->all(),
		);

		if ( 'overview' === $tab ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
			$blocked_runs = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('blocked', 'failed')", $t_runs )
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
			$total_runs = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t_runs )
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps audit table.
			$last_commit = (string) $wpdb->get_var(
				$wpdb->prepare( "SELECT created_at FROM %i WHERE result = 'committed' ORDER BY id DESC LIMIT 1", $t_audit )
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
			$recent_runs = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.*, s.name AS supplier_name FROM %i r LEFT JOIN %i s ON s.id = r.supplier_id ORDER BY r.id DESC LIMIT 5',
					$t_runs,
					$t_supp
				),
				ARRAY_A
			);

			$data['blocked_runs']      = $blocked_runs;
			$data['total_runs']        = $total_runs;
			$data['last_commit']       = $last_commit;
			$data['recent_runs']       = is_array( $recent_runs ) ? $recent_runs : array();
			$data['overdue_suppliers'] = ( new AlertNotifier() )->get_overdue_suppliers();
		}

		if ( 'supplier-edit' === $tab ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$sid                 = isset( $_GET['supplier_id'] ) ? absint( $_GET['supplier_id'] ) : 0;
			$editing             = $sid > 0 ? $suppliers_repo->find( $sid ) : null;
			$data['supplier']    = $editing;
			$data['column_map']  = null !== $editing
				? $suppliers_repo->decode_column_map( $editing )
				: array(
					'identifier_type' => 'sku',
					'identifier_col'  => 'sku',
					'qty_col'         => 'qty',
					'timestamp_col'   => '',
					'order_ref_col'   => '',
					'pool_col'        => '',
					'delimiter'       => '',
				);
		}

		if ( 'review' === $tab ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status_filter   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : 'actionable';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$supplier_filter = isset( $_GET['supplier_id'] ) ? absint( $_GET['supplier_id'] ) : 0;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$flag_filter     = isset( $_GET['flag'] ) ? sanitize_key( wp_unslash( (string) $_GET['flag'] ) ) : '';

			$where  = array( '1=1' );
			$params = array();

			if ( 'actionable' === $status_filter ) {
				$where[] = "r.status IN ('pending', 'approved', 'stale_conflict') AND (r.proposed_stock != COALESCE(r.expected_live_stock, -1) OR (r.flags_json != '[]' AND r.flags_json != '[\"old_file_repeated\"]'))";
			} elseif ( 'open' === $status_filter ) {
				$where[] = "r.status IN ('pending', 'approved', 'stale_conflict')";
			} elseif ( in_array( $status_filter, array( 'pending', 'approved', 'stale_conflict', 'committed', 'rejected' ), true ) ) {
				$where[]  = 'r.status = %s';
				$params[] = $status_filter;
			}

			if ( $supplier_filter > 0 ) {
				$where[]  = 'r.supplier_id = %d';
				$params[] = $supplier_filter;
			}

			if ( '' !== $flag_filter ) {
				$where[]  = 'r.flags_json LIKE %s';
				$params[] = '%' . $wpdb->esc_like( $flag_filter ) . '%';
			}

			$where_sql = implode( ' AND ', $where );
			$sql       = "SELECT r.*, s.name AS supplier_name, p.name AS pool_name
				FROM %i r
				LEFT JOIN %i s ON s.id = r.supplier_id
				LEFT JOIN %i p ON p.id = r.pool_id
				WHERE {$where_sql}
				ORDER BY r.id DESC
				LIMIT 150";

			$all_params = array_merge( array( $t_review, $t_supp, $t_pools ), $params );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Static allow-listed WHERE fragments and prepared parameters.
			$items = $wpdb->get_results( $wpdb->prepare( $sql, $all_params ), ARRAY_A );

			$data['review_items']    = is_array( $items ) ? $items : array();
			$data['status_filter']   = $status_filter;
			$data['supplier_filter'] = $supplier_filter;
			$data['flag_filter']     = $flag_filter;
		}

		if ( 'logs' === $tab ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$subtab = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( (string) $_GET['view'] ) ) : 'runs';
			if ( ! in_array( $subtab, array( 'runs', 'audit' ), true ) ) {
				$subtab = 'runs';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps runs table.
			$runs = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT r.*, s.name AS supplier_name FROM %i r LEFT JOIN %i s ON s.id = r.supplier_id ORDER BY r.id DESC LIMIT 100',
					$t_runs,
					$t_supp
				),
				ARRAY_A
			);

			$data['log_view']   = $subtab;
			$data['runs']       = is_array( $runs ) ? $runs : array();
			$data['audit_logs'] = ( new AuditLogger() )->list_logs( '', 100, 0 );
		}

		return $data;
	}

	/**
	 * Redirect cleanly back to a StockOps tab with a flash message.
	 *
	 * @param string               $tab        Target tab.
	 * @param string               $type       Notice type (`success`, `warning`, `error`).
	 * @param string               $message    Notice text.
	 * @param array<string, mixed> $extra_args Extra query params.
	 */
	private function redirect_with_notice( string $tab, string $type, string $message, array $extra_args = array() ): void {
		set_transient(
			'stockops_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);

		$url = add_query_arg(
			array_merge(
				array(
					'page' => self::MENU_SLUG,
					'tab'  => $tab,
				),
				$extra_args
			),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}
}

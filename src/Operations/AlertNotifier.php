<?php
/**
 * Failure, blocked-run, and stale-feed alert notifications.
 *
 * @package StockOps\Operations
 */

declare(strict_types=1);

namespace StockOps\Operations;

use StockOps\Core\Capabilities;
use StockOps\Core\Security;
use StockOps\Suppliers\SupplierRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Handles admin alert banners and failure emails.
 */
final class AlertNotifier {

	/**
	 * Register WP admin notices for stale or failed/blocked feeds on StockOps pages.
	 */
	public function register_admin_notices(): void {
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
	}

	/**
	 * Notify configured admin email when a feed run fails or is blocked.
	 *
	 * @param array<string, mixed> $supplier Supplier row.
	 * @param int                  $run_id   Feed run ID.
	 * @param string               $status   Status (`blocked` or `failed`).
	 * @param string               $reason   Redacted failure reason.
	 */
	public function notify_run_issue( array $supplier, int $run_id, string $status, string $reason ): void {
		$clean_reason = Security::redact_text( $reason );

		set_transient(
			'stockops_last_alert_notice',
			array(
				'supplier_name' => (string) ( $supplier['name'] ?? '' ),
				'run_id'        => $run_id,
				'status'        => $status,
				'reason'        => $clean_reason,
				'time'          => Security::current_utc(),
			),
			DAY_IN_SECONDS
		);

		if ( ! (bool) get_option( 'stockops_enable_email_alerts', 1 ) ) {
			return;
		}

		$to = sanitize_email( (string) get_option( 'stockops_alert_email', '' ) );
		if ( '' === $to ) {
			return;
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: 1: site name, 2: supplier name, 3: status */
			__( '[%1$s] StockOps Alert: %2$s run %3$s', 'stockops' ),
			$site_name,
			(string) ( $supplier['name'] ?? 'Supplier' ),
			$status
		);

		$body = sprintf(
			/* translators: 1: supplier name, 2: run ID, 3: status, 4: reason, 5: review URL */
			__( "Supplier: %1\$s\nRun ID: #%2\$d\nStatus: %3\$s\nReason: %4\$s\n\nNo WooCommerce stock was modified by this run.\nInspect logs: %5\$s", 'stockops' ),
			(string) ( $supplier['name'] ?? 'Supplier' ),
			$run_id,
			$status,
			$clean_reason,
			admin_url( 'admin.php?page=stockops&tab=logs' )
		);

		wp_mail( $to, $subject, $body );
	}

	/**
	 * Return active scheduled suppliers that have exceeded their last-success freshness threshold.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_overdue_suppliers(): array {
		$repo      = new SupplierRepository();
		$suppliers = $repo->all_active();
		$overdue   = array();
		$now       = time();

		foreach ( $suppliers as $supplier ) {
			if ( 'manual' === (string) ( $supplier['schedule_interval'] ?? 'manual' ) ) {
				continue;
			}

			$limit_hours = max( 1, (int) ( $supplier['freshness_limit_hours'] ?? 48 ) );
			$last_ok     = (string) ( $supplier['last_success_at'] ?? '' );

			if ( '' === $last_ok ) {
				$created_ts = strtotime( (string) $supplier['created_at'] . ' UTC' );
				if ( false !== $created_ts && ( $now - $created_ts ) > ( $limit_hours * 3600 ) ) {
					$overdue[] = $supplier;
				}
				continue;
			}

			$last_ts = strtotime( $last_ok . ' UTC' );
			if ( false !== $last_ts && ( $now - $last_ts ) > ( $limit_hours * 3600 ) ) {
				$overdue[] = $supplier;
			}
		}

		return $overdue;
	}

	/**
	 * Render light-themed WP admin notices on StockOps pages.
	 */
	public function render_admin_notices(): void {
		if ( ! current_user_can( Capabilities::REVIEW_QUEUE ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( 'stockops' !== $page ) {
			return;
		}

		$alert = get_transient( 'stockops_last_alert_notice' );
		if ( is_array( $alert ) && ! empty( $alert['reason'] ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>' .
				esc_html__( 'StockOps Feed Protection:', 'stockops' ) . '</strong> ' .
				esc_html(
					sprintf(
						'%s (Run #%d - %s): %s',
						(string) $alert['supplier_name'],
						(int) $alert['run_id'],
						(string) $alert['status'],
						(string) $alert['reason']
					)
				) .
				'</p></div>';
		}

		$overdue = $this->get_overdue_suppliers();
		if ( ! empty( $overdue ) ) {
			$names = implode( ', ', array_map( static fn( array $s ): string => (string) $s['name'], $overdue ) );
			echo '<div class="notice notice-warning"><p><strong>' .
				esc_html__( 'Overdue Scheduled Feeds:', 'stockops' ) . '</strong> ' .
				esc_html( $names ) .
				'</p></div>';
		}
	}
}

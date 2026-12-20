<?php
/**
 * HPOS-safe append-only order event ledger and per-pool confirmation service.
 *
 * @package StockOps\Orders
 */

declare(strict_types=1);

namespace StockOps\Orders;

use StockOps\Core\Database\SchemaManager;
use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Records sales, cancellations, and confirmed restocks exactly once using unique idempotency keys.
 */
final class OrderEventRecorder {

	/**
	 * Register WooCommerce HPOS-compatible stock lifecycle hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'on_reduce_order_stock' ), 10, 1 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'on_restore_order_stock' ), 10, 1 );
		add_action( 'woocommerce_restock_refunded_item', array( $this, 'on_restock_refunded_item' ), 10, 5 );
	}

	/**
	 * Record local sales when WooCommerce reduces stock for an order.
	 *
	 * @param \WC_Order|int $order WooCommerce order object or ID.
	 */
	public function on_reduce_order_stock( \WC_Order|int $order ): void {
		$wc_order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( ! $wc_order instanceof \WC_Order ) {
			return;
		}

		foreach ( $wc_order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || ! $product->managing_stock() ) {
				continue;
			}

			$qty = (int) $item->get_quantity();
			if ( $qty <= 0 ) {
				continue;
			}

			$product_id      = $product->get_id();
			$idempotency_key = sprintf( 'order:%d:item:%d:sale', $wc_order->get_id(), (int) $item_id );

			$this->record_event(
				$idempotency_key,
				$wc_order->get_id(),
				(int) $item_id,
				$product_id,
				'sale',
				$qty
			);
		}
	}

	/**
	 * Record stock restoration when a cancelled/failed order restores stock.
	 *
	 * @param \WC_Order|int $order WooCommerce order object or ID.
	 */
	public function on_restore_order_stock( \WC_Order|int $order ): void {
		$wc_order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		if ( ! $wc_order instanceof \WC_Order ) {
			return;
		}

		foreach ( $wc_order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || ! $product->managing_stock() ) {
				continue;
			}

			$qty = (int) $item->get_quantity();
			if ( $qty <= 0 ) {
				continue;
			}

			$product_id      = $product->get_id();
			$idempotency_key = sprintf( 'order:%d:item:%d:cancellation', $wc_order->get_id(), (int) $item_id );

			$this->record_event(
				$idempotency_key,
				$wc_order->get_id(),
				(int) $item_id,
				$product_id,
				'cancellation',
				-$qty
			);
		}
	}

	/**
	 * Record a confirmed restock ONLY when WooCommerce actually restocks a refunded item.
	 * Refunds without returned stock never trigger this hook.
	 *
	 * @param int         $product_id Product or variation ID.
	 * @param int|float   $old_stock  Stock before restock.
	 * @param int|float   $new_stock  Stock after restock.
	 * @param \WC_Order   $order      WooCommerce order.
	 * @param \WC_Product $product    Product object.
	 */
	public function on_restock_refunded_item(
		int $product_id,
		int|float $old_stock,
		int|float $new_stock,
		\WC_Order $order,
		\WC_Product $product
	): void {
		$delta = (int) $new_stock - (int) $old_stock;
		if ( $delta <= 0 ) {
			return;
		}

		$idempotency_key = sprintf(
			'order:%d:product:%d:restock:%d:%d',
			$order->get_id(),
			$product_id,
			(int) $old_stock,
			(int) $new_stock
		);

		$this->record_event(
			$idempotency_key,
			$order->get_id(),
			0,
			$product_id,
			'confirmed_restock',
			-$delta
		);
	}

	/**
	 * Insert an order event idempotently into the append-only ledger.
	 *
	 * @param string $idempotency_key Unique key.
	 * @param int    $order_id        WC Order ID.
	 * @param int    $order_item_id   WC Order Item ID.
	 * @param int    $product_id      Product/variation ID.
	 * @param string $event_type      One of: sale, cancellation, confirmed_restock.
	 * @param int    $qty_delta       Signed delta added to unconfirmed sales (+ for sale, - for cancel/restock).
	 * @param string $occurred_at     Optional UTC datetime.
	 */
	public function record_event(
		string $idempotency_key,
		int $order_id,
		int $order_item_id,
		int $product_id,
		string $event_type,
		int $qty_delta,
		string $occurred_at = ''
	): int {
		global $wpdb;
		$table = SchemaManager::table( 'order_events' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps ledger table.
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE idempotency_key = %s',
				$table,
				$idempotency_key
			)
		);

		if ( null !== $existing ) {
			return (int) $existing;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps ledger table.
		$wpdb->insert(
			$table,
			array(
				'idempotency_key' => $idempotency_key,
				'order_id'        => $order_id,
				'order_item_id'   => $order_item_id,
				'product_id'      => $product_id,
				'event_type'      => $event_type,
				'qty_delta'       => $qty_delta,
				'occurred_at'     => '' !== $occurred_at ? $occurred_at : Security::current_utc(),
			),
			array( '%s', '%d', '%d', '%d', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch unconfirmed order events for a product within a specific physical source pool.
	 *
	 * @param int $product_id Product/variation ID.
	 * @param int $pool_id    Physical source pool ID.
	 * @return array{net_qty: int, event_ids: int[], order_ids: int[]}
	 */
	public function get_unconfirmed_sales_for_pool( int $product_id, int $pool_id ): array {
		global $wpdb;
		$t_events   = SchemaManager::table( 'order_events' );
		$t_confirms = SchemaManager::table( 'order_confirmations' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps ledger table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id, e.order_id, e.qty_delta
				FROM %i e
				LEFT JOIN %i c
					ON c.order_event_id = e.id AND c.pool_id = %d
				WHERE e.product_id = %d
					AND c.id IS NULL
				ORDER BY e.occurred_at ASC, e.id ASC',
				$t_events,
				$t_confirms,
				$pool_id,
				$product_id
			),
			ARRAY_A
		);

		$net_qty   = 0;
		$event_ids = array();
		$order_ids = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$net_qty    += (int) $row['qty_delta'];
				$event_ids[] = (int) $row['id'];
				$order_ids[] = (int) $row['order_id'];
			}
		}

		return array(
			'net_qty'   => max( 0, $net_qty ),
			'event_ids' => $event_ids,
			'order_ids' => array_values( array_unique( $order_ids ) ),
		);
	}

	/**
	 * Mark specific order event IDs as confirmed by a physical source pool.
	 *
	 * @param int[]  $event_ids    Order event IDs.
	 * @param int    $pool_id      Source pool ID.
	 * @param int    $supplier_id  Supplier ID.
	 * @param string $confirmed_by Source (`operator`, `feed_ref`, `system`).
	 * @param int    $user_id      WP User ID.
	 */
	public function confirm_events_for_pool(
		array $event_ids,
		int $pool_id,
		int $supplier_id,
		string $confirmed_by = 'operator',
		int $user_id = 0
	): int {
		global $wpdb;
		$table     = SchemaManager::table( 'order_confirmations' );
		$now       = Security::current_utc();
		$confirmed = 0;

		foreach ( array_unique( array_map( 'absint', $event_ids ) ) as $event_id ) {
			if ( $event_id <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps confirmation table.
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE order_event_id = %d AND pool_id = %d',
					$table,
					$event_id,
					$pool_id
				)
			);

			if ( null !== $exists ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom StockOps confirmation table.
			$inserted = $wpdb->insert(
				$table,
				array(
					'order_event_id'       => $event_id,
					'pool_id'              => $pool_id,
					'supplier_id'          => $supplier_id,
					'confirmed_by'         => sanitize_key( $confirmed_by ),
					'confirmed_by_user_id' => $user_id,
					'confirmed_at'         => $now,
				),
				array( '%d', '%d', '%d', '%s', '%d', '%s' )
			);

			if ( false !== $inserted ) {
				++$confirmed;
			}
		}

		return $confirmed;
	}

	/**
	 * If a supplier feed row includes an order_ref matching an unconfirmed WooCommerce order ID/number,
	 * confirm that order's events for the given pool automatically.
	 *
	 * @param string $order_ref   Order reference string from feed.
	 * @param int    $product_id  Product ID.
	 * @param int    $pool_id     Source pool ID.
	 * @param int    $supplier_id Supplier ID.
	 */
	public function confirm_by_order_ref( string $order_ref, int $product_id, int $pool_id, int $supplier_id ): bool {
		global $wpdb;
		$clean_ref = trim( ltrim( $order_ref, '#' ) );
		if ( '' === $clean_ref || ! ctype_digit( $clean_ref ) ) {
			return false;
		}

		$order_id = absint( $clean_ref );
		if ( $order_id <= 0 ) {
			return false;
		}

		$t_events = SchemaManager::table( 'order_events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps ledger table.
		$ids      = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE order_id = %d AND product_id = %d',
				$t_events,
				$order_id,
				$product_id
			)
		);

		if ( empty( $ids ) ) {
			return false;
		}

		return $this->confirm_events_for_pool(
			array_map( 'intval', $ids ),
			$pool_id,
			$supplier_id,
			'feed_ref',
			0
		) > 0;
	}

	/**
	 * Check whether new unconfirmed order events arrived for a product after a given UTC timestamp.
	 *
	 * @param int    $product_id Product ID.
	 * @param int    $pool_id    Pool ID.
	 * @param string $since_utc  Evaluation UTC timestamp.
	 */
	public function has_new_events_since( int $product_id, int $pool_id, string $since_utc ): bool {
		global $wpdb;
		$t_events   = SchemaManager::table( 'order_events' );
		$t_confirms = SchemaManager::table( 'order_confirmations' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom StockOps ledger table.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*)
				FROM %i e
				LEFT JOIN %i c ON c.order_event_id = e.id AND c.pool_id = %d
				WHERE e.product_id = %d
					AND e.occurred_at > %s
					AND c.id IS NULL',
				$t_events,
				$t_confirms,
				$pool_id,
				$product_id,
				$since_utc
			)
		);

		return $count > 0;
	}
}

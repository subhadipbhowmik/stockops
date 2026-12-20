<?php
/**
 * String-safe WooCommerce product matcher (SKU, supplier code, GTIN, ISBN).
 *
 * @package StockOps\Mapping
 */

declare(strict_types=1);

namespace StockOps\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Matches feed identifiers to WooCommerce products while preserving leading zeros
 * and routing shared parent variable stock to manual review.
 */
final class ProductMatcher {

	/**
	 * Match a feed identifier string to a WooCommerce product ID.
	 *
	 * @param string $raw_identifier  Trimmed identifier string (leading zeros preserved).
	 * @param string $identifier_type One of: sku, supplier_code, gtin, isbn.
	 * @return array{status: string, product_id: int|null, reason: string}
	 */
	public function match( string $raw_identifier, string $identifier_type = 'sku' ): array {
		$identifier = trim( $raw_identifier );
		if ( '' === $identifier ) {
			return array(
				'status'     => 'unmatched',
				'product_id' => null,
				'reason'     => __( 'Empty identifier.', 'stockops' ),
			);
		}

		$candidates = match ( $identifier_type ) {
			'supplier_code' => $this->find_by_meta_keys( $identifier, $this->meta_keys_for( 'supplier_code' ) ),
			'gtin'          => $this->find_by_meta_keys( $identifier, $this->meta_keys_for( 'gtin' ) ),
			'isbn'          => $this->find_by_meta_keys( $identifier, $this->meta_keys_for( 'isbn' ) ),
			default         => $this->find_by_sku_exact( $identifier ),
		};

		if ( empty( $candidates ) ) {
			return array(
				'status'     => 'unmatched',
				'product_id' => null,
				'reason'     => sprintf(
					/* translators: 1: identifier type, 2: identifier value */
					__( 'No WooCommerce product matched %1$s "%2$s".', 'stockops' ),
					$identifier_type,
					$identifier
				),
			);
		}

		if ( count( $candidates ) > 1 ) {
			return array(
				'status'     => 'duplicate',
				'product_id' => $candidates[0],
				'reason'     => sprintf(
					/* translators: %s: identifier string */
					__( 'Multiple WooCommerce products share identifier "%s".', 'stockops' ),
					$identifier
				),
			);
		}

		$product_id = (int) $candidates[0];
		$product    = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return array(
				'status'     => 'unmatched',
				'product_id' => null,
				'reason'     => __( 'Matched ID could not be loaded via WooCommerce product API.', 'stockops' ),
			);
		}

		// Guard against shared stock on variable parent products.
		if ( $product->is_type( 'variable' ) && $product->managing_stock() ) {
			return array(
				'status'     => 'shared_parent',
				'product_id' => $product_id,
				'reason'     => __( 'Variable parent product manages shared stock across variations; routed to review.', 'stockops' ),
			);
		}

		if ( $product->is_type( 'variable' ) ) {
			return array(
				'status'     => 'shared_parent',
				'product_id' => $product_id,
				'reason'     => __( 'Identifier matched a variable parent product rather than a specific variation; routed to review.', 'stockops' ),
			);
		}

		return array(
			'status'     => 'matched',
			'product_id' => $product_id,
			'reason'     => '',
		);
	}

	/**
	 * Find product IDs by exact SKU string comparison (preserving leading zeros).
	 *
	 * @param string $sku Exact SKU string.
	 * @return int[]
	 */
	private function find_by_sku_exact( string $sku ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact string-preserving lookup across leading-zero SKUs.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_sku'
					AND pm.meta_value = %s
					AND p.post_type IN ('product', 'product_variation')
					AND p.post_status != 'trash'",
				$sku
			),
			ARRAY_A
		);

		$matched = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				// Enforce strict PHP string comparison so "00123" never matches "123".
				if ( (string) $row['meta_value'] === $sku ) {
					$matched[] = (int) $row['post_id'];
				}
			}
		}

		if ( empty( $matched ) && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$wc_id = (int) wc_get_product_id_by_sku( $sku );
			if ( $wc_id > 0 ) {
				$prod = wc_get_product( $wc_id );
				if ( $prod instanceof \WC_Product && $prod->get_sku() === $sku ) {
					$matched[] = $wc_id;
				}
			}
		}

		return array_values( array_unique( $matched ) );
	}

	/**
	 * Find product IDs by exact meta_value string match across configured keys.
	 *
	 * @param string   $value     Exact identifier string.
	 * @param string[] $meta_keys Meta keys to check.
	 * @return int[]
	 */
	private function find_by_meta_keys( string $value, array $meta_keys ): array {
		global $wpdb;

		if ( empty( $meta_keys ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
		$params       = array_merge( $meta_keys, array( $value ) );

		$sql = "SELECT pm.post_id, pm.meta_value
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key IN ({$placeholders})
				AND pm.meta_value = %s
				AND p.post_type IN ('product', 'product_variation')
				AND p.post_status != 'trash'";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built from fixed array count and prepared below.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		$matched = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( (string) $row['meta_value'] === $value ) {
					$matched[] = (int) $row['post_id'];
				}
			}
		}

		return array_values( array_unique( $matched ) );
	}

	/**
	 * Return meta keys checked for a given identifier type.
	 *
	 * @param string $type Identifier type (`supplier_code`, `gtin`, `isbn`).
	 * @return string[]
	 */
	private function meta_keys_for( string $type ): array {
		$custom = get_option( 'stockops_custom_identifier_meta_keys', array() );
		$custom = is_array( $custom ) ? array_map( 'sanitize_key', $custom ) : array();

		$keys = match ( $type ) {
			'supplier_code' => array_merge( array( '_stockops_supplier_code' ), $custom ),
			'gtin'          => array_merge( array( '_global_unique_id', '_stockops_gtin', '_gtin', '_ean', '_upc' ), $custom ),
			'isbn'          => array_merge( array( '_global_unique_id', '_stockops_isbn', '_isbn' ), $custom ),
			default         => array( '_sku' ),
		};

		/**
		 * Filters the meta keys queried when matching supplier product identifiers.
		 *
		 * @param string[] $keys Meta keys.
		 * @param string   $type Identifier type.
		 */
		$filtered = (array) apply_filters( 'stockops_identifier_meta_keys', $keys, $type );
		return array_values( array_unique( array_filter( array_map( 'strval', $filtered ) ) ) );
	}
}

<?php
/**
 * Nonce and capability-protected internal REST API endpoints for StockOps admin UI.
 *
 * @package StockOps\Admin
 */

declare(strict_types=1);

namespace StockOps\Admin;

use StockOps\Core\Capabilities;
use StockOps\Core\Security;
use StockOps\Ingestion\CsvStreamParser;
use StockOps\Ingestion\FeedDownloader;
use StockOps\Ingestion\PrivateStorage;
use StockOps\Review\ReviewQueueService;
use StockOps\Suppliers\SupplierRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Provides REST endpoints for run status polling and 5-row CSV/TSV column preview.
 */
final class RestController {

	public const NAMESPACE = 'stockops/v1';

	/**
	 * Hook into rest_api_init.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/runs/(?P<id>\d+)/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_run_status' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::VIEW_LOGS ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/preview-feed',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview_feed' ),
				'permission_callback' => static fn(): bool => current_user_can( Capabilities::MANAGE_SUPPLIERS ),
			)
		);
	}

	/**
	 * Return status and counts for a feed run (for non-blocking batch polling).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_run_status( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$run_id = absint( $request->get_param( 'id' ) );
		$run    = ( new ReviewQueueService() )->get_run( $run_id );

		if ( null === $run ) {
			return new \WP_Error( 'stockops_run_not_found', __( 'Feed run not found.', 'stockops' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array(
				'id'           => (int) $run['id'],
				'status'       => (string) $run['status'],
				'total_rows'   => (int) $run['total_rows'],
				'matched_rows' => (int) $run['matched_rows'],
				'flagged_rows' => (int) $run['flagged_rows'],
				'error'        => Security::redact_text( (string) ( $run['error_message'] ?? '' ) ),
			)
		);
	}

	/**
	 * Preview headers and first 5 rows from an uploaded sample file or HTTPS feed URL.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview_feed( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$files     = $request->get_file_params();
		$feed_type = sanitize_key( (string) $request->get_param( 'feed_type' ) );
		$delimiter = (string) $request->get_param( 'delimiter' );
		$parser    = new CsvStreamParser();
		$sep       = $parser->resolve_delimiter( $feed_type, $delimiter );

		if ( ! empty( $files['sample_file'] ) && is_array( $files['sample_file'] ) ) {
			$stored = PrivateStorage::save_uploaded_file( $files['sample_file'], 0 );
			if ( empty( $stored['ok'] ) || empty( $stored['abs_path'] ) ) {
				return new \WP_Error(
					'stockops_preview_upload_failed',
					(string) ( $stored['error'] ?? __( 'Failed to read sample file.', 'stockops' ) ),
					array( 'status' => 400 )
				);
			}

			$preview = $parser->preview( (string) $stored['abs_path'], $sep, 5 );
			wp_delete_file( (string) $stored['abs_path'] );

			if ( empty( $preview['ok'] ) ) {
				return new \WP_Error( 'stockops_preview_parse_failed', (string) ( $preview['error'] ?? '' ), array( 'status' => 400 ) );
			}

			return rest_ensure_response( $preview );
		}

		$feed_url = trim( (string) $request->get_param( 'feed_url' ) );
		if ( '' !== $feed_url ) {
			$downloader = new FeedDownloader();
			$dl         = $downloader->download(
				array(
					'id'        => 0,
					'feed_type' => $feed_type,
					'feed_url'  => $feed_url,
				)
			);

			if ( empty( $dl['ok'] ) || empty( $dl['abs_path'] ) ) {
				return new \WP_Error(
					'stockops_preview_fetch_failed',
					(string) ( $dl['error'] ?? __( 'Unable to fetch feed URL.', 'stockops' ) ),
					array( 'status' => 400 )
				);
			}

			$preview = $parser->preview( (string) $dl['abs_path'], $sep, 5 );
			wp_delete_file( (string) $dl['abs_path'] );

			if ( empty( $preview['ok'] ) ) {
				return new \WP_Error( 'stockops_preview_parse_failed', (string) ( $preview['error'] ?? '' ), array( 'status' => 400 ) );
			}

			return rest_ensure_response( $preview );
		}

		return new \WP_Error(
			'stockops_preview_missing_source',
			__( 'Select a sample CSV/TSV file or provide an HTTPS feed URL to preview columns.', 'stockops' ),
			array( 'status' => 400 )
		);
	}
}

<?php
/**
 * Safe HTTPS supplier feed downloader with SSRF protection.
 *
 * @package StockOps\Ingestion
 */

declare(strict_types=1);

namespace StockOps\Ingestion;

use StockOps\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads remote CSV/TSV supplier feeds via wp_safe_remote_get().
 */
final class FeedDownloader {

	/**
	 * Fetch a supplier feed URL and store it in private storage.
	 *
	 * @param array<string, mixed> $supplier Supplier configuration row.
	 * @return array{ok: bool, path_rel?: string, abs_path?: string, file_hash?: string, last_modified?: string, error?: string}
	 */
	public function download( array $supplier ): array {
		$raw_url = (string) ( $supplier['feed_url'] ?? '' );
		$check   = Security::validate_https_feed_url( $raw_url );

		if ( ! $check['valid'] ) {
			return array(
				'ok'    => false,
				'error' => $check['error'],
			);
		}

		$max_bytes = (int) apply_filters( 'stockops_max_feed_bytes', 26214400 );
		$args      = array(
			'timeout'             => 30,
			'redirection'         => 3,
			'reject_unsafe_urls'  => ! (bool) apply_filters( 'stockops_allow_unsafe_feed_urls', false, $check['url'] ),
			'limit_response_size' => $max_bytes,
			'headers'             => array(
				'Accept' => 'text/csv, text/tab-separated-values, text/plain, */*',
			),
		);

		$response = wp_safe_remote_get( $check['url'], $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'error' => Security::redact_text( $response->get_error_message() ),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array(
				'ok'    => false,
				'error' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'Feed endpoint returned HTTP status %d.', 'stockops' ),
					$code
				),
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( '' === trim( $body ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Downloaded feed body was empty.', 'stockops' ),
			);
		}

		$head_sample = ltrim( substr( $body, 0, 256 ) );
		if ( preg_match( '/^<(?:!DOCTYPE\s+html|html|head|body)\b/i', $head_sample ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Feed URL returned an HTML webpage instead of a CSV/TSV file.', 'stockops' ),
			);
		}

		$ext    = str_contains( (string) ( $supplier['feed_type'] ?? '' ), 'tsv' ) ? 'tsv' : 'csv';
		$stored = PrivateStorage::save_downloaded_contents( $body, (int) $supplier['id'], $ext );
		if ( empty( $stored['ok'] ) ) {
			return $stored;
		}

		$last_modified_hdr = (string) wp_remote_retrieve_header( $response, 'last-modified' );
		$last_modified_utc = '';
		if ( '' !== $last_modified_hdr ) {
			$ts = strtotime( $last_modified_hdr );
			if ( false !== $ts ) {
				$last_modified_utc = gmdate( 'Y-m-d H:i:s', $ts );
			}
		}

		$stored['last_modified'] = $last_modified_utc;
		return $stored;
	}
}

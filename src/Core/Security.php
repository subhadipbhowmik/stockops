<?php
/**
 * Security utilities: SSRF validation, log redaction, CSV formula escaping, and UTC helpers.
 *
 * @package StockOps\Core
 */

declare(strict_types=1);

namespace StockOps\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Central security helper methods.
 */
final class Security {

	/**
	 * Query parameters redacted in logs and UI previews.
	 */
	private const SENSITIVE_QUERY_KEYS = array(
		'token',
		'access_token',
		'auth',
		'key',
		'api_key',
		'apikey',
		'secret',
		'password',
		'pass',
		'sig',
		'signature',
	);

	/**
	 * Keys redacted in audit JSON snapshots.
	 */
	private const SENSITIVE_ARRAY_KEYS = array(
		'password',
		'pass',
		'secret',
		'token',
		'api_key',
		'apikey',
		'auth',
		'authorization',
		'cookie',
	);

	/**
	 * Return current UTC MySQL datetime string.
	 */
	public static function current_utc(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Validate an external HTTPS feed URL against SSRF rules.
	 *
	 * @param string $raw_url Raw input URL.
	 * @return array{valid: bool, url: string, error: string}
	 */
	public static function validate_https_feed_url( string $raw_url ): array {
		$url = esc_url_raw( trim( $raw_url ), array( 'https' ) );
		if ( '' === $url ) {
			return array(
				'valid' => false,
				'url'   => '',
				'error' => __( 'Feed URL must use HTTPS and be a valid URL.', 'stockops' ),
			);
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return array(
				'valid' => false,
				'url'   => '',
				'error' => __( 'Only HTTPS feed URLs with a valid hostname are allowed.', 'stockops' ),
			);
		}

		$host = strtolower( (string) $parts['host'] );

		/**
		 * Filters whether local/private feed URLs are allowed (for staging/testing only).
		 *
		 * @param bool   $allow Default false.
		 * @param string $url   Sanitized URL.
		 */
		$allow_unsafe = (bool) apply_filters( 'stockops_allow_unsafe_feed_urls', false, $url );

		if ( ! $allow_unsafe ) {
			if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) {
				return array(
					'valid' => false,
					'url'   => '',
					'error' => __( 'Local and internal hostnames are blocked for security.', 'stockops' ),
				);
			}

			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return array(
						'valid' => false,
						'url'   => '',
						'error' => __( 'Private or reserved IP addresses are blocked.', 'stockops' ),
					);
				}
			} elseif ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
				return array(
					'valid' => false,
					'url'   => '',
					'error' => __( 'Feed URL failed WordPress safe URL validation.', 'stockops' ),
				);
			}
		}

		return array(
			'valid' => true,
			'url'   => $url,
			'error' => '',
		);
	}

	/**
	 * Redact credentials and sensitive query tokens from a URL.
	 *
	 * @param string $url Input URL.
	 */
	public static function redact_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}

		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$auth   = '';
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			$auth = '[REDACTED]@';
		}

		$host = $parts['host'];
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = $parts['path'] ?? '';

		$query_str = '';
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_vars );
			foreach ( $query_vars as $k => $v ) {
				if ( in_array( strtolower( (string) $k ), self::SENSITIVE_QUERY_KEYS, true ) ) {
					$query_vars[ $k ] = '[REDACTED]';
				}
			}
			$query_str = '?' . http_build_query( $query_vars );
		}

		return $scheme . $auth . $host . $port . $path . $query_str;
	}

	/**
	 * Redact sensitive URLs, bearer tokens, and server filesystem paths from log messages.
	 *
	 * @param string $text Raw message.
	 */
	public static function redact_text( string $text ): string {
		if ( '' === $text ) {
			return '';
		}

		$redacted = preg_replace_callback(
			'#https?://[^\s"\'<>]+#i',
			static fn( array $matches ): string => self::redact_url( $matches[0] ),
			$text
		);
		if ( is_string( $redacted ) ) {
			$text = $redacted;
		}

		$bearer_replaced = preg_replace( '/(Bearer\s+)[A-Za-z0-9\-\._~\+\/]+=*/i', '$1[REDACTED]', $text );
		if ( is_string( $bearer_replaced ) ) {
			$text = $bearer_replaced;
		}

		if ( defined( 'ABSPATH' ) ) {
			$norm_abspath = wp_normalize_path( (string) ABSPATH );
			$text         = str_replace( array( (string) ABSPATH, $norm_abspath ), '[WP_ROOT]/', $text );
		}

		return $text;
	}

	/**
	 * Recursively redact sensitive values in an array before logging.
	 *
	 * @param array<mixed> $data Input data.
	 * @return array<mixed>
	 */
	public static function redact_array( array $data ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$lower_key = strtolower( (string) $key );
			if ( in_array( $lower_key, self::SENSITIVE_ARRAY_KEYS, true ) ) {
				$out[ $key ] = '[REDACTED]';
				continue;
			}

			if ( is_array( $value ) ) {
				$out[ $key ] = self::redact_array( $value );
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = self::redact_text( $value );
			} else {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Guard against CSV formula injection when exporting cells.
	 *
	 * @param string $value Raw cell string.
	 */
	public static function escape_csv_cell( string $value ): string {
		$trimmed = ltrim( $value );
		if ( '' !== $trimmed && in_array( $trimmed[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Return true when StockOps is configured in Read-Only / Safe Mode or blocked by external stock owner filter.
	 *
	 * @param int $product_id Optional product ID for contextual filter evaluation.
	 */
	public static function is_write_allowed( int $product_id = 0 ): bool {
		if ( (bool) get_option( 'stockops_read_only_mode', false ) ) {
			return false;
		}

		/**
		 * Filters whether StockOps is permitted to write live stock quantities to WooCommerce.
		 * External inventory owners (e.g. InvFlux) can return false to enforce read-only mode.
		 *
		 * @param bool $allowed    Whether writes are allowed.
		 * @param int  $product_id WooCommerce product ID (0 for global check).
		 */
		return (bool) apply_filters( 'stockops_allow_stock_writes', true, $product_id );
	}
}

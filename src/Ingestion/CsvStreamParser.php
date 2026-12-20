<?php
/**
 * Streaming CSV/TSV parser that preserves leading zeros and avoids loading full files into memory.
 *
 * @package StockOps\Ingestion
 */

declare(strict_types=1);

namespace StockOps\Ingestion;

defined( 'ABSPATH' ) || exit;

/**
 * Streams CSV/TSV supplier files row by row using SplFileObject.
 */
final class CsvStreamParser {

	/**
	 * Determine effective delimiter for a supplier feed.
	 *
	 * @param string $feed_type    Supplier feed type.
	 * @param string $custom_delim Configured delimiter override.
	 */
	public function resolve_delimiter( string $feed_type, string $custom_delim = '' ): string {
		if ( '' !== $custom_delim ) {
			return 'tab' === $custom_delim ? "\t" : $custom_delim;
		}

		return str_contains( $feed_type, 'tsv' ) ? "\t" : ',';
	}

	/**
	 * Read header row and up to N sample data rows for interactive column mapping preview.
	 *
	 * @param string $abs_path  Absolute readable path.
	 * @param string $delimiter CSV/TSV delimiter.
	 * @param int    $max_rows  Number of sample rows.
	 * @return array{ok: bool, headers: string[], rows: array<int, string[]>, error?: string}
	 */
	public function preview( string $abs_path, string $delimiter = ',', int $max_rows = 5 ): array {
		if ( ! is_readable( $abs_path ) ) {
			return array(
				'ok'      => false,
				'headers' => array(),
				'rows'    => array(),
				'error'   => __( 'Feed file is not readable.', 'stockops' ),
			);
		}

		$file = new \SplFileObject( $abs_path, 'rb' );
		$headers = array();
		$rows    = array();
		$is_first = true;

		while ( ! $file->eof() ) {
			$line = $file->fgets();
			if ( false === $line ) {
				break;
			}
			if ( $is_first ) {
				$line     = $this->strip_utf8_bom( $line );
				$is_first = false;
			}
			if ( '' === trim( $line ) ) {
				continue;
			}

			$parsed = str_getcsv( $line, $delimiter, '"', '\\' );
			$parsed = array_map( static fn( $cell ): string => trim( (string) $cell ), $parsed );

			if ( empty( $headers ) ) {
				$headers = $parsed;
				continue;
			}

			$rows[] = $parsed;
			if ( count( $rows ) >= $max_rows ) {
				break;
			}
		}

		if ( empty( $headers ) ) {
			return array(
				'ok'      => false,
				'headers' => array(),
				'rows'    => array(),
				'error'   => __( 'No header row found in feed file.', 'stockops' ),
			);
		}

		return array(
			'ok'      => true,
			'headers' => $headers,
			'rows'    => $rows,
		);
	}

	/**
	 * Scan headers and verify structural integrity before inserting staging batches.
	 *
	 * @param string               $abs_path   Absolute file path.
	 * @param array<string,string> $column_map Mapped column names.
	 * @param string               $delimiter  Field delimiter.
	 * @return array{ok: bool, headers: string[], total_data_rows: int, malformed_rows: int, unclosed_quotes: bool, error?: string}
	 */
	public function inspect_file( string $abs_path, array $column_map, string $delimiter = ',' ): array {
		if ( ! is_readable( $abs_path ) ) {
			return array(
				'ok'              => false,
				'headers'         => array(),
				'total_data_rows' => 0,
				'malformed_rows'  => 0,
				'unclosed_quotes' => false,
				'error'           => __( 'Feed file could not be opened.', 'stockops' ),
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming large CSV without loading into memory.
		$handle = fopen( $abs_path, 'rb' );
		if ( false === $handle ) {
			return array(
				'ok'              => false,
				'headers'         => array(),
				'total_data_rows' => 0,
				'malformed_rows'  => 0,
				'unclosed_quotes' => false,
				'error'           => __( 'Failed to open feed stream.', 'stockops' ),
			);
		}

		$headers        = array();
		$total_rows     = 0;
		$malformed_rows = 0;
		$first_chunk    = true;
		$quote_count    = 0;

		try {
			while ( ( $row = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) !== false ) {
				if ( $first_chunk ) {
					if ( isset( $row[0] ) ) {
						$row[0] = $this->strip_utf8_bom( (string) $row[0] );
					}
					$first_chunk = false;
				}

				if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
					continue;
				}

				if ( empty( $headers ) ) {
					$headers = array_map( static fn( $h ): string => trim( (string) $h ), $row );
					continue;
				}

				++$total_rows;
				if ( count( $row ) !== count( $headers ) ) {
					++$malformed_rows;
				}
			}

			// Check for unbalanced double-quotes across the file (indicates mid-line truncation).
			rewind( $handle );
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Chunked quote-balance inspection.
				$chunk = fread( $handle, 65536 );
				if ( is_string( $chunk ) ) {
					$quote_count += substr_count( $chunk, '"' );
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing stream handle.
			fclose( $handle );
		}

		$unclosed_quotes = ( 0 !== ( $quote_count % 2 ) );

		return array(
			'ok'              => ! empty( $headers ) && $total_rows > 0 && ! $unclosed_quotes,
			'headers'         => $headers,
			'total_data_rows' => $total_rows,
			'malformed_rows'  => $malformed_rows,
			'unclosed_quotes' => $unclosed_quotes,
		);
	}

	/**
	 * Stream a slice of normalized data rows starting at 0-based data row offset.
	 *
	 * @param string               $abs_path   Absolute file path.
	 * @param array<string,string> $column_map Mapped columns.
	 * @param int                  $offset     0-based data row index.
	 * @param int                  $limit      Max rows to yield.
	 * @param string               $delimiter  Field delimiter.
	 * @return array{rows: array<int, array<string, mixed>>, has_more: bool}
	 */
	public function read_chunk( string $abs_path, array $column_map, int $offset, int $limit, string $delimiter = ',' ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming large CSV without loading into memory.
		$handle = fopen( $abs_path, 'rb' );
		if ( false === $handle ) {
			return array(
				'rows'     => array(),
				'has_more' => false,
			);
		}

		$headers     = array();
		$col_indexes = array();
		$data_index  = 0;
		$yielded     = array();
		$has_more    = false;
		$first_row   = true;
		$line_number = 0;

		try {
			while ( ( $row = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) !== false ) {
				++$line_number;

				if ( $first_row ) {
					if ( isset( $row[0] ) ) {
						$row[0] = $this->strip_utf8_bom( (string) $row[0] );
					}
					$first_row = false;
				}

				if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
					continue;
				}

				if ( empty( $headers ) ) {
					$headers     = array_map( static fn( $h ): string => trim( (string) $h ), $row );
					$col_indexes = $this->resolve_column_indexes( $headers, $column_map );
					continue;
				}

				if ( $data_index < $offset ) {
					++$data_index;
					continue;
				}

				if ( count( $yielded ) >= $limit ) {
					$has_more = true;
					break;
				}

				$yielded[] = $this->normalize_row( $row, $col_indexes, $line_number, $column_map );
				++$data_index;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing stream handle.
			fclose( $handle );
		}

		return array(
			'rows'     => $yielded,
			'has_more' => $has_more,
		);
	}

	/**
	 * Map configured column names (case-insensitive fallback) to 0-based CSV indexes.
	 *
	 * @param string[]             $headers    Header cells.
	 * @param array<string,string> $column_map Column config.
	 * @return array<string, int|null>
	 */
	private function resolve_column_indexes( array $headers, array $column_map ): array {
		$lower_map = array();
		foreach ( $headers as $idx => $name ) {
			$lower_map[ strtolower( trim( $name ) ) ] = $idx;
		}

		$lookup = static function ( string $target ) use ( $headers, $lower_map ): ?int {
			$clean = trim( $target );
			if ( '' === $clean ) {
				return null;
			}
			$exact = array_search( $clean, $headers, true );
			if ( false !== $exact ) {
				return (int) $exact;
			}
			$lower = strtolower( $clean );
			return $lower_map[ $lower ] ?? null;
		};

		return array(
			'identifier' => $lookup( (string) ( $column_map['identifier_col'] ?? '' ) ),
			'qty'        => $lookup( (string) ( $column_map['qty_col'] ?? '' ) ),
			'timestamp'  => $lookup( (string) ( $column_map['timestamp_col'] ?? '' ) ),
			'order_ref'  => $lookup( (string) ( $column_map['order_ref_col'] ?? '' ) ),
			'pool'       => $lookup( (string) ( $column_map['pool_col'] ?? '' ) ),
		);
	}

	/**
	 * Normalize a single parsed CSV/TSV row into string-safe fields.
	 *
	 * @param array<int, string|null> $row         Parsed CSV cells.
	 * @param array<string, int|null> $indexes     Column index map.
	 * @param int                     $line_number File line number.
	 * @param array<string, string>   $column_map  Supplier column map.
	 * @return array<string, mixed>
	 */
	private function normalize_row( array $row, array $indexes, int $line_number, array $column_map ): array {
		$get_str = static function ( ?int $idx ) use ( $row ): string {
			if ( null === $idx || ! array_key_exists( $idx, $row ) ) {
				return '';
			}
			// Strictly preserve leading zeros and trim whitespace only.
			return trim( (string) $row[ $idx ] );
		};

		$raw_id  = $get_str( $indexes['identifier'] );
		$raw_qty = $get_str( $indexes['qty'] );
		$valid   = '' !== $raw_id && preg_match( '/^-?\d+$/', $raw_qty );

		return array(
			'row_number'      => $line_number,
			'raw_identifier'  => $raw_id,
			'identifier_type' => (string) ( $column_map['identifier_type'] ?? 'sku' ),
			'reported_qty'    => $valid ? max( 0, (int) $raw_qty ) : 0,
			'raw_timestamp'   => $get_str( $indexes['timestamp'] ),
			'order_ref'       => $get_str( $indexes['order_ref'] ),
			'pool_override'   => $get_str( $indexes['pool'] ),
			'is_valid'        => $valid,
		);
	}

	/**
	 * Strip UTF-8 Byte Order Mark if present.
	 *
	 * @param string $text First line text.
	 */
	private function strip_utf8_bom( string $text ): string {
		if ( str_starts_with( $text, "\xEF\xBB\xBF" ) ) {
			return substr( $text, 3 );
		}
		return $text;
	}
}

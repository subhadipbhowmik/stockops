<?php
/**
 * Private file storage manager for uploaded/downloaded supplier feeds and lock files.
 *
 * @package StockOps\Ingestion
 */

declare(strict_types=1);

namespace StockOps\Ingestion;

defined( 'ABSPATH' ) || exit;

/**
 * Manages wp-content/uploads/stockops-private/ with public access denial files.
 */
final class PrivateStorage {

	/**
	 * Subdirectory inside wp_upload_dir()['basedir'].
	 */
	public const DIR_NAME = 'stockops-private';

	/**
	 * Maximum allowed feed file size in bytes (25 MB default).
	 */
	private const DEFAULT_MAX_BYTES = 26214400;

	/**
	 * Return absolute base path to private storage directory.
	 */
	public static function base_dir(): string {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . self::DIR_NAME;
	}

	/**
	 * Return absolute path to concurrency lock directory.
	 */
	public static function locks_dir(): string {
		return self::base_dir() . '/locks';
	}

	/**
	 * Ensure private directory and web-server protection files exist.
	 */
	public static function ensure_protected_directory(): bool {
		$base  = self::base_dir();
		$locks = self::locks_dir();

		if ( ! wp_mkdir_p( $base ) || ! wp_mkdir_p( $locks ) ) {
			return false;
		}

		$htaccess_path = $base . '/.htaccess';
		if ( ! file_exists( $htaccess_path ) ) {
			$htaccess = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess_path, $htaccess );
		}

		$web_config_path = $base . '/web.config';
		if ( ! file_exists( $web_config_path ) ) {
			$web_config = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $web_config_path, $web_config );
		}

		$index_path = $base . '/index.php';
		if ( ! file_exists( $index_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index_path, "<?php\n// Silence is golden.\n" );
		}

		$locks_index = $locks . '/index.php';
		if ( ! file_exists( $locks_index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $locks_index, "<?php\n// Silence is golden.\n" );
		}

		return true;
	}

	/**
	 * Validate and persist an uploaded CSV/TSV file into private storage.
	 *
	 * @param array<string, mixed> $file        Entry from $_FILES.
	 * @param int                  $supplier_id Supplier ID.
	 * @return array{ok: bool, path_rel?: string, abs_path?: string, file_hash?: string, error?: string}
	 */
	public static function save_uploaded_file( array $file, int $supplier_id ): array {
		if ( ! self::ensure_protected_directory() ) {
			return array(
				'ok'    => false,
				'error' => __( 'Could not initialize private storage directory.', 'stockops' ),
			);
		}

		$error_code = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $error_code ) {
			return array(
				'ok'    => false,
				'error' => __( 'File upload failed or no file was selected.', 'stockops' ),
			);
		}

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		$orig     = sanitize_file_name( (string) ( $file['name'] ?? 'feed.csv' ) );
		$size     = (int) ( $file['size'] ?? 0 );

		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Invalid uploaded file source.', 'stockops' ),
			);
		}

		$max_bytes = (int) apply_filters( 'stockops_max_feed_bytes', self::DEFAULT_MAX_BYTES );
		if ( $size <= 0 || $size > $max_bytes ) {
			return array(
				'ok'    => false,
				'error' => __( 'Uploaded feed file is empty or exceeds the maximum allowed size.', 'stockops' ),
			);
		}

		$allowed_mimes = array(
			'csv' => 'text/csv',
			'tsv' => 'text/tab-separated-values',
			'txt' => 'text/plain',
		);
		$checked       = wp_check_filetype_and_ext( $tmp_name, $orig, $allowed_mimes );
		$ext           = strtolower( (string) ( $checked['ext'] ?? pathinfo( $orig, PATHINFO_EXTENSION ) ) );

		if ( ! in_array( $ext, array( 'csv', 'tsv', 'txt' ), true ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'Only CSV and TSV text files are accepted.', 'stockops' ),
			);
		}

		$rel_name = sprintf(
			'supplier-%d-%s-%s.%s',
			$supplier_id,
			gmdate( 'YmdHis' ),
			wp_generate_password( 8, false, false ),
			$ext
		);

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$dir_filter = static function ( array $uploads ): array {
			$private_dir        = self::base_dir();
			$uploads['path']    = $private_dir;
			$uploads['url']     = '';
			$uploads['subdir']  = '';
			$uploads['basedir'] = $private_dir;
			$uploads['baseurl'] = '';
			return $uploads;
		};

		add_filter( 'upload_dir', $dir_filter );
		try {
			$handled = wp_handle_upload(
				$file,
				array(
					'test_form'                => false,
					'mimes'                    => $allowed_mimes,
					'unique_filename_callback' => static fn(): string => $rel_name,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $dir_filter );
		}

		if ( ! is_array( $handled ) || ! empty( $handled['error'] ) || empty( $handled['file'] ) ) {
			return array(
				'ok'    => false,
				'error' => (string) ( $handled['error'] ?? __( 'Unable to store uploaded feed in private storage.', 'stockops' ) ),
			);
		}

		$dest      = (string) $handled['file'];
		$final_rel = basename( $dest );
		$hash      = hash_file( 'sha256', $dest );

		return array(
			'ok'        => true,
			'path_rel'  => $final_rel,
			'abs_path'  => $dest,
			'file_hash' => is_string( $hash ) ? $hash : '',
		);
	}

	/**
	 * Persist fetched HTTPS feed contents into private storage.
	 *
	 * @param string $contents    Raw feed file contents.
	 * @param int    $supplier_id Supplier ID.
	 * @param string $ext         Extension (`csv` or `tsv`).
	 * @return array{ok: bool, path_rel?: string, abs_path?: string, file_hash?: string, error?: string}
	 */
	public static function save_downloaded_contents( string $contents, int $supplier_id, string $ext = 'csv' ): array {
		if ( ! self::ensure_protected_directory() ) {
			return array(
				'ok'    => false,
				'error' => __( 'Could not initialize private storage directory.', 'stockops' ),
			);
		}

		$clean_ext = in_array( strtolower( $ext ), array( 'csv', 'tsv', 'txt' ), true ) ? strtolower( $ext ) : 'csv';
		$rel_name  = sprintf(
			'supplier-%d-%s-%s.%s',
			$supplier_id,
			gmdate( 'YmdHis' ),
			wp_generate_password( 8, false, false ),
			$clean_ext
		);
		$dest      = self::base_dir() . '/' . $rel_name;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$bytes = file_put_contents( $dest, $contents );
		if ( false === $bytes ) {
			return array(
				'ok'    => false,
				'error' => __( 'Failed writing downloaded feed to private storage.', 'stockops' ),
			);
		}

		return array(
			'ok'        => true,
			'path_rel'  => $rel_name,
			'abs_path'  => $dest,
			'file_hash' => hash( 'sha256', $contents ),
		);
	}

	/**
	 * Safely resolve a relative private storage filename to an absolute path.
	 *
	 * @param string $rel_path Relative file name.
	 */
	public static function resolve_path( string $rel_path ): ?string {
		$rel_path = ltrim( str_replace( array( '\\', "\0" ), array( '/', '' ), $rel_path ), '/' );
		if ( '' === $rel_path || str_contains( $rel_path, '..' ) || str_contains( $rel_path, '/' ) ) {
			return null;
		}

		$base     = realpath( self::base_dir() );
		$fullpath = self::base_dir() . '/' . $rel_path;
		$resolved = realpath( $fullpath );

		if ( false === $base || false === $resolved ) {
			return null;
		}

		if ( ! str_starts_with( wp_normalize_path( $resolved ), wp_normalize_path( trailingslashit( $base ) ) ) ) {
			return null;
		}

		return is_readable( $resolved ) ? $resolved : null;
	}

	/**
	 * Delete feed files older than N days from private storage.
	 *
	 * @param int $days Retention days.
	 */
	public static function purge_expired_files( int $days ): int {
		$base = self::base_dir();
		if ( ! is_dir( $base ) ) {
			return 0;
		}

		$cutoff  = time() - ( max( 1, $days ) * DAY_IN_SECONDS );
		$deleted = 0;

		foreach ( glob( $base . '/supplier-*' ) ?: array() as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < $cutoff ) {
				if ( wp_delete_file( $file ) || ! file_exists( $file ) ) {
					++$deleted;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Remove all files in private storage (used only on opted-in uninstall).
	 */
	public static function purge_all_files(): void {
		$base = self::base_dir();
		if ( ! is_dir( $base ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $item->getRealPath() );
			} else {
				wp_delete_file( $item->getRealPath() );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $base );
	}
}

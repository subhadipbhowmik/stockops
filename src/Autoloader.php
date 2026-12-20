<?php
/**
 * Lightweight PSR-4 autoloader for StockOps.
 *
 * @package StockOps
 */

declare(strict_types=1);

namespace StockOps;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the StockOps PSR-4 namespace autoloader.
 */
final class Autoloader {

	/**
	 * Namespace prefix.
	 */
	private const PREFIX = 'StockOps\\';

	/**
	 * Register SPL autoload callback.
	 */
	public static function register(): void {
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	/**
	 * Load a class file matching the StockOps namespace.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function autoload( string $class_name ): void {
		if ( ! str_starts_with( $class_name, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( self::PREFIX ) );
		$path     = STOCKOPS_DIR . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}

<?php
/**
 * Plugin Name:       StockOps - Multi-Supplier Stock Sync for WooCommerce
 * Plugin URI:        https://github.com/subhadipbhowmik/stockops
 * Description:       Sync WooCommerce stock from multiple supplier CSV and TSV feeds, group shared warehouses, account for unconfirmed local sales, and review every proposed change before publishing.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Shubhadip Bhowmik
 * Author URI:        https://shubhadipbhowmik.in/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       stockops
 * Domain Path:       /languages
 *
 * @package StockOps
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'STOCKOPS_VERSION', '1.0.0' );
define( 'STOCKOPS_DB_VERSION', '1.0.0' );
define( 'STOCKOPS_FILE', __FILE__ );
define( 'STOCKOPS_DIR', plugin_dir_path( __FILE__ ) );
define( 'STOCKOPS_URL', plugin_dir_url( __FILE__ ) );

require_once STOCKOPS_DIR . 'src/Autoloader.php';

\StockOps\Autoloader::register();

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				STOCKOPS_FILE,
				true
			);
		}
	}
);

register_activation_hook(
	STOCKOPS_FILE,
	static function (): void {
		\StockOps\Core\Activator::activate();
	}
);

register_deactivation_hook(
	STOCKOPS_FILE,
	static function (): void {
		\StockOps\Core\Deactivator::deactivate();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'StockOps requires WooCommerce to be installed and active.', 'stockops' ) .
						'</p></div>';
				}
			);
			return;
		}

		\StockOps\Core\Database\SchemaManager::maybe_upgrade();
		\StockOps\Core\Plugin::instance()->boot();
	},
	20
);

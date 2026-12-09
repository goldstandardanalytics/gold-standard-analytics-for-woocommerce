<?php
/**
 * Plugin Name: COA Library – Certificates of Analysis for WooCommerce
 * Plugin URI: https://www.goldstandardanalytics.com/woocommerce
 * Description: A COA library for WooCommerce: certificates of analysis from product testing, peptide testing and any laboratory on product pages, order emails, receipts and invoices, with optional Gold Standard Analytics lab ordering.
 * Version: 2.1.1
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Gold Standard Analytics LLC
 * Author URI: https://www.goldstandardanalytics.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: gold-standard-analytics-for-woocommerce
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'GOLDSTAN_VERSION', '2.1.1' );
define( 'GOLDSTAN_FILE', __FILE__ );
define( 'GOLDSTAN_PATH', plugin_dir_path( __FILE__ ) );
define( 'GOLDSTAN_URL', plugin_dir_url( __FILE__ ) );

require_once GOLDSTAN_PATH . 'includes/class-options.php';
require_once GOLDSTAN_PATH . 'includes/class-migration.php';
require_once GOLDSTAN_PATH . 'includes/class-kses.php';
require_once GOLDSTAN_PATH . 'includes/class-logger.php';
require_once GOLDSTAN_PATH . 'includes/class-api-exception.php';
require_once GOLDSTAN_PATH . 'includes/class-api-client.php';
require_once GOLDSTAN_PATH . 'includes/class-catalog.php';
require_once GOLDSTAN_PATH . 'includes/class-product.php';
require_once GOLDSTAN_PATH . 'includes/class-orders.php';
require_once GOLDSTAN_PATH . 'includes/class-public-site.php';
require_once GOLDSTAN_PATH . 'includes/class-audit.php';
require_once GOLDSTAN_PATH . 'includes/class-coa.php';
require_once GOLDSTAN_PATH . 'includes/class-library.php';
require_once GOLDSTAN_PATH . 'includes/class-features.php';
require_once GOLDSTAN_PATH . 'includes/class-ordering.php';
require_once GOLDSTAN_PATH . 'includes/class-customer-email.php';
require_once GOLDSTAN_PATH . 'includes/class-directory.php';
require_once GOLDSTAN_PATH . 'includes/class-integration.php';
// The direct download from goldstandardanalytics.com carries its updater; the
// WordPress.org package does not, and updates through WordPress.org.
if ( is_readable( GOLDSTAN_PATH . 'includes/class-updater.php' ) ) {
	require_once GOLDSTAN_PATH . 'includes/class-updater.php';
}
require_once GOLDSTAN_PATH . 'includes/class-webhooks.php';
require_once GOLDSTAN_PATH . 'includes/class-cron.php';
require_once GOLDSTAN_PATH . 'includes/class-admin.php';
require_once GOLDSTAN_PATH . 'includes/class-storefront-sync.php';
require_once GOLDSTAN_PATH . 'includes/class-experience.php';
require_once GOLDSTAN_PATH . 'includes/class-storefront.php';
require_once GOLDSTAN_PATH . 'includes/class-receipts.php';
require_once GOLDSTAN_PATH . 'includes/class-coa-emails.php';
require_once GOLDSTAN_PATH . 'includes/class-growth.php';
require_once GOLDSTAN_PATH . 'includes/class-store-api.php';
require_once GOLDSTAN_PATH . 'includes/class-connectors.php';
require_once GOLDSTAN_PATH . 'includes/class-admin-tabs.php';
require_once GOLDSTAN_PATH . 'includes/class-plugin.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, __FILE__, true );
			}
		}
	}
);

register_activation_hook( __FILE__, array( '\\GoldStandardAnalytics\\WooCommerce\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\\GoldStandardAnalytics\\WooCommerce\\Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\GoldStandardAnalytics\WooCommerce\Plugin::instance()->boot();
	},
	20
);

<?php
/**
 * FunnelKit Automations merge tag {{goldstan_coa_links}}: the order's certificates
 * of analysis as links, in any order automation (Send Email). FunnelKit has
 * no published API for third-party merge tags; this follows how its own tags
 * register and is loaded only when its classes exist.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class FunnelKit {

	public static function register() {
		if ( did_action( 'bwfan_merge_tags_loaded' ) ) {
			self::load();
		} else {
			add_action( 'bwfan_merge_tags_loaded', array( __CLASS__, 'load' ) );
		}
	}

	public static function load() {
		if ( ! class_exists( '\\BWFAN_Merge_Tag' ) || ! class_exists( '\\BWFAN_Merge_Tag_Loader' ) || class_exists( '\\Goldstan_BWFAN_COA_Links' ) ) {
			return;
		}
		require_once GOLDSTAN_PATH . 'includes/connectors/class-goldstan-bwfan-coa-links.php';
		\BWFAN_Merge_Tag_Loader::register( 'wc_order', 'Goldstan_BWFAN_COA_Links', null, __( 'Order', 'gold-standard-analytics-for-woocommerce' ) );
	}
}

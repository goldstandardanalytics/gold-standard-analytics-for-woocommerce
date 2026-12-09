<?php
/**
 * FunnelKit Automations merge tag class (global namespace, as FunnelKit's
 * loader instantiates classes by name).
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Prefixed Goldstan_; FunnelKit loads merge tags by global class name.
class Goldstan_BWFAN_COA_Links extends BWFAN_Merge_Tag {

	private static $instance = null;

	public function __construct() {
		$this->tag_name        = 'goldstan_coa_links';
		$this->tag_description = __( 'Lab certificates of analysis for this order (links)', 'gold-standard-analytics-for-woocommerce' );
		add_shortcode( 'bwfan_goldstan_coa_links', array( $this, 'parse_shortcode' ) );
	}

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @param array $attr Shortcode attributes.
	 * @return string
	 */
	public function parse_shortcode( $attr ) {
		$data = BWFAN_Merge_Tag_Loader::get_data();
		if ( is_array( $data ) && ! empty( $data['is_preview'] ) ) {
			return $this->parse_shortcode_output( '<ul><li><strong>Example product</strong>: <a href="https://www.goldstandardanalytics.com/verify">Certificate of analysis GSA-2026-000123</a> (Lot B-2611)</li></ul>', $attr );
		}
		$order = method_exists( $this, 'get_order_object' ) ? $this->get_order_object( $data ) : null;
		$html  = is_a( $order, 'WC_Order' ) ? \GoldStandardAnalytics\WooCommerce\Connectors::order_links_html( $order ) : '';
		return $this->parse_shortcode_output( $html, $attr );
	}
}

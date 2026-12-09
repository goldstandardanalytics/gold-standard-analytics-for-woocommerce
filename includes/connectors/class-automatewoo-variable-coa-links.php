<?php
/**
 * AutomateWoo variable {{ order.goldstan_coa_links }}: the order's certificates of
 * analysis as links. Parameter format: html (default) or text.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\AutomateWoo\\Variable' ) ) {
	return null;
}

if ( ! class_exists( __NAMESPACE__ . '\\AutomateWoo_Variable_COA_Links' ) ) {
	class AutomateWoo_Variable_COA_Links extends \AutomateWoo\Variable {

		public function load_admin_details() {
			$this->description = __( 'The order’s lab certificates of analysis, each linked to its page at the laboratory.', 'gold-standard-analytics-for-woocommerce' );
			$this->add_parameter_select_field(
				'format',
				__( 'Format', 'gold-standard-analytics-for-woocommerce' ),
				array(
					'html' => __( 'Links (HTML)', 'gold-standard-analytics-for-woocommerce' ),
					'text' => __( 'Plain text', 'gold-standard-analytics-for-woocommerce' ),
				),
				false
			);
		}

		/**
		 * @param \WC_Order $order      Order.
		 * @param array     $parameters Parameters.
		 * @return string
		 */
		public function get_value( $order, $parameters ) {
			if ( ! is_a( $order, 'WC_Order' ) ) {
				return '';
			}
			return isset( $parameters['format'] ) && 'text' === $parameters['format'] ? Connectors::order_links_text( $order ) : Connectors::order_links_html( $order );
		}
	}
}

return new AutomateWoo_Variable_COA_Links();

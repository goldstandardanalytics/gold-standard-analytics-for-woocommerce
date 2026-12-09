<?php
/**
 * Elementor widget: certificate panel, lab results library, trust badge or
 * an order's certificates. Loaded only when Elementor registers widgets.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

class Elementor_Widget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'goldstan_coa';
	}

	public function get_title() {
		return __( 'Gold Standard certificates', 'gold-standard-analytics-for-woocommerce' );
	}

	public function get_icon() {
		return 'eicon-document-file';
	}

	public function get_categories() {
		return array( 'woocommerce-elements', 'general' );
	}

	public function get_keywords() {
		return array( 'coa', 'certificate', 'lab', 'gold standard', 'test' );
	}

	protected function register_controls() {
		$this->start_controls_section( 'content', array( 'label' => __( 'Content', 'gold-standard-analytics-for-woocommerce' ) ) );
		$this->add_control(
			'show',
			array(
				'label'   => __( 'Show', 'gold-standard-analytics-for-woocommerce' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'panel',
				'options' => array(
					'panel'   => __( 'Product certificates', 'gold-standard-analytics-for-woocommerce' ),
					'library' => __( 'Lab results library', 'gold-standard-analytics-for-woocommerce' ),
					'badge'   => __( 'Trust badge', 'gold-standard-analytics-for-woocommerce' ),
					'order'   => __( 'Order certificates (thank-you page)', 'gold-standard-analytics-for-woocommerce' ),
				),
			)
		);
		$this->add_control(
			'product_id',
			array(
				'label'     => __( 'Product ID (empty: current product)', 'gold-standard-analytics-for-woocommerce' ),
				'type'      => \Elementor\Controls_Manager::NUMBER,
				'condition' => array( 'show' => 'panel' ),
			)
		);
		$this->add_control(
			'per_page',
			array(
				'label'     => __( 'Certificates per page', 'gold-standard-analytics-for-woocommerce' ),
				'type'      => \Elementor\Controls_Manager::NUMBER,
				'default'   => 25,
				'condition' => array( 'show' => 'library' ),
			)
		);
		$this->end_controls_section();
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		$show     = isset( $settings['show'] ) ? (string) $settings['show'] : 'panel';
		switch ( $show ) {
			case 'library':
				$html = Connectors::render_block_coa_library( array( 'perPage' => isset( $settings['per_page'] ) ? (int) $settings['per_page'] : 25 ) );
				break;
			case 'badge':
				$html = Connectors::render_block_trust_badge( array() );
				break;
			case 'order':
				$html = Connectors::render_block_order_coas();
				break;
			default:
				$html = Connectors::render_block_coa_panel( array( 'productId' => isset( $settings['product_id'] ) ? (int) $settings['product_id'] : 0 ) );
		}
		echo wp_kses( $html, Kses::allowed() );
	}
}

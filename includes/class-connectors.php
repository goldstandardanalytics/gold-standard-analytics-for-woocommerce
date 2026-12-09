<?php
/**
 * Works-with layer: blocks, the Elementor widget, email and automation
 * builders (FunnelKit Automations, AutomateWoo), and a few public actions
 * for anything else (Zapier, Uncanny Automator, WP Webhooks...). Each one
 * loads only when its host plugin is active.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Connectors {

	const BLOCKS = array( 'coa-panel', 'coa-library', 'trust-badge', 'order-coas' );

	public function register_hooks() {
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_action( 'elementor/widgets/register', array( $this, 'register_elementor_widget' ) );
		// FunnelKit Automations and AutomateWoo merge tags / variables.
		add_action( 'plugins_loaded', array( $this, 'register_automation_tags' ), 30 );
		// [goldstan_coa_links] — an order's certificate links for any email builder
		// that runs shortcodes with the order in context.
		add_shortcode( 'goldstan_coa_links', array( $this, 'links_shortcode' ) );
	}

	/* -------------------------------- blocks ------------------------------- */

	public static function block_meta() {
		return array(
			'gold-standard-analytics/coa-panel'   => array(
				'title'       => __( 'Certificates of analysis', 'gold-standard-analytics-for-woocommerce' ),
				'description' => __( 'A product’s lab certificates.', 'gold-standard-analytics-for-woocommerce' ),
				'attributes'  => array(
					'productId' => array(
						'type'    => 'number',
						'default' => 0,
					),
				),
			),
			'gold-standard-analytics/coa-library' => array(
				'title'       => __( 'Lab results library', 'gold-standard-analytics-for-woocommerce' ),
				'description' => __( 'Every certificate in the store, searchable by compound and lot.', 'gold-standard-analytics-for-woocommerce' ),
				'attributes'  => array(
					'perPage' => array(
						'type'    => 'number',
						'default' => 25,
					),
					'search'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			),
			'gold-standard-analytics/trust-badge' => array(
				'title'       => __( 'Trust badge', 'gold-standard-analytics-for-woocommerce' ),
				'description' => __( '“Verified by Gold Standard Analytics” (wording set on the Growth tab).', 'gold-standard-analytics-for-woocommerce' ),
				'attributes'  => array(
					'accession' => array(
						'type'    => 'string',
						'default' => '',
					),
					'rel'       => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			),
			'gold-standard-analytics/order-coas'  => array(
				'title'       => __( 'Order certificates', 'gold-standard-analytics-for-woocommerce' ),
				'description' => __( 'The certificates of the order on a custom thank-you page.', 'gold-standard-analytics-for-woocommerce' ),
				'attributes'  => array(),
			),
		);
	}

	public function register_blocks() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'goldstan-blocks',
			GOLDSTAN_URL . 'blocks/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			GOLDSTAN_VERSION,
			true
		);
		wp_add_inline_script( 'goldstan-blocks', 'window.goldstanBlocks=' . wp_json_encode( self::block_meta() ) . ';', 'before' );
		wp_set_script_translations( 'goldstan-blocks', 'gold-standard-analytics-for-woocommerce' );
		foreach ( self::block_meta() as $name => $meta ) {
			register_block_type(
				$name,
				array(
					'api_version'     => 3,
					'title'           => $meta['title'],
					'description'     => $meta['description'],
					'category'        => 'woocommerce',
					'attributes'      => $meta['attributes'],
					'editor_script'   => 'goldstan-blocks',
					'render_callback' => array( __CLASS__, 'render_block_' . str_replace( '-', '_', substr( $name, strlen( 'gold-standard-analytics/' ) ) ) ),
					'supports'        => array( 'html' => false ),
				)
			);
		}
	}

	public static function render_block_coa_panel( $attributes ) {
		$id = isset( $attributes['productId'] ) ? absint( $attributes['productId'] ) : 0;
		return do_shortcode( '[goldstan_coa_panel' . ( $id ? ' product="' . $id . '"' : '' ) . ']' );
	}

	public static function render_block_coa_library( $attributes ) {
		$per_page = isset( $attributes['perPage'] ) ? max( 1, min( 200, absint( $attributes['perPage'] ) ) ) : 25;
		$search   = ! isset( $attributes['search'] ) || ! empty( $attributes['search'] );
		return do_shortcode( '[goldstan_coa_library per_page="' . $per_page . '" search="' . ( $search ? 'yes' : 'no' ) . '"]' );
	}

	public static function render_block_trust_badge( $attributes ) {
		$accession = isset( $attributes['accession'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $attributes['accession'] ) ) : '';
		$rel       = isset( $attributes['rel'] ) && in_array( $attributes['rel'], array( 'nofollow', 'sponsored' ), true ) ? $attributes['rel'] : '';
		return do_shortcode( '[goldstan_trust_badge' . ( '' !== $accession ? ' accession="' . $accession . '"' : '' ) . ( '' !== $rel ? ' rel="' . $rel . '"' : '' ) . ']' );
	}

	public static function render_block_order_coas() {
		return do_shortcode( '[goldstan_order_coas]' );
	}

	/* ------------------------------- Elementor ----------------------------- */

	/**
	 * @param \Elementor\Widgets_Manager $widgets_manager Manager.
	 */
	public function register_elementor_widget( $widgets_manager ) {
		if ( ! class_exists( '\\Elementor\\Widget_Base' ) ) {
			return;
		}
		require_once GOLDSTAN_PATH . 'includes/connectors/class-elementor-widget.php';
		$widgets_manager->register( new Elementor_Widget() );
	}

	/* ----------------------------- email builders -------------------------- */

	/**
	 * [goldstan_coa_links order_id="123"] — HTML list of an order's certificates.
	 * Order id from the attribute, or from the email/thank-you context.
	 *
	 * @param array $atts order_id, format (html|text).
	 * @return string
	 */
	public function links_shortcode( $atts ) {
		$atts  = shortcode_atts(
			array(
				'order_id' => 0,
				'format'   => 'html',
			),
			$atts,
			'goldstan_coa_links'
		);
		$order = wc_get_order( absint( $atts['order_id'] ) );
		if ( ! $order ) {
			return '';
		}
		// Outside an email send, only someone allowed to see the order may.
		if ( ! Receipts::in_email() && ! did_action( 'woocommerce_email_header' ) && ! Receipts::may_view_order( $order ) ) {
			return '';
		}
		return 'text' === $atts['format'] ? self::order_links_text( $order ) : self::order_links_html( $order );
	}

	/** An order's certificates as an HTML list (for merge tags and variables). */
	public static function order_links_html( $order ) {
		$refs = Receipts::order_certificates( $order );
		if ( ! $refs ) {
			return '';
		}
		$html = '<ul class="gsa-coa-links">';
		foreach ( $refs as $ref ) {
			$html .= '<li><strong>' . esc_html( $ref['item_name'] ) . '</strong>: ' . ( '' !== $ref['url'] ? '<a href="' . esc_url( $ref['url'] ) . '">' . esc_html( $ref['label'] ) . '</a>' : esc_html( $ref['label'] ) ) . ( '' !== $ref['lot'] ? ' (' . esc_html( sprintf( /* translators: %s: lot */ __( 'Lot %s', 'gold-standard-analytics-for-woocommerce' ), $ref['lot'] ) ) . ')' : '' ) . '</li>';
		}
		return $html . '</ul>';
	}

	public static function order_links_text( $order ) {
		$lines = array();
		foreach ( Receipts::order_certificates( $order ) as $ref ) {
			$lines[] = $ref['item_name'] . ': ' . Receipts::plain_line( $ref );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Register merge tags with FunnelKit Automations and a variable with
	 * AutomateWoo, when they are active.
	 */
	public function register_automation_tags() {
		if ( class_exists( '\\BWFAN_Merge_Tag' ) && class_exists( '\\BWFAN_Merge_Tag_Loader' ) ) {
			require_once GOLDSTAN_PATH . 'includes/connectors/class-funnelkit.php';
			FunnelKit::register();
		}
		if ( function_exists( 'AW' ) || class_exists( '\\AutomateWoo\\Variable' ) ) {
			add_filter( 'automatewoo/variables', array( __CLASS__, 'automatewoo_variables' ) );
		}
	}

	/**
	 * AutomateWoo: {{ order.goldstan_coa_links }} in any workflow with an order.
	 *
	 * @param array $variables Data type => variable => file.
	 * @return array
	 */
	public static function automatewoo_variables( $variables ) {
		$variables['order']['goldstan_coa_links'] = GOLDSTAN_PATH . 'includes/connectors/class-automatewoo-variable-coa-links.php';
		return $variables;
	}

	/* ------------------------------- detection ----------------------------- */

	/**
	 * Related plugins active on this store (constants and classes only), for
	 * the monitoring health report and the settings screen.
	 *
	 * @return array<string,bool>
	 */
	public static function detected() {
		return array(
			'funnelkit'             => defined( 'WFFN_VERSION' ) || class_exists( '\\WFFN_Core' ),
			'funnelkit_automations' => defined( 'BWFAN_VERSION' ),
			'cartflows'             => defined( 'CARTFLOWS_VER' ),
			'automatewoo'           => function_exists( 'AW' ) || defined( 'AUTOMATEWOO_VERSION' ),
			'klaviyo'               => class_exists( '\\WooCommerceKlaviyo' ) || defined( 'WCK_API_PATH' ),
			'omnisend'              => class_exists( '\\Omnisend_Manager' ) || defined( 'OMNISEND_CORE_PLUGIN_VERSION' ),
			'mailchimp'             => defined( 'MAILCHIMP_WOOCOMMERCE_NEWSLETTER_VERSION' ) || function_exists( 'mailchimp_environment_variables' ),
			'elementor'             => defined( 'ELEMENTOR_VERSION' ),
			'pdf_invoices'          => defined( 'WPO_WCPDF_VERSION' ) || class_exists( '\\WPO_WCPDF' ),
			'yaymail'               => defined( 'YAYMAIL_VERSION' ),
			'wp_mail_smtp'          => defined( 'WPMS_PLUGIN_VER' ),
			'fluent_smtp'           => defined( 'FLUENTMAIL_PLUGIN_VERSION' ),
			'post_smtp'             => defined( 'POST_SMTP_VER' ),
			'yoast_seo'             => defined( 'WPSEO_VERSION' ),
			'rank_math'             => defined( 'RANK_MATH_VERSION' ),
			'page_cache'            => defined( 'WP_ROCKET_VERSION' ) || defined( 'LSCWP_V' ) || defined( 'W3TC' ) || defined( 'WPFC_WP_CONTENT_URL' ),
		);
	}
}

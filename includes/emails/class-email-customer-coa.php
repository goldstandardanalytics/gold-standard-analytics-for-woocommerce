<?php
/**
 * "Certificates of analysis" customer email: a WooCommerce email, so it is
 * enabled, worded and previewed under WooCommerce > Settings > Emails, uses
 * the store's email template (and email customizers), and is sent through
 * wp_mail(): whatever SMTP plugin the store uses (WP Mail SMTP, FluentSMTP,
 * Post SMTP, ...) delivers it.
 *
 * Loaded only from the woocommerce_email_classes filter, when WC_Email exists.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

class Email_Customer_COA extends \WC_Email {

	/** Certificates for the order being sent. */
	public $certificates = array();

	public function __construct() {
		$this->id             = 'goldstan_customer_coa';
		$this->customer_email = true;
		$this->title          = __( 'Certificates of analysis', 'gold-standard-analytics-for-woocommerce' );
		$this->description    = __( 'Sent to the customer with the lab certificates for the products in their order: after the order status you choose on the Gold Standard Analytics "Emails and receipts" tab, or later, when a certificate arrives for a product they bought.', 'gold-standard-analytics-for-woocommerce' );
		$this->template_html  = 'emails/gsa-customer-coa.php';
		$this->template_plain = 'emails/plain/gsa-customer-coa.php';
		$this->template_base  = GOLDSTAN_PATH . 'templates/';
		$this->placeholders   = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);
		parent::__construct();
	}

	public function get_default_subject() {
		return __( 'Lab results for your {site_title} order #{order_number}', 'gold-standard-analytics-for-woocommerce' );
	}

	public function get_default_heading() {
		return __( 'Your certificates of analysis', 'gold-standard-analytics-for-woocommerce' );
	}

	public function get_default_additional_content() {
		return __( 'Each certificate opens at the laboratory that issued it, so you can check it yourself.', 'gold-standard-analytics-for-woocommerce' );
	}

	/**
	 * Off until the merchant enables it (here or on the plugin's tab).
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		if ( isset( $this->form_fields['enabled'] ) ) {
			$this->form_fields['enabled']['default'] = 'no';
		}
	}

	/**
	 * Send the certificates for an order.
	 *
	 * @param int        $order_id     Order id.
	 * @param array|null $certificates Certificates (Receipts::order_certificates()).
	 * @return bool Sent.
	 */
	public function trigger( $order_id, $certificates = null ) {
		$this->setup_locale();
		$sent  = false;
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();
			$this->certificates                   = is_array( $certificates ) ? $certificates : Receipts::order_certificates( $order );
			if ( $this->is_enabled() && $this->get_recipient() && $this->certificates ) {
				$sent = (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		}
		$this->restore_locale();
		return $sent;
	}

	/**
	 * The certificate PDFs, when the merchant chose to attach them.
	 */
	public function get_attachments() {
		$attachments = parent::get_attachments();
		if ( Experience::enabled( 'coa_email_attach_pdf' ) && $this->certificates ) {
			$attachments = array_merge( is_array( $attachments ) ? $attachments : array(), Receipts::pdf_paths( $this->certificates ) );
		}
		return $attachments;
	}

	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array(
				'order'              => $this->object,
				'certificates'       => $this->certificates,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}

	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array(
				'order'              => $this->object,
				'certificates'       => $this->certificates,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			),
			'',
			$this->template_base
		);
	}
}

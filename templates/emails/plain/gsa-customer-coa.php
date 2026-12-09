<?php
/**
 * Customer "Certificates of analysis" email (plain text).
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/gsa-customer-coa.php.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 * @var WC_Order $order
 * @var array[]  $certificates
 * @var string   $email_heading
 * @var string   $additional_content
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A WooCommerce email template: template-scope variables and WooCommerce's own email hooks.

echo '= ' . esc_html( wp_strip_all_tags( $email_heading ) ) . " =\n\n";

/* translators: %s: customer first name */
echo esc_html( sprintf( __( 'Hi %s,', 'gold-standard-analytics-for-woocommerce' ), $order->get_billing_first_name() ) ) . "\n\n";
/* translators: %s: order number */
echo esc_html( sprintf( __( 'Here are the laboratory certificates of analysis for the products in order #%s.', 'gold-standard-analytics-for-woocommerce' ), $order->get_order_number() ) ) . "\n\n";

foreach ( $certificates as $certificate ) {
	echo esc_html( $certificate['item_name'] ) . "\n";
	echo esc_html( \GoldStandardAnalytics\WooCommerce\Receipts::plain_line( $certificate ) ) . "\n\n";
}

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) ) . "\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );

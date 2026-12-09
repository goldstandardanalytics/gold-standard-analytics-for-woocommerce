<?php
/**
 * Customer "Certificates of analysis" email (HTML).
 *
 * Override by copying to yourtheme/woocommerce/emails/gsa-customer-coa.php.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 * @var WC_Order $order
 * @var array[]  $certificates
 * @var string   $email_heading
 * @var string   $additional_content
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- A WooCommerce email template: template-scope variables and WooCommerce's own email hooks.

do_action( 'woocommerce_email_header', $email_heading, $email );
?>
<p>
	<?php
	/* translators: %s: customer first name */
	printf( esc_html__( 'Hi %s,', 'gold-standard-analytics-for-woocommerce' ), esc_html( $order->get_billing_first_name() ) );
	?>
</p>
<p>
	<?php
	/* translators: %s: order number */
	printf( esc_html__( 'Here are the laboratory certificates of analysis for the products in order #%s.', 'gold-standard-analytics-for-woocommerce' ), esc_html( $order->get_order_number() ) );
	?>
</p>
<table cellspacing="0" cellpadding="8" border="1" style="width:100%;border-collapse:collapse;margin:0 0 18px" width="100%">
	<thead>
		<tr>
			<th style="text-align:left"><?php esc_html_e( 'Product', 'gold-standard-analytics-for-woocommerce' ); ?></th>
			<th style="text-align:left"><?php esc_html_e( 'Certificate', 'gold-standard-analytics-for-woocommerce' ); ?></th>
			<th style="text-align:left"><?php esc_html_e( 'Lot', 'gold-standard-analytics-for-woocommerce' ); ?></th>
		</tr>
	</thead>
	<tbody>
	<?php foreach ( $certificates as $certificate ) : ?>
		<tr>
			<td style="text-align:left;vertical-align:top"><?php echo esc_html( $certificate['item_name'] ); ?></td>
			<td style="text-align:left;vertical-align:top">
				<?php if ( '' !== $certificate['url'] ) : ?>
					<a href="<?php echo esc_url( $certificate['url'] ); ?>"><?php echo esc_html( $certificate['label'] ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $certificate['label'] ); ?>
				<?php endif; ?>
				<br><small>
				<?php
				/* translators: %s: laboratory name */
				echo esc_html( sprintf( __( 'Issued by %s', 'gold-standard-analytics-for-woocommerce' ), '' !== $certificate['lab'] ? $certificate['lab'] : __( 'the laboratory', 'gold-standard-analytics-for-woocommerce' ) ) );
				if ( '' !== $certificate['page_url'] && '' !== $certificate['pdf_url'] ) {
					echo ' &middot; <a href="' . esc_url( $certificate['pdf_url'] ) . '">' . esc_html__( 'PDF', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
				}
				?>
				</small>
			</td>
			<td style="text-align:left;vertical-align:top"><?php echo esc_html( '' !== $certificate['lot'] ? $certificate['lot'] : '—' ); ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email );

<?php
/**
 * Customer-facing COA delivery, in two consented layers:
 *
 *  1. Store-sent (default): when a store's own order email goes out, this
 *     appends verifiable links to each purchased product's public COA on
 *     goldstandardanalytics.com. The store is the sender — it already has
 *     the customer relationship and consent — and the trust signal comes
 *     from the certificate resolving on the GSA domain. No customer data
 *     leaves the store.
 *
 *  2. GSA-sent (opt-in only): a checkout checkbox lets the customer ask
 *     Gold Standard Analytics to email them the certificate from GSA's own
 *     domain. Only when that box is ticked is the customer's address shared
 *     with GSA, together with the consent timestamp, and only for the
 *     accessions on their order. Both layers are written to the audit log.
 *
 * This respects the plugin's data boundary: customer PII is transmitted to
 * GSA solely for customers who explicitly opted in, per order.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Customer_Email {

	const META_CONSENT  = '_goldstan_coa_email_consent';
	const META_GSA_SENT = '_goldstan_coa_email_dispatched';

	/**
	 * Block-checkout opt-in field. WooCommerce 8.9+ registers additional
	 * checkout fields for the Checkout block only (the classic shortcode
	 * checkout keeps the legacy hooks below), and stores an `order` location
	 * field as "1"/"0" under this meta key.
	 */
	const FIELD_ID   = 'gold-standard-analytics/coa-email';
	const FIELD_META = '_wc_other/gold-standard-analytics/coa-email';

	private $api;
	private $logger;

	public function __construct( API_Client $api, Logger $logger ) {
		$this->api    = $api;
		$this->logger = $logger;
	}

	public function register_hooks() {
		$settings = Options::settings();

		if ( ! empty( $settings['customer_email_store'] ) ) {
			add_action( 'woocommerce_email_after_order_table', array( $this, 'append_coa_links' ), 20, 4 );
		}
		if ( ! empty( $settings['customer_email_gsa_optin'] ) ) {
			// One checkout, one opt-in: the block checkout takes the fields API,
			// everything else keeps the classic hooks. Registering both would
			// show the box twice on a store that runs the block checkout.
			if ( self::block_checkout_optin_available() ) {
				add_action( 'woocommerce_init', array( $this, 'register_checkout_field' ) );
				add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_block_consent' ) );
			} else {
				add_action( 'woocommerce_review_order_before_submit', array( $this, 'render_optin' ) );
				add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'capture_consent' ) );
			}
			add_action( 'woocommerce_order_status_completed', array( $this, 'dispatch_gsa_email' ) );
		}
	}

	/* -------------------------- store-sent links -------------------------- */

	/**
	 * Append verifiable public-COA links for the order's products to the
	 * store's own customer email.
	 *
	 * @param \WC_Order $order         The order.
	 * @param bool      $sent_to_admin Whether this copy is going to an admin.
	 * @param bool      $plain_text    Plain-text email flag.
	 */
	public function append_coa_links( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		// Certificates already show under each order line (Emails and receipts tab).
		if ( Experience::enabled( 'receipt_emails' ) ) {
			return;
		}
		// Only certificates that open by accession: a private one needs the key
		// printed on its PDF, so a bare link would land on a not-found page.
		$coas = array_values(
			array_filter(
				$this->order_coas( $order ),
				static function ( $coa ) {
					return ! empty( $coa['public'] );
				}
			)
		);
		if ( ! $coas ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Independently verified lab results (Gold Standard Analytics):', 'gold-standard-analytics-for-woocommerce' ) . "\n";
			foreach ( $coas as $coa ) {
				echo esc_html( $coa['product'] . ' — ' . $coa['accession'] . ': ' . $coa['url'] ) . "\n";
			}
			return;
		}
		echo '<h2 style="margin-top:24px">' . esc_html__( 'Independently verified lab results', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		echo '<p style="font-size:14px;color:#444">' . esc_html__( 'Every certificate below is verifiable at Gold Standard Analytics — no login required:', 'gold-standard-analytics-for-woocommerce' ) . '</p><ul>';
		foreach ( $coas as $coa ) {
			echo '<li><strong>' . esc_html( $coa['product'] ) . '</strong> — <a href="' . esc_url( $coa['url'] ) . '">' . esc_html( $coa['anchor'] ) . '</a></li>';
		}
		echo '</ul>';
		// Intentionally NOT audit-logged: this fires on every order email and
		// would evict the security-relevant, low-volume entries (orders,
		// consent, GSA-side sends) from the capped trail. Only consequential
		// events — consent capture and GSA-domain dispatch — are recorded.
	}

	/* ---------------------------- GSA opt-in ------------------------------ */

	/**
	 * Does this store check out with the Checkout block, on a WooCommerce that
	 * can register additional fields for it?
	 *
	 * @param bool|null $block_checkout Override for tests; null detects.
	 * @param bool|null $api_available  Override for tests; null detects.
	 */
	public static function block_checkout_optin_available( $block_checkout = null, $api_available = null ) {
		if ( null === $api_available ) {
			$api_available = function_exists( 'woocommerce_register_additional_checkout_field' );
		}
		if ( null === $block_checkout ) {
			$block_checkout = self::store_uses_block_checkout();
		}
		return (bool) $block_checkout && (bool) $api_available;
	}

	private static function store_uses_block_checkout() {
		$uses = false;
		if ( class_exists( '\\WC_Blocks_Utils' ) && function_exists( 'wc_get_page_id' ) ) {
			$page_id = (int) wc_get_page_id( 'checkout' );
			$uses    = $page_id > 0 && \WC_Blocks_Utils::has_block_in_page( $page_id, 'woocommerce/checkout' );
		}
		/**
		 * Filter whether the store checks out with the Checkout block.
		 *
		 * @param bool $uses Detected value.
		 */
		return (bool) apply_filters( 'goldstan_block_checkout_in_use', $uses );
	}

	/**
	 * Register the opt-in as an additional checkout field so it renders in the
	 * Checkout block. WooCommerce stores the answer on the order itself, so no
	 * nonce of ours is involved: the Store API owns that request's integrity.
	 */
	public function register_checkout_field() {
		static $registered = false;
		if ( $registered || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		$registered = true;
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::FIELD_ID,
				'label'    => __( 'Email me the independent lab certificate for my order, directly from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ),
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/**
	 * Stamp consent for an order placed through the Store API (block checkout).
	 *
	 * @param \WC_Order|int $order Order or id.
	 */
	public function capture_block_consent( $order ) {
		$order = is_a( $order, 'WC_Order' ) ? $order : wc_get_order( $order );
		if ( ! $order || '' !== (string) $order->get_meta( self::META_CONSENT ) ) {
			return;
		}
		if ( ! self::is_opted_in( (string) $order->get_meta( self::FIELD_META ) ) ) {
			return;
		}
		$order->update_meta_data( self::META_CONSENT, gmdate( 'c' ) );
		$order->save();
		Audit::record(
			'customer_email.consent_captured',
			array(
				'order_id' => $order->get_id(),
				'email'    => $order->get_billing_email(),
			)
		);
	}

	/**
	 * WooCommerce saves a checkbox field as "1", "0" or "" (never answered).
	 *
	 * @param string $value Stored field value.
	 */
	public static function is_opted_in( $value ) {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes' ), true );
	}

	public function render_optin() {
		$label = __( 'Email me the independent lab certificate for my order, directly from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' );
		echo '<p class="form-row gsa-coa-optin"><label style="display:flex;gap:8px;align-items:flex-start"><input type="checkbox" name="goldstan_coa_email_optin" value="1"> <span>' . esc_html( $label ) . '</span></label></p>';
		wp_nonce_field( 'goldstan_coa_optin', 'goldstan_coa_optin_nonce' );
	}

	public function capture_consent( $order_id ) {
		$ok = isset( $_POST['goldstan_coa_optin_nonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_POST['goldstan_coa_optin_nonce'] ) ), 'goldstan_coa_optin' );
		if ( ! $ok ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( ! empty( $_POST['goldstan_coa_email_optin'] ) ) {
			$order->update_meta_data( self::META_CONSENT, gmdate( 'c' ) );
			$order->save();
			Audit::record(
				'customer_email.consent_captured',
				array(
					'order_id' => $order_id,
					'email'    => $order->get_billing_email(),
				)
			);
		}
	}

	/**
	 * On completion, if the customer opted in and their order carries GSA
	 * certificates, hand the send to GSA. Idempotent: a per-order flag stops
	 * duplicate dispatches on status re-transitions.
	 *
	 * @param int $order_id The order.
	 */
	public function dispatch_gsa_email( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$consent = (string) $order->get_meta( self::META_CONSENT );
		if ( '' === $consent ) {
			return;
		}
		if ( '' !== (string) $order->get_meta( self::META_GSA_SENT ) ) {
			return;
		}
		$coas = $this->order_coas( $order );
		if ( ! $coas ) {
			return;
		}
		$email = $order->get_billing_email();
		if ( ! is_email( $email ) ) {
			return;
		}

		$payload         = array(
			'email'          => $email,
			'orderReference' => (string) $order->get_order_number(),
			'accessions'     => array_values( array_unique( wp_list_pluck( $coas, 'accession' ) ) ),
			'consentAt'      => $consent,
			'storeUrl'       => home_url(),
		);
		$idempotency_key = 'coa-email-' . $order_id . '-' . substr( md5( implode( ',', $payload['accessions'] ) ), 0, 8 );

		try {
			$this->api->send_customer_coa_email( $payload, $idempotency_key );
			$order->update_meta_data( self::META_GSA_SENT, gmdate( 'c' ) );
			$order->save();
			Audit::record(
				'customer_email.goldstan_sent',
				array(
					'order_id'   => $order_id,
					'email'      => $email,
					'accessions' => $payload['accessions'],
					'consent_at' => $consent,
				)
			);
		} catch ( API_Exception $e ) {
			Audit::record(
				'customer_email.goldstan_send_failed',
				array(
					'order_id' => $order_id,
					'code'     => $e->api_code(),
				)
			);
			$this->logger->warning( 'Customer COA email dispatch to GSA failed.', array( 'order_id' => $order_id ) );
		}
	}

	/* ------------------------------ helpers ------------------------------- */

	/**
	 * Published GSA-issued certificates (with accession + registry URL) for
	 * the products on an order. Manual/other-lab records are excluded — only
	 * GSA-issued certificates verify on the GSA domain.
	 *
	 * @param \WC_Order $order Order.
	 * @return array[] Each { product, accession, url }.
	 */
	private function order_coas( $order ) {
		$found = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}
			$ids = array_filter( array( $item->get_variation_id(), $item->get_product_id() ) );
			foreach ( $ids as $product_id ) {
				$records = get_post_meta( absint( $product_id ), Product::META_COAS, true );
				foreach ( is_array( $records ) ? $records : array() as $record ) {
					$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
					if ( ! is_array( $record ) || $is_manual || 'published' !== ( isset( $record['status'] ) ? $record['status'] : '' ) ) {
						continue;
					}
					$accession = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
					if ( '' === $accession ) {
						continue;
					}
					$found[ $accession ] = array(
						'product'   => $item->get_name(),
						'accession' => $accession,
						'anchor'    => Public_Site::certificate_anchor_text( $record ),
						'url'       => Public_Site::coa_url( $accession ),
						'public'    => Public_Site::is_public_gsa_record( $record ),
					);
				}
			}
		}
		return array_values( $found );
	}
}

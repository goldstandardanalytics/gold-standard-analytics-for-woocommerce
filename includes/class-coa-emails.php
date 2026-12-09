<?php
/**
 * When the "Certificates of analysis" email goes out: after the order status
 * the merchant chose (optionally delayed), when a certificate arrives later
 * for a product the customer already bought, or on demand from the order
 * screen. Each order gets it once per set of certificates.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class COA_Emails {

	const SEND_HOOK    = 'goldstan_send_coa_email';
	const META_SENT    = '_goldstan_coa_email_sent';
	const META_PENDING = '_goldstan_coa_email_pending';
	const LATE_DAYS    = 90;
	const EMAIL_ID     = 'goldstan_customer_coa';

	private $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	public function register_hooks() {
		add_filter( 'woocommerce_email_classes', array( $this, 'register_email' ) );
		$trigger = 'processing' === Experience::value( 'coa_email_trigger' ) ? 'processing' : 'completed';
		add_action( 'woocommerce_order_status_' . $trigger, array( $this, 'on_status' ), 20, 1 );
		add_action( self::SEND_HOOK, array( $this, 'send' ), 10, 1 );
		add_action( 'goldstan_coa_attached', array( $this, 'on_certificate_attached' ), 20, 2 );
		add_filter( 'woocommerce_order_actions', array( $this, 'order_action' ), 20, 2 );
		add_action( 'woocommerce_order_action_gsa_send_coa_email', array( $this, 'run_order_action' ) );
	}

	public function register_email( $emails ) {
		if ( ! class_exists( __NAMESPACE__ . '\\Email_Customer_COA' ) && class_exists( '\\WC_Email' ) ) {
			require_once GOLDSTAN_PATH . 'includes/emails/class-email-customer-coa.php';
		}
		if ( class_exists( __NAMESPACE__ . '\\Email_Customer_COA' ) ) {
			$emails['Goldstan_Email_Customer_COA'] = new Email_Customer_COA();
		}
		return $emails;
	}

	/** The email object, or null when WooCommerce mailer is unavailable. */
	public static function email() {
		if ( ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return null;
		}
		$emails = WC()->mailer()->get_emails();
		return isset( $emails['Goldstan_Email_Customer_COA'] ) ? $emails['Goldstan_Email_Customer_COA'] : null;
	}

	public static function is_enabled() {
		$settings = get_option( 'woocommerce_' . self::EMAIL_ID . '_settings', array() );
		return is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'];
	}

	public static function set_enabled( $enabled ) {
		$settings            = get_option( 'woocommerce_' . self::EMAIL_ID . '_settings', array() );
		$settings            = is_array( $settings ) ? $settings : array();
		$settings['enabled'] = $enabled ? 'yes' : 'no';
		update_option( 'woocommerce_' . self::EMAIL_ID . '_settings', $settings );
	}

	/**
	 * Order reached the chosen status: send now, later, or wait for the
	 * certificates if none are published yet.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status( $order_id ) {
		if ( ! self::is_enabled() ) {
			// Still remember orders waiting for a certificate, so the "ready"
			// order note can drive FunnelKit or AutomateWoo instead.
			$order = wc_get_order( absint( $order_id ) );
			if ( $order && Experience::enabled( 'coa_email_late' ) && ! Receipts::order_certificates( $order ) ) {
				$order->update_meta_data( self::META_PENDING, 'yes' );
				$order->save();
			}
			return;
		}
		$delay = (int) Experience::value( 'coa_email_delay_hours' );
		if ( $delay > 0 ) {
			self::schedule( $order_id, $delay * HOUR_IN_SECONDS );
			return;
		}
		$this->send( $order_id );
	}

	public static function schedule( $order_id, $delay_seconds ) {
		$order_id = absint( $order_id );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( ! function_exists( 'as_has_scheduled_action' ) || ! as_has_scheduled_action( self::SEND_HOOK, array( $order_id ), 'gold-standard-analytics' ) ) {
				as_schedule_single_action( time() + max( 60, (int) $delay_seconds ), self::SEND_HOOK, array( $order_id ), 'gold-standard-analytics' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::SEND_HOOK, array( $order_id ) ) ) {
			wp_schedule_single_event( time() + max( 60, (int) $delay_seconds ), self::SEND_HOOK, array( $order_id ) );
		}
	}

	/**
	 * Send the certificates an order has not been sent yet.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $force    Send even if this set was sent before (order action).
	 * @return bool
	 */
	public function send( $order_id, $force = false ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || ! self::is_enabled() ) {
			return false;
		}
		$certificates = Receipts::order_certificates( $order );
		$sent_ids     = (array) $order->get_meta( self::META_SENT );
		$new          = array_values(
			array_filter(
				$certificates,
				static function ( $ref ) use ( $sent_ids ) {
					return ! in_array( $ref['coa_id'], $sent_ids, true );
				}
			)
		);
		if ( $force ) {
			$new = $certificates;
		}
		if ( ! $certificates ) {
			// Nothing published yet: send when a certificate arrives.
			if ( Experience::enabled( 'coa_email_late' ) ) {
				$order->update_meta_data( self::META_PENDING, 'yes' );
				$order->save();
			}
			return false;
		}
		if ( ! $new ) {
			return false;
		}
		$email = self::email();
		if ( ! $email ) {
			return false;
		}
		// A later email lists only what is new; a forced one lists everything.
		$sent = $email->trigger( $order->get_id(), $new );
		if ( $sent ) {
			$ids = array_values( array_unique( array_merge( $sent_ids, wp_list_pluck( $new, 'coa_id' ) ) ) );
			$order->update_meta_data( self::META_SENT, $ids );
			$order->delete_meta_data( self::META_PENDING );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: %s: comma-separated certificate numbers */
					__( 'Certificates of analysis emailed to the customer: %s', 'gold-standard-analytics-for-woocommerce' ),
					implode( ', ', array_filter( wp_list_pluck( $new, 'accession' ) ) )
				)
			);
			Audit::record(
				'customer_email.store_sent',
				array(
					'order_id'     => $order->get_id(),
					'email'        => $order->get_billing_email(),
					'certificates' => count( $new ),
				)
			);
			/**
			 * Certificates were emailed to a customer.
			 *
			 * @param \WC_Order $order        Order.
			 * @param array[]   $certificates Certificates sent.
			 */
			do_action( 'goldstan_coa_email_sent', $order, $new );
		}
		return $sent;
	}

	/**
	 * A certificate arrived: email recent customers of that product whose
	 * order is still waiting for one.
	 *
	 * @param array $record     Certificate record.
	 * @param int   $product_id Product or variation id.
	 */
	public function on_certificate_attached( $record, $product_id ) {
		if ( ! Experience::enabled( 'coa_email_late' ) ) {
			return;
		}
		$product = wc_get_product( absint( $product_id ) );
		if ( ! $product ) {
			return;
		}
		$ids    = array_filter( array( $product->get_id(), $product->get_parent_id() ) );
		$orders = wc_get_orders(
			array(
				'limit'        => 100,
				'return'       => 'objects',
				'date_created' => '>' . ( time() - self::LATE_DAYS * DAY_IN_SECONDS ),
				'status'       => array( 'wc-processing', 'wc-completed' ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs once per published certificate, in cron or an admin request.
				'meta_query'   => array(
					array(
						'key'   => self::META_PENDING,
						'value' => 'yes',
					),
				),
			)
		);
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				if ( is_a( $item, 'WC_Order_Item_Product' ) && ( in_array( $item->get_product_id(), $ids, true ) || in_array( $item->get_variation_id(), $ids, true ) ) ) {
					// An order note FunnelKit's and AutomateWoo's "Order note
					// added" triggers can match on ("Lab certificates ready").
					$order->add_order_note(
						sprintf(
							/* translators: 1: product name, 2: certificate number */
							__( 'Lab certificates ready: %1$s (%2$s).', 'gold-standard-analytics-for-woocommerce' ),
							$item->get_name(),
							isset( $record['accession_number'] ) ? (string) $record['accession_number'] : ''
						)
					);
					if ( self::is_enabled() ) {
						// A short delay lets several certificates of one batch arrive together.
						self::schedule( $order->get_id(), 5 * MINUTE_IN_SECONDS );
					} else {
						$order->delete_meta_data( self::META_PENDING );
						$order->save();
					}
					break;
				}
			}
		}
	}

	public function order_action( $actions, $order = null ) {
		unset( $order );
		if ( self::is_enabled() ) {
			$actions['goldstan_send_coa_email'] = __( 'Email certificates of analysis to customer', 'gold-standard-analytics-for-woocommerce' );
		}
		return $actions;
	}

	public function run_order_action( $order ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		if ( ! $this->send( $order->get_id(), true ) ) {
			$order->add_order_note( __( 'No certificates of analysis to email for this order yet.', 'gold-standard-analytics-for-woocommerce' ) );
		}
	}
}

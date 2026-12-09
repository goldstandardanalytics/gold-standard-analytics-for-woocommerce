<?php
/**
 * Exact WooCommerce line-item to GSA order mapping and status sync.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Orders {
	const ITEM_CLIENT_REFERENCE = '_goldstan_client_reference';
	const ITEM_QUOTE_ID         = '_goldstan_quote_id';
	const ITEM_QUOTE_EXPIRES    = '_goldstan_quote_expires_at';
	const ITEM_ORDER_ID         = '_goldstan_order_id';
	const ITEM_ORDER_NUMBER     = '_goldstan_order_number';
	const ITEM_STATUS           = '_goldstan_status';
	const ITEM_LAST_SYNCED      = '_goldstan_last_synced_at';
	const ITEM_COA_REVIEW       = '_goldstan_coa_manual_review';
	const ORDER_HAS_TESTING     = '_goldstan_has_testing_orders';

	private $api;
	private $products;
	private $logger;
	private $processed = array();

	public function __construct( API_Client $api, Product $products, Logger $logger ) {
		$this->api      = $api;
		$this->products = $products;
		$this->logger   = $logger;
	}

	public function register_hooks() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ), 30 );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'process_order_action' ), 30, 2 );
		add_action( 'woocommerce_update_order', array( $this, 'process_order_action' ), 30, 2 );
	}

	public function add_meta_boxes() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( array_filter( $screens ) ) as $screen ) {
			add_meta_box(
				'goldstan-testing-orders',
				__( 'Gold Standard Analytics Testing', 'gold-standard-analytics-for-woocommerce' ),
				array( $this, 'render_meta_box' ),
				$screen,
				'normal',
				'default'
			);
		}
	}

	public function render_meta_box( $post_or_order ) {
		$order = $this->resolve_order( $post_or_order );
		if ( ! $order ) {
			return;
		}
		wp_nonce_field( 'goldstan_order_action_' . $order->get_id(), 'goldstan_order_nonce' );
		echo '<p>' . esc_html__( 'Tick a line configured for GSA testing to order testing on it. Each ticked line becomes its own GSA order, billed by Mercury invoice, and its certificate attaches to that exact product or variation when published.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th></th><th>' . esc_html__( 'Line', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Exact mapping', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'GSA order', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		$eligible = 0;
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$config    = $this->products->config_for_line_item( $item );
			$remote_id = (string) $item->get_meta( self::ITEM_ORDER_ID, true );
			$reference = (string) $item->get_meta( self::ITEM_CLIENT_REFERENCE, true );
			echo '<tr><td>';
			if ( ! empty( $config['enabled'] ) && '' === $remote_id ) {
				++$eligible;
				echo '<input type="checkbox" name="goldstan_line_items[]" value="' . esc_attr( $item_id ) . '">';
			} else {
				echo '&mdash;';
			}
			echo '</td><td><strong>' . esc_html( $item->get_name() ) . '</strong><br><code>#' . esc_html( $item_id ) . '</code> &times; ' . esc_html( $item->get_quantity() ) . '</td>';
			/* translators: 1: product ID, 2: variation ID (0 when none) */
			echo '<td>' . esc_html( sprintf( __( 'Product %1$d, variation %2$d', 'gold-standard-analytics-for-woocommerce' ), $item->get_product_id(), (int) $item->get_variation_id() ) );
			if ( ! empty( $config['enabled'] ) ) {
				echo '<br>' . esc_html( $config['compound_name'] . ' / ' . $config['category_id'] );
				if ( ! empty( $config['lot_number'] ) ) {
					echo '<br>' . esc_html__( 'Lot/batch:', 'gold-standard-analytics-for-woocommerce' ) . ' <code>' . esc_html( $config['lot_number'] ) . '</code>';
				}
			} else {
				echo '<br><em>' . esc_html__( 'Not configured', 'gold-standard-analytics-for-woocommerce' ) . '</em>';
			}
			echo '</td><td>';
			if ( $remote_id ) {
				echo '<code>' . esc_html( (string) $item->get_meta( self::ITEM_ORDER_NUMBER, true ) ) . '</code><br><small>' . esc_html( $remote_id ) . '</small>';
			} elseif ( $reference ) {
				echo '<small>' . esc_html( $reference ) . '</small>';
			} else {
				echo '&mdash;';
			}
			$status = (string) $item->get_meta( self::ITEM_STATUS, true );
			echo '</td><td>' . esc_html( '' !== $status ? Ordering::status_label( $status ) : __( 'Not created', 'gold-standard-analytics-for-woocommerce' ) );
			$console = $remote_id ? Ordering::order_record( $remote_id ) : null;
			if ( $console && ! empty( $console['payment_url'] ) && ! Ordering::is_paid( $console ) ) {
				echo '<br><a href="' . esc_url( (string) $console['payment_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Pay invoice', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
			}
			$review = $item->get_meta( self::ITEM_COA_REVIEW, true );
			if ( is_array( $review ) && ! empty( $review['reason'] ) ) {
				echo '<br><strong>' . esc_html__( 'COA manual review:', 'gold-standard-analytics-for-woocommerce' ) . '</strong> ' . esc_html( (string) $review['reason'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $eligible ) {
			echo '<p><button type="submit" class="button button-primary" name="goldstan_create_orders" value="1">' . esc_html__( 'Create selected GSA testing orders', 'gold-standard-analytics-for-woocommerce' ) . '</button></p>';
		}
		if ( Options::mappings_for_order( $order->get_id() ) ) {
			echo '<p><button type="submit" class="button" name="goldstan_sync_order" value="1">' . esc_html__( 'Sync GSA statuses', 'gold-standard-analytics-for-woocommerce' ) . '</button></p>';
		}
	}

	public function process_order_action( $order_id, $order_object = null ) {
		$order_id = absint( $order_id );
		if ( ! $order_id || isset( $this->processed[ $order_id ] ) ) {
			return;
		}
		// Every order save passes here; only a save from this plugin's order
		// box carries its nonce and one of its buttons.
		if ( ! isset( $_POST['goldstan_order_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['goldstan_order_nonce'] ) ), 'goldstan_order_action_' . $order_id ) ) {
			return;
		}
		$create = isset( $_POST['goldstan_create_orders'] );
		$sync   = isset( $_POST['goldstan_sync_order'] );
		if ( ! $create && ! $sync ) {
			return;
		}
		$this->processed[ $order_id ] = true;
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order = is_a( $order_object, 'WC_Order' ) ? $order_object : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		try {
			if ( $create ) {
				$selected = isset( $_POST['goldstan_line_items'] ) && is_array( $_POST['goldstan_line_items'] ) ? array_map( 'absint', wp_unslash( $_POST['goldstan_line_items'] ) ) : array();
				if ( ! $selected ) {
					throw new API_Exception( esc_html__( 'Select at least one configured order line.', 'gold-standard-analytics-for-woocommerce' ), 'NO_LINES_SELECTED' );
				}
				foreach ( array_unique( $selected ) as $item_id ) {
					$item = $order->get_item( $item_id );
					if ( is_a( $item, 'WC_Order_Item_Product' ) ) {
						$this->create_for_item( $order, $item );
					}
				}
				$order->update_meta_data( self::ORDER_HAS_TESTING, 'yes' );
				$order->save();
				$this->admin_success( __( 'Testing orders created at Gold Standard Analytics. Each line now shows its GSA order and a link to pay the invoice; the invoice is also emailed to your GSA account.', 'gold-standard-analytics-for-woocommerce' ) );
			}
			if ( $sync ) {
				$this->sync_order( $order );
				$this->admin_success( __( 'Testing statuses updated from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ) );
			}
		} catch ( \Throwable $error ) {
			$this->logger->error(
				'Order action failed.',
				array(
					'order_id' => $order_id,
					'code'     => $error->getCode(),
				)
			);
			$this->admin_error( $error->getMessage() );
		}
	}

	public function create_for_item( $order, $item ) {
		if ( '' !== (string) $item->get_meta( self::ITEM_ORDER_ID, true ) ) {
			return;
		}
		$config = $this->products->config_for_line_item( $item );
		if ( empty( $config['enabled'] ) ) {
			throw new API_Exception( esc_html__( 'The selected product line is not configured for GSA testing.', 'gold-standard-analytics-for-woocommerce' ), 'PRODUCT_NOT_CONFIGURED' );
		}
		$client_reference = self::build_client_reference(
			home_url( '/' ),
			$order->get_id(),
			$item->get_id(),
			$item->get_product_id(),
			$item->get_variation_id()
		);
		$item->update_meta_data( self::ITEM_CLIENT_REFERENCE, $client_reference );

		$quote_id      = (string) $item->get_meta( self::ITEM_QUOTE_ID, true );
		$quote_expires = (string) $item->get_meta( self::ITEM_QUOTE_EXPIRES, true );
		if ( '' === $quote_id || ! $quote_expires || strtotime( $quote_expires ) <= time() + 30 ) {
			$quote = $this->api->create_quote(
				array(
					'categoryId'        => $config['category_id'],
					'compoundNames'     => array( $config['compound_name'] ),
					'testIds'           => array_values( $config['test_ids'] ),
					'turnaround'        => $config['turnaround'],
					'conformitySamples' => (int) $config['conformity_samples'],
				)
			);
			if ( ! is_array( $quote ) || empty( $quote['id'] ) || empty( $quote['expiresAt'] ) ) {
				throw new API_Exception( esc_html__( 'GSA did not return a usable quote.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_QUOTE' );
			}
			$quote_id      = sanitize_text_field( (string) $quote['id'] );
			$quote_expires = sanitize_text_field( (string) $quote['expiresAt'] );
			$item->update_meta_data( self::ITEM_QUOTE_ID, $quote_id );
			$item->update_meta_data( self::ITEM_QUOTE_EXPIRES, $quote_expires );
			$item->save();
		}

		$metadata = array(
			'compoundName' => $config['compound_name'],
			'matrixNotes'  => sprintf(
				'WooCommerce order %s; order ID %d; line item %d; product %d; variation %d; quantity %s.',
				$order->get_order_number(),
				$order->get_id(),
				$item->get_id(),
				$item->get_product_id(),
				$item->get_variation_id(),
				$item->get_quantity()
			),
		);
		if ( ! empty( $config['lot_number'] ) ) {
			$metadata['lotNumber'] = $config['lot_number'];
		}
		$payload = array(
			'quoteId'         => $quote_id,
			'paymentMethod'   => 'mercury_invoice',
			'clientReference' => $client_reference,
			'sampleMetadata'  => array( $metadata ),
			'publishRawData'  => ! empty( $config['publish_raw_data'] ),
			'confirm'         => true,
		);
		// A value sent to the API (not a WordPress name): unchanged since 1.3.1, so
		// a retry after an update still replays the same order.
		$idempotency_key = 'gsa-wc-' . substr( hash( 'sha256', $client_reference . '|' . $quote_id ), 0, 40 );

		try {
			$result = $this->api->create_order( $payload, $idempotency_key );
		} catch ( API_Exception $error ) {
			if ( 409 !== $error->http_status() ) {
				throw $error;
			}
			$result = $this->recover_by_client_reference( $client_reference );
			if ( ! $result ) {
				throw $error;
			}
		}
		$remote = isset( $result['order'] ) && is_array( $result['order'] ) ? $result['order'] : $result;
		if ( ! is_array( $remote ) || empty( $remote['id'] ) ) {
			throw new API_Exception( esc_html__( 'GSA returned an invalid order response.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_ORDER_RESPONSE' );
		}

		$mapping = array(
			'wc_order_id'         => $order->get_id(),
			'wc_item_id'          => $item->get_id(),
			'product_id'          => $item->get_product_id(),
			'variation_id'        => $item->get_variation_id(),
			'target_product_id'   => (int) $config['target_product_id'],
			'expected_compound'   => sanitize_text_field( (string) $config['compound_name'] ),
			'expected_lot_number' => sanitize_text_field( (string) $config['lot_number'] ),
			'quote_id'            => $quote_id,
			'gsa_order_id'        => sanitize_text_field( (string) $remote['id'] ),
			'gsa_order_number'    => sanitize_text_field( (string) ( isset( $remote['submissionNumber'] ) ? $remote['submissionNumber'] : ( isset( $remote['orderNumber'] ) ? $remote['orderNumber'] : '' ) ) ),
			'status'              => sanitize_key( (string) ( isset( $remote['status'] ) ? $remote['status'] : 'created' ) ),
			'created_at'          => gmdate( 'c' ),
		);
		$this->persist_mapping( $item, $client_reference, $mapping );

		// Also list it with the console's orders, where the label, packing slip
		// and payment link live.
		$payment = isset( $result['payment'] ) && is_array( $result['payment'] ) ? $result['payment'] : array();
		Ordering::remember_order(
			array(
				'gsa_order_id'     => $mapping['gsa_order_id'],
				'gsa_order_number' => $mapping['gsa_order_number'],
				'status'           => $mapping['status'],
				'payment_method'   => 'mercury_invoice',
				'payment_url'      => Ordering::payment_url( $payment ),
				'client_reference' => $client_reference,
				'source'           => 'wc_order',
				'wc_order_id'      => $order->get_id(),
				'lines'            => array(
					array(
						'product_id'    => (int) $config['target_product_id'],
						'product_name'  => $item->get_name(),
						'compound_name' => (string) $config['compound_name'],
						'lot_number'    => (string) $config['lot_number'],
					),
				),
				'created_at'       => gmdate( 'c' ),
			)
		);
	}

	private function recover_by_client_reference( $client_reference ) {
		$list   = $this->api->list_orders( 100 );
		$orders = isset( $list['orders'] ) && is_array( $list['orders'] ) ? $list['orders'] : array();
		foreach ( $orders as $remote ) {
			if ( is_array( $remote ) && isset( $remote['clientReference'] ) && hash_equals( $client_reference, (string) $remote['clientReference'] ) ) {
				return array( 'order' => $remote );
			}
		}
		return null;
	}

	private function persist_mapping( $item, $client_reference, $mapping ) {
		$item->update_meta_data( self::ITEM_CLIENT_REFERENCE, $client_reference );
		$item->update_meta_data( self::ITEM_QUOTE_ID, $mapping['quote_id'] );
		$item->update_meta_data( self::ITEM_ORDER_ID, $mapping['gsa_order_id'] );
		$item->update_meta_data( self::ITEM_ORDER_NUMBER, $mapping['gsa_order_number'] );
		$item->update_meta_data( self::ITEM_STATUS, $mapping['status'] );
		$item->update_meta_data( self::ITEM_LAST_SYNCED, gmdate( 'c' ) );
		$item->save();
		Options::upsert_mapping( $client_reference, $mapping );
	}

	public function sync_order( $order ) {
		$seen = array();
		foreach ( Options::mappings_for_order( $order->get_id() ) as $mapping ) {
			$remote_id = isset( $mapping['gsa_order_id'] ) ? (string) $mapping['gsa_order_id'] : '';
			if ( '' !== $remote_id && ! isset( $seen[ $remote_id ] ) ) {
				$seen[ $remote_id ] = true;
				$this->sync_remote_order( $remote_id );
			}
		}
	}

	/**
	 * Poll the least recently synced GSA orders. One request per GSA order
	 * (a console order maps several products), and orders that reached a
	 * final status are left alone once that status has been recorded.
	 *
	 * @param int $limit Orders to read.
	 * @return int Orders read.
	 */
	public function sync_all( $limit = 25 ) {
		$mappings = array_values( Options::mappings() );
		usort(
			$mappings,
			static function ( $a, $b ) {
				return strcmp( isset( $a['last_synced_at'] ) ? (string) $a['last_synced_at'] : '', isset( $b['last_synced_at'] ) ? (string) $b['last_synced_at'] : '' );
			}
		);
		$count = 0;
		$seen  = array();
		foreach ( $mappings as $mapping ) {
			if ( $count >= max( 1, absint( $limit ) ) ) {
				break;
			}
			if ( ! is_array( $mapping ) || empty( $mapping['gsa_order_id'] ) ) {
				continue;
			}
			$remote_id = (string) $mapping['gsa_order_id'];
			if ( isset( $seen[ $remote_id ] ) || self::is_settled( $mapping ) ) {
				continue;
			}
			$seen[ $remote_id ] = true;
			++$count;
			try {
				$this->sync_remote_order( $remote_id );
			} catch ( API_Exception $error ) {
				$this->logger->warning(
					'Order status sync failed.',
					array(
						'code'   => $error->api_code(),
						'status' => $error->http_status(),
					)
				);
				if ( 404 === $error->http_status() ) {
					// The saved key cannot see this order (key changed or order
					// removed). Stop polling it; the history stays.
					foreach ( Options::mappings_for_remote_order( $remote_id ) as $stale ) {
						Options::upsert_mapping(
							$stale['client_reference'],
							array(
								'final_synced'   => true,
								'last_synced_at' => gmdate( 'c' ),
							)
						);
					}
				}
			}
		}
		return $count;
	}

	/**
	 * A final status that has already been recorded needs no more polling.
	 *
	 * @param array $mapping Stored mapping.
	 * @return bool
	 */
	public static function is_settled( $mapping ) {
		return is_array( $mapping ) && ! empty( $mapping['final_synced'] );
	}

	/**
	 * Read one GSA order and apply its status, payment link and shipment to
	 * every local record that refers to it.
	 *
	 * @param string $remote_id GSA order id.
	 * @return array|null The remote order detail.
	 */
	public function sync_remote_order( $remote_id ) {
		$detail = $this->api->get_order( (string) $remote_id );
		$remote = isset( $detail['order'] ) && is_array( $detail['order'] ) ? $detail['order'] : array();
		if ( ! $remote ) {
			return null;
		}
		$status = isset( $remote['status'] ) ? sanitize_key( (string) $remote['status'] ) : '';
		foreach ( Options::mappings_for_remote_order( $remote_id ) as $mapping ) {
			$this->update_mapping_status( $mapping, '' !== $status ? $status : ( isset( $mapping['status'] ) ? (string) $mapping['status'] : '' ) );
		}
		Ordering::apply_remote_order( $remote );
		return $remote;
	}

	public function apply_status_event( $data, $aggregate = array() ) {
		$data      = is_array( $data ) ? $data : array();
		$aggregate = is_array( $aggregate ) ? $aggregate : array();
		$remote_id = isset( $data['submission_id'] ) ? (string) $data['submission_id'] : ( isset( $aggregate['id'] ) ? (string) $aggregate['id'] : '' );
		$status    = isset( $data['to_status'] ) ? (string) $data['to_status'] : ( isset( $data['status'] ) ? (string) $data['status'] : '' );
		if ( '' === $remote_id || '' === $status ) {
			return false;
		}
		$mappings = Options::mappings_for_remote_order( $remote_id );
		if ( ! $mappings ) {
			return false;
		}
		foreach ( $mappings as $mapping ) {
			$this->update_mapping_status( $mapping, sanitize_key( $status ) );
		}
		Ordering::apply_remote_order(
			array(
				'id'     => $remote_id,
				'status' => sanitize_key( $status ),
			)
		);
		// Payment, label and transit changes come with a payment state or a
		// tracking number the event does not carry; read them now rather than
		// at the next hourly poll. A failure here never fails the event.
		if ( in_array( $status, array( 'paid', 'label_generated', 'in_transit', 'sample_received' ), true ) ) {
			try {
				$this->sync_remote_order( $remote_id );
			} catch ( \Throwable $error ) {
				$this->logger->warning( 'Order detail refresh after a status event failed.', array( 'code' => $error->getCode() ) );
			}
		}
		return true;
	}

	private function update_mapping_status( $mapping, $status ) {
		if ( ! is_array( $mapping ) || empty( $mapping['client_reference'] ) ) {
			return;
		}
		// Console orders have no WooCommerce order line; only the mapping holds
		// their status.
		$order = ! empty( $mapping['wc_order_id'] ) ? wc_get_order( absint( $mapping['wc_order_id'] ) ) : null;
		$item  = $order ? $order->get_item( absint( $mapping['wc_item_id'] ) ) : null;
		if ( $item ) {
			$item->update_meta_data( self::ITEM_STATUS, $status );
			$item->update_meta_data( self::ITEM_LAST_SYNCED, gmdate( 'c' ) );
			$item->save();
		}
		Options::upsert_mapping(
			$mapping['client_reference'],
			array(
				'status'         => $status,
				'last_synced_at' => gmdate( 'c' ),
				'final_synced'   => in_array( $status, array( 'completed', 'cancelled' ), true ),
			)
		);
	}

	public static function build_client_reference( $site_url, $order_id, $item_id, $product_id, $variation_id ) {
		$site = substr( hash( 'sha256', strtolower( rtrim( (string) $site_url, '/' ) ) ), 0, 12 );
		return sprintf( 'wc-%s-o%d-i%d-p%d-v%d', $site, max( 0, (int) $order_id ), max( 0, (int) $item_id ), max( 0, (int) $product_id ), max( 0, (int) $variation_id ) );
	}

	private function resolve_order( $value ) {
		if ( is_a( $value, 'WC_Order' ) ) {
			return $value;
		}
		if ( is_object( $value ) && isset( $value->ID ) ) {
			return wc_get_order( absint( $value->ID ) );
		}
		if ( is_numeric( $value ) ) {
			return wc_get_order( absint( $value ) );
		}
		return null;
	}

	private function admin_error( $message ) {
		Admin::queue_notice( 'error', $message );
	}

	/**
	 * WooCommerce's meta-box API has add_error() only; there is no
	 * add_message(), and calling it threw after the GSA orders were already
	 * created, which then showed as an error. Success goes through the
	 * plugin's own per-user notice.
	 */
	private function admin_success( $message ) {
		Admin::queue_notice( 'success', $message );
	}
}

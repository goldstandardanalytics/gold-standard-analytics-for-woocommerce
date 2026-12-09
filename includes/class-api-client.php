<?php
/**
 * Gold Standard Analytics Agent API client.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class API_Client {
	const PRODUCTION_BASE_URL = 'https://www.goldstandardanalytics.com/api/v1/agent';

	private $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	public function base_url() {
		$url = (string) apply_filters( 'goldstan_api_base_url', self::PRODUCTION_BASE_URL );
		$url = untrailingslashit( esc_url_raw( $url ) );
		if ( 0 !== strpos( $url, 'https://' ) ) {
			return self::PRODUCTION_BASE_URL;
		}
		return $url;
	}

	public function get_catalog_page( $cursor = '' ) {
		$query = array(
			'include' => 'categories,compounds,tests,bundles,sample_requirements',
			'limit'   => 200,
		);
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		// A product-sync-only installation can read the public test catalog without an order key.
		$sync_key = (string) get_option( Storefront_Sync::KEY, '' );
		return $this->request( 'GET', '/catalog?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), null, array(), '' !== $sync_key ? $sync_key : null );
	}

	public function create_quote( $payload ) {
		return $this->request( 'POST', '/quotes', $payload );
	}

	public function create_order( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/orders', $payload, array( 'Idempotency-Key' => (string) $idempotency_key ) );
	}

	public function list_orders( $limit = 100 ) {
		return $this->request( 'GET', '/orders?limit=' . min( 100, max( 1, absint( $limit ) ) ) );
	}

	public function get_order( $reference ) {
		return $this->request( 'GET', '/orders/' . rawurlencode( (string) $reference ) );
	}

	public function get_result( $reference ) {
		return $this->request( 'GET', '/results/' . rawurlencode( (string) $reference ) );
	}

	/**
	 * Newest published results for this account: { results: [ ... ] }.
	 *
	 * @param int $limit 1-100.
	 */
	public function list_results( $limit = 50 ) {
		return $this->request( 'GET', '/results?limit=' . min( 100, max( 1, absint( $limit ) ) ) );
	}

	/**
	 * Pre-flight account status for the saved key: active customer, accepted
	 * terms, addresses on file, the key's scopes and spend envelope.
	 */
	public function get_account() {
		return $this->request( 'GET', '/account' );
	}

	/**
	 * Inbound shipping label for a created order. Returns
	 * { label: { labelUrl, ready, trackingNumber, trackingUrl, carrierName,
	 * serviceName, instructions, ... } }; labelUrl is null until payment settles.
	 *
	 * @param string $reference GSA order id or number.
	 */
	public function get_shipping_label( $reference ) {
		return $this->request( 'GET', '/orders/' . rawurlencode( (string) $reference ) . '/shipment/label' );
	}

	/**
	 * Hand a consented customer-COA email to GSA to send from its own domain.
	 * Only ever called with an address the customer explicitly opted in to
	 * share (see Customer_Email); the payload carries the consent stamp so
	 * the send is auditable on both sides.
	 *
	 * @param array  $payload         { email, orderReference, accessions[], consentAt, storeUrl }.
	 * @param string $idempotency_key Stable key so retries never double-send.
	 */
	public function send_customer_coa_email( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/notifications/customer-coa', $payload, array( 'Idempotency-Key' => (string) $idempotency_key ) );
	}

	public function list_webhooks() {
		return $this->request( 'GET', '/webhooks' );
	}

	public function create_webhook( $payload, $idempotency_key ) {
		return $this->request( 'POST', '/webhooks', $payload, array( 'Idempotency-Key' => (string) $idempotency_key ) );
	}

	public function rotate_webhook( $endpoint_id, $payload, $idempotency_key ) {
		return $this->request(
			'POST',
			'/webhooks/' . rawurlencode( (string) $endpoint_id ) . '/rotate-secret',
			$payload,
			array( 'Idempotency-Key' => (string) $idempotency_key )
		);
	}

	public function request( $method, $path, $payload = null, $headers = array(), $key_override = null ) {
		return $this->send( $method, $path, null !== $payload ? (string) wp_json_encode( $payload ) : null, $headers, $key_override, 20 );
	}

	/**
	 * Send a JSON body that is already encoded, byte for byte. Used where the
	 * body is signed (the connected-store heartbeat): the signature covers
	 * these exact bytes, so nothing here may re-encode them.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    Agent API path.
	 * @param string $body    Encoded JSON.
	 * @param array  $headers Extra headers (for example X-GSA-Signature).
	 * @param int    $timeout Seconds, 1-20.
	 */
	public function request_body( $method, $path, $body, $headers = array(), $timeout = 20 ) {
		return $this->send( $method, $path, (string) $body, $headers, null, min( 20, max( 1, (int) $timeout ) ) );
	}

	private function send( $method, $path, $body, $headers, $key_override, $timeout ) {
		$key = null !== $key_override ? $key_override : Options::api_key();
		if ( '' === $key ) {
			throw new API_Exception( esc_html__( 'Configure a Gold Standard Analytics API key first.', 'gold-standard-analytics-for-woocommerce' ), 'API_KEY_REQUIRED', 0 );
		}

		$method = strtoupper( (string) $method );
		$path   = '/' . ltrim( (string) $path, '/' );
		$url    = ( null !== $key_override ? self::PRODUCTION_BASE_URL : $this->base_url() ) . $path;
		$args   = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $key,
					'Accept'        => 'application/json',
					'User-Agent'    => 'GoldStandardAnalytics-WooCommerce/' . GOLDSTAN_VERSION,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $body;
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$this->logger->error(
				'Agent API network failure.',
				array(
					'endpoint' => $path,
					'code'     => $response->get_error_code(),
				)
			);
			throw new API_Exception( esc_html__( 'Gold Standard Analytics could not be reached. Try again.', 'gold-standard-analytics-for-woocommerce' ), 'NETWORK_ERROR', 0 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $body, true );
		$this->logger->info(
			'Agent API request completed.',
			array(
				'endpoint' => $path,
				'status'   => $status,
			)
		);

		if ( $status < 200 || $status >= 300 ) {
			$error   = is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();
			$code    = isset( $error['code'] ) ? sanitize_key( (string) $error['code'] ) : 'api_error';
			$message = isset( $error['message'] ) ? sanitize_text_field( (string) $error['message'] ) : __( 'Gold Standard Analytics rejected the request.', 'gold-standard-analytics-for-woocommerce' );
			throw new API_Exception( esc_html( $message ), esc_html( strtoupper( $code ) ), (int) $status );
		}
		if ( ! is_array( $data ) || ! array_key_exists( 'data', $data ) ) {
			throw new API_Exception( esc_html__( 'Gold Standard Analytics returned an invalid response.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_RESPONSE', (int) $status );
		}
		return $data['data'];
	}
}

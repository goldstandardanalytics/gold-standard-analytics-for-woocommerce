<?php
/**
 * Signed webhook registration, verification, durable dedupe, and dispatch.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Webhooks {
	const REST_NAMESPACE = 'gold-standard-analytics/v1';
	const REST_ROUTE     = '/webhook';
	const MAX_BODY_BYTES = 262144;
	const PROCESS_HOOK   = 'goldstan_process_webhook_event';
	const MAX_ATTEMPTS   = 8;

	private $api;
	private $orders;
	private $coa;
	private $logger;

	public function __construct( API_Client $api, Orders $orders, COA $coa, Logger $logger ) {
		$this->api    = $api;
		$this->orders = $orders;
		$this->coa    = $coa;
		$this->logger = $logger;
	}

	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( self::PROCESS_HOOK, array( $this, 'process_queued_event' ), 10, 1 );
	}

	public function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function webhook_url() {
		return rest_url( self::REST_NAMESPACE . self::REST_ROUTE );
	}

	/**
	 * Called only from an explicit administrator action. Merely activating or
	 * saving the plugin never contacts GSA or registers a webhook.
	 */
	public function connect() {
		if ( '' === Options::api_key() ) {
			throw new API_Exception( esc_html__( 'Save a GSA API key before connecting.', 'gold-standard-analytics-for-woocommerce' ), 'API_KEY_REQUIRED' );
		}
		$url = $this->webhook_url();
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			throw new API_Exception( esc_html__( 'GSA webhook registration requires a public HTTPS WordPress site.', 'gold-standard-analytics-for-woocommerce' ), 'HTTPS_REQUIRED' );
		}

		// A key supplied in wp-config.php can change without passing through the
		// settings form. Never reuse endpoint or secret state from another key.
		Options::clear_stale_connection();

		$endpoint_id = (string) get_option( Options::WEBHOOK_ENDPOINT_ID, '' );
		if ( '' === $endpoint_id ) {
			$list      = $this->api->list_webhooks();
			$endpoints = isset( $list['endpoints'] ) && is_array( $list['endpoints'] ) ? $list['endpoints'] : array();
			foreach ( $endpoints as $endpoint ) {
				if ( is_array( $endpoint ) && isset( $endpoint['id'], $endpoint['url'] ) && untrailingslashit( (string) $endpoint['url'] ) === untrailingslashit( $url ) ) {
					$endpoint_id = (string) $endpoint['id'];
					break;
				}
			}
		}

		if ( '' !== $endpoint_id ) {
			// A rotation key is unique to this explicit administrator action. The
			// same value is still sent in the payload and header so a transport
			// retry of this request remains safe, while a later reconnect rotates
			// again instead of replaying a previously revealed signing secret.
			$idempotency = self::build_rotation_idempotency_key( $endpoint_id, home_url( '/' ) );
			$result      = $this->api->rotate_webhook(
				$endpoint_id,
				array(
					'idempotencyKey' => $idempotency,
					'confirm'        => true,
				),
				$idempotency
			);
		} else {
			// Creation also uses a fresh action-scoped key. If a previously created
			// endpoint was deleted remotely, reconnecting must create a live endpoint
			// instead of replaying the old endpoint and signing secret.
			$idempotency = self::build_creation_idempotency_key( $url );
			$result      = $this->api->create_webhook(
				array(
					'url'            => $url,
					'events'         => array( 'order.created', 'order.status_changed', 'order.cancelled', 'coa.published', 'coa.retracted' ),
					'description'    => 'Gold Standard Analytics for WooCommerce',
					'idempotencyKey' => $idempotency,
					'confirm'        => true,
				),
				$idempotency
			);
		}

		$endpoint = isset( $result['endpoint'] ) && is_array( $result['endpoint'] ) ? $result['endpoint'] : array();
		$secret   = isset( $result['signingSecret'] ) ? (string) $result['signingSecret'] : '';
		if ( empty( $endpoint['id'] ) || '' === $secret ) {
			throw new API_Exception( esc_html__( 'GSA did not return a recoverable webhook signing secret.', 'gold-standard-analytics-for-woocommerce' ), 'WEBHOOK_SECRET_UNAVAILABLE' );
		}
		Options::set_connection( $endpoint['id'], $secret );
		return $endpoint;
	}

	public function receive( $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return new \WP_REST_Response( array( 'error' => 'payload_too_large' ), 413 );
		}
		$secret = Options::webhook_secret();
		if ( '' === $secret ) {
			return new \WP_REST_Response( array( 'error' => 'not_found' ), 404 );
		}
		$signature = (string) $request->get_header( 'x-gsa-signature' );
		$tolerance = (int) apply_filters( 'goldstan_webhook_tolerance_seconds', 300 );
		$verified  = self::verify_signature( $raw, $signature, $secret, time(), $tolerance );
		if ( empty( $verified['valid'] ) ) {
			$this->logger->warning( 'Webhook signature rejected.', array( 'code' => isset( $verified['reason'] ) ? $verified['reason'] : 'invalid' ) );
			return new \WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}

		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) || empty( $payload['id'] ) || empty( $payload['type'] ) || ! isset( $payload['data'], $payload['aggregate'] ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}
		$event_id    = is_string( $payload['id'] ) ? trim( $payload['id'] ) : '';
		$event_type  = is_string( $payload['type'] ) ? trim( $payload['type'] ) : '';
		$header_id   = trim( (string) $request->get_header( 'x-gsa-event-id' ) );
		$header_type = trim( (string) $request->get_header( 'x-gsa-event' ) );
		if ( ! self::is_supported_event_type( $event_type ) ) {
			return new \WP_REST_Response( array( 'error' => 'unsupported_event' ), 400 );
		}
		if ( ! preg_match( '/^[A-Za-z0-9._:-]{1,255}$/', $event_id ) || ( '' !== $header_id && ! hash_equals( $event_id, $header_id ) ) || ( '' !== $header_type && ( ! self::is_supported_event_type( $header_type ) || ! hash_equals( $event_type, $header_type ) ) ) ) {
			return new \WP_REST_Response( array( 'error' => 'event_identity_mismatch' ), 400 );
		}

		$option_name = $this->event_option_name( $event_id );
		$record      = array(
			'status'      => 'pending',
			'received_at' => time(),
			'attempts'    => 0,
			'event_id'    => $event_id,
			'event_type'  => $event_type,
			'data'        => is_array( $payload['data'] ) ? $payload['data'] : array(),
			'aggregate'   => is_array( $payload['aggregate'] ) ? $payload['aggregate'] : array(),
		);
		$claim       = $this->claim_event( $event_id, $record );
		if ( in_array( $claim, array( 'done', 'failed' ), true ) ) {
			$this->index_event_option( $option_name );
			$response = array(
				'received'  => true,
				'duplicate' => true,
			);
			if ( 'failed' === $claim ) {
				$response['failed'] = true;
			}
			return new \WP_REST_Response( $response, 200 );
		}
		if ( ! $this->recover_event_queue( $option_name ) ) {
			// Keep the complete, indexed record. The recovery cron or a signed
			// duplicate can enqueue it again without losing the event payload.
			return new \WP_REST_Response( array( 'error' => 'queue_unavailable' ), 503 );
		}
		if ( 'queued' === $claim ) {
			return new \WP_REST_Response(
				array(
					'received'  => true,
					'duplicate' => true,
					'queued'    => true,
				),
				202
			);
		}
		$this->logger->info(
			'Webhook queued.',
			array(
				'event_type' => $event_type,
				'event_id'   => $event_id,
			)
		);
		return new \WP_REST_Response(
			array(
				'received' => true,
				'queued'   => true,
			),
			202
		);
	}

	/**
	 * Pure signature helper used by both the REST endpoint and CLI test.
	 */
	public static function verify_signature( $raw, $header, $secret, $now, $tolerance = 300 ) {
		$header = trim( (string) $header );
		$secret = (string) $secret;
		if ( '' === $header || '' === $secret || ! preg_match( '/^t=([0-9]{1,12}),v1=([a-f0-9]{64})$/i', $header, $matches ) ) {
			return array(
				'valid'  => false,
				'reason' => 'malformed',
			);
		}
		$timestamp = (int) $matches[1];
		$tolerance = max( 30, min( 900, abs( (int) $tolerance ) ) );
		if ( abs( (int) $now - $timestamp ) > $tolerance ) {
			return array(
				'valid'  => false,
				'reason' => 'stale',
			);
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . (string) $raw, $secret );
		return hash_equals( $expected, strtolower( $matches[2] ) )
			? array(
				'valid'  => true,
				'reason' => '',
			)
			: array(
				'valid'  => false,
				'reason' => 'mismatch',
			);
	}

	/**
	 * Event names are signed protocol identifiers. Keep dots intact and accept
	 * only the exact contract values; never run them through sanitize_key().
	 */
	public static function is_supported_event_type( $event_type ) {
		if ( ! is_string( $event_type ) || '' === $event_type || strlen( $event_type ) > 64 ) {
			return false;
		}
		return in_array(
			$event_type,
			array( 'order.created', 'order.status_changed', 'order.cancelled', 'coa.published', 'coa.retracted', 'webhook.test' ),
			true
		);
	}

	/**
	 * Build a request-scoped creation key. The optional nonce keeps this helper
	 * deterministic for contract tests; production calls use a fresh UUID.
	 */
	public static function build_creation_idempotency_key( $url, $nonce = '' ) {
		$nonce = '' === (string) $nonce ? wp_generate_uuid4() : (string) $nonce;
		// Idempotency keys are values sent to the API, unchanged since 1.0.
		return 'gsa-wc-webhook-create-' . substr( hash( 'sha256', (string) $url . '|' . $nonce ), 0, 32 );
	}

	/**
	 * Build a request-scoped rotation key. The optional nonce keeps this helper
	 * deterministic for contract tests; production calls use a fresh UUID.
	 */
	public static function build_rotation_idempotency_key( $endpoint_id, $site_url, $nonce = '' ) {
		$nonce = '' === (string) $nonce ? wp_generate_uuid4() : (string) $nonce;
		return 'gsa-wc-webhook-rotate-' . substr( hash( 'sha256', (string) $endpoint_id . '|' . (string) $site_url . '|' . $nonce ), 0, 32 );
	}

	private function claim_event( $event_id, $record ) {
		$name = $this->event_option_name( $event_id );
		if ( add_option( $name, $record, '', false ) ) {
			return 'claimed';
		}
		$existing = get_option( $name, array() );
		if ( is_array( $existing ) && isset( $existing['status'] ) && in_array( $existing['status'], array( 'done', 'failed' ), true ) ) {
			return (string) $existing['status'];
		}
		$complete = is_array( $existing )
			&& ! empty( $existing['event_id'] )
			&& ! empty( $existing['event_type'] )
			&& isset( $existing['status'], $existing['data'], $existing['aggregate'] )
			&& is_array( $existing['data'] )
			&& is_array( $existing['aggregate'] );
		if ( ! $complete ) {
			// Repair a partial claim left by a version that stored a placeholder
			// before the full record. New claims are complete in one add_option().
			update_option( $name, $record );
		}
		return 'queued';
	}

	private function recover_event_queue( $option_name ) {
		$this->index_event_option( $option_name );
		return $this->enqueue_event( $option_name, 1 );
	}

	private function enqueue_event( $option_name, $delay_seconds ) {
		$args = array( $option_name );
		if ( wp_next_scheduled( self::PROCESS_HOOK, $args ) ) {
			return true;
		}
		$result = wp_schedule_single_event( time() + max( 1, (int) $delay_seconds ), self::PROCESS_HOOK, $args, true );
		return ! is_wp_error( $result ) && false !== $result;
	}

	public function process_queued_event( $option_name ) {
		$option_name = (string) $option_name;
		if ( ! preg_match( '/^goldstan_event_[a-f0-9]{40}$/', $option_name ) ) {
			return false;
		}
		$record = get_option( $option_name, array() );
		if ( ! is_array( $record ) || empty( $record['event_type'] ) || 'done' === ( isset( $record['status'] ) ? $record['status'] : '' ) ) {
			return false;
		}
		$lock_name = $option_name . '_lock';
		if ( ! add_option( $lock_name, time(), '', false ) ) {
			$locked_at = absint( get_option( $lock_name, 0 ) );
			if ( ! $locked_at || $locked_at >= time() - 10 * MINUTE_IN_SECONDS ) {
				return false;
			}
			delete_option( $lock_name );
			if ( ! add_option( $lock_name, time(), '', false ) ) {
				return false;
			}
		}

		$event_type = (string) $record['event_type'];
		$event_id   = isset( $record['event_id'] ) ? (string) $record['event_id'] : '';
		try {
			if ( ! self::is_supported_event_type( $event_type ) ) {
				throw new API_Exception( esc_html__( 'Unsupported queued GSA webhook event.', 'gold-standard-analytics-for-woocommerce' ), 'UNSUPPORTED_EVENT' );
			}
			$record['status']       = 'processing';
			$record['attempted_at'] = time();
			update_option( $option_name, $record );
			$this->dispatch_event(
				$event_type,
				isset( $record['data'] ) && is_array( $record['data'] ) ? $record['data'] : array(),
				isset( $record['aggregate'] ) && is_array( $record['aggregate'] ) ? $record['aggregate'] : array()
			);
			update_option(
				$option_name,
				array(
					'status'       => 'done',
					'received_at'  => isset( $record['received_at'] ) ? absint( $record['received_at'] ) : time(),
					'processed_at' => time(),
					'attempts'     => isset( $record['attempts'] ) ? absint( $record['attempts'] ) + 1 : 1,
					'event_id'     => $event_id,
					'event_type'   => $event_type,
				)
			);
			$this->logger->info(
				'Webhook processed.',
				array(
					'event_type' => $event_type,
					'event_id'   => $event_id,
				)
			);
			return true;
		} catch ( \Throwable $error ) {
			$attempts                 = isset( $record['attempts'] ) ? absint( $record['attempts'] ) + 1 : 1;
			$record['attempts']       = $attempts;
			$record['last_error']     = sanitize_key( $error->getCode() ? (string) $error->getCode() : 'processing_failed' );
			$record['last_failed_at'] = time();
			if ( $attempts >= self::MAX_ATTEMPTS ) {
				$record['status'] = 'failed';
			} else {
				$record['status']          = 'pending';
				$record['next_attempt_at'] = time() + min( HOUR_IN_SECONDS, 5 * MINUTE_IN_SECONDS * ( 2 ** max( 0, $attempts - 1 ) ) );
			}
			update_option( $option_name, $record );
			if ( 'pending' === $record['status'] ) {
				$this->enqueue_event( $option_name, $record['next_attempt_at'] - time() );
			}
			$this->logger->error(
				'Queued webhook processing failed.',
				array(
					'event_type' => $event_type,
					'event_id'   => $event_id,
					'code'       => $error->getCode(),
				)
			);
			return false;
		} finally {
			delete_option( $lock_name );
		}
	}

	private function dispatch_event( $event_type, $data, $aggregate ) {
		if ( in_array( $event_type, array( 'order.created', 'order.status_changed', 'order.cancelled' ), true ) ) {
			$this->orders->apply_status_event( $data, $aggregate );
		} elseif ( 'coa.published' === $event_type ) {
			$this->coa->handle_publication( $data, $aggregate );
		} elseif ( 'coa.retracted' === $event_type ) {
			$this->coa->handle_retraction( $data, $aggregate );
		}
	}

	public function process_pending( $limit = 5 ) {
		$index = get_option( Options::WEBHOOK_EVENT_INDEX, array() );
		$count = 0;
		foreach ( is_array( $index ) ? array_keys( $index ) : array() as $option_name ) {
			if ( $count >= max( 1, (int) $limit ) ) {
				break;
			}
			$record = get_option( $option_name, array() );
			$status = is_array( $record ) && isset( $record['status'] ) ? (string) $record['status'] : '';
			$next   = is_array( $record ) && isset( $record['next_attempt_at'] ) ? absint( $record['next_attempt_at'] ) : 0;
			$stale  = 'processing' === $status && isset( $record['attempted_at'] ) && absint( $record['attempted_at'] ) < time() - 10 * MINUTE_IN_SECONDS;
			if ( ( 'pending' === $status && ( ! $next || $next <= time() ) ) || $stale ) {
				$this->process_queued_event( $option_name );
				++$count;
			}
		}
		return $count;
	}

	private function event_option_name( $event_id ) {
		return 'goldstan_event_' . substr( hash( 'sha256', (string) $event_id ), 0, 40 );
	}

	private function index_event_option( $name ) {
		$index          = get_option( Options::WEBHOOK_EVENT_INDEX, array() );
		$index          = is_array( $index ) ? $index : array();
		$index[ $name ] = time();
		if ( count( $index ) > 5000 ) {
			asort( $index, SORT_NUMERIC );
			$remove = array_slice( array_keys( $index ), 0, count( $index ) - 5000 );
			foreach ( $remove as $old_name ) {
				delete_option( $old_name );
				unset( $index[ $old_name ] );
			}
		}
		update_option( Options::WEBHOOK_EVENT_INDEX, $index );
	}

	public function cleanup_dedupe() {
		$index  = get_option( Options::WEBHOOK_EVENT_INDEX, array() );
		$index  = is_array( $index ) ? $index : array();
		$cutoff = time() - (int) apply_filters( 'goldstan_webhook_dedupe_retention_seconds', 30 * DAY_IN_SECONDS );
		foreach ( $index as $name => $received_at ) {
			if ( absint( $received_at ) < $cutoff ) {
				delete_option( $name );
				unset( $index[ $name ] );
			}
		}
		update_option( Options::WEBHOOK_EVENT_INDEX, $index );
	}
}

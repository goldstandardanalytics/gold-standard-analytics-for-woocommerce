<?php
/**
 * An error from the Gold Standard Analytics Agent API, with its code and HTTP status.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class API_Exception extends \RuntimeException {
	private $api_code;
	private $http_status;

	public function __construct( $message, $api_code = 'API_ERROR', $http_status = 0 ) {
		parent::__construct( sanitize_text_field( (string) $message ) );
		$this->api_code    = (string) $api_code;
		$this->http_status = (int) $http_status;
	}

	public function api_code() {
		return $this->api_code;
	}

	public function http_status() {
		return $this->http_status;
	}
}

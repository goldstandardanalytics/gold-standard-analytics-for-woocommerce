<?php
/**
 * Opt-in operational logging without request bodies, secrets, or PII.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Logger {
	public function enabled() {
		$settings = Options::settings();
		return ! empty( $settings['enable_logging'] );
	}

	public function info( $message, $context = array() ) {
		$this->write( 'info', $message, $context );
	}

	public function warning( $message, $context = array() ) {
		$this->write( 'warning', $message, $context );
	}

	public function error( $message, $context = array() ) {
		$this->write( 'error', $message, $context );
	}

	private function write( $level, $message, $context ) {
		if ( ! $this->enabled() || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$safe = array();
		foreach ( is_array( $context ) ? $context : array() as $key => $value ) {
			if ( in_array( $key, array( 'endpoint', 'status', 'code', 'event_type', 'event_id', 'order_id', 'item_id' ), true ) ) {
				$safe[ $key ] = is_scalar( $value ) ? (string) $value : '';
			}
		}
		$safe['source'] = 'gold-standard-analytics-for-woocommerce';
		wc_get_logger()->log( $level, sanitize_text_field( (string) $message ), $safe );
	}
}

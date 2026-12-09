<?php
/**
 * The public Gold Standard merchant directory, from this store's side.
 *
 * A merchant who publishes GSA certificates can ask to be listed at
 * goldstandardanalytics.com/vendors. What is sent is what the merchant typed
 * here — the store's name, its address, and the testing categories they
 * picked — and nothing else: no certificates, no accessions, no products, no
 * customers. Since 1.9.0 the listing appears on its own once Gold Standard
 * has verified the store (see Integration) and its first public certificate
 * is published; unticking the box withdraws it immediately.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Directory {

	const OPTION_STATE = 'goldstan_directory_state';

	private $api;
	private $logger;

	public function __construct( API_Client $api, Logger $logger ) {
		$this->api    = $api;
		$this->logger = $logger;
	}

	/** Categories a store can list itself under; ids match the GSA testing catalog. */
	public static function categories() {
		return array(
			'peptides'         => __( 'Peptides', 'gold-standard-analytics-for-woocommerce' ),
			'research-actives' => __( 'SARMs / research actives', 'gold-standard-analytics-for-woocommerce' ),
			'kratom'           => __( 'Kratom & botanicals', 'gold-standard-analytics-for-woocommerce' ),
			'cbd'              => __( 'CBD / Cannabis', 'gold-standard-analytics-for-woocommerce' ),
			'supps'            => __( 'Supplements', 'gold-standard-analytics-for-woocommerce' ),
			'cosmetic'         => __( 'Cosmetics', 'gold-standard-analytics-for-woocommerce' ),
		);
	}

	/** Last known listing state: { status, store_name, submitted_at, review_note }. */
	public static function state() {
		$state = get_option( self::OPTION_STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * What this store would send. Kept as a function so the settings screen can
	 * show it verbatim before the merchant agrees to it.
	 *
	 * @param array $settings Plugin settings.
	 */
	public static function payload( $settings ) {
		$name = isset( $settings['directory_name'] ) ? trim( (string) $settings['directory_name'] ) : '';
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}
		$categories = array();
		$allowed    = array_keys( self::categories() );
		foreach ( isset( $settings['directory_categories'] ) && is_array( $settings['directory_categories'] ) ? $settings['directory_categories'] : array() as $category ) {
			$category = sanitize_key( (string) $category );
			if ( in_array( $category, $allowed, true ) ) {
				$categories[] = $category;
			}
		}
		return array(
			'storeName'  => substr( $name, 0, 120 ),
			'storeUrl'   => home_url( '/' ),
			'categories' => array_values( array_unique( $categories ) ),
		);
	}

	/**
	 * Send the listing (or withdraw it) after the merchant saves settings.
	 * Returns the new state; never throws into the settings screen.
	 *
	 * @param array $settings Saved settings.
	 * @param bool  $listed   Whether the merchant wants to be listed.
	 */
	public function sync( $settings, $listed ) {
		if ( '' === Options::api_key() ) {
			return $this->remember( array( 'status' => 'no_key' ) );
		}
		$payload           = self::payload( $settings );
		$payload['listed'] = (bool) $listed;

		try {
			$result  = $this->api->request( 'POST', '/directory/listing', $payload );
			$listing = isset( $result['listing'] ) && is_array( $result['listing'] ) ? $result['listing'] : array();
			$state   = array(
				'status'       => isset( $listing['status'] ) ? sanitize_key( (string) $listing['status'] ) : 'pending',
				'store_name'   => isset( $listing['storeName'] ) ? sanitize_text_field( (string) $listing['storeName'] ) : $payload['storeName'],
				'submitted_at' => isset( $listing['submittedAt'] ) ? sanitize_text_field( (string) $listing['submittedAt'] ) : gmdate( 'c' ),
				'review_note'  => isset( $listing['reviewNote'] ) ? sanitize_text_field( (string) $listing['reviewNote'] ) : '',
			);
			Audit::record( 'directory.' . ( $listed ? 'submitted' : 'withdrawn' ), array( 'status' => $state['status'] ) );
			return $this->remember( $state );
		} catch ( API_Exception $e ) {
			$this->logger->warning( 'Directory listing sync failed.', array( 'code' => $e->api_code() ) );
			return $this->remember(
				array(
					'status'      => 'error',
					'error_code'  => $e->api_code(),
					'review_note' => $e->getMessage(),
				)
			);
		}
	}

	/** Human-readable status line for the settings screen. */
	public static function status_text( $state ) {
		$status = isset( $state['status'] ) ? (string) $state['status'] : '';
		switch ( $status ) {
			case 'published':
				return __( 'Listed at goldstandardanalytics.com/vendors.', 'gold-standard-analytics-for-woocommerce' );
			case 'pending':
				return __( 'Requested. It appears on its own once your store is verified and your first public certificate is published.', 'gold-standard-analytics-for-woocommerce' );
			case 'suspended':
				return __( 'Paused. Your store failed a check or the plugin stopped checking in; it comes back on its own once the check passes.', 'gold-standard-analytics-for-woocommerce' );
			case 'rejected':
				return __( 'Not listed.', 'gold-standard-analytics-for-woocommerce' );
			case 'withdrawn':
				return __( 'Withdrawn. Your store is not listed.', 'gold-standard-analytics-for-woocommerce' );
			case 'no_key':
				return __( 'Save a Gold Standard API key first.', 'gold-standard-analytics-for-woocommerce' );
			case 'error':
				return __( 'Gold Standard could not record the listing. Saving again will retry.', 'gold-standard-analytics-for-woocommerce' );
			default:
				return '';
		}
	}

	private function remember( $state ) {
		$state['updated_at'] = gmdate( 'c' );
		update_option( self::OPTION_STATE, $state, false );
		return $state;
	}
}

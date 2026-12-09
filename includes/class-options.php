<?php
/**
 * Non-autoloaded plugin settings and durable integration indexes.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Options {
	const SETTINGS            = 'goldstan_settings';
	const API_KEY             = 'goldstan_api_key';
	const API_KEY_HINT        = 'goldstan_api_key_hint';
	const API_KEY_FINGERPRINT = 'goldstan_api_key_fingerprint';
	const WEBHOOK_SECRET      = 'goldstan_webhook_secret';
	const WEBHOOK_ENDPOINT_ID = 'goldstan_webhook_endpoint_id';
	const CONNECTED_AT        = 'goldstan_connected_at';
	const CATALOG_CACHE       = 'goldstan_catalog_cache';
	const MAPPING_INDEX       = 'goldstan_mapping_index';
	const PRODUCT_INDEX       = 'goldstan_product_index';
	const COA_INDEX           = 'goldstan_coa_index';
	const WEBHOOK_EVENT_INDEX = 'goldstan_webhook_event_index';
	const UNMATCHED_COAS      = 'goldstan_unmatched_coas';
	const UNMATCHED_LIMIT     = 200;

	/**
	 * Create every option with autoload disabled before its first update.
	 */
	public static function bootstrap() {
		$defaults = array(
			self::SETTINGS            => self::default_settings(),
			self::API_KEY             => '',
			self::API_KEY_HINT        => '',
			self::API_KEY_FINGERPRINT => '',
			self::WEBHOOK_SECRET      => '',
			self::WEBHOOK_ENDPOINT_ID => '',
			self::CONNECTED_AT        => '',
			self::CATALOG_CACHE       => array(),
			self::MAPPING_INDEX       => array(),
			self::PRODUCT_INDEX       => array(),
			self::COA_INDEX           => array(),
			self::WEBHOOK_EVENT_INDEX => array(),
			self::UNMATCHED_COAS      => array(),
		);

		foreach ( $defaults as $name => $value ) {
			if ( false === get_option( $name, false ) ) {
				add_option( $name, $value, '', false );
			}
		}
	}

	public static function default_settings() {
		return array(
			'enable_logging'           => false,
			'payment_method'           => 'mercury_invoice',
			'publish_raw_data'         => true,
			'show_coas'                => true,
			// The certificate's own page at the issuing laboratory (a citation
			// of the document shown). Links to Gold Standard's service pages are
			// promotional, so they are off until the merchant turns them on.
			'registry_links'           => true,
			'service_links'            => false,
			// Credit links are merchant-consented (WordPress.org guideline 10):
			// off until the merchant saves settings with them enabled, and no
			// feature depends on them.
			'attribution'              => false,
			'attribution_rel'          => '',
			'footer_badge'             => false,
			'verified_link'            => false,
			'directory_listed'         => false,
			'directory_name'           => '',
			'directory_categories'     => array(),
			// Storefront customization + automation.
			'auto_tag'                 => false,
			// Certificates from orders placed outside WordPress (for example on
			// goldstandardanalytics.com) attach only on an exact compound and
			// lot match with exactly one product; anything else waits for the
			// merchant in the "Certificates waiting for a product" list.
			'auto_attach_lot'          => true,
			'verified_tag_label'       => 'Lab Tested',
			'panel_heading'            => '',
			'panel_position'           => 'summary',
			// Ordering console + customer COA emails. The console sends nothing
			// until the merchant places an order, so it is visible by default.
			'ordering_console'         => true,
			'customer_email_store'     => false,
			'customer_email_gsa_optin' => false,
		);
	}

	public static function settings() {
		$value = get_option( self::SETTINGS, array() );
		$value = is_array( $value ) ? $value : array();
		// Lot matching arrived in 1.8.0. A store that saved its settings
		// before then never chose it, so it stays off until the merchant
		// turns it on; new installs start with it on.
		if ( $value && ! array_key_exists( 'auto_attach_lot', $value ) ) {
			$value['auto_attach_lot'] = false;
		}
		return wp_parse_args( $value, self::default_settings() );
	}

	/**
	 * Whether an opt-in feature flag is enabled in saved settings.
	 *
	 * @param string $flag Settings key.
	 * @return bool
	 */
	public static function feature_enabled( $flag ) {
		$settings = self::settings();
		return ! empty( $settings[ $flag ] );
	}

	/**
	 * Every on/off setting the settings screen renders, in one list.
	 *
	 * update_settings() rebuilds the whole array, so a checkbox the save
	 * handler forgets to read is silently switched off on the next save. Both
	 * sides read this list, and settings-keys.php asserts the form and this
	 * list still agree.
	 */
	const BOOLEAN_SETTINGS = array(
		'enable_logging',
		'show_coas',
		'registry_links',
		'service_links',
		'attribution',
		'footer_badge',
		'verified_link',
		'auto_tag',
		'auto_attach_lot',
		'ordering_console',
		'customer_email_store',
		'customer_email_gsa_optin',
		'directory_listed',
	);

	public static function update_settings( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$settings = array(
			'payment_method'       => 'mercury_invoice',
			'publish_raw_data'     => ! empty( $input['publish_raw_data'] ),
			'attribution_rel'      => isset( $input['attribution_rel'] ) && 'nofollow' === $input['attribution_rel'] ? 'nofollow' : '',
			'verified_tag_label'   => isset( $input['verified_tag_label'] ) && '' !== trim( (string) $input['verified_tag_label'] ) ? sanitize_text_field( (string) $input['verified_tag_label'] ) : 'Lab Tested',
			'panel_heading'        => isset( $input['panel_heading'] ) ? sanitize_text_field( (string) $input['panel_heading'] ) : '',
			'panel_position'       => isset( $input['panel_position'] ) && in_array( $input['panel_position'], array( 'summary', 'tab', 'none' ), true ) ? $input['panel_position'] : 'summary',
			'directory_name'       => isset( $input['directory_name'] ) ? substr( sanitize_text_field( (string) $input['directory_name'] ), 0, 120 ) : '',
			'directory_categories' => self::sanitize_directory_categories( isset( $input['directory_categories'] ) ? $input['directory_categories'] : array() ),
		);
		foreach ( self::BOOLEAN_SETTINGS as $flag ) {
			$settings[ $flag ] = ! empty( $input[ $flag ] );
		}
		update_option( self::SETTINGS, $settings );
		return $settings;
	}

	/** Category ids a store lists itself under; anything unknown is dropped. */
	public static function sanitize_directory_categories( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$allowed = array_keys( Directory::categories() );
		$clean   = array();
		foreach ( $value as $category ) {
			$category = sanitize_key( (string) $category );
			if ( in_array( $category, $allowed, true ) && ! in_array( $category, $clean, true ) ) {
				$clean[] = $category;
			}
		}
		return $clean;
	}

	public static function api_key() {
		$constant = self::constant_api_key();
		if ( null !== $constant ) {
			return $constant;
		}
		return trim( (string) get_option( self::API_KEY, '' ) );
	}

	/**
	 * The key set in wp-config.php, or null: GOLDSTAN_API_KEY, or the name
	 * versions before 2.1.0 read, GSA_WC_API_KEY (read here, never defined).
	 *
	 * @return string|null
	 */
	public static function constant_api_key() {
		foreach ( array( 'GOLDSTAN_API_KEY', 'GSA_WC_API_KEY' ) as $name ) {
			if ( defined( $name ) && is_string( constant( $name ) ) ) {
				return trim( (string) constant( $name ) );
			}
		}
		return null;
	}

	/**
	 * Store the bearer key in a dedicated non-autoloaded option. It is never
	 * rendered back to an administrator; only the separately stored mask is.
	 */
	public static function set_api_key( $key ) {
		$key = trim( (string) $key );
		if ( '' !== $key && 0 !== strpos( $key, 'gsa_live_' ) ) {
			return new \WP_Error( 'goldstan_invalid_api_key', __( 'The API key must begin with gsa_live_.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		$previous = trim( (string) get_option( self::API_KEY, '' ) );
		if ( ! hash_equals( $previous, $key ) ) {
			self::clear_connection();
		}
		update_option( self::API_KEY, $key );
		update_option( self::API_KEY_HINT, self::mask_secret( $key ) );
		return true;
	}

	public static function api_key_hint() {
		if ( null !== self::constant_api_key() ) {
			return self::mask_secret( self::api_key() ) . ' (' . __( 'configured in wp-config.php', 'gold-standard-analytics-for-woocommerce' ) . ')';
		}
		return (string) get_option( self::API_KEY_HINT, '' );
	}

	public static function webhook_secret() {
		if ( ! self::connection_matches_api_key() ) {
			return '';
		}
		return trim( (string) get_option( self::WEBHOOK_SECRET, '' ) );
	}

	public static function set_connection( $endpoint_id, $secret ) {
		update_option( self::WEBHOOK_ENDPOINT_ID, sanitize_text_field( (string) $endpoint_id ) );
		update_option( self::WEBHOOK_SECRET, trim( (string) $secret ) );
		update_option( self::API_KEY_FINGERPRINT, self::fingerprint_api_key( self::api_key() ) );
		update_option( self::CONNECTED_AT, gmdate( 'c' ) );
	}

	public static function clear_connection() {
		update_option( self::WEBHOOK_ENDPOINT_ID, '' );
		update_option( self::WEBHOOK_SECRET, '' );
		update_option( self::API_KEY_FINGERPRINT, '' );
		update_option( self::CONNECTED_AT, '' );
	}

	/**
	 * Remove a connection created with a different effective API key.
	 *
	 * This includes keys supplied through GOLDSTAN_API_KEY, which may change
	 * between requests without passing through set_api_key(). Historical order,
	 * product, and COA mappings are intentionally preserved.
	 */
	public static function clear_stale_connection() {
		$has_connection_state = '' !== trim( (string) get_option( self::WEBHOOK_ENDPOINT_ID, '' ) )
			|| '' !== trim( (string) get_option( self::WEBHOOK_SECRET, '' ) )
			|| '' !== trim( (string) get_option( self::CONNECTED_AT, '' ) )
			|| '' !== trim( (string) get_option( self::API_KEY_FINGERPRINT, '' ) );
		if ( $has_connection_state && ! self::connection_matches_api_key() ) {
			self::clear_connection();
			return true;
		}
		return false;
	}

	public static function is_connected() {
		return self::connection_matches_api_key()
			&& '' !== trim( (string) get_option( self::WEBHOOK_ENDPOINT_ID, '' ) )
			&& '' !== trim( (string) get_option( self::WEBHOOK_SECRET, '' ) )
			&& '' !== trim( (string) get_option( self::CONNECTED_AT, '' ) );
	}

	private static function connection_matches_api_key() {
		$key         = self::api_key();
		$fingerprint = trim( (string) get_option( self::API_KEY_FINGERPRINT, '' ) );
		if ( '' === $key || '' === $fingerprint ) {
			return false;
		}
		return hash_equals( self::fingerprint_api_key( $key ), $fingerprint );
	}

	private static function fingerprint_api_key( $key ) {
		$key = trim( (string) $key );
		return '' === $key ? '' : hash( 'sha256', $key );
	}

	public static function mask_secret( $secret ) {
		$secret = (string) $secret;
		$length = strlen( $secret );
		if ( 0 === $length ) {
			return '';
		}
		// Reveal only the last 4 characters, and only when at least 4 remain
		// hidden. The previous "first 9 + last 4" form exposed nearly all of a
		// short key (a 12–13 char key was shown almost in full).
		if ( $length <= 8 ) {
			return str_repeat( '*', $length );
		}
		return str_repeat( '*', $length - 4 ) . substr( $secret, -4 );
	}

	public static function catalog_cache() {
		$value = get_option( self::CATALOG_CACHE, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function set_catalog_cache( $cache ) {
		update_option( self::CATALOG_CACHE, is_array( $cache ) ? $cache : array() );
	}

	public static function mappings() {
		$value = get_option( self::MAPPING_INDEX, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function upsert_mapping( $client_reference, $mapping ) {
		$client_reference = sanitize_text_field( (string) $client_reference );
		if ( '' === $client_reference || ! is_array( $mapping ) ) {
			return;
		}
		$index                      = self::mappings();
		$previous                   = isset( $index[ $client_reference ] ) && is_array( $index[ $client_reference ] ) ? $index[ $client_reference ] : array();
		$index[ $client_reference ] = array_merge(
			$previous,
			$mapping,
			array(
				'client_reference' => $client_reference,
				'updated_at'       => gmdate( 'c' ),
			)
		);
		update_option( self::MAPPING_INDEX, $index );
	}

	/**
	 * The stored mapping for a GSA order. One console order can carry several
	 * products, one compound each; pass the published compound to pick the
	 * line it belongs to. Without a compound match the first line is returned,
	 * and the COA checks then hold a mismatch for review.
	 *
	 * @param string $remote_order_id GSA order id.
	 * @param string $compound        Optional published compound.
	 * @return array|null
	 */
	public static function mapping_by_remote_order( $remote_order_id, $compound = '' ) {
		$remote_order_id = (string) $remote_order_id;
		$compound        = (string) $compound;
		$first           = null;
		foreach ( self::mappings() as $mapping ) {
			if ( ! is_array( $mapping ) || ! isset( $mapping['gsa_order_id'] ) || ! hash_equals( (string) $mapping['gsa_order_id'], $remote_order_id ) ) {
				continue;
			}
			if ( '' === $compound ) {
				return $mapping;
			}
			if ( isset( $mapping['expected_compound'] ) && hash_equals( (string) $mapping['expected_compound'], $compound ) ) {
				return $mapping;
			}
			if ( null === $first ) {
				$first = $mapping;
			}
		}
		return $first;
	}

	/**
	 * All mappings for one GSA order (a console order has one per product).
	 *
	 * @param string $remote_order_id GSA order id.
	 * @return array[]
	 */
	public static function mappings_for_remote_order( $remote_order_id ) {
		$remote_order_id = (string) $remote_order_id;
		$matches         = array();
		foreach ( self::mappings() as $mapping ) {
			if ( is_array( $mapping ) && isset( $mapping['gsa_order_id'] ) && hash_equals( (string) $mapping['gsa_order_id'], $remote_order_id ) ) {
				$matches[] = $mapping;
			}
		}
		return $matches;
	}

	public static function mappings_for_order( $order_id ) {
		$matches = array();
		foreach ( self::mappings() as $mapping ) {
			if ( is_array( $mapping ) && (int) ( isset( $mapping['wc_order_id'] ) ? $mapping['wc_order_id'] : 0 ) === (int) $order_id ) {
				$matches[] = $mapping;
			}
		}
		return $matches;
	}

	public static function add_product_id( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id ) {
			return;
		}
		$index                = get_option( self::PRODUCT_INDEX, array() );
		$index                = is_array( $index ) ? $index : array();
		$index[ $product_id ] = $product_id;
		update_option( self::PRODUCT_INDEX, $index );
	}

	public static function product_ids() {
		$value = get_option( self::PRODUCT_INDEX, array() );
		return array_map( 'absint', is_array( $value ) ? array_values( $value ) : array() );
	}

	public static function upsert_coa_index( $coa_id, $record ) {
		$coa_id = sanitize_text_field( (string) $coa_id );
		if ( '' === $coa_id || ! is_array( $record ) ) {
			return;
		}
		$index            = get_option( self::COA_INDEX, array() );
		$index            = is_array( $index ) ? $index : array();
		$index[ $coa_id ] = $record;
		update_option( self::COA_INDEX, $index );
	}

	public static function coa_index() {
		$value = get_option( self::COA_INDEX, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Published certificates GSA sent that no product claimed yet, keyed by
	 * COA id. Entries marked dismissed stay so polling does not re-add them.
	 *
	 * @return array
	 */
	public static function unmatched_coas() {
		$value = get_option( self::UNMATCHED_COAS, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function upsert_unmatched_coa( $coa_id, $record ) {
		$coa_id = sanitize_text_field( (string) $coa_id );
		if ( '' === $coa_id || ! is_array( $record ) ) {
			return;
		}
		$index            = self::unmatched_coas();
		$previous         = isset( $index[ $coa_id ] ) && is_array( $index[ $coa_id ] ) ? $index[ $coa_id ] : array();
		$index[ $coa_id ] = array_merge( $previous, $record, array( 'coa_id' => $coa_id ) );
		if ( count( $index ) > self::UNMATCHED_LIMIT ) {
			$index = array_slice( $index, -self::UNMATCHED_LIMIT, null, true );
		}
		update_option( self::UNMATCHED_COAS, $index, false );
	}

	public static function remove_unmatched_coa( $coa_id ) {
		$index = self::unmatched_coas();
		if ( isset( $index[ (string) $coa_id ] ) ) {
			unset( $index[ (string) $coa_id ] );
			update_option( self::UNMATCHED_COAS, $index, false );
		}
	}
}

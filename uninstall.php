<?php
/**
 * Remove plugin-created local data.
 *
 * The one remote call: a store connected to the Gold Standard directory tells
 * Gold Standard it was uninstalled (best effort, 3-second timeout), so its
 * listing is paused at once. It carries the event, the store address and the
 * plugin and platform versions. Nothing else is contacted or deleted remotely.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;


// Connected-store notice, sent before the key and state are deleted.
$goldstan_key = '';
foreach ( array( 'GOLDSTAN_API_KEY', 'GSA_WC_API_KEY' ) as $goldstan_constant ) {
	if ( '' === $goldstan_key && defined( $goldstan_constant ) && is_string( constant( $goldstan_constant ) ) ) {
		$goldstan_key = trim( (string) constant( $goldstan_constant ) );
	}
}
if ( '' === $goldstan_key ) {
	$goldstan_key = trim( (string) get_option( 'goldstan_api_key', get_option( 'gsa_wc_api_key', '' ) ) );
}
$goldstan_settings  = get_option( 'goldstan_settings', array() );
$goldstan_int_state = get_option( 'goldstan_integration_state', array() );
$goldstan_connected = ( is_array( $goldstan_settings ) && ! empty( $goldstan_settings['directory_listed'] ) )
	|| ( is_array( $goldstan_int_state ) && ! empty( $goldstan_int_state['integration']['siteId'] ) );
if ( '' !== $goldstan_key && $goldstan_connected && function_exists( 'wp_remote_post' ) ) {
	$goldstan_headers  = get_file_data( __DIR__ . '/gold-standard-analytics-for-woocommerce.php', array( 'Version' => 'Version' ) );
	$goldstan_version  = isset( $goldstan_headers['Version'] ) ? (string) $goldstan_headers['Version'] : '';
	$goldstan_platform = 'WordPress ' . get_bloginfo( 'version' ) . ( defined( 'WC_VERSION' ) ? '; WooCommerce ' . WC_VERSION : '' ) . '; PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	wp_remote_post(
		'https://www.goldstandardanalytics.com/api/v1/agent/integrations/heartbeat',
		array(
			'timeout'     => 3,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $goldstan_key,
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'User-Agent'    => 'GoldStandardAnalytics-WooCommerce/' . $goldstan_version,
			),
			'body'        => wp_json_encode(
				array(
					'event'           => 'uninstalled',
					'siteUrl'         => home_url( '/' ),
					'platform'        => 'woocommerce',
					'pluginVersion'   => $goldstan_version,
					'platformVersion' => $goldstan_platform,
					'sentAt'          => gmdate( 'Y-m-d\TH:i:s\Z' ),
				)
			),
		)
	);
}

$goldstan_cron_hooks = array(
	'goldstan_sync_catalog',
	'goldstan_sync_statuses',
	'goldstan_cleanup_webhooks',
	'goldstan_process_webhook_queue',
	'goldstan_process_webhook_event',
	'goldstan_product_sync_tick',
	'goldstan_integration_heartbeat',
	'goldstan_integration_event',
	'goldstan_send_coa_email',
);
foreach ( $goldstan_cron_hooks as $goldstan_hook ) {
	// Removes every event for the hook, including queued webhook events that
	// carry an argument (wp_clear_scheduled_hook() matches arguments).
	wp_unschedule_hook( $goldstan_hook );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'goldstan_send_coa_email', array(), 'gold-standard-analytics' );
}

$goldstan_coa_index = get_option( 'goldstan_coa_index', array() );
foreach ( is_array( $goldstan_coa_index ) ? $goldstan_coa_index : array() as $goldstan_coa ) {
	$goldstan_attachment_id = is_array( $goldstan_coa ) && isset( $goldstan_coa['attachment_id'] ) ? absint( $goldstan_coa['attachment_id'] ) : 0;
	if ( $goldstan_attachment_id && 'yes' === get_post_meta( $goldstan_attachment_id, '_goldstan_managed', true ) ) {
		wp_delete_attachment( $goldstan_attachment_id, true );
	}
}

$goldstan_product_meta = array(
	'_goldstan_testing_enabled',
	'_goldstan_category_id',
	'_goldstan_compound_name',
	'_goldstan_lot_number',
	'_goldstan_test_ids',
	'_goldstan_turnaround',
	'_goldstan_conformity_samples',
	'_goldstan_publish_raw_data',
	'_goldstan_coas',
);
$goldstan_product_ids  = get_option( 'goldstan_product_index', array() );
foreach ( is_array( $goldstan_product_ids ) ? $goldstan_product_ids : array() as $goldstan_product_id ) {
	foreach ( $goldstan_product_meta as $goldstan_meta_key ) {
		delete_post_meta( absint( $goldstan_product_id ), $goldstan_meta_key );
	}
}

$goldstan_item_meta = array(
	'_goldstan_client_reference',
	'_goldstan_quote_id',
	'_goldstan_quote_expires_at',
	'_goldstan_order_id',
	'_goldstan_order_number',
	'_goldstan_status',
	'_goldstan_last_synced_at',
	'_goldstan_coa_manual_review',
);
$goldstan_mappings  = get_option( 'goldstan_mapping_index', array() );
$goldstan_order_ids = array();
if ( function_exists( 'wc_get_order' ) ) {
	foreach ( is_array( $goldstan_mappings ) ? $goldstan_mappings : array() as $goldstan_mapping ) {
		if ( ! is_array( $goldstan_mapping ) || empty( $goldstan_mapping['wc_order_id'] ) ) {
			continue;
		}
		$goldstan_order_id                        = absint( $goldstan_mapping['wc_order_id'] );
		$goldstan_order_ids[ $goldstan_order_id ] = $goldstan_order_id;
		$goldstan_order                           = wc_get_order( $goldstan_order_id );
		$goldstan_item                            = $goldstan_order && ! empty( $goldstan_mapping['wc_item_id'] ) ? $goldstan_order->get_item( absint( $goldstan_mapping['wc_item_id'] ) ) : null;
		if ( $goldstan_item ) {
			foreach ( $goldstan_item_meta as $goldstan_meta_key ) {
				$goldstan_item->delete_meta_data( $goldstan_meta_key );
			}
			$goldstan_item->save();
		}
	}
	foreach ( $goldstan_order_ids as $goldstan_order_id ) {
		$goldstan_order = wc_get_order( $goldstan_order_id );
		if ( $goldstan_order ) {
			$goldstan_order->delete_meta_data( '_goldstan_has_testing_orders' );
			$goldstan_order->save();
		}
	}
}

$goldstan_event_index = get_option( 'goldstan_webhook_event_index', array() );
foreach ( is_array( $goldstan_event_index ) ? array_keys( $goldstan_event_index ) : array() as $goldstan_event_option ) {
	if ( preg_match( '/^goldstan_event_[a-f0-9]{40}$/', (string) $goldstan_event_option ) ) {
		delete_option( $goldstan_event_option );
		delete_option( $goldstan_event_option . '_lock' );
	}
}

$goldstan_options = array(
	'goldstan_settings',
	'goldstan_api_key',
	'goldstan_api_key_hint',
	'goldstan_api_key_fingerprint',
	'goldstan_webhook_secret',
	'goldstan_webhook_endpoint_id',
	'goldstan_connected_at',
	'goldstan_catalog_cache',
	'goldstan_mapping_index',
	'goldstan_product_index',
	'goldstan_coa_index',
	'goldstan_webhook_event_index',
	'goldstan_audit_log',
	'goldstan_console_orders',
	'goldstan_unmatched_coas',
	'goldstan_directory_state',
	'goldstan_product_sync_key',
	'goldstan_product_sync_enabled',
	'goldstan_product_sync_state',
	'goldstan_product_sync_status',
	'goldstan_product_sync_dirty',
	'goldstan_product_sync_lock',
	'goldstan_integration_state',
	'goldstan_heartbeat_secret',
	'goldstan_integration_pending',
	'goldstan_integration_version',
	'goldstan_experience',
	'goldstan_remote_notice',
	'goldstan_flush_rewrite',
	'goldstan_results_page_id',
	'goldstan_migrated',
	'goldstan_legacy_aliases',
	'woocommerce_goldstan_customer_coa_settings',
);
foreach ( $goldstan_options as $goldstan_option ) {
	delete_option( $goldstan_option );
}

// Short-lived per-user and per-key transients (notices, quotes, drafts,
// account status) expire on their own within 30 minutes; the global console
// notice from 1.7.x is removed here.
delete_transient( 'goldstan_console_notice' );
delete_transient( 'goldstan_update_info' );
delete_transient( 'goldstan_coa_feed' );

// Certificates remembered on order lines and the certificate-email markers.
// Results posts and the Lab results page are the merchant's own content and
// stay.
global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of this plugin's own meta keys on uninstall.
$wpdb->delete( $wpdb->prefix . 'woocommerce_order_itemmeta', array( 'meta_key' => '_goldstan_coas' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall only: this plugin's own meta key.
foreach ( array( '_goldstan_coa_email_sent', '_goldstan_coa_email_pending' ) as $goldstan_meta_key ) {
	$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $goldstan_meta_key ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall only: this plugin's own meta key.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_orders_meta' ) ) ) {
		$wpdb->delete( $wpdb->prefix . 'wc_orders_meta', array( 'meta_key' => $goldstan_meta_key ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Uninstall only: this plugin's own meta key.
	}
}

// Data a version before 2.1.0 stored under its old names, if the plugin was
// removed before it ever loaded after the update (2.1.0 moves it on first load).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s", $wpdb->esc_like( 'gsa_wc_' ) . '%', 'woocommerce_gsa_customer_coa_settings' ) );
foreach ( array( 'gsa_wc_sync_catalog', 'gsa_wc_sync_statuses', 'gsa_wc_cleanup_webhooks', 'gsa_wc_process_webhook_queue', 'gsa_wc_process_webhook_event', 'gsa_wc_product_sync_tick', 'gsa_wc_integration_heartbeat', 'gsa_wc_integration_event', 'gsa_wc_send_coa_email' ) as $goldstan_hook ) {
	wp_unschedule_hook( $goldstan_hook );
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching


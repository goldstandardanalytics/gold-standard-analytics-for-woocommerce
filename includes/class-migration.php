<?php
/**
 * One-time move of data stored by versions before 2.1.0.
 *
 * Until 2.0.x every option, transient, meta key and scheduled hook carried a
 * gsa_wc_ / _gsa_ prefix. 2.1.0 uses goldstan_ / _goldstan_ throughout. On the
 * first load after an update (and on activation) this copies each stored
 * value to its new name, renames this plugin's own meta keys, moves queued
 * certificate emails and clears the old scheduled hooks, so a store that
 * updates keeps its settings, connection, certificates and order history.
 * A fresh install has nothing to move and only records that it is done.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Migration {

	/** Set once the move has run (or was not needed); holds the version that ran it. */
	const DONE_OPTION = 'goldstan_migrated';

	/** Set when older data was moved: keeps the old shortcode names working. */
	const LEGACY_OPTION = 'goldstan_legacy_aliases';

	const LEGACY_OPTION_PREFIX = 'gsa_wc_';
	const NEW_OPTION_PREFIX    = 'goldstan_';

	/** WooCommerce stores the certificates email's settings under its email id. */
	const LEGACY_EMAIL_OPTION = 'woocommerce_gsa_customer_coa_settings';
	const NEW_EMAIL_OPTION    = 'woocommerce_goldstan_customer_coa_settings';

	/** Meta keys this plugin wrote before 2.1.0, without their _gsa_ prefix. */
	const META_KEYS = array(
		'accession_number',
		'category_id',
		'client_reference',
		'coa_email_consent',
		'coa_email_dispatched',
		'coa_email_pending',
		'coa_email_sent',
		'coa_id',
		'coa_manual_review',
		'coa_status',
		'coas',
		'compound_name',
		'conformity_samples',
		'has_testing_orders',
		'last_synced_at',
		'lot_number',
		'managed',
		'order_id',
		'order_number',
		'publish_raw_data',
		'quote_expires_at',
		'quote_id',
		'results_accession',
		'status',
		'test_ids',
		'testing_enabled',
		'turnaround',
	);

	/** Scheduled hooks used before 2.1.0. */
	const LEGACY_HOOKS = array(
		'gsa_wc_sync_catalog',
		'gsa_wc_sync_statuses',
		'gsa_wc_cleanup_webhooks',
		'gsa_wc_process_webhook_queue',
		'gsa_wc_process_webhook_event',
		'gsa_wc_product_sync_tick',
		'gsa_wc_integration_heartbeat',
		'gsa_wc_integration_event',
		'gsa_wc_send_coa_email',
	);

	/**
	 * Run the move once. Cheap after the first run: one autoloaded option read.
	 */
	public static function maybe_run() {
		if ( get_option( self::DONE_OPTION ) ) {
			return;
		}
		self::run();
	}

	/**
	 * Whether this store was moved from a version before 2.1.0.
	 *
	 * @return bool
	 */
	public static function is_legacy_store() {
		return (bool) get_option( self::LEGACY_OPTION );
	}

	/**
	 * Move every stored value to its 2.1.0 name.
	 */
	public static function run() {
		global $wpdb;

		// One-time read of this plugin's own old option names (no API lists
		// options by prefix).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade read of this plugin's own options.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s",
				$wpdb->esc_like( self::LEGACY_OPTION_PREFIX ) . '%',
				self::LEGACY_EMAIL_OPTION
			)
		);
		$names = is_array( $names ) ? $names : array();

		if ( ! $names ) {
			update_option( self::DONE_OPTION, self::version(), true );
			return;
		}

		$autoloaded = self::autoloaded_names();
		foreach ( $names as $old ) {
			$old = (string) $old;
			$new = self::LEGACY_EMAIL_OPTION === $old ? self::NEW_EMAIL_OPTION : self::NEW_OPTION_PREFIX . substr( $old, strlen( self::LEGACY_OPTION_PREFIX ) );
			if ( false === get_option( $new, false ) ) {
				add_option( $new, get_option( $old ), '', isset( $autoloaded[ $old ] ) );
			}
			delete_option( $old );
		}

		self::keep_agreed_link();
		self::rename_event_index();
		self::rename_meta();
		self::delete_legacy_transients();
		foreach ( self::LEGACY_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}

		update_option( self::LEGACY_OPTION, 1, true );
		update_option( Receipts::FLUSH_FLAG, 1, false );
		update_option( self::DONE_OPTION, self::version(), true );
		self::$moved = count( $names );

		// Scheduling reads translated schedule names and Action Scheduler is
		// ready only from init: finish there (activation already runs after it).
		if ( did_action( 'init' ) ) {
			self::finish();
		} else {
			add_action( 'init', array( __CLASS__, 'finish' ), 20 );
		}
	}

	/** Options moved by run() in this request, for the activity log. */
	private static $moved = 0;

	/**
	 * Reschedule the plugin's tasks under their new names and move queued
	 * certificate emails. Runs once, right after run().
	 */
	public static function finish() {
		self::move_scheduled_emails();
		Cron::activate();
		Integration::ensure_scheduled();
		Audit::record( 'plugin.migrated', array( 'options' => self::$moved ) );
	}

	/** Old option names that were autoloaded, as a set. */
	private static function autoloaded_names() {
		global $wpdb;
		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$set    = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade read of this plugin's own options.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, autoload FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s",
				$wpdb->esc_like( self::LEGACY_OPTION_PREFIX ) . '%',
				self::LEGACY_EMAIL_OPTION
			)
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( (string) $row->autoload, $values, true ) ) {
				$set[ (string) $row->option_name ] = true;
			}
		}
		return $set;
	}

	/**
	 * Before 2.1.0, ticking the directory listing also showed the "Verified by
	 * Gold Standard Analytics" link, and the screen said so. A store that
	 * ticked it keeps the link it agreed to; it is now its own setting and
	 * can be unticked separately.
	 */
	private static function keep_agreed_link() {
		$settings = get_option( Options::SETTINGS, array() );
		if ( is_array( $settings ) && ! empty( $settings['directory_listed'] ) && ! array_key_exists( 'verified_link', $settings ) ) {
			$settings['verified_link'] = true;
			update_option( Options::SETTINGS, $settings );
		}
	}

	/**
	 * Queued webhook events are options named in an index; the index keys
	 * carry the option names, so they move with them.
	 */
	private static function rename_event_index() {
		$index = get_option( Options::WEBHOOK_EVENT_INDEX, array() );
		if ( ! is_array( $index ) || ! $index ) {
			return;
		}
		$moved = array();
		foreach ( $index as $name => $received_at ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, self::LEGACY_OPTION_PREFIX ) ) {
				$name = self::NEW_OPTION_PREFIX . substr( $name, strlen( self::LEGACY_OPTION_PREFIX ) );
			}
			$moved[ $name ] = $received_at;
		}
		update_option( Options::WEBHOOK_EVENT_INDEX, $moved );
	}

	/**
	 * Rename this plugin's meta keys on products, attachments, posts, orders
	 * (both order storages) and order lines.
	 */
	private static function rename_meta() {
		global $wpdb;
		$tables = array(
			$wpdb->postmeta,
			$wpdb->prefix . 'woocommerce_order_itemmeta',
			$wpdb->prefix . 'wc_orders_meta',
		);
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade check for an optional WooCommerce table.
			if ( $table !== $wpdb->postmeta && ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
				continue;
			}
			foreach ( self::META_KEYS as $key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time rename of this plugin's own meta key; no API renames meta keys in bulk.
				$wpdb->update( $table, array( 'meta_key' => '_goldstan_' . $key ), array( 'meta_key' => '_gsa_' . $key ) );
			}
		}
		// Meta and order caches still hold the old keys.
		wp_cache_flush();
	}

	/** Old short-lived transients are rebuilt on demand under their new names. */
	private static function delete_legacy_transients() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of this plugin's own expired-by-rename transients.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::LEGACY_OPTION_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::LEGACY_OPTION_PREFIX ) . '%'
			)
		);
	}

	/** Certificates emails queued in Action Scheduler keep their send time. */
	private static function move_scheduled_emails() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => 'gsa_wc_send_coa_email',
				'status'   => 'pending',
				'per_page' => 500,
			)
		);
		foreach ( is_array( $actions ) ? $actions : array() as $action ) {
			if ( ! is_object( $action ) || ! method_exists( $action, 'get_args' ) ) {
				continue;
			}
			$args     = (array) $action->get_args();
			$schedule = method_exists( $action, 'get_schedule' ) ? $action->get_schedule() : null;
			$date     = $schedule && method_exists( $schedule, 'get_date' ) ? $schedule->get_date() : null;
			$when     = $date ? $date->getTimestamp() : time() + MINUTE_IN_SECONDS;
			as_schedule_single_action( max( time() + MINUTE_IN_SECONDS, (int) $when ), COA_Emails::SEND_HOOK, $args, 'gold-standard-analytics' );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'gsa_wc_send_coa_email' );
		}
	}

	private static function version() {
		return defined( 'GOLDSTAN_VERSION' ) ? GOLDSTAN_VERSION : '';
	}
}

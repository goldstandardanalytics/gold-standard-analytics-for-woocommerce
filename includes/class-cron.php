<?php
/**
 * WP-Cron fallbacks for catalog, order status, missed certificates, and
 * dedupe maintenance.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Cron {
	const CATALOG_HOOK = 'goldstan_sync_catalog';
	const STATUS_HOOK  = 'goldstan_sync_statuses';
	const CLEANUP_HOOK = 'goldstan_cleanup_webhooks';
	const QUEUE_HOOK   = 'goldstan_process_webhook_queue';
	const SIX_HOURS    = 'goldstan_six_hours';
	const FIVE_MINUTES = 'goldstan_five_minutes';

	private $catalog;
	private $orders;
	private $webhooks;
	private $logger;
	private $coa;

	public function __construct( Catalog $catalog, Orders $orders, Webhooks $webhooks, Logger $logger, ?COA $coa = null ) {
		$this->catalog  = $catalog;
		$this->orders   = $orders;
		$this->webhooks = $webhooks;
		$this->logger   = $logger;
		$this->coa      = $coa;
	}

	public function register_hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( self::CATALOG_HOOK, array( $this, 'sync_catalog' ) );
		add_action( self::STATUS_HOOK, array( $this, 'sync_statuses' ) );
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup_webhooks' ) );
		add_action( self::QUEUE_HOOK, array( $this, 'process_webhooks' ) );
		// Activation hooks do not run when a plugin is updated in place, so an
		// update that adds or restores a schedule would otherwise never apply.
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Schedule any missing recurring event. Cheap: reads the cron array only.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::CATALOG_HOOK ) || ! wp_next_scheduled( self::STATUS_HOOK ) || ! wp_next_scheduled( self::CLEANUP_HOOK ) || ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			self::activate();
		}
	}

	public static function add_schedule( $schedules ) {
		$schedules[ self::SIX_HOURS ]    = array(
			'interval' => 6 * HOUR_IN_SECONDS,
			'display'  => __( 'Every six hours (GSA)', 'gold-standard-analytics-for-woocommerce' ),
		);
		$schedules[ self::FIVE_MINUTES ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (GSA)', 'gold-standard-analytics-for-woocommerce' ),
		);
		return $schedules;
	}

	public static function activate() {
		$had_filter = has_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		if ( ! wp_next_scheduled( self::CATALOG_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SIX_HOURS, self::CATALOG_HOOK );
		}
		if ( ! wp_next_scheduled( self::STATUS_HOOK ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::STATUS_HOOK );
		}
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
		if ( ! wp_next_scheduled( self::QUEUE_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::FIVE_MINUTES, self::QUEUE_HOOK );
		}
		if ( ! $had_filter ) {
			remove_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CATALOG_HOOK );
		wp_clear_scheduled_hook( self::STATUS_HOOK );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_clear_scheduled_hook( self::QUEUE_HOOK );
	}

	public function sync_catalog() {
		if ( ! Options::is_connected() ) {
			return;
		}
		try {
			$this->catalog->sync();
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Scheduled catalog sync failed.', array( 'code' => $error->getCode() ) );
		}
	}

	/**
	 * Hourly: order statuses, payment links and tracking for open orders,
	 * then the newest published certificates in case a webhook was missed.
	 */
	public function sync_statuses() {
		if ( ! Options::is_connected() ) {
			return;
		}
		try {
			Ordering::backfill_mappings();
			$this->orders->sync_all( 25 );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Scheduled order status sync failed.', array( 'code' => $error->getCode() ) );
		}
		if ( $this->coa ) {
			try {
				$this->coa->poll_recent( 50, 5 );
			} catch ( \Throwable $error ) {
				$this->logger->error( 'Scheduled certificate poll failed.', array( 'code' => $error->getCode() ) );
			}
		}
	}

	public function cleanup_webhooks() {
		try {
			$this->webhooks->cleanup_dedupe();
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Scheduled webhook cleanup failed.', array( 'code' => $error->getCode() ) );
		}
	}

	public function process_webhooks() {
		try {
			$this->webhooks->process_pending( 5 );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Scheduled webhook queue processing failed.', array( 'code' => $error->getCode() ) );
		}
	}
}

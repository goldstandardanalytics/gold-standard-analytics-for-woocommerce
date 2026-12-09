<?php
/**
 * Plugin service composition and lifecycle.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static $instance;
	private $booted = false;

	private function __construct() {}

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		// Before anything reads an option: move data from versions before 2.1.0.
		Migration::maybe_run();
		Options::bootstrap();
		// Updates keep working while WooCommerce is inactive (direct download only).
		if ( class_exists( __NAMESPACE__ . '\\Updater' ) ) {
			( new Updater() )->register_hooks();
		}

		if ( ! class_exists( '\\WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_required_notice' ) );
			return;
		}

		$logger      = new Logger();
		$api         = new API_Client( $logger );
		$catalog     = new Catalog( $api, $logger );
		$products    = new Product( $catalog );
		$orders      = new Orders( $api, $products, $logger );
		$coa         = new COA( $api, $orders, $logger );
		$library     = new Library();
		$features    = new Features( $logger );
		$ordering    = new Ordering( $api, $catalog, $logger, $products, $orders, $coa );
		$emails      = new Customer_Email( $api, $logger );
		$directory   = new Directory( $api, $logger );
		$integration = new Integration( $api, $logger );
		$webhooks    = new Webhooks( $api, $orders, $coa, $logger );
		$cron        = new Cron( $catalog, $orders, $webhooks, $logger, $coa );
		$admin_tabs  = new Admin_Tabs( $integration );
		$admin       = new Admin( $api, $catalog, $orders, $webhooks, $logger, $directory, $coa, $integration, $admin_tabs );

		$products->register_hooks();
		( new Storefront_Sync( $products, $catalog ) )->register_hooks();
		$orders->register_hooks();
		$coa->register_hooks();
		$library->register_hooks();
		$features->register_hooks();
		$ordering->register_hooks();
		$emails->register_hooks();
		$webhooks->register_hooks();
		$cron->register_hooks();
		$integration->register_hooks();
		( new Storefront() )->register_hooks();
		( new Receipts() )->register_hooks();
		( new COA_Emails( $logger ) )->register_hooks();
		( new Growth() )->register_hooks();
		( new Store_API( $catalog, $orders, $coa, $integration, $logger ) )->register_hooks();
		( new Connectors() )->register_hooks();
		if ( is_admin() ) {
			$admin->register_hooks();
			$admin_tabs->register_hooks();
		}
		if ( Migration::is_legacy_store() ) {
			self::register_legacy_shortcodes();
		}
	}

	/**
	 * Shortcode names used before 2.1.0, kept for stores that placed them on
	 * pages before the update (never registered on a new install). Each one
	 * renders exactly what its goldstan_ shortcode renders.
	 */
	const LEGACY_SHORTCODES = array(
		'gsa_coa_panel'   => 'goldstan_coa_panel',
		'gsa_coa_library' => 'goldstan_coa_library',
		'gsa_coa_badge'   => 'goldstan_coa_badge',
		'gsa_trust_badge' => 'goldstan_trust_badge',
		'gsa_order_coas'  => 'goldstan_order_coas',
		'gsa_coa_links'   => 'goldstan_coa_links',
	);

	public static function register_legacy_shortcodes() {
		foreach ( self::LEGACY_SHORTCODES as $legacy => $current ) {
			if ( ! shortcode_exists( $legacy ) ) {
				add_shortcode( $legacy, array( __CLASS__, 'render_legacy_shortcode' ) );
			}
		}
	}

	/**
	 * @param array|string $atts    Shortcode attributes.
	 * @param string|null  $content Enclosed content.
	 * @param string       $tag     The old shortcode name.
	 * @return string
	 */
	public static function render_legacy_shortcode( $atts, $content = null, $tag = '' ) {
		global $shortcode_tags;
		$current = isset( self::LEGACY_SHORTCODES[ $tag ] ) ? self::LEGACY_SHORTCODES[ $tag ] : '';
		if ( '' === $current || ! isset( $shortcode_tags[ $current ] ) || ! is_callable( $shortcode_tags[ $current ] ) ) {
			return '';
		}
		return (string) call_user_func( $shortcode_tags[ $current ], $atts, $content, $current );
	}

	public static function activate() {
		Migration::maybe_run();
		Options::bootstrap();
		// Endpoints (My Account "Lab certificates") register on init; flush then.
		update_option( Receipts::FLUSH_FLAG, 1, false );
		Cron::activate();
		Integration::activate();
	}

	public static function deactivate() {
		Cron::deactivate();
		wp_clear_scheduled_hook( Storefront_Sync::HOOK );
		// Queued webhook events carry an argument, which wp_clear_scheduled_hook()
		// would not match. Their records stay pending in options, and the queue
		// cron picks them up again after reactivation.
		wp_unschedule_hook( Webhooks::PROCESS_HOOK );
		// Tells Gold Standard the plugin stopped, so a directory listing is
		// paused at once rather than after missed check-ins.
		Integration::deactivate();
	}

	/**
	 * Shown on the Plugins screen only, where WooCommerce can be activated.
	 */
	public function woocommerce_required_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'plugins' === $screen->id && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'COA Library – Certificates of Analysis for WooCommerce requires WooCommerce to be installed and active.', 'gold-standard-analytics-for-woocommerce' ) . '</p></div>';
		}
	}
}

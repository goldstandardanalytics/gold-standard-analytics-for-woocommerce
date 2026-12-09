<?php
/**
 * Store monitoring and control for Gold Standard (Monitoring tab), plus the
 * optional public certificate feed (Growth tab).
 *
 * With monitoring on, Gold Standard can read this store's health and its
 * certificate list, and, if the merchant also allows it, run a short list of
 * maintenance commands (resync certificates, check in, refresh update info,
 * leave an admin notice) and change display settings. Every request must be
 * signed with the store's heartbeat secret (HMAC-SHA256 over timestamp,
 * nonce, method, route and body), within five minutes, with a nonce that was
 * never used before. There is no way to run code, change the plugin, read
 * customers or orders, or touch anything outside this plugin's settings.
 * Plugin code updates come only through WordPress's own update system.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Store_API {

	const NS            = 'gold-standard-analytics/v1';
	const TOLERANCE     = 300;
	const RATE_PER_MIN  = 60;
	const NOTICE_OPTION = 'goldstan_remote_notice';
	const FEED_CACHE    = 'goldstan_coa_feed';
	const COMMANDS      = array( 'ping', 'heartbeat', 'sync_coas', 'sync_catalog', 'sync_statuses', 'refresh_updates', 'verify_files', 'notice', 'clear_notice', 'config' );
	/** Commands that only read or report; allowed with monitoring alone. */
	const READ_COMMANDS = array( 'ping', 'verify_files' );

	private $catalog;
	private $orders;
	private $coa;
	private $integration;
	private $logger;

	public function __construct( Catalog $catalog, Orders $orders, COA $coa, Integration $integration, Logger $logger ) {
		$this->catalog     = $catalog;
		$this->orders      = $orders;
		$this->coa         = $coa;
		$this->integration = $integration;
		$this->logger      = $logger;
	}

	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_remote_notice' ) );
		add_action( 'admin_post_goldstan_dismiss_remote_notice', array( __CLASS__, 'dismiss_remote_notice' ) );
		add_action( 'goldstan_coa_attached', array( __CLASS__, 'on_change' ), 50 );
		add_action( 'goldstan_coa_retracted', array( __CLASS__, 'on_change' ), 50 );
	}

	public function register_routes() {
		$signed = array( $this, 'authorize' );
		register_rest_route(
			self::NS,
			'/store/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NS,
			'/store/coas',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'coas' ),
				'permission_callback' => $signed,
			)
		);
		register_rest_route(
			self::NS,
			'/store/command',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'command' ),
				'permission_callback' => $signed,
			)
		);
		if ( Experience::enabled( 'coa_feed' ) ) {
			register_rest_route(
				self::NS,
				'/coas',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'public_feed' ),
					// Public by design: the same certificates the store's Lab
					// results page lists, opt-in on the Growth tab.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/* ------------------------------ signatures ----------------------------- */

	/**
	 * The string Gold Standard signs: "<t>.<nonce>.<METHOD>.<route>.<raw body>".
	 */
	public static function canonical( $timestamp, $nonce, $method, $route, $body ) {
		return (int) $timestamp . '.' . (string) $nonce . '.' . strtoupper( (string) $method ) . '.' . (string) $route . '.' . (string) $body;
	}

	/**
	 * Check a request signature. Pure, for tests.
	 *
	 * @param string $header    X-GSA-Signature (t=...,v1=...).
	 * @param string $nonce     X-GSA-Nonce.
	 * @param string $method    HTTP method.
	 * @param string $route     REST route, e.g. /gold-standard-analytics/v1/store/health.
	 * @param string $body      Raw body.
	 * @param string $secret    Heartbeat secret.
	 * @param int    $now       Current time.
	 * @return string valid|missing|malformed|stale|mismatch
	 */
	public static function check_signature( $header, $nonce, $method, $route, $body, $secret, $now ) {
		$header = trim( (string) $header );
		$nonce  = (string) $nonce;
		if ( '' === $header || '' === (string) $secret ) {
			return 'missing';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{16,64}$/', $nonce ) ) {
			return 'malformed';
		}
		$timestamp = null;
		$digests   = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] && preg_match( '/^\d{1,12}$/', $pair[1] ) ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] && preg_match( '/^[0-9a-f]{64}$/', strtolower( $pair[1] ) ) ) {
				$digests[] = strtolower( $pair[1] );
			}
		}
		if ( null === $timestamp || ! $digests ) {
			return 'malformed';
		}
		if ( abs( (int) $now - $timestamp ) > self::TOLERANCE ) {
			return 'stale';
		}
		$expected = hash_hmac( 'sha256', self::canonical( $timestamp, $nonce, $method, $route, $body ), (string) $secret );
		foreach ( $digests as $digest ) {
			if ( hash_equals( $expected, $digest ) ) {
				return 'valid';
			}
		}
		return 'mismatch';
	}

	/**
	 * permission_callback for the signed routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function authorize( $request ) {
		if ( ! Experience::enabled( 'monitoring' ) ) {
			return new \WP_Error( 'goldstan_monitoring_off', 'Store monitoring is turned off on this store.', array( 'status' => 403 ) );
		}
		$secret = Integration::heartbeat_secret();
		if ( '' === $secret ) {
			return new \WP_Error( 'goldstan_not_connected', 'This store has not checked in with Gold Standard yet.', array( 'status' => 409 ) );
		}
		if ( ! self::within_rate_limit() ) {
			return new \WP_Error( 'goldstan_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}
		$nonce  = (string) $request->get_header( 'x_gsa_nonce' );
		$result = self::check_signature(
			(string) $request->get_header( 'x_gsa_signature' ),
			$nonce,
			$request->get_method(),
			$request->get_route(),
			'GET' === $request->get_method() ? '' : (string) $request->get_body(),
			$secret,
			time()
		);
		if ( 'valid' !== $result ) {
			return new \WP_Error( 'goldstan_signature_invalid', 'The request signature did not verify.', array( 'status' => 401 ) );
		}
		// Each nonce works once (kept a little longer than the time window).
		$key = 'goldstan_n_' . md5( $nonce );
		if ( false !== get_transient( $key ) ) {
			return new \WP_Error( 'goldstan_replayed', 'This request was already used.', array( 'status' => 401 ) );
		}
		set_transient( $key, 1, 2 * self::TOLERANCE );
		return true;
	}

	private static function within_rate_limit() {
		$key   = 'goldstan_rate_' . gmdate( 'YmdHi' );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_PER_MIN ) {
			return false;
		}
		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );
		return true;
	}

	/* -------------------------------- health ------------------------------- */

	public function health() {
		return rest_ensure_response( self::health_snapshot() );
	}

	/**
	 * What the store reports about itself. No customer, order or payment data.
	 *
	 * @return array
	 */
	public static function health_snapshot() {
		global $wp_version;
		$settings = Options::settings();
		$exp      = Experience::get();
		$counts   = array(
			'products'      => 0,
			'published'     => 0,
			'manual_review' => 0,
			'retracted'     => 0,
			'other_labs'    => 0,
		);
		$latest   = '';
		foreach ( Options::product_ids() as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			$has     = false;
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! is_array( $record ) || empty( $record['status'] ) ) {
					continue;
				}
				$status = (string) $record['status'];
				if ( 'published' === $status ) {
					++$counts['published'];
					$has = true;
					if ( isset( $record['source'] ) && 'manual' === $record['source'] ) {
						++$counts['other_labs'];
					}
					if ( ! empty( $record['published_at'] ) && strcmp( (string) $record['published_at'], $latest ) > 0 ) {
						$latest = (string) $record['published_at'];
					}
				} elseif ( isset( $counts[ $status ] ) ) {
					++$counts[ $status ];
				}
			}
			if ( $has ) {
				++$counts['products'];
			}
		}
		$waiting = 0;
		foreach ( Options::unmatched_coas() as $entry ) {
			if ( is_array( $entry ) && 'waiting' === ( isset( $entry['status'] ) ? $entry['status'] : '' ) ) {
				++$waiting;
			}
		}
		$catalog = Options::catalog_cache();
		$theme   = wp_get_theme();
		$hooks   = array( Cron::CATALOG_HOOK, Cron::STATUS_HOOK, Cron::QUEUE_HOOK, Integration::HEARTBEAT_HOOK );
		$next    = array();
		foreach ( $hooks as $hook ) {
			$ts            = wp_next_scheduled( $hook );
			$next[ $hook ] = $ts ? gmdate( 'c', (int) $ts ) : null;
		}
		$events = array();
		foreach ( Audit::entries( 20 ) as $entry ) {
			$events[] = array(
				'at'    => isset( $entry['ts'] ) ? (string) $entry['ts'] : '',
				'event' => isset( $entry['event'] ) ? (string) $entry['event'] : '',
			);
		}
		$state = Integration::state();
		return array(
			'time'         => gmdate( 'c' ),
			'plugin'       => array(
				'version' => defined( 'GOLDSTAN_VERSION' ) ? GOLDSTAN_VERSION : '',
				'build'   => class_exists( __NAMESPACE__ . '\\Updater' ) ? 'direct' : 'wordpress.org',
			),
			'platform'     => array(
				'wordpress'   => isset( $wp_version ) ? (string) $wp_version : '',
				'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'php'         => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				'multisite'   => is_multisite(),
				'theme'       => $theme ? $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) : '',
				'hpos'        => class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
				'wp_cron'     => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
				'https'       => 0 === strpos( home_url(), 'https://' ),
			),
			'connection'   => array(
				'connected'      => Options::is_connected(),
				'catalog_synced' => isset( $catalog['synced_at'] ) ? (string) $catalog['synced_at'] : null,
				'catalog_items'  => isset( $catalog['items'] ) && is_array( $catalog['items'] ) ? count( $catalog['items'] ) : 0,
				'testing_orders' => count( Options::mappings() ),
				'site_id'        => Integration::site_id(),
				'last_error'     => isset( $state['last_error'] ) ? $state['last_error'] : null,
			),
			'certificates' => array_merge(
				$counts,
				array(
					'waiting'             => $waiting,
					'latest_published_at' => '' !== $latest ? $latest : null,
				)
			),
			'settings'     => array(
				'show_coas'        => ! empty( $settings['show_coas'] ),
				'panel_position'   => isset( $settings['panel_position'] ) ? (string) $settings['panel_position'] : 'summary',
				'registry_links'   => ! isset( $settings['registry_links'] ) || ! empty( $settings['registry_links'] ),
				'attribution'      => ! empty( $settings['attribution'] ),
				'footer_badge'     => ! empty( $settings['footer_badge'] ),
				'directory_listed' => ! empty( $settings['directory_listed'] ),
				'auto_attach_lot'  => ! empty( $settings['auto_attach_lot'] ),
				'layout'           => $exp['layout'],
				'preset'           => $exp['preset'],
				'pdf_mode'         => $exp['pdf_mode'],
				'coa_email'        => COA_Emails::is_enabled(),
				'receipts'         => array(
					'emails'   => $exp['receipt_emails'],
					'pages'    => $exp['receipt_pages'],
					'invoices' => $exp['receipt_invoices'],
				),
				'results_posts'    => $exp['results_posts'],
				'remote_commands'  => $exp['remote_commands'],
				'remote_config'    => $exp['remote_config'],
			),
			'webhooks'     => array(
				'pending_events' => count( (array) get_option( Options::WEBHOOK_EVENT_INDEX, array() ) ),
			),
			'cron'         => $next,
			'integrations' => Connectors::detected(),
			'recent'       => $events,
		);
	}

	/**
	 * Every certificate on the store, for Gold Standard's checks: where it is
	 * shown and whether the local PDF still matches the delivered one.
	 */
	public function coas() {
		$rows = array();
		foreach ( Options::product_ids() as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $coa_id => $record ) {
				if ( ! is_array( $record ) || count( $rows ) >= 500 ) {
					continue;
				}
				$attachment = isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0;
				$rows[]     = array(
					'coaId'       => (string) $coa_id,
					'accession'   => isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '',
					'source'      => isset( $record['source'] ) && 'manual' === $record['source'] ? 'manual' : 'gsa',
					'status'      => isset( $record['status'] ) ? (string) $record['status'] : '',
					'compound'    => isset( $record['compound'] ) ? (string) $record['compound'] : '',
					'lot'         => isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '',
					'public'      => ! empty( $record['is_public'] ),
					'productId'   => absint( $product_id ),
					'productUrl'  => Product::is_storefront_visible( $product_id ) ? (string) get_permalink( $product_id ) : null,
					'publishedAt' => isset( $record['published_at'] ) ? (string) $record['published_at'] : null,
					'pdfSha256'   => isset( $record['pdf_sha256'] ) ? (string) $record['pdf_sha256'] : null,
					'hasPdf'      => $attachment > 0 && (bool) get_post( $attachment ),
				);
			}
		}
		return rest_ensure_response(
			array(
				'certificates' => $rows,
				'count'        => count( $rows ),
			)
		);
	}

	/* ------------------------------- commands ------------------------------ */

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function command( $request ) {
		$body    = json_decode( (string) $request->get_body(), true );
		$body    = is_array( $body ) ? $body : array();
		$command = isset( $body['command'] ) ? (string) $body['command'] : '';
		$args    = isset( $body['args'] ) && is_array( $body['args'] ) ? $body['args'] : array();
		if ( ! in_array( $command, self::COMMANDS, true ) ) {
			return new \WP_Error( 'goldstan_unknown_command', 'Unknown command.', array( 'status' => 400 ) );
		}
		if ( ! in_array( $command, self::READ_COMMANDS, true ) && ! Experience::enabled( 'remote_commands' ) && 'config' !== $command ) {
			return new \WP_Error( 'goldstan_commands_off', 'Remote maintenance is turned off on this store.', array( 'status' => 403 ) );
		}
		try {
			$result = $this->run( $command, $args );
		} catch ( \Throwable $error ) {
			Audit::record(
				'remote.command',
				array(
					'command' => $command,
					'ok'      => false,
				)
			);
			return new \WP_Error( 'goldstan_command_failed', $error->getMessage(), array( 'status' => 502 ) );
		}
		if ( is_wp_error( $result ) ) {
			Audit::record(
				'remote.command',
				array(
					'command' => $command,
					'ok'      => false,
				)
			);
			return $result;
		}
		Audit::record(
			'remote.command',
			array(
				'command' => $command,
				'ok'      => true,
			)
		);
		return rest_ensure_response(
			array(
				'ok'      => true,
				'command' => $command,
				'result'  => $result,
			)
		);
	}

	private function run( $command, $args ) {
		switch ( $command ) {
			case 'ping':
				return array(
					'pong'    => true,
					'time'    => gmdate( 'c' ),
					'version' => defined( 'GOLDSTAN_VERSION' ) ? GOLDSTAN_VERSION : '',
				);
			case 'heartbeat':
				$state = $this->integration->send( 'heartbeat' );
				return array( 'lastError' => isset( $state['last_error'] ) ? $state['last_error'] : null );
			case 'sync_coas':
				if ( ! Options::is_connected() ) {
					return new \WP_Error( 'goldstan_not_connected', 'The store is not connected for certificates.', array( 'status' => 409 ) );
				}
				return array( 'processed' => $this->coa->poll_recent( 50, 10 ) );
			case 'sync_catalog':
				if ( ! Options::is_connected() ) {
					return new \WP_Error( 'goldstan_not_connected', 'The store is not connected for the catalog.', array( 'status' => 409 ) );
				}
				$cache = $this->catalog->sync();
				return array( 'items' => isset( $cache['items'] ) && is_array( $cache['items'] ) ? count( $cache['items'] ) : 0 );
			case 'sync_statuses':
				if ( ! Options::is_connected() ) {
					return new \WP_Error( 'goldstan_not_connected', 'The store is not connected for orders.', array( 'status' => 409 ) );
				}
				return array( 'orders' => $this->orders->sync_all( 25 ) );
			case 'refresh_updates':
				// Asks WordPress to look for updates now; updates themselves come
				// only through WordPress's update system and its auto-update setting.
				delete_site_transient( 'update_plugins' );
				if ( function_exists( 'wp_update_plugins' ) ) {
					wp_update_plugins();
				}
				return array( 'checked' => true );
			case 'verify_files':
				return self::verify_files();
			case 'notice':
				return self::store_notice( $args );
			case 'clear_notice':
				delete_option( self::NOTICE_OPTION );
				return array( 'cleared' => true );
			case 'config':
				$changed = Experience::apply_remote_config( isset( $args['settings'] ) && is_array( $args['settings'] ) ? $args['settings'] : array() );
				return is_wp_error( $changed ) ? new \WP_Error( $changed->get_error_code(), $changed->get_error_message(), array( 'status' => 403 ) ) : array( 'changed' => $changed );
		}
		return new \WP_Error( 'goldstan_unknown_command', 'Unknown command.', array( 'status' => 400 ) );
	}

	/**
	 * Compare each local certificate PDF with the fingerprint taken when it
	 * arrived. A difference means the file was replaced after publication.
	 *
	 * @return array
	 */
	public static function verify_files() {
		$checked = 0;
		$changed = array();
		$missing = array();
		foreach ( Options::product_ids() as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! is_array( $record ) || 'published' !== ( isset( $record['status'] ) ? $record['status'] : '' ) || empty( $record['pdf_sha256'] ) ) {
					continue;
				}
				if ( $checked >= 200 ) {
					break 2;
				}
				++$checked;
				$current = COA::file_sha256( isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0 );
				$id      = isset( $record['accession_number'] ) && '' !== $record['accession_number'] ? (string) $record['accession_number'] : (string) ( isset( $record['coa_id'] ) ? $record['coa_id'] : '' );
				if ( '' === $current ) {
					$missing[] = $id;
				} elseif ( ! hash_equals( (string) $record['pdf_sha256'], $current ) ) {
					$changed[] = $id;
				}
			}
		}
		return array(
			'checked' => $checked,
			'changed' => $changed,
			'missing' => $missing,
		);
	}

	/* ---------------------------- admin notices ---------------------------- */

	private static function store_notice( $args ) {
		$message = isset( $args['message'] ) ? sanitize_text_field( (string) $args['message'] ) : '';
		if ( '' === $message ) {
			return new \WP_Error( 'goldstan_notice_empty', 'A notice needs a message.', array( 'status' => 400 ) );
		}
		$url = isset( $args['url'] ) ? esc_url_raw( (string) $args['url'] ) : '';
		// Links only to Gold Standard's own site.
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' !== $url && ! in_array( $host, array( 'www.goldstandardanalytics.com', 'goldstandardanalytics.com' ), true ) ) {
			$url = '';
		}
		$hours = isset( $args['expires_hours'] ) ? max( 1, min( 720, absint( $args['expires_hours'] ) ) ) : 168;
		update_option(
			self::NOTICE_OPTION,
			array(
				'message' => substr( $message, 0, 500 ),
				'level'   => isset( $args['level'] ) && 'warning' === $args['level'] ? 'warning' : 'info',
				'url'     => $url,
				'expires' => time() + $hours * HOUR_IN_SECONDS,
			),
			false
		);
		return array( 'stored' => true );
	}

	public static function render_remote_notice() {
		// A message from Gold Standard about this store's monitoring: shown on
		// this plugin's own screens only, until dismissed or expired.
		if ( ! current_user_can( 'manage_woocommerce' ) || ! Admin::is_plugin_screen() ) {
			return;
		}
		$notice = get_option( self::NOTICE_OPTION, array() );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		if ( ! empty( $notice['expires'] ) && time() > (int) $notice['expires'] ) {
			delete_option( self::NOTICE_OPTION );
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=goldstan_dismiss_remote_notice' ), 'goldstan_dismiss_remote_notice' );
		echo '<div class="notice notice-' . esc_attr( 'warning' === $notice['level'] ? 'warning' : 'info' ) . ' inline"><p><strong>' . esc_html__( 'Gold Standard Analytics:', 'gold-standard-analytics-for-woocommerce' ) . '</strong> ' . esc_html( (string) $notice['message'] );
		if ( ! empty( $notice['url'] ) ) {
			echo ' <a href="' . esc_url( (string) $notice['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Details', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
		}
		echo ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'gold-standard-analytics-for-woocommerce' ) . '</a></p></div>';
	}

	public static function dismiss_remote_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'goldstan_dismiss_remote_notice' );
		delete_option( self::NOTICE_OPTION );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/* ------------------------------- changes ------------------------------- */

	/**
	 * A certificate arrived or was retracted: refresh the feed, and with
	 * monitoring on, check in within a minute so Gold Standard sees it.
	 */
	public static function on_change() {
		delete_transient( self::FEED_CACHE );
		if ( Experience::enabled( 'monitoring' ) && Integration::heartbeat_allowed() && ! wp_next_scheduled( Integration::EVENT_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Integration::EVENT_HOOK );
		}
	}

	/* ------------------------------ public feed ---------------------------- */

	/**
	 * GET /wp-json/gold-standard-analytics/v1/coas: this store's public
	 * certificates as JSON for search and AI agents (Growth tab, opt-in).
	 * Private GSA certificates are never listed.
	 */
	public function public_feed() {
		$cached = get_transient( self::FEED_CACHE );
		if ( is_array( $cached ) ) {
			return rest_ensure_response( $cached );
		}
		$items = array();
		foreach ( Options::product_ids() as $product_id ) {
			if ( ! Product::is_storefront_visible( $product_id ) ) {
				continue;
			}
			$product = wc_get_product( $product_id );
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! is_array( $record ) || 'published' !== ( isset( $record['status'] ) ? $record['status'] : '' ) ) {
					continue;
				}
				$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
				if ( ! $is_manual && ! Public_Site::is_public_gsa_record( $record ) ) {
					continue;
				}
				$accession = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
				$items[]   = array(
					'accession'      => $accession,
					'compound'       => isset( $record['compound'] ) ? (string) $record['compound'] : '',
					'lot'            => isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '',
					'purityPercent'  => isset( $record['purity_percent'] ) && is_numeric( $record['purity_percent'] ) ? (float) $record['purity_percent'] : null,
					'laboratory'     => $is_manual ? ( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' ) : 'Gold Standard Analytics',
					'certificateUrl' => $is_manual ? null : Public_Site::coa_url( $accession ),
					'pdfUrl'         => ! empty( $record['attachment_id'] ) ? (string) wp_get_attachment_url( absint( $record['attachment_id'] ) ) : null,
					'publishedAt'    => isset( $record['published_at'] ) ? (string) $record['published_at'] : null,
					'product'        => array(
						'name' => $product ? $product->get_name() : '',
						'url'  => (string) get_permalink( $product_id ),
					),
				);
			}
		}
		$feed = array(
			'store'        => array(
				'name' => get_bloginfo( 'name' ),
				'url'  => home_url( '/' ),
			),
			'generatedAt'  => gmdate( 'c' ),
			'certificates' => $items,
		);
		set_transient( self::FEED_CACHE, $feed, 10 * MINUTE_IN_SECONDS );
		return rest_ensure_response( $feed );
	}
}

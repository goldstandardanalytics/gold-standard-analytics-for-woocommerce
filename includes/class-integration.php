<?php
/**
 * The connected store: this site's check-in with Gold Standard Analytics.
 *
 * A store listed in the Gold Standard directory stays listed while this
 * plugin runs on it and shows its certificates. The plugin proves that with a
 * heartbeat (POST /integrations/heartbeat): once when it is activated or
 * updated, when the merchant saves settings, every hour, and when it is
 * deactivated or uninstalled. Gold Standard answers with the store's public
 * site id, whether its site check found the verification tag (and the
 * optional "Verified by" link, if the merchant turned it on),
 * the listing status, and whether the $49.99 onboarding test is open to it.
 *
 * Nothing is sent unless an API key is saved and the merchant ticked "List
 * my store in the Gold Standard directory" (the deactivated and uninstalled
 * notices also go out for a store that was connected before). What is sent
 * is listed in readme.txt under External service.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Integration {

	const OPTION_STATE   = 'goldstan_integration_state';
	const OPTION_SECRET  = 'goldstan_heartbeat_secret';
	const OPTION_PENDING = 'goldstan_integration_pending';
	const OPTION_VERSION = 'goldstan_integration_version';
	const HEARTBEAT_HOOK = 'goldstan_integration_heartbeat';
	const EVENT_HOOK     = 'goldstan_integration_event';
	const PATH           = '/integrations/heartbeat';
	const CHECK_PATH     = '/integrations/check';
	const MAX_SAMPLES    = 5;

	const EVENTS   = array( 'heartbeat', 'activated', 'deactivated', 'uninstalled', 'settings_saved' );
	const STATUSES = array( 'pending', 'verified', 'lapsed', 'removed' );

	private $api;
	private $logger;

	public function __construct( API_Client $api, Logger $logger ) {
		$this->api    = $api;
		$this->logger = $logger;
	}

	public function register_hooks() {
		add_action( self::HEARTBEAT_HOOK, array( $this, 'run_scheduled' ) );
		add_action( self::EVENT_HOOK, array( $this, 'run_scheduled' ) );
		// Activation hooks do not run on an in-place update: notice the new
		// version on the next admin load and check in as "activated".
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( 'wp_head', array( __CLASS__, 'print_verification_meta' ), 1 );
	}

	/* ------------------------------ lifecycle ----------------------------- */

	/**
	 * Self-heal the hourly schedule and spot the first boot after an update.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HEARTBEAT_HOOK ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', self::HEARTBEAT_HOOK );
		}
		if ( defined( 'GOLDSTAN_VERSION' ) && GOLDSTAN_VERSION !== (string) get_option( self::OPTION_VERSION, '' ) ) {
			update_option( self::OPTION_VERSION, GOLDSTAN_VERSION, false );
			self::queue_event( 'activated' );
		}
	}

	/**
	 * Remember an event for the next scheduled run, and ask WP-Cron to run
	 * it soon. Activation itself never makes a remote request.
	 *
	 * @param string $event Event name.
	 */
	public static function queue_event( $event ) {
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return;
		}
		update_option( self::OPTION_PENDING, $event, false );
		if ( ! wp_next_scheduled( self::EVENT_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::EVENT_HOOK );
		}
	}

	public static function activate() {
		if ( defined( 'GOLDSTAN_VERSION' ) ) {
			update_option( self::OPTION_VERSION, GOLDSTAN_VERSION, false );
		}
		self::queue_event( 'activated' );
		self::ensure_scheduled();
	}

	/**
	 * Best effort, short timeout: after this request the plugin no longer
	 * runs, so the notice cannot be retried.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
		wp_clear_scheduled_hook( self::EVENT_HOOK );
		delete_option( self::OPTION_PENDING );
		if ( ! self::lifecycle_allowed() ) {
			return;
		}
		try {
			$integration = new self( new API_Client( new Logger() ), new Logger() );
			$integration->send( 'deactivated', array( 'timeout' => 3 ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * WP-Cron: send a queued lifecycle event, or the hourly heartbeat.
	 */
	public function run_scheduled() {
		$pending = (string) get_option( self::OPTION_PENDING, '' );
		$event   = in_array( $pending, array( 'activated', 'settings_saved' ), true ) ? $pending : 'heartbeat';
		if ( ! self::heartbeat_allowed() ) {
			// Not listed: nothing to prove. A queued "activated" waits until
			// the merchant ticks the box (settings_saved then supersedes it).
			return;
		}
		$state = $this->send( $event );
		if ( empty( $state['last_error'] ) && '' !== $pending ) {
			delete_option( self::OPTION_PENDING );
		}
	}

	/* ------------------------------- gating ------------------------------- */

	/**
	 * Heartbeats need a saved key and the merchant's opt-in: the directory
	 * listing, or store monitoring (Monitoring tab).
	 */
	public static function heartbeat_allowed( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : Options::settings();
		return '' !== Options::api_key() && ( ! empty( $settings['directory_listed'] ) || Experience::enabled( 'monitoring' ) );
	}

	/** Deactivated/uninstalled notices go out for a store that was connected. */
	public static function lifecycle_allowed() {
		return '' !== Options::api_key() && ( self::heartbeat_allowed() || '' !== self::site_id() );
	}

	/* ------------------------------- sending ------------------------------ */

	/**
	 * Send one heartbeat event and keep what Gold Standard answered.
	 *
	 * @param string $event Event name (see EVENTS).
	 * @param array  $args  { withdraw: bool, timeout: int, retried: bool }.
	 * @return array Stored state.
	 */
	public function send( $event, $args = array() ) {
		$args = array_merge(
			array(
				'withdraw' => false,
				'timeout'  => 10,
				'retried'  => false,
			),
			is_array( $args ) ? $args : array()
		);
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			$event = 'heartbeat';
		}
		if ( '' === Options::api_key() ) {
			return self::remember_error( $event, 'API_KEY_REQUIRED', __( 'Save a Gold Standard Analytics API key first.', 'gold-standard-analytics-for-woocommerce' ) );
		}

		$payload = self::payload( $event, Options::settings(), $this->environment( (bool) $args['withdraw'] ) );
		$body    = (string) wp_json_encode( $payload );
		$headers = array();
		$secret  = self::heartbeat_secret();
		if ( 'heartbeat' === $event && '' !== $secret ) {
			$headers['X-GSA-Signature'] = self::sign( $secret, time(), $body );
		}

		try {
			$data = $this->api->request_body( 'POST', self::PATH, $body, $headers, absint( $args['timeout'] ) );
		} catch ( API_Exception $error ) {
			// The secret was lost or rotated elsewhere: an unsigned
			// settings_saved proves the key and issues a new one.
			if ( 'heartbeat' === $event && ! $args['retried'] && 401 === $error->http_status() && 0 === strpos( $error->api_code(), 'INTEGRATION_SIGNATURE' ) ) {
				self::forget_secret();
				return $this->send( 'settings_saved', array_merge( $args, array( 'retried' => true ) ) );
			}
			$this->logger->warning(
				'Connected-store heartbeat failed.',
				array(
					'code'   => $error->api_code(),
					'status' => $error->http_status(),
				)
			);
			return self::remember_error( $event, $error->api_code(), $error->getMessage() );
		}
		if ( in_array( $event, array( 'activated', 'settings_saved' ), true ) ) {
			// Either one rotated the secret and proved the key; a queued
			// "activated" has nothing left to say.
			delete_option( self::OPTION_PENDING );
		}
		return self::remember( $event, is_array( $data ) ? $data : array() );
	}

	/**
	 * Run Gold Standard's site check now (POST /integrations/check).
	 *
	 * @return array Stored state.
	 */
	public function check_now() {
		if ( '' === Options::api_key() ) {
			return self::remember_error( 'check', 'API_KEY_REQUIRED', __( 'Save a Gold Standard Analytics API key first.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		try {
			$data = $this->api->request( 'POST', self::CHECK_PATH, new \stdClass() );
		} catch ( API_Exception $error ) {
			return self::remember_error( 'check', $error->api_code(), $error->getMessage() );
		}
		return self::remember( 'check', is_array( $data ) ? $data : array() );
	}

	/**
	 * The heartbeat body, from explicit inputs (see environment()).
	 *
	 * @param string $event    Event name.
	 * @param array  $settings Plugin settings.
	 * @param array  $env      { site_url, platform_version, products, certificates, sample_urls, store_name, categories, withdraw, sent_at }.
	 * @return array
	 */
	public static function payload( $event, $settings, $env ) {
		$settings = is_array( $settings ) ? $settings : array();
		$listed   = ! empty( $settings['directory_listed'] );
		$shown    = ! empty( $settings['verified_link'] ) && ! empty( $settings['show_coas'] );
		$followed = $shown && ! ( isset( $settings['attribution_rel'] ) && 'nofollow' === $settings['attribution_rel'] );
		$position = isset( $settings['panel_position'] ) ? (string) $settings['panel_position'] : 'summary';
		$places   = array(
			'summary' => 'product_summary',
			'tab'     => 'product_tab',
			'none'    => 'shortcode',
		);

		$directory = array( 'storeName' => isset( $env['store_name'] ) ? (string) $env['store_name'] : '' );
		if ( $listed ) {
			$directory = array( 'listed' => true ) + $directory;
			// The categories the merchant ticked (the server accepts them here
			// as well as on POST /directory/listing).
			$directory['categories'] = isset( $env['categories'] ) && is_array( $env['categories'] ) ? array_values( $env['categories'] ) : array();
		} elseif ( ! empty( $env['withdraw'] ) ) {
			// Only an explicit untick withdraws; otherwise "unchanged", so a
			// listing made on the website is not withdrawn by a store that
			// never ticked the box.
			$directory = array( 'listed' => false ) + $directory;
		}

		$samples = array();
		foreach ( isset( $env['sample_urls'] ) && is_array( $env['sample_urls'] ) ? $env['sample_urls'] : array() as $url ) {
			$url = (string) $url;
			if ( '' !== $url && ! in_array( $url, $samples, true ) ) {
				$samples[] = $url;
			}
			if ( count( $samples ) >= self::MAX_SAMPLES ) {
				break;
			}
		}

		return array(
			'event'           => in_array( $event, self::EVENTS, true ) ? $event : 'heartbeat',
			'siteUrl'         => isset( $env['site_url'] ) ? (string) $env['site_url'] : '',
			'platform'        => 'woocommerce',
			'pluginVersion'   => defined( 'GOLDSTAN_VERSION' ) ? GOLDSTAN_VERSION : '',
			'platformVersion' => isset( $env['platform_version'] ) ? (string) $env['platform_version'] : '',
			'sentAt'          => isset( $env['sent_at'] ) ? (string) $env['sent_at'] : gmdate( 'Y-m-d\TH:i:s\Z' ),
			'backlink'        => array(
				'enabled'   => $shown,
				'followed'  => $followed,
				'placement' => isset( $places[ $position ] ) ? $places[ $position ] : 'product_summary',
			),
			'coa'             => array(
				'products'     => isset( $env['products'] ) ? absint( $env['products'] ) : 0,
				'certificates' => isset( $env['certificates'] ) ? absint( $env['certificates'] ) : 0,
			),
			'sampleUrls'      => $samples,
			'directory'       => $directory,
		) + ( isset( $env['monitoring'] ) && is_array( $env['monitoring'] ) ? array( 'monitoring' => $env['monitoring'] ) : array() );
	}

	/**
	 * What a monitored store adds to its check-in: where Gold Standard can
	 * reach its signed API, what the merchant allows, and a short health
	 * summary. Absent unless monitoring is on.
	 *
	 * @return array|null
	 */
	public static function monitoring_payload() {
		if ( ! Experience::enabled( 'monitoring' ) ) {
			return null;
		}
		$health = Store_API::health_snapshot();
		return array(
			'enabled'  => true,
			'restUrl'  => esc_url_raw( rest_url( Store_API::NS . '/' ) ),
			'commands' => Experience::enabled( 'remote_commands' ),
			'config'   => Experience::enabled( 'remote_config' ),
			'health'   => array(
				'certificates' => $health['certificates'],
				'connected'    => $health['connection']['connected'],
				'wpCron'       => $health['platform']['wp_cron'],
				'build'        => $health['plugin']['build'],
				'pending'      => $health['webhooks']['pending_events'],
			),
		);
	}

	/**
	 * What the heartbeat reports about this store, read from WordPress.
	 *
	 * @param bool $withdraw Whether the merchant just unticked the listing.
	 * @return array
	 */
	private function environment( $withdraw ) {
		global $wp_version;
		$parts = array( 'WordPress ' . ( isset( $wp_version ) ? (string) $wp_version : '' ) );
		if ( defined( 'WC_VERSION' ) ) {
			$parts[] = 'WooCommerce ' . WC_VERSION;
		}
		$parts[] = 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

		$products     = array();
		$certificates = 0;
		foreach ( Options::product_ids() as $product_id ) {
			if ( ! Product::is_storefront_visible( $product_id ) ) {
				continue;
			}
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			$count   = 0;
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( is_array( $record ) && isset( $record['status'] ) && 'published' === $record['status'] ) {
					++$count;
				}
			}
			if ( $count ) {
				$certificates         += $count;
				$parent                = absint( wp_get_post_parent_id( $product_id ) );
				$shown_id              = $parent ? $parent : absint( $product_id );
				$products[ $shown_id ] = $shown_id;
			}
		}
		$directory = Directory::payload( Options::settings() );
		$samples   = array();
		foreach ( $products as $product_id ) {
			$url = get_permalink( $product_id );
			if ( is_string( $url ) && 0 === strpos( $url, 'http' ) ) {
				$samples[] = $url;
			}
			if ( count( $samples ) >= self::MAX_SAMPLES ) {
				break;
			}
		}

		return array(
			'site_url'         => home_url( '/' ),
			'platform_version' => implode( '; ', $parts ),
			'products'         => count( $products ),
			'certificates'     => $certificates,
			'sample_urls'      => $samples,
			'store_name'       => $directory['storeName'],
			'categories'       => $directory['categories'],
			'withdraw'         => $withdraw,
			'monitoring'       => $withdraw ? null : self::monitoring_payload(),
		);
	}

	/**
	 * X-GSA-Signature value over the exact bytes sent.
	 *
	 * @param string $secret    Heartbeat secret.
	 * @param int    $timestamp Unix seconds.
	 * @param string $body      Raw request body.
	 * @return string t=<unix>,v1=<hex>.
	 */
	public static function sign( $secret, $timestamp, $body ) {
		$timestamp = (int) $timestamp;
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . (string) $body, (string) $secret );
	}

	/* -------------------------------- state ------------------------------- */

	/**
	 * Fingerprint of the saved key, so state from another key is ignored. The
	 * salt is a stored value, not a WordPress name: unchanged since 1.9.0 so
	 * fingerprints saved before 2.1.0 still match.
	 */
	private static function key_fingerprint() {
		$key = Options::api_key();
		return '' === $key ? '' : substr( hash( 'sha256', 'gsa-wc-integration|' . $key ), 0, 32 );
	}

	/**
	 * Last answer from Gold Standard for the current key.
	 *
	 * @return array { integration, listing, onboarding, last_event, last_sent_at, last_error }.
	 */
	public static function state() {
		$state = get_option( self::OPTION_STATE, array() );
		if ( ! is_array( $state ) || empty( $state['key'] ) || self::key_fingerprint() !== $state['key'] ) {
			return array();
		}
		return $state;
	}

	/** The store's public site id (gss_…), or ''. */
	public static function site_id() {
		$state = self::state();
		return isset( $state['integration']['siteId'] ) ? self::clean_site_id( $state['integration']['siteId'] ) : '';
	}

	public static function clean_site_id( $value ) {
		$value = trim( (string) $value );
		return preg_match( '/^gss_[A-Za-z0-9]{8,64}$/', $value ) ? $value : '';
	}

	public static function heartbeat_secret() {
		$stored = get_option( self::OPTION_SECRET, array() );
		if ( ! is_array( $stored ) || empty( $stored['secret'] ) || empty( $stored['key'] ) || self::key_fingerprint() !== $stored['key'] ) {
			return '';
		}
		return (string) $stored['secret'];
	}

	private static function forget_secret() {
		delete_option( self::OPTION_SECRET );
	}

	private static function write_option( $name, $value ) {
		if ( false === get_option( $name, false ) ) {
			add_option( $name, $value, '', false );
		} else {
			update_option( $name, $value, false );
		}
	}

	/**
	 * Keep the sanitized answer. The heartbeat secret goes to its own
	 * non-autoloaded option and is never shown.
	 *
	 * @param string $event Event or 'check'.
	 * @param array  $data  Response data.
	 * @return array Stored state.
	 */
	public static function remember( $event, $data ) {
		$previous = self::state();
		$state    = array(
			'key'          => self::key_fingerprint(),
			'integration'  => isset( $previous['integration'] ) ? $previous['integration'] : array(),
			'listing'      => isset( $previous['listing'] ) ? $previous['listing'] : array(),
			'onboarding'   => isset( $previous['onboarding'] ) ? $previous['onboarding'] : array(),
			'last_event'   => sanitize_key( (string) $event ),
			'last_sent_at' => gmdate( 'c' ),
			'last_error'   => array(),
		);
		if ( isset( $data['integration'] ) && is_array( $data['integration'] ) ) {
			$state['integration'] = self::clean_integration( $data['integration'] );
		}
		if ( isset( $data['listing'] ) && is_array( $data['listing'] ) ) {
			$state['listing'] = array(
				'status'          => isset( $data['listing']['status'] ) ? sanitize_key( (string) $data['listing']['status'] ) : '',
				'storeName'       => isset( $data['listing']['storeName'] ) ? sanitize_text_field( (string) $data['listing']['storeName'] ) : '',
				'storeUrl'        => isset( $data['listing']['storeUrl'] ) ? esc_url_raw( (string) $data['listing']['storeUrl'] ) : '',
				'suspendedReason' => isset( $data['listing']['suspendedReason'] ) ? sanitize_text_field( (string) $data['listing']['suspendedReason'] ) : '',
			);
		} elseif ( array_key_exists( 'listing', $data ) && null === $data['listing'] ) {
			$state['listing'] = array();
		}
		if ( isset( $data['onboarding'] ) && is_array( $data['onboarding'] ) ) {
			$state['onboarding'] = array(
				'eligible'   => ! empty( $data['onboarding']['eligible'] ),
				'priceCents' => isset( $data['onboarding']['priceCents'] ) ? absint( $data['onboarding']['priceCents'] ) : 0,
				'listCents'  => isset( $data['onboarding']['listCents'] ) ? absint( $data['onboarding']['listCents'] ) : 0,
				'reason'     => isset( $data['onboarding']['reason'] ) ? sanitize_text_field( (string) $data['onboarding']['reason'] ) : '',
			);
		}
		if ( isset( $data['heartbeatSecret'] ) && is_string( $data['heartbeatSecret'] ) ) {
			$secret = preg_replace( '/[^A-Za-z0-9_\-]/', '', $data['heartbeatSecret'] );
			if ( '' !== $secret && strlen( $secret ) <= 200 ) {
				self::write_option(
					self::OPTION_SECRET,
					array(
						'secret' => $secret,
						'key'    => self::key_fingerprint(),
					)
				);
			}
		}
		self::write_option( self::OPTION_STATE, $state );
		return $state;
	}

	private static function remember_error( $event, $code, $message ) {
		$state = self::state();
		if ( ! $state ) {
			$state = array( 'key' => self::key_fingerprint() );
		}
		$state['last_event'] = sanitize_key( (string) $event );
		$state['last_error'] = array(
			'code'    => strtoupper( sanitize_key( (string) $code ) ),
			'message' => sanitize_text_field( (string) $message ),
			'at'      => gmdate( 'c' ),
		);
		self::write_option( self::OPTION_STATE, $state );
		return $state;
	}

	private static function clean_integration( $raw ) {
		$check = isset( $raw['siteCheck'] ) && is_array( $raw['siteCheck'] ) ? $raw['siteCheck'] : array();
		$clean = array(
			'siteId'          => isset( $raw['siteId'] ) ? self::clean_site_id( $raw['siteId'] ) : '',
			'status'          => isset( $raw['status'] ) && in_array( $raw['status'], self::STATUSES, true ) ? (string) $raw['status'] : '',
			'storeUrl'        => isset( $raw['storeUrl'] ) ? esc_url_raw( (string) $raw['storeUrl'] ) : '',
			'verifiedAt'      => isset( $raw['verifiedAt'] ) ? sanitize_text_field( (string) $raw['verifiedAt'] ) : '',
			'lastHeartbeatAt' => isset( $raw['lastHeartbeatAt'] ) ? sanitize_text_field( (string) $raw['lastHeartbeatAt'] ) : '',
			'lastSiteCheckAt' => isset( $raw['lastSiteCheckAt'] ) ? sanitize_text_field( (string) $raw['lastSiteCheckAt'] ) : '',
			'siteCheck'       => $check ? array(
				'ok'        => ! empty( $check['ok'] ),
				'meta'      => ! empty( $check['meta'] ),
				'backlink'  => ! empty( $check['backlink'] ),
				'followed'  => ! empty( $check['followed'] ),
				'checkedAt' => isset( $check['checkedAt'] ) ? sanitize_text_field( (string) $check['checkedAt'] ) : '',
			) : array(),
			'problems'        => array(),
		);
		foreach ( isset( $raw['problems'] ) && is_array( $raw['problems'] ) ? array_slice( $raw['problems'], 0, 10 ) : array() as $problem ) {
			if ( is_array( $problem ) && isset( $problem['code'] ) ) {
				$clean['problems'][] = array(
					'code'    => strtoupper( sanitize_key( (string) $problem['code'] ) ),
					'message' => isset( $problem['message'] ) ? sanitize_text_field( (string) $problem['message'] ) : '',
				);
			}
		}
		return $clean;
	}

	/* ------------------------------ storefront ---------------------------- */

	/**
	 * <meta name="gsa-site-verification" content="gss_…"> once the site id is known.
	 *
	 * @param string|null $site_id Override for tests.
	 * @return string
	 */
	public static function meta_tag( $site_id = null ) {
		$site_id = null === $site_id ? self::site_id() : self::clean_site_id( $site_id );
		if ( '' === $site_id ) {
			return '';
		}
		return '<meta name="gsa-site-verification" content="' . esc_attr( $site_id ) . '">' . "\n";
	}

	public static function print_verification_meta() {
		$site_id = self::site_id();
		if ( '' !== $site_id ) {
			printf( '<meta name="gsa-site-verification" content="%s">' . "\n", esc_attr( $site_id ) );
		}
	}

	/**
	 * The optional "Verified by Gold Standard Analytics" link under a store's
	 * certificates. Renders only when the merchant ticked it under
	 * Attribution (off by default, WordPress.org guideline 10); nothing else
	 * depends on it. It follows the merchant's nofollow choice for
	 * attribution links.
	 *
	 * @param array       $settings Plugin settings.
	 * @param array[]     $records  Certificates shown on the page (newest first).
	 * @param string|null $site_id  Override for tests.
	 * @param bool        $single   Whether the page is about one product (link its certificate).
	 * @return string Escaped HTML or ''.
	 */
	public static function backlink_html( $settings, $records, $site_id = null, $single = true ) {
		if ( ! is_array( $settings ) || empty( $settings['verified_link'] ) || empty( $records ) ) {
			return '';
		}
		$rel  = isset( $settings['attribution_rel'] ) && 'nofollow' === $settings['attribution_rel'] ? 'nofollow' : '';
		$href = $single ? self::first_public_certificate_url( $records ) : '';
		if ( '' === $href ) {
			$href = Public_Site::lookup_url();
		}
		$site_id = null === $site_id ? self::site_id() : self::clean_site_id( $site_id );
		return '<p class="gsa-verified"><a href="' . esc_url( $href ) . '"'
			. ( '' !== $rel ? ' rel="' . esc_attr( $rel ) . '"' : '' )
			. ( '' !== $site_id ? ' data-gsa-site="' . esc_attr( $site_id ) . '"' : '' )
			. ' class="gsa-verified-link">' . esc_html__( 'Verified by Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * Registry page of the first public GSA certificate in the list, or ''.
	 *
	 * @param array[] $records Records, newest first.
	 */
	public static function first_public_certificate_url( $records ) {
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			if ( Public_Site::is_public_gsa_record( $record ) ) {
				return Public_Site::coa_url( (string) $record['accession_number'] );
			}
		}
		return '';
	}

	/* ------------------------------ admin text ---------------------------- */

	public static function status_text( $status ) {
		switch ( (string) $status ) {
			case 'verified':
				return __( 'Verified. Gold Standard found the verification tag on your store.', 'gold-standard-analytics-for-woocommerce' );
			case 'pending':
				return __( 'Connected, not verified yet. Gold Standard checks your store after each check-in.', 'gold-standard-analytics-for-woocommerce' );
			case 'lapsed':
				return __( 'Lapsed. A check is failing; the listing is paused 72 hours after the first failure unless it is fixed.', 'gold-standard-analytics-for-woocommerce' );
			case 'removed':
				return __( 'Removed. The plugin told Gold Standard it was deactivated or uninstalled. Saving settings with the listing ticked starts it again.', 'gold-standard-analytics-for-woocommerce' );
			default:
				return __( 'Not connected yet. Save an API key and tick “List my store in the Gold Standard directory”.', 'gold-standard-analytics-for-woocommerce' );
		}
	}

	/**
	 * A site-check problem in plain words.
	 *
	 * @param array $problem { code, message }.
	 */
	public static function problem_text( $problem ) {
		$code = isset( $problem['code'] ) ? (string) $problem['code'] : '';
		$map  = array(
			'META_MISSING'      => __( 'Gold Standard could not find this plugin’s verification tag in your pages. If you use a page cache or CDN, clear it so the new tag is served.', 'gold-standard-analytics-for-woocommerce' ),
			'BACKLINK_MISSING'  => __( 'Gold Standard’s site check found no “Verified by Gold Standard Analytics” link on your product pages. The link is optional (Attribution on the Connection tab).', 'gold-standard-analytics-for-woocommerce' ),
			'BACKLINK_NOFOLLOW' => __( 'Gold Standard’s site check found the “Verified by Gold Standard Analytics” link marked nofollow, ugc or sponsored. That is your choice to make.', 'gold-standard-analytics-for-woocommerce' ),
			'SITE_UNREACHABLE'  => __( 'Gold Standard could not load your store. It must be public over https, without a login wall, maintenance mode or bot challenge.', 'gold-standard-analytics-for-woocommerce' ),
			'HEARTBEAT_LATE'    => __( 'Your store has not checked in for over a day. WP-Cron may be disabled or your site gets too few visits; set up a real cron job for wp-cron.php.', 'gold-standard-analytics-for-woocommerce' ),
			'STORE_CLAIMED'     => __( 'Another Gold Standard account already proved it runs this store address. Contact Gold Standard if that is wrong.', 'gold-standard-analytics-for-woocommerce' ),
			'REMOVED'           => __( 'The plugin was deactivated or uninstalled, so the listing is suspended. Save settings with the listing ticked to start again.', 'gold-standard-analytics-for-woocommerce' ),
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		return isset( $problem['message'] ) && '' !== (string) $problem['message'] ? (string) $problem['message'] : $code;
	}

	/**
	 * An API error from the last check-in in plain words.
	 *
	 * @param array $error { code, message }.
	 */
	public static function error_text( $error ) {
		$code = isset( $error['code'] ) ? (string) $error['code'] : '';
		switch ( $code ) {
			case 'INTEGRATION_STORE_MISMATCH':
				return __( 'This API key belongs to another connected store. Create a key for this store at goldstandardanalytics.com → Account → Integrations.', 'gold-standard-analytics-for-woocommerce' );
			case 'INTEGRATIONS_UNAVAILABLE':
				return __( 'Gold Standard’s connected-store service is not available right now. The plugin tries again every hour.', 'gold-standard-analytics-for-woocommerce' );
			case 'FORBIDDEN':
			case 'INSUFFICIENT_SCOPE':
				return __( 'The saved key lacks the directory:write permission. Create a key for this store at Account → Integrations.', 'gold-standard-analytics-for-woocommerce' );
			default:
				return isset( $error['message'] ) ? (string) $error['message'] : $code;
		}
	}
}

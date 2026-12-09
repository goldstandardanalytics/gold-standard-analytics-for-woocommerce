<?php
/**
 * In-WordPress testing-order console (WooCommerce → Order Lab Testing).
 *
 * A merchant picks one or more of their own products, chooses the tests (or a
 * package) from the synced GSA catalog, gets a server-priced quote, and places
 * one GSA order for all of them. Payment happens on GSA's hosted page (Mercury
 * invoice or Stripe checkout); no card data is entered or stored in WordPress.
 * The console then shows the order's status, payment link, inbound label and
 * tracking, prints a packing slip, and lists each certificate once it is
 * published. Every product in the order gets a mapping, so its certificate
 * attaches to that product automatically (see COA).
 *
 * Request and response shapes follow the GSA Agent API:
 *  POST /quotes  { categoryId, compoundNames[], testIds[], turnaround, conformitySamples }
 *             -> { id, expiresAt, amount: { cents, decimal }, quote: { lineItems[] } }
 *  POST /orders  { quoteId, paymentMethod, clientReference, sampleMetadata[], notes, confirm }
 *             -> { order: { id, submissionNumber, status }, payment: { hostedUrl, ... } }
 *  GET  /orders/{id}               -> { order: { status, payment, shipment, coas } }
 *  GET  /orders/{id}/shipment/label -> { label: { labelUrl, trackingNumber, ... } }
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Ordering {

	const OPTION_ORDERS = 'goldstan_console_orders';
	const PAGE          = 'goldstan-order-testing';
	const MAX_LINES     = 10;
	const ACCOUNT_CACHE = 'goldstan_account_';
	const DRAFT_PREFIX  = 'goldstan_console_draft_';
	const QUOTE_PREFIX  = 'goldstan_quote_';

	/**
	 * Payment methods the console offers. The API also takes ethereum_usdc,
	 * but that needs the payer's wallet address and an on-chain transfer, so
	 * it stays in the GSA account rather than this form.
	 */
	const PAYMENT_METHODS = array( 'mercury_invoice', 'stripe_checkout' );

	/**
	 * Where merchants ship samples. Printed on the packing slip; the prepaid
	 * label carries the same address.
	 */
	const LAB_SHIP_TO = array( 'Gold Standard Analytics', '5151 Mitchelldale St A10', 'Houston, TX 77092' );

	/** Scopes this screen needs, with what each one is for. */
	const ORDER_SCOPES = array( 'quotes:write', 'orders:write', 'orders:read', 'payments:read', 'shipments:read', 'results:read' );

	private $api;
	private $catalog;
	private $logger;
	private $products;
	private $orders;
	private $coa;

	public function __construct( API_Client $api, Catalog $catalog, Logger $logger, ?Product $products = null, ?Orders $orders = null, ?COA $coa = null ) {
		$this->api      = $api;
		$this->catalog  = $catalog;
		$this->logger   = $logger;
		$this->products = $products;
		$this->orders   = $orders;
		$this->coa      = $coa;
	}

	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 20 );
		add_action( 'admin_post_goldstan_console_quote', array( $this, 'handle_quote' ) );
		add_action( 'admin_post_goldstan_console_order', array( $this, 'handle_order' ) );
		add_action( 'admin_post_goldstan_console_label', array( $this, 'handle_label' ) );
		add_action( 'admin_post_goldstan_console_packing_slip', array( $this, 'render_packing_slip' ) );
		add_action( 'admin_post_goldstan_console_refresh', array( $this, 'handle_refresh' ) );
	}

	public function add_menu() {
		if ( ! Options::feature_enabled( 'ordering_console' ) ) {
			return;
		}
		add_submenu_page(
			'woocommerce',
			__( 'Order Lab Testing', 'gold-standard-analytics-for-woocommerce' ),
			__( 'Order Lab Testing', 'gold-standard-analytics-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render_console' )
		);
	}

	/**
	 * Console URL, optionally starting an order for one product.
	 *
	 * @param int $product_id Product or variation to start with.
	 * @return string
	 */
	public static function console_url( $product_id = 0 ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		return $product_id ? add_query_arg( 'product_id', absint( $product_id ), $url ) : $url;
	}

	/* ------------------------------- console ------------------------------ */

	public function render_console() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to order testing.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Order Lab Testing', 'gold-standard-analytics-for-woocommerce' ) . '</h1>';

		if ( ! Options::is_connected() || '' === Options::api_key() ) {
			echo '<div class="notice notice-warning inline"><p>';
			printf(
				/* translators: %s: link to the plugin settings screen */
				esc_html__( 'Connect your Gold Standard Analytics account first: save your API key and select Connect on the %s screen.', 'gold-standard-analytics-for-woocommerce' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::PAGE_SLUG ) ) . '">' . esc_html__( 'Gold Standard Analytics settings', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
			);
			echo '</p></div></div>';
			return;
		}

		echo '<p class="description" style="max-width:780px">' . esc_html__( 'Order testing on your own products. Choose the products and tests, check the quote, and place the order. You pay on Gold Standard Analytics’ own payment page; no card details pass through WordPress. When a certificate is published it attaches to the product it covers.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';

		$this->render_readiness();

		if ( ! $this->catalog->categories() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The testing catalog has not been downloaded yet. Select “Synchronize catalog now” on the Gold Standard Analytics settings screen.', 'gold-standard-analytics-for-woocommerce' ) . '</p></div>';
		} elseif ( ! $this->maybe_render_quote_result() ) {
			$this->render_order_form();
		}
		$this->render_orders();
		echo '</div>';
	}

	/**
	 * What would stop an order: missing key scopes, unaccepted terms, no
	 * address on file. Read from GET /account, cached for ten minutes.
	 */
	private function render_readiness() {
		$account = $this->account_status();
		if ( ! is_array( $account ) || isset( $account['error'] ) ) {
			return;
		}
		$problems = array();
		$scopes   = isset( $account['key']['scopes'] ) && is_array( $account['key']['scopes'] ) ? $account['key']['scopes'] : array();
		$missing  = array_values( array_diff( self::ORDER_SCOPES, $scopes ) );
		if ( $missing ) {
			$problems[] = sprintf(
				/* translators: 1: comma-separated API scopes, 2: link to the developer page */
				esc_html__( 'Your API key is missing %1$s. Create a key with these permissions under %2$s and save it on the settings screen.', 'gold-standard-analytics-for-woocommerce' ),
				'<code>' . esc_html( implode( ', ', $missing ) ) . '</code>',
				'<a href="https://www.goldstandardanalytics.com/account/developer" target="_blank" rel="noopener">' . esc_html__( 'Account → Developer', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
			);
		}
		if ( isset( $account['customer']['active'] ) && ! $account['customer']['active'] ) {
			$problems[] = esc_html__( 'Your Gold Standard Analytics account is not active. Contact the lab before ordering.', 'gold-standard-analytics-for-woocommerce' );
		}
		if ( isset( $account['terms']['accepted'] ) && ! $account['terms']['accepted'] ) {
			$problems[] = sprintf(
				/* translators: %s: link to the terms page in the GSA account */
				esc_html__( 'Accept the current testing terms in your %s before ordering.', 'gold-standard-analytics-for-woocommerce' ),
				'<a href="https://www.goldstandardanalytics.com/account/terms" target="_blank" rel="noopener">' . esc_html__( 'GSA account', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
			);
		}
		if ( ( isset( $account['addresses']['hasBillingAddress'] ) && ! $account['addresses']['hasBillingAddress'] ) || ( isset( $account['addresses']['hasShippingAddress'] ) && ! $account['addresses']['hasShippingAddress'] ) ) {
			$problems[] = sprintf(
				/* translators: %s: link to the addresses page in the GSA account */
				esc_html__( 'Add a billing and a return-shipping address in your %s before ordering.', 'gold-standard-analytics-for-woocommerce' ),
				'<a href="https://www.goldstandardanalytics.com/account/addresses" target="_blank" rel="noopener">' . esc_html__( 'GSA account', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
			);
		}
		if ( isset( $account['key']['dailyRemainingCents'] ) && null !== $account['key']['dailyRemainingCents'] && (int) $account['key']['dailyRemainingCents'] <= 0 ) {
			$problems[] = esc_html__( 'This API key has reached its daily spending limit. Raise the limit under Account → Developer or order again tomorrow.', 'gold-standard-analytics-for-woocommerce' );
		}
		if ( ! $problems ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Before you can order:', 'gold-standard-analytics-for-woocommerce' ) . '</strong></p><ul style="list-style:disc;margin-left:20px">';
		foreach ( $problems as $problem ) {
			echo '<li>' . wp_kses(
				$problem,
				array(
					'a'    => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
					'code' => array(),
				)
			) . '</li>';
		}
		echo '</ul></div>';
	}

	private function account_status() {
		$key    = self::ACCOUNT_CACHE . substr( hash( 'sha256', Options::api_key() ), 0, 12 );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		try {
			$data    = $this->api->get_account();
			$account = isset( $data['account'] ) && is_array( $data['account'] ) ? $data['account'] : array( 'error' => 'invalid' );
		} catch ( API_Exception $e ) {
			$account = array( 'error' => $e->api_code() );
		}
		set_transient( $key, $account, 10 * MINUTE_IN_SECONDS );
		return $account;
	}

	/**
	 * Step 1 picks the category (the catalog prices and validates tests per
	 * category); step 2 picks products, compounds, lots and tests.
	 */
	private function render_order_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameters for a form; nothing is changed by viewing it.
		$product_id  = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
		$category_id = isset( $_GET['category'] ) ? sanitize_key( wp_unslash( $_GET['category'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$draft  = get_transient( self::DRAFT_PREFIX . get_current_user_id() );
		$draft  = is_array( $draft ) ? $draft : array();
		$config = $product_id && $this->products ? $this->products->config_for_product( $product_id ) : array();
		if ( '' === $category_id && ! empty( $draft['category_id'] ) ) {
			$category_id = (string) $draft['category_id'];
		}
		if ( '' === $category_id && ! empty( $config['category_id'] ) ) {
			$category_id = (string) $config['category_id'];
		}
		$category = $this->find_item( 'category', $category_id );

		echo '<h2>' . esc_html__( 'New testing order', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin-bottom:12px">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		if ( $product_id ) {
			echo '<input type="hidden" name="product_id" value="' . esc_attr( (string) $product_id ) . '">';
		}
		echo '<label for="goldstan_category"><strong>' . esc_html__( 'Testing category', 'gold-standard-analytics-for-woocommerce' ) . '</strong></label> ';
		echo '<select id="goldstan_category" name="category"><option value="">' . esc_html__( '— Choose —', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
		foreach ( $this->catalog->categories() as $item ) {
			$id = isset( $item['id'] ) ? (string) $item['id'] : '';
			if ( '' !== $id ) {
				echo '<option value="' . esc_attr( $id ) . '"' . selected( $category_id, $id, false ) . '>' . esc_html( self::item_label( $item ) ) . '</option>';
			}
		}
		echo '</select> ';
		submit_button( $category ? __( 'Change category', 'gold-standard-analytics-for-woocommerce' ) : __( 'Continue', 'gold-standard-analytics-for-woocommerce' ), 'secondary', '', false );
		echo '</form>';

		if ( ! $category ) {
			return;
		}

		// Prefill: an earlier attempt that failed validation, else the product
		// this order was started from.
		$lines = isset( $draft['lines'] ) && is_array( $draft['lines'] ) && ( isset( $draft['category_id'] ) && $draft['category_id'] === $category_id ) ? $draft['lines'] : array();
		$tests = isset( $draft['test_ids'] ) && is_array( $draft['test_ids'] ) && $lines ? $draft['test_ids'] : array();
		if ( ! $lines && $product_id ) {
			$lines[] = array(
				'product_id' => $product_id,
				'compound'   => isset( $config['category_id'] ) && $config['category_id'] === $category_id ? (string) $config['compound_name'] : '',
				'lot'        => isset( $config['lot_number'] ) ? (string) $config['lot_number'] : '',
			);
			$tests   = isset( $config['category_id'], $config['test_ids'] ) && $config['category_id'] === $category_id ? (array) $config['test_ids'] : array();
		}
		$turnaround = isset( $draft['turnaround'] ) ? (string) $draft['turnaround'] : ( isset( $config['turnaround'] ) ? (string) $config['turnaround'] : 'standard' );
		$conformity = isset( $draft['conformity'] ) ? absint( $draft['conformity'] ) : ( isset( $config['conformity_samples'] ) ? absint( $config['conformity_samples'] ) : 0 );
		$package    = isset( $draft['package'] ) ? (string) $draft['package'] : '';

		$compounds                   = array_values(
			array_filter(
				$this->catalog->compounds(),
				static function ( $item ) use ( $category_id ) {
					return isset( $item['categoryId'] ) && (string) $item['categoryId'] === $category_id;
				}
			)
		);
		list( $configured, $others ) = $this->product_choices( $category_id );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'goldstan_console_quote' );
		echo '<input type="hidden" name="action" value="goldstan_console_quote">';
		echo '<input type="hidden" name="category_id" value="' . esc_attr( $category_id ) . '">';

		echo '<h3>' . esc_html__( 'Samples', 'gold-standard-analytics-for-woocommerce' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'One row per product. Products set up under Product data → GSA Testing are listed first. Each product in one order needs its own compound; order two batches of the same compound separately.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:980px"><thead><tr><th>' . esc_html__( 'Store product', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'GSA compound', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Lot / batch', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		$rows = min( self::MAX_LINES, max( 3, count( $lines ) + 1 ) );
		for ( $i = 0; $i < $rows; $i++ ) {
			$line = isset( $lines[ $i ] ) && is_array( $lines[ $i ] ) ? $lines[ $i ] : array();
			$pid  = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$cmp  = isset( $line['compound'] ) ? (string) $line['compound'] : '';
			$lot  = isset( $line['lot'] ) ? (string) $line['lot'] : '';
			if ( $pid && '' === $cmp && isset( $configured[ $pid ]['compound'] ) ) {
				$cmp = (string) $configured[ $pid ]['compound'];
				$lot = '' === $lot ? (string) $configured[ $pid ]['lot'] : $lot;
			}
			echo '<tr><td><select name="lines[' . esc_attr( (string) $i ) . '][product_id]" style="max-width:340px"><option value="">' . esc_html__( '— None —', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
			if ( $configured ) {
				echo '<optgroup label="' . esc_attr__( 'Set up for GSA testing', 'gold-standard-analytics-for-woocommerce' ) . '">';
				foreach ( $configured as $id => $choice ) {
					echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $pid, $id, false ) . '>' . esc_html( $choice['name'] ) . '</option>';
				}
				echo '</optgroup>';
			}
			echo '<optgroup label="' . esc_attr__( 'Other products', 'gold-standard-analytics-for-woocommerce' ) . '">';
			foreach ( $others as $id => $name ) {
				echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $pid, $id, false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</optgroup></select></td>';
			echo '<td><select name="lines[' . esc_attr( (string) $i ) . '][compound]" style="max-width:300px"><option value="">' . esc_html__( '— Choose —', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
			foreach ( $compounds as $compound ) {
				$name = isset( $compound['name'] ) ? (string) $compound['name'] : '';
				echo '<option value="' . esc_attr( $name ) . '"' . selected( $cmp, $name, false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</select></td>';
			echo '<td><input type="text" maxlength="200" class="regular-text" style="width:200px" name="lines[' . esc_attr( (string) $i ) . '][lot]" value="' . esc_attr( $lot ) . '"></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The lot is printed on the certificate and must match the product’s lot for the certificate to attach. Leave it blank only if you do not track lots.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';

		$bundles = $this->category_items( 'bundle', $category_id );
		echo '<h3>' . esc_html__( 'Tests', 'gold-standard-analytics-for-woocommerce' ) . '</h3>';
		if ( $bundles ) {
			echo '<p><label for="goldstan_package"><strong>' . esc_html__( 'Package', 'gold-standard-analytics-for-woocommerce' ) . '</strong></label><br><select id="goldstan_package" name="package"><option value="">' . esc_html__( 'No package — I will tick the tests below', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
			foreach ( $bundles as $bundle ) {
				$id = isset( $bundle['id'] ) ? (string) $bundle['id'] : '';
				if ( '' === $id || empty( $bundle['scopeTestIds'] ) ) {
					continue;
				}
				$label = self::item_label( $bundle );
				if ( isset( $bundle['priceCents'] ) ) {
					$label .= ' — ' . self::money( (int) $bundle['priceCents'] );
				}
				echo '<option value="' . esc_attr( $id ) . '"' . selected( $package, $id, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select><br><span class="description">' . esc_html__( 'A package adds its tests to the ones you tick. The quote applies the package price automatically.', 'gold-standard-analytics-for-woocommerce' ) . '</span></p>';
		}
		echo '<fieldset style="columns:2 320px;max-width:980px">';
		foreach ( $this->category_items( 'test', $category_id ) as $test ) {
			$test_id = isset( $test['id'] ) ? (string) $test['id'] : '';
			if ( '' === $test_id || 'conformity' === $test_id || ! empty( $test['included'] ) ) {
				continue;
			}
			$text = self::item_label( $test );
			if ( isset( $test['priceCents'] ) ) {
				$text .= ' (' . self::money( (int) $test['priceCents'] ) . ')';
			}
			if ( ! empty( $test['extraVialRequired'] ) ) {
				$text .= ' · ' . __( 'needs an extra vial', 'gold-standard-analytics-for-woocommerce' );
			}
			echo '<label style="display:block;margin:0 0 6px;break-inside:avoid"><input type="checkbox" name="tests[]" value="' . esc_attr( $test_id ) . '"' . checked( in_array( $test_id, $tests, true ), true, false ) . '> ' . esc_html( $text ) . '</label>';
		}
		echo '</fieldset>';
		$included = array_filter(
			$this->category_items( 'test', $category_id ),
			static function ( $test ) {
				return ! empty( $test['included'] );
			}
		);
		if ( $included ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: comma-separated test names */
					__( 'Always included: %s.', 'gold-standard-analytics-for-woocommerce' ),
					implode( ', ', array_map( array( __CLASS__, 'item_label' ), $included ) )
				)
			) . '</p>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="goldstan_turnaround">' . esc_html__( 'Turnaround', 'gold-standard-analytics-for-woocommerce' ) . '</label></th><td><select id="goldstan_turnaround" name="turnaround">';
		$turnarounds = array(
			'standard'  => __( 'Standard', 'gold-standard-analytics-for-woocommerce' ),
			'expedited' => __( 'Expedited', 'gold-standard-analytics-for-woocommerce' ),
			'priority'  => __( 'Priority', 'gold-standard-analytics-for-woocommerce' ),
		);
		foreach ( $turnarounds as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $turnaround, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Turnaround times are estimates. Some tests (sterility, preservative efficacy, 7-day stability) run on fixed schedules and cannot be rushed.', 'gold-standard-analytics-for-woocommerce' ) . '</p></td></tr>';
		if ( 'peptides' === $category_id ) {
			echo '<tr><th scope="row"><label for="goldstan_conformity">' . esc_html__( 'Conformity samples', 'gold-standard-analytics-for-woocommerce' ) . '</label></th><td><select id="goldstan_conformity" name="conformity">';
			for ( $count = 0; $count <= 3; $count++ ) {
				echo '<option value="' . esc_attr( (string) $count ) . '"' . selected( $conformity, $count, false ) . '>' . esc_html( (string) $count ) . '</option>';
			}
			echo '</select><p class="description">' . esc_html__( 'Extra vials from the same batch, each re-run on the full scope to check batch consistency. Needs at least one safety test such as endotoxin or sterility.', 'gold-standard-analytics-for-woocommerce' ) . '</p></td></tr>';
		}
		echo '</tbody></table>';

		$requirements = $this->category_items( 'sample_requirement', $category_id );
		foreach ( $requirements as $requirement ) {
			if ( ! empty( $requirement['minimum'] ) ) {
				echo '<p class="description"><strong>' . esc_html__( 'What to send:', 'gold-standard-analytics-for-woocommerce' ) . '</strong> ' . esc_html( (string) $requirement['minimum'] ) . ( ! empty( $requirement['note'] ) ? ' ' . esc_html( (string) $requirement['note'] ) : '' ) . '</p>';
			}
		}

		submit_button( __( 'Get a quote', 'gold-standard-analytics-for-woocommerce' ) );
		echo '</form>';
	}

	/**
	 * Products set up for this category first (with their compound and lot),
	 * then the rest of the catalog's published products.
	 *
	 * @param string $category_id Category.
	 * @return array { 0: id => { name, compound, lot }, 1: id => name }
	 */
	private function product_choices( $category_id ) {
		$configured = array();
		$ids        = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'fields'         => 'ids',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Admin-only console: one bounded list of the store's testing-enabled products (ids only).
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-only console screen.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => Product::META_ENABLED,
						'value' => 'yes',
					),
					array(
						'key'   => Product::META_CATEGORY,
						'value' => (string) $category_id,
					),
				),
			)
		);
		foreach ( (array) $ids as $id ) {
			$product = wc_get_product( absint( $id ) );
			if ( $product ) {
				$configured[ $product->get_id() ] = array(
					'name'     => $product->get_name(),
					'compound' => (string) get_post_meta( $product->get_id(), Product::META_COMPOUND, true ),
					'lot'      => (string) get_post_meta( $product->get_id(), Product::META_LOT_NUMBER, true ),
				);
			}
		}
		$others = array();
		foreach ( (array) wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 300,
				'orderby' => 'title',
				'order'   => 'ASC',
			)
		) as $product ) {
			if ( ! isset( $configured[ $product->get_id() ] ) ) {
				$others[ $product->get_id() ] = $product->get_name();
			}
		}
		return array( $configured, $others );
	}

	/**
	 * Show a quote created in this session, with the payment choice.
	 *
	 * @return bool Whether a quote was shown.
	 */
	private function maybe_render_quote_result() {
		$token = isset( $_GET['goldstan_quote'] ) ? sanitize_key( wp_unslash( $_GET['goldstan_quote'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of a quote this user created.
		if ( '' === $token ) {
			return false;
		}
		$quote = get_transient( self::QUOTE_PREFIX . $token );
		if ( ! is_array( $quote ) || (int) ( isset( $quote['user_id'] ) ? $quote['user_id'] : 0 ) !== get_current_user_id() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'That quote has expired. Request a new one below.', 'gold-standard-analytics-for-woocommerce' ) . '</p></div>';
			return false;
		}

		echo '<div class="card" style="max-width:820px;padding:16px 20px">';
		/* translators: %s: testing category */
		echo '<h2 style="margin-top:0">' . esc_html( sprintf( __( 'Quote: %s', 'gold-standard-analytics-for-woocommerce' ), (string) $quote['category_label'] ) ) . '</h2>';
		echo '<table class="widefat striped"><tbody>';
		foreach ( (array) $quote['lines'] as $line ) {
			echo '<tr><td>' . esc_html( (string) $line['product_name'] ) . '</td><td>' . esc_html( (string) $line['compound'] ) . '</td><td>' . esc_html( '' !== (string) $line['lot'] ? sprintf( /* translators: %s: lot */ __( 'Lot %s', 'gold-standard-analytics-for-woocommerce' ), (string) $line['lot'] ) : __( 'No lot', 'gold-standard-analytics-for-woocommerce' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $quote['line_items'] ) ) {
			echo '<table class="widefat" style="margin-top:12px"><tbody>';
			foreach ( (array) $quote['line_items'] as $item ) {
				$qty = isset( $item['quantity'] ) ? (int) $item['quantity'] : 1;
				echo '<tr><td>' . esc_html( (string) $item['description'] ) . ( $qty > 1 ? ' &times; ' . esc_html( (string) $qty ) : '' ) . '</td><td style="text-align:right">' . esc_html( self::money( (int) $item['total_cents'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p style="font-size:18px;margin:14px 0 4px"><strong>' . esc_html( sprintf( /* translators: %s: price */ __( 'Total: %s', 'gold-standard-analytics-for-woocommerce' ), self::money( (int) $quote['amount_cents'] ) ) ) . '</strong></p>';
		$expires = ! empty( $quote['expires_at'] ) ? strtotime( (string) $quote['expires_at'] ) : false;
		if ( $expires ) {
			echo '<p class="description">' . esc_html( sprintf( /* translators: %s: time */ __( 'This price is held until %s.', 'gold-standard-analytics-for-woocommerce' ), wp_date( get_option( 'time_format' ), $expires ) ) ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'goldstan_console_order' );
		echo '<input type="hidden" name="action" value="goldstan_console_order">';
		echo '<input type="hidden" name="quote_token" value="' . esc_attr( $token ) . '">';
		echo '<fieldset style="margin:12px 0"><legend><strong>' . esc_html__( 'How you will pay', 'gold-standard-analytics-for-woocommerce' ) . '</strong></legend>';
		$labels = array(
			'mercury_invoice' => __( 'Invoice: pay by card, ACH or wire on the hosted invoice (also emailed to your GSA account)', 'gold-standard-analytics-for-woocommerce' ),
			'stripe_checkout' => __( 'Card now on Gold Standard Analytics’ Stripe checkout', 'gold-standard-analytics-for-woocommerce' ),
		);
		foreach ( self::PAYMENT_METHODS as $index => $method ) {
			echo '<label style="display:block;margin:4px 0"><input type="radio" name="payment_method" value="' . esc_attr( $method ) . '"' . checked( 0 === $index, true, false ) . '> ' . esc_html( $labels[ $method ] ) . '</label>';
		}
		echo '</fieldset>';
		submit_button( __( 'Place order', 'gold-standard-analytics-for-woocommerce' ), 'primary', 'submit', false );
		echo ' <a class="button" href="' . esc_url( add_query_arg( 'category', rawurlencode( (string) $quote['category_id'] ), self::console_url() ) ) . '">' . esc_html__( 'Change the order', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Placing the order creates it at Gold Standard Analytics. The payment link opens GSA’s own page; WordPress never sees card details.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</div>';
		return true;
	}

	private function render_orders() {
		$orders = self::orders();
		if ( ! $orders ) {
			return;
		}
		echo '<h2 style="margin-top:28px">' . esc_html__( 'Your testing orders', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Statuses update from Gold Standard Analytics as they change, and every hour as a fallback. Use Refresh to check one order now.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'GSA order', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Samples', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Shipping', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Certificates', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Actions', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( array_reverse( $orders, true ) as $ref => $order ) {
			$ref     = (string) $ref;
			$number  = isset( $order['gsa_order_number'] ) && '' !== $order['gsa_order_number'] ? (string) $order['gsa_order_number'] : $ref;
			$status  = isset( $order['status'] ) ? (string) $order['status'] : '';
			$created = isset( $order['created_at'] ) ? strtotime( (string) $order['created_at'] ) : false;
			echo '<tr id="gsa-order-' . esc_attr( sanitize_html_class( $ref ) ) . '"><td><code>' . esc_html( $number ) . '</code>';
			if ( $created ) {
				echo '<br><small>' . esc_html( wp_date( get_option( 'date_format' ), $created ) ) . '</small>';
			}
			if ( ! empty( $order['wc_order_id'] ) ) {
				$wc_order = wc_get_order( absint( $order['wc_order_id'] ) );
				if ( $wc_order ) {
					/* translators: %s: WooCommerce order number */
					echo '<br><small><a href="' . esc_url( $wc_order->get_edit_order_url() ) . '">' . esc_html( sprintf( __( 'From order #%s', 'gold-standard-analytics-for-woocommerce' ), $wc_order->get_order_number() ) ) . '</a></small>';
				}
			}
			echo '</td><td>';
			foreach ( self::record_lines( $order ) as $line ) {
				echo esc_html( (string) $line['product_name'] ) . ' &rarr; ' . esc_html( (string) $line['compound_name'] );
				if ( '' !== (string) $line['lot_number'] ) {
					/* translators: %s: lot */
					echo ' <small>(' . esc_html( sprintf( __( 'lot %s', 'gold-standard-analytics-for-woocommerce' ), (string) $line['lot_number'] ) ) . ')</small>';
				}
				echo '<br>';
			}
			echo '</td><td>' . esc_html( self::status_label( $status ) );
			if ( ! empty( $order['payment_url'] ) && ! self::is_paid( $order ) ) {
				echo '<br><a class="button button-primary" style="margin-top:4px" href="' . esc_url( (string) $order['payment_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Pay', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
			} elseif ( self::is_paid( $order ) ) {
				echo '<br><small>' . esc_html__( 'Paid', 'gold-standard-analytics-for-woocommerce' ) . '</small>';
			}
			echo '</td><td>';
			if ( ! empty( $order['tracking_number'] ) ) {
				$tracking = (string) $order['tracking_number'];
				if ( ! empty( $order['tracking_url'] ) ) {
					echo '<a href="' . esc_url( (string) $order['tracking_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $tracking ) . '</a>';
				} else {
					echo esc_html( $tracking );
				}
				if ( ! empty( $order['carrier'] ) ) {
					echo '<br><small>' . esc_html( (string) $order['carrier'] ) . '</small>';
				}
				echo '<br>';
			}
			$this->row_action( 'goldstan_console_label', $ref, __( 'Shipping label', 'gold-standard-analytics-for-woocommerce' ), true );
			$this->row_action( 'goldstan_console_packing_slip', $ref, __( 'Packing slip', 'gold-standard-analytics-for-woocommerce' ), true );
			echo '</td><td>';
			$certificates = self::order_certificates( $ref, $order );
			if ( ! $certificates ) {
				echo '&mdash;';
			}
			foreach ( $certificates as $record ) {
				$accession = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
				$product   = wc_get_product( absint( $record['target_product_id'] ) );
				if ( Public_Site::is_public_gsa_record( $record ) ) {
					echo '<a href="' . esc_url( Public_Site::coa_url( $accession ) ) . '" target="_blank" rel="noopener">' . esc_html( $accession ) . '</a>';
				} else {
					echo esc_html( $accession );
				}
				if ( $product ) {
					echo ' <small>&rarr; <a href="' . esc_url( (string) get_permalink( $product->get_id() ) ) . '">' . esc_html( $product->get_name() ) . '</a></small>';
				}
				echo '<br>';
			}
			echo '</td><td>';
			$this->row_action( 'goldstan_console_refresh', $ref, __( 'Refresh', 'gold-standard-analytics-for-woocommerce' ), false );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function row_action( $action, $ref, $label, $new_tab ) {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => $action,
					'ref'    => rawurlencode( $ref ),
				),
				admin_url( 'admin-post.php' )
			),
			$action
		);
		echo '<a class="button button-small" style="margin:2px 2px 2px 0" href="' . esc_url( $url ) . '"' . ( $new_tab ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $label ) . '</a> ';
	}

	/* ----------------------------- handlers ------------------------------- */

	public function handle_quote() {
		$this->require_capability();
		check_admin_referer( 'goldstan_console_quote' );
		$category_id = isset( $_POST['category_id'] ) ? sanitize_key( wp_unslash( $_POST['category_id'] ) ) : '';
		$raw_lines   = isset( $_POST['lines'] ) && is_array( $_POST['lines'] ) ? wp_unslash( $_POST['lines'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized in sanitize_lines().
		$test_ids    = isset( $_POST['tests'] ) && is_array( $_POST['tests'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['tests'] ) ) : array();
		$package     = isset( $_POST['package'] ) ? sanitize_key( wp_unslash( $_POST['package'] ) ) : '';
		$turnaround  = isset( $_POST['turnaround'] ) ? sanitize_key( wp_unslash( $_POST['turnaround'] ) ) : 'standard';
		$conformity  = isset( $_POST['conformity'] ) ? min( 3, absint( $_POST['conformity'] ) ) : 0;
		$lines       = self::sanitize_lines( $raw_lines );
		if ( ! in_array( $turnaround, array( 'standard', 'expedited', 'priority' ), true ) ) {
			$turnaround = 'standard';
		}
		$draft = array(
			'category_id' => $category_id,
			'lines'       => $lines,
			'test_ids'    => $test_ids,
			'package'     => $package,
			'turnaround'  => $turnaround,
			'conformity'  => $conformity,
		);
		set_transient( self::DRAFT_PREFIX . get_current_user_id(), $draft, 30 * MINUTE_IN_SECONDS );

		$category = $this->find_item( 'category', $category_id );
		if ( ! $category ) {
			$this->back_to_form( $category_id, __( 'Choose a testing category.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		if ( '' !== $package ) {
			$bundle = $this->find_item( 'bundle', $package );
			if ( ! $bundle || (string) ( isset( $bundle['categoryId'] ) ? $bundle['categoryId'] : '' ) !== $category_id ) {
				$this->back_to_form( $category_id, __( 'That package is not offered for this category.', 'gold-standard-analytics-for-woocommerce' ) );
			}
			$test_ids = array_merge( $test_ids, array_map( 'strval', (array) $bundle['scopeTestIds'] ) );
		}
		$test_ids = array_values( array_unique( array_diff( $test_ids, array( 'conformity', '' ) ) ) );

		$error = $this->validate_lines( $category_id, $lines, $test_ids );
		if ( '' !== $error ) {
			$this->back_to_form( $category_id, $error );
		}

		$payload = self::build_quote_payload( $category_id, $lines, $test_ids, $turnaround, 'peptides' === $category_id ? $conformity : 0 );
		try {
			$quote = $this->api->create_quote( $payload );
		} catch ( API_Exception $e ) {
			Audit::record(
				'order.quote_failed',
				array(
					'category' => $category_id,
					'code'     => $e->api_code(),
				)
			);
			$this->back_to_form( $category_id, $e->getMessage() );
			return;
		}
		if ( ! is_array( $quote ) || empty( $quote['id'] ) ) {
			$this->back_to_form( $category_id, __( 'Gold Standard Analytics did not return a usable quote. Try again.', 'gold-standard-analytics-for-woocommerce' ) );
		}

		foreach ( $lines as $index => $line ) {
			$product                         = wc_get_product( $line['product_id'] );
			$lines[ $index ]['product_name'] = $product ? $product->get_name() : '';
		}
		$line_items = array();
		$structured = isset( $quote['quote']['lineItems'] ) && is_array( $quote['quote']['lineItems'] ) ? $quote['quote']['lineItems'] : array();
		foreach ( $structured as $item ) {
			if ( is_array( $item ) && isset( $item['description'], $item['totalCents'] ) ) {
				$line_items[] = array(
					'description' => sanitize_text_field( (string) $item['description'] ),
					'quantity'    => isset( $item['quantity'] ) ? absint( $item['quantity'] ) : 1,
					'total_cents' => (int) $item['totalCents'],
				);
			}
		}
		$token = strtolower( wp_generate_password( 24, false, false ) );
		set_transient(
			self::QUOTE_PREFIX . $token,
			array(
				'user_id'        => get_current_user_id(),
				'quote_id'       => sanitize_text_field( (string) $quote['id'] ),
				'category_id'    => $category_id,
				'category_label' => self::item_label( $category ),
				'lines'          => $lines,
				'test_ids'       => $test_ids,
				'turnaround'     => $turnaround,
				'amount_cents'   => self::quote_amount_cents( $quote ),
				'line_items'     => $line_items,
				'expires_at'     => isset( $quote['expiresAt'] ) ? sanitize_text_field( (string) $quote['expiresAt'] ) : '',
			),
			30 * MINUTE_IN_SECONDS
		);
		Audit::record(
			'order.quote_created',
			array(
				'quote_id' => (string) $quote['id'],
				'products' => count( $lines ),
			)
		);
		wp_safe_redirect( add_query_arg( 'goldstan_quote', $token, self::console_url() ) );
		exit;
	}

	public function handle_order() {
		$this->require_capability();
		check_admin_referer( 'goldstan_console_order' );
		$token = isset( $_POST['quote_token'] ) ? sanitize_key( wp_unslash( $_POST['quote_token'] ) ) : '';
		$quote = '' !== $token ? get_transient( self::QUOTE_PREFIX . $token ) : false;
		if ( ! is_array( $quote ) || empty( $quote['quote_id'] ) || (int) ( isset( $quote['user_id'] ) ? $quote['user_id'] : 0 ) !== get_current_user_id() ) {
			$this->redirect_console( 'error', __( 'That quote has expired. Request a new one.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		$method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		if ( ! in_array( $method, self::PAYMENT_METHODS, true ) ) {
			$method = 'mercury_invoice';
		}

		// Deterministic per quote: a double submit replays the same order
		// instead of creating a second billable one.
		$idempotency_key  = 'wc-console-' . substr( hash( 'sha256', (string) $quote['quote_id'] ), 0, 24 );
		$client_reference = $idempotency_key;
		$payload          = self::build_order_payload( $quote, $method, $client_reference, home_url( '/' ) );
		try {
			$remote = $this->api->create_order( $payload, $idempotency_key );
		} catch ( API_Exception $e ) {
			Audit::record(
				'order.create_failed',
				array(
					'quote_id' => (string) $quote['quote_id'],
					'code'     => $e->api_code(),
				)
			);
			$this->redirect_console( 'error', $e->getMessage(), $token );
			return;
		}

		$order = isset( $remote['order'] ) && is_array( $remote['order'] ) ? $remote['order'] : array();
		if ( empty( $order['id'] ) ) {
			$this->redirect_console( 'error', __( 'Gold Standard Analytics returned an incomplete order. Check your GSA account before ordering again.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		$payment  = isset( $remote['payment'] ) && is_array( $remote['payment'] ) ? $remote['payment'] : array();
		$shipping = isset( $remote['shipping']['label'] ) && is_array( $remote['shipping']['label'] ) ? $remote['shipping']['label'] : array();
		$lines    = array();
		foreach ( (array) $quote['lines'] as $line ) {
			$lines[] = array(
				'product_id'    => absint( $line['product_id'] ),
				'product_name'  => (string) $line['product_name'],
				'compound_name' => (string) $line['compound'],
				'lot_number'    => (string) $line['lot'],
			);
		}
		$record = array(
			'gsa_order_id'     => sanitize_text_field( (string) $order['id'] ),
			'gsa_order_number' => sanitize_text_field( (string) ( isset( $order['submissionNumber'] ) ? $order['submissionNumber'] : ( isset( $order['orderNumber'] ) ? $order['orderNumber'] : '' ) ) ),
			'status'           => isset( $order['status'] ) ? sanitize_key( (string) $order['status'] ) : 'submitted',
			'amount_cents'     => isset( $order['amount']['cents'] ) ? (int) $order['amount']['cents'] : (int) $quote['amount_cents'],
			'payment_method'   => $method,
			'payment_url'      => self::payment_url( $payment ),
			'payment_status'   => isset( $payment['status'] ) ? sanitize_key( (string) $payment['status'] ) : '',
			'tracking_number'  => isset( $shipping['trackingNumber'] ) ? sanitize_text_field( (string) $shipping['trackingNumber'] ) : '',
			'client_reference' => $client_reference,
			'source'           => 'console',
			'lines'            => $lines,
			'created_at'       => gmdate( 'c' ),
		);
		self::remember_order( $record );
		self::map_lines( $record, (string) $quote['quote_id'] );
		delete_transient( self::QUOTE_PREFIX . $token );
		delete_transient( self::DRAFT_PREFIX . get_current_user_id() );
		Audit::record(
			'order.created',
			array(
				'gsa_order_id'   => $record['gsa_order_id'],
				'products'       => count( $lines ),
				'payment_method' => $method,
			)
		);

		// The hosted payment page is on another host, so wp_safe_redirect()
		// would refuse it. The order row shows it as a "Pay" button instead.
		if ( '' !== $record['payment_url'] ) {
			$message = sprintf(
				/* translators: %s: GSA order number */
				__( 'Order %s placed. Select Pay on the order below to pay on Gold Standard Analytics’ payment page, then print the shipping label and packing slip.', 'gold-standard-analytics-for-woocommerce' ),
				$record['gsa_order_number']
			);
		} else {
			$message = sprintf(
				/* translators: %s: GSA order number */
				__( 'Order %s placed. The payment link was not ready yet; select Refresh on the order in a minute, or pay from your GSA account.', 'gold-standard-analytics-for-woocommerce' ),
				$record['gsa_order_number']
			);
		}
		$this->redirect_console( 'success', $message );
	}

	public function handle_refresh() {
		$ref = $this->auth_ref( 'goldstan_console_refresh' );
		if ( ! self::order_record( $ref ) ) {
			$this->redirect_console( 'error', __( 'Unknown testing order.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		try {
			if ( $this->orders ) {
				$this->orders->sync_remote_order( $ref );
			}
			if ( $this->coa ) {
				$this->coa->poll_recent( 50, 5 );
			}
		} catch ( API_Exception $e ) {
			$this->redirect_console( 'error', $e->getMessage() );
		}
		$this->redirect_console( 'success', __( 'Order refreshed from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ) );
	}

	public function handle_label() {
		$ref = $this->auth_ref( 'goldstan_console_label' );
		// Only fetch labels for orders this store created, so a manager cannot
		// probe arbitrary GSA order ids.
		if ( ! self::order_record( $ref ) ) {
			wp_die( esc_html__( 'Unknown testing order.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		try {
			$label = self::label_from_response( $this->api->get_shipping_label( $ref ) );
		} catch ( API_Exception $e ) {
			$label = array(
				'url'   => '',
				'error' => $e->getMessage(),
			);
		}
		Audit::record(
			'order.label_viewed',
			array(
				'gsa_order_id' => $ref,
				'ready'        => '' !== $label['url'],
			)
		);
		if ( ! empty( $label['tracking_number'] ) ) {
			self::remember_order(
				array(
					'gsa_order_id'    => $ref,
					'tracking_number' => $label['tracking_number'],
					'tracking_url'    => $label['tracking_url'],
					'carrier'         => $label['carrier'],
				)
			);
		}
		// The label is a signed link on GSA-controlled storage (another host),
		// so link to it from a small page rather than redirecting off-site.
		nocache_headers();
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . esc_html__( 'Shipping label', 'gold-standard-analytics-for-woocommerce' ) . '</title>';
		self::print_page_styles();
		echo '</head><body class="goldstan-page goldstan-page--label">';
		if ( '' !== $label['url'] ) {
			echo '<h1>' . esc_html__( 'Your shipping label is ready', 'gold-standard-analytics-for-woocommerce' ) . '</h1>';
			echo '<p><a class="btn" href="' . esc_url( $label['url'] ) . '" rel="noopener">' . esc_html__( 'Download the label (PDF)', 'gold-standard-analytics-for-woocommerce' ) . '</a></p>';
			echo '<p>' . esc_html__( 'Print it at 100% scale, tape it to the box, and put the packing slip inside.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		} else {
			echo '<h1>' . esc_html__( 'The label is not ready yet', 'gold-standard-analytics-for-woocommerce' ) . '</h1>';
			echo '<p>' . esc_html( ! empty( $label['error'] ) ? (string) $label['error'] : ( ! empty( $label['instructions'] ) ? (string) $label['instructions'] : __( 'Gold Standard Analytics issues the prepaid label automatically. Check back shortly.', 'gold-standard-analytics-for-woocommerce' ) ) ) . '</p>';
		}
		if ( ! empty( $label['tracking_number'] ) ) {
			/* translators: 1: carrier, 2: tracking number */
			echo '<p>' . esc_html( sprintf( __( 'Tracking: %1$s %2$s', 'gold-standard-analytics-for-woocommerce' ), (string) $label['carrier'], (string) $label['tracking_number'] ) ) . '</p>';
		}
		echo '<p><a href="' . esc_url( self::console_url() ) . '">' . esc_html__( 'Back to your testing orders', 'gold-standard-analytics-for-woocommerce' ) . '</a></p>';
		echo '</body></html>';
		exit;
	}

	/**
	 * The stylesheet of the two standalone pages (label hand-off, packing
	 * slip), printed through WordPress's style queue in their <head>.
	 */
	private static function print_page_styles() {
		wp_register_style( 'goldstan-print', GOLDSTAN_URL . 'assets/css/print.css', array(), GOLDSTAN_VERSION );
		wp_print_styles( 'goldstan-print' );
	}

	/**
	 * Printable packing slip built from the stored order, so it works even
	 * when the API is unreachable.
	 */
	public function render_packing_slip() {
		$ref    = $this->auth_ref( 'goldstan_console_packing_slip' );
		$record = self::order_record( $ref );
		if ( ! $record ) {
			wp_die( esc_html__( 'Unknown testing order.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		Audit::record( 'order.packing_slip_printed', array( 'gsa_order_id' => $ref ) );
		nocache_headers();
		$number = isset( $record['gsa_order_number'] ) && '' !== $record['gsa_order_number'] ? (string) $record['gsa_order_number'] : $ref;
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html( sprintf( /* translators: %s: GSA order number */ __( 'Packing slip %s', 'gold-standard-analytics-for-woocommerce' ), $number ) ) . '</title>';
		self::print_page_styles();
		echo '</head><body class="goldstan-page goldstan-page--slip">';
		echo '<h1>' . esc_html__( 'Packing slip — Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ) . '</h1>';
		echo '<p>' . esc_html__( 'GSA order', 'gold-standard-analytics-for-woocommerce' ) . '<br><span class="num">' . esc_html( $number ) . '</span></p>';
		echo '<div class="box"><strong>' . esc_html__( 'Ship samples to', 'gold-standard-analytics-for-woocommerce' ) . '</strong>';
		foreach ( self::LAB_SHIP_TO as $address_line ) {
			echo '<br>' . esc_html( $address_line );
		}
		echo '</div>';
		echo '<table><thead><tr><th>' . esc_html__( 'Product', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Compound', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Lot / batch', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( self::record_lines( $record ) as $line ) {
			echo '<tr><td>' . esc_html( (string) $line['product_name'] ) . '</td><td>' . esc_html( (string) $line['compound_name'] ) . '</td><td>' . esc_html( (string) $line['lot_number'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<ol>';
		/* translators: %s: GSA order number */
		echo '<li>' . esc_html( sprintf( __( 'Write %s on every vial or container.', 'gold-standard-analytics-for-woocommerce' ), $number ) ) . '</li>';
		echo '<li>' . esc_html__( 'Put this slip in the box with the samples.', 'gold-standard-analytics-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Seal the box, attach the prepaid label, and hand it to the carrier. Keep the receipt.', 'gold-standard-analytics-for-woocommerce' ) . '</li>';
		echo '</ol>';
		if ( ! empty( $record['client_reference'] ) ) {
			/* translators: %s: reference */
			echo '<p class="muted small">' . esc_html( sprintf( __( 'Store reference: %s', 'gold-standard-analytics-for-woocommerce' ), (string) $record['client_reference'] ) ) . '</p>';
		}
		echo '<p class="noprint muted">' . esc_html__( 'Print this page from your browser (Ctrl+P or Cmd+P).', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</body></html>';
		exit;
	}

	/* ------------------------- request building --------------------------- */

	/**
	 * Keep rows that name a product; trim and bound every field.
	 *
	 * @param array $raw Posted rows.
	 * @return array[] { product_id, compound, lot }
	 */
	public static function sanitize_lines( $raw ) {
		$lines = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$product_id = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			if ( ! $product_id ) {
				continue;
			}
			$lines[] = array(
				'product_id' => $product_id,
				'compound'   => isset( $row['compound'] ) ? sanitize_text_field( (string) $row['compound'] ) : '',
				'lot'        => isset( $row['lot'] ) ? substr( sanitize_text_field( (string) $row['lot'] ), 0, 200 ) : '',
			);
			if ( count( $lines ) >= self::MAX_LINES ) {
				break;
			}
		}
		return $lines;
	}

	/**
	 * POST /quotes body. Tests are the merchant's choice; "conformity" is never
	 * a test id (it is the conformitySamples count).
	 */
	public static function build_quote_payload( $category_id, $lines, $test_ids, $turnaround, $conformity ) {
		return array(
			'categoryId'        => (string) $category_id,
			'compoundNames'     => array_values(
				array_map(
					static function ( $line ) {
						return (string) $line['compound'];
					},
					(array) $lines
				)
			),
			'testIds'           => array_values( array_diff( array_map( 'strval', (array) $test_ids ), array( 'conformity', '' ) ) ),
			'turnaround'        => in_array( $turnaround, array( 'standard', 'expedited', 'priority' ), true ) ? $turnaround : 'standard',
			'conformitySamples' => min( 3, max( 0, (int) $conformity ) ),
		);
	}

	/**
	 * POST /orders body. Every sampleMetadata entry carries matrixNotes naming
	 * the store product (the API requires a lot or notes per entry), and a lot
	 * only when one was entered.
	 *
	 * @param array  $quote            Stored quote (quote_id, lines).
	 * @param string $method           mercury_invoice or stripe_checkout.
	 * @param string $client_reference Unique per order.
	 * @param string $store_url        This store's home URL.
	 * @return array
	 */
	public static function build_order_payload( $quote, $method, $client_reference, $store_url ) {
		$host     = (string) wp_parse_url( (string) $store_url, PHP_URL_HOST );
		$metadata = array();
		foreach ( (array) $quote['lines'] as $line ) {
			$entry = array(
				'compoundName' => (string) $line['compound'],
				'matrixNotes'  => substr(
					sprintf(
						'WooCommerce product %d (%s) at %s.',
						absint( $line['product_id'] ),
						isset( $line['product_name'] ) ? (string) $line['product_name'] : '',
						'' !== $host ? $host : (string) $store_url
					),
					0,
					2000
				),
			);
			if ( '' !== trim( (string) $line['lot'] ) ) {
				$entry['lotNumber'] = trim( (string) $line['lot'] );
			}
			$metadata[] = $entry;
		}
		return array(
			'quoteId'         => (string) $quote['quote_id'],
			'paymentMethod'   => in_array( $method, self::PAYMENT_METHODS, true ) ? $method : 'mercury_invoice',
			'clientReference' => (string) $client_reference,
			'sampleMetadata'  => $metadata,
			'notes'           => substr( sprintf( 'Ordered from the WooCommerce store at %s.', (string) $store_url ), 0, 4000 ),
			'confirm'         => true,
		);
	}

	/**
	 * The hosted payment page from a payment block (order creation or order
	 * detail): Stripe checkout or the Mercury hosted invoice, else its PDF.
	 *
	 * @param array $payment Payment block.
	 * @return string
	 */
	public static function payment_url( $payment ) {
		if ( ! is_array( $payment ) ) {
			return '';
		}
		foreach ( array( 'hostedUrl', 'hostedInvoiceUrl', 'pdfUrl' ) as $key ) {
			if ( ! empty( $payment[ $key ] ) && 0 === strpos( (string) $payment[ $key ], 'https://' ) ) {
				return esc_url_raw( (string) $payment[ $key ] );
			}
		}
		return '';
	}

	/**
	 * Normalize GET /orders/{id}/shipment/label, which answers
	 * { label: { labelUrl, ready, trackingNumber, trackingUrl, carrierName, instructions } }.
	 *
	 * @param array $data Response data.
	 * @return array { url, tracking_number, tracking_url, carrier, instructions }
	 */
	public static function label_from_response( $data ) {
		$label = is_array( $data ) && isset( $data['label'] ) && is_array( $data['label'] ) ? $data['label'] : ( is_array( $data ) ? $data : array() );
		$url   = '';
		foreach ( array( 'labelUrl', 'url' ) as $key ) {
			if ( ! empty( $label[ $key ] ) && 0 === strpos( (string) $label[ $key ], 'https://' ) ) {
				$url = esc_url_raw( (string) $label[ $key ] );
				break;
			}
		}
		if ( isset( $label['ready'] ) && false === $label['ready'] ) {
			$url = '';
		}
		return array(
			'url'             => $url,
			'tracking_number' => isset( $label['trackingNumber'] ) ? sanitize_text_field( (string) $label['trackingNumber'] ) : '',
			'tracking_url'    => isset( $label['trackingUrl'] ) && 0 === strpos( (string) $label['trackingUrl'], 'https://' ) ? esc_url_raw( (string) $label['trackingUrl'] ) : '',
			'carrier'         => isset( $label['carrierName'] ) ? sanitize_text_field( (string) $label['carrierName'] ) : '',
			'instructions'    => isset( $label['instructions'] ) ? sanitize_text_field( (string) $label['instructions'] ) : '',
		);
	}

	/**
	 * Quote total in cents: amount.cents, else quote.totalCents.
	 *
	 * @param array $quote POST /quotes response data.
	 * @return int
	 */
	public static function quote_amount_cents( $quote ) {
		if ( isset( $quote['amount']['cents'] ) && is_numeric( $quote['amount']['cents'] ) ) {
			return (int) $quote['amount']['cents'];
		}
		if ( isset( $quote['quote']['totalCents'] ) && is_numeric( $quote['quote']['totalCents'] ) ) {
			return (int) $quote['quote']['totalCents'];
		}
		return 0;
	}

	public static function money( $cents ) {
		return '$' . number_format( ( (int) $cents ) / 100, 2 );
	}

	/**
	 * Every product needs a catalog compound from this category, compounds
	 * must differ within one order, and every chosen test must apply to every
	 * compound. Returns '' when valid, else a message for the merchant.
	 */
	private function validate_lines( $category_id, $lines, $test_ids ) {
		if ( ! $lines ) {
			return __( 'Choose at least one product to test.', 'gold-standard-analytics-for-woocommerce' );
		}
		$seen = array();
		foreach ( $lines as $line ) {
			$product = wc_get_product( $line['product_id'] );
			if ( ! $product ) {
				return __( 'One of the chosen products no longer exists.', 'gold-standard-analytics-for-woocommerce' );
			}
			$compound = $this->find_item( 'compound', $line['compound'], 'name' );
			if ( '' === $line['compound'] || ! $compound || (string) ( isset( $compound['categoryId'] ) ? $compound['categoryId'] : '' ) !== $category_id ) {
				/* translators: %s: product name */
				return sprintf( __( 'Choose the GSA compound for %s.', 'gold-standard-analytics-for-woocommerce' ), $product->get_name() );
			}
			if ( isset( $seen[ $line['compound'] ] ) ) {
				/* translators: %s: compound name */
				return sprintf( __( 'Two products use %s. One order can test each compound once; order the second batch separately, or use conformity samples for extra vials of the same batch.', 'gold-standard-analytics-for-woocommerce' ), $line['compound'] );
			}
			$seen[ $line['compound'] ] = true;
			$applicable                = array_map(
				static function ( $test ) {
					return isset( $test['id'] ) ? (string) $test['id'] : '';
				},
				$this->catalog->applicable_tests( $category_id, $line['compound'] )
			);
			foreach ( $test_ids as $test_id ) {
				if ( ! in_array( $test_id, $applicable, true ) ) {
					$test = $this->find_item( 'test', $test_id );
					/* translators: 1: test name, 2: compound name */
					return sprintf( __( '%1$s is not offered for %2$s. Untick it, or order that product separately.', 'gold-standard-analytics-for-woocommerce' ), $test ? self::item_label( $test ) : $test_id, $line['compound'] );
				}
			}
		}
		return '';
	}

	private function find_item( $kind, $value, $field = 'id' ) {
		if ( '' === (string) $value ) {
			return null;
		}
		foreach ( $this->catalog->items( $kind ) as $item ) {
			if ( isset( $item[ $field ] ) && (string) $item[ $field ] === (string) $value ) {
				return $item;
			}
		}
		return null;
	}

	/** Catalog items of one kind that belong to a category. */
	private function category_items( $kind, $category_id ) {
		return array_values(
			array_filter(
				$this->catalog->items( $kind ),
				static function ( $item ) use ( $category_id ) {
					if ( isset( $item['categoryIds'] ) && is_array( $item['categoryIds'] ) ) {
						return in_array( $category_id, $item['categoryIds'], true );
					}
					return isset( $item['categoryId'] ) && (string) $item['categoryId'] === $category_id;
				}
			)
		);
	}

	public static function item_label( $item ) {
		foreach ( array( 'label', 'name', 'id' ) as $key ) {
			if ( is_array( $item ) && isset( $item[ $key ] ) && '' !== (string) $item[ $key ] ) {
				return (string) $item[ $key ];
			}
		}
		return '';
	}

	/* ------------------------------- store -------------------------------- */

	public static function orders() {
		$orders = get_option( self::OPTION_ORDERS, array() );
		return is_array( $orders ) ? $orders : array();
	}

	public static function order_record( $gsa_order_id ) {
		$orders = self::orders();
		return isset( $orders[ (string) $gsa_order_id ] ) && is_array( $orders[ (string) $gsa_order_id ] ) ? $orders[ (string) $gsa_order_id ] : null;
	}

	/**
	 * Insert or merge one order record, keyed by GSA order id.
	 *
	 * @param array $record Fields to store.
	 */
	public static function remember_order( $record ) {
		if ( ! is_array( $record ) || empty( $record['gsa_order_id'] ) ) {
			return;
		}
		$id                   = (string) $record['gsa_order_id'];
		$orders               = self::orders();
		$previous             = isset( $orders[ $id ] ) && is_array( $orders[ $id ] ) ? $orders[ $id ] : array();
		$merged               = array_merge(
			$previous,
			array_filter(
				$record,
				static function ( $value ) {
					return null !== $value && '' !== $value;
				}
			)
		);
		$merged['updated_at'] = gmdate( 'c' );
		// Updating keeps the order's position, so the list stays in the order
		// the orders were placed.
		$orders[ $id ] = $merged;
		if ( count( $orders ) > 200 ) {
			$orders = array_slice( $orders, -200, null, true );
		}
		update_option( self::OPTION_ORDERS, $orders, false );
	}

	/**
	 * Apply a GSA order detail (or a status event) to the stored record:
	 * status, payment link and state, tracking.
	 *
	 * @param array $remote Order detail.
	 */
	public static function apply_remote_order( $remote ) {
		if ( ! is_array( $remote ) || empty( $remote['id'] ) || ! self::order_record( (string) $remote['id'] ) ) {
			return;
		}
		$update = array(
			'gsa_order_id' => (string) $remote['id'],
			'status'       => isset( $remote['status'] ) ? sanitize_key( (string) $remote['status'] ) : '',
		);
		if ( ! empty( $remote['orderNumber'] ) ) {
			$update['gsa_order_number'] = sanitize_text_field( (string) $remote['orderNumber'] );
		}
		if ( isset( $remote['payment'] ) && is_array( $remote['payment'] ) ) {
			$update['payment_url']    = self::payment_url( $remote['payment'] );
			$update['payment_status'] = isset( $remote['payment']['status'] ) ? sanitize_key( (string) $remote['payment']['status'] ) : '';
			if ( ! empty( $remote['payment']['paidAt'] ) ) {
				$update['payment_status'] = 'paid';
			}
		}
		if ( isset( $remote['shipment'] ) && is_array( $remote['shipment'] ) ) {
			$shipment                  = $remote['shipment'];
			$update['tracking_number'] = isset( $shipment['trackingNumber'] ) ? sanitize_text_field( (string) $shipment['trackingNumber'] ) : '';
			$update['tracking_url']    = isset( $shipment['trackingUrl'] ) && 0 === strpos( (string) $shipment['trackingUrl'], 'https://' ) ? esc_url_raw( (string) $shipment['trackingUrl'] ) : '';
			$update['carrier']         = isset( $shipment['carrierName'] ) ? sanitize_text_field( (string) $shipment['carrierName'] ) : '';
		}
		self::remember_order( $update );
	}

	/**
	 * One mapping per product in a console order, so each product's
	 * certificate attaches to it (matched by order id and compound).
	 *
	 * @param array  $record   Stored console order.
	 * @param string $quote_id Quote id.
	 */
	public static function map_lines( $record, $quote_id = '' ) {
		foreach ( self::record_lines( $record ) as $index => $line ) {
			$product = wc_get_product( absint( $line['product_id'] ) );
			if ( ! $product ) {
				continue;
			}
			$is_variation = $product->is_type( 'variation' );
			Options::upsert_mapping(
				(string) $record['client_reference'] . '-' . ( $index + 1 ),
				array(
					'wc_order_id'         => 0,
					'wc_item_id'          => 0,
					'product_id'          => $is_variation ? $product->get_parent_id() : $product->get_id(),
					'variation_id'        => $is_variation ? $product->get_id() : 0,
					'target_product_id'   => $product->get_id(),
					'expected_compound'   => sanitize_text_field( (string) $line['compound_name'] ),
					'expected_lot_number' => sanitize_text_field( (string) $line['lot_number'] ),
					'quote_id'            => sanitize_text_field( (string) $quote_id ),
					'gsa_order_id'        => (string) $record['gsa_order_id'],
					'gsa_order_number'    => isset( $record['gsa_order_number'] ) ? (string) $record['gsa_order_number'] : '',
					'status'              => isset( $record['status'] ) ? (string) $record['status'] : 'submitted',
					'source'              => 'console',
					'created_at'          => gmdate( 'c' ),
				)
			);
		}
		self::remember_order(
			array(
				'gsa_order_id' => (string) $record['gsa_order_id'],
				'mapped'       => true,
			)
		);
	}

	/**
	 * Console orders placed with 1.7.x stored no mapping, so their
	 * certificates were never attached. Map them once.
	 */
	public static function backfill_mappings() {
		foreach ( self::orders() as $id => $record ) {
			if ( ! is_array( $record ) || ! empty( $record['mapped'] ) || ( isset( $record['source'] ) && 'wc_order' === $record['source'] ) || empty( $record['client_reference'] ) ) {
				continue;
			}
			$record['gsa_order_id'] = (string) $id;
			self::map_lines( $record );
		}
	}

	/**
	 * Product lines of a stored order; 1.7.x records kept one product at the
	 * top level.
	 *
	 * @param array $record Stored order.
	 * @return array[] { product_id, product_name, compound_name, lot_number }
	 */
	public static function record_lines( $record ) {
		if ( isset( $record['lines'] ) && is_array( $record['lines'] ) ) {
			return array_values( array_filter( $record['lines'], 'is_array' ) );
		}
		if ( ! empty( $record['product_id'] ) ) {
			return array(
				array(
					'product_id'    => absint( $record['product_id'] ),
					'product_name'  => isset( $record['product_name'] ) ? (string) $record['product_name'] : '',
					'compound_name' => isset( $record['compound_name'] ) ? (string) $record['compound_name'] : '',
					'lot_number'    => isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '',
				),
			);
		}
		return array();
	}

	/** Published certificates stored on this order's products for this order. */
	private static function order_certificates( $ref, $record ) {
		$found = array();
		foreach ( self::record_lines( $record ) as $line ) {
			$records = get_post_meta( absint( $line['product_id'] ), Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $coa ) {
				if ( is_array( $coa ) && isset( $coa['status'], $coa['gsa_order_id'] ) && 'published' === $coa['status'] && (string) $coa['gsa_order_id'] === (string) $ref ) {
					$coa['target_product_id']                   = absint( $line['product_id'] );
					$found[ (string) $coa['accession_number'] ] = $coa;
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * Whether a stored order is paid: the payment block says so, or the order
	 * is past the point where payment can still be due.
	 *
	 * @param array $record Stored order.
	 * @return bool
	 */
	public static function is_paid( $record ) {
		$payment = isset( $record['payment_status'] ) ? (string) $record['payment_status'] : '';
		$status  = isset( $record['status'] ) ? (string) $record['status'] : '';
		return in_array( $payment, array( 'paid', 'succeeded', 'complete', 'completed' ), true ) || in_array( $status, array( 'paid', 'completed', 'cancelled' ), true );
	}

	/**
	 * Plain-language order status.
	 *
	 * @param string $status GSA status slug.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'draft'           => __( 'Draft', 'gold-standard-analytics-for-woocommerce' ),
			'submitted'       => __( 'Placed', 'gold-standard-analytics-for-woocommerce' ),
			'created'         => __( 'Placed', 'gold-standard-analytics-for-woocommerce' ),
			'invoice_sent'    => __( 'Awaiting payment', 'gold-standard-analytics-for-woocommerce' ),
			'overdue'         => __( 'Payment overdue', 'gold-standard-analytics-for-woocommerce' ),
			'paid'            => __( 'Paid, label coming', 'gold-standard-analytics-for-woocommerce' ),
			'label_generated' => __( 'Label ready: ship your samples', 'gold-standard-analytics-for-woocommerce' ),
			'in_transit'      => __( 'On the way to the lab', 'gold-standard-analytics-for-woocommerce' ),
			'sample_received' => __( 'Received at the lab', 'gold-standard-analytics-for-woocommerce' ),
			'in_lab'          => __( 'Testing', 'gold-standard-analytics-for-woocommerce' ),
			'reporting'       => __( 'Writing the report', 'gold-standard-analytics-for-woocommerce' ),
			'completed'       => __( 'Results published', 'gold-standard-analytics-for-woocommerce' ),
			'cancelled'       => __( 'Cancelled', 'gold-standard-analytics-for-woocommerce' ),
		);
		$status = (string) $status;
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ( '' !== $status ? ucfirst( str_replace( '_', ' ', $status ) ) : __( 'Unknown', 'gold-standard-analytics-for-woocommerce' ) );
	}

	/* ------------------------------- auth --------------------------------- */

	private function require_capability() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to order testing.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
	}

	private function auth_ref( $action ) {
		$this->require_capability();
		check_admin_referer( $action );
		$ref = isset( $_GET['ref'] ) ? sanitize_text_field( wp_unslash( $_GET['ref'] ) ) : '';
		if ( '' === $ref ) {
			wp_die( esc_html__( 'Missing order reference.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		return $ref;
	}

	private function back_to_form( $category_id, $message ) {
		Admin::queue_notice( 'error', $message );
		wp_safe_redirect( '' !== $category_id ? add_query_arg( 'category', rawurlencode( $category_id ), self::console_url() ) : self::console_url() );
		exit;
	}

	private function redirect_console( $type, $message, $quote_token = '' ) {
		Admin::queue_notice( $type, $message );
		wp_safe_redirect( '' !== $quote_token ? add_query_arg( 'goldstan_quote', $quote_token, self::console_url() ) : self::console_url() );
		exit;
	}
}

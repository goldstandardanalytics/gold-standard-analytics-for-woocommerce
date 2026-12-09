<?php
/**
 * Published COA ingestion, local media persistence, and storefront output.
 *
 * A published certificate reaches a product in one of three ways, in order:
 *  1. Its GSA order was placed from this store (console or order screen), so
 *     a stored mapping names the exact product, compound and lot.
 *  2. The order was placed elsewhere (for example on goldstandardanalytics.com)
 *     and its compound and lot match exactly one product configured for
 *     testing. Lot is required on both sides; a compound alone is not enough,
 *     because merchants also test other brands' products.
 *  3. Otherwise it waits in "Certificates waiting for a product" on the
 *     settings screen, where the merchant attaches it with one click.
 * Signed webhooks deliver certificates as they publish; an hourly poll of the
 * newest results catches anything a webhook missed.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class COA {
	const MAX_PDF_BYTES = 20971520;

	private $api;
	private $orders;
	private $logger;

	public function __construct( API_Client $api, Orders $orders, Logger $logger ) {
		$this->api    = $api;
		$this->orders = $orders;
		$this->logger = $logger;
	}

	public function register_hooks() {
		$settings = Options::settings();
		$position = isset( $settings['panel_position'] ) ? (string) $settings['panel_position'] : 'summary';
		if ( 'tab' === $position ) {
			add_filter( 'woocommerce_product_tabs', array( $this, 'register_product_tab' ) );
		} elseif ( 'none' !== $position ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_frontend_panel' ), 25 );
		}
		// Placement-agnostic render hook used by the [goldstan_coa_panel] shortcode.
		add_action( 'goldstan_render_coa_panel', array( $this, 'render_frontend_panel' ) );
		// Tie each certificate to the product in WooCommerce's own Product markup.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'add_product_certifications' ), 10, 2 );
	}

	public function register_product_tab( $tabs ) {
		$tabs['goldstan_coas'] = array(
			'title'    => $this->panel_heading(),
			'priority' => 45,
			'callback' => array( $this, 'render_frontend_panel' ),
		);
		return $tabs;
	}

	private function panel_heading() {
		$settings = Options::settings();
		return isset( $settings['panel_heading'] ) && '' !== trim( (string) $settings['panel_heading'] )
			? sanitize_text_field( (string) $settings['panel_heading'] )
			: __( 'Certificates of Analysis', 'gold-standard-analytics-for-woocommerce' );
	}

	/**
	 * Fetch an authorized published result, sideload its PDF, and bind it to the
	 * exact product/variation recorded when the GSA order was placed, or to the
	 * one product whose compound and lot match it.
	 *
	 * @param array      $data       Webhook data (coa_id, accession_number, submission_id).
	 * @param array      $aggregate  Webhook aggregate.
	 * @param array|null $prefetched A result summary already read from the API (polling).
	 * @return bool True when the certificate was stored on a product or held for review.
	 */
	public function handle_publication( $data, $aggregate = array(), $prefetched = null ) {
		$data      = is_array( $data ) ? $data : array();
		$aggregate = is_array( $aggregate ) ? $aggregate : array();
		$reference = isset( $data['coa_id'] ) ? (string) $data['coa_id'] : ( isset( $data['accession_number'] ) ? (string) $data['accession_number'] : ( isset( $aggregate['id'] ) ? (string) $aggregate['id'] : '' ) );
		if ( '' === $reference ) {
			throw new API_Exception( esc_html__( 'The COA event did not identify a result.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_COA_EVENT' );
		}

		if ( is_array( $prefetched ) && ! empty( $prefetched['id'] ) ) {
			$result = $prefetched;
		} else {
			$response = $this->api->get_result( $reference );
			$result   = isset( $response['result'] ) && is_array( $response['result'] ) ? $response['result'] : array();
		}
		if ( ! $result || empty( $result['id'] ) || 'published' !== ( isset( $result['status'] ) ? $result['status'] : '' ) ) {
			throw new API_Exception( esc_html__( 'The authorized GSA result is not published.', 'gold-standard-analytics-for-woocommerce' ), 'RESULT_NOT_PUBLISHED' );
		}

		$remote_order_id = isset( $result['orderId'] ) ? (string) $result['orderId'] : ( isset( $data['submission_id'] ) ? (string) $data['submission_id'] : '' );
		$actual_compound = isset( $result['compound'] ) ? (string) $result['compound'] : '';
		$mapping         = '' !== $remote_order_id ? Options::mapping_by_remote_order( $remote_order_id, $actual_compound ) : null;
		if ( ! $mapping && '' !== $remote_order_id ) {
			// A console order placed under 1.7.x has no mapping until it is
			// backfilled; do that now rather than parking its certificate.
			Ordering::backfill_mappings();
			$mapping = Options::mapping_by_remote_order( $remote_order_id, $actual_compound );
		}
		if ( $mapping ) {
			$mapping['match'] = 'order';
		} else {
			$mapping = $this->lot_mapping( $result, $remote_order_id );
		}
		if ( ! $mapping ) {
			// Not from an order this store placed and no single product claims
			// its compound and lot. Keep it for the merchant instead of guessing.
			$this->hold_unmatched( $result, $remote_order_id );
			return false;
		}
		return $this->store_result( $result, $mapping, $remote_order_id );
	}

	/**
	 * Attach a waiting certificate to a product the merchant chose.
	 *
	 * @param string $coa_id     GSA COA id.
	 * @param int    $product_id Product or variation id.
	 * @return bool
	 */
	public function attach_unmatched( $coa_id, $product_id ) {
		$product = wc_get_product( absint( $product_id ) );
		if ( ! $product ) {
			throw new API_Exception( esc_html__( 'Choose a product for this certificate.', 'gold-standard-analytics-for-woocommerce' ), 'PRODUCT_REQUIRED' );
		}
		$response = $this->api->get_result( (string) $coa_id );
		$result   = isset( $response['result'] ) && is_array( $response['result'] ) ? $response['result'] : array();
		if ( ! $result || empty( $result['id'] ) || 'published' !== ( isset( $result['status'] ) ? $result['status'] : '' ) ) {
			throw new API_Exception( esc_html__( 'This certificate is no longer published at Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ), 'RESULT_NOT_PUBLISHED' );
		}
		$remote_order_id = isset( $result['orderId'] ) ? (string) $result['orderId'] : '';
		$mapping         = self::product_mapping( $product, $result, $remote_order_id, 'merchant' );
		$stored          = $this->store_result( $result, $mapping, $remote_order_id );
		Options::remove_unmatched_coa( (string) $result['id'] );
		Options::remove_unmatched_coa( (string) $coa_id );
		Audit::record(
			'coa.attached_by_merchant',
			array(
				'coa_id'     => (string) $result['id'],
				'product_id' => $product->get_id(),
			)
		);
		return $stored;
	}

	/**
	 * Hide a waiting certificate. It stays recorded so polling does not bring
	 * it back; it can still be attached later from the API or a new event.
	 *
	 * @param string $coa_id GSA COA id.
	 */
	public function dismiss_unmatched( $coa_id ) {
		$index = Options::unmatched_coas();
		if ( isset( $index[ (string) $coa_id ] ) ) {
			Options::upsert_unmatched_coa(
				(string) $coa_id,
				array(
					'status'       => 'dismissed',
					'dismissed_at' => gmdate( 'c' ),
				)
			);
		}
	}

	/**
	 * Fallback for missed webhooks: read the newest published results and
	 * process any this store has not seen. Bounded per run so a cron request
	 * never downloads a backlog of PDFs at once.
	 *
	 * @param int $limit   Results to read (max 100).
	 * @param int $max_new Certificates to process per run.
	 * @return int Certificates processed.
	 */
	public function poll_recent( $limit = 50, $max_new = 5 ) {
		// Orders placed under 1.7.x get their mapping before anything is matched.
		Ordering::backfill_mappings();
		$response  = $this->api->list_results( $limit );
		$results   = isset( $response['results'] ) && is_array( $response['results'] ) ? $response['results'] : array();
		$index     = Options::coa_index();
		$waiting   = Options::unmatched_coas();
		$processed = 0;
		foreach ( $results as $summary ) {
			if ( $processed >= max( 1, (int) $max_new ) ) {
				break;
			}
			if ( ! is_array( $summary ) || empty( $summary['id'] ) ) {
				continue;
			}
			$coa_id = (string) $summary['id'];
			if ( isset( $index[ $coa_id ] ) || isset( $waiting[ $coa_id ] ) ) {
				continue;
			}
			++$processed;
			try {
				$this->handle_publication( array( 'coa_id' => $coa_id ), array(), $summary );
			} catch ( \Throwable $error ) {
				// Left unrecorded, so the next run retries it.
				$this->logger->error( 'Polled COA could not be stored.', array( 'code' => $error->getCode() ) );
			}
		}
		// A waiting certificate attaches as soon as its order is mapped to a
		// product (a 1.7.x console order, backfilled above), or, with lot
		// matching on, as soon as the merchant sets the matching lot on a
		// product. Private certificates never attach by lot.
		$by_lot_enabled = Options::feature_enabled( 'auto_attach_lot' );
		foreach ( Options::unmatched_coas() as $coa_id => $entry ) {
			if ( $processed >= max( 1, (int) $max_new ) ) {
				break;
			}
			if ( ! is_array( $entry ) || 'waiting' !== ( isset( $entry['status'] ) ? $entry['status'] : '' ) ) {
				continue;
			}
			$compound = isset( $entry['compound'] ) ? (string) $entry['compound'] : '';
			$by_order = ! empty( $entry['gsa_order_id'] ) && Options::mapping_by_remote_order( (string) $entry['gsa_order_id'], $compound );
			$by_lot   = $by_lot_enabled
				&& ! empty( $entry['is_public'] )
				&& '' !== $compound
				&& ! empty( $entry['lot_number'] )
				&& self::choose_lot_match( self::matchable_lots( $compound ), (string) $entry['lot_number'] );
			if ( ! $by_order && ! $by_lot ) {
				continue;
			}
			++$processed;
			try {
				$this->handle_publication( array( 'coa_id' => (string) $coa_id ) );
			} catch ( \Throwable $error ) {
				$this->logger->error( 'Waiting COA could not be attached.', array( 'code' => $error->getCode() ) );
			}
		}
		return $processed;
	}

	/**
	 * A mapping for a certificate from an order placed outside this store:
	 * exactly one product configured for testing with the same compound and
	 * the same lot. Returns null when the setting is off or the match is not
	 * unique.
	 */
	private function lot_mapping( $result, $remote_order_id ) {
		if ( ! Options::feature_enabled( 'auto_attach_lot' ) ) {
			return null;
		}
		// A certificate the customer kept private is never published on a
		// storefront by a lot match; it waits for the merchant instead.
		if ( empty( $result['isPublic'] ) ) {
			return null;
		}
		$compound = isset( $result['compound'] ) ? (string) $result['compound'] : '';
		$lot      = isset( $result['lotNumber'] ) ? (string) $result['lotNumber'] : '';
		if ( '' === trim( $compound ) || '' === self::lot_key( $lot ) ) {
			return null;
		}
		$product_id = self::choose_lot_match( self::matchable_lots( $compound ), $lot );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		return $product ? self::product_mapping( $product, $result, $remote_order_id, 'lot' ) : null;
	}

	/**
	 * Lots are typed by people on both sides; compare them the way the GSA
	 * account's coverage view does: trimmed, case-insensitive, inner
	 * whitespace collapsed.
	 *
	 * @param string $lot Lot or batch.
	 * @return string
	 */
	public static function lot_key( $lot ) {
		$lot = strtolower( trim( (string) $lot ) );
		return (string) preg_replace( '/\s+/', ' ', $lot );
	}

	/**
	 * The single product whose lot matches, or 0 when none or several do.
	 *
	 * @param array  $lots Product id => configured lot.
	 * @param string $lot  Published lot.
	 * @return int
	 */
	public static function choose_lot_match( $lots, $lot ) {
		$key = self::lot_key( $lot );
		if ( '' === $key ) {
			return 0;
		}
		$matches = array();
		foreach ( (array) $lots as $product_id => $candidate ) {
			if ( self::lot_key( $candidate ) === $key ) {
				$matches[] = absint( $product_id );
			}
		}
		return 1 === count( $matches ) ? $matches[0] : 0;
	}

	/**
	 * Products and variations enabled for testing with this exact compound,
	 * with their configured lot.
	 *
	 * @param string $compound Exact GSA compound name.
	 * @return array Product id => lot ('' when none is set).
	 */
	public static function configured_lots( $compound ) {
		$compound = (string) $compound;
		if ( '' === $compound ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Runs once per published certificate, never on a storefront request.
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => Product::META_ENABLED,
						'value' => 'yes',
					),
					array(
						'key'   => Product::META_COMPOUND,
						'value' => $compound,
					),
				),
			)
		);
		$lots = array();
		foreach ( (array) $ids as $id ) {
			$lots[ absint( $id ) ] = (string) get_post_meta( absint( $id ), Product::META_LOT_NUMBER, true );
		}
		return $lots;
	}

	/**
	 * The configured lots a lot match may attach to: products and variations
	 * shoppers can see (Product::is_storefront_visible). A draft, pending,
	 * private or scheduled product is never matched by lot; its certificate
	 * waits in the list (where the product is still suggested) and attaches on
	 * a later hourly run once the product is published. configured_lots()
	 * keeps every candidate for those merchant-facing suggestions.
	 *
	 * @param string $compound Exact GSA compound name.
	 * @return array Product id => lot.
	 */
	public static function matchable_lots( $compound ) {
		$lots = array();
		foreach ( self::configured_lots( $compound ) as $product_id => $lot ) {
			if ( Product::is_storefront_visible( $product_id ) ) {
				$lots[ $product_id ] = $lot;
			}
		}
		return $lots;
	}

	/**
	 * A mapping that binds a certificate to one product, using the
	 * certificate's own compound and lot as the expected values.
	 */
	private static function product_mapping( $product, $result, $remote_order_id, $matched ) {
		$is_variation = $product->is_type( 'variation' );
		return array(
			'client_reference'    => '',
			'wc_order_id'         => 0,
			'wc_item_id'          => 0,
			'product_id'          => $is_variation ? $product->get_parent_id() : $product->get_id(),
			'variation_id'        => $is_variation ? $product->get_id() : 0,
			'target_product_id'   => $product->get_id(),
			'expected_compound'   => isset( $result['compound'] ) ? (string) $result['compound'] : '',
			'expected_lot_number' => isset( $result['lotNumber'] ) ? (string) $result['lotNumber'] : '',
			'gsa_order_id'        => (string) $remote_order_id,
			'match'               => $matched,
		);
	}

	/**
	 * Record a published certificate no product claimed, with the products
	 * that share its compound as suggestions for the merchant.
	 */
	private function hold_unmatched( $result, $remote_order_id ) {
		$coa_id   = sanitize_text_field( (string) $result['id'] );
		$existing = Options::unmatched_coas();
		$compound = isset( $result['compound'] ) ? (string) $result['compound'] : '';
		Options::upsert_unmatched_coa(
			$coa_id,
			array(
				'accession_number' => sanitize_text_field( (string) ( isset( $result['accessionNumber'] ) ? $result['accessionNumber'] : '' ) ),
				'compound'         => sanitize_text_field( $compound ),
				'lot_number'       => sanitize_text_field( (string) ( isset( $result['lotNumber'] ) ? $result['lotNumber'] : '' ) ),
				'published_at'     => sanitize_text_field( (string) ( isset( $result['publishedAt'] ) ? $result['publishedAt'] : '' ) ),
				'gsa_order_id'     => sanitize_text_field( (string) $remote_order_id ),
				'is_public'        => ! empty( $result['isPublic'] ),
				'candidates'       => array_keys( self::configured_lots( $compound ) ),
				'status'           => isset( $existing[ $coa_id ]['status'] ) ? (string) $existing[ $coa_id ]['status'] : 'waiting',
				'seen_at'          => gmdate( 'c' ),
			)
		);
		$this->logger->info( 'Published COA is waiting for the merchant to choose a product.', array( 'code' => 'unmatched' ) );
	}

	/**
	 * Store a verified certificate on its product: compound and lot checks,
	 * PDF sideload, product record, attachment markers and indexes.
	 */
	private function store_result( $result, $mapping, $remote_order_id ) {
		$target_id = absint( isset( $mapping['target_product_id'] ) ? $mapping['target_product_id'] : 0 );
		if ( ! $target_id ) {
			throw new API_Exception( esc_html__( 'The stored order mapping has no target product.', 'gold-standard-analytics-for-woocommerce' ), 'MAPPING_INVALID' );
		}
		$mapping  = array_merge(
			array(
				'client_reference' => '',
				'wc_order_id'      => 0,
				'wc_item_id'       => 0,
				'product_id'       => $target_id,
				'variation_id'     => 0,
				'match'            => 'order',
			),
			$mapping
		);
		$coa_id   = sanitize_text_field( (string) $result['id'] );
		$records  = get_post_meta( $target_id, Product::META_COAS, true );
		$records  = is_array( $records ) ? $records : array();
		$existing = isset( $records[ $coa_id ] ) && is_array( $records[ $coa_id ] ) ? $records[ $coa_id ] : array();

		$expected_compound = isset( $mapping['expected_compound'] ) ? (string) $mapping['expected_compound'] : '';
		$actual_compound   = isset( $result['compound'] ) ? (string) $result['compound'] : '';
		$expected_lot      = isset( $mapping['expected_lot_number'] ) ? (string) $mapping['expected_lot_number'] : '';
		$actual_lot        = isset( $result['lotNumber'] ) ? (string) $result['lotNumber'] : '';
		$mismatch_reason   = '';
		if ( '' === $expected_compound ) {
			$mismatch_reason = __( 'Expected compound is missing from the stored order mapping.', 'gold-standard-analytics-for-woocommerce' );
		} elseif ( '' === $actual_compound || ! hash_equals( $expected_compound, $actual_compound ) ) {
			$mismatch_reason = __( 'Published compound does not exactly match the submitted product mapping.', 'gold-standard-analytics-for-woocommerce' );
		} elseif ( '' !== $expected_lot && ( '' === $actual_lot || ! hash_equals( $expected_lot, $actual_lot ) ) ) {
			$mismatch_reason = __( 'Published lot or batch does not exactly match the submitted product mapping.', 'gold-standard-analytics-for-woocommerce' );
		}
		if ( '' !== $mismatch_reason ) {
			$this->store_manual_review( $coa_id, $target_id, $mapping, $result, $mismatch_reason, $expected_compound, $actual_compound, $expected_lot, $actual_lot, $records, $existing );
			return true;
		}

		$attachment_id = isset( $existing['attachment_id'] ) ? absint( $existing['attachment_id'] ) : 0;

		if ( ! $attachment_id || ! get_post( $attachment_id ) ) {
			$pdf_url = isset( $result['pdfUrl'] ) ? esc_url_raw( (string) $result['pdfUrl'] ) : '';
			if ( '' === $pdf_url ) {
				throw new API_Exception( esc_html__( 'The published GSA result does not contain a PDF URL.', 'gold-standard-analytics-for-woocommerce' ), 'COA_PDF_MISSING' );
			}
			$attachment_id = $this->sideload_pdf( $pdf_url, $target_id, $result );
		}

		$record             = array(
			'coa_id'            => $coa_id,
			'accession_number'  => sanitize_text_field( (string) ( isset( $result['accessionNumber'] ) ? $result['accessionNumber'] : '' ) ),
			'gsa_order_id'      => sanitize_text_field( $remote_order_id ),
			'client_reference'  => sanitize_text_field( (string) $mapping['client_reference'] ),
			'wc_order_id'       => absint( $mapping['wc_order_id'] ),
			'wc_item_id'        => absint( $mapping['wc_item_id'] ),
			'product_id'        => absint( $mapping['product_id'] ),
			'variation_id'      => absint( $mapping['variation_id'] ),
			'target_product_id' => $target_id,
			'attachment_id'     => $attachment_id,
			'status'            => 'published',
			'match'             => sanitize_key( (string) $mapping['match'] ),
			'is_public'         => ! empty( $result['isPublic'] ),
			'compound'          => sanitize_text_field( (string) ( isset( $result['compound'] ) ? $result['compound'] : '' ) ),
			'lot_number'        => sanitize_text_field( (string) ( isset( $result['lotNumber'] ) ? $result['lotNumber'] : '' ) ),
			'matrix'            => sanitize_text_field( (string) ( isset( $result['matrix'] ) ? $result['matrix'] : '' ) ),
			'purity_percent'    => isset( $result['purityPercent'] ) && is_numeric( $result['purityPercent'] ) ? (float) $result['purityPercent'] : null,
			'published_at'      => sanitize_text_field( (string) ( isset( $result['publishedAt'] ) ? $result['publishedAt'] : gmdate( 'c' ) ) ),
			'updated_at'        => gmdate( 'c' ),
			// Fingerprint of the PDF as the laboratory delivered it, so a
			// changed local copy can be detected (monitoring compares it).
			'pdf_sha256'        => self::file_sha256( $attachment_id ),
		);
		$records[ $coa_id ] = $record;
		update_post_meta( $target_id, Product::META_COAS, $records );
		update_post_meta( $attachment_id, '_goldstan_managed', 'yes' );
		update_post_meta( $attachment_id, '_goldstan_coa_id', $coa_id );
		update_post_meta( $attachment_id, '_goldstan_coa_status', 'published' );
		update_post_meta( $attachment_id, '_goldstan_accession_number', $record['accession_number'] );
		update_post_meta( $attachment_id, '_goldstan_order_id', $remote_order_id );
		update_post_meta( $attachment_id, '_goldstan_client_reference', $record['client_reference'] );
		$this->clear_manual_review( $mapping );
		Options::add_product_id( $target_id );
		Options::upsert_coa_index(
			$coa_id,
			array(
				'target_product_id' => $target_id,
				'attachment_id'     => $attachment_id,
				'accession_number'  => $record['accession_number'],
				'status'            => 'published',
			)
		);
		Options::remove_unmatched_coa( $coa_id );
		Features::sync_verified_tag( $target_id );
		Audit::record(
			'coa.attached',
			array(
				'coa_id'     => $coa_id,
				'accession'  => $record['accession_number'],
				'product_id' => $target_id,
				'match'      => $record['match'],
			)
		);
		$this->logger->info(
			'Published COA stored locally.',
			array(
				'order_id' => $mapping['wc_order_id'],
				'item_id'  => $mapping['wc_item_id'],
			)
		);
		$is_new = empty( $existing ) || ( isset( $existing['status'] ) && 'published' !== $existing['status'] );
		if ( $is_new ) {
			/**
			 * A certificate was published on a product (results posts, late
			 * customer emails, monitoring and third-party automations listen).
			 *
			 * @param array $record     Stored certificate record.
			 * @param int   $product_id Product or variation it is on.
			 */
			do_action( 'goldstan_coa_attached', $record, $target_id );
		}
		return true;
	}

	private function store_manual_review( $coa_id, $target_id, $mapping, $result, $reason, $expected_compound, $actual_compound, $expected_lot, $actual_lot, $records, $existing ) {
		$attachment_id      = isset( $existing['attachment_id'] ) ? absint( $existing['attachment_id'] ) : 0;
		$record             = array(
			'coa_id'              => $coa_id,
			'accession_number'    => sanitize_text_field( (string) ( isset( $result['accessionNumber'] ) ? $result['accessionNumber'] : '' ) ),
			'gsa_order_id'        => sanitize_text_field( (string) ( isset( $mapping['gsa_order_id'] ) ? $mapping['gsa_order_id'] : '' ) ),
			'client_reference'    => sanitize_text_field( (string) $mapping['client_reference'] ),
			'wc_order_id'         => absint( $mapping['wc_order_id'] ),
			'wc_item_id'          => absint( $mapping['wc_item_id'] ),
			'product_id'          => absint( $mapping['product_id'] ),
			'variation_id'        => absint( $mapping['variation_id'] ),
			'target_product_id'   => $target_id,
			'attachment_id'       => $attachment_id,
			'status'              => 'manual_review',
			'review_reason'       => sanitize_text_field( (string) $reason ),
			'expected_compound'   => sanitize_text_field( $expected_compound ),
			'actual_compound'     => sanitize_text_field( $actual_compound ),
			'expected_lot_number' => sanitize_text_field( $expected_lot ),
			'actual_lot_number'   => sanitize_text_field( $actual_lot ),
			'updated_at'          => gmdate( 'c' ),
		);
		$records[ $coa_id ] = $record;
		update_post_meta( $target_id, Product::META_COAS, $records );
		if ( $attachment_id ) {
			update_post_meta( $attachment_id, '_goldstan_coa_status', 'manual_review' );
		}
		Options::add_product_id( $target_id );
		Options::upsert_coa_index(
			$coa_id,
			array(
				'target_product_id' => $target_id,
				'attachment_id'     => $attachment_id,
				'accession_number'  => $record['accession_number'],
				'status'            => 'manual_review',
				'review_reason'     => $record['review_reason'],
			)
		);
		$order = wc_get_order( absint( $mapping['wc_order_id'] ) );
		$item  = $order ? $order->get_item( absint( $mapping['wc_item_id'] ) ) : null;
		if ( $item ) {
			$item->update_meta_data(
				Orders::ITEM_COA_REVIEW,
				array(
					'coa_id'     => $coa_id,
					'reason'     => $record['review_reason'],
					'updated_at' => gmdate( 'c' ),
				)
			);
			$item->save();
		}
		$this->logger->warning(
			'COA held for manual review after mapping mismatch.',
			array(
				'order_id' => $mapping['wc_order_id'],
				'item_id'  => $mapping['wc_item_id'],
				'coa_id'   => $coa_id,
			)
		);
	}

	private function clear_manual_review( $mapping ) {
		$order = wc_get_order( absint( $mapping['wc_order_id'] ) );
		$item  = $order ? $order->get_item( absint( $mapping['wc_item_id'] ) ) : null;
		if ( $item ) {
			$item->delete_meta_data( Orders::ITEM_COA_REVIEW );
			$item->save();
		}
	}

	public function handle_retraction( $data, $aggregate = array() ) {
		$data      = is_array( $data ) ? $data : array();
		$aggregate = is_array( $aggregate ) ? $aggregate : array();
		$coa_id    = isset( $data['coa_id'] ) ? (string) $data['coa_id'] : ( isset( $aggregate['id'] ) ? (string) $aggregate['id'] : '' );
		$accession = isset( $data['accession_number'] ) ? (string) $data['accession_number'] : '';
		$index     = Options::coa_index();
		if ( '' === $coa_id && '' !== $accession ) {
			foreach ( $index as $id => $candidate ) {
				if ( is_array( $candidate ) && isset( $candidate['accession_number'] ) && hash_equals( $accession, (string) $candidate['accession_number'] ) ) {
					$coa_id = (string) $id;
					break;
				}
			}
		}
		if ( '' !== $coa_id ) {
			// A retracted certificate that was still waiting for a product is
			// simply forgotten; nothing was published locally.
			Options::remove_unmatched_coa( $coa_id );
		}
		if ( '' === $coa_id || empty( $index[ $coa_id ]['target_product_id'] ) ) {
			return false;
		}
		$target_id = absint( $index[ $coa_id ]['target_product_id'] );
		$records   = get_post_meta( $target_id, Product::META_COAS, true );
		$records   = is_array( $records ) ? $records : array();
		if ( ! isset( $records[ $coa_id ] ) || ! is_array( $records[ $coa_id ] ) ) {
			return false;
		}

		$retracted_at           = gmdate( 'c' );
		$record                 = $records[ $coa_id ];
		$attachment_id          = isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0;
		$record['status']       = 'retracted';
		$record['retracted_at'] = $retracted_at;
		$record['updated_at']   = $retracted_at;

		// Persist the retraction before filesystem work so the storefront fails
		// closed even when attachment cleanup must be retried.
		if ( $attachment_id ) {
			$record['retracted_attachment_id'] = $attachment_id;
			$record['attachment_disposition']  = 'deletion_pending';
		}
		$this->persist_retraction( $coa_id, $target_id, $record, $records, $index[ $coa_id ] );

		if ( ! $attachment_id ) {
			return true;
		}

		$attachment = get_post( $attachment_id );
		if ( ! $attachment ) {
			$record['attachment_id']          = 0;
			$record['attachment_disposition'] = 'already_missing';
			$this->persist_retraction( $coa_id, $target_id, $record, $records, $index[ $coa_id ] );
			return true;
		}

		$managed_coa_id = (string) get_post_meta( $attachment_id, '_goldstan_coa_id', true );
		$is_managed     = 'attachment' === ( isset( $attachment->post_type ) ? (string) $attachment->post_type : '' )
			&& 'yes' === (string) get_post_meta( $attachment_id, '_goldstan_managed', true )
			&& '' !== $managed_coa_id
			&& hash_equals( $coa_id, $managed_coa_id );

		if ( ! $is_managed ) {
			// Never delete a Media Library item unless both plugin ownership markers
			// identify it as this exact COA. Keep only a private historical ID.
			$record['attachment_id']          = 0;
			$record['attachment_disposition'] = 'retained_unmanaged';
			$this->persist_retraction( $coa_id, $target_id, $record, $records, $index[ $coa_id ] );
			return true;
		}

		update_post_meta( $attachment_id, '_goldstan_coa_status', 'retracted' );
		$deleted = wp_delete_attachment( $attachment_id, true );
		if ( ! $deleted ) {
			$record['attachment_disposition'] = 'deletion_failed';
			// Retain attachment_id so the durable webhook queue can retry cleanup.
			$this->persist_retraction( $coa_id, $target_id, $record, $records, $index[ $coa_id ] );
			throw new API_Exception( esc_html__( 'WordPress could not remove the retracted COA attachment.', 'gold-standard-analytics-for-woocommerce' ), 'COA_ATTACHMENT_DELETE_FAILED' );
		}

		$record['attachment_id']          = 0;
		$record['attachment_disposition'] = 'deleted';
		$this->persist_retraction( $coa_id, $target_id, $record, $records, $index[ $coa_id ] );
		Features::sync_verified_tag( $target_id );
		/**
		 * A certificate was retracted by the laboratory and removed.
		 *
		 * @param string $coa_id     GSA COA id.
		 * @param int    $product_id Product or variation it was on.
		 */
		do_action( 'goldstan_coa_retracted', $coa_id, $target_id );
		return true;
	}

	/**
	 * Store the private retraction history and its lookup index consistently.
	 */
	private function persist_retraction( $coa_id, $target_id, $record, $records, $index_record ) {
		$records[ $coa_id ] = $record;
		update_post_meta( $target_id, Product::META_COAS, $records );
		Options::upsert_coa_index(
			$coa_id,
			array_merge(
				is_array( $index_record ) ? $index_record : array(),
				array(
					'target_product_id'       => $target_id,
					'attachment_id'           => isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0,
					'retracted_attachment_id' => isset( $record['retracted_attachment_id'] ) ? absint( $record['retracted_attachment_id'] ) : 0,
					'status'                  => 'retracted',
					'retracted_at'            => isset( $record['retracted_at'] ) ? $record['retracted_at'] : gmdate( 'c' ),
					'attachment_disposition'  => isset( $record['attachment_disposition'] ) ? $record['attachment_disposition'] : 'not_present',
				)
			)
		);
	}

	private function sideload_pdf( $url, $target_id, $result ) {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			throw new API_Exception( esc_html__( 'The GSA COA URL is not HTTPS.', 'gold-standard-analytics-for-woocommerce' ), 'UNSAFE_COA_URL' );
		}
		$tmp = wp_tempnam( 'gsa-coa.pdf' );
		if ( ! $tmp ) {
			throw new API_Exception( esc_html__( 'WordPress could not allocate a temporary COA file.', 'gold-standard-analytics-for-woocommerce' ), 'TEMP_FILE_ERROR' );
		}
		$headers  = array( 'Accept' => 'application/pdf' );
		$url_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$api_host = strtolower( (string) wp_parse_url( $this->api->base_url(), PHP_URL_HOST ) );
		if ( $url_host && hash_equals( $api_host, $url_host ) ) {
			$headers['Authorization'] = 'Bearer ' . Options::api_key();
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 30,
				'redirection'         => isset( $headers['Authorization'] ) ? 0 : 2,
				'headers'             => $headers,
				'sslverify'           => true,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_PDF_BYTES,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $tmp );
			throw new API_Exception( esc_html__( 'The published COA PDF could not be downloaded.', 'gold-standard-analytics-for-woocommerce' ), 'COA_DOWNLOAD_FAILED' );
		}
		$size = file_exists( $tmp ) ? filesize( $tmp ) : 0;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- A bounded five-byte magic check on a wp_tempnam file avoids loading a PDF of up to 20 MiB into memory.
		$fh = file_exists( $tmp ) ? fopen( $tmp, 'rb' ) : false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read is intentionally bounded to the five-byte PDF signature.
		$magic = $fh ? fread( $fh, 5 ) : '';
		if ( $fh ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the bounded signature-read handle immediately.
			fclose( $fh );
		}
		if ( ! $size || $size > self::MAX_PDF_BYTES || '%PDF-' !== $magic ) {
			wp_delete_file( $tmp );
			throw new API_Exception( esc_html__( 'The downloaded COA was not a valid PDF.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_COA_PDF' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$accession     = isset( $result['accessionNumber'] ) ? sanitize_file_name( (string) $result['accessionNumber'] ) : sanitize_file_name( (string) $result['id'] );
		$file          = array(
			'name'     => self::sideload_file_name( $accession, $result ),
			'tmp_name' => $tmp,
		);
		$attachment_id = media_handle_sideload(
			$file,
			$target_id,
			sprintf( /* translators: %s: COA accession */ __( 'Gold Standard Analytics COA %s', 'gold-standard-analytics-for-woocommerce' ), $accession )
		);
		if ( is_wp_error( $attachment_id ) ) {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			throw new API_Exception( esc_html__( 'WordPress could not store the COA in the Media Library.', 'gold-standard-analytics-for-woocommerce' ), 'COA_SIDELOAD_FAILED' );
		}
		return absint( $attachment_id );
	}

	/**
	 * SHA-256 of an attachment's file, or '' when it cannot be read.
	 *
	 * @param int $attachment_id Attachment.
	 * @return string
	 */
	public static function file_sha256( $attachment_id ) {
		$path = $attachment_id ? get_attached_file( absint( $attachment_id ) ) : '';
		if ( ! $path || ! is_readable( $path ) ) {
			return '';
		}
		$hash = hash_file( 'sha256', $path );
		return is_string( $hash ) ? $hash : '';
	}

	/**
	 * The Media Library file name of a sideloaded certificate. A public one is
	 * named for its accession. A private one (isPublic false: it opens at GSA
	 * only with the key printed on the PDF) also gets a random suffix, so its
	 * copy in wp-content/uploads cannot be fetched by guessing the accession
	 * number. Whether a private certificate from this store's own order shows
	 * on the product page is unchanged (1.8.0: shown, never linked by
	 * accession); lot matching never attaches one.
	 *
	 * @param string $accession Sanitized accession or COA id.
	 * @param array  $result    The published GSA result.
	 * @return string
	 */
	public static function sideload_file_name( $accession, $result ) {
		$private = ! is_array( $result ) || empty( $result['isPublic'] );
		$suffix  = $private ? '-' . strtolower( wp_generate_password( 20, false, false ) ) : '';
		return 'gold-standard-analytics-coa-' . $accession . $suffix . '.pdf';
	}

	/**
	 * Published certificates for a product and, for a variable product, its
	 * variations, newest first. Each record carries display_product_id.
	 *
	 * @param \WC_Product $product Product.
	 * @return array[]
	 */
	public static function published_records_for( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return array();
		}
		$product_ids = array( $product->get_id() );
		if ( $product->is_type( 'variable' ) ) {
			$product_ids = array_merge( $product_ids, $product->get_children() );
		}
		$published = array();
		foreach ( array_unique( array_map( 'absint', $product_ids ) ) as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( is_array( $record ) && isset( $record['status'] ) && 'published' === $record['status'] ) {
					$record['display_product_id'] = $product_id;
					$published[]                  = $record;
				}
			}
		}
		usort(
			$published,
			static function ( $a, $b ) {
				return strcmp( isset( $b['published_at'] ) ? (string) $b['published_at'] : '', isset( $a['published_at'] ) ? (string) $a['published_at'] : '' );
			}
		);
		return $published;
	}

	/**
	 * Add hasCertification to WooCommerce's Product JSON-LD, so search engines
	 * read each certificate as a property of the product it covers.
	 *
	 * @param array       $markup  Product structured data.
	 * @param \WC_Product $product Product.
	 * @return array
	 */
	public function add_product_certifications( $markup, $product ) {
		if ( ! is_array( $markup ) || ! Options::feature_enabled( 'show_coas' ) ) {
			return $markup;
		}
		$nodes = Public_Site::certification_nodes( self::published_records_for( $product ) );
		if ( $nodes ) {
			$markup['hasCertification'] = $nodes;
		}
		return $markup;
	}

	public function render_frontend_panel() {
		$settings = Options::settings();
		if ( empty( $settings['show_coas'] ) ) {
			return;
		}
		global $product;
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$published = self::published_records_for( $product );
		if ( ! $published ) {
			return;
		}
		// Layout, colors and fields follow the Appearance tab (Storefront).
		echo wp_kses( Storefront::panel_html( $product, $published, $settings, $this->panel_heading() ), Kses::allowed() );
		echo wp_kses_post( Public_Site::attribution_html() );
		// The optional "Verified by" link to this product's certificate, only
		// when the merchant turned it on (Attribution). Rendered on the
		// server, so crawlers see it without scripts.
		echo wp_kses( Integration::backlink_html( $settings, $published ), Kses::allowed() );
		echo '</section>';
		// Machine-readable citation of every certificate shown, each credited to
		// the laboratory that issued it. Only a public GSA certificate carries
		// the GSA certificate URL; the plugin never asserts issuance it cannot
		// verify. WooCommerce's Product markup references the same @id.
		$json_ld = Public_Site::certification_json( $published );
		if ( '' !== $json_ld ) {
			wp_print_inline_script_tag( $json_ld, array( 'type' => 'application/ld+json' ) );
		}
	}
}

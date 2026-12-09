<?php
/**
 * Certificates on what the customer keeps: each order line remembers the
 * certificates its product carried when it was bought, and shows them on
 * order emails, the thank-you page, My Account (order view and a "Lab
 * certificates" tab), PDF invoices and packing slips, and as PDF attachments
 * to chosen WooCommerce emails. Every surface is a merchant choice on the
 * "Emails and receipts" tab. Nothing here leaves the store.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Receipts {

	const ITEM_META    = '_goldstan_coas';
	const ENDPOINT     = 'lab-certificates';
	const MAX_PER_ITEM = 5;
	const FLUSH_FLAG   = 'goldstan_flush_rewrite';

	private static $in_email = false;

	public function register_hooks() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'snapshot_line_item' ), 20, 4 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_started' ), 1 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_ended' ), 99 );
		// Shown as order line details, so every surface that prints them picks
		// the certificates up: WooCommerce emails and email customizers, the
		// thank-you and My Account order pages, the admin order screen, and
		// PDF Invoices & Packing Slips.
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'add_formatted_meta' ), 20, 2 );
		add_filter( 'woocommerce_email_attachments', array( $this, 'attach_pdfs' ), 20, 4 );
		add_shortcode( 'goldstan_order_coas', array( $this, 'order_shortcode' ) );
		if ( Experience::enabled( 'account_tab' ) ) {
			add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
			add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
			add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render_account_tab' ) );
		}
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrite' ), 99 );
	}

	/* ------------------------------ snapshot ------------------------------ */

	/**
	 * Remember on the order line which certificates its product showed at
	 * checkout (classic and block checkout both create lines through here).
	 *
	 * @param \WC_Order_Item_Product $item          Line item.
	 * @param string                 $cart_item_key Cart key.
	 * @param array                  $values        Cart item.
	 * @param \WC_Order              $order         Order.
	 */
	public function snapshot_line_item( $item, $cart_item_key, $values, $order ) {
		unset( $cart_item_key, $values, $order );
		if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return;
		}
		$refs = self::refs_for_product_ids( array( $item->get_variation_id(), $item->get_product_id() ) );
		if ( $refs ) {
			$item->add_meta_data( self::ITEM_META, $refs, true );
		}
	}

	/**
	 * Compact references to a product's published certificates: the
	 * variation's own first, then the parent's, newest first.
	 *
	 * @param int[] $product_ids Variation id then product id (0s ignored).
	 * @return array[]
	 */
	public static function refs_for_product_ids( $product_ids ) {
		$refs = array();
		$seen = array();
		foreach ( array_filter( array_map( 'absint', (array) $product_ids ) ) as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			$list    = array();
			foreach ( is_array( $records ) ? $records : array() as $coa_id => $record ) {
				if ( is_array( $record ) && isset( $record['status'] ) && 'published' === $record['status'] ) {
					$record['coa_id'] = isset( $record['coa_id'] ) ? (string) $record['coa_id'] : (string) $coa_id;
					$list[]           = $record;
				}
			}
			usort(
				$list,
				static function ( $a, $b ) {
					return strcmp( isset( $b['published_at'] ) ? (string) $b['published_at'] : '', isset( $a['published_at'] ) ? (string) $a['published_at'] : '' );
				}
			);
			foreach ( $list as $record ) {
				if ( isset( $seen[ $record['coa_id'] ] ) || count( $refs ) >= self::MAX_PER_ITEM ) {
					continue;
				}
				$seen[ $record['coa_id'] ] = true;
				$refs[]                    = self::ref_from_record( $record, $product_id );
			}
		}
		return $refs;
	}

	public static function ref_from_record( $record, $product_id ) {
		$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
		return array(
			'coa_id'     => sanitize_text_field( (string) $record['coa_id'] ),
			'accession'  => sanitize_text_field( isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '' ),
			'compound'   => sanitize_text_field( isset( $record['compound'] ) ? (string) $record['compound'] : '' ),
			'lot'        => sanitize_text_field( isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '' ),
			'lab'        => $is_manual ? sanitize_text_field( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' ) : 'Gold Standard Analytics',
			'source'     => $is_manual ? 'manual' : 'gsa',
			'public'     => Public_Site::is_public_gsa_record( $record ),
			'product_id' => absint( $product_id ),
			'published'  => sanitize_text_field( isset( $record['published_at'] ) ? (string) $record['published_at'] : '' ),
		);
	}

	/**
	 * Certificates for an order line: the checkout snapshot, refreshed so a
	 * certificate retracted since is left out, or the product's current ones
	 * when the line has none (an order created before 2.0, or by hand).
	 *
	 * @param \WC_Order_Item_Product $item Line item.
	 * @return array[] Refs, each with url (certificate page or local PDF) and pdf_path.
	 */
	public static function item_certificates( $item ) {
		if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return array();
		}
		$refs = $item->get_meta( self::ITEM_META, true );
		if ( ! is_array( $refs ) || ! $refs ) {
			$refs = self::refs_for_product_ids( array( $item->get_variation_id(), $item->get_product_id() ) );
		}
		$out = array();
		foreach ( $refs as $ref ) {
			if ( ! is_array( $ref ) || empty( $ref['coa_id'] ) || empty( $ref['product_id'] ) ) {
				continue;
			}
			$records = get_post_meta( absint( $ref['product_id'] ), Product::META_COAS, true );
			$record  = is_array( $records ) && isset( $records[ $ref['coa_id'] ] ) && is_array( $records[ $ref['coa_id'] ] ) ? $records[ $ref['coa_id'] ] : null;
			if ( ! $record || 'published' !== ( isset( $record['status'] ) ? $record['status'] : '' ) ) {
				continue;
			}
			$attachment      = isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0;
			$ref['pdf_url']  = $attachment ? (string) wp_get_attachment_url( $attachment ) : '';
			$ref['pdf_path'] = $attachment ? (string) get_attached_file( $attachment ) : '';
			$ref['page_url'] = ! empty( $ref['public'] ) && '' !== $ref['accession'] ? Public_Site::coa_url( $ref['accession'] ) : '';
			$ref['url']      = '' !== $ref['page_url'] ? $ref['page_url'] : $ref['pdf_url'];
			$ref['label']    = Public_Site::certificate_anchor_text(
				array(
					'accession_number' => $ref['accession'],
					'compound'         => $ref['compound'],
				)
			);
			$out[]           = $ref;
		}
		return $out;
	}

	/**
	 * Every certificate on an order, de-duplicated, with the line name.
	 *
	 * @param \WC_Order $order Order.
	 * @return array[]
	 */
	public static function order_certificates( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return array();
		}
		$found = array();
		foreach ( $order->get_items() as $item ) {
			foreach ( self::item_certificates( $item ) as $ref ) {
				if ( ! isset( $found[ $ref['coa_id'] ] ) ) {
					$ref['item_name']        = $item->get_name();
					$found[ $ref['coa_id'] ] = $ref;
				}
			}
		}
		return array_values( $found );
	}

	/* ------------------------------ surfaces ------------------------------ */

	public static function email_started() {
		self::$in_email = true;
	}

	public static function email_ended() {
		self::$in_email = false;
	}

	public static function in_email() {
		return self::$in_email;
	}

	/**
	 * Which surface is printing order lines right now.
	 *
	 * @return string emails|invoices|admin|pages
	 */
	public static function surface() {
		if ( self::$in_email || did_action( 'woocommerce_email_header' ) > did_action( 'woocommerce_email_footer' ) ) {
			return 'emails';
		}
		if ( did_action( 'wpo_wcpdf_before_document' ) > did_action( 'wpo_wcpdf_after_document' ) ) {
			return 'invoices';
		}
		if ( is_admin() && current_user_can( 'edit_shop_orders' ) ) {
			return 'admin';
		}
		return 'pages';
	}

	/**
	 * Add one "Certificate of analysis" detail per certificate to an order
	 * line, on the surfaces the merchant chose (the admin always sees them).
	 *
	 * @param array          $formatted Formatted meta (objects with key, value, display_key, display_value).
	 * @param \WC_Order_Item $item      Order line.
	 * @return array
	 */
	public function add_formatted_meta( $formatted, $item ) {
		if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return $formatted;
		}
		$surface = self::surface();
		$setting = array(
			'emails'   => 'receipt_emails',
			'invoices' => 'receipt_invoices',
			'pages'    => 'receipt_pages',
		);
		if ( 'admin' !== $surface && ! Experience::enabled( $setting[ $surface ] ) ) {
			return $formatted;
		}
		$refs = self::item_certificates( $item );
		if ( ! $refs ) {
			return $formatted;
		}
		if ( 'pages' === $surface ) {
			Storefront::enqueue();
		}
		$formatted = is_array( $formatted ) ? $formatted : array();
		foreach ( $refs as $ref ) {
			$formatted[ 'goldstan_coa_' . md5( $ref['coa_id'] ) ] = (object) array(
				'key'           => self::ITEM_META,
				'value'         => $ref['accession'],
				'display_key'   => __( 'Certificate of analysis', 'gold-standard-analytics-for-woocommerce' ),
				'display_value' => self::display_value( $ref, 'invoices' === $surface ),
			);
		}
		return $formatted;
	}

	/**
	 * One certificate as order-line detail: the linked certificate, its lot
	 * and, for another lab's certificate, who issued it.
	 *
	 * @param array $ref     Certificate.
	 * @param bool  $printed For a PDF document: spell the address out.
	 * @return string HTML.
	 */
	public static function display_value( $ref, $printed = false ) {
		$parts = array();
		if ( '' !== $ref['url'] ) {
			$parts[] = '<a href="' . esc_url( $ref['url'] ) . '">' . esc_html( '' !== $ref['accession'] ? $ref['accession'] : $ref['label'] ) . '</a>';
		} else {
			$parts[] = esc_html( '' !== $ref['accession'] ? $ref['accession'] : $ref['label'] );
		}
		if ( '' !== $ref['lot'] ) {
			/* translators: %s: lot or batch */
			$parts[] = esc_html( sprintf( __( 'Lot %s', 'gold-standard-analytics-for-woocommerce' ), $ref['lot'] ) );
		}
		if ( 'manual' === $ref['source'] && '' !== $ref['lab'] ) {
			$parts[] = esc_html( $ref['lab'] );
		}
		if ( $printed && '' !== $ref['page_url'] ) {
			$parts[] = esc_html( preg_replace( '#^https?://#', '', $ref['page_url'] ) );
		}
		return implode( ' &middot; ', $parts );
	}

	/**
	 * Certificate links for an order line.
	 *
	 * @param array[] $refs   Certificates (item_certificates()).
	 * @param bool    $inline Inline styles for email clients.
	 * @return string HTML.
	 */
	public static function links_html( $refs, $inline = false ) {
		$style = $inline ? ' style="margin:6px 0 0;font-size:13px;line-height:1.45"' : '';
		$html  = '';
		foreach ( $refs as $ref ) {
			$parts = array();
			if ( '' !== $ref['url'] ) {
				$parts[] = '<a href="' . esc_url( $ref['url'] ) . '">' . esc_html( $ref['label'] ) . '</a>';
			} else {
				$parts[] = esc_html( $ref['label'] );
			}
			if ( '' !== $ref['lot'] ) {
				/* translators: %s: lot or batch */
				$parts[] = esc_html( sprintf( __( 'Lot %s', 'gold-standard-analytics-for-woocommerce' ), $ref['lot'] ) );
			}
			if ( 'manual' === $ref['source'] && '' !== $ref['lab'] ) {
				/* translators: %s: laboratory name */
				$parts[] = esc_html( sprintf( __( 'Issued by %s', 'gold-standard-analytics-for-woocommerce' ), $ref['lab'] ) );
			}
			if ( '' !== $ref['page_url'] && '' !== $ref['pdf_url'] ) {
				$parts[] = '<a href="' . esc_url( $ref['pdf_url'] ) . '">' . esc_html__( 'PDF', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
			}
			$html .= '<p class="gsa-receipt"' . $style . '>' . esc_html__( 'Certificate of analysis:', 'gold-standard-analytics-for-woocommerce' ) . ' ' . implode( ' &middot; ', $parts ) . '</p>';
		}
		return $html;
	}

	public static function plain_line( $ref ) {
		$line = __( 'Certificate of analysis:', 'gold-standard-analytics-for-woocommerce' ) . ' ' . $ref['label'];
		if ( '' !== $ref['lot'] ) {
			/* translators: %s: lot or batch */
			$line .= ' (' . sprintf( __( 'Lot %s', 'gold-standard-analytics-for-woocommerce' ), $ref['lot'] ) . ')';
		}
		if ( '' !== $ref['url'] ) {
			$line .= ' ' . $ref['url'];
		}
		return $line;
	}

	/**
	 * Attach certificate PDFs to the WooCommerce emails the merchant chose,
	 * within the size limit (links are in the email either way).
	 *
	 * @param array  $attachments Paths.
	 * @param string $email_id    Email id.
	 * @param mixed  $object      Order (or other object).
	 * @param mixed  $email       WC_Email.
	 * @return array
	 */
	public function attach_pdfs( $attachments, $email_id, $email_object, $email = null ) {
		unset( $email );
		$attachments = is_array( $attachments ) ? $attachments : array();
		$chosen      = (array) Experience::value( 'attach_to_emails' );
		if ( ! is_a( $email_object, 'WC_Order' ) || ! in_array( (string) $email_id, $chosen, true ) ) {
			return $attachments;
		}
		return array_merge( $attachments, self::pdf_paths( self::order_certificates( $email_object ) ) );
	}

	/**
	 * Local PDF paths for certificates, total size within attach_max_mb.
	 *
	 * @param array[] $refs Certificates.
	 * @return string[]
	 */
	public static function pdf_paths( $refs ) {
		$limit = max( 1, (int) Experience::value( 'attach_max_mb' ) ) * 1024 * 1024;
		$total = 0;
		$paths = array();
		$base  = wp_get_upload_dir();
		$root  = isset( $base['basedir'] ) ? wp_normalize_path( (string) $base['basedir'] ) : '';
		foreach ( $refs as $ref ) {
			$path = isset( $ref['pdf_path'] ) ? wp_normalize_path( (string) $ref['pdf_path'] ) : '';
			// Only files the plugin stored in this site's uploads folder.
			if ( '' === $path || '' === $root || 0 !== strpos( $path, trailingslashit( $root ) ) || ! is_readable( $path ) || '.pdf' !== strtolower( substr( $path, -4 ) ) ) {
				continue;
			}
			$size = (int) filesize( $path );
			if ( $size <= 0 || $total + $size > $limit ) {
				continue;
			}
			$total  += $size;
			$paths[] = $path;
		}
		return $paths;
	}

	/* ------------------------------ shortcode ----------------------------- */

	/**
	 * [goldstan_order_coas] for custom thank-you pages (FunnelKit, CartFlows,
	 * page builders). Shows an order's certificates only to someone who may
	 * see that order: its customer, a shop manager, or a visitor holding the
	 * order key (the thank-you URL's ?key=).
	 *
	 * @param array $atts order_id (optional; read from the thank-you URL).
	 * @return string HTML.
	 */
	public function order_shortcode( $atts ) {
		$atts     = shortcode_atts( array( 'order_id' => 0 ), $atts, 'goldstan_order_coas' );
		$order_id = absint( $atts['order_id'] );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display gated by the order key, as WooCommerce's own thank-you page does.
		if ( ! $order_id ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		}
		if ( ! $order_id && isset( $_GET['order_id'] ) ) {
			$order_id = absint( wp_unslash( $_GET['order_id'] ) );
		}
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order || ! self::may_view_order( $order, $key ) ) {
			return '';
		}
		$refs = self::order_certificates( $order );
		if ( ! $refs ) {
			return '';
		}
		Storefront::enqueue();
		$html = '<div class="gsa-ui gsa-order-coas"><h2>' . esc_html__( 'Lab certificates for your order', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		foreach ( $refs as $ref ) {
			$html .= '<div class="gsa-order-coas__item"><strong>' . esc_html( $ref['item_name'] ) . '</strong>' . self::links_html( array( $ref ) ) . '</div>';
		}
		return $html . '</div>';
	}

	public static function may_view_order( $order, $key = '' ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		$customer = (int) $order->get_customer_id();
		if ( $customer && get_current_user_id() === $customer ) {
			return true;
		}
		return '' !== $key && hash_equals( (string) $order->get_order_key(), (string) $key );
	}

	/* ---------------------------- My Account tab --------------------------- */

	public function add_query_var( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	public function add_menu_item( $items ) {
		$out = array();
		foreach ( $items as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'orders' === $key ) {
				$out[ self::ENDPOINT ] = __( 'Lab certificates', 'gold-standard-analytics-for-woocommerce' );
			}
		}
		if ( ! isset( $out[ self::ENDPOINT ] ) ) {
			$out[ self::ENDPOINT ] = __( 'Lab certificates', 'gold-standard-analytics-for-woocommerce' );
		}
		return $out;
	}

	public function render_account_tab() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		Storefront::enqueue();
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => array( 'wc-processing', 'wc-completed', 'wc-on-hold' ),
				'limit'       => 50,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		$rows   = array();
		foreach ( $orders as $order ) {
			foreach ( self::order_certificates( $order ) as $ref ) {
				if ( ! isset( $rows[ $ref['coa_id'] ] ) ) {
					$ref['order']           = $order;
					$rows[ $ref['coa_id'] ] = $ref;
				}
			}
		}
		echo '<div class="gsa-ui">';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Certificates of analysis for products you buy will appear here.', 'gold-standard-analytics-for-woocommerce' ) . '</p></div>';
			return;
		}
		echo '<table class="shop_table gsa-account-coas"><thead><tr><th>' . esc_html__( 'Product', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Certificate', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Order', 'gold-standard-analytics-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $ref ) {
			$order = $ref['order'];
			echo '<tr><td>' . esc_html( $ref['item_name'] ) . '</td><td>' . wp_kses( self::links_html( array( $ref ) ), Kses::allowed() ) . '</td><td><a href="' . esc_url( $order->get_view_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Flush rewrite rules once after the account tab was switched on or off. */
	public static function maybe_flush_rewrite() {
		if ( get_option( self::FLUSH_FLAG ) ) {
			delete_option( self::FLUSH_FLAG );
			flush_rewrite_rules( false );
		}
	}
}

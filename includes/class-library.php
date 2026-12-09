<?php
/**
 * Store-wide COA library shortcode and the opt-in verification footer badge.
 *
 * [goldstan_coa_library] renders every published certificate the store holds as a
 * single indexable "Lab Results" surface: each entry links the local PDF and
 * the certificate's permanent page in the Gold Standard Analytics public
 * registry, so shoppers (and crawlers) can verify results at the issuing
 * laboratory. Shoppers can search it and filter it by compound and lot, and
 * long libraries are split into pages. [goldstan_coa_badge accession="…"] places a
 * single certificate's "Verified by Gold Standard Analytics" badge anywhere.
 * The footer badge is merchant-consented via settings and is never rendered
 * by default.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Library {

	public function register_hooks() {
		add_shortcode( 'goldstan_coa_library', array( $this, 'render_library' ) );
		add_shortcode( 'goldstan_coa_badge', array( $this, 'render_badge' ) );
		add_action( 'wp_footer', array( $this, 'render_footer_badge' ) );
	}

	/**
	 * All published COA records across the store, newest first. A certificate
	 * on a product shoppers cannot see (draft, pending, private, scheduled, or
	 * a variation of one) is left out, so the library never names it.
	 *
	 * @return array[] Records augmented with target_product_id.
	 */
	private function published_records() {
		$rows = array();
		foreach ( Options::product_ids() as $product_id ) {
			if ( ! Product::is_storefront_visible( $product_id ) ) {
				continue;
			}
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( is_array( $record ) && isset( $record['status'] ) && 'published' === $record['status'] ) {
					$record['target_product_id'] = $product_id;
					$rows[]                      = $record;
				}
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				return strcmp( isset( $b['published_at'] ) ? (string) $b['published_at'] : '', isset( $a['published_at'] ) ? (string) $a['published_at'] : '' );
			}
		);
		return $rows;
	}

	/** GET parameters the library reads; nothing else is taken from the URL. */
	const QUERY_ARGS = array( 'goldstan_q', 'goldstan_compound', 'goldstan_lot', 'goldstan_page' );

	/**
	 * The shopper's search, from the query string, sanitized.
	 *
	 * @return array { q, compound, lot, page }.
	 */
	public static function request_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public, read-only search of published certificates.
		$read    = static function ( $name ) {
			if ( ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
				return '';
			}
			return substr( sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ), 0, 100 );
		};
		$filters = array(
			'q'        => $read( 'goldstan_q' ),
			'compound' => $read( 'goldstan_compound' ),
			'lot'      => $read( 'goldstan_lot' ),
			'page'     => max( 1, absint( $read( 'goldstan_page' ) ) ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return $filters;
	}

	private static function contains( $haystack, $needle ) {
		if ( '' === $needle ) {
			return true;
		}
		return function_exists( 'mb_stripos' ) ? false !== mb_stripos( (string) $haystack, $needle ) : false !== stripos( (string) $haystack, $needle );
	}

	/**
	 * Certificates matching a search. Compound is an exact (case-insensitive)
	 * match, lot a substring, and q searches compound, lot, accession,
	 * laboratory and product name.
	 *
	 * @param array[] $rows    Records (may carry product_name).
	 * @param array   $filters { q, compound, lot }.
	 * @return array[]
	 */
	public static function filter_records( $rows, $filters ) {
		$q        = isset( $filters['q'] ) ? trim( (string) $filters['q'] ) : '';
		$compound = isset( $filters['compound'] ) ? trim( (string) $filters['compound'] ) : '';
		$lot      = isset( $filters['lot'] ) ? trim( (string) $filters['lot'] ) : '';
		$out      = array();
		foreach ( is_array( $rows ) ? $rows : array() as $record ) {
			$record_compound = isset( $record['compound'] ) ? (string) $record['compound'] : '';
			$record_lot      = isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '';
			if ( '' !== $compound && 0 !== strcasecmp( $record_compound, $compound ) ) {
				continue;
			}
			if ( ! self::contains( $record_lot, $lot ) ) {
				continue;
			}
			if ( '' !== $q ) {
				$haystack = implode(
					' ',
					array(
						$record_compound,
						$record_lot,
						isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '',
						isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '',
						isset( $record['product_name'] ) ? (string) $record['product_name'] : '',
					)
				);
				if ( ! self::contains( $haystack, $q ) ) {
					continue;
				}
			}
			$out[] = $record;
		}
		return $out;
	}

	/**
	 * Page bounds for a result count.
	 *
	 * @param int $total    Matching rows.
	 * @param int $per_page Rows per page; 0 shows everything on one page.
	 * @param int $page     Requested page (clamped).
	 * @return array { page, pages, offset, length }.
	 */
	public static function paginate( $total, $per_page, $page ) {
		$total    = max( 0, (int) $total );
		$per_page = max( 0, (int) $per_page );
		if ( 0 === $per_page ) {
			return array(
				'page'   => 1,
				'pages'  => 1,
				'offset' => 0,
				'length' => $total,
			);
		}
		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page  = min( $pages, max( 1, (int) $page ) );
		return array(
			'page'   => $page,
			'pages'  => $pages,
			'offset' => ( $page - 1 ) * $per_page,
			'length' => $per_page,
		);
	}

	/**
	 * [goldstan_coa_library] — the store's certificate library.
	 *
	 * @param array $atts Shortcode attributes: limit (int, default 0 = all),
	 *                    per_page (int, default 25; 0 = one page),
	 *                    search ("yes"/"no", default "yes").
	 * @return string HTML.
	 */
	public function render_library( $atts ) {
		$atts     = shortcode_atts(
			array(
				'limit'    => 0,
				'per_page' => 25,
				'search'   => 'yes',
			),
			$atts,
			'goldstan_coa_library'
		);
		$limit    = absint( $atts['limit'] );
		$per_page = min( 200, absint( $atts['per_page'] ) );
		$search   = ! in_array( strtolower( (string) $atts['search'] ), array( 'no', 'false', '0', 'off' ), true );
		$rows     = $this->published_records();
		if ( $limit > 0 ) {
			$rows = array_slice( $rows, 0, $limit );
		}
		if ( ! $rows ) {
			return '<p class="gsa-coa-library-empty">' . esc_html__( 'No published certificates of analysis yet.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		}

		$settings       = Options::settings();
		$registry_links = ! isset( $settings['registry_links'] ) || ! empty( $settings['registry_links'] );

		$compounds = array();
		foreach ( $rows as $index => $record ) {
			$product                        = wc_get_product( absint( $record['target_product_id'] ) );
			$rows[ $index ]['product_name'] = $product ? $product->get_name() : '';
			if ( ! empty( $record['compound'] ) ) {
				$compounds[ strtolower( (string) $record['compound'] ) ] = (string) $record['compound'];
			}
		}
		natcasesort( $compounds );

		$filters  = $search ? self::request_filters() : array(
			'q'        => '',
			'compound' => '',
			'lot'      => '',
			'page'     => 1,
		);
		$filtered = $search ? self::filter_records( $rows, $filters ) : $rows;
		$bounds   = self::paginate( count( $filtered ), $per_page, $filters['page'] );
		$shown    = array_slice( $filtered, $bounds['offset'], $bounds['length'] );

		$html = '<div class="gsa-coa-library">';
		if ( $search ) {
			$html .= $this->search_form( $filters, $compounds );
		}
		if ( ! $shown ) {
			$html .= '<p class="gsa-coa-library-empty">' . esc_html__( 'No certificates match your search.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		} else {
			$html .= $this->table( $shown, $registry_links );
		}
		if ( $bounds['pages'] > 1 ) {
			$html .= $this->pagination( $filters, $bounds );
		}
		$html .= Public_Site::attribution_html();
		$html .= Integration::backlink_html( $settings, $shown, null, false );
		// Every certificate on the page, each credited to the laboratory that
		// issued it: a merchant's other-lab certificates are theirs to publish,
		// and citing them correctly is what makes the page worth indexing.
		Public_Site::queue_certification_json_ld( $shown );
		$html .= '</div>';
		return $html;
	}

	private function search_form( $filters, $compounds ) {
		$html = '<form class="gsa-coa-library-search" method="get" action="">';
		// Keep the page's own query arguments (plain permalinks use ?page_id=).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Re-emitting the current public query string as hidden fields; every key and value is sanitized and escaped.
		foreach ( $_GET as $name => $value ) {
			$name = sanitize_key( (string) $name );
			if ( '' === $name || in_array( $name, self::QUERY_ARGS, true ) || ! is_scalar( $value ) ) {
				continue;
			}
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( sanitize_text_field( wp_unslash( (string) $value ) ) ) . '">';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$html .= '<label>' . esc_html__( 'Search', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="search" name="goldstan_q" value="' . esc_attr( $filters['q'] ) . '"></label> ';
		if ( $compounds ) {
			$html .= '<label>' . esc_html__( 'Compound', 'gold-standard-analytics-for-woocommerce' ) . ' <select name="goldstan_compound"><option value="">' . esc_html__( 'All', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
			foreach ( $compounds as $compound ) {
				$html .= '<option value="' . esc_attr( $compound ) . '"' . ( 0 === strcasecmp( $compound, $filters['compound'] ) ? ' selected' : '' ) . '>' . esc_html( $compound ) . '</option>';
			}
			$html .= '</select></label> ';
		}
		$html .= '<label>' . esc_html__( 'Lot', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="text" name="goldstan_lot" value="' . esc_attr( $filters['lot'] ) . '" size="12"></label> ';
		$html .= '<button type="submit">' . esc_html__( 'Filter', 'gold-standard-analytics-for-woocommerce' ) . '</button>';
		$html .= '</form>';
		return $html;
	}

	private function pagination( $filters, $bounds ) {
		$keep = array_filter(
			array(
				'goldstan_q'        => $filters['q'],
				'goldstan_compound' => $filters['compound'],
				'goldstan_lot'      => $filters['lot'],
			),
			'strlen'
		);
		$html = '<nav class="gsa-coa-library-pages" aria-label="' . esc_attr__( 'Certificate pages', 'gold-standard-analytics-for-woocommerce' ) . '">';
		for ( $page = 1; $page <= $bounds['pages']; $page++ ) {
			if ( $page === $bounds['page'] ) {
				$html .= '<span aria-current="page">' . esc_html( (string) $page ) . '</span> ';
				continue;
			}
			$url   = add_query_arg( array_merge( $keep, array( 'goldstan_page' => $page > 1 ? $page : false ) ) );
			$html .= '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $page ) . '</a> ';
		}
		return $html . '</nav>';
	}

	private function table( $rows, $registry_links ) {
		$html = '<table class="gsa-coa-library-table"><thead><tr>'
			. '<th>' . esc_html__( 'Certificate', 'gold-standard-analytics-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Product', 'gold-standard-analytics-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Lot', 'gold-standard-analytics-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Laboratory', 'gold-standard-analytics-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Published', 'gold-standard-analytics-for-woocommerce' ) . '</th>'
			. '</tr></thead><tbody>';

		foreach ( $rows as $record ) {
			$accession    = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
			$pdf_url      = wp_get_attachment_url( isset( $record['attachment_id'] ) ? absint( $record['attachment_id'] ) : 0 );
			$product_id   = absint( $record['target_product_id'] );
			$date         = isset( $record['published_at'] ) ? strtotime( (string) $record['published_at'] ) : false;
			$is_manual    = isset( $record['source'] ) && 'manual' === $record['source'];
			$registry_url = ( $registry_links && Public_Site::is_public_gsa_record( $record ) ) ? Public_Site::coa_url( $accession ) : '';
			$label        = Public_Site::certificate_anchor_text( $record );

			// One anchor per certificate: a store's Lab Results page can then be
			// linked to a single certificate rather than the whole table.
			$anchor = '' !== $accession ? ' id="gsa-coa-' . esc_attr( sanitize_html_class( $accession ) ) . '"' : '';
			$html  .= '<tr' . $anchor . '><td>';
			// The certificate's own page at the issuing laboratory is the link;
			// the local PDF is a copy next to it.
			if ( '' !== $registry_url ) {
				$html .= '<a class="gsa-coa-registry-link" href="' . esc_url( $registry_url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
				if ( $pdf_url ) {
					$html .= ' &middot; <a href="' . esc_url( $pdf_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'PDF', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
				}
			} elseif ( $pdf_url ) {
				$html .= '<a href="' . esc_url( $pdf_url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
			} else {
				$html .= esc_html( $label );
			}
			$html .= '</td><td>';
			if ( '' !== (string) $record['product_name'] ) {
				$html .= '<a href="' . esc_url( get_permalink( $product_id ) ) . '">' . esc_html( (string) $record['product_name'] ) . '</a>';
			}
			$html .= '</td><td>' . esc_html( isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '' ) . '</td><td>';
			if ( $is_manual ) {
				$html .= esc_html( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' );
			} else {
				$html .= esc_html__( 'Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' );
			}
			$html .= '</td><td>' . ( $date ? esc_html( wp_date( get_option( 'date_format' ), $date ) ) : '' ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * [goldstan_coa_badge accession="GSA-2026-000001"] — one certificate's
	 * "Verified by Gold Standard Analytics" badge, linking its page in the
	 * public registry. Without an accession on a product page it uses that
	 * product's newest public GSA certificate; otherwise it links the public
	 * lookup. The merchant places it, so it is an ordinary (followed) link.
	 *
	 * @param array $atts Shortcode attributes: accession.
	 * @return string HTML.
	 */
	public function render_badge( $atts ) {
		$atts      = shortcode_atts( array( 'accession' => '' ), $atts, 'goldstan_coa_badge' );
		$accession = strtoupper( trim( sanitize_text_field( (string) $atts['accession'] ) ) );
		if ( '' !== $accession && ! preg_match( '/^[A-Z0-9][A-Z0-9\-]{3,40}$/', $accession ) ) {
			return '';
		}
		$href = '' !== $accession ? Public_Site::coa_url( $accession ) : '';
		if ( '' === $href ) {
			global $product;
			if ( is_a( $product, 'WC_Product' ) ) {
				$href = Integration::first_public_certificate_url( COA::published_records_for( $product ) );
			}
		}
		if ( '' === $href ) {
			$href = Public_Site::lookup_url();
		}
		$site_id = Integration::site_id();
		return '<span class="gsa-coa-badge" data-gsa-badge' . ( '' !== $accession ? ' data-accession="' . esc_attr( $accession ) . '"' : '' ) . '>'
			. '<a href="' . esc_url( $href ) . '"' . ( '' !== $site_id ? ' data-gsa-site="' . esc_attr( $site_id ) . '"' : '' ) . ' class="gsa-verified-link">'
			. esc_html__( 'Verified by Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
			. ( '' !== $accession ? ' <small class="gsa-coa-badge-accession">' . esc_html( $accession ) . '</small>' : '' )
			. '</span>';
	}

	/**
	 * Site-wide verification badge. Strictly opt-in: renders only after the
	 * merchant saved settings with the badge enabled.
	 */
	public function render_footer_badge() {
		$settings = Options::settings();
		if ( empty( $settings['footer_badge'] ) ) {
			return;
		}
		// A link on every page of the store: marked sponsored and nofollow, as
		// search engines ask for template-wide links. Wording and style follow
		// the Growth tab.
		Storefront::enqueue();
		echo wp_kses( '<div class="gsa-ui gsa-verified-badge">' . Storefront::badge_html( Public_Site::lookup_url(), Public_Site::badge_rel(), 'footer' ) . '</div>', Kses::allowed() );
	}
}

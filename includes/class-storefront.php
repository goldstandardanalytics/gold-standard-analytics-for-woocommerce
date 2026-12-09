<?php
/**
 * Storefront rendering for certificates: the product panel in four layouts,
 * colors from presets or the merchant's palette, the buy-box "Lab results"
 * button, the shop-loop chip, badges and the optional PDF viewer.
 *
 * Weight: one stylesheet of a few KB, loaded only on pages that show a
 * certificate, a badge or a library; a script of about 1 KB only when the
 * PDF viewer or the buy-box button needs it. No remote assets, no fonts.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Storefront {

	const STYLE  = 'goldstan-coa';
	const SCRIPT = 'goldstan-coa';

	private static $panel_count = 0;
	private static $inline_done = false;

	public function register_hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ), 20 );
		if ( Experience::enabled( 'buybox_button' ) ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_buybox_button' ), 31 );
		}
		if ( Experience::enabled( 'product_badge' ) ) {
			add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_badge' ), 12 );
		}
		if ( Experience::enabled( 'loop_badge' ) ) {
			add_action( 'woocommerce_after_shop_loop_item_title', array( $this, 'render_loop_badge' ), 6 );
		}
	}

	public function register_assets() {
		wp_register_style( self::STYLE, GOLDSTAN_URL . 'assets/css/coa.css', array(), GOLDSTAN_VERSION );
		wp_register_script(
			self::SCRIPT,
			GOLDSTAN_URL . 'assets/js/coa.js',
			array(),
			GOLDSTAN_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enqueue in the head where we can tell a page needs it; render functions
	 * call enqueue() as a fallback (printed in the footer).
	 */
	public function maybe_enqueue() {
		$needed = false;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			$needed  = $product && ( COA::published_records_for( $product ) || Experience::enabled( 'product_badge' ) );
		} elseif ( Experience::enabled( 'loop_badge' ) && ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) ) {
			$needed = true;
		} elseif ( is_singular() ) {
			$post   = get_post();
			$needed = $post && ( false !== strpos( (string) $post->post_content, '[goldstan_' ) || false !== strpos( (string) $post->post_content, 'wp:gold-standard-analytics/' ) );
		}
		if ( ! $needed && function_exists( 'is_account_page' ) && ( is_account_page() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) ) {
			$needed = Experience::enabled( 'receipt_pages' ) || Experience::enabled( 'account_tab' );
		}
		if ( ! $needed && Options::feature_enabled( 'footer_badge' ) ) {
			$needed = true;
		}
		if ( $needed ) {
			self::enqueue();
		}
	}

	/** Enqueue the stylesheet (and its color variables) once. */
	public static function enqueue( $with_script = false ) {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			wp_register_style( self::STYLE, GOLDSTAN_URL . 'assets/css/coa.css', array(), GOLDSTAN_VERSION );
		}
		wp_enqueue_style( self::STYLE );
		if ( ! self::$inline_done ) {
			self::$inline_done = true;
			wp_add_inline_style( self::STYLE, self::inline_css( Experience::get() ) );
		}
		if ( $with_script ) {
			if ( ! wp_script_is( self::SCRIPT, 'registered' ) ) {
				wp_register_script( self::SCRIPT, GOLDSTAN_URL . 'assets/js/coa.js', array(), GOLDSTAN_VERSION, array( 'in_footer' => true ) );
			}
			if ( ! wp_script_is( self::SCRIPT, 'enqueued' ) ) {
				wp_add_inline_script(
					self::SCRIPT,
					'window.goldstanCoaText=' . wp_json_encode(
						array(
							'open'  => __( 'Open in new tab', 'gold-standard-analytics-for-woocommerce' ),
							'close' => __( 'Close', 'gold-standard-analytics-for-woocommerce' ),
							'pdf'   => __( 'Certificate PDF', 'gold-standard-analytics-for-woocommerce' ),
						)
					) . ';',
					'before'
				);
			}
			wp_enqueue_script( self::SCRIPT );
		}
	}

	/**
	 * The CSS custom properties for the merchant's palette, plus their custom
	 * CSS (already sanitized by Experience::clean_css()).
	 *
	 * @param array $settings Experience settings.
	 * @return string CSS.
	 */
	public static function inline_css( $settings ) {
		$palette = Experience::palette( $settings );
		$radius  = isset( $settings['radius'] ) ? absint( $settings['radius'] ) : 8;
		$vars    = sprintf(
			'--gsa-accent:%1$s;--gsa-accent-text:%2$s;--gsa-surface:%3$s;--gsa-text:%4$s;--gsa-muted:%5$s;--gsa-border:%6$s;--gsa-radius:%7$dpx;',
			$palette['accent'],
			$palette['accent_text'],
			$palette['surface'],
			$palette['text'],
			$palette['muted'],
			$palette['border'],
			$radius
		);
		$css     = '.gsa-ui{' . $vars . '}';
		if ( isset( $settings['dark_mode'] ) && 'auto' === $settings['dark_mode'] ) {
			$dark = Experience::presets()['dark'];
			$css .= sprintf(
				'@media (prefers-color-scheme:dark){.gsa-ui{--gsa-accent:%1$s;--gsa-accent-text:%2$s;--gsa-surface:%3$s;--gsa-text:%4$s;--gsa-muted:%5$s;--gsa-border:%6$s;}}',
				$dark['accent'],
				$dark['accent_text'],
				$dark['surface'],
				$dark['text'],
				$dark['muted'],
				$dark['border']
			);
		}
		if ( ! empty( $settings['custom_css'] ) ) {
			$css .= "\n" . Experience::clean_css( $settings['custom_css'] );
		}
		return $css;
	}

	/* ------------------------------- the panel ------------------------------ */

	/**
	 * The certificate panel for a product.
	 *
	 * @param \WC_Product $product   Product being shown.
	 * @param array[]     $published Published records (COA::published_records_for()).
	 * @param array       $settings  Connection settings (Options::settings()).
	 * @param string      $heading   Panel heading.
	 * @return string HTML.
	 */
	public static function panel_html( $product, $published, $settings, $heading ) {
		$exp            = Experience::get();
		$registry_links = ! isset( $settings['registry_links'] ) || ! empty( $settings['registry_links'] );
		$service_links  = ! empty( $settings['service_links'] );
		$modal          = 'modal' === $exp['pdf_mode'];
		$by_variation   = false;
		foreach ( $published as $record ) {
			if ( isset( $record['display_product_id'] ) && is_object( $product ) && (int) $record['display_product_id'] !== (int) $product->get_id() ) {
				$by_variation = true;
				break;
			}
		}
		// The script switches certificates with the chosen variation.
		self::enqueue( $modal || $by_variation );
		++self::$panel_count;
		$heading_id = 1 === self::$panel_count ? 'gsa-coa-heading' : 'gsa-coa-heading-' . self::$panel_count;
		$classes    = array( 'gsa-ui', 'gsa-coa-panel', 'gsa-coa', 'gsa-coa--' . $exp['layout'], 'gsa-btn--' . $exp['button_style'] );

		$html  = '<section class="' . esc_attr( implode( ' ', $classes ) ) . '"' . ( 1 === self::$panel_count ? ' id="gsa-coas"' : '' ) . ' aria-labelledby="' . esc_attr( $heading_id ) . '">';
		$html .= '<h2 class="gsa-coa__heading" id="' . esc_attr( $heading_id ) . '">' . esc_html( $heading ) . '</h2>';
		$html .= '<ul class="gsa-coa__list">';
		foreach ( $published as $record ) {
			$html .= self::item_html( $record, $product, $exp, $registry_links, $service_links );
		}
		$html .= '</ul>';
		if ( ! empty( $exp['testing_qa'] ) ) {
			$html .= self::testing_qa_html( $product, $published );
		}
		return $html;
	}

	/**
	 * One certificate.
	 *
	 * @param array       $record         Stored record.
	 * @param \WC_Product $product        Product shown.
	 * @param array       $exp            Experience settings.
	 * @param bool        $registry_links Link certificates to their page.
	 * @param bool        $service_links  Link the test-panel explainer.
	 * @return string HTML.
	 */
	public static function item_html( $record, $product, $exp, $registry_links, $service_links ) {
		$accession    = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
		$label        = Public_Site::certificate_anchor_text( $record );
		$date         = isset( $record['published_at'] ) ? strtotime( (string) $record['published_at'] ) : false;
		$is_manual    = isset( $record['source'] ) && 'manual' === $record['source'];
		$is_public    = Public_Site::is_public_gsa_record( $record );
		$registry_url = ( $registry_links && $is_public ) ? Public_Site::coa_url( $accession ) : '';
		$pdf_url      = isset( $record['attachment_id'] ) ? wp_get_attachment_url( absint( $record['attachment_id'] ) ) : '';
		$anchor       = '' !== $accession ? 'gsa-coa-' . sanitize_html_class( $accession ) : '';

		$variation_id = ( isset( $record['display_product_id'] ) && is_object( $product ) && (int) $record['display_product_id'] !== (int) $product->get_id() ) ? absint( $record['display_product_id'] ) : 0;
		$html         = '<li class="gsa-coa__item"' . ( '' !== $anchor ? ' id="' . esc_attr( $anchor ) . '"' : '' ) . ( $variation_id ? ' data-gsa-variation="' . esc_attr( (string) $variation_id ) . '"' : '' ) . '>';
		$html        .= '<div class="gsa-coa__head">';
		if ( ! empty( $exp['show_icon'] ) ) {
			$html .= self::icon( 'doc' );
		}
		$html .= '<div class="gsa-coa__titles">';
		// The certificate's permanent page at the issuing laboratory is the
		// primary link, named for what it is: a citation of the source, so an
		// ordinary followed link.
		if ( '' !== $registry_url ) {
			$html .= '<a class="gsa-coa__title gsa-coa-registry-link" href="' . esc_url( $registry_url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
		} else {
			$html .= '<span class="gsa-coa__title gsa-coa-name">' . esc_html( $label ) . '</span>';
		}
		if ( ! empty( $exp['show_lab'] ) ) {
			if ( $is_manual ) {
				if ( ! empty( $record['lab_name'] ) ) {
					/* translators: %s: laboratory name */
					$html .= '<span class="gsa-coa__issuer gsa-coa-issuer">' . esc_html( sprintf( __( 'Issued by %s', 'gold-standard-analytics-for-woocommerce' ), (string) $record['lab_name'] ) ) . '</span>';
				}
			} else {
				$html .= '<span class="gsa-coa__issuer gsa-coa-issuer">' . esc_html__( 'Issued by Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ) . '</span>';
			}
		}
		$html .= '</div></div>';

		$meta = array();
		if ( ! empty( $exp['show_lot'] ) && ! empty( $record['lot_number'] ) ) {
			$meta[ __( 'Lot', 'gold-standard-analytics-for-woocommerce' ) ] = esc_html( (string) $record['lot_number'] );
		}
		if ( ! empty( $exp['show_purity'] ) && isset( $record['purity_percent'] ) && is_numeric( $record['purity_percent'] ) ) {
			$meta[ __( 'Purity', 'gold-standard-analytics-for-woocommerce' ) ] = esc_html( self::percent( (float) $record['purity_percent'] ) );
		}
		if ( ! empty( $exp['show_date'] ) && $date ) {
			$meta[ __( 'Published', 'gold-standard-analytics-for-woocommerce' ) ] = esc_html( wp_date( get_option( 'date_format' ), $date ) );
		}
		if ( ! empty( $exp['show_tests'] ) && ! $is_manual && ! empty( $record['matrix'] ) ) {
			$service_url = $service_links ? Public_Site::service_url( (string) $record['matrix'] ) : '';
			$matrix      = esc_html( (string) $record['matrix'] );
			$meta[ __( 'Sample type', 'gold-standard-analytics-for-woocommerce' ) ] = '' !== $service_url
				? '<a href="' . esc_url( $service_url ) . '" target="_blank" rel="noopener">' . sprintf( /* translators: %s: sample matrix, e.g. Peptide */ esc_html__( '%s testing', 'gold-standard-analytics-for-woocommerce' ), $matrix ) . '</a>'
				: $matrix;
		}
		if ( $meta ) {
			$html .= '<dl class="gsa-coa__meta">';
			foreach ( $meta as $term => $value ) {
				// $value is escaped above (esc_html or a built, escaped link).
				$html .= '<div><dt>' . esc_html( $term ) . '</dt><dd>' . $value . '</dd></div>';
			}
			$html .= '</dl>';
		}

		$actions = '';
		if ( ! empty( $exp['show_pdf'] ) && $pdf_url ) {
			$attrs    = 'tab' === $exp['pdf_mode'] ? ' target="_blank" rel="noopener"' : ( 'download' === $exp['pdf_mode'] ? ' download' : ' target="_blank" rel="noopener" data-gsa-pdf' );
			$actions .= '<a class="gsa-btn gsa-btn--primary" href="' . esc_url( $pdf_url ) . '"' . $attrs . '>' . esc_html__( 'View PDF', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
		}
		if ( ! empty( $exp['show_verify'] ) && $registry_links && ! $is_manual ) {
			if ( $is_public ) {
				$actions .= '<a class="gsa-btn gsa-btn--ghost" href="' . esc_url( Public_Site::lookup_url( $accession ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Verify', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
			} elseif ( ! empty( $exp['verify_private'] ) ) {
				// A private certificate opens with the key printed on its PDF;
				// the lookup page is where a shopper enters it.
				$actions .= '<a class="gsa-btn gsa-btn--ghost" href="' . esc_url( Public_Site::lookup_url() ) . '" target="_blank" rel="noopener" title="' . esc_attr__( 'Enter the verification key printed on the certificate', 'gold-standard-analytics-for-woocommerce' ) . '">' . esc_html__( 'Verify with key', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
			}
		}
		if ( '' !== $actions ) {
			$html .= '<div class="gsa-coa__actions">' . $actions . '</div>';
		}
		if ( isset( $record['display_product_id'] ) && is_object( $product ) && (int) $record['display_product_id'] !== (int) $product->get_id() ) {
			$variation = wc_get_product( absint( $record['display_product_id'] ) );
			if ( $variation ) {
				$html .= '<p class="gsa-coa__variation">' . esc_html( $variation->get_name() ) . '</p>';
			}
		}
		return $html . '</li>';
	}

	/**
	 * Short questions and answers drawn from the certificate itself, so search
	 * and answer engines read who tested the product, what was found, and how
	 * to verify it. Plain HTML (details/summary), no script.
	 *
	 * @param \WC_Product $product   Product.
	 * @param array[]     $published Published records, newest first.
	 * @return string HTML.
	 */
	public static function testing_qa_html( $product, $published ) {
		$record = null;
		foreach ( $published as $candidate ) {
			if ( ! isset( $candidate['source'] ) || 'manual' !== $candidate['source'] ) {
				$record = $candidate;
				break;
			}
		}
		if ( ! $record && $published ) {
			$record = $published[0];
		}
		if ( ! $record || ! is_object( $product ) ) {
			return '';
		}
		$name      = $product->get_name();
		$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
		$lab       = $is_manual ? ( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' ) : 'Gold Standard Analytics';
		$accession = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
		$lot       = isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '';
		$date      = isset( $record['published_at'] ) ? strtotime( (string) $record['published_at'] ) : false;
		$qa        = array();

		if ( '' !== $lab ) {
			$answer = $is_manual
				/* translators: 1: product name, 2: laboratory name */
				? sprintf( __( 'Yes. %1$s has a certificate of analysis issued by %2$s.', 'gold-standard-analytics-for-woocommerce' ), $name, $lab )
				/* translators: %s: product name */
				: sprintf( __( 'Yes. %s was tested by Gold Standard Analytics, an independent analytical laboratory in Houston, Texas.', 'gold-standard-analytics-for-woocommerce' ), $name );
			if ( '' !== $lot ) {
				/* translators: %s: lot number */
				$answer .= ' ' . sprintf( __( 'The certificate covers lot %s.', 'gold-standard-analytics-for-woocommerce' ), $lot );
			}
			if ( $date ) {
				/* translators: %s: date */
				$answer .= ' ' . sprintf( __( 'It was published on %s.', 'gold-standard-analytics-for-woocommerce' ), wp_date( get_option( 'date_format' ), $date ) );
			}
			/* translators: %s: product name */
			$qa[] = array( sprintf( __( 'Is %s third-party lab tested?', 'gold-standard-analytics-for-woocommerce' ), $name ), esc_html( $answer ) );
		}
		if ( isset( $record['purity_percent'] ) && is_numeric( $record['purity_percent'] ) ) {
			$qa[] = array(
				__( 'What purity did the laboratory report?', 'gold-standard-analytics-for-woocommerce' ),
				/* translators: 1: purity percent, 2: accession number */
				esc_html( sprintf( __( 'The certificate reports a purity of %1$s (certificate %2$s).', 'gold-standard-analytics-for-woocommerce' ), self::percent( (float) $record['purity_percent'] ), '' !== $accession ? $accession : __( 'on file', 'gold-standard-analytics-for-woocommerce' ) ) ),
			);
		}
		if ( ! $is_manual && '' !== $accession ) {
			$answer = Public_Site::is_public_gsa_record( $record )
				/* translators: 1: link to the certificate page */
				? sprintf( esc_html__( 'Open the certificate at the laboratory: %1$s. The page shows the same results as the PDF, signed by the laboratory.', 'gold-standard-analytics-for-woocommerce' ), '<a href="' . esc_url( Public_Site::coa_url( $accession ) ) . '" target="_blank" rel="noopener">' . esc_html( $accession ) . '</a>' )
				/* translators: 1: link to the verification page */
				: sprintf( esc_html__( 'Enter the verification key printed on the certificate at %1$s.', 'gold-standard-analytics-for-woocommerce' ), '<a href="' . esc_url( Public_Site::lookup_url() ) . '" target="_blank" rel="noopener">goldstandardanalytics.com/verify</a>' );
			$qa[] = array( __( 'How can I verify this certificate?', 'gold-standard-analytics-for-woocommerce' ), $answer );
		}
		if ( ! $qa ) {
			return '';
		}
		$html = '<div class="gsa-coa__qa">';
		foreach ( $qa as $pair ) {
			// Answers are escaped above; links are built from escaped parts.
			$html .= '<details><summary>' . esc_html( $pair[0] ) . '</summary><p>' . $pair[1] . '</p></details>';
		}
		return $html . '</div>';
	}

	/* ------------------------------- extras -------------------------------- */

	/** "Lab results" button under add to cart: jumps to (or opens) the panel. */
	public function render_buybox_button() {
		global $product;
		if ( ! is_a( $product, 'WC_Product' ) || ! Options::feature_enabled( 'show_coas' ) ) {
			return;
		}
		$records = COA::published_records_for( $product );
		if ( ! $records ) {
			return;
		}
		$settings = Options::settings();
		$in_tab   = isset( $settings['panel_position'] ) && 'tab' === $settings['panel_position'];
		self::enqueue( $in_tab );
		$count = count( $records );
		/* translators: %d: number of certificates */
		$label = sprintf( _n( 'View lab results (%d certificate)', 'View lab results (%d certificates)', $count, 'gold-standard-analytics-for-woocommerce' ), $count );
		$href  = $in_tab ? '#tab-goldstan_coas' : '#gsa-coas';
		$exp   = Experience::get();
		$html  = '<p class="gsa-ui gsa-buybox gsa-btn--' . esc_attr( $exp['button_style'] ) . '"><a class="gsa-btn gsa-btn--primary gsa-buybox__btn" href="' . esc_attr( $href ) . '"' . ( $in_tab ? ' data-gsa-open-tab="goldstan_coas"' : '' ) . '>';
		$html .= self::icon( 'shield' ) . '<span>' . esc_html( $label ) . '</span></a></p>';
		echo wp_kses( $html, Kses::allowed() );
	}

	/**
	 * Badge near the price linking this product's own certificate at the
	 * laboratory. A citation of this product's certificate, so a normal link;
	 * merchant opt-in (Growth tab).
	 */
	public function render_product_badge() {
		global $product;
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		$records = COA::published_records_for( $product );
		$href    = Integration::first_public_certificate_url( $records );
		if ( '' === $href ) {
			return;
		}
		self::enqueue();
		echo wp_kses( self::badge_html( $href, '', 'product' ), Kses::allowed() );
	}

	/** "Lab tested" chip on shop and category product cards (text only: the card is already a link). */
	public function render_loop_badge() {
		global $product;
		if ( ! is_a( $product, 'WC_Product' ) || ! COA::published_records_for( $product ) ) {
			return;
		}
		self::enqueue();
		$text = (string) Experience::value( 'loop_badge_text' );
		$text = '' !== $text ? $text : __( 'Lab tested', 'gold-standard-analytics-for-woocommerce' );
		echo wp_kses( '<span class="gsa-ui gsa-chip">' . self::icon( 'check' ) . esc_html( $text ) . '</span>', Kses::allowed() );
	}

	/**
	 * A badge link in the merchant's chosen wording and style.
	 *
	 * @param string $href      Destination.
	 * @param string $rel       rel attribute ('' for an ordinary link).
	 * @param string $context   product|footer|shortcode (CSS hook).
	 * @param string $accession Optional accession shown under the label.
	 * @return string HTML.
	 */
	public static function badge_html( $href, $rel = '', $context = 'shortcode', $accession = '' ) {
		$exp     = Experience::get();
		$site_id = Integration::site_id();
		$style   = in_array( $exp['badge_style'], array( 'pill', 'seal', 'text' ), true ) ? $exp['badge_style'] : 'pill';
		return '<span class="gsa-ui gsa-badge gsa-badge--' . esc_attr( $style ) . ' gsa-badge--' . esc_attr( sanitize_html_class( $context ) ) . '" data-gsa-badge>'
			. '<a href="' . esc_url( $href ) . '"' . ( '' !== $rel ? ' rel="' . esc_attr( $rel ) . '"' : '' ) . ( '' !== $site_id ? ' data-gsa-site="' . esc_attr( $site_id ) . '"' : '' ) . ' class="gsa-verified-link" target="_blank">'
			. ( 'text' !== $style ? self::icon( 'shield' ) : '' )
			. '<span class="gsa-badge__label">' . esc_html( Experience::badge_label() ) . '</span>'
			. ( '' !== $accession ? '<small class="gsa-badge__id gsa-coa-badge-accession">' . esc_html( $accession ) . '</small>' : '' )
			. '</a></span>';
	}

	/** Inline icons (no icon font, no requests). */
	public static function icon( $name ) {
		$paths = array(
			'doc'    => '<path d="M7 3h7l5 5v13H7z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M14 3v5h5M10 13h6M10 17h6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>',
			'shield' => '<path d="M12 3l7 3v5c0 4.5-3 8.3-7 10-4-1.7-7-5.5-7-10V6z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M8.8 12.2l2.2 2.2 4.3-4.6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
			'check'  => '<path d="M5 12.5l4 4 10-10" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
		);
		$path  = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['doc'];
		return '<svg class="gsa-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">' . $path . '</svg>';
	}

	/** 99.214 -> "99.21%", 100 -> "100%". */
	public static function percent( $value ) {
		$value = round( (float) $value, 2 );
		$text  = rtrim( rtrim( number_format_i18n( $value, 2 ), '0' ), '.,' );
		return $text . '%';
	}
}

<?php
/**
 * Growth features the merchant turns on (Growth tab): a results post for
 * each new public certificate (a draft for review by default), a one-click
 * "Lab results" page, and the trust badge in the merchant's chosen wording.
 *
 * Results posts are written from the certificate itself (product, compound,
 * lot, purity, date, the laboratory and how to verify it), so each one is
 * different and says something true and useful. They cite the certificate's
 * page at the laboratory, which is where the results live. They are always
 * drafts: the plugin never publishes a post, and its links to the laboratory
 * carry rel="nofollow" until the merchant edits them (an automated link from
 * many sites is what search engines discount, and penalize).
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Growth {

	const POST_META   = '_goldstan_results_accession';
	const NONCE_PAGE  = 'goldstan_create_results_page';
	const OPTION_PAGE = 'goldstan_results_page_id';

	public function register_hooks() {
		add_action( 'goldstan_coa_attached', array( $this, 'maybe_create_results_post' ), 30, 2 );
		add_shortcode( 'goldstan_trust_badge', array( $this, 'trust_badge_shortcode' ) );
		add_action( 'admin_post_' . self::NONCE_PAGE, array( $this, 'create_results_page' ) );
	}

	/* ---------------------------- results posts ---------------------------- */

	/**
	 * @param array $record     Certificate record.
	 * @param int   $product_id Product or variation.
	 * @return int Post id, or 0.
	 */
	public function maybe_create_results_post( $record, $product_id ) {
		$mode = (string) Experience::value( 'results_posts' );
		if ( 'draft' !== $mode || ! Public_Site::is_public_gsa_record( $record ) ) {
			return 0;
		}
		$product = wc_get_product( absint( $product_id ) );
		if ( ! $product ) {
			return 0;
		}
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $parent || ! Product::is_storefront_visible( $parent->get_id() ) ) {
			return 0;
		}
		$accession = (string) $record['accession_number'];
		$existing  = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Once per published certificate.
				'meta_key'       => self::POST_META,
				'meta_value'     => $accession, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Once per published certificate, to avoid a duplicate draft.
			)
		);
		if ( $existing ) {
			return 0;
		}
		$post = self::build_post( $record, $parent, $product );
		$id   = wp_insert_post(
			array(
				'post_type'     => 'post',
				// Always a draft: the merchant reviews, edits and publishes.
				'post_status'   => 'draft',
				'post_title'    => $post['title'],
				'post_excerpt'  => $post['excerpt'],
				'post_content'  => $post['content'],
				'post_author'   => self::author_id(),
				'post_category' => array( self::category_id() ),
				'meta_input'    => array( self::POST_META => $accession ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		Audit::record(
			'growth.results_post',
			array(
				'post_id'   => (int) $id,
				'accession' => $accession,
				'status'    => $mode,
			)
		);
		return (int) $id;
	}

	/**
	 * Title, excerpt and block content for a results post.
	 *
	 * @param array       $record  Certificate.
	 * @param \WC_Product $parent  Product shown in the shop.
	 * @param \WC_Product $product Product or variation the certificate is on.
	 * @return array title, excerpt, content.
	 */
	public static function build_post( $record, $parent_product, $product ) {
		$name      = $parent_product->get_name();
		$compound  = isset( $record['compound'] ) && '' !== $record['compound'] ? (string) $record['compound'] : $name;
		$lot       = isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '';
		$accession = (string) $record['accession_number'];
		$purity    = isset( $record['purity_percent'] ) && is_numeric( $record['purity_percent'] ) ? Storefront::percent( (float) $record['purity_percent'] ) : '';
		$date      = ! empty( $record['published_at'] ) ? wp_date( get_option( 'date_format' ), strtotime( (string) $record['published_at'] ) ) : wp_date( get_option( 'date_format' ) );
		$coa_url   = Public_Site::coa_url( $accession );
		$verify    = Public_Site::lookup_url();
		$service   = ! empty( $record['matrix'] ) ? Public_Site::service_url( (string) $record['matrix'] ) : '';
		$link      = get_permalink( $parent_product->get_id() );

		$title = '' !== $lot
			/* translators: 1: product name, 2: lot number */
			? sprintf( __( '%1$s lab results: lot %2$s tested by Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ), $name, $lot )
			/* translators: %s: product name */
			: sprintf( __( '%s lab results from Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ), $name );

		$intro = '' !== $purity
			/* translators: 1: product name, 2: compound, 3: purity, 4: date */
			? sprintf( __( 'We sent %1$s to Gold Standard Analytics, an independent analytical laboratory in Houston, Texas. The certificate of analysis for %2$s reports a purity of %3$s and was published on %4$s.', 'gold-standard-analytics-for-woocommerce' ), $name, $compound, $purity, $date )
			/* translators: 1: product name, 2: compound, 3: date */
			: sprintf( __( 'We sent %1$s to Gold Standard Analytics, an independent analytical laboratory in Houston, Texas. The certificate of analysis for %2$s was published on %3$s.', 'gold-standard-analytics-for-woocommerce' ), $name, $compound, $date );

		$rows = array(
			array( __( 'Product', 'gold-standard-analytics-for-woocommerce' ), esc_html( $product->get_name() ) ),
			array( __( 'Compound', 'gold-standard-analytics-for-woocommerce' ), esc_html( $compound ) ),
		);
		if ( '' !== $lot ) {
			$rows[] = array( __( 'Lot', 'gold-standard-analytics-for-woocommerce' ), esc_html( $lot ) );
		}
		if ( '' !== $purity ) {
			$rows[] = array( __( 'Purity reported', 'gold-standard-analytics-for-woocommerce' ), esc_html( $purity ) );
		}
		if ( ! empty( $record['matrix'] ) ) {
			$rows[] = array( __( 'Sample type', 'gold-standard-analytics-for-woocommerce' ), esc_html( (string) $record['matrix'] ) );
		}
		$rows[] = array( __( 'Laboratory', 'gold-standard-analytics-for-woocommerce' ), 'Gold Standard Analytics' );
		$rows[] = array( __( 'Certificate', 'gold-standard-analytics-for-woocommerce' ), '<a href="' . esc_url( $coa_url ) . '" rel="nofollow">' . esc_html( $accession ) . '</a>' );
		$rows[] = array( __( 'Published', 'gold-standard-analytics-for-woocommerce' ), esc_html( $date ) );

		$table = '<figure class="wp-block-table"><table><tbody>';
		foreach ( $rows as $row ) {
			$table .= '<tr><th>' . esc_html( $row[0] ) . '</th><td>' . $row[1] . '</td></tr>';
		}
		$table .= '</tbody></table></figure>';

		$p = static function ( $html ) {
			return "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->\n\n";
		};
		$h = static function ( $text ) {
			return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $text ) . "</h2>\n<!-- /wp:heading -->\n\n";
		};

		$content  = $p( esc_html( $intro ) );
		$content .= $h( __( 'Results at a glance', 'gold-standard-analytics-for-woocommerce' ) );
		$content .= "<!-- wp:table -->\n" . $table . "\n<!-- /wp:table -->\n\n";
		$content .= $h( __( 'Read the full certificate', 'gold-standard-analytics-for-woocommerce' ) );
		$content .= $p(
			sprintf(
				/* translators: 1: linked certificate name, 2: linked verification page */
				esc_html__( 'The complete results, with the methods and the signature of the laboratory, are on the certificate page: %1$s. Anyone can check it there without an account, or enter the verification key printed on the PDF at %2$s.', 'gold-standard-analytics-for-woocommerce' ),
				'<a href="' . esc_url( $coa_url ) . '" rel="nofollow">' . esc_html( Public_Site::certificate_anchor_text( $record ) ) . '</a>',
				'<a href="' . esc_url( $verify ) . '" rel="nofollow">goldstandardanalytics.com/verify</a>'
			)
		);
		if ( '' !== $service ) {
			$content .= $p(
				sprintf(
					/* translators: %s: linked service page */
					esc_html__( 'What the laboratory tests for this kind of sample: %s.', 'gold-standard-analytics-for-woocommerce' ),
					'<a href="' . esc_url( $service ) . '" rel="nofollow">' . esc_html( sprintf( /* translators: %s: sample type */ __( '%s testing at Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ), (string) $record['matrix'] ) ) . '</a>'
				)
			);
		}
		$content .= $h( __( 'Why we test', 'gold-standard-analytics-for-woocommerce' ) );
		$content .= $p( esc_html__( 'Independent testing shows what is in the vial, by lot, from a laboratory that has nothing to sell you. Every certificate we publish is shown on its product page and in our lab results.', 'gold-standard-analytics-for-woocommerce' ) );
		if ( $link ) {
			$content .= "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"" . esc_url( $link ) . '">' . esc_html( sprintf( /* translators: %s: product name */ __( 'View %s', 'gold-standard-analytics-for-woocommerce' ), $name ) ) . "</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->\n";
		}

		$excerpt = '' !== $purity
			/* translators: 1: product, 2: purity, 3: accession */
			? sprintf( __( 'Independent lab results for %1$s: %2$s purity reported on certificate %3$s from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ), $name, $purity, $accession )
			/* translators: 1: product, 2: accession */
			: sprintf( __( 'Independent lab results for %1$s: certificate %2$s from Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ), $name, $accession );

		return array(
			'title'   => $title,
			'excerpt' => $excerpt,
			'content' => $content,
		);
	}

	private static function category_id() {
		$name = (string) Experience::value( 'results_category' );
		$name = '' !== $name ? $name : 'Lab Results';
		$term = get_term_by( 'name', $name, 'category' );
		if ( $term && ! is_wp_error( $term ) ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( $name, 'category' );
		return is_wp_error( $created ) ? (int) get_option( 'default_category' ) : (int) $created['term_id'];
	}

	private static function author_id() {
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'fields'  => 'ID',
				'orderby' => 'ID',
			)
		);
		return $admins ? (int) $admins[0] : 0;
	}

	/* --------------------------- Lab results page -------------------------- */

	/** One click: a published "Lab results" page holding the COA library block. */
	public function create_results_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'You do not have permission to create pages.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_PAGE );
		$existing = absint( get_option( self::OPTION_PAGE, 0 ) );
		if ( $existing && 'page' === get_post_type( $existing ) && 'trash' !== get_post_status( $existing ) ) {
			wp_safe_redirect( get_edit_post_link( $existing, 'raw' ) );
			exit;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Lab results', 'gold-standard-analytics-for-woocommerce' ),
				'post_name'    => 'lab-results',
				'post_content' => "<!-- wp:paragraph -->\n<p>" . esc_html__( 'Every certificate of analysis for our products, by lot. Each one links to its page at the laboratory that issued it, where you can check it yourself.', 'gold-standard-analytics-for-woocommerce' ) . "</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:gold-standard-analytics/coa-library /-->\n",
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			Admin::queue_notice( 'error', $id->get_error_message() );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::PAGE_SLUG . '&tab=growth' ) );
			exit;
		}
		update_option( self::OPTION_PAGE, (int) $id, false );
		Admin::queue_notice( 'success', __( 'Lab results page created and published.', 'gold-standard-analytics-for-woocommerce' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::PAGE_SLUG . '&tab=growth' ) );
		exit;
	}

	/* ------------------------------ trust badge ---------------------------- */

	/**
	 * [goldstan_trust_badge] — "Verified by Gold Standard Analytics" (or the
	 * wording chosen on the Growth tab). On a product page it links that
	 * product's certificate; elsewhere the verification page. rel="nofollow"
	 * or "sponsored" can be set by the merchant: [goldstan_trust_badge rel="nofollow"].
	 *
	 * @param array $atts accession, rel.
	 * @return string HTML.
	 */
	public function trust_badge_shortcode( $atts ) {
		$atts      = shortcode_atts(
			array(
				'accession' => '',
				'rel'       => '',
			),
			$atts,
			'goldstan_trust_badge'
		);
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
		Storefront::enqueue();
		return Storefront::badge_html( $href, self::clean_rel( $atts['rel'] ), 'shortcode', $accession );
	}

	/** Allowed rel values for merchant-placed badges. */
	public static function clean_rel( $rel ) {
		$allowed = array( 'nofollow', 'sponsored', 'noopener' );
		$out     = array();
		foreach ( preg_split( '/\s+/', strtolower( (string) $rel ) ) as $token ) {
			if ( in_array( $token, $allowed, true ) && ! in_array( $token, $out, true ) ) {
				$out[] = $token;
			}
		}
		$out[] = 'noopener';
		return implode( ' ', array_unique( $out ) );
	}
}

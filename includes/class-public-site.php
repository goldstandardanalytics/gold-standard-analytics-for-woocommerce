<?php
/**
 * Links into the Gold Standard Analytics public site: the per-certificate
 * registry pages, the verification lookup, and the service catalog.
 *
 * Every certificate the plugin displays lives permanently in the public COA
 * registry at goldstandardanalytics.com/coa/{accession}. Linking the local
 * copy to its registry page is what makes a storefront COA independently
 * verifiable — a shopper can leave the store and confirm the certificate at
 * the issuing laboratory. The optional attribution line and footer badge are
 * merchant-controlled (see Options) and are never rendered without the
 * merchant having saved that choice, per WordPress.org plugin guidelines.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Public_Site {

	/**
	 * Public marketing/registry origin. Distinct from the API base URL: the
	 * API may be pointed elsewhere for development via goldstan_api_base_url,
	 * but certificates always resolve on the public site.
	 *
	 * @return string Origin without a trailing slash.
	 */
	public static function base_url() {
		/**
		 * Filter the public Gold Standard Analytics site origin.
		 *
		 * @param string $origin Public site origin.
		 */
		$origin = apply_filters( 'goldstan_public_site_url', 'https://www.goldstandardanalytics.com' );
		return untrailingslashit( esc_url_raw( $origin ) );
	}

	/**
	 * Public registry page for one certificate.
	 *
	 * @param string $accession Accession number, e.g. GSA-2026-018901.
	 * @return string URL, or '' when no accession is available.
	 */
	public static function coa_url( $accession ) {
		$accession = trim( (string) $accession );
		if ( '' === $accession ) {
			return '';
		}
		return self::base_url() . '/coa/' . rawurlencode( $accession );
	}

	/**
	 * Public lookup page, optionally pre-filled with an accession.
	 *
	 * @param string $accession Optional accession to pre-fill.
	 * @return string URL.
	 */
	public static function lookup_url( $accession = '' ) {
		// The lookup page reads the accession from the fragment. A query string
		// survives the /coa-lookup redirect but left the shopper on an empty
		// form, so link the fragment the page actually resolves.
		$accession = trim( (string) $accession );
		$url       = self::base_url() . '/verify';
		return '' !== $accession ? $url . '#verify/' . rawurlencode( $accession ) : $url;
	}

	/**
	 * Service-catalog page for a sample matrix/category, when one maps.
	 *
	 * @param string $matrix Matrix string as published on the COA (e.g. "Peptide", "Kratom").
	 * @return string URL, or '' when the matrix has no catalog page.
	 */
	public static function service_url( $matrix ) {
		$path = self::service_path( self::service_slug( $matrix ) );
		return '' === $path ? '' : self::base_url() . $path;
	}

	/**
	 * The service page for a catalog slug. Each one is a crawlable page of its
	 * own; the old /services#slug fragment only reached the catalog index.
	 *
	 * @param string $slug Service slug from service_slug().
	 * @return string Site-relative path, or ''.
	 */
	public static function service_path( $slug ) {
		$paths = array(
			'peptide'           => '/services/peptide-testing',
			'sarms'             => '/services/sarms-testing',
			'kratom'            => '/services/kratom-testing',
			'supplement'        => '/services/dietary-supplement-testing',
			'cosmetic'          => '/services/cosmetics-testing',
			'raw-api'           => '/services/raw-material-api-testing',
			'water'             => '/services/water-food-beverage-testing',
			'food'              => '/services/water-food-beverage-testing',
			'hydrocarbon'       => '/services/hydrocarbon-testing',
			'endotoxin'         => '/endotoxin-testing-service',
			'sterility'         => '/usp-71-sterility-testing',
			'heavy-metals'      => '/services/heavy-metals-screening',
			'residual-solvents' => '/services/residual-solvents-testing',
		);
		return isset( $paths[ $slug ] ) ? $paths[ $slug ] : '';
	}

	/**
	 * Map a COA matrix to its service slug (see service_path()).
	 *
	 * @param string $matrix Matrix string.
	 * @return string Service slug or ''.
	 */
	public static function service_slug( $matrix ) {
		$key = strtolower( trim( (string) $matrix ) );
		if ( '' === $key ) {
			return '';
		}
		$map = array(
			'peptide'           => 'peptide',
			'peptides'          => 'peptide',
			'glp-1'             => 'peptide',
			'sarm'              => 'sarms',
			'sarms'             => 'sarms',
			'kratom'            => 'kratom',
			'supplement'        => 'supplement',
			'supplements'       => 'supplement',
			'cbd'               => 'supplement',
			'cosmetic'          => 'cosmetic',
			'cosmetics'         => 'cosmetic',
			'raw material'      => 'raw-api',
			'raw materials'     => 'raw-api',
			'api'               => 'raw-api',
			'water'             => 'water',
			'hydrocarbon'       => 'hydrocarbon',
			'hydrocarbons'      => 'hydrocarbon',
			'food'              => 'food',
			'endotoxin'         => 'endotoxin',
			'sterility'         => 'sterility',
			'heavy metals'      => 'heavy-metals',
			'residual solvents' => 'residual-solvents',
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : '';
	}

	/**
	 * The rel attribute for attribution links, honoring the merchant's choice.
	 * Functional verification links (registry, lookup) intentionally carry no
	 * rel beyond noopener: they are citations of the issuing laboratory's
	 * record, not credits.
	 *
	 * @return string Sanitized rel value, always containing noopener.
	 */
	public static function attribution_rel() {
		$settings = Options::settings();
		$rel      = isset( $settings['attribution_rel'] ) && 'nofollow' === $settings['attribution_rel'] ? 'nofollow noopener' : 'noopener';
		return $rel;
	}

	/**
	 * The site-wide footer badge is a template link on every page of the store
	 * rather than a link a reader followed from the text, so it is always
	 * marked sponsored and nofollow. Search engines discount template-wide
	 * links anyway, and marking them keeps both sites clean. The per-
	 * certificate links inside the COA panel stay ordinary links.
	 */
	public static function badge_rel() {
		return 'sponsored nofollow noopener';
	}

	/**
	 * Merchant-approved attribution line for COA surfaces. Renders nothing
	 * until the merchant has saved settings with attribution enabled.
	 *
	 * @return string Escaped HTML or ''.
	 */
	public static function attribution_html() {
		$settings = Options::settings();
		if ( empty( $settings['attribution'] ) ) {
			return '';
		}
		$rel = self::attribution_rel();
		return '<p class="gsa-coa-attribution"><small>' . sprintf(
			/* translators: 1: linked laboratory name, 2: linked registry text. */
			esc_html__( 'Independently tested by %1$s — every certificate is verifiable in the %2$s.', 'gold-standard-analytics-for-woocommerce' ),
			'<a href="' . esc_url( self::base_url() . '/' ) . '" target="_blank" rel="' . esc_attr( $rel ) . '">' . esc_html__( 'Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( self::lookup_url() ) . '" target="_blank" rel="' . esc_attr( $rel ) . '">' . esc_html__( 'public COA registry', 'gold-standard-analytics-for-woocommerce' ) . '</a>'
		) . '</small></p>';
	}

	/**
	 * Whether a stored record is a GSA certificate that resolves publicly at
	 * /coa/{accession}. A private certificate (is_public false) opens only
	 * with the verification key printed on the PDF, so linking it by accession
	 * would send shoppers, and crawlers, to a not-found page.
	 *
	 * @param array $record Stored COA record.
	 * @return bool
	 */
	public static function is_public_gsa_record( $record ) {
		if ( ! is_array( $record ) || empty( $record['accession_number'] ) ) {
			return false;
		}
		if ( isset( $record['source'] ) && 'manual' === $record['source'] ) {
			return false;
		}
		// The website's rule (coa_listed_v1): public only when it says so. Records
		// stored before 1.8.0 have no flag and may be private, so a missing flag
		// counts as private: shown, never linked by accession.
		return ! empty( $record['is_public'] );
	}

	/**
	 * Link text for a certificate: says what the page is (a certificate of
	 * analysis), for what, and which one. Descriptive anchors are what let a
	 * reader, and a search engine, know where the link goes before following it.
	 *
	 * @param array $record Stored COA record.
	 * @return string Plain text (not escaped).
	 */
	public static function certificate_anchor_text( $record ) {
		$accession = is_array( $record ) && isset( $record['accession_number'] ) ? trim( (string) $record['accession_number'] ) : '';
		$compound  = is_array( $record ) && isset( $record['compound'] ) ? trim( (string) $record['compound'] ) : '';
		if ( '' === $accession ) {
			return '' !== $compound
				/* translators: %s: compound name, e.g. BPC-157 */
				? sprintf( __( '%s certificate of analysis', 'gold-standard-analytics-for-woocommerce' ), $compound )
				: __( 'Certificate of analysis', 'gold-standard-analytics-for-woocommerce' );
		}
		return '' !== $compound
			/* translators: 1: compound name, e.g. BPC-157, 2: accession number */
			? sprintf( __( '%1$s certificate of analysis %2$s', 'gold-standard-analytics-for-woocommerce' ), $compound, $accession )
			/* translators: %s: accession number */
			: sprintf( __( 'Certificate of analysis %s', 'gold-standard-analytics-for-woocommerce' ), $accession );
	}

	/**
	 * schema.org Certification nodes for certificates, each credited to the
	 * laboratory that issued it. A public GSA certificate carries a stable @id
	 * and the canonical certificate URL, so the node on the merchant's page and
	 * the Report on goldstandardanalytics.com/coa/{accession} describe one thing.
	 *
	 * @param array $records COA records (each with accession_number, compound, published_at).
	 * @return array[] Certification nodes.
	 */
	public static function certification_nodes( $records ) {
		$certs = array();
		$seen  = array();
		foreach ( (array) $records as $record ) {
			if ( ! is_array( $record ) || empty( $record['accession_number'] ) ) {
				continue;
			}
			$accession = (string) $record['accession_number'];
			$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
			$lab_name  = $is_manual ? trim( (string) ( isset( $record['lab_name'] ) ? $record['lab_name'] : '' ) ) : 'Gold Standard Analytics';
			if ( '' === $lab_name ) {
				// A certificate with no issuing laboratory names nobody; skip it
				// rather than publish an unattributed claim.
				continue;
			}
			$key = $lab_name . '|' . $accession;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$cert         = array(
				'@type'                       => 'Certification',
				'name'                        => sprintf( 'Certificate of Analysis %s', $accession ),
				'certificationIdentification' => $accession,
				'certificationStatus'         => 'https://schema.org/CertificationActive',
				'issuedBy'                    => array(
					'@type' => 'Organization',
					'name'  => $lab_name,
				),
			);
			// Only a GSA-issued certificate resolves on the GSA domain, and only
			// GSA's own entry carries GSA's URL. Another laboratory's certificate
			// is credited to that laboratory, with no claim this plugin cannot verify.
			if ( ! $is_manual ) {
				$cert['issuedBy']['@id'] = self::base_url() . '/#organization';
				$cert['issuedBy']['url'] = self::base_url() . '/';
				if ( self::is_public_gsa_record( $record ) ) {
					$cert['@id'] = self::coa_url( $accession ) . '#certification';
					$cert['url'] = self::coa_url( $accession );
				}
			}
			if ( ! empty( $record['compound'] ) ) {
				$cert['about'] = (string) $record['compound'];
			}
			if ( ! empty( $record['published_at'] ) ) {
				$cert['validFrom'] = (string) $record['published_at'];
			}
			$certs[] = $cert;
		}
		return $certs;
	}

	/**
	 * JSON-LD Certification objects for the published COAs on a page.
	 * Machine-readable citation of the issuing laboratory and the public
	 * certificate URL — survives theme markup mangling and is what search
	 * and AI crawlers read first.
	 *
	 * @param array $records Published COA records (each with accession_number, compound, published_at).
	 * @return string Script tag (wp_get_inline_script_tag()) or ''.
	 */
	public static function certification_json_ld( $records ) {
		$json = self::certification_json( $records );
		return '' === $json ? '' : wp_get_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
	}

	/**
	 * The JSON-LD document itself. JSON_HEX_TAG and JSON_HEX_AMP encode "<",
	 * ">" and "&", so no field can close the script element it is printed in.
	 *
	 * @param array $records Published COA records.
	 * @return string JSON or ''.
	 */
	public static function certification_json( $records ) {
		$certs = self::certification_nodes( $records );
		if ( ! $certs ) {
			return '';
		}
		$payload = array(
			'@context' => 'https://schema.org',
			'@graph'   => $certs,
		);
		return (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
	}

	/** Certification nodes the library has shown, printed once in the footer. */
	private static $footer_nodes = array();

	/**
	 * Remember certificates shown by a shortcode or block (which return
	 * HTML), to describe them in one JSON-LD script in the page footer.
	 *
	 * @param array $records Published COA records.
	 */
	public static function queue_certification_json_ld( $records ) {
		foreach ( self::certification_nodes( $records ) as $node ) {
			$key                        = isset( $node['@id'] ) ? (string) $node['@id'] : md5( (string) wp_json_encode( $node ) );
			self::$footer_nodes[ $key ] = $node;
		}
		if ( self::$footer_nodes && ! has_action( 'wp_footer', array( __CLASS__, 'print_queued_json_ld' ) ) ) {
			add_action( 'wp_footer', array( __CLASS__, 'print_queued_json_ld' ), 20 );
		}
	}

	public static function print_queued_json_ld() {
		if ( ! self::$footer_nodes ) {
			return;
		}
		$payload            = array(
			'@context' => 'https://schema.org',
			'@graph'   => array_values( self::$footer_nodes ),
		);
		self::$footer_nodes = array();
		wp_print_inline_script_tag( (string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ), array( 'type' => 'application/ld+json' ) );
	}
}

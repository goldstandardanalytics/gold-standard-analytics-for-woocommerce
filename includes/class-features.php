<?php
/**
 * Universal COA library features: manual certificates from any laboratory,
 * automatic "Lab Tested" product tagging, merchant-side CSV exports, and
 * the [goldstan_coa_panel] placement shortcode.
 *
 * Manual mode makes the plugin useful to stores that are not (yet) GSA
 * clients: any laboratory's COA PDF can be attached to a product and joins
 * the same storefront panel and [goldstan_coa_library] page. GSA-issued records
 * keep their public-registry verification links; manual records display
 * their laboratory name instead and never link into the GSA registry.
 *
 * Data boundary: the CSV exports run inside the merchant's own wp-admin
 * (capability + nonce checked) and download to the merchant. Nothing here
 * transmits store, order, or customer data anywhere.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Features {

	const NONCE_MANUAL = 'goldstan_manual_coa';

	private $logger;

	public function __construct( Logger $logger ) {
		$this->logger = $logger;
	}

	public function register_hooks() {
		add_shortcode( 'goldstan_coa_panel', array( $this, 'render_panel_shortcode' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_manual_metabox' ) );
		add_action( 'post_edit_form_tag', array( $this, 'allow_file_upload' ) );
		add_action( 'save_post_product', array( $this, 'save_manual_metabox' ), 10, 1 );
		add_action( 'admin_post_goldstan_export_orders', array( $this, 'export_orders_csv' ) );
		add_action( 'admin_post_goldstan_export_coas', array( $this, 'export_coas_csv' ) );
	}

	/* ------------------------------ auto-tag ------------------------------ */

	/**
	 * Keep the merchant's "Lab Tested" product tag in sync with reality:
	 * present while the product (or any of its variations' parents) holds at
	 * least one published COA, removed when the last one is retracted.
	 *
	 * @param int $product_id Product or variation ID a COA changed on.
	 */
	public static function sync_verified_tag( $product_id ) {
		$settings = Options::settings();
		if ( empty( $settings['auto_tag'] ) ) {
			return;
		}
		$label = isset( $settings['verified_tag_label'] ) && '' !== trim( (string) $settings['verified_tag_label'] )
			? sanitize_text_field( (string) $settings['verified_tag_label'] )
			: __( 'Lab Tested', 'gold-standard-analytics-for-woocommerce' );

		$product = wc_get_product( absint( $product_id ) );
		if ( ! $product ) {
			return;
		}
		// Tags live on the parent product; variations roll up.
		$tag_target = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();

		$check_ids = array( $tag_target );
		$parent    = wc_get_product( $tag_target );
		if ( $parent && $parent->is_type( 'variable' ) ) {
			$check_ids = array_merge( $check_ids, $parent->get_children() );
		}
		$has_published = false;
		foreach ( array_unique( array_map( 'absint', $check_ids ) ) as $check_id ) {
			$records = get_post_meta( $check_id, Product::META_COAS, true );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( is_array( $record ) && isset( $record['status'] ) && 'published' === $record['status'] ) {
					$has_published = true;
					break 2;
				}
			}
		}

		$term = get_term_by( 'name', $label, 'product_tag' );
		if ( $has_published ) {
			wp_set_object_terms( $tag_target, $label, 'product_tag', true );
		} elseif ( $term && ! is_wp_error( $term ) ) {
			wp_remove_object_terms( $tag_target, (int) $term->term_id, 'product_tag' );
		}
	}

	/* -------------------------- placement shortcode ------------------------ */

	/**
	 * [goldstan_coa_panel product="123"] — render the COA panel anywhere. Without
	 * a product attribute it uses the current product context. A product id
	 * shoppers cannot see (draft, pending, private, scheduled) renders
	 * nothing, so a page cannot show that product's certificates.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML.
	 */
	public function render_panel_shortcode( $atts ) {
		$atts       = shortcode_atts( array( 'product' => 0 ), $atts, 'goldstan_coa_panel' );
		$product_id = absint( $atts['product'] );
		if ( $product_id && ! Product::is_storefront_visible( $product_id ) ) {
			return '';
		}
		global $product;
		$previous = $product;
		if ( $product_id ) {
			$product = wc_get_product( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Scoped swap of WooCommerce's own global, restored below.
		}
		ob_start();
		do_action( 'goldstan_render_coa_panel' );
		$html    = ob_get_clean();
		$product = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restores WooCommerce's own global.
		return $html;
	}

	/* ------------------------- manual COAs (any lab) ----------------------- */

	public function add_manual_metabox() {
		add_meta_box(
			'goldstan_manual_coas',
			__( 'Certificates of Analysis — any laboratory', 'gold-standard-analytics-for-woocommerce' ),
			array( $this, 'render_manual_metabox' ),
			'product',
			'normal',
			'default'
		);
	}

	/**
	 * The product edit form is not multipart by default, so without this the
	 * browser never sends the chosen PDF and the upload is silently dropped.
	 *
	 * @param \WP_Post $post Post being edited.
	 */
	public function allow_file_upload( $post ) {
		if ( is_object( $post ) && isset( $post->post_type ) && 'product' === $post->post_type ) {
			echo ' enctype="multipart/form-data"';
		}
	}

	public function render_manual_metabox( $post ) {
		$records = get_post_meta( $post->ID, Product::META_COAS, true );
		$records = is_array( $records ) ? $records : array();
		wp_nonce_field( self::NONCE_MANUAL, self::NONCE_MANUAL );
		echo '<p class="description">' . esc_html__( 'Attach certificates from any laboratory to this product. GSA-issued certificates arriving through the connected integration appear here automatically with public-registry verification.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		if ( $records ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Certificate', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Laboratory', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Compound', 'gold-standard-analytics-for-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'gold-standard-analytics-for-woocommerce' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $records as $coa_id => $record ) {
				if ( ! is_array( $record ) ) {
					continue;
				}
				$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
				echo '<tr><td>' . esc_html( isset( $record['accession_number'] ) && '' !== $record['accession_number'] ? $record['accession_number'] : (string) $coa_id ) . '</td>';
				echo '<td>' . esc_html( $is_manual ? ( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' ) : 'Gold Standard Analytics' ) . '</td>';
				echo '<td>' . esc_html( isset( $record['compound'] ) ? (string) $record['compound'] : '' ) . '</td>';
				echo '<td>' . esc_html( isset( $record['status'] ) ? (string) $record['status'] : '' ) . '</td>';
				echo '<td>';
				if ( $is_manual ) {
					echo '<label><input type="checkbox" name="goldstan_manual_delete[]" value="' . esc_attr( (string) $coa_id ) . '"> ' . esc_html__( 'Remove', 'gold-standard-analytics-for-woocommerce' ) . '</label>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		?>
		<h4><?php esc_html_e( 'Add a certificate', 'gold-standard-analytics-for-woocommerce' ); ?></h4>
		<p>
			<label><?php esc_html_e( 'Laboratory name', 'gold-standard-analytics-for-woocommerce' ); ?><br>
				<input type="text" class="regular-text" name="goldstan_manual_lab" placeholder="<?php esc_attr_e( 'e.g. Example Analytical Labs', 'gold-standard-analytics-for-woocommerce' ); ?>"></label><br>
			<label><?php esc_html_e( 'Certificate / accession number (optional)', 'gold-standard-analytics-for-woocommerce' ); ?><br>
				<input type="text" class="regular-text" name="goldstan_manual_accession"></label><br>
			<label><?php esc_html_e( 'Compound / product tested (optional)', 'gold-standard-analytics-for-woocommerce' ); ?><br>
				<input type="text" class="regular-text" name="goldstan_manual_compound"></label><br>
			<label><?php esc_html_e( 'Lot or batch (optional)', 'gold-standard-analytics-for-woocommerce' ); ?><br>
				<input type="text" class="regular-text" name="goldstan_manual_lot"></label><br>
			<label><?php esc_html_e( 'COA PDF', 'gold-standard-analytics-for-woocommerce' ); ?><br>
				<input type="file" name="goldstan_manual_pdf" accept="application/pdf"></label>
		</p>
		<p class="description"><?php esc_html_e( 'Manual certificates display the laboratory name you enter. Only GSA-issued certificates carry public-registry verification links.', 'gold-standard-analytics-for-woocommerce' ); ?></p>
		<?php
	}

	public function save_manual_metabox( $post_id ) {
		if ( ! isset( $_POST[ self::NONCE_MANUAL ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_MANUAL ] ) ), self::NONCE_MANUAL ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$records  = get_post_meta( $post_id, Product::META_COAS, true );
		$records  = is_array( $records ) ? $records : array();
		$changed  = false;
		$attached = null;

		// Deletions — manual records only; API-ingested records are managed by
		// the integration lifecycle and never deletable here.
		if ( isset( $_POST['goldstan_manual_delete'] ) && is_array( $_POST['goldstan_manual_delete'] ) ) {
			foreach ( array_map( 'sanitize_text_field', wp_unslash( $_POST['goldstan_manual_delete'] ) ) as $coa_id ) {
				if ( isset( $records[ $coa_id ] ) && is_array( $records[ $coa_id ] ) && isset( $records[ $coa_id ]['source'] ) && 'manual' === $records[ $coa_id ]['source'] ) {
					$attachment_id = isset( $records[ $coa_id ]['attachment_id'] ) ? absint( $records[ $coa_id ]['attachment_id'] ) : 0;
					if ( $attachment_id && 'yes' === (string) get_post_meta( $attachment_id, '_goldstan_managed', true ) ) {
						wp_delete_attachment( $attachment_id, true );
					}
					unset( $records[ $coa_id ] );
					$changed = true;
				}
			}
		}

		// Addition.
		$lab = isset( $_POST['goldstan_manual_lab'] ) ? sanitize_text_field( wp_unslash( $_POST['goldstan_manual_lab'] ) ) : '';
		if ( '' !== $lab && isset( $_FILES['goldstan_manual_pdf'] ) && is_array( $_FILES['goldstan_manual_pdf'] ) && ! empty( $_FILES['goldstan_manual_pdf']['name'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$attachment_id = media_handle_upload(
				'goldstan_manual_pdf',
				$post_id,
				array(),
				array(
					'test_form' => false,
					'mimes'     => array( 'pdf' => 'application/pdf' ),
				)
			);
			if ( ! is_wp_error( $attachment_id ) ) {
				$coa_id             = 'manual-' . wp_generate_password( 12, false, false );
				$records[ $coa_id ] = array(
					'coa_id'            => $coa_id,
					'source'            => 'manual',
					'lab_name'          => $lab,
					'accession_number'  => isset( $_POST['goldstan_manual_accession'] ) ? sanitize_text_field( wp_unslash( $_POST['goldstan_manual_accession'] ) ) : '',
					'compound'          => isset( $_POST['goldstan_manual_compound'] ) ? sanitize_text_field( wp_unslash( $_POST['goldstan_manual_compound'] ) ) : '',
					'lot_number'        => isset( $_POST['goldstan_manual_lot'] ) ? sanitize_text_field( wp_unslash( $_POST['goldstan_manual_lot'] ) ) : '',
					'matrix'            => '',
					'purity_percent'    => null,
					'target_product_id' => absint( $post_id ),
					'attachment_id'     => absint( $attachment_id ),
					'status'            => 'published',
					'published_at'      => gmdate( 'c' ),
					'updated_at'        => gmdate( 'c' ),
					'pdf_sha256'        => COA::file_sha256( absint( $attachment_id ) ),
				);
				update_post_meta( $attachment_id, '_goldstan_managed', 'yes' );
				update_post_meta( $attachment_id, '_goldstan_coa_id', $coa_id );
				update_post_meta( $attachment_id, '_goldstan_coa_status', 'published' );
				$changed = true;
				$this->logger->info( 'Manual COA attached.', array( 'product_id' => $post_id ) );
				$attached = $records[ $coa_id ];
			} else {
				/* translators: %s: upload error */
				Admin::queue_notice( 'error', sprintf( __( 'The certificate PDF was not uploaded: %s', 'gold-standard-analytics-for-woocommerce' ), $attachment_id->get_error_message() ) );
			}
		} elseif ( '' === $lab && ! empty( $_FILES['goldstan_manual_pdf']['name'] ) ) {
			Admin::queue_notice( 'error', __( 'Enter the laboratory name to attach the certificate PDF.', 'gold-standard-analytics-for-woocommerce' ) );
		}

		if ( $changed ) {
			update_post_meta( $post_id, Product::META_COAS, $records );
			Options::add_product_id( $post_id );
			self::sync_verified_tag( $post_id );
			if ( is_array( $attached ) ) {
				/** This action is documented in includes/class-coa.php */
				do_action( 'goldstan_coa_attached', $attached, $post_id );
			}
		}
	}

	/* ---------------------------- CSV exports ----------------------------- */

	/**
	 * Testing-order export: the store's own GSA order mappings and statuses.
	 * Downloads to the merchant inside their own wp-admin.
	 */
	public function export_orders_csv() {
		$this->require_export_auth( 'goldstan_export_orders' );
		$this->stream_csv_headers( 'gsa-testing-orders' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a capability-checked CSV download.
		$this->put_row( $out, array( 'client_reference', 'gsa_order_id', 'wc_order_id', 'wc_item_id', 'product_id', 'variation_id', 'expected_compound', 'expected_lot_number', 'status', 'updated_at' ) );
		foreach ( Options::mappings() as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}
			$this->put_row(
				$out,
				array(
					isset( $mapping['client_reference'] ) ? (string) $mapping['client_reference'] : '',
					isset( $mapping['gsa_order_id'] ) ? (string) $mapping['gsa_order_id'] : '',
					isset( $mapping['wc_order_id'] ) ? absint( $mapping['wc_order_id'] ) : '',
					isset( $mapping['wc_item_id'] ) ? absint( $mapping['wc_item_id'] ) : '',
					isset( $mapping['product_id'] ) ? absint( $mapping['product_id'] ) : '',
					isset( $mapping['variation_id'] ) ? absint( $mapping['variation_id'] ) : '',
					isset( $mapping['expected_compound'] ) ? (string) $mapping['expected_compound'] : '',
					isset( $mapping['expected_lot_number'] ) ? (string) $mapping['expected_lot_number'] : '',
					isset( $mapping['status'] ) ? (string) $mapping['status'] : '',
					isset( $mapping['updated_at'] ) ? (string) $mapping['updated_at'] : '',
				)
			);
		}
		exit;
	}

	/**
	 * COA library export: every certificate on the store with its product and
	 * verification URL. Downloads to the merchant inside their own wp-admin.
	 */
	public function export_coas_csv() {
		$this->require_export_auth( 'goldstan_export_coas' );
		$this->stream_csv_headers( 'gsa-coa-library' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a capability-checked CSV download.
		$this->put_row( $out, array( 'accession_number', 'laboratory', 'product_id', 'product_name', 'compound', 'lot_number', 'purity_percent', 'status', 'published_at', 'registry_url', 'pdf_url' ) );
		foreach ( Options::product_ids() as $product_id ) {
			$records = get_post_meta( $product_id, Product::META_COAS, true );
			$product = wc_get_product( $product_id );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( ! is_array( $record ) ) {
					continue;
				}
				$is_manual = isset( $record['source'] ) && 'manual' === $record['source'];
				$accession = isset( $record['accession_number'] ) ? (string) $record['accession_number'] : '';
				$this->put_row(
					$out,
					array(
						$accession,
						$is_manual ? ( isset( $record['lab_name'] ) ? (string) $record['lab_name'] : '' ) : 'Gold Standard Analytics',
						absint( $product_id ),
						$product ? $product->get_name() : '',
						isset( $record['compound'] ) ? (string) $record['compound'] : '',
						isset( $record['lot_number'] ) ? (string) $record['lot_number'] : '',
						isset( $record['purity_percent'] ) && null !== $record['purity_percent'] ? (string) $record['purity_percent'] : '',
						isset( $record['status'] ) ? (string) $record['status'] : '',
						isset( $record['published_at'] ) ? (string) $record['published_at'] : '',
						( ! $is_manual && '' !== $accession ) ? Public_Site::coa_url( $accession ) : '',
						( isset( $record['attachment_id'] ) && absint( $record['attachment_id'] ) ) ? (string) wp_get_attachment_url( absint( $record['attachment_id'] ) ) : '',
					)
				);
			}
		}
		exit;
	}

	private function require_export_auth( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to export this data.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private function stream_csv_headers( $basename ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $basename . '-' . gmdate( 'Ymd-His' ) . '.csv"' );
	}

	/**
	 * fputcsv with all optional args explicit, for PHP 7.4–8.4 compatibility
	 * (8.4 deprecates the implicit $escape).
	 */
	private function put_row( $handle, array $row ) {
		fputcsv( $handle, array_map( array( Audit::class, 'csv_safe' ), $row ), ',', '"', '\\' );
	}
}

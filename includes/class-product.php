<?php
/**
 * Per-product and per-variation testing configuration.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Product {
	const META_ENABLED          = '_goldstan_testing_enabled';
	const META_CATEGORY         = '_goldstan_category_id';
	const META_COMPOUND         = '_goldstan_compound_name';
	const META_LOT_NUMBER       = '_goldstan_lot_number';
	const META_TESTS            = '_goldstan_test_ids';
	const META_TURNAROUND       = '_goldstan_turnaround';
	const META_CONFORMITY       = '_goldstan_conformity_samples';
	const META_PUBLISH_RAW_DATA = '_goldstan_publish_raw_data';
	const META_COAS             = '_goldstan_coas';

	private $catalog;

	public function __construct( Catalog $catalog ) {
		$this->catalog = $catalog;
	}

	public function register_hooks() {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_styles' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );
	}

	public function enqueue_admin_styles() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style(
			'goldstan-product-admin',
			GOLDSTAN_URL . 'assets/css/product-admin.css',
			array(),
			GOLDSTAN_VERSION
		);
	}

	public function add_product_tab( $tabs ) {
		$tabs['goldstan_testing'] = array(
			'label'    => __( 'GSA Testing', 'gold-standard-analytics-for-woocommerce' ),
			'target'   => 'goldstan_testing_product_data',
			'class'    => array(),
			'priority' => 85,
		);
		return $tabs;
	}

	public function render_product_panel() {
		global $post;
		if ( ! $post ) {
			return;
		}
		$config = $this->config_for_product( $post->ID, false );
		echo '<div id="goldstan_testing_product_data" class="panel woocommerce_options_panel hidden">';
		echo '<div class="options_group">';
		$this->render_fields( 'goldstan_', $config, false, 0 );
		echo '</div>';
		$this->render_testing_summary( $post );
		echo '</div>';
	}

	/**
	 * Certificates on this product and a shortcut to order testing for it.
	 *
	 * @param \WP_Post $post Product post.
	 */
	private function render_testing_summary( $post ) {
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}
		$product   = wc_get_product( $post->ID );
		$published = $product ? COA::published_records_for( $product ) : array();
		echo '<div class="options_group"><p class="form-field">';
		if ( $published ) {
			$latest    = $published[0];
			$accession = isset( $latest['accession_number'] ) ? (string) $latest['accession_number'] : '';
			echo esc_html(
				sprintf(
					/* translators: 1: number of certificates, 2: latest accession number */
					_n( '%1$d published certificate on this product (latest: %2$s).', '%1$d published certificates on this product (latest: %2$s).', count( $published ), 'gold-standard-analytics-for-woocommerce' ),
					count( $published ),
					$accession
				)
			);
		} else {
			esc_html_e( 'No published certificate on this product yet.', 'gold-standard-analytics-for-woocommerce' );
		}
		if ( Options::feature_enabled( 'ordering_console' ) && current_user_can( 'manage_woocommerce' ) ) {
			echo ' <a class="button" href="' . esc_url( Ordering::console_url( $post->ID ) ) . '">' . esc_html__( 'Order testing for this product', 'gold-standard-analytics-for-woocommerce' ) . '</a>';
		}
		echo '</p></div>';
	}

	public function render_variation_fields( $loop, $variation_data, $variation ) {
		$config = $this->config_for_product( $variation->ID, false );
		echo '<div class="form-row form-row-full goldstan-variation-fields" style="border-top:1px solid #ddd;padding-top:12px">';
		echo '<strong>' . esc_html__( 'Gold Standard Analytics testing override', 'gold-standard-analytics-for-woocommerce' ) . '</strong>';
		$this->render_fields( 'goldstan_var_', $config, true, absint( $loop ) );
		echo '</div>';
	}

	private function render_fields( $prefix, $config, $variation, $loop ) {
		$categories = $this->catalog->categories();
		$compounds  = $this->catalog->compounds();
		$tests      = $this->catalog->tests();
		$name       = static function ( $field ) use ( $prefix, $variation, $loop ) {
			return $variation ? $prefix . $field . '[' . $loop . ']' : $prefix . $field;
		};

		if ( ! $categories ) {
			echo '<p class="form-field"><em>' . esc_html__( 'Connect the plugin and synchronize the catalog before enabling a product mapping.', 'gold-standard-analytics-for-woocommerce' ) . '</em></p>';
		}

		echo '<p class="form-field goldstan-checkbox-field"><label class="goldstan-wide-checkbox"><input type="checkbox" name="' . esc_attr( $name( 'enabled' ) ) . '" value="yes" ' . checked( ! empty( $config['enabled'] ), true, false ) . '> ' . esc_html__( 'Enable laboratory testing for this exact product or variation', 'gold-standard-analytics-for-woocommerce' ) . '</label></p>';

		echo '<p class="form-field"><label>' . esc_html__( 'GSA category', 'gold-standard-analytics-for-woocommerce' ) . '</label><select name="' . esc_attr( $name( 'category' ) ) . '"><option value="">' . esc_html__( 'Select a category', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
		foreach ( $categories as $category ) {
			$id    = isset( $category['id'] ) ? (string) $category['id'] : '';
			$label = isset( $category['label'] ) ? (string) $category['label'] : $id;
			echo '<option value="' . esc_attr( $id ) . '" ' . selected( isset( $config['category_id'] ) ? $config['category_id'] : '', $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="form-field"><label>' . esc_html__( 'GSA lot or batch (optional)', 'gold-standard-analytics-for-woocommerce' ) . '</label><input type="text" maxlength="200" name="' . esc_attr( $name( 'lot_number' ) ) . '" value="' . esc_attr( isset( $config['lot_number'] ) ? $config['lot_number'] : '' ) . '"><span class="description">' . esc_html__( 'Sent as the laboratory lot number and matched before a COA is attached. Certificates from orders placed on goldstandardanalytics.com attach automatically when their compound and lot match this product. Never inferred from the SKU.', 'gold-standard-analytics-for-woocommerce' ) . '</span></p>';

		echo '<p class="form-field"><label>' . esc_html__( 'Exact GSA compound', 'gold-standard-analytics-for-woocommerce' ) . '</label><select name="' . esc_attr( $name( 'compound' ) ) . '"><option value="">' . esc_html__( 'Select a compound', 'gold-standard-analytics-for-woocommerce' ) . '</option>';
		// Grouped by category, so the long compound list is scannable.
		$groups = array();
		foreach ( $compounds as $compound ) {
			$category_id              = isset( $compound['categoryId'] ) ? (string) $compound['categoryId'] : '';
			$groups[ $category_id ][] = isset( $compound['name'] ) ? (string) $compound['name'] : '';
		}
		$category_labels = array();
		foreach ( $categories as $category ) {
			if ( isset( $category['id'] ) ) {
				$category_labels[ (string) $category['id'] ] = isset( $category['label'] ) ? (string) $category['label'] : (string) $category['id'];
			}
		}
		foreach ( $groups as $category_id => $names ) {
			echo '<optgroup label="' . esc_attr( isset( $category_labels[ $category_id ] ) ? $category_labels[ $category_id ] : $category_id ) . '">';
			foreach ( $names as $compound_name ) {
				echo '<option value="' . esc_attr( $compound_name ) . '" ' . selected( isset( $config['compound_name'] ) ? $config['compound_name'] : '', $compound_name, false ) . '>' . esc_html( $compound_name ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></p>';

		echo '<fieldset class="form-field goldstan-test-options"><legend>' . esc_html__( 'Additional tests', 'gold-standard-analytics-for-woocommerce' ) . '</legend>';
		foreach ( $tests as $test ) {
			$test_id   = isset( $test['id'] ) ? (string) $test['id'] : '';
			$test_name = isset( $test['name'] ) ? (string) $test['name'] : $test_id;
			if ( 'conformity' === $test_id || ! empty( $test['included'] ) ) {
				continue;
			}
			$checked = in_array( $test_id, isset( $config['test_ids'] ) && is_array( $config['test_ids'] ) ? $config['test_ids'] : array(), true );
			echo '<label class="goldstan-test-option"><input type="checkbox" name="' . esc_attr( $name( 'tests' ) ) . '[]" value="' . esc_attr( $test_id ) . '" ' . checked( $checked, true, false ) . '> ' . esc_html( $test_name ) . '</label>';
		}
		echo '</fieldset>';

		echo '<p class="form-field"><label>' . esc_html__( 'Turnaround', 'gold-standard-analytics-for-woocommerce' ) . '</label><select name="' . esc_attr( $name( 'turnaround' ) ) . '">';
		foreach ( array( 'standard', 'expedited', 'priority' ) as $turnaround ) {
			echo '<option value="' . esc_attr( $turnaround ) . '" ' . selected( isset( $config['turnaround'] ) ? $config['turnaround'] : 'standard', $turnaround, false ) . '>' . esc_html( ucfirst( $turnaround ) ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="form-field"><label>' . esc_html__( 'Conformity samples', 'gold-standard-analytics-for-woocommerce' ) . '</label><select name="' . esc_attr( $name( 'conformity' ) ) . '">';
		for ( $count = 0; $count <= 3; $count++ ) {
			echo '<option value="' . esc_attr( $count ) . '" ' . selected( isset( $config['conformity_samples'] ) ? (int) $config['conformity_samples'] : 0, $count, false ) . '>' . esc_html( $count ) . '</option>';
		}
		echo '</select></p>';

		echo '<p class="form-field goldstan-checkbox-field"><label class="goldstan-wide-checkbox"><input type="checkbox" name="' . esc_attr( $name( 'publish_raw_data' ) ) . '" value="yes" ' . checked( ! isset( $config['publish_raw_data'] ) || ! empty( $config['publish_raw_data'] ), true, false ) . '> ' . esc_html__( 'Authorize released raw-data access for the GSA order', 'gold-standard-analytics-for-woocommerce' ) . '</label></p>';
	}

	public function save_product( $product ) {
		if ( ! $this->valid_product_save( $product->get_id() ) ) {
			return;
		}
		$raw = $this->posted_config( 'goldstan_', null );
		$this->save_config( $product, $raw );
	}

	public function save_variation( $variation_id, $loop ) {
		if ( ! $this->valid_product_save( $variation_id ) ) {
			return;
		}
		$product = wc_get_product( $variation_id );
		if ( ! $product ) {
			return;
		}
		$raw = $this->posted_config( 'goldstan_var_', absint( $loop ) );
		$this->save_config( $product, $raw );
	}

	private function posted_config( $prefix, $loop ) {
		$get = static function ( $field, $fallback = '' ) use ( $prefix, $loop ) {
			$key = $prefix . $field;
			if ( null === $loop ) {
				return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $fallback; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified by the caller and each scalar or array field is type-sanitized below.
			}
			return isset( $_POST[ $key ][ $loop ] ) ? wp_unslash( $_POST[ $key ][ $loop ] ) : $fallback; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified by the caller and each scalar or array field is type-sanitized below.
		};
		return array(
			'enabled'            => 'yes' === $get( 'enabled' ),
			'category_id'        => sanitize_key( (string) $get( 'category' ) ),
			'compound_name'      => sanitize_text_field( (string) $get( 'compound' ) ),
			'lot_number'         => substr( sanitize_text_field( (string) $get( 'lot_number' ) ), 0, 200 ),
			'test_ids'           => array_values( array_unique( array_map( 'sanitize_key', is_array( $get( 'tests', array() ) ) ? $get( 'tests', array() ) : array() ) ) ),
			'turnaround'         => sanitize_key( (string) $get( 'turnaround', 'standard' ) ),
			'conformity_samples' => min( 3, max( 0, absint( $get( 'conformity', 0 ) ) ) ),
			'publish_raw_data'   => 'yes' === $get( 'publish_raw_data' ),
		);
	}

	private function save_config( $product, $config ) {
		if ( ! in_array( $config['turnaround'], array( 'standard', 'expedited', 'priority' ), true ) ) {
			$config['turnaround'] = 'standard';
		}
		if ( $config['enabled'] ) {
			$validated = $this->catalog->validate_config( $config );
			if ( is_wp_error( $validated ) ) {
				if ( class_exists( '\\WC_Admin_Meta_Boxes' ) ) {
					\WC_Admin_Meta_Boxes::add_error( $validated->get_error_message() );
				}
				return;
			}
			$config = $validated;
		}

		$product->update_meta_data( self::META_ENABLED, $config['enabled'] ? 'yes' : 'no' );
		$product->update_meta_data( self::META_CATEGORY, $config['category_id'] );
		$product->update_meta_data( self::META_COMPOUND, $config['compound_name'] );
		$product->update_meta_data( self::META_LOT_NUMBER, $config['lot_number'] );
		$product->update_meta_data( self::META_TESTS, $config['test_ids'] );
		$product->update_meta_data( self::META_TURNAROUND, $config['turnaround'] );
		$product->update_meta_data( self::META_CONFORMITY, $config['conformity_samples'] );
		$product->update_meta_data( self::META_PUBLISH_RAW_DATA, $config['publish_raw_data'] ? 'yes' : 'no' );
		$product->save_meta_data();
		Options::add_product_id( $product->get_id() );
	}

	private function valid_product_save( $product_id ) {
		if ( ! current_user_can( 'edit_post', $product_id ) ) {
			return false;
		}
		// WooCommerce's own product-save nonce, verified again here because
		// this runs on its save hooks.
		return isset( $_POST['woocommerce_meta_nonce'] ) && false !== wp_verify_nonce( sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' );
	}

	/**
	 * Whether shoppers can see this product, so its certificates may appear on
	 * the storefront: the product is published and, for a variation, so is
	 * its parent. Drafts, pending, private and scheduled products (and
	 * disabled variations, which WooCommerce stores as private) are not, so
	 * the COA library, the [goldstan_coa_panel] shortcode and lot matching skip
	 * them.
	 *
	 * @param int $product_id Product or variation id.
	 * @return bool
	 */
	public static function is_storefront_visible( $product_id ) {
		$product_id = absint( $product_id );
		if ( ! $product_id || 'publish' !== get_post_status( $product_id ) ) {
			return false;
		}
		$parent_id = absint( wp_get_post_parent_id( $product_id ) );
		return ! $parent_id || 'publish' === get_post_status( $parent_id );
	}

	/**
	 * Resolve the exact variation mapping first, falling back to its parent only
	 * when the variation has no enabled override.
	 */
	public function config_for_product( $product_id, $allow_parent = true ) {
		$product_id = absint( $product_id );
		$enabled    = 'yes' === get_post_meta( $product_id, self::META_ENABLED, true );
		if ( ! $enabled && $allow_parent ) {
			$parent_id = wp_get_post_parent_id( $product_id );
			if ( $parent_id && 'yes' === get_post_meta( $parent_id, self::META_ENABLED, true ) ) {
				return $this->config_for_product( $parent_id, false );
			}
		}
		return array(
			'enabled'            => $enabled,
			'target_product_id'  => $product_id,
			'category_id'        => (string) get_post_meta( $product_id, self::META_CATEGORY, true ),
			'compound_name'      => (string) get_post_meta( $product_id, self::META_COMPOUND, true ),
			'lot_number'         => (string) get_post_meta( $product_id, self::META_LOT_NUMBER, true ),
			'test_ids'           => array_values( array_filter( (array) get_post_meta( $product_id, self::META_TESTS, true ), 'is_string' ) ),
			'turnaround'         => '' !== (string) get_post_meta( $product_id, self::META_TURNAROUND, true ) ? (string) get_post_meta( $product_id, self::META_TURNAROUND, true ) : 'standard',
			'conformity_samples' => absint( get_post_meta( $product_id, self::META_CONFORMITY, true ) ),
			'publish_raw_data'   => 'no' !== get_post_meta( $product_id, self::META_PUBLISH_RAW_DATA, true ),
		);
	}

	public function config_for_line_item( $item ) {
		if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
			return array( 'enabled' => false );
		}
		$variation_id           = absint( $item->get_variation_id() );
		$product_id             = absint( $item->get_product_id() );
		$config                 = $this->config_for_product( $variation_id ? $variation_id : $product_id, true );
		$config['product_id']   = $product_id;
		$config['variation_id'] = $variation_id;
		return $config;
	}
}

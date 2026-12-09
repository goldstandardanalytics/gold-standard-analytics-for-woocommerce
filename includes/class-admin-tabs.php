<?php
/**
 * The 2.0 settings tabs on WooCommerce > Gold Standard Analytics:
 * Appearance (with a live preview), Emails and receipts, Growth, Monitoring.
 * The first tab ("Connection") is the original settings screen (Admin).
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Admin_Tabs {

	const ACTION = 'goldstan_save_experience';

	private $integration;

	public function __construct( ?Integration $integration = null ) {
		$this->integration = $integration;
	}

	public function register_hooks() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public static function labels() {
		return array(
			''           => __( 'Connection', 'gold-standard-analytics-for-woocommerce' ),
			'appearance' => __( 'Appearance', 'gold-standard-analytics-for-woocommerce' ),
			'emails'     => __( 'Emails and receipts', 'gold-standard-analytics-for-woocommerce' ),
			'growth'     => __( 'Growth', 'gold-standard-analytics-for-woocommerce' ),
			'monitoring' => __( 'Monitoring', 'gold-standard-analytics-for-woocommerce' ),
		);
	}

	public static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects which read-only tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return isset( Experience::TABS[ $tab ] ) ? $tab : '';
	}

	public static function nav( $current ) {
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px">';
		foreach ( self::labels() as $tab => $label ) {
			$url = admin_url( 'admin.php?page=' . Admin::PAGE_SLUG . ( '' !== $tab ? '&tab=' . $tab : '' ) );
			echo '<a class="nav-tab' . ( $tab === $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	public function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, Admin::PAGE_SLUG ) ) {
			return;
		}
		if ( 'appearance' === self::current_tab() || 'growth' === self::current_tab() ) {
			wp_enqueue_style( 'wp-color-picker' );
			Storefront::enqueue();
			wp_enqueue_script( 'goldstan-admin', GOLDSTAN_URL . 'assets/js/admin.js', array( 'wp-color-picker', 'jquery' ), GOLDSTAN_VERSION, true );
			wp_add_inline_script( 'goldstan-admin', 'window.goldstanPresets=' . wp_json_encode( Experience::presets() ) . ';', 'before' );
		}
	}

	/* -------------------------------- render ------------------------------- */

	public function render( $tab ) {
		$exp = Experience::get();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( self::ACTION );
		switch ( $tab ) {
			case 'appearance':
				$this->appearance( $exp );
				break;
			case 'emails':
				$this->emails( $exp );
				break;
			case 'growth':
				$this->growth( $exp );
				break;
			case 'monitoring':
				$this->monitoring( $exp );
				break;
		}
		submit_button( __( 'Save changes', 'gold-standard-analytics-for-woocommerce' ) );
		echo '</form>';
		if ( 'growth' === $tab ) {
			$this->results_page_box();
		}
	}

	private static function checkbox( $exp, $key, $label, $help = '' ) {
		echo '<label style="display:block;margin:4px 0"><input type="checkbox" name="gsa[' . esc_attr( $key ) . ']" value="1" ' . checked( ! empty( $exp[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description" style="margin:0 0 8px 24px">' . esc_html( $help ) . '</p>';
		}
	}

	private static function select( $exp, $key, $choices ) {
		echo '<select name="gsa[' . esc_attr( $key ) . ']" id="gsa-' . esc_attr( $key ) . '">';
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '" ' . selected( (string) $exp[ $key ], (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	private function appearance( $exp ) {
		$presets           = Experience::preset_labels();
		$presets['custom'] = __( 'Custom colors', 'gold-standard-analytics-for-woocommerce' );
		$palette           = Experience::palette( $exp );
		echo '<div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(280px,420px);gap:24px;align-items:start">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Colors', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::select( $exp, 'preset', $presets );
		echo '<div id="gsa-custom-colors" style="margin-top:10px">';
		$color_labels = array(
			'accent'      => __( 'Accent (buttons, icons)', 'gold-standard-analytics-for-woocommerce' ),
			'accent_text' => __( 'Text on accent', 'gold-standard-analytics-for-woocommerce' ),
			'surface'     => __( 'Card background', 'gold-standard-analytics-for-woocommerce' ),
			'text'        => __( 'Text', 'gold-standard-analytics-for-woocommerce' ),
			'muted'       => __( 'Secondary text', 'gold-standard-analytics-for-woocommerce' ),
			'border'      => __( 'Borders', 'gold-standard-analytics-for-woocommerce' ),
		);
		foreach ( $color_labels as $key => $label ) {
			echo '<div style="margin:6px 0"><span style="display:block">' . esc_html( $label ) . '</span><input type="text" class="gsa-color" aria-label="' . esc_attr( $label ) . '" data-var="' . esc_attr( str_replace( '_', '-', $key ) ) . '" name="gsa[' . esc_attr( $key ) . ']" value="' . esc_attr( 'custom' === $exp['preset'] ? $exp[ $key ] : $palette[ $key ] ) . '"></div>';
		}
		echo '<p class="description">' . esc_html__( 'Editing a color switches the preset to Custom colors.', 'gold-standard-analytics-for-woocommerce' ) . '</p></div>';
		echo '<p>' . esc_html__( 'Dark mode', 'gold-standard-analytics-for-woocommerce' ) . ' ';
		self::select(
			$exp,
			'dark_mode',
			array(
				'off'  => __( 'Off', 'gold-standard-analytics-for-woocommerce' ),
				'auto' => __( 'Follow the shopper’s device (charcoal and gold)', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Layout', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::select(
			$exp,
			'layout',
			array(
				'cards'   => __( 'Cards', 'gold-standard-analytics-for-woocommerce' ),
				'list'    => __( 'List', 'gold-standard-analytics-for-woocommerce' ),
				'table'   => __( 'Table', 'gold-standard-analytics-for-woocommerce' ),
				'compact' => __( 'Compact chips', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo ' ' . esc_html__( 'Buttons', 'gold-standard-analytics-for-woocommerce' ) . ' ';
		self::select(
			$exp,
			'button_style',
			array(
				'outline' => __( 'Outline', 'gold-standard-analytics-for-woocommerce' ),
				'filled'  => __( 'Filled', 'gold-standard-analytics-for-woocommerce' ),
				'link'    => __( 'Text links', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo ' <label>' . esc_html__( 'Corner radius', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="number" min="0" max="24" name="gsa[radius]" id="gsa-radius" value="' . esc_attr( (string) $exp['radius'] ) . '" style="width:64px"> px</label>';
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Show', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::checkbox( $exp, 'show_icon', __( 'Document icon', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_lab', __( 'Issuing laboratory', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_lot', __( 'Lot', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_purity', __( 'Purity, when the certificate reports one', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_date', __( 'Publication date', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_tests', __( 'Sample type, linked to what the laboratory tests', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_pdf', __( '“View PDF” button', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'show_verify', __( '“Verify” button', 'gold-standard-analytics-for-woocommerce' ) );
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Opening PDFs', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::select(
			$exp,
			'pdf_mode',
			array(
				'tab'      => __( 'New tab', 'gold-standard-analytics-for-woocommerce' ),
				'modal'    => __( 'Viewer on the page (phones use a new tab)', 'gold-standard-analytics-for-woocommerce' ),
				'download' => __( 'Download', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Product pages and shop', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::checkbox( $exp, 'buybox_button', __( '“View lab results” button under Add to cart', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'loop_badge', __( '“Lab tested” chip on shop and category product cards', 'gold-standard-analytics-for-woocommerce' ) );
		echo '<p><label>' . esc_html__( 'Chip text', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="text" name="gsa[loop_badge_text]" maxlength="40" value="' . esc_attr( $exp['loop_badge_text'] ) . '" placeholder="' . esc_attr__( 'Lab tested', 'gold-standard-analytics-for-woocommerce' ) . '"></label></p>';
		echo '<p class="description">' . esc_html__( 'Panel position and heading are on the Connection tab. Blocks and the Elementor widget place the panel, library and badge anywhere.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th><label for="gsa-css">' . esc_html__( 'Custom CSS', 'gold-standard-analytics-for-woocommerce' ) . '</label></th><td>';
		if ( current_user_can( 'unfiltered_html' ) ) {
			echo '<textarea id="gsa-css" name="gsa[custom_css]" rows="6" class="large-text code" placeholder=".gsa-coa__item { box-shadow: none; }">' . esc_textarea( $exp['custom_css'] ) . '</textarea>';
			echo '<p class="description">' . esc_html__( 'Loaded only where certificates show. Classes start with .gsa-.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Only administrators who may post unfiltered HTML can edit custom CSS.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		}
		echo '</td></tr></table>';

		// Live preview with sample data.
		$sample = array(
			'coa_id'           => 'preview',
			'accession_number' => 'GSA-2026-000123',
			'compound'         => 'BPC-157',
			'lot_number'       => 'B-2611',
			'matrix'           => 'Peptide',
			'purity_percent'   => 99.4,
			'is_public'        => true,
			'published_at'     => gmdate( 'c' ),
			'attachment_id'    => 0,
		);
		echo '<div><h2 style="margin-top:0">' . esc_html__( 'Preview', 'gold-standard-analytics-for-woocommerce' ) . '</h2><div id="gsa-preview" style="padding:16px;background:#fff;border:1px solid #dcdcde">';
		$preview = Storefront::panel_html( null, array( $sample ), Options::settings(), __( 'Certificates of Analysis', 'gold-standard-analytics-for-woocommerce' ) );
		echo wp_kses( $preview . '</section>', Kses::allowed() );
		echo wp_kses( '<p style="margin-top:12px">' . Storefront::badge_html( '#', '', 'preview' ) . ' <span class="gsa-ui gsa-chip">' . Storefront::icon( 'check' ) . esc_html__( 'Lab tested', 'gold-standard-analytics-for-woocommerce' ) . '</span></p>', Kses::allowed() );
		echo '</div></div></div>';
	}

	private function emails( $exp ) {
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=email&section=goldstan_email_customer_coa' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Certificates email', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		echo '<label><input type="checkbox" name="goldstan_email_enabled" value="1" ' . checked( COA_Emails::is_enabled(), true, false ) . '> ' . esc_html__( 'Email customers the certificates of analysis for what they bought', 'gold-standard-analytics-for-woocommerce' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'A WooCommerce email sent from your store through WordPress’s mailer, so your SMTP plugin (WP Mail SMTP, FluentSMTP, Post SMTP…) delivers it. No customer data goes to Gold Standard.', 'gold-standard-analytics-for-woocommerce' ) . ' <a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Edit subject, heading and text', 'gold-standard-analytics-for-woocommerce' ) . '</a></p>';
		echo '<p>' . esc_html__( 'Send when the order is', 'gold-standard-analytics-for-woocommerce' ) . ' ';
		self::select(
			$exp,
			'coa_email_trigger',
			array(
				'completed'  => __( 'Completed', 'gold-standard-analytics-for-woocommerce' ),
				'processing' => __( 'Processing (paid)', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo ' <label>' . esc_html__( 'after', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="number" min="0" max="168" name="gsa[coa_email_delay_hours]" value="' . esc_attr( (string) $exp['coa_email_delay_hours'] ) . '" style="width:64px"> ' . esc_html__( 'hours', 'gold-standard-analytics-for-woocommerce' ) . '</label></p>';
		self::checkbox( $exp, 'coa_email_late', __( 'If a product’s certificate is not out yet, send it when it arrives (orders from the last 90 days)', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'coa_email_attach_pdf', __( 'Attach the PDFs too (links are always included)', 'gold-standard-analytics-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'Resend any time from the order screen: Order actions → Email certificates of analysis to customer.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Certificates on receipts', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		echo '<p class="description" style="margin-top:0">' . esc_html__( 'Each order line shows the certificate of the product as it was when bought, with its lot.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		self::checkbox( $exp, 'receipt_emails', __( 'In WooCommerce order emails (and email customizers)', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'receipt_pages', __( 'On the thank-you page and in My Account → Orders', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'receipt_invoices', __( 'On PDF invoices and packing slips (PDF Invoices & Packing Slips for WooCommerce)', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'account_tab', __( 'A “Lab certificates” tab in My Account listing every certificate for products the customer bought', 'gold-standard-analytics-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'Custom thank-you pages (FunnelKit, CartFlows, page builders): place [goldstan_order_coas].', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Attach PDFs to', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		$labels = array(
			'customer_processing_order' => __( 'Processing order', 'gold-standard-analytics-for-woocommerce' ),
			'customer_completed_order'  => __( 'Completed order', 'gold-standard-analytics-for-woocommerce' ),
			'customer_invoice'          => __( 'Customer invoice / order details', 'gold-standard-analytics-for-woocommerce' ),
			'customer_on_hold_order'    => __( 'Order on hold', 'gold-standard-analytics-for-woocommerce' ),
		);
		foreach ( $labels as $id => $label ) {
			echo '<label style="display:block;margin:4px 0"><input type="checkbox" name="gsa[attach_to_emails][]" value="' . esc_attr( $id ) . '" ' . checked( in_array( $id, (array) $exp['attach_to_emails'], true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<p><label>' . esc_html__( 'Total attachment limit', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="number" min="1" max="15" name="gsa[attach_max_mb]" value="' . esc_attr( (string) $exp['attach_max_mb'] ) . '" style="width:64px"> MB</label></p>';
		echo '<p class="description">' . esc_html__( 'PDFs that would pass the limit are left out; their links stay in the email. Many mail services refuse messages over 10 MB.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr></table>';
	}

	private function growth( $exp ) {
		echo '<p>' . esc_html__( 'Optional ways to show shoppers, search engines and AI assistants who tested your products. Nothing here appears until you turn it on.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th>' . esc_html__( 'Badge wording', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		foreach ( array( 'verified', 'tested', 'authentic' ) as $choice ) {
			echo '<label style="display:block;margin:4px 0"><input type="radio" name="gsa[badge_text]" value="' . esc_attr( $choice ) . '" ' . checked( $exp['badge_text'], $choice, false ) . '> ' . esc_html( Experience::badge_label( $choice ) ) . '</label>';
		}
		echo '<p>' . esc_html__( 'Style', 'gold-standard-analytics-for-woocommerce' ) . ' ';
		self::select(
			$exp,
			'badge_style',
			array(
				'pill' => __( 'Pill', 'gold-standard-analytics-for-woocommerce' ),
				'seal' => __( 'Seal', 'gold-standard-analytics-for-woocommerce' ),
				'text' => __( 'Text link', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo '</p>' . wp_kses( '<p id="gsa-badge-preview">' . Storefront::badge_html( '#', '', 'preview' ) . '</p>', Kses::allowed() );
		echo '<p class="description">' . esc_html__( 'Used by the footer badge (Connection tab), the product badge below, [goldstan_trust_badge] and the Trust badge block.', 'gold-standard-analytics-for-woocommerce' ) . '</p></td></tr>';

		echo '<tr><th>' . esc_html__( 'Product pages', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::checkbox( $exp, 'product_badge', __( 'Show the badge near the price, linking that product’s certificate at the laboratory', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'testing_qa', __( 'Add short questions and answers under the certificates (who tested it, purity, how to verify)', 'gold-standard-analytics-for-woocommerce' ), __( 'Written from the certificate itself. Shoppers ask these questions, and so do search engines and AI assistants.', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'verify_private', __( 'For private certificates, show a “Verify with key” button to the laboratory’s verification page', 'gold-standard-analytics-for-woocommerce' ) );
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Results posts', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::select(
			$exp,
			'results_posts',
			array(
				'off'   => __( 'Off', 'gold-standard-analytics-for-woocommerce' ),
				'draft' => __( 'Write a draft post for each new public certificate (you review, edit and publish)', 'gold-standard-analytics-for-woocommerce' ),
			)
		);
		echo '<p><label>' . esc_html__( 'Category', 'gold-standard-analytics-for-woocommerce' ) . ' <input type="text" name="gsa[results_category]" maxlength="60" value="' . esc_attr( $exp['results_category'] ) . '"></label></p>';
		echo '<p class="description">' . esc_html__( 'Each draft reports that lot’s real results (product, compound, lot, purity, date), cites the certificate’s page at the laboratory and links your product. Drafts are never published for you: add your own words, then publish the ones worth reading. Links to the laboratory in drafts carry rel="nofollow"; remove it in the editor if you wish.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th>' . esc_html__( 'Certificate feed', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::checkbox( $exp, 'coa_feed', __( 'Publish a machine-readable list of your public certificates', 'gold-standard-analytics-for-woocommerce' ) );
		echo '<p class="description"><code>' . esc_html( rest_url( Store_API::NS . '/coas' ) ) . '</code> — ' . esc_html__( 'the same certificates as your Lab results page, as JSON, for search engines, AI agents and partners. Private certificates are never listed.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr></table>';

		echo '<h2>' . esc_html__( 'How links to Gold Standard are marked', 'gold-standard-analytics-for-woocommerce' ) . '</h2><ul style="list-style:disc;margin-left:20px">';
		echo '<li>' . esc_html__( 'Each certificate links to its own page at the laboratory, where it can be checked. That is a citation of the source, so it is an ordinary link.', 'gold-standard-analytics-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'The site-wide footer badge is marked sponsored, as search engines ask for links repeated on every page.', 'gold-standard-analytics-for-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'The attribution line can be set to nofollow on the Connection tab; [goldstan_trust_badge rel="nofollow"] does the same for a badge you place.', 'gold-standard-analytics-for-woocommerce' ) . '</li></ul>';
	}

	private function results_page_box() {
		$page_id = absint( get_option( Growth::OPTION_PAGE, 0 ) );
		echo '<h2>' . esc_html__( 'Lab results page', 'gold-standard-analytics-for-woocommerce' ) . '</h2>';
		if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
			echo '<p>' . esc_html__( 'Your Lab results page:', 'gold-standard-analytics-for-woocommerce' ) . ' <a href="' . esc_url( get_permalink( $page_id ) ) . '">' . esc_html( get_the_title( $page_id ) ) . '</a></p>';
			return;
		}
		echo '<p>' . esc_html__( 'A page listing every certificate in your store, searchable by compound and lot: one page shoppers and search engines can find.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( Growth::NONCE_PAGE ) . '">';
		wp_nonce_field( Growth::NONCE_PAGE );
		submit_button( __( 'Create the Lab results page', 'gold-standard-analytics-for-woocommerce' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	private function monitoring( $exp ) {
		$state = Integration::state();
		echo '<p>' . esc_html__( 'Let Gold Standard Analytics keep an eye on your certificates: that they show, that their PDFs are the ones the laboratory issued, and that the plugin keeps checking in. Off until you turn it on; needs the API key on the Connection tab.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tr><th>' . esc_html__( 'Monitoring', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		self::checkbox( $exp, 'monitoring', __( 'Share this store’s health with Gold Standard', 'gold-standard-analytics-for-woocommerce' ), __( 'Hourly check-ins carry plugin, WordPress, WooCommerce and PHP versions, certificate counts and file fingerprints, scheduled-task health and which related plugins are active. Gold Standard can also read the same through this store’s signed API. Never customers, orders, payments or other content.', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'remote_commands', __( 'Allow maintenance actions from Gold Standard', 'gold-standard-analytics-for-woocommerce' ), __( 'Re-check certificates, catalog and order statuses, check in now, look for plugin updates, or leave a notice here in your dashboard. Each action is written to the activity log.', 'gold-standard-analytics-for-woocommerce' ) );
		self::checkbox( $exp, 'remote_config', __( 'Allow Gold Standard to adjust certificate display settings', 'gold-standard-analytics-for-woocommerce' ), __( 'Colors, layout, PDF opening and badge wording only. Never prices, products, orders or anything else.', 'gold-standard-analytics-for-woocommerce' ) );
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Status', 'gold-standard-analytics-for-woocommerce' ) . '</th><td>';
		$site_id = Integration::site_id();
		echo '<p>' . esc_html__( 'Store id:', 'gold-standard-analytics-for-woocommerce' ) . ' <code>' . esc_html( '' !== $site_id ? $site_id : '—' ) . '</code></p>';
		echo '<p>' . esc_html__( 'Signed channel:', 'gold-standard-analytics-for-woocommerce' ) . ' ' . esc_html( '' !== Integration::heartbeat_secret() ? __( 'ready (secret issued by Gold Standard)', 'gold-standard-analytics-for-woocommerce' ) : __( 'not set up yet — save with monitoring on', 'gold-standard-analytics-for-woocommerce' ) ) . '</p>';
		echo '<p>' . esc_html__( 'Last check-in:', 'gold-standard-analytics-for-woocommerce' ) . ' ' . esc_html( ! empty( $state['last_heartbeat_at'] ) ? (string) $state['last_heartbeat_at'] : '—' ) . '</p>';
		echo '<p>' . esc_html__( 'API:', 'gold-standard-analytics-for-woocommerce' ) . ' <code>' . esc_html( rest_url( Store_API::NS . '/store/health' ) ) . '</code></p>';
		echo '<p class="description">' . esc_html__( 'Requests must be signed with this store’s secret, within five minutes, and each one works once. Plugin updates come only through WordPress’s own updates.', 'gold-standard-analytics-for-woocommerce' ) . '</p>';
		echo '</td></tr></table>';
	}

	/* --------------------------------- save -------------------------------- */

	public function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this integration.', 'gold-standard-analytics-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		if ( ! isset( Experience::TABS[ $tab ] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::PAGE_SLUG ) );
			exit;
		}
		// Each value is allowlisted or sanitized in Experience::sanitize(); custom
		// CSS is cleaned by Experience::clean_css() and saved only for users who
		// may post unfiltered HTML.
		$input  = isset( $_POST['gsa'] ) && is_array( $_POST['gsa'] ) ? map_deep( wp_unslash( $_POST['gsa'] ), array( __CLASS__, 'clean_scalar' ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by clean_scalar and allowlisted in Experience::sanitize().
		$before = Experience::get();
		if ( 'appearance' === $tab && isset( $input['preset'] ) && 'custom' !== $input['preset'] ) {
			// A preset keeps its own colors; the fields only matter for Custom.
			foreach ( Experience::COLOR_KEYS as $key ) {
				unset( $input[ $key ] );
			}
		}
		$after = Experience::save_tab( $tab, $input, current_user_can( 'unfiltered_html' ) );

		if ( 'emails' === $tab ) {
			COA_Emails::set_enabled( ! empty( $_POST['goldstan_email_enabled'] ) );
			if ( $before['account_tab'] !== $after['account_tab'] ) {
				update_option( Receipts::FLUSH_FLAG, 1, false );
			}
		}
		$sent = false;
		if ( 'monitoring' === $tab && $before['monitoring'] !== $after['monitoring'] && '' !== Options::api_key() && $this->integration ) {
			// Turning monitoring on gets the signed channel's secret; turning it
			// off tells Gold Standard to stop expecting check-ins.
			$this->integration->send( 'settings_saved' );
			$sent = true;
		}
		if ( 'growth' === $tab ) {
			delete_transient( Store_API::FEED_CACHE );
		}
		Admin::queue_notice(
			'success',
			$sent ? __( 'Saved. Your monitoring choice was sent to Gold Standard Analytics.', 'gold-standard-analytics-for-woocommerce' ) : __( 'Saved.', 'gold-standard-analytics-for-woocommerce' )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::PAGE_SLUG . '&tab=' . $tab ) );
		exit;
	}

	/**
	 * First pass over posted values: text stays text (CSS keeps its line
	 * breaks; Experience::clean_css() strips markup).
	 */
	public static function clean_scalar( $value ) {
		return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
	}
}

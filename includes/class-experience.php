<?php
/**
 * Storefront experience settings (2.0): appearance, customer emails and
 * receipts, growth (badges, results posts) and store monitoring.
 *
 * They live in their own small option, apart from the connection settings
 * (Options::SETTINGS), and are saved by their own tabbed screens. Saving one
 * tab only changes that tab's keys, so no screen can switch off a setting it
 * does not render. Every value is sanitized against an allowlist here; the
 * storefront reads only values that passed through sanitize().
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Experience {

	const OPTION = 'goldstan_experience';

	/** Tabs and the keys each one owns. */
	const TABS = array(
		'appearance' => array( 'preset', 'layout', 'button_style', 'dark_mode', 'radius', 'accent', 'accent_text', 'surface', 'text', 'muted', 'border', 'show_lot', 'show_date', 'show_purity', 'show_lab', 'show_tests', 'show_pdf', 'show_verify', 'show_icon', 'pdf_mode', 'buybox_button', 'loop_badge', 'loop_badge_text', 'custom_css' ),
		'emails'     => array( 'coa_email_trigger', 'coa_email_delay_hours', 'coa_email_attach_pdf', 'coa_email_late', 'receipt_emails', 'receipt_pages', 'receipt_invoices', 'attach_to_emails', 'attach_max_mb', 'account_tab' ),
		'growth'     => array( 'badge_text', 'badge_style', 'product_badge', 'results_posts', 'results_category', 'testing_qa', 'verify_private', 'coa_feed' ),
		'monitoring' => array( 'monitoring', 'remote_commands', 'remote_config' ),
	);

	/** Settings Gold Standard may change remotely, and only with remote_config on. */
	const REMOTE_CONFIG_KEYS = array( 'preset', 'layout', 'button_style', 'dark_mode', 'radius', 'accent', 'accent_text', 'surface', 'text', 'muted', 'border', 'badge_text', 'badge_style', 'pdf_mode', 'show_purity', 'show_tests' );

	const BOOLEAN_KEYS = array( 'show_lot', 'show_date', 'show_purity', 'show_lab', 'show_tests', 'show_pdf', 'show_verify', 'show_icon', 'buybox_button', 'loop_badge', 'coa_email_attach_pdf', 'coa_email_late', 'receipt_emails', 'receipt_pages', 'receipt_invoices', 'account_tab', 'product_badge', 'testing_qa', 'verify_private', 'coa_feed', 'monitoring', 'remote_commands', 'remote_config' );

	const COLOR_KEYS = array( 'accent', 'accent_text', 'surface', 'text', 'muted', 'border' );

	/** WooCommerce emails a merchant may attach certificate PDFs to. */
	const ATTACHABLE_EMAILS = array( 'customer_processing_order', 'customer_completed_order', 'customer_invoice', 'customer_on_hold_order' );

	private static $cache = null;

	public static function defaults() {
		return array(
			'preset'                => 'classic',
			'layout'                => 'cards',
			'button_style'          => 'outline',
			'dark_mode'             => 'off',
			'radius'                => 8,
			'accent'                => '#2f3a40',
			'accent_text'           => '#ffffff',
			'surface'               => '#ffffff',
			'text'                  => '#1d2327',
			'muted'                 => '#5b6168',
			'border'                => '#dcdcde',
			'show_lot'              => true,
			'show_date'             => true,
			'show_purity'           => true,
			'show_lab'              => true,
			'show_tests'            => true,
			'show_pdf'              => true,
			'show_verify'           => true,
			'show_icon'             => true,
			'pdf_mode'              => 'tab',
			'buybox_button'         => false,
			'loop_badge'            => false,
			'loop_badge_text'       => '',
			'custom_css'            => '',
			// Emails and receipts. The certificate email itself is a WooCommerce
			// email (WooCommerce > Settings > Emails), disabled until the merchant
			// enables it there.
			'coa_email_trigger'     => 'completed',
			'coa_email_delay_hours' => 0,
			'coa_email_attach_pdf'  => false,
			'coa_email_late'        => true,
			'receipt_emails'        => false,
			'receipt_pages'         => true,
			'receipt_invoices'      => false,
			'attach_to_emails'      => array(),
			'attach_max_mb'         => 8,
			'account_tab'           => false,
			// Growth. Nothing here renders until the merchant turns it on.
			'badge_text'            => 'verified',
			'badge_style'           => 'pill',
			'product_badge'         => false,
			'results_posts'         => 'off',
			'results_category'      => 'Lab Results',
			'testing_qa'            => false,
			'verify_private'        => true,
			'coa_feed'              => false,
			// Monitoring is off until the merchant opts in.
			'monitoring'            => false,
			'remote_commands'       => false,
			'remote_config'         => false,
		);
	}

	/**
	 * Color presets. No preset uses blue: they follow the store's palette, or
	 * graphite and gold. Plain data (no translated text), so settings can be
	 * read before WordPress loads translations.
	 */
	const PRESETS = array(
		'classic'  => array(
			'accent'      => '#2f3a40',
			'accent_text' => '#ffffff',
			'surface'     => '#ffffff',
			'text'        => '#1d2327',
			'muted'       => '#5b6168',
			'border'      => '#dcdcde',
		),
		'gold'     => array(
			'accent'      => '#9a7420',
			'accent_text' => '#ffffff',
			'surface'     => '#fffdf7',
			'text'        => '#1f2326',
			'muted'       => '#6b6256',
			'border'      => '#e8dcc0',
		),
		'minimal'  => array(
			'accent'      => '#111111',
			'accent_text' => '#ffffff',
			'surface'     => '#ffffff',
			'text'        => '#111111',
			'muted'       => '#6a6a6a',
			'border'      => '#e6e6e6',
		),
		'clinical' => array(
			'accent'      => '#0f6b63',
			'accent_text' => '#ffffff',
			'surface'     => '#f7fbfa',
			'text'        => '#14211f',
			'muted'       => '#4d6662',
			'border'      => '#cfe2df',
		),
		'dark'     => array(
			'accent'      => '#d4af37',
			'accent_text' => '#151719',
			'surface'     => '#151719',
			'text'        => '#f1f1f1',
			'muted'       => '#a9adb2',
			'border'      => '#2c3136',
		),
	);

	public static function presets() {
		return self::PRESETS;
	}

	/** Preset names for the Appearance tab (translated: call from admin screens only). */
	public static function preset_labels() {
		return array(
			'classic'  => __( 'Classic (graphite)', 'gold-standard-analytics-for-woocommerce' ),
			'gold'     => __( 'Gold Standard (graphite and gold)', 'gold-standard-analytics-for-woocommerce' ),
			'minimal'  => __( 'Minimal (black and white)', 'gold-standard-analytics-for-woocommerce' ),
			'clinical' => __( 'Clinical (teal)', 'gold-standard-analytics-for-woocommerce' ),
			'dark'     => __( 'Dark (charcoal and gold)', 'gold-standard-analytics-for-woocommerce' ),
		);
	}

	public static function get() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::sanitize( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	public static function value( $key ) {
		$all = self::get();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function enabled( $key ) {
		return ! empty( self::get()[ $key ] );
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * The colors in use: a preset's, or the merchant's own for "custom".
	 *
	 * @param array|null $settings Settings (defaults to the saved ones).
	 * @return array accent, accent_text, surface, text, muted, border.
	 */
	public static function palette( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : self::get();
		$presets  = self::presets();
		$preset   = isset( $settings['preset'] ) ? (string) $settings['preset'] : 'classic';
		$source   = isset( $presets[ $preset ] ) ? $presets[ $preset ] : $settings;
		$palette  = array();
		foreach ( self::COLOR_KEYS as $key ) {
			$color           = isset( $source[ $key ] ) ? self::color( $source[ $key ] ) : '';
			$palette[ $key ] = '' !== $color ? $color : self::defaults()[ $key ];
		}
		return $palette;
	}

	/**
	 * Save the keys one tab owns, leaving every other key as it was.
	 *
	 * @param string $tab   Tab id (see TABS).
	 * @param array  $input Raw input for that tab (checkbox absent = off).
	 * @param bool   $allow_css Whether the user may save custom CSS.
	 * @return array Saved settings.
	 */
	public static function save_tab( $tab, $input, $allow_css = false ) {
		if ( ! isset( self::TABS[ $tab ] ) ) {
			return self::get();
		}
		$input   = is_array( $input ) ? $input : array();
		$current = self::get();
		$next    = $current;
		foreach ( self::TABS[ $tab ] as $key ) {
			if ( in_array( $key, self::BOOLEAN_KEYS, true ) ) {
				$next[ $key ] = ! empty( $input[ $key ] );
			} elseif ( 'custom_css' === $key ) {
				if ( $allow_css ) {
					$next[ $key ] = isset( $input[ $key ] ) ? (string) $input[ $key ] : '';
				}
			} elseif ( array_key_exists( $key, $input ) ) {
				$next[ $key ] = $input[ $key ];
			}
		}
		$clean = self::sanitize( $next, $current );
		update_option( self::OPTION, $clean, true );
		self::flush_cache();
		return self::get();
	}

	/**
	 * Apply a remote change from Gold Standard (store command "config"). Only
	 * REMOTE_CONFIG_KEYS, only when the merchant turned remote_config on.
	 *
	 * @param array $changes Key => value.
	 * @return array|\WP_Error Keys that changed.
	 */
	public static function apply_remote_config( $changes ) {
		if ( ! self::enabled( 'remote_config' ) ) {
			return new \WP_Error( 'goldstan_remote_config_off', 'Remote settings are turned off on this store.' );
		}
		$current = self::get();
		$next    = $current;
		$changed = array();
		foreach ( is_array( $changes ) ? $changes : array() as $key => $value ) {
			if ( in_array( $key, self::REMOTE_CONFIG_KEYS, true ) ) {
				$next[ $key ] = $value;
			}
		}
		$clean = self::sanitize( $next, $current );
		foreach ( self::REMOTE_CONFIG_KEYS as $key ) {
			if ( $clean[ $key ] !== $current[ $key ] ) {
				$changed[] = $key;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $clean, true );
			self::flush_cache();
		}
		return $changed;
	}

	/**
	 * Allowlist every value; anything unknown falls back to $fallback.
	 *
	 * @param array $input    Values to clean.
	 * @param array $fallback Values to keep when an input is invalid.
	 * @return array
	 */
	public static function sanitize( $input, $fallback ) {
		$defaults = self::defaults();
		$fallback = wp_parse_args( is_array( $fallback ) ? $fallback : array(), $defaults );
		$input    = wp_parse_args( is_array( $input ) ? $input : array(), $fallback );
		$out      = array();

		$choices = array(
			'preset'            => array_merge( array_keys( self::presets() ), array( 'custom' ) ),
			'layout'            => array( 'cards', 'list', 'table', 'compact' ),
			'button_style'      => array( 'filled', 'outline', 'link' ),
			'dark_mode'         => array( 'off', 'auto' ),
			'pdf_mode'          => array( 'tab', 'modal', 'download' ),
			'coa_email_trigger' => array( 'completed', 'processing' ),
			'badge_text'        => array( 'verified', 'tested', 'authentic' ),
			'badge_style'       => array( 'pill', 'seal', 'text' ),
			'results_posts'     => array( 'off', 'draft' ),
		);
		foreach ( $choices as $key => $allowed ) {
			$value       = is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
			$out[ $key ] = in_array( $value, $allowed, true ) ? $value : $fallback[ $key ];
		}
		foreach ( self::BOOLEAN_KEYS as $key ) {
			$out[ $key ] = (bool) $input[ $key ];
		}
		foreach ( self::COLOR_KEYS as $key ) {
			$color       = self::color( $input[ $key ] );
			$out[ $key ] = '' !== $color ? $color : $fallback[ $key ];
		}
		$out['radius']                = self::clamp_int( $input['radius'], 0, 24, $fallback['radius'] );
		$out['coa_email_delay_hours'] = self::clamp_int( $input['coa_email_delay_hours'], 0, 168, $fallback['coa_email_delay_hours'] );
		$out['attach_max_mb']         = self::clamp_int( $input['attach_max_mb'], 1, 15, $fallback['attach_max_mb'] );
		$out['loop_badge_text']       = substr( sanitize_text_field( (string) $input['loop_badge_text'] ), 0, 40 );
		$category                     = substr( sanitize_text_field( (string) $input['results_category'] ), 0, 60 );
		$out['results_category']      = '' !== $category ? $category : $defaults['results_category'];
		$out['custom_css']            = self::clean_css( $input['custom_css'] );

		$emails = array();
		foreach ( is_array( $input['attach_to_emails'] ) ? $input['attach_to_emails'] : array() as $email_id ) {
			$email_id = (string) $email_id;
			if ( in_array( $email_id, self::ATTACHABLE_EMAILS, true ) && ! in_array( $email_id, $emails, true ) ) {
				$emails[] = $email_id;
			}
		}
		$out['attach_to_emails'] = $emails;
		// Remote commands and settings ride on monitoring's signed channel.
		if ( ! $out['monitoring'] ) {
			$out['remote_commands'] = false;
			$out['remote_config']   = false;
		}
		return $out;
	}

	/** A #rrggbb color or ''. */
	public static function color( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( preg_match( '/^#([0-9a-fA-F]{3}){1,2}$/', $value ) ) {
			if ( 4 === strlen( $value ) ) {
				$value = '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
			}
			return strtolower( $value );
		}
		return '';
	}

	/**
	 * Custom CSS as plain declarations: no markup, no way out of the style
	 * element, no remote imports or legacy script hooks, at most 8 KB.
	 *
	 * @param mixed $css Raw CSS.
	 * @return string
	 */
	public static function clean_css( $css ) {
		$css = is_scalar( $css ) ? (string) $css : '';
		$css = wp_strip_all_tags( $css );
		$css = str_replace( array( '<', '>' ), '', $css );
		$css = preg_replace( '/@import[^;]*;?/i', '', $css );
		$css = preg_replace( '/(expression\s*\(|javascript:|behavior\s*:|-moz-binding)/i', '', (string) $css );
		return substr( trim( (string) $css ), 0, 8192 );
	}

	private static function clamp_int( $value, $min, $max, $fallback ) {
		if ( ! is_numeric( $value ) ) {
			return (int) $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}

	/** Label shown on badges, per the merchant's choice. */
	public static function badge_label( $choice = null ) {
		$choice = null === $choice ? (string) self::value( 'badge_text' ) : (string) $choice;
		switch ( $choice ) {
			case 'tested':
				return __( 'Tested by Gold Standard', 'gold-standard-analytics-for-woocommerce' );
			case 'authentic':
				return __( 'Gold Standard Authentic', 'gold-standard-analytics-for-woocommerce' );
			default:
				return __( 'Verified by Gold Standard Analytics', 'gold-standard-analytics-for-woocommerce' );
		}
	}
}

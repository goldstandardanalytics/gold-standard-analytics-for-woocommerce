<?php
/**
 * The HTML the plugin's own templates may contain, for escaping at output.
 *
 * Panels, badges, receipts and the library are built from escaped pieces;
 * every place that prints one passes it through wp_kses() with this list as
 * well, so nothing reaches the page unescaped even if a builder changes.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Kses {

	private static $allowed = null;

	/**
	 * Post HTML plus the inline SVG icons and the library's search form.
	 *
	 * @return array
	 */
	public static function allowed() {
		if ( null !== self::$allowed ) {
			return self::$allowed;
		}
		$tags           = wp_kses_allowed_html( 'post' );
		$svg            = array(
			'class'       => true,
			'viewbox'     => true,
			'width'       => true,
			'height'      => true,
			'aria-hidden' => true,
			'focusable'   => true,
			'role'        => true,
			'xmlns'       => true,
		);
		$path           = array(
			'd'               => true,
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linejoin' => true,
			'stroke-linecap'  => true,
		);
		$tags['svg']    = $svg;
		$tags['path']   = $path;
		$tags['form']   = array_merge(
			isset( $tags['form'] ) ? $tags['form'] : array(),
			array(
				'action' => true,
				'method' => true,
				'class'  => true,
				'role'   => true,
			)
		);
		$tags['input']  = array(
			'type'        => true,
			'name'        => true,
			'value'       => true,
			'size'        => true,
			'placeholder' => true,
			'class'       => true,
			'id'          => true,
			'checked'     => true,
			'min'         => true,
			'max'         => true,
			'aria-label'  => true,
		);
		$tags['select'] = array(
			'name'       => true,
			'class'      => true,
			'id'         => true,
			'aria-label' => true,
		);
		$tags['option'] = array(
			'value'    => true,
			'selected' => true,
		);
		foreach ( array( 'a', 'li', 'span', 'div', 'p', 'section', 'small', 'ul', 'dl', 'button' ) as $tag ) {
			$tags[ $tag ] = array_merge(
				isset( $tags[ $tag ] ) ? $tags[ $tag ] : array(),
				array(
					'class'           => true,
					'id'              => true,
					'style'           => true,
					'title'           => true,
					'hidden'          => true,
					'aria-labelledby' => true,
					'aria-label'      => true,
					'data-*'          => true,
				)
			);
		}
		$tags['a']     = array_merge(
			$tags['a'],
			array(
				'href'     => true,
				'rel'      => true,
				'target'   => true,
				'download' => true,
			)
		);
		self::$allowed = $tags;
		return self::$allowed;
	}
}

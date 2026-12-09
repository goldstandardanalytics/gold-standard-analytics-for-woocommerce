/* Gold Standard Analytics for WooCommerce: block editor controls.
 * Server-rendered blocks; this file only adds their sidebar settings and a
 * live server preview. No build step. */
( function ( wp ) {
	'use strict';
	if ( ! wp || ! wp.blocks ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var Inspector = ( wp.blockEditor || wp.editor ).InspectorControls;
	var useBlockProps = ( wp.blockEditor || {} ).useBlockProps;
	var c = wp.components;
	var SSR = wp.serverSideRender;
	var domain = 'gold-standard-analytics-for-woocommerce';

	function edit( name, controls ) {
		return function ( props ) {
			var wrapper = useBlockProps ? useBlockProps() : {};
			return el(
				'div',
				wrapper,
				el( Inspector, {}, el( c.PanelBody, { title: __( 'Settings', domain ) }, controls( props ) ) ),
				el( SSR, { block: name, attributes: props.attributes } )
			);
		};
	}
	function number( props, key, label ) {
		return el( c.TextControl, {
			type: 'number',
			label: label,
			value: props.attributes[ key ] || '',
			onChange: function ( value ) { var o = {}; o[ key ] = parseInt( value, 10 ) || 0; props.setAttributes( o ); }
		} );
	}
	function text( props, key, label, help ) {
		return el( c.TextControl, {
			label: label,
			help: help,
			value: props.attributes[ key ] || '',
			onChange: function ( value ) { var o = {}; o[ key ] = value; props.setAttributes( o ); }
		} );
	}

	var blocks = {
		'gold-standard-analytics/coa-panel': function ( p ) {
			return [ number( p, 'productId', __( 'Product ID (empty: the current product)', domain ) ) ];
		},
		'gold-standard-analytics/coa-library': function ( p ) {
			return [
				number( p, 'perPage', __( 'Certificates per page', domain ) ),
				el( c.ToggleControl, {
					label: __( 'Search and filters', domain ),
					checked: p.attributes.search !== false,
					onChange: function ( value ) { p.setAttributes( { search: value } ); }
				} )
			];
		},
		'gold-standard-analytics/trust-badge': function ( p ) {
			return [
				text( p, 'accession', __( 'Certificate number (optional)', domain ), __( 'Empty: the current product’s certificate, or the verification page.', domain ) ),
				el( c.SelectControl, {
					label: __( 'Link type', domain ),
					value: p.attributes.rel || '',
					options: [
						{ label: __( 'Normal link', domain ), value: '' },
						{ label: 'nofollow', value: 'nofollow' },
						{ label: 'sponsored', value: 'sponsored' }
					],
					onChange: function ( value ) { p.setAttributes( { rel: value } ); }
				} )
			];
		},
		'gold-standard-analytics/order-coas': function () {
			return [ el( 'p', {}, __( 'Shows the certificates of the order on a thank-you page.', domain ) ) ];
		}
	};

	Object.keys( blocks ).forEach( function ( name ) {
		if ( wp.blocks.getBlockType( name ) ) {
			return;
		}
		var meta = ( window.goldstanBlocks || {} )[ name ] || {};
		wp.blocks.registerBlockType( name, {
			apiVersion: 3,
			title: meta.title || name,
			description: meta.description || '',
			category: 'woocommerce',
			icon: 'yes-alt',
			attributes: meta.attributes || {},
			supports: { html: false },
			edit: edit( name, blocks[ name ] ),
			save: function () { return null; }
		} );
	} );
}( window.wp ) );

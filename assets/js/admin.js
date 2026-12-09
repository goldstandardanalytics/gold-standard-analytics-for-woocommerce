/* Gold Standard Analytics for WooCommerce: live preview on the Appearance tab. */
( function ( $ ) {
	'use strict';
	var presets = window.goldstanPresets || {};
	var $preview = $( '#gsa-preview' );
	var keys = [ 'accent', 'accent_text', 'surface', 'text', 'muted', 'border' ];

	function targets() {
		return $preview.find( '.gsa-ui' ).add( $( '#gsa-badge-preview .gsa-ui' ) );
	}
	function applyColors( colors ) {
		targets().each( function () {
			for ( var i = 0; i < keys.length; i++ ) {
				if ( colors[ keys[ i ] ] ) {
					this.style.setProperty( '--gsa-' + keys[ i ].replace( '_', '-' ), colors[ keys[ i ] ] );
				}
			}
		} );
	}
	function currentCustom() {
		var colors = {};
		$( '.gsa-color' ).each( function () {
			colors[ $( this ).attr( 'name' ).replace( /^gsa\[|\]$/g, '' ) ] = $( this ).val();
		} );
		return colors;
	}
	function swapClass( $el, prefix, value ) {
		$el.removeClass( function ( i, cls ) {
			return ( cls.match( new RegExp( '(^|\\s)' + prefix + '\\S+', 'g' ) ) || [] ).join( ' ' );
		} ).addClass( prefix + value );
	}

	$( '.gsa-color' ).wpColorPicker( {
		change: function ( event, ui ) {
			$( event.target ).val( ui.color.toString() );
			$( '#gsa-preset' ).val( 'custom' );
			applyColors( currentCustom() );
		}
	} );
	$( '#gsa-preset' ).on( 'change', function () {
		var preset = presets[ this.value ];
		if ( preset ) {
			$.each( preset, function ( key, value ) {
				$( '.gsa-color[name="gsa[' + key + ']"]' ).wpColorPicker( 'color', value );
			} );
			$( '#gsa-preset' ).val( this.value );
			applyColors( preset );
		}
	} );
	$( '#gsa-layout' ).on( 'change', function () {
		swapClass( $preview.find( '.gsa-coa' ), 'gsa-coa--', this.value );
	} );
	$( '#gsa-button_style' ).on( 'change', function () {
		swapClass( $preview.find( '.gsa-coa' ), 'gsa-btn--', this.value );
	} );
	$( '#gsa-badge_style' ).on( 'change', function () {
		swapClass( $( '.gsa-badge' ), 'gsa-badge--', this.value );
	} );
	$( '#gsa-radius' ).on( 'input change', function () {
		var value = Math.max( 0, Math.min( 24, parseInt( this.value, 10 ) || 0 ) ) + 'px';
		targets().each( function () { this.style.setProperty( '--gsa-radius', value ); } );
	} );
}( jQuery ) );

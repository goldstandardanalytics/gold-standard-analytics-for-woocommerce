/* Gold Standard Analytics for WooCommerce: optional storefront behaviour.
 * Loaded only when the PDF viewer or the buy-box button needs it.
 * - a[data-gsa-pdf]: opens the PDF in a dialog on wide screens (phones keep
 *   the new tab, where their own PDF viewer works better).
 * - a[data-gsa-open-tab]: opens the WooCommerce product tab, then scrolls to it.
 * - variable products: certificates follow the chosen variation. */
( function () {
	'use strict';
	var viewer = null;
	var text = window.goldstanCoaText || { open: 'Open in new tab', close: 'Close', pdf: 'Certificate PDF' };

	function openViewer( href, title ) {
		if ( ! viewer ) {
			viewer = document.createElement( 'dialog' );
			viewer.className = 'gsa-ui gsa-viewer';
			viewer.innerHTML = '<div class="gsa-viewer__bar"><strong></strong><span><a target="_blank" rel="noopener"></a> <button type="button" class="gsa-btn"></button></span></div><iframe></iframe>';
			viewer.querySelector( 'a' ).textContent = text.open;
			viewer.querySelector( 'button' ).textContent = text.close;
			viewer.querySelector( 'iframe' ).title = text.pdf;
			viewer.querySelector( 'button' ).addEventListener( 'click', function () { viewer.close(); } );
			viewer.addEventListener( 'close', function () { viewer.querySelector( 'iframe' ).src = 'about:blank'; } );
			document.body.appendChild( viewer );
		}
		viewer.querySelector( 'strong' ).textContent = title || '';
		viewer.querySelector( 'a' ).href = href;
		viewer.querySelector( 'iframe' ).src = href;
		viewer.showModal();
	}

	// Variable products: show the chosen variation's certificates (and the
	// product-wide ones); show all again when the choice is cleared.
	function showVariation( id ) {
		var items = document.querySelectorAll( '.gsa-coa__item[data-gsa-variation]' );
		for ( var i = 0; i < items.length; i++ ) {
			items[ i ].hidden = !! id && items[ i ].getAttribute( 'data-gsa-variation' ) !== String( id );
		}
	}
	if ( window.jQuery ) {
		window.jQuery( document.body )
			.on( 'found_variation', '.variations_form', function ( event, variation ) { showVariation( variation && variation.variation_id ); } )
			.on( 'reset_data', '.variations_form', function () { showVariation( 0 ); } );
	}

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest ? event.target.closest( 'a[data-gsa-pdf], a[data-gsa-open-tab]' ) : null;
		if ( ! link || event.metaKey || event.ctrlKey || event.shiftKey ) {
			return;
		}
		if ( link.hasAttribute( 'data-gsa-pdf' ) ) {
			if ( typeof HTMLDialogElement === 'undefined' || window.matchMedia( '(max-width: 640px)' ).matches ) {
				return;
			}
			event.preventDefault();
			var item = link.closest( '.gsa-coa__item' );
			var name = item ? item.querySelector( '.gsa-coa__title' ) : null;
			openViewer( link.href, name ? name.textContent : '' );
			return;
		}
		var tab = document.querySelector( '#tab-title-' + link.getAttribute( 'data-gsa-open-tab' ) + ' a' );
		if ( tab ) {
			event.preventDefault();
			tab.click();
			tab.scrollIntoView( { block: 'start' } );
		}
	} );
}() );

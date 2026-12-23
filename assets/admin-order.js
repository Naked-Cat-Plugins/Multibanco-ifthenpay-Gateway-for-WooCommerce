/**
 * The ifthenpay box on the order edit screen: issue a new Multibanco reference, request MB WAY again,
 * simulate a callback (WP_DEBUG only), and warn when the order value changed the payment details.
 *
 * Texts: window.ifthenpayAdminOrder.i18n. Everything else comes from the buttons' data- attributes.
 */
( function ( $ ) {
	'use strict';

	var i18n = ( window.ifthenpayAdminOrder && window.ifthenpayAdminOrder.i18n ) || {};

	// Issue a new Multibanco reference, or request MB WAY payment again
	$( document ).on( 'click', '.ifthenpay-request-payment-again', function () {
		var $button = $( this );
		var label = $button.val();
		if ( ! window.confirm( $button.data( 'confirm' ) ) ) {
			return;
		}
		var data = {
			action: $button.data( 'action' ),
			order_id: $button.data( 'order-id' ),
			nonce: $button.data( 'nonce' ),
		};
		if ( $button.is( '[data-phone]' ) ) {
			var phone = window.prompt( i18n.phone, String( $button.data( 'phone' ) || '' ) );
			if ( ! phone || phone.length !== 9 ) {
				window.alert( i18n.invalidPhone );
				return;
			}
			data.phone = phone;
		}
		$button.val( i18n.wait );
		$.post( window.ajaxurl, data, function ( response ) {
			if ( response.status === 1 ) {
				$button.val( i18n.done );
				window.alert( response.message );
				window.location.reload();
			} else {
				$button.val( label );
				window.alert( response.error );
			}
		}, 'json' ).fail( function () {
			$button.val( label );
			window.alert( i18n.unknownError );
		} );
	} );

	// Simulate the callback (testing tool, WP_DEBUG only)
	$( document ).on( 'click', '.ifthenpay-simulate-callback', function () {
		if ( ! window.confirm( i18n.simulateConfirm ) ) {
			return;
		}
		$.get( $( this ).data( 'callback-url' ), '', function () {
			window.alert( i18n.simulateDone );
			window.location.reload();
		} ).fail( function () {
			window.alert( i18n.simulateFail );
		} );
	} );

	// The order value changed and a new reference was issued: tell the shop and reload
	function detailsChanged( root ) {
		var $marker = $( root ).find( '.ifthenpay-payment-details-changed' ).addBack( '.ifthenpay-payment-details-changed' ).first();
		if ( $marker.length ) {
			$marker.remove();
			window.alert( $marker.data( 'message' ) );
			window.location.reload();
		}
	}
	$( function () {
		detailsChanged( document.body );
		// The order items box is reloaded through AJAX after recalculating or editing items
		if ( window.MutationObserver ) {
			new window.MutationObserver( function ( mutations ) {
				mutations.forEach( function ( mutation ) {
					Array.prototype.forEach.call( mutation.addedNodes, function ( node ) {
						if ( node.nodeType === 1 ) {
							detailsChanged( node );
						}
					} );
				} );
			} ).observe( document.body, { childList: true, subtree: true } );
		}
	} );
}( jQuery ) );

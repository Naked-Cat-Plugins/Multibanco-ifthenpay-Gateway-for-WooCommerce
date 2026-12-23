/**
 * Dismiss the "new payment method" notices for a year, for the current user.
 */
( function ( $ ) {
	'use strict';

	$( document ).on( 'click', '[id$="_newmethod_notice"] button.notice-dismiss', function () {
		var noticeId = $( this ).closest( '[id$="_newmethod_notice"]' ).attr( 'id' );
		$.post( window.ajaxurl, {
			action: 'ifthenpay_dismiss_newmethod_notice',
			nonce: window.ifthenpayAdminNotices.nonce,
			method_id: noticeId.replace( /_newmethod_notice$/, '' ),
		} );
	} );
}( jQuery ) );

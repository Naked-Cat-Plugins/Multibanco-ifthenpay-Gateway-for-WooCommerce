/**
 * MB WAY phone number field on the classic checkout and the pay for order page: the country code select.
 *
 * The classic checkout replaces the payment fields on every update, so the select is set up again each time.
 */
( function ( $ ) {
	'use strict';

	function setup() {
		if ( typeof $.fn.selectWoo !== 'function' ) {
			return;
		}
		$( '#mbway_ifthen_for_woocommerce_country_code' ).not( '.select2-hidden-accessible' ).selectWoo().trigger( 'change' ).prop( 'required', true );
	}

	$( setup );
	$( document.body ).on( 'updated_checkout payment_method_selected', setup );
}( jQuery ) );

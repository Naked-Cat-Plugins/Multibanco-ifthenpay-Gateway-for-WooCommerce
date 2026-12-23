/**
 * Styles and scripts loaded as files instead of printed into the page: the payment instructions on the order
 * received page, the MB WAY phone field on the classic checkout, and the ifthenpay box on the order edit screen.
 */
const { test, expect } = require( '@playwright/test' );
const nc = require( process.env.NAKEDCAT_TESTS_LIB + '/js/helpers.js' );
const { TEST_PRODUCT_ID, addToCart, emptyCart } = require( './helpers' );

const orders = [];

/**
 * The last line WP-CLI printed.
 *
 * @param {string} php Code to run.
 * @return {string}
 */
function wpValue( php ) {
	return nc.wpEval( php ).trim().split( '\n' ).pop();
}

/**
 * A guest Multibanco order on hold, with a reference that expired a day ago.
 *
 * @return {{id: number, url: string, edit: string}}
 */
function multibancoOrder() {
	const order = JSON.parse(
		wpValue( `$m = WC_IfthenPay_Webdados(); $o = wc_create_order();
			$f = new WC_Order_Item_Fee(); $f->set_name( 'Test' ); $f->set_total( 24.9 ); $o->add_item( $f );
			$o->set_payment_method( $m->multibanco_id ); $o->calculate_totals( false ); $o->set_status( 'on-hold' ); $o->save();
			$m->set_order_multibanco_details( $o->get_id(), array( 'ent' => '12345', 'ref' => '123456789', 'val' => '24.90', 'exp' => date_i18n( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
			echo wp_json_encode( array( 'id' => $o->get_id(), 'url' => $o->get_checkout_order_received_url(), 'edit' => $o->get_edit_order_url() ) );` )
	);
	orders.push( order.id );
	return order;
}

test.afterAll( () => {
	if ( orders.length ) {
		nc.wpEval( `foreach ( array( ${ orders.map( Number ).join( ',' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }` );
	}
} );

test( 'order received page: the payment instructions stylesheet is in the head and styles the table', async ( { browser } ) => {
	const order = multibancoOrder();
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] }, ignoreHTTPSErrors: true } );
	const page = await context.newPage();
	await page.goto( order.url );

	await expect( page.locator( 'head link#ifthenpay-thankyou-css' ) ).toHaveCount( 1 );
	const table = page.locator( 'table.multibanco_ifthen_for_woocommerce_table' );
	await expect( table ).toBeVisible();
	expect( await table.evaluate( ( el ) => getComputedStyle( el ).maxWidth ) ).toBe( '325px' );
	expect( await page.locator( '.woocommerce-order style, .woocommerce-order-details style' ).count() ).toBe( 0 );

	await context.close();
} );

test( 'classic checkout: the MB WAY phone field is styled and its country code select is set up', async ( { page } ) => {
	const url = nc.ensurePage( 'nakedcat-tests-ifthenpay-classic-checkout', '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' ).trim().split( '\n' ).pop();
	await page.goto( '/' );
	await addToCart( page, TEST_PRODUCT_ID );
	await page.goto( url );

	const radio = page.locator( '#payment_method_mbway_ifthen_for_woocommerce' );
	test.skip( ! ( await radio.count() ), 'MB WAY is not offered at this checkout' );
	await radio.check( { force: true } );
	const field = page.locator( '#mbway_ifthen_for_woocommerce_phone_field' );
	await expect( field ).toBeVisible( { timeout: 15000 } );
	expect( await field.evaluate( ( el ) => getComputedStyle( el ).containerType ) ).toBe( 'inline-size' );
	if ( await page.locator( '#mbway_ifthen_for_woocommerce_country_code' ).count() ) {
		// selectWoo hides the original select once it is set up, also after the checkout updates the payment fields
		await expect( page.locator( '#mbway_ifthen_for_woocommerce_country_code' ) ).toHaveClass( /select2-hidden-accessible/, { timeout: 15000 } );
		await page.evaluate( () => jQuery( document.body ).trigger( 'update_checkout' ) );
		await page.waitForTimeout( 1500 );
		await expect( page.locator( '#mbway_ifthen_for_woocommerce_country_code' ) ).toHaveClass( /select2-hidden-accessible/, { timeout: 15000 } );
	}
	expect( await page.locator( '#payment style, #payment script' ).count() ).toBe( 0 );

	await emptyCart( page );
} );

test( 'order edit screen: the new Multibanco reference button works from the script file', async ( { page } ) => {
	const order = multibancoOrder();
	await page.goto( order.edit );

	const button = page.locator( '.ifthenpay-request-payment-again[data-action="multibanco_ifthen_request_payment_again"]' );
	await expect( button ).toBeVisible();
	await expect( page.locator( 'script#ifthenpay-admin-order-js' ) ).toHaveCount( 1 );

	// Dismissing the confirmation changes nothing: no reference is requested from ifthenpay
	let message = '';
	page.once( 'dialog', async ( dialog ) => {
		message = dialog.message();
		await dialog.dismiss();
	} );
	await button.click();
	await expect.poll( () => message ).toContain( 'new Multibanco reference' );
	await expect( button ).toHaveValue( await button.getAttribute( 'value' ) );

	// With WP_DEBUG on, the testing tool that simulates the ifthenpay callback
	const simulate = page.locator( '.ifthenpay-simulate-callback' );
	if ( await simulate.count() ) {
		expect( await simulate.getAttribute( 'data-callback-url' ) ).toContain( 'WC_Multibanco_IfThen_Webdados' );
		let confirmText = '';
		page.once( 'dialog', async ( dialog ) => {
			confirmText = dialog.message();
			await dialog.dismiss();
		} );
		await simulate.click();
		await expect.poll( () => confirmText ).toContain( 'testing tool' );
	}
} );

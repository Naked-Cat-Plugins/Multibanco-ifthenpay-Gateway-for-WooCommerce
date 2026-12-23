/**
 * WebMCP tools on the order received page, called the way a browser agent calls them.
 *
 * A stub document.modelContext, installed before each page loads, records the tools the page registers.
 * The orders are created with WP-CLI and deleted at the end.
 */
const { test, expect } = require( '@playwright/test' );
const nc = require( process.env.NAKEDCAT_TESTS_LIB + '/js/helpers.js' );

const orders = [];

/**
 * The last line WP-CLI printed (anything before it is notices from other plugins).
 *
 * @param {string} php Code to run.
 * @return {string}
 */
function wpValue( php ) {
	return nc.wpEval( php ).trim().split( '\n' ).pop();
}

/**
 * A guest order paid with one of our methods, and its order received URL.
 *
 * @param {string} method  multibanco, mbway or creditcard.
 * @param {Object} options expired: the reference or request can no longer be used.
 * @return {{id: number, key: string, url: string}}
 */
function createOrder( method, options = {} ) {
	const expired = options.expired ? 'true' : 'false';
	const order = JSON.parse(
		wpValue( `$m = WC_IfthenPay_Webdados(); $o = wc_create_order();
			$f = new WC_Order_Item_Fee(); $f->set_name( 'Test' ); $f->set_total( 24.9 ); $o->add_item( $f );
			$ids = array( 'multibanco' => $m->multibanco_id, 'mbway' => $m->mbway_id, 'creditcard' => $m->creditcard_id );
			$o->set_payment_method( $ids['${ method }'] ); $o->set_payment_method_title( '${ method }' ); $o->calculate_totals( false ); $o->set_status( 'on-hold' ); $o->save();
			$exp = date_i18n( 'Y-m-d H:i:s', ${ expired } ? time() - HOUR_IN_SECONDS : time() + DAY_IN_SECONDS );
			if ( 'multibanco' === '${ method }' ) { $m->set_order_multibanco_details( $o->get_id(), array( 'ent' => '12345', 'ref' => '123456789', 'val' => '24.90', 'exp' => $exp ) ); }
			if ( 'mbway' === '${ method }' ) { $m->set_order_mbway_details( $o->get_id(), array( 'mbwaykey' => 'KEY', 'id_pedido' => 'PEDIDO1', 'phone' => '912345678', 'val' => '24.90', 'exp' => $exp ) ); $o = wc_get_order( $o->get_id() ); $o->update_meta_data( '_' . $m->mbway_id . '_exp', $exp ); $o->save(); }
			echo wp_json_encode( array( 'id' => $o->get_id(), 'key' => $o->get_order_key(), 'url' => $o->get_checkout_order_received_url() ) );` )
	);
	orders.push( order.id );
	return order;
}

test.afterAll( () => {
	if ( orders.length ) {
		nc.wpEval( `foreach ( array( ${ orders.map( Number ).join( ',' ) } ) as $id ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } }` );
	}
} );

/**
 * A guest page with the WebMCP stub.
 *
 * @param {import('@playwright/test').Browser} browser Browser.
 * @return {Promise<{context: import('@playwright/test').BrowserContext, page: import('@playwright/test').Page}>}
 */
async function guestPage( browser ) {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] }, ignoreHTTPSErrors: true } );
	await context.addInitScript( () => {
		window.__webmcpTools = {};
		Object.defineProperty( document, 'modelContext', {
			configurable: true,
			value: {
				registerTool( tool ) {
					window.__webmcpTools[ tool.name ] = tool;
					return Promise.resolve();
				},
				waitForToolsUntil( promise ) {
					window.__webmcpWaited = true;
					return promise;
				},
			},
		} );
	} );
	return { context, page: await context.newPage() };
}

/**
 * The tools the page registered.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<string[]>}
 */
function registeredTools( page ) {
	return page.evaluate( () => Object.keys( window.__webmcpTools || {} ).sort() );
}

/**
 * Call a tool and parse its JSON answer.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          name Tool name.
 * @return {Promise<Object>}
 */
function callTool( page, name ) {
	return page.evaluate( async ( toolName ) => {
		const answer = await window.__webmcpTools[ toolName ].execute( {}, { signal: new AbortController().signal } );
		return JSON.parse( answer.content[ 0 ].text );
	}, name );
}

test( 'Multibanco: both tools, the instructions the page shows, and the payment arriving', async ( { browser } ) => {
	const order = createOrder( 'multibanco' );
	const { context, page } = await guestPage( browser );
	await page.goto( order.url );

	await expect.poll( () => registeredTools( page ) ).toEqual( [ 'ifthenpay_get_payment_instructions', 'ifthenpay_get_payment_status' ] );
	expect( await page.evaluate( () => window.__webmcpWaited ) ).toBe( true );

	const read = await callTool( page, 'ifthenpay_get_payment_instructions' );
	expect( read.method ).toBe( 'multibanco' );
	expect( read.state ).toBe( 'awaiting_payment' );
	expect( read.instructions.entity ).toBe( '12345' );
	expect( read.instructions.reference ).toBe( '123456789' );
	expect( read.instructions.amount ).toBe( 24.9 );
	expect( read.instructions.expired ).toBe( false );
	expect( read.pay_url ).toContain( order.key );

	// The same values on the table, for agents that read the page
	await expect( page.locator( 'tr[data-ifthenpay-field="reference"]' ) ).toHaveAttribute( 'data-value', '123456789' );
	await expect( page.locator( 'tr[data-ifthenpay-field="amount"]' ) ).toHaveAttribute( 'data-value', '24.90' );

	expect( ( await callTool( page, 'ifthenpay_get_payment_status' ) ).state ).toBe( 'awaiting_payment' );
	nc.wpEval( `wc_get_order( ${ Number( order.id ) } )->payment_complete();` );
	const paid = await callTool( page, 'ifthenpay_get_payment_status' );
	expect( paid.state ).toBe( 'paid' );
	expect( paid.pay_url ).toBeUndefined();

	await context.close();
} );

test( 'MB WAY: an expired request says so and points to the pay for order page', async ( { browser } ) => {
	const order = createOrder( 'mbway', { expired: true } );
	const { context, page } = await guestPage( browser );
	await page.goto( order.url );

	await expect.poll( () => registeredTools( page ) ).toContain( 'ifthenpay_get_payment_instructions' );
	const read = await callTool( page, 'ifthenpay_get_payment_instructions' );
	expect( read.method ).toBe( 'mbway' );
	expect( read.state ).toBe( 'expired' );
	expect( read.instructions.expired ).toBe( true );
	expect( read.pay_url ).toContain( 'order-pay' );

	await context.close();
} );

test( 'Credit card: only the status tool', async ( { browser } ) => {
	const order = createOrder( 'creditcard' );
	const { context, page } = await guestPage( browser );
	await page.goto( order.url );

	await expect.poll( () => registeredTools( page ) ).toEqual( [ 'ifthenpay_get_payment_status' ] );
	expect( ( await callTool( page, 'ifthenpay_get_payment_status' ) ).method ).toBe( 'creditcard' );

	await context.close();
} );

test( 'No tools and no order data without the order key', async ( { browser } ) => {
	const order = createOrder( 'multibanco' );
	const { context, page } = await guestPage( browser );
	await page.goto( order.url.split( '?' )[ 0 ] );

	expect( await page.evaluate( () => typeof window.ifthenpayWebmcp ) ).toBe( 'undefined' );
	expect( await registeredTools( page ) ).toEqual( [] );

	await context.close();
} );

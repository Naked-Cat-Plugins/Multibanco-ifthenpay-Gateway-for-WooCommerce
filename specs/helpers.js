const BASE_URL             = process.env.WP_BASE_URL || 'https://wordpress.local';
const TEST_PRODUCT_ID      = process.env.TEST_PRODUCT_ID || '19191';
const CHECKOUT_BLOCKS_SLUG = 'checkout-blocks-2';

/**
 * Get the Store API nonce: WooCommerce sends it in the "Nonce" header of every cart response.
 * page.request shares the browser context's cookies, so the nonce matches the page's session.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<{nonce: string, cart: object}>}
 */
async function getCart( page ) {
	const res = await page.request.get( `${ BASE_URL }/wp-json/wc/store/v1/cart` );
	if ( ! res.ok() ) {
		throw new Error( `Store API cart request failed: HTTP ${ res.status() } ${ await res.text() }` );
	}
	const nonce = res.headers().nonce || '';
	if ( ! nonce ) {
		throw new Error( 'Store API cart response has no Nonce header' );
	}
	return { nonce, cart: await res.json() };
}

/**
 * Add a product to the WooCommerce cart via the Store API.
 * Throws when WooCommerce refuses it, so a test never goes on with an empty cart.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} productId
 * @param {number} quantity
 */
async function addToCart( page, productId = TEST_PRODUCT_ID, quantity = 1 ) {
	const { nonce } = await getCart( page );
	const res       = await page.request.post( `${ BASE_URL }/wp-json/wc/store/v1/cart/add-item`, {
		data: { id: Number( productId ), quantity },
		headers: { Nonce: nonce },
	} );
	if ( ! res.ok() ) {
		throw new Error( `Could not add product ${ productId } to the cart: HTTP ${ res.status() } ${ await res.text() }` );
	}
}

/**
 * Empty the cart via the Store API.
 *
 * @param {import('@playwright/test').Page} page
 */
async function emptyCart( page ) {
	const { nonce, cart } = await getCart( page );
	for ( const item of ( cart.items || [] ) ) {
		await page.request.post( `${ BASE_URL }/wp-json/wc/store/v1/cart/remove-item`, {
			data: { key: item.key },
			headers: { Nonce: nonce },
		} );
	}
}

module.exports = {
	BASE_URL,
	TEST_PRODUCT_ID,
	CHECKOUT_BLOCKS_SLUG,
	addToCart,
	emptyCart,
};

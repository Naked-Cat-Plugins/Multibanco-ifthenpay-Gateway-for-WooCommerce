/**
 * WebMCP tools for browser agents acting for the shopper (agentic shopping), on the order received, view order and
 * pay for order pages of an order paid with ifthenpay.
 *
 * - ifthenpay_get_payment_instructions: the payment instructions the page already shows (Multibanco, MB WAY, Payshop).
 * - ifthenpay_get_payment_status: whether the order was paid, asked to the shop each time.
 *
 * Both are read only. No tool starts, repeats or completes a payment. Does nothing in browsers without WebMCP.
 * The plumbing is kept the same as DPD Pickup's assets/webmcp.js.
 *
 * Data: window.ifthenpayWebmcp, printed by WC_IfthenPay_WebMCP::enqueue().
 */
( function () {
	'use strict';

	var data = window.ifthenpayWebmcp;
	if ( ! data || ! document.modelContext || typeof document.modelContext.registerTool !== 'function' ) {
		return;
	}
	var context = document.modelContext;

	/**
	 * A tool result, as MCP tools answer: the data as JSON text.
	 *
	 * @param {Object} payload The data.
	 * @return {Object} The result.
	 */
	function result( payload ) {
		return {
			content: [
				{
					type: 'text',
					text: JSON.stringify( payload ),
				},
			],
		};
	}

	/**
	 * The payment status, from the shop.
	 *
	 * @param {AbortSignal} signal Cancels the request when the agent cancels the call.
	 * @return {Promise<Object>} The status, or an error.
	 */
	function fetchStatus( signal ) {
		var body = new URLSearchParams();
		body.append( 'action', data.status_check.action );
		body.append( 'order_id', data.status_check.order_id );
		body.append( 'order_key', data.status_check.order_key );
		return fetch( data.status_check.url, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
			signal: signal,
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( json && json.success && json.data ) {
					data.status = json.data;
					return json.data;
				}
				return { error: 'status_unavailable', message: 'The shop could not check the payment now. Try again later.' };
			} );
	}

	var tools = [];
	if ( data.instructions ) {
		tools.push( {
			name: 'ifthenpay_get_payment_instructions',
			description: data.texts.instructions,
			inputSchema: {
				type: 'object',
				properties: {},
			},
			annotations: {
				readOnlyHint: true,
			},
			execute: function () {
				return Promise.resolve(
					result( {
						order_number: data.status.order_number,
						method: data.status.method,
						method_title: data.status.method_title,
						state: data.status.state,
						instructions: data.instructions,
						pay_url: data.status.pay_url,
					} )
				);
			},
		} );
	}
	tools.push( {
		name: 'ifthenpay_get_payment_status',
		description: data.texts.status,
		inputSchema: {
			type: 'object',
			properties: {},
		},
		annotations: {
			readOnlyHint: true,
		},
		execute: function ( input, options ) {
			return fetchStatus( options && options.signal ? options.signal : undefined ).then( result );
		},
	} );

	var controller = new AbortController();
	var ready = Promise.all(
		tools.map( function ( tool ) {
			try {
				// A promise since Chrome 151: a rejection is not caught by try/catch
				return Promise.resolve( context.registerTool( tool, { signal: controller.signal } ) ).catch( function () {} );
			} catch ( e ) {
				return Promise.resolve();
			}
		} )
	);
	// The agent waits for our tools instead of reading an empty list (Chrome 160)
	if ( typeof context.waitForToolsUntil === 'function' ) {
		try {
			context.waitForToolsUntil( ready );
		} catch ( e ) {}
	}

	window.ifthenpayWebMCP = {
		tools: tools.map( function ( tool ) {
			return tool.name;
		} ),
		unregister: function () {
			controller.abort();
		},
	};
}() );

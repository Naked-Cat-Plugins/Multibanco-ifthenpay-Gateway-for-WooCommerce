<?php
/**
 * MB WAY: several requests for the same order, payments of an earlier request, and payments for orders no longer pending.
 */

/**
 * An order knows every MB WAY request it had and which one paid it. A repeated notification of the paying request stays
 * silent, a second payment shows on the order once, and refunds go to the request that paid.
 */
class MbwayDuplicatePaymentTest extends NakedCat_Tests_TestCase {

	/**
	 * Debug emails captured instead of sent.
	 *
	 * @var array[]
	 */
	private $emails = array();

	/**
	 * Refund requests sent to ifthenpay.
	 *
	 * @var array[]
	 */
	private $refund_requests = array();

	/**
	 * Gateway settings to restore after each test.
	 *
	 * @var array
	 */
	private $restore = array();

	/**
	 * Set up: capture emails and refund requests, and "cancelled" is not a pending status (the PRO add-on can add it).
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->emails          = array();
		$this->refund_requests = array();
		$this->add_test_filter(
			'pre_wp_mail',
			function ( $result, $atts ) {
				$this->emails[] = $atts;
				return true;
			},
			10,
			2
		);
		$this->add_test_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( 'die' );
				};
			}
		);
		$this->add_test_filter(
			'mbway_ifthen_valid_callback_pending_status',
			function ( $statuses ) {
				return array_values( array_diff( $statuses, array( 'cancelled' ) ) );
			},
			PHP_INT_MAX
		);
		$this->add_test_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( WC_IfthenPay_Webdados()->refunds_url === $url ) {
					$this->refund_requests[] = json_decode( $args['body'], true );
					return array(
						'headers'  => array(),
						'body'     => wp_json_encode(
							array(
								'Code'    => '1',
								'Message' => 'OK',
							)
						),
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies'  => array(),
					);
				}
				$this->fail( 'Unexpected request: ' . $url );
			},
			10,
			3
		);
	}

	/**
	 * Tear down: the gateway's settings, the request and the query back as they were.
	 */
	protected function tearDown(): void {
		foreach ( $this->restore as $item ) {
			$item[0]->debug       = $item[1];
			$item[0]->debug_email = $item[2];
			$item[0]->secret_key  = $item[3];
			$item[0]->do_refunds  = $item[4];
		}
		$this->restore = array();
		$_GET          = array();
		unset( $GLOBALS['wp']->query_vars['order-pay'] );
		set_query_var( 'order-pay', '' );
		parent::tearDown();
	}

	/**
	 * The MB WAY gateway, with the debug email on, a known anti-phishing key and refunds on.
	 *
	 * @return WC_MBWAY_IfThen_Webdados
	 */
	private function gateway() {
		$gateway              = WC()->payment_gateways()->payment_gateways()[ WC_IfthenPay_Webdados()->mbway_id ];
		$this->restore[]      = array( $gateway, $gateway->debug, $gateway->debug_email, $gateway->secret_key, $gateway->do_refunds );
		$gateway->debug       = true;
		$gateway->debug_email = 'debug@example.com';
		$gateway->secret_key  = 'KEY';
		$gateway->do_refunds  = true;
		return $gateway;
	}

	/**
	 * An MB WAY order with one request per ID.
	 *
	 * @param string[] $requests Request ID => phone, oldest first.
	 * @param string   $status   Order status.
	 * @return WC_Order
	 */
	private function order( $requests, $status = 'on-hold' ) {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->mbway_id );
		$order->save();
		foreach ( $requests as $id_pedido => $phone ) {
			WC_IfthenPay_Webdados()->set_order_mbway_details(
				$order->get_id(),
				array(
					'mbwaykey'  => 'MBKEY',
					'id_pedido' => $id_pedido,
					'phone'     => $phone,
					'val'       => 10.0,
				)
			);
		}
		// The status after the details, as at checkout, so the emails it sends have them
		$order = wc_get_order( $order->get_id() );
		$order->set_status( $status );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Runs the callback with this request.
	 *
	 * @param WC_Order $order     The order (its ID is the reference).
	 * @param string   $id_pedido The MB WAY request ID.
	 * @param string   $estado    PAGO or DEVOLVIDO.
	 * @param string   $valor     Amount.
	 * @return string What the callback answered.
	 */
	private function notify( $order, $id_pedido, $estado = 'PAGO', $valor = '10.00' ) {
		$_GET = array(
			'chave'      => 'KEY',
			'referencia' => (string) $order->get_id(),
			'idpedido'   => $id_pedido,
			'valor'      => $valor,
			'estado'     => $estado,
		);
		ob_start();
		try {
			$this->gateway()->callback();
		} catch ( Exception $e ) {
			$this->assertSame( 'die', $e->getMessage() );
		}
		return (string) ob_get_clean();
	}

	/**
	 * The debug emails (not WooCommerce's own order emails).
	 *
	 * @return array[]
	 */
	private function debug_emails() {
		return array_values(
			array_filter(
				$this->emails,
				function ( $email ) {
					return 'debug@example.com' === $email['to'];
				}
			)
		);
	}

	/**
	 * Notes that ask for a refund.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function refund_notes( $order ) {
		return array_values(
			array_filter(
				wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ),
				function ( $note ) {
					return false !== strpos( $note, 'refunded' );
				}
			)
		);
	}

	/**
	 * Every request is kept, the single keys keep the last one, and the request that paid is known.
	 */
	public function test_history_and_paying_request() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '351#934567890',
			)
		);

		$history = array_values( wp_list_pluck( $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido_history', false ), 'value' ) );
		$this->assertSame(
			array(
				array(
					'id_pedido' => 'P1',
					'phone'     => '912345678',
				),
				array(
					'id_pedido' => 'P2',
					'phone'     => '351#934567890',
				),
			),
			$history
		);
		$details = WC_IfthenPay_Webdados()->get_mbway_order_details( $order->get_id() );
		$this->assertSame( 'P2', $details['id_pedido'] );
		$this->assertSame( '', $details['paid_id_pedido'] );
	}

	/**
	 * The lookup by an earlier request matches the whole ID only, with the quotes not encoded.
	 */
	public function test_history_lookup() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			)
		);
		$this->order( array( 'P10' => '912345678' ) );

		$query = WC_IfthenPay_Webdados()->multibanco_woocommerce_order_data_store_cpt_get_orders_query( array(), array( '_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido_history' => 'P1' ), null );
		$this->assertSame(
			array(
				'key'     => '_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido_history',
				'value'   => '"P1"',
				'compare' => 'LIKE',
			),
			$query['meta_query'][0]
		);

		$found = WC_IfthenPay_Webdados()->wc_get_orders(
			array(
				'limit' => -1,
				'_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido_history' => 'P1',
			),
			WC_IfthenPay_Webdados()->mbway_id
		);
		$this->assertSame( array( $order->get_id() ), array_map( fn( $o ) => $o->get_id(), $found ) );
	}

	/**
	 * The lookup by an earlier request also works with orders stored as posts (the WooCommerce data store for posts,
	 * with HPOS off, or with HPOS on and the posts kept in sync).
	 */
	public function test_history_lookup_with_posts_storage() {
		if ( WC_IfthenPay_Webdados()->hpos_enabled && 'yes' !== get_option( 'woocommerce_custom_orders_table_data_sync_enabled' ) ) {
			$this->markTestSkipped( 'Orders are not stored as posts on this install.' );
		}
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			)
		);
		$this->order( array( 'P10' => '912345678' ) );

		$found = ( new WC_Order_Data_Store_CPT() )->query(
			array(
				'type'   => 'shop_order',
				'status' => array_keys( wc_get_order_statuses() ),
				'limit'  => -1,
				'return' => 'ids',
				'_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido_history' => 'P1',
			)
		);
		$this->assertSame( array( $order->get_id() ), array_map( 'intval', $found ) );
	}

	/**
	 * A repeated notification of the request that paid the order answers OK, with no note and no email.
	 */
	public function test_repeated_callback_for_the_paying_request_is_silent() {
		$order = $this->order( array( 'P1' => '912345678' ) );

		$this->assertStringContainsString( 'OK - MB WAY payment received', $this->notify( $order, 'P1' ) );
		$this->assertSame( 'P1', wc_get_order( $order->get_id() )->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_paid_id_pedido' ) );

		$this->assertSame( 'OK - MB WAY payment already received', $this->notify( $order, 'P1' ) );
		$this->assertSame( array(), $this->debug_emails() );
		$this->assertSame( array(), $this->refund_notes( $order ) );
	}

	/**
	 * The first request is paid after a second one was created: the order is paid and knows it was the first.
	 */
	public function test_first_request_paid_after_a_second_was_created() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			)
		);

		$this->assertStringContainsString( 'OK - MB WAY payment received', $this->notify( $order, 'P1' ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'P1', $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_paid_id_pedido' ) );
		$this->assertSame( 'P2', $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_id_pedido' ) );
		$this->assertSame( 'P1', WC_IfthenPay_Webdados()->get_mbway_order_details( $order->get_id() )['paid_id_pedido'] );
		$this->assertSame( array(), $this->debug_emails() );
	}

	/**
	 * Both requests paid: one note and one email about the second payment, even when it is notified again.
	 */
	public function test_double_payment_is_reported_once() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '351#934567890',
			)
		);
		$this->notify( $order, 'P1' );

		$this->assertSame( 'OK - Payment received for an order that is not pending payment', $this->notify( $order, 'P2' ) );
		$this->assertSame( 'OK - Payment received for an order that is not pending payment', $this->notify( $order, 'P2' ) );

		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'already paid (request ID P2, phone number +351 934 567 890)', $notes[0] );
		$this->assertStringContainsString( 'charged twice', $notes[0] );
		$this->assertCount( 1, $this->debug_emails() );
		$this->assertStringContainsString( 'Order ' . $order->get_id(), $this->debug_emails()[0]['message'] );

		// The order is left as it was
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'P1', $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_paid_id_pedido' ) );
	}

	/**
	 * The customer switched to Credit card and paid, then approved the MB WAY request too: reported as a double
	 * payment, even though it is the order's last (and only) MB WAY request (issue #12).
	 */
	public function test_mbway_payment_on_an_order_paid_by_card() {
		$order = $this->order( array( 'P1' => '912345678' ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->creditcard_id );
		$order->set_status( 'processing' );
		$order->save();

		$this->assertSame( 'OK - Payment received for an order that is not pending payment', $this->notify( $order, 'P1' ) );
		$this->notify( $order, 'P1' );

		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'already paid (request ID P1, phone number 912 345 678)', $notes[0] );
		$this->assertStringContainsString( 'charged twice', $notes[0] );
		$this->assertCount( 1, $this->debug_emails() );

		// Still the card order it was
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( WC_IfthenPay_Webdados()->creditcard_id, $order->get_payment_method() );
		$this->assertTrue( $order->has_status( 'processing' ) );
	}

	/**
	 * A payment for a cancelled order adds a note and sends an email, and the order stays cancelled.
	 */
	public function test_cancelled_order() {
		$order = $this->order( array( 'P1' => '912345678' ), 'cancelled' );

		$this->notify( $order, 'P1' );
		$this->notify( $order, 'P1' );

		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'not pending payment (status: Cancelled, request ID P1, phone number 912 345 678)', $notes[0] );
		$this->assertCount( 1, $this->debug_emails() );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( 'cancelled' ) );
	}

	/**
	 * A failed order is still waiting for payment, so a payment of any of its requests pays it.
	 */
	public function test_failed_order_is_paid() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			),
			'failed'
		);

		$this->notify( $order, 'P1' );

		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertSame( array(), $this->refund_notes( $order ) );
	}

	/**
	 * Orders created before the history was stored only have the last request: paid by it, and repeated silently.
	 */
	public function test_order_created_before_the_history() {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->mbway_id );
		$order->set_status( 'on-hold' );
		foreach ( array(
			'mbwaykey'  => 'MBKEY',
			'id_pedido' => 'OLD1',
			'phone'     => '912345678',
			'val'       => '10',
			'time'      => date_i18n( 'Y-m-d H:i:s' ),
		) as $key => $value ) {
			$order->update_meta_data( '_' . WC_IfthenPay_Webdados()->mbway_id . '_' . $key, $value );
		}
		$order->save();

		$this->assertStringContainsString( 'OK - MB WAY payment received', $this->notify( $order, 'OLD1' ) );
		$this->assertSame( 'OK - MB WAY payment already received', $this->notify( $order, 'OLD1' ) );

		// Paid before the update, with no paying request stored: compared with the last request
		$order = wc_get_order( $order->get_id() );
		$order->delete_meta_data( '_' . WC_IfthenPay_Webdados()->mbway_id . '_paid_id_pedido' );
		$order->save();
		$this->assertSame( 'same', $this->gateway()->handle_payment_not_pending( 'OLD1', '10.00' )['result'] );
		$this->assertSame( array(), $this->debug_emails() );
	}

	/**
	 * The refund notification of an earlier request finds the order.
	 */
	public function test_refund_callback_of_an_earlier_request() {
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			)
		);
		$this->notify( $order, 'P1' );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 4,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );

		$this->assertStringContainsString( 'OK - MB WAY refund received', $this->notify( $order, 'P1', 'DEVOLVIDO', '4.00' ) );
		$this->assertNotSame( '', wc_get_order( $refund->get_id() )->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_callback_received' ) );
	}

	/**
	 * Refunds are requested for the request that paid the order, or the last one when it is not known.
	 */
	public function test_mbway_refund_uses_the_paying_request() {
		$this->set_property( WC_IfthenPay_Webdados(), 'mbway_settings', array_merge( (array) WC_IfthenPay_Webdados()->mbway_settings, array( 'do_refunds_backoffice_key' => 'BOKEY' ) ) );
		$order = $this->order(
			array(
				'P1' => '912345678',
				'P2' => '912345678',
			)
		);
		$this->notify( $order, 'P1' );

		$this->assertTrue( WC_IfthenPay_Webdados()->process_refund( $order->get_id(), 4, '', WC_IfthenPay_Webdados()->mbway_id ) );
		$this->assertSame( 'P1', $this->refund_requests[0]['requestId'] );

		$old = $this->order( array( 'P3' => '912345678' ), 'processing' );
		$this->assertTrue( WC_IfthenPay_Webdados()->process_refund( $old->get_id(), 4, '', WC_IfthenPay_Webdados()->mbway_id ) );
		$this->assertSame( 'P3', $this->refund_requests[1]['requestId'] );
	}

	/**
	 * Card refunds are requested for the attempt that paid the order, or the last one when it is not known.
	 */
	public function test_creditcard_refund_uses_the_paying_attempt() {
		$this->set_property( WC_IfthenPay_Webdados(), 'creditcard_settings', array_merge( (array) WC_IfthenPay_Webdados()->creditcard_settings, array( 'do_refunds_backoffice_key' => 'BOKEY' ) ) );
		$gateway = WC()->payment_gateways()->payment_gateways()[ WC_IfthenPay_Webdados()->creditcard_id ];
		$order   = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->creditcard_id );
		$order->set_status( 'pending' );
		$order->save();
		foreach ( array( 'R1', 'R2' ) as $request_id ) {
			WC_IfthenPay_Webdados()->set_order_creditcard_details(
				$order->get_id(),
				array(
					'creditcardkey' => 'KEY',
					'request_id'    => $request_id,
					'id'            => $order->get_id(),
					'val'           => '10.00',
					'payment_url'   => 'https://example.com/pay',
					'wd_secret'     => 'secret-' . $request_id,
				)
			);
		}
		$this->assertSame( '', WC_IfthenPay_Webdados()->get_creditcard_order_details( $order->get_id() )['paid_request_id'] );
		$this->assertTrue( WC_IfthenPay_Webdados()->process_refund( $order->get_id(), 4, '', WC_IfthenPay_Webdados()->creditcard_id ) );
		$this->assertSame( 'R2', $this->refund_requests[0]['requestId'] );

		$gateway->payment_complete( wc_get_order( $order->get_id() ), '', 'Paid.', 'R1' );
		$this->assertSame( 'R1', WC_IfthenPay_Webdados()->get_creditcard_order_details( $order->get_id() )['paid_request_id'] );
		$this->assertTrue( WC_IfthenPay_Webdados()->process_refund( $order->get_id(), 4, '', WC_IfthenPay_Webdados()->creditcard_id ) );
		$this->assertSame( 'R1', $this->refund_requests[1]['requestId'] );
	}

	/**
	 * The MB WAY fields on the pay for order page, for this order.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function pay_page_fields( $order ) {
		$GLOBALS['wp']->query_vars['order-pay'] = (string) $order->get_id();
		set_query_var( 'order-pay', (string) $order->get_id() );
		ob_start();
		$this->gateway()->payment_fields();
		return (string) ob_get_clean();
	}

	/**
	 * While the last request can still be approved, the pay for order page says when and to which number it was sent,
	 * and the phone field is still there.
	 */
	public function test_pay_page_notice_while_the_request_is_valid() {
		$order = $this->order( array( 'P1' => '912345191' ) );
		$time  = $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_time' );
		$exp   = $order->get_meta( '_' . WC_IfthenPay_Webdados()->mbway_id . '_exp' );

		$html = $this->pay_page_fields( $order );
		$this->assertStringContainsString( 'mbway_ifthen_for_woocommerce_valid_request', $html );
		$this->assertStringContainsString( 'sent at ' . substr( $time, 11, 5 ) . ' to 91x xxx 191', $html );
		$this->assertStringContainsString( 'until ' . substr( $exp, 11, 5 ), $html );
		$this->assertStringNotContainsString( '912345191', $html );
		$this->assertStringContainsString( 'name="mbway_ifthen_for_woocommerce_phone"', $html );
	}

	/**
	 * No notice once the request expired, nor outside the pay for order page.
	 */
	public function test_no_pay_page_notice_after_the_request_expired() {
		$order = $this->order( array( 'P1' => '912345191' ) );
		$order->update_meta_data( '_' . WC_IfthenPay_Webdados()->mbway_id . '_time', date_i18n( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 10 * MINUTE_IN_SECONDS ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$order->update_meta_data( '_' . WC_IfthenPay_Webdados()->mbway_id . '_exp', date_i18n( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 6 * MINUTE_IN_SECONDS ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$order->save();

		$this->assertStringNotContainsString( '_valid_request', $this->pay_page_fields( $order ) );

		$valid = $this->order( array( 'P2' => '912345191' ) );
		ob_start();
		$this->gateway()->payment_fields();
		$this->assertStringNotContainsString( '_valid_request', (string) ob_get_clean() );
		$this->assertNotEmpty( $valid->get_id() );
	}

	/**
	 * Phone numbers for display, whole for the order note and masked for the customer.
	 */
	public function test_format_phone() {
		$this->assertSame( '912 345 191', WC_MBWAY_IfThen_Webdados::format_phone( '912345191' ) );
		$this->assertSame( '91x xxx 191', WC_MBWAY_IfThen_Webdados::format_phone( '912345191', true ) );
		$this->assertSame( '+351 91x xxx 191', WC_MBWAY_IfThen_Webdados::format_phone( '351#912345191', true ) );
		$this->assertSame( '+34 61x xxx 789', WC_MBWAY_IfThen_Webdados::format_phone( '34#612345789', true ) );
	}
}

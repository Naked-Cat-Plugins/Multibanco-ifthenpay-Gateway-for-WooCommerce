<?php
/**
 * Callbacks: the debug emails about callbacks that could not be processed.
 */

/**
 * When the callback is about a known order, the debug email names it, so the store does not have to search the logs for it.
 */
class CallbackDebugEmailTest extends NakedCat_Tests_TestCase {

	/**
	 * Debug emails captured instead of sent.
	 *
	 * @var array[]
	 */
	private $emails = array();

	/**
	 * Gateway settings to restore after each test.
	 *
	 * @var array
	 */
	private $restore = array();

	/**
	 * Set up: capture emails and stop at wp_die(), before the request ends.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->emails = array();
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
	}

	/**
	 * Tear down: the gateways' settings and the request back as they were.
	 */
	protected function tearDown(): void {
		foreach ( $this->restore as $item ) {
			$item[0]->debug       = $item[1];
			$item[0]->debug_email = $item[2];
			$item[0]->secret_key  = $item[3];
		}
		$this->restore = array();
		$_GET          = array();
		parent::tearDown();
	}

	/**
	 * A gateway with the debug email turned on and a known anti-phishing key.
	 *
	 * @param string $id Gateway ID.
	 * @return WC_Payment_Gateway
	 */
	private function gateway( $id ) {
		$gateway              = WC()->payment_gateways()->payment_gateways()[ $id ];
		$this->restore[]      = array( $gateway, $gateway->debug, $gateway->debug_email, $gateway->secret_key );
		$gateway->debug       = true;
		$gateway->debug_email = 'debug@example.com';
		$gateway->secret_key  = 'KEY';
		return $gateway;
	}

	/**
	 * Runs a callback with this request.
	 *
	 * @param WC_Payment_Gateway $gateway The gateway.
	 * @param array              $get     The request arguments.
	 */
	private function run_callback( $gateway, $get ) {
		$_GET = $get;
		ob_start();
		try {
			$gateway->callback();
		} catch ( Exception $e ) {
			$this->assertSame( 'die', $e->getMessage() );
		}
		ob_end_clean();
	}

	/**
	 * Subjects of the debug emails (not WooCommerce's own order emails).
	 *
	 * @return string[]
	 */
	private function debug_subjects() {
		return wp_list_pluck( $this->debug_emails(), 'subject' );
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
	 * A card order with one payment attempt.
	 *
	 * @param string $status Order status.
	 * @return WC_Order
	 */
	private function creditcard_order( $status = 'pending' ) {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->creditcard_id );
		$order->set_status( $status );
		$order->save();
		WC_IfthenPay_Webdados()->set_order_creditcard_details(
			$order->get_id(),
			array(
				'creditcardkey' => 'CCKEY',
				'request_id'    => 'R1',
				'id'            => $order->get_id(),
				'val'           => '10.00',
				'payment_url'   => 'https://example.com/pay',
				'wd_secret'     => 'secret-R1',
			)
		);
		return wc_get_order( $order->get_id() );
	}

	/**
	 * An MB WAY payment of a request the order does not know, for an order that is already paid, names the order in the
	 * body of the single email, and the order note stays as it was.
	 */
	public function test_mbway_payment_for_a_paid_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->mbway_id );
		$order   = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->mbway_id );
		$order->set_status( 'processing' );
		$order->save();
		WC_IfthenPay_Webdados()->set_order_mbway_details(
			$order->get_id(),
			array(
				'mbwaykey'  => 'MBKEY',
				'id_pedido' => 'P1',
				'phone'     => '912345678',
				'val'       => '10.00',
			)
		);

		$this->run_callback(
			$gateway,
			array(
				'chave'      => 'KEY',
				'referencia' => (string) $order->get_id(),
				'idpedido'   => 'P-UNKNOWN',
				'valor'      => '10.00',
				'estado'     => 'PAGO',
			)
		);

		// One email for the whole callback, with what the search by reference found in its body
		$emails = $this->debug_emails();
		$this->assertCount( 1, $emails );
		$this->assertStringContainsString( 'No orders found awaiting payment', $emails[0]['subject'] );
		$this->assertStringContainsString( 'does not need payment - Order ' . $order->get_id() . ' - Status: processing', $emails[0]['message'] );

		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		foreach ( $notes as $note ) {
			$this->assertStringNotContainsString( ' - Order ', $note );
		}
	}

	/**
	 * An MB WAY payment that matches no order sends one email, saying the search by reference found nothing either.
	 */
	public function test_mbway_payment_without_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->mbway_id );

		$this->run_callback(
			$gateway,
			array(
				'chave'      => 'KEY',
				'referencia' => '999999999',
				'idpedido'   => 'UNKNOWN',
				'valor'      => '10.00',
				'estado'     => 'PAGO',
			)
		);

		$emails = $this->debug_emails();
		$this->assertCount( 1, $emails );
		$this->assertStringContainsString( 'No orders found awaiting payment', $emails[0]['subject'] );
		$this->assertStringContainsString( 'Search by reference: no order 999999999', $emails[0]['message'] );
	}

	/**
	 * A card callback with a status the plugin does not process names the order.
	 */
	public function test_creditcard_unknown_status_names_the_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->creditcard_id );
		$order   = $this->creditcard_order();

		$this->run_callback(
			$gateway,
			array(
				'key'        => 'KEY',
				'id'         => (string) $order->get_id(),
				'amount'     => '10.00',
				'request_id' => 'R1',
				'status'     => 'ANULADO',
			)
		);

		$subjects = $this->debug_subjects();
		$this->assertCount( 1, $subjects );
		$this->assertStringContainsString( 'Argument errors - Estado - Order ' . $order->get_id(), $subjects[0] );
	}

	/**
	 * A card callback with a wrong anti-phishing key does not look for orders.
	 */
	public function test_creditcard_wrong_key_does_not_name_the_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->creditcard_id );
		$order   = $this->creditcard_order();

		$this->run_callback(
			$gateway,
			array(
				'key'        => 'WRONG',
				'id'         => (string) $order->get_id(),
				'amount'     => '10.00',
				'request_id' => 'R1',
				'status'     => 'ANULADO',
			)
		);

		$subjects = $this->debug_subjects();
		$this->assertCount( 1, $subjects );
		$this->assertStringNotContainsString( 'Order ' . $order->get_id(), $subjects[0] );
	}

	/**
	 * Several orders are listed, and no orders add nothing.
	 */
	public function test_orders_text() {
		$first  = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$second = $this->make_order( 0, array( $this->make_product( 10 ) ) );

		$this->assertSame( ' - Orders ' . $first->get_id() . ', ' . $second->get_id(), WC_IfthenPay_Webdados()->callback_helper_orders_text( array( $first, $second ) ) );
		$this->assertSame( ' - Order ' . $first->get_id(), WC_IfthenPay_Webdados()->callback_helper_orders_text( array( $first ) ) );
		$this->assertSame( '', WC_IfthenPay_Webdados()->callback_helper_orders_text( array() ) );
		$this->assertSame( '', WC_IfthenPay_Webdados()->callback_helper_find_orders_text( WC_IfthenPay_Webdados()->creditcard_id, array( '_' . WC_IfthenPay_Webdados()->creditcard_id . '_request_id' => '' ) ) );
	}
}

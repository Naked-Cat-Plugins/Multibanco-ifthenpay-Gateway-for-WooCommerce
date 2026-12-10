<?php
/**
 * Multibanco: several references for the same order, the same reference paid twice, and payments for orders no longer pending.
 */

/**
 * An order knows every Multibanco reference it had and which payment paid it. A repeated notification of the paying
 * payment stays silent, any other payment shows on the order once, and an expired reference is replaced on the pay page.
 */
class MultibancoDuplicatePaymentTest extends NakedCat_Tests_TestCase {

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
	 * Set up: capture emails, wp_die throws, and "cancelled" is not a pending status (the PRO add-on can add it).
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
		$this->add_test_filter(
			'multibanco_ifthen_valid_callback_pending_status',
			function ( $statuses ) {
				return array_values( array_diff( $statuses, array( 'cancelled' ) ) );
			},
			PHP_INT_MAX
		);
	}

	/**
	 * Tear down: the gateway's settings and the request back as they were.
	 */
	protected function tearDown(): void {
		foreach ( $this->restore as $item ) {
			$item[0]->debug       = $item[1];
			$item[0]->debug_email = $item[2];
			$item[0]->secret_key  = $item[3];
		}
		$this->restore                       = array();
		$_GET                                = array();
		WC_IfthenPay_Webdados()->is_pay_form = false;
		parent::tearDown();
	}

	/**
	 * The Multibanco gateway, with the debug email on and a known anti-phishing key.
	 *
	 * @return WC_Multibanco_IfThen_Webdados
	 */
	private function gateway() {
		$gateway              = WC()->payment_gateways()->payment_gateways()[ WC_IfthenPay_Webdados()->multibanco_id ];
		$this->restore[]      = array( $gateway, $gateway->debug, $gateway->debug_email, $gateway->secret_key );
		$gateway->debug       = true;
		$gateway->debug_email = 'debug@example.com';
		$gateway->secret_key  = 'KEY';
		return $gateway;
	}

	/**
	 * A Multibanco order with these references, oldest first.
	 *
	 * @param string[] $refs   References, all of entity 11111 and 10 euros.
	 * @param string   $status Order status.
	 * @param string   $exp    Expiration of the references.
	 * @return WC_Order
	 */
	private function order( $refs, $status = 'on-hold', $exp = '' ) {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->multibanco_id );
		$order->save();
		foreach ( $refs as $ref ) {
			$details = array(
				'ent' => '11111',
				'ref' => $ref,
				'val' => 10.0,
			);
			if ( '' !== $exp ) {
				$details['exp'] = $exp;
			}
			WC_IfthenPay_Webdados()->set_order_multibanco_details( $order->get_id(), $details );
		}
		$order = wc_get_order( $order->get_id() );
		$order->set_status( $status );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Runs the callback with this payment.
	 *
	 * @param string $ref         The reference.
	 * @param string $datahorapag The payment date and time.
	 * @param string $valor       Amount.
	 * @return string What the callback answered.
	 */
	private function notify( $ref, $datahorapag = '09-12-2026 16:54:00', $valor = '10.00' ) {
		$_GET = array(
			'chave'       => 'KEY',
			'entidade'    => '11111',
			'referencia'  => $ref,
			'valor'       => $valor,
			'datahorapag' => $datahorapag,
			'terminal'    => 'T1',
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
	 * Notes about a payment for an order that was not pending.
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
	 * Every reference is kept once, and the single keys keep the last one.
	 */
	public function test_history() {
		$order = $this->order( array( '100000011', '100000022', '100000022' ) );

		$history = array_values( wp_list_pluck( $order->get_meta( '_' . WC_IfthenPay_Webdados()->multibanco_id . '_ref_history', false ), 'value' ) );
		$this->assertSame( array( '100000011', '100000022' ), wp_list_pluck( $history, 'ref' ) );
		$this->assertSame( '11111', $history[0]['ent'] );
		$this->assertSame( '100000022', WC_IfthenPay_Webdados()->get_multibanco_order_details( $order->get_id() )['ref'] );

		$query = WC_IfthenPay_Webdados()->multibanco_woocommerce_order_data_store_cpt_get_orders_query( array(), array( '_' . WC_IfthenPay_Webdados()->multibanco_id . '_ref_history' => '100000011' ), null );
		$this->assertSame( '"100000011"', $query['meta_query'][0]['value'] );
		$this->assertSame( 'LIKE', $query['meta_query'][0]['compare'] );
	}

	/**
	 * A payment of an earlier reference pays an order still pending, and the paying payment is stored.
	 */
	public function test_earlier_reference_pays_pending_order() {
		$order = $this->order( array( '100000033', '100000044' ) );

		$this->assertStringContainsString( 'OK - Multibanco payment received', $this->notify( '100000033' ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$paid = $order->get_meta( '_' . WC_IfthenPay_Webdados()->multibanco_id . '_paid_payment' );
		$this->assertSame( '100000033', $paid['ref'] );
		$this->assertSame( '09-12-2026 16:54:00', $paid['datahorapag'] );
	}

	/**
	 * A repeated notification of the payment that paid the order stays silent.
	 */
	public function test_same_payment_notified_again() {
		$order = $this->order( array( '100000055' ) );
		$this->notify( '100000055' );
		$this->emails = array();

		$this->assertStringContainsString( 'already received', $this->notify( '100000055' ) );
		$this->assertSame( array(), $this->refund_notes( wc_get_order( $order->get_id() ) ) );
		$this->assertSame( array(), $this->debug_emails() );
	}

	/**
	 * The same reference paid again later gets one note and one email, even if notified twice.
	 */
	public function test_same_reference_paid_twice() {
		$order = $this->order( array( '100000066' ) );
		$this->notify( '100000066' );
		$this->emails = array();

		$this->assertStringContainsString( 'not pending payment', $this->notify( '100000066', '09-12-2026 19:42:00' ) );
		$this->notify( '100000066', '09-12-2026 19:42:00' );
		$notes = $this->refund_notes( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'The customer paid twice', $notes[0] );
		$this->assertStringContainsString( '09-12-2026 19:42:00', $notes[0] );
		$this->assertCount( 1, $this->debug_emails() );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * An earlier reference paid after the order was paid by the new one.
	 */
	public function test_earlier_reference_paid_after_new_one() {
		$order = $this->order( array( '100000077', '100000088' ) );
		$this->notify( '100000088' );

		$this->notify( '100000077', '10-12-2026 10:00:00' );
		$notes = $this->refund_notes( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'The customer paid twice', $notes[0] );
		$this->assertStringContainsString( '100000077', $notes[0] );
	}

	/**
	 * An order paid before the paying payment was stored cannot be compared, so the note asks to check.
	 */
	public function test_order_paid_before_this_version() {
		$order = $this->order( array( '100000099' ), 'processing' );

		$this->notify( '100000099' );
		$notes = $this->refund_notes( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Check the payments of this reference', $notes[0] );
	}

	/**
	 * A payment for a cancelled order: a note, and the order is not changed.
	 */
	public function test_cancelled_order() {
		$order = $this->order( array( '100000101' ), 'cancelled' );

		$this->notify( '100000101' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cancelled', $order->get_status() );
		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'not pending payment', $notes[0] );
	}

	/**
	 * A reference no order ever had is still an error.
	 */
	public function test_unknown_reference() {
		$this->order( array( '100000112' ) );

		$this->assertStringContainsString( 'No orders found', $this->notify( '100000999' ) );
	}

	/**
	 * On the pay for order page, an expired reference is replaced and a valid one is kept.
	 */
	public function test_pay_page_expired_reference() {
		WC_IfthenPay_Webdados()->is_pay_form = true;

		$expired = $this->order( array( '100000123' ), 'on-hold', '2026-01-01 23:59:59' );
		$this->gateway()->process_payment( $expired->get_id() );
		$this->assertNotSame( '100000123', (string) wc_get_order( $expired->get_id() )->get_meta( '_' . WC_IfthenPay_Webdados()->multibanco_id . '_ref' ) );

		$valid = $this->order( array( '100000134' ), 'on-hold', '2099-01-01 23:59:59' );
		$this->gateway()->process_payment( $valid->get_id() );
		$this->assertSame( '100000134', (string) wc_get_order( $valid->get_id() )->get_meta( '_' . WC_IfthenPay_Webdados()->multibanco_id . '_ref' ) );
	}
}

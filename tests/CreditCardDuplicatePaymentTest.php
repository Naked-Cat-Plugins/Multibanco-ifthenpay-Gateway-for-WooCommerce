<?php
/**
 * Credit card: payments for orders that are no longer pending, and late approvals of earlier attempts.
 */

/**
 * A duplicate or late card payment always shows on the order, once, and the normal pair of notifications stays silent.
 */
class CreditCardDuplicatePaymentTest extends NakedCat_Tests_TestCase {

	/**
	 * Set up: debug emails never sent.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->add_test_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * The card gateway.
	 *
	 * @return WC_CreditCard_IfThen_Webdados
	 */
	private function gateway() {
		return WC()->payment_gateways()->payment_gateways()[ WC_IfthenPay_Webdados()->creditcard_id ];
	}

	/**
	 * An order with one card payment attempt per request ID.
	 *
	 * @param string[] $request_ids Payment attempts, oldest first.
	 * @param string   $method      Payment method of the order.
	 * @return WC_Order
	 */
	private function order( $request_ids, $method = null ) {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->creditcard_id );
		$order->set_status( 'pending' );
		$order->save();
		foreach ( $request_ids as $request_id ) {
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
		$order = wc_get_order( $order->get_id() );
		if ( $method ) {
			$order->set_payment_method( $method );
			$order->save();
		}
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Order notes added by the plugin.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function notes( $order ) {
		return wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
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
				$this->notes( $order ),
				function ( $note ) {
					return false !== strpos( $note, 'refund' );
				}
			)
		);
	}

	/**
	 * The second notification of the payment that paid the order stays silent.
	 */
	public function test_same_payment_is_silent() {
		$order = $this->order( array( 'R1' ) );
		$this->gateway()->payment_complete( $order, '', 'Paid.', 'R1' );

		$this->assertSame( 'same', $this->gateway()->handle_payment_not_pending( 'R1', '10.00' )['result'] );
		$this->assertSame( array(), $this->refund_notes( $order ) );
	}

	/**
	 * Orders paid before the paying attempt was stored are compared with their last attempt.
	 */
	public function test_order_paid_before_this_version() {
		$order = $this->order( array( 'R1' ) );
		$order->set_status( 'processing' );
		$order->save();

		$this->assertSame( 'same', $this->gateway()->handle_payment_not_pending( 'R1', '10.00' )['result'] );
	}

	/**
	 * A late approval of an earlier attempt on a paid order is flagged once, even when notified twice.
	 */
	public function test_earlier_attempt_on_a_paid_order() {
		$order = $this->order( array( 'R1', 'R2' ) );
		$this->gateway()->payment_complete( $order, '', 'Paid.', 'R2' );

		$this->assertSame( 'flagged', $this->gateway()->handle_payment_not_pending( 'R1', '10.00' )['result'] );
		$this->assertSame( 'flagged', $this->gateway()->handle_payment_not_pending( 'R1', 10.0 )['result'] );

		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'already paid (request ID R1)', $notes[0] );
	}

	/**
	 * A card payment for an order paid with another method is flagged.
	 */
	public function test_order_paid_with_another_method() {
		$order = $this->order( array( 'R1' ), WC_IfthenPay_Webdados()->mbway_id );
		$order->set_status( 'processing' );
		$order->save();

		$this->assertSame( 'flagged', $this->gateway()->handle_payment_not_pending( 'R1', '10.00' )['result'] );
		$this->assertCount( 1, $this->refund_notes( $order ) );
	}

	/**
	 * A card payment for a cancelled order is flagged, and the order is left as it is.
	 */
	public function test_cancelled_order() {
		$order = $this->order( array( 'R1' ) );
		$order->set_status( 'cancelled' );
		$order->save();

		$this->assertSame( 'flagged', $this->gateway()->handle_payment_not_pending( 'R1', '10.00' )['result'] );
		$notes = $this->refund_notes( $order );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'not pending payment', $notes[0] );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( 'cancelled' ) );
	}

	/**
	 * A payment for no known order is left to the usual error.
	 */
	public function test_unknown_payment() {
		$this->assertSame( 'none', $this->gateway()->handle_payment_not_pending( 'NOPE', '10.00' )['result'] );
	}

	/**
	 * A return URL with a wrong hash changes nothing.
	 */
	public function test_return_url_needs_a_valid_hash() {
		$order = $this->order( array( 'R1' ) );
		$order->set_status( 'cancelled' );
		$order->save();

		$this->assertSame( 'hash', $this->gateway()->handle_payment_not_pending( 'R1', '10.00', $order->get_id(), 'wrong' )['result'] );
		$this->assertSame( array(), $this->refund_notes( $order ) );

		$sk = hash_hmac( 'sha256', $order->get_id() . '10.00' . 'R1', 'KEY' );
		$this->assertSame( 'flagged', $this->gateway()->handle_payment_not_pending( 'R1', '10.00', $order->get_id(), $sk )['result'] );
	}

	/**
	 * A late approval of an earlier attempt on a pending order still finds the order, so it is paid.
	 */
	public function test_earlier_attempt_on_a_pending_order() {
		$order = $this->order( array( 'R1', 'R2' ) );

		$found = $this->call_private( $this->gateway(), 'callback_helper_get_pending_order', 'R1', (string) $order->get_id(), 10.0 );
		$this->assertTrue( $found['success'] );
		$this->assertSame( $order->get_id(), $found['order']->get_id() );
	}
}

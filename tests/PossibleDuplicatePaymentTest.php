<?php
/**
 * Possible duplicate payments across two orders of the same customer.
 */

/**
 * Two orders of the same customer with the same total, paid minutes apart, each get one note naming the other.
 */
class PossibleDuplicatePaymentTest extends NakedCat_Tests_TestCase {

	/**
	 * Set up: debug emails never sent.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->add_test_filter( 'pre_wp_mail', '__return_true' );
		// Each test its own customer, so orders of other tests never match
		$this->email = uniqid( 'guest-' ) . '@example.com';
	}

	/**
	 * The customer of this test.
	 *
	 * @var string
	 */
	private $email = '';

	/**
	 * An unpaid order of a guest.
	 *
	 * @param string $method Payment method.
	 * @param float  $price  Product price.
	 * @param string $email  Billing email.
	 * @return WC_Order
	 */
	private function order( $method, $price = 10, $email = null ) {
		$order = $this->make_order( 0, array( $this->make_product( $price ) ) );
		$order->set_billing_email( null === $email ? $this->email : $email );
		$order->set_payment_method( $method );
		$order->set_status( 'pending' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Notes about a possible duplicate.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function duplicate_notes( $order ) {
		return array_values(
			array_filter(
				wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ),
				function ( $note ) {
					return 0 === strpos( $note, 'Possible duplicate payment' );
				}
			)
		);
	}

	/**
	 * The Gataria case: a card order, then a new MB WAY order for the same cart, both paid.
	 */
	public function test_same_customer_same_total() {
		$first  = $this->order( WC_IfthenPay_Webdados()->creditcard_id );
		$second = $this->order( WC_IfthenPay_Webdados()->mbway_id );
		$first->payment_complete();
		$second->payment_complete();

		$this->assertCount( 1, $this->duplicate_notes( $first ) );
		$this->assertCount( 1, $this->duplicate_notes( $second ) );
		$this->assertStringContainsString( '#' . $first->get_order_number(), $this->duplicate_notes( $second )[0] );
		$this->assertStringContainsString( '#' . $second->get_order_number(), $this->duplicate_notes( $first )[0] );
	}

	/**
	 * A different total, another customer, or a payment method that is not ours: nothing.
	 *
	 * @return array
	 */
	public static function not_duplicates() {
		return array(
			'different total'  => array( 20, null, 'creditcard' ),
			'another customer' => array( 10, 'other@example.com', 'creditcard' ),
			'not our method'   => array( 10, null, 'bacs' ),
		);
	}

	/**
	 * Nothing is flagged when the orders do not match.
	 *
	 * @param float  $price  Second order price.
	 * @param string $email  Second order email.
	 * @param string $method Second order method: creditcard for ours.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'not_duplicates' )]
	public function test_not_a_duplicate( $price, $email, $method ) {
		$first  = $this->order( WC_IfthenPay_Webdados()->mbway_id );
		$second = $this->order( 'creditcard' === $method ? WC_IfthenPay_Webdados()->creditcard_id : $method, $price, $email );
		$first->payment_complete();
		$second->payment_complete();

		$this->assertSame( array(), $this->duplicate_notes( $first ) );
		$this->assertSame( array(), $this->duplicate_notes( $second ) );
	}

	/**
	 * An order paid longer ago than the window is not a duplicate.
	 */
	public function test_outside_the_window() {
		$first = $this->order( WC_IfthenPay_Webdados()->mbway_id );
		$first->payment_complete();
		$first->set_date_paid( time() - 20 * MINUTE_IN_SECONDS );
		$first->save();
		$second = $this->order( WC_IfthenPay_Webdados()->creditcard_id );
		$second->payment_complete();

		$this->assertSame( array(), $this->duplicate_notes( $second ) );
	}

	/**
	 * The check runs once per pair, even if the action fires again.
	 */
	public function test_one_note_per_pair() {
		$first  = $this->order( WC_IfthenPay_Webdados()->mbway_id );
		$second = $this->order( WC_IfthenPay_Webdados()->creditcard_id );
		$first->payment_complete();
		$second->payment_complete();
		WC_IfthenPay_Webdados()->flag_possible_duplicate_payment( $second->get_id() );

		$this->assertCount( 1, $this->duplicate_notes( $second ) );
		$this->assertCount( 1, $this->duplicate_notes( $first ) );
	}
}

<?php
/**
 * WebMCP: the payment status and instructions browser agents read.
 */

/**
 * The state an agent gets for each order situation.
 */
class WebmcpTest extends NakedCat_Tests_TestCase {

	/**
	 * The WebMCP tools.
	 *
	 * @return WC_IfthenPay_WebMCP
	 */
	private function webmcp() {
		return WC_IfthenPay_Webdados()->webmcp;
	}

	/**
	 * A Multibanco order on hold, with a reference.
	 *
	 * @param string $exp Expiry, in the site's time zone.
	 * @return WC_Order
	 */
	private function multibanco_order( $exp ) {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->multibanco_id );
		$order->set_status( 'on-hold' );
		$order->save();
		WC_IfthenPay_Webdados()->set_order_multibanco_details(
			$order->get_id(),
			array(
				'ent' => '12345',
				'ref' => '123456789',
				'val' => '10.00',
				'exp' => $exp,
			)
		);
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Awaiting payment, with the pay for order page.
	 */
	public function test_awaiting_payment() {
		$status = $this->webmcp()->payment_status( $this->multibanco_order( date_i18n( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
		$this->assertSame( 'awaiting_payment', $status['state'] );
		$this->assertSame( 'multibanco', $status['method'] );
		$this->assertArrayHasKey( 'pay_url', $status );
	}

	/**
	 * An expired reference, with the pay for order page to get a new one.
	 */
	public function test_expired_reference() {
		$status = $this->webmcp()->payment_status( $this->multibanco_order( date_i18n( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );
		$this->assertSame( 'expired', $status['state'] );
		$this->assertArrayHasKey( 'pay_url', $status );
	}

	/**
	 * Paid wins over an expired reference, and there is nothing left to pay.
	 */
	public function test_paid() {
		$order = $this->multibanco_order( date_i18n( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$order->payment_complete();
		$status = $this->webmcp()->payment_status( wc_get_order( $order->get_id() ) );
		$this->assertSame( 'paid', $status['state'] );
		$this->assertArrayNotHasKey( 'pay_url', $status );
	}

	/**
	 * A cancelled order is cancelled, whatever its reference.
	 */
	public function test_cancelled() {
		$order = $this->multibanco_order( date_i18n( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$order->set_status( 'cancelled' );
		$order->save();
		$this->assertSame( 'cancelled', $this->webmcp()->payment_status( $order )['state'] );
	}

	/**
	 * Dates are sent as ISO 8601, in the site's time zone.
	 */
	public function test_iso_date() {
		$this->assertSame( ( new DateTime( '2026-12-30 23:59:00', wp_timezone() ) )->format( 'c' ), WC_IfthenPay_WebMCP::iso_date( '2026-12-30 23:59:00' ) );
		$this->assertNull( WC_IfthenPay_WebMCP::iso_date( '' ) );
	}
}

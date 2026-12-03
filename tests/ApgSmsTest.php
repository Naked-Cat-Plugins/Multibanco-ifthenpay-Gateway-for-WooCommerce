<?php
/**
 * WC - APG SMS Notifications: only our placeholders are replaced, the rest of the message is left as it is.
 */

/**
 * The SMS keeps its line breaks.
 */
class ApgSmsTest extends NakedCat_Tests_TestCase {

	/**
	 * A message without our placeholders is not touched, whatever the payment method.
	 */
	public function test_message_without_placeholder_is_untouched() {
		$order   = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$message = "Order received.\n\nThank you!  See you soon.";
		$this->assertSame( $message, WC_IfthenPay_Webdados()->multibanco_apg_sms_message( $message, $order->get_id() ) );
		$this->assertSame( $message, WC_IfthenPay_Webdados()->payshop_apg_sms_message( $message, $order->get_id() ) );
	}

	/**
	 * With a placeholder, only the placeholder is replaced, and the line breaks stay.
	 */
	public function test_placeholder_replaced_and_line_breaks_kept() {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->assertSame( "Order received.\nPay with:", WC_IfthenPay_Webdados()->multibanco_apg_sms_message( "Order received.\nPay with: %multibanco_ifthen%", $order->get_id() ) );
		$this->assertSame( "Order received.\nPay with:", WC_IfthenPay_Webdados()->payshop_apg_sms_message( "Order received.\nPay with: %payshop_ifthen%", $order->get_id() ) );
	}
}

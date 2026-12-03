<?php
/**
 * ifthenpay Gateway: the payment request, with complete and incomplete answers from ifthenpay.
 */

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A payment link is only stored and used when ifthenpay sends both the link and the PinCode.
 */
class GatewayInitPaymentTest extends NakedCat_Tests_TestCase {

	/**
	 * Answers from ifthenpay and whether they give a payment link.
	 *
	 * @return array
	 */
	public static function answers() {
		return array(
			'complete'         => array( '{"PinCode":"123","RedirectUrl":"https://example.com/pay"}', 'https://example.com/pay' ),
			'no RedirectUrl'   => array( '{"PinCode":"123"}', false ),
			'empty RedirectUrl' => array( '{"PinCode":"123","RedirectUrl":""}', false ),
			'no PinCode'       => array( '{"RedirectUrl":"https://example.com/pay"}', false ),
		);
	}

	/**
	 * The payment request returns the link only for a complete answer, and stores nothing otherwise.
	 *
	 * @param string       $body     Answer body.
	 * @param string|false $expected Payment link, or false.
	 */
	#[DataProvider( 'answers' )]
	public function test_answer( $body, $expected ) {
		$this->add_test_filter( 'pre_wp_mail', '__return_true' );
		$this->add_test_filter(
			'pre_http_request',
			function () use ( $body ) {
				return array(
					'headers'  => array(),
					'body'     => $body,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			}
		);
		$id    = WC_IfthenPay_Webdados()->gateway_ifthen_id;
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( $id );
		$order->save();
		$gateway = WC()->payment_gateways()->payment_gateways()[ $id ];

		$this->assertSame( $expected, $this->call_private( $gateway, 'api_init_payment', $order->get_id() ) );
		$stored = wc_get_order( $order->get_id() )->get_meta( '_' . $id . '_payment_url' );
		$this->assertSame( false === $expected ? '' : $expected, $stored );
	}
}

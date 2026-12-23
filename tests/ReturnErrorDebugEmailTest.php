<?php
/**
 * Credit card and ifthenpay Gateway: the debug email sent when the customer returns from the gateway with an error.
 */

/**
 * The debug email names the order, so the store does not have to search the logs for it.
 */
class ReturnErrorDebugEmailTest extends NakedCat_Tests_TestCase {

	/**
	 * Debug emails captured instead of sent.
	 *
	 * @var array[]
	 */
	private $emails = array();

	/**
	 * Gateway debug settings to restore after each test.
	 *
	 * @var array
	 */
	private $restore = array();

	/**
	 * Set up: capture emails and stop at the redirect, before the handler exits.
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
			'wp_redirect',
			function () {
				throw new Exception( 'redirect' );
			}
		);
	}

	/**
	 * Tear down: the gateways' debug settings and the request back as they were.
	 */
	protected function tearDown(): void {
		foreach ( $this->restore as $item ) {
			$item[0]->debug       = $item[1];
			$item[0]->debug_email = $item[2];
		}
		$this->restore = array();
		$_GET          = array();
		parent::tearDown();
	}

	/**
	 * A gateway with the debug email turned on.
	 *
	 * @param string $id Gateway ID.
	 * @return WC_Payment_Gateway
	 */
	private function gateway( $id ) {
		$gateway              = WC()->payment_gateways()->payment_gateways()[ $id ];
		$this->restore[]      = array( $gateway, $gateway->debug, $gateway->debug_email );
		$gateway->debug       = true;
		$gateway->debug_email = 'debug@example.com';
		return $gateway;
	}

	/**
	 * Runs the return handler with this request, up to its redirect.
	 *
	 * @param WC_Payment_Gateway $gateway The gateway.
	 * @param array              $get     The request arguments.
	 */
	private function return_from_gateway( $gateway, $get ) {
		$_GET = $get;
		try {
			$gateway->return_payment_gateway();
		} catch ( Exception $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
	}

	/**
	 * Debug emails sent to the debug address (not WooCommerce's own order emails).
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
	 * A pending card order with one payment attempt.
	 *
	 * @return WC_Order
	 */
	private function creditcard_order() {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( WC_IfthenPay_Webdados()->creditcard_id );
		$order->set_status( 'pending' );
		$order->save();
		WC_IfthenPay_Webdados()->set_order_creditcard_details(
			$order->get_id(),
			array(
				'creditcardkey' => 'KEY',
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
	 * A card error return names the order in the subject and the body, and the customer message does not change.
	 */
	public function test_creditcard_error_names_the_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->creditcard_id );
		$order   = $this->creditcard_order();

		$this->return_from_gateway(
			$gateway,
			array(
				'status'    => 'error',
				'id'        => (string) $order->get_id(),
				'amount'    => '10.00',
				'requestId' => 'R1',
				'sk'        => hash_hmac( 'sha256', $order->get_id() . '10.00' . 'R1', 'KEY' ),
			)
		);

		$emails = $this->debug_emails();
		$this->assertCount( 1, $emails );
		$this->assertStringEndsWith( ' - Order ' . $order->get_id(), $emails[0]['subject'] );
		$this->assertStringNotContainsString( ' - - ', $emails[0]['subject'] );
		$this->assertStringContainsString( 'Order: ' . $order->get_id(), $emails[0]['message'] );
		$this->assertStringContainsString( 'Request ID: R1', $emails[0]['message'] );
		$this->assertStringContainsString( 'Amount: 10.00', $emails[0]['message'] );
		$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Card error and cancel returns without ifthenpay's hash for the order leave it pending.
	 */
	public function test_creditcard_error_and_cancel_need_the_hash() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->creditcard_id );
		$this->add_test_filter( 'creditcard_ifthen_cancel_order_on_back', '__return_true' );

		foreach ( array( 'error', 'cancel' ) as $status ) {
			foreach ( array( null, 'wrong', hash_hmac( 'sha256', 'x10.00R1', 'KEY' ) ) as $sk ) {
				$order = $this->creditcard_order();
				$get   = array(
					'status'    => $status,
					'id'        => (string) $order->get_id(),
					'amount'    => '10.00',
					'requestId' => 'R1',
				);
				if ( null !== $sk ) {
					$get['sk'] = $sk;
				}
				$this->return_from_gateway( $gateway, $get );
				$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status(), $status . ', sk: ' . var_export( $sk, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			}

			// With the hash, the return still sets the order as failed
			$order       = $this->creditcard_order();
			$get         = array(
				'status'    => $status,
				'id'        => (string) $order->get_id(),
				'amount'    => '10.00',
				'requestId' => 'R1',
			);
			$get['sk']   = hash_hmac( 'sha256', $order->get_id() . '10.00' . 'R1', 'KEY' );
			$this->return_from_gateway( $gateway, $get );
			$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_status(), $status . ' with a valid hash' );
		}
	}

	/**
	 * A card error return for an unknown payment says the order was not found.
	 */
	public function test_creditcard_error_without_order() {
		$gateway = $this->gateway( WC_IfthenPay_Webdados()->creditcard_id );
		$order   = $this->creditcard_order();

		$this->return_from_gateway(
			$gateway,
			array(
				'status'    => 'error',
				'id'        => (string) $order->get_id(),
				'amount'    => '10.00',
				'requestId' => 'UNKNOWN',
			)
		);

		$emails = $this->debug_emails();
		$this->assertCount( 1, $emails );
		$this->assertStringContainsString( 'Order: not found', $emails[0]['message'] );
		$this->assertStringContainsString( 'Request ID: UNKNOWN', $emails[0]['message'] );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * An ifthenpay Gateway error return names the order, and the message for the blocks checkout does not change.
	 */
	public function test_gateway_error_names_the_order() {
		$gateway_id = WC_IfthenPay_Webdados()->gateway_ifthen_id;
		$gateway    = $this->gateway( $gateway_id );
		$order      = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$order->set_payment_method( $gateway_id );
		$order->set_status( 'pending' );
		$order->save();
		WC_IfthenPay_Webdados()->set_order_gatewayifthenpay_details(
			$order->get_id(),
			array(
				'gatewaykey'  => 'KEY',
				'pincode'     => 'PIN',
				'id'          => $order->get_id(),
				'val'         => '10.00',
				'payment_url' => 'https://example.com/pay',
				'wd_secret'   => 'secret',
			)
		);

		$this->return_from_gateway(
			$gateway,
			array(
				'status'    => 'error',
				'id'        => (string) $order->get_id(),
				'amount'    => '10.00',
				'wd_secret' => 'secret',
			)
		);

		$emails = $this->debug_emails();
		$this->assertCount( 1, $emails );
		$this->assertStringEndsWith( ' - Order ' . $order->get_id(), $emails[0]['subject'] );
		$this->assertStringContainsString( 'Order: ' . $order->get_id(), $emails[0]['message'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertSame( 'Payment failed on the gateway. Please try again.', $order->get_meta( '_' . $gateway_id . '_checkouterror' ) );
	}
}

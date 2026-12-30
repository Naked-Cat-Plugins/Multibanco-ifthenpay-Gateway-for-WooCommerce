<?php
/**
 * Refund error alerts go to the debug email, and what is not needed to find a problem is redacted in the log and in the emails.
 */

/**
 * Every value used here is made up.
 */
class LogRedactionTest extends NakedCat_Tests_TestCase {

	/**
	 * Emails captured instead of sent.
	 *
	 * @var array[]
	 */
	private $emails = array();

	/**
	 * Messages written to the WooCommerce log.
	 *
	 * @var string[]
	 */
	private $logged = array();

	/**
	 * What the next request to ifthenpay answers.
	 *
	 * @var array|WP_Error
	 */
	private $answer;

	/**
	 * Set up: capture emails, log messages and requests.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->emails = array();
		$this->logged = array();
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
			'woocommerce_logger_log_message',
			function ( $message ) {
				$this->logged[] = $message;
				return $message;
			}
		);
		$this->add_test_filter(
			'pre_http_request',
			function () {
				return $this->answer;
			}
		);
		$this->add_test_filter( 'ifthen_debug_log_extra', '__return_true' );
	}

	/**
	 * A response from ifthenpay.
	 *
	 * @param int    $code HTTP code.
	 * @param string $body Body.
	 * @return array
	 */
	private function response( $code, $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Refund settings for one method.
	 *
	 * @param string $property Settings property of the main class.
	 * @param string $email    Debug email address.
	 */
	private function refund_settings( $property, $email ) {
		$this->set_property(
			WC_IfthenPay_Webdados(),
			$property,
			array_merge(
				(array) WC_IfthenPay_Webdados()->$property,
				array(
					'do_refunds_backoffice_key' => 'TEST-BO-KEY',
					'backoffice_key'            => 'TEST-BO-KEY',
					'debug_email'               => $email,
				)
			)
		);
	}

	/**
	 * The methods that refund, and their settings.
	 *
	 * @return array[]
	 */
	private function refund_methods() {
		return array(
			WC_IfthenPay_Webdados()->mbway_id          => 'mbway_settings',
			WC_IfthenPay_Webdados()->creditcard_id     => 'creditcard_settings',
			WC_IfthenPay_Webdados()->gateway_ifthen_id => 'gateway_ifthen_settings',
		);
	}

	/**
	 * The four ways a refund request can fail.
	 *
	 * @return array
	 */
	private function failures() {
		return array(
			'connection'    => new WP_Error( 'http_request_failed', 'Timed out' ),
			'refused'       => $this->response( 200, '{"Code":"0","Message":"Refused"}' ),
			'not JSON'      => $this->response( 200, 'oops' ),
			'response code' => $this->response( 500, '' ),
		);
	}

	/**
	 * An order with the payment details each method needs for a refund.
	 *
	 * @return WC_Order
	 */
	private function paid_order() {
		$order = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$id    = $order->get_id();
		WC_IfthenPay_Webdados()->set_order_mbway_details(
			$id,
			array(
				'mbwaykey'  => 'KEY',
				'id_pedido' => 'P1',
				'phone'     => '900000000',
				'val'       => '10.00',
			)
		);
		$details = array(
			'id'          => $id,
			'val'         => '10.00',
			'payment_url' => 'https://example.com/pay',
			'wd_secret'   => 'secret',
		);
		WC_IfthenPay_Webdados()->set_order_creditcard_details(
			$id,
			$details + array(
				'creditcardkey' => 'KEY',
				'request_id'    => 'R1',
			)
		);
		WC_IfthenPay_Webdados()->set_order_gatewayifthenpay_details(
			$id,
			$details + array(
				'gatewaykey' => 'KEY',
				'pincode'    => 'PIN',
			)
		);
		return wc_get_order( $id );
	}

	/**
	 * Each failure of each method emails the method's debug address. Only the ends of the key show, and only when ifthenpay was reached.
	 */
	public function test_refund_errors_are_emailed_and_redacted() {
		$order = $this->paid_order();
		foreach ( $this->refund_methods() as $method_id => $property ) {
			$this->refund_settings( $property, 'refunds@example.com' );
			foreach ( $this->failures() as $name => $answer ) {
				$this->answer = $answer;
				$this->emails = array();
				$this->logged = array();
				$this->assertInstanceOf( WP_Error::class, WC_IfthenPay_Webdados()->process_refund( $order->get_id(), 4, '', $method_id ) );
				$this->assertSame( array( 'refunds@example.com' ), array_column( $this->emails, 'to' ), "$method_id, $name" );
				if ( 'connection' === $name ) {
					$this->assertStringContainsString( '[REDACTED]', $this->emails[0]['message'], "$method_id, $name" );
					$this->assertStringNotContainsString( 'TEST-BO-KEY', $this->emails[0]['message'], "$method_id, $name" );
				} else {
					$this->assertStringContainsString( 'TEST[...]-KEY', $this->emails[0]['message'], "$method_id, $name" );
					$this->assertStringNotContainsString( 'TEST-BO-KEY', $this->emails[0]['message'], "$method_id, $name" );
				}
			}
		}
	}

	/**
	 * Without a debug address no email is attempted.
	 */
	public function test_refund_error_without_debug_email() {
		$order = $this->paid_order();
		foreach ( $this->refund_methods() as $method_id => $property ) {
			$this->refund_settings( $property, '' );
			foreach ( $this->failures() as $answer ) {
				$this->answer = $answer;
				$this->assertInstanceOf( WP_Error::class, WC_IfthenPay_Webdados()->process_refund( $order->get_id(), 4, '', $method_id ) );
			}
		}
		$this->assertSame( array(), $this->emails );
	}

	/**
	 * Return secrets always go and the backoffice key is never whole. Other keys and phone numbers only go on connection errors.
	 */
	public function test_redact_log_data() {
		$data     = array(
			'body' => wp_json_encode(
				array(
					'mbWayKey'     => 'TEST-KEY',
					'mobileNumber' => '900000000',
					'orderId'      => '12',
				)
			),
			'url'  => 'https://example.com/?status=success&wd_secret=TEST-SECRET&amount=1.00',
		);
		$answered = WC_IfthenPay_Webdados()->redact_log_data( $data );
		$this->assertStringNotContainsString( 'TEST-SECRET', $answered['url'] );
		$this->assertSame( $data['body'], $answered['body'] );

		$unreachable = WC_IfthenPay_Webdados()->redact_log_data( $data, '', true );
		$this->assertStringNotContainsString( 'TEST-', wp_json_encode( $unreachable ) );
		$this->assertStringNotContainsString( '900000000', $unreachable['body'] );
		$this->assertSame( '12', json_decode( $unreachable['body'], true )['orderId'] );

		$this->assertSame( array( 'backofficekey' => '1111[...]4444' ), WC_IfthenPay_Webdados()->redact_log_data( array( 'backofficekey' => '1111-2222-3333-4444' ) ) );
		$this->assertSame( '?backofficekey=1111[...]4444', WC_IfthenPay_Webdados()->redact_log_data( '?backofficekey=1111-2222-3333-4444' ) );
		$this->assertSame( array( 'backofficekey' => '[REDACTED]' ), WC_IfthenPay_Webdados()->redact_log_data( array( 'backofficekey' => 'SHORT' ) ) );
	}

	/**
	 * The anti-phishing key is replaced by a note saying if it was the correct one.
	 */
	public function test_antiphishing_key_note() {
		foreach ( array(
			'TEST-KEY'                   => '[CORRECT_ANTIPHISHING_KEY]',
			'[CORRECT_ANTIPHISHING_KEY]' => '[CORRECT_ANTIPHISHING_KEY]',
			'TEST-KEY-old'               => '[WRONG_ANTIPHISHING_KEY]',
		) as $value => $note ) {
			$this->assertSame( '/?chave=' . $note . '&valor=1.00', WC_IfthenPay_Webdados()->redact_log_data( '/?chave=' . $value . '&valor=1.00', 'TEST-KEY' ) );
			$this->assertSame( array( 'key' => $note ), WC_IfthenPay_Webdados()->redact_log_data( array( 'key' => $value ), 'TEST-KEY' ) );
		}
	}

	/**
	 * The payment requests of every method are redacted too, including a key that is part of the URL.
	 */
	public function test_payment_requests_are_redacted() {
		$order    = $this->make_order( 0, array( $this->make_product( 10 ) ) );
		$id       = $order->get_id();
		$gateways = WC()->payment_gateways()->payment_gateways();
		$this->set_property(
			WC_IfthenPay_Webdados(),
			'mbway_settings',
			array_merge(
				(array) WC_IfthenPay_Webdados()->mbway_settings,
				array(
					'mbwaykey'    => 'TEST-KEY',
					'debug'       => 'yes',
					'debug_email' => 'debug@example.com',
				)
			)
		);
		$requests = array(
			'mbway' => function () use ( $id ) {
				WC_IfthenPay_Webdados()->mbway_webservice_set_pedido( $id, '900000000' );
			},
		);
		foreach ( array(
			'payshop'    => array( WC_IfthenPay_Webdados()->payshop_id, 'payshopkey', 'webservice_set_pedido' ),
			'creditcard' => array( WC_IfthenPay_Webdados()->creditcard_id, 'creditcardkey', 'api_init_payment' ),
			'gateway'    => array( WC_IfthenPay_Webdados()->gateway_ifthen_id, 'gatewaykey', 'api_init_payment' ),
		) as $name => $data ) {
			$gateway = $gateways[ $data[0] ];
			$this->set_property( $gateway, $data[1], 'TEST-KEY' );
			$this->set_property( $gateway, 'debug_email', 'debug@example.com' );
			$requests[ $name ] = function () use ( $gateway, $data, $id ) {
				$this->call_private( $gateway, $data[2], $id );
			};
		}
		// A connection error that quotes the URL, key included
		$this->answer = new WP_Error( 'http_request_failed', 'Timed out for https://example.com/init/TEST-KEY' );
		foreach ( $requests as $name => $request ) {
			$this->emails = array();
			$this->logged = array();
			$request();
			$this->assertNotEmpty( $this->emails, $name );
			// The error email, as the request is logged before it is known that ifthenpay cannot be reached
			$written = implode( "\n", array_column( $this->emails, 'message' ) );
			$this->assertStringContainsString( '[REDACTED]', $written, $name );
			$this->assertStringNotContainsString( '900000000', $written, $name );
			// MB WAY and Payshop do not send the key in the URL, so only their request arguments have it
			if ( 'mbway' === $name || 'payshop' === $name ) {
				$written = preg_replace( '#Timed out for [^"\s]+?TEST-KEY#', '', str_replace( '\/', '/', $written ) );
			}
			$this->assertStringNotContainsString( 'TEST-KEY', $written, $name );
		}

		// When ifthenpay answers, its message may not say what was wrong, so the values stay
		$this->answer = $this->response( 500, '' );
		foreach ( array( 'mbway', 'payshop' ) as $name ) {
			$this->emails = array();
			$requests[ $name ]();
			$this->assertStringContainsString( 'TEST-KEY', implode( "\n", array_column( $this->emails, 'message' ) ), $name );
		}
	}

	/**
	 * A callback with a wrong anti-phishing key says so, without the value.
	 */
	public function test_callback_arguments_are_redacted() {
		$this->add_test_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( 'die' );
				};
			}
		);
		foreach ( array(
			WC_IfthenPay_Webdados()->multibanco_id     => 'chave',
			WC_IfthenPay_Webdados()->mbway_id          => 'chave',
			WC_IfthenPay_Webdados()->payshop_id        => 'chave',
			WC_IfthenPay_Webdados()->creditcard_id     => 'key',
			WC_IfthenPay_Webdados()->gateway_ifthen_id => 'key',
		) as $gateway_id => $name ) {
			$gateway = WC()->payment_gateways()->payment_gateways()[ $gateway_id ];
			$this->set_property( $gateway, 'debug', true );
			$this->set_property( $gateway, 'debug_email', 'debug@example.com' );
			$this->set_property( $gateway, 'secret_key', 'TEST-SECRET' );
			$this->emails = array();
			$this->logged = array();
			$_GET         = array( $name => 'TEST-WRONG' );
			ob_start();
			try {
				$gateway->callback();
			} catch ( Exception $e ) {
				$this->assertSame( 'die', $e->getMessage() );
			}
			ob_end_clean();
			$_GET = array();
			$this->assertNotEmpty( $this->emails, $gateway_id );
			$written = implode( "\n", $this->logged ) . implode( "\n", array_column( $this->emails, 'message' ) );
			$this->assertStringContainsString( '[WRONG_ANTIPHISHING_KEY]', $written, $gateway_id );
			$this->assertStringNotContainsString( 'TEST-WRONG', $written, $gateway_id );
		}
	}
}

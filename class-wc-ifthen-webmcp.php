<?php
/**
 * WebMCP tools for browser agents acting for the shopper (agentic shopping)
 *
 * On the order received, view order and pay for order pages of an order paid with one of our methods, a browser
 * agent (WebMCP: document.modelContext) gets two read only tools: one that reads the payment instructions the page
 * already shows, and one that checks whether the order was paid. No tool starts, repeats or completes a payment.
 *
 * @package multibanco-ifthen-software-gateway-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * WebMCP tools
 */
class WC_IfthenPay_WebMCP {

	/**
	 * The script handle
	 *
	 * @var string
	 */
	const HANDLE = 'ifthenpay-webmcp';

	/**
	 * The AJAX action of the payment status tool
	 *
	 * @var string
	 */
	const AJAX_ACTION = 'ifthenpay_webmcp_order_status';

	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_order_status' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_order_status' ) );
	}

	/**
	 * Our payment methods, by gateway ID
	 *
	 * @return array Gateway ID => short method name.
	 */
	private function methods() {
		$main = WC_IfthenPay_Webdados();
		return apply_filters(
			'ifthen_webmcp_methods',
			array(
				$main->multibanco_id     => 'multibanco',
				$main->mbway_id          => 'mbway',
				$main->payshop_id        => 'payshop',
				$main->creditcard_id     => 'creditcard',
				$main->gateway_ifthen_id => 'gateway',
			)
		);
	}

	/**
	 * Whether the tools are on
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private function enabled( $order ) {
		return (bool) apply_filters( 'ifthen_webmcp_enabled', true, $order );
	}

	/**
	 * The order of the current page, if the visitor can see it and it was paid with one of our methods
	 *
	 * The same access as WooCommerce's own pages: the order key in the URL, or the logged in customer who owns the order.
	 *
	 * @return WC_Order|false
	 */
	private function current_order() {
		if ( is_order_received_page() ) {
			$order_id = absint( get_query_var( 'order-received' ) );
		} elseif ( is_checkout_pay_page() ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
		} elseif ( is_wc_endpoint_url( 'view-order' ) ) {
			$order_id = absint( get_query_var( 'view-order' ) );
		} else {
			return false;
		}
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return false;
		}
		if ( ! array_key_exists( $order->get_payment_method(), $this->methods() ) ) {
			return false;
		}
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $key && hash_equals( $order->get_order_key(), $key ) ) {
			return $order;
		}
		// view_order is also true for a logged out visitor on a guest order (both user IDs are 0), so only the logged in owner
		if ( is_user_logged_in() && $order->get_user_id() > 0 && $order->get_user_id() === get_current_user_id() && current_user_can( 'view_order', $order->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce meta capability
			return $order;
		}
		return false;
	}

	/**
	 * A date stored in the site's time zone, as ISO 8601
	 *
	 * @param string $date Date in Y-m-d H:i:s format, in the site's time zone.
	 * @return string|null
	 */
	public static function iso_date( $date ) {
		if ( empty( $date ) ) {
			return null;
		}
		try {
			$datetime = new DateTime( $date, wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}
		return $datetime->format( 'c' );
	}

	/**
	 * Whether a date stored in the site's time zone has passed
	 *
	 * @param string $date Date in Y-m-d H:i:s format.
	 * @return bool
	 */
	private function has_passed( $date ) {
		return ! empty( $date ) && $date < date_i18n( 'Y-m-d H:i:s' );
	}

	/**
	 * The payment instructions of the order, as the page shows them
	 *
	 * @param WC_Order $order The order.
	 * @return array|null Null for methods with no instructions to read (card, ifthenpay Gateway).
	 */
	private function instructions( $order ) {
		$main     = WC_IfthenPay_Webdados();
		$method   = $this->methods()[ $order->get_payment_method() ];
		$order_id = $order->get_id();
		$data     = null;
		switch ( $method ) {
			case 'multibanco':
				$details = $main->get_multibanco_order_details( $order_id );
				if ( $details ) {
					$data = array(
						'entity'     => (string) $details['ent'],
						'reference'  => (string) $details['ref'],
						'amount'     => round( (float) $details['val'], 2 ),
						'currency'   => 'EUR',
						'expires_at' => self::iso_date( $details['exp'] ),
						'expired'    => $this->has_passed( $details['exp'] ),
						'how_to_pay' => __( 'At any Multibanco ATM or in home banking, choose Payment of services and enter the entity, the reference and the amount.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
					);
				}
				break;
			case 'mbway':
				$details = $main->get_mbway_order_details( $order_id );
				if ( $details ) {
					$approve_until = ! empty( $details['exp'] ) ? $details['exp'] : '';
					if ( '' === $approve_until && ! empty( $details['time'] ) ) {
						$approve_until = date_i18n( 'Y-m-d H:i:s', strtotime( $details['time'] ) + intval( $main->mbway_minutes * 60 ) );
					}
					$data = array(
						'amount'          => round( (float) $details['val'], 2 ),
						'currency'        => 'EUR',
						'description'     => (string) apply_filters( 'mbway_ifthen_webservice_desc', get_bloginfo( 'name' ) . ' #' . $order->get_order_number(), $order_id ),
						'request_sent_at' => self::iso_date( $details['time'] ),
						'approve_until'   => self::iso_date( $approve_until ),
						'expired'         => $this->has_passed( $approve_until ),
						'how_to_pay'      => __( 'Open the MB WAY app on the phone and approve the payment request before it expires.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
					);
				}
				break;
			case 'payshop':
				$details = $main->get_payshop_order_details( $order_id );
				if ( $details ) {
					$data = array(
						'reference'  => (string) $details['ref'],
						'amount'     => round( (float) $details['val'], 2 ),
						'currency'   => 'EUR',
						'expires_at' => self::iso_date( $details['exp'] ),
						'expired'    => $this->has_passed( $details['exp'] ),
						'how_to_pay' => __( 'Pay with this reference at any Payshop agent or CTT post office.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
					);
				}
				break;
		}
		return apply_filters( 'ifthen_webmcp_instructions', $data, $order, $method );
	}

	/**
	 * The payment status of the order
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public function payment_status( $order ) {
		$status       = $order->get_status();
		$instructions = $this->instructions( $order );
		if ( $order->is_paid() ) {
			$state = 'paid';
		} elseif ( in_array( $status, array( 'cancelled', 'refunded' ), true ) ) {
			$state = $status;
		} elseif ( is_array( $instructions ) && ! empty( $instructions['expired'] ) ) {
			$state = 'expired';
		} elseif ( 'failed' === $status ) {
			$state = 'failed';
		} else {
			$state = 'awaiting_payment';
		}
		$data = array(
			'order_number' => (string) $order->get_order_number(),
			'method'       => $this->methods()[ $order->get_payment_method() ],
			'method_title' => wp_strip_all_tags( $order->get_payment_method_title() ),
			'state'        => $state,
			'order_status' => wc_get_order_status_name( $status ),
			'total'        => round( (float) $order->get_total(), 2 ),
			'currency'     => $order->get_currency(),
		);
		if ( in_array( $state, array( 'awaiting_payment', 'expired', 'failed' ), true ) && $order->needs_payment() ) {
			// The shopper can pay again, or get new payment details, on the pay for order page
			$data['pay_url'] = $order->get_checkout_payment_url();
		}
		return apply_filters( 'ifthen_webmcp_payment_status', $data, $order );
	}

	/**
	 * Enqueue the tools on the order pages
	 */
	public function enqueue() {
		$order = $this->current_order();
		if ( ! $order || ! $this->enabled( $order ) ) {
			return;
		}
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/webmcp.js', WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ),
			array(),
			WC_IFTHENPAY_WEBDADOS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$data = array(
			'instructions' => $this->instructions( $order ),
			'status'       => $this->payment_status( $order ),
			'status_check' => array(
				'url'       => admin_url( 'admin-ajax.php' ),
				'action'    => self::AJAX_ACTION,
				'order_id'  => $order->get_id(),
				'order_key' => $order->get_order_key(),
			),
			'texts'        => array(
				'instructions' => __( 'Reads the payment instructions of this order, paid with ifthenpay, exactly as the page shows them: the method, the amount, the Multibanco entity and reference or the Payshop reference, until when they can be used, and how to pay. For MB WAY, until when the payment request can be approved on the phone. It takes no input and only covers the order on this page. It never pays: the shopper pays outside this page.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
				'status'       => __( 'Checks whether this order, paid with ifthenpay, was paid. state is "awaiting_payment", "paid", "expired" (the reference or the MB WAY request can no longer be used: the shopper can get new ones at pay_url), "failed", "cancelled" or "refunded". It takes no input and only covers the order on this page. Call it again to see whether a payment arrived, for example after the shopper approves MB WAY on the phone.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
			),
		);
		wp_add_inline_script( self::HANDLE, 'var ifthenpayWebmcp = ' . wp_json_encode( $data ) . ';', 'before' );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * The payment status tool, through AJAX: the order ID and the order key, like the thank you page
	 */
	public function ajax_order_status() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if (
			! $order
			||
			! is_a( $order, 'WC_Order' )
			||
			'' === $order_key
			||
			! hash_equals( $order->get_order_key(), $order_key )
			||
			! array_key_exists( $order->get_payment_method(), $this->methods() )
			||
			! $this->enabled( $order )
		) {
			wp_send_json_error( array( 'error' => 'unknown_order' ), 404 );
		}
		wp_send_json_success( $this->payment_status( $order ) );
	}
}

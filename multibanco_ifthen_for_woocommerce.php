<?php
/**
 * Plugin Name:          Multibanco, MB WAY, Credit card, Apple Pay, Google Pay, Payshop, and PIX (ifthenpay) for WooCommerce
 * Plugin URI:           https://www.webdados.pt/wordpress/plugins/multibanco-ifthen-software-gateway-woocommerce-wordpress/
 * Description:          Secure WooCommerce payments with Multibanco, MB WAY, Credit card, Apple Pay, Google Pay, Payshop, and PIX via ifthenpay’s payment gateway.
 * Version:              12.6.0
 * Author:               Naked Cat Plugins (by Webdados)
 * Author URI:           https://nakedcatplugins.com
 * Text Domain:          multibanco-ifthen-software-gateway-for-woocommerce
 * Requires at least:    6.7
 * Tested up to:         7.2
 * Requires PHP:         8.0
 * WC requires at least: 9.6
 * WC tested up to:      11.4
 * Requires Plugins:     woocommerce
 * License:              GPLv3
 **/

/* WooCommerce CRUD ready */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

define( 'WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION', '9.6' );
define( 'WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE', __FILE__ );

/**
 * Our own order class and the main classes
 *
 * @return void
 */
function mbifthen_init() {
	if ( class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) && version_compare( WC_VERSION, WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION, '>=' ) ) {
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-multibanco-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-mbway-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-creditcard-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-payshop-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-gateway-ifthen-webdados.php';
		require_once dirname( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) . '/class-wc-ifthen-webmcp.php';
		$GLOBALS['WC_IfthenPay_Webdados'] = WC_IfthenPay_Webdados();
		/* Add settings links - This is here because inside the main class we cannot call the correct plugin_basename( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ) */
		add_filter( 'plugin_action_links_' . plugin_basename( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE ), array( WC_IfthenPay_Webdados(), 'add_settings_link' ) );
	} else {
		add_action( 'admin_notices', 'mbifthen_woocommerce_not_active_admin_notices' );
	}
}
add_action( 'plugins_loaded', 'mbifthen_init', 1 );

/**
 * Main class
 *
 * @return WC_IfthenPay_Webdados
 */
function WC_IfthenPay_Webdados() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	if ( ! defined( 'WC_IFTHENPAY_WEBDADOS_VERSION' ) ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php'; // Should not be necessary, but we never know...
		}
		$plugin_data = get_plugin_data( __FILE__, false, false );
		define( 'WC_IFTHENPAY_WEBDADOS_VERSION', $plugin_data['Version'] );
	}
	return WC_IfthenPay_Webdados::instance( WC_IFTHENPAY_WEBDADOS_VERSION );
}

/**
 * Format MB reference - We keep it because someone may be using it externally
 *
 * @param  string $ref Multibanco reference.
 * @return string
 */
function mbifthen_format_ref( $ref ) {
	return class_exists( 'WC_IfthenPay_Webdados' ) ? WC_IfthenPay_Webdados()->format_multibanco_ref( $ref ) : $ref;
}

/**
 * Admin notice if dependecies not met
 *
 * @return void
 */
function mbifthen_woocommerce_not_active_admin_notices() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	if ( ! function_exists( 'get_plugin_data' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php'; // Should not be necessary, but we never know...
	}
	$plugin_data = get_plugin_data( __FILE__, false, false );
	if ( class_exists( 'WooCommerce' ) && defined( 'WC_VERSION' ) ) {
		$message = sprintf(
			/* translators: %1$s: plugin name, %2$s: required WooCommerce version, %3$s: the site's WooCommerce version */
			__( '<strong>%1$s</strong> needs WooCommerce %2$s or above, and this site runs WooCommerce %3$s. Its payment methods are not available at checkout until WooCommerce is updated.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
			esc_html( $plugin_data['Name'] ),
			esc_html( WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION ),
			esc_html( WC_VERSION )
		);
	} else {
		$message = sprintf(
			/* translators: %1$s:plugin name, %2$s: required WooCommerce version */
			__( '<strong>%1$s</strong> is installed and active but <strong>WooCommerce (%2$s or above)</strong> is not.', 'multibanco-ifthen-software-gateway-for-woocommerce' ),
			esc_html( $plugin_data['Name'] ),
			esc_html( WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION )
		);
	}
	?>
	<div class="notice notice-error">
		<p><?php echo wp_kses_post( $message ); ?></p>
	</div>
	<?php
}

/**
 * Plugin activation function.
 *
 * @return void
 */
function mbifthen_activation() {
	// Only when activated alone in wp-admin: never with WP-CLI, the REST API or a bulk activation.
	if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && is_admin() && ! isset( $_REQUEST['checked'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		set_transient( 'mbifthen_activation_redirect_' . get_current_user_id(), true, 30 );
	}
}
register_activation_hook( WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE, 'mbifthen_activation' );

/**
 * Redirect to the payment gateways settings page after single (non-bulk) activation.
 *
 * @return void
 */
add_action(
	'admin_init',
	function () {
		// Do not redirect during AJAX requests or WP-CLI commands.
		if ( wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$transient_key = 'mbifthen_activation_redirect_' . get_current_user_id();
		if ( get_transient( $transient_key ) ) {
			delete_transient( $transient_key );
			// Do not redirect on bulk activation.
			if ( ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
				exit;
			}
		}
	}
);

/* HPOS & Blocks Compatible */
add_action(
	'before_woocommerce_init',
	function () {
		if ( version_compare( WC_VERSION, WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION, '>=' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE, true );
		}
	}
);

/* If you're reading this you must know what you're doing ;-) Greetings from sunny Portugal! */

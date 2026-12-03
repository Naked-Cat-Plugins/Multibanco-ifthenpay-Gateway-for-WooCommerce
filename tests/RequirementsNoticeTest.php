<?php
/**
 * Requirements: the headers, the WooCommerce check, and the notices about them.
 */

/**
 * The notices name what is missing, with the site's own versions.
 */
class RequirementsNoticeTest extends NakedCat_Tests_TestCase {

	/**
	 * Plugin headers.
	 *
	 * @return array
	 */
	private function headers() {
		return get_file_data(
			WC_IFTHENPAY_WEBDADOS_PLUGIN_FILE,
			array(
				'php'         => 'Requires PHP',
				'wordpress'   => 'Requires at least',
				'woocommerce' => 'WC requires at least',
			)
		);
	}

	/**
	 * The WooCommerce check uses the version in the header, and the next requirements are above the current ones.
	 */
	public function test_headers_and_next_requirements() {
		$headers = $this->headers();
		$next    = WC_IfthenPay_Webdados()->next_requirements();
		$this->assertSame( $headers['woocommerce'], WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION );
		$this->assertTrue( version_compare( $next['wordpress'], $headers['wordpress'], '>' ) );
		$this->assertTrue( version_compare( $next['woocommerce'], $headers['woocommerce'], '>' ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $next['date'] );
	}

	/**
	 * The upcoming requirements list only what the site is missing.
	 */
	public function test_upcoming_requirements() {
		$plugin = WC_IfthenPay_Webdados();
		$this->assertSame(
			array(),
			$plugin->upcoming_requirements(
				array(
					'wordpress'   => '7.0',
					'woocommerce' => '11.0',
				)
			)
		);
		$this->assertSame(
			array( 'woocommerce' => array( '10.6', '10.2.1' ) ),
			$plugin->upcoming_requirements(
				array(
					'wordpress'   => '7.0',
					'woocommerce' => '10.2.1',
				)
			)
		);
		$this->assertCount(
			2,
			$plugin->upcoming_requirements(
				array(
					'wordpress'   => '6.8',
					'woocommerce' => '9.8',
				)
			)
		);
		$this->assertSame(
			'',
			$plugin->upcoming_requirements_text(
				array(
					'wordpress'   => '6.9',
					'woocommerce' => '10.6',
				)
			)
		);
	}

	/**
	 * The sentence has the date, what is needed and what the site runs.
	 */
	public function test_upcoming_requirements_text() {
		$this->set_option( 'date_format', 'Y-m-d' );
		$text = WC_IfthenPay_Webdados()->upcoming_requirements_text(
			array(
				'wordpress'   => '6.8.2',
				'woocommerce' => '9.8',
			)
		);
		$this->assertStringContainsString( 'From 2027-06-01, new versions of this plugin will need WordPress 6.9 and WooCommerce 10.6.', $text );
		$this->assertStringContainsString( 'This site runs WordPress 6.8.2 and WooCommerce 9.8.', $text );
	}

	/**
	 * The admin notice is only for users who can update plugins.
	 */
	public function test_admin_notice_needs_update_plugins() {
		$this->add_test_filter(
			'ifthen_show_old_techonology_notice',
			'__return_true'
		);
		$this->as_user( $this->make_user( 'shop_manager' ) );
		ob_start();
		WC_IfthenPay_Webdados()->admin_notices();
		$this->assertSame( '', trim( ob_get_clean() ) );
	}

	/**
	 * WooCommerce too old: the notice says which version is needed and which the site runs.
	 */
	public function test_woocommerce_notice() {
		$this->as_user( $this->make_user( 'administrator' ) );
		ob_start();
		mbifthen_woocommerce_not_active_admin_notices();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'needs WooCommerce ' . WC_IFTHENPAY_WEBDADOS_REQUIRED_WC_VERSION . ' or above, and this site runs WooCommerce ' . WC_VERSION, $html );
		$this->assertStringContainsString( 'not available at checkout', $html );

		$this->as_user( $this->make_user( 'shop_manager' ) );
		ob_start();
		mbifthen_woocommerce_not_active_admin_notices();
		$this->assertSame( '', trim( ob_get_clean() ) );
	}
}

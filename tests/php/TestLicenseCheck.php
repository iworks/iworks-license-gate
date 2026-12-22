<?php
/**
 * License check (POST /license) site-match tests.
 *
 * A valid key checked from the wrong site gets the site_mismatch flag.
 * The response never reveals the bound domain and hides the flat
 * expiry/product data that only the registered site may see.
 *
 * @package iworks_license_gate
 */

class TestLicenseCheck extends WP_UnitTestCase {

	/**
	 * REST server instance, re-created per test.
	 *
	 * @var WP_REST_Server
	 */
	private $server;

	public function set_up(): void {
		parent::set_up();
		new iworks_iworks_license_gate_api();
		do_action( 'rest_api_init' );
		$this->server = rest_get_server();
	}

	/**
	 * POST to the /license REST route.
	 *
	 * @param array $params Request params.
	 * @return WP_REST_Response
	 */
	private function post( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/iworks-license-gate/v1/license' );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return $this->server->dispatch( $request );
	}

	/**
	 * Create an active license bound to one site.
	 *
	 * @param string $site_url Site URL to bind.
	 * @return string License key.
	 */
	private function make_bound_license( string $site_url ): string {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'chk-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name' => 'Check Test',
				'type' => 'plugin',
			)
		);
		$license  = $licenses->create_license(
			array(
				'product_id'  => intval( $product ),
				'owner_email' => 'chk@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		$this->assertTrue( $licenses->bind_site( intval( $license['id'] ), $site_url ) );
		return (string) $license['license_key'];
	}

	/**
	 * A valid key from a site other than the bound one answers the
	 * mismatch flag, hides the bound domain and omits the flat
	 * expiry/product data.
	 */
	public function test_wrong_site_gets_mismatch_flag_and_no_domain() {
		$key      = $this->make_bound_license( 'https://bound.example.com' );
		$response = $this->post(
			array(
				'key'      => $key,
				'site_url' => 'https://other.example.org',
			)
		);
		$data = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertSame( 'yes', $data['site_mismatch'] );
		$this->assertArrayNotHasKey( 'expiry_date', $data );
		$this->assertArrayNotHasKey( 'product', $data );
		$this->assertSame( '', $data['license']['site_url'] );
		$this->assertStringNotContainsString( 'bound.example.com', wp_json_encode( $data ) );
	}

	/**
	 * The registered site itself gets no mismatch flag and sees the
	 * binding plus the flat expiry date.
	 */
	public function test_bound_site_has_no_mismatch_flag() {
		$key      = $this->make_bound_license( 'https://bound.example.com' );
		$response = $this->post(
			array(
				'key'      => $key,
				'site_url' => 'https://bound.example.com',
			)
		);
		$data = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertArrayNotHasKey( 'site_mismatch', $data );
		$this->assertSame( 'bound.example.com', $data['license']['site_url'] );
		$this->assertArrayHasKey( 'expiry_date', $data );
	}

	/**
	 * A www variant of the bound site counts as the same site, so no
	 * mismatch flag is set.
	 */
	public function test_www_variant_of_bound_site_has_no_mismatch_flag() {
		$key      = $this->make_bound_license( 'https://bound.example.com' );
		$response = $this->post(
			array(
				'key'      => $key,
				'site_url' => 'https://www.bound.example.com',
			)
		);
		$data = $response->get_data();
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertArrayNotHasKey( 'site_mismatch', $data );
	}
}

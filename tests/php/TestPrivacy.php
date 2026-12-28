<?php
/**
 * Tests for personal data export and erasure.
 *
 * @package iworks_license_gate
 */

class TestPrivacy extends WP_UnitTestCase {

	/**
	 * Create a product and license for privacy tests.
	 *
	 * @param array $args License arguments.
	 * @return array{licenses:iworks_iworks_license_gate_licenses,license:array}
	 */
	private function make_license( array $args = array() ): array {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'privacy-' . strtolower( wp_generate_password( 8, false, false ) ),
				'name' => 'Privacy Test',
				'type' => 'plugin',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $product );
		$license = $licenses->create_license(
			array_merge(
				array(
					'product_id'  => intval( $product ),
					'owner_email' => 'privacy@example.com',
					'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
				),
				$args
			)
		);
		$this->assertIsArray( $license );
		return array(
			'licenses' => $licenses,
			'license'  => $license,
		);
	}

	/**
	 * Privacy exporters and erasers are registered under stable keys.
	 */
	public function test_register_exporter_and_eraser(): void {
		$privacy = new iworks_iworks_license_gate_privacy();

		$exporters = $privacy->register_exporter( array( 'existing' => array() ) );
		$this->assertArrayHasKey( 'existing', $exporters );
		$this->assertArrayHasKey( 'iworks-license-gate', $exporters );
		$this->assertSame( array( $privacy, 'export_data' ), $exporters['iworks-license-gate']['callback'] );

		$erasers = $privacy->register_eraser( array( 'existing' => array() ) );
		$this->assertArrayHasKey( 'existing', $erasers );
		$this->assertArrayHasKey( 'iworks-license-gate', $erasers );
		$this->assertSame( array( $privacy, 'erase_data' ), $erasers['iworks-license-gate']['callback'] );
	}

	/**
	 * Export includes license and activation data for a valid email.
	 */
	public function test_export_data_returns_license_and_activation_data(): void {
		$env      = $this->make_license();
		$licenses = $env['licenses'];
		$activated = $licenses->activate_site( $env['license']['license_key'], 'https://privacy.example/' );
		$this->assertFalse( is_wp_error( $activated ) );

		$privacy = new iworks_iworks_license_gate_privacy();
		$result  = $privacy->export_data( 'privacy@example.com' );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 2, $result['data'] );
		$this->assertSame( 'licenses', $result['data'][0]['group_id'] );
		$this->assertSame( 'activations', $result['data'][1]['group_id'] );
		$this->assertSame( $env['license']['license_key'], $result['data'][0]['items'][0]['license_key'] );
		$this->assertSame( 'privacy.example', $result['data'][1]['items'][0]['site_url'] );
	}

	/**
	 * Invalid email addresses produce an empty completed export.
	 */
	public function test_export_data_rejects_invalid_email(): void {
		$privacy = new iworks_iworks_license_gate_privacy();
		$result  = $privacy->export_data( 'not-an-email' );

		$this->assertTrue( $result['done'] );
		$this->assertSame( array(), $result['data'] );
	}

	/**
	 * Erasure removes licenses without billing data and anonymizes
	 * retained billing records, including account metadata.
	 */
	public function test_erasure_retains_billing_and_removes_personal_data(): void {
		$billing = $this->make_license(
			array(
				'owner_email'       => 'privacy-billing@example.com',
				'payment_reference' => 'pi_privacy_test',
			)
		);
		$no_billing = $this->make_license(
			array(
				'owner_email' => 'privacy-delete@example.com',
			)
		);
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'privacy-billing@example.com',
				'role'       => 'iworks_license_gate_awaiting',
			)
		);
		update_user_meta( $user_id, '_iw_license_gate_confirmed', '0' );
		update_user_meta( $user_id, '_iw_license_gate_confirm_token', 'privacy-token' );
		update_user_meta( $user_id, '_iw_license_gate_registered', current_time( 'mysql' ) );

		$privacy = new iworks_iworks_license_gate_privacy();
		$retained = $privacy->erase_data( 'privacy-billing@example.com' );
		$removed  = $privacy->erase_data( 'privacy-delete@example.com' );

		$this->assertSame( 3, $retained['items_removed'] );
		$this->assertSame( '', get_user_meta( $user_id, '_iw_license_gate_confirm_token', true ) );
		$this->assertSame( 1, $retained['items_retained'] );
		$this->assertCount( 1, $retained['messages'] );
		$this->assertStringContainsString( 'retained', $retained['messages'][0] );
		$this->assertSame( '', get_user_meta( $user_id, '_iw_license_gate_confirmed', true ) );

		$this->assertGreaterThanOrEqual( 1, $removed['items_removed'] );
		$this->assertSame( 0, $removed['items_retained'] );
		$billing_row = $billing['licenses']->get_license( intval( $billing['license']['id'] ) );
		$this->assertSame( iworks_iworks_license_gate_privacy::ANONYMIZED_EMAIL, $billing_row['owner_email'] );
		$this->assertSame( 0, intval( $billing_row['user_id'] ) );

		$this->assertNull( $no_billing['licenses']->get_license( intval( $no_billing['license']['id'] ) ) );
	}
}

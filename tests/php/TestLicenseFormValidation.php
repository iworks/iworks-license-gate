<?php
/**
 * License admin form validation tests.
 *
 * Covers the server-side validation of the manual license creation
 * form: product is required, expiry date is required, parseable and
 * must be in the future.
 *
 * @package iworks_license_gate
 */

class TestLicenseFormValidation extends WP_UnitTestCase {

	/**
	 * Admin class instance under test.
	 *
	 * @var iworks_iworks_license_gate_wp_admin
	 */
	private $admin;

	public function set_up(): void {
		parent::set_up();
		$filename = dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-wp-admin.php';
		if ( ! class_exists( 'iworks_iworks_license_gate_wp_admin' ) ) {
			require_once $filename;
		}
		$this->admin = new iworks_iworks_license_gate_wp_admin();
	}

	public function test_product_is_required(): void {
		$result = $this->admin->validate_license_data( 0, '2030-01-01' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/missing-product', $result->get_error_code() );
	}

	public function test_negative_product_is_rejected(): void {
		$result = $this->admin->validate_license_data( -5, '2030-01-01' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/missing-product', $result->get_error_code() );
	}

	public function test_expiry_date_is_required(): void {
		$result = $this->admin->validate_license_data( 1, '' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/missing-expiry', $result->get_error_code() );
	}

	public function test_unparseable_expiry_date_is_rejected(): void {
		$result = $this->admin->validate_license_data( 1, 'not-a-date' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/invalid-expiry', $result->get_error_code() );
	}

	public function test_past_expiry_date_is_rejected(): void {
		$past = gmdate( 'Y-m-d', strtotime( '-10 days' ) );
		$this->assertTrue( strtotime( $past ) < time(), 'Fixture must be a past date.' );
		$result = $this->admin->validate_license_data( 1, $past );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/expiry-in-past', $result->get_error_code() );
	}

	public function test_today_is_rejected_when_day_is_over(): void {
		// The last second of today has passed only at 23:59:59+; emulate a
		// past check with a clearly past timestamp instead of sleeping.
		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day' ) );
		$result    = $this->admin->validate_license_data( 1, $yesterday );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/expiry-in-past', $result->get_error_code() );
	}

	public function test_future_expiry_date_is_valid(): void {
		$future = gmdate( 'Y-m-d', strtotime( '+1 year' ) );
		$this->assertTrue( $this->admin->validate_license_data( 1, $future ) );
	}

	public function test_today_is_valid_before_end_of_day(): void {
		$today = current_time( 'Y-m-d' );
		// The whole of today is accepted because expiry is stored as the
		// end of the selected day (23:59:59).
		$this->assertTrue( $this->admin->validate_license_data( 1, $today ) );
	}
}

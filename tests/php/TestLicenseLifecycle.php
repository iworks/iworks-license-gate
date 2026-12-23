<?php
/**
 * License lifecycle tests.
 *
 * Covers renewal, expiry, reminder tracking, and activation deactivation
 * behavior in the core licenses service.
 *
 * @package iworks_license_gate
 */

class TestLicenseLifecycle extends WP_UnitTestCase {

	/**
	 * Create a product and license for lifecycle tests.
	 *
	 * @param array $license_args License arguments.
	 * @return array{licenses:iworks_iworks_license_gate_licenses,product_id:int,license:array}
	 */
	private function make_license( array $license_args = array() ): array {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'lifecycle-' . strtolower( wp_generate_password( 8, false, false ) ),
				'name' => 'Lifecycle Test',
				'type' => 'plugin',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $product );
		$args = array_merge(
			array(
				'product_id'  => intval( $product ),
				'owner_email' => 'lifecycle@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
			),
			$license_args
		);
		$license = $licenses->create_license( $args );
		$this->assertIsArray( $license );
		return array(
			'licenses'   => $licenses,
			'product_id' => intval( $product ),
			'license'    => $license,
		);
	}

	/**
	 * Renewing an active license extends from its current expiry and
	 * clears previously sent reminder thresholds.
	 */
	public function test_renew_license_extends_unexpired_expiry_and_clears_reminders(): void {
		$env = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ),
			)
		);
		$env['licenses']->update_license(
			intval( $env['license']['id'] ),
			array( 'reminders_sent' => '7,30' )
		);
		$before = strtotime( $env['license']['expiry_date'] );
		$renewed = $env['licenses']->renew_license( intval( $env['license']['id'] ), 30 );

		$this->assertSame( 'active', $renewed['status'] );
		$this->assertSame( '', $renewed['reminders_sent'] );
		$expected = $before + 30 * DAY_IN_SECONDS;
		$this->assertEqualsWithDelta(
			$expected,
			strtotime( $renewed['expiry_date'] ),
			2,
			'Renewal should add 30 days to the existing future expiry.'
		);
	}

	/**
	 * Renewing an expired license starts from today and restores active
	 * status instead of preserving the old expiry date.
	 */
	public function test_renew_license_reactivates_expired_license(): void {
		$env = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ),
			)
		);
		$env['licenses']->set_status( intval( $env['license']['id'] ), 'expired' );
		$renewed = $env['licenses']->renew_license( intval( $env['license']['id'] ), 45 );

		$this->assertSame( 'active', $renewed['status'] );
		$this->assertGreaterThan(
			time(),
			strtotime( $renewed['expiry_date'] ),
			'Renewed expiry must be in the future.'
		);
		$this->assertEqualsWithDelta(
			time() + 45 * DAY_IN_SECONDS,
			strtotime( $renewed['expiry_date'] ),
			2,
			'Renewal should start 45 days from today for an expired license.'
		);
	}

	/**
	 * Subscription renewal resolves the matching license and updates it.
	 */
	public function test_extend_license_by_subscription_id(): void {
		$env = $this->make_license(
			array(
				'subscription_id' => 'sub_lifecycle_test',
			)
		);
		$renewed = $env['licenses']->extend_license( 'sub_lifecycle_test', 15 );

		$this->assertNotInstanceOf( WP_Error::class, $renewed );
		$this->assertSame( intval( $env['license']['id'] ), intval( $renewed['id'] ) );
		$this->assertGreaterThan(
			strtotime( $env['license']['expiry_date'] ),
			strtotime( $renewed['expiry_date'] )
		);

		$unknown = $env['licenses']->extend_license( 'sub_does_not_exist', 15 );
		$this->assertWPError( $unknown );
		$this->assertSame( 'iworks-license-gate/unknown-license', $unknown->get_error_code() );
	}

	/**
	 * The expiry job changes past active licenses only.
	 */
	public function test_expire_overdue_marks_only_past_active_licenses(): void {
		$env = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		$future = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);

		$expired_count = $env['licenses']->expire_overdue();
		$this->assertGreaterThanOrEqual( 1, $expired_count );
		$this->assertSame( 'expired', $env['licenses']->get_license( intval( $env['license']['id'] ) )['status'] );
		$this->assertSame( 'active', $future['licenses']->get_license( intval( $future['license']['id'] ) )['status'] );
	}

	/**
	 * Reminder lookup includes licenses due inside the threshold and
	 * reminder marks are not duplicated.
	 */
	public function test_reminder_lookup_and_deduplication(): void {
		$env = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS ),
			)
		);
		$due = $env['licenses']->get_licenses_for_reminder( 7 );
		$ids = array_map(
			static function ( array $license ): int {
				return intval( $license['id'] );
			},
			$due
		);
		$this->assertContains( intval( $env['license']['id'] ), $ids );

		$env['licenses']->mark_reminder_sent( intval( $env['license']['id'] ), 7 );
		$env['licenses']->mark_reminder_sent( intval( $env['license']['id'] ), 7 );
		$env['licenses']->mark_reminder_sent( intval( $env['license']['id'] ), 30 );
		$row = $env['licenses']->get_license( intval( $env['license']['id'] ) );
		$this->assertSame( '7,30', $row['reminders_sent'] );

		$outside = $this->make_license(
			array(
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
			)
		);
		$due_ids = array_map(
			static function ( array $license ): int {
				return intval( $license['id'] );
			},
			$outside['licenses']->get_licenses_for_reminder( 7 )
		);
		$this->assertNotContains( intval( $outside['license']['id'] ), $due_ids );
	}

	/**
	 * Deactivation marks an instance inactive, and re-activation reuses
	 * the original token.
	 */
	public function test_deactivate_then_reactivate_reuses_token(): void {
		$env = $this->make_license();
		$activated = $env['licenses']->activate_site( $env['license']['license_key'], 'https://lifecycle.example/' );
		$this->assertFalse( is_wp_error( $activated ) );
		$token = $activated['token'];

		$this->assertTrue( $env['licenses']->deactivate_site( $token ) );
		$activation = $env['licenses']->find_activation_by_token( $token );
		$this->assertSame( 'deactivated', $activation['status'] );
		$this->assertWPError( $env['licenses']->check_token( $token ) );

		$reactivated = $env['licenses']->activate_site( $env['license']['license_key'], 'https://lifecycle.example/' );
		$this->assertFalse( is_wp_error( $reactivated ) );
		$this->assertSame( $token, $reactivated['token'] );
		$this->assertSame( 1, $env['licenses']->count_activations( intval( $env['license']['id'] ) ) );
	}

	/**
	 * A repeat purchase lookup returns only active licenses and prefers
	 * the newest matching row.
	 */
	public function test_find_renewable_license_prefers_newest_active_match(): void {
		$env = $this->make_license(
			array(
				'owner_email' => 'renewable@example.com',
			)
		);
		$older = $env['license'];
		$newer = $env['licenses']->create_license(
			array(
				'product_id'  => intval( $env['product_id'] ),
				'owner_email' => 'renewable@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $newer );

		$found = $env['licenses']->find_renewable_license( 0, 'renewable@example.com', intval( $env['product_id'] ) );
		$this->assertSame( intval( $newer['id'] ), intval( $found['id'] ) );

		$env['licenses']->set_status( intval( $newer['id'] ), 'revoked' );
		$found = $env['licenses']->find_renewable_license( 0, 'renewable@example.com', intval( $env['product_id'] ) );
		$this->assertSame( intval( $older['id'] ), intval( $found['id'] ) );
	}
}

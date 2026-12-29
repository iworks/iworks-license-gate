<?php
/**
 * Tests for the cron class.
 *
 * Covers the cron event routing (hourly/daily/twicedaily/weekly) and
 * the daily maintenance jobs: expiring overdue licenses and sending
 * renewal reminders exactly once per threshold.
 *
 * @package iworks_license_gate
 */

class TestCron extends WP_UnitTestCase {

	/**
	 * Captured emails: arrays with 'to' and 'subject'.
	 *
	 * @var array[]
	 */
	private $emails = array();

	public function set_up(): void {
		parent::set_up();
		$this->emails = array();
		add_filter(
			'wp_mail',
			function ( $args ) {
				$this->emails[] = array(
					'to'      => $args['to'],
					'subject' => $args['subject'],
				);
				return $args;
			}
		);
		update_option( 'iworks_lg_renewal_reminder_days', '14,5,1' );
		update_option( 'iworks_lg_renewal_subject', 'License {key} expires in {days} days' );
		update_option( 'iworks_lg_renewal_body', 'Your license {key} expires on {expiry}.' );
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_mail' );
		// Remove scheduled events so they do not leak between tests.
		foreach ( array( 'hourly', 'daily', 'twicedaily', 'weekly' ) as $interval ) {
			wp_clear_scheduled_hook( 'iworks-license-gate/cron/' . $interval );
		}
		parent::tear_down();
	}

	/**
	 * Run one daily cron pass.
	 */
	private function run_daily() {
		( new iworks_iworks_license_gate_cron() )->run_daily_jobs();
	}

	/**
	 * Create a product and an active license expiring in N days.
	 *
	 * @param int $days Days until expiry (negative for overdue).
	 * @return int License ID.
	 */
	private function make_license( int $days ): int {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'cron-product-' . uniqid(),
				'name' => 'Cron Product',
				'type' => 'plugin',
			)
		);
		$license  = $licenses->create_license(
			array(
				'product_id'  => intval( $product ),
				'owner_email' => 'owner@example.com',
				'expiry_date' => gmdate( 'Y-m-d 23:59:59', time() + $days * DAY_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		return intval( $license['id'] );
	}

	/**
	 * Each cron event routes into its "/run" hook.
	 */
	public function test_events_fire_their_run_hooks() {
		$fired = array();
		foreach ( array( 'hourly', 'daily', 'twicedaily', 'weekly' ) as $interval ) {
			add_action(
				'iworks-license-gate/cron/' . $interval . '/run',
				function () use ( $interval, &$fired ) {
					$fired[] = $interval;
				}
			);
		}
		$cron = new iworks_iworks_license_gate_cron();
		$cron->run_event_hourly();
		$cron->run_event_daily();
		$cron->run_event_twicedaily();
		$cron->run_event_weekly();
		$this->assertSame( array( 'hourly', 'daily', 'twicedaily', 'weekly' ), $fired );
		/**
		 * The constructor schedules all four events.
		 */
		foreach ( array( 'hourly', 'daily', 'twicedaily', 'weekly' ) as $interval ) {
			$this->assertNotFalse( wp_next_scheduled( 'iworks-license-gate/cron/' . $interval ) );
		}
	}

	/**
	 * Licenses past their expiry date become 'expired'; future and
	 * already-expired licenses are untouched.
	 */
	public function test_daily_jobs_expire_overdue_licenses() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$overdue  = $this->make_license( -1 );
		$future   = $this->make_license( 30 );
		$done     = $this->make_license( -5 );
		$licenses->update_license( $done, array( 'status' => 'expired' ) );

		$this->run_daily();

		$this->assertSame( 'expired', $licenses->get_license( $overdue )['status'] );
		$this->assertSame( 'active', $licenses->get_license( $future )['status'] );
		$this->assertSame( 'expired', $licenses->get_license( $done )['status'] );
	}

	/**
	 * A renewal reminder goes out once per threshold; the next cron
	 * pass does not resend it.
	 */
	public function test_renewal_reminder_sent_once() {
		$license_id = $this->make_license( 10 );

		$this->run_daily();

		$this->assertCount( 1, $this->emails, 'The 14-day threshold should fire for a license expiring in 10 days.' );
		$this->assertSame( 'owner@example.com', $this->emails[0]['to'] );
		$this->assertStringContainsString( 'days', $this->emails[0]['subject'] );
		/**
		 * Second pass: the threshold is recorded, nothing resends.
		 */
		$this->emails = array();
		$this->run_daily();
		$this->assertCount( 0, $this->emails );
		/**
		 * The sent threshold is persisted on the license row.
		 */
		$licenses = new iworks_iworks_license_gate_licenses();
		$sent     = array_map( 'intval', explode( ',', (string) $licenses->get_license( $license_id )['reminders_sent'] ) );
		$this->assertContains( 14, $sent );
	}

	/**
	 * Each threshold fires at its own moment, once.
	 */
	public function test_multiple_thresholds_fire_in_turn() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$license_id = $this->make_license( 10 );

		$this->run_daily();
		$this->emails = array();
		/**
		 * Time travel: the license now expires within the 5-day
		 * threshold, so the next pass sends the 5-day reminder.
		 */
		$licenses->update_license( $license_id, array( 'expiry_date' => gmdate( 'Y-m-d 23:59:59', time() + 4 * DAY_IN_SECONDS ) ) );
		$this->run_daily();
		$this->assertCount( 1, $this->emails );
		$sent = array_map( 'intval', explode( ',', (string) $licenses->get_license( $license_id )['reminders_sent'] ) );
		$this->assertContains( 5, $sent );
		$this->emails = array();
		/**
		 * The 1-day threshold fires when only one day remains. The
		 * expiry is an exact instant (not rounded up to end-of-day):
		 * rounding "half a day from now" to 23:59:59 would land on
		 * tomorrow 23:59:59, outside the 1-day threshold, whenever the
		 * test runs after noon UTC.
		 */
		$licenses->update_license( $license_id, array( 'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS / 2 ) ) );
		$this->run_daily();
		$this->assertCount( 1, $this->emails );
	}

	/**
	 * Empty thresholds disable reminders entirely.
	 */
	public function test_reminders_disabled_without_thresholds() {
		update_option( 'iworks_lg_renewal_reminder_days', '' );
		$this->make_license( 10 );
		$this->run_daily();
		$this->assertCount( 0, $this->emails );
	}

	/**
	 * Licenses with no valid owner email never get an email, and the
	 * threshold is not recorded (so a fixed email still gets reminded).
	 */
	public function test_reminder_skips_invalid_email() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$license_id = $this->make_license( 10 );
		$licenses->update_license( $license_id, array( 'owner_email' => 'not-an-email' ) );

		$this->run_daily();

		$this->assertCount( 0, $this->emails );
		$this->assertEmpty( $licenses->get_license( $license_id )['reminders_sent'] );
	}
}

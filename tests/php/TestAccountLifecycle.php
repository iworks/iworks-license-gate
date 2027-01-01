<?php
/**
 * Tests for the unconfirmed-account cron lifecycle.
 *
 * Walks an unconfirmed account through the daily cron: no email before
 * the resend day, one reminder, one pre-deletion warning, then the
 * deletion email followed by the account deletion — each step exactly
 * once, and a confirmed account is never touched.
 *
 * @package iworks_license_gate
 */

class TestAccountLifecycle extends WP_UnitTestCase {

	/**
	 * Captured email subjects.
	 *
	 * @var string[]
	 */
	private $subjects = array();

	/**
	 * Test account age in days.
	 *
	 * @var int
	 */
	private $age = 0;

	public function set_up(): void {
		parent::set_up();
		$this->subjects = array();
		add_filter(
			'wp_mail',
			function ( $args ) {
				$this->subjects[] = $args['subject'];
				return $args;
			}
		);
		// Short periods make the stages reachable in one test.
		update_option( 'iworks_lg_confirm_resend_days', 7 );
		update_option( 'iworks_lg_confirm_delete_days', 21 );
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_mail' );
		parent::tear_down();
	}

	/**
	 * Create an unconfirmed account registered $age days ago.
	 *
	 * @return int User ID.
	 */
	private function make_unconfirmed_user(): int {
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'lifecycle@example.com',
				'role'       => 'iworks_license_gate_awaiting',
			)
		);
		update_user_meta( $user_id, '_iw_license_gate_confirmed', '0' );
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		update_user_meta( $user_id, '_iw_license_gate_confirm_token', 'lifecycle-token' );
		return $user_id;
	}

	/**
	 * handle_confirmation(): a valid token confirms the account and
	 * redirects to the set-password form; an invalid token redirects
	 * to the failed notice. The confirmation action fires exactly once
	 * with the user id. The token deliberately survives confirmation
	 * (mail clients prefetch links), so re-clicks are idempotent and
	 * land on the set-password form again; clear_confirm_token()
	 * (after_password_reset) removes it.
	 */
	public function test_confirmation_link_flow() {
		$accounts = new iworks_iworks_license_gate_accounts();
		$user_id  = self::factory()->user->create(
			array(
				'user_login' => 'confirmflow',
				'user_email' => 'confirmflow@example.com',
				'role'       => 'iworks_license_gate_awaiting',
			)
		);
		update_user_meta( $user_id, '_iw_license_gate_confirmed', '0' );
		// Issue the token (private): only its hash is stored.
		$issue  = new ReflectionMethod( $accounts, 'issue_token' );
		$raw    = $issue->invoke( $accounts, $user_id );
		$fired  = array();
		add_action(
			'iworks-license-gate/account/confirmed',
			static function ( $user_id ) use ( &$fired ) {
				$fired[] = $user_id;
			}
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( 'redirect: ' . $location );
			}
		);
		// Unknown token: redirect with the failed status.
		$_GET = array( 'iwlg-confirm' => 'not-a-valid-token' );
		try {
			$accounts->handle_confirmation();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-confirm-status=failed', $e->getMessage() );
		}
		$this->assertSame( array(), $fired );
		$this->assertSame( '0', (string) get_user_meta( $user_id, '_iw_license_gate_confirmed', true ) );
		// Valid token: confirmed, set-password redirect, token kept.
		$_GET = array( 'iwlg-confirm' => $raw );
		try {
			$accounts->handle_confirmation();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-rp-token=', $e->getMessage() );
		}
		$this->assertSame( array( $user_id ), $fired );
		$this->assertSame( '1', (string) get_user_meta( $user_id, '_iw_license_gate_confirmed', true ) );
		$this->assertNotSame( '', get_user_meta( $user_id, '_iw_license_gate_confirm_token', true ) );
		// A prefetched or re-clicked link is idempotent: the same
		// set-password redirect, no second confirmation action.
		$_GET = array( 'iwlg-confirm' => $raw );
		try {
			$accounts->handle_confirmation();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-rp-token=', $e->getMessage() );
		}
		$this->assertCount( 1, $fired );
		// Setting the password clears the token: further clicks fail.
		$accounts->clear_confirm_token( get_userdata( $user_id ) );
		$this->assertSame( '', get_user_meta( $user_id, '_iw_license_gate_confirm_token', true ) );
		$this->assertSame( '', get_user_meta( $user_id, '_iw_license_gate_confirm_token_time', true ) );
		$_GET = array( 'iwlg-confirm' => $raw );
		try {
			$accounts->handle_confirmation();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-confirm-status=failed', $e->getMessage() );
		}
		remove_all_filters( 'wp_redirect' );
		$_GET = array();
	}

	/**
	 * Run one daily cron pass.
	 */
	private function run_cron() {
		$this->subjects = array();
		( new iworks_iworks_license_gate_accounts() )->run_daily();
	}

	/**
	 * The full lifecycle: nothing → reminder → warning → deletion.
	 */
	public function test_lifecycle_stages() {
		$this->age = 5;
		$user_id   = $this->make_unconfirmed_user();

		// Day 5: too early for anything.
		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'No email before the resend day' );

		// Day 7: exactly one reminder.
		$this->age = 7;
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		$this->run_cron();
		$this->assertCount( 1, $this->subjects, 'Exactly one reminder email on the resend day' );
		$this->assertStringContainsString( 'confirm', strtolower( $this->subjects[0] ) );
		$this->assertNotEmpty( get_user_by( 'id', $user_id ), 'Account survives the reminder' );

		// Same day again: no duplicate reminder.
		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'The reminder must not repeat on the same day' );

		// Day 14: between reminder and warning — still nothing.
		$this->age = 14;
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'No email between reminder and warning' );

		// Day 18 (delete 21 − 3): exactly one warning.
		$this->age = 18;
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		$this->run_cron();
		$this->assertCount( 1, $this->subjects, 'Exactly one warning email 3 days before deletion' );
		$this->assertStringContainsString( 'deleted soon', strtolower( $this->subjects[0] ) );
		$this->assertNotEmpty( get_user_by( 'id', $user_id ), 'Account survives the warning' );

		// Same day again: no duplicate warning.
		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'The warning must not repeat on the same day' );

		// Day 21: the deletion email goes out first, then the account
		// is deleted.
		$this->age = 21;
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		$this->run_cron();
		$this->assertCount( 1, $this->subjects, 'Exactly one deletion email' );
		$this->assertStringContainsString( 'was deleted', strtolower( $this->subjects[0] ) );
		$this->assertFalse( get_user_by( 'id', $user_id ), 'Account is deleted at the deadline' );
	}

	/**
	 * A confirmed account is never reminded, warned about or deleted.
	 */
	public function test_confirmed_account_is_untouched() {
		$this->age = 40;
		$user_id   = $this->make_unconfirmed_user();
		update_user_meta( $user_id, '_iw_license_gate_confirmed', '1' );
		delete_user_meta( $user_id, '_iw_license_gate_confirm_token' );

		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'No lifecycle email for a confirmed account' );
		$this->assertNotEmpty( get_user_by( 'id', $user_id ), 'Confirmed account must not be deleted' );
	}

	/**
	 * A short delete period (under 3 days) sends no warning at all —
	 * the account is deleted after the reminder window.
	 */
	public function test_short_delete_period_skips_warning() {
		update_option( 'iworks_lg_confirm_resend_days', 0 );
		update_option( 'iworks_lg_confirm_delete_days', 2 );

		$this->age = 1;
		$user_id   = $this->make_unconfirmed_user();

		// Day 1: within the period, no warning.
		$this->run_cron();
		$this->assertSame( array(), $this->subjects, 'No warning when the delete period is under 3 days' );
		$this->assertNotEmpty( get_user_by( 'id', $user_id ) );

		// Day 2: deletion email + deletion, still no warning.
		$this->age = 2;
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - $this->age * DAY_IN_SECONDS ) );
		$this->run_cron();
		$this->assertCount( 1, $this->subjects, 'Only the deletion email is sent' );
		$this->assertStringContainsString( 'was deleted', strtolower( $this->subjects[0] ) );
		$this->assertFalse( get_user_by( 'id', $user_id ) );
	}

	/**
	 * login_redirect() sends users without a portal role to wp-admin.
	 */
	public function test_login_redirect_sends_non_portal_users_to_admin() {
		$accounts = new iworks_iworks_license_gate_accounts();
		$user_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user     = new WP_User( $user_id );
		$this->assertSame(
			admin_url(),
			$accounts->login_redirect( 'https://example.com/portal/', '', $user )
		);
	}

	/**
	 * login_redirect() keeps the requested redirect for portal roles.
	 */
	public function test_login_redirect_keeps_portal_redirect() {
		$accounts = new iworks_iworks_license_gate_accounts();
		$portal   = 'https://example.com/my-account/';
		foreach ( array(
			iworks_iworks_license_gate_accounts::ROLE_CUSTOMER,
			iworks_iworks_license_gate_accounts::ROLE_AWAITING,
		) as $role ) {
			$user_id = self::factory()->user->create( array( 'role' => $role ) );
			$user    = new WP_User( $user_id );
			$this->assertSame(
				$portal,
				$accounts->login_redirect( $portal, '', $user ),
				"Role $role should keep the redirect"
			);
		}
	}
}

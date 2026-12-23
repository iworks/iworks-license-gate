<?php
/**
 * Portal account-registration tests.
 *
 * @package Iworks_License_Gate
 */

class TestPortalRegistration extends WP_UnitTestCase {

	/**
	 * Portal instance.
	 *
	 * @var iworks_iworks_license_gate_portal
	 */
	private $portal;

	/**
	 * Captured redirect target.
	 *
	 * @var string
	 */
	private $redirect;

	/**
	 * Captured outgoing emails.
	 *
	 * @var array
	 */
	private $emails = array();

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		wp_set_current_user( 0 );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_allow_registration', 1 );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'create_account', 1 );
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-portal.php';
		$this->portal = new iworks_iworks_license_gate_portal();
		add_filter(
			'pre_wp_mail',
			function ( $return, $atts ) {
				$this->emails[] = $atts;
				return true;
			},
			10,
			2
		);
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirect = $location;
				throw new Exception( 'redirect: ' . $location );
			}
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_wp_mail' );
		remove_all_filters( 'wp_redirect' );
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * Submit a registration email and return the redirect target.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private function register( string $email ): string {
		$_POST = array(
			'iworks_license_gate_register' => '1',
			'_wpnonce'                     => wp_create_nonce( 'iworks-license-gate-register' ),
			'email'                        => $email,
		);
		try {
			$method = new ReflectionMethod( $this->portal, 'handle_registration' );
			$method->invoke( $this->portal );
		} catch ( Exception $e ) {
			// Expected: the redirect was intercepted.
		}
		return (string) $this->redirect;
	}

	/**
	 * A valid email creates an awaiting account and returns the generic
	 * success notice.
	 */
	public function test_registration_creates_account() {
		$redirect = $this->register( 'new-account@example.org' );
		$user     = get_user_by( 'email', 'new-account@example.org' );

		$this->assertNotFalse( $user );
		$this->assertSame( iworks_iworks_license_gate_accounts::ROLE_AWAITING, $user->roles[0] );
		$this->assertStringContainsString( 'iwlg-register=ok', $redirect );
	}

	/**
	 * Invalid email input is rejected without creating an account.
	 */
	public function test_registration_rejects_invalid_email() {
		$redirect = $this->register( 'not-an-email' );

		$this->assertStringContainsString( 'iwlg-register=invalid', $redirect );
		$this->assertFalse( get_user_by( 'email', 'not-an-email' ) );
	}

	/**
	 * Re-registering an existing email neither creates an account nor
	 * changes the owner's password, and sends a notice to that owner.
	 */
	public function test_registration_with_existing_email_does_not_change_account() {
		$user_id = wp_insert_user(
			array(
				'user_email' => 'existing@example.org',
				'user_login' => 'existing-user',
				'user_pass'  => 'OriginalPassword123!',
				'role'       => 'subscriber',
			)
		);
		$original_hash = get_user_by( 'id', $user_id )->user_pass;

		$redirect = $this->register( 'existing@example.org' );
		$user     = get_user_by( 'id', $user_id );

		$this->assertStringContainsString( 'iwlg-register=ok', $redirect );
		$this->assertSame( $original_hash, $user->user_pass );
		$this->assertFalse( get_user_by( 'login', 'existing@example.org' ), 'A second account must not be created.' );
		$this->assertCount( 1, $this->emails );
		$this->assertSame( 'existing@example.org', $this->emails[0]['to'] );
		$this->assertStringContainsString( 'account already exists', strtolower( $this->emails[0]['subject'] ) );
	}
}

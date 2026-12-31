<?php
/**
 * Portal lost-password and set-password flow tests.
 *
 * @package Iworks_License_Gate
 */

/**
 * Test that the portal handles the lost-password request and the
 * set-password step without ever sending the user to wp-login.php.
 */
class TestPortalPasswordReset extends WP_UnitTestCase {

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
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-portal.php';
		$this->portal = new iworks_iworks_license_gate_portal();
		add_filter(
			'wp_mail',
			function ( $atts ) {
				$this->emails[] = $atts;
				return $atts;
			}
		);
		/**
		 * Capture the redirect target; the exception stops the exit
		 * so the test can assert on it.
		 */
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
		remove_all_filters( 'wp_mail' );
		remove_all_filters( 'wp_redirect' );
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * The lost-password form redirects to the same generic notice for
	 * an existing and an unknown email address (no enumeration).
	 */
	public function test_lost_password_generic_notice() {
		wp_insert_user(
			array(
				'user_email' => 'reset@example.com',
				'user_login' => 'resetuser',
				'user_pass'  => 'x',
				'role'       => 'subscriber',
			)
		);
		$nonce = wp_create_nonce( 'iworks-license-gate-lost' );
		foreach ( array( 'reset@example.com', 'nobody@example.com' ) as $email ) {
			$_POST = array(
				'iworks_license_gate_lost' => '1',
				'_wpnonce'                 => $nonce,
				'email'                    => $email,
			);
			try {
				$this->invoke_private( 'handle_lost_password' );
			} catch ( Exception $e ) {
				// expected: redirect interception.
			}
			$this->assertStringContainsString( 'iwlg-lost=sent', $this->redirect, "notice must be generic for $email" );
		}
		$this->assertCount( 1, $this->emails, 'Only the existing account should receive a reset email.' );
		$this->assertSame( 'reset@example.com', $this->emails[0]['to'] );
		$this->assertStringContainsString( 'iwlg-rp=', $this->emails[0]['message'] );
	}

	/**
	 * A valid reset key renders the set-password form; after posting
	 * matching passwords the user is signed in and back on the portal.
	 */
	public function test_reset_password_sets_password_and_logs_in() {
		$user_id = wp_insert_user(
			array(
				'user_email' => 'setpass@example.com',
				'user_login' => 'setpass',
				'user_pass'  => 'x',
				'role'       => 'subscriber',
			)
		);
		$user = get_user_by( 'id', $user_id );
		$key  = get_password_reset_key( $user );
		$_GET = array(
			'iwlg-rp' => $key,
			'login'   => 'setpass',
		);
		$_REQUEST = $_GET;
		$_POST    = array(
			'iworks_license_gate_reset' => '1',
			'_wpnonce'                  => wp_create_nonce( 'iworks-license-gate-reset' ),
			'pass1'                     => 'StrongPassword123!',
			'pass2'                     => 'StrongPassword123!',
		);
		try {
			$this->invoke_private( 'handle_reset_password' );
		} catch ( Exception $e ) {
			// expected: redirect interception.
		}
		$this->assertTrue( wp_check_password( 'StrongPassword123!', get_user_by( 'id', $user_id )->user_pass, $user_id ), 'password must be updated' );
		$this->assertStringNotContainsString( 'iwlg-lost', $this->redirect, 'successful reset must not show an error' );
		$this->assertEquals( $user_id, get_current_user_id(), 'user must be signed in after reset' );
		wp_clear_auth_cookie();
	}

	/**
	 * A mismatched second password redirects back with an error and
	 * does not change the password.
	 */
	public function test_reset_password_rejects_mismatch() {
		$user_id = wp_insert_user(
			array(
				'user_email' => 'mismatch@example.com',
				'user_login' => 'mismatch',
				'user_pass'  => 'OriginalPass123!',
				'role'       => 'subscriber',
			)
		);
		$user = get_user_by( 'id', $user_id );
		$key  = get_password_reset_key( $user );
		$_GET = array(
			'iwlg-rp' => $key,
			'login'   => 'mismatch',
		);
		$_REQUEST = $_GET;
		$_POST    = array(
			'iworks_license_gate_reset' => '1',
			'_wpnonce'                  => wp_create_nonce( 'iworks-license-gate-reset' ),
			'pass1'                     => 'StrongPassword123!',
			'pass2'                     => 'DifferentPassword123!',
		);
		try {
			$this->invoke_private( 'handle_reset_password' );
		} catch ( Exception $e ) {
			// expected: redirect interception.
		}
		$this->assertStringContainsString( 'iwlg-lost=mismatch', $this->redirect );
		$this->assertTrue( wp_check_password( 'OriginalPass123!', $user->user_pass, $user_id ), 'password must be unchanged' );
	}

	/**
	 * An invalid or consumed reset key redirects to the "request a new
	 * link" error instead of rendering the form.
	 */
	public function test_reset_password_rejects_stale_key() {
		$user_id = wp_insert_user(
			array(
				'user_email' => 'stalekey@example.com',
				'user_login' => 'stalekey',
				'user_pass'  => 'x',
				'role'       => 'subscriber',
			)
		);
		$user = get_user_by( 'id', $user_id );
		$key  = get_password_reset_key( $user );
		reset_password( $user, 'ConsumedPass123!' );
		$_GET = array(
			'iwlg-rp' => $key,
			'login'   => 'stalekey',
		);
		$_REQUEST = $_GET;
		$_POST    = array();
		try {
			$this->invoke_private( 'handle_reset_password' );
		} catch ( Exception $e ) {
			// expected: redirect interception.
		}
		$this->assertStringContainsString( 'iwlg-lost=invalid', $this->redirect );
	}

	/**
	 * render_logged_out() shows exactly one notice per $_GET status:
	 * registration results, confirmation results and lost-password
	 * results.
	 */
	public function test_logged_out_notices() {
		$cases = array(
			array(
				'get'    => array( 'iwlg-register' => 'ok' ),
				'expect' => 'Check your email',
			),
			array(
				'get'    => array( 'iwlg-register' => 'invalid' ),
				'expect' => 'valid email address',
			),
			array(
				'get'    => array( 'iwlg-register' => 'busy' ),
				'expect' => 'Too many registration attempts',
			),
			array(
				'get'    => array( 'iwlg-confirmed' => '1' ),
				'expect' => 'confirmed your email address',
			),
			array(
				'get'    => array( 'iwlg-confirm-status' => 'failed' ),
				'expect' => 'confirmation link is no longer valid',
			),
			array(
				'get'    => array( 'iwlg-lost' => 'sent' ),
				'expect' => 'we sent you a link to set a new password',
			),
			array(
				'get'    => array( 'iwlg-lost' => 'invalid' ),
				'expect' => 'password reset link is no longer valid',
			),
			array(
				'get'    => array( 'iwlg-lost' => 'mismatch' ),
				'expect' => 'passwords do not match',
			),
			array(
				'get'    => array( 'iwlg-lost' => 'failed' ),
				'expect' => 'Something went wrong',
			),
			array(
				'get'    => array( 'iwlg-lost' => 'busy' ),
				'expect' => 'Too many attempts',
			),
			array(
				'get'    => array( 'iwlg-login' => 'failed' ),
				'expect' => 'Invalid username or password',
			),
			array(
				'get'    => array( 'iwlg-login' => 'busy' ),
				'expect' => 'Too many login attempts',
			),
		);
		foreach ( $cases as $case ) {
			$_GET    = $case['get'];
			$render  = (string) $this->invoke_private( 'render_logged_out' );
			$message = 'notice for ' . wp_json_encode( $case['get'] );
			$this->assertStringContainsString( $case['expect'], $render, $message );
			// Notices must be escaped: no raw payload can appear.
			$this->assertStringNotContainsString( '<script>', $render, $message );
		}
		$_GET = array();
	}

	/**
	 * A valid reset key in the URL replaces the login view with the
	 * set-password form; an invalid key does not. The render must not
	 * leak its output buffer.
	 */
	public function test_logged_out_reset_form_for_valid_key() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'renderreset',
				'user_email' => 'renderreset@example.com',
				'user_pass'  => 'x',
			)
		);
		$key = get_password_reset_key( get_user_by( 'id', $user_id ) );
		$_GET = array(
			'iwlg-rp' => $key,
			'login'   => 'renderreset',
		);
		$level  = ob_get_level();
		$render = (string) $this->invoke_private( 'render_logged_out' );
		$this->assertSame( $level, ob_get_level(), 'render_logged_out() must close its output buffer' );
		$this->assertStringContainsString( 'Set new password', $render );
		$this->assertStringContainsString( 'works only once', $render );
		// An invalid key: no reset form.
		$_GET = array(
			'iwlg-rp' => 'bogus-key',
			'login'   => 'renderreset',
		);
		$render = (string) $this->invoke_private( 'render_logged_out' );
		$this->assertSame( $level, ob_get_level(), 'render_logged_out() must close its output buffer' );
		$this->assertStringNotContainsString( 'Set new password', $render );
		$_GET = array();
	}

	/**
	 * Call a private method on the portal.
	 *
	 * @param string $method Method name.
	 * @return mixed
	 */
	private function invoke_private( string $method ) {
		$reflection = new ReflectionMethod( $this->portal, $method );
		return $reflection->invoke( $this->portal );
	}
}

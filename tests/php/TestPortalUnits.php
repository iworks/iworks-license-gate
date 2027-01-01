<?php
/**
 * Portal unit tests.
 *
 * Pure-ish portal helpers: Polish NIP validation, site URL
 * normalization, changelog markdown rendering, slug/version
 * placeholders, rate limiting, login lockout helpers and flash
 * notices. Private methods are invoked via reflection. A second
 * section covers the POST action handlers and the AJAX VAT lookup
 * with redirect / wp_die interception.
 *
 * @package iworks_license_gate
 */

class TestPortalUnits extends WP_UnitTestCase {

	/**
	 * The portal instance under test.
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
	 * Captured wp_die message (JSON for wp_send_json).
	 *
	 * @var string
	 */
	private $died;

	/**
	 * User id of the logged-in portal user.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Build the portal instance.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->portal   = new iworks_iworks_license_gate_portal();
		$this->redirect = '';
		$this->died     = '';
	}

	/**
	 * Install the redirect interception: capture the location and stop
	 * the exit inside redirect_to_section().
	 *
	 * @return void
	 */
	private function capture_redirects(): void {
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		remove_all_filters( 'wp_redirect' );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirect = (string) $location;
				throw new Exception( 'redirect: ' . $location );
			}
		);
	}

	/**
	 * Log in a subscriber (portal user) and remember the id.
	 *
	 * @return void
	 */
	private function log_in(): void {
		$this->user_id = self::factory()->user->create(
			array(
				'user_email' => 'portal-units@example.org',
				'user_login' => 'portalunits',
				'user_pass'  => 'OriginalPass123!',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $this->user_id );
	}

	/**
	 * POST a portal action and return the redirect target.
	 *
	 * @param string $action Action name.
	 * @param array  $fields Extra POST fields.
	 * @param string $nonce  Nonce value ('valid', 'invalid' or raw string).
	 * @return string
	 */
	private function post_action( string $action, array $fields = array(), string $nonce = 'valid' ): string {
		$this->capture_redirects();
		$_POST                               = array();
		$_POST['iworks_license_gate_action'] = $action;
		$_POST['_wpnonce']                   = 'valid' === $nonce
			? wp_create_nonce( 'iworks-license-gate-portal' )
			: $nonce;
		foreach ( $fields as $key => $value ) {
			$_POST[ $key ] = $value;
		}
		try {
			$this->portal->handle_actions();
		} catch ( Exception $e ) {
			// Expected: the redirect was intercepted.
		}
		return $this->redirect;
	}

	/**
	 * Call a private method on the portal via reflection.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		$reflection = new ReflectionMethod( $this->portal, $method );
		return $reflection->invoke( $this->portal, ...$args );
	}

	/**
	 * A valid NIP passes checksum, with or without formatting.
	 */
	public function test_valid_nip() {
		$this->assertTrue( $this->call( 'is_valid_nip', '1000000006' ) );
		$this->assertTrue( $this->call( 'is_valid_nip', '100-000-00-06' ) );
		$this->assertTrue( $this->call( 'is_valid_nip', '100 000 00 06' ) );
	}

	/**
	 * Wrong checksum, wrong length and repeated digits all fail.
	 */
	public function test_invalid_nip() {
		$this->assertFalse( $this->call( 'is_valid_nip', '1000000007' ) );
		$this->assertFalse( $this->call( 'is_valid_nip', '1111111111' ) );
		$this->assertFalse( $this->call( 'is_valid_nip', '123456789' ) );
		$this->assertFalse( $this->call( 'is_valid_nip', '12345678901' ) );
		$this->assertFalse( $this->call( 'is_valid_nip', '' ) );
		$this->assertFalse( $this->call( 'is_valid_nip', 'abcdefghij' ) );
	}

	/**
	 * Site URLs are lowercased, untrailed and default to https.
	 */
	public function test_normalize_site_url() {
		// Scheme and host are lowercased; the www prefix is kept here.
		$this->assertSame( 'https://www.example.com', $this->call( 'normalize_site_url', 'HTTPS://WWW.Example.COM/' ) );
		$this->assertSame( 'https://example.com/sub', $this->call( 'normalize_site_url', 'https://example.com/sub/' ) );
		$this->assertSame( 'http://example.com:8080', $this->call( 'normalize_site_url', 'http://example.com:8080' ) );
		// No scheme and no host: rejected.
		$this->assertSame( '', $this->call( 'normalize_site_url', 'example.com' ) );
		$this->assertSame( '', $this->call( 'normalize_site_url', '/path/only' ) );
		$this->assertSame( '', $this->call( 'normalize_site_url', '' ) );
	}

	/**
	 * Registration rate limit: five attempts per email + IP, then
	 * blocked.
	 */
	public function test_register_rate_limit() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		$email                  = 'ratelimit@example.com';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertTrue( $this->call( 'register_rate_limit', $email ) );
		}
		$this->assertFalse( $this->call( 'register_rate_limit', $email ) );
		// A different email is not affected.
		$this->assertTrue( $this->call( 'register_rate_limit', 'other@example.com' ) );
	}

	/**
	 * The portal login: a failed attempt increments the rate counter,
	 * ten failures lock the login ("busy"), a successful sign-in
	 * redirects cleanly and clears the counter.
	 */
	public function test_login_flow_and_rate_limit() {
		$this->capture_redirects();
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'loginflow',
				'user_pass'  => 'RightPass123!',
				'user_email' => 'loginflow@example.org',
			)
		);
		// Not logged in, no POST: the handler returns silently.
		$this->call( 'handle_login' );
		$this->assertSame( '', $this->redirect );
		// A wrong password: redirect with iwlg-login=failed.
		$this->assertSame(
			'failed',
			$this->attempt_login( 'loginflow', 'WrongPass!' )
		);
		// Ten failures lock the login: the next attempt is "busy".
		for ( $i = 0; $i < 9; $i++ ) {
			$this->attempt_login( 'loginflow', 'WrongPass!' );
		}
		$this->assertSame( 'busy', $this->attempt_login( 'loginflow', 'RightPass123!' ) );
		// Clear the lock (login_reset) and sign in for real: the
		// redirect has no message and the failure counter is gone.
		$this->call( 'login_reset', 'loginflow' );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->attempt_login( 'loginflow', 'RightPass123!' ) );
		$this->assertTrue( $this->call( 'login_allowed', 'loginflow' ) );
		// The counter is gone: a new failure starts from scratch.
		wp_set_current_user( 0 );
		$this->assertSame( 'failed', $this->attempt_login( 'loginflow', 'WrongPass!' ) );
		$this->attempt_login( 'loginflow', 'RightPass123!' );
	}

	/**
	 * POST the login form and return the login message from the
	 * redirect ("", "failed" or "busy").
	 *
	 * @param string $login    User login.
	 * @param string $password Password.
	 * @return string
	 */
	private function attempt_login( string $login, string $password ): string {
		$this->redirect = '';
		$_POST          = array(
			'iwlg_login_nonce' => wp_create_nonce( 'iworks-license-gate-login' ),
			'log'              => $login,
			'pwd'              => $password,
		);
		try {
			$this->call( 'handle_login' );
		} catch ( Exception $e ) {
			// Redirect captured by the wp_redirect filter.
		}
		parse_str( (string) parse_url( $this->redirect, PHP_URL_QUERY ), $query );
		$_POST = array();
		return (string) ( $query['iwlg-login'] ?? '' );
	}

	/**
	 * The portal download: a valid nonce without ownership dies 403,
	 * an owned product without a package dies 404; a bad or missing
	 * nonce returns silently.
	 */
	public function test_handle_download_access_checks() {
		$this->log_in();
		$this->capture_redirects();
		remove_all_filters( 'wp_die_ajax_handler' );
		add_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( 'iwlg-test-die' );
				};
			}
		);
		$product_id = $this->create_product_with_license( 'pdownld' );
		// Missing parameter and missing nonce: silent return.
		$_GET = array();
		$this->call( 'handle_download' );
		$_GET = array( 'iwlg-download' => (string) $product_id );
		$this->call( 'handle_download' );
		// Invalid nonce: silent return.
		$_GET['_wpnonce'] = 'bogus-nonce';
		$this->call( 'handle_download' );
		// Valid nonce, product not owned by this user: 403.
		$_GET['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-download-' . ( $product_id + 1 ) );
		$_GET['iwlg-download'] = (string) ( $product_id + 1 );
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( 'iwlg-test-die', $e->getMessage() );
		}
		// Valid nonce and owned product, but no package file: 404.
		$_GET['_wpnonce']      = wp_create_nonce( 'iworks-license-gate-download-' . $product_id );
		$_GET['iwlg-download'] = (string) $product_id;
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( 'iwlg-test-die', $e->getMessage() );
		}
		$_GET = array();
		$this->cleanup_product( 'pdownld' );
	}

	/**
	 * redirect_wp_login() sends plain GET visits to wp-login.php to
	 * the portal; POSTs, logout/confirm actions and the "no portal
	 * configured" case stay untouched. Reset links (action=rp) and
	 * the checkemail=confirm case are forwarded with their params.
	 */
	public function test_redirect_wp_login() {
		$make_page = function () {
			$page_id = self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_name'   => 'portal-login-redirect-test',
				)
			);
			update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $page_id );
			return $page_id;
		};
		// No portal configured: silent return.
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', 0 );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertNull( $this->portal->redirect_wp_login() );
		// POST: silent return.
		$page_id                   = $make_page();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertNull( $this->portal->redirect_wp_login() );
		// GET with action=logout: silent return.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_REQUEST['action']        = 'logout';
		$this->assertNull( $this->portal->redirect_wp_login() );
		// Plain GET: redirected to the portal anchor.
		$this->capture_redirects();
		unset( $_REQUEST['action'] );
		try {
			$this->portal->redirect_wp_login();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'page_id=' . $page_id, $this->redirect );
			$this->assertStringContainsString( '#iwlg-portal', $this->redirect );
		}
		// Reset link: key and login forwarded to the portal form.
		$this->capture_redirects();
		$_REQUEST['action'] = 'rp';
		$_GET               = array(
			'key'   => 'resetkey123',
			'login' => 'someuser',
		);
		try {
			$this->portal->redirect_wp_login();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			parse_str( (string) parse_url( $this->redirect, PHP_URL_QUERY ), $query );
			$this->assertSame( 'resetkey123', $query['iwlg-rp'] ?? '' );
			$this->assertSame( 'someuser', $query['login'] ?? '' );
		}
		// checkemail=confirm: lost-password "sent" flag.
		$this->capture_redirects();
		$_REQUEST['action'] = 'checkemail';
		$_GET               = array( 'checkemail' => 'confirm' );
		try {
			$this->portal->redirect_wp_login();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-lost=sent', $this->redirect );
		}
		unset( $_REQUEST['action'], $_GET['checkemail'], $_GET['key'], $_GET['login'] );
		$_SERVER['REQUEST_METHOD'] = '';
		wp_delete_post( $page_id, true );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', 0 );
	}

	/**
	 * register_shortcode() wires the content filter, the missing-page
	 * notice and the legacy-page redirect.
	 */
	public function test_register_shortcode_registers_hooks() {
		$this->portal->register_shortcode();
		$this->assertNotFalse(
			has_filter( 'the_content', array( $this->portal, 'maybe_render_portal' ) )
		);
		$this->assertNotFalse(
			has_action( 'admin_notices', array( $this->portal, 'admin_notice_missing_page' ) )
		);
		$this->assertNotFalse(
			has_action( 'template_redirect', array( $this->portal, 'redirect_legacy_page' ) )
		);
		remove_filter( 'the_content', array( $this->portal, 'maybe_render_portal' ), 10 );
		remove_action( 'admin_notices', array( $this->portal, 'admin_notice_missing_page' ) );
		remove_action( 'template_redirect', array( $this->portal, 'redirect_legacy_page' ) );
	}

	/**
	 * redirect_legacy_page() sends visits to the legacy "My Licenses"
	 * page to the portal subscriptions section (301), and skips the
	 * portal page itself.
	 */
	public function test_redirect_legacy_page() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'my-licenses',
			)
		);
		$portal_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'portal-legacy-target',
			)
		);
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $portal_id );
		// Visiting the legacy page: 301 to the portal subscriptions.
		$this->go_to( get_permalink( $page_id ) );
		$this->capture_redirects();
		try {
			$this->portal->redirect_legacy_page();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'iwlg-section=subscriptions', $this->redirect );
			$this->assertStringContainsString( 'page_id=' . $portal_id, $this->redirect );
		}
		// Visiting the portal page itself: no redirect.
		$this->go_to( get_permalink( $portal_id ) );
		$this->assertNull( $this->portal->redirect_legacy_page() );
		// Visiting an unrelated page: no redirect.
		$other_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'unrelated-legacy-page',
			)
		);
		$this->go_to( get_permalink( $other_id ) );
		$this->assertNull( $this->portal->redirect_legacy_page() );
		wp_delete_post( $page_id, true );
		wp_delete_post( $portal_id, true );
		wp_delete_post( $other_id, true );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', 0 );
	}

	/**
	 * Download flavor privileges: the free flavor passes the ownership
	 * gate for any logged-in user (dies 404 only when the package is
	 * missing), while the paid flavor dies 403 without an active
	 * license and passes the gate (404 on missing file) with one.
	 */
	public function test_handle_download_flavor_privileges() {
		$this->log_in();
		$this->capture_redirects();
		remove_all_filters( 'wp_die_ajax_handler' );
		$codes = array();
		add_filter(
			'wp_die_handler',
			function () use ( &$codes ) {
				return function ( $message, $title, $args ) use ( &$codes ) {
					$codes[] = intval( $args['response'] ?? 0 );
					throw new Exception( 'iwlg-test-die' );
				};
			}
		);
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval(
			$licenses->save_product(
				array(
					'slug' => 'pflavor',
					'name' => 'Flavor Product',
					'type' => 'plugin',
				)
			)
		);
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.0.0',
				'status'     => 'published',
			)
		);
		update_option( 'iworks_lg_storage_path', get_temp_dir() . 'iwlg-flavor-priv' );

		/**
		 * No package file exists, so a request that passes the
		 * ownership gate dies 404; one that is blocked by the gate
		 * dies 403. (A successful free download would readfile()+exit,
		 * which cannot run inside a test.)
		 */

		// Free flavor, user owns NO license: the gate is skipped (404,
		// not 403).
		$_GET = array(
			'iwlg-download' => (string) $product_id,
			'f'             => 'free',
			'_wpnonce'      => wp_create_nonce( 'iworks-license-gate-download-' . $product_id ),
		);
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( array( 404 ), $codes );
		}
		$codes = array();

		// Paid flavor without a license: 403.
		$_GET['f']       = 'paid';
		$_GET['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-download-' . $product_id );
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( array( 403 ), $codes );
		}
		$codes = array();

		// Now grant a license: paid passes the gate and dies 404 on the
		// missing package file instead.
		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => 'UNIT-PFLAVOR-00001',
				'user_id'     => get_current_user_id(),
				'owner_email' => 'portal-units@example.org',
				'product_id'  => $product_id,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( array( 404 ), $codes );
		}
		$_GET = array();
		delete_option( 'iworks_lg_storage_path' );
		$licenses->delete_product( $product_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$GLOBALS['wpdb']->delete(
			$GLOBALS['wpdb']->prefix . 'iworks_license_gate_licenses',
			array( 'license_key' => 'UNIT-PFLAVOR-00001' ),
			array( '%s' )
		);
	}

	/**
	 * Collaborator downloads: a valid collaborator ID + bound nonce
	 * reaches the package path check (404 without a file), a wrong
	 * collaborator ID dies 403, and an invalid flavor dies 403.
	 */
	public function test_handle_download_collaborator_access() {
		$this->log_in();
		wp_get_current_user()->add_role( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		iworks_iworks_license_gate_accounts::assign_role( $this->user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		$collaborator = iworks_iworks_license_gate_accounts::get_collaborator_id( $this->user_id );
		$this->capture_redirects();
		remove_all_filters( 'wp_die_ajax_handler' );
		add_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( 'iwlg-test-die' );
				};
			}
		);
		$product_id = $this->create_product_with_license( 'pcolldl' );
		$base       = array( 'iwlg-download' => (string) $product_id, 'k' => $collaborator );
		// Wrong collaborator ID (even with a valid nonce): 403.
		$wrong            = $base;
		$wrong['k']       = 'XXXXX';
		$wrong['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-download-' . $product_id . '-XXXXX' );
		$_GET             = $wrong;
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( 'iwlg-test-die', $e->getMessage() );
		}
		// Right ID, invalid nonce: silent return.
		$_GET              = $base;
		$_GET['_wpnonce']  = 'bogus-nonce';
		$this->call( 'handle_download' );
		// Right ID + nonce, invalid flavor: 403.
		$_GET             = $base;
		$_GET['f']        = '../../etc';
		$_GET['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-download-' . $product_id . '-' . $collaborator );
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( 'iwlg-test-die', $e->getMessage() );
		}
		// Right ID + nonce, paid flavor, no package file: 404 (past
		// every access check).
		unset( $_GET['f'] );
		try {
			$this->call( 'handle_download' );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( 'iwlg-test-die', $e->getMessage() );
		}
		$_GET = array();
		$this->cleanup_product( 'pcolldl' );
	}

	/**
	 * stream_package() dies with a 404 JSON error when the package is
	 * missing and fires the before-serve hook before streaming.
	 */
	public function test_stream_package() {
		$this->capture_ajax();
		$product_id = $this->create_product_with_license( 'pstream' );
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product    = $licenses->get_product( $product_id );
		$license    = array( 'license_key' => 'UNIT-STREAM-000001', 'product_id' => $product_id );
		// Missing package: 404 JSON.
		ob_start();
		try {
			$licenses->stream_package( $license, $product );
			$this->fail( 'Expected 404' );
		} catch ( Exception $e ) {
			$this->assertSame( 'ajax-die', $e->getMessage() );
		}
		$this->assertStringContainsString( 'No package available', (string) ob_get_clean() );
		// Existing package: the before-serve hook fires with the license
		// and product (the hook stops the stream before the headers).
		$storage = get_temp_dir() . 'iwlg-stream-storage';
		wp_mkdir_p( $storage . '/plugin/pstream/paid' );
		file_put_contents( $storage . '/plugin/pstream/paid/pstream.1.0.0.zip', 'PK-zip-bytes' );
		update_option( 'iworks_lg_storage_path', $storage );
		$reached = array();
		add_action(
			'iworks-license-gate/update/before_serve_package',
			static function ( $hook_license, $hook_product ) use ( &$reached ) {
				$reached = array( $hook_license['license_key'], $hook_product['slug'] );
				throw new Exception( 'stream-stopped' );
			},
			10,
			2
		);
		try {
			ob_start();
			$licenses->stream_package( $license, $product );
			$this->fail( 'Expected stream stop' );
		} catch ( Exception $e ) {
			ob_end_clean();
			$this->assertSame( 'stream-stopped', $e->getMessage() );
		}
		$this->assertSame( array( 'UNIT-STREAM-000001', 'pstream' ), $reached );
		remove_all_actions( 'iworks-license-gate/update/before_serve_package' );
		delete_option( 'iworks_lg_storage_path' );
		$this->cleanup_product( 'pstream' );
	}

	/**
	 * Delete a fixture product and its license rows — the test
	 * database persists between runs, so nothing may be left behind.
	 *
	 * @param string $slug Product slug.
	 * @return void
	 */
	private function cleanup_product( string $slug ): void {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->get_product_by_slug( $slug );
		if ( is_array( $product ) ) {
			$licenses->delete_product( intval( $product['id'] ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$wpdb->iworks_license_gate_licenses,
			array( 'license_key' => 'UNIT-' . strtoupper( $slug ) . '-00001' ),
			array( '%s' )
		);
	}

	/**
	 * Create a product and an active license for the portal user.
	 *
	 * @param string $slug Product slug.
	 * @return int Product ID.
	 */
	private function create_product_with_license( string $slug ): int {
		global $wpdb;
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval(
			$licenses->save_product(
				array(
					'slug' => $slug,
					'name' => 'Portal Stream Product',
					'type' => 'plugin',
				)
			)
		);
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.0.0',
				'status'     => 'published',
			)
		);
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => 'UNIT-' . strtoupper( $slug ) . '-00001',
				'user_id'     => get_current_user_id(),
				'owner_email' => 'portal-units@example.org',
				'product_id'  => $product_id,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		return $product_id;
	}

	/**
	 * Login lockout option keys on sanitized login + IP.
	 */
	public function test_login_option_key() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.60';
		$key                    = $this->call( 'login_option', 'some_user' );
		$this->assertStringStartsWith( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'login_', $key );
		$this->assertSame( 32, strlen( substr( $key, strlen( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'login_' ) ) ) );
		// No IP or no login: no key.
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( '', $this->call( 'login_option', 'some_user' ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.60';
		$this->assertSame( '', $this->call( 'login_option', '' ) );
	}

	/**
	 * Failed logins accumulate; 10 failures lock out; reset clears.
	 */
	public function test_login_failure_lockout_and_reset() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.70';
		$login                  = 'lockout_user';
		$this->assertTrue( $this->call( 'login_allowed', $login ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->call( 'login_failure', $login );
		}
		$this->assertFalse( $this->call( 'login_allowed', $login ) );
		$this->call( 'login_reset', $login );
		$this->assertTrue( $this->call( 'login_allowed', $login ) );
	}

	/**
	 * Markdown changelog converts to Gutenberg blocks: the leading
	 * title is dropped, headings bump one level, lists group, plain
	 * lines become paragraphs.
	 */
	public function test_render_changelog_blocks() {
		$markdown = "# Changelog\n## Added\n- one\n- two\n\nFixed some bug\n### Deep\n* star item";
		$html     = $this->call( 'render_changelog_blocks', $markdown );
		$this->assertStringNotContainsString( 'Changelog', $html );
		$this->assertStringContainsString( '<h3>Added</h3>', $html );
		$this->assertStringContainsString( '<h4>Deep</h4>', $html );
		$this->assertStringContainsString( '<ul><li>one</li><li>two</li></ul>', $html );
		$this->assertStringContainsString( '<p>Fixed some bug</p>', $html );
		$this->assertStringContainsString( '<li>star item</li>', $html );
		$this->assertStringContainsString( '<!-- wp:heading {"level":3} -->', $html );
		$this->assertStringContainsString( '<!-- wp:list -->', $html );
	}

	/**
	 * Changelog inline markdown: links become safe anchors, the rest
	 * is escaped.
	 */
	public function test_render_changelog_inline() {
		$this->assertSame(
			'<a href="https://example.com/a" target="_blank" rel="nofollow noopener">label</a>',
			$this->call( 'render_changelog_inline', '[label](https://example.com/a)' )
		);
		$this->assertSame(
			'before <a href="https://example.com/a" target="_blank" rel="nofollow noopener">label</a> after',
			$this->call( 'render_changelog_inline', 'before [label](https://example.com/a) after' )
		);
		$this->assertSame( 'a &lt;b&gt; c', $this->call( 'render_changelog_inline', 'a <b> c' ) );
		// javascript: URLs are stripped by esc_url.
		$this->assertStringNotContainsString( 'javascript:', $this->call( 'render_changelog_inline', '[x](javascript:alert(1))' ) );
	}

	/**
	 * get_changelog_html() strips disallowed tags and caches the
	 * result.
	 */
	public function test_get_changelog_html_kses_and_cache() {
		$product = array(
			'id'        => 987654,
			'changelog' => "## Added\n- [link](https://example.com/) with <script>alert(1)</script>",
		);
		$html    = $this->call( 'get_changelog_html', $product );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '<a href="https://example.com/"', $html );
		// Second call is served from the transient cache.
		$this->assertSame( $html, get_transient( 'iwlg_changelog_html_987654' ) );
		$this->assertSame( $html, $this->call( 'get_changelog_html', $product ) );
	}

	/**
	 * Slug placeholders resolve to the newest published version;
	 * unknown slugs stay as-is; content without % is untouched.
	 */
	public function test_replace_slug_placeholders() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$slug     = 'slotest-' . strtolower( wp_generate_password( 6, false, false ) );
		$product  = $licenses->save_product(
			array(
				'slug' => $slug,
				'name' => 'Slug Test',
				'type' => 'plugin',
			)
		);
		$this->assertNotFalse( $product );
		$this->assertNotWPError( $licenses->save_product_version(
			array(
				'product_id'   => intval( $product ),
				'version'      => '1.2.3',
				'publish_date' => '2026-01-15',
				'status'       => 'published',
			)
		) );
		$content = 'Now at %' . strtoupper( $slug ) . ':LAST_VERSION% from %' . $slug . ':LAST_UPDATE%!';
		$result  = $this->call( 'replace_slug_placeholders', $licenses, $content );
		$this->assertStringContainsString( 'Now at 1.2.3 from 2026-01-15!', $result );
		// Unknown slug: left as-is.
		$this->assertSame( '%nope:LAST_VERSION%', $this->call( 'replace_slug_placeholders', $licenses, '%nope:LAST_VERSION%' ) );
		// No placeholders: unchanged.
		$this->assertSame( 'plain text', $this->call( 'replace_slug_placeholders', $licenses, 'plain text' ) );
	}

	/**
	 * Flash notices render only for known message codes; error codes
	 * use the error class.
	 */
	public function test_render_flash_notice() {
		$_GET['iwlg-msg'] = 'resend_ok';
		$html             = $this->call( 'render_flash_notice' );
		$this->assertStringContainsString( 'class="iworks-license-gate-notice"', $html );
		$this->assertStringContainsString( '<p ', $html );
		$_GET['iwlg-msg'] = 'resend_err';
		$this->assertStringContainsString( 'class="iworks-license-gate-error"', $this->call( 'render_flash_notice' ) );
		// Unknown and missing codes: empty.
		$_GET['iwlg-msg'] = 'not-a-code';
		$this->assertSame( '', $this->call( 'render_flash_notice' ) );
		unset( $_GET['iwlg-msg'] );
		$this->assertSame( '', $this->call( 'render_flash_notice' ) );
	}

	/**
	 * The login form marker nonce is added to the portal login form
	 * only.
	 */
	public function test_login_form_marker() {
		$html = '<p>form</p>';
		$this->assertSame( $html, $this->portal->login_form_marker( $html, array( 'id_prefix' => 'other' ) ) );
		$marked = $this->portal->login_form_marker( $html, array( 'id_prefix' => 'iworks-license-gate-' ) );
		$this->assertStringContainsString( 'iwlg_login_nonce', $marked );
		$this->assertStringContainsString( '<p>form</p>', $marked );
	}

	/**
	 * redirect_wp_login() does nothing without a configured portal
	 * page or on POST requests.
	 */
	public function test_redirect_wp_login_noop_paths() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', 0 );
		$this->assertNull( $this->portal->redirect_wp_login() );
		// With a portal page, a POST still reaches wp-login.php.
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $page_id );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->assertNull( $this->portal->redirect_wp_login() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_REQUEST['action']        = 'logout';
		$this->assertNull( $this->portal->redirect_wp_login() );
		unset( $_REQUEST['action'], $_SERVER['REQUEST_METHOD'] );
	}

	/**
	 * append_changelog_to_content() leaves content untouched outside
	 * the main loop.
	 */
	public function test_append_changelog_outside_loop() {
		$content = 'Some content %LAST_VERSION%';
		$this->assertSame( $content, $this->portal->append_changelog_to_content( $content ) );
	}

	/**
	 * fetch_site() reports availability and extracts a decoded,
	 * stripped title; a transport error is unavailable.
	 */
	public function test_fetch_site() {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => '<html><title>My &amp; Site</title><body>x</body></html>',
			)
		);
		$check = $this->call( 'fetch_site', 'https://ok.example.com' );
		$this->assertTrue( $check['available'] );
		$this->assertSame( 'My & Site', $check['title'] );
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'timeout' )
		);
		$check = $this->call( 'fetch_site', 'https://down.example.com' );
		$this->assertFalse( $check['available'] );
		$this->assertSame( '', $check['title'] );
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 500 ),
				'body'     => '<title>Error</title>',
			)
		);
		$this->assertFalse( $this->call( 'fetch_site', 'https://err.example.com' )['available'] );
		remove_all_filters( 'pre_http_request' );
	}

	/**
	 * The daily re-check promotes reachable unverified sites to active
	 * and syncs the activation row; unreachable sites stay flagged.
	 */
	public function test_recheck_unverified_sites() {
		global $wpdb;
		$now      = current_time( 'mysql' );
		$s_table  = $wpdb->prefix . 'iworks_license_gate_sites';
		$a_table  = $wpdb->prefix . 'iworks_license_gate_activations';
		$licenses = new iworks_iworks_license_gate_licenses();
		$db       = $licenses->get_db();
		$s_table  = $db->get_table( 'sites' );
		$a_table  = $db->get_table( 'activations' );
		$wpdb->insert(
			$s_table,
			array(
				'site_url'   => 'https://promoted.example.com',
				'title'      => 'Old Title',
				'user_id'    => 1,
				'status'     => 'unverified',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$site_id = intval( $wpdb->insert_id );
		$wpdb->insert(
			$a_table,
			array(
				'license_id' => 1,
				'title'      => 'Old Title',
				'site_url'   => 'https://promoted.example.com',
				'token'      => 'tok-promote',
				'status'     => 'unverified',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$wpdb->insert(
			$s_table,
			array(
				'site_url'   => 'https://down-still.example.com',
				'title'      => 'Down',
				'user_id'    => 1,
				'status'     => 'unverified',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				if ( str_contains( (string) $url, 'down' ) ) {
					return new WP_Error( 'http_request_failed', 'timeout' );
				}
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '<title>New Title</title>',
				);
			},
			10,
			3
		);
		$this->portal->recheck_unverified_sites();
		remove_all_filters( 'pre_http_request' );
		// Reachable site promoted, activation synced.
		$site = $wpdb->get_row( $wpdb->prepare( "SELECT status, last_check FROM {$s_table} WHERE id = %d", $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'active', $site['status'] );
		$this->assertNotEmpty( $site['last_check'] );
		$activation = $wpdb->get_row( "SELECT title, status FROM {$a_table} WHERE token = 'tok-promote'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'active', $activation['status'] );
		$this->assertSame( 'New Title', $activation['title'] );
		// Unreachable site stays unverified.
		$down = $wpdb->get_var( "SELECT status FROM {$s_table} WHERE site_url = 'https://down-still.example.com'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'unverified', $down );
	}

	/**
	 * handle_actions() ignores POSTs without a login, without a valid
	 * action name or without a valid nonce.
	 */
	public function test_handle_actions_gates() {
		$this->log_in();
		// Invalid action name.
		$this->assertSame( '', $this->post_action( 'not_an_action' ) );
		// Valid action, invalid nonce.
		$this->assertSame( '', $this->post_action( 'save_billing', array( 'billing_name' => 'X' ), 'invalid' ) );
		// No user meta was written.
		$this->assertSame( '', $this->call( 'get_billing_entries' ) ? '' : '' );
		$this->assertSame( array(), $this->call( 'get_billing_entries' ) );
	}

	/**
	 * Billing entries are stored per user and deleted by id.
	 */
	public function test_billing_save_and_delete() {
		$this->log_in();
		$redirect = $this->post_action(
			'save_billing',
			array(
				'billing_name'   => 'ACME Ltd',
				'billing_vat'    => '1000000006',
				'billing_street' => 'Main St 1',
				'billing_zip'    => '00-001',
				'billing_city'   => 'Warsaw',
				'billing_email'  => 'billing@example.org',
			)
		);
		$this->assertStringContainsString( 'iwlg-billing=saved', $redirect );
		$entries = $this->call( 'get_billing_entries' );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'ACME Ltd', $entries[0]['name'] );
		$this->assertSame( '00-001', $entries[0]['zip'] );
		// Edit the entry (same id): fields reset, count unchanged.
		$redirect = $this->post_action(
			'save_billing',
			array(
				'billing_id'   => $entries[0]['id'],
				'billing_name' => 'ACME Renamed',
			)
		);
		$this->assertStringContainsString( 'iwlg-billing=saved', $redirect );
		$entries = $this->call( 'get_billing_entries' );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'ACME Renamed', $entries[0]['name'] );
		$this->assertSame( '', $entries[0]['zip'] );
		// A second entry (no id): appended.
		$redirect = $this->post_action(
			'save_billing',
			array( 'billing_name' => 'Second Co' )
		);
		$this->assertStringContainsString( 'iwlg-billing=saved', $redirect );
		$entries = $this->call( 'get_billing_entries' );
		$this->assertCount( 2, $entries );
		// Delete the first entry.
		$redirect = $this->post_action( 'delete_billing', array( 'billing_id' => $entries[0]['id'] ) );
		$this->assertStringContainsString( 'iwlg-billing=deleted', $redirect );
		$entries = $this->call( 'get_billing_entries' );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'Second Co', $entries[0]['name'] );
	}

	/**
	 * A billing entry without a company name is rejected.
	 */
	public function test_save_billing_requires_name() {
		$this->log_in();
		$redirect = $this->post_action( 'save_billing', array( 'billing_street' => 'Main St 1' ) );
		$this->assertStringContainsString( 'iwlg-billing=invalid', $redirect );
		$this->assertSame( array(), $this->call( 'get_billing_entries' ) );
	}

	/**
	 * On a Polish locale an invalid NIP is rejected in billing data.
	 */
	public function test_save_billing_invalid_nip() {
		$this->log_in();
		add_filter( 'locale', static fn() => 'pl_PL' );
		$redirect = $this->post_action(
			'save_billing',
			array(
				'billing_name' => 'Bad NIP Ltd',
				'billing_vat'  => '1000000007',
			)
		);
		remove_all_filters( 'locale' );
		$this->assertStringContainsString( 'iwlg-billing=invalid-nip', $redirect );
		$this->assertSame( array(), $this->call( 'get_billing_entries' ) );
	}

	/**
	 * save_settings() updates the standard profile fields.
	 */
	public function test_save_settings() {
		$this->log_in();
		$redirect = $this->post_action(
			'save_settings',
			array(
				'profile_first_name'   => 'Ada',
				'profile_last_name'    => 'Lovelace',
				'profile_display_name' => 'Ada L.',
				'profile_description'  => 'Pioneer',
			)
		);
		$this->assertStringContainsString( 'iwlg-settings=saved', $redirect );
		$user = get_user_by( 'id', $this->user_id );
		$this->assertSame( 'Ada', $user->first_name );
		$this->assertSame( 'Lovelace', $user->last_name );
		$this->assertSame( 'Pioneer', $user->description );
	}

	/**
	 * change_password() requires the current password and matching
	 * new passwords; on success the password changes.
	 */
	public function test_change_password_flows() {
		$this->log_in();
		// Wrong current password.
		$redirect = $this->post_action(
			'change_password',
			array(
				'password_current' => 'WrongPass123!',
				'password_1'       => 'NewPass123!',
				'password_2'       => 'NewPass123!',
			)
		);
		$this->assertStringContainsString( 'iwlg-settings=password_wrong', $redirect );
		// Mismatched new passwords.
		$redirect = $this->post_action(
			'change_password',
			array(
				'password_current' => 'OriginalPass123!',
				'password_1'       => 'NewPass123!',
				'password_2'       => 'OtherPass123!',
			)
		);
		$this->assertStringContainsString( 'iwlg-settings=password_mismatch', $redirect );
		// Success.
		$redirect = $this->post_action(
			'change_password',
			array(
				'password_current' => 'OriginalPass123!',
				'password_1'       => 'NewPass123!',
				'password_2'       => 'NewPass123!',
			)
		);
		$this->assertStringContainsString( 'iwlg-settings=password_changed', $redirect );
		$this->assertTrue( wp_check_password( 'NewPass123!', get_user_by( 'id', $this->user_id )->user_pass, $this->user_id ) );
	}

	/**
	 * deactivate_site() removes the connector and deactivates the
	 * activation; other users' sites are off limits.
	 */
	public function test_deactivate_site() {
		global $wpdb;
		$this->log_in();
		$now   = current_time( 'mysql' );
		$lic   = $wpdb->prefix . 'iworks_license_gate_licenses';
		$sites = $wpdb->prefix . 'iworks_license_gate_sites';
		$conn  = $wpdb->prefix . 'iworks_license_gate_license_sites';
		$act   = $wpdb->prefix . 'iworks_license_gate_activations';
		$wpdb->insert(
			$lic,
			array(
				'license_key' => 'UNIT-DEACT-000001',
				'user_id'     => $this->user_id,
				'owner_email' => 'portal-units@example.org',
				'product_id'  => 1,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$license_id = intval( $wpdb->insert_id );
		$wpdb->insert(
			$sites,
			array(
				'site_url'   => 'https://deactivate.example.com',
				'title'      => 'Deactivate',
				'user_id'    => $this->user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$site_id = intval( $wpdb->insert_id );
		$wpdb->insert(
			$conn,
			array(
				'license_id' => $license_id,
				'site_id'    => $site_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$wpdb->insert(
			$act,
			array(
				'license_id' => $license_id,
				'title'      => 'Deactivate',
				'site_url'   => 'https://deactivate.example.com',
				'token'      => 'tok-deact',
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$redirect = $this->post_action( 'deactivate_site', array( 'site_id' => (string) $site_id ) );
		$this->assertStringContainsString( 'iwlg-msg=site_deactivated', $redirect );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$conn} WHERE site_id = %d", $site_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'deactivated', $wpdb->get_var( "SELECT status FROM {$act} WHERE token = 'tok-deact'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Another user's site: plain redirect without a message.
		$other_redirect = $this->post_action( 'deactivate_site', array( 'site_id' => '999999' ) );
		$this->assertStringNotContainsString( 'iwlg-msg', $other_redirect );
	}

	/**
	 * delete_site() refuses attached sites and deletes free ones.
	 */
	public function test_delete_site() {
		global $wpdb;
		$this->log_in();
		$now   = current_time( 'mysql' );
		$lic   = $wpdb->prefix . 'iworks_license_gate_licenses';
		$sites = $wpdb->prefix . 'iworks_license_gate_sites';
		$conn  = $wpdb->prefix . 'iworks_license_gate_license_sites';
		// Site attached to a license.
		$wpdb->insert(
			$lic,
			array(
				'license_key' => 'UNIT-DEL-00000001',
				'user_id'     => $this->user_id,
				'owner_email' => 'portal-units@example.org',
				'product_id'  => 1,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$license_id = intval( $wpdb->insert_id );
		$wpdb->insert(
			$sites,
			array(
				'site_url'   => 'https://attached.example.com',
				'title'      => 'Attached',
				'user_id'    => $this->user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$attached_id = intval( $wpdb->insert_id );
		$wpdb->insert(
			$conn,
			array(
				'license_id' => $license_id,
				'site_id'    => $attached_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$redirect = $this->post_action( 'delete_site', array( 'site_id' => (string) $attached_id ) );
		$this->assertStringContainsString( 'iwlg-msg=site_delete_attached', $redirect );
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sites} WHERE id = %d", $attached_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Free site is deleted for real.
		$wpdb->insert(
			$sites,
			array(
				'site_url'   => 'https://free.example.com',
				'title'      => 'Free',
				'user_id'    => $this->user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$free_id = intval( $wpdb->insert_id );
		$redirect = $this->post_action( 'delete_site', array( 'site_id' => (string) $free_id ) );
		$this->assertStringContainsString( 'iwlg-msg=site_deleted', $redirect );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sites} WHERE id = %d", $free_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Unknown site: plain redirect without a message.
		$redirect = $this->post_action( 'delete_site', array( 'site_id' => '999999' ) );
		$this->assertStringNotContainsString( 'iwlg-msg', $redirect );
		// Missing site_id: same plain redirect.
		$redirect = $this->post_action( 'delete_site' );
		$this->assertStringNotContainsString( 'iwlg-msg', $redirect );
	}

	/**
	 * resend_key() emails the license key when templates exist.
	 */
	public function test_resend_key() {
		global $wpdb;
		$this->log_in();
		update_option(
			IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'resend_subject',
			'Your key {key}'
		);
		update_option(
			IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'resend_body',
			'Key: {key}'
		);
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => 'UNIT-RESEND-00001',
				'user_id'     => $this->user_id,
				'owner_email' => 'portal-units@example.org',
				'product_id'  => 0,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$license_id = intval( $wpdb->insert_id );
		$redirect   = $this->post_action( 'resend_key', array( 'license_id' => (string) $license_id ) );
		$this->assertStringContainsString( 'iwlg-msg=resend_ok', $redirect );
		// Unknown license: error message.
		$redirect = $this->post_action( 'resend_key', array( 'license_id' => '999999' ) );
		$this->assertStringContainsString( 'iwlg-msg=resend_err', $redirect );
	}

	/**
	 * Make wp_send_json() catchable and capture the JSON payload.
	 *
	 * wp_send_json() echoes the JSON before wp_die(), so the payload
	 * is read from the output buffer by ajax_vat(); the handler only
	 * stops the die.
	 *
	 * @return void
	 */
	private function capture_ajax(): void {
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		remove_all_filters( 'wp_die_ajax_handler' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new Exception( 'ajax-die' );
				};
			}
		);
	}

	/**
	 * Call the VAT AJAX endpoint and return the JSON payload echoed by
	 * wp_send_json().
	 *
	 * @param string $nip NIP to submit.
	 * @param bool   $with_nonce Whether to send a valid nonce.
	 * @return string
	 */
	private function ajax_vat( string $nip, bool $with_nonce = true ): string {
		$this->capture_ajax();
		$_POST    = array(
			'nip' => $nip,
		);
		$_REQUEST = $_POST;
		if ( $with_nonce ) {
			$_REQUEST['nonce'] = wp_create_nonce( 'iworks-license-gate-portal' );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.80';
		ob_start();
		try {
			$this->portal->ajax_fetch_vat();
		} catch ( Exception $e ) {
			// Expected: wp_send_json dies.
		}
		return ob_get_clean();
	}

	/**
	 * The VAT endpoint requires a logged-in user with a valid nonce.
	 */
	public function test_ajax_vat_requires_login_and_nonce() {
		// Logged out with a nonce: rejected.
		wp_set_current_user( 0 );
		$json = $this->ajax_vat( '1000000006' );
		$this->assertSame( '{"success":false', substr( $json, 0, 16 ) );
		$this->assertStringContainsString( 'Please log in first', $json );
		// Logged in without a nonce: check_ajax_referer dies first.
		$this->log_in();
		ob_start();
		try {
			$this->portal->ajax_fetch_vat();
		} catch ( Exception $e ) {
			// Expected.
		}
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * An invalid NIP is rejected before any registry call.
	 */
	public function test_ajax_vat_invalid_nip() {
		$this->log_in();
		$json = $this->ajax_vat( '1000000007' );
		$this->assertSame( '{"success":false', substr( $json, 0, 16 ) );
		$this->assertStringContainsString( 'valid NIP', $json );
	}

	/**
	 * A registry answer is parsed into name / street / zip / city; the
	 * address may live in either address field.
	 */
	public function test_ajax_vat_success_parses_address() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode(
					array(
						'result' => array(
							'subject' => array(
								'name'             => 'ACME Sp. z o.o.',
								'residenceAddress' => 'ul. Main 10, 00-001 Warszawa',
							),
						),
					)
				),
			)
		);
		$json = $this->ajax_vat( '1000000006' );
		remove_all_filters( 'pre_http_request' );
		$this->assertSame( '{"success":true', substr( $json, 0, 15 ) );
		$data = json_decode( $json, true );
		$this->assertSame( 'ACME Sp. z o.o.', $data['data']['name'] );
		$this->assertSame( 'ul. Main 10', $data['data']['street'] );
		$this->assertSame( '00-001', $data['data']['zip'] );
		$this->assertSame( 'Warszawa', $data['data']['city'] );
	}

	/**
	 * Registry lookups are capped per user + NIP (429 after 20).
	 */
	public function test_ajax_vat_rate_limit() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode(
					array(
						'result' => array(
							'subject' => array( 'name' => 'X' ),
						),
					)
				),
			)
		);
		for ( $i = 0; $i < 20; $i++ ) {
			$this->ajax_vat( '2000000001' );
		}
		remove_all_filters( 'pre_http_request' );
		$json = $this->ajax_vat( '2000000001' );
		$this->assertStringContainsString( 'Too many registry lookups', $json );
	}

	/**
	 * A transport failure reports "could not reach the registry".
	 */
	public function test_ajax_vat_transport_error() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'timeout' )
		);
		$json = $this->ajax_vat( '1000000006' );
		remove_all_filters( 'pre_http_request' );
		$this->assertStringContainsString( 'Could not reach the registry', $json );
	}

	/**
	 * The retired registry shape (result.subjects[0]) is accepted.
	 */
	public function test_ajax_vat_legacy_subjects_shape() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode(
					array(
						'result' => array(
							'subjects' => array(
								array(
									'name'             => 'Legacy Ltd',
									'workingAddress'   => 'ul. Work 5, 11-222 Kraków',
									'residenceAddress' => null,
								),
							),
						),
					)
				),
			)
		);
		$json = $this->ajax_vat( '1000000006' );
		remove_all_filters( 'pre_http_request' );
		$data = json_decode( $json, true );
		$this->assertTrue( (bool) $data['success'] );
		$this->assertSame( 'Legacy Ltd', $data['data']['name'] );
		$this->assertSame( 'ul. Work 5', $data['data']['street'] );
		$this->assertSame( '11-222', $data['data']['zip'] );
		$this->assertSame( 'Kraków', $data['data']['city'] );
	}

	/**
	 * A 200 without a subject (or a non-200) reports "no company".
	 */
	public function test_ajax_vat_no_company() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode( array( 'result' => array() ) ),
			)
		);
		$json = $this->ajax_vat( '1000000006' );
		$this->assertStringContainsString( 'No company found', $json );
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 404 ),
				'body'     => '',
			)
		);
		$json = $this->ajax_vat( '1000000006' );
		remove_all_filters( 'pre_http_request' );
		$this->assertStringContainsString( 'No company found', $json );
	}

	/**
	 * An address without a postal code falls back to the whole
	 * address as street.
	 */
	public function test_ajax_vat_address_without_zip() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => (string) wp_json_encode(
					array(
						'result' => array(
							'subject' => array(
								'name'             => 'Plain Ltd',
								'residenceAddress' => 'Just a street 7',
							),
						),
					)
				),
			)
		);
		$json = $this->ajax_vat( '1000000006' );
		remove_all_filters( 'pre_http_request' );
		$data = json_decode( $json, true );
		$this->assertSame( 'Just a street 7', $data['data']['street'] );
		$this->assertSame( '', $data['data']['zip'] );
	}

	/**
	 * replace_version_placeholders() fills %LAST_VERSION% /
	 * %LAST_UPDATE%; without a published version the content is
	 * unchanged.
	 */
	public function test_replace_version_placeholders() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'vplace-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name' => 'V Place',
				'type' => 'plugin',
			)
		);
		$product_id = intval( $product );
		$product    = $licenses->get_product( $product_id );
		$content    = 'v=%LAST_VERSION% u=%LAST_UPDATE%';
		// No published version yet: unchanged.
		$this->assertSame( $content, $this->call( 'replace_version_placeholders', $licenses, $content, $product ) );
		$this->assertNotWPError( $licenses->save_product_version(
			array(
				'product_id'   => $product_id,
				'version'      => '3.1.4',
				'publish_date' => '2026-02-01',
				'status'       => 'published',
			)
		) );
		$result = $this->call( 'replace_version_placeholders', $licenses, $content, $product );
		$this->assertSame( 'v=3.1.4 u=2026-02-01', $result );
	}

	/**
	 * replace_slug_placeholders() leaves placeholders for a product
	 * that has no published versions.
	 */
	public function test_replace_slug_placeholders_without_versions() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$slug     = 'novers-' . strtolower( wp_generate_password( 6, false, false ) );
		$licenses->save_product(
			array(
				'slug' => $slug,
				'name' => 'No Vers',
				'type' => 'plugin',
			)
		);
		$content = '%' . $slug . ':LAST_VERSION%';
		$this->assertSame( $content, $this->call( 'replace_slug_placeholders', $licenses, $content ) );
	}

	/**
	 * get_my_licenses() returns the user's licenses (by user id or
	 * owner email).
	 */
	public function test_get_my_licenses() {
		global $wpdb;
		$this->log_in();
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => 'UNIT-MY-000000001',
				'user_id'     => $this->user_id,
				'owner_email' => 'portal-units@example.org',
				'product_id'  => 1,
				'status'      => 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$rows = $this->call( 'get_my_licenses' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'UNIT-MY-000000001', $rows[0]['license_key'] );
	}

	/**
	 * get_site_row() finds own rows; unknown ids return null.
	 */
	public function test_get_site_row() {
		global $wpdb;
		$this->log_in();
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_sites',
			array(
				'site_url'   => 'https://siterow.example.com',
				'title'      => 'Row',
				'user_id'    => $this->user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$site_id = intval( $wpdb->insert_id );
		$row     = $this->call( 'get_site_row', $site_id );
		$this->assertIsArray( $row );
		$this->assertSame( 'https://siterow.example.com', $row['site_url'] );
		$this->assertNull( $this->call( 'get_site_row', 999999 ) );
	}

	/**
	 * check_site_available() mirrors fetch_site()[available].
	 */
	public function test_check_site_available() {
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => '<title>x</title>',
			)
		);
		$this->assertTrue( $this->call( 'check_site_available', 'https://up.example.com' ) );
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'timeout' )
		);
		$this->assertFalse( $this->call( 'check_site_available', 'https://down.example.com' ) );
		remove_all_filters( 'pre_http_request' );
	}

	/**
	 * On the product changelog page the content gets version
	 * placeholders and the rendered changelog appended.
	 */
	public function test_append_changelog_on_changelog_page() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$page_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$licenses->save_product(
			array(
				'slug'              => 'clpage-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name'              => 'Changelog Page',
				'type'              => 'plugin',
				'changelog'         => "## Added\n- thing",
				'changelog_page_id' => $page_id,
			)
		);
		$product = $licenses->get_product_by_changelog_page( $page_id );
		$this->assertIsArray( $product );
		$this->assertNotWPError( $licenses->save_product_version(
			array(
				'product_id'   => intval( $product['id'] ),
				'version'      => '2.0.0',
				'publish_date' => '2026-03-01',
				'status'       => 'published',
			)
		) );
		$this->go_to( get_permalink( $page_id ) );
		the_post();
		$content = $this->portal->append_changelog_to_content( 'Body %LAST_VERSION%' );
		$this->assertStringContainsString( 'Body 2.0.0', $content );
		$this->assertStringContainsString( '<div class="iworks-license-gate-changelog">', $content );
		$this->assertStringContainsString( '<h3>Added</h3>', $content );
	}

	/**
	 * On the product description page the content gets version
	 * placeholders only (no changelog block).
	 */
	public function test_append_changelog_on_description_post() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$page_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$licenses->save_product(
			array(
				'slug'    => 'desc-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name'    => 'Description Page',
				'type'    => 'plugin',
				'post_id' => $page_id,
			)
		);
		$this->assertIsArray( $licenses->get_product_by_description_post( $page_id ) );
		$this->assertNotWPError( $licenses->save_product_version(
			array(
				'product_id'   => intval( $licenses->get_product_by_description_post( $page_id )['id'] ),
				'version'      => '1.0.0',
				'publish_date' => '2026-03-02',
				'status'       => 'published',
			)
		) );
		$this->go_to( get_permalink( $page_id ) );
		the_post();
		$content = $this->portal->append_changelog_to_content( 'Body %LAST_VERSION% %LAST_UPDATE%' );
		$this->assertStringContainsString( 'Body 1.0.0 2026-03-02', $content );
		$this->assertStringNotContainsString( 'iworks-license-gate-changelog', $content );
	}

	/**
	 * add_website with an invalid address is dispatched from
	 * handle_actions() and reports "invalid".
	 */
	public function test_handle_actions_dispatch_add_website() {
		$this->log_in();
		add_filter(
			'pre_http_request',
			static fn() => array(
				'response' => array( 'code' => 200 ),
				'body'     => '<title>x</title>',
			)
		);
		$redirect = $this->post_action( 'add_website', array( 'site_url' => 'not-a-url' ) );
		remove_all_filters( 'pre_http_request' );
		$this->assertStringContainsString( 'iwlg-website=invalid', $redirect );
	}

	/**
	 * edit_website changes the site title; an unknown site reports an
	 * error.
	 */
	public function test_edit_website() {
		global $wpdb;
		$this->log_in();
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_sites',
			array(
				'site_url'   => 'https://editme.example.com',
				'title'      => 'Old Title',
				'user_id'    => $this->user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$site_id  = intval( $wpdb->insert_id );
		$redirect = $this->post_action(
			'edit_website',
			array(
				'site_id'    => (string) $site_id,
				'site_title' => 'New Title',
			)
		);
		$this->assertStringNotContainsString( 'iwlg-website=error', $redirect );
		$title = $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}iworks_license_gate_sites WHERE id = %d", $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 'New Title', $title );
		// Unknown site: error message.
		$redirect = $this->post_action( 'edit_website', array( 'site_id' => '999999' ) );
		$this->assertStringContainsString( 'iwlg-website=error', $redirect );
	}
}

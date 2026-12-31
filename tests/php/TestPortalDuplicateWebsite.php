<?php
/**
 * Portal "add website" duplicate-handling tests.
 *
 * @package Iworks_License_Gate
 */

/**
 * Test that adding the same website twice is handled: the second
 * attempt must not fail and must report "exists" instead of "added".
 */
class TestPortalDuplicateWebsite extends WP_UnitTestCase {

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
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-portal.php';
		$this->portal = new iworks_iworks_license_gate_portal();
		/**
		 * Make the remote site check instant and reachable without
		 * network access.
		 */
		add_filter(
			'pre_http_request',
			function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '<title>Example Site</title>',
				);
			}
		);
		/**
		 * Capture the redirect target; the exception stops the
		 * redirect_to_section() exit so the test can assert on it.
		 */
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirect = $location;
				throw new Exception( 'redirect: ' . $location );
			}
		);
		/**
		 * A logged-in portal user with an active subscription.
		 */
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'portal@example.org',
				'user_login' => 'portaluser',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $user_id );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => 'TEST-KEY-123456',
				'user_id'     => $user_id,
				'owner_email' => 'portal@example.org',
				'product_id'  => 1,
				'status'      => 'active',
				'created_at'  => current_time( 'mysql' ),
				'updated_at'  => current_time( 'mysql' ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'wp_redirect' );
		$_POST = array();
		parent::tear_down();
	}

	/**
	 * POST the add_website action and return the redirect target.
	 *
	 * @param string $url Site URL to submit.
	 * @return string
	 */
	private function add_website( string $url ): string {
		$_POST['iworks_license_gate_action'] = 'add_website';
		$_POST['iwlg_section']               = 'websites';
		$_POST['site_url']                   = $url;
		$_POST['_wpnonce']                   = wp_create_nonce( 'iworks-license-gate-portal' );
		try {
			$this->portal->handle_actions();
		} catch ( Exception $e ) {
			// Expected: the redirect was intercepted.
		}
		return (string) $this->redirect;
	}

	/**
	 * Adding the same website twice: the first attempt says "added",
	 * the second one says "exists" — and there is still only one row.
	 */
	public function test_adding_same_website_twice_reports_exists() {
		$first = $this->add_website( 'https://example.com/' );
		$this->assertStringContainsString( 'iwlg-website=added', $first, 'First add must report the site as added.' );
		$second = $this->add_website( 'https://example.com' );
		$this->assertStringContainsString( 'iwlg-website=exists', $second, 'Second add of the same site must report "exists".' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_sites WHERE user_id = %d", get_current_user_id() ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		$this->assertSame( 1, intval( $count ), 'The same website must not be stored twice.' );
	}

	/**
	 * A different website still reports "added".
	 */
	public function test_different_website_still_reports_added() {
		$this->add_website( 'https://example.com/' );
		$other = $this->add_website( 'https://example.org/' );
		$this->assertStringContainsString( 'iwlg-website=added', $other );
	}

	/**
	 * Editing a website to the URL of another site of the same user
	 * is refused with "exists"; the stored URL is unchanged.
	 */
	public function test_edit_website_rejects_collision() {
		$this->add_website( 'https://example.com/' );
		$this->add_website( 'https://example.org/' );
		$first_id = $this->get_site_id( 'https://example.com' );
		$second_id = $this->get_site_id( 'https://example.org' );
		$this->assertNotSame( 0, $first_id );
		$this->assertNotSame( 0, $second_id );
		$result = $this->edit_website( $second_id, 'Second', 'https://example.com/' );
		$this->assertStringContainsString( 'iwlg-website=exists', $result );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame(
			'https://example.org',
			$wpdb->get_var( $wpdb->prepare( "SELECT site_url FROM {$wpdb->prefix}iworks_license_gate_sites WHERE id = %d", $second_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * Editing with a malformed URL is refused with "invalid".
	 */
	public function test_edit_website_rejects_invalid_url() {
		$this->add_website( 'https://example.com/' );
		$site_id = $this->get_site_id( 'https://example.com' );
		$result  = $this->edit_website( $site_id, 'First', 'not a url' );
		$this->assertStringContainsString( 'iwlg-website=invalid', $result );
	}

	/**
	 * A successful edit updates the site row and keeps the activation
	 * (update API) row in sync with the new URL.
	 */
	public function test_edit_website_updates_site_and_activation() {
		global $wpdb;
		$this->add_website( 'https://example.com/' );
		$site_id = $this->get_site_id( 'https://example.com' );
		// Connect the site to the license of the set-up user: the
		// connector plus the activation row used by the update API.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$license_id = intval(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}iworks_license_gate_licenses WHERE user_id = %d LIMIT 1", get_current_user_id() ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			)
		);
		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_license_sites',
			array(
				'license_id' => $license_id,
				'site_id'    => $site_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_activations',
			array(
				'license_id' => $license_id,
				'site_url'   => 'https://example.com',
				'title'      => 'First',
				'token'      => 'probe-activation-token',
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$result = $this->edit_website( $site_id, 'Renamed Site', 'https://example.org/' );
		$this->assertStringNotContainsString( 'iwlg-website=', $result );
		$s_table = $wpdb->prefix . 'iworks_license_gate_sites';
		$a_table = $wpdb->prefix . 'iworks_license_gate_activations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$s_table} WHERE id = %d", $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 'https://example.org', $row['site_url'] );
		$this->assertSame( 'Renamed Site', $row['title'] );
		// The activation row follows the new URL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame(
			'1',
			(string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$a_table} WHERE site_url = %s", 'https://example.org' ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame(
			'0',
			(string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$a_table} WHERE site_url = %s", 'https://example.com' ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
	}

	/**
	 * POST the edit_website action and return the redirect target.
	 *
	 * @param int    $site_id Site id.
	 * @param string $title   New title.
	 * @param string $url     New URL.
	 * @return string
	 */
	private function edit_website( int $site_id, string $title, string $url ): string {
		$_POST['iworks_license_gate_action'] = 'edit_website';
		$_POST['iwlg_section']               = 'websites';
		$_POST['site_id']                    = (string) $site_id;
		$_POST['site_title']                 = $title;
		$_POST['site_url']                   = $url;
		$_POST['_wpnonce']                   = wp_create_nonce( 'iworks-license-gate-portal' );
		try {
			$this->portal->handle_actions();
		} catch ( Exception $e ) {
			// Expected: the redirect was intercepted.
		}
		return (string) $this->redirect;
	}

	/**
	 * Find a site row id by URL for the current user.
	 *
	 * @param string $url Site URL (normalized, no trailing slash).
	 * @return int
	 */
	private function get_site_id( string $url ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}iworks_license_gate_sites WHERE user_id = %d AND site_url = %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					get_current_user_id(),
					$url
				)
			)
		);
	}
}

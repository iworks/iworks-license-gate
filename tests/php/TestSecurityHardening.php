<?php
/**
 * Portal login rate-limiting and debug-log key masking tests.
 *
 * @package Iworks_License_Gate
 */

/**
 * Security fixes: the portal login locks after repeated failures and
 * the debug log never contains a full license key.
 */
class TestSecurityHardening extends WP_UnitTestCase {

	/**
	 * Ten failed attempts lock the login; the counter resets on
	 * success. Uses the portal's private helpers through reflection.
	 */
	public function test_login_rate_limit_locks_after_ten_failures() {
		$portal = new iworks_iworks_license_gate_portal();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.55';
		$allowed = new ReflectionMethod( $portal, 'login_allowed' );
		$failure = new ReflectionMethod( $portal, 'login_failure' );
		$reset = new ReflectionMethod( $portal, 'login_reset' );
		$this->assertTrue( $allowed->invoke( $portal, 'ratelimit-user' ) );
		for ( $i = 0; $i < 10; $i++ ) {
			$failure->invoke( $portal, 'ratelimit-user' );
		}
		$this->assertFalse( $allowed->invoke( $portal, 'ratelimit-user' ) );
		/**
		 * Another login name and another IP are not affected.
		 */
		$_SERVER['REMOTE_ADDR'] = '203.0.113.56';
		$this->assertTrue( $allowed->invoke( $portal, 'ratelimit-user' ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.55';
		$this->assertTrue( $allowed->invoke( $portal, 'other-user' ) );
		/**
		 * A successful login clears the counter.
		 */
		$reset->invoke( $portal, 'ratelimit-user' );
		$this->assertTrue( $allowed->invoke( $portal, 'ratelimit-user' ) );
	}

	/**
	 * Empty input cannot create a counter (no options-table spray).
	 */
	public function test_login_rate_limit_ignores_empty_login() {
		$portal = new iworks_iworks_license_gate_portal();
		$option = new ReflectionMethod( $portal, 'login_option' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.57';
		$this->assertSame( '', $option->invoke( $portal, '' ) );
		$_SERVER['REMOTE_ADDR'] = '';
		$this->assertSame( '', $option->invoke( $portal, 'some-user' ) );
	}

	/**
	 * The API debug log masks license keys in JSON and query forms.
	 */
	public function test_api_debug_log_masks_keys() {
		$api   = new iworks_iworks_license_gate_api();
		$mask  = new ReflectionMethod( $api, 'mask_secrets' );
		$json  = '{"license_key":"abcd1234567890wxyz","status":"active"}';
		$lines = $mask->invoke( $api, $json );
		$this->assertStringNotContainsString( '1234567890', $lines );
		$this->assertStringContainsString( 'abcd', $lines );
		$this->assertStringContainsString( 'wxyz', $lines );
		$query = 'request: ip=1.2.3.4 key=abcd1234567890wxyz site_url=https://example.org';
		$lines = $mask->invoke( $api, $query );
		$this->assertStringNotContainsString( '1234567890', $lines );
		$this->assertStringContainsString( 'key=abcd', $lines );
		/**
		 * Short values and payment references are left alone.
		 */
		$this->assertSame( 'key=abc', $mask->invoke( $api, 'key=abc' ) );
		$this->assertSame( 'ref=pi_abc123', $mask->invoke( $api, 'ref=pi_abc123' ) );
	}

	/**
	 * The client debug log masks the license key the same way.
	 */
	public function test_client_debug_log_masks_keys() {
		if ( ! class_exists( 'iworks_license_gate_client' ) ) {
			require_once dirname( __DIR__, 2 ) . '/assets/license-gate-client/class-iworks-license-gate-client.php';
		}
		$ref  = new ReflectionClass( 'iworks_license_gate_client' );
		$api  = $ref->newInstanceWithoutConstructor();
		$mask = new ReflectionMethod( $api, 'mask_secrets' );
		$line  = 'check: key=abcd1234567890wxyz answer=active';
		$lines = $mask->invoke( $api, $line );
		$this->assertStringNotContainsString( '1234567890', $lines );
		$this->assertStringContainsString( 'key=abcd', $lines );
		$this->assertStringContainsString( 'wxyz', $lines );
	}

	/**
	 * The confirmation token is stored only as a hash, works once
	 * issued, and expires.
	 */
	public function test_confirmation_token_is_hashed_and_expires() {
		$accounts = new iworks_iworks_license_gate_accounts();
		$user_id  = self::factory()->user->create(
			array(
				'user_email' => 'token-hardening@example.com',
				'role'       => 'iworks_license_gate_awaiting',
			)
		);
		$url      = $accounts->get_confirmation_url( $user_id );
		$this->assertStringContainsString( 'iwlg-confirm=', $url );
		preg_match( '/iwlg-confirm=([a-z0-9]+)/i', $url, $matches );
		$raw = $matches[1];
		$this->assertNotEmpty( $raw );
		/**
		 * The stored value is NOT the raw token.
		 */
		$stored = (string) get_user_meta( $user_id, '_iw_license_gate_confirm_token', true );
		$this->assertNotSame( $raw, $stored );
		$this->assertStringNotContainsString( $raw, $stored );
		/**
		 * The raw token verifies against the hash.
		 */
		$find = new ReflectionMethod( $accounts, 'get_user_by_token' );
		$this->assertSame( $user_id, $find->invoke( $accounts, $raw )->ID );
		$this->assertNull( $find->invoke( $accounts, 'not-the-token' ) );
		/**
		 * An expired token verifies to nothing.
		 */
		update_user_meta( $user_id, '_iw_license_gate_confirm_token_time', (string) ( time() - 8 * DAY_IN_SECONDS ) );
		$this->assertNull( $find->invoke( $accounts, $raw ) );
		/**
		 * A fresh link invalidates the previous token.
		 */
		update_user_meta( $user_id, '_iw_license_gate_confirm_token_time', (string) time() );
		$url2 = $accounts->get_confirmation_url( $user_id );
		preg_match( '/iwlg-confirm=([a-z0-9]+)/i', $url2, $matches2 );
		$this->assertNotSame( $raw, $matches2[1] );
		$this->assertNull( $find->invoke( $accounts, $raw ) );
		$this->assertSame( $user_id, $find->invoke( $accounts, $matches2[1] )->ID );
	}

	/**
	 * A version row cannot be moved to another product.
	 */
	public function test_product_version_cannot_change_product() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id_a     = $licenses->save_product( array( 'slug' => 'hard-a', 'name' => 'A', 'type' => 'plugin' ) );
		$id_b     = $licenses->save_product( array( 'slug' => 'hard-b', 'name' => 'B', 'type' => 'plugin' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id_a );
		$this->assertNotInstanceOf( WP_Error::class, $id_b );
		$ver = $licenses->save_product_version(
			array( 'product_id' => intval( $id_a ), 'version' => '1.0.0', 'publish_date' => '2026-01-01', 'status' => 'published' )
		);
		$this->assertNotInstanceOf( WP_Error::class, $ver );
		$result = $licenses->save_product_version(
			array(
				'id'         => intval( $ver ),
				'product_id' => intval( $id_b ),
				'version'    => '2.0.0',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'iworks-license-gate/unknown-version', $result->get_error_code() );
		/**
		 * The original row is unchanged.
		 */
		$row = $licenses->get_product_version( intval( $ver ) );
		$this->assertSame( intval( $id_a ), intval( $row['product_id'] ) );
		$this->assertSame( '1.0.0', $row['version'] );
		$licenses->delete_product( intval( $id_a ) );
		$licenses->delete_product( intval( $id_b ) );
	}

	/**
	 * The changelog fetch refuses oversized files.
	 */
	public function test_changelog_fetch_caps_size() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$filter   = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => str_repeat( 'x', 300 * 1024 ),
			);
		};
		add_filter( 'pre_http_request', $filter );
		$result = $licenses->fetch_changelog( 'https://example.com/CHANGELOG.md' );
		remove_filter( 'pre_http_request', $filter );
		$this->assertInstanceOf( WP_Error::class, $result );
		/**
		 * A normal-sized changelog passes.
		 */
		$filter = static function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '# 1.0.0',
			);
		};
		add_filter( 'pre_http_request', $filter );
		$result = $licenses->fetch_changelog( 'https://example.com/CHANGELOG.md' );
		remove_filter( 'pre_http_request', $filter );
		$this->assertSame( '# 1.0.0', $result );
	}
}

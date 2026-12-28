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
		$ref = new ReflectionClass( 'iworks_license_gate_client' );
		$api = $ref->newInstanceWithoutConstructor();
		$mask = new ReflectionMethod( $api, 'mask_secrets' );
		$line  = 'check: key=abcd1234567890wxyz answer=active';
		$lines = $mask->invoke( $api, $line );
		$this->assertStringNotContainsString( '1234567890', $lines );
		$this->assertStringContainsString( 'key=abcd', $lines );
		$this->assertStringContainsString( 'wxyz', $lines );
	}
}

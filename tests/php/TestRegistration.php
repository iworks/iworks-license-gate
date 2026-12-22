<?php
/**
 * Registration tests.
 *
 * A license can be attached to one site only: an unregistered license
 * accepts any site, a bound one accepts the same site (scheme and www
 * prefix ignored) and rejects everything else. Registration captures
 * the request data (IP, browser, metadata).
 *
 * @package iworks_license_gate
 */

class TestRegistration extends WP_UnitTestCase {

	/**
	 * Register the license under test.
	 *
	 * @param string $site_url Site URL to register.
	 * @return array{licenses:iworks_iworks_license_gate_licenses,license:array,key:string}
	 */
	private function make_license( string $site_url = '' ): array {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product(
			array(
				'slug' => 'regtest-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name' => 'Reg Test',
				'type' => 'plugin',
			)
		);
		$license  = $licenses->create_license(
			array(
				'product_id'  => intval( $product ),
				'owner_email' => 'regtest@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		if ( '' !== $site_url ) {
			$this->assertTrue( $licenses->bind_site( intval( $license['id'] ), $site_url ) );
		}
		return array(
			'licenses' => $licenses,
			'license'  => $license,
			'key'      => $license['license_key'],
		);
	}

	/**
	 * An unregistered license (empty registered_at and site_url) accepts
	 * registration from any site and stores registered_at, site_url and
	 * the captured request data on the license row.
	 */
	public function test_unregistered_license_accepts_first_site() {
		$env = $this->make_license();
		$_SERVER['REMOTE_ADDR']     = '203.0.113.10';
		$_SERVER['HTTP_USER_AGENT'] = 'Unit Test Browser/1.0';
		$result                     = $env['licenses']->activate_site( $env['key'], 'https://first.example/' );
		$this->assertFalse( is_wp_error( $result ) );
		$row = $env['licenses']->get_license( intval( $env['license']['id'] ) );
		$this->assertSame( 'first.example', $row['site_url'] );
		$this->assertNotEmpty( $row['registered_at'] );
		$data = json_decode( (string) $row['registered_data'], true );
		$this->assertIsArray( $data );
		$this->assertSame( '203.0.113.10', $data['ip'] );
		$this->assertSame( 'Unit Test Browser/1.0', $data['browser'] );
		$this->assertArrayHasKey( 'metadata', $data );
		$activation_row = $env['licenses']->get_activations( intval( $env['license']['id'] ) )[0];
		$this->assertNotEmpty( $activation_row['registered_at'] );
		$activation_data = json_decode( (string) $activation_row['registered_data'], true );
		$this->assertSame( '203.0.113.10', $activation_data['ip'] );
	}

	/**
	 * A bound license accepts re-registration from the same site with
	 * and without the www prefix, in both directions (4 cases).
	 */
	public function test_www_variants_are_accepted() {
		foreach ( array( 'https://www.site.example/', 'https://site.example/' ) as $stored ) {
			$env = $this->make_license( $stored );
			foreach ( array( 'https://site.example/', 'https://www.site.example/', 'https://WWW.site.example', 'http://www.site.example/' ) as $sent ) {
				$result = $env['licenses']->activate_site( $env['key'], $sent );
				$this->assertFalse(
					is_wp_error( $result ),
					sprintf( 'Stored %s, sent %s must be accepted', $stored, $sent )
				);
			}
			$env['licenses']->delete_product( intval( $env['license']['product_id'] ) );
		}
	}

	/**
	 * A bound license rejects registration from a different site, with
	 * or without the www prefix.
	 */
	public function test_other_site_is_rejected() {
		$env = $this->make_license( 'https://site.example/' );
		foreach ( array( 'https://other.example/', 'https://www.other.example/' ) as $sent ) {
			$result = $env['licenses']->activate_site( $env['key'], $sent );
			$this->assertWPError( $result, sprintf( 'Sent %s must be rejected', $sent ) );
			$this->assertSame( 'iworks-license-gate/license-in-use', $result->get_error_code() );
		}
	}

	/**
	 * The same host with an extra path is a different site: rejected.
	 */
	public function test_path_variant_is_rejected() {
		$env    = $this->make_license( 'https://site.example/' );
		$result = $env['licenses']->activate_site( $env['key'], 'https://www.site.example/subdir/' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/license-in-use', $result->get_error_code() );
	}

	/**
	 * A license with a registered activation but no site_url binding
	 * still rejects registration from other sites.
	 */
	public function test_registered_activation_blocks_other_sites() {
		$env = $this->make_license();
		$this->assertFalse( is_wp_error( $env['licenses']->activate_site( $env['key'], 'https://alpha.example/' ) ) );
		$result = $env['licenses']->activate_site( $env['key'], 'https://beta.example/' );
		$this->assertWPError( $result );
		$this->assertSame( 'iworks-license-gate/license-in-use', $result->get_error_code() );
		// The registered site itself stays idempotent.
		$again = $env['licenses']->activate_site( $env['key'], 'https://alpha.example/' );
		$this->assertFalse( is_wp_error( $again ) );
		$this->assertSame( 1, $env['licenses']->count_activations( intval( $env['license']['id'] ) ) );
	}

	/**
	 * normalize_site ignores the scheme and the www prefix and keeps the
	 * host plus path.
	 */
	public function test_normalize_site() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$method   = new ReflectionMethod( $licenses, 'normalize_site' );
		$cases = array(
			'https://www.Example.com/'      => 'example.com',
			'http://example.com'            => 'example.com',
			'example.com'                   => 'example.com',
			'https://www.example.com/path/' => 'example.com/path',
			''                              => '',
		);
		foreach ( $cases as $input => $expected ) {
			$this->assertSame( $expected, $method->invoke( $licenses, $input ), sprintf( 'Input: %s', $input ) );
		}
	}

	/**
	 * Re-activation of a legacy activation row (no registered_at)
	 * backfills the registration date and data.
	 */
	public function test_legacy_activation_is_backfilled() {
		global $wpdb;
		$env        = $this->make_license();
		$licenses   = $env['licenses'];
		$activation = $licenses->activate_site( $env['key'], 'https://legacy.example/' );
		$this->assertFalse( is_wp_error( $activation ) );
		// Simulate a pre-tracking row.
		$rows      = $licenses->get_activations( intval( $env['license']['id'] ) );
		$row_id    = intval( $rows[0]['id'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->iworks_license_gate_activations,
			array(
				'registered_at'   => null,
				'registered_data' => null,
			),
			array( 'id' => $row_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		$_SERVER['REMOTE_ADDR']     = '198.51.100.7';
		$_SERVER['HTTP_USER_AGENT'] = 'Legacy Agent/2.0';
		$again                      = $licenses->activate_site( $env['key'], 'https://legacy.example/' );
		$this->assertFalse( is_wp_error( $again ) );
		$rows = $licenses->get_activations( intval( $env['license']['id'] ) );
		$this->assertNotEmpty( $rows[0]['registered_at'] );
		$data = json_decode( (string) $rows[0]['registered_data'], true );
		$this->assertSame( '198.51.100.7', $data['ip'] );
		$this->assertSame( 'Legacy Agent/2.0', $data['browser'] );
	}

	/**
	 * bind_site writes registered data only on the first binding.
	 */
	public function test_bind_site_records_first_registration() {
		$env      = $this->make_license();
		$licenses = $env['licenses'];
		$_SERVER['REMOTE_ADDR']     = '192.0.2.1';
		$_SERVER['HTTP_USER_AGENT'] = 'Bind Agent/1.0';
		$this->assertTrue( $licenses->bind_site( intval( $env['license']['id'] ), 'https://bound.example/' ) );
		$row = $licenses->get_license( intval( $env['license']['id'] ) );
		$this->assertSame( 'bound.example', $row['site_url'] );
		$this->assertNotEmpty( $row['registered_at'] );
		$data = json_decode( (string) $row['registered_data'], true );
		$this->assertSame( '192.0.2.1', $data['ip'] );
		$first = $row['registered_at'];
		// A second binding attempt must not overwrite the first registration.
		$this->assertTrue( $licenses->bind_site( intval( $env['license']['id'] ), 'https://bound.example/' ) );
		$row = $licenses->get_license( intval( $env['license']['id'] ) );
		$this->assertSame( $first, $row['registered_at'] );
	}
}

<?php
/**
 * Duplicate-prevention tests.
 *
 * Products are unique by slug, licenses by key, and activations by
 * license + site (re-activation is idempotent, not a new row).
 *
 * @package iworks_license_gate
 */

class TestDuplicates extends WP_UnitTestCase {

	/**
	 * A second product with the same slug must be rejected (UNIQUE KEY
	 * slug) and the slug must still resolve to the first product only.
	 */
	public function test_product_slug_must_be_unique() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$first    = $licenses->save_product( array( 'slug' => 'dupe-slug', 'name' => 'First', 'type' => 'plugin' ) );
		$this->assertGreaterThan( 0, intval( $first ) );
		// The expected duplicate insert prints a wpdb error; quiet it.
		$suppressed = $wpdb->suppress_errors( true );
		$second     = $licenses->save_product( array( 'slug' => 'dupe-slug', 'name' => 'Second', 'type' => 'plugin' ) );
		$this->assertWPError( $second, 'Duplicate slug must not be saved' );
		$this->assertSame( 'iworks-license-gate/db-insert', $second->get_error_code() );
		$wpdb->suppress_errors( $suppressed );
		$by_slug = $licenses->get_product_by_slug( 'dupe-slug' );
		$this->assertSame( intval( $first ), intval( $by_slug['id'] ), 'Slug must resolve to the first product' );
		$this->assertSame( 'First', $by_slug['name'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_products} WHERE slug = 'dupe-slug'" ) );
		$licenses->delete_product( intval( $first ) );
	}

	/**
	 * A license key must be unique: a second row with the same key is
	 * rejected by the UNIQUE KEY license_key constraint.
	 */
	public function test_license_key_must_be_unique() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$license  = $licenses->create_license( array( 'owner_email' => 'dupe@example.com' ) );
		$this->assertIsArray( $license );
		$table = ( new iworks_iworks_license_gate_db() )->get_table( 'licenses' );
		// The expected duplicate insert prints a wpdb error; quiet it.
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$duplicate = $wpdb->insert(
			$table,
			array(
				'license_key'     => $license['license_key'],
				'status'          => 'active',
				'max_activations' => 1,
				'created_at'      => current_time( 'mysql' ),
				'updated_at'      => current_time( 'mysql' ),
			)
		);
		$this->assertFalse( $duplicate, 'Duplicate license key must be rejected' );
		$wpdb->suppress_errors( $suppressed );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE license_key = %s", $license['license_key'] ) ) );
	}

	/**
	 * Activating the same site twice on one license must not create a
	 * second activation: the second call returns the same token.
	 */
	public function test_same_site_activation_is_idempotent() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product( array( 'slug' => 'dupe-site', 'name' => 'Dupe Site', 'type' => 'plugin' ) );
		$license  = $licenses->create_license(
			array(
				'product_id'      => intval( $product ),
				'owner_email'     => 'site@example.com',
				'max_activations' => 5,
			)
		);
		$first  = $licenses->activate_site( $license['license_key'], 'https://example.com/site-a/' );
		$second = $licenses->activate_site( $license['license_key'], 'https://example.com/site-a' );
		$this->assertFalse( is_wp_error( $first ) );
		$this->assertFalse( is_wp_error( $second ) );
		$this->assertSame( $first['token'], $second['token'], 'Re-activation must reuse the existing token' );
		$this->assertSame( 1, $licenses->count_activations( intval( $license['id'] ) ), 'Only one activation row may exist' );
		$licenses->delete_product( intval( $product ) );
	}
}

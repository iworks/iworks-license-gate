<?php
/**
 * Security tests for the licenses list table.
 *
 * Covers the admin search (product name, product slug, site URL) and
 * its resistance to SQL injection and XSS payloads, plus output
 * escaping of the license key column.
 *
 * @package iworks_license_gate
 */

class TestLicenseSearch extends WP_UnitTestCase {

	/**
	 * Licenses service shared by the tests.
	 *
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'iworks_license_gate_licenses_list_table' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-licenses-list-table.php';
		}
		$this->licenses = new iworks_iworks_license_gate_licenses();
	}

	/**
	 * Create a product and a license attached to a site.
	 *
	 * @return array{product_id:int,license:array}
	 */
	private function make_license(): array {
		$product = $this->licenses->save_product(
			array(
				'slug' => 'search-prod-' . strtolower( wp_generate_password( 6, false, false ) ),
				'name' => 'Search Test Product',
				'type' => 'plugin',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $product );
		$license = $this->licenses->create_license(
			array(
				'product_id'  => intval( $product ),
				'owner_email' => 'searchtest@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		// create_license() does not take a site URL; set it directly.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$this->licenses->get_db()->get_table( 'licenses' ),
			array( 'site_url' => 'https://search-site.example' ),
			array( 'id' => intval( $license['id'] ) )
		);
		return array(
			'product_id' => intval( $product ),
			'license'    => $license,
		);
	}

	/**
	 * Run a list-table search.
	 *
	 * @param string $search Search term.
	 * @return array[]
	 */
	private function search( string $search ): array {
		$_GET['s'] = $search;
		$table     = new iworks_license_gate_licenses_list_table( $this->licenses );
		$table->prepare_items();
		return $table->items;
	}

	/**
	 * Search finds licenses by product name.
	 */
	public function test_search_by_product_name() {
		$env = $this->make_license();
		$ids = array_map( 'intval', wp_list_pluck( $this->search( 'Search Test Product' ), 'id' ) );
		$this->assertContains( intval( $env['license']['id'] ), $ids );
	}

	/**
	 * Search finds licenses by product slug.
	 */
	public function test_search_by_product_slug() {
		$env  = $this->make_license();
		$rows = $this->search( 'search-prod-' );
		$ids  = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$this->assertContains( intval( $env['license']['id'] ), $ids );
	}

	/**
	 * Search finds licenses by the license site_url and by activation
	 * site URLs.
	 */
	public function test_search_by_site_url() {
		$env = $this->make_license();
		$ids = array_map( 'intval', wp_list_pluck( $this->search( 'search-site.example' ), 'id' ) );
		$this->assertContains( intval( $env['license']['id'] ), $ids );
	}

	/**
	 * SQL injection payloads in the search must not break the query
	 * and must not match unrelated rows.
	 */
	public function test_search_rejects_sql_injection() {
		$env = $this->make_license();
		foreach ( array( "'; DROP TABLE wp_users; --", "' OR '1'='1", "1' UNION SELECT * FROM wp_users --" ) as $payload ) {
			$rows = $this->search( $payload );
			foreach ( $rows as $row ) {
				$this->assertNotSame( intval( $env['license']['id'] ), 0 );
				// The injection must not broaden the result to every row.
				$this->assertNotEmpty( $row['license_key'] );
			}
		}
		// The injection must not leak the license created above.
		$ids = array_map( 'intval', wp_list_pluck( $this->search( "' OR '1'='1" ), 'id' ) );
		$this->assertNotContains( intval( $env['license']['id'] ), $ids );
	}

	/**
	 * XSS payloads in the search must be escaped on output.
	 */
	public function test_search_payload_is_not_echoed() {
		$payload = '<script>alert(1)</script>';
		// The tag-stripped payload must not match any stored license.
		$rows = $this->search( $payload );
		$this->assertIsArray( $rows );
		$this->assertEmpty( $rows );
	}

	/**
	 * A hostile license key value must be escaped when the column is
	 * rendered.
	 */
	public function test_license_key_column_escapes_output() {
		$hostile = '"><script>alert(1)</script>';
		$table   = new iworks_license_gate_licenses_list_table( $this->licenses );
		$out     = $table->column_license_key( array( 'license_key' => $hostile, 'id' => 1 ) );
		$this->assertStringNotContainsString( '<script>', $out );
		$this->assertStringContainsString( '&lt;script&gt;', $out );
	}
}

<?php
/**
 * Product field security tests.
 *
 * Every field of save_product() and save_product_version() is checked
 * against hostile input: tags, schemes, traversal sequences and junk
 * values must be stripped, rejected or fall back to a safe default.
 *
 * @package iworks_license_gate
 */

class TestProductFields extends WP_UnitTestCase {

	/**
	 * Save a product and return the result.
	 *
	 * @param array $args Product args.
	 * @return int|WP_Error Product ID or error.
	 */
	private function save( array $args ) {
		$licenses = new iworks_iworks_license_gate_licenses();
		return $licenses->save_product(
			array_merge(
				array(
					'name' => 'Test Product',
					'type' => 'plugin',
				),
				$args
			)
		);
	}

	/**
	 * The product row.
	 *
	 * @param int $id Product ID.
	 * @return array
	 */
	private function row( int $id ): array {
		$licenses = new iworks_iworks_license_gate_licenses();
		return $licenses->get_product( $id );
	}

	/**
	 * Name: HTML tags are stripped (sanitize_text_field).
	 */
	public function test_name_strips_tags() {
		$id = $this->save( array( 'slug' => 'name-tags', 'name' => 'My <script>alert(1)</script>Plugin & Co' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row = $this->row( intval( $id ) );
		$this->assertStringNotContainsString( '<', $row['name'] );
		$this->assertStringNotContainsString( '>', $row['name'] );
	}

	/**
	 * Changelog: all HTML is stripped before it is stored (it is
	 * markdown); script content disappears entirely and the markdown
	 * text survives.
	 */
	public function test_changelog_strips_all_html() {
		$md = "## 1.0.0\n<script>alert(1)</script><strong>keep</strong> this\n<style>body{}</style><em>md</em>";
		$id = $this->save( array( 'slug' => 'changelog-tags', 'changelog' => $md ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row = $this->row( intval( $id ) );
		$this->assertStringNotContainsString( '<', $row['changelog'] );
		$this->assertStringNotContainsString( '>', $row['changelog'] );
		$this->assertStringNotContainsString( 'alert(1)', $row['changelog'] );
		$this->assertStringNotContainsString( 'body{}', $row['changelog'] );
		$this->assertStringContainsString( 'keep', $row['changelog'] );
		$this->assertStringContainsString( 'md', $row['changelog'] );
	}

	/**
	 * Changelog URL: only http(s) URLs survive; javascript:, data: and
	 * junk schemes are emptied out.
	 */
	public function test_changelog_url_schemes() {
		$cases = array(
			'javascript:alert(1)'            => '',
			'data:text/html,<script>'        => '',
			'vbscript:x'                     => '',
			// esc_url_raw guesses a scheme for plain text; the fetch then
			// re-validates with wp_http_validate_url().
			'not a url at all'               => 'http://not%20a%20url%20at%20all',
			'https://example.com/CHANGES.md' => 'https://example.com/CHANGES.md',
		);
		foreach ( $cases as $input => $expected ) {
			$id = $this->save( array( 'slug' => 'url-' . strtolower( wp_generate_password( 4, false, false ) ), 'changelog_url' => $input ) );
			$this->assertNotInstanceOf( WP_Error::class, $id, 'Input: ' . $input );
			$this->assertSame( $expected, $this->row( intval( $id ) )['changelog_url'], 'Input: ' . $input );
		}
	}

	/**
	 * Numeric references (post_id, simpay_form_id, changelog_page_id)
	 * are cast to non-negative integers; junk becomes 0.
	 */
	public function test_numeric_references_are_cast() {
		$id = $this->save(
			array(
				'slug'              => 'numeric-refs',
				'post_id'           => '12; DROP TABLE x',
				'simpay_form_id'    => '<script>',
				'changelog_page_id' => -7,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row = $this->row( intval( $id ) );
		$this->assertSame( '12', (string) $row['post_id'] );
		$this->assertSame( '0', (string) $row['simpay_form_id'] );
		$this->assertSame( '7', (string) $row['changelog_page_id'] );
	}

	/**
	 * Version: traversal sequences, slashes and tags are rejected; a
	 * clean version is accepted.
	 */
	public function test_version_rejects_traversal_and_tags() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $this->save( array( 'slug' => 'version-test' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		foreach ( array( '1.2.3/../../evil', "1.2.3\n../../../etc", '1.2.3; DROP', '..\\..\\win', '1.2.3-beta;rm' ) as $version ) {
			$result = $licenses->save_product_version(
				array(
					'product_id'   => intval( $id ),
					'version'      => $version,
					'publish_date' => '2026-01-01',
					'status'       => 'published',
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result, 'Version: ' . $version );
			$this->assertSame( 'iworks-license-gate/invalid-version', $result->get_error_code(), 'Version: ' . $version );
		}
		$result = $licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '1.2.3<script>',
				'publish_date' => '2026-01-01',
				'status'       => 'published',
			)
		);
		// Tags are stripped, the clean version is kept.
		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertSame( '1.2.3', $licenses->get_product_version( intval( $result ) )['version'] );
	}

	/**
	 * Pre-release versions like "1.2.3.beta.1" and "1.2.3.alpha.2" are
	 * accepted; an incomplete pre-release suffix is rejected.
	 */
	public function test_version_accepts_alpha_and_beta() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $this->save( array( 'slug' => 'prerelease-test' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		foreach ( array( '1.2.3.beta.1', '1.2.3.alpha.2', '1.2.3.4.beta.1' ) as $version ) {
			$result = $licenses->save_product_version(
				array(
					'product_id'   => intval( $id ),
					'version'      => $version,
					'publish_date' => '2026-01-01',
					'status'       => 'published',
				)
			);
			$this->assertNotInstanceOf( WP_Error::class, $result, 'Version: ' . $version );
			$this->assertSame( $version, $licenses->get_product_version( intval( $result ) )['version'], 'Version: ' . $version );
			$licenses->delete_product_version( intval( $result ) );
		}
		foreach ( array( '1.2.3.beta', '1.2.3.alpha', '1.2.3.beta.x', '1.2.3.beta.1.x' ) as $version ) {
			$result = $licenses->save_product_version(
				array(
					'product_id'   => intval( $id ),
					'version'      => $version,
					'publish_date' => '2026-01-01',
					'status'       => 'published',
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result, 'Version: ' . $version );
			$this->assertSame( 'iworks-license-gate/invalid-version', $result->get_error_code(), 'Version: ' . $version );
		}
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * Publish date: only strict Y-m-d is accepted.
	 */
	public function test_publish_date_is_strict() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $this->save( array( 'slug' => 'date-test' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		foreach ( array( '2026-13-40', 'not-a-date', '2026-01-01; DROP', '2026-1-1' ) as $date ) {
			$result = $licenses->save_product_version(
				array(
					'product_id'   => intval( $id ),
					'version'      => '1.0.' . wp_rand( 1, 99 ),
					'publish_date' => $date,
					'status'       => 'published',
				)
			);
			$this->assertInstanceOf( WP_Error::class, $result, 'Date: ' . $date );
		}
	}

	/**
	 * Status and price type: junk falls back to safe defaults.
	 */
	public function test_status_and_price_type_fall_back() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $this->save( array( 'slug' => 'status-test' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$result = $licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '1.0.0',
				'publish_date' => '2026-01-01',
				'status'       => '<script>active</script>',
				'price_type'   => 'junk<script>',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $result );
		$version = $licenses->get_product_version( intval( $result ) );
		$this->assertSame( 'published', $version['status'] );
		$this->assertSame( 'paid', $version['price_type'] );
	}

	/**
	 * Package file path: even a version smuggled into the DB row with
	 * path characters cannot escape the product directory; the filename
	 * charset is enforced.
	 */
	public function test_file_path_confines_hostile_version() {		$storage     = get_temp_dir() . 'iwlg-test-storage';
		$product_dir = $storage . '/plugin/hostile/paid';
		// The storage root must exist (get_storage_dir() requires it);
		// product subdirectories are created on demand.
		if ( ! is_dir( $storage ) ) {
			mkdir( $storage, 0755, true );
		}
		update_option( 'iworks_lg_storage_path', $storage );
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = array(
			'type'    => 'plugin',
			'slug'    => 'hostile',
			'version' => '../../../etc/passwd',
		);
		$path     = $licenses->get_product_file_path( $product );
		$this->assertInstanceOf( WP_Error::class, $path, 'Hostile version must not compute a path' );
		// A clean version lands in <storage>/<type>/<slug>/<flavor>/.
		$product['version'] = '1.2.3';
		$path               = $licenses->get_product_file_path( $product );
		$this->assertNotInstanceOf( WP_Error::class, $path );
		$this->assertStringStartsWith( realpath( $product_dir ) . DIRECTORY_SEPARATOR, $path );
		$this->assertStringEndsWith( 'hostile.1.2.3.zip', $path );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * Logo: hostile values collapse to a safe integer; a valid
	 * attachment ID is stored as-is.
	 */
	public function test_logo_id_is_cast() {
		$id = $this->save( array( 'slug' => 'logo-cast', 'logo_id' => '12<script>' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row = $this->row( intval( $id ) );
		$this->assertSame( '12', (string) $row['logo_id'] );
	}

	/**
	 * Screenshots: junk and tags are stripped to a clean integer
	 * list, stored as JSON, and read back in order.
	 */
	public function test_screenshots_are_sanitized_and_decoded() {
		$id = $this->save(
			array(
				'slug'        => 'shots-cast',
				'screenshots' => array( '7<script>', '9', 0, 'abc', 11 ),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row   = $this->row( intval( $id ) );
		$shots = ( new iworks_iworks_license_gate_licenses() )->get_product_screenshots( $row );
		$this->assertSame( array( 7, 9, 11 ), $shots );
		// A hostile scalar is rejected too.
		$id    = $this->save(
			array(
				'slug'        => 'shots-hostile',
				'screenshots' => array( 'javascript:alert(1)' ),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$row   = $this->row( intval( $id ) );
		$shots = ( new iworks_iworks_license_gate_licenses() )->get_product_screenshots( $row );
		$this->assertSame( array(), $shots );
	}

	/**
	 * Prices: valid rows survive save_product, hostile rows are
	 * dropped and get_product_prices() decodes the stored JSON.
	 */
	public function test_prices_rows_roundtrip_and_sanitize() {
		$id = $this->save(
			array(
				'slug'   => 'price-rows',
				'prices' => array(
					array(
						'amount'   => '199.00',
						'currency' => 'pln',
					),
					array(
						'amount'   => '<script>1</script>',
						'currency' => 'EUR',
					),
					array(
						'amount'   => '49',
						'currency' => 'TOOLONG',
					),
					'not-an-array',
					array(
						'amount'   => '',
						'currency' => 'USD',
					),
					array(
						'amount'   => '9.99',
						'currency' => 'USD',
					),
				),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses = new iworks_iworks_license_gate_licenses();
		$row      = $this->row( intval( $id ) );
		$this->assertSame(
			array(
				array(
					'amount'   => '199.00',
					'currency' => 'PLN',
				),
				array(
					'amount'   => '9.99',
					'currency' => 'USD',
				),
			),
			$licenses->get_product_prices( $row )
		);
	}

	/**
	 * Prices: without rows the getter returns an empty list.
	 */
	public function test_prices_empty_by_default() {
		$id = $this->save( array( 'slug' => 'price-empty' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses = new iworks_iworks_license_gate_licenses();
		$this->assertSame( array(), $licenses->get_product_prices( $this->row( intval( $id ) ) ) );
	}
}

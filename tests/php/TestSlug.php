<?php
/**
 * Product slug tests.
 *
 * A product slug follows the WordPress sanitized-key rules: lower case
 * letters, digits, dashes and underscores only. An invalid slug must be
 * rejected with an error, not silently rewritten; an empty slug falls
 * back to one generated from the product name.
 *
 * @package iworks_license_gate
 */

class TestSlug extends WP_UnitTestCase {

	/**
	 * Save a product and return the result.
	 *
	 * @param array $args Product args (slug, name, type).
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
	 * generate_slug(): lower case, runs of non-alphanumerics become one
	 * dash, leading and trailing dashes removed.
	 */
	public function test_generate_slug_from_name() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$cases    = array(
			'My Test Plugin'        => 'my-test-plugin',
			'ÁÉ IO Example'         => 'io-example',
			'My Test Plugin 2.0!'   => 'my-test-plugin-2-0',
			'Multiple---under__ols' => 'multiple-under-ols',
			'--leading and- '       => 'leading-and',
			'   '                   => '',
			'!!!'                   => '',
		);
		foreach ( $cases as $name => $expected ) {
			$this->assertSame( $expected, $licenses->generate_slug( $name ), 'Name: ' . $name );
		}
	}

	/**
	 * Valid slugs (lower case, digits, dashes, underscores) save fine.
	 */
	public function test_valid_slugs_are_accepted() {
		foreach ( array( 'my-plugin', 'my_plugin', 'plugin2', 'a' ) as $slug ) {
			$id = $this->save( array( 'slug' => $slug ) );
			$this->assertNotInstanceOf( WP_Error::class, $id, 'Slug: ' . $slug );
		}
	}

	/**
	 * Wrong slugs are rejected, not silently sanitized.
	 */
	public function test_invalid_slugs_are_rejected() {
		foreach ( array( 'My-Plugin', 'my plugin', 'my.plugin', 'my/plugin', 'my;plugin', 'plugin#1', 'slüg' ) as $slug ) {
			$result = $this->save( array( 'slug' => $slug ) );
			$this->assertInstanceOf( WP_Error::class, $result, 'Slug: ' . $slug );
			$this->assertSame( 'iworks-license-gate/invalid-slug', $result->get_error_code(), 'Slug: ' . $slug );
		}
	}

	/**
	 * An empty slug with a name generates a slug from the name; an empty
	 * slug without a usable name is an error.
	 */
	public function test_empty_slug_falls_back_to_name() {
		$id = $this->save( array( 'slug' => '', 'name' => 'My Fallback Plugin!' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->get_product( intval( $id ) );
		$this->assertSame( 'my-fallback-plugin', $product['slug'] );

		$result = $this->save( array( 'slug' => '', 'name' => '!!!' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'iworks-license-gate/invalid-slug', $result->get_error_code() );
	}

	/**
	 * Flavor: paid is the default, free is accepted, junk is rejected.
	 */
	public function test_flavor_validation() {
		$id = $this->save( array( 'slug' => 'flavor-default' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses = new iworks_iworks_license_gate_licenses();
		$this->assertSame( 'paid', $licenses->get_product( intval( $id ) )['flavor'] );

		$id = $this->save( array( 'slug' => 'flavor-free', 'flavor' => 'free' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->assertSame( 'free', $licenses->get_product( intval( $id ) )['flavor'] );

		$result = $this->save( array( 'slug' => 'flavor-junk', 'flavor' => 'donation' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'iworks-license-gate/invalid-flavor', $result->get_error_code() );
	}

	/**
	 * An update keeps the strict slug rules too.
	 */
	public function test_update_rejects_invalid_slug() {
		$id = $this->save( array( 'slug' => 'update-me' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$result = $this->save( array( 'id' => intval( $id ), 'slug' => 'Updated Slug' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'iworks-license-gate/invalid-slug', $result->get_error_code() );
		$licenses = new iworks_iworks_license_gate_licenses();
		$this->assertSame( 'update-me', $licenses->get_product( intval( $id ) )['slug'] );
	}
}

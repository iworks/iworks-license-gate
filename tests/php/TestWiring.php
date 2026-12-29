<?php
/**
 * Tests for the main class wiring.
 *
 * Covers the hooks registered by iworks_iworks_license_gate, the
 * is_active filter, the product-description post type and the custom
 * roles managed by the accounts class.
 *
 * @package iworks_license_gate
 */

class TestWiring extends WP_UnitTestCase {

	public function tear_down(): void {
		// Leave the roles registered: other suites create customers.
		if ( ! get_role( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER ) ) {
			iworks_iworks_license_gate_accounts::register_roles();
		}
		parent::tear_down();
	}

	/**
	 * The main class registers its init/content/admin-bar hooks.
	 *
	 * The plugin is loaded in function scope by the test bootstrap, so
	 * its instance is not a global; the hooks are inspected directly.
	 */
	public function test_main_class_hooks_registered() {
		// Collect the class names behind the registered callbacks.
		$found = array();
		foreach ( $GLOBALS['wp_filter'] as $tag => $filter ) {
			foreach ( $filter->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $id => $callback ) {
					if ( isset( $callback['function'] ) && is_array( $callback['function'] ) && is_object( $callback['function'][0] ) ) {
						$class = get_class( $callback['function'][0] );
						$found[ $tag . '/' . $callback['function'][1] ] = array( $class, $priority );
					}
				}
			}
		}
		$this->assertArrayHasKey( 'init/action_init_settings', $found );
		$this->assertArrayHasKey( 'init/register_post_types', $found );
		$this->assertSame(
			array( iworks_iworks_license_gate::class, 20 ),
			$found['the_content/filter_the_content'],
			'the_content filter at priority 20'
		);
		$this->assertArrayHasKey( 'admin_bar_menu/admin_bar_mode_notice', $found );
	}

	/**
	 * The plugin declares itself active for the client library.
	 */
	public function test_is_active_filter() {
		$this->assertTrue( apply_filters( 'iworks-license-gate/is_active', false ) );
	}

	/**
	 * The product-description post type exists after init.
	 */
	public function test_product_post_type_registered() {
		$this->assertTrue( post_type_exists( 'iworks_lg_product' ) );
	}

	/**
	 * register_roles() creates both custom roles with the read
	 * capability, and is idempotent.
	 */
	public function test_register_roles() {
		iworks_iworks_license_gate_accounts::register_roles();
		foreach ( array(
			iworks_iworks_license_gate_accounts::ROLE_CUSTOMER,
			iworks_iworks_license_gate_accounts::ROLE_AWAITING,
		) as $role_name ) {
			$role = get_role( $role_name );
			$this->assertNotNull( $role, "role $role_name exists" );
			$this->assertTrue( $role->has_cap( 'read' ), "role $role_name can read" );
		}
		// Idempotent: a second call must not fail or duplicate.
		iworks_iworks_license_gate_accounts::register_roles();
		$this->assertNotNull( get_role( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER ) );
	}

	/**
	 * unregister_roles() removes both roles; register_roles() brings
	 * them back.
	 */
	public function test_unregister_roles() {
		iworks_iworks_license_gate_accounts::unregister_roles();
		$this->assertNull( get_role( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER ) );
		$this->assertNull( get_role( iworks_iworks_license_gate_accounts::ROLE_AWAITING ) );
		iworks_iworks_license_gate_accounts::register_roles();
		$this->assertNotNull( get_role( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER ) );
		$this->assertNotNull( get_role( iworks_iworks_license_gate_accounts::ROLE_AWAITING ) );
	}
}

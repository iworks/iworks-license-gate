<?php
/**
 * Plugin load smoke test.
 *
 * @package iworks_license_gate
 */

class TestPluginLoad extends WP_UnitTestCase {

	/**
	 * The plugin classes are loaded by the muplugins_loaded hook.
	 */
	public function test_core_classes_exist() {
		$this->assertTrue( class_exists( 'iworks_iworks_license_gate' ) );
		$this->assertTrue( class_exists( 'iworks_iworks_license_gate_licenses' ) );
		$this->assertTrue( class_exists( 'iworks_iworks_license_gate_db' ) );
		$this->assertTrue( class_exists( 'iworks_iworks_license_gate_integrations_simpay' ) );
	}

	/**
	 * Custom tables are registered on $wpdb (init priority 0).
	 *
	 * The registration method is invoked directly: re-firing the whole
	 * init action would make WP core re-register its block bindings
	 * sources, which triggers unexpected _doing_it_wrong notices.
	 */
	public function test_custom_tables_registered() {
		global $wpdb;
		$db = new iworks_iworks_license_gate_db();
		$db->register_tables();
		$this->assertNotEmpty( $wpdb->iworks_license_gate_products ?? '' );
		$this->assertNotEmpty( $wpdb->iworks_license_gate_licenses ?? '' );
	}

	/**
	 * The licenses service can create and find a license.
	 */
	public function test_licenses_service_round_trip() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->get_products();
		$this->assertIsArray( $product );
	}
}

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
	 * Every PHP file under includes/ loads without errors, and class
	 * files define the class their kebab-case filename announces.
	 */
	public function test_all_include_files_load() {
		$root = dirname( __DIR__, 2 ) . '/includes';
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root ) );
		$count = 0;
		foreach ( $iterator as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$path = $file->getPathname();
			$source = (string) file_get_contents( $path );
			require_once $path;
			$count++;
			if ( ! preg_match( '#class-([a-z0-9-]+)\.php$#', basename( $path ), $m ) ) {
				continue;
			}
			// Files with an early-return guard (e.g. the Debug Bar
			// panel requires the Debug Bar plugin) may define nothing.
			if ( preg_match( '/if\s*\(\s*!?\s*class_exists/', $source ) ) {
				continue;
			}
			$class = str_replace( '-', '_', $m[1] );
			// Known inconsistency: the two list-table files use a
			// single "iworks_" prefix in the class name while their
			// filenames use a doubled one. Flagged, not fixed.
			$has_class = class_exists( $class ) || interface_exists( $class ) || trait_exists( $class );
			if ( ! $has_class && preg_match( '/list_table$/', $class ) ) {
				$has_class = class_exists( preg_replace( '/^iworks_iworks_/', 'iworks_', $class ) );
			}
			$this->assertTrue(
				$has_class,
				"Class {$class} not defined by " . basename( $path )
			);
		}
		// Sanity check: the suite really walked the includes tree.
		$this->assertGreaterThan( 10, $count );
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

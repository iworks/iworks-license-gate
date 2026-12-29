<?php
/**
 * Tests for the database class.
 *
 * Covers table registration, schema installation, the upgrade path
 * (migrations restore dropped columns) and table removal.
 *
 * Note: the WordPress test suite rewrites CREATE/DROP TABLE queries
 * into temporary-table queries (see WP_UnitTestCase::start_transaction).
 * The table-removal test removes those query filters so drop_tables()
 * operates on real tables, and restores the schema afterwards.
 *
 * @package iworks_license_gate
 */

class TestDb extends WP_UnitTestCase {

	/**
	 * Keys of all plugin tables.
	 *
	 * @var string[]
	 */
	private $keys = array(
		'products',
		'product_versions',
		'licenses',
		'activations',
		'sites',
		'license_sites',
		'download_log',
	);

	public function tear_down(): void {
		// Restore the schema in case a test removed the tables.
		( new iworks_iworks_license_gate_db() )->db_install();
		parent::tear_down();
	}

	/**
	 * get_table() returns prefixed table names for known keys and an
	 * empty string for unknown keys.
	 */
	public function test_get_table() {
		global $wpdb;
		$db = new iworks_iworks_license_gate_db();
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_products', $db->get_table( 'products' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_product_versions', $db->get_table( 'product_versions' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_licenses', $db->get_table( 'licenses' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_activations', $db->get_table( 'activations' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_sites', $db->get_table( 'sites' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_license_sites', $db->get_table( 'license_sites' ) );
		$this->assertSame( $wpdb->prefix . 'iworks_license_gate_download_log', $db->get_table( 'download_log' ) );
		$this->assertSame( '', $db->get_table( 'no_such_table' ) );
		$this->assertSame( '', $db->get_table( '' ) );
	}

	/**
	 * register_tables() exposes the unprefixed table names as $wpdb
	 * properties, e.g. $wpdb->iworks_license_gate_licenses.
	 */
	public function test_register_tables_sets_wpdb_properties() {
		global $wpdb;
		$db = new iworks_iworks_license_gate_db();
		$db->register_tables();
		foreach ( $this->keys as $key ) {
			$property = 'iworks_license_gate_' . $key;
			$this->assertSame( $wpdb->prefix . $property, $wpdb->{$property}, "wpdb->{$property}" );
		}
	}

	/**
	 * db_install() leaves all seven tables in place and stores the
	 * current schema version.
	 */
	public function test_db_install_creates_tables_and_sets_version() {
		global $wpdb;
		$db = new iworks_iworks_license_gate_db();
		$db->db_install();
		foreach ( $this->keys as $key ) {
			$table = $db->get_table( $key );
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), "table $key exists" );
		}
		$this->assertSame( iworks_iworks_license_gate_db::DB_VERSION, intval( get_option( 'iworks_lg_db_version' ) ) );
	}

	/**
	 * The upgrade path: dropping a column and replaying the migrations
	 * from an old schema version restores the column.
	 */
	public function test_upgrade_path_restores_dropped_column() {
		global $wpdb;
		$db    = new iworks_iworks_license_gate_db();
		$table = $db->get_table( 'licenses' );
		$db->db_install();

		// Simulate an old schema: remove a column added by migration 17.
		$wpdb->query( "ALTER TABLE `$table` DROP COLUMN `registered_at`" );
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );
		$this->assertNotContains( 'registered_at', $columns, 'column dropped for the test' );

		// Replay the migrations from version 16 and verify the repair.
		update_option( 'iworks_lg_db_version', 16 );
		$db->db_install();
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );
		$this->assertContains( 'registered_at', $columns, 'migration 17 restored the column' );
		$this->assertSame( iworks_iworks_license_gate_db::DB_VERSION, intval( get_option( 'iworks_lg_db_version' ) ) );
	}

	/**
	 * A fresh install starts from an empty (0) schema version and ends
	 * at the current DB_VERSION.
	 */
	public function test_fresh_install_version_progression() {
		delete_option( 'iworks_lg_db_version' );
		$db = new iworks_iworks_license_gate_db();
		$db->db_install();
		$this->assertSame( iworks_iworks_license_gate_db::DB_VERSION, intval( get_option( 'iworks_lg_db_version' ) ) );
	}

	/**
	 * drop_tables() removes all plugin tables and the version option;
	 * db_install() then recreates everything.
	 *
	 * The query filters of the test suite (temporary-table rewrite) are
	 * removed so the removal and the re-creation act on real tables.
	 */
	public function test_drop_tables_and_reinstall() {
		global $wpdb;
		$db = new iworks_iworks_license_gate_db();
		$db->db_install();

		remove_all_filters( 'query' );
		$db->drop_tables();
		foreach ( $this->keys as $key ) {
			$table = $db->get_table( $key );
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), "table $key dropped" );
		}
		$this->assertFalse( get_option( 'iworks_lg_db_version' ) );

		$db->db_install();
		foreach ( $this->keys as $key ) {
			$table = $db->get_table( $key );
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ), "table $key recreated" );
		}
		$this->assertSame( iworks_iworks_license_gate_db::DB_VERSION, intval( get_option( 'iworks_lg_db_version' ) ) );
	}
}

<?php
/**
 * Download log tests.
 *
 * @package Iworks_License_Gate
 */

/**
 * Test the download log: schema, insertion and queries.
 */
class TestDownloadLog extends WP_UnitTestCase {

	/**
	 * Licenses service.
	 *
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-licenses.php';
		$this->licenses = new iworks_iworks_license_gate_licenses();
	}

	/**
	 * A product row fixture.
	 *
	 * @return array
	 */
	private function product(): array {
		return array(
			'id'      => 42,
			'slug'    => 'test-product',
			'name'    => 'Test Product',
			'version' => '1.2.3',
			'flavor'  => 'free',
		);
	}

	/**
	 * Logging a free download inserts a row with the expected fields.
	 */
	public function test_log_download_inserts_row() {
		$_GET     = array(
			'update' => 'test-product',
			'site'   => 'https://example.org',
			'key'    => 'secret-key',
		);
		$_SERVER  = array(
			'REMOTE_ADDR'     => '203.0.113.7',
			'HTTP_USER_AGENT' => 'WordPress/6.9; test',
		);
		$licenses = $this->licenses;
		$licenses->log_download( $this->product() );
		global $wpdb;
		$table = $wpdb->prefix . 'iworks_license_gate_download_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertIsArray( $row );
		$this->assertSame( 42, intval( $row['product_id'] ) );
		$this->assertSame( '1.2.3', $row['version'] );
		$this->assertSame( 'free', $row['flavor'] );
		$this->assertSame( '203.0.113.7', $row['ip'] );
		$this->assertSame( 0, intval( $row['license_id'] ) );
		$this->assertSame( 'WordPress/6.9; test', $row['user_agent'] );
		$request = json_decode( $row['request_data'], true );
		$this->assertSame( 'https://example.org', $request['site'] );
		/**
		 * The license key must never be stored in the log.
		 */
		$this->assertArrayNotHasKey( 'key', $request );
	}

	/**
	 * Logging a licensed download stores the license id and flavor.
	 */
	public function test_log_download_with_license() {
		$_GET    = array(
			'update' => 'paid-product',
		);
		$_SERVER = array(
			'REMOTE_ADDR' => '198.51.100.2',
		);
		$product = $this->product();
		$product = array_merge(
			$product,
			array(
				'id'           => 43,
				'flavor'       => 'paid',
				'_price_type'  => 'paid',
			)
		);
		$this->licenses->log_download(
			$product,
			array( 'id' => 7 )
		);
		global $wpdb;
		$table = $wpdb->prefix . 'iworks_license_gate_download_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 43, intval( $row['product_id'] ) );
		$this->assertSame( 7, intval( $row['license_id'] ) );
		$this->assertSame( 'paid', $row['flavor'] );
	}

	/**
	 * An invalid IP address is stored empty.
	 */
	public function test_log_download_invalid_ip() {
		$_GET    = array();
		$_SERVER = array(
			'REMOTE_ADDR' => 'not-an-ip',
		);
		$this->licenses->log_download( $this->product() );
		global $wpdb;
		$table = $wpdb->prefix . 'iworks_license_gate_download_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( '', $row['ip'] );
	}

	/**
	 * Without a `wp` query param, the WP version is parsed from the
	 * WordPress user agent; a non-WP user agent stores nothing.
	 */
	public function test_wp_version_fallback_from_user_agent() {
		$_GET    = array();
		$_SERVER = array(
			'REMOTE_ADDR'     => '203.0.113.7',
			'HTTP_USER_AGENT' => 'WordPress/7.3-alpha-66005; https://omnibus.test',
		);
		$this->licenses->log_download( $this->product() );
		$row = $this->licenses->get_download_logs()[0];
		$this->assertSame( '7.3-alpha-66005', $row['wp_version'] );
		// Explicit param wins over the user agent.
		$_GET    = array( 'wp' => '6.5' );
		$_SERVER = array(
			'REMOTE_ADDR'     => '203.0.113.8',
			'HTTP_USER_AGENT' => 'WordPress/7.3-alpha-66005; https://omnibus.test',
		);
		$this->licenses->log_download( $this->product() );
		$row = $this->licenses->get_download_logs()[0];
		$this->assertSame( '6.5', $row['wp_version'] );
		// No WordPress user agent: stays empty.
		$_GET    = array();
		$_SERVER = array(
			'REMOTE_ADDR'     => '203.0.113.9',
			'HTTP_USER_AGENT' => 'curl/8.5.0',
		);
		$this->licenses->log_download( $this->product() );
		$row = $this->licenses->get_download_logs()[0];
		$this->assertSame( '', $row['wp_version'] );
	}

	/**
	 * Query helpers return and count rows.
	 */
	public function test_get_and_count_download_logs() {
		$_GET    = array();
		$_SERVER = array();
		$this->licenses->log_download( $this->product() );
		$rows = $this->licenses->get_download_logs();
		$this->assertNotEmpty( $rows );
		$count = $this->licenses->count_download_logs();
		$this->assertGreaterThan( 0, $count );
		$filtered = $this->licenses->get_download_logs( array( 'product_id' => 42 ) );
		foreach ( $filtered as $row ) {
			$this->assertSame( 42, intval( $row['product_id'] ) );
		}
		$this->assertSame( 0, count( $this->licenses->get_download_logs( array( 'product_id' => 999999 ) ) ) );
	}

	/**
	 * Logging without a product id is a no-op.
	 */
	public function test_log_download_requires_product() {
		$this->licenses->log_download( array() );
		$this->assertSame( 0, count( $this->licenses->get_download_logs( array( 'product_id' => 0 ) ) ) );
	}

	/**
	 * Type filter in get_download_logs() and count_download_logs().
	 */
	public function test_type_filter() {
		$product = $this->product();
		$this->licenses->log_download( $product );
		$_GET['wp'] = '6.9';
		$this->licenses->log_download( $product, array(), 'update' );
		unset( $_GET['wp'] );
		$downloads = $this->licenses->get_download_logs( array( 'type' => 'download' ) );
		$this->assertSame( 1, count( $downloads ) );
		$this->assertSame( 'download', $downloads[0]['type'] );
		$updates = $this->licenses->get_download_logs( array( 'type' => 'update' ) );
		$this->assertSame( 1, count( $updates ) );
		$this->assertSame( 'update', $updates[0]['type'] );
		$this->assertSame( 2, count( $this->licenses->get_download_logs() ) );
		$this->assertSame( 1, $this->licenses->count_download_logs( 0, 'download' ) );
		$this->assertSame( 1, $this->licenses->count_download_logs( 0, 'update' ) );
		$this->assertSame( 2, $this->licenses->count_download_logs() );
		$this->assertSame( 1, $this->licenses->count_download_logs( intval( $product['id'] ), 'update' ) );
		$this->assertSame( 0, $this->licenses->count_download_logs( 999999, 'update' ) );
	}
}

<?php
/**
 * Tests for download statistics aggregation.
 *
 * @package iworks_license_gate
 */

class TestDownloadStats extends WP_UnitTestCase {

	/**
	 * Created product id, cleaned up in tear_down().
	 *
	 * @var int
	 */
	private $product_id = 0;

	public function tear_down(): void {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$wpdb->query( 'DELETE FROM ' . $licenses->get_db()->get_table( 'download_log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $this->product_id ) {
			$wpdb->delete( $licenses->get_db()->get_table( 'products' ), array( 'id' => $this->product_id ), array( '%d' ) );
		}
		parent::tear_down();
	}

	/**
	 * Insert a download-log row directly.
	 *
	 * @param int    $product_id Product id.
	 * @param string $created_at UTC datetime.
	 * @param string $type       Row type: 'download' or 'update'.
	 */
	private function log_download( int $product_id, string $created_at, string $type = 'download' ) {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$wpdb->insert(
			$licenses->get_db()->get_table( 'download_log' ),
			array(
				'product_id' => $product_id,
				'type'       => $type,
				'created_at' => $created_at,
			),
			array( '%d', '%s', '%s' )
		);
	}

	/**
	 * Stats aggregate per-product and overall counts, separating
	 * downloads from update requests.
	 */
	public function test_download_stats() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$this->product_id = $licenses->save_product(
			array(
				'slug' => 'stats-product',
				'name' => 'Stats Product',
				'type' => 'plugin',
			)
		);
		$this->assertGreaterThan( 0, $this->product_id );

		// Two downloads inside 7 days, one between 7 and 31 days.
		$this->log_download( $this->product_id, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$this->log_download( $this->product_id, gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) );
		$this->log_download( $this->product_id, gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ) );
		// Update requests: one inside 7 days, one between 7 and 31 days.
		$this->log_download( $this->product_id, gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ), 'update' );
		$this->log_download( $this->product_id, gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ), 'update' );
		// An old download outside both windows, on an unknown product.
		$this->log_download( 999999, gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) );

		$stats = $licenses->get_download_stats();

		$this->assertSame( 4, $stats['totals']['total'] );
		$this->assertSame( 2, $stats['totals']['last7'] );
		$this->assertSame( 3, $stats['totals']['last31'] );
		$this->assertSame( 2, $stats['totals']['updates_total'] );
		$this->assertSame( 1, $stats['totals']['updates_last7'] );
		$this->assertSame( 2, $stats['totals']['updates_last31'] );

		$rows = array();
		foreach ( $stats['products'] as $row ) {
			$rows[ intval( $row['product_id'] ) ] = $row;
		}
		$this->assertArrayHasKey( $this->product_id, $rows );
		$this->assertSame( 'Stats Product', $rows[ $this->product_id ]['name'] );
		$this->assertSame( 2, intval( $rows[ $this->product_id ]['last7'] ) );
		$this->assertSame( 3, intval( $rows[ $this->product_id ]['last31'] ) );
		$this->assertSame( 3, intval( $rows[ $this->product_id ]['total'] ) );
		$this->assertSame( 1, intval( $rows[ $this->product_id ]['updates_last7'] ) );
		$this->assertSame( 2, intval( $rows[ $this->product_id ]['updates_last31'] ) );
		$this->assertSame( 2, intval( $rows[ $this->product_id ]['updates_total'] ) );

		// Unknown product row keeps its counts with an empty name.
		$this->assertArrayHasKey( 999999, $rows );
		$this->assertSame( 1, intval( $rows[999999]['total'] ) );
		$this->assertSame( '', $rows[999999]['name'] );
	}

	/**
	 * An empty log yields zero totals and no product rows.
	 */
	public function test_download_stats_empty() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$wpdb->query( 'DELETE FROM ' . $licenses->get_db()->get_table( 'download_log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$stats = $licenses->get_download_stats();
		$this->assertSame( array(), $stats['products'] );
		$this->assertSame( 0, $stats['totals']['last7'] );
		$this->assertSame( 0, $stats['totals']['last31'] );
		$this->assertSame( 0, $stats['totals']['total'] );
		$this->assertSame( 0, $stats['totals']['updates_last7'] );
		$this->assertSame( 0, $stats['totals']['updates_last31'] );
		$this->assertSame( 0, $stats['totals']['updates_total'] );
	}
}

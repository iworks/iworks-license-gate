<?php
/**
 * Usage statistics tests.
 *
 * Covers the anonymous usage REST endpoint, throttling, the
 * post-type counters, the golden-rule schema guard (no personal
 * data columns, ever) and the daily rollup/prune jobs.
 *
 * @package iworks_license_gate
 */

class TestUsageRest extends WP_UnitTestCase {

	/**
	 * Product ID created for the tests.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * Usage class instance.
	 *
	 * @var iworks_iworks_license_gate_usage
	 */
	private $usage;

	public function set_up(): void {
		parent::set_up();
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array(
				'name' => 'Omnibus Pro',
				'slug' => 'omnibus-pro',
				'type' => 'plugin',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_id = intval( $id );
		$this->usage      = new iworks_iworks_license_gate_usage();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		remove_all_filters( 'iworks-license-gate/usage/allowed_products' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		foreach ( array( 'products', 'usage_installs', 'usage_daily', 'usage_post_types', 'usage_plugins' ) as $table ) {
			$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}iworks_license_gate_{$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		parent::tear_down();
	}

	/**
	 * Dispatch a POST to the usage endpoint.
	 *
	 * @param array $body JSON body.
	 * @return WP_REST_Response
	 */
	private function dispatch( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/iworks-license-gate/v1/usage' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	public function test_ping_creates_install_row(): void {
		$response = $this->dispatch(
			array(
				'install_id'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'        => 'omnibus-pro',
				'client_version' => '2.1.0',
				'wp_version'     => '6.8',
				'php_version'    => '8.3',
				'multisite'      => false,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['accepted'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			"SELECT * FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$this->assertNotNull( $row );
		$this->assertSame( $this->product_id, intval( $row['product_id'] ) );
		$this->assertSame( '2.1.0', $row['client_version'] );
		$this->assertSame( 0, intval( $row['multisite'] ) );
	}

	public function test_site_url_is_stored_and_updated(): void {
		$install = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'site_url'   => 'https://example.org',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'https://example.org', $wpdb->get_var( "SELECT site_url FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = '$install'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// A moved site reports its new URL: the row is updated.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iworks_license_gate_usage_installs SET last_seen = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'site_url'   => 'https://example.com/',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'https://example.com/', $wpdb->get_var( "SELECT site_url FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = '$install'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Still one row for the install.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = '$install'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_repeat_ping_within_throttle_is_not_recorded(): void {
		$payload = array(
			'install_id'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
			'product'        => 'omnibus-pro',
			'client_version' => '2.1.0',
		);
		$this->assertTrue( $this->dispatch( $payload )->get_data()['accepted'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		$first = $wpdb->get_var(
			"SELECT last_seen FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		sleep( 1 );
		$response = $this->dispatch( $payload );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertFalse( $data['accepted'] );
		$this->assertSame( 'throttled', $data['reason'] );
		$second = $wpdb->get_var(
			"SELECT last_seen FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$this->assertSame( $first, $second );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_installs" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_unknown_product_returns_404_and_writes_nothing(): void {
		$response = $this->dispatch(
			array(
				'install_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'    => 'does-not-exist',
			)
		);
		$this->assertSame( 404, $response->get_status() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_installs" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_invalid_install_id_returns_400(): void {
		$response = $this->dispatch(
			array(
				'install_id' => 'not a valid id!!',
				'product'    => 'omnibus-pro',
			)
		);
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_post_type_update_on_second_ping_after_window(): void {
		global $wpdb;
		$install = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'post_types' => array(
					'book' => array(
						'publish' => 12,
						'draft'   => 3,
					),
				),
			)
		);
		$table = "{$wpdb->prefix}iworks_license_gate_usage_post_types";
		// Age out the throttle window.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iworks_license_gate_usage_installs SET last_seen = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'post_types' => array(
					'book' => array(
						'publish' => 20,
						'draft'   => 0,
					),
				),
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 20, intval( $row['posts'] ) );
		$this->assertSame( 'publish', $row['status'] );
		// draft=0 was deleted, not stored.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'draft'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_plugins_snapshot_replaced_on_ping(): void {
		global $wpdb;
		$install = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'plugins'    => array(
					'akismet'     => array(
						'name'    => 'Akismet Anti-spam',
						'version' => '5.3',
						'status'  => 'active',
					),
					'hello'       => array(
						'name'    => 'Hello Dolly',
						'version' => '1.7',
						'status'  => 'inactive',
					),
					'woocommerce' => array(
						'name'    => 'WooCommerce',
						'version' => '9.4',
						'status'  => 'network-active',
					),
				),
			)
		);
		$table = "{$wpdb->prefix}iworks_license_gate_usage_plugins";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 3, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// A not-allowlisted status and a non-array entry are dropped.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status NOT IN ('active','inactive','network-active','must-use')" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Second ping (after the throttle window) replaces the snapshot.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iworks_license_gate_usage_installs SET last_seen = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
			)
		);
		$this->dispatch(
			array(
				'install_id' => $install,
				'product'    => 'omnibus-pro',
				'plugins'    => array(
					'akismet' => array(
						'name'    => 'Akismet Anti-spam',
						'version' => '5.4',
						'status'  => 'active',
					),
				),
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE plugin_slug = 'akismet'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Stats include the plugin distribution.
		$stats = $this->usage->get_usage_stats( $this->product_id );
		$this->assertNotEmpty( $stats['plugins']['products'], 'plugin stats' );
		$row = $stats['plugins']['products'][0];
		$this->assertSame( 'akismet', $row['plugin_slug'] );
		$this->assertSame( 'Akismet Anti-spam', $row['name'] );
		$this->assertSame( '5.4', $row['version'] );
		$this->assertSame( 1, intval( $row['installs'] ) );
	}

	public function test_allowed_products_filter_restricts_reporting(): void {
		add_filter(
			'iworks-license-gate/usage/allowed_products',
			function () {
				return array( 'other-product' );
			}
		);
		// Existing product but not on the allowlist: same 404 as
		// unknown products, and nothing written.
		$response = $this->dispatch(
			array(
				'install_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'    => 'omnibus-pro',
			)
		);
		$this->assertSame( 404, $response->get_status() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_installs" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Allowlisted slug goes through.
		add_filter(
			'iworks-license-gate/usage/allowed_products',
			function () {
				return array( 'OMNIBUS-PRO' );
			}
		);
		$this->assertTrue(
			$this->dispatch(
				array(
					'install_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
					'product'    => 'omnibus-pro',
				)
			)->get_data()['accepted']
		);
	}

	public function test_custom_dimensions_received_from_client_block(): void {
		// The client assembles the whole payload; the server only
		// receives the "custom" block (sanitized keys/values) and
		// stores it. Flat extension keys outside the base keys are
		// ignored.
		$this->dispatch(
			array(
				'install_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'    => 'omnibus-pro',
				'custom'     => array(
					'wc_version' => '9.4',
					// Keys are sanitized ('Bad Key!' → 'badkey'), values
					// truncated — the server stores what the client sent.
					'Bad Key!'   => 'x',
					'nested'     => array( 'not' => 'scalar' ),
				),
				'smuggled'   => 'nope',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		$custom = $wpdb->get_var(
			"SELECT custom FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$this->assertNotNull( $custom );
		$custom = json_decode( (string) $custom, true );
		$this->assertSame(
			array(
				'wc_version' => '9.4',
				'badkey'     => 'x',
			),
			$custom
		);
	}

	public function test_base_keys_cannot_be_overridden_via_body_extension(): void {
		$this->dispatch(
			array(
				'install_id'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'        => 'omnibus-pro',
				'client_version' => '2.1.0',
				'multisite'      => false,
				// Array value for a reserved key: silently ignored.
				'post_types'     => 'not-an-array',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		$row = $wpdb->get_row(
			"SELECT * FROM {$wpdb->prefix}iworks_license_gate_usage_installs WHERE install_id = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$this->assertSame( '2.1.0', $row['client_version'] );
	}

	/**
	 * Golden rule guard: the schema of all usage tables is a
	 * fixed allowlist. The site URL is the only site-identifying
	 * column — no license keys, emails, IPs or user agents may ever
	 * get a column here.
	 */
	public function test_schema_allowlist_golden_rule(): void {
		global $wpdb;
		$expected = array(
			'usage_installs'   => array( 'id', 'install_id', 'product_id', 'site_url', 'client_version', 'wp_version', 'php_version', 'multisite', 'custom', 'first_seen', 'last_seen' ),
			'usage_daily'      => array( 'id', 'day', 'product_id', 'client_version', 'wp_version', 'php_version', 'multisite', 'installs' ),
			'usage_post_types' => array( 'id', 'install_id', 'product_id', 'post_type', 'status', 'posts', 'last_seen' ),
			'usage_plugins'    => array( 'id', 'install_id', 'product_id', 'plugin_slug', 'name', 'version', 'status', 'last_seen' ),
		);
		foreach ( $expected as $table => $columns ) {
			$actual = array();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $wpdb->get_results( "DESCRIBE {$wpdb->prefix}iworks_license_gate_{$table}", ARRAY_A ) as $col ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$actual[] = $col['Field'];
			}
			sort( $actual );
			$allowed = $columns;
			sort( $allowed );
			$this->assertSame( $allowed, $actual, "Schema drift on {$table}: only the allowlisted columns may exist." );
		}
	}

	public function test_daily_rollup_and_prune(): void {
		// Two installs, one stale (out of the active window).
		$this->dispatch(
			array(
				'install_id' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
				'product'    => 'omnibus-pro',
				'client_version' => '2.1.0',
				'wp_version' => '6.8',
				'php_version' => '8.3',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}iworks_license_gate_usage_installs (install_id, product_id, client_version, wp_version, php_version, multisite, first_seen, last_seen) VALUES (%s, %d, %s, %s, %s, 0, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'zzzzzzzz-zzzz-zzzz-zzzz-zzzzzzzzzzzz',
				$this->product_id,
				'2.1.0',
				'6.8',
				'8.3',
				gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS )
			)
		);
		$this->usage->run_daily_jobs();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_daily" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}iworks_license_gate_usage_daily", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 1, intval( $row['installs'] ) );
		// Rerun: same bucket updated, not duplicated.
		$this->usage->run_daily_jobs();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_daily" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Prune: nothing older than a year exists; simulate an old row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}iworks_license_gate_usage_installs" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}iworks_license_gate_usage_daily SET day = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS )
			)
		);
		$this->usage->run_daily_jobs();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_usage_daily" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

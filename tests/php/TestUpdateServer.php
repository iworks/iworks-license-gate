<?php
/**
 * Update server endpoint tests.
 *
 * @package Iworks_License_Gate
 */

/**
 * Test the ?update= / /update/ endpoint: rewrite plumbing, the license
 * gate, the free-package fallback and rate limiting.
 */
class TestUpdateServer extends WP_UnitTestCase {

	/**
	 * Thrown by the captured wp_die handler.
	 */
	const DIE_EXCEPTION = 'iwlg-test-die';

	/**
	 * Update server instance.
	 *
	 * @var iworks_iworks_license_gate_update_server
	 */
	private $server;

	/**
	 * Slugs used by the tests, for cleanup.
	 *
	 * @var int[]
	 */
	private $product_ids = array();

	/**
	 * Slugs that reached the stream in the current request.
	 *
	 * @var string[]
	 */
	private $reached = array();

	/**
	 * Product rows that reached the stream in the current request.
	 *
	 * @var array[]
	 */
	private $reached_products = array();

	/**
	 * Output (JSON) produced by the current request.
	 *
	 * @var string
	 */
	private $output = '';

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-update-server.php';
		$this->server = new iworks_iworks_license_gate_update_server();
		/**
		 * The hook fires inside stream_package before any output; throw
		 * from it to stop the stream (which would exit the process).
		 * Registered once, so requests never accumulate handlers.
		 */
		add_action(
			'iworks-license-gate/update/before_serve_package',
			function ( $license, $product ) {
				$this->reached[]          = (string) $product['slug'];
				$this->reached_products[] = $product;
				throw new Exception( 'stream-stopped' );
			},
			10,
			2
		);
		/**
		 * Make wp_send_json()/fail() catchable: in AJAX mode wp_die()
		 * consults a filterable handler. Start from a clean slate,
		 * because other tests may have left handlers behind.
		 */
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		remove_all_filters( 'wp_die_ajax_handler' );
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function ( $message = '', $title = '', $args = array() ) {
					throw new Exception( TestUpdateServer::DIE_EXCEPTION );
				};
			}
		);
		$_GET    = array();
		$_SERVER = array(
			'REQUEST_URI'     => '/update/test',
			'REMOTE_ADDR'     => '203.0.113.10',
			'HTTP_USER_AGENT' => 'WordPress/6.9; test',
			'HTTP_ACCEPT'     => '',
		);
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_actions( 'iworks-license-gate/update/before_serve_package' );
		foreach ( $this->product_ids as $product_id ) {
			( new iworks_iworks_license_gate_licenses() )->delete_product( intval( $product_id ) );
		}
		$this->product_ids = array();
		// Remove logged update/download rows so counts do not leak.
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . ( new iworks_iworks_license_gate_licenses() )->get_db()->get_table( 'download_log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		parent::tear_down();
	}

	/**
	 * Run handle_request() and collect packages that reached the stream.
	 *
	 * @return string[] Slugs that reached serve_package.
	 */
	private function run_request(): array {
		$this->reached          = array();
		$this->reached_products = array();
		$this->output           = '';
		ob_start();
		try {
			$this->server->handle_request();
		} catch ( Exception $e ) {
			if ( getenv( 'IWLG_DEBUG' ) && 'stream-stopped' !== $e->getMessage() ) {
				fwrite( STDERR, 'EXC: ' . $e->getMessage() . "\n" );
			}
			// The die exception or anything other than the stream hook
			// means the request was rejected; reached stays as-is.
		}
		$this->output = ob_get_clean();
		return $this->reached;
	}

	/**
	 * Create a product with a published version and a package file.
	 *
	 * @param string $slug   Product slug.
	 * @param array  $args   Extra product fields (has_free, flavor ...).
	 * @param string $flavor Version price type (paid or free).
	 * @return int Product id.
	 */
	private function make_product( string $slug, array $args = array(), string $flavor = 'paid' ): int {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array_merge(
				array(
					'slug' => $slug,
					'name' => 'US ' . $slug,
					'type' => 'plugin',
				),
				$args
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_ids[] = intval( $id );
		$licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '1.0.0',
				'publish_date' => '2026-01-01',
				'status'       => 'published',
				'price_type'   => $flavor,
			)
		);
		$storage = get_temp_dir() . 'iwlg-us-storage';
		$dir     = $storage . '/plugin/' . $slug . '/' . $flavor;
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		file_put_contents( $dir . '/' . $slug . '.1.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		return intval( $id );
	}

	/**
	 * Create an active license for a product.
	 *
	 * @param int    $product_id Product id.
	 * @param string $site       Site to activate.
	 * @return string License key.
	 */
	private function make_license( int $product_id, string $site = '' ): string {
		$licenses = new iworks_iworks_license_gate_licenses();
		$license  = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'owner_email' => 'update-server@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		if ( '' !== $site ) {
			$activated = $licenses->activate_site( $license['license_key'], $site );
			$this->assertFalse( is_wp_error( $activated ) );
		}
		return (string) $license['license_key'];
	}

	/**
	 * The endpoint registers its three query vars.
	 */
	public function test_query_vars_registered() {
		$vars = $this->server->filter_query_vars( array( 'p' ) );
		$this->assertContains( 'iwlg_update', $vars );
		$this->assertContains( 'iwlg_key', $vars );
		$this->assertContains( 'iwlg_site', $vars );
		$this->assertContains( 'p', $vars );
	}

	/**
	 * The rewrite rule /update/<slug>/<key>/<site>/ is registered.
	 */
	public function test_rewrite_rule_registered() {
		global $wp_rewrite;
		$this->server->add_rewrite_rule();
		$this->assertArrayHasKey( '^update/([^/]+)/([^/]+)/([^/]+)/?$', $wp_rewrite->extra_rules_top );
	}

	/**
	 * Download endpoints are excluded from speculative loading.
	 */
	public function test_speculative_loading_paths() {
		$paths = $this->server->exclude_speculative_loading( array() );
		$this->assertContains( '/update/*', $paths );
		$this->assertContains( '/wp-json/iworks-license-gate/*', $paths );
	}

	/**
	 * Without an update parameter the request is ignored.
	 */
	public function test_no_parameter_is_ignored() {
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * An unknown slug is rejected, not served.
	 */
	public function test_unknown_slug_is_rejected() {
		$_GET['update'] = 'no-such-plugin';
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A free product serves the package without any key.
	 */
	public function test_free_product_serves_package() {
		$this->make_product( 'us-free', array( 'flavor' => 'free' ), 'free' );
		$_GET['update'] = 'us-free';
		$this->assertSame( array( 'us-free' ), $this->run_request() );
	}

	/**
	 * A paid product without a key and without a free package is blocked.
	 */
	public function test_paid_product_without_key_is_blocked() {
		$this->make_product( 'us-paid' );
		$_GET['update'] = 'us-paid';
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A paid product with an invalid key is blocked. A keyed request
	 * never falls back to a free package.
	 */
	public function test_paid_product_with_invalid_key_is_blocked() {
		$this->make_product( 'us-paid-key' );
		$_GET['update'] = 'us-paid-key';
		$_GET['key']    = 'not-a-real-key';
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A paid product with a valid key but no site is blocked: the same
	 * rule as the REST /download route — a bare key never fetches a
	 * paid package.
	 */
	public function test_paid_product_without_site_is_blocked() {
		$product_id = $this->make_product( 'us-paid-nosite' );
		$key        = $this->make_license( $product_id );
		$_GET['update'] = 'us-paid-nosite';
		$_GET['key']    = $key;
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A paid product with a valid key and an activated site is served.
	 */
	public function test_paid_product_with_valid_key_and_site_is_served() {
		$product_id = $this->make_product( 'us-paid-ok' );
		$key        = $this->make_license( $product_id, 'https://paid-ok.example.org' );
		$_GET['update']   = 'us-paid-ok';
		$_GET['key']      = $key;
		$_GET['site-url'] = 'https://paid-ok.example.org';
		$this->assertSame( array( 'us-paid-ok' ), $this->run_request() );
	}

	/**
	 * A valid key with a site that is not registered on the license is
	 * blocked.
	 */
	public function test_paid_product_with_wrong_site_is_blocked() {
		$product_id = $this->make_product( 'us-paid-site' );
		$key        = $this->make_license( $product_id, 'https://bound.example.org' );
		$_GET['update']   = 'us-paid-site';
		$_GET['key']      = $key;
		$_GET['site-url'] = 'https://intruder.example.org';
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * More than 20 requests in the rate-limit window are rejected.
	 */
	public function test_rate_limit_blocks_after_twenty_requests() {
		$this->make_product( 'us-free-rl', array( 'flavor' => 'free' ), 'free' );
		$_GET['update'] = 'us-free-rl';
		$served         = 0;
		for ( $i = 0; $i < 25; $i++ ) {
			if ( array( 'us-free-rl' ) === $this->run_request() ) {
				++$served;
			}
		}
		$this->assertSame( 20, $served );
	}

	/**
	 * Info mode (?info=1) returns a JSON update payload instead of the
	 * package: name, version, download URL and changelog section.
	 */
	public function test_info_mode_returns_json_payload() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array(
				'slug'      => 'us-info',
				'name'      => 'US Info',
				'type'      => 'plugin',
				'flavor'    => 'free',
				'changelog' => "# 1.0.0\n- First release",
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_ids[] = intval( $id );
		$licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '1.0.0',
				'publish_date' => '2026-01-01',
				'status'       => 'published',
				'price_type'   => 'free',
			)
		);
		$storage = get_temp_dir() . 'iwlg-us-storage';
		$dir     = $storage . '/plugin/us-info/free';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		file_put_contents( $dir . '/us-info.1.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );

		$_GET['update'] = 'us-info';
		$_GET['info']   = '1';
		$this->run_request();
		/**
		 * Info mode answers with JSON and never streams a package.
		 */
		$this->assertSame( array(), $this->reached );
		$data = json_decode( $this->output, true );
		$this->assertIsArray( $data, 'Response must be JSON: ' . $this->output );
		$this->assertSame( 'us-info', $data['slug'] );
		$this->assertSame( 'US Info', $data['name'] );
		$this->assertSame( '1.0.0', $data['version'] );
		$this->assertStringContainsString( 'update=us-info', $data['download_url'] );
		$this->assertStringContainsString( 'First release', $data['sections']['changelog'] );

		/**
		 * The update request is logged with type 'update' for the
		 * Statistics page, with product and remote data.
		 */
		global $wpdb;
		global $wpdb;
		$log_table = ( new iworks_iworks_license_gate_licenses() )->get_db()->get_table( 'download_log' );
		$row       = $wpdb->get_row( "SELECT * FROM {$log_table} ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- internal table name.
		$this->assertIsArray( $row );
		$this->assertSame( 'update', $row['type'] );
		$this->assertSame( 'us-info', (string) ( new iworks_iworks_license_gate_licenses() )->get_product( intval( $row['product_id'] ) )['slug'] );
		$this->assertSame( '1.0.0', $row['version'] );
		$this->assertSame( 0, intval( $row['license_id'] ), 'free product logs without a license' );
		$this->assertArrayHasKey( 'wp_version', $row );
		$this->assertNotEmpty( $row['request_data'], 'remote request data is stored' );
	}

	/**
	 * An expired license key is rejected even with a valid format.
	 */
	public function test_expired_key_is_blocked() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $this->make_product( 'us-expired' );
		$license  = $licenses->create_license(
			array(
				'product_id'  => $id,
				'owner_email' => 'update-server@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		if ( ! is_array( $license ) ) {
			$this->markTestSkipped( 'create_license refuses an already expired date.' );
		}
		$_GET['update'] = 'us-expired';
		$_GET['key']    = (string) $license['license_key'];
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A key from another product is rejected: a license never covers a
	 * plugin it was not bought for.
	 */
	public function test_key_for_other_product_is_blocked() {
		$id_a = $this->make_product( 'us-own-product' );
		$this->make_product( 'us-other-product' );
		$key = $this->make_license( $id_a, 'https://owner.example.org' );
		$_GET['update']   = 'us-other-product';
		$_GET['key']      = $key;
		$_GET['site-url'] = 'https://owner.example.org';
		$this->assertSame( array(), $this->run_request() );
	}

	/**
	 * A keyless request for a paid product with a free package is
	 * downgraded to the free flavor and serves the free version.
	 */
	public function test_keyless_request_downgrades_to_free_package() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array(
				'slug'     => 'us-downgrade',
				'name'     => 'US Downgrade',
				'type'     => 'plugin',
				'has_free' => true,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_ids[] = intval( $id );
		$licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '2.0.0',
				'publish_date' => '2026-02-01',
				'status'       => 'published',
				'price_type'   => 'paid',
			)
		);
		$licenses->save_product_version(
			array(
				'product_id'   => intval( $id ),
				'version'      => '1.5.0',
				'publish_date' => '2026-01-01',
				'status'       => 'published',
				'price_type'   => 'free',
			)
		);
		$storage = get_temp_dir() . 'iwlg-us-storage';
		foreach ( array( 'free', 'paid' ) as $flavor ) {
			$dir = $storage . '/plugin/us-downgrade/' . $flavor;
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}
		}
		file_put_contents( $storage . '/plugin/us-downgrade/free/us-downgrade.1.5.0.zip', 'free-zip' );
		file_put_contents( $storage . '/plugin/us-downgrade/paid/us-downgrade.2.0.0.zip', 'paid-zip' );
		update_option( 'iworks_lg_storage_path', $storage );

		$_GET['update'] = 'us-downgrade';
		$this->assertSame( array( 'us-downgrade' ), $this->run_request() );
		$this->assertCount( 1, $this->reached_products );
		$this->assertSame( 'free', $this->reached_products[0]['flavor'] );
		$this->assertSame( '1.5.0', (string) $this->reached_products[0]['version'] );
	}
}

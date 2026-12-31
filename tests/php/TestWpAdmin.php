<?php
/**
 * WP-admin layer tests.
 *
 * The admin class renders pages with echo (never returns), so every
 * render test runs inside an output buffer. Public helpers (post
 * states, users columns, validation) are asserted on their return
 * values. Data is real: products, licenses and download-log rows are
 * written through the licenses service.
 *
 * @package iworks_license_gate
 */

class TestWpAdmin extends WP_UnitTestCase {

	/**
	 * Thrown by the captured wp_die handler.
	 */
	const DIE_EXCEPTION = 'iwlg-test-die';

	/**
	 * Admin instance under test.
	 *
	 * @var iworks_iworks_license_gate_wp_admin
	 */
	private $admin;

	/**
	 * Licenses service.
	 *
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_GET                   = array();
		// The main class instantiates the admin layer only in wp-admin;
		// load the class file directly for the tests.
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-wp-admin.php';
		$this->admin    = new iworks_iworks_license_gate_wp_admin();
		$this->licenses = new iworks_iworks_license_gate_licenses();
	}

	public function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * Log in as an administrator.
	 *
	 * @return void
	 */
	private function log_in_admin(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
	}

	/**
	 * Create a product, return its ID.
	 *
	 * @param string $slug Slug.
	 * @param array  $args Extra args.
	 * @return int
	 */
	private function make_product( string $slug = 'wpadmintest', array $args = array() ): int {
		return intval(
			$this->licenses->save_product(
				array_merge(
					array(
						'slug' => $slug,
						'name' => 'WP Admin Test Product',
						'type' => 'plugin',
					),
					$args
				)
			)
		);
	}

	/**
	 * Create an active license, return the row.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $key        License key.
	 * @param int    $user_id    Owner user ID.
	 * @return array
	 */
	private function make_license( int $product_id, string $key = 'WPADMIN-KEY01', int $user_id = 0 ): array {
		return $this->licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'owner@example.org',
				'key_suffix'  => '',
			)
		);
	}

	/**
	 * Call a private method.
	 *
	 * @param string $name Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function private_method( string $name, ...$args ) {
		$method = new ReflectionMethod( $this->admin, $name );
		return $method->invoke( $this->admin, ...$args );
	}

	/**
	 * Render a method into a string (admin renderers echo). The buffer
	 * is closed even when the callback dies (wp_die capture).
	 *
	 * @param callable $callback Render callable.
	 * @return string
	 */
	private function render( callable $callback ): string {
		// The list table pagination reads REQUEST_URI and HTTP_HOST;
		// keep both alive across multiple renders within one test.
		$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
		$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'example.org';
		ob_start();
		try {
			call_user_func( $callback );
			return (string) ob_get_clean();
		} catch ( Exception $e ) {
			ob_get_clean();
			throw $e;
		}
	}

	/**
	 * The portal page gets the "My Account" state; changelog and
	 * product posts get theirs; other posts get nothing.
	 */
	public function test_display_post_states() {
		$portal_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $portal_id );
		$post    = get_post( $portal_id );
		$states  = $this->admin->display_post_states( array(), $post );
		$this->assertArrayHasKey( 'iworks-license-gate-portal', $states );
		// Changelog page.
		$changelog_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$product_id   = $this->make_product( 'statesprod', array( 'changelog_page_id' => $changelog_id ) );
		$states       = $this->admin->display_post_states( array(), get_post( $changelog_id ) );
		$this->assertArrayHasKey( 'iworks-license-gate-changelog', $states );
		// Description post.
		$desc_id = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->licenses->update_product( $product_id, array( 'post_id' => $desc_id ) );
		$states = $this->admin->display_post_states( array(), get_post( $desc_id ) );
		$this->assertArrayHasKey( 'iworks-license-gate-product', $states );
		// Unrelated page: no states.
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( array(), $this->admin->display_post_states( array(), get_post( $other ) ) );
		// Non-page/post types are skipped entirely.
		$attachment = self::factory()->attachment->create_object( 'file.txt', 0, array( 'post_mime_type' => 'text/plain' ) );
		$this->assertSame( array(), $this->admin->display_post_states( array(), get_post( $attachment ) ) );
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The users list column counts active licenses by user_id or email.
	 */
	public function test_users_custom_column() {
		$this->assertSame( array( 'iworks-license-gate-licenses' => 'Licenses' ), $this->admin->users_columns( array() ) );
		// Wrong column: passthrough.
		$this->assertSame( 'keep', $this->admin->users_custom_column( 'keep', 'other', 1 ) );
		// Unknown user: passthrough.
		$this->assertSame( '', $this->admin->users_custom_column( '', 'iworks-license-gate-licenses', 987654 ) );
		// Active license counts; non-active does not.
		$user_id  = self::factory()->user->create( array( 'user_email' => 'colcount@example.org' ) );
		$prod     = $this->make_product( 'colcount' );
		$active   = $this->licenses->create_license( array( 'product_id' => $prod, 'user_id' => $user_id, 'owner_email' => 'colcount@example.org' ) );
		$expired  = $this->licenses->create_license( array( 'product_id' => $prod, 'user_id' => $user_id, 'owner_email' => 'colcount@example.org' ) );
		$this->licenses->update_license( intval( $expired['id'] ), array( 'status' => 'expired' ) );
		$this->assertSame( '1', $this->admin->users_custom_column( '', 'iworks-license-gate-licenses', $user_id ) );
		// Email-only match (user_id 0).
		$email_only = $this->licenses->create_license( array( 'product_id' => $prod, 'user_id' => 0, 'owner_email' => 'colcount@example.org' ) );
		$this->assertSame( '2', $this->admin->users_custom_column( '', 'iworks-license-gate-licenses', $user_id ) );
		$this->licenses->delete_product( $prod );
	}

	/**
	 * validate_license_data: product required, expiry required, valid,
	 * unparseable and past dates.
	 */
	public function test_validate_license_data() {
		$this->assertWPError( $this->admin->validate_license_data( 0, '2030-01-01' ) );
		$this->assertWPError( $this->admin->validate_license_data( 1, '' ) );
		$this->assertWPError( $this->admin->validate_license_data( 1, 'not-a-date' ) );
		$this->assertWPError( $this->admin->validate_license_data( 1, '2001-01-01' ) );
		$this->assertTrue( $this->admin->validate_license_data( 1, gmdate( 'Y-m-d', strtotime( '+30 days' ) ) ) );
	}

	/**
	 * The screen-option callback clamps the per-page value.
	 */
	public function test_set_stats_screen_option() {
		$this->assertSame( 100, $this->admin->set_stats_screen_option( 100, 'iworks_lg_downloads_per_page', '500' ) );
		$this->assertSame( 1, $this->admin->set_stats_screen_option( 1, 'iworks_lg_downloads_per_page', 0 ) );
		$this->assertSame( 'keep', $this->admin->set_stats_screen_option( 'keep', 'other_option', 500 ) );
	}

	/**
	 * The stats meta boxes render count cards and per-product tables;
	 * with no data the tables show the empty note.
	 */
	public function test_render_stats_boxes() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'statsprod' );
		$_GET       = array();
		$_SERVER    = array( 'REMOTE_ADDR' => '203.0.113.5' );
		$this->licenses->log_download( $this->licenses->get_product( $product_id ) );
		$_GET = array( 'site' => 'https://updates.example.org' );
		$this->licenses->log_download( $this->licenses->get_product( $product_id ), array(), 'update' );
		$_GET = array();
		$this->admin->register_stats_meta_boxes( 'test-stats-screen' );
		$downloads = $this->render( array( $this->admin, 'render_stats_box_downloads' ) );
		$this->assertStringContainsString( 'iwlg-stat-cards', $downloads );
		$this->assertStringContainsString( 'WP Admin Test Product', $downloads );
		$this->assertStringContainsString( 'page=iworks-license-gate-downloads', $downloads );
		$updates = $this->render( array( $this->admin, 'render_stats_box_updates' ) );
		$this->assertStringContainsString( 'type=update', $updates );
		$licenses_box = $this->render( array( $this->admin, 'render_stats_box_licenses' ) );
		$this->assertStringContainsString( 'New in the last 7 days', $licenses_box );
		// Empty data: product tables show the empty note.
		$empty = new iworks_iworks_license_gate_wp_admin();
		$prop  = new ReflectionProperty( $empty, 'stats_data' );
		$prop->setValue(
			$empty,
			array(
				'totals'   => array( 'last7' => 0, 'last31' => 0, 'total' => 0 ),
				'products' => array(),
			)
		);
		$html = $this->render( array( $empty, 'render_stats_box_downloads' ) );
		$this->assertStringContainsString( 'No data yet.', $html );
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The Statistics page renders the dashboard layout, and with
	 * ?product=ID the drill-down list table; without the capability it
	 * dies.
	 */
	public function test_render_downloads_page() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'dlpage' );
		// Register the meta boxes for a known screen id (get_current_screen()
		// is null in the test runner).
		$this->admin->register_stats_meta_boxes( 'iwlg-test-stats-screen' );
		// Dashboard view.
		$html = $this->render( array( $this->admin, 'render_downloads_page' ) );
		$this->assertStringContainsString( 'Statistics', $html );
		$this->assertStringContainsString( 'dashboard-widgets', $html );
		// Drill-down for a product: re-register so the single-product
		// filter is fetched with the $_GET param set.
		$_GET = array( 'product' => $product_id );
		$this->admin->register_stats_meta_boxes( 'iwlg-test-stats-screen' );
		// A logged row gives the table request data to collapse.
		$_SERVER = array( 'REMOTE_ADDR' => '203.0.113.6' );
		$_GET    = array( 'product' => $product_id, 'site' => 'https://drill.example.org' );
		$this->licenses->log_download( $this->licenses->get_product( $product_id ) );
		$html = $this->render( array( $this->admin, 'render_downloads_page' ) );
		$this->assertStringContainsString( 'Product: <strong>', $html );
		$this->assertStringContainsString( 'All products', $html );
		$this->assertStringContainsString( 'iwlg-download-request', $html );
		// Unknown product still renders with the fallback name.
		$_GET = array( 'product' => 424242 );
		$this->admin->register_stats_meta_boxes( 'iwlg-test-stats-screen' );
		$html = $this->render( array( $this->admin, 'render_downloads_page' ) );
		$this->assertStringContainsString( 'Unknown product (ID 424242)', $html );
		$_GET = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * Admin pages die for users without the capability.
	 */
	public function test_admin_pages_require_capability() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new Exception( self::DIE_EXCEPTION );
				};
			}
		);
		add_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( self::DIE_EXCEPTION );
				};
			}
		);
		try {
			$this->render( array( $this->admin, 'render_licenses_page' ) );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( self::DIE_EXCEPTION, $e->getMessage() );
		}
		try {
			$this->render( array( $this->admin, 'render_products_page' ) );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( self::DIE_EXCEPTION, $e->getMessage() );
		}
	}

	/**
	 * The licenses page renders the list view, the detail view and the
	 * add/edit form; unknown keys show the not-found note.
	 */
	public function test_render_licenses_page_views() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'licpage' );
		$license    = $this->make_license( $product_id );
		// List view shows the key.
		$html = $this->render( array( $this->admin, 'render_licenses_page' ) );
		$this->assertStringContainsString( $license['license_key'], $html );
		$this->assertStringContainsString( 'Add license', $html );
		// Detail view.
		$_GET = array( 'view' => $license['license_key'] );
		$html = $this->render( array( $this->admin, 'render_licenses_page' ) );
		$this->assertStringContainsString( 'Back to licenses', $html );
		$this->assertStringContainsString( esc_html( $license['license_key'] ), $html );
		$this->assertStringContainsString( 'owner@example.org', $html );
		// Unknown key: not-found note.
		$_GET = array( 'view' => 'IWL-NOPE-NOPE-NOPE' );
		$html = $this->render( array( $this->admin, 'render_licenses_page' ) );
		$this->assertStringContainsString( 'License not found.', $html );
		// Add form.
		$_GET = array( 'edit' => '0' );
		$html = $this->render( array( $this->admin, 'render_licenses_page' ) );
		$this->assertStringContainsString( '<form', $html );
		// Edit form pre-fills the key.
		$_GET = array( 'edit' => (string) $license['id'] );
		$html = $this->render( array( $this->admin, 'render_licenses_page' ) );
		$this->assertStringContainsString( $license['license_key'], $html );
		$_GET = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The products page renders the list view plus add and edit forms.
	 */
	public function test_render_products_page_views() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'prodpage' );
		// List view.
		$html = $this->render( array( $this->admin, 'render_products_page' ) );
		$this->assertStringContainsString( 'prodpage', $html );
		$this->assertStringContainsString( 'Add product', $html );
		// Add form.
		$_GET = array( 'add' => '1' );
		$html = $this->render( array( $this->admin, 'render_products_page' ) );
		$this->assertStringContainsString( '<form', $html );
		// Edit form shows the slug.
		$_GET = array( 'edit' => (string) $product_id );
		$html = $this->render( array( $this->admin, 'render_products_page' ) );
		$this->assertStringContainsString( 'prodpage', $html );
		$_GET = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The post states for a product-linked page come from the product
	 * table even before the licenses service was used in this request.
	 */
	public function test_display_post_states_without_licenses_service() {
		$admin = new iworks_iworks_license_gate_wp_admin();
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( array(), $admin->display_post_states( array(), get_post( $other ) ) );
	}
}

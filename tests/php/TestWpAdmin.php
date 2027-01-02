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
		// wp_send_json() only goes through the catchable wp_die() path
		// in AJAX context; earlier suites may have defined it already.
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_GET                   = array();
		// The main class instantiates the admin layer only in wp-admin;
		// load the class file directly for the tests.
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-wp-admin.php';
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-rates.php';
		$this->admin    = new iworks_iworks_license_gate_wp_admin();
		$this->licenses = new iworks_iworks_license_gate_licenses();
	}

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( iworks_iworks_license_gate_rates::OPTION_NAME );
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
	 * The product form renders the fields, storage hints and the
	 * description select; draft descriptions are marked.
	 */
	public function test_render_product_form() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'formprod' );
		// A draft and a published description post.
		$draft_id = self::factory()->post->create( array( 'post_type' => 'iworks_lg_product', 'post_status' => 'draft', 'post_title' => 'Draft Desc' ) );
		$pub_id   = self::factory()->post->create( array( 'post_type' => 'iworks_lg_product', 'post_status' => 'publish', 'post_title' => 'Published Desc' ) );
		// Storage configured: the package path hints render.
		$storage = get_temp_dir() . 'iwlg-admin-storage';
		wp_mkdir_p( $storage );
		update_option( 'iworks_lg_storage_path', $storage );
		$html = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_form', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( 'formprod', $html );
		$this->assertStringContainsString( 'Free Package', $html );
		$this->assertStringContainsString( 'Description', $html );
		// The published description is selectable, the draft is listed
		// with its status.
		$this->assertStringContainsString( 'Published Desc', $html );
		$this->assertStringContainsString( 'Draft Desc (draft)', $html );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * The versions table renders rows with status/price labels, and
	 * the feedback notices for every message kind.
	 */
	public function test_render_product_versions() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'versprod' );
		// Empty state.
		$html = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_versions', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( 'No versions added yet', $html );
		// Two versions: draft free and published paid.
		$this->licenses->save_product_version(
			array(
				'product_id'   => $product_id,
				'version'      => '1.0.0',
				'status'       => 'draft',
				'price_type'   => 'free',
				'publish_date' => '2026-02-01',
			)
		);
		$this->licenses->save_product_version(
			array(
				'product_id'   => $product_id,
				'version'      => '1.1.0',
				'status'       => 'published',
				'price_type'   => 'paid',
				'publish_date' => '2026-03-01',
			)
		);
		$html = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_versions', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( '<code>1.0.0</code>', $html );
		$this->assertStringContainsString( '2026-02-01', $html );
		$this->assertStringContainsString( 'Draft', $html );
		$this->assertStringContainsString( 'Free', $html );
		$this->assertStringContainsString( 'Published', $html );
		$this->assertStringContainsString( 'Paid', $html );
		$this->assertStringContainsString( 'iwlg-version-edit', $html );
		$this->assertStringContainsString( 'iwlg-version-delete', $html );
		// Success message.
		$_GET['ver-msg'] = 'added';
		$html            = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_versions', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Version was added', $html );
		// Error message.
		$_GET['ver-msg']   = '';
		$_GET['ver-error'] = 'Something <b>bad</b> happened';
		$html              = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_versions', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Something bad happened', $html );
		// Import summary message (plural).
		$_GET['ver-msg']   = 'imported_3_1';
		$_GET['ver-error'] = '';
		$html              = $this->render( function () use ( $product_id ) {
			$this->private_method( 'render_product_versions', $this->licenses, $product_id );
		} );
		$this->assertStringContainsString( 'Imported 3 versions from the changelog (1 updated)', $html );
		$_GET = array();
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
		// Earlier suites define DOING_AJAX process-wide; wp_die then
		// consults the ajax handler instead of the regular one.
		add_filter(
			'wp_die_ajax_handler',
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

	/**
	 * Install redirect + die interception for admin-post handlers and
	 * return a nonce for the given action.
	 *
	 * @param string $action Nonce action.
	 * @return string
	 */
	private function capture_handlers( string $action ): string {
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		remove_all_filters( 'wp_redirect' );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new Exception( 'redirect: ' . (string) $location );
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
		// Earlier suites define DOING_AJAX process-wide; wp_die then
		// consults the ajax handler instead of the regular one.
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new Exception( self::DIE_EXCEPTION );
				};
			}
		);
		$nonce                = wp_create_nonce( $action );
		$_REQUEST['_wpnonce'] = $nonce;
		return $nonce;
	}

	/**
	 * save_license() updates an existing license, creates a new one
	 * with the customer role, and rejects past expiry dates.
	 */
	public function test_save_license() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'savelic' );
		$expiry     = gmdate( 'Y-m-d', strtotime( '+30 days' ) );
		// Create branch: valid data creates a license and redirects
		// with the new key; the owner becomes a customer.
		$user_id  = self::factory()->user->create( array( 'user_email' => 'newcustomer@example.org' ) );
		$_POST    = array(
			'_wpnonce'    => $this->capture_handlers( 'iworks-license-gate-save-license' ),
			'product_id'  => (string) $product_id,
			'owner_email' => 'newcustomer@example.org',
			'expiry_date' => $expiry,
		);
		$redirect = '';
		try {
			$this->render( array( $this->admin, 'save_license' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$redirect = $e->getMessage();
		}
		$this->assertStringContainsString( 'page=iworks-license-gate&added=', $redirect );
		$key = urldecode( (string) parse_url( $redirect, PHP_URL_QUERY ) );
		parse_str( (string) parse_url( $redirect, PHP_URL_QUERY ), $query );
		$this->assertNotEmpty( $query['added'] );
		$user = new WP_User( $user_id );
		$this->assertContains( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER, (array) $user->roles );
		// Update branch: change status of an existing license.
		$created = $this->make_license( $product_id, 'SAVELIC-KEY0001', $user_id );
		$_POST   = array(
			'id'       => (string) $created['id'],
			'status'   => 'expired',
			'site_url' => 'https://updated.example.org',
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-save-license' );
		try {
			$this->render( array( $this->admin, 'save_license' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'page=iworks-license-gate', $e->getMessage() );
		}
		$updated = $this->licenses->get_license( intval( $created['id'] ) );
		$this->assertSame( 'expired', $updated['status'] );
		$this->assertSame( 'https://updated.example.org', $updated['site_url'] );
		// Create branch with a past expiry: redirect with error.
		$_POST               = array(
			'product_id'  => (string) $product_id,
			'owner_email' => 'late@example.org',
			'expiry_date' => '2001-01-01',
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-save-license' );
		try {
			$this->render( array( $this->admin, 'save_license' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'error=', $e->getMessage() );
		}
		// Subscriber: wp_die.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		try {
			$this->render( array( $this->admin, 'save_license' ) );
			$this->fail( 'Expected wp_die' );
		} catch ( Exception $e ) {
			$this->assertSame( self::DIE_EXCEPTION, $e->getMessage() );
		}
		$_POST = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * save_product() persists the form data and redirects with the
	 * saved message.
	 */
	public function test_save_product() {
		$this->log_in_admin();
		$_POST = array(
			'_wpnonce'    => $this->capture_handlers( 'iworks-license-gate-save-product' ),
			'name'        => 'Save Product Test',
			'slug'        => 'saveproduct',
			'type'        => 'plugin',
			'flavor'      => 'paid',
			'description' => 'A description',
			'author'      => 'iWorks',
			'requires'    => '6.0',
		);
		try {
			$this->render( array( $this->admin, 'save_product' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'product-msg=saved', $e->getMessage() );
		}
		$product = $this->licenses->get_product_by_slug( 'saveproduct' );
		$this->assertIsArray( $product );
		$this->assertSame( 'Save Product Test', $product['name'] );
		$this->assertSame( 'iWorks', $product['author'] );
		$this->licenses->delete_product( intval( $product['id'] ) );
		$_POST = array();
	}

	/**
	 * save_product_version() adds a version, rejects invalid ones,
	 * delete_product_version() removes it and import_versions_from_changelog()
	 * parses the cached changelog.
	 */
	public function test_product_version_handlers() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'vercrud' );
		$nonce      = $this->capture_handlers( 'iworks-license-gate-save-product-version' );
		// Add a version.
		$_POST = array(
			'_wpnonce'     => $nonce,
			'product_id'   => (string) $product_id,
			'version'      => '1.2.3',
			'publish_date' => '2026-06-01',
			'status'       => 'published',
		);
		try {
			$this->render( array( $this->admin, 'save_product_version' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'ver-msg=added', $e->getMessage() );
		}
		$versions = $this->licenses->get_product_versions( $product_id );
		$this->assertCount( 1, $versions );
		$this->assertSame( '1.2.3', $versions[0]['version'] );
		// Invalid version number: redirect with the error message.
		$_POST               = array(
			'product_id' => (string) $product_id,
			'version'    => 'not-a-version',
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-save-product-version' );
		try {
			$this->render( array( $this->admin, 'save_product_version' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'ver-error=', $e->getMessage() );
		}
		// Import from a cached changelog: one released, one draft.
		$this->licenses->update_product(
			$product_id,
			array(
				'changelog' => "## 2.0.0 (2026-11-01)\n* Something.\n## 2.1.0 (2026-xx-xx)\n* Planned.",
			)
		);
		$_GET                = array(
			'product_id' => (string) $product_id,
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-import-versions' );
		try {
			$this->render( array( $this->admin, 'import_versions_from_changelog' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'ver-msg=imported_2_0', $e->getMessage() );
		}
		// Delete the first version.
		$version_id = intval( $versions[0]['id'] );
		$_GET       = array(
			'id'         => (string) $version_id,
			'product_id' => (string) $product_id,
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'iworks-license-gate-delete-product-version-' . $version_id );
		try {
			$this->render( array( $this->admin, 'delete_product_version' ) );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'ver-msg=deleted', $e->getMessage() );
		}
		$this->licenses->delete_product( $product_id );
		$_GET  = array();
		$_POST = array();
	}

	/**
	 * admin_menu() registers the three pages and the screen hooks.
	 */
	public function test_admin_menu() {
		$this->log_in_admin();
		$this->admin->admin_menu();
		$pages = new ReflectionProperty( $this->admin, 'pages' );
		$registered = $pages->getValue( $this->admin );
		$this->assertArrayHasKey( 'licenses', $registered );
		$this->assertArrayHasKey( 'products', $registered );
		$this->assertArrayHasKey( 'downloads', $registered );
		$this->assertStringContainsString( 'iworks-license-gate', (string) $registered['licenses'] );
	}

	/**
	 * admin_enqueue_scripts() enqueues the admin style always and the
	 * page scripts only on plugin pages.
	 */
	public function test_admin_enqueue_scripts() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Unrelated page: style only.
		$_GET = array( 'page' => 'other' );
		$this->admin->admin_enqueue_scripts();
		$this->assertTrue( wp_style_is( 'iworks-license-gate-admin', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'iworks-license-gate-license-list', 'enqueued' ) );
		// Licenses list: copy-key script.
		$_GET = array( 'page' => 'iworks-license-gate' );
		$this->admin->admin_enqueue_scripts();
		$this->assertTrue( wp_script_is( 'iworks-license-gate-license-list', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'iworks-license-gate-license-form', 'enqueued' ) );
		// Add form: license + product form scripts.
		$_GET = array(
			'page' => 'iworks-license-gate',
			'edit' => '0',
		);
		$this->admin->admin_enqueue_scripts();
		$this->assertTrue( wp_script_is( 'iworks-license-gate-license-form', 'enqueued' ) );
		$_GET = array(
			'page' => 'iworks-license-gate-products',
			'add'  => '1',
		);
		$this->admin->admin_enqueue_scripts();
		$this->assertTrue( wp_script_is( 'iworks-license-gate-product-form', 'enqueued' ) );
		$_GET = array();
	}

	/**
	 * prepare_stats_screen() wires the screen options and meta boxes
	 * for a real screen.
	 */
	public function test_prepare_stats_screen() {
		$this->log_in_admin();
		set_current_screen( 'admin_page_iworks-license-gate-downloads' );
		$this->admin->prepare_stats_screen();
		$screen = get_current_screen();
		$this->assertInstanceOf( WP_Screen::class, $screen );
		// The meta boxes registered for this screen render on the page.
		$html = $this->render( array( $this->admin, 'render_downloads_page' ) );
		$this->assertStringContainsString( 'Statistics', $html );
	}

	/**
	 * action_wp_loaded() initializes the options object.
	 */
	public function test_action_wp_loaded() {
		$this->admin->action_wp_loaded();
		$this->assertInstanceOf(
			iworks_options::class,
			iworks_iworks_license_gate_get_options()
		);
	}

	/**
	 * Render a wp_send_json() handler: the JSON is echoed before the
	 * trailing wp_die(), so the buffer content is kept even when the
	 * die is captured as an exception.
	 *
	 * @param callable $callback AJAX handler callable.
	 * @return array Decoded JSON response.
	 */
	private function render_json( callable $callback ): array {
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		ob_start();
		try {
			call_user_func( $callback );
		} catch ( Exception $e ) {
			if ( self::DIE_EXCEPTION !== $e->getMessage() ) {
				ob_get_clean();
				throw $e;
			}
		}
		$json = (string) ob_get_clean();
		$data = json_decode( $json, true );
		$this->assertIsArray( $data, 'Expected JSON response, got: ' . $json );
		return $data;
	}

	/**
	 * Install wp_die handlers (both regular and AJAX, since earlier
	 * suites define DOING_AJAX process-wide) that throw a catchable
	 * exception. Returns a cleanup callable.
	 *
	 * @return callable
	 */
	private function capture_die(): callable {
		add_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new Exception( self::DIE_EXCEPTION );
				};
			}
		);
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new Exception( self::DIE_EXCEPTION );
				};
			}
		);
		return static function () {
			remove_all_filters( 'wp_die_handler' );
			remove_all_filters( 'wp_die_ajax_handler' );
		};
	}

	/**
	 * The AJAX product preview: a valid nonce + capability returns
	 * the product data; a bad nonce dies; a subscriber gets an error;
	 * an unknown product gets an error.
	 */
	public function test_ajax_product_preview() {
		$cleanup = $this->capture_die();
		$this->log_in_admin();
		$product_id = $this->make_product( 'previewprod' );
		$this->licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.2.3',
				'status'     => 'published',
			)
		);
		// Prices appear in the preview data. Block the rates fetch so
		// no exchange-rate line is added when rates are unavailable.
		add_filter( 'pre_http_request', '__return_empty_array' );
		$this->licenses->save_product(
			array(
				'id'     => $product_id,
				'slug'   => 'previewprod',
				'name'   => 'WP Admin Test Product',
				'prices' => array(
					array(
						'amount'   => '29',
						'currency' => 'eur',
					),
					array(
						'amount'   => '149',
						'currency' => 'PLN',
					),
				),
			)
		);
		$_POST    = array(
			'nonce' => wp_create_nonce( 'iwlg-product-preview' ),
			'id'    => (string) $product_id,
		);
		$_REQUEST = $_POST;
		$data     = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertTrue( $data['success'] );
		$this->assertSame( 'WP Admin Test Product', $data['data']['name'] );
		$this->assertSame( '1.2.3', $data['data']['version'] );
		$this->assertSame( '29 EUR<br />149 PLN', $data['data']['prices'] );
		// Unknown product: error JSON.
		$_POST['id']    = '424242';
		$_REQUEST['id'] = '424242';
		$data           = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertFalse( $data['success'] );
		// Subscriber: capability check errors (fresh nonce for this user).
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );
		$_POST['nonce']    = wp_create_nonce( 'iwlg-product-preview' );
		$_REQUEST['nonce'] = $_POST['nonce'];
		$_POST['id']       = (string) $product_id;
		$_REQUEST['id']    = (string) $product_id;
		$data              = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertFalse( $data['success'] );
		// Bad nonce: wp_die before any JSON.
		$this->log_in_admin();
		$_POST['nonce']    = 'bogus';
		$_REQUEST['nonce'] = 'bogus';
		try {
			$this->render( array( $this->admin, 'ajax_product_preview' ) );
			$this->fail( 'Expected wp_die for bad nonce' );
		} catch ( Exception $e ) {
			$this->assertSame( self::DIE_EXCEPTION, $e->getMessage() );
		}
		$cleanup();
		$_POST = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The preview prices gain a blue calculated line: the first
	 * entered price converted into the tracked currencies not entered
	 * manually, using the stored daily exchange rates.
	 */
	public function test_ajax_product_preview_converted_prices() {
		$cleanup = $this->capture_die();
		$this->log_in_admin();
		$product_id = $this->make_product( 'previewconv', array( 'name' => 'Converted Prices Product' ) );
		update_option(
			iworks_iworks_license_gate_rates::OPTION_NAME,
			array(
				'base'    => 'PLN',
				'rates'   => array(
					'EUR' => 0.22491,
					'USD' => 0.23806,
				),
				'date'    => gmdate( 'Y-m-d' ),
				'fetched' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->licenses->save_product(
			array(
				'id'     => $product_id,
				'slug'   => 'previewconv',
				'name'   => 'Converted Prices Product',
				'prices' => array(
					array(
						'amount'   => '29',
						'currency' => 'EUR',
					),
				),
			)
		);
		$_POST    = array(
			'nonce' => wp_create_nonce( 'iwlg-product-preview' ),
			'id'    => (string) $product_id,
		);
		$_REQUEST = $_POST;
		$data     = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertTrue( $data['success'] );
		// 29 EUR = 128.94 PLN = 30.70 USD; each entered row gets its
		// own calculated conversions.
		$this->assertStringContainsString( '<table class="iwlg-prices-table">', $data['data']['prices'] );
		$this->assertStringContainsString( '<th>Entered price</th><th>Calculated</th>', $data['data']['prices'] );
		$this->assertStringContainsString( '<tr><td>29 EUR</td><td><span class="iwlg-price-converted">≈ 128.94 PLN', $data['data']['prices'] );
		$this->assertStringContainsString( '(calculated based on the exchange rate)', $data['data']['prices'] );
		// PLN is the base: its row gets no calculation; non-PLN rows
		// show only the PLN equivalent.
		$this->licenses->save_product(
			array(
				'id'     => $product_id,
				'slug'   => 'previewconv',
				'name'   => 'Converted Prices Product',
				'prices' => array(
					array(
						'amount'   => '199',
						'currency' => 'PLN',
					),
					array(
						'amount'   => '45',
						'currency' => 'EUR',
					),
					array(
						'amount'   => '50',
						'currency' => 'USD',
					),
				),
			)
		);
		$data = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertStringContainsString( '<tr><td>199 PLN</td><td></td></tr>', $data['data']['prices'] );
		$this->assertStringContainsString( '<tr><td>45 EUR</td><td><span class="iwlg-price-converted">≈ 200.08 PLN', $data['data']['prices'] );
		$this->assertStringContainsString( '<tr><td>50 USD</td><td><span class="iwlg-price-converted">≈ 210.03 PLN', $data['data']['prices'] );
		$this->assertStringNotContainsString( '≈ 47.', $data['data']['prices'] );
		// No stored rates: no calculated column, no error.
		delete_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		add_filter( 'pre_http_request', '__return_empty_array' );
		$data = $this->render_json( array( $this->admin, 'ajax_product_preview' ) );
		$this->assertSame( '199 PLN<br />45 EUR<br />50 USD', $data['data']['prices'] );
		$cleanup();
		$_POST = array();
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The AJAX changelog fetch: an empty URL errors, a valid URL
	 * returns the (mocked) changelog body, and a failed request
	 * returns an error message.
	 */
	public function test_ajax_fetch_changelog() {
		$cleanup = $this->capture_die();
		$this->log_in_admin();
		$_POST    = array(
			'nonce' => wp_create_nonce( 'iwlg-fetch-changelog' ),
			'url'   => '',
		);
		$_REQUEST = $_POST;
		// Empty URL: error JSON.
		$data = $this->render_json( array( $this->admin, 'ajax_fetch_changelog' ) );
		$this->assertFalse( $data['success'] );
		// Valid URL: the HTTP layer is mocked, so no network needed.
		add_filter(
			'pre_http_request',
			function () {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => "## 1.2.3\n- Fixed something",
				);
			}
		);
		$_POST['url']    = 'https://example.org/changelog.txt';
		$_REQUEST['url'] = 'https://example.org/changelog.txt';
		$data            = $this->render_json( array( $this->admin, 'ajax_fetch_changelog' ) );
		$this->assertTrue( $data['success'] );
		$this->assertStringContainsString( '1.2.3', $data['data']['changelog'] );
		// HTTP failure: error JSON with the status.
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			function () {
				return array(
					'response' => array( 'code' => 404, 'message' => 'Not Found' ),
					'body'     => '',
				);
			}
		);
		$data = $this->render_json( array( $this->admin, 'ajax_fetch_changelog' ) );
		$this->assertFalse( $data['success'] );
		$this->assertStringContainsString( '404', (string) $data['data'] );
		remove_all_filters( 'pre_http_request' );
		$cleanup();
		$_POST = array();
	}

	/**
	 * The product table in the statistics box renders one row per
	 * product from the stats data, and nothing when empty.
	 */
	public function test_render_license_product_table() {
		$this->log_in_admin();
		$product_id = $this->make_product( 'prodtable' );
		$this->make_license( $product_id );
		$stats = $this->licenses->get_license_stats( $product_id );
		$this->assertNotEmpty( $stats['products'] );
		$prop  = new ReflectionProperty( $this->admin, 'stats_license_data' );
		$prop->setValue( $this->admin, $stats );
		$admin = $this->admin;
		$table = new ReflectionMethod( $this->admin, 'render_license_product_table' );
		$html  = $this->render( function () use ( $table, $admin ) {
			$table->invoke( $admin );
		} );
		$this->assertStringContainsString( 'iwlg-stats-product-table', $html );
		$this->assertStringContainsString( 'WP Admin Test Product', $html );
		// Empty data renders nothing.
		$prop->setValue( $this->admin, array( 'products' => array() ) );
		$html = $this->render( function () use ( $table, $admin ) {
			$table->invoke( $admin );
		} );
		$this->assertSame( '', $html );
		$this->licenses->delete_product( $product_id );
	}

	/**
	 * The list-table require helpers load the classes on demand, and
	 * prepare_licenses_table() instantiates the licenses table.
	 */
	public function test_list_table_helpers() {
		$this->private_method( 'require_list_table' );
		$this->assertTrue( class_exists( 'iworks_license_gate_licenses_list_table' ) );
		$this->private_method( 'require_downloads_list_table' );
		$this->assertTrue( class_exists( 'iworks_license_gate_downloads_list_table' ) );
		// Instantiating the licenses table runs without error.
		$this->admin->prepare_licenses_table();
		$this->assertTrue( true );
	}

	/**
	 * The downloads list table lazily loads its own licenses service
	 * (get_licenses()) when none was injected.
	 */
	public function test_downloads_list_table_lazy_licenses() {
		$table = new iworks_license_gate_downloads_list_table();
		set_current_screen( 'admin_page_iworks-license-gate-downloads' );
		$table->prepare_items();
		$this->assertIsArray( $table->items );
	}
}

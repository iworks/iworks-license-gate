<?php
/**
 * Portal render tests.
 *
 * The render* methods are output printers: context is prepared
 * (user, portal page, DB rows, $_GET), the private renderer is
 * invoked via reflection inside an output buffer, and the captured
 * HTML is asserted for structure and escaping.
 *
 * @package iworks_license_gate
 */

class TestPortalRender extends WP_UnitTestCase {

	/**
	 * The portal instance under test.
	 *
	 * @var iworks_iworks_license_gate_portal
	 */
	private $portal;

	/**
	 * Logged-in portal user id.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Build the portal instance and configure the portal page.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->portal = new iworks_iworks_license_gate_portal();
		$page_id      = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'portal-render-test',
			)
		);
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $page_id );
		$_GET = array();
	}

	/**
	 * Clean the request state.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$_GET = array();
		remove_all_filters( 'locale' );
		remove_all_filters( 'pre_http_request' );
		parent::tearDown();
	}

	/**
	 * Call a private renderer and capture the HTML.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return string
	 */
	private function render( string $method, ...$args ): string {
		$reflection = new ReflectionMethod( $this->portal, $method );
		return (string) $reflection->invoke( $this->portal, ...$args );
	}

	/**
	 * Log in a subscriber (portal user).
	 *
	 * @return void
	 */
	private function log_in(): void {
		$this->user_id = self::factory()->user->create(
			array(
				'user_email' => 'render@example.org',
				'user_login' => 'renderuser',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $this->user_id );
	}

	/**
	 * Insert a license row for the current user.
	 *
	 * @param string $key    License key.
	 * @param int    $product_id Product id.
	 * @param string $status License status.
	 * @return int License id.
	 */
	private function make_license( string $key, int $product_id = 0, string $status = 'active' ): int {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'license_key' => $key,
				'user_id'     => $this->user_id,
				'owner_email' => 'render@example.org',
				'product_id'  => $product_id,
				'status'      => $status,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		return intval( $wpdb->insert_id );
	}

	/**
	 * Insert a site row for the current user.
	 *
	 * @param string $url    Site URL.
	 * @param string $title  Site title.
	 * @param string $status Site status.
	 * @return int Site id.
	 */
	private function make_site( string $url, string $title = 'Site', string $status = 'active' ): int {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_sites',
			array(
				'site_url'   => $url,
				'title'      => $title,
				'user_id'    => $this->user_id,
				'status'     => $status,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return intval( $wpdb->insert_id );
	}

	/**
	 * render_portal() shows the logged-out view for visitors.
	 */
	public function test_portal_logged_out() {
		wp_set_current_user( 0 );
		$html = $this->render( 'render_portal' );
		$this->assertStringContainsString( 'id="iwlg-portal"', $html );
		$this->assertStringContainsString( 'iworks-license-gate-login', $html );
		$this->assertStringContainsString( 'iwlg_login_nonce', $html );
	}

	/**
	 * render_portal() shows the account layout with the active menu
	 * item for the requested section; unknown sections fall back to
	 * subscriptions.
	 */
	public function test_portal_logged_in_sections() {
		$this->log_in();
		$_GET['iwlg-section'] = 'websites';
		$html                 = $this->render( 'render_portal' );
		$this->assertStringContainsString( 'iworks-license-gate-account', $html );
		$this->assertStringContainsString( 'iworks-license-gate-menu-websites is-active', $html );
		$this->assertStringContainsString( 'Log out', $html );
		// Unknown section: falls back to subscriptions.
		$_GET['iwlg-section'] = 'hax';
		$html                 = $this->render( 'render_portal' );
		$this->assertStringContainsString( 'iworks-license-gate-menu-subscriptions is-active', $html );
	}

	/**
	 * Subscriptions: empty state, then a license card with masked key,
	 * expiry and the Deactivate form for a connected site.
	 */
	public function test_render_section_subscriptions() {
		$this->log_in();
		// Empty state.
		$html = $this->render( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'iworks-license-gate-empty', $html );
		// License + site.
		$product_id = ( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'slug' => 'rendertest',
				'name' => 'Render <b>Product</b>',
				'type' => 'plugin',
			)
		);
		$license_id = $this->make_license( 'RENDERKEY12345678', intval( $product_id ) );
		update_user_meta( $this->user_id, 'wp_user_level', 0 );
		$html = $this->render( 'render_section_subscriptions' );
		// Product name is sanitized on save, so tags are stripped.
		$this->assertStringContainsString( 'Render Product', $html );
		// Masked key: first 8 chars + ellipsis; full key only in data-key.
		$this->assertStringContainsString( 'data-key="RENDERKEY12345678"', $html );
		$this->assertStringContainsString( 'RENDERKE…', $html );
		$this->assertStringContainsString( 'iworks-license-gate-status-active', $html );
		$this->assertStringContainsString( 'resend_key', $html );
		// No site connected yet.
		$this->assertStringContainsString( 'No sites are connected', $html );
		// Connect a site: card shows it with a Deactivate form.
		$site_id = $this->make_site( 'https://sub.example.com' );
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$wpdb->prefix . 'iworks_license_gate_license_sites',
			array(
				'license_id' => $license_id,
				'site_id'    => $site_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$html = $this->render( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'https://sub.example.com', $html );
		$this->assertStringContainsString( 'deactivate_site', $html );
		$this->assertStringContainsString( 'Deactivate', $html );
		$this->assertStringNotContainsString( 'No sites are connected', $html );
	}

	/**
	 * Orders: pagination slices the rows and marks the active page.
	 */
	public function test_render_section_orders_pagination() {
		$this->log_in();
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->make_license( sprintf( 'ORDERKEY%08d', $i ) );
		}
		$_GET['iwlg-orders-page'] = '2';
		$html                     = $this->render( 'render_section_orders' );
		// Page 2 holds licenses 11-12 only.
		$this->assertStringContainsString( 'ORDERKEY00000011', $html );
		$this->assertStringContainsString( 'ORDERKEY00000012', $html );
		$this->assertStringNotContainsString( 'ORDERKEY00000001', $html );
		$this->assertStringContainsString( 'iworks-license-gate-pagination', $html );
	}

	/**
	 * Websites: grouping, product column, delete form only for free
	 * sites, dialog re-opened on a status message.
	 */
	public function test_render_section_websites() {
		$this->log_in();
		$this->make_site( 'https://free.example.com', 'Free <i>Site</i>' );
		$html = $this->render( 'render_section_websites' );
		$this->assertStringContainsString( 'Free &lt;i&gt;Site&lt;/i&gt;', $html );
		$this->assertStringContainsString( 'delete_site', $html );
		// Status message: notices; error statuses re-open the add dialog.
		$_GET['iwlg-website'] = 'added';
		$html                 = $this->render( 'render_section_websites' );
		$this->assertStringContainsString( 'iworks-license-gate-notice', $html );
		$this->assertStringNotContainsString( 'data-open="1"', $html );
		$_GET['iwlg-website'] = 'invalid';
		$html                 = $this->render( 'render_section_websites' );
		$this->assertStringContainsString( 'data-open="1"', $html );
	}

	/**
	 * Downloads: empty state, then a nonce-protected download link.
	 */
	public function test_render_section_downloads() {
		$this->log_in();
		$html = $this->render( 'render_section_downloads' );
		$this->assertStringContainsString( 'iworks-license-gate-empty', $html );
		$product_id = ( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'slug'    => 'dltest',
				'name'    => 'DL Product',
				'type'    => 'plugin',
				'version' => '1.2.3',
			)
		);
		$this->make_license( 'DLKEY00000000001', $product_id );
		$html = $this->render( 'render_section_downloads' );
		$this->assertStringContainsString( 'DL Product', $html );
		$this->assertStringContainsString( 'iwlg-download=' . $product_id, $html );
		$this->assertStringContainsString( '_wpnonce', $html );
	}

	/**
	 * Payments: references are shown, dash for missing ones.
	 */
	public function test_render_section_payments() {
		global $wpdb;
		$this->log_in();
		$license_id = $this->make_license( 'PAYKEY0000000001' );
		$wpdb->update(
			$wpdb->prefix . 'iworks_license_gate_licenses',
			array(
				'payment_reference' => 'pay_ref_1',
				'subscription_id'   => 'sub_1',
			),
			array( 'id' => $license_id )
		);
		$html = $this->render( 'render_section_payments' );
		$this->assertStringContainsString( 'pay_ref_1', $html );
		$this->assertStringContainsString( 'sub_1', $html );
	}

	/**
	 * Billing: entries list, edit prefill, and the pl_PL-only Fetch
	 * Data button.
	 */
	public function test_render_section_billing() {
		$this->log_in();
		// pl_PL locale: VAT row + fetch button + inline JS.
		add_filter( 'locale', static fn() => 'pl_PL' );
		$html = $this->render( 'render_section_billing' );
		$this->assertStringContainsString( 'iworks-license-gate-fetch-vat', $html );
		$this->assertStringContainsString( 'admin-ajax.php', $html );
		// Other locale: plain VAT input, no fetch button.
		remove_all_filters( 'locale' );
		$html = $this->render( 'render_section_billing' );
		$this->assertStringNotContainsString( 'iworks-license-gate-fetch-vat', $html );
		// Saved entry is listed and escaped.
		update_user_meta(
			$this->user_id,
			iworks_iworks_license_gate_portal::META_BILLING,
			array(
				array(
					'id'      => 'entry1',
					'label'   => 'Home',
					'name'    => 'Firm <script>alert(1)</script>',
					'vat'     => '1000000006',
					'street'  => 'Main 1',
					'zip'     => '00-001',
					'city'    => 'Warsaw',
					'country' => 'PL',
					'email'   => 'b@example.org',
				),
			)
		);
		$html = $this->render( 'render_section_billing' );
		$this->assertStringContainsString( 'Firm &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		// Edit mode pre-fills the form.
		$_GET['iwlg-billing-edit'] = 'entry1';
		$html                      = $this->render( 'render_section_billing' );
		$this->assertStringContainsString( 'value="entry1"', $html );
		$this->assertStringContainsString( 'value="Main 1"', $html );
	}

	/**
	 * Settings: profile fields, display-name options and the password
	 * dialog.
	 */
	public function test_render_section_settings() {
		$this->log_in();
		$html = $this->render( 'render_section_settings' );
		$this->assertStringContainsString( 'profile_first_name', $html );
		$this->assertStringContainsString( 'change_password', $html );
		$this->assertStringContainsString( 'render@example.org', $html );
		// Status notes.
		$_GET['iwlg-settings'] = 'password_wrong';
		$html                  = $this->render( 'render_section_settings' );
		$this->assertStringContainsString( 'iworks-license-gate-error', $html );
		$this->assertStringContainsString( 'data-open="1"', $html );
	}

	/**
	 * User-controlled site titles are escaped in the websites table.
	 */
	public function test_websites_escape_site_title() {
		$this->log_in();
		$this->make_site( 'https://xss.example.com', '"><svg onload=alert(1)>' );
		$html = $this->render( 'render_section_websites' );
		$this->assertStringNotContainsString( '<svg onload', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;svg onload=alert(1)&gt;', $html );
	}

	/**
	 * render_section() prints the confirmation notices from $_GET and
	 * dispatches to the right section renderer.
	 */
	public function test_render_section_notices_and_dispatch() {
		$this->log_in();
		$_GET['iwlg-confirmed'] = '1';
		$html                   = $this->render( 'render_section', 'subscriptions' );
		$this->assertStringContainsString( 'We confirmed your email address', $html );
		$_GET = array(
			'iwlg-confirm' => 'failed',
		);
		$html  = $this->render( 'render_section', 'payments' );
		$this->assertStringContainsString( 'no longer valid', $html );
		$this->assertStringContainsString( 'iworks-license-gate-empty', $html );
	}

	/**
	 * The busy script returns its markup; the confirm modal template
	 * echoes its template and returns ''.
	 */
	public function test_static_templates() {
		$script = $this->render( 'render_busy_script' );
		$this->assertStringContainsString( '<script>', $script );
		ob_start();
		$this->render( 'render_confirm_modal_template' );
		$modal = (string) ob_get_clean();
		$this->assertStringContainsString( 'tmpl-iwlg-confirm', $modal );
	}

	/**
	 * The menu items point at the portal page with section args.
	 */
	public function test_get_menu_items() {
		$this->log_in();
		$items = $this->call_menu_items();
		$this->assertCount( 7, $items );
		foreach ( array( 'subscriptions', 'websites', 'downloads', 'orders', 'payments', 'billing', 'settings' ) as $slug ) {
			$this->assertArrayHasKey( $slug, $items );
			$this->assertStringContainsString( 'iwlg-section=' . $slug, $items[ $slug ]['url'] );
			$this->assertStringContainsString( '<svg', $items[ $slug ]['icon'] );
		}
	}

	/**
	 * get_menu_items() is private; call it via reflection.
	 *
	 * @return array
	 */
	private function call_menu_items(): array {
		$reflection = new ReflectionMethod( $this->portal, 'get_menu_items' );
		return $reflection->invoke( $this->portal );
	}
}

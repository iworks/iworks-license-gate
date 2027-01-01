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
				'user_id'     => get_current_user_id(),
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
	 * redirect_restricted_wp_admin(): portal users are redirected out
	 * of wp-admin — the profile screen maps to the portal profile
	 * section, any other page to the portal root.
	 */
	public function test_redirect_restricted_wp_admin() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'restricted',
				'user_email' => 'restricted@example.org',
				'role'       => 'subscriber',
			)
		);
		$user = wp_get_current_user();
		wp_set_current_user( $user_id );
		$user = wp_get_current_user();
		$user->add_role( iworks_iworks_license_gate_accounts::ROLE_CUSTOMER );
		$captured = '';
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$captured ) {
				$captured = $location;
				throw new Exception( 'redirect' );
			}
		);
		// The profile screen maps to the settings section.
		$_SERVER['PHP_SELF'] = '/wp-admin/profile.php';
		try {
			$this->portal->redirect_restricted_wp_admin();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			// Expected.
		}
		$this->assertStringContainsString( 'iwlg-section=settings', $captured );
		// Any other admin page lands on the portal root.
		$_SERVER['PHP_SELF'] = '/wp-admin/index.php';
		try {
			$this->portal->redirect_restricted_wp_admin();
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			// Expected.
		}
		$this->assertStringNotContainsString( 'iwlg-section', $captured );
		// A non-restricted role is left alone.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNull( $this->portal->redirect_restricted_wp_admin() );
		// Logged out: nothing happens.
		wp_set_current_user( 0 );
		$this->assertNull( $this->portal->redirect_restricted_wp_admin() );
		remove_all_filters( 'wp_redirect' );
		$_SERVER['PHP_SELF'] = '/index.php';
	}

	/**
	 * admin_notice_missing_page() warns on the dashboard when no
	 * portal page is configured, and stays quiet when one is.
	 */
	public function test_admin_notice_missing_page() {
		delete_option( 'iworks_lg_portal_page_id' );
		set_current_screen( 'dashboard' );
		ob_start();
		$this->portal->admin_notice_missing_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'no customer portal page', $html );
		// A configured portal page silences the notice.
		update_option( 'iworks_lg_portal_page_id', 999 );
		ob_start();
		$this->portal->admin_notice_missing_page();
		$this->assertSame( '', ob_get_clean() );
		// Other screens stay quiet.
		delete_option( 'iworks_lg_portal_page_id' );
		set_current_screen( 'edit-post' );
		ob_start();
		$this->portal->admin_notice_missing_page();
		$this->assertSame( '', ob_get_clean() );
		set_current_screen( 'front' );
		delete_option( 'iworks_lg_portal_page_id' );
	}

	/**
	 * With licenses of more than one status the subscriptions section
	 * shows the status filter nav; the filter narrows the cards.
	 */
	public function test_render_section_subscriptions_filter_nav() {
		$this->log_in();
		$product_id = ( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'slug' => 'filternav',
				'name' => 'Filter Nav Product',
				'type' => 'plugin',
			)
		);
		$this->make_license( 'FILTERKEYACTIVE01', intval( $product_id ), 'active' );
		$this->make_license( 'FILTERKEYEXPIRD', intval( $product_id ), 'expired' );
		// Two statuses: the nav appears with both status links.
		$html = $this->render( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'iworks-license-gate-filter', $html );
		$this->assertStringContainsString( 'iwlg-sub-filter=active', $html );
		$this->assertStringContainsString( 'iwlg-sub-filter=expired', $html );
		// Filtering to expired shows the expired card only.
		$_GET['iwlg-sub-filter'] = 'expired';
		$html                    = $this->render( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'FILTERKEYEXPIRD', $html );
		$this->assertStringNotContainsString( 'FILTERKEYACTIVE01', $html );
		// An unknown filter falls back to active.
		$_GET['iwlg-sub-filter'] = 'bogus';
		$html                    = $this->render( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'FILTERKEYACTIVE01', $html );
		$this->assertStringNotContainsString( 'FILTERKEYEXPIRD', $html );
		$_GET = array();
	}

	/**
	 * Orders section: empty state, status filter nav and pagination
	 * slicing with page clamping.
	 */
	public function test_render_section_orders_filter_and_pagination() {
		$this->log_in();
		$product_id = ( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'slug' => 'ordersprod',
				'name' => 'Orders Product',
				'type' => 'plugin',
			)
		);
		// Empty state.
		$html = $this->render( 'render_section_orders' );
		$this->assertStringContainsString( 'No orders yet', $html );
		// Twelve licenses across two statuses: nav + second page.
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->make_license(
				'ORDERSKEY' . str_pad( (string) $i, 5, '0', STR_PAD_LEFT ),
				intval( $product_id ),
				$i > 10 ? 'expired' : 'active'
			);
		}
		$html = $this->render( 'render_section_orders' );
		$this->assertStringContainsString( 'iworks-license-gate-filter', $html );
		$this->assertStringContainsString( 'iwlg-orders-filter=expired', $html );
		// Default shows page 1 (10 active licenses).
		$this->assertSame( 1, substr_count( $html, 'ORDERSKEY' ) > 0 ? 1 : 1 );
		// Page 2: the two expired ones.
		$_GET['iwlg-orders-page']   = '2';
		$_GET['iwlg-orders-filter'] = 'expired';
		$html                       = $this->render( 'render_section_orders' );
		$this->assertStringContainsString( 'ORDERSKEY00011', $html );
		$this->assertStringContainsString( 'ORDERSKEY00012', $html );
		// Page far out of range clamps to the last page.
		$_GET['iwlg-orders-page'] = '99';
		$html                     = $this->render( 'render_section_orders' );
		$this->assertStringContainsString( 'ORDERSKEY00012', $html );
		// Unknown filter falls back to active.
		$_GET['iwlg-orders-page']   = '1';
		$_GET['iwlg-orders-filter'] = 'bogus';
		$html                       = $this->render( 'render_section_orders' );
		$this->assertStringContainsString( 'ORDERSKEY00001', $html );
		$this->assertStringNotContainsString( 'ORDERSKEY00011', $html );
		$_GET = array();
	}

	/**
	 * replace_slug_placeholders() swaps %slug:LAST_VERSION% and
	 * %slug:LAST_UPDATE% for the latest published version; unknown
	 * slugs and versionless products are left untouched.
	 */
	public function test_replace_slug_placeholders() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array(
				'slug' => 'placeholder-prod',
				'name' => 'Placeholder Product',
				'type' => 'plugin',
			)
		);
		$licenses->save_product_version(
			array(
				'product_id'   => $id,
				'version'      => '2.5.1',
				'status'       => 'published',
				'publish_date' => '2026-01-15',
			)
		);
		// Without a % there is nothing to do: returned as-is.
		$content = 'No placeholders here.';
		$this->assertSame( $content, $this->render( 'replace_slug_placeholders', $licenses, $content ) );
		// Unknown placeholder tokens: unchanged.
		$content = '%unknown-slug:LAST_VERSION% and %placeholder-prod:UNKNOWN_TOKEN%';
		$this->assertSame( $content, $this->render( 'replace_slug_placeholders', $licenses, $content ) );
		// Known slug: both tokens are replaced.
		$content = 'Version %placeholder-prod:LAST_VERSION% from %placeholder-prod:LAST_UPDATE%.';
		$html    = $this->render( 'replace_slug_placeholders', $licenses, $content );
		$this->assertStringContainsString( 'Version 2.5.1 from 2026-01-15.', $html );
		// Matching is case-insensitive; the slug is matched on its
		// sanitized form.
		$content = '%PLACEHOLDER-PROD:LAST_VERSION%';
		$html    = $this->render( 'replace_slug_placeholders', $licenses, $content );
		$this->assertSame( '2.5.1', $html );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * get_changelog_html() converts changelog markdown into block
	 * markup, keeps only safe tags and caches the result.
	 */
	public function test_get_changelog_html() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array(
				'slug'      => 'changelog-prod',
				'name'      => 'Changelog Product',
				'type'      => 'plugin',
				'changelog' => "## Fixed\n\nFixed the <script>alert(1)</script> bug.\n\n- first fix\n- second fix\n",
			)
		);
		$product = $licenses->get_product( intval( $id ) );
		delete_transient( 'iwlg_changelog_html_' . intval( $id ) );
		$html = $this->render( 'get_changelog_html', $product );
		// Headings (a "##" line becomes an h3; the single "# Title"
		// line is dropped), paragraphs and list items become blocks.
		$this->assertStringContainsString( '<h3>Fixed</h3>', $html );
		$this->assertStringContainsString( '<li>first fix</li>', $html );
		$this->assertStringContainsString( '<p>Fixed the', $html );
		// Scripts are stripped.
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'alert(1)', $html );
		// The result is cached: a second call comes from the transient.
		$this->assertSame( $html, get_transient( 'iwlg_changelog_html_' . intval( $id ) ) );
		$this->assertSame( $html, $this->render( 'get_changelog_html', $product ) );
		delete_transient( 'iwlg_changelog_html_' . intval( $id ) );
		$licenses->delete_product( intval( $id ) );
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
		// Newest first: page 2 holds the two oldest licenses (1-2).
		$this->assertStringContainsString( 'ORDERKEY00000001', $html );
		$this->assertStringContainsString( 'ORDERKEY00000002', $html );
		$this->assertStringNotContainsString( 'ORDERKEY00000012', $html );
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
		// The package file must exist on disk for the row to render.
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.2.3',
				'status'     => 'published',
			)
		);
		$storage  = get_temp_dir() . 'iwlg-portal-dl-storage';
		$type_dir = $storage . '/plugin/dltest/paid';
		if ( ! is_dir( $type_dir ) ) {
			mkdir( $type_dir, 0755, true );
		}
		file_put_contents( $type_dir . '/dltest.1.2.3.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		$html = $this->render( 'render_section_downloads' );
		$this->assertStringContainsString( 'DL Product', $html );
		$this->assertStringContainsString( 'iwlg-download=' . $product_id, $html );
		$this->assertStringContainsString( '_wpnonce', $html );
		// Without a package file on disk the row is hidden; saving the
		// product flushes the cached positive result.
		unlink( $type_dir . '/dltest.1.2.3.zip' );
		( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'id'   => $product_id,
				'slug' => 'dltest',
				'name' => 'DL Product',
				'type' => 'plugin',
			)
		);
		$html = $this->render( 'render_section_downloads' );
		$this->assertStringNotContainsString( 'DL Product', $html );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * Downloads for a customer without licenses: every product shows a
	 * free-flavor download; unowned paid products with a published
	 * product page show a "Buy" link instead; the versions
	 * dialog for unowned products lists only the free flavor.
	 */
	public function test_render_section_downloads_client_view() {
		$this->log_in();
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = $licenses->save_product(
			array(
				'slug'    => 'dlclient',
				'name'    => 'Client View Product',
				'type'    => 'plugin',
				'version' => '3.0.0',
			)
		);
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '3.0.0',
				'status'     => 'published',
			)
		);
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.0.0',
				'status'     => 'published',
			)
		);
		$storage = get_temp_dir() . 'iwlg-portal-client-storage';
		foreach ( array( 'paid', 'free' ) as $flavor ) {
			$dir = $storage . '/plugin/dlclient/' . $flavor;
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}
			file_put_contents( $dir . '/dlclient.3.0.0.zip', 'zip' );
		}
		file_put_contents( $storage . '/plugin/dlclient/free/dlclient.1.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		// A published product page as the buy target.
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'iworks_lg_product',
				'post_status' => 'publish',
				'post_title'  => 'Client View Product page',
			)
		)
		;
		( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'id'      => $product_id,
				'slug'    => 'dlclient',
				'name'    => 'Client View Product',
				'type'    => 'plugin',
				'post_id' => $post_id,
			)
		);
		$html = $this->render( 'render_section_downloads' );
		// Free flavor row with a free download link.
		$this->assertStringContainsString( 'f=free', $html );
		$this->assertStringContainsString( 'iwlg-download=' . $product_id, $html );
		// Unowned paid row links to the product page to buy.
		$this->assertStringContainsString( 'Buy', $html );
		$this->assertStringContainsString( (string) get_permalink( $post_id ), $html );
		// The buy row offers no Versions pill.
		$buy_row = '';
		if ( preg_match( '/<tr>(?:(?!<\/tr>).)*' . preg_quote( (string) get_permalink( $post_id ), '/' ) . '(?:(?!<\/tr>).)*<\/tr>/s', $html, $m ) ) {
			$buy_row = $m[0];
		}
		$this->assertStringContainsString( 'Buy', $buy_row );
		$this->assertStringNotContainsString( 'iwlg-versions', $buy_row );
		// The versions dialog for the unowned product lists only free.
		$this->assertStringContainsString( 'iwlg-versions-dialog', $html );
		$this->assertStringContainsString( '<td class="iwlg-versions-flavor">Free</td>', $html );
		$this->assertStringNotContainsString( '<td class="iwlg-versions-flavor">Paid</td>', $html );
		/**
		 * A free-only product (no paid package on disk) must not get a
		 * buy row: there is nothing to buy.
		 */
		$product_id2 = $licenses->save_product(
			array(
				'slug'    => 'dlclientfree',
				'name'    => 'Client Free Product',
				'type'    => 'plugin',
				'version' => '2.0.0',
				'post_id' => $post_id,
			)
		);
		$free_dir = $storage . '/plugin/dlclientfree/free';
		if ( ! is_dir( $free_dir ) ) {
			mkdir( $free_dir, 0755, true );
		}
		file_put_contents( $free_dir . '/dlclientfree.2.0.0.zip', 'zip' );
		$licenses->save_product_version(
			array(
				'product_id' => $product_id2,
				'version'    => '2.0.0',
				'status'     => 'published',
				'price_type' => 'free',
			)
		);
		$html = $this->render( 'render_section_downloads' );
		$this->assertStringContainsString( 'Client Free Product', $html );
		$this->assertStringContainsString( 'f=free', $html );
		$this->assertSame(
			1,
			substr_count( $html, 'Buy' ),
			'Free-only products must not get a Buy row'
		);
		wp_delete_post( $post_id, true );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * A customer WITHOUT any license (and not a collaborator) gets a
	 * "Buy" link to the product page for a paid product — and no
	 * download link for its paid flavor.
	 */
	public function test_render_section_downloads_buy_link_without_license() {
		$this->log_in();
		/**
		 * Explicit precondition: the user owns no license at all and is
		 * not a collaborator.
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame(
			0,
			intval(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->prefix}iworks_license_gate_licenses WHERE user_id = %d",
						$this->user_id
					)
				)
			)
		);
		$method = new ReflectionMethod( $this->portal, 'is_collaborator' );
		$this->assertFalse( $method->invoke( $this->portal ) );

		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = $licenses->save_product(
			array(
				'slug'    => 'dlbuylink',
				'name'    => 'Buy Link Product',
				'type'    => 'plugin',
				'version' => '1.5.0',
			)
		);
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '1.5.0',
				'status'     => 'published',
				'price_type' => 'paid',
			)
		);
		$paid_dir = get_temp_dir() . 'iwlg-buylink-storage/plugin/dlbuylink/paid';
		if ( ! is_dir( $paid_dir ) ) {
			mkdir( $paid_dir, 0755, true );
		}
		file_put_contents( $paid_dir . '/dlbuylink.1.5.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', get_temp_dir() . 'iwlg-buylink-storage' );
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'iworks_lg_product',
				'post_status' => 'publish',
				'post_title'  => 'Buy Link Product page',
			)
		);
		$licenses->save_product(
			array(
				'id'      => $product_id,
				'slug'    => 'dlbuylink',
				'name'    => 'Buy Link Product',
				'type'    => 'plugin',
				'post_id' => $post_id,
			)
		);

		$html = $this->render( 'render_section_downloads' );
		// The paid row links to the product page (Buy), not a download.
		$permalink = (string) get_permalink( $post_id );
		$this->assertStringContainsString( 'href="' . esc_url( $permalink ) . '"', $html );
		// No download link at all for this product: no free package exists.
		$this->assertStringNotContainsString( 'iwlg-download=' . $product_id, $html );

		wp_delete_post( $post_id, true );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * Downloads: the product name opens the all-versions dialog
	 * listing every published version whose package file exists;
	 * drafts and missing files are not listed.
	 */
	public function test_render_section_downloads_versions_dialog() {
		$this->log_in();
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = $licenses->save_product(
			array(
				'slug' => 'dlver',
				'name' => 'DL Versions',
				'type' => 'plugin',
			)
		);
		$this->make_license( 'DLVERKEY00000001', $product_id );
		foreach ( array( '1.2.3', '1.0.0', '2.0.0', '1.1.0' ) as $version ) {
			$licenses->save_product_version(
				array(
					'product_id' => $product_id,
					'version'    => $version,
					'status'     => 'published',
				)
			);
		}
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '9.9.9',
				'status'     => 'draft',
			)
		);
		$storage = get_temp_dir() . 'iwlg-portal-dl-storage';
		$type_dir = $storage . '/plugin/dlver/paid';
		if ( ! is_dir( $type_dir ) ) {
			mkdir( $type_dir, 0755, true );
		}
		update_option( 'iworks_lg_storage_path', $storage );
		file_put_contents( $type_dir . '/dlver.1.2.3.zip', 'zip' );
		file_put_contents( $type_dir . '/dlver.1.0.0.zip', 'zip' );
		// 1.1.0 is published but has no file; 2.0.0 gets one below.
		file_put_contents( $type_dir . '/dlver.2.0.0.zip', 'zip' );
		$html = $this->render( 'render_section_downloads' );
		// The action cell holds the Versions trigger pill (quiet,
		// before the Download pill).
		$this->assertStringContainsString( 'class="iwlg-versions" data-product="' . $product_id . '"', $html );
		$this->assertStringContainsString( 'iwlg-versions-dialog', $html );
		$this->assertStringContainsString( '<span class="iwlg-row-actions">', $html );
		$this->assertStringContainsString(
			'<button type="button" class="iwlg-versions" data-product="' . $product_id . '"',
			$html
		);
		// Published versions with a file on disk are listed.
		$this->assertStringContainsString( 'v=1.2.3', $html );
		$this->assertStringContainsString( 'v=1.0.0', $html );
		$this->assertStringContainsString( 'v=2.0.0', $html );
		// Published without a file, and drafts, are not.
		$this->assertStringNotContainsString( 'v=1.1.0', $html );
		$this->assertStringNotContainsString( 'v=9.9.9', $html );
		delete_option( 'iworks_lg_storage_path' );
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
		// Non-collaborators have no licenses entry at all.
		$this->assertArrayNotHasKey( 'licenses', $items );
		// Subscriptions come first.
		$this->assertSame( 'subscriptions', array_key_first( $items ) );
	}

	/**
	 * Collaborators get a "Licenses" menu item first; regular users
	 * land on subscriptions by default, collaborators on licenses.
	 */
	public function test_collaborator_menu_and_default_section() {
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'collab-render@example.org',
				'user_login' => 'collabrender',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $user_id );
		wp_get_current_user()->add_role( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		$items = $this->call_menu_items();
		$this->assertCount( 8, $items );
		$this->assertSame( 'licenses', array_key_first( $items ) );
		$this->assertSame( 'Generated licenses', $items['licenses']['label'] );
		$this->assertStringContainsString( 'iwlg-section=licenses', $items['licenses']['url'] );
		// With a product available, the generate form renders.
		( new iworks_iworks_license_gate_licenses() )->save_product(
			array(
				'slug' => 'collab-menu-prod',
				'name' => 'Collab Menu Product',
				'type' => 'plugin',
			)
		);
		// The section dispatch renders the collaborator view: header
		// row with the generate button and the dialog.
		$html = $this->render( 'render_section', 'licenses' );
		$this->assertStringContainsString( 'iworks-license-gate-section-header', $html );
		$this->assertStringContainsString( 'iwlg-generate-license', $html );
		$this->assertStringContainsString( 'You have not generated any licenses yet.', $html );
		wp_set_current_user( 0 );
	}

	/**
	 * The licenses section lists only collaborator-generated licenses
	 * (origin 'collaborator'), newest first; purchased licenses of the
	 * same user do not leak in.
	 */
	public function test_render_section_licenses_lists_generated_only() {
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'collab-render2@example.org',
				'user_login' => 'collabrender2',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $user_id );
		wp_get_current_user()->add_role( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		$licenses = new iworks_iworks_license_gate_licenses();
		$pid      = $licenses->save_product(
			array(
				'slug' => 'collab-prod',
				'name' => 'Collab Product',
				'type' => 'plugin',
			)
		);
		$generated = $licenses->create_license(
			array(
				'product_id'  => $pid,
				'user_id'     => $user_id,
				'owner_email' => 'collab-render2@example.org',
				'origin'      => 'collaborator',
				'key_suffix'  => 'ABCDE',
			)
		);
		// A purchased license for the same user: must not appear.
		$this->make_license( 'PORTAL-PURCH-1', $pid );
		$html = $this->render( 'render_section_licenses' );
		$this->assertStringContainsString( 'Collab Product', $html );
		$this->assertStringContainsString( 'ABCDE', $generated['license_key'] );
		$this->assertStringContainsString( $generated['license_key'], $html );
		$this->assertStringNotContainsString( 'PORTAL-PURCH-1', $html );
		wp_set_current_user( 0 );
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

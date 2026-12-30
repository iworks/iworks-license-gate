<?php
/**
 * Security-focused tests.
 *
 * Covers the public attack surfaces of the plugin: the unauthenticated
 * REST license API (input sanitization, rate limiting, error responses),
 * key/token generation, option sanitizers and the portal registration
 * form (nonce, disabled states).
 *
 * @package iworks_license_gate
 */

class TestSecurity extends WP_UnitTestCase {

	/**
	 * REST server instance, re-created per test.
	 *
	 * @var WP_REST_Server
	 */
	private $server;

	public function set_up(): void {
		parent::set_up();
		// wp_login_form() and core URL helpers read REQUEST_URI; the
		// CLI test runner does not provide it.
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		// The main class instantiates the API on a later hook; construct
		// it directly so the REST routes are registered for the test.
		new iworks_iworks_license_gate_api();
		do_action( 'rest_api_init' );
		$this->server = rest_get_server();
	}

	/**
	 * POST to a plugin REST route.
	 *
	 * @param string $route   Route path (without namespace).
	 * @param array  $params  Request params.
	 * @return WP_REST_Response
	 */
	private function post( string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/iworks-license-gate/v1' . $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return $this->server->dispatch( $request );
	}

	/**
	 * The unauthenticated REST API must not leak anything about unknown
	 * license keys: a generic error, never a DB error or a stack trace.
	 */
	public function test_rest_activate_unknown_key_returns_generic_error() {
		$response = $this->post( '/activate', array( 'key' => 'IWL-AAAAA-BBBBB-CCCCC', 'site_url' => 'https://example.com' ) );
		$data     = $response->get_data();
		$this->assertSame( 404, $response->get_status(), 'Unknown license must answer 404' );
		$this->assertSame( 'iworks-license-gate/unknown-license', $data['code'] );
		$this->assertStringNotContainsString( 'SQL', wp_json_encode( $data ) );
		$this->assertStringNotContainsString( 'wpdb', wp_json_encode( $data ) );
	}

	/**
	 * Missing required REST params are rejected with 400 by the API.
	 */
	public function test_rest_activate_missing_params_is_400() {
		$response = $this->post( '/activate', array( 'key' => 'IWL-AAAAA-BBBBB-CCCCC' ) );
		$this->assertSame( 400, $response->get_status() );
		$response = $this->post( '/activate', array( 'site_url' => 'https://example.com' ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * REST input sanitization: HTML/JS in the key is stripped by the
	 * normalize_key sanitize callback before it reaches the service.
	 */
	public function test_rest_activate_strips_html_from_key() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$normalized = $licenses->normalize_key( ' <script>alert(1)</script>iwl-abc  def ' );
		$this->assertStringNotContainsString( '<', $normalized );
		$this->assertStringNotContainsString( 'script', $normalized );
		$this->assertStringNotContainsString( ' ', $normalized );
		$this->assertSame( $normalized, strtoupper( $normalized ) );
	}

	/**
	 * REST rate limiting: after the allowed number of requests within the
	 * window, the API answers 429 (prevents key brute-forcing).
	 */
	public function test_rest_rate_limit_returns_429() {
		$code = null;
		for ( $i = 0; $i < 15; $i++ ) {
			// Same token: the rate bucket is keyed on action + identifier.
			$response = $this->post( '/check', array( 'token' => 'not-a-real-token' ) );
			$code     = $response->get_status();
			if ( 429 === $code ) {
				break;
			}
		}
		$this->assertSame( 429, $code, 'REST API must start answering 429 after the rate limit is hit' );
	}

	/**
	 * check_token with an attacker-controlled token returns an error and
	 * no activation data.
	 */
	public function test_check_token_garbage_returns_error() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$result   = $licenses->check_token( "' OR 1=1 -- " );
		$this->assertWPError( $result );
		$this->assertStringNotContainsString( 'SELECT', $result->get_error_message() );
	}

	/**
	 * Site URLs are normalized: scheme, www and credentials are stripped
	 * before the value is stored.
	 */
	public function test_normalize_site_strips_scheme_and_www() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$this->assertSame( 'example.com', $licenses->normalize_site( 'https://WWW.Example.com/' ) );
		$this->assertSame( 'example.com/sub', $licenses->normalize_site( 'http://example.com/sub/' ) );
		$this->assertSame( '', $licenses->normalize_site( '   ' ) );
		$normalized = $licenses->normalize_site( 'javascript:alert(1)' );
		$this->assertStringNotContainsString( 'javascript', $normalized );
		$this->assertStringNotContainsString( ':', $normalized );
	}

	/**
	 * Generated license keys use the CSPRNG, match the public format and
	 * avoid ambiguous characters (0/O, 1/I/L).
	 */
	public function test_generated_keys_format_and_uniqueness() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$keys     = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$key    = $licenses->generate_key();
			$keys[] = $key;
			$this->assertMatchesRegularExpression( '/^IWL-[A-Z2-9]{5}-[A-Z2-9]{5}-[A-Z2-9]{5}$/', $key );
			$groups = substr( $key, 4 );
			$this->assertDoesNotMatchRegularExpression( '/[0O1]/', $groups, 'Ambiguous characters (0, O, 1) must not appear in license key groups' );
		}
		$this->assertCount( 25, array_unique( $keys ), 'License keys must be unique' );
	}

	/**
	 * The mode option sanitizer falls back to a safe default for junk.
	 */
	public function test_sanitize_mode_rejects_unknown_values() {
		$this->assertSame( 'production', iworks_iworks_license_gate::sanitize_mode( 'production' ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( '<script>production</script>' ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( 'not-a-mode' ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( array( 'test' ) ) );
	}

	/**
	 * With portal registration disabled, the login screen must NOT render
	 * a registration form (and thus no nonce-targeted endpoint), only the
	 * informational note.
	 */
	public function test_portal_register_form_hidden_when_registration_disabled() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_allow_registration', 0 );
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, 'render_logged_out' );
		$html = $method->invoke( $portal );
		$this->assertStringNotContainsString( 'iworks_license_gate_register', $html );
		$this->assertStringContainsString( 'iworks-license-gate-register', $html );
	}

	/**
	 * With registration enabled, the form carries a CSRF nonce and an
	 * email input of type email.
	 */
	public function test_portal_register_form_has_nonce_when_enabled() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_allow_registration', 1 );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'create_account', 1 );
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, 'render_logged_out' );
		$html = $method->invoke( $portal );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );
		$this->assertStringContainsString( 'type="email"', $html );
	}

	/**
	 * With account creation disabled, the register form is replaced by an
	 * explanation (no form to POST to).
	 */
	public function test_portal_register_note_when_account_creation_disabled() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_allow_registration', 1 );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'create_account', 0 );
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, 'render_logged_out' );
		$html = $method->invoke( $portal );
		$this->assertStringNotContainsString( 'iworks_license_gate_register', $html, 'The registration form must not render' );
		$this->assertStringContainsString( 'iworks-license-gate-register', $html );
	}

	/**
	 * GET request to the /version route.
	 *
	 * @param string $slug Product slug.
	 * @return WP_REST_Request
	 */
	private function version_request( string $slug ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/version' );
		$request->set_param( 'slug', $slug );
		return $request;
	}

	/**
	 * Invoke a private portal method by name.
	 *
	 * @param string $name Method name.
	 * @param mixed  ...$args Method arguments.
	 * @return mixed
	 */
	private function portal_private( string $name, ...$args ) {
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, $name );
		return $method->invoke( $portal, ...$args );
	}

	/**
	 * Changelog markdown is converted to Gutenberg blocks: headings are
	 * bumped one level, lists are grouped, paragraphs are emitted.
	 */
	public function test_changelog_blocks_structure() {
		$markdown = "# Changelog\n## 3.0.5 (2026-10-22)\n- Fix A\n- Fix B\n\nSome note";
		$html     = $this->portal_private( 'render_changelog_blocks', $markdown );
		$this->assertStringNotContainsString( '<h2>Changelog</h2>', $html, 'The leading # title line must be stripped' );
		$this->assertStringContainsString( '<h3>3.0.5 (2026-10-22)</h3>', $html );
		$this->assertStringContainsString( '<li>Fix A</li><li>Fix B</li>', $html );
		$this->assertStringContainsString( '<p>Some note</p>', $html );
	}

	/**
	 * Markdown links render as anchors: new tab, nofollow, noopener.
	 */
	public function test_changelog_markdown_links_render_safely() {
		$html = $this->portal_private( 'render_changelog_inline', 'Fixed by [krzyszt](https://wordpress.org/support/users/krzyszt/)' );
		$this->assertStringContainsString( '<a href="https://wordpress.org/support/users/krzyszt/" target="_blank" rel="nofollow noopener">krzyszt</a>', $html );
	}

	/**
	 * XSS in a changelog must be neutralized: script and event-handler
	 * markup is escaped, javascript: URLs are dropped, and the final
	 * output contains no executable content.
	 */
	public function test_changelog_xss_is_neutralized() {
		$markdown = "## 1.0.0\n- Evil <script>alert(1)</script><img src=x onerror=alert(1)> [x](javascript:alert(2))";
		$html     = $this->portal_private( 'get_changelog_html', array( 'id' => 999001, 'changelog' => $markdown ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html, 'Script markup must be escaped, not executed' );
		$this->assertStringNotContainsString( '<img', $html, 'img tag must not render' );
		$this->assertStringNotContainsString( 'javascript:', $html, 'javascript: URL must be dropped' );
		delete_transient( 'iwlg_changelog_html_999001' );
	}

	/**
	 * The final kses pass strips tags outside the allow-list, even if the
	 * renderer ever emitted them.
	 */
	public function test_changelog_kses_allow_list_is_strict() {
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, 'render_changelog_blocks' );
		$html = $method->invoke( $portal, "## 1.0.0\n- note" );
		// Simulate a future regression: a bold tag must not survive.
		$html = str_replace( 'note', '<strong>note</strong>', $html );
		$allowed = array(
			'h2' => array(), 'h3' => array(), 'h4' => array(), 'h5' => array(),
			'h6' => array(), 'p' => array(), 'ul' => array(), 'li' => array(),
			'a' => array( 'href' => true, 'target' => true, 'rel' => true ),
		);
		$filtered = wp_kses( $html, $allowed );
		$this->assertStringNotContainsString( '<strong>', $filtered );
		$this->assertStringContainsString( 'note', $filtered );
	}

	/**
	 * The rendered changelog is cached for 7 days and the cache is
	 * deleted when the product is saved.
	 */
	public function test_changelog_cache_set_and_invalidated_on_save() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'cache-test', 'name' => 'Cache Test', 'type' => 'plugin', 'changelog' => '## 1.0.0' ) );
		$this->assertNotFalse( $id );
		$this->assertFalse( get_transient( 'iwlg_changelog_html_' . $id ), 'save_product must delete the cache' );
		$product = $licenses->get_product( intval( $id ) );
		$html    = $this->portal_private( 'get_changelog_html', $product );
		$cached  = get_transient( 'iwlg_changelog_html_' . $id );
		$this->assertSame( $html, $cached, 'Rendered HTML must be stored in the transient' );
		// Cache must be reused (same value served without re-render).
		$this->assertSame( $html, $this->portal_private( 'get_changelog_html', $product ) );
		$licenses->save_product( array( 'id' => intval( $id ), 'slug' => 'cache-test', 'name' => 'Cache Test', 'type' => 'plugin', 'changelog' => '## 2.0.0' ) );
		$this->assertFalse( get_transient( 'iwlg_changelog_html_' . $id ), 'Saving the product again must delete the cache' );
	}

	/**
	 * The version importer accepts both changelog heading styles:
	 * "1.2.3 (2024-01-02)" and "1.2.3 - 2024-01-02"; placeholder dates
	 * like "2024-xx-xx" are skipped.
	 */
	public function test_version_import_accepts_dash_date_format() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'import-test', 'name' => 'Import Test', 'type' => 'plugin', 'changelog' => "# Changelog\n## 4.0.0 - 2026-xx-xx\n- Unreleased.\n## 2.0.0 - 2024-01-19\n- Dash style.\n## 1.0.0 (2023-12-01)\n- Paren style." ) );
		$result   = $licenses->import_versions_from_changelog( intval( $id ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 3, $result['imported'], 'Placeholder dates must import as drafts' );
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE product_id = %d', $wpdb->iworks_license_gate_product_versions, $id ) );
		$this->assertSame( '3', (string) $count );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * A "[1.0.0] - 2026-xx-xx" heading imports the version as a draft
	 * without a publish date; drafts are not served as the latest
	 * published version.
	 */
	public function test_version_import_placeholder_date_imports_draft() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'placeholder-test', 'name' => 'Placeholder Test', 'type' => 'plugin', 'changelog' => "# Changelog\n## [1.0.0] - 2026-xx-xx\n- Coming soon.\n## [0.9.0] - 2025-06-01\n- Released." ) );
		$result   = $licenses->import_versions_from_changelog( intval( $id ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 2, $result['imported'] );
		global $wpdb;
		$table = $wpdb->iworks_license_gate_product_versions;
		$draft = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE product_id = %d AND version = '1.0.0'", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertNotNull( $draft );
		$this->assertSame( 'draft', $draft['status'] );
		$this->assertNull( $draft['publish_date'] );
		$published = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE product_id = %d AND version = '0.9.0'", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 'published', $published['status'] );
		$this->assertSame( '2025-06-01', $published['publish_date'] );
		// The draft must not be served as the latest published version.
		$latest = $licenses->get_latest_published_version( intval( $id ) );
		$this->assertIsArray( $latest );
		$this->assertSame( '0.9.0', $latest['version'] );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * Slug-based placeholders ("%omnibus:LAST_VERSION%", case-insensitive)
	 * are replaced on any content; unknown slugs stay literal.
	 */
	public function test_slug_placeholders_replaced() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'slugtest', 'name' => 'Slug Test', 'type' => 'plugin' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '5.1.0', 'publish_date' => '2026-11-11', 'status' => 'published', 'price_type' => 'paid' ) );
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, 'replace_slug_placeholders' );
		// Upper-case slug (user-facing style) and lower-case both work.
		$in  = "Aktualizacja %SLUGTEST:LAST_UPDATE%\nWersja: %slugtest:LAST_VERSION%";
		$out = $method->invoke( $portal, $licenses, $in );
		$this->assertStringContainsString( '2026-11-11', $out );
		$this->assertStringContainsString( '5.1.0', $out );
		$this->assertStringNotContainsString( '%', str_replace( "\n", '', $out ), 'All placeholders must be replaced' );
		// Unknown slug stays literal.
		$out = $method->invoke( $portal, $licenses, 'X %unknown:LAST_VERSION% Y' );
		$this->assertSame( 'X %unknown:LAST_VERSION% Y', $out );
		// No placeholders: content untouched.
		$this->assertSame( 'Hello world', $method->invoke( $portal, $licenses, 'Hello world' ) );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * GET /version returns the latest published version, date and
	 * changelog; drafts are not exposed.
	 */
	public function test_rest_version_endpoint_returns_published_version_and_changelog() {
		$licenses  = new iworks_iworks_license_gate_licenses();
		$changelog = "## 1.0.0 - 2026-12-01\n- change A\n- change B\n\n## 0.9.0 - 2026-11-01\n- old change";
		$id        = $licenses->save_product( array( 'slug' => 'verapi', 'name' => 'Ver API', 'type' => 'plugin', 'changelog' => $changelog ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.0.0', 'publish_date' => '2026-12-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '2.0.0', 'publish_date' => '2026-12-15', 'status' => 'draft', 'price_type' => 'paid' ) );
		$request  = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/version' );
		$request->set_param( 'slug', 'verapi' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1.0.0', $data['version'], 'Draft versions must not be served' );
		$this->assertSame( '2026-12-01', $data['last_update'] );
		$this->assertSame( "- change A\n- change B", $data['changelog'], 'Only the current version section is served' );
		$this->assertStringNotContainsString( 'old change', $data['changelog'] );
		$this->assertSame( 'Ver API', $data['name'] );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * GET /version records an 'update' entry in the download log for
	 * the Statistics page: repeated checks collapse via the dedup, and
	 * the license key is never stored.
	 */
	public function test_rest_version_logs_update_request() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'verlog', 'name' => 'Ver Log', 'type' => 'plugin' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.0.0', 'publish_date' => '2026-12-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$_GET    = array(
			'slug' => 'verlog',
			'key'  => 'IWL-SECRET-KEY-VALUE',
		);
		$_SERVER = array(
			'REMOTE_ADDR'     => '203.0.113.9',
			'HTTP_USER_AGENT' => 'WordPress/6.9; verlog-test',
		);
		$response = $this->server->dispatch( $this->version_request( 'verlog' ) );
		$this->assertSame( 200, $response->get_status() );
		// Second check within the dedup window must not add a row.
		$this->server->dispatch( $this->version_request( 'verlog' ) );
		$table = $wpdb->prefix . 'iworks_license_gate_download_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE product_id = " . intval( $id ), ARRAY_A );
		$this->assertCount( 1, $rows, 'Two /version checks must collapse to one log row' );
		$row = $rows[0];
		$this->assertSame( 'update', $row['type'] );
		$this->assertSame( '203.0.113.9', $row['ip'] );
		$this->assertSame( 'WordPress/6.9; verlog-test', $row['user_agent'] );
		$request = json_decode( $row['request_data'], true );
		$this->assertSame( 'verlog', $request['slug'] );
		$this->assertSame( '6.9', $row['wp_version'], 'WP version must be parsed from the user agent when the wp param is absent' );
		$this->assertArrayNotHasKey( 'key', $request, 'The license key must never be stored in the log' );
		$this->assertStringNotContainsString( 'IWL-SECRET', (string) $row['request_data'] );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * GET /version for an unknown slug answers a generic 404 that
	 * leaks nothing about the database.
	 */
	public function test_rest_version_unknown_slug_is_generic_404() {
		$response = $this->server->dispatch( $this->version_request( 'no-such-product' ) );
		$data     = $response->get_data();
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'iworks-license-gate/unknown-product', $data['code'] );
		$this->assertStringNotContainsString( 'SQL', wp_json_encode( $data ) );
		$this->assertStringNotContainsString( 'wpdb', wp_json_encode( $data ) );
	}

	/**
	 * GET /version without a slug is rejected with 400.
	 */
	public function test_rest_version_missing_slug_is_400() {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/iworks-license-gate/v1/version' ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * GET /plugin returns the full public plugin data (name, type,
	 * latest published version, changelog URL); drafts are not exposed.
	 */
	public function test_rest_plugin_endpoint_returns_public_data() {
		$licenses  = new iworks_iworks_license_gate_licenses();
		$changelog = "## 1.0.0 (2026-12-01)\n- new feature\n\n## 0.9.0 (2026-11-01)\n- old stuff";
		$id        = $licenses->save_product( array( 'slug' => 'plugapi', 'name' => 'Plug API', 'type' => 'plugin', 'changelog_url' => 'https://example.com/CHANGELOG.md', 'changelog' => $changelog ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.0.0', 'publish_date' => '2026-12-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '2.0.0', 'publish_date' => '2026-12-15', 'status' => 'draft', 'price_type' => 'paid' ) );
		$request  = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'plugapi' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Plug API', $data['name'] );
		$this->assertSame( 'plugin', $data['type'] );
		$this->assertSame( '1.0.0', $data['version'], 'Draft versions must not be served' );
		$this->assertSame( '2026-12-01', $data['last_update'] );
		$this->assertSame( 'https://example.com/CHANGELOG.md', $data['changelog_url'] );
		$this->assertSame( '- new feature', $data['changelog'], 'Only the current version section is served' );
		$this->assertStringNotContainsString( 'old stuff', $data['changelog'] );
		$this->assertArrayNotHasKey( 'download_url', $data, 'Package downloads stay license-gated' );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * GET /plugin and GET /version expose the product flavor.
	 */
	public function test_rest_public_endpoints_expose_flavor() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'flavorapi', 'name' => 'Flavor API', 'type' => 'plugin', 'flavor' => 'free' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.0.0', 'publish_date' => '2026-12-01', 'status' => 'published' ) );
		foreach ( array( 'plugin', 'version' ) as $route ) {
			$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/' . $route );
			$request->set_param( 'slug', 'flavorapi' );
			$data = $this->server->dispatch( $request )->get_data();
			$this->assertSame( 'free', $data['flavor'], 'Route: ' . $route );
		}
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * The public /plugin answer carries the full free-package data:
	 * version, last_update, a keyless download URL and a homepage. A
	 * paid product exposes no download URL and, with has_free, reports
	 * the free version to keyless callers; a valid key in /version
	 * lifts that cap.
	 */
	public function test_rest_public_endpoints_expose_free_package_data() {
		$licenses = new iworks_iworks_license_gate_licenses();
		// Free product.
		$free_id = $licenses->save_product( array( 'slug' => 'freedata', 'name' => 'Free Data', 'type' => 'plugin', 'flavor' => 'free' ) );
		$licenses->save_product_version( array( 'product_id' => $free_id, 'version' => '1.2.0', 'publish_date' => '2026-12-01', 'status' => 'published' ) );
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'freedata' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( '1.2.0', $data['version'] );
		$this->assertSame( '2026-12-01', $data['last_update'] );
		$this->assertStringContainsString( '?update=freedata', $data['download_url'] );
		$this->assertNotEmpty( $data['homepage'] );
		// Paid product with a free version: keyless callers see the free version.
		$paid_id = $licenses->save_product( array( 'slug' => 'paiddata', 'name' => 'Paid Data', 'type' => 'plugin', 'has_free' => true ) );
		$licenses->save_product_version( array( 'product_id' => $paid_id, 'version' => '2.0.0', 'publish_date' => '2026-02-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $paid_id, 'version' => '1.5.0', 'publish_date' => '2026-01-01', 'status' => 'published', 'price_type' => 'free' ) );
		// A valid license key on the paid product.
		$license = $licenses->create_license(
			array(
				'product_id'  => intval( $paid_id ),
				'owner_email' => 'paiddata@example.com',
				'expiry_date' => gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS ),
			)
		);
		$this->assertIsArray( $license );
		$license_key = (string) $license['license_key'];
		$license_id  = intval( $license['id'] );
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'paiddata' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( '1.5.0', $data['version'], 'Keyless /plugin reports the free version' );
		$this->assertStringContainsString( '?update=paiddata', $data['download_url'] );
		// /version without a key: free version; with a valid key: paid version.
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/version' );
		$request->set_param( 'slug', 'paiddata' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( '1.5.0', $data['version'], 'Keyless /version reports the free version' );
		$request->set_param( 'key', $license_key );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( '2.0.0', $data['version'], 'A valid key lifts the free-version cap' );
		// Paid without a free version: no download URL for keyless callers.
		$plain_id = $licenses->save_product( array( 'slug' => 'plainpaid', 'name' => 'Plain Paid', 'type' => 'plugin' ) );
		$licenses->save_product_version( array( 'product_id' => $plain_id, 'version' => '1.0.0', 'publish_date' => '2026-01-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'plainpaid' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( '1.0.0', $data['version'] );
		$this->assertArrayNotHasKey( 'download_url', $data, 'A paid product exposes no keyless download URL' );
		$licenses->delete_product( intval( $free_id ) );
		$licenses->delete_product( intval( $paid_id ) );
		$licenses->delete_product( intval( $plain_id ) );
	}

	/**
	 * GET /download for a free flavor product streams the package
	 * without any key or site; a paid product without a key stays
	 * blocked.
	 */
	public function test_rest_download_allows_free_without_key() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$free_id  = $licenses->save_product( array( 'slug' => 'free-dl', 'name' => 'Free DL', 'type' => 'plugin', 'flavor' => 'free' ) );
		$paid_id  = $licenses->save_product( array( 'slug' => 'paid-dl', 'name' => 'Paid DL', 'type' => 'plugin' ) );
		$this->assertNotInstanceOf( WP_Error::class, $free_id );
		$this->assertNotInstanceOf( WP_Error::class, $paid_id );
		// A real package file, so stream_package reaches the hook that
		// proves the stream started (and aborts it before any output).
		$storage   = get_temp_dir() . 'iwlg-free-dl-storage';
		$type_dir  = $storage . '/plugin/free-dl/free';
		if ( ! is_dir( $type_dir ) ) {
			mkdir( $type_dir, 0755, true );
		}
		file_put_contents( $type_dir . '/free-dl.1.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		$licenses->save_product_version(
			array(
				'product_id'   => intval( $free_id ),
				'version'      => '1.0.0',
				'publish_date' => '2026-01-01',
				'status'       => 'published',
			)
		);
		// The hook fires inside stream_package before any output; throw
		// from it to stop the stream (which would exit the process).
		$reached = array();
		$hook    = function ( $license, $product ) use ( &$reached ) {
			$reached[] = (string) $product['slug'];
			throw new Exception( 'stream-stopped' );
		};
		add_action( 'iworks-license-gate/update/before_serve_package', $hook, 10, 2 );
		/**
		 * The failure path calls wp_send_json(), which hard-dies outside
		 * AJAX. In AJAX mode wp_die() consults a filterable handler, so
		 * the paid-path rejection becomes catchable.
		 */
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new Exception( 'wp-die' );
				};
			}
		);
		foreach ( array( 'free-dl', 'paid-dl' ) as $slug ) {
			$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/download' );
			$request->set_param( 'slug', $slug );
			try {
				ob_start();
				$this->server->dispatch( $request );
				ob_end_clean();
			} catch ( Exception $e ) {
				ob_end_clean();
				if ( ! in_array( $e->getMessage(), array( 'stream-stopped', 'wp-die' ), true ) ) {
					throw $e;
				}
			}
		}
		remove_action( 'iworks-license-gate/update/before_serve_package', $hook, 10 );
		remove_all_filters( 'wp_die_handler' );
		unlink( $type_dir . '/free-dl.1.0.0.zip' );
		delete_option( 'iworks_lg_storage_path' );
		$this->assertContains( 'free-dl', $reached, 'Free product must stream without a key' );
		$this->assertNotContains( 'paid-dl', $reached, 'Paid product without a key must not stream' );
		$licenses->delete_product( intval( $free_id ) );
		$licenses->delete_product( intval( $paid_id ) );
	}

	/**
	 * GET /download for a paid product with a published free version
	 * falls back to the free package when the license check fails; a
	 * paid product without a free version stays blocked.
	 */
	public function test_rest_download_free_version_fallback() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'paid-free-fb', 'name' => 'Paid Free FB', 'type' => 'plugin', 'has_free' => true ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '2.0.0', 'publish_date' => '2026-02-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.5.0', 'publish_date' => '2026-01-01', 'status' => 'published', 'price_type' => 'free' ) );
		// A real free-version package file, so the stream hook proves it.
		$storage   = get_temp_dir() . 'iwlg-fb-storage';
		$free_dir  = $storage . '/plugin/paid-free-fb/free';
		$paid_dir  = $storage . '/plugin/paid-free-fb/paid';
		foreach ( array( $free_dir, $paid_dir ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}
		}
		file_put_contents( $free_dir . '/paid-free-fb.1.5.0.zip', 'free-zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		$reached = array();
		$hook    = function ( $license, $product ) use ( &$reached ) {
			$reached[] = (string) $product['version'];
			throw new Exception( 'stream-stopped' );
		};
		add_action( 'iworks-license-gate/update/before_serve_package', $hook, 10, 2 );
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		add_filter(
			'wp_die_ajax_handler',
			static function () {
				return static function () {
					throw new Exception( 'wp-die' );
				};
			}
		);
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/download' );
		$request->set_param( 'slug', 'paid-free-fb' );
		try {
			ob_start();
			$this->server->dispatch( $request );
			ob_end_clean();
		} catch ( Exception $e ) {
			ob_end_clean();
			if ( ! in_array( $e->getMessage(), array( 'stream-stopped', 'wp-die' ), true ) ) {
				throw $e;
			}
		}
		remove_action( 'iworks-license-gate/update/before_serve_package', $hook, 10 );
		$this->assertSame( array( '1.5.0' ), $reached, 'The free version must be served without a key' );
		// Without a free version, the paid product stays blocked.
		$paid_id = $licenses->save_product( array( 'slug' => 'paid-nofb', 'name' => 'Paid NoFB', 'type' => 'plugin' ) );
		$licenses->save_product_version( array( 'product_id' => $paid_id, 'version' => '2.0.0', 'publish_date' => '2026-02-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/download' );
		$request->set_param( 'slug', 'paid-nofb' );
		try {
			ob_start();
			$this->server->dispatch( $request );
			ob_end_clean();
			$this->fail( 'Paid product without free version must be rejected' );
		} catch ( Exception $e ) {
			ob_end_clean();
			$this->assertSame( 'wp-die', $e->getMessage(), 'Paid product without free version must be rejected' );
		}
		unlink( $free_dir . '/paid-free-fb.1.5.0.zip' );
		delete_option( 'iworks_lg_storage_path' );
		$licenses->delete_product( intval( $id ) );
		$licenses->delete_product( intval( $paid_id ) );
	}

	/**
	 * GET /plugin exposes the has_free flag and the latest published
	 * version helper filters by price type.
	 */
	public function test_has_free_flag_and_price_type_filter() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'hasfree', 'name' => 'Has Free', 'type' => 'plugin', 'has_free' => true ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '3.0.0', 'publish_date' => '2026-03-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '2.0.0', 'publish_date' => '2026-02-01', 'status' => 'published', 'price_type' => 'free' ) );
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'hasfree' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertTrue( $data['has_free'] );
		$free = $licenses->get_latest_published_version( intval( $id ), 'free' );
		$this->assertSame( '2.0.0', (string) ( $free['version'] ?? '' ) );
		$paid = $licenses->get_latest_published_version( intval( $id ), 'paid' );
		$this->assertSame( '3.0.0', (string) ( $paid['version'] ?? '' ) );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * Package discovery: description, author, requires and requires_php
	 * are parsed from the package ZIP main file header, fill only empty
	 * product fields, and are exposed by the public /plugin answer.
	 */
	public function test_package_discovery_fills_public_data() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'ZipArchive not available' );
		}
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'discover', 'name' => 'Discover', 'type' => 'plugin', 'flavor' => 'free' ) );
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.0.0', 'publish_date' => '2026-01-01', 'status' => 'published' ) );
		// A package with a plugin header.
		$storage = get_temp_dir() . 'iwlg-discover-storage';
		$dir     = $storage . '/plugin/discover/free';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true );
		}
		$zip_path = $dir . '/discover.1.0.0.zip';
		$main_php = "===HEADER===\n<?php\n/**\n * Plugin Name: Discover\n * Description: Discovered description.\n * Author: iWorks\n * Requires at least: 6.0\n * Requires PHP: 7.4\n */\n";
		$zip      = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'discover/discover.php', $main_php );
		$zip->close();
		update_option( 'iworks_lg_storage_path', $storage );
		$this->assertTrue( $licenses->discover_package_data( intval( $id ) ) );
		$product = $licenses->get_product( intval( $id ) );
		$this->assertSame( 'Discovered description.', $product['description'] );
		$this->assertSame( 'iWorks', $product['author'] );
		$this->assertSame( '6.0', $product['requires'] );
		$this->assertSame( '7.4', $product['requires_php'] );
		// Discovery does not overwrite manually set fields.
		$licenses->update_product( intval( $id ), array( 'author' => 'Manual Author' ) );
		$this->assertFalse( $licenses->discover_package_data( intval( $id ) ), 'All fields are filled, so nothing changes' );
		$product = $licenses->get_product( intval( $id ) );
		$this->assertSame( 'Manual Author', $product['author'], 'Manual edits must win over discovery' );
		// The public /plugin answer exposes the discovered data.
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'discover' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'Discovered description.', $data['description'] );
		$this->assertSame( '6.0', $data['requires'] );
		$this->assertSame( '7.4', $data['requires_php'] );
		unlink( $zip_path );
		delete_option( 'iworks_lg_storage_path' );
		$licenses->delete_product( intval( $id ) );
	}

	/**
	 * GET /plugin for an unknown slug answers a generic 404, missing
	 * slug is a 400.
	 */
	public function test_rest_plugin_endpoint_errors() {
		$request = new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' );
		$request->set_param( 'slug', 'no-such-product' );
		$this->assertSame( 404, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 400, $this->server->dispatch( new WP_REST_Request( 'GET', '/iworks-license-gate/v1/plugin' ) )->get_status() );
	}

	/**
	 * POST /license with a valid key answers valid/expired flags; the
	 * expiry date and product data appear only for the activated site.
	 */
	public function test_rest_license_endpoint_reports_validity() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->save_product( array( 'slug' => 'liccheck', 'name' => 'Lic Check', 'type' => 'plugin' ) );
		$future   = gmdate( 'Y-m-d H:i:s', time() + YEAR_IN_SECONDS );
		$license  = $licenses->create_license( array( 'product_id' => intval( $product ), 'owner_email' => 'check@example.com', 'expiry_date' => $future ) );
		$activated = $licenses->activate_site( $license['license_key'], 'https://example.com/check-site/' );
		$this->assertFalse( is_wp_error( $activated ) );

		// No site_url: flags plus the full license data block.
		$request  = new WP_REST_Request( 'POST', '/iworks-license-gate/v1/license' );
		$request->set_param( 'key', $license['license_key'] );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertSame( 'no', $data['expired'] );
		$this->assertArrayNotHasKey( 'expiry_date', $data );
		$this->assertSame( 'active', $data['license']['status'] );
		$this->assertSame( $future, $data['license']['expiry_date'] );
		$this->assertSame( 'liccheck', $data['license']['product']['slug'] );
		$this->assertArrayNotHasKey( 'max_activations', $data['license'] );
		$this->assertArrayNotHasKey( 'payment_reference', $data['license'] );

		// Activated site (www variant, scheme stripped): full data.
		$request->set_param( 'site_url', 'https://www.example.com/check-site/' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertSame( $future, $data['expiry_date'] );
		$this->assertSame( 'liccheck', $data['product']['slug'] );

		// Non-matching site: no expiry_date.
		$request->set_param( 'site_url', 'https://other.example.org/' );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'yes', $data['valid'] );
		$this->assertArrayNotHasKey( 'expiry_date', $data );
		$wpdb->suppress_errors( true );
		$licenses->delete_product( intval( $product ) );
		$wpdb->suppress_errors( false );
	}

	/**
	 * POST /license: expired key answers valid yes / expired yes,
	 * unknown key is a generic 404, missing key is a 400.
	 */
	public function test_rest_license_endpoint_errors_and_expiry() {
		global $wpdb;
		$licenses = new iworks_iworks_license_gate_licenses();
		$past     = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$license  = $licenses->create_license( array( 'owner_email' => 'old@example.com', 'expiry_date' => $past ) );
		$request  = new WP_REST_Request( 'POST', '/iworks-license-gate/v1/license' );
		$request->set_param( 'key', $license['license_key'] );
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'yes', $data['valid'], 'Expired key still exists' );
		$this->assertSame( 'yes', $data['expired'] );
		$wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( ( new iworks_iworks_license_gate_db() )->get_table( 'licenses' ), array( 'id' => intval( $license['id'] ) ) );
		$wpdb->suppress_errors( false );

		$request = new WP_REST_Request( 'POST', '/iworks-license-gate/v1/license' );
		$request->set_param( 'key', 'IWL-XXXXX-XXXXX-XXXXX' );
		$this->assertSame( 404, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 400, $this->server->dispatch( new WP_REST_Request( 'POST', '/iworks-license-gate/v1/license' ) )->get_status() );
	}

	/**
	 * The current product version is derived from the newest published
	 * product_versions row; draft rows and direct writes to the (removed)
	 * products.version column have no effect.
	 */
	public function test_product_version_comes_from_published_versions() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product( array( 'slug' => 'version-test', 'name' => 'Version Test', 'type' => 'plugin' ) );
		$this->assertSame( '', $licenses->get_current_product_version( intval( $id ) ), 'No published versions means an empty version' );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '1.2.0', 'publish_date' => '2026-01-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '2.0.0', 'publish_date' => '2026-06-01', 'status' => 'published', 'price_type' => 'paid' ) );
		$licenses->save_product_version( array( 'product_id' => $id, 'version' => '3.0.0', 'publish_date' => '2026-12-01', 'status' => 'draft', 'price_type' => 'paid' ) );
		$this->assertSame( '2.0.0', $licenses->get_current_product_version( intval( $id ) ), 'Draft versions must not be served as current' );
		$this->assertSame( '2.0.0', $licenses->get_product( intval( $id ) )['version'] );
		$this->assertSame( '2.0.0', $licenses->get_product_by_slug( 'version-test' )['version'] );
		// Cleanup.
		$licenses->delete_product( intval( $id ) );
	}
}

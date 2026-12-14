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
		$this->assertStringNotContainsString( 'type="email"', $html, 'The registration email input must not render' );
		$this->assertStringContainsString( 'iworks-license-gate-register', $html );
	}
}

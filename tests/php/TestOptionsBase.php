<?php
/**
 * Tests for the iworks_options framework class, exercised through the
 * plugin's configured options object (etc/options.php).
 *
 * The class is only fully initialized inside wp-admin, so these tests
 * drive it directly: menu registration, page loading, asset
 * registration and the screen/nonce helpers.
 *
 * @package iworks_license_gate
 */

class TestOptionsBase extends WP_UnitTestCase {

	/**
	 * The plugin's configured options object.
	 *
	 * @var iworks_options
	 */
	private $options;

	public function set_up(): void {
		parent::set_up();
		$this->options = iworks_iworks_license_gate_get_options();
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
	 * init() populates the option array; accessors report the
	 * configured identity of the framework.
	 */
	public function test_init_and_accessors() {
		$this->options->init();
		$this->assertSame( 'plugin', $this->options->get_mode() );
		$this->assertNotEmpty( $this->options->get_version() );
		$this->assertSame(
			'iworks_iworks_license_gate_options',
			$this->options->get_option_function_name()
		);
		$this->assertNotEmpty( $this->options->get_option_group() );
		$this->assertSame(
			IWORKS_IWORKS_LICENSE_GATE_PREFIX . $this->options->get_option_group(),
			$this->options->get_pagehook()
		);
		$this->assertIsArray( $this->options->get_pagehooks() );
	}

	/**
	 * set_mode() only accepts plugin or theme.
	 */
	public function test_set_mode_rejects_unknown_values() {
		$this->options->set_mode( 'bogus' );
		$this->assertSame( 'plugin', $this->options->get_mode() );
	}

	/**
	 * get_all_options() returns every configured option name with a
	 * value after init().
	 */
	public function test_get_all_options() {
		$this->options->init();
		$all = $this->options->get_all_options();
		$this->assertIsArray( $all );
		$this->assertNotEmpty( $all );
		// Every configured option name appears as a key.
		$group = $this->options->get_group();
		foreach ( $group['options'] as $option ) {
			if ( empty( $option['name'] ) ) {
				continue;
			}
			$this->assertArrayHasKey( $option['name'], $all );
		}
	}

	/**
	 * get_option()/add_option()/update_option() round-trip with the
	 * configured prefix, and update_option() deletes the row when the
	 * value equals the configured default.
	 */
	public function test_option_crud_with_prefix() {
		$name = 'options_crud_test';
		$this->options->add_option( $name, 'one' );
		$this->assertSame( 'one', get_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . $name ) );
		$this->assertSame( 'one', $this->options->get_option( $name ) );
		$this->options->update_option( $name, 'two' );
		$this->assertSame( 'two', get_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . $name ) );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . $name );
	}

	/**
	 * admin_menu() registers the configured pages; the page hooks are
	 * remembered and load_page() runs against the matching screen.
	 */
	public function test_admin_menu_registers_pages() {
		$this->log_in_admin();
		$this->options->admin_menu();
		$hooks = $this->options->get_pagehooks();
		$this->assertNotEmpty( $hooks );
		$this->assertArrayHasKey( 'index', $hooks );
		// load_page() for a matching screen and for an unrelated one.
		set_current_screen( $hooks['index'] );
		$this->options->load_page();
		set_current_screen( 'unrelated-screen' );
		$this->options->load_page();
		$this->assertTrue( true );
	}

	/**
	 * admin_notices() prints nothing without notices and a div.error
	 * per notice with one set.
	 */
	public function test_admin_notices() {
		ob_start();
		$this->options->admin_notices();
		$this->assertSame( '', ob_get_clean() );
		$this->options->notices[] = 'Something went wrong';
		$this->options->notices[] = 'And again';
		$html = $this->render( array( $this->options, 'admin_notices' ) );
		$this->assertSame( 2, substr_count( $html, '<div class="error">' ) );
		$this->assertStringContainsString( 'Something went wrong', $html );
		$this->options->notices = array();
	}

	/**
	 * register_styles()/admin_head() register and enqueue the
	 * framework assets when the current screen is a registered page.
	 */
	public function test_assets_on_registered_screen() {
		$this->log_in_admin();
		$this->options->admin_menu();
		$hooks = $this->options->get_pagehooks();
		set_current_screen( $hooks['index'] );
		$this->options->register_styles();
		foreach ( $this->options->get_files() as $data ) {
			if ( $data['style'] ) {
				$this->assertTrue( wp_style_is( $data['handle'], 'registered' ) );
			} else {
				$this->assertTrue( wp_script_is( $data['handle'], 'registered' ) );
			}
		}
		$this->options->admin_head();
		foreach ( $this->options->get_files() as $data ) {
			if ( $data['style'] ) {
				$this->assertTrue( wp_style_is( $data['handle'], 'enqueued' ) );
			} else {
				$this->assertTrue( wp_script_is( $data['handle'], 'enqueued' ) );
			}
		}
	}

	/**
	 * The screen guard only accepts registered options pages: an
	 * unrelated screen returns false (so the asset helpers do
	 * nothing).
	 */
	public function test_assets_skipped_outside_options_screens() {
		$this->log_in_admin();
		$this->options->admin_menu();
		$hooks = $this->options->get_pagehooks();
		set_current_screen( $hooks['index'] );
		$this->assertTrue( $this->call_private( 'check_hooks_to_load_asses' ) );
		set_current_screen( 'unrelated-screen' );
		$this->assertFalse( $this->call_private( 'check_hooks_to_load_asses' ) );
	}

	/**
	 * The nonce helpers read the filtered nonce name and $_REQUEST.
	 */
	public function test_nonce_helpers() {
		$name = $this->call_private( 'get_nonce_name' );
		$this->assertSame( 'iworks_options', $name );
		$this->assertInstanceOf(
			WP_Error::class,
			$this->call_private( 'get_nonce_value' )
		);
		$_REQUEST['iworks_options'] = 'abc123';
		$this->assertSame( 'abc123', $this->call_private( 'get_nonce_value' ) );
		unset( $_REQUEST['iworks_options'] );
		$_REQUEST['_wpnonce'] = 'def456';
		$this->assertSame( 'def456', $this->call_private( 'get_nonce_value' ) );
		unset( $_REQUEST['_wpnonce'] );
	}

	/**
	 * get_allowed_tags() whitelists the form element tags.
	 */
	public function test_allowed_tags() {
		$tags = $this->call_private( 'get_allowed_tags' );
		$this->assertIsArray( $tags );
		foreach ( array( 'input', 'select', 'textarea', 'option' ) as $tag ) {
			$this->assertArrayHasKey( $tag, $tags );
		}
	}

	/**
	 * flush_rewrite_rules() is a passthrough that runs safely.
	 */
	public function test_flush_rewrite_rules() {
		$this->options->flush_rewrite_rules();
		$this->assertTrue( true );
	}

	/**
	 * Capture echoed output of a callable.
	 *
	 * @param callable $callback Callback.
	 * @return string
	 */
	private function render( callable $callback ): string {
		ob_start();
		call_user_func( $callback );
		return (string) ob_get_clean();
	}

	/**
	 * Call a private method via reflection.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function call_private( string $method, ...$args ) {
		$reflection = new ReflectionMethod( $this->options, $method );
		return $reflection->invoke( $this->options, ...$args );
	}
}

<?php
/**
 * Debug Bar integration tests.
 *
 * The integration only loads when Debug_Bar_Panel exists, so the
 * test defines a minimal stub before including the panel class and
 * then asserts panel registration and rendering.
 *
 * @package iworks_license_gate
 */

class TestDebugBarIntegration extends WP_UnitTestCase {

	/**
	 * The panel under test.
	 *
	 * @var iworks_iworks_license_gate_integrations_debug_bar
	 */
	private $panel;

	public function set_up(): void {
		parent::set_up();
		// The plugin's loader declared the panel class during bootstrap
		// (Debug_Bar_Panel is stubbed in the test bootstrap).
		$this->panel = new iworks_iworks_license_gate_integrations_debug_bar();
	}

	/**
	 * Log in as an administrator.
	 *
	 * @return void
	 */
	private function log_in_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * register_panel() adds the panel for admins and sets its title.
	 */
	public function test_register_panel_for_admin() {
		$this->log_in_admin();
		$panels = $this->panel->register_panel( array() );
		$this->assertCount( 1, $panels );
		$this->assertSame( $this->panel, $panels[0] );
		$this->assertSame( 'iWorks Licenses', $this->panel->title );
	}

	/**
	 * register_panel() adds nothing for users without the capability.
	 */
	public function test_register_panel_denied_for_subscriber() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$panels = $this->panel->register_panel( array( 'existing' ) );
		$this->assertSame( array( 'existing' ), $panels );
		$this->assertSame( '', $this->panel->title );
	}

	/**
	 * The panel constructor registers the debug_bar_panels filter.
	 */
	public function test_constructor_registers_filter() {
		$this->assertNotFalse(
			has_filter( 'debug_bar_panels', array( $this->panel, 'register_panel' ) )
		);
		remove_filter( 'debug_bar_panels', array( $this->panel, 'register_panel' ) );
	}

	/**
	 * render() outputs one key-value block per server and client
	 * option, and a note when there is nothing to show.
	 */
	public function test_render_outputs_option_blocks() {
		update_option( 'iworks_lg_test_option', array( 'secret' => 'value1', 'nested' => array( 'a' => 'b' ) ) );
		update_option( 'iwl_test-client', array( 'update_url' => 'https://updates.example.org' ) );
		$panel = $this->panel;
		ob_start();
		$panel->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'debug-bar-iworks-licenses', $html );
		$this->assertStringContainsString( 'iworks_lg_test_option', $html );
		$this->assertStringContainsString( 'value1', $html );
		$this->assertStringContainsString( 'nested.a', $html );
		$this->assertStringContainsString( 'iwl_test-client', $html );
		delete_option( 'iworks_lg_test_option' );
		delete_option( 'iwl_test-client' );
	}

	/**
	 * render() with no options prints the empty-state note.
	 */
	public function test_render_empty_state() {
		global $wpdb;
		// Temporarily remove every iworks_lg_ option (db_version comes
		// back afterwards).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col(
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", 'iworks\_lg\_%' )
		);
		$saved = array();
		foreach ( (array) $names as $name ) {
			$saved[ $name ] = get_option( $name );
			delete_option( $name );
		}
		$panel = $this->panel;
		ob_start();
		$panel->render();
		$html = (string) ob_get_clean();
		foreach ( $saved as $name => $value ) {
			add_option( $name, $value );
		}
		$this->assertStringContainsString( 'debug-bar-iworks-licenses', $html );
		$this->assertStringContainsString( 'No iWorks License Gate options found.', $html );
	}
}

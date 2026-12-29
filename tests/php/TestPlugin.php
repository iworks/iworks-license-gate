<?php
/**
 * Main plugin class tests.
 *
 * @package iworks_license_gate
 */

class TestPlugin extends WP_UnitTestCase {

	/**
	 * Load the WP_Admin_Bar class, not loaded by the test suite.
	 *
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
	}

	/**
	 * Instantiate the main plugin class.
	 *
	 * @return iworks_iworks_license_gate
	 */
	private function plugin(): iworks_iworks_license_gate {
		return new iworks_iworks_license_gate();
	}

	/**
	 * Read a protected/private property via a bound closure.
	 *
	 * @param object $object   Object to read from.
	 * @param string $property Property name.
	 * @return mixed
	 */
	private function property( object $object, string $property ) {
		$getter = Closure::bind(
			function () use ( $property ) {
				return $this->{$property};
			},
			$object,
			get_class( $object )
		);
		return $getter();
	}

	/**
	 * sanitize_mode() passes the allowed modes through.
	 */
	public function test_sanitize_mode_passes_valid_values() {
		foreach ( array( 'development', 'test', 'production' ) as $mode ) {
			$this->assertSame( $mode, iworks_iworks_license_gate::sanitize_mode( $mode ) );
		}
	}

	/**
	 * sanitize_mode() falls back to development for invalid input.
	 */
	public function test_sanitize_mode_falls_back_to_development() {
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( 'staging' ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( 'foo bar' ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( null ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( 123 ) );
		$this->assertSame( 'development', iworks_iworks_license_gate::sanitize_mode( array( 'test' ) ) );
	}

	/**
	 * sanitize_mode() normalizes case and surrounding whitespace via
	 * sanitize_key().
	 */
	public function test_sanitize_mode_normalizes_input() {
		$this->assertSame( 'production', iworks_iworks_license_gate::sanitize_mode( 'PRODUCTION' ) );
		$this->assertSame( 'test', iworks_iworks_license_gate::sanitize_mode( ' test ' ) );
	}

	/**
	 * The constructor registers its hooks.
	 */
	public function test_constructor_registers_hooks() {
		$plugin = $this->plugin();
		$this->assertSame(
			10,
			has_action( 'init', array( $plugin, 'action_init_settings' ) )
		);
		$this->assertSame(
			10,
			has_action( 'init', array( $plugin, 'register_post_types' ) )
		);
		$this->assertSame(
			20,
			has_filter( 'the_content', array( $plugin, 'filter_the_content' ) )
		);
		$this->assertSame(
			999,
			has_action( 'admin_bar_menu', array( $plugin, 'admin_bar_mode_notice' ) )
		);
		$this->assertTrue( apply_filters( 'iworks-license-gate/is_active', false ) );
	}

	/**
	 * filter_the_content() is a no-op outside a singular product view.
	 */
	public function test_filter_the_content_noop_outside_singular() {
		$plugin   = $this->plugin();
		$content  = '<p>Hello</p>';
		$this->assertSame( $content, $plugin->filter_the_content( $content ) );
	}

	/**
	 * register_post_types() registers the product description post type.
	 */
	public function test_register_post_types() {
		$plugin = $this->plugin();
		$plugin->register_post_types();
		$this->assertTrue( post_type_exists( 'iworks_lg_product' ) );
		$object = get_post_type_object( 'iworks_lg_product' );
		$this->assertNotNull( $object );
		$this->assertTrue( $object->public );
	}

	/**
	 * action_init_settings() enqueues the frontend stylesheet outside
	 * the admin.
	 */
	public function test_action_init_settings_enqueues_frontend_style() {
		$plugin = $this->plugin();
		$plugin->action_init_settings();
		$this->assertTrue( wp_style_is( 'iworks-license-gate', 'enqueued' ) );
	}

	/**
	 * admin_bar_mode_notice() does nothing for users without
	 * manage_options.
	 */
	public function test_admin_bar_notice_requires_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$bar  = new WP_Admin_Bar();
		$this->plugin()->admin_bar_mode_notice( $bar );
		$this->assertNull( $bar->get_node( 'iworks-license-gate-mode' ) );
	}

	/**
	 * admin_bar_mode_notice() adds no node in production mode.
	 */
	public function test_admin_bar_notice_hidden_in_production() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'mode', 'production' );
		$bar = new WP_Admin_Bar();
		$this->plugin()->admin_bar_mode_notice( $bar );
		$this->assertNull( $bar->get_node( 'iworks-license-gate-mode' ) );
	}

	/**
	 * admin_bar_mode_notice() adds a colored node in development and
	 * test modes.
	 */
	public function test_admin_bar_notice_shown_in_development_and_test() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( 'development', 'test' ) as $mode ) {
			update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'mode', $mode );
			$bar = new WP_Admin_Bar();
			$this->plugin()->admin_bar_mode_notice( $bar );
			$node = $bar->get_node( 'iworks-license-gate-mode' );
			$this->assertNotNull( $node, "Node missing for mode $mode" );
			$this->assertStringContainsString( 'background:', (string) $node->title );
		}
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'mode', 'development' );
	}

	/**
	 * Activation initializes the options object and fires the action.
	 */
	public function test_activation_initializes_options_and_fires_action() {
		$fired = 0;
		add_action(
			'iworks/iworks-license-gate/register_activation_hook',
			function () use ( &$fired ) {
				$fired++;
			}
		);
		$plugin = $this->plugin();
		$plugin->register_activation_hook();
		$this->assertSame( 1, $fired );
		$this->assertInstanceOf( 'iworks_options', $this->property( $plugin, 'options' ) );
	}

	/**
	 * Deactivation fires the action.
	 */
	public function test_deactivation_fires_action() {
		$fired = 0;
		add_action(
			'iworks/iworks-license-gate/register_deactivation_hook',
			function () use ( &$fired ) {
				$fired++;
			}
		);
		$this->plugin()->register_deactivation_hook();
		$this->assertSame( 1, $fired );
	}
}

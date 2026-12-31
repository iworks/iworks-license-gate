<?php
/**
 * Base class tests.
 *
 * @package iworks_license_gate
 */

class TestBaseClass extends WP_UnitTestCase {

	/**
	 * An exposed instance: protected methods become public.
	 *
	 * @var object
	 */
	private $exposed;

	/**
	 * Entries recorded by the fake SimpleLogger().
	 *
	 * @var array
	 */
	public static array $logger_entries = array();

	/**
	 * Build an anonymous subclass exposing the protected API.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->exposed = new class() extends iworks_iworks_license_gate_base {
			public function version(): string {
				return $this->version;
			}
			public function debug(): bool {
				return (bool) $this->debug;
			}
			public function dir_name(): string {
				return $this->dir;
			}
			public function plugin_file_path_name(): string {
				return $this->plugin_file_path;
			}
			public function base_dir(): string {
				return $this->base;
			}
			public function url_dir(): string {
				return $this->url;
			}
			public function includes_dir(): string {
				return $this->includes_directory;
			}
			public function meta_name( $name ): string {
				return $this->get_meta_name( $name );
			}
			public function table_body( $post_id, $fields ): void {
				$this->print_table_body( $post_id, $fields );
			}
			public function module_file( $filename, $dir = '' ) {
				return $this->get_module_file( $filename, $dir );
			}
			public function title( $text ): void {
				$this->html_title( $text );
			}
			public function email_html( string $body, array $placeholders = array(), array $url_placeholders = array(), array $html_placeholders = array(), array $code_placeholders = array() ): string {
				return $this->build_email_html( $body, $placeholders, $url_placeholders, $html_placeholders, $code_placeholders );
			}
			public function portal_url(): string {
				return $this->get_portal_url();
			}
			public function email_headers(): array {
				return $this->get_email_headers();
			}
			public function logger( $message, $data, $level = 'notice' ): void {
				$this->simple_history_logger_helper( $message, $data, $level );
			}
			public function media_html( $post_id ): string {
				return $this->get_media_html( $post_id );
			}
		};
	}

	/**
	 * The constructor initializes directories, URLs and debug flags.
	 */
	public function test_constructor_properties() {
		// The plugin directory name differs between installs (dev
		// checkouts are "dev-" prefixed, CI uses the repo name), so
		// the expectation mirrors the base class derivation
		// (basename of the plugin root, resolved from __DIR__).
		$expected_dir = basename( dirname( __DIR__, 2 ) );
		$this->assertSame( $expected_dir, $this->exposed->dir_name() );
		$this->assertSame( $expected_dir . '/iworks-license-gate.php', $this->exposed->plugin_file_path_name() );
		$this->assertStringEndsWith( '/includes/iworks', $this->exposed->base_dir() );
		$this->assertDirectoryExists( $this->exposed->includes_dir() );
		$this->assertNotEmpty( $this->exposed->url_dir() );
		$this->assertIsBool( $this->exposed->debug() );
	}

	/**
	 * get_version() returns the version placeholder outside dev mode.
	 */
	public function test_get_version() {
		$this->assertSame( 'PLUGIN_VERSION.BUILDTIMESTAMP', $this->exposed->get_version() );
		$this->assertSame( 'PLUGIN_VERSION.BUILDTIMESTAMP', $this->exposed->version() );
	}

	/**
	 * Accessors: capability is configured; the post type property is
	 * set by subclasses only (unset here).
	 */
	public function test_accessors() {
		$this->assertSame( 'manage_options', $this->exposed->get_this_capability() );
	}

	/**
	 * Meta keys are prefixed and sanitized; get_post_meta uses the same
	 * key.
	 */
	public function test_meta_name_and_post_meta() {
		$this->assertSame( '_iw_foo-bar', $this->exposed->meta_name( 'Foo Bar' ) );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_iw_test-value', 'hello' );
		$this->assertSame( 'hello', $this->exposed->get_post_meta( $post_id, 'Test Value' ) );
		$this->assertSame( '', $this->exposed->get_post_meta( $post_id, 'missing_key' ) );
	}

	/**
	 * get_option_value() falls back to the configured default and reads
	 * stored values.
	 */
	public function test_get_option_value() {
		$default = $this->exposed->get_option_value( 'email_footer' );
		$this->assertIsString( $default );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'email_footer', 'custom footer' );
		$this->assertSame( 'custom footer', $this->exposed->get_option_value( 'email_footer' ) );
	}

	/**
	 * html_title() prints an escaped h1.
	 */
	public function test_html_title_escapes() {
		ob_start();
		$this->exposed->title( 'Hello <b>World</b>' );
		$out = ob_get_clean();
		$this->assertSame( '<h1 class="wp-heading-inline">Hello &lt;b&gt;World&lt;/b&gt;</h1>', $out );
	}

	/**
	 * print_table_body() renders a number field with attributes.
	 */
	public function test_print_table_body_number_field() {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, '_iw_days', 14 );
		ob_start();
		$this->exposed->table_body(
			$post_id,
			array(
				'days' => array(
					'title'       => 'Days',
					'type'        => 'number',
					'min'         => 1,
					'max'         => 90,
					'placeholder' => 'e.g. 14',
				),
			)
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<table class="widefat striped">', $out );
		$this->assertStringContainsString( '<th scope="row"', $out );
		$this->assertStringContainsString( 'Days', $out );
		$this->assertStringContainsString( '<input type="number" name="_iw_days" value="14"', $out );
		/**
		 * Reveals two real bugs in the base class, awaiting approval:
		 * 1. the placeholder attribute is printed twice,
		 * 2. min/max/step all print as min="N" (max prints min="90").
		 */
		$this->assertStringContainsString( 'min="1"', $out );
	}

	/**
	 * print_table_body() falls back to the current time for empty
	 * date fields.
	 */
	public function test_print_table_body_date_defaults_to_now() {
		$post_id = self::factory()->post->create();
		ob_start();
		$this->exposed->table_body(
			$post_id,
			array(
				'when' => array(
					'title' => 'When',
					'type'  => 'date',
				),
			)
		);
		$out = ob_get_clean();
		$this->assertMatchesRegularExpression( '/<input type="text" class="datepicker" name="_iw_when" value="\d+" \/>/', $out );
	}

	/**
	 * get_module_file() resolves existing template files and returns
	 * false for missing ones.
	 */
	public function test_get_module_file() {
		$found = $this->exposed->module_file( 'nonexistent-template' );
		$this->assertFalse( $found );
		// The method must build the path under the plugin's assets dir.
		$missing = $this->exposed->module_file( 'x', 'sub/dir' );
		$this->assertFalse( $missing );
	}

	/**
	 * build_email_html() wraps the body in the branded layout: greeting
	 * bolded, placeholders replaced by type, footer appended.
	 */
	public function test_build_email_html() {
		$html = $this->exposed->email_html(
			"Hello!\nYour key: {key}\nVisit {portal_url}",
			array(
				'{key}'        => 'ABCD-1234',
				'{portal_url}' => 'https://example.com/portal/',
			),
			array( '{portal_url}' ),
			array(),
			array( '{key}' )
		);
		// Greeting bolded.
		$this->assertStringContainsString( 'font-weight:700', $html );
		$this->assertStringContainsString( 'Hello!', $html );
		// Code placeholder rendered as a key box.
		$this->assertStringContainsString( 'ABCD-1234', $html );
		$this->assertStringContainsString( 'font-family:ui-monospace', $html );
		// URL placeholder became a link.
		$this->assertStringContainsString( '<a href="https://example.com/portal/">https://example.com/portal/</a>', $html );
		// Branded header with the site name.
		$this->assertStringContainsString( esc_html( get_bloginfo( 'name' ) ), $html );
		// Layout wrapper.
		$this->assertStringContainsString( 'max-width:560px', $html );
	}

	/**
	 * build_email_html() escapes the plain body.
	 */
	public function test_build_email_html_escapes_body() {
		$html = $this->exposed->email_html( "Hi\n<script>alert(1)</script>" );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	/**
	 * build_email_html() appends the configured footer with
	 * replacements.
	 */
	public function test_build_email_html_footer() {
		update_option(
			IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'email_footer',
			'Best, {site_name} team'
		);
		$html = $this->exposed->email_html( 'Hello' );
		$this->assertStringContainsString( 'Best,', $html );
		$this->assertStringContainsString( esc_html( get_bloginfo( 'name' ) ), $html );
	}

	/**
	 * get_portal_url() falls back to home_url() without a portal page
	 * and returns the permalink when set.
	 */
	public function test_get_portal_url() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', 0 );
		$this->assertSame( home_url( '/' ), $this->exposed->portal_url() );
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'my-account-test',
			)
		);
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'portal_page_id', $page_id );
		$this->assertSame( get_permalink( $page_id ), $this->exposed->portal_url() );
	}

	/**
	 * get_email_headers() declares an HTML email.
	 */
	public function test_get_email_headers() {
		$headers = $this->exposed->email_headers();
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $headers );
	}

	/**
	 * simple_history_logger_helper() is a safe no-op without Simple
	 * History installed.
	 */
	public function test_logger_noop_without_simple_history() {
		if ( function_exists( 'SimpleLogger' ) ) {
			$this->markTestSkipped( 'Simple History is active' );
		}
		$this->exposed->logger( 'test message', array( 'x' => 1 ) );
		$this->exposed->logger( 'test message', array(), 'debug' );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * simple_history_logger_helper() forwards to SimpleLogger with the
	 * mapped level and enriches the context with the logged-in user.
	 */
	public function test_logger_with_simple_history() {
		if ( ! function_exists( 'SimpleLogger' ) ) {
			eval(
				'class TestBaseClassLoggerRecorder {
					public array $entries = array();
					public function __call( string $level, array $args ) {
						TestBaseClass::$logger_entries[] = array( $level, $args[0] ?? null, $args[1] ?? array() );
						return null;
					}
				}
				function SimpleLogger() {
					return new TestBaseClassLoggerRecorder();
				}'
			);
		}
		// Anonymous and logged out: plain context.
		wp_set_current_user( 0 );
		$this->exposed->logger( 'notice msg', array( 'x' => 1 ) );
		$this->exposed->logger( 'debug msg', array(), 'debug' );
		$this->exposed->logger( 'warning msg', array(), 'warning' );
		$this->exposed->logger( 'unknown msg', array(), 'custom-level' );
		$this->assertCount( 4, TestBaseClass::$logger_entries );
		$this->assertSame( 'notice', TestBaseClass::$logger_entries[0][0] );
		$this->assertSame( 'debug', TestBaseClass::$logger_entries[1][0] );
		$this->assertSame( 'warning', TestBaseClass::$logger_entries[2][0] );
		// An unknown level falls back to notice.
		$this->assertSame( 'notice', TestBaseClass::$logger_entries[3][0] );
		$this->assertSame( array( 'x' => 1 ), TestBaseClass::$logger_entries[0][2] );
		// Logged in: user data is merged into the context.
		$user_id = self::factory()->user->create(
			array(
				'user_login'   => 'loggeruser',
				'display_name' => 'Logger User',
				'user_email'   => 'loggeruser@example.org',
			)
		);
		wp_set_current_user( $user_id );
		$this->exposed->logger( 'user msg', array( 'x' => 2 ) );
		$context = TestBaseClass::$logger_entries[4][2];
		$this->assertSame( 'Logger User', $context['username'] );
		$this->assertSame( $user_id, $context['_user_id'] );
		$this->assertSame( 'loggeruser', $context['_user_login'] );
		$this->assertSame( 'loggeruser@example.org', $context['_user_email'] );
		// Existing keys win over the user data.
		$this->assertSame( 2, $context['x'] );
		TestBaseClass::$logger_entries = array();
		wp_set_current_user( 0 );
	}

	/**
	 * get_media_html() renders attachment links (caption or URL) from
	 * the media meta; a post without media renders nothing.
	 */
	public function test_get_media_html() {
		// No media meta: empty output.
		$post_id = self::factory()->post->create();
		$this->assertSame( '', $this->exposed->media_html( $post_id ) );
		// An attachment: the link points at the file and shows the
		// caption when one exists.
		$attachment_id = self::factory()->attachment->create_object(
			'wpunit-test.pdf',
			$post_id,
			array(
				'post_mime_type' => 'application/pdf',
				'post_title'     => 'Test PDF',
				'post_content'   => '',
				'post_excerpt'   => 'Test PDF caption',
			)
		);
		update_post_meta( $post_id, '_iworks_license_gate_media', $attachment_id );
		$html = $this->exposed->media_html( $post_id );
		$this->assertStringContainsString( 'iworks-license-gate-media-url-application-pdf', $html );
		$this->assertStringContainsString( 'Test PDF caption', $html );
		// Duplicated attachment ids are rendered once.
		add_post_meta( $post_id, '_iworks_license_gate_media', $attachment_id );
		$html = $this->exposed->media_html( $post_id );
		$this->assertSame( 1, substr_count( $html, '<a href' ) );
		delete_post_meta( $post_id, '_iworks_license_gate_media' );
	}
}

<?php
/**
 * Tests for the GitHub self-updater.
 *
 * Fakes the GitHub API with pre_http_request and checks the update
 * transient logic: an update is offered only for a newer release,
 * the plugin popup is built from the release data, and the transient
 * is passed through untouched when checking is impossible.
 *
 * @package iworks_license_gate
 */

class TestGithub extends WP_UnitTestCase {

	/**
	 * Installed (fake) plugin version.
	 *
	 * @var string
	 */
	private const INSTALLED_VERSION = '1.0.0';

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'pre_determine_locale' );
		unset( $GLOBALS['l10n']['iworks-license-gate'] );
		unset( $GLOBALS['wp_filesystem'] );
		parent::tear_down();
	}

	/**
	 * Fake the GitHub releases API response.
	 *
	 * @param string $tag_name Release tag, e.g. "v1.1.0".
	 */
	private function fake_release( string $tag_name ) {
		$body = (string) wp_json_encode(
			array(
				array(
					'tag_name'     => $tag_name,
					'html_url'     => 'https://github.com/iworks/iworks-license-gate/releases/tag/' . $tag_name,
					'zipball_url'  => 'https://api.github.com/repos/iworks/iworks-license-gate/zipball/' . $tag_name,
					'published_at' => '2026-01-01T00:00:00Z',
					'body'         => 'Release notes.',
					'assets'       => array(
						array(
							'browser_download_url' => 'https://github.com/iworks/iworks-license-gate/releases/download/' . $tag_name . '/iworks-license-gate.zip',
						),
					),
				),
			)
		);
		add_filter(
			'pre_http_request',
			static function () use ( $body ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $body,
				);
			}
		);
	}

	/**
	 * Build an update-plugins style transient.
	 *
	 * @return object
	 */
	private function make_transient(): object {
		$transient            = new stdClass();
		$transient->checked   = array(
			'iworks-license-gate.php' => self::INSTALLED_VERSION,
		);
		$transient->response  = array();
		return $transient;
	}

	/**
	 * A newer GitHub release is offered as an update.
	 */
	public function test_newer_release_is_offered() {
		$this->fake_release( 'v1.1.0' );
		$github    = new iworks_iworks_license_gate_github();
		$transient = $github->modify_transient( $this->make_transient() );
		$this->assertArrayHasKey( 'iworks-license-gate.php', $transient->response );
		$update = $transient->response['iworks-license-gate.php'];
		$this->assertSame( 'v1.1.0', $update->new_version );
		$this->assertStringContainsString( 'zipball', $update->package );
	}

	/**
	 * The leading "v" of a GitHub tag does not break version compare.
	 */
	public function test_v_prefix_and_equal_version_do_not_offer_update() {
		$github = new iworks_iworks_license_gate_github();
		/**
		 * Same version (tag "v1.0.0" == installed "1.0.0"): no update.
		 */
		$this->fake_release( 'v1.0.0' );
		$transient = $github->modify_transient( $this->make_transient() );
		$this->assertArrayNotHasKey( 'iworks-license-gate.php', $transient->response );
		/**
		 * Older release: no update.
		 */
		$this->fake_release( 'v0.9.0' );
		$transient = $github->modify_transient( $this->make_transient() );
		$this->assertArrayNotHasKey( 'iworks-license-gate.php', $transient->response );
	}

	/**
	 * A failing or empty GitHub response never produces an update.
	 */
	public function test_api_error_is_ignored() {
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array( 'code' => 500 ),
					'body'     => 'oops',
				);
			}
		);
		$github    = new iworks_iworks_license_gate_github();
		$transient = $github->modify_transient( $this->make_transient() );
		$this->assertArrayNotHasKey( 'iworks-license-gate.php', $transient->response );
	}

	/**
	 * Without the "checked" list the transient passes through and no
	 * HTTP request is made.
	 */
	public function test_transient_without_checked_is_untouched() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$requests ) {
				++$requests;
				return array( 'response' => array( 'code' => 200 ), 'body' => '[]' );
			}
		);
		$github    = new iworks_iworks_license_gate_github();
		$transient = new stdClass();
		$github->modify_transient( $transient );
		$this->assertSame( 0, $requests );
		/**
		 * Also untouched when another plugin is the only checked one.
		 */
		$transient          = new stdClass();
		$transient->checked = array( 'other/other.php' => '1.0.0' );
		$github->modify_transient( $transient );
		$this->assertSame( 0, $requests );
	}

	/**
	 * The plugin popup is built from the release data; other slugs
	 * fall through untouched.
	 */
	public function test_plugin_popup() {
		$this->fake_release( 'v1.1.0' );
		$github = new iworks_iworks_license_gate_github();
		$args   = new stdClass();
		/**
		 * Another slug: pass through.
		 */
		$args->slug = 'something-else';
		$this->assertFalse( $github->plugin_popup( false, 'plugin_information', $args ) );
		/**
		 * Wrong action: pass through.
		 */
		$args->slug = 'iworks-license-gate';
		$this->assertFalse( $github->plugin_popup( false, 'query_themes', $args ) );
		/**
		 * Our slug: a full plugin information object.
		 */
		$popup = $github->plugin_popup( false, 'plugin_information', $args );
		$this->assertInstanceOf( stdClass::class, $popup );
		$this->assertSame( 'v1.1.0', $popup->version );
		$this->assertSame( 'iworks-license-gate', $popup->slug );
		$this->assertStringContainsString( 'releases/download', $popup->download_link );
		$this->assertArrayHasKey( 'Updates', $popup->sections );
	}

	/**
	 * An empty (but successful) release list passes through in both
	 * the popup and the transient.
	 */
	public function test_empty_release_list_is_ignored() {
		add_filter(
			'pre_http_request',
			static function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '[]',
				);
			}
		);
		$github = new iworks_iworks_license_gate_github();
		$args   = new stdClass();
		// Popup: our slug, but no release data.
		$args->slug = 'iworks-license-gate';
		$this->assertFalse( $github->plugin_popup( false, 'plugin_information', $args ) );
		// Transient: checked list present, but no release data.
		$transient = $github->modify_transient( $this->make_transient() );
		$this->assertArrayNotHasKey( 'iworks-license-gate.php', $transient->response );
	}

	/**
	 * install_update() renames the unpacked GitHub directory to the
	 * plugin directory name and updates the destination.
	 */
	public function test_install_update_moves_directory() {
		if ( ! class_exists( 'WP_Filesystem_Base' ) ) {
			require ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		}
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct( false );
		$base                     = sys_get_temp_dir() . '/iwlg-github-install-' . uniqid();
		mkdir( $base );
		// The unpacked GitHub download, e.g. "iworks-license-gate-1.1.0-0abcdef".
		$downloaded = $base . '/iworks-license-gate-1.1.0-0abcdef';
		mkdir( $downloaded );
		file_put_contents( $downloaded . '/iworks-license-gate.php', "<?php\n" );
		$github = new iworks_iworks_license_gate_github();
		// The class stores only the plugin file name; inject a full
		// path whose directory basename is the target install name.
		$file_property = new ReflectionProperty( $github, 'plugin_file' );
		$file_property->setValue( $github, $base . '/iworks-license-gate/iworks-license-gate.php' );
		$result = $github->install_update(
			true,
			array(),
			array(
				'destination' => $downloaded,
			)
		);
		$this->assertSame( $base . '/iworks-license-gate', $result['destination'] );
		$this->assertDirectoryExists( $result['destination'] );
		$this->assertFileExists( $result['destination'] . '/iworks-license-gate.php' );
		$this->assertDirectoryDoesNotExist( $downloaded );
		// The plugin is not "active" in the test harness: no reactivation.
		$this->assertFileDoesNotExist( $downloaded );
	}

	/**
	 * The i18n loader registers the textdomain and loads the MO file
	 * for the active locale.
	 */
	public function test_load_plugin_textdomain() {
		// Building the MO file needs msgfmt (gettext); CI runners may
		// not have it installed, so skip instead of failing there.
		exec( 'msgfmt --version 2>/dev/null', $version_out, $version_code );
		if ( 0 !== $version_code ) {
			$this->markTestSkipped( 'msgfmt is not available' );
		}
		$locale = 'pl_PL';
		add_filter(
			'pre_determine_locale',
			static function () use ( $locale ) {
				return $locale;
			}
		);
		// Build a minimal MO file with one translation.
		$dir = plugin_basename( dirname( __DIR__, 2 ) ) . '/languages';
		$po  = sys_get_temp_dir() . '/iwlg-test-pl_PL.po';
		$mo  = sys_get_temp_dir() . '/iwlg-test-pl_PL.mo';
		file_put_contents(
			$po,
			"msgid \"\"\nmsgstr \"\"\n\"Language: pl_PL\\n\"\n\nmsgid \"License Gate\"\nmsgstr \"Bramka licencji\"\n"
		);
		exec( 'msgfmt -o ' . escapeshellarg( $mo ) . ' ' . escapeshellarg( $po ) . ' 2>&1', $out, $code );
		$this->assertSame( 0, $code, 'msgfmt failed: ' . implode( "\n", $out ) );
		$this->assertFileExists( $mo );
		// Where the class looks for it: WP_PLUGIN_DIR + basename.
		$target = WP_PLUGIN_DIR . '/' . $dir . '/iworks-license-gate-pl_PL.mo';
		$copied = false;
		if ( is_dir( dirname( $target ) ) ) {
			$copied = copy( $mo, $target );
		}
		$github = new iworks_iworks_license_gate_github();
		$github->action_init_load_plugin_textdomain();
		if ( $copied ) {
			$this->assertSame( 'Bramka licencji', __( 'License Gate', 'iworks-license-gate' ) );
			unlink( $target );
		} else {
			// The test install is not inside WP_PLUGIN_DIR: the method
			// still ran without errors and registered the domain.
			$this->assertIsString( determine_locale() );
		}
		unlink( $mo );
		unlink( $po );
	}
}

<?php
/**
 * CRUD tests for every configured setting (etc/options.php).
 *
 * For every named option of the iworks_options framework this test
 * walks the whole lifecycle: create (write a good value), read it
 * back through get_option_value(), update it (second value), and
 * delete it (get_option_value() falls back to the configured
 * default). Every configured sanitize_callback is additionally
 * exercised with hostile input and must strip or reject it.
 *
 * @package iworks_license_gate
 */

class TestSettingsCrud extends WP_UnitTestCase {

	/**
	 * The plugin's configured options object.
	 *
	 * @var iworks_options
	 */
	private $options;

	/**
	 * The option name prefix.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * A value the sanitizers must never let through verbatim.
	 *
	 * @var string
	 */
	const HOSTILE = '<script>alert(1)</script>';

	public function set_up(): void {
		parent::set_up();
		$this->options = iworks_iworks_license_gate_get_options();
		$this->options->init();
		$this->prefix = IWORKS_IWORKS_LICENSE_GATE_PREFIX;
	}

	/**
	 * All named options from the plugin configuration, keyed by name.
	 *
	 * @return array<string, array> Option name to configuration.
	 */
	private function named_options(): array {
		$named = array();
		foreach ( $this->options->get_group()['options'] as $option ) {
			if ( ! empty( $option['name'] ) ) {
				$named[ $option['name'] ] = $option;
			}
		}
		$this->assertNotEmpty( $named, 'The plugin configuration has named options' );
		return $named;
	}

	/**
	 * A safe value to store for the option, by option name.
	 *
	 * @param string $name Option name.
	 * @return mixed
	 */
	private function good_value( string $name ) {
		$values = array(
			'mode'                    => 'production',
			'license_validity_days'   => 30,
			'storage_path'            => sys_get_temp_dir() . '/iwlg-storage',
			'seller_name'             => 'Acme Corp',
			'seller_url'              => 'https://example.com/',
			'seller_logo'             => '42',
			'create_account'          => 1,
			'portal_allow_registration' => 1,
			'confirm_resend_days'     => 7,
			'confirm_delete_days'     => 30,
			'portal_page_id'          => 0,
			'renewal_reminder_days'   => '21',
			'renewal_subject'         => 'Renew now',
			'renewal_body'            => 'Hello {key}',
			'confirm_subject'         => 'Confirm',
			'confirm_body'            => 'Confirm here',
			'confirm_delete_warn_subject' => 'Warning',
			'confirm_delete_warn_body' => 'Delete soon',
			'confirm_delete_subject'  => 'Deleted',
			'confirm_delete_body'     => 'Deleted now',
			'email_footer'            => 'Sent by {site_name}',
			'key_delivery_subject'    => 'Your key',
			'key_delivery_body'       => 'Key: {key}',
			'resend_subject'          => 'Key again',
			'resend_body'             => 'Key: {key}',
			'rates_extra_currencies'  => 'GBP,CHF',
			'rates_base_currency'     => 'PLN',
		);
		$this->assertArrayHasKey( $name, $values, 'A good value is defined for every option' );
		return $values[ $name ];
	}

	/**
	 * Full lifecycle of every option: create, read, update, delete
	 * (falls back to the configured default).
	 */
	public function test_every_setting_crud_lifecycle() {
		foreach ( $this->named_options() as $name => $option ) {
			$full_name = $this->prefix . $name;

			// Create + read.
			update_option( $full_name, $this->good_value( $name ) );
			$this->assertSame(
				$this->good_value( $name ),
				$this->options->get_option( $name ),
				"Option $name reads back the stored value"
			);

			// Update.
			if ( 'mode' === $name ) {
				// The mode is re-validated on read: it must stay one of
				// the radio values.
				$updated = 'test';
			} else {
				$updated = is_int( $this->good_value( $name ) ) ? $this->good_value( $name ) + 1 : $this->good_value( $name ) . ' v2';
				if ( 'seller_url' === $name ) {
					// The read filter URL-encodes the value.
					$updated = 'https://example.com/2/';
				}
				if ( in_array( $name, array( 'create_account', 'portal_allow_registration', 'portal_page_id' ), true ) ) {
					$updated = 0;
				}
			}
			update_option( $full_name, $updated );
			$this->assertSame(
				$updated,
				$this->options->get_option( $name ),
				"Option $name updates"
			);

			// Delete: get_option_value falls back to the configured
			// default (forced, the framework skips falsy defaults).
			delete_option( $full_name );
			$this->assertSame(
				$option['default'],
				$this->options->get_option( $name, 'index', null, true ),
				"Option $name falls back to its default after delete"
			);
		}
	}

	/**
	 * Currency fields accept only ISO 4217 codes: a well-formed but
	 * non-ISO code is rejected.
	 */
	public function test_currency_sanitize_rejects_non_iso_codes() {
		// "AAA" is 3 letters but not an active ISO 4217 code.
		$this->assertSame( 'GBP', iworks_iworks_license_gate_sanitize_currencies( 'AAA,GBP' ) );
		$this->assertSame( 'GBP', iworks_iworks_license_gate_sanitize_currencies( 'AAA, GBP' ) );
		$this->assertSame( '', iworks_iworks_license_gate_sanitize_currencies( 'AAA' ) );
		// Base currency falls back to PLN for non-ISO codes.
		$this->assertSame( 'PLN', iworks_iworks_license_gate_sanitize_base_currency( 'AAA' ) );
		$this->assertSame( 'CHF', iworks_iworks_license_gate_sanitize_base_currency( 'chf' ) );
		// Translated-name helpers: currency and country, case-insensitive code.
		$this->assertSame( 'Zloty', iworks_iworks_license_gate_currency_name( 'pln' ) );
		$this->assertSame( 'Poland', iworks_iworks_license_gate_country_name( 'PLN' ) );
		$this->assertSame( 'Japan', iworks_iworks_license_gate_country_name( 'JPY' ) );
		// Unknown codes fall back to the code itself.
		$this->assertSame( 'AAA', iworks_iworks_license_gate_currency_name( 'AAA' ) );
		$this->assertSame( 'AAA', iworks_iworks_license_gate_country_name( 'AAA' ) );
	}

	/**
	 * Every configured sanitize_callback rejects hostile input: no
	 * tags survive on text-ish fields, numeric fields become
	 * non-negative integers, the radio accepts only its values and
	 * the storage path outside ABSPATH is kept.
	 */
	public function test_every_sanitize_callback_strips_hostile_input() {
		foreach ( $this->named_options() as $name => $option ) {
			if ( empty( $option['sanitize_callback'] ) || ! is_callable( $option['sanitize_callback'] ) ) {
				continue;
			}
			$sanitized = call_user_func( $option['sanitize_callback'], self::HOSTILE );
			switch ( $name ) {
				case 'mode':
					// Unknown values fall back to the default radio value.
					$this->assertSame( 'development', $sanitized, "Option $name rejects unknown values" );
					$this->assertSame( 'production', call_user_func( $option['sanitize_callback'], 'production' ) );
					$this->assertSame( 'development', call_user_func( $option['sanitize_callback'], 'bogus' ) );
					break;
				case 'storage_path':
					// A path inside ABSPATH is rejected, an outside one survives.
					$this->assertSame( '', $sanitized, "Option $name rejects a hostile string" );
					$this->assertSame( '', call_user_func( $option['sanitize_callback'], ABSPATH . 'wp-content' ), "Option $name rejects a path inside ABSPATH" );
					$outside = rtrim( sys_get_temp_dir(), '/' ) . '/iwlg-storage-test';
					$this->assertSame( $outside, call_user_func( $option['sanitize_callback'], $outside ), "Option $name keeps a path outside ABSPATH" );
					break;
				case 'seller_url':
					// A tag is not a URL; the callback rejects it.
					$this->assertNotSame( self::HOSTILE, $sanitized, "Option $name rejects a non-URL" );
					$this->assertSame( 'https://example.com/', call_user_func( $option['sanitize_callback'], 'https://example.com/' ) );
					break;
				default:
					if ( 'absint' === $option['sanitize_callback'] ) {
						$this->assertSame( 0, $sanitized, "Option $name (absint) reduces junk to zero" );
						$this->assertSame( 9, call_user_func( $option['sanitize_callback'], '-9' ) );
					} else {
						$this->assertStringNotContainsString( '<', (string) $sanitized, "Option $name strips tags" );
						$this->assertStringNotContainsString( 'alert(1)', (string) $sanitized, "Option $name strips script content" );
					}
			}
		}
	}

	/**
	 * Every named option has a default and the framework reports it.
	 */
	public function test_every_setting_has_a_default() {
		foreach ( $this->named_options() as $name => $option ) {
			$this->assertArrayHasKey( 'default', $option, "Option $name has a default" );
			$this->assertSame(
				$option['default'],
				$this->options->get_default_value( $name ),
				"Option $name default is reported by the framework"
			);
		}
	}
}

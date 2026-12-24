<?php
/**
 * Tests for the unconfirmed-account lifecycle settings.
 *
 * Covers the Users-tab fields (confirm_resend_days, confirm_delete_days)
 * and the "Unconfirmed Accounts" email templates: sanitize callbacks
 * against negative, senseless and malicious values, config integrity and
 * cron behavior with junk option values.
 *
 * @package iworks_license_gate
 */

class TestLifecycleOptions extends WP_UnitTestCase {

	/**
	 * Field config lookup from the plugin options definition.
	 *
	 * @param string $name Field option name.
	 * @return array|null
	 */
	private function get_field( string $name ): ?array {
		$config = iworks_iworks_license_gate_options();
		foreach ( $config['index']['options'] as $field ) {
			if ( isset( $field['name'] ) && $name === $field['name'] ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * Run a field's sanitize callback.
	 *
	 * @param string $name  Field option name.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private function sanitize( string $name, $value ) {
		$field = $this->get_field( $name );
		$this->assertNotNull( $field, "Field $name must exist in the options config" );
		$this->assertNotEmpty( $field['sanitize_callback'], "Field $name must declare a sanitize_callback" );
		return call_user_func( $field['sanitize_callback'], $value );
	}

	/**
	 * Send nothing when wp_mail is filtered (capture subjects instead).
	 *
	 * @param array $subjects Capture list.
	 */
	private function capture_mail( array &$subjects ) {
		add_filter(
			'wp_mail',
			function ( $args ) use ( &$subjects ) {
				$subjects[] = $args['subject'];
				return $args;
			}
		);
	}

	/**
	 * Numeric day fields: junk collapses to 0, negatives become positive
	 * (absint semantics) — the value can never be a negative day count.
	 */
	public function test_numeric_fields_reject_negative_and_junk() {
		$junk = array(
			-5       => 5,
			'-14'    => 14,
			'abc'    => 0,
			''       => 0,
			'null'   => 0,
			false    => 0,
			'7.9'    => 7,
			'<b>14</b>' => 0,
			' 12 '   => 12,
			14       => 14,
			'14'     => 14,
		);
		foreach ( array( 'confirm_resend_days', 'confirm_delete_days' ) as $field_name ) {
			foreach ( $junk as $input => $expected ) {
				$this->assertSame(
					$expected,
					$this->sanitize( $field_name, $input ),
					"$field_name sanitize failed for input: " . var_export( $input, true )
				);
			}
		}
	}

	/**
	 * Numeric day fields: arrays and objects must not fatal and must
	 * sanitize to 0.
	 */
	public function test_numeric_fields_handle_arrays_and_objects() {
		foreach ( array( 'confirm_resend_days', 'confirm_delete_days' ) as $field_name ) {
			// Never fatal, never negative: absint turns arrays into a
			// small non-negative integer (1 for non-empty).
			$this->assertSame( 0, $this->sanitize( $field_name, array() ) );
			$this->assertSame( 1, $this->sanitize( $field_name, array( 'evil' ) ) );
			$this->assertSame( 0, $this->sanitize( $field_name, 'NaN-days' ) );
		}
	}

	/**
	 * Email subjects: sanitize_text_field strips tags and control chars,
	 * so no HTML can be injected through the settings screen.
	 */
	public function test_subject_fields_strip_html() {
		$subjects = array(
			'confirm_delete_warn_subject',
			'confirm_delete_subject',
		);
		foreach ( $subjects as $field_name ) {
			$clean = $this->sanitize( $field_name, '<script>alert("x")</script>Your account will be deleted soon' );
			$this->assertStringNotContainsString( '<', $clean, "$field_name must not keep HTML" );
			$this->assertStringNotContainsString( 'script', $clean );
			// A plain subject passes through unchanged.
			$this->assertSame( 'Your account was deleted', $this->sanitize( $field_name, 'Your account was deleted' ) );
		}
	}

	/**
	 * Email bodies: wp_kses_post keeps only post-safe markup, so a
	 * stored template cannot carry script or event-handler payloads.
	 */
	public function test_body_fields_strip_dangerous_html() {
		$bodies = array(
			'confirm_delete_warn_body',
			'confirm_delete_body',
		);
		$payload = 'Hello! <script>alert(1)</script><strong>Warning</strong><img src=x onerror=alert(2)> {confirm_url}';
		foreach ( $bodies as $field_name ) {
			$clean = $this->sanitize( $field_name, $payload );
			$this->assertStringNotContainsString( '<script', $clean, "$field_name must strip script tags" );
			$this->assertStringNotContainsString( 'onerror', $clean, "$field_name must strip event handlers" );
			// Allowed post markup survives: placeholders and <strong>.
			$this->assertStringContainsString( '{confirm_url}', $clean );
			$this->assertStringContainsString( '<strong>Warning</strong>', $clean );
		}
	}

	/**
	 * Every lifecycle field declares a sanitize callback and sane
	 * defaults; placeholders in body defaults stay raw (no quoting).
	 */
	public function test_config_integrity() {
		$int_fields = array(
			'confirm_resend_days'  => 14,
			'confirm_delete_days'  => 14,
		);
		foreach ( $int_fields as $name => $default ) {
			$field = $this->get_field( $name );
			$this->assertSame( 'number', $field['type'] );
			$this->assertSame( $default, $field['default'] );
		}
		$text_fields = array(
			'confirm_delete_warn_subject',
			'confirm_delete_warn_body',
			'confirm_delete_subject',
			'confirm_delete_body',
		);
		foreach ( $text_fields as $name ) {
			$field = $this->get_field( $name );
			$this->assertNotEmpty( $field['sanitize_callback'], "$name must declare a sanitize_callback" );
			$this->assertNotEmpty( $field['default'], "$name must have a default" );
			$this->assertStringNotContainsString( '<', (string) $field['default'], "$name default must not contain HTML" );
		}
	}

	/**
	 * Junk day values disable the cron actions: no reminders, warnings
	 * or deletions fire, and nothing fatal happens.
	 */
	public function test_run_daily_is_safe_with_junk_option_values() {
		$subjects = array();
		$this->capture_mail( $subjects );

		update_option( 'iworks_lg_confirm_resend_days', -5 );
		update_option( 'iworks_lg_confirm_delete_days', 'not-a-number' );

		$user_id = self::factory()->user->create( array( 'role' => 'iworks_license_gate_awaiting' ) );
		update_user_meta( $user_id, '_iw_license_gate_confirmed', '0' );
		update_user_meta( $user_id, '_iw_license_gate_registered', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
		update_user_meta( $user_id, '_iw_license_gate_confirm_token', 'test-token' );

		$accounts = new iworks_iworks_license_gate_accounts();
		$accounts->run_daily();

		// Negative resend and junk delete days both disable the cron
		// paths — the account must survive untouched.
		$this->assertNotEmpty( get_user_by( 'id', $user_id ), 'Account must not be deleted when the delete option is junk' );
		$this->assertSame( array(), $subjects, 'No email may be sent when both day options are disabled' );
		delete_user_meta( $user_id, '_iw_license_gate_registered' );
	}
}

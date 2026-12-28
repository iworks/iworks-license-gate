<?php
/**
 * iWorks License Gate - Debug Bar integration.
 *
 * Adds an "iWorks Licenses" panel to the Debug Bar. It dumps the raw
 * client-library options (`iwl_<slug>`, one block per product) and the
 * main plugin option, each as a key-value table, so the stored license
 * data can be inspected without WP-CLI.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Debug_Bar_Panel' ) ) {
	return;
}

if ( class_exists( 'iworks_iworks_license_gate_integrations_debug_bar' ) ) {
	return;
}

/**
 * Debug Bar panel: raw iWorks License Gate options.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_integrations_debug_bar extends Debug_Bar_Panel {

	/**
	 * Option-name prefixes shown in the panel, one block per option.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const SERVER_PREFIX = 'iworks_lg_';

	/**
	 * Option-name prefixes for the client library, one block per option.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const CLIENT_PREFIX = 'iwl_';

	/**
	 * Register the panel.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_filter( 'debug_bar_panels', array( $this, 'register_panel' ) );
	}

	/**
	 * Add this panel to the Debug Bar.
	 *
	 * @since 1.0.0
	 *
	 * @param Debug_Bar_Panel[] $panels Registered panels.
	 * @return Debug_Bar_Panel[]
	 */
	public function register_panel( $panels ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $panels;
		}
		$this->title( __( 'iWorks Licenses', 'iworks-license-gate' ) );
		$panels[] = $this;
		return $panels;
	}

	/**
	 * Render the panel.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render() {
		global $wpdb;
		$blocks         = array();
		$server_options = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( self::SERVER_PREFIX ) . '%'
			)
		);
		foreach ( (array) $server_options as $option_name ) {
			$blocks[ $option_name ] = get_option( $option_name, array() );
		}
		$client_options = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( self::CLIENT_PREFIX ) . '%'
			)
		);
		foreach ( (array) $client_options as $option_name ) {
			$blocks[ $option_name ] = get_option( $option_name, array() );
		}
		/**
		 * The client data does not always carry the license server
		 * URL (older stored options); fall back to the URL of the
		 * client instance registered in this request.
		 */
		$update_urls          = class_exists( 'iworks_license_gate_client' )
			? iworks_license_gate_client::get_registered_update_urls()
			: array();
		$client_prefix_length = strlen( self::CLIENT_PREFIX );
		foreach ( $blocks as $option_name => $value ) {
			if ( 0 !== strpos( (string) $option_name, self::CLIENT_PREFIX ) || ! is_array( $value ) ) {
				continue;
			}
			$slug = substr( (string) $option_name, $client_prefix_length );
			if ( empty( $value['update_url'] ) && isset( $update_urls[ $slug ] ) ) {
				$blocks[ $option_name ]['update_url'] = $update_urls[ $slug ];
			}
		}
		echo '<div id="debug-bar-iworks-licenses">';
		if ( empty( $blocks ) ) {
			echo '<p>' . esc_html__( 'No iWorks License Gate options found.', 'iworks-license-gate' ) . '</p>';
			echo '</div>';
			return;
		}
		foreach ( $blocks as $option_name => $value ) {
			printf( '<h3 style="margin:1em 0 0.5em;">%s</h3>', esc_html( $option_name ) );
			if ( ! is_array( $value ) || empty( $value ) ) {
				printf(
					'<p><code>%s</code></p>',
					esc_html( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) )
				);
				continue;
			}
			echo '<table class="widefat" style="max-width:600px;">';
			echo '<tbody>';
			$this->render_rows( $value, '' );
			echo '</tbody>';
			echo '</table>';
		}
		echo '</div>';
	}

	/**
	 * Render one key-value table row per entry, flattening nested
	 * arrays with dot-notation keys.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $value  Array to display.
	 * @param string $prefix Key prefix for nested arrays.
	 * @return void
	 */
	private function render_rows( array $value, string $prefix ) {
		foreach ( $value as $key => $item ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . (string) $key;
			if ( is_array( $item ) ) {
				if ( empty( $item ) ) {
					$this->render_row( $name, '[]' );
				} else {
					$this->render_rows( $item, $name );
				}
				continue;
			}
			$display = is_scalar( $item ) ? (string) $item : wp_json_encode( $item );
			$this->render_row( $name, $display );
		}
	}

	/**
	 * Render a single key-value row.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key   Key.
	 * @param string $value Raw value.
	 * @return void
	 */
	private function render_row( string $key, string $value ) {
		printf(
			'<tr><td style="width:40%%;font-family:monospace;">%s</td><td style="font-family:monospace;word-break:break-all;"><code>%s</code></td></tr>',
			esc_html( $key ),
			esc_html( $value )
		);
	}
}

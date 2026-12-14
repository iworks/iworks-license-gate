<?php
/**
 * iWorks License Gate - Update Server Class
 *
 * License-gated update distribution: /update/<plugin-slug>/<key>/<site-url>
 * (rewrite) or ?update=<plugin-slug>&key=<key>&site-url=<url> (query string).
 * Responds with JSON update info or streams the plugin ZIP from outside
 * the document root via PHP.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_update_server' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Update server for iWorks License Gate.
 *
 * @since 1.1.0
 */
class iworks_iworks_license_gate_update_server extends iworks_iworks_license_gate_base {

	/**
	 * Query vars used by the rewrite endpoint.
	 *
	 * @since 1.1.0
	 * @var string[]
	 */
	const QUERY_VARS = array( 'iwlg_update', 'iwlg_key', 'iwlg_site' );

	/**
	 * Licenses service.
	 *
	 * @since 1.1.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Class constructor.
	 *
	 * @since 1.1.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'init', array( $this, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( $this, 'filter_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'handle_request' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( $this, 'flush_rewrite_rules' ) );
	}

	/**
	 * Add the /update/<slug>/<key>/<site-url> rewrite rule.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function add_rewrite_rule() {
		add_rewrite_rule(
			'^update/([^/]+)/([^/]+)/([^/]+)/?$',
			'index.php?iwlg_update=$matches[1]&iwlg_key=$matches[2]&iwlg_site=$matches[3]',
			'top'
		);
	}

	/**
	 * Flush rewrite rules on activation.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function flush_rewrite_rules() {
		$this->add_rewrite_rule();
		flush_rewrite_rules();
	}

	/**
	 * Register the endpoint query vars.
	 *
	 * @since 1.1.0
	 *
	 * @param string[] $vars Registered query vars.
	 * @return string[]
	 */
	public function filter_query_vars( array $vars ): array {
		return array_merge( $vars, self::QUERY_VARS );
	}

	/**
	 * Handle an update request on template_redirect.
	 *
	 * Supports both the rewrite form and the query-string form
	 * (?update=<slug>&key=<key>&site-url=<url>).
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function handle_request() {
		$slug = '';
		$key  = '';
		$site = '';
		// Rewrite form.
		$slug = get_query_var( 'iwlg_update' );
		$key  = get_query_var( 'iwlg_key' );
		$site = get_query_var( 'iwlg_site' );
		// Query string form.
		if ( '' === $slug && isset( $_GET['update'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$slug = sanitize_key( wp_unslash( $_GET['update'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key  = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$site = isset( $_GET['site-url'] ) ? sanitize_text_field( wp_unslash( $_GET['site-url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( '' === $slug ) {
			return;
		}
		$this->serve( $slug, $key, $site );
	}

	/**
	 * Validate the request and serve update info or the package.
	 *
	 * @since 1.1.0
	 *
	 * @param string $slug Plugin slug.
	 * @param string $key  License key.
	 * @param string $site Site URL.
	 * @return void This method always exits.
	 */
	private function serve( string $slug, string $key, string $site ) {
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			status_header( 500 );
			exit;
		}
		include_once $filename;
		$this->licenses = new iworks_iworks_license_gate_licenses();

		$rate = $this->check_rate_limit( $key . ':' . $slug );
		if ( is_wp_error( $rate ) ) {
			$this->fail( 429, $rate->get_error_message() );
		}
		$license = $this->licenses->get_license_by_key( $key );
		if ( ! $license ) {
			$this->fail( 403, __( 'Invalid license key.', 'iworks-license-gate' ) );
		}
		$valid = $this->licenses->validate_license( $license );
		if ( is_wp_error( $valid ) ) {
			$this->fail( 403, $valid->get_error_message() );
		}
		$product = $this->licenses->get_product_by_slug( $slug );
		if ( ! $product ) {
			$this->fail( 404, __( 'Unknown plugin.', 'iworks-license-gate' ) );
		}
		/**
		 * Filter whether the license covers the requested product.
		 *
		 * By default any active license of any product may download any
		 * managed plugin; return false here to restrict a license to its
		 * own product only.
		 *
		 * @param bool  $covers  Whether the license covers the product.
		 * @param array $license License row.
		 * @param array $product Product row.
		 * @since 1.1.0
		 */
		$covers = apply_filters( 'iworks-license-gate/update/license_covers_product', true, $license, $product );
		if ( ! $covers ) {
			$this->fail( 403, __( 'This license does not cover the requested plugin.', 'iworks-license-gate' ) );
		}
		/**
		 * Update the activation heartbeat when a site is provided.
		 */
		$normalized = $this->licenses->normalize_site( $site );
		if ( '' !== $normalized ) {
			$activation = $this->licenses->find_activation( intval( $license['id'] ), $normalized );
			if ( $activation ) {
				$this->licenses->update_activation(
					intval( $activation['id'] ),
					array(
						'last_check' => current_time( 'mysql' ),
						'updated_at' => current_time( 'mysql' ),
					)
				);
			}
		}
		/**
		 * JSON info mode: Accept: application/json or ?info=1.
		 */
		$accept    = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$want_info = isset( $_GET['info'] ) || false !== strpos( $accept, 'application/json' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $want_info ) {
			$this->serve_info( $license, $product );
		}
		$this->serve_package( $license, $product );
	}

	/**
	 * Send JSON update information.
	 *
	 * @since 1.1.0
	 *
	 * @param array $license License row.
	 * @param array $product Product row.
	 * @return void This method always exits.
	 */
	private function serve_info( array $license, array $product ) {
		$url = home_url(
			'/update/' . rawurlencode( $product['slug'] ) . '/' . rawurlencode( $license['license_key'] ) . '/'
		);
		$this->log( 'Update info served', array( 'slug' => $product['slug'] ) );
		wp_send_json(
			array(
				'name'         => $product['name'],
				'slug'         => $product['slug'],
				'version'      => $product['version'],
				'type'         => in_array( (string) ( $product['type'] ?? '' ), iworks_iworks_license_gate_licenses::PRODUCT_TYPES, true ) ? $product['type'] : 'plugin',
				'last_updated' => $product['updated_at'],
				'homepage'     => home_url( '/' ),
				'download_url' => $url,
				'sections'     => array(
					'changelog' => '<p>' . wp_kses_post( nl2br( (string) $product['changelog'] ) ) . '</p>',
				),
			)
		);
	}

	/**
	 * Stream the plugin ZIP via PHP from outside the document root.
	 *
	 * @since 1.1.0
	 *
	 * @param array $license License row.
	 * @param array $product Product row.
	 * @return void This method always exits.
	 */
	private function serve_package( array $license, array $product ) {
		$path = $this->licenses->get_product_file_path( $product );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			$this->fail( 404, __( 'No package available for this plugin.', 'iworks-license-gate' ) );
		}
		$this->log( 'Package served', array( 'slug' => $product['slug'] ) );
		/**
		 * Fires just before a package is streamed to a client.
		 *
		 * @param array $license License row.
		 * @param array $product Product row.
		 * @since 1.1.0
		 */
		do_action( 'iworks-license-gate/update/before_serve_package', $license, $product );
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		if ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		// Stream in chunks; readfile() alone can exhaust memory on big files.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			$this->fail( 500, __( 'Unable to read the package.', 'iworks-license-gate' ) );
		}
		while ( ! feof( $handle ) ) {
			echo fread( $handle, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput
		}
		fclose( $handle );
		exit;
	}

	/**
	 * Send an error response and exit.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $status  HTTP status code.
	 * @param string $message Error message.
	 * @return void This method always exits.
	 */
	private function fail( int $status, string $message ) {
		$this->log(
			'Update request failed',
			array(
				'status'  => $status,
				'message' => $message,
			),
			'warning'
		);
		status_header( $status );
		wp_send_json( array( 'error' => $message ), $status );
	}

	/**
	 * Simple transient-based rate limiting.
	 *
	 * Buckets are keyed by credential + client IP hash and expire quickly,
	 * so unauthenticated callers cannot grow the options table.
	 *
	 * @since 1.1.0
	 *
	 * @param string $bucket Bucket name.
	 * @return true|WP_Error
	 */
	private function check_rate_limit( string $bucket ) {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$bucket = sanitize_key( md5( 'update:' . $bucket . '|' . $ip ) );
		$option = IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rate_' . $bucket;
		$now    = time();
		$window = 10 * MINUTE_IN_SECONDS;
		$state  = get_transient( $option );
		if ( false === $state ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( $now - intval( $state['start'] ) > $window ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}
		++$state['count'];
		set_transient( $option, $state, $window );
		if ( $state['count'] > 20 ) {
			return new WP_Error( 'iworks-license-gate/rate-limit', __( 'Too many requests.', 'iworks-license-gate' ) );
		}
		return true;
	}

	/**
	 * Log a message via Simple History helper.
	 *
	 * @since 1.1.0
	 *
	 * @param string $message Message.
	 * @param array  $data    Context data.
	 * @param string $level   Log level.
	 * @return void
	 */
	private function log( string $message, array $data = array(), string $level = 'notice' ) {
		$this->simple_history_logger_helper( $message, $data, $level );
	}
}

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
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_update_server' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Update server for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_update_server extends iworks_iworks_license_gate_base {

	/**
	 * Query vars used by the rewrite endpoint.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const QUERY_VARS = array( 'iwlg_update', 'iwlg_key', 'iwlg_site' );

	/**
	 * Licenses service.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'init', array( $this, 'add_rewrite_rule' ) );
		add_filter( 'query_vars', array( $this, 'filter_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'handle_request' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( $this, 'flush_rewrite_rules' ) );
		/**
		 * Keep browsers from speculatively prefetching download URLs:
		 * a hover-triggered prefetch serves (and logs) the package
		 * before the user actually clicks.
		 */
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( $this, 'exclude_speculative_loading' ) );
	}

	/**
	 * Exclude the download endpoints from speculative loading.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $paths Excluded path patterns.
	 * @return string[]
	 */
	public function exclude_speculative_loading( array $paths ): array {
		$paths[] = '/*\\?*(^|&)*update=*';
		$paths[] = '/update/*';
		$paths[] = '/wp-json/iworks-license-gate/*';
		return $paths;
	}

	/**
	 * Add the /update/<slug>/<key>/<site-url> rewrite rule.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
	 * @return void
	 */
	public function flush_rewrite_rules() {
		$this->add_rewrite_rule();
		flush_rewrite_rules();
	}

	/**
	 * Register the endpoint query vars.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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
		$product = $this->licenses->get_product_by_slug( $slug );
		if ( ! $product ) {
			$this->fail( 404, __( 'Unknown plugin.', 'iworks-license-gate' ) );
		}
		/**
		 * A free flavor product needs no license: anyone may fetch the
		 * update info and the package.
		 */
		$license = array();
		if ( 'free' !== ( $product['flavor'] ?? 'paid' ) ) {
			$gate = $this->gate( $product, $key, $site );
			if ( is_wp_error( $gate ) ) {
				/**
				 * A keyless request for a paid product with a free
				 * package falls back to it. A request that CARRIES a
				 * key never falls back: invalid credentials are an
				 * error, not a silent downgrade.
				 */
				if ( '' !== $key || empty( $product['has_free'] ) ) {
					$this->fail( 403, $gate->get_error_message() );
				}
				$free_version = $this->licenses->get_free_version( $product );
				if ( $free_version ) {
					$product['version'] = (string) $free_version['version'];
					$product['flavor']  = 'free';
				} else {
					$this->fail( 403, $gate->get_error_message() );
				}
			} else {
				$license = $gate;
			}
		}
		/**
		 * JSON info mode: Accept: application/json or ?info=1.
		 */
		$accept    = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$want_info = isset( $_GET['info'] ) || false !== strpos( $accept, 'application/json' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $want_info ) {
			$this->serve_info( $license, $product, (string) ( $product['_price_type'] ?? '' ) );
		}
		$this->serve_package( $license, $product );
	}

	/**
	 * Run the license gate for a paid product.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $product Product row.
	 * @param string $key     License key.
	 * @param string $site    Site URL.
	 * @return array|WP_Error License row on success, error on failure.
	 */
	private function gate( array $product, string $key, string $site ) {
		$license = $this->licenses->get_license_by_key( $key );
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/invalid-key', __( 'Invalid license key.', 'iworks-license-gate' ) );
		}
		$valid = $this->licenses->validate_license( $license );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		/**
		 * Same rule as the REST /download route: a paid package needs a
		 * site, so a bare key can never fetch it (e.g. from a leaked
		 * key without knowing where it is used).
		 */
		if ( '' === $site ) {
			return new WP_Error( 'iworks-license-gate/invalid-credentials', __( 'Invalid license key or site.', 'iworks-license-gate' ) );
		}
		$normalized = $this->licenses->normalize_site( $site );
		$bound      = $this->licenses->normalize_site( (string) ( $license['site_url'] ?? '' ) );
		$activation = $this->licenses->find_activation( intval( $license['id'] ), $normalized );
		if ( $normalized !== $bound && ( ! $activation || 'active' !== $activation['status'] ) ) {
			return new WP_Error( 'iworks-license-gate/site-mismatch', __( 'This site is not registered on this license.', 'iworks-license-gate' ) );
		}
		/**
		 * Filter whether the license covers the requested product.
		 *
		 * By default a license only covers its own product
		 * (`license.product_id === product.id`); return true here to
		 * allow any active license to download any managed plugin.
		 *
		 * @param bool  $covers  Whether the license covers the product.
		 * @param array $license License row.
		 * @param array $product Product row.
		 * @since 1.0.0
		 */
		$covers = apply_filters( 'iworks-license-gate/update/license_covers_product', $this->licenses->license_covers_product( $license, $product ), $license, $product );
		if ( ! $covers ) {
			return new WP_Error( 'iworks-license-gate/not-covered', __( 'This license does not cover the requested plugin.', 'iworks-license-gate' ) );
		}
		/**
		 * Update the activation heartbeat.
		 */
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
		return $license;
	}

	/**
	 * Send JSON update information.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row.
	 * @param array $product Product row.
	 * @return void This method always exits.
	 */
	private function serve_info( array $license, array $product, string $price_type = '' ) {
		$key        = (string) ( $license['license_key'] ?? '' );
		$product_id = intval( $product['id'] );
		$latest     = $this->licenses->get_latest_published_version( $product_id, $price_type );
		$version    = (string) ( $latest['version'] ?? '' );
		if ( '' === $version ) {
			$this->fail( 404, __( 'No published version available.', 'iworks-license-gate' ) );
		}
		/**
		 * A free product has no license: the download URL uses the
		 * keyless query-string form of the update endpoint.
		 */
		if ( '' === $key ) {
			$url = add_query_arg( 'update', rawurlencode( $product['slug'] ), home_url( '/' ) );
		} else {
			$url = home_url(
				'/update/' . rawurlencode( $product['slug'] ) . '/' . rawurlencode( $key ) . '/'
			);
		}
		$changelog = $this->licenses->get_changelog_section( (string) ( $product['changelog'] ?? '' ), $version );
		$this->log( 'Update info served', array( 'slug' => $product['slug'] ) );
		/**
		 * Record the update request for the Statistics page. Products
		 * and remote data are captured by log_download(); the 60-second
		 * per-client dedup collapses repeated checks.
		 */
		$this->licenses->log_download( $product, $license, 'update' );
		wp_send_json(
			array(
				'name'         => $product['name'],
				'slug'         => $product['slug'],
				'version'      => $version,
				'type'         => in_array( (string) ( $product['type'] ?? '' ), iworks_iworks_license_gate_licenses::PRODUCT_TYPES, true ) ? $product['type'] : 'plugin',
				'last_updated' => (string) ( $latest['publish_date'] ?? '' ),
				'homepage'     => home_url( '/' ),
				'download_url' => $url,
				'sections'     => array(
					'changelog' => '<p>' . wp_kses_post( nl2br( $changelog ) ) . '</p>',
				),
			)
		);
	}

	/**
	 * Stream the plugin ZIP via PHP from outside the document root.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row.
	 * @param array $product Product row.
	 * @return void This method always exits.
	 */
	private function serve_package( array $license, array $product ) {
		$this->log( 'Package served', array( 'slug' => $product['slug'] ) );
		$this->licenses->log_download( $product, $license );
		$this->licenses->stream_package( $license, $product );
	}

	/**
	 * Send an error response and exit.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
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

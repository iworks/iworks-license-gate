<?php
/**
 * iWorks License Gate - REST API Class
 *
 * Site-facing REST endpoints for license activation, checks and
 * deactivation.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_api' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * REST API for iWorks License Gate.
 *
 * @since 1.1.0
 */
class iworks_iworks_license_gate_api extends iworks_iworks_license_gate_base {

	/**
	 * REST namespace.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const NAMESPACE_NAME = 'iworks-license-gate/v1';

	/**
	 * Licenses service.
	 *
	 * @since 1.1.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Simple rate limiting: number of requests per key per hour window.
	 *
	 * @since 1.1.0
	 * @var int
	 */
	const RATE_LIMIT = 60;

	/**
	 * Class constructor.
	 *
	 * @since 1.1.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function register_routes() {
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			return;
		}
		include_once $filename;
		$this->licenses = new iworks_iworks_license_gate_licenses();

		register_rest_route(
			self::NAMESPACE_NAME,
			'/activate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_activate' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( $this->licenses, 'normalize_key' ),
					),
					'site_url' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_NAME,
			'/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_check' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_NAME,
			'/deactivate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_deactivate' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Route: POST /activate.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_activate( WP_REST_Request $request ) {
		$rate = $this->check_rate_limit( 'activate:' . $request->get_param( 'key' ) );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$result = $this->licenses->activate_site(
			(string) $request->get_param( 'key' ),
			(string) $request->get_param( 'site_url' )
		);
		return $this->respond( $result );
	}

	/**
	 * Route: POST /check.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_check( WP_REST_Request $request ) {
		$rate = $this->check_rate_limit( 'check:' . $request->get_param( 'token' ) );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$result = $this->licenses->check_token( (string) $request->get_param( 'token' ) );
		return $this->respond( $result );
	}

	/**
	 * Route: POST /deactivate.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_deactivate( WP_REST_Request $request ) {
		$result = $this->licenses->deactivate_site( (string) $request->get_param( 'token' ) );
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		return rest_ensure_response( array( 'deactivated' => true ) );
	}

	/**
	 * Wrap a service result into a REST response.
	 *
	 * @since 1.1.0
	 *
	 * @param array|WP_Error $result Result.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			$status = 403;
			$code   = $result->get_error_code();
			if ( false !== strpos( $code, 'unknown' ) ) {
				$status = 404;
			}
			if ( false !== strpos( $code, 'db-insert' ) ) {
				$status = 500;
			}
			$result->add_data( array( 'status' => $status ), $code );
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Simple transient-based rate limiting.
	 *
	 * Buckets are keyed by action + identifier + client IP hash and expire
	 * quickly, so unauthenticated callers cannot grow the options table.
	 *
	 * @since 1.1.0
	 *
	 * @param string $bucket Bucket name (action + identifier).
	 * @return true|WP_Error
	 */
	private function check_rate_limit( string $bucket ) {
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$bucket   = sanitize_key( md5( $bucket . '|' . $ip ) );
		$option   = IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rate_' . $bucket;
		$window   = 10 * MINUTE_IN_SECONDS;
		$now      = time();
		$existing = get_transient( $option );
		if ( false === $existing ) {
			$existing = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( $now - intval( $existing['start'] ) > $window ) {
			$existing = array(
				'start' => $now,
				'count' => 0,
			);
		}
		++$existing['count'];
		set_transient( $option, $existing, $window );
		if ( $existing['count'] > self::RATE_LIMIT / 6 ) {
			return new WP_Error( 'iworks-license-gate/rate-limit', __( 'Too many requests.', 'iworks-license-gate' ), array( 'status' => 429 ) );
		}
		return true;
	}
}

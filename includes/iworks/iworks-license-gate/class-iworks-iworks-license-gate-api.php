<?php
/**
 * The iWorks License Gate - REST API Class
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
		register_rest_route(
			self::NAMESPACE_NAME,
			'/version',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_version' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'slug' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_NAME,
			'/plugin',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_plugin' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'slug' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_NAME,
			'/license',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'route_license' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'      => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => array( $this->licenses, 'normalize_key' ),
					),
					'site_url' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Route: GET /plugin.
	 *
	 * Public JSON with the full public data of a plugin: name, slug,
	 * type, latest published version, last update, homepage, changelog
	 * URL and changelog. Unknown slugs answer a generic 404; draft
	 * versions are never exposed.
	 *
	 * @since 1.3.1
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_plugin( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'slug' );
		$rate = $this->check_rate_limit( 'plugin:' . $slug );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$product = $this->licenses->get_product_by_slug( $slug );
		if ( ! $product ) {
			return new WP_Error(
				'iworks-license-gate/unknown-product',
				__( 'Unknown product.', 'iworks-license-gate' ),
				array( 'status' => 404 )
			);
		}
		$product_id = intval( $product['id'] );
		$type       = in_array( (string) ( $product['type'] ?? '' ), iworks_iworks_license_gate_licenses::PRODUCT_TYPES, true ) ? (string) $product['type'] : 'plugin';
		$data       = array(
			'slug' => (string) $product['slug'],
			'name' => (string) $product['name'],
			'type' => $type,
		);
		$latest     = $this->licenses->get_latest_published_version( $product_id );
		if ( $latest ) {
			$data['version']     = (string) $latest['version'];
			$data['last_update'] = (string) $latest['publish_date'];
		}
		$post_id = intval( $product['post_id'] ?? 0 );
		if ( $post_id > 0 && get_post( $post_id ) ) {
			$data['homepage'] = (string) get_permalink( $post_id );
		}
		$changelog_url = trim( (string) ( $product['changelog_url'] ?? '' ) );
		if ( '' !== $changelog_url ) {
			$data['changelog_url'] = esc_url_raw( $changelog_url );
		}
		$changelog = '';
		if ( $latest ) {
			$changelog = $this->licenses->get_changelog_section( (string) $product['changelog'], (string) $latest['version'] );
		}
		if ( '' !== $changelog ) {
			$data['changelog'] = $changelog;
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Route: POST /license.
	 *
	 * Check a license by key. Answers valid/expired flags and, when the
	 * request includes the site URL activated on that license, also the
	 * expiry date and product data. Unknown keys answer a generic 404.
	 *
	 * @since 1.3.1
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_license( WP_REST_Request $request ) {
		$key  = (string) $request->get_param( 'key' );
		$rate = $this->check_rate_limit( 'license:' . $key );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$license = $this->licenses->get_license_by_key( $key );
		if ( ! $license ) {
			return new WP_Error(
				'iworks-license-gate/unknown-license',
				__( 'Unknown license key.', 'iworks-license-gate' ),
				array( 'status' => 404 )
			);
		}
		$valid   = true;
		$expired = false;
		$check   = $this->licenses->validate_license( $license );
		if ( is_wp_error( $check ) ) {
			if ( 'iworks-license-gate/expired-license' === $check->get_error_code() ) {
				// An expired key still exists: valid stays "yes".
				$expired = true;
			} else {
				$valid = false;
			}
		}
		$data = array(
			'valid'   => $valid ? 'yes' : 'no',
			'expired' => $expired ? 'yes' : 'no',
		);
		/**
		 * Expiry date and product data are revealed only to the site
		 * activated on this license (site match ignores the www prefix
		 * via normalize_site()).
		 */
		$site_url = (string) $request->get_param( 'site_url' );
		if ( '' !== $site_url ) {
			$site       = $this->licenses->normalize_site( $site_url );
			$activation = $this->licenses->find_activation( intval( $license['id'] ), $site );
			if ( $activation && 'active' === $activation['status'] ) {
				$data['expiry_date'] = (string) $license['expiry_date'];
				$product             = $this->licenses->get_product( intval( $license['product_id'] ) );
				if ( $product ) {
					$data['product'] = array(
						'slug' => (string) $product['slug'],
						'name' => (string) $product['name'],
						'type' => (string) $product['type'],
					);
				}
			}
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Route: GET /version.
	 *
	 * Public check of the latest published version of a product,
	 * including its changelog. Unknown slugs answer a generic 404;
	 * draft versions are never exposed.
	 *
	 * @since 1.3.1
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_version( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'slug' );
		$rate = $this->check_rate_limit( 'version:' . $slug );
		if ( is_wp_error( $rate ) ) {
			return $rate;
		}
		$product = $this->licenses->get_product_by_slug( $slug );
		if ( ! $product ) {
			return new WP_Error(
				'iworks-license-gate/unknown-product',
				__( 'Unknown product.', 'iworks-license-gate' ),
				array( 'status' => 404 )
			);
		}
		$latest = $this->licenses->get_latest_published_version( intval( $product['id'] ) );
		$data   = array(
			'slug' => (string) $product['slug'],
			'name' => (string) $product['name'],
		);
		if ( $latest ) {
			$data['version']     = (string) $latest['version'];
			$data['last_update'] = (string) $latest['publish_date'];
		}
		$changelog = '';
		if ( $latest ) {
			$changelog = $this->licenses->get_changelog_section( (string) $product['changelog'], (string) $latest['version'] );
		}
		if ( '' !== $changelog ) {
			$data['changelog'] = $changelog;
		}
		return rest_ensure_response( $data );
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

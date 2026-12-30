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
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_api' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * REST API for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_api extends iworks_iworks_license_gate_base {

	/**
	 * REST namespace.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const NAMESPACE_NAME = 'iworks-license-gate/v1';

	/**
	 * Licenses service.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Simple rate limiting: number of requests per key per hour window.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const RATE_LIMIT = 60;

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST routes.
	 *
	 * @since 1.0.0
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
					'key'  => array(
						// Optional: a valid key lifts the free-version cap.
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => array( $this->licenses, 'normalize_key' ),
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
		register_rest_route(
			self::NAMESPACE_NAME,
			'/download',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'route_download' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'  => array(
						// Not required: a free flavor product needs no key.
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => array( $this->licenses, 'normalize_key' ),
					),
					'site' => array(
						// Not required: a free flavor product needs no site.
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'slug' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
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
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_plugin( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'slug' );
		$this->debug_log( sprintf( 'plugin request: ip=%s slug=%s', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '', $slug ) );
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
		$flavor     = (string) ( $product['flavor'] ?? 'paid' );
		$has_free   = ! empty( $product['has_free'] );
		$data       = array(
			'slug'     => (string) $product['slug'],
			'name'     => (string) $product['name'],
			'type'     => $type,
			'flavor'   => $flavor,
			'has_free' => $has_free,
		);
		/**
		 * A keyless visitor can only obtain a free package: a free
		 * flavor product reports its latest published version; a paid
		 * product with a free package reports the free one (the paid
		 * versions stay behind the license gate); a plain paid product
		 * reports its latest published version. Without a version,
		 * nothing is exposed and there is no download URL.
		 */
		if ( 'free' !== $flavor && $has_free ) {
			$latest = $this->licenses->get_free_version( $product );
		} else {
			$latest = $this->licenses->get_latest_published_version( $product_id );
		}
		if ( $latest ) {
			$data['version']     = (string) $latest['version'];
			$data['last_update'] = (string) $latest['publish_date'];
		}
		if ( 'free' === $flavor || ( 'paid' === $flavor && $has_free ) ) {
			$data['download_url'] = add_query_arg( 'update', rawurlencode( (string) $product['slug'] ), home_url( '/' ) );
		}
		$post_id = intval( $product['post_id'] ?? 0 );
		if ( $post_id > 0 && get_post( $post_id ) ) {
			$data['homepage'] = (string) get_permalink( $post_id );
		} else {
			$data['homepage'] = home_url( '/' );
		}
		/**
		 * Fill package-discovered fields (description, author,
		 * requires, requires_php) from the package ZIP when they are
		 * not stored yet; the parse runs once and its result is saved.
		 */
		if ( empty( $product['description'] ) || empty( $product['author'] ) ) {
			$this->licenses->discover_package_data( $product_id );
			$product = $this->licenses->get_product( $product_id ) ?? $product;
		}
		if ( '' !== (string) ( $product['description'] ?? '' ) ) {
			$data['description'] = (string) $product['description'];
		}
		if ( '' !== (string) ( $product['author'] ?? '' ) ) {
			$data['author'] = (string) $product['author'];
		}
		if ( '' !== (string) ( $product['requires'] ?? '' ) ) {
			$data['requires'] = (string) $product['requires'];
		}
		if ( '' !== (string) ( $product['requires_php'] ?? '' ) ) {
			$data['requires_php'] = (string) $product['requires_php'];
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
		$this->debug_log( 'plugin answer: ' . wp_json_encode( $data ) );
		return rest_ensure_response( $data );
	}

	/**
	 * Route: POST /license.
	 *
	 * Check a license by key. Answers valid/expired flags and, when the
	 * request includes the site URL activated on that license, also the
	 * expiry date and product data. Unknown keys answer a generic 404.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_license( WP_REST_Request $request ) {
		$key  = (string) $request->get_param( 'key' );
		$site = (string) $request->get_param( 'site_url' );
		$this->debug_log(
			sprintf(
				'request: ip=%s key=%s site_url=%s',
				isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
				$key,
				$site
			)
		);
		$rate = $this->check_rate_limit( 'license:' . $key );
		if ( is_wp_error( $rate ) ) {
			$this->debug_log( 'answer: rate-limited (' . $rate->get_error_code() . ')' );
			return $rate;
		}
		$license = $this->licenses->get_license_by_key( $key );
		if ( ! $license ) {
			$this->debug_log( 'answer: 404 unknown-license' );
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
		 * Site match check: the caller's site must equal the license
		 * binding (normalize_site(), so scheme and the www prefix are
		 * ignored) or have an active activation. A valid key from a
		 * wrong site gets the mismatch flag and never sees the bound
		 * domain.
		 */
		$site_match = false;
		if ( '' !== $site ) {
			$normalized = $this->licenses->normalize_site( $site );
			$bound      = $this->licenses->normalize_site( (string) ( $license['site_url'] ?? '' ) );
			$activation = $this->licenses->find_activation( intval( $license['id'] ), $normalized );
			$site_match = ( $normalized === $bound ) || ( $activation && 'active' === $activation['status'] );
		}
		/**
		 * A correct check (the caller proved possession of the key)
		 * returns the full license data. Internal fields (payment
		 * references, subscription ids, reminders, user id) are never
		 * exposed.
		 */
		if ( $valid && '' !== $site ) {
			$this->licenses->attach_check_site( $license, $site );
			$license = $this->licenses->get_license_by_key( $key );
		}
		if ( $valid ) {
			$product_data = null;
			$product      = $this->licenses->get_product( intval( $license['product_id'] ) );
			if ( $product ) {
				$product_data = array(
					'slug' => (string) $product['slug'],
					'name' => (string) $product['name'],
					'type' => (string) $product['type'],
				);
			}
			$data['license'] = array(
				'license_key'   => (string) $license['license_key'],
				'status'        => (string) $license['status'],
				'expiry_date'   => (string) $license['expiry_date'],
				'site_url'      => $site_match ? (string) $license['site_url'] : '',
				'registered_at' => (string) ( $license['registered_at'] ?? '' ),
				'created_at'    => (string) $license['created_at'],
				'product'       => $product_data,
			);
		}
		if ( $valid && '' !== $site && ! $site_match ) {
			$data['site_mismatch'] = 'yes';
		}
		/**
		 * Expiry date and product data are revealed only to the site
		 * activated on this license (site match ignores the www prefix
		 * via normalize_site()).
		 */
		if ( $site_match ) {
			$data['expiry_date'] = (string) $license['expiry_date'];
			if ( $product_data ) {
				$data['product'] = $product_data;
			}
		}
		$this->debug_log( 'answer: ' . wp_json_encode( $data ) );
		return rest_ensure_response( $data );
	}

	/**
	 * Route: GET /download.
	 *
	 * License-gated package download: requires a valid, active license
	 * key and the site registered on it (exact match after scheme/www
	 * normalization) or an active activation for that site. Streams the
	 * package ZIP; without authorization it never reveals whether the
	 * package exists.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return void This method always exits.
	 */
	public function route_download( WP_REST_Request $request ) {
		$key  = (string) $request->get_param( 'key' );
		$slug = (string) $request->get_param( 'slug' );
		$site = $this->licenses->normalize_site( (string) $request->get_param( 'site' ) );
		$this->debug_log( sprintf( 'download request: ip=%s slug=%s site=%s', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '', $slug, $site ) );
		$rate = $this->check_rate_limit( 'download:' . $key . ':' . $site );
		if ( is_wp_error( $rate ) ) {
			$this->download_fail( 429, $rate->get_error_message() );
		}
		$product = $this->licenses->get_product_by_slug( $slug );
		if ( ! $product ) {
			$this->download_fail( 404, __( 'Unknown product.', 'iworks-license-gate' ) );
		}
		/**
		 * A free flavor product needs no license: anyone may download it.
		 */
		if ( 'free' === ( $product['flavor'] ?? 'paid' ) ) {
			$this->debug_log( 'download answer: free product, streaming package' );
			$this->licenses->log_download( $product );
			$this->licenses->stream_package( array(), $product );
		}
		/**
		 * The paid gate: on any failure a paid product with a published
		 * free version falls back to it; without a free version the
		 * error stands.
		 */
		$gate = $this->download_gate( $product, $key, $site );
		if ( is_wp_error( $gate ) ) {
			/**
			 * A keyless request for a paid product with a free package
			 * falls back to it. A request that CARRIES a key never
			 * falls back: invalid credentials are an error, not a
			 * silent downgrade.
			 */
			if ( '' === $key && ! empty( $product['has_free'] ) ) {
				$free_version = $this->licenses->get_free_version( $product );
				if ( $free_version ) {
					$product['version'] = (string) $free_version['version'];
					$product['flavor']  = 'free';
					$this->debug_log( 'download answer: license check failed, serving free version' );
					$this->licenses->log_download( $product );
					$this->licenses->stream_package( array(), $product );
				}
			}
			$this->download_fail( 403, $gate->get_error_message() );
		}
		$license = $gate;
		$this->debug_log( 'download answer: streaming package' );
		$this->licenses->log_download( $product, $license );
		$this->licenses->stream_package( $license, $product );
	}

	/**
	 * Run the license gate for a paid product download.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $product Product row.
	 * @param string $key     License key.
	 * @param string $site    Normalized site URL.
	 * @return array|WP_Error License row on success, error on failure.
	 */
	private function download_gate( array $product, string $key, string $site ) {
		$license = $this->licenses->get_license_by_key( $key );
		$valid   = $license ? $this->licenses->validate_license( $license ) : new WP_Error( 'x', 'y' );
		if ( ! $license || is_wp_error( $valid ) || '' === $site ) {
			return new WP_Error( 'iworks-license-gate/invalid-credentials', __( 'Invalid license key or site.', 'iworks-license-gate' ) );
		}
		/**
		 * The site must be the one registered on the license or an active
		 * activation of it.
		 */
		$bound      = $this->licenses->normalize_site( (string) ( $license['site_url'] ?? '' ) );
		$activation = $this->licenses->find_activation( intval( $license['id'] ), $site );
		if ( $bound !== $site && ( ! $activation || 'active' !== $activation['status'] ) ) {
			return new WP_Error( 'iworks-license-gate/site-mismatch', __( 'This site is not registered on this license.', 'iworks-license-gate' ) );
		}
		/**
		 * Same rule as the update rewrite: the license must cover the
		 * product (filterable).
		 */
		$covers = apply_filters( 'iworks-license-gate/update/license_covers_product', $this->licenses->license_covers_product( $license, $product ), $license, $product );
		if ( ! $covers ) {
			return new WP_Error( 'iworks-license-gate/not-covered', __( 'This license does not cover the requested plugin.', 'iworks-license-gate' ) );
		}
		return $license;
	}

	/**
	 * Send a download error response and exit.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $status  HTTP status code.
	 * @param string $message Error message.
	 * @return void This method always exits.
	 */
	private function download_fail( int $status, string $message ): void {
		$this->debug_log( 'download answer: ' . $message );
		status_header( $status );
		wp_send_json( array( 'error' => $message ), $status );
	}

	/**
	 * Route: GET /version.
	 *
	 * Public check of the latest published version of a product,
	 * including its changelog. Unknown slugs answer a generic 404;
	 * draft versions are never exposed.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_version( WP_REST_Request $request ) {
		$slug = (string) $request->get_param( 'slug' );
		$this->debug_log( sprintf( 'version request: ip=%s slug=%s', isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '', $slug ) );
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
		/**
		 * A keyless visitor can only obtain a free package: a paid
		 * product with a free version reports the free version here
		 * (the paid versions stay behind the license gate). A valid
		 * license key lifts that: the answer covers all published
		 * versions, so the client sees the newest paid release.
		 */
		$flavor   = (string) ( $product['flavor'] ?? 'paid' );
		$has_free = ! empty( $product['has_free'] );
		$price    = '';
		$license  = array();
		if ( 'paid' === $flavor && $has_free ) {
			$price   = 'free';
			$key     = (string) $request->get_param( 'key' );
			$license = '' !== $key ? $this->licenses->get_license_by_key( $key ) : null;
			if ( $license && ! is_wp_error( $this->licenses->validate_license( $license ) ) ) {
				$price = '';
			}
		}
		$latest = $this->licenses->get_latest_published_version( intval( $product['id'] ), $price );
		$data   = array(
			'slug'     => (string) $product['slug'],
			'name'     => (string) $product['name'],
			'flavor'   => $flavor,
			'has_free' => $has_free,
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
		/**
		 * Record the update request for the Statistics page, same as
		 * the legacy update endpoint. log_download() captures slug and
		 * request data (never the key) and dedups repeated checks
		 * within one minute.
		 */
		$this->licenses->log_download( $product, is_array( $license ) ? $license : array(), 'update' );
		$this->debug_log( 'version answer: ' . wp_json_encode( $data ) );
		return rest_ensure_response( $data );
	}

	/**
	 * Route: POST /activate.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function route_deactivate( WP_REST_Request $request ) {
		$rate = $this->check_rate_limit( 'deactivate:' . $request->get_param( 'token' ) );
		if ( is_wp_error( $rate ) ) {
			return $this->respond( $rate );
		}
		$result = $this->licenses->deactivate_site( (string) $request->get_param( 'token' ) );
		if ( is_wp_error( $result ) ) {
			return $this->respond( $result );
		}
		return rest_ensure_response( array( 'deactivated' => true ) );
	}

	/**
	 * Wrap a service result into a REST response.
	 *
	 * @since 1.0.0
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
			if ( false !== strpos( $code, 'license-in-use' ) ) {
				$status = 409;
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
	 * @since 1.0.0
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

	/**
	 * Debug log for license-check requests.
	 *
	 * Writes request and answer lines to the PHP error log (usually
	 * wp-content/debug.log with WP_DEBUG_LOG) when WP_DEBUG is on, or
	 * anytime via the "iworks/license-gate/debug" filter:
	 *
	 *     add_filter( 'iworks/license-gate/debug', '__return_true' );
	 *
	 * @since 1.0.0
	 * @param string $message Log line.
	 * @return void
	 */
	private function debug_log( string $message ): void {
		if ( ! apply_filters( 'iworks/license-gate/debug', defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return;
		}
		if ( defined( 'WP_DEBUG_LOG' ) && false === WP_DEBUG_LOG ) {
			return;
		}
		error_log( '[iworks-license-gate] ' . $this->mask_secrets( $message ) );
	}

	/**
	 * Mask license keys in a debug line.
	 *
	 * Debug logs land in plaintext files readable by anyone with server
	 * access; full keys must never appear in them. Keeps the first and
	 * last four characters so a line can still be matched to a key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Log line.
	 * @return string
	 */
	private function mask_secrets( string $message ): string {
		// JSON contexts: "license_key":"wxyz...wxyz".
		$message = preg_replace( '/(license_key"\\s*:\\s*")([^"]{4})[^"]*([^"]{4})"/', '$1$2…$3"', $message );
		// Query-style contexts: key=wxyz...wxyz.
		$message = preg_replace( '/(\\bkey=)([A-Za-z0-9]{4})[A-Za-z0-9]*([A-Za-z0-9]{4})/', '$1$2…$3', $message );
		return $message;
	}
}

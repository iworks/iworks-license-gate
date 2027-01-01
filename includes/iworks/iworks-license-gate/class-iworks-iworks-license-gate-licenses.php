<?php
/**
 * iWorks License Gate - Licenses Class
 *
 * Core service for license keys: generation, validation, activation
 * of sites and deactivation.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_licenses' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Licenses service for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_licenses extends iworks_iworks_license_gate_base {

	/**
	 * Allowed license statuses.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const STATUSES = array( 'active', 'expired', 'revoked', 'disabled' );

	/**
	 * Allowed product types.
	 *
	 * The type also selects the package subdirectory inside the storage
	 * directory: <storage>/<slug>/<flavor>/<slug>.<version>.zip.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const PRODUCT_TYPES = array( 'plugin', 'theme' );

	/**
	 * Product flavors: paid (default) or free.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const FLAVORS = array( 'paid', 'free' );

	/**
	 * Allowed statuses for product versions.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const VERSION_STATUSES = array( 'draft', 'published' );

	/**
	 * Allowed pricing types for product versions.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const VERSION_PRICE_TYPES = array( 'free', 'paid' );

	/**
	 * License key prefix.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const KEY_PREFIX = 'IWL';

	/**
	 * Database class instance.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_db
	 */
	private $db;

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-db.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			$this->db = new iworks_iworks_license_gate_db();
		}
	}

	/**
	 * Get database instance.
	 *
	 * @since 1.0.0
	 * @return iworks_iworks_license_gate_db|null
	 */
	public function get_db() {
		return $this->db;
	}

	/**
	 * Generate a new license key: IWL-XXXXX-XXXXX-XXXXX.
	 *
	 * @since 1.0.0
	 *
	 * @param string $suffix Optional fixed last group (collaborator ID);
	 *                       when empty all three groups are random.
	 * @return string
	 */
	public function generate_key( string $suffix = '' ): string {
		$charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		/**
		 * Keep only characters from the key charset and accept exactly
		 * five of them (a collaborator ID), so a malformed suffix can
		 * never widen the format; anything else is ignored.
		 */
		$suffix = strtoupper( preg_replace( '/[^A-HJ-NP-Z2-9]/i', '', $suffix ) ?? '' );
		if ( 5 !== strlen( $suffix ) ) {
			$suffix = '';
		}
		do {
			$groups = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$group = '';
				for ( $j = 0; $j < 5; $j++ ) {
					$group .= $charset[ random_int( 0, strlen( $charset ) - 1 ) ];
				}
				$groups[] = $group;
			}
			if ( '' !== $suffix ) {
				$groups[2] = $suffix;
			}
			$key = self::KEY_PREFIX . '-' . implode( '-', $groups );
		} while ( $this->get_license_by_key( $key ) );
		return $key;
	}

	/**
	 * Normalize a license key provided by a client.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Raw key.
	 * @return string Uppercased, trimmed key.
	 */
	public function normalize_key( string $key ): string {
		return strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( $key ) ) );
	}

	/**
	 * Normalize a site URL for comparison.
	 *
	 * Strips the scheme, www prefix and trailing slash so that
	 * subdirectory installations of a registered domain match.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Raw site URL.
	 * @return string Normalized host (with optional path).
	 */
	public function normalize_site( string $url ): string {
		$url = trim( sanitize_text_field( $url ) );
		if ( '' === $url ) {
			return '';
		}
		$parsed = wp_parse_url( '//' . str_replace( array( 'http://', 'https://' ), '', strtolower( $url ) ) );
		$host   = preg_replace( '/^www\./', '', (string) ( $parsed['host'] ?? '' ) );
		$path   = isset( $parsed['path'] ) ? trim( (string) $parsed['path'], '/' ) : '';
		return '' !== $path ? $host . '/' . $path : $host;
	}

	/**
	 * Create a license.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     License arguments.
	 *
	 *     @type int    $product_id        Product ID.
	 *     @type int    $user_id           Owner user ID.
	 *     @type string $owner_email       Owner email.
	 *     @type string $expiry_date       Expiry date (Y-m-d H:i:s) or days offset via $validity_days.
	 *     @type int    $validity_days     Validity in days, used when $expiry_date empty.
	 *     @type string $subscription_id   Payment subscription reference.
	 *     @type string $payment_reference Payment reference.
	 * }
	 * @return array|WP_Error Created license row or error.
	 */
	public function create_license( array $args = array() ) {
		global $wpdb;

		$defaults = array(
			'product_id'        => 0,
			'user_id'           => 0,
			'owner_email'       => '',
			'expiry_date'       => '',
			'validity_days'     => 0,
			'subscription_id'   => '',
			'payment_reference' => '',
			'origin'            => 'purchase',
			'key_suffix'        => '',
			'status'            => 'active',
		);
		$args     = wp_parse_args( $args, $defaults );

		$now = current_time( 'mysql' );
		if ( empty( $args['expiry_date'] ) ) {
			$days = intval( $args['validity_days'] );
			if ( $days < 1 ) {
				$days = intval( $this->get_option_value( 'license_validity_days' ) );
			}
			if ( $days < 1 ) {
				$days = 365;
			}
			$args['expiry_date'] = gmdate( 'Y-m-d H:i:s', strtotime( $now . ' +' . $days . ' days' ) );
		}
		$license = array(
			'license_key'       => $this->generate_key( (string) $args['key_suffix'] ),
			'status'            => in_array( $args['status'], array( 'active', 'waiting' ), true ) ? $args['status'] : 'active',
			'product_id'        => intval( $args['product_id'] ),
			'user_id'           => intval( $args['user_id'] ),
			'owner_email'       => sanitize_email( $args['owner_email'] ),
			'expiry_date'       => $args['expiry_date'],
			'subscription_id'   => sanitize_text_field( $args['subscription_id'] ),
			'payment_reference' => sanitize_text_field( $args['payment_reference'] ),
			'origin'            => in_array( $args['origin'], array( 'purchase', 'collaborator' ), true ) ? $args['origin'] : 'purchase',
			'created_at'        => $now,
			'updated_at'        => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			$this->db->get_table( 'licenses' ),
			$license,
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			return new WP_Error( 'iworks-license-gate/db-insert', __( 'Unable to create the license.', 'iworks-license-gate' ) );
		}
		$license['id'] = $wpdb->insert_id;
		$this->log(
			'License created',
			array(
				'license_key' => $license['license_key'],
				'owner_email' => $license['owner_email'],
			)
		);
		/**
		 * Fires after a license has been created.
		 *
		 * @param array $license License row.
		 * @since 1.0.0
		 */
		do_action( 'iworks-license-gate/license/created', $license );
		return $license;
	}

	/**
	 * Get a license by its key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key License key.
	 * @return array|null License row or null.
	 */
	public function get_license_by_key( string $key ) {
		global $wpdb;
		$key = $this->normalize_key( $key );
		if ( '' === $key ) {
			return null;
		}
		$table = $this->db->get_table( 'licenses' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE license_key = %s", $key ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Get a license by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id License ID.
	 * @return array|null License row or null.
	 */
	public function get_license( int $id ) {
		global $wpdb;
		$table = $this->db->get_table( 'licenses' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Bind a site to a license by ID (admin/registration entry point).
	 *
	 * Records the first registration date and request data; later calls
	 * never overwrite them.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $license_id License ID.
	 * @param string $site_url   Site URL to bind.
	 * @return bool True on success, false when the license is unknown.
	 */
	public function bind_site( int $license_id, string $site_url ): bool {
		$license = $this->get_license( $license_id );
		if ( ! $license ) {
			return false;
		}
		$this->attach_check_site( $license, $site_url );
		return true;
	}

	/**
	 * Get all activations of a license.
	 *
	 * @since 1.0.0
	 *
	 * @param int $license_id License ID.
	 * @return array[] List of activation rows.
	 */
	public function get_activations( int $license_id ): array {
		global $wpdb;
		$table = $this->db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE license_id = %d ORDER BY created_at ASC", $license_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Check whether a license is currently usable.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row.
	 * @return true|WP_Error
	 */
	public function validate_license( array $license ) {
		if ( 'active' !== $license['status'] ) {
			return new WP_Error( 'iworks-license-gate/inactive-license', __( 'This license is not active.', 'iworks-license-gate' ) );
		}
		if ( ! empty( $license['expiry_date'] ) && strtotime( $license['expiry_date'] ) < time() ) {
			return new WP_Error( 'iworks-license-gate/expired-license', __( 'This license expired.', 'iworks-license-gate' ) );
		}
		return true;
	}

	/**
	 * Whether the license already has an active, registered activation on
	 * a different site (registration transfers are not allowed).
	 *
	 * @since 1.0.0
	 *
	 * @param int    $license_id License ID.
	 * @param string $site       Normalized site URL of the incoming request.
	 * @return bool
	 */
	public function has_registered_activation( int $license_id, string $site ): bool {
		global $wpdb;
		$table = $this->db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = intval(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE license_id = %d AND status = 'active' AND registered_at IS NOT NULL AND registered_at != '0000-00-00 00:00:00' AND site_url != %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$license_id,
					$site
				)
			)
		);
		return $count > 0;
	}

	/**
	 * Collect request data captured at registration time.
	 *
	 * @since 1.0.0
	 * @return array{ip:string,browser:string,metadata:array}
	 */
	public function collect_registration_data(): array {
		$server   = isset( $_SERVER ) ? wp_unslash( $_SERVER ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per-field below.
		$ip       = isset( $server['REMOTE_ADDR'] ) ? sanitize_text_field( (string) $server['REMOTE_ADDR'] ) : '';
		$ip       = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
		$browser  = isset( $server['HTTP_USER_AGENT'] ) ? sanitize_text_field( (string) $server['HTTP_USER_AGENT'] ) : '';
		$metadata = array();
		foreach ( array( 'HTTP_ACCEPT', 'HTTP_ACCEPT_LANGUAGE', 'HTTP_REFERER', 'REQUEST_METHOD', 'REQUEST_TIME' ) as $key ) {
			if ( isset( $server[ $key ] ) ) {
				$metadata[ strtolower( (string) str_replace( 'HTTP_', '', $key ) ) ] = sanitize_text_field( (string) $server[ $key ] );
			}
		}
		/**
		 * Filters the registration data stored with an activation.
		 *
		 * @param array $data {ip, browser, metadata}.
		 * @since 1.0.0
		 */
		return (array) apply_filters(
			'iworks/license-gate/registration-data',
			array(
				'ip'       => $ip,
				'browser'  => $browser,
				'metadata' => $metadata,
			)
		);
	}

	/**
	 * Count active activations of a license.
	 *
	 * @since 1.0.0
	 *
	 * @param int $license_id License ID.
	 * @return int
	 */
	public function count_activations( int $license_id ): int {
		global $wpdb;
		$table = $this->db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE license_id = %d AND status = 'active'", $license_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Activate a site on a license.
	 *
	 * @since 1.0.0
	 *
	 * @param string $license_key License key.
	 * @param string $site_url    Site URL.
	 * @return array|WP_Error Activation data or error.
	 */
	public function activate_site( string $license_key, string $site_url ) {
		$license = $this->get_license_by_key( $license_key );
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/unknown-license', __( 'Unknown license key.', 'iworks-license-gate' ) );
		}
		$valid = $this->validate_license( $license );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$site = $this->normalize_site( $site_url );
		/**
		 * A license already bound to a site accepts registration only for
		 * that site (URL comparison ignores the scheme and the www
		 * prefix: stored/sent with or without www are all equivalent).
		 */
		$bound = $this->normalize_site( (string) ( $license['site_url'] ?? '' ) );
		if ( '' !== $bound && $bound !== $site ) {
			return new WP_Error(
				'iworks-license-gate/license-in-use',
				__( 'This license is already in use on another site and cannot be transferred.', 'iworks-license-gate' ),
				array( 'status' => 409 )
			);
		}
		$running = $this->find_activation( $license['id'], $site );
		if ( $running ) {
			if ( 'active' === $running['status'] ) {
				// Already active: refresh the token timestamp and return it.
				$this->touch_activation( $running );
				if ( empty( $running['registered_at'] ) ) {
					// Backfill the registration date for rows created
					// before registration tracking existed.
					$this->update_activation(
						$running['id'],
						array(
							'registered_at'   => current_time( 'mysql' ),
							'registered_data' => wp_json_encode( $this->collect_registration_data() ),
						)
					);
					$running['registered_at'] = current_time( 'mysql' );
				}
				return $this->prepare_activation_response( $license, $running );
			}
			// Reactivate a previously deactivated site on the same slot.
			$this->update_activation(
				$running['id'],
				array(
					'status'     => 'active',
					'updated_at' => current_time( 'mysql' ),
				)
			);
			$running['status'] = 'active';
			return $this->prepare_activation_response( $license, $running );
		}
		/**
		 * A license with a registered activation is already in use and
		 * cannot be transferred to another site.
		 */
		if ( $this->has_registered_activation( intval( $license['id'] ), $site ) ) {
			return new WP_Error(
				'iworks-license-gate/license-in-use',
				__( 'This license is already in use on another site and cannot be transferred.', 'iworks-license-gate' ),
				array( 'status' => 409 )
			);
		}
		global $wpdb;
		$now        = current_time( 'mysql' );
		$activation = array(
			'license_id'      => intval( $license['id'] ),
			'site_url'        => $site,
			'token'           => wp_generate_password( 40, false, false ),
			'status'          => 'active',
			'registered_at'   => $now,
			'registered_data' => wp_json_encode( $this->collect_registration_data() ),
			'created_at'      => $now,
			'updated_at'      => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			$this->db->get_table( 'activations' ),
			$activation,
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			return new WP_Error( 'iworks-license-gate/db-insert', __( 'Unable to activate the site.', 'iworks-license-gate' ) );
		}
		$activation['id'] = $wpdb->insert_id;
		if ( empty( $license['registered_at'] ) ) {
			// First activation registers the license itself.
			$this->update_license(
				intval( $license['id'] ),
				array(
					'site_url'        => $site,
					'registered_at'   => $now,
					'registered_data' => $activation['registered_data'],
					'updated_at'      => $now,
				)
			);
			$license['registered_at'] = $now;
			$license['site_url']      = $site;
		}
		$this->log(
			'License activated on a site',
			array(
				'license_key' => $license['license_key'],
				'site_url'    => $site,
			)
		);
		/**
		 * Fires after a site has been activated on a license.
		 *
		 * @param array $activation Activation row.
		 * @param array $license    License row.
		 * @since 1.0.0
		 */
		do_action( 'iworks-license-gate/license/activated', $activation, $license );
		return $this->prepare_activation_response( $license, $activation );
	}

	/**
	 * Find an activation by license and site.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $license_id License ID.
	 * @param string $site       Normalized site URL.
	 * @return array|null Activation row or null.
	 */
	public function find_activation( int $license_id, string $site ) {
		global $wpdb;
		if ( '' === $site ) {
			return null;
		}
		$table = $this->db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE license_id = %d AND site_url = %s", $license_id, $site ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Bind the checking site to a license that has no site yet.
	 *
	 * Called during a license check when the license has no site_url:
	 * the first site that checks the key claims it. The site is also
	 * registered in the sites table and, when the license has an
	 * attached user, added to that user's sites.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $license  License row.
	 * @param string $site_url Raw site URL from the check request.
	 * @return void
	 */
	public function attach_check_site( array $license, string $site_url ) {
		$site = $this->normalize_site( $site_url );
		if ( '' === $site ) {
			return;
		}
		global $wpdb;
		$now = current_time( 'mysql' );
		// Bind the site to the license when the slot is free.
		if ( '' === (string) ( $license['site_url'] ?? '' ) ) {
			$data = array(
				'site_url'   => $site,
				'updated_at' => $now,
			);
			if ( empty( $license['registered_at'] ) ) {
				// First registration of this license.
				$data['registered_at']   = $now;
				$data['registered_data'] = wp_json_encode( $this->collect_registration_data() );
			}
			$this->update_license(
				intval( $license['id'] ),
				$data
			);
			$license['site_url'] = $site;
		}
		// Register the site and attach it to the license owner.
		$user_id = intval( $license['user_id'] ?? 0 );
		$sites   = $this->db->get_table( 'sites' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$sites} WHERE site_url = %s", $site ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( $existing ) {
			if ( $user_id > 0 && intval( $existing['user_id'] ) === 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update(
					$sites,
					array(
						'user_id'    => $user_id,
						'updated_at' => $now,
					),
					array( 'id' => intval( $existing['id'] ) ),
					array( '%d', '%s' ),
					array( '%d' )
				);
			}
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$sites,
			array(
				'site_url'   => $site,
				'user_id'    => $user_id,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Find an activation by instance token.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Instance token.
	 * @return array|null Activation row or null.
	 */
	public function find_activation_by_token( string $token ) {
		global $wpdb;
		$token = sanitize_text_field( $token );
		if ( '' === $token ) {
			return null;
		}
		$table = $this->db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Check an instance token and update the last check-in.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Instance token.
	 * @return array|WP_Error License data or error.
	 */
	public function check_token( string $token ) {
		$activation = $this->find_activation_by_token( $token );
		if ( ! $activation || 'active' !== $activation['status'] ) {
			return new WP_Error( 'iworks-license-gate/unknown-activation', __( 'Unknown activation.', 'iworks-license-gate' ) );
		}
		$license = $this->get_license( intval( $activation['license_id'] ) );
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/unknown-license', __( 'Unknown license key.', 'iworks-license-gate' ) );
		}
		$valid = $this->validate_license( $license );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$this->touch_activation( $activation );
		return $this->prepare_activation_response( $license, $activation );
	}

	/**
	 * Deactivate a site by instance token.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Instance token.
	 * @return true|WP_Error
	 */
	public function deactivate_site( string $token ) {
		$activation = $this->find_activation_by_token( $token );
		if ( ! $activation ) {
			return new WP_Error( 'iworks-license-gate/unknown-activation', __( 'Unknown activation.', 'iworks-license-gate' ) );
		}
		$this->update_activation(
			intval( $activation['id'] ),
			array(
				'status'     => 'deactivated',
				'updated_at' => current_time( 'mysql' ),
			)
		);
		$license = $this->get_license( intval( $activation['license_id'] ) );
		$this->log( 'License deactivated on a site', array( 'site_url' => $activation['site_url'] ) );
		/**
		 * Fires after a site has been deactivated.
		 *
		 * @param array $activation Activation row.
		 * @param array $license    License row or null.
		 * @since 1.0.0
		 */
		do_action( 'iworks-license-gate/license/deactivated', $activation, $license );
		return true;
	}

	/**
	 * Update an activation row.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $id   Activation ID.
	 * @param array $data Column => value pairs.
	 * @return void
	 */
	public function update_activation( int $id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $this->db->get_table( 'activations' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Update the last check timestamp of an activation.
	 *
	 * @since 1.0.0
	 *
	 * @param array $activation Activation row.
	 * @return void
	 */
	private function touch_activation( array $activation ) {
		$this->update_activation(
			intval( $activation['id'] ),
			array(
				'last_check' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * Build the response payload for an activation.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license    License row.
	 * @param array $activation Activation row.
	 * @return array
	 */
	public function prepare_activation_response( array $license, array $activation ): array {
		$product = $this->get_product( intval( $license['product_id'] ) );
		return array(
			'token'         => $activation['token'],
			'license_key'   => $license['license_key'],
			'status'        => $license['status'],
			'expiry_date'   => $license['expiry_date'],
			'registered_at' => (string) ( $activation['registered_at'] ?? '' ),
			'activations'   => $this->count_activations( intval( $license['id'] ) ),
			'product'       => $product ? array(
				'slug'    => $product['slug'],
				'name'    => $product['name'],
				'version' => $product['version'],
			) : null,
		);
	}

	/**
	 * Extend the expiry of a license (subscription renewal).
	 *
	 * Extends from the later of "now" and the current expiry date.
	 *
	 * @since 1.0.0
	 *
	 * @param string $subscription_id Subscription reference.
	 * @param int    $days            Number of days to extend.
	 * @return array|WP_Error Updated license or error.
	 */
	public function extend_license( string $subscription_id, int $days = 0 ) {
		global $wpdb;
		$table = $this->db->get_table( 'licenses' );
		$subs  = sanitize_text_field( $subscription_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$license = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE subscription_id = %s", $subs ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/unknown-license', __( 'Unknown license key.', 'iworks-license-gate' ) );
		}
		return $this->renew_license( intval( $license['id'] ), $days );
	}

	/**
	 * Renew a license by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $license_id License ID.
	 * @param int $days       Number of days to extend. 0 uses the default validity.
	 * @return array|WP_Error Updated license or error.
	 */
	public function renew_license( int $license_id, int $days = 0 ) {
		global $wpdb;
		$license = $this->get_license( $license_id );
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/unknown-license', __( 'Unknown license key.', 'iworks-license-gate' ) );
		}
		if ( $days < 1 ) {
			$days = intval( $this->get_option_value( 'license_validity_days' ) );
		}
		if ( $days < 1 ) {
			$days = 365;
		}
		$base   = max( time(), strtotime( (string) $license['expiry_date'] ) );
		$expiry = gmdate( 'Y-m-d H:i:s', $base + $days * DAY_IN_SECONDS );
		$this->update_license(
			$license_id,
			array(
				'status'         => 'active',
				'expiry_date'    => $expiry,
				'reminders_sent' => '',
				'updated_at'     => current_time( 'mysql' ),
			)
		);
		$license = $this->get_license( $license_id );
		$this->log(
			'License renewed',
			array(
				'license_key' => $license['license_key'],
				'expiry_date' => $expiry,
			)
		);
		/**
		 * Fires after a license has been renewed.
		 *
		 * @param array $license License row.
		 * @since 1.0.0
		 */
		do_action( 'iworks-license-gate/license/renewed', $license );
		return $license;
	}

	/**
	 * Set an absolute expiry date on a license.
	 *
	 * Used by the collaborator portal for generated licenses, whose
	 * validity the collaborator controls (standard: one year).
	 *
	 * @since 1.0.0
	 *
	 * @param int    $license_id License ID.
	 * @param string $expiry_date Expiry date (Y-m-d H:i:s). Must not be in the past.
	 * @return true|WP_Error True on success, error for unknown licenses or past dates.
	 */
	public function set_expiry_date( int $license_id, string $expiry_date ) {
		$license = $this->get_license( $license_id );
		if ( ! $license ) {
			return new WP_Error( 'iworks-license-gate/unknown-license', __( 'Unknown license key.', 'iworks-license-gate' ) );
		}
		$ts = strtotime( $expiry_date );
		if ( ! $ts || $ts < time() ) {
			return new WP_Error( 'iworks-license-gate/invalid-expiry', __( 'The expiry date must be in the future.', 'iworks-license-gate' ) );
		}
		$this->update_license(
			$license_id,
			array(
				'status'         => 'active',
				'expiry_date'    => gmdate( 'Y-m-d H:i:s', $ts ),
				'reminders_sent' => '',
				'updated_at'     => current_time( 'mysql' ),
			)
		);
		return true;
	}

	/**
	 * Update a license row.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $id   License ID.
	 * @param array $data Column => value pairs.
	 * @return void
	 */
	public function update_license( int $id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->iworks_license_gate_licenses, $data, array( 'id' => $id ) );
	}

	/**
	 * Find a license by payment reference.
	 *
	 * Used for webhook idempotency: Stripe re-delivers events, and a
	 * payment reference that already issued or extended a license must
	 * not do so twice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $reference Payment reference (e.g. "pi_...").
	 * @return array|null License row or null.
	 */
	public function find_license_by_payment_reference( string $reference ) {
		global $wpdb;
		$reference = sanitize_text_field( $reference );
		if ( '' === $reference ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( 'SELECT * FROM %i WHERE payment_reference = %s ORDER BY id DESC LIMIT 1', $wpdb->iworks_license_gate_licenses, $reference ),
			ARRAY_A
		);
	}

	/**
	 * Find a license by subscription ID.
	 *
	 * @since 1.0.0
	 *
	 * @param string $subscription_id Subscription reference (e.g. "sub_...").
	 * @return array|null License row or null.
	 */
	public function find_license_by_subscription_id( string $subscription_id ) {
		global $wpdb;
		$subscription_id = sanitize_text_field( $subscription_id );
		if ( '' === $subscription_id ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( 'SELECT * FROM %i WHERE subscription_id = %s ORDER BY id DESC LIMIT 1', $wpdb->iworks_license_gate_licenses, $subscription_id ),
			ARRAY_A
		);
	}

	/**
	 * Find the newest active license a buyer holds for a product.
	 *
	 * Used to detect renewals: a repeat payment for a product the buyer
	 * already owns extends this license instead of creating a duplicate.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id    Buyer user ID (0 when unknown).
	 * @param string $email      Buyer email.
	 * @param int    $product_id Product ID.
	 * @return array|null License row or null.
	 */
	public function find_renewable_license( int $user_id, string $email, int $product_id ) {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( $product_id < 1 || '' === $email ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $user_id > 0 ) {
			return $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE product_id = %d AND status = 'active' AND ( user_id = %d OR owner_email = %s ) ORDER BY id DESC LIMIT 1",
					$wpdb->iworks_license_gate_licenses,
					$product_id,
					$user_id,
					$email
				),
				ARRAY_A
			);
		}
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE product_id = %d AND status = 'active' AND owner_email = %s ORDER BY id DESC LIMIT 1",
				$wpdb->iworks_license_gate_licenses,
				$product_id,
				$email
			),
			ARRAY_A
		);
	}

	/**
	 * Set the status of a license.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $license_id License ID.
	 * @param string $status     One of the STATUSES.
	 * @return bool True on success.
	 */
	public function set_status( int $license_id, string $status ): bool {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}
		$this->update_license(
			$license_id,
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			)
		);
		return true;
	}

	/**
	 * Expire all licenses past their expiry date.
	 *
	 * @since 1.0.0
	 * @return int Number of expired licenses.
	 */
	public function expire_overdue(): int {
		global $wpdb;
		$table = $this->db->get_table( 'licenses' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$expired = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql' )
			)
		);
		if ( intval( $expired ) < 1 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'expired', updated_at = %s WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql' ),
				current_time( 'mysql' )
			)
		);
		$this->log( 'Licenses expired', array( 'count' => intval( $expired ) ) );
		return intval( $expired );
	}

	/**
	 * Get licenses due for a renewal reminder.
	 *
	 * @since 1.0.0
	 *
	 * @param int $days Days before expiry.
	 * @return array[] License rows.
	 */
	public function get_licenses_for_reminder( int $days ): array {
		global $wpdb;
		$table = $this->db->get_table( 'licenses' );
		$limit = gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'active' AND expiry_date IS NOT NULL AND expiry_date > %s AND expiry_date <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				current_time( 'mysql' ),
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Mark a reminder threshold as sent for a license.
	 *
	 * @since 1.0.0
	 *
	 * @param int $license_id License ID.
	 * @param int $days       Reminder threshold in days.
	 * @return void
	 */
	public function mark_reminder_sent( int $license_id, int $days ) {
		$license = $this->get_license( $license_id );
		if ( ! $license ) {
			return;
		}
		$sent   = array_filter( array_map( 'intval', explode( ',', (string) $license['reminders_sent'] ) ) );
		$sent[] = $days;
		$this->update_license(
			$license_id,
			array(
				'reminders_sent' => implode( ',', array_unique( $sent ) ),
				'updated_at'     => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * Get a product by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Product ID.
	 * @return array|null Product row or null.
	 */
	public function get_product( int $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->iworks_license_gate_products, $id ), ARRAY_A );
		if ( $row ) {
			/**
			 * The current version comes from the versions table (the
			 * newest published row by version number).
			 */
			$row['version'] = $this->get_current_product_version( $id );
		}
		return $row;
	}

	/**
	 * Decode the screenshot attachment IDs of a product row.
	 *
	 * @since 1.1.1
	 *
	 * @param array $product Product row (raw "screenshots" JSON column).
	 * @return int[] Attachment IDs, in the stored order.
	 */
	public function get_product_screenshots( array $product ): array {
		$decoded = json_decode( (string) ( $product['screenshots'] ?? '' ), true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', $decoded ) ) );
	}

	/**
	 * Decode the price rows of a product row.
	 *
	 * @since 1.1.1
	 *
	 * @param array $product Product row (raw "prices" JSON column).
	 * @return array[] List of {amount, currency} rows, in the stored order.
	 */
	public function get_product_prices( array $product ): array {
		$decoded = json_decode( (string) ( $product['prices'] ?? '' ), true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$prices = array();
		foreach ( $decoded as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$amount   = (string) ( $row['amount'] ?? '' );
			$currency = strtoupper( sanitize_text_field( (string) ( $row['currency'] ?? '' ) ) );
			if ( '' === $amount || ! is_numeric( $amount ) || ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				continue;
			}
			$prices[] = array(
				'amount'   => $amount,
				'currency' => $currency,
			);
		}
		return $prices;
	}

	/**
	 * Sanitize raw price rows (form input) into the JSON stored in
	 * the "prices" column: at most 10 rows of numeric amount +
	 * 3-letter currency.
	 *
	 * @since 1.1.1
	 *
	 * @param mixed $value Raw value (array of rows).
	 * @return string JSON or empty string.
	 */
	public function sanitize_product_prices( $value ): string {
		$rows = array();
		foreach ( (array) $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$amount   = trim( (string) ( $row['amount'] ?? '' ) );
			$currency = strtoupper( sanitize_text_field( (string) ( $row['currency'] ?? '' ) ) );
			if ( '' === $amount || ! is_numeric( $amount ) ) {
				continue;
			}
			if ( ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
				continue;
			}
			$rows[] = array(
				'amount'   => $amount,
				'currency' => $currency,
			);
			if ( count( $rows ) >= 10 ) {
				break;
			}
		}
		return empty( $rows ) ? '' : (string) wp_json_encode( $rows );
	}

	/**
	 * Get a product by changelog page ID (exact match).
	 *
	 * @since 1.0.0
	 *
	 * @param int $page_id Page (post) ID.
	 * @return array|null Product row or null.
	 */
	public function get_product_by_changelog_page( int $page_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE changelog_page_id = %d LIMIT 1', $wpdb->iworks_license_gate_products, $page_id ),
			ARRAY_A
		);
	}

	/**
	 * Get a product by plugin slug.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Plugin slug.
	 * @return array|null Product row or null.
	 */
	public function get_product_by_slug( string $slug ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $wpdb->iworks_license_gate_products, sanitize_key( $slug ) ), ARRAY_A );
		if ( $row ) {
			$row['version'] = $this->get_current_product_version( intval( $row['id'] ) );
		}
		return $row;
	}

	/**
	 * Get the current (newest published) version of a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return string Version string or empty when no published version exists.
	 */
	public function get_current_product_version( int $product_id ): string {
		$row = $this->get_latest_published_version( $product_id );
		return $row ? (string) $row['version'] : '';
	}

	/**
	 * Delete the cached latest-version data for a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	private function delete_latest_version_cache( int $product_id ): void {
		delete_transient( 'iwlg_latest_version_' . $product_id );
		delete_transient( 'iwlg_latest_version_' . $product_id . '_free' );
		delete_transient( 'iwlg_latest_version_' . $product_id . '_paid' );
	}

	/**
	 * Get the newest published version row of a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id Product ID.
	 * @param string $price_type Optional. Restrict to a version price
	 *                           type ('free' or 'paid'); empty means any.
	 * @return array|null Version row (version, publish_date) or null.
	 */
	public function get_latest_published_version( int $product_id, string $price_type = '' ) {
		global $wpdb;
		/**
		 * Cached like the changelog HTML: 7 days, invalidated whenever
		 * the product or any of its versions is saved or deleted.
		 */
		$price_type = in_array( $price_type, self::VERSION_PRICE_TYPES, true ) ? $price_type : '';
		$key        = 'iwlg_latest_version_' . $product_id . ( '' !== $price_type ? '_' . $price_type : '' );
		$cached     = get_transient( $key );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sql        = 'SELECT version, publish_date FROM %i WHERE product_id = %d AND status = %s';
		$parameters = array( $wpdb->iworks_license_gate_product_versions, $product_id, 'published' );
		if ( '' !== $price_type ) {
			$sql         .= ' AND price_type = %s';
			$parameters[] = $price_type;
		}
		$sql .= ' ORDER BY LPAD(SUBSTRING_INDEX(version, ".", 1), 5, "0") DESC, LPAD(SUBSTRING_INDEX(SUBSTRING_INDEX(version, ".", 2), ".", -1), 5, "0") DESC, LPAD(SUBSTRING_INDEX(version, ".", -1), 5, "0") DESC LIMIT 1';
		$row  = $wpdb->get_row(
			$wpdb->prepare( $sql, $parameters ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is fully placeholderized above.
			ARRAY_A
		);
		$row  = $row ? (array) $row : array();
		set_transient( $key, $row, 7 * DAY_IN_SECONDS );
		return $row ? $row : null;
	}

	/**
	 * Get all products.
	 *
	 * @since 1.0.0
	 * @return array[] Product rows.
	 */
	public function get_products(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->iworks_license_gate_products} ORDER BY name ASC", ARRAY_A );
	}

	/**
	 * Generate a product slug from a name.
	 *
	 * Lowercases the name and replaces every run of non-alphanumeric
	 * characters with a single dash; leading and trailing dashes are
	 * removed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Product name.
	 * @return string Generated slug, empty when the name has no
	 *                alphanumeric characters.
	 */
	public function generate_slug( string $name ): string {
		$slug = strtolower( $name );
		$slug = preg_replace( '/[^a-z0-9]+/', '-', $slug ) ?? '';
		return trim( $slug, '-' );
	}

	/**
	 * Sanitize a changelog before it is stored.
	 *
	 * A changelog is markdown and needs no HTML at all: all tags are
	 * removed (script and style blocks including their content), the
	 * rest is normalized as textarea text (valid UTF-8, newlines kept).
	 *
	 * @since 1.0.0
	 *
	 * @param string $changelog Raw changelog markdown.
	 * @return string Sanitized markdown.
	 */
	public function sanitize_changelog( string $changelog ): string {
		return sanitize_textarea_field( wp_strip_all_tags( $changelog ) );
	}

	/**
	 * Save a product (create or update).
	 *
	 * The package location is not stored — it is computed as
	 * <storage>/<type>/<slug>/<flavor>/<slug>.<version>.zip (see get_product_file_path()).
	 * When a changelog URL is set, the changelog is fetched immediately;
	 * a fetch failure keeps the previous changelog and does not block saving.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     Product data.
	 *
	 *     @type int    $id            Product ID (0 to create).
	 *     @type string $slug          Product slug.
	 *     @type string $name          Display name.
	 *     @type string $version       Version string.
	 *     @type string $type          Product type: 'plugin' or 'theme'.
	 *     @type string $changelog_url Remote CHANGELOG file URL (optional).
	 *     @type string $changelog     Changelog text (manual fallback).
	 * }
	 * @return int|WP_Error Product ID or error.
	 */
	public function save_product( array $args ) {
		global $wpdb;
		$slug_raw = trim( (string) ( $args['slug'] ?? '' ) );
		$slug     = sanitize_key( $slug_raw );
		/**
		 * Fall back to a slug generated from the product name when none
		 * was given: lowercase, every run of non-alphanumeric characters
		 * collapsed to a single dash. A generated slug skips the strict
		 * raw-vs-sanitized comparison below.
		 */
		$generated = false;
		if ( '' === $slug ) {
			$slug      = $this->generate_slug( (string) ( $args['name'] ?? '' ) );
			$generated = true;
		}
		if ( '' === $slug ) {
			return new WP_Error( 'iworks-license-gate/invalid-slug', __( 'Product slug is required.', 'iworks-license-gate' ) );
		}
		/**
		 * A slug follows the WordPress sanitized-key rules: lower case
		 * letters, digits, dashes and underscores only. Anything else is
		 * rejected instead of silently rewritten.
		 */
		if ( ! preg_match( '/^[a-z0-9_-]+$/', $slug ) || ( ! $generated && $slug !== $slug_raw ) ) {
			return new WP_Error(
				'iworks-license-gate/invalid-slug',
				__( 'Product slug may contain only lower case letters, digits, dashes and underscores.', 'iworks-license-gate' )
			);
		}
		$type = sanitize_key( $args['type'] ?? 'plugin' );
		if ( ! in_array( $type, self::PRODUCT_TYPES, true ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-type', __( 'Invalid product type.', 'iworks-license-gate' ) );
		}
		$flavor = sanitize_key( $args['flavor'] ?? 'paid' );
		if ( ! in_array( $flavor, self::FLAVORS, true ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-flavor', __( 'Invalid product flavor.', 'iworks-license-gate' ) );
		}
		/**
		 * A paid product may also publish a free version; when the
		 * license check fails, the free version is served instead.
		 */
		$has_free = ! empty( $args['has_free'] ) ? 1 : 0;
		/**
		 * Package-discovered fields are editable on the form too; the
		 * package discovery may refresh them whenever the ZIP changes.
		 */
		$changelog_url = $this->normalize_changelog_url( sanitize_text_field( (string) ( $args['changelog_url'] ?? '' ) ) );
		$now           = current_time( 'mysql' );
		$data          = array(
			'slug'              => $slug,
			'name'              => sanitize_text_field( $args['name'] ?? $slug ),
			'name_free'         => sanitize_text_field( (string) ( $args['name_free'] ?? '' ) ),
			'type'              => $type,
			'flavor'            => $flavor,
			'has_free'          => $has_free,
			'description'       => sanitize_textarea_field( (string) ( $args['description'] ?? '' ) ),
			'author'            => sanitize_text_field( (string) ( $args['author'] ?? '' ) ),
			'requires'          => sanitize_text_field( (string) ( $args['requires'] ?? '' ) ),
			'requires_php'      => sanitize_text_field( (string) ( $args['requires_php'] ?? '' ) ),
			'changelog_url'     => $changelog_url,
			'changelog'         => $this->sanitize_changelog( (string) ( $args['changelog'] ?? '' ) ),
			'post_id'           => absint( $args['post_id'] ?? 0 ),
			'simpay_form_id'    => absint( $args['simpay_form_id'] ?? 0 ),
			'logo_id'           => absint( $args['logo_id'] ?? 0 ),
			'screenshots'       => wp_json_encode(
				array_map(
					'absint',
					array_slice( array_filter( array_map( 'absint', (array) ( $args['screenshots'] ?? array() ) ) ), 0, 20 )
				)
			),
			'prices'            => $this->sanitize_product_prices( $args['prices'] ?? array() ),
			'changelog_page_id' => absint( $args['changelog_page_id'] ?? 0 ),
			'updated_at'        => $now,
		);
		$id            = intval( $args['id'] ?? 0 );
		if ( $id > 0 ) {
			$existing = $this->get_product( $id );
			if ( ! $existing ) {
				return new WP_Error( 'iworks-license-gate/unknown-product', __( 'Unknown product.', 'iworks-license-gate' ) );
			}
			/**
			 * The unique key is generated on first insert only and is
			 * never changed (nor editable in the GUI).
			 */
			$data['unique_key'] = (string) $existing['unique_key'];
		}
		/**
		 * Fetch the changelog from the URL (cache it in the changelog column).
		 */
		if ( '' !== $changelog_url ) {
			$changelog = $this->fetch_changelog( $changelog_url );
			if ( ! is_wp_error( $changelog ) && '' !== $changelog ) {
				$data['changelog'] = $this->sanitize_changelog( $changelog );
			}
		}
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->iworks_license_gate_products, $data, array( 'id' => $id ) );
			delete_transient( 'iwlg_changelog_html_' . $id );
			$this->delete_latest_version_cache( $id );
			$this->delete_package_availability_cache( $id );
			return $id;
		}
		/**
		 * First insert: generate the 32-char unique key (not editable
		 * in the GUI).
		 */
		$data['unique_key'] = wp_generate_password( 32, false, false );
		$data['created_at'] = $now;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			$wpdb->iworks_license_gate_products,
			$data,
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			return new WP_Error( 'iworks-license-gate/db-insert', __( 'Unable to save the product.', 'iworks-license-gate' ) );
		}
		return intval( $wpdb->insert_id );
	}

	/**
	 * Get description posts (CPT) not attached to any product yet.
	 *
	 * Used by the product form's "Description" select: each block-editor
	 * post can be attached to at most one product. The post already
	 * attached to $exclude_product_id is included (it stays selected).
	 *
	 * @since 1.0.0
	 *
	 * @param int $exclude_product_id Product whose current post stays in the list.
	 * @return array[] WP_Post objects.
	 */
	public function get_available_description_posts( int $exclude_product_id = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status, pr.id AS product_id, pr.name AS product_name
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->iworks_license_gate_products} pr ON pr.post_id = p.ID
				WHERE p.post_type = 'iworks_lg_product'
					AND p.post_status NOT IN ( 'trash', 'auto-draft' )
					AND ( pr.id IS NULL OR pr.id = %d )
				ORDER BY p.post_title ASC",
				$exclude_product_id
			),
			ARRAY_A
		);
		return $rows;
	}

	/**
	 * Get WP Simple Pay payment forms not attached to any product yet.
	 *
	 * Used by the product form's "Payment Form" select: each form can be
	 * attached to at most one product. The form already attached to
	 * $exclude_product_id is included (it stays selected).
	 *
	 * @since 1.0.0
	 *
	 * @param int $exclude_product_id Product whose current form stays in the list.
	 * @return array[] Rows with ID, post_title.
	 */
	public function get_available_payment_forms( int $exclude_product_id = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, pr.id AS product_id, pr.name AS product_name
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->iworks_license_gate_products} pr ON pr.simpay_form_id = p.ID
				WHERE p.post_type = 'simple-pay'
					AND p.post_status NOT IN ( 'trash', 'auto-draft' )
					AND ( pr.id IS NULL OR pr.id = %d )
				ORDER BY p.post_title ASC",
				$exclude_product_id
			),
			ARRAY_A
		);
		return $rows;
	}

	/**
	 * Find the product attached to a WP Simple Pay payment form.
	 *
	 * @since 1.0.0
	 *
	 * @param int $form_id Payment form post ID (metadata.simpay_form_id).
	 * @return int Product ID (0 when unmapped).
	 */
	public function get_product_by_payment_form( int $form_id ): int {
		global $wpdb;
		if ( 0 >= $form_id ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE simpay_form_id = %d ORDER BY id ASC LIMIT 1',
				$wpdb->iworks_license_gate_products,
				$form_id
			)
		);
		return intval( $id );
	}

	/**
	 * Find the product by its 32-char unique key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $unique_key Product unique key.
	 * @return array|null Product row or null.
	 */
	public function get_product_by_unique_key( string $unique_key ): ?array {
		global $wpdb;
		$unique_key = trim( $unique_key );
		if ( '' === $unique_key ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE unique_key = %s LIMIT 1',
				$wpdb->iworks_license_gate_products,
				$unique_key
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		return $row;
	}

	/**
	 * Find the product whose description post (CPT iworks_lg_product)
	 * is the given post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Description post ID.
	 * @return array|null Product row or null.
	 */
	public function get_product_by_description_post( int $post_id ): ?array {
		global $wpdb;
		if ( 0 >= $post_id ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE post_id = %d ORDER BY id ASC LIMIT 1',
				$wpdb->iworks_license_gate_products,
				$post_id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		return $row;
	}

	/**
	 * Compute the package path for a product.
	 *
	 * Convention: <storage>/<slug>/<flavor>/<slug>.<version>.zip. The
	 * path is validated against the storage directory on every use.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product Product row.
	 * @return string|WP_Error Absolute path or error.
	 */
	public function get_product_file_path( array $product ) {
		$storage = $this->get_storage_dir();
		if ( '' === $storage ) {
			return new WP_Error( 'iworks-license-gate/no-storage', __( 'The update storage directory is not configured.', 'iworks-license-gate' ) );
		}
		$slug    = sanitize_key( (string) ( $product['slug'] ?? '' ) );
		$version = sanitize_text_field( (string) ( $product['version'] ?? '' ) );
		$type    = in_array( (string) ( $product['type'] ?? '' ), self::PRODUCT_TYPES, true ) ? (string) $product['type'] : 'plugin';
		$flavor  = in_array( (string) ( $product['flavor'] ?? '' ), self::FLAVORS, true ) ? (string) $product['flavor'] : 'paid';
		if ( '' === $slug ) {
			return new WP_Error( 'iworks-license-gate/invalid-path', __( 'The product has no slug, so the package path cannot be computed.', 'iworks-license-gate' ) );
		}
		/**
		 * The version lands in the package file name; anything outside
		 * the safe charset (including path separators and dots-dots) is
		 * treated as having no version at all.
		 */
		if ( '' !== $version && ! preg_match( '/^[A-Za-z0-9._-]+$/', $version ) ) {
			$version = '';
		}
		$filename = '' === $version ? '' : $slug . '.' . $version . '.zip';
		/**
		 * The product directory is created on demand (type, slug and
		 * flavor are all sanitized, so the tree stays inside the
		 * storage dir); the realpath is verified and the filename
		 * appended lexically (the file may not exist yet).
		 */
		$product_dir = $storage . '/' . $type . '/' . $slug . '/' . $flavor;
		if ( ! is_dir( $product_dir ) ) {
			wp_mkdir_p( $product_dir );
		}
		$real_product_dir = realpath( $product_dir );
		if ( false === $real_product_dir || 0 !== strpos( $real_product_dir, $storage . DIRECTORY_SEPARATOR ) ) {
			return new WP_Error(
				'iworks-license-gate/invalid-path',
				sprintf(
					/* translators: %s: product directory path. */
					__( 'The package directory (%s) could not be created inside the storage directory.', 'iworks-license-gate' ),
					$product_dir
				)
			);
		}
		if ( '' === $filename ) {
			return new WP_Error( 'iworks-license-gate/invalid-path', __( 'The product has no version, so the package file name cannot be computed.', 'iworks-license-gate' ) );
		}
		return $real_product_dir . DIRECTORY_SEPARATOR . $filename;
	}

	/**
	 * The version served to keyless visitors of a paid product with a
	 * free package.
	 *
	 * Prefers a published version row with the "free" price type (the
	 * free package may be older than the paid release). When no such
	 * row exists, the free package sharing the latest published
	 * version number is used — but only when its file is present in
	 * the storage directory.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product Product row.
	 * @return array|null Array with "version" and "publish_date", or null.
	 */
	public function get_free_version( array $product ): ?array {
		$product_id = intval( $product['id'] ?? 0 );
		if ( $product_id <= 0 ) {
			return null;
		}
		/**
		 * A published version row with the "free" price type wins (the
		 * free package may be older than the paid release). Without
		 * such a row, a paid product with the free package enabled
		 * falls back to the latest published version — but only when
		 * the free package file for that version exists.
		 */
		$candidate = $this->get_latest_published_version( $product_id, 'free' );
		if ( ! $candidate || empty( $candidate['version'] ) ) {
			if ( empty( $product['has_free'] ) ) {
				return null;
			}
			$candidate = $this->get_latest_published_version( $product_id );
			if ( ! $candidate || empty( $candidate['version'] ) ) {
				return null;
			}
			$check            = $product;
			$check['flavor']  = 'free';
			$check['type']    = (string) ( $product['type'] ?? 'plugin' );
			$check['version'] = (string) $candidate['version'];
			$path             = $this->get_product_file_path( $check );
			if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				return null;
			}
		}
		return array(
			'version'      => (string) $candidate['version'],
			'publish_date' => (string) ( $candidate['publish_date'] ?? '' ),
		);
	}

	/**
	 * Whether the product has a downloadable free package.
	 *
	 * Unlike get_free_version(), the package file must exist for the
	 * reported version in every case — this drives the block's free
	 * download button.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product Product row.
	 * @return bool
	 */
	public function has_free_package( array $product ): bool {
		return $this->is_package_available( $product, 'free' );
	}

	/**
	 * Whether the package file for a product flavor exists and is
	 * readable.
	 *
	 * The result is cached per product and flavor (transient, one
	 * hour) and flushed whenever the product or one of its versions
	 * is saved or deleted — the portal download lists use it to hide
	 * rows whose package is not actually on disk.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $product Product row.
	 * @param string $flavor  Package flavor: 'paid' or 'free'.
	 * @return bool
	 */
	public function is_package_available( array $product, string $flavor = 'paid' ): bool {
		$product_id = intval( $product['id'] ?? 0 );
		if ( $product_id <= 0 || ! in_array( $flavor, self::FLAVORS, true ) ) {
			return false;
		}
		$key    = 'iwlg_pkg_avail_' . $product_id . '_' . $flavor;
		$cached = get_transient( $key );
		if ( false !== $cached && is_numeric( $cached ) ) {
			return (bool) intval( $cached );
		}
		$check           = $product;
		$check['flavor'] = $flavor;
		$check['type']   = (string) ( $product['type'] ?? 'plugin' );
		if ( 'free' === $flavor ) {
			$free = $this->get_free_version( $product );
			if ( ! $free || empty( $free['version'] ) ) {
				set_transient( $key, 0, HOUR_IN_SECONDS );
				return false;
			}
			$check['version'] = (string) $free['version'];
		} else {
			$check['version'] = (string) ( $product['version'] ?? '' );
		}
		$path      = $this->get_product_file_path( $check );
		$available = ! is_wp_error( $path ) && is_file( $path ) && is_readable( $path );
		set_transient( $key, $available ? 1 : 0, HOUR_IN_SECONDS );
		return $available;
	}

	/**
	 * Flush the per-product package availability cache (both flavors).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	private function delete_package_availability_cache( int $product_id ): void {
		delete_transient( 'iwlg_pkg_avail_' . $product_id . '_paid' );
		delete_transient( 'iwlg_pkg_avail_' . $product_id . '_free' );
	}

	/**
	 * Discover product data (description, author, requires, requires_php)
	 * from the package ZIP main file header.

	/**
	 * Discover product data (description, author, requires, requires_php)
	 * from the package ZIP main file header.
	 *
	 * Reads PHP files from the archive (the main plugin file is the one
	 * carrying a `Plugin Name:` header), parses the standard plugin
	 * headers and stores the discovered values in the product row.
	 * Fields the header does not carry are left untouched; a missing or
	 * unreadable package is a silent no-op.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return bool True when any product data was updated.
	 */
	public function discover_package_data( int $product_id ): bool {
		$product = $this->get_product( $product_id );
		if ( ! $product ) {
			return false;
		}
		$path = $this->get_product_file_path( $product );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) || ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			return false;
		}
		$headers = array(
			'Description' => 'Description',
			'Author'      => 'Author',
			'RequiresWP'  => 'Requires at least',
			'RequiresPHP' => 'Requires PHP',
		);
		$found   = array();
		$scanned = 0;
		for ( $i = 0; $i < $zip->numFiles && $scanned < 20; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			/**
			 * Only PHP files one level inside the single top directory
			 * (the package layout <slug>/<slug>.php); skip assets.
			 */
			if ( ! preg_match( '#^[^/]+/[^/]+\.php$#', $name ) ) {
				continue;
			}
			++$scanned;
			$stream = $zip->getStream( $name );
			if ( false === $stream ) {
				continue;
			}
			$chunk = (string) fread( $stream, 8192 );
			fclose( $stream );
			if ( false === strpos( $chunk, 'Plugin Name:' ) ) {
				continue;
			}
			foreach ( $headers as $key => $header ) {
				if ( preg_match( '/' . preg_quote( $header, '/' ) . '\s*:\s*(.+)/', $chunk, $matches ) ) {
					$found[ $key ] = trim( $matches[1] );
				}
			}
			break;
		}
		$zip->close();
		if ( empty( $found ) ) {
			return false;
		}
		$data = array();
		if ( ! empty( $found['Description'] ) && '' === trim( (string) ( $product['description'] ?? '' ) ) ) {
			$data['description'] = sanitize_textarea_field( $found['Description'] );
		}
		if ( ! empty( $found['Author'] ) && '' === trim( (string) ( $product['author'] ?? '' ) ) ) {
			$data['author'] = sanitize_text_field( $found['Author'] );
		}
		if ( ! empty( $found['RequiresWP'] ) && '' === trim( (string) ( $product['requires'] ?? '' ) ) ) {
			$data['requires'] = sanitize_text_field( $found['RequiresWP'] );
		}
		if ( ! empty( $found['RequiresPHP'] ) && '' === trim( (string) ( $product['requires_php'] ?? '' ) ) ) {
			$data['requires_php'] = sanitize_text_field( $found['RequiresPHP'] );
		}
		if ( empty( $data ) ) {
			return false;
		}
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->iworks_license_gate_products, $data, array( 'id' => $product_id ) );
		return true;
	}

	/**
	 * Normalize a changelog URL to a directly fetchable form.
	 * GitHub blob URLs (github.com/<user>/<repo>/blob/<ref>/<path>) are
	 * converted to raw.githubusercontent.com URLs.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Changelog URL.
	 * @return string Normalized URL.
	 */
	public function normalize_changelog_url( string $url ): string {
		$url = esc_url_raw( trim( $url ) );
		if ( '' === $url ) {
			return '';
		}
		$normalized = preg_replace(
			'#^https?://github\.com/([^/]+)/([^/]+)/blob/(.+)$#i',
			'https://raw.githubusercontent.com/$1/$2/$3',
			$url
		);
		return is_string( $normalized ) ? $normalized : $url;
	}

	/**
	 * Fetch a changelog file from a remote URL.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Changelog URL (raw markdown).
	 * @return string|WP_Error Changelog markdown or error.
	 */
	public function fetch_changelog( string $url ) {
		$url = $this->normalize_changelog_url( $url );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-changelog-url', __( 'Invalid changelog URL.', 'iworks-license-gate' ) );
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 5,
				'user-agent' => 'iWorks-License-Gate/' . $this->version,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = intval( wp_remote_retrieve_response_code( $response ) );
		if ( 200 !== $code ) {
			return new WP_Error(
				'iworks-license-gate/changelog-fetch',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Changelog request failed with HTTP status %d.', 'iworks-license-gate' ),
					$code
				)
			);
		}
		$body = trim( (string) wp_remote_retrieve_body( $response ) );
		if ( '' === $body ) {
			return new WP_Error( 'iworks-license-gate/changelog-fetch', __( 'The changelog file is empty.', 'iworks-license-gate' ) );
		}
		/**
		 * Cap the download: a changelog is a short text file; anything
		 * larger is either wrong or hostile. 256 KB is generous.
		 */
		if ( strlen( $body ) > 256 * 1024 ) {
			return new WP_Error( 'iworks-license-gate/changelog-fetch', __( 'The changelog file is too large.', 'iworks-license-gate' ) );
		}
		return $body;
	}

	/**
	 * Refresh the changelog cache for all products with a changelog URL.
	 *
	 * Called by the daily cron. Failures keep the previous cached changelog.
	 *
	 * @since 1.0.0
	 * @return int Number of products whose changelog was refreshed.
	 */
	public function refresh_changelogs(): int {
		$refreshed = 0;
		foreach ( $this->get_products() as $product ) {
			/**
			 * Refresh the package-discovered fields too, in case the
			 * admin replaced the ZIP since the last discovery.
			 */
			$this->discover_package_data( intval( $product['id'] ) );
			$url = (string) ( $product['changelog_url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$changelog = $this->fetch_changelog( $url );
			if ( is_wp_error( $changelog ) || '' === $changelog ) {
				$this->log(
					'Changelog refresh failed',
					array(
						'slug'    => (string) $product['slug'],
						'message' => is_wp_error( $changelog ) ? $changelog->get_error_message() : 'empty',
					),
					'warning'
				);
				continue;
			}
			$this->update_product( intval( $product['id'] ), array( 'changelog' => $changelog ) );
			++$refreshed;
		}
		return $refreshed;
	}

	/**
	 * Update selected columns of a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $id   Product ID.
	 * @param string[] $data Column => value map. The changelog column is
	 *                       sanitized here; other columns must arrive
	 *                       sanitized.
	 * @return void
	 */
	public function update_product( int $id, array $data ) {
		global $wpdb;
		if ( empty( $data ) || $id < 1 ) {
			return;
		}
		if ( isset( $data['changelog'] ) ) {
			$data['changelog'] = $this->sanitize_changelog( (string) $data['changelog'] );
		}
		$data['updated_at'] = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->iworks_license_gate_products, $data, array( 'id' => $id ) );
	}

	/**
	 * Delete a product.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	public function delete_product( int $id ): bool {
		global $wpdb;
		$this->delete_latest_version_cache( $id );
		$this->delete_package_availability_cache( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->iworks_license_gate_product_versions, array( 'product_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->iworks_license_gate_licenses, array( 'product_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->delete( $wpdb->iworks_license_gate_products, array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Get all versions of a product, newest first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return array[] Version rows.
	 */
	public function get_product_versions( int $product_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE product_id = %d ORDER BY LPAD(SUBSTRING_INDEX(version, ".", 1), 5, "0") DESC, LPAD(SUBSTRING_INDEX(SUBSTRING_INDEX(version, ".", 2), ".", -1), 5, "0") DESC, LPAD(SUBSTRING_INDEX(version, ".", -1), 5, "0") DESC, id DESC',
				$wpdb->iworks_license_gate_product_versions,
				$product_id
			),
			ARRAY_A
		);
	}

	/**
	 * Get a single product version row.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Version row ID.
	 * @return array|null Version row or null.
	 */
	public function get_product_version( int $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->iworks_license_gate_product_versions, $id ),
			ARRAY_A
		);
	}

	/**
	 * Save a product version (create or update).
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     Version data.
	 *
	 *     @type int    $id           Version row ID (0 to create).
	 *     @type int    $product_id   Product ID.
	 *     @type string $version      Version number.
	 *     @type string $publish_date Publish date (Y-m-d).
	 * }
	 * @return int|WP_Error Version row ID or error.
	 */
	public function save_product_version( array $args ) {
		global $wpdb;
		$product_id = absint( $args['product_id'] ?? 0 );
		$version    = sanitize_text_field( (string) ( $args['version'] ?? '' ) );
		if ( 0 === $product_id || ! $this->get_product( $product_id ) ) {
			return new WP_Error( 'iworks-license-gate/unknown-product', __( 'Unknown product.', 'iworks-license-gate' ) );
		}
		if ( '' === $version || ! preg_match( '/^\d+\.\d+\.\d+(?:\.\d+)*(?:\.(?:alpha|beta)\.\d+)?$/', $version ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-version', __( 'Version number must look like 1.2.3 or 1.2.3.beta.1.', 'iworks-license-gate' ) );
		}
		$publish_date = sanitize_text_field( (string) ( $args['publish_date'] ?? '' ) );
		$date         = null;
		if ( '' !== $publish_date ) {
			$date = DateTimeImmutable::createFromFormat( 'Y-m-d', $publish_date );
			if ( ! $date || $date->format( 'Y-m-d' ) !== $publish_date ) {
				return new WP_Error( 'iworks-license-gate/invalid-date', __( 'Publish date is invalid.', 'iworks-license-gate' ) );
			}
		}
		$status = sanitize_key( (string) ( $args['status'] ?? 'published' ) );
		if ( ! in_array( $status, self::VERSION_STATUSES, true ) ) {
			$status = 'published';
		}
		$price_type = sanitize_key( (string) ( $args['price_type'] ?? 'paid' ) );
		if ( ! in_array( $price_type, self::VERSION_PRICE_TYPES, true ) ) {
			$price_type = 'paid';
		}
		$now  = current_time( 'mysql' );
		$data = array(
			'product_id'   => $product_id,
			'version'      => $version,
			'publish_date' => $date ? $date->format( 'Y-m-d' ) : null,
			'status'       => $status,
			'price_type'   => $price_type,
			'updated_at'   => $now,
		);
		/**
		 * No publish date: drop the key so the insert keeps the column
		 * default NULL (an empty string would not be a valid date).
		 */
		if ( ! $date ) {
			unset( $data['publish_date'] );
		}
		$id = absint( $args['id'] ?? 0 );
		/**
		 * An existing row may not be moved to another product: verify
		 * the version row exists and belongs to the given product.
		 */
		if ( $id > 0 ) {
			$existing_version = $this->get_product_version( $id );
			if ( ! $existing_version || intval( $existing_version['product_id'] ) !== $product_id ) {
				return new WP_Error( 'iworks-license-gate/unknown-version', __( 'Unknown version for this product.', 'iworks-license-gate' ) );
			}
		}
		// Block duplicates of (product_id, version) on other rows.
		$duplicate = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE product_id = %d AND version = %s AND id <> %d',
				$wpdb->iworks_license_gate_product_versions,
				$product_id,
				$version,
				$id
			)
		);
		if ( $duplicate ) {
			return new WP_Error( 'iworks-license-gate/duplicate-version', __( 'This version already exists for this product.', 'iworks-license-gate' ) );
		}
		$this->delete_latest_version_cache( $product_id );
		$this->delete_package_availability_cache( $product_id );
		/**
		 * Formats follow $data (all strings here; publish_date is a
		 * nullable DATE column).
		 */
		$formats = array_fill( 0, count( $data ), '%s' );
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$updated = $wpdb->update( $wpdb->iworks_license_gate_product_versions, $data, array( 'id' => $id ), $formats, array( '%d' ) );
			if ( false === $updated ) {
				return new WP_Error( 'iworks-license-gate/db-error', __( 'Database error.', 'iworks-license-gate' ) );
			}
			return $id;
		}
		$data['created_at'] = $now;
		$formats[]          = '%s';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert( $wpdb->iworks_license_gate_product_versions, $data, $formats );
		if ( false === $inserted ) {
			return new WP_Error( 'iworks-license-gate/db-error', __( 'Database error.', 'iworks-license-gate' ) );
		}
		return intval( $wpdb->insert_id );
	}

	/**
	 * Import versions from cached changelogs for all products.
	 *
	 * Runs once a day after changelog refresh; errors for single
	 * products (e.g. empty changelog) are skipped.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function import_versions_from_changelog_all(): void {
		foreach ( $this->get_products() as $product ) {
			$result = $this->import_versions_from_changelog( intval( $product['id'] ) );
			if ( ! is_wp_error( $result ) && ( $result['imported'] || $result['updated'] ) ) {
				$this->simple_history_logger_helper(
					'Versions imported from changelog',
					array(
						'product'  => (string) $product['slug'],
						'imported' => $result['imported'],
						'updated'  => $result['updated'],
					),
					'debug'
				);
			}
		}
	}

	/**
	 * Whether a license covers a product.
	 *
	 * Default rule: the license only covers its own product (product_id
	 * match). Used by both package-serving endpoints (update rewrite and
	 * REST /download); the `iworks-license-gate/update/license_covers_product`
	 * filter can widen it.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row.
	 * @param array $product Product row.
	 * @return bool True when the license covers the product.
	 */
	public function license_covers_product( array $license, array $product ): bool {
		return intval( $license['product_id'] ?? 0 ) > 0
			&& intval( $license['product_id'] ) === intval( $product['id'] ?? 0 );
	}

	/**
	 * Stream a product package ZIP via PHP from outside the document
	 * root.
	 *
	 * The caller is responsible for authorization; this method only
	 * checks that the package file exists and streams it.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row (passed to the before-serve hook).
	 * @param array $product Product row.
	 * @return void This method always exits.
	 */
	public function stream_package( array $license, array $product ): void {
		$path = $this->get_product_file_path( $product );
		if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			status_header( 404 );
			wp_send_json( array( 'error' => __( 'No package available for this plugin.', 'iworks-license-gate' ) ), 404 );
		}
		/**
		 * Fires just before a package is streamed to a client.
		 *
		 * @param array $license License row.
		 * @param array $product Product row.
		 * @since 1.0.0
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
			status_header( 500 );
			exit;
		}
		while ( ! feof( $handle ) ) {
			echo fread( $handle, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput
		}
		fclose( $handle );
		exit;
	}

	/**
	 * Delete a product version row.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Version row ID.
	 * @return bool
	 */
	public function delete_product_version( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->iworks_license_gate_product_versions, $id ), ARRAY_A );
		if ( ! $row ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->delete( $wpdb->iworks_license_gate_product_versions, array( 'id' => $id ), array( '%d' ) );
		if ( false !== $deleted ) {
			$this->delete_latest_version_cache( intval( $row['product_id'] ) );
		}
		return false !== $deleted;
	}

	/**
	 * Import versions from the cached changelog text.
	 *
	 * Recognizes lines like "3.0.5 (2026-10-22) - description" (leading
	 * markdown characters are ignored). Existing versions of the product
	 * are updated with the parsed publish date; missing ones are added.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return array{imported:int,updated:int}|WP_Error
	 */
	public function import_versions_from_changelog( int $product_id ) {
		global $wpdb;
		$product = $this->get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'iworks-license-gate/unknown-product', __( 'Unknown product.', 'iworks-license-gate' ) );
		}
		$changelog = (string) $product['changelog'];
		if ( '' === trim( $changelog ) ) {
			return new WP_Error( 'iworks-license-gate/empty-changelog', __( 'There is no cached changelog to import from.', 'iworks-license-gate' ) );
		}
		$imported = 0;
		$updated  = 0;
		foreach ( preg_split( '/\r\n|\r|\n/', $changelog ) as $line ) {
			$line = ltrim( $line, " \t#*-+[" );
			/**
			 * Accepts "1.2.3 (2024-01-02)", "1.2.3 - 2024-01-02" and the
			 * Keep a Changelog "[1.2.3] - 2024-01-02" heading styles.
			 * Placeholder dates like "2026-xx-xx" mark an unreleased
			 * version: it is imported as a draft without a publish date.
			 */
			if ( ! preg_match( '/^(\d+(?:\.\d+)+)\]?\s*[(-]\s*(\d{4}-(?:\d{2}|xx)-(?:\d{2}|xx))\)?/', $line, $matches ) ) {
				continue;
			}
			$unreleased   = str_contains( $matches[2], 'xx' );
			$existing     = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE product_id = %d AND version = %s',
					$wpdb->iworks_license_gate_product_versions,
					$product_id,
					$matches[1]
				)
			);
			$existing_row = $existing ? $this->get_product_version( intval( $existing ) ) : null;
			$result       = $this->save_product_version(
				array(
					'id'           => $existing ? intval( $existing ) : 0,
					'product_id'   => $product_id,
					'version'      => $matches[1],
					'publish_date' => $unreleased ? '' : $matches[2],
					'status'       => $unreleased ? 'draft' : 'published',
					'price_type'   => $existing_row ? (string) $existing_row['price_type'] : 'paid',
				)
			);
			if ( is_wp_error( $result ) ) {
				continue;
			}
			if ( $existing ) {
				++$updated;
			} else {
				++$imported;
			}
		}
		return array(
			'imported' => $imported,
			'updated'  => $updated,
		);
	}

	/**
	 * Extract the changelog section of one version.
	 *
	 * Matches a heading that starts with the version (accepting the
	 * "1.2.3 - 2024-01-02" and "1.2.3 (2024-01-02)" styles used by the
	 * importer) and collects the body until the next heading of the same
	 * or higher level. The heading line itself is not part of the result.
	 *
	 * @since 1.0.0
	 *
	 * @param string $changelog Full markdown changelog.
	 * @param string $version   Version to extract.
	 * @return string Section body, or '' when the version has no section.
	 */
	public function get_changelog_section( string $changelog, string $version ): string {
		$version = trim( $version );
		if ( '' === $version ) {
			return '';
		}
		$lines   = preg_split( '/\r\n|\r|\n/', $changelog );
		$capture = false;
		$level   = 0;
		$out     = array();
		foreach ( (array) $lines as $line ) {
			if ( preg_match( '/^(#{1,6})\s*(.+?)\s*$/', $line, $heading ) ) {
				$text = $heading[2];
				if ( 1 === preg_match( '/^\[?' . preg_quote( $version, '/' ) . '\]?(?:\s|$|\s*[(-])/', $text ) ) {
					$capture = true;
					$level   = strlen( $heading[1] );
					continue;
				}
				if ( $capture && strlen( $heading[1] ) <= $level ) {
					break;
				}
			}
			if ( $capture ) {
				$out[] = $line;
			}
		}
		return trim( implode( "\n", $out ) );
	}

	/**
	 * Validate that a file path stays inside the configured storage directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path Candidate path.
	 * @return string|WP_Error Real path or error.
	 */
	public function validate_storage_path( string $path ) {
		$storage = $this->get_storage_dir();
		if ( '' === $storage ) {
			return new WP_Error( 'iworks-license-gate/no-storage', __( 'The update storage directory is not configured.', 'iworks-license-gate' ) );
		}
		$real = realpath( $path );
		if ( false === $real || 0 !== strpos( $real, $storage . DIRECTORY_SEPARATOR ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-path', __( 'The file must be inside the configured storage directory.', 'iworks-license-gate' ) );
		}
		return $real;
	}

	/**
	 * Get the configured storage directory (outside the document root).
	 *
	 * @since 1.0.0
	 * @return string Real path or empty string when not configured.
	 */
	public function get_storage_dir(): string {
		$dir = trim( (string) $this->get_option_value( 'storage_path' ) );
		if ( '' === $dir ) {
			return '';
		}
		$real = realpath( $dir );
		if ( false === $real || ! is_dir( $real ) ) {
			return '';
		}
		return $real;
	}

	/**
	 * Log a message via Simple History helper.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Message.
	 * @param array  $data    Context data.
	 * @return void
	 */
	private function log( string $message, array $data = array() ) {
		$this->simple_history_logger_helper( $message, $data, 'notice' );
	}

	/**
	 * Record a served package or update request in the download log.
	 *
	 * One row per actual package delivery or update-info request
	 * (deduplicated per client within a minute). Never breaks the
	 * download: any failure is silent.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $product Product row.
	 * @param array  $license License row (empty for free downloads).
	 * @param string $type    Log entry type: 'download' (default) or 'update'.
	 * @return void
	 */
	public function log_download( array $product, array $license = array(), string $type = 'download' ) {
		global $wpdb;
		if ( empty( $product['id'] ) || ! isset( $this->db ) ) {
			return;
		}
		$allowed = array( 'update', 'slug', 'site', 'site-url', 'key', 'wp', 'php', 'locale', 'multisite', 'info' );
		$request = array();
		$get     = isset( $_GET ) ? wp_unslash( $_GET ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- sanitized per-field below.
		$server  = isset( $_SERVER ) ? wp_unslash( $_SERVER ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per-field below.
		foreach ( $allowed as $key ) {
			if ( isset( $get[ $key ] ) ) {
				$request[ $key ] = sanitize_text_field( (string) $get[ $key ] );
			}
		}
		if ( isset( $request['key'] ) ) {
			unset( $request['key'] );
		}
		/**
		 * Clients deployed before the environment parameters existed do
		 * not send `wp`; fall back to the WordPress user agent
		 * ("WordPress/<version>; <siteurl>") so the Environment column
		 * stays useful for them.
		 */
		if ( ! isset( $request['wp'] ) ) {
			$ua = sanitize_text_field( (string) ( $server['HTTP_USER_AGENT'] ?? '' ) );
			if ( preg_match( '/^WordPress\/([0-9][0-9a-zA-Z.\-]*)/', $ua, $matches ) ) {
				$request['wp'] = $matches[1];
			}
		}
		$ip = isset( $server['REMOTE_ADDR'] ) ? sanitize_text_field( (string) $server['REMOTE_ADDR'] ) : '';
		$ip = filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
		/**
		 * Browsers can hit the download URL twice (speculative prefetch
		 * on hover, retry). Collapse identical requests from the same
		 * client within one minute into a single log entry.
		 */
		$request_data = (string) wp_json_encode( $request );
		$table        = $this->db->get_table( 'download_log' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is internal, placeholders used.
		$recent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE product_id = %d AND ip = %s AND request_data = %s AND created_at > %s LIMIT 1",
				intval( $product['id'] ),
				$ip,
				$request_data,
				gmdate( 'Y-m-d H:i:s', time() - 60 )
			)
		);
		if ( $recent ) {
			return;
		}
		$data = array(
			'product_id'   => intval( $product['id'] ),
			'type'         => in_array( $type, array( 'download', 'update' ), true ) ? $type : 'download',
			'version'      => substr( sanitize_text_field( (string) ( $product['version'] ?? '' ) ), 0, 64 ),
			'flavor'       => sanitize_key( (string) ( $product['_price_type'] ?? $product['flavor'] ?? '' ) ),
			'wp_version'   => substr( sanitize_text_field( (string) ( $request['wp'] ?? '' ) ), 0, 20 ),
			'php_version'  => substr( sanitize_text_field( (string) ( $request['php'] ?? '' ) ), 0, 20 ),
			'locale'       => substr( sanitize_text_field( (string) ( $request['locale'] ?? '' ) ), 0, 20 ),
			'ip'           => $ip,
			'license_id'   => empty( $license['id'] ) ? 0 : intval( $license['id'] ),
			'user_agent'   => sanitize_text_field( (string) ( $server['HTTP_USER_AGENT'] ?? '' ) ),
			'request_data' => $request_data,
			'created_at'   => current_time( 'mysql', true ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$this->db->get_table( 'download_log' ),
			$data,
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Query download log rows.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {product_id, type, per_page, offset}.
	 * @return array[] Rows.
	 */
	public function get_download_logs( array $args = array() ): array {
		global $wpdb;
		if ( ! isset( $this->db ) ) {
			return array();
		}
		$table  = $this->db->get_table( 'download_log' );
		$where  = 'WHERE 1=1';
		$params = array();
		if ( ! empty( $args['product_id'] ) ) {
			$where   .= ' AND product_id = %d';
			$params[] = intval( $args['product_id'] );
		}
		if ( ! empty( $args['type'] ) ) {
			$where   .= ' AND type = %s';
			$params[] = (string) $args['type'];
		}
		$per_page = max( 1, min( 100, intval( $args['per_page'] ?? 20 ) ) );
		$offset   = max( 0, intval( $args['offset'] ?? 0 ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is internal, placeholders used.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Aggregate download and update-request statistics.
	 *
	 * Returns per-product rows and overall totals, each with download
	 * counts (last 7 days, last 31 days, total) and update-request
	 * counts (same windows).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Optional product filter.
	 * @return array {
	 *     @type array $products Rows: product_id, name, last7, last31,
	 *                           total, updates_last7, updates_last31, updates_total.
	 *     @type array $totals   Overall counts, same keys.
	 * }
	 */
	public function get_download_stats( int $product_id = 0 ): array {
		global $wpdb;
		$totals = array(
			'last7'          => 0,
			'last31'         => 0,
			'total'          => 0,
			'updates_last7'  => 0,
			'updates_last31' => 0,
			'updates_total'  => 0,
		);
		if ( ! isset( $this->db ) ) {
			return array(
				'products' => array(),
				'totals'   => $totals,
			);
		}
		$table    = $this->db->get_table( 'download_log' );
		$products = $this->db->get_table( 'products' );
		$since7   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$since31  = gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS );
		$params   = array( $since7, $since31, $since7, $since31 );
		$where    = '';
		if ( $product_id > 0 ) {
			$where     = 'WHERE l.product_id = %d';
			$params[4] = $product_id;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names are internal, placeholders used.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.product_id AS product_id,
					COALESCE( NULLIF( p.name, '' ), p.slug, '' ) AS name,
					SUM( CASE WHEN l.type = 'download' AND l.created_at >= %s THEN 1 ELSE 0 END ) AS last7,
					SUM( CASE WHEN l.type = 'download' AND l.created_at >= %s THEN 1 ELSE 0 END ) AS last31,
					SUM( CASE WHEN l.type = 'download' THEN 1 ELSE 0 END ) AS total,
					SUM( CASE WHEN l.type = 'update' AND l.created_at >= %s THEN 1 ELSE 0 END ) AS updates_last7,
					SUM( CASE WHEN l.type = 'update' AND l.created_at >= %s THEN 1 ELSE 0 END ) AS updates_last31,
					SUM( CASE WHEN l.type = 'update' THEN 1 ELSE 0 END ) AS updates_total
				FROM {$table} AS l
				LEFT JOIN {$products} AS p ON p.id = l.product_id
				{$where}
				GROUP BY l.product_id
				ORDER BY total DESC, updates_total DESC, name ASC",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $row ) {
			foreach ( array_keys( $totals ) as $key ) {
				$totals[ $key ] += intval( $row[ $key ] );
			}
		}
		return array(
			'products' => $rows,
			'totals'   => $totals,
		);
	}

	/**
	 * Aggregate license statistics.
	 *
	 * Returns per-product rows and overall totals, each with new-license
	 * counts (last 7 days, last 31 days) and the active / expired /
	 * total breakdown.
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Optional product filter.
	 * @return array {products: array[], totals: array}
	 */
	public function get_license_stats( int $product_id = 0 ): array {
		global $wpdb;
		$totals = array(
			'last7'   => 0,
			'last31'  => 0,
			'total'   => 0,
			'active'  => 0,
			'expired' => 0,
		);
		if ( ! isset( $this->db ) ) {
			return array(
				'products' => array(),
				'totals'   => $totals,
			);
		}
		$table    = $this->db->get_table( 'licenses' );
		$products = $this->db->get_table( 'products' );
		$since7   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$since31  = gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS );
		$params   = array( $since7, $since31 );
		$where    = '';
		if ( $product_id > 0 ) {
			$where     = 'WHERE l.product_id = %d';
			$params[2] = $product_id;
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names are internal, placeholders used.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.product_id AS product_id,
					COALESCE( NULLIF( p.name, '' ), p.slug, '' ) AS name,
					SUM( CASE WHEN l.created_at >= %s THEN 1 ELSE 0 END ) AS last7,
					SUM( CASE WHEN l.created_at >= %s THEN 1 ELSE 0 END ) AS last31,
					SUM( CASE WHEN l.status = 'active' THEN 1 ELSE 0 END ) AS active,
					SUM( CASE WHEN l.status = 'expired' THEN 1 ELSE 0 END ) AS expired,
					COUNT( * ) AS total
				FROM {$table} AS l
				LEFT JOIN {$products} AS p ON p.id = l.product_id
				{$where}
				GROUP BY l.product_id",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $row ) {
			foreach ( array_keys( $totals ) as $key ) {
				$totals[ $key ] += intval( $row[ $key ] );
			}
		}
		return array(
			'products' => $rows,
			'totals'   => $totals,
		);
	}

	/**
	 * Count download log rows.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id Optional product filter.
	 * @param string $type       Optional type filter ('download' or 'update').
	 * @return int
	 */
	public function count_download_logs( int $product_id = 0, string $type = '' ): int {
		global $wpdb;
		if ( ! isset( $this->db ) ) {
			return 0;
		}
		$table  = $this->db->get_table( 'download_log' );
		$where  = 'WHERE 1=1';
		$params = array();
		if ( $product_id > 0 ) {
			$where   .= ' AND product_id = %d';
			$params[] = $product_id;
		}
		if ( '' !== $type ) {
			$where   .= ' AND type = %s';
			$params[] = $type;
		}
		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is internal, no placeholders needed.
			return intval( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" ) );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is internal, placeholders used.
		return intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $params ) ) );
	}
}

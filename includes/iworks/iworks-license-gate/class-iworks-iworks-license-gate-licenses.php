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
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_licenses' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Licenses service for iWorks License Gate.
 *
 * @since 1.1.0
 */
class iworks_iworks_license_gate_licenses extends iworks_iworks_license_gate_base {

	/**
	 * Allowed license statuses.
	 *
	 * @since 1.1.0
	 * @var string[]
	 */
	const STATUSES = array( 'active', 'expired', 'revoked', 'disabled' );

	/**
	 * Allowed product types.
	 *
	 * The type also selects the package subdirectory inside the storage
	 * directory: <storage>/<type>/<slug>-<version>.zip.
	 *
	 * @since 1.2.0
	 * @var string[]
	 */
	const PRODUCT_TYPES = array( 'plugin', 'theme' );

	/**
	 * License key prefix.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const KEY_PREFIX = 'IWL';

	/**
	 * Database class instance.
	 *
	 * @since 1.1.0
	 * @var iworks_iworks_license_gate_db
	 */
	private $db;

	/**
	 * Class constructor.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
	 * @return iworks_iworks_license_gate_db|null
	 */
	public function get_db() {
		return $this->db;
	}

	/**
	 * Generate a new license key: IWL-XXXXX-XXXXX-XXXXX.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	public function generate_key(): string {
		$charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		do {
			$groups = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$group = '';
				for ( $j = 0; $j < 5; $j++ ) {
					$group .= $charset[ random_int( 0, strlen( $charset ) - 1 ) ];
				}
				$groups[] = $group;
			}
			$key = self::KEY_PREFIX . '-' . implode( '-', $groups );
		} while ( $this->get_license_by_key( $key ) );
		return $key;
	}

	/**
	 * Normalize a license key provided by a client.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
	 *
	 * @param string $url Raw site URL.
	 * @return string Normalized host (with optional path).
	 */
	public function normalize_site( string $url ): string {
		$url = trim( sanitize_text_field( $url ) );
		if ( '' === $url ) {
			return '';
		}
		$parsed = wp_parse_url( str_replace( array( 'http://', 'https://' ), '', strtolower( $url ) ) );
		$host   = $parsed['path'] ?? $parsed['host'] ?? '';
		$host   = preg_replace( '/^www\./', '', $host );
		return trim( $host, '/' );
	}

	/**
	 * Create a license.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args {
	 *     License arguments.
	 *
	 *     @type int    $product_id        Product ID.
	 *     @type int    $user_id           Owner user ID.
	 *     @type string $owner_email       Owner email.
	 *     @type int    $max_activations   Maximum activations. Default from options.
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
			'max_activations'   => 0,
			'expiry_date'       => '',
			'validity_days'     => 0,
			'subscription_id'   => '',
			'payment_reference' => '',
		);
		$args     = wp_parse_args( $args, $defaults );

		if ( $args['max_activations'] < 1 ) {
			$args['max_activations'] = 1;
		}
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
			'license_key'       => $this->generate_key(),
			'status'            => 'active',
			'product_id'        => intval( $args['product_id'] ),
			'user_id'           => intval( $args['user_id'] ),
			'owner_email'       => sanitize_email( $args['owner_email'] ),
			'max_activations'   => intval( $args['max_activations'] ),
			'expiry_date'       => $args['expiry_date'],
			'subscription_id'   => sanitize_text_field( $args['subscription_id'] ),
			'payment_reference' => sanitize_text_field( $args['payment_reference'] ),
			'created_at'        => $now,
			'updated_at'        => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			$this->db->get_table( 'licenses' ),
			$license,
			array( '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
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
		 * @since 1.1.0
		 */
		do_action( 'iworks-license-gate/license/created', $license );
		return $license;
	}

	/**
	 * Get a license by its key.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * Get all activations of a license.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
	 *
	 * @param array $license License row.
	 * @return true|WP_Error
	 */
	public function validate_license( array $license ) {
		if ( 'active' !== $license['status'] ) {
			return new WP_Error( 'iworks-license-gate/inactive-license', __( 'This license is not active.', 'iworks-license-gate' ) );
		}
		if ( ! empty( $license['expiry_date'] ) && strtotime( $license['expiry_date'] ) < time() ) {
			return new WP_Error( 'iworks-license-gate/expired-license', __( 'This license has expired.', 'iworks-license-gate' ) );
		}
		return true;
	}

	/**
	 * Count active activations of a license.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
		$site    = $this->normalize_site( $site_url );
		$running = $this->find_activation( $license['id'], $site );
		if ( $running ) {
			if ( 'active' === $running['status'] ) {
				// Already active: refresh the token timestamp and return it.
				$this->touch_activation( $running );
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
		if ( $this->count_activations( intval( $license['id'] ) ) >= intval( $license['max_activations'] ) ) {
			return new WP_Error( 'iworks-license-gate/activation-limit', __( 'The activation limit for this license has been reached.', 'iworks-license-gate' ) );
		}
		global $wpdb;
		$now        = current_time( 'mysql' );
		$activation = array(
			'license_id' => intval( $license['id'] ),
			'site_url'   => $site,
			'token'      => wp_generate_password( 40, false, false ),
			'status'     => 'active',
			'created_at' => $now,
			'updated_at' => $now,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			$this->db->get_table( 'activations' ),
			$activation,
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $inserted ) {
			return new WP_Error( 'iworks-license-gate/db-insert', __( 'Unable to activate the site.', 'iworks-license-gate' ) );
		}
		$activation['id'] = $wpdb->insert_id;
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
		 * @since 1.1.0
		 */
		do_action( 'iworks-license-gate/license/activated', $activation, $license );
		return $this->prepare_activation_response( $license, $activation );
	}

	/**
	 * Find an activation by license and site.
	 *
	 * @since 1.1.0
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
	 * Find an activation by instance token.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
		 * @since 1.1.0
		 */
		do_action( 'iworks-license-gate/license/deactivated', $activation, $license );
		return true;
	}

	/**
	 * Update an activation row.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
	 *
	 * @param array $license    License row.
	 * @param array $activation Activation row.
	 * @return array
	 */
	public function prepare_activation_response( array $license, array $activation ): array {
		$product = $this->get_product( intval( $license['product_id'] ) );
		return array(
			'token'           => $activation['token'],
			'license_key'     => $license['license_key'],
			'status'          => $license['status'],
			'expiry_date'     => $license['expiry_date'],
			'max_activations' => intval( $license['max_activations'] ),
			'activations'     => $this->count_activations( intval( $license['id'] ) ),
			'product'         => $product ? array(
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
		 * @since 1.1.0
		 */
		do_action( 'iworks-license-gate/license/renewed', $license );
		return $license;
	}

	/**
	 * Update a license row.
	 *
	 * @since 1.1.0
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
	 * Find the newest active license a buyer holds for a product.
	 *
	 * Used to detect renewals: a repeat payment for a product the buyer
	 * already owns extends this license instead of creating a duplicate.
	 *
	 * @since 1.3.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
	 *
	 * @param int $id Product ID.
	 * @return array|null Product row or null.
	 */
	public function get_product( int $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->iworks_license_gate_products, $id ), ARRAY_A );
	}

	/**
	 * Get a product by plugin slug.
	 *
	 * @since 1.1.0
	 *
	 * @param string $slug Plugin slug.
	 * @return array|null Product row or null.
	 */
	public function get_product_by_slug( string $slug ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $wpdb->iworks_license_gate_products, sanitize_key( $slug ) ), ARRAY_A );
	}

	/**
	 * Get all products.
	 *
	 * @since 1.1.0
	 * @return array[] Product rows.
	 */
	public function get_products(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->iworks_license_gate_products} ORDER BY name ASC", ARRAY_A );
	}

	/**
	 * Save a product (create or update).
	 *
	 * The package location is not stored — it is computed as
	 * <storage>/<type>/<slug>-<version>.zip (see get_product_file_path()).
	 * When a changelog URL is set, the changelog is fetched immediately;
	 * a fetch failure keeps the previous changelog and does not block saving.
	 *
	 * @since 1.1.0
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
		$slug = sanitize_key( $args['slug'] ?? '' );
		if ( '' === $slug ) {
			return new WP_Error( 'iworks-license-gate/invalid-slug', __( 'Product slug is required.', 'iworks-license-gate' ) );
		}
		$type = sanitize_key( $args['type'] ?? 'plugin' );
		if ( ! in_array( $type, self::PRODUCT_TYPES, true ) ) {
			return new WP_Error( 'iworks-license-gate/invalid-type', __( 'Invalid product type.', 'iworks-license-gate' ) );
		}
		$changelog_url = $this->normalize_changelog_url( sanitize_text_field( (string) ( $args['changelog_url'] ?? '' ) ) );
		$now           = current_time( 'mysql' );
		$data          = array(
			'slug'           => $slug,
			'name'           => sanitize_text_field( $args['name'] ?? $slug ),
			'version'        => sanitize_text_field( $args['version'] ?? '' ),
			'type'           => $type,
			'changelog_url'  => $changelog_url,
			'changelog'      => wp_kses_post( $args['changelog'] ?? '' ),
			'post_id'        => absint( $args['post_id'] ?? 0 ),
			'simpay_form_id' => absint( $args['simpay_form_id'] ?? 0 ),
			'updated_at'     => $now,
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
				$data['changelog'] = $changelog;
			}
		}
		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->iworks_license_gate_products, $data, array( 'id' => $id ) );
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
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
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
	 * @since 1.3.0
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
	 * @since 1.3.0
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
	 * @since 1.3.0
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
	 * @since 1.3.0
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
	 * @since 1.3.0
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
	 * Convention: <storage>/<type>/<slug>-<version>.zip. The path is
	 * validated against the storage directory on every use.
	 *
	 * @since 1.2.0
	 *
	 * @param array $product Product row.
	 * @return string|WP_Error Absolute path or error.
	 */
	public function get_product_file_path( array $product ) {
		$storage = $this->get_storage_dir();
		if ( '' === $storage ) {
			return new WP_Error( 'iworks-license-gate/no-storage', __( 'The update storage directory is not configured.', 'iworks-license-gate' ) );
		}
		$type     = in_array( (string) ( $product['type'] ?? '' ), self::PRODUCT_TYPES, true ) ? (string) $product['type'] : 'plugin';
		$slug     = sanitize_key( (string) ( $product['slug'] ?? '' ) );
		$version  = sanitize_text_field( (string) ( $product['version'] ?? '' ) );
		$filename = '' === $version ? '' : $slug . '-' . $version . '.zip';
		/**
		 * The type directory must exist and be confined to the storage dir;
		 * the filename is appended lexically (the file may not exist yet).
		 */
		$real_type_dir = realpath( $storage . '/' . $type );
		if ( false === $real_type_dir || 0 !== strpos( $real_type_dir, $storage . DIRECTORY_SEPARATOR ) ) {
			return new WP_Error(
				'iworks-license-gate/invalid-path',
				sprintf(
					/* translators: %s: type directory path. */
					__( 'The package directory (%s) does not exist inside the storage directory. Create it and upload the ZIP there.', 'iworks-license-gate' ),
					$storage . '/' . $type
				)
			);
		}
		if ( '' === $filename ) {
			return new WP_Error( 'iworks-license-gate/invalid-path', __( 'The product has no version, so the package file name cannot be computed.', 'iworks-license-gate' ) );
		}
		return $real_type_dir . DIRECTORY_SEPARATOR . $filename;
	}

	/**
	 * Normalize a changelog URL to a directly fetchable form.
	 *
	 * GitHub blob URLs (github.com/<user>/<repo>/blob/<ref>/<path>) are
	 * converted to raw.githubusercontent.com URLs.
	 *
	 * @since 1.2.0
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
	 * @since 1.2.0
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
		return $body;
	}

	/**
	 * Refresh the changelog cache for all products with a changelog URL.
	 *
	 * Called by the daily cron. Failures keep the previous cached changelog.
	 *
	 * @since 1.2.0
	 * @return int Number of products whose changelog was refreshed.
	 */
	public function refresh_changelogs(): int {
		$refreshed = 0;
		foreach ( $this->get_products() as $product ) {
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
	 * @since 1.2.0
	 *
	 * @param int      $id   Product ID.
	 * @param string[] $data Column => value map (not sanitized here).
	 * @return void
	 */
	public function update_product( int $id, array $data ) {
		global $wpdb;
		if ( empty( $data ) || $id < 1 ) {
			return;
		}
		$data['updated_at'] = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->iworks_license_gate_products, $data, array( 'id' => $id ) );
	}

	/**
	 * Delete a product.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	public function delete_product( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->delete( $wpdb->iworks_license_gate_products, array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Validate that a file path stays inside the configured storage directory.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
	 *
	 * @param string $message Message.
	 * @param array  $data    Context data.
	 * @return void
	 */
	private function log( string $message, array $data = array() ) {
		$this->simple_history_logger_helper( $message, $data, 'notice' );
	}
}

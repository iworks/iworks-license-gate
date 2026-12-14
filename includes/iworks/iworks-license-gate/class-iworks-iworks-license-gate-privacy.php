<?php
/**
 * iWorks License Gate - Privacy Class
 *
 * GDPR / privacy tools: personal data exporters and erasers for buyer data.
 *
 * On erasure, billing records (payment reference, subscription ID and the
 * license rows they belong to) are RETAINED - accounting and tax law requires
 * keeping them. Personal identifiers (owner email, user link, activations)
 * are removed from the retained rows, and licenses without any billing data
 * are deleted entirely.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_privacy' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Privacy (exporters / erasers) for iWorks License Gate.
 *
 * @since 1.1.0
 */
class iworks_iworks_license_gate_privacy extends iworks_iworks_license_gate_base {

	/**
	 * Placeholder email used when a retained billing record is anonymized.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const ANONYMIZED_EMAIL = 'anonymized@anonymized.invalid';

	/**
	 * Class constructor.
	 *
	 * @since 1.1.0
	 */
	public function __construct() {
		parent::__construct();
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Register the personal data exporter.
	 *
	 * @since 1.1.0
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['iworks-license-gate'] = array(
			'exporter_friendly_name' => __( 'iWorks License Gate — licenses and activations', 'iworks-license-gate' ),
			'callback'               => array( $this, 'export_data' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal data eraser.
	 *
	 * @since 1.1.0
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['iworks-license-gate'] = array(
			'eraser_friendly_name' => __( 'iWorks License Gate — licenses and activations', 'iworks-license-gate' ),
			'callback'             => array( $this, 'erase_data' ),
		);
		return $erasers;
	}

	/**
	 * Export personal data by email address.
	 *
	 * @since 1.1.0
	 *
	 * @param string $email_address Email address of the data subject.
	 * @param int    $page          Page (unused, all data is returned at once).
	 * @return array
	 */
	public function export_data( string $email_address, int $page = 1 ): array {
		$email = sanitize_email( $email_address );
		$data  = array();
		if ( is_email( $email ) ) {
			$licenses = $this->get_licenses_for_email( $email );
			if ( ! empty( $licenses ) ) {
				$data[] = array(
					'group_id'    => 'licenses',
					'group_label' => __( 'License keys', 'iworks-license-gate' ),
					'items'       => $this->export_licenses( $licenses ),
				);
			}
			$activations = $this->get_activations_for_email( $email );
			if ( ! empty( $activations ) ) {
				$data[] = array(
					'group_id'    => 'activations',
					'group_label' => __( 'Activated sites', 'iworks-license-gate' ),
					'items'       => $this->export_activations( $activations ),
				);
			}
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erase personal data by email address.
	 *
	 * Billing data (payment reference, subscription ID and the license rows
	 * carrying them) is retained for legal (accounting/tax) reasons; personal
	 * identifiers are removed from those rows. Licenses without billing data
	 * are deleted together with their activations.
	 *
	 * @since 1.1.0
	 *
	 * @param string $email_address Email address of the data subject.
	 * @param int    $page          Page (unused, everything is done at once).
	 * @return array
	 */
	public function erase_data( string $email_address, int $page = 1 ): array {
		global $wpdb;
		$email    = sanitize_email( $email_address );
		$removed  = 0;
		$retained = 0;
		$messages = array();
		if ( is_email( $email ) ) {
			$licenses_table = $this->get_licenses_table();
			$licenses       = $this->get_licenses_for_email( $email );
			foreach ( $licenses as $license ) {
				$has_billing = '' !== (string) $license['payment_reference'] || '' !== (string) $license['subscription_id'];
				if ( $has_billing ) {
					/**
					 * Legal hold: keep the row, strip personal identifiers.
					 */
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$licenses_table,
						array(
							'owner_email' => self::ANONYMIZED_EMAIL,
							'user_id'     => 0,
						),
						array( 'id' => intval( $license['id'] ) ),
						array( '%s', '%d' ),
						array( '%d' )
					);
					++$retained;
					$messages[] = sprintf(
						/* translators: %s: license key. */
						__( 'License %s was retained: billing records must be kept for legal reasons. Personal data (owner email, account link) was removed from it.', 'iworks-license-gate' ),
						(string) $license['license_key']
					);
				} else {
					$removed   += $this->delete_license_with_activations( intval( $license['id'] ) );
					$messages[] = sprintf(
						/* translators: %s: license key. */
						__( 'License %s was deleted (no billing records attached).', 'iworks-license-gate' ),
						(string) $license['license_key']
					);
				}
			}
			/**
			 * User meta of the buyer account.
			 */
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$meta_keys = array(
					'_iw_license_gate_confirmed',
					'_iw_license_gate_confirm_token',
					'_iw_license_gate_registered',
					'_iw_license_gate_confirm_reminders',
				);
				foreach ( $meta_keys as $meta_key ) {
					if ( '' !== get_user_meta( $user->ID, $meta_key, true ) ) {
						delete_user_meta( $user->ID, $meta_key );
						++$removed;
					}
				}
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Get licenses owned by an email address.
	 *
	 * @since 1.1.0
	 *
	 * @param string $email Email address.
	 * @return array[] License rows.
	 */
	private function get_licenses_for_email( string $email ): array {
		global $wpdb;
		$table = $this->get_licenses_table();
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE owner_email = %s", $email ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Get activations of all licenses owned by an email address.
	 *
	 * @since 1.1.0
	 *
	 * @param string $email Email address.
	 * @return array[] Activation rows with the license key added.
	 */
	private function get_activations_for_email( string $email ): array {
		global $wpdb;
		$licenses_table    = $this->get_licenses_table();
		$activations_table = $this->get_activations_table();
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT a.*, l.license_key FROM {$activations_table} a JOIN {$licenses_table} l ON l.id = a.license_id WHERE l.owner_email = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$email
			),
			ARRAY_A
		);
	}

	/**
	 * Export license rows as personal-data items.
	 *
	 * @since 1.1.0
	 *
	 * @param array[] $licenses License rows.
	 * @return array[]
	 */
	private function export_licenses( array $licenses ): array {
		$items = array();
		foreach ( $licenses as $license ) {
			$items[] = array(
				'license_key'       => (string) $license['license_key'],
				'status'            => (string) $license['status'],
				'expiry_date'       => (string) $license['expiry_date'],
				'max_activations'   => (string) $license['max_activations'],
				'payment_reference' => (string) $license['payment_reference'],
				'subscription_id'   => (string) $license['subscription_id'],
				'created_at'        => (string) $license['created_at'],
			);
		}
		return $items;
	}

	/**
	 * Export activation rows as personal-data items.
	 *
	 * @since 1.1.0
	 *
	 * @param array[] $activations Activation rows.
	 * @return array[]
	 */
	private function export_activations( array $activations ): array {
		$items = array();
		foreach ( $activations as $activation ) {
			$items[] = array(
				'license_key' => (string) $activation['license_key'],
				'site_url'    => (string) $activation['site_url'],
				'status'      => (string) $activation['status'],
				'last_check'  => (string) $activation['last_check'],
			);
		}
		return $items;
	}

	/**
	 * Delete a license row together with its activations.
	 *
	 * @since 1.1.0
	 *
	 * @param int $license_id License ID.
	 * @return int Number of removed rows.
	 */
	private function delete_license_with_activations( int $license_id ): int {
		global $wpdb;
		$removed        = 0;
		$table          = $this->get_activations_table();
		$removed       += $wpdb->delete( $table, array( 'license_id' => $license_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$licenses_table = $this->get_licenses_table();
		$removed       += $wpdb->delete( $licenses_table, array( 'id' => $license_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return intval( $removed );
	}

	/**
	 * Get the prefixed licenses table name.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	private function get_licenses_table(): string {
		return $this->get_db()->get_table( 'licenses' );
	}

	/**
	 * Get the prefixed activations table name.
	 *
	 * @since 1.1.0
	 * @return string
	 */
	private function get_activations_table(): string {
		return $this->get_db()->get_table( 'activations' );
	}

	/**
	 * Get the shared db instance.
	 *
	 * @since 1.1.0
	 * @return iworks_iworks_license_gate_db
	 */
	private function get_db() {
		static $db = null;
		if ( null === $db ) {
			$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-db.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
			}
			$db = new iworks_iworks_license_gate_db();
		}
		return $db;
	}
}

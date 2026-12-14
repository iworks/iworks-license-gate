<?php
/**
 * iWorks License Gate - Database Class
 *
 * Handles all database operations for the iWorks License Gate plugin.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_db' ) ) {
	return;
}

require_once dirname( __DIR__ ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Database functionality for iWorks License Gate.
 *
 * This class handles all database-specific functionality including:
 * - Database table creation and updates (products, licenses, activations)
 * - Database version tracking
 * - Table registration with $wpdb
 * - Table cleanup on uninstall
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_db extends iworks_iworks_license_gate_base {

	/**
	 * Option name for storing the database version.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private string $_db_version = 'iworks_license_gate_db_version';

	/**
	 * Array of database table names without prefix.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private array $table_names = array(
		'products'    => 'iworks_license_gate_products',
		'licenses'    => 'iworks_license_gate_licenses',
		'activations' => 'iworks_license_gate_activations',
	);

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		$this->register_tables();
		/**
		 * WordPress hooks.
		 */
		add_action( 'shutdown', array( $this, 'db_install' ) );
		/**
		 * iWorks License Gate hooks.
		 */
		add_action( 'iworks/iworks-license-gate/register_uninstall_hook', array( $this, 'drop_tables' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( $this, 'db_install' ) );
	}

	/**
	 * Get sanitized table name by key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $key Table key: products, licenses or activations.
	 * @return string Full table name (with prefix) or empty string.
	 */
	public function get_table( string $key ): string {
		global $wpdb;
		if ( ! isset( $this->table_names[ $key ] ) ) {
			return '';
		}
		return $wpdb->prefix . $this->table_names[ $key ];
	}

	/**
	 * Register plugin tables with $wpdb.
	 *
	 * @since 1.0.0
	 */
	private function register_tables() {
		global $wpdb;

		foreach ( $this->table_names as $key => $table_name ) {
			$wpdb->$table_name = $wpdb->prefix . $table_name;
		}
	}

	/**
	 * Create or update the database tables.
	 *
	 * @since 1.0.0
	 */
	public function db_install() {
		global $wpdb;
		/**
		 * Get current DB version.
		 */
		$db_version = intval( get_option( $this->_db_version ) );
		if ( 1 > $db_version ) {
			add_option( $this->_db_version, 0, '', 'no' );
		}
		$version_to_update = 1;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			/**
			 * Products: downloadable, license-gated plugins or themes.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'products' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Licenses.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'licenses' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_key varchar(64) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_email varchar(190) NOT NULL DEFAULT '',
				max_activations int(11) NOT NULL DEFAULT 1,
				expiry_date datetime NULL,
				subscription_id varchar(190) NULL,
				payment_reference varchar(190) NULL,
				reminders_sent text NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY license_key (license_key),
				KEY status (status),
				KEY product_id (product_id),
				KEY user_id (user_id),
				KEY owner_email (owner_email)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Activations: sites connected to licenses.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'activations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_url varchar(190) NOT NULL DEFAULT '',
				token varchar(64) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				last_check datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY token (token),
				KEY license_id (license_id),
				KEY site_url (site_url)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
			$db_version = intval( get_option( $this->_db_version ) );
		}
		/**
		 * Version 2: drop the stored file_path column — replaced by the
		 * computed <storage>/<type>/<slug>-<version>.zip convention.
		 */
		$version_to_update = 2;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			/**
			 * Add the type and changelog_url columns (dbDelta is idempotent
			 * and only adds what is missing).
			 */
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'products' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Drop the stored file_path column — replaced by the computed
			 * <storage>/<type>/<slug>-<version>.zip convention.
			 */
			$file_path_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( 'SHOW COLUMNS FROM ' . $this->get_table( 'products' ) . ' LIKE %s', 'file_path' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			);
			if ( ! empty( $file_path_exists ) ) {
				$wpdb->query( 'ALTER TABLE ' . $this->get_table( 'products' ) . ' DROP COLUMN file_path' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
	}

	/**
	 * Drop all plugin database tables.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function drop_tables() {
		global $wpdb;

		// Disable foreign key checks to avoid issues with table dependencies.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Drop each table. Table names are hardcoded (see $table_names),
		// validated against a safe charset — they cannot be used with
		// placeholders because they must not be quoted.
		foreach ( $this->table_names as $table_name ) {
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table_name ) ) {
				continue;
			}
			$wpdb->query( sprintf( 'DROP TABLE IF EXISTS `%s%s`', $wpdb->prefix, $table_name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		// Re-enable foreign key checks.
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Delete the database version option.
		delete_option( $this->_db_version );
	}
}

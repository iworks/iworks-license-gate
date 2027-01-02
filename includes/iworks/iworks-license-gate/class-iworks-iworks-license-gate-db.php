<?php
/**
 * iWorks License Gate - Database Class
 *
 * Handles all database operations for the iWorks License Gate plugin.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @since 1.0.0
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
	private string $_db_version = 'iworks_lg_db_version';

	/**
	 * Current database schema version. Bump with every migration.
	 *
	 * @var int
	 */
	const DB_VERSION = 31;

	/**
	 * Array of database table names without prefix.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	private array $table_names = array(
		'products'         => 'iworks_license_gate_products',
		'product_versions' => 'iworks_license_gate_product_versions',
		'licenses'         => 'iworks_license_gate_licenses',
		'activations'      => 'iworks_license_gate_activations',
		'sites'            => 'iworks_license_gate_sites',
		'license_sites'    => 'iworks_license_gate_license_sites',
		'download_log'     => 'iworks_license_gate_download_log',
		'usage_installs'   => 'iworks_license_gate_usage_installs',
		'usage_daily'      => 'iworks_license_gate_usage_daily',
		'usage_post_types' => 'iworks_license_gate_usage_post_types',
		'usage_plugins'    => 'iworks_license_gate_usage_plugins',
	);

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		/**
		 * Register plugin tables with $wpdb immediately and on init
		 * (priority 0), the canonical registration point.
		 */
		$this->register_tables();
		add_action( 'init', array( $this, 'register_tables' ), 0 );
		/**
		 * WordPress hooks.
		 *
		 * The install runs immediately when the stored schema version
		 * is behind (fresh install without the activation hook, e.g.
		 * the PHPUnit suite) and on shutdown otherwise, so regular
		 * page renders are never blocked by a schema check.
		 */
		if ( intval( get_option( $this->_db_version ) ) < self::DB_VERSION ) {
			/**
			 * Deferred to init: migrations may call pluggable
			 * functions (get_user_by), which do not exist yet while
			 * plugins are being loaded.
			 */
			add_action( 'init', array( $this, 'db_install' ) );
		} else {
			add_action( 'shutdown', array( $this, 'db_install' ) );
		}
		/**
		 * iWorks License Gate hooks.
		 */
		add_action( 'iworks/iworks-license-gate/register_uninstall_hook', array( $this, 'drop_tables' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( $this, 'db_install' ) );
	}

	/**
	 * Get sanitized table name by key.
	 *
	 * @since 1.0.0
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
	 * Makes the tables available as $wpdb->iworks_license_gate_{name}
	 * properties — the canonical way to reference them in queries.
	 *
	 * @since 1.0.0
	 */
	public function register_tables() {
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
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				simpay_form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				logo_id bigint(20) unsigned NOT NULL DEFAULT 0,
				screenshots longtext NULL,
				prices longtext NULL,
				unique_key varchar(32) NOT NULL DEFAULT '',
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
				expiry_date datetime NULL,
				site_url varchar(190) NOT NULL DEFAULT '',
				subscription_id varchar(190) NULL,
				payment_reference varchar(190) NULL,
				origin varchar(20) NOT NULL DEFAULT 'purchase',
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
				title varchar(190) NOT NULL DEFAULT '',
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
		 * computed <storage>/<slug>/<flavor>/<slug>.<version>.zip convention.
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
			 * <storage>/<slug>/<flavor>/<slug>.<version>.zip convention.
			 */
			$file_path_exists = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( 'SHOW COLUMNS FROM ' . $this->get_table( 'products' ) . ' LIKE %s', 'file_path' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			);
			if ( ! empty( $file_path_exists ) ) {
				$wpdb->query( 'ALTER TABLE ' . $this->get_table( 'products' ) . ' DROP COLUMN file_path' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 3: add the title column to activations — a subscription
		 * is connected to a single, named website.
		 */
		$version_to_update = 3;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'activations' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_id bigint(20) unsigned NOT NULL DEFAULT 0,
				title varchar(190) NOT NULL DEFAULT '',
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
		}
		/**
		 * Version 4: sites become a standalone entity with a
		 * subscription↔site connector table. Existing activations are
		 * migrated: each site row keeps url, title, user and status; the
		 * connector links it to its subscription (1:1). The activations
		 * table stays as the per-license token store for the update API.
		 */
		$version_to_update = 4;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			/**
			 * Sites: websites registered by portal users.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'sites' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_url varchar(190) NOT NULL DEFAULT '',
				title varchar(190) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				token varchar(64) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'active',
				last_check datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_site (user_id, site_url)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Connector: subscription ↔ site (one site per subscription).
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'license_sites' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY license_id (license_id),
				KEY site_id (site_id)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Migrate existing activations into sites + connector.
			 */
			$s_table     = $this->get_table( 'sites' );
			$c_table     = $this->get_table( 'license_sites' );
			$a_table_old = $this->get_table( 'activations' );
			$l_table_old = $this->get_table( 'licenses' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = (array) $wpdb->get_results(
				"SELECT a.*, l.user_id AS license_user_id, l.owner_email FROM {$a_table_old} a INNER JOIN {$l_table_old} l ON l.id = a.license_id WHERE a.status IN ( 'active', 'unverified' )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$user_id = intval( $row['license_user_id'] );
				if ( 0 === $user_id && '' !== (string) $row['owner_email'] ) {
					$owner   = get_user_by( 'email', $row['owner_email'] );
					$user_id = $owner ? intval( $owner->ID ) : 0;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$inserted = $wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$s_table} ( site_url, title, user_id, token, status, last_check, created_at, updated_at ) VALUES ( %s, %s, %d, %s, %s, %s, %s, %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$row['site_url'],
						(string) $row['title'],
						$user_id,
						(string) $row['token'],
						(string) $row['status'],
						$row['last_check'],
						$row['created_at'],
						$row['updated_at']
					)
				);
				if ( ! $inserted ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$site_id = intval(
					$wpdb->get_var(
						$wpdb->prepare( "SELECT id FROM {$s_table} WHERE user_id = %d AND site_url = %s", $user_id, $row['site_url'] ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					)
				);
				if ( ! $site_id ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					$wpdb->prepare(
						"INSERT IGNORE INTO {$c_table} ( license_id, site_id, created_at, updated_at ) VALUES ( %d, %d, %s, %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						intval( $row['license_id'] ),
						$site_id,
						$row['created_at'],
						$row['updated_at']
					)
				);
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 5: normalize site URLs — no trailing slash, matching
		 * the portal's normalize_site_url() so upserts and activation
		 * lookups always hit the same row.
		 */
		$version_to_update = 5;
		if ( $db_version < $version_to_update ) {
			foreach ( array( $wpdb->iworks_license_gate_sites, $wpdb->iworks_license_gate_activations ) as $table ) {
				/**
				 * Trim trailing slashes unless another row would collide
				 * with the trimmed value (unique key safety).
				 */
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					"UPDATE {$table} t LEFT JOIN {$table} c ON c.site_url = TRIM( TRAILING '/' FROM t.site_url ) AND c.id <> t.id SET t.site_url = TRIM( TRAILING '/' FROM t.site_url ) WHERE t.site_url LIKE '%/' AND t.site_url <> 'https://' AND c.id IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				);
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 6: link products to a description post (CPT
		 * iworks_license_gate_product) written in the block editor.
		 */
		$version_to_update = 6;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'products' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				simpay_form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				unique_key varchar(32) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 7: link products to a WP Simple Pay payment form
		 * (post type simple-pay) used to buy the product.
		 */
		$version_to_update = 7;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'products' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				simpay_form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				unique_key varchar(32) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 8: per-product unique random key (32 chars), used as
		 * metadata plugin_key on Stripe payment intents.
		 */
		$version_to_update = 8;
		if ( $db_version < $version_to_update ) {
			$table = $wpdb->iworks_license_gate_products;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $table . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				simpay_form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				unique_key varchar(32) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Backfill existing rows with unique random keys (the column
			 * exists now); the unique index is added afterwards, when no
			 * duplicates are left.
			 */
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$empty_ids = (array) $wpdb->get_col( "SELECT id FROM {$wpdb->iworks_license_gate_products} WHERE unique_key = '' OR unique_key IS NULL" );
			foreach ( $empty_ids as $id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update(
					$wpdb->iworks_license_gate_products,
					array( 'unique_key' => wp_generate_password( 32, false, false ) ),
					array( 'id' => intval( $id ) ),
					array( '%s' ),
					array( '%d' )
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$index = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'unique_key'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( empty( $index ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY unique_key (unique_key)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 9: link products to a WordPress page used as the
		 * changelog source (selected in the product form).
		 */
		$version_to_update = 9;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'products' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				slug varchar(190) NOT NULL,
				name varchar(190) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				type varchar(20) NOT NULL DEFAULT 'plugin',
				changelog_url varchar(190) NOT NULL DEFAULT '',
				changelog longtext NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				simpay_form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				unique_key varchar(32) NOT NULL DEFAULT '',
				changelog_page_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 10: per-product versions (version number + publish
		 * date), managed at the bottom of the product edit screen.
		 */
		$version_to_update = 10;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'product_versions' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				version varchar(64) NOT NULL DEFAULT '',
				publish_date date NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY product_version (product_id, version),
				KEY product_id (product_id)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 11: status for product versions (draft / published).
		 */
		$version_to_update = 11;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'product_versions' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				version varchar(64) NOT NULL DEFAULT '',
				publish_date date NULL,
				status varchar(20) NOT NULL DEFAULT 'published',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY product_version (product_id, version),
				KEY product_id (product_id)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 12: pricing type for product versions (free / paid).
		 */
		$version_to_update = 12;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'product_versions' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				version varchar(64) NOT NULL DEFAULT '',
				publish_date date NULL,
				status varchar(20) NOT NULL DEFAULT 'published',
				price_type varchar(20) NOT NULL DEFAULT 'paid',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY product_version (product_id, version),
				KEY product_id (product_id)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 13: drop the products.version column — the current
		 * version is now derived from the product_versions table.
		 */
		$version_to_update = 13;
		if ( $db_version < $version_to_update ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$column = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $this->get_table( 'products' ), 'version' )
			);
			if ( ! empty( $column ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'ALTER TABLE ' . $this->get_table( 'products' ) . ' DROP COLUMN version' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 14: site_url column on licenses — the site this
		 * license is bound to.
		 */
		$version_to_update = 14;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'licenses' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_key varchar(64) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				owner_email varchar(190) NOT NULL DEFAULT '',
				expiry_date datetime NULL,
				site_url varchar(190) NOT NULL DEFAULT '',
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
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 15: drop the max_activations column — activation
		 * limits are no longer enforced.
		 */
		$version_to_update = 15;
		if ( $db_version < $version_to_update ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$column = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $this->get_table( 'licenses' ), 'max_activations' )
			);
			if ( ! empty( $column ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'ALTER TABLE ' . $this->get_table( 'licenses' ) . ' DROP COLUMN max_activations' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 16: registration tracking on activations — the date of
		 * the first registration and the request data (IP, browser,
		 * metadata) captured at that moment.
		 */
		$version_to_update = 16;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'activations' );
			foreach ( array(
				'registered_at'   => 'datetime NULL',
				'registered_data' => 'longtext NULL',
			) as $column => $definition ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$exists = $wpdb->get_results(
					$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column )
				);
				if ( empty( $exists ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->query( 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				}
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 17: registration tracking on licenses — the date of the
		 * first site binding and the request data captured at that moment.
		 */
		$version_to_update = 17;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'licenses' );
			foreach ( array(
				'registered_at'   => 'datetime NULL',
				'registered_data' => 'longtext NULL',
			) as $column => $definition ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$exists = $wpdb->get_results(
					$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column )
				);
				if ( empty( $exists ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->query( 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				}
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 18: flavor on products — paid (default) or free.
		 */
		$version_to_update = 18;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'flavor' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN flavor varchar(10) NOT NULL DEFAULT 'paid'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 19: has_free flag on products — a paid product may
		 * also publish a free version served when the license check
		 * fails.
		 */
		$version_to_update = 19;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'has_free' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN has_free tinyint(1) NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 20: package-discovered product data — description,
		 * author, requires (WP) and requires_php, auto-parsed from the
		 * package ZIP main file header and editable on the form.
		 */
		$version_to_update = 20;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			foreach (
				array(
					'description'  => 'longtext NULL',
					'author'       => "varchar(190) NOT NULL DEFAULT ''",
					'requires'     => "varchar(20) NOT NULL DEFAULT ''",
					'requires_php' => "varchar(20) NOT NULL DEFAULT ''",
				) as $column => $definition
			) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$exists = $wpdb->get_results(
					$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column )
				);
				if ( empty( $exists ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
					$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}" );
				}
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 21: download log — one row per served package, with
		 * dedicated columns for the data we aggregate in stats.
		 */
		$version_to_update = 21;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'download_log' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				type varchar(20) NOT NULL DEFAULT 'download',
				version varchar(64) NOT NULL DEFAULT '',
				flavor varchar(20) NOT NULL DEFAULT '',
				wp_version varchar(20) NOT NULL DEFAULT '',
				php_version varchar(20) NOT NULL DEFAULT '',
				locale varchar(20) NOT NULL DEFAULT '',
				ip varchar(45) NOT NULL DEFAULT '',
				license_id bigint(20) unsigned NOT NULL DEFAULT 0,
				user_agent text NULL,
				request_data longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY product_id (product_id),
				KEY created_at (created_at),
				KEY product_type_created (product_id, type, created_at)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 22: log entry type — 'download' (served package, the
		 * historical default) or 'update' (update-info request), so the
		 * Statistics page can count both flows separately.
		 */
		$version_to_update = 22;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'download_log' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'type' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN type varchar(20) NOT NULL DEFAULT 'download'" );
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 23: composite index powering the per-product,
		 * per-type, time-windowed statistics and log queries.
		 */
		$version_to_update = 23;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'download_log' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'product_type_created' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD INDEX product_type_created (product_id, type, created_at)" );
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 24: origin of a license — 'purchase' (default, WP
		 * Simple Pay) or 'collaborator' (free license generated in the
		 * portal; its key always ends with the collaborator ID).
		 */
		$version_to_update = 24;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'licenses' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'origin' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN origin varchar(20) NOT NULL DEFAULT 'purchase'" );
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 25: optional free-flavor product display name — shown
		 * on portal download rows for free packages (e.g. "Omnibus"
		 * instead of "Omnibus Pro").
		 */
		$version_to_update = 25;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'name_free' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN name_free varchar(190) NOT NULL DEFAULT ''" );
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 26: product media — a logo (media library attachment
		 * ID) and a JSON array of screenshot attachment IDs; both feed
		 * the product JSON-LD image data.
		 */
		$version_to_update = 26;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			foreach ( array(
				'logo_id'     => 'bigint(20) unsigned NOT NULL DEFAULT 0',
				'screenshots' => 'longtext NULL',
			) as $column => $definition ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$exists = $wpdb->get_results(
					$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column )
				);
				if ( empty( $exists ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
					$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}" );
				}
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 27: product price rows — a JSON array of
		 * {amount, currency} objects, one per currency, editable on
		 * the product form and used by the product JSON-LD offers.
		 */
		$version_to_update = 27;
		if ( $db_version < $version_to_update ) {
			$table = $this->get_table( 'products' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$exists = $wpdb->get_results(
				$wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'prices' )
			);
			if ( empty( $exists ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( "ALTER TABLE {$table} ADD COLUMN prices longtext NULL" );
			}
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 28: anonymous usage statistics. Install state keyed
		 * by a random client-generated UUID. Stored: plugin/site URL,
		 * versions and counts only — no license key, no user
		 * identity, no emails, IPs or user agents.
		 */
		$version_to_update = 28;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			/**
			 * Usage installs: latest reported state per install ×
			 * product.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'usage_installs' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				install_id varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_url varchar(190) NOT NULL DEFAULT '',
				client_version varchar(64) NOT NULL DEFAULT '',
				wp_version varchar(64) NOT NULL DEFAULT '',
				php_version varchar(64) NOT NULL DEFAULT '',
				multisite tinyint(1) NOT NULL DEFAULT 0,
				custom longtext NULL,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY install_product (install_id, product_id),
				KEY product_id (product_id),
				KEY last_seen (last_seen)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Usage daily: aggregate rollup by day × product ×
			 * versions × multisite, pruned after one year.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'usage_daily' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				day date NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client_version varchar(64) NOT NULL DEFAULT '',
				wp_version varchar(64) NOT NULL DEFAULT '',
				php_version varchar(64) NOT NULL DEFAULT '',
				multisite tinyint(1) NOT NULL DEFAULT 0,
				installs int(11) NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY day_product_versions (day, product_id, client_version, wp_version, php_version, multisite),
				KEY product_id (product_id)
			) {$charset_collate};";
			dbDelta( $sql );
			/**
			 * Usage post types: publish-status counters per install ×
			 * product × post type × status. Counts only — never
			 * content, titles or authors.
			 */
			$sql = 'CREATE TABLE ' . $this->get_table( 'usage_post_types' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				install_id varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				post_type varchar(64) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'publish',
				posts int(11) NOT NULL DEFAULT 0,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY install_type_status (install_id, product_id, post_type, status),
				KEY product_id (product_id)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}
		/**
		 * Version 29: usage installs gained the site URL column (the
		 * client sends its home URL with the ping). dbDelta adds the
		 * missing column for installs that already have the v28
		 * tables; fresh installs got it in v28 directly.
		 */
		$version_to_update = 29;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'usage_installs' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				install_id varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_url varchar(190) NOT NULL DEFAULT '',
				client_version varchar(64) NOT NULL DEFAULT '',
				wp_version varchar(64) NOT NULL DEFAULT '',
				php_version varchar(64) NOT NULL DEFAULT '',
				multisite tinyint(1) NOT NULL DEFAULT 0,
				custom longtext NULL,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY install_product (install_id, product_id),
				KEY product_id (product_id),
				KEY last_seen (last_seen)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}

		/**
		 * Version 30: installed-plugin snapshots. The client sends a
		 * slug → status map with each ping (status is one of active,
		 * inactive, network-active, must-use); one row per
		 * (install, product, plugin), replaced on every ping. Slugs
		 * and statuses only — no plugin names, versions beyond the
		 * already-reported product versions, or file paths.
		 */
		$version_to_update = 30;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'usage_plugins' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				install_id varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				plugin_slug varchar(191) NOT NULL DEFAULT '',
				status varchar(32) NOT NULL DEFAULT '',
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY install_product_plugin (install_id, product_id, plugin_slug),
				KEY product_id (product_id),
				KEY last_seen (last_seen)
			) {$charset_collate};";
			dbDelta( $sql );
			update_option( $this->_db_version, $version_to_update );
		}

		/**
		 * Version 31: the installed-plugin snapshot gained the plugin
		 * name and version columns (the client now reports them).
		 * dbDelta adds the missing columns for installs that already
		 * have the v30 table.
		 */
		$version_to_update = 31;
		if ( $db_version < $version_to_update ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = 'CREATE TABLE ' . $this->get_table( 'usage_plugins' ) . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				install_id varchar(64) NOT NULL,
				product_id bigint(20) unsigned NOT NULL DEFAULT 0,
				plugin_slug varchar(191) NOT NULL DEFAULT '',
				name varchar(191) NOT NULL DEFAULT '',
				version varchar(64) NOT NULL DEFAULT '',
				status varchar(32) NOT NULL DEFAULT '',
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY install_product_plugin (install_id, product_id, plugin_slug),
				KEY product_id (product_id),
				KEY last_seen (last_seen)
			) {$charset_collate};";
			dbDelta( $sql );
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

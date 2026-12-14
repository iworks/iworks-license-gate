<?php
/**
 * Main plugin class file.
 *
 * @package Iworks_License_Gate
 * @author Marcin Pietrzak <marcin@iworks.pl>
 * @copyright 2026-PLUGIN_TILL_YEAR Marcin Pietrzak
 * @license GPL-3.0-or-later
 * @link https://iworks.pl/
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate' ) ) {
	return;
}

require_once __DIR__ . '/class-iworks-iworks-license-gate-base.php';

/**
 * Main plugin class.
 *
 * This class initializes the plugin and loads all necessary components.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate extends iworks_iworks_license_gate_base {

	/**
	 * Plugin objects container.
	 *
	 * @since 1.0.0
	 * @var array $objects Array to store plugin objects.
	 */
	private array $objects = array();

	/**
	 * Class constructor.
	 *
	 * Initializes the plugin by setting up hooks and loading required files.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		$this->version = 'PLUGIN_VERSION';
		/**
		 * WordPress Hooks
		 */
		add_action( 'init', array( $this, 'action_init_settings' ) );
		/**
		 * core feature classes
		 */
		foreach ( array( 'licenses', 'api', 'update-server', 'simpay', 'accounts', 'portal', 'cron', 'privacy' ) as $name ) {
			$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-' . $name . '.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
				$classname = 'iworks_iworks_license_gate_' . str_replace( '-', '_', $name );
				new $classname();
			}
		}
		/**
		 * load github class
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-github.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_iworks_license_gate_github();
		}
		/**
		 * load cron class
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-cron.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_iworks_license_gate_cron();
		}
		/**
		 * load db class
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-db.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_iworks_license_gate_db();
		}
		/**
		 * admin
		 */
		if ( is_admin() ) {
			$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-wp-admin.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
				new iworks_iworks_license_gate_wp_admin();
			}
		}
		/**
		 * is active?
		 */
		add_filter( 'iworks-license-gate/is_active', '__return_true' );
	}

	/**
	 * Initialize plugin settings and assets.
	 *
	 * Handles the initialization of plugin settings and enqueues frontend assets.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function action_init_settings() {
		/**
		 * options
		 */
		if ( is_admin() ) {
		} else {
			$file = 'assets/styles/iworks-license-gate-frontend' . $this->dev . '.css';
			wp_enqueue_style( 'iworks-license-gate', $this->url . '/' . $file, array(), $this->get_version( $file ) );
		}
	}

	/**
	 * Plugin activation hook.
	 *
	 * Handles database installation and option initialization
	 * when the plugin is activated.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_activation_hook() {
		$this->db_install();
		$this->check_option_object();
		$this->options->activate();
		do_action( 'iworks/iworks-license-gate/register_activation_hook' );
	}

	/**
	 * Plugin deactivation hook.
	 *
	 * Handles cleanup tasks when the plugin is deactivated.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_deactivation_hook() {
		$this->check_option_object();
		$this->options->deactivate();
		do_action( 'iworks/iworks-license-gate/register_deactivation_hook' );
	}

	/**
	 * Database installation method.
	 *
	 * Handles the creation of required database tables.
	 * Currently empty as it's a stub implementation.
	 *
	 * @since 1.0.0
	 * @return void
	 * @todo Implement database table creation if needed.
	 */
	private function db_install() {
	}
}

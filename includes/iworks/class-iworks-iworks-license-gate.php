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
 * USAGE PING — HOW TO USE (summary; full guide in the client file,
 * assets/license-gate-client/class-iworks-license-gate-client.php,
 * "USAGE PING — HOST PLUGIN GUIDE" docblock):
 *
 *   ┌────────────────────┬────────────────────────────────────────────────────────────┐
 *   │ What               │ How                                                        │
 *   ├────────────────────┼────────────────────────────────────────────────────────────┤
 *   │ Turn sending on    │ add_filter( 'iworks/license-gate-client/usage_send',       │
 *   │                    │   fn( $enabled, $slug ) => 'omnibus' === $slug, 10, 2 );   │
 *   │                    │ default off; must return exactly true                      │
 *   │ Register product   │ slug/version from get_instance(); product must exist on    │
 *   │                    │ the server (404 otherwise); server may restrict slugs via  │
 *   │                    │ 'iworks-license-gate/usage/allowed_products'               │
 *   │ Add own fields     │ 'iworks/license-gate-client/usage_data' filter receives    │
 *   │                    │ the full payload; extra scalar keys become the "custom"    │
 *   │                    │ block (max 10 x 64 chars); reserved keys cannot be changed │
 *   │ Trim/disable CPTs  │ change or empty $payload['post_types'] in usage_data       │
 *   │                    │ (all public post types incl. built-ins; counts only)       │
 *   │ Cadence            │ monthly, lazily from the client's weekly cron (>=30 days)  │
 *   │ Privacy            │ install UUID + site URL + versions + counts +              │
 *   │                    │ installed plugins (slug/name/version/status) only; never a │
 *   │                    │ license key, user data, emails, IPs or user agents         │
 *   │ Debug              │ 'iworks/license-gate-client/debug' filter; failures logged │
 *   │                    │ as "usage ping failed: …"; delete "usage_last_ping" from   │
 *   │                    │ the iwl_<slug> option to force a test ping                 │
 *   │ Debug Bar panel    │ with the Debug Bar plugin: install state + full payload,   │
 *   │                    │ "Send usage stats now" button (always posts to             │
 *   │                    │ premium.iworks.pl; does not count as the monthly ping)     │
 *   └────────────────────┴────────────────────────────────────────────────────────────┘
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
		/**
		 * WordPress Hooks
		 */
		add_action( 'init', array( $this, 'action_init_settings' ) );
		/**
		 * core feature classes
		 */
		foreach ( array(
			'class-iworks-iworks-license-gate-licenses.php',
			'class-iworks-iworks-license-gate-api.php',
			'class-iworks-iworks-license-gate-update-server.php',
			'integrations/class-iworks-iworks-license-gate-integrations-simpay.php',
			'integrations/class-iworks-iworks-license-gate-integrations-debug-bar.php',
			'class-iworks-iworks-license-gate-rich-data.php',
			'class-iworks-iworks-license-gate-accounts.php',
			'class-iworks-iworks-license-gate-portal.php',
			'class-iworks-iworks-license-gate-cron.php',
			'class-iworks-iworks-license-gate-privacy.php',
			'class-iworks-iworks-license-gate-block.php',
		) as $file ) {
			$filename = $this->includes_directory . '/' . $file;
			if ( is_file( $filename ) ) {
				include_once $filename;
				$slug      = preg_replace( '/^class-iworks-iworks-license-gate-/', '', basename( $file, '.php' ) );
				$classname = 'iworks_iworks_license_gate_' . str_replace( '-', '_', $slug );
				/**
				 * An integration file may bail out when its host plugin
				 * (e.g. Debug Bar) is not active; only instantiate the
				 * classes that were actually declared.
				 */
				if ( class_exists( $classname ) ) {
					new $classname();
				}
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
		 * load usage statistics class (REST endpoint + daily cron
		 * jobs are needed on the front too, not only in admin).
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-usage.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_iworks_license_gate_usage();
		}
		/**
		 * load currency rates class (daily Frankfurter fetch, base PLN).
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-rates.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_iworks_license_gate_rates();
		}
		/**
		 * product description post type (front + admin).
		 */
		add_action( 'init', array( $this, 'register_post_types' ) );
		add_filter( 'the_content', array( $this, 'filter_the_content' ), 20 );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_mode_notice' ), 999 );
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
	 * Sanitize the "mode" option (radio: development/test/production).
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Raw option value.
	 * @return string
	 */
	public static function sanitize_mode( $value ) {
		if ( ! is_string( $value ) ) {
			return 'development';
		}
		$value = sanitize_key( $value );
		if ( ! in_array( $value, array( 'development', 'test', 'production' ), true ) ) {
			return 'development';
		}
		return $value;
	}

	/**
	 * Register the product description post type.
	 *
	 * A public, searchable block-editor (Gutenberg) post type used to
	 * write the product's description; each product row can be attached
	 * to one post. Single posts are served at /product/<post_name>/.
	 * Registered on every request (also frontend) so the rewrite rules,
	 * search and REST work; in the admin it shows under License Gate.
	 *
	 * Slug note: wp_posts.post_type is varchar(20), so the prefixed
	 * slug is shortened to iworks_lg_product.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_post_types() {
		register_post_type(
			'iworks_lg_product',
			array(
				'labels'              => array(
					'name'          => __( 'Product Descriptions', 'iworks-license-gate' ),
					'singular_name' => __( 'Product Description', 'iworks-license-gate' ),
					'add_new_item'  => __( 'Add Product Description', 'iworks-license-gate' ),
					'edit_item'     => __( 'Edit Product Description', 'iworks-license-gate' ),
					'search_items'  => __( 'Search Product Descriptions', 'iworks-license-gate' ),
				),
				'public'              => true,
				'publicly_queryable'  => true,
				'exclude_from_search' => false,
				'show_ui'             => true,
				'show_in_menu'        => 'iworks-license-gate',
				'show_in_rest'        => true,
				'menu_icon'           => 'dashicons-edit-page',
				'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => 'product',
					'with_front' => false,
				),
				'map_meta_cap'        => true,
				'capability_type'     => 'page',
			)
		);
	}

	/**
	 * Show a vivid mode notice in the admin bar for administrators.
	 *
	 * Only when the site runs in development or test mode — production
	 * stays silent.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Admin_Bar $admin_bar Admin bar instance.
	 * @return void
	 */
	public function admin_bar_mode_notice( $admin_bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$mode = sanitize_key( (string) get_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'mode', 'development' ) );
		if ( 'production' === $mode || ! in_array( $mode, array( 'development', 'test' ), true ) ) {
			return;
		}
		$colors = array(
			'development' => 'var(--wp--preset--color--vivid-red, #b32d2e)',
			'test'        => '#dba617',
		);
		$color  = $colors[ $mode ] ?? '#b32d2e';
		$labels = array(
			'development' => __( 'License Gate: Development mode', 'iworks-license-gate' ),
			'test'        => __( 'License Gate: Test mode', 'iworks-license-gate' ),
		);
		$admin_bar->add_node(
			array(
				'id'    => 'iworks-license-gate-mode',
				'title' => sprintf(
					'<span style="display:inline-block;padding:0 .6em;border-radius:3px;color:#fff;background:%s;font-weight:600;">%s</span>',
					esc_attr( $color ),
					esc_html( $labels[ $mode ] )
				),
				'href'  => admin_url( 'admin.php?page=iworks_lg_index' ),
				'meta'  => array(
					'title' => __( 'iWorks License Gate mode', 'iworks-license-gate' ),
				),
			)
		);
	}

	/**
	 * Prepend product data and append the payment form to single
	 * product description posts.
	 *
	 * Runs on singular iworks_lg_product requests only: looks up the
	 * product attached to the post and renders its data box above the
	 * description, and (when WP Simple Pay is active and a payment form is
	 * attached) the payment form below it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_the_content( $content ) {
		if ( ! is_singular( 'iworks_lg_product' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = intval( get_the_ID() );
		if ( 0 >= $post_id ) {
			return $content;
		}
		/**
		 * Load the licenses service on demand.
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			return $content;
		}
		include_once $filename;
		$licenses = new iworks_iworks_license_gate_licenses();
		$product  = $licenses->get_product_by_description_post( $post_id );
		if ( null === $product ) {
			return $content;
		}
		/**
		 * Payment form, below the description.
		 */
		$form    = '';
		$form_id = intval( $product['simpay_form_id'] ?? 0 );
		if ( 0 < $form_id && shortcode_exists( 'simpay' ) && 'publish' === get_post_status( $form_id ) ) {
			$form = do_shortcode( '[simpay id="' . $form_id . '"]' );
		}
		/**
		 * Filter the payment form rendered on single product
		 * description pages.
		 *
		 * @since 1.0.0
		 *
		 * @param string $form    Payment form HTML (appended).
		 * @param array  $product Product row.
		 */
		$form = apply_filters( 'iworks-license-gate/product/payment-form', $form, $product );
		return $content . $form;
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

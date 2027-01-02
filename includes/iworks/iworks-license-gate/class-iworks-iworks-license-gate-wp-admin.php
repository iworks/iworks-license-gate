<?php
/**
 * The iWorks License Gate - Admin Class
 *
 * Admin screens: licenses list, products management and activations.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-2.0
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_wp_admin' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Admin functionality for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_wp_admin extends iworks_iworks_license_gate_base {

	/**
	 * Licenses service.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Page hook suffixes.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private $pages = array();

	/**
	 * Statistics data for the current render (meta box callbacks).
	 *
	 * @var array
	 */
	private $stats_data = array();

	/**
	 * License statistics for the current render (meta box callbacks).
	 *
	 * @var array
	 */
	private $stats_license_data = array();

	/**
	 * Usage statistics (install base + content counters).
	 *
	 * @since 1.1.0
	 * @var   array
	 */
	private $stats_usage_data = array();

	/**
	 * Single-product filter for the Statistics screen (0 = all).
	 *
	 * @var int
	 */
	private $stats_product_id = 0;

	/**
	 * Statistics screen id, captured when the meta boxes register.
	 *
	 * @var string
	 */
	private $stats_screen_id = '';

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ), 0 );
		add_action( 'wp_loaded', array( $this, 'action_wp_loaded' ) );
		add_action( 'admin_post_iworks_license_gate_save_product', array( $this, 'save_product' ) );
		add_action( 'admin_post_iworks_license_gate_save_product_version', array( $this, 'save_product_version' ) );
		add_action( 'admin_post_iworks_license_gate_delete_product_version', array( $this, 'delete_product_version' ) );
		add_action( 'admin_post_iworks_license_gate_import_versions', array( $this, 'import_versions_from_changelog' ) );
		add_action( 'wp_ajax_iwlg_fetch_changelog', array( $this, 'ajax_fetch_changelog' ) );
		add_action( 'wp_ajax_iwlg_update_rates', array( $this, 'ajax_update_rates' ) );
		add_action( 'wp_ajax_iwlg_product_preview', array( $this, 'ajax_product_preview' ) );
		add_action( 'admin_post_iworks_license_gate_save_license', array( $this, 'save_license' ) );
		add_filter( 'manage_users_columns', array( $this, 'users_columns' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'users_custom_column' ), 10, 3 );
		add_filter( 'display_post_states', array( $this, 'display_post_states' ), 10, 2 );
		add_filter( 'set-screen-option', array( $this, 'set_stats_screen_option' ), 10, 3 );
	}

	/**
	 * Persist the statistics per-page screen option.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $status Value to save, or false to skip.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return mixed
	 */
	public function set_stats_screen_option( $status, string $option, $value ) {
		if ( 'iworks_lg_downloads_per_page' === $option ) {
			return max( 1, min( 100, intval( $value ) ) );
		}
		return $status;
	}

	/**
	 * Mark pages used by the plugin in the pages list.
	 *
	 * Uses the core post-states mechanism (the same one that renders
	 * "Core" or "Posts page" next to a page title) instead of an extra
	 * column. Labels: portal page, changelog page and product page.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $states Post states.
	 * @param WP_Post  $post   Post object.
	 * @return string[]
	 */
	public function display_post_states( array $states, $post ): array {
		if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
			return $states;
		}
		$post_id = intval( $post->ID );
		if ( intval( $this->get_option_value( 'portal_page_id' ) ) === $post_id ) {
			$states['iworks-license-gate-portal'] = __( 'My Account (portal)', 'iworks-license-gate' );
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return $states;
		}
		if ( $licenses->get_product_by_changelog_page( $post_id ) ) {
			$states['iworks-license-gate-changelog'] = __( 'Changelog', 'iworks-license-gate' );
		}
		if ( $licenses->get_product_by_description_post( $post_id ) ) {
			$states['iworks-license-gate-product'] = __( 'Product page', 'iworks-license-gate' );
		}
		return $states;
	}

	/**
	 * Add a "Licenses" column to the users list.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $columns Columns.
	 * @return string[]
	 */
	public function users_columns( array $columns ): array {
		$columns['iworks-license-gate-licenses'] = __( 'Licenses', 'iworks-license-gate' );
		return $columns;
	}

	/**
	 * Render the "Licenses" column: active license count for the user.
	 *
	 * @since 1.0.0
	 *
	 * @param string $output      Column HTML.
	 * @param string $column_name Column name.
	 * @param int    $user_id     User ID.
	 * @return string
	 */
	public function users_custom_column( string $output, string $column_name, int $user_id ): string {
		if ( 'iworks-license-gate-licenses' !== $column_name ) {
			return $output;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return $output;
		}
		global $wpdb;
		$table = $this->get_licenses()->get_db()->get_table( 'licenses' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table name is internal, placeholders used.
		$sql   = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND ( user_id = %d OR owner_email = %s )",
			$user_id,
			$user->user_email
		);
		$count = intval( $wpdb->get_var( $sql ) );
		// phpcs:enable
		return (string) $count;
	}

	/**
	 * Register admin assets (priority 0).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function admin_enqueue_scripts() {
		$file = 'assets/styles/iworks-license-gate-admin' . $this->dev . '.css';
		wp_enqueue_style( 'iworks-license-gate-admin', $this->url . '/' . $file, array(), $this->get_version( $file ) );
		// License add/edit form: keep the submit button disabled until the
		// required fields (product, future expiry date) are filled in.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only page detection.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$edit = isset( $_GET['edit'] );
		// phpcs:enable
		if ( ! in_array( $page, array( 'iworks-license-gate', 'iworks-license-gate-products' ), true ) ) {
			return;
		}
		// Copy-to-clipboard buttons in the licenses list.
		if ( ! $edit ) {
			wp_register_script( 'iworks-license-gate-license-list', false, array(), $this->get_version(), true );
			wp_enqueue_script( 'iworks-license-gate-license-list' );
			wp_add_inline_script(
				'iworks-license-gate-license-list',
				"(function(){document.querySelectorAll('.iwlg-copy-key').forEach(function(b){b.addEventListener('click',function(){var i=b.querySelector('.dashicons');function done(){i.className='dashicons dashicons-yes';setTimeout(function(){i.className='dashicons dashicons-admin-page';},1200);}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(b.dataset.key).then(done);}else{var t=document.createElement('textarea');t.value=b.dataset.key;document.body.appendChild(t);t.select();document.execCommand('copy');t.remove();done();}});});})();"
			);
		}
		if ( ! $edit && ! isset( $_GET['add'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection.
			return;
		}
		/**
		 * Product form (add and edit): auto-fill the slug from the name
		 * while the slug was not typed by hand. The server also falls
		 * back to the name when the slug arrives empty.
		 */
		wp_register_script( 'iworks-license-gate-product-form', false, array(), $this->get_version(), true );
		wp_enqueue_script( 'iworks-license-gate-product-form' );
		wp_add_inline_script(
			'iworks-license-gate-product-form',
			"(function(){var n=document.querySelector('#iwp-name'),s=document.querySelector('#iwp-slug');if(!n||!s){return;}var dirty=''!==s.value;function make(v){return v.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');}function fill(){if(!dirty){s.value=make(n.value);}}n.addEventListener('input',fill);n.addEventListener('change',fill);s.addEventListener('input',function(){dirty=''!==s.value;});s.closest('form').addEventListener('submit',function(){if(''===s.value){s.value=make(n.value);}});})();"
			. "(function(){var row=document.querySelector('.iwlg-has-free-row');if(!row){return;}function u(){var paid=true;document.querySelectorAll('input[name=flavor]').forEach(function(r){if(r.checked&&r.value==='free'){paid=false;}});row.style.display=paid?'':'none';var fr=document.querySelector('.iwlg-free-package-row');if(fr){var hf=document.querySelector('input[name=has_free]');fr.style.display=(paid&&hf&&hf.checked)?'':'none';}}document.querySelectorAll('input[name=flavor]').forEach(function(r){r.addEventListener('change',u);});var hf=document.querySelector('input[name=has_free]');if(hf){hf.addEventListener('change',u);}u();})();"
		);
		/**
		 * Product form media pickers: single logo + repeatable
		 * screenshots, both from the media library.
		 */
		if ( 'iworks-license-gate-products' === $page ) {
			wp_enqueue_media();
			wp_register_script( 'iworks-license-gate-product-media', false, array( 'media-editor' ), $this->get_version(), true );
			wp_enqueue_script( 'iworks-license-gate-product-media' );
			wp_add_inline_script(
				'iworks-license-gate-product-media',
				"(function(){function pick(cb){var frame=wp.media({title:wp.media.view.l10n.selectImage,multiple:false,library:{type:'image'}});frame.on('select',function(){cb(frame.state().get('selection').first().toJSON());});frame.open();}function img(a){return (a.sizes&&a.sizes.medium)?a.sizes.medium.url:a.url;}var f=document.querySelector('.iwlg-media-field');if(f){var hidden=f.querySelector('input[type=hidden]'),prev=f.querySelector('.iwlg-media-preview'),rm=f.querySelector('.iwlg-media-remove');f.querySelector('.iwlg-media-select').addEventListener('click',function(e){e.preventDefault();pick(function(a){hidden.value=a.id;prev.innerHTML='';var i=document.createElement('img');i.src=img(a);i.className='iwlg-media-thumb';prev.appendChild(i);rm.style.display='';});});rm.addEventListener('click',function(e){e.preventDefault();hidden.value='0';prev.innerHTML='';rm.style.display='none';});}var list=document.querySelector('.iwlg-screenshots-list');if(!list){return;}var tpl=document.querySelector('.iwlg-screenshot-tpl').textContent;function bind(node){node.querySelector('.iwlg-screenshot-remove').addEventListener('click',function(e){e.preventDefault();node.remove();});}list.querySelectorAll('.iwlg-screenshot').forEach(bind);document.querySelector('.iwlg-screenshot-add').addEventListener('click',function(e){e.preventDefault();pick(function(a){var d=document.createElement('div');d.innerHTML=tpl.trim();var node=d.firstChild;node.querySelector('input').value=a.id;node.querySelector('img').src=img(a);list.appendChild(node);bind(node);});});})();"
			);
		}
		wp_register_script( 'iworks-license-gate-license-form', false, array(), $this->get_version(), true );
		wp_enqueue_script( 'iworks-license-gate-license-form' );
		wp_add_inline_script(
			'iworks-license-gate-license-form',
			"(function(){var p=document.querySelector('#iwl-product'),e=document.querySelector('#iwl-expiry'),b=document.querySelector('#submit');if(!p||!e||!b){return;}e.min=new Date().toISOString().slice(0,10);function u(){b.disabled=!((p.value&&p.value!=='0')&&e.value!=='');}p.addEventListener('change',u);e.addEventListener('change',u);e.addEventListener('input',u);u();})();"
		);
	}

	/**
	 * Validate license form data before insert.
	 *
	 * Checks that a product is selected and the expiry date is present,
	 * parseable and in the future.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id  Selected product ID.
	 * @param string $expiry_date Raw expiry date string (YYYY-MM-DD).
	 * @return true|WP_Error True when valid, WP_Error otherwise.
	 */
	public function validate_license_data( int $product_id, string $expiry_date ) {
		if ( $product_id < 1 ) {
			return new WP_Error(
				'iworks-license-gate/missing-product',
				__( 'Product is required.', 'iworks-license-gate' )
			);
		}
		if ( '' === $expiry_date ) {
			return new WP_Error(
				'iworks-license-gate/missing-expiry',
				__( 'Expiry date is required.', 'iworks-license-gate' )
			);
		}
		$timestamp = strtotime( $expiry_date );
		if ( false === $timestamp ) {
			return new WP_Error(
				'iworks-license-gate/invalid-expiry',
				__( 'Expiry date is invalid.', 'iworks-license-gate' )
			);
		}
		if ( strtotime( gmdate( 'Y-m-d 23:59:59', $timestamp ) ) <= time() ) {
			return new WP_Error(
				'iworks-license-gate/expiry-in-past',
				__( 'Expiry date must be in the future.', 'iworks-license-gate' )
			);
		}
		return true;
	}

	/**
	 * Options init on wp_loaded.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function action_wp_loaded() {
		$this->check_option_object();
	}

	/**
	 * Load the licenses service.
	 *
	 * @since 1.0.0
	 * @return iworks_iworks_license_gate_licenses|null
	 */
	private function get_licenses() {
		if ( $this->licenses instanceof iworks_iworks_license_gate_licenses ) {
			return $this->licenses;
		}
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			return null;
		}
		include_once $filename;
		$this->licenses = new iworks_iworks_license_gate_licenses();
		return $this->licenses;
	}

	/**
	 * Register the admin menu.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function admin_menu() {
		$capability               = $this->get_this_capability();
		$this->pages['licenses']  = add_menu_page(
			__( 'License Gate', 'iworks-license-gate' ),
			__( 'License Gate', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate',
			array( $this, 'render_licenses_page' ),
			'dashicons-admin-network'
		);
		$this->pages['licenses']  = add_submenu_page(
			'iworks-license-gate',
			__( 'Licenses', 'iworks-license-gate' ),
			__( 'Licenses', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate',
			array( $this, 'render_licenses_page' )
		);
		$this->pages['products']  = add_submenu_page(
			'iworks-license-gate',
			__( 'Products', 'iworks-license-gate' ),
			__( 'Products', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate-products',
			array( $this, 'render_products_page' )
		);
		$this->pages['downloads'] = add_submenu_page(
			'iworks-license-gate',
			__( 'Statistics', 'iworks-license-gate' ),
			__( 'Statistics', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate-downloads',
			array( $this, 'render_downloads_page' )
		);
		add_action( 'load-' . $this->pages['licenses'], array( $this, 'prepare_licenses_table' ) );
		add_action( 'load-' . $this->pages['downloads'], array( $this, 'prepare_stats_screen' ) );
	}

	/**
	 * Prepare the Statistics screen: dashboard-style meta boxes with
	 * Screen Options (layout columns, drag, collapse, hide).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function prepare_stats_screen() {
		$screen = get_current_screen();
		if ( ! $screen instanceof WP_Screen ) {
			return;
		}
		wp_enqueue_script( 'common' );
		wp_enqueue_script( 'postbox' );
		/**
		 * No 'layout_columns' screen option: the column count follows
		 * the screen size via core dashboard.css responsive rules,
		 * exactly like the Dashboard welcome widgets.
		 */
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Log entries per page', 'iworks-license-gate' ),
				'default' => 20,
				'option'  => 'iworks_lg_downloads_per_page',
			)
		);
		$this->register_stats_meta_boxes( $screen->id );
		wp_add_inline_script(
			'postbox',
			sprintf(
				'jQuery( function() { var pb = window.postboxes || window.postbox; pb.add_postbox_toggles( %s ); } );',
				wp_json_encode( $screen->id )
			)
		);
	}

	/**
	 * Fetch the statistics data for the meta boxes, applying the
	 * single-product filter.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function fetch_stats_data() {
		$product_id               = isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->stats_product_id   = $product_id;
		$this->stats_data         = $this->get_licenses()->get_download_stats( $product_id );
		$this->stats_license_data = $this->get_licenses()->get_license_stats( $product_id );
		/**
		 * Usage statistics (anonymous install pings). The usage class
		 * is loaded on demand; the class self-instantiates its db
		 * dependency.
		 */
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-usage.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			$usage                  = new iworks_iworks_license_gate_usage();
			$this->stats_usage_data = $usage->get_usage_stats( $product_id );
		}
	}

	/**
	 * Register the Statistics meta boxes: downloads and update
	 * requests, each with count cards and a per-product table.
	 *
	 * @param string $screen_id Screen id the boxes attach to.
	 * @since 1.0.0
	 * @return void
	 */
	public function register_stats_meta_boxes( string $screen_id ) {
		$this->fetch_stats_data();
		$this->stats_screen_id = $screen_id;
		add_meta_box(
			'iwlg-stats-downloads',
			__( 'Downloads', 'iworks-license-gate' ),
			array( $this, 'render_stats_box_downloads' ),
			$screen_id,
			'normal',
			'high'
		);
		add_meta_box(
			'iwlg-stats-updates',
			__( 'Update requests', 'iworks-license-gate' ),
			array( $this, 'render_stats_box_updates' ),
			$screen_id,
			'normal',
			'default'
		);
		add_meta_box(
			'iwlg-stats-licenses',
			__( 'Licenses', 'iworks-license-gate' ),
			array( $this, 'render_stats_box_licenses' ),
			$screen_id,
			'normal',
			'default'
		);
		add_meta_box(
			'iwlg-stats-usage-installs',
			__( 'Active installs', 'iworks-license-gate' ),
			array( $this, 'render_stats_box_usage_installs' ),
			$screen_id,
			'normal',
			'default'
		);
		add_meta_box(
			'iwlg-stats-usage-content',
			__( 'Content', 'iworks-license-gate' ),
			array( $this, 'render_stats_box_usage_content' ),
			$screen_id,
			'normal',
			'default'
		);
	}

	/**
	 * Render the downloads meta box content.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_stats_box_downloads() {
		$this->render_stats_cards( $this->stats_data['totals'], array() );
		$this->render_stats_product_table( '' );
	}

	/**
	 * Render the update-requests meta box content.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_stats_box_updates() {
		$this->render_stats_cards( $this->stats_data['totals'], array( 'prefix' => 'updates_' ) );
		$this->render_stats_product_table( 'updates_' );
	}

	/**
	 * Render the licenses meta box content.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_stats_box_licenses() {
		$this->render_stats_cards(
			$this->stats_license_data['totals'],
			array(
				'prefix' => '',
				'labels' => array(
					'last7'  => __( 'New in the last 7 days', 'iworks-license-gate' ),
					'last31' => __( 'New in the last 31 days', 'iworks-license-gate' ),
					'total'  => __( 'Total', 'iworks-license-gate' ),
				),
			)
		);
		$this->render_license_product_table();
	}

	/**
	 * Render the "Active installs" meta box: cards for active, new
	 * and total installs, the per-product table and the version
	 * distribution among active installs. Anonymous, aggregate-only
	 * data reported by pro clients.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_stats_box_usage_installs() {
		$installs = $this->stats_usage_data['installs'] ?? array();
		if ( empty( $installs['products'] ) ) {
			echo '<p>' . esc_html__( 'No data yet. Pro clients report usage monthly once the host plugin opts in.', 'iworks-license-gate' ) . '</p>';
			return;
		}
		$this->render_stats_cards(
			$installs['totals'],
			array(
				'prefix' => '',
				'labels' => array(
					'active' => __( 'Active (35 days)', 'iworks-license-gate' ),
					'new'    => __( 'New (35 days)', 'iworks-license-gate' ),
					'total'  => __( 'Total', 'iworks-license-gate' ),
				),
			)
		);
		?>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Active', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'New', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Total', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $installs['products'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['active'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['new'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['total'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$this->render_usage_version_table();
	}

	/**
	 * Render the version distribution table among active installs.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function render_usage_version_table() {
		$versions = $this->stats_usage_data['versions'] ?? array();
		if ( empty( $versions ) ) {
			return;
		}
		?>
		<h4><?php esc_html_e( 'Versions of active installs', 'iworks-license-gate' ); ?></h4>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Plugin', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'WordPress', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'PHP', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Multisite', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Installs', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $versions as $row ) : ?>
					<tr>
						<td><?php echo esc_html( '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?></td>
						<td>
							<?php if ( '' !== (string) $row['site_url'] ) : ?>
								<a href="<?php echo esc_url( (string) $row['site_url'] ); ?>"><?php echo esc_html( wp_parse_url( (string) $row['site_url'], PHP_URL_HOST ) ); ?></a>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $row['client_version'] ); ?></td>
						<td><?php echo esc_html( (string) $row['wp_version'] ); ?></td>
						<td><?php echo esc_html( (string) $row['php_version'] ); ?></td>
						<td><?php echo esc_html( intval( $row['multisite'] ) ? __( 'Yes', 'iworks-license-gate' ) : __( 'No', 'iworks-license-gate' ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['installs'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the "Content" meta box: post-type × status counters
	 * reported by active installs (average and maximum posts per
	 * install). Counts only.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function render_stats_box_usage_content() {
		$post_types = $this->stats_usage_data['post_types'] ?? array();
		if ( empty( $post_types['products'] ) ) {
			echo '<p>' . esc_html__( 'No data yet.', 'iworks-license-gate' ) . '</p>';
			return;
		}
		$names = array();
		foreach ( $this->stats_usage_data['installs']['products'] ?? array() as $row ) {
			$names[ intval( $row['product_id'] ) ] = '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) );
		}
		?>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Post type', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Avg / install', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Max / install', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Installs', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $post_types['products'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $names[ intval( $row['product_id'] ) ] ?? sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?></td>
						<td><?php echo esc_html( (string) $row['post_type'] ); ?></td>
						<td><?php echo esc_html( (string) $row['status'] ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( floatval( $row['avg_posts'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['max_posts'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['installs'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$this->render_usage_plugins_table();
	}

	/**
	 * Render the installed-plugin distribution reported by active
	 * installs (slug, status, install count). Slugs only.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function render_usage_plugins_table() {
		$plugins = $this->stats_usage_data['plugins'] ?? array();
		if ( empty( $plugins['products'] ) ) {
			return;
		}
		$names = array();
		foreach ( $this->stats_usage_data['installs']['products'] ?? array() as $row ) {
			$names[ intval( $row['product_id'] ) ] = '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) );
		}
		?>
		<h4><?php esc_html_e( 'Installed plugins', 'iworks-license-gate' ); ?></h4>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Plugin', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Name', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Installs', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $plugins['products'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $names[ intval( $row['product_id'] ) ] ?? sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?></td>
						<td><code><?php echo esc_html( (string) $row['plugin_slug'] ); ?></code></td>
						<td><?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $row['version'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) $row['status'] ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['installs'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the three count cards.
	 *
	 * @param array $totals Totals array, keyed by card key.
	 * @param array $args   {prefix: string, labels: array} Optional overrides.
	 * @return void
	 */
	private function render_stats_cards( array $totals, array $args = array() ) {
		$prefix = isset( $args['prefix'] ) ? (string) $args['prefix'] : '';
		$keys   = $args['labels'] ?? array(
			'last7'  => __( 'Last 7 days', 'iworks-license-gate' ),
			'last31' => __( 'Last 31 days', 'iworks-license-gate' ),
			'total'  => __( 'Total', 'iworks-license-gate' ),
		);
		?>
		<div class="iwlg-stat-cards">
			<?php foreach ( $keys as $suffix => $label ) : ?>
				<div class="iwlg-stat-card">
					<span class="iwlg-stat-value"><?php echo esc_html( number_format_i18n( intval( $totals[ $prefix . $suffix ] ) ) ); ?></span>
					<span class="iwlg-stat-label"><?php echo esc_html( $label ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Render the per-product license table: active, expired and total
	 * counts per product.
	 *
	 * @return void
	 */
	private function render_license_product_table() {
		if ( empty( $this->stats_license_data['products'] ) ) {
			return;
		}
		?>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Active', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Expired', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Total', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $this->stats_license_data['products'] as $row ) : ?>
					<tr>
						<td><?php echo esc_html( '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['active'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['expired'] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row['total'] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the per-product table for one stats group.
	 *
	 * Product names link to the drill-down list view for that product.
	 *
	 * @param string $prefix Column prefix: '' for downloads, 'updates_' for update requests.
	 * @return void
	 */
	private function render_stats_product_table( string $prefix ) {
		if ( empty( $this->stats_data['products'] ) ) {
			echo '<p>' . esc_html__( 'No data yet.', 'iworks-license-gate' ) . '</p>';
			return;
		}
		$page_url = admin_url( 'admin.php?page=iworks-license-gate-downloads' );
		$type_arg = '' === $prefix ? array() : array( 'type' => 'update' );
		?>
		<table class="widefat striped iwlg-stats-product-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( '7 days', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( '31 days', 'iworks-license-gate' ); ?></th>
					<th class="iwlg-stat-num"><?php esc_html_e( 'Total', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $this->stats_data['products'] as $row ) : ?>
					<tr>
						<td>
							<a href="<?php echo esc_url( add_query_arg( array_merge( array( 'product' => intval( $row['product_id'] ) ), $type_arg ), $page_url ) ); ?>">
								<?php echo esc_html( '' !== (string) $row['name'] ? $row['name'] : sprintf( /* translators: %d: product ID. */ __( 'Unknown product (ID %d)', 'iworks-license-gate' ), intval( $row['product_id'] ) ) ); ?>
							</a>
						</td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row[ $prefix . 'last7' ] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row[ $prefix . 'last31' ] ) ) ); ?></td>
						<td class="iwlg-stat-num"><?php echo esc_html( number_format_i18n( intval( $row[ $prefix . 'total' ] ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Load the downloads list table class.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function require_downloads_list_table() {
		if ( class_exists( 'iworks_license_gate_downloads_list_table' ) ) {
			return;
		}
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-downloads-list-table.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
		}
	}

	/**
	/**
	 * Render the statistics page.
	 *
	 * Default view: dashboard-style meta boxes (draggable, collapsible,
	 * hideable via Screen Options) — Downloads and Update requests, each
	 * with count cards and a per-product table. With ?product=ID: a
	 * WP_List_Table drill-down of the raw log rows for that product,
	 * with type and product filters, per-page screen option and
	 * pagination.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_downloads_page() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'iworks-license-gate' ) );
		}
		$screen    = get_current_screen();
		$screen_id = $screen instanceof WP_Screen ? $screen->id : $this->stats_screen_id;
		if ( empty( $this->stats_data ) ) {
			// Direct render (e.g. server-side checks): prepare the data.
			$this->register_stats_meta_boxes( $screen_id );
		}
		printf(
			'<div class="wrap"><h1 class="wp-heading-inline">%s</h1><hr class="wp-header-end" />',
			esc_html__( 'Statistics', 'iworks-license-gate' )
		);
		if ( $this->stats_product_id > 0 ) {
			$this->render_drill_down();
			echo '</div>';
			return;
		}
		?>
		<div id="dashboard-widgets-wrap">
			<div id="dashboard-widgets" class="metabox-holder">
				<div id="postbox-container-1" class="postbox-container">
					<?php do_meta_boxes( $screen_id, 'normal', '' ); ?>
				</div>
				<div id="postbox-container-2" class="postbox-container">
					<?php do_meta_boxes( $screen_id, 'side', '' ); ?>
				</div>
				<div id="postbox-container-3" class="postbox-container">
					<?php do_meta_boxes( $screen_id, 'column3', '' ); ?>
				</div>
				<div id="postbox-container-4" class="postbox-container">
					<?php do_meta_boxes( $screen_id, 'column4', '' ); ?>
				</div>
			</div>
			<?php
			wp_nonce_field( 'meta-box-order', 'meta-box-order-nonce', false );
			wp_nonce_field( 'closedpostboxes', 'closedpostboxesnonce', false );
			?>
		</div>
		<?php
		echo '</div>';
	}

	/**
	 * Render the single-product drill-down: header, back link and the
	 * download-log list table.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function render_drill_down() {
		$this->require_downloads_list_table();
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		$product_name = '';
		foreach ( $this->stats_data['products'] ?? array() as $row ) {
			if ( intval( $row['product_id'] ) === $this->stats_product_id ) {
				$product_name = (string) $row['name'];
				break;
			}
		}
		if ( '' === $product_name ) {
			foreach ( $this->get_licenses()->get_products() as $product ) {
				if ( intval( $product['id'] ) === $this->stats_product_id ) {
					$product_name = (string) $product['name'];
					break;
				}
			}
		}
		if ( '' === $product_name ) {
			$product_name = sprintf(
				/* translators: %d: product ID. */
				__( 'Unknown product (ID %d)', 'iworks-license-gate' ),
				$this->stats_product_id
			);
		}
		printf(
			'<p class="iwlg-stats-filter">%s — <a href="%s">%s</a></p>',
			sprintf(
				/* translators: %s: product name. */
				esc_html__( 'Product: %s', 'iworks-license-gate' ),
				'<strong>' . esc_html( $product_name ) . '</strong>'
			),
			esc_url( admin_url( 'admin.php?page=iworks-license-gate-downloads' ) ),
			esc_html__( 'All products', 'iworks-license-gate' )
		);
		$table = new iworks_license_gate_downloads_list_table( $this->get_licenses() );
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="iworks-license-gate-downloads" />';
		$table->display();
		echo '</form>';
	}

	/**
	 * Instantiate and prepare the licenses list table.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function prepare_licenses_table() {
		$this->require_list_table();
		new iworks_license_gate_licenses_list_table( $this->get_licenses() );
	}

	/**
	 * Load the licenses list table class.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function require_list_table() {
		if ( class_exists( 'iworks_license_gate_licenses_list_table' ) ) {
			return;
		}
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses-list-table.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
		}
	}

	/**
	 * Render the licenses page.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_licenses_page() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'iworks-license-gate' ) );
		}
		$licenses = $this->get_licenses();
		$view     = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_id  = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Licenses', 'iworks-license-gate' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate&edit=0' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Add license', 'iworks-license-gate' ); ?>
			</a>
			<hr class="wp-header-end" />
			<?php
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only feedback messages.
			$added_key = isset( $_GET['added'] ) ? sanitize_text_field( wp_unslash( $_GET['added'] ) ) : '';
			$error_msg = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
			// phpcs:enable
			if ( '' !== $added_key ) {
				?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					printf(
						/* translators: %s: license key. */
						esc_html__( 'License %s was added.', 'iworks-license-gate' ),
						'<code>' . esc_html( $added_key ) . '</code>'
					);
					?>
				</p></div>
				<?php
			} elseif ( '' !== $error_msg ) {
				?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $error_msg ); ?></p></div>
				<?php
			}
			if ( '' !== $view ) {
				$this->render_license_detail( $licenses, $view );
				return;
			}
			if ( isset( $_GET['edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$this->render_license_form( $licenses, $edit_id );
				return;
			}
			$this->require_list_table();
			$table = new iworks_license_gate_licenses_list_table( $licenses );
			$table->prepare_items();
			$table->views();
			?>
			<form method="get">
				<input type="hidden" name="page" value="iworks-license-gate" />
				<?php
				$table->search_box( __( 'Search licenses', 'iworks-license-gate' ), 'iworks-license-gate' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the add/edit license form.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param int                                 $id       License ID (0 to add).
	 * @return void
	 */
	private function render_license_form( $licenses, int $id ) {
		$license  = $id > 0 ? $licenses->get_license( $id ) : null;
		$products = $licenses->get_products();
		?>
		<?php if ( '' !== (string) $licenses->get_storage_dir() && 0 === strpos( $licenses->get_storage_dir(), untrailingslashit( ABSPATH ) ) ) : ?>
			<div class="notice notice-error"><p>
				<?php esc_html_e( 'Move the update storage directory outside the document root. Packages inside the WordPress root can be downloaded without a license key.', 'iworks-license-gate' ); ?>
			</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'iworks-license-gate-save-license' ); ?>
			<input type="hidden" name="action" value="iworks_license_gate_save_license" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<table class="form-table">
				<?php if ( $license ) : ?>
					<tr>
						<th><?php esc_html_e( 'License key', 'iworks-license-gate' ); ?></th>
						<td><code><?php echo esc_html( $license['license_key'] ); ?></code></td>
					</tr>
					<tr>
						<th><label for="iwl-status"><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></label></th>
						<td>
							<select name="status" id="iwl-status">
								<?php foreach ( iworks_iworks_license_gate_licenses::STATUSES as $status ) : ?>
									<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $license['status'], $status ); ?>><?php echo esc_html( $status ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th><label for="iwl-product"><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></label></th>
					<td>
						<select name="product_id" id="iwl-product" required>
							<option value="0"><?php esc_html_e( '— none —', 'iworks-license-gate' ); ?></option>
							<?php foreach ( $products as $product ) : ?>
								<?php
								$flavor = in_array( $product['flavor'] ?? 'paid', iworks_iworks_license_gate_licenses::FLAVORS, true ) ? $product['flavor'] : 'paid';
								if ( 'free' === $flavor ) {
									continue;
								}
								?>
								<option value="<?php echo esc_attr( $product['id'] ); ?>" <?php selected( $license ? intval( $license['product_id'] ) : 0, intval( $product['id'] ) ); ?>><?php echo esc_html( $product['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th><label for="iwl-email"><?php esc_html_e( 'Owner email', 'iworks-license-gate' ); ?></label></th>
					<td><input type="email" name="owner_email" id="iwl-email" value="<?php echo esc_attr( $license['owner_email'] ?? '' ); ?>" class="regular-text" /></td>
				</tr>
				<tr>
					<th><label for="iwl-expiry"><?php esc_html_e( 'Expiry date', 'iworks-license-gate' ); ?></label></th>
					<td><input type="date" name="expiry_date" id="iwl-expiry" value="<?php echo esc_attr( $license ? substr( $license['expiry_date'], 0, 10 ) : '' ); ?>" required /></td>
				</tr>
				<?php if ( $license ) : ?>
					<tr>
						<th><label for="iwl-site-url"><?php esc_html_e( 'Site URL', 'iworks-license-gate' ); ?></label></th>
						<td>
							<input type="url" name="site_url" id="iwl-site-url" value="<?php echo esc_attr( $license['site_url'] ); ?>" class="regular-text" placeholder="https://example.com" />
							<p class="description"><?php esc_html_e( 'The site this license is activated on. Cleared when the license is not bound to any site.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Registered', 'iworks-license-gate' ); ?></th>
						<td>
							<?php
							if ( '' !== (string) ( $license['registered_at'] ?? '' ) ) {
								echo esc_html( $license['registered_at'] );
								$reg = json_decode( (string) ( $license['registered_data'] ?? '' ), true );
								if ( is_array( $reg ) && '' !== (string) ( $reg['ip'] ?? '' ) ) {
									echo ' — ' . esc_html( $reg['ip'] );
								}
								if ( is_array( $reg ) && '' !== (string) ( $reg['browser'] ?? '' ) ) {
									echo '<br />' . esc_html( $reg['browser'] );
								}
							} else {
								echo '—';
							}
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Created', 'iworks-license-gate' ); ?></th>
						<td><?php echo esc_html( $license['created_at'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Last updated', 'iworks-license-gate' ); ?></th>
						<td><?php echo esc_html( $license['updated_at'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Activations', 'iworks-license-gate' ); ?></th>
						<td><?php echo esc_html( (string) $licenses->count_activations( intval( $license['id'] ) ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Owner user ID', 'iworks-license-gate' ); ?></th>
						<td><?php echo esc_html( $license['user_id'] > 0 ? $license['user_id'] : '—' ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Reminders sent', 'iworks-license-gate' ); ?></th>
						<td><?php echo esc_html( $license['reminders_sent'] ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Payment reference', 'iworks-license-gate' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $license['payment_reference'] ? $license['payment_reference'] : '—' ); ?></code></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Subscription ID', 'iworks-license-gate' ); ?></th>
						<td><code><?php echo esc_html( '' !== (string) $license['subscription_id'] ? $license['subscription_id'] : '—' ); ?></code></td>
					</tr>
				<?php endif; ?>
			</table>
			<?php submit_button( $license ? __( 'Save license', 'iworks-license-gate' ) : __( 'Create license', 'iworks-license-gate' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render a single license with activations.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param string                              $license_key License key.
	 * @return void
	 */
	private function render_license_detail( $licenses, string $license_key ) {
		$license = $licenses->get_license_by_key( $license_key );
		if ( ! $license ) {
			printf( '<p>%s</p>', esc_html__( 'License not found.', 'iworks-license-gate' ) );
			return;
		}
		$product = $licenses->get_product( intval( $license['product_id'] ) );
		?>
		<p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate' ) ); ?>"><?php esc_html_e( '&larr; Back to licenses', 'iworks-license-gate' ); ?></a>
		</p>
		<table class="widefat striped" style="max-width:600px">
			<tbody>
				<tr><th><?php esc_html_e( 'Key', 'iworks-license-gate' ); ?></th><td><code><?php echo esc_html( $license['license_key'] ); ?></code></td></tr>
				<tr><th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $license['status'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $product ? $product['name'] : '—' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Owner', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $license['owner_email'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th><td><?php echo '' !== (string) $license['site_url'] ? '<a href="' . esc_url( $license['site_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $license['site_url'] ) . '</a>' : '—'; ?></td></tr>
				<tr><th><?php esc_html_e( 'Expiry', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $license['expiry_date'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Activations', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( (string) $licenses->count_activations( intval( $license['id'] ) ) ); ?></td></tr>
			</tbody>
		</table>
		<h2><?php esc_html_e( 'Activated sites', 'iworks-license-gate' ); ?></h2>
		<table class="widefat striped" style="max-width:800px">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Registered', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Token', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Last check', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'IP', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Browser', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $licenses->get_activations( intval( $license['id'] ) ) as $item ) : ?>
					<?php $reg = json_decode( (string) ( $item['registered_data'] ?? '' ), true ); ?>
					<tr>
						<td><?php echo esc_html( $item['site_url'] ); ?></td>
						<td><?php echo esc_html( '' !== (string) $item['registered_at'] ? $item['registered_at'] : '—' ); ?></td>
						<td><code><?php echo esc_html( substr( $item['token'], 0, 8 ) ); ?>…</code></td>
						<td><?php echo esc_html( $item['status'] ); ?></td>
						<td><?php echo esc_html( (string) $item['last_check'] ); ?></td>
						<td><?php echo esc_html( is_array( $reg ) && '' !== (string) ( $reg['ip'] ?? '' ) ? $reg['ip'] : '—' ); ?></td>
						<td><?php echo esc_html( is_array( $reg ) && '' !== (string) ( $reg['browser'] ?? '' ) ? $reg['browser'] : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the products page.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_products_page() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'iworks-license-gate' ) );
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$edit_id = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( null !== $edit_id || isset( $_GET['add'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->render_product_form( $licenses, $edit_id ?? 0 );
			return;
		}
		$delete_id = isset( $_GET['delete'] ) ? absint( wp_unslash( $_GET['delete'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $delete_id > 0 && check_admin_referer( 'iworks-license-gate-delete-product' ) ) {
			$licenses->delete_product( $delete_id );
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Products', 'iworks-license-gate' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate-products&add=1' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Add product', 'iworks-license-gate' ); ?>
			</a>
			<hr class="wp-header-end" />
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Slug', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Type', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Flavor', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Current version', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Published', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Description', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Payment Form', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'iworks-license-gate' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $licenses->get_products() as $product ) : ?>
						<tr>
							<td><?php echo esc_html( $product['name'] ); ?></td>
							<td><code><?php echo esc_html( $product['slug'] ); ?></code></td>
							<td><?php echo esc_html( $product['type'] ?? 'plugin' ); ?></td>
							<td>
								<?php
								$flavor = in_array( $product['flavor'] ?? 'paid', iworks_iworks_license_gate_licenses::FLAVORS, true ) ? $product['flavor'] : 'paid';
								printf(
									'<span class="iwlg-flavor iwlg-flavor-%1$s">%2$s</span>',
									esc_attr( $flavor ),
									esc_html( $flavor )
								);
								?>
							</td>
							<?php
							$latest = $licenses->get_latest_published_version( intval( $product['id'] ) );
							?>
							<td><?php echo esc_html( $latest ? (string) $latest['version'] : '—' ); ?></td>
							<td><?php echo esc_html( $latest ? (string) $latest['publish_date'] : '—' ); ?></td>
							<td>
								<?php
								if ( ! empty( $product['post_id'] ) && get_post( intval( $product['post_id'] ) ) ) {
									printf(
										'<a href="%1$s">%2$s</a>',
										esc_url( (string) get_edit_post_link( intval( $product['post_id'] ) ) ),
										esc_html( get_the_title( intval( $product['post_id'] ) ) )
									);
								} else {
									echo '—';
								}
								?>
							</td>
							<td>
								<?php
								if ( ! empty( $product['simpay_form_id'] ) && get_post( intval( $product['simpay_form_id'] ) ) ) {
									printf(
										'<a href="%1$s">%2$s</a>',
										esc_url( (string) get_edit_post_link( intval( $product['simpay_form_id'] ) ) ),
										esc_html( get_the_title( intval( $product['simpay_form_id'] ) ) )
									);
								} else {
									echo '—';
								}
								?>
							</td>
							<td>
								<?php
								$path = $licenses->get_product_file_path( $product );
								if ( is_wp_error( $path ) ) {
									echo '—';
								} elseif ( is_file( $path ) && is_readable( $path ) ) {
									echo '<span style="color:#00a32a;">✔</span> <code>' . esc_html( basename( $path ) ) . '</code>';
								} else {
									echo '<span style="color:#d63638;">⚠</span> <code>' . esc_html( basename( $path ) ) . '</code>';
								}
								?>
							</td>
							<td>
								<button type="button" class="button-link iwlg-product-preview" data-id="<?php echo esc_attr( $product['id'] ); ?>"><?php esc_html_e( 'Preview', 'iworks-license-gate' ); ?></button> |
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product['id'] ) ); ?>"><?php esc_html_e( 'Edit', 'iworks-license-gate' ); ?></a> |
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=iworks-license-gate-products&delete=' . $product['id'] ), 'iworks-license-gate-delete-product' ) ); ?>"><?php esc_html_e( 'Delete', 'iworks-license-gate' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			wp_enqueue_script( 'wp-util' );
			?>
			<script type="text/template" id="tmpl-iwlg-product-preview">
				<div class="iwlg-modal-overlay" role="presentation"></div>
				<div class="iwlg-modal iwlg-product-preview-modal" role="dialog" aria-modal="true" aria-labelledby="iwlg-product-preview-title">
					<h2 id="iwlg-product-preview-title">{{ data.name }} <code>{{ data.slug }}</code></h2>
					<table class="form-table">
						<tr><th><?php esc_html_e( 'Type', 'iworks-license-gate' ); ?></th><td>{{ data.type }}</td></tr>
						<tr><th><?php esc_html_e( 'Current version', 'iworks-license-gate' ); ?></th><td>{{ data.version }} <span class="description">({{ data.lastUpdate }})</span></td></tr>
						<tr><th><?php esc_html_e( 'Description', 'iworks-license-gate' ); ?></th><td>{{{ data.post }}}</td></tr>
						<tr><th><?php esc_html_e( 'Changelog page', 'iworks-license-gate' ); ?></th><td>{{{ data.changelogPage }}}</td></tr>
						<tr><th><?php esc_html_e( 'Payment Form', 'iworks-license-gate' ); ?></th><td>{{ data.paymentForm }}</td></tr>
						<tr><th><?php esc_html_e( 'Prices', 'iworks-license-gate' ); ?></th><td>{{{ data.prices }}}</td></tr>
						<tr><th><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th><td>{{ data.package }}</td></tr>
						<tr><th><?php esc_html_e( 'Changelog URL', 'iworks-license-gate' ); ?></th><td>{{{ data.changelogUrl }}}</td></tr>
						<tr><th><?php esc_html_e( 'API URL', 'iworks-license-gate' ); ?></th><td>{{{ data.apiUrl }}} <button type="button" class="button-link iwlg-copy-url" data-copy="{{ data.apiUrlRaw }}" aria-label="<?php esc_attr_e( 'Copy to clipboard', 'iworks-license-gate' ); ?>"><span class="dashicons dashicons-clipboard" aria-hidden="true"></span></button></td></tr>
						<tr><th><?php esc_html_e( 'Versions', 'iworks-license-gate' ); ?></th><td>{{ data.versions }}</td></tr>
					</table>
					<p class="submit">
						<button type="button" class="button iwlg-modal-cancel"><?php esc_html_e( 'Close', 'iworks-license-gate' ); ?></button>
						<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate-products&edit=' ) ); ?>{{ data.id }}"><?php esc_html_e( 'Edit product', 'iworks-license-gate' ); ?></a>
					</p>
				</div>
			</script>
			<script>
			(function() {
				function closeModal() {
					var wrap = document.querySelector('.iwlg-modal-wrap');
					if (wrap) { wrap.remove(); }
				}
				document.querySelectorAll('.iwlg-product-preview').forEach(function(button) {
					button.addEventListener('click', function() {
						button.disabled = true;
						wp.ajax.post('iwlg_product_preview', { id: button.dataset.id, nonce: <?php echo wp_json_encode( wp_create_nonce( 'iwlg-product-preview' ) ); ?> }).done(function(response) {
							button.disabled = false;
							closeModal();
							var wrap = document.createElement('div');
							wrap.className = 'iwlg-modal-wrap';
							wrap.innerHTML = wp.template('iwlg-product-preview')(response);
							document.body.appendChild(wrap);
							wrap.querySelector('.iwlg-modal-cancel').addEventListener('click', closeModal);
							wrap.querySelector('.iwlg-modal-overlay').addEventListener('click', closeModal);
							var copyButton = wrap.querySelector('.iwlg-copy-url');
							if (copyButton) {
								copyButton.addEventListener('click', function() {
									navigator.clipboard.writeText(copyButton.dataset.copy).then(function() {
										var icon = copyButton.querySelector('.dashicons');
										icon.className = 'dashicons dashicons-yes';
										setTimeout(function() {
											icon.className = 'dashicons dashicons-clipboard';
										}, 1500);
									});
								});
							}
						}).fail(function(message) {
							button.disabled = false;
							window.alert(message);
						});
					});
				});
				document.addEventListener('keydown', function(e) {
					if ('Escape' === e.key) { closeModal(); }
				});
			})();
			</script>
		</div>
		<?php
	}

	/**
	 * Render the add/edit product form.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param int                                 $id       Product ID (0 to add).
	 * @return void
	 */
	private function render_product_form( $licenses, int $id ) {
		$product = $id > 0 ? $licenses->get_product( $id ) : null;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only feedback messages.
		$product_msg   = isset( $_GET['product-msg'] ) ? sanitize_key( wp_unslash( $_GET['product-msg'] ) ) : '';
		$product_error = isset( $_GET['product-error'] ) ? sanitize_text_field( wp_unslash( $_GET['product-error'] ) ) : '';
		// phpcs:enable
		?>
		<div class="wrap">
			<h1><?php echo $id > 0 ? esc_html__( 'Edit product', 'iworks-license-gate' ) : esc_html__( 'Add product', 'iworks-license-gate' ); ?></h1>
			<?php if ( 'saved' === $product_msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product was saved.', 'iworks-license-gate' ); ?></p></div>
			<?php elseif ( '' !== $product_error ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $product_error ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'iworks-license-gate-save-product' ); ?>
				<input type="hidden" name="action" value="iworks_license_gate_save_product" />
				<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
				<table class="form-table">
					<tr>
						<th><label for="iwp-name"><?php esc_html_e( 'Name', 'iworks-license-gate' ); ?></label></th>
						<td><input type="text" name="name" id="iwp-name" value="<?php echo esc_attr( $product['name'] ?? '' ); ?>" class="regular-text" required /></td>
					</tr>
					<tr>
						<th><label for="iwp-name-free"><?php esc_html_e( 'Free flavor name', 'iworks-license-gate' ); ?></label></th>
						<td>
							<input type="text" name="name_free" id="iwp-name-free" value="<?php echo esc_attr( (string) ( $product['name_free'] ?? '' ) ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Shown on portal download rows for the free package; e.g. "Omnibus" when the product name is "Omnibus Pro". Leave empty to use the name.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-slug"><?php esc_html_e( 'Slug', 'iworks-license-gate' ); ?></label></th>
						<td>
							<?php $existing_slug = (string) ( $product['slug'] ?? '' ); ?>
							<input type="text" name="slug" id="iwp-slug" value="<?php echo esc_attr( $existing_slug ); ?>" class="regular-text" autocomplete="off" data-iwlg-auto-slug="<?php echo esc_attr( $existing_slug ); ?>" <?php echo '' === $existing_slug ? '' : 'required'; ?> />
							<p class="description"><?php esc_html_e( 'Leave empty to build it from the name: lower case, non-alphanumeric characters become one dash.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-type"><?php esc_html_e( 'Type', 'iworks-license-gate' ); ?></label></th>
						<td>
							<select name="type" id="iwp-type">
								<?php foreach ( iworks_iworks_license_gate_licenses::PRODUCT_TYPES as $product_type ) : ?>
									<option value="<?php echo esc_attr( $product_type ); ?>" <?php selected( $product['type'] ?? 'plugin', $product_type ); ?>><?php echo esc_html( ucfirst( $product_type ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Flavor', 'iworks-license-gate' ); ?></th>
						<td>
							<?php foreach ( iworks_iworks_license_gate_licenses::FLAVORS as $flavor ) : ?>
								<label style="margin-right:1em;">
									<input type="radio" name="flavor" value="<?php echo esc_attr( $flavor ); ?>" <?php checked( $product['flavor'] ?? 'paid', $flavor ); ?> />
									<?php echo esc_html( ucfirst( $flavor ) ); ?>
								</label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Description', 'iworks-license-gate' ); ?></th>
						<td>
							<textarea name="description" rows="3" class="large-text"><?php echo esc_textarea( (string) ( $product['description'] ?? '' ) ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The public plugin API shows this value. The package main file header gives it when the field is empty.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Author', 'iworks-license-gate' ); ?></th>
						<td>
							<input type="text" name="author" value="<?php echo esc_attr( (string) ( $product['author'] ?? '' ) ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'The package main file header gives it when the field is empty.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Requires', 'iworks-license-gate' ); ?></th>
						<td>
							<input type="text" name="requires" value="<?php echo esc_attr( (string) ( $product['requires'] ?? '' ) ); ?>" class="regular-text" placeholder="6.0" style="width:6em;" />
							<label style="margin-left:1em;"><?php esc_html_e( 'PHP', 'iworks-license-gate' ); ?>
								<input type="text" name="requires_php" value="<?php echo esc_attr( (string) ( $product['requires_php'] ?? '' ) ); ?>" placeholder="7.4" style="width:6em;" />
							</label>
							<p class="description"><?php esc_html_e( 'Minimum WordPress and PHP versions. The package main file header gives them when the fields are empty.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr class="iwlg-has-free-row">
						<th><?php esc_html_e( 'Free version', 'iworks-license-gate' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="has_free" value="1" <?php checked( ! empty( $product['has_free'] ) ); ?> />
								<?php esc_html_e( 'Publish a free version. The server serves it when the license check fails.', 'iworks-license-gate' ); ?>
							</label>
						</td>
					</tr>
					<tr class="iwlg-free-package-row">
						<th><?php esc_html_e( 'Free Package', 'iworks-license-gate' ); ?></th>
						<td>
							<?php
							$free_storage = $licenses->get_storage_dir();
							if ( '' !== $free_storage ) {
								$free_hint           = is_array( $product ) ? $product : array(
									'type' => sanitize_key( wp_unslash( $_POST['type'] ?? 'plugin' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only form hint.
									'slug' => sanitize_key( wp_unslash( $_POST['slug'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
								);
								$free_hint['flavor'] = 'free';
								$free_path           = $licenses->get_product_file_path( $free_hint );
								if ( ! is_wp_error( $free_path ) ) {
									printf(
										'<p><code>%s</code>%s</p>',
										esc_html( $free_path ),
										( is_file( $free_path ) && is_readable( $free_path ) ) ? '' : ' <span style="color:#d63638;">' . esc_html__( '(file not found)', 'iworks-license-gate' ) . '</span>'
									);
								}
								?>
								<p class="description">
									<?php
									printf(
										/* translators: 1: storage directory */
										esc_html__( 'Upload the free ZIP to this path. The path is <storage>/<slug>/free/<slug>.<version>.zip inside the storage directory (%1$s).', 'iworks-license-gate' ),
										'<code>' . esc_html( $free_storage ) . '</code>'
									);
									?>
								</p>
								<?php
							} else {
								echo '<p class="description">' . esc_html__( 'Configure the storage directory on the settings page first.', 'iworks-license-gate' ) . '</p>';
							}
							?>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th>
						<td>
							<?php
							$storage = $licenses->get_storage_dir();
							if ( '' !== $storage ) {
								$hint_product = is_array( $product ) ? $product : array(
									'type' => sanitize_key( wp_unslash( $_POST['type'] ?? 'plugin' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only form hint.
									'slug' => sanitize_key( wp_unslash( $_POST['slug'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
								);
								$path         = $licenses->get_product_file_path( $hint_product );
								if ( ! is_wp_error( $path ) ) {
									printf(
										'<p><code>%s</code>%s</p>',
										esc_html( $path ),
										( is_file( $path ) && is_readable( $path ) ) ? '' : ' <span style="color:#d63638;">' . esc_html__( '(file not found)', 'iworks-license-gate' ) . '</span>'
									);
								}
								?>
								<p class="description">
									<?php
									printf(
										/* translators: 1: product flavor, 2: storage directory */
										esc_html__( 'Upload the ZIP to this path. The path is <storage>/<slug>/%1$s/<slug>.<version>.zip inside the storage directory (%2$s).', 'iworks-license-gate' ),
										esc_html( (string) ( $product['flavor'] ?? 'paid' ) ),
										'<code>' . esc_html( $storage ) . '</code>'
									);
									?>
								</p>
								<?php
							} else {
								echo '<p class="description">' . esc_html__( 'Configure the storage directory on the settings page first.', 'iworks-license-gate' ) . '</p>';
							}
							?>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-description"><?php esc_html_e( 'Description', 'iworks-license-gate' ); ?></label></th>
						<td>
							<?php $posts = $licenses->get_available_description_posts( $id ); ?>
							<select name="post_id" id="iwp-description">
								<option value="0"><?php esc_html_e( '— none —', 'iworks-license-gate' ); ?></option>
								<?php foreach ( $posts as $desc_post ) : ?>
									<option value="<?php echo esc_attr( $desc_post['ID'] ); ?>" <?php selected( intval( $product['post_id'] ?? 0 ), intval( $desc_post['ID'] ) ); ?>>
										<?php
										echo esc_html(
											trim(
												(string) $desc_post['post_title'] . ( 'publish' !== $desc_post['post_status'] ? ' (' . $desc_post['post_status'] . ')' : '' )
											)
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'Attach a product description written in the block editor. Each description can be used by one product only. Published and draft descriptions that are not attached yet are listed.', 'iworks-license-gate' ); ?>
								<?php
								printf(
									' <a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
									esc_url( admin_url( 'post-new.php?post_type=iworks_license_gate_product' ) ),
									esc_html__( 'Write a new description', 'iworks-license-gate' )
								);
								?>
							</p>
						</td>
					</tr>
					<?php if ( post_type_exists( 'simple-pay' ) ) : ?>
					<tr>
						<th><label for="iwp-payment-form"><?php esc_html_e( 'Payment Form', 'iworks-license-gate' ); ?></label></th>
						<td>
							<?php $forms = $licenses->get_available_payment_forms( $id ); ?>
							<select name="simpay_form_id" id="iwp-payment-form">
								<option value="0"><?php esc_html_e( '— none —', 'iworks-license-gate' ); ?></option>
								<?php foreach ( $forms as $form ) : ?>
									<option value="<?php echo esc_attr( $form['ID'] ); ?>" <?php selected( intval( $product['simpay_form_id'] ?? 0 ), intval( $form['ID'] ) ); ?>>
										<?php
										echo esc_html(
											trim( (string) $form['post_title'] ) !== '' ? trim( (string) $form['post_title'] ) : sprintf( /* translators: %d: form ID */ __( 'Form #%d', 'iworks-license-gate' ), intval( $form['ID'] ) )
										);
										?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">
								<?php esc_html_e( 'Attach the WP Simple Pay payment form used to buy this product. Purchases made with an attached form automatically create a license for this product. Each form can be used by one product only.', 'iworks-license-gate' ); ?>
								<?php
								printf(
									' <a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
									esc_url( admin_url( 'post-new.php?post_type=simple-pay' ) ),
									esc_html__( 'Create a new payment form', 'iworks-license-gate' )
								);
								?>
							</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th><label for="iwp-logo"><?php esc_html_e( 'Logo', 'iworks-license-gate' ); ?></label></th>
						<td class="iwlg-media-field" data-name="logo_id">
							<input type="hidden" name="logo_id" id="iwp-logo" value="<?php echo esc_attr( (string) intval( $product['logo_id'] ?? 0 ) ); ?>" />
							<p class="iwlg-media-preview">
							<?php
							$logo_id = intval( $product['logo_id'] ?? 0 );
							if ( 0 < $logo_id ) {
								echo wp_get_attachment_image( $logo_id, array( 120, 90 ), false, array( 'class' => 'iwlg-media-thumb' ) );
							}
							?>
							</p>
							<button type="button" class="button iwlg-media-select"><?php esc_html_e( 'Select Image', 'iworks-license-gate' ); ?></button>
							<button type="button" class="button-link-delete iwlg-media-remove" <?php echo 0 < $logo_id ? '' : 'style="display:none;"'; ?>><?php esc_html_e( 'Remove', 'iworks-license-gate' ); ?></button>
							<p class="description"><?php esc_html_e( 'Product logo, used as the main image of the product structured data.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Screenshots', 'iworks-license-gate' ); ?></th>
						<td class="iwlg-screenshots-field">
							<div class="iwlg-screenshots-list">
								<?php foreach ( $licenses->get_product_screenshots( is_array( $product ) ? $product : array() ) as $screenshot_id ) : ?>
								<div class="iwlg-screenshot">
									<input type="hidden" name="screenshots[]" value="<?php echo esc_attr( (string) $screenshot_id ); ?>" />
									<?php echo wp_get_attachment_image( $screenshot_id, array( 120, 90 ), false, array( 'class' => 'iwlg-media-thumb' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<button type="button" class="button-link-delete iwlg-screenshot-remove"><?php esc_html_e( 'Remove', 'iworks-license-gate' ); ?></button>
								</div>
								<?php endforeach; ?>
							</div>
							<p>
								<button type="button" class="button iwlg-screenshot-add"><?php esc_html_e( 'Add screenshot', 'iworks-license-gate' ); ?></button>
							</p>
							<p class="description"><?php esc_html_e( 'Product screenshots, added to the product structured data as image gallery entries.', 'iworks-license-gate' ); ?></p>
							<script type="text/html" class="iwlg-screenshot-tpl">
								<div class="iwlg-screenshot">
									<input type="hidden" name="screenshots[]" value="" />
									<img class="iwlg-media-thumb" alt="" />
									<button type="button" class="button-link-delete iwlg-screenshot-remove"><?php esc_html_e( 'Remove', 'iworks-license-gate' ); ?></button>
								</div>
							</script>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-price-amount-0"><?php esc_html_e( 'Price', 'iworks-license-gate' ); ?></label></th>
						<td class="iwlg-prices-field">
							<?php
							$price_rows = $this->get_price_rows_configured( is_array( $product ) ? $product : array() );
							$rates_data = $this->get_rates_snapshot();
							?>
							<div class="iwlg-prices-list" data-base="<?php echo esc_attr( $rates_data['base'] ); ?>" data-rates="<?php echo esc_attr( wp_json_encode( $rates_data['rates'] ) ); ?>">
								<?php foreach ( $price_rows as $price_index => $price_row ) : ?>
								<div class="iwlg-price-row<?php echo $price_row['locked'] ? ' iwlg-price-stale' : ''; ?>" data-currency="<?php echo esc_attr( $price_row['currency'] ); ?>"<?php echo isset( $price_row['rate'] ) && $price_row['rate'] > 0 ? ' data-rate="' . esc_attr( (string) $price_row['rate'] ) . '"' : ''; ?>>
									<input type="text" name="price_amount[]" id="iwp-price-amount-<?php echo esc_attr( (string) $price_index ); ?>" class="small-text iwlg-price-amount" value="<?php echo esc_attr( (string) $price_row['amount'] ); ?>" inputmode="decimal" placeholder="199.00"<?php echo $price_row['locked'] ? ' readonly' : ''; ?> />
									<input type="hidden" name="price_currency[]" value="<?php echo esc_attr( $price_row['currency'] ); ?>" />
									<code class="iwlg-price-code"><?php echo esc_html( $price_row['currency'] ); ?></code>
									<span class="iwlg-price-estimate" aria-live="polite"></span>
									<?php if ( $price_row['locked'] ) : ?>
									<span class="description"><?php esc_html_e( 'currency no longer configured', 'iworks-license-gate' ); ?></span>
									<button type="button" class="button-link-delete iwlg-price-remove"><?php esc_html_e( 'Remove', 'iworks-license-gate' ); ?></button>
									<?php endif; ?>
								</div>
								<?php endforeach; ?>
							</div>
							<p class="description">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: URL to the Currencies settings tab. */
										__( 'Prices per currency, shown in the product structured data. Used only when no payment form is selected. To add a new currency, go to <a href="%s">Settings → Currencies</a>.', 'iworks-license-gate' ),
										esc_url( admin_url( 'admin.php?page=iworks_lg_index' ) )
									)
								);
								?>
							</p>
							<script>
							(function(){
								var list=document.querySelector('.iwlg-prices-list');
								if(!list||list.dataset.bound){return}
								list.dataset.bound=1;
								var base=list.dataset.base||'';
								var rates={};
								try{rates=JSON.parse(list.dataset.rates||'{}')}catch(e){}
								list.querySelectorAll('.iwlg-price-row .iwlg-price-remove').forEach(function(b){
									b.addEventListener('click',function(e){e.preventDefault();b.closest('.iwlg-price-row').remove();});
								});
								list.querySelectorAll('.iwlg-price-row').forEach(function(row){
									var cur=row.dataset.currency;
									var rate=rates[cur]?parseFloat(rates[cur]):NaN;
									var input=row.querySelector('.iwlg-price-amount');
									var est=row.querySelector('.iwlg-price-estimate');
									if(!input||!est||!isFinite(rate)||rate<=0){return}
									function upd(){
										var v=parseFloat(String(input.value).replace(',','.'));
										est.textContent=(isFinite(v)&&v>0)?'≈ '+(v/rate).toFixed(2)+' '+base:'';
									}
									input.addEventListener('input',upd);
									upd();
								});
							})();
							</script>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-changelog-page"><?php esc_html_e( 'Changelog page', 'iworks-license-gate' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'id'                => 'iwp-changelog-page',
									'name'              => 'changelog_page',
									'show_option_none'  => esc_html__( '— select a page —', 'iworks-license-gate' ),
									'option_none_value' => '0',
									'selected'          => intval( $product['changelog_page_id'] ?? 0 ),
									'post_status'       => array( 'publish', 'private' ),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Pick a WordPress page where the cached changelog is displayed. The page does not change the Changelog URL. The URL stays a separate file.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr id="changelog-row">
						<th><label for="iwp-changelog-url"><?php esc_html_e( 'Changelog URL', 'iworks-license-gate' ); ?></label></th>
						<td>
							<input type="url" name="changelog_url" id="iwp-changelog-url" value="<?php echo esc_attr( $product['changelog_url'] ?? '' ); ?>" class="large-text code" placeholder="https://example.com/CHANGELOG.md" />
							<p>
								<button type="button" id="iwp-fetch-changelog" class="button" data-nonce="<?php echo esc_attr( wp_create_nonce( 'iwlg-fetch-changelog' ) ); ?>"><?php esc_html_e( 'Fetch', 'iworks-license-gate' ); ?></button>
								<span class="description" style="display:inline-block;"><?php esc_html_e( 'Fetch the file now and put its content in the textarea below.', 'iworks-license-gate' ); ?></span>
								<span id="iwp-fetch-changelog-msg" class="description" style="display:none;"></span>
							</p>
							<p class="description"><?php esc_html_e( 'Enter the URL of a separate changelog file (raw markdown). The plugin fetches the file when you save, and it refreshes the content once a day. The plugin converts GitHub blob URLs to raw URLs automatically. Leave empty to write the changelog manually below.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-changelog"><?php esc_html_e( 'Changelog', 'iworks-license-gate' ); ?></label></th>
						<td><textarea name="changelog" id="iwp-changelog" rows="6" class="large-text"><?php echo esc_textarea( $product['changelog'] ?? '' ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The plugin uses this field as-is when no Changelog URL is set. With a URL set, it shows the cached changelog.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php wp_enqueue_script( 'wp-util' ); ?>
			<script>
			(function() {
				var button = document.getElementById('iwp-fetch-changelog');
				if (!button) { return; }
				var msg = document.getElementById('iwp-fetch-changelog-msg');
				var label = button.textContent;
				function showMsg(text) {
					msg.textContent = text;
					msg.style.display = 'inline-block';
				}
				button.addEventListener('click', function() {
					var url = document.getElementById('iwp-changelog-url').value;
					if (!url) {
						showMsg(<?php echo wp_json_encode( __( 'Enter a changelog URL first.', 'iworks-license-gate' ) ); ?>);
						return;
					}
					button.disabled = true;
					msg.style.display = 'none';
					button.textContent = <?php echo wp_json_encode( __( 'Fetching…', 'iworks-license-gate' ) ); ?>;
					wp.ajax.post('iwlg_fetch_changelog', {
						url: url,
						nonce: button.dataset.nonce
					}).done(function(response) {
						document.getElementById('iwp-changelog').value = response.changelog;
						showMsg(<?php echo wp_json_encode( __( 'Changelog fetched. Click "Save" to store it.', 'iworks-license-gate' ) ); ?>);
					}).fail(function(message) {
						showMsg(message);
					}).always(function() {
						button.disabled = false;
						button.textContent = label;
					});
				});
			})();
			</script>
			<?php
			if ( $id > 0 ) {
				$this->render_product_versions( $licenses, $id );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Versions CRUD section at the bottom of the product edit screen.
	 *
	 * Lists all versions of the product (newest first) and provides
	 * add / edit / delete handling.
	 *
	 * @since 1.0.0
	 *
	 * @param object $licenses Licenses service.
	 * @param int    $product_id Product ID.
	 * @return void
	 */
	private function render_product_versions( $licenses, int $product_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only feedback messages.
		$msg       = isset( $_GET['ver-msg'] ) ? sanitize_key( wp_unslash( $_GET['ver-msg'] ) ) : '';
		$ver_error = isset( $_GET['ver-error'] ) ? sanitize_text_field( wp_unslash( $_GET['ver-error'] ) ) : '';
		// phpcs:enable
		$versions = $licenses->get_product_versions( $product_id );
		if ( in_array( $msg, array( 'added', 'updated', 'deleted' ), true ) || 0 === strpos( (string) $msg, 'imported_' ) ) {
			$messages = array(
				'added'   => __( 'Version was added.', 'iworks-license-gate' ),
				'updated' => __( 'Version was updated.', 'iworks-license-gate' ),
				'deleted' => __( 'Version was deleted.', 'iworks-license-gate' ),
			);
			$text     = $messages[ $msg ] ?? '';
			if ( 0 === strpos( (string) $msg, 'imported_' ) ) {
				$parts = explode( '_', (string) $msg );
				$text  = sprintf(
					/* translators: 1: number of imported versions, 2: number of updated versions. */
					_n(
						'Imported %1$s version from the changelog (%2$s updated).',
						'Imported %1$s versions from the changelog (%2$s updated).',
						intval( $parts[1] ),
						'iworks-license-gate'
					),
					intval( $parts[1] ?? 0 ),
					intval( $parts[2] ?? 0 )
				);
			}
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $text ) );
		} elseif ( '' !== $ver_error ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $ver_error ) );
		}
		?>
		<hr id="versions" />
		<h2><?php esc_html_e( 'Versions', 'iworks-license-gate' ); ?>
			<a class="button button-secondary" style="vertical-align:middle;" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iworks_license_gate_import_versions&product_id=' . $product_id ), 'iworks-license-gate-import-versions' ) ); ?>" onclick="return confirm('<?php esc_attr_e( 'Import versions from the changelog?', 'iworks-license-gate' ); ?>');"><?php esc_html_e( 'Import from changelog', 'iworks-license-gate' ); ?></a>
			<button type="button" class="button button-primary iwlg-version-add" style="vertical-align:middle;"><?php esc_html_e( 'Add version', 'iworks-license-gate' ); ?></button>
		</h2>
		<table class="widefat striped iwlg-versions-table" style="max-width:700px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Publish date', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Price', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $versions ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No versions added yet.', 'iworks-license-gate' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $versions as $row ) : ?>
						<tr>
							<td><code><?php echo esc_html( $row['version'] ); ?></code></td>
							<td><?php echo esc_html( (string) $row['publish_date'] ); ?></td>
							<td><span class="iworks-license-gate-version-status iworks-license-gate-version-status-<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( 'draft' === $row['status'] ? __( 'Draft', 'iworks-license-gate' ) : __( 'Published', 'iworks-license-gate' ) ); ?></span></td>
							<td><?php echo esc_html( 'free' === $row['price_type'] ? __( 'Free', 'iworks-license-gate' ) : __( 'Paid', 'iworks-license-gate' ) ); ?></td>
							<td>
								<button type="button" class="button-link iwlg-version-edit" data-id="<?php echo esc_attr( $row['id'] ); ?>" data-version="<?php echo esc_attr( $row['version'] ); ?>" data-publish-date="<?php echo esc_attr( (string) $row['publish_date'] ); ?>" data-status="<?php echo esc_attr( $row['status'] ); ?>" data-price-type="<?php echo esc_attr( $row['price_type'] ); ?>"><?php esc_html_e( 'Edit', 'iworks-license-gate' ); ?></button>
								|
								<button type="button" class="button-link iwlg-version-delete" data-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iworks_license_gate_delete_product_version&id=' . intval( $row['id'] ) . '&product_id=' . $product_id ), 'iworks-license-gate-delete-product-version-' . $row['id'] ) ); ?>" data-confirm="<?php esc_attr_e( 'Delete this version?', 'iworks-license-gate' ); ?>"><?php esc_html_e( 'Delete', 'iworks-license-gate' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
		$this->render_version_modal( $product_id );
	}

	/**
	 * Modal template and script for versions CRUD (wp.template).
	 *
	 * @since 1.0.0
	 *
	 * @param int $product_id Product ID.
	 * @return void
	 */
	private function render_version_modal( int $product_id ) {
		wp_enqueue_script( 'wp-util' );
		?>
		<script type="text/template" id="tmpl-iwlg-version-modal">
			<div class="iwlg-modal-overlay" role="presentation"></div>
			<div class="iwlg-modal" role="dialog" aria-modal="true" aria-labelledby="iwlg-version-modal-title">
				<h2 id="iwlg-version-modal-title">{{ data.title }}</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'iworks-license-gate-save-product-version' ); ?>
					<input type="hidden" name="action" value="iworks_license_gate_save_product_version" />
					<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>" />
					<input type="hidden" name="id" value="{{ data.id }}" />
					<table class="form-table">
						<tr>
							<th><label for="iwlg-modal-version"><?php esc_html_e( 'Version number', 'iworks-license-gate' ); ?></label></th>
							<td><input type="text" name="version" id="iwlg-modal-version" value="{{ data.version }}" placeholder="1.2.3" required /></td>
						</tr>
						<tr>
							<th><label for="iwlg-modal-date"><?php esc_html_e( 'Publish date', 'iworks-license-gate' ); ?></label></th>
							<td><input type="date" name="publish_date" id="iwlg-modal-date" value="{{ data.publishDate }}" required /></td>
						</tr>
						<tr>
							<th><label for="iwlg-modal-status"><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></label></th>
							<td>
								<select name="status" id="iwlg-modal-status">
									<?php foreach ( iworks_iworks_license_gate_licenses::VERSION_STATUSES as $status ) : ?>
										<option value="<?php echo esc_attr( $status ); ?>"><?php echo esc_html( 'draft' === $status ? __( 'Draft', 'iworks-license-gate' ) : __( 'Published', 'iworks-license-gate' ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Price type', 'iworks-license-gate' ); ?></th>
							<td>
								<?php foreach ( iworks_iworks_license_gate_licenses::VERSION_PRICE_TYPES as $price_type ) : ?>
									<label style="margin-inline-end:1rem;">
										<input type="radio" name="price_type" value="<?php echo esc_attr( $price_type ); ?>" />
										<?php echo esc_html( 'free' === $price_type ? __( 'Free', 'iworks-license-gate' ) : __( 'Paid', 'iworks-license-gate' ) ); ?>
									</label>
								<?php endforeach; ?>
							</td>
						</tr>
					</table>
					<p class="submit">
						<button type="button" class="button iwlg-modal-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
						<button type="submit" class="button button-primary iwlg-modal-submit"></button>
					</p>
				</form>
			</div>
		</script>
		<script>
		(function() {
			var deleteUrl = '';
			function closeModal() {
				var wrap = document.querySelector('.iwlg-modal-wrap');
				if (wrap) { wrap.remove(); }
			}
			function openModal(data) {
				closeModal();
				var wrap = document.createElement('div');
				wrap.className = 'iwlg-modal-wrap';
				wrap.innerHTML = wp.template('iwlg-version-modal')(data);
				document.body.appendChild(wrap);
				var form = wrap.querySelector('form');
				form.querySelector('select[name="status"]').value = data.status;
				var radio = form.querySelector('input[name="price_type"][value="' + data.priceType + '"]');
				if (radio) { radio.checked = true; }
				form.querySelector('.iwlg-modal-submit').textContent = data.submitLabel;
				wrap.querySelector('.iwlg-modal-cancel').addEventListener('click', closeModal);
				wrap.querySelector('.iwlg-modal-overlay').addEventListener('click', closeModal);
				form.querySelector('input[name="version"]').focus();
			}
			document.querySelectorAll('.iwlg-version-add').forEach(function(button) {
				button.addEventListener('click', function() {
					openModal({
						title: <?php echo wp_json_encode( __( 'Add version', 'iworks-license-gate' ) ); ?>,
						id: '',
						version: '',
						publishDate: new Date().toISOString().slice(0, 10),
						status: 'published',
						priceType: 'paid',
						submitLabel: <?php echo wp_json_encode( __( 'Add version', 'iworks-license-gate' ) ); ?>
					});
				});
			});
			document.querySelectorAll('.iwlg-version-edit').forEach(function(button) {
				button.addEventListener('click', function() {
					openModal({
						title: <?php echo wp_json_encode( __( 'Edit version', 'iworks-license-gate' ) ); ?>,
						id: button.dataset.id,
						version: button.dataset.version,
						publishDate: button.dataset.publishDate,
						status: button.dataset.status,
						priceType: button.dataset.priceType,
						submitLabel: <?php echo wp_json_encode( __( 'Update version', 'iworks-license-gate' ) ); ?>
					});
				});
			});
			document.querySelectorAll('.iwlg-version-delete').forEach(function(button) {
				button.addEventListener('click', function() {
					var wrap = document.createElement('div');
					wrap.className = 'iwlg-modal-wrap';
					wrap.innerHTML = '<div class="iwlg-modal-overlay"></div><div class="iwlg-modal" role="alertdialog" aria-modal="true"><h2><?php esc_html_e( 'Delete version', 'iworks-license-gate' ); ?></h2><p>' + button.dataset.confirm.replace(/</g, '&lt;') + '</p><p class="submit"><button type="button" class="button iwlg-modal-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button> <button type="button" class="button button-primary iwlg-modal-ok"><?php esc_html_e( 'Delete', 'iworks-license-gate' ); ?></button></p></div>';
					document.body.appendChild(wrap);
					wrap.querySelector('.iwlg-modal-cancel').addEventListener('click', closeModal);
					wrap.querySelector('.iwlg-modal-overlay').addEventListener('click', closeModal);
					wrap.querySelector('.iwlg-modal-ok').addEventListener('click', function() { location.href = button.dataset.url; });
				});
			});
			document.addEventListener('keydown', function(e) {
				if ('Escape' === e.key) { closeModal(); }
			});
		})();
		</script>
		<?php
	}

	/**
	 * Handle the product version form submission (admin-post).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function save_product_version() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		check_admin_referer( 'iworks-license-gate-save-product-version' );
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$ver_id     = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$result     = $licenses->save_product_version(
			array(
				'id'           => $ver_id,
				'product_id'   => $product_id,
				'version'      => isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '',
				'publish_date' => isset( $_POST['publish_date'] ) ? sanitize_text_field( wp_unslash( $_POST['publish_date'] ) ) : '',
				'status'       => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'published',
				'price_type'   => isset( $_POST['price_type'] ) ? sanitize_key( wp_unslash( $_POST['price_type'] ) ) : 'paid',
			)
		);
		// phpcs:enable
		$redirect = admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product_id . '#versions' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'ver-error', rawurlencode( $result->get_error_message() ), $redirect );
		} else {
			$redirect = add_query_arg( 'ver-msg', $ver_id > 0 ? 'updated' : 'added', $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle the versions import from changelog (admin-post via nonce link).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function import_versions_from_changelog() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		$product_id = isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0;
		check_admin_referer( 'iworks-license-gate-import-versions' );
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$result   = $licenses->import_versions_from_changelog( $product_id );
		$redirect = admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product_id . '#versions' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'ver-error', rawurlencode( $result->get_error_message() ), $redirect );
		} else {
			$redirect = add_query_arg(
				'ver-msg',
				'imported_' . $result['imported'] . '_' . $result['updated'],
				$redirect
			);
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle the product version deletion (admin-post via nonce link).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function delete_product_version() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		$id         = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$product_id = isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0;
		check_admin_referer( 'iworks-license-gate-delete-product-version-' . $id );
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$licenses->delete_product_version( $id );
		wp_safe_redirect(
			add_query_arg(
				'ver-msg',
				'deleted',
				admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product_id . '#versions' )
			)
		);
		exit;
	}

	/**
	 * Zip parallel amount/currency form arrays into price rows.
	 *
	 * @since 1.1.1
	 *
	 * @param array $amounts    Raw amount values (price_amount[]).
	 * @param array $currencies Raw currency values (price_currency[]).
	 * @return array[] Rows of {amount, currency}; further sanitized by
	 *                 licenses::sanitize_product_prices().
	 */
	private function collect_price_rows( array $amounts, array $currencies ): array {
		$rows = array();
		foreach ( array_values( $amounts ) as $index => $amount ) {
			$rows[] = array(
				'amount'   => sanitize_text_field( (string) $amount ),
				'currency' => isset( $currencies[ $index ] ) ? sanitize_text_field( (string) $currencies[ $index ] ) : '',
			);
		}
		return $rows;
	}

	/**
	 * Handle the product form submission (admin-post).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function save_product() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		check_admin_referer( 'iworks-license-gate-save-product' );
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		/**
		 * The Changelog URL points to a separate changelog file; the
		 * page select only marks where the cached changelog is shown.
		 */
		$changelog_page = isset( $_POST['changelog_page'] ) ? absint( wp_unslash( $_POST['changelog_page'] ) ) : 0;
		if ( $changelog_page && ! get_post_status( $changelog_page ) ) {
			$changelog_page = 0;
		}
		$changelog_url = isset( $_POST['changelog_url'] ) ? sanitize_text_field( wp_unslash( $_POST['changelog_url'] ) ) : '';
		$result        = $licenses->save_product(
			array(
				'id'                => isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0,
				'name'              => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'name_free'         => isset( $_POST['name_free'] ) ? sanitize_text_field( wp_unslash( $_POST['name_free'] ) ) : '',
				'slug'              => isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '',
				'type'              => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'plugin',
				'flavor'            => isset( $_POST['flavor'] ) ? sanitize_key( wp_unslash( $_POST['flavor'] ) ) : 'paid',
				'has_free'          => isset( $_POST['has_free'] ),
				'description'       => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
				'author'            => isset( $_POST['author'] ) ? sanitize_text_field( wp_unslash( $_POST['author'] ) ) : '',
				'requires'          => isset( $_POST['requires'] ) ? sanitize_text_field( wp_unslash( $_POST['requires'] ) ) : '',
				'requires_php'      => isset( $_POST['requires_php'] ) ? sanitize_text_field( wp_unslash( $_POST['requires_php'] ) ) : '',
				'changelog_url'     => $changelog_url,
				'changelog'         => isset( $_POST['changelog'] ) ? wp_kses_post( wp_unslash( $_POST['changelog'] ) ) : '',
				'post_id'           => isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0,
				'simpay_form_id'    => isset( $_POST['simpay_form_id'] ) ? absint( wp_unslash( $_POST['simpay_form_id'] ) ) : 0,
				'logo_id'           => isset( $_POST['logo_id'] ) ? absint( wp_unslash( $_POST['logo_id'] ) ) : 0,
				'screenshots'       => isset( $_POST['screenshots'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['screenshots'] ) ) : array(),
				'prices'            => isset( $_POST['price_amount'] ) ? $this->collect_price_rows( (array) wp_unslash( $_POST['price_amount'] ), (array) wp_unslash( $_POST['price_currency'] ?? array() ) ) : array(),
				'changelog_page_id' => $changelog_page,
			)
		);
		$product_id    = is_wp_error( $result ) ? ( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0 ) : intval( $result );
		// phpcs:enable
		$redirect = admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product_id );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'product-error', rawurlencode( $result->get_error_message() ), $redirect );
		} else {
			$redirect = add_query_arg( 'product-msg', 'saved', $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Convert one price row into the base currency. Rows already in
	 * the base currency need no conversion.
	 *
	 * @since 1.2.0
	 *
	 * @param array   $row   Price row of {amount, currency}.
	 * @param array   $to    Target currency → base rate map (base = 1).
	 * @param array[] $rates Raw stored rates.
	 * @param string  $base  Base currency code.
	 * @return string "≈ 200.08 PLN" (escaped) or empty string.
	 */
	private function get_row_conversions_html( array $row, array $to, array $rates, string $base ): string {
		$currency = strtoupper( (string) $row['currency'] );
		if ( $base === $currency ) {
			return '';
		}
		if ( ! isset( $rates[ $currency ] ) || ! is_numeric( $rates[ $currency ] ) || (float) $rates[ $currency ] <= 0 ) {
			return '';
		}
		$amount_in_base = (float) $row['amount'] / (float) $rates[ $currency ];
		return esc_html(
			sprintf(
				'≈ %s %s',
				number_format( round( $amount_in_base, 2 ), 2, '.', '' ),
				$base
			)
		);
	}

	/**
	 * Build the price rows for the product edit form: one row per
	 * configured currency (base first, then the extra currencies),
	 * prefilled with saved prices. A saved price whose currency is
	 * no longer configured is shown as a locked row that can only
	 * be removed.
	 *
	 * @since 1.2.0
	 *
	 * @param array $product Product row (with JSON `prices`).
	 * @return array[] Rows of {currency, amount, locked, rate?}.
	 */
	private function get_price_rows_configured( array $product ): array {
		$saved = array();
		foreach ( $this->get_licenses()->get_product_prices( $product ) as $row ) {
			$saved[ strtoupper( (string) $row['currency'] ) ] = (string) $row['amount'];
		}
		$base   = strtoupper( sanitize_text_field( (string) get_option( 'iworks_lg_rates_base_currency', 'PLN' ) ) );
		$extras = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) get_option( 'iworks_lg_rates_extra_currencies', '' ) ) ) ) as $currency ) {
			$currency = strtoupper( sanitize_text_field( $currency ) );
			if ( preg_match( '/^[A-Z]{3}$/', $currency ) && $base !== $currency && ! in_array( $currency, $extras, true ) ) {
				$extras[] = $currency;
			}
		}
		$rates = (array) ( $this->get_rates_snapshot()['rates'] ?? array() );
		$rows  = array();
		foreach ( array_merge( array( $base ), $extras ) as $currency ) {
			$rows[] = array(
				'currency' => $currency,
				'amount'   => $saved[ $currency ] ?? '',
				'locked'   => false,
				'rate'     => isset( $rates[ $currency ] ) && is_numeric( $rates[ $currency ] ) && (float) $rates[ $currency ] > 0 ? (float) $rates[ $currency ] : null,
			);
		}
		/**
		 * Saved prices in currencies that are no longer configured:
		 * visible but locked, removable only.
		 */
		foreach ( array_keys( $saved ) as $currency ) {
			if ( $currency === $base || in_array( $currency, $extras, true ) ) {
				continue;
			}
			$rows[] = array(
				'currency' => $currency,
				'amount'   => $saved[ $currency ],
				'locked'   => true,
			);
		}
		return $rows;
	}

	/**
	 * The stored exchange-rates snapshot, for the live "estimated
	 * price in base currency" hints. Read-only — no fetch here.
	 *
	 * @since 1.2.0
	 *
	 * @return array{base: string, rates: array} Base code and rates map.
	 */
	private function get_rates_snapshot(): array {
		$data = get_option( 'iworks_license_gate_currency_rates' );
		if ( ! is_array( $data ) || empty( $data['rates'] ) || ! is_array( $data['rates'] ) ) {
			return array(
				'base'  => strtoupper( sanitize_text_field( (string) get_option( 'iworks_lg_rates_base_currency', 'PLN' ) ) ),
				'rates' => array(),
			);
		}
		$rates = array();
		foreach ( $data['rates'] as $currency => $rate ) {
			$currency = strtoupper( sanitize_text_field( (string) $currency ) );
			if ( preg_match( '/^[A-Z]{3}$/', $currency ) && is_numeric( $rate ) && (float) $rate > 0 ) {
				$rates[ $currency ] = round( (float) $rate, 6 );
			}
		}
		return array(
			'base'  => strtoupper( sanitize_text_field( (string) ( $data['base'] ?? 'PLN' ) ) ),
			'rates' => $rates,
		);
	}

	/**
	 * Convert the first entered price into the tracked currencies
	 * that are not entered manually, using the daily exchange rates.
	 *
	 * @since 1.2.0
	 *
	 * @param array[] $rows Price rows of {amount, currency}.
	 * @return array{to: array, rates: array}|null Rate maps or null when
	 *                                              rates are unavailable.
	 */
	private function get_rates_maps( array $rows ) {
		if ( ! class_exists( 'iworks_iworks_license_gate_rates' ) ) {
			$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-rates.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
			}
		}
		if ( ! class_exists( 'iworks_iworks_license_gate_rates' ) ) {
			return null;
		}
		$rates = ( new iworks_iworks_license_gate_rates() )->get_rates();
		if ( ! is_array( $rates ) || empty( $rates['rates'] ) ) {
			return null;
		}
		$raw  = (array) $rates['rates'];
		$base = ( new iworks_iworks_license_gate_rates() )->get_base();
		$to   = array( $base => 1.0 );
		foreach ( $raw as $symbol => $value ) {
			$to[ strtoupper( (string) $symbol ) ] = ( is_numeric( $value ) && (float) $value > 0 ) ? (float) $value : 0.0;
		}
		return array(
			'base'  => $base,
			'to'    => $to,
			'rates' => $raw,
		);
	}

	/**
	 * Build the preview prices cell: a two-column table ("Entered
	 * price" / "Calculated"); the calculated column lists each
	 * entered price converted into the other tracked currencies, in
	 * blue. Without stored rates the entered prices are shown as
	 * plain lines.
	 *
	 * @since 1.2.0
	 *
	 * @param array[] $rows Price rows of {amount, currency}.
	 * @return string Escaped HTML.
	 */
	private function get_prices_cell_html( array $rows ): string {
		$entered = array_map(
			static function ( array $row ): string {
				return esc_html( $row['amount'] . ' ' . $row['currency'] );
			},
			$rows
		);
		$maps    = $this->get_rates_maps( $rows );
		if ( null === $maps ) {
			return implode( '<br />', $entered );
		}
		$body = '';
		foreach ( $rows as $row ) {
			$conversions = $this->get_row_conversions_html( $row, $maps['to'], $maps['rates'], $maps['base'] );
			$calculated  = '' !== $conversions
				? '<span class="iwlg-price-converted">' . $conversions
					. ' <em>' . esc_html__( '(calculated based on the exchange rate)', 'iworks-license-gate' ) . '</em></span>'
				: '';
			$body       .= '<tr><td>' . esc_html( $row['amount'] . ' ' . $row['currency'] ) . '</td><td>' . $calculated . '</td></tr>';
		}
		return sprintf(
			'<table class="iwlg-prices-table"><thead><tr><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table>',
			esc_html__( 'Entered price', 'iworks-license-gate' ),
			esc_html__( 'Calculated', 'iworks-license-gate' ),
			$body
		);
	}

	/**
	 * AJAX handler returning product data for the preview modal.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function ajax_product_preview() {
		check_ajax_referer( 'iwlg-product-preview', 'nonce' );
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_send_json_error( __( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		// phpcs:enable
		$licenses = $this->get_licenses();
		if ( ! $licenses || 0 === $id ) {
			wp_send_json_error( __( 'Unknown product.', 'iworks-license-gate' ) );
		}
		$product = $licenses->get_product( $id );
		if ( ! $product ) {
			wp_send_json_error( __( 'Unknown product.', 'iworks-license-gate' ) );
		}
		$latest = $licenses->get_latest_published_version( $id );
		/**
		 * Link fields arrive as ready-made, escaped anchors and are
		 * interpolated unescaped in the template ({{{ }}}).
		 */
		$link = static function ( string $url, string $text ) {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
		};
		// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- labels reused from the list table.
		$data = array(
			'id'            => $id,
			'name'          => (string) $product['name'],
			'slug'          => (string) $product['slug'],
			'type'          => ucfirst( (string) ( $product['type'] ?? 'plugin' ) ),
			'version'       => ( $latest ? (string) $latest['version'] : '—' ),
			'lastUpdate'    => ( $latest ? (string) $latest['publish_date'] : '—' ),
			'post'          => ( ! empty( $product['post_id'] ) && get_post( intval( $product['post_id'] ) ) ? $link( (string) get_permalink( intval( $product['post_id'] ) ), get_the_title( intval( $product['post_id'] ) ) ) : '—' ),
			'changelogPage' => ( ! empty( $product['changelog_page_id'] ) && get_post( intval( $product['changelog_page_id'] ) ) ? $link( (string) get_permalink( intval( $product['changelog_page_id'] ) ), get_the_title( intval( $product['changelog_page_id'] ) ) ) : '—' ),
			'paymentForm'   => ( ! empty( $product['simpay_form_id'] ) && get_post( intval( $product['simpay_form_id'] ) ) ? get_the_title( intval( $product['simpay_form_id'] ) ) : '—' ),
			'package'       => '—',
			'changelogUrl'  => (string) ( $product['changelog_url'] ?? '' ),
			'apiUrl'        => $link( rest_url( 'iworks-license-gate/v1/plugin?slug=' . rawurlencode( (string) $product['slug'] ) ), '/wp-json/iworks-license-gate/v1/plugin?slug=' . (string) $product['slug'] ),
			'apiUrlRaw'     => esc_url_raw( rest_url( 'iworks-license-gate/v1/plugin?slug=' . rawurlencode( (string) $product['slug'] ) ) ),
			'versions'      => sprintf( _n( '%d version', '%d versions', count( $licenses->get_product_versions( $id ) ), 'iworks-license-gate' ), count( $licenses->get_product_versions( $id ) ) ),
		);
		// phpcs:enable
		if ( '' !== $data['changelogUrl'] ) {
			$data['changelogUrl'] = $link( $data['changelogUrl'], $data['changelogUrl'] );
		} else {
			$data['changelogUrl'] = '—';
		}
		$path = $licenses->get_product_file_path( $product );
		if ( is_string( $path ) && is_file( $path ) && is_readable( $path ) ) {
			$data['package'] = '✔ ' . basename( $path );
		} elseif ( is_string( $path ) ) {
			$data['package'] = '⚠ ' . basename( $path );
		}
		/**
		 * Per-currency price rows; rows take precedence over the
		 * attached payment form when resolving the offer price.
		 */
		$rows = $licenses->get_product_prices( $product );
		if ( empty( $rows ) ) {
			$data['prices'] = '—';
		} else {
			$data['prices'] = $this->get_prices_cell_html( $rows );
		}
		wp_send_json_success( $data );
	}

	/**
	 * AJAX handler for the "Fetch" button on the changelog URL.
	 *
	 * Fetches the changelog file and returns its content so the
	 * textarea can be filled without a page reload. The content is
	 * stored with the product when the form is submitted.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function ajax_fetch_changelog() {
		check_ajax_referer( 'iwlg-fetch-changelog', 'nonce' );
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_send_json_error( __( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$url = isset( $_POST['url'] ) ? sanitize_text_field( wp_unslash( $_POST['url'] ) ) : '';
		// phpcs:enable
		if ( '' === $url ) {
			wp_send_json_error( __( 'Enter a changelog URL first.', 'iworks-license-gate' ) );
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			wp_send_json_error( __( 'Something went wrong.', 'iworks-license-gate' ) );
		}
		$body = $licenses->fetch_changelog( $url );
		if ( is_wp_error( $body ) ) {
			wp_send_json_error( $body->get_error_message() );
		}
		wp_send_json_success( array( 'changelog' => $body ) );
	}

	/**
	 * Update the exchange rates on demand (settings "Currencies" tab).
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function ajax_update_rates() {
		check_ajax_referer( 'iwlg-update-rates', 'nonce' );
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_send_json_error( __( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		$data = ( new iworks_iworks_license_gate_rates() )->fetch_rates();
		if ( ! is_array( $data ) || empty( $data['rates'] ) ) {
			wp_send_json_error( __( 'Could not fetch exchange rates. Please try again later.', 'iworks-license-gate' ) );
		}
		wp_send_json_success(
			array(
				'date'    => $data['date'],
				'fetched' => $data['fetched'],
			)
		);
	}

	/**
	 * Handle the license form submission (admin-post).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function save_license() {
		if ( ! current_user_can( $this->get_this_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate' ) );
		}
		check_admin_referer( 'iworks-license-gate-save-license' );
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$id      = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$expiry  = isset( $_POST['expiry_date'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry_date'] ) ) : '';
		$updates = array( 'updated_at' => current_time( 'mysql' ) );
		if ( '' !== $status && in_array( $status, iworks_iworks_license_gate_licenses::STATUSES, true ) ) {
			$updates['status'] = $status;
		}
		if ( '' !== $expiry ) {
			$timestamp = strtotime( $expiry );
			if ( false !== $timestamp ) {
				$updates['expiry_date'] = gmdate( 'Y-m-d 23:59:59', $timestamp );
			}
		}
		$updates['product_id']  = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$updates['owner_email'] = isset( $_POST['owner_email'] ) ? sanitize_email( wp_unslash( $_POST['owner_email'] ) ) : '';
		// phpcs:enable
		if ( $id > 0 ) {
			if ( isset( $_POST['site_url'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
				$updates['site_url'] = esc_url_raw( wp_unslash( $_POST['site_url'] ) );
			}
			$licenses->update_license( $id, $updates );
			wp_safe_redirect( admin_url( 'admin.php?page=iworks-license-gate' ) );
			exit;
		}
		$email = $updates['owner_email'];
		$valid = $this->validate_license_data( intval( $updates['product_id'] ), $updates['expiry_date'] ?? '' );
		if ( is_wp_error( $valid ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'error' => rawurlencode( $valid->get_error_message() ),
					),
					admin_url( 'admin.php?page=iworks-license-gate' )
				)
			);
			exit;
		}
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			iworks_iworks_license_gate_accounts::assign_role( intval( $user->ID ), iworks_iworks_license_gate_accounts::ROLE_CUSTOMER );
		}
		$created = $licenses->create_license(
			array(
				'product_id'  => intval( $updates['product_id'] ),
				'user_id'     => $user ? intval( $user->ID ) : 0,
				'owner_email' => $email,
				'expiry_date' => $updates['expiry_date'] ?? '',
			)
		);
		if ( is_wp_error( $created ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'error' => rawurlencode( $created->get_error_message() ),
					),
					admin_url( 'admin.php?page=iworks-license-gate' )
				)
			);
			exit;
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'added' => rawurlencode( $created['license_key'] ),
				),
				admin_url( 'admin.php?page=iworks-license-gate' )
			)
		);
		exit;
	}
}


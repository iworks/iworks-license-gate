<?php
/**
 * iWorks License Gate - Admin Class
 *
 * Admin screens: licenses list, products management and activations.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-2.0
 * @since   1.0.0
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
	 * @since 1.1.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Page hook suffixes.
	 *
	 * @since 1.1.0
	 * @var array
	 */
	private $pages = array();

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
		add_action( 'admin_post_iworks_license_gate_save_license', array( $this, 'save_license' ) );
		add_filter( 'manage_users_columns', array( $this, 'users_columns' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'users_custom_column' ), 10, 3 );
	}

	/**
	 * Add a "Licenses" column to the users list.
	 *
	 * @since 1.2.0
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
	 * @since 1.2.0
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
			"SELECT COUNT(*) FROM {$table} WHERE status = 'active' AND ( user_id = %d OR ( user_id = 0 AND owner_email = %s ) )",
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
		wp_enqueue_style( 'iworks-license-gate-admin', plugins_url( $file, $this->base ), array(), $this->get_version( $file ) );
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
	 * @since 1.1.0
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
	 * @since 1.1.0
	 * @return void
	 */
	public function admin_menu() {
		$capability              = $this->get_this_capability();
		$this->pages['licenses'] = add_menu_page(
			__( 'License Gate', 'iworks-license-gate' ),
			__( 'License Gate', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate',
			array( $this, 'render_licenses_page' ),
			'dashicons-admin-network'
		);
		$this->pages['licenses'] = add_submenu_page(
			'iworks-license-gate',
			__( 'Licenses', 'iworks-license-gate' ),
			__( 'Licenses', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate',
			array( $this, 'render_licenses_page' )
		);
		$this->pages['products'] = add_submenu_page(
			'iworks-license-gate',
			__( 'Products', 'iworks-license-gate' ),
			__( 'Products', 'iworks-license-gate' ),
			$capability,
			'iworks-license-gate-products',
			array( $this, 'render_products_page' )
		);
		add_action( 'load-' . $this->pages['licenses'], array( $this, 'prepare_licenses_table' ) );
	}

	/**
	 * Instantiate and prepare the licenses list table.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function prepare_licenses_table() {
		$this->require_list_table();
		new iworks_license_gate_licenses_list_table( $this->get_licenses() );
	}

	/**
	 * Load the licenses list table class.
	 *
	 * @since 1.1.0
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
	 * @since 1.1.0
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
	 * @since 1.1.0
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
				<?php esc_html_e( 'The update storage directory is inside the WordPress root. Packages stored there can be downloaded directly, without a license key. Move it outside the document root.', 'iworks-license-gate' ); ?>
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
						<select name="product_id" id="iwl-product">
							<option value="0"><?php esc_html_e( '— none —', 'iworks-license-gate' ); ?></option>
							<?php foreach ( $products as $product ) : ?>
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
					<th><label for="iwl-activations"><?php esc_html_e( 'Max activations', 'iworks-license-gate' ); ?></label></th>
					<td><input type="number" min="1" name="max_activations" id="iwl-activations" value="<?php echo esc_attr( $license['max_activations'] ?? 1 ); ?>" class="small-text" /></td>
				</tr>
				<tr>
					<th><label for="iwl-expiry"><?php esc_html_e( 'Expiry date', 'iworks-license-gate' ); ?></label></th>
					<td><input type="date" name="expiry_date" id="iwl-expiry" value="<?php echo esc_attr( $license ? substr( $license['expiry_date'], 0, 10 ) : '' ); ?>" /></td>
				</tr>
			</table>
			<?php submit_button( $license ? __( 'Save license', 'iworks-license-gate' ) : __( 'Create license', 'iworks-license-gate' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render a single license with activations.
	 *
	 * @since 1.1.0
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
				<tr><th><?php esc_html_e( 'Expiry', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $license['expiry_date'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Activations', 'iworks-license-gate' ); ?></th><td><?php echo esc_html( $licenses->count_activations( intval( $license['id'] ) ) . ' / ' . $license['max_activations'] ); ?></td></tr>
			</tbody>
		</table>
		<h2><?php esc_html_e( 'Activated sites', 'iworks-license-gate' ); ?></h2>
		<table class="widefat striped" style="max-width:800px">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Token', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Last check', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $licenses->get_activations( intval( $license['id'] ) ) as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item['site_url'] ); ?></td>
						<td><code><?php echo esc_html( substr( $item['token'], 0, 8 ) ); ?>…</code></td>
						<td><?php echo esc_html( $item['status'] ); ?></td>
						<td><?php echo esc_html( (string) $item['last_check'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the products page.
	 *
	 * @since 1.1.0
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
						<th><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></th>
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
							<td><?php echo esc_html( $product['version'] ); ?></td>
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
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=iworks-license-gate-products&edit=' . $product['id'] ) ); ?>"><?php esc_html_e( 'Edit', 'iworks-license-gate' ); ?></a> |
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=iworks-license-gate-products&delete=' . $product['id'] ), 'iworks-license-gate-delete-product' ) ); ?>"><?php esc_html_e( 'Delete', 'iworks-license-gate' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the add/edit product form.
	 *
	 * @since 1.1.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param int                                 $id       Product ID (0 to add).
	 * @return void
	 */
	private function render_product_form( $licenses, int $id ) {
		$product = $id > 0 ? $licenses->get_product( $id ) : null;
		?>
		<div class="wrap">
			<h1><?php echo $id > 0 ? esc_html__( 'Edit product', 'iworks-license-gate' ) : esc_html__( 'Add product', 'iworks-license-gate' ); ?></h1>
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
						<th><label for="iwp-slug"><?php esc_html_e( 'Slug', 'iworks-license-gate' ); ?></label></th>
						<td><input type="text" name="slug" id="iwp-slug" value="<?php echo esc_attr( $product['slug'] ?? '' ); ?>" class="regular-text" required /></td>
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
						<th><label for="iwp-version"><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></label></th>
						<td><input type="text" name="version" id="iwp-version" value="<?php echo esc_attr( $product['version'] ?? '' ); ?>" class="regular-text" /></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th>
						<td>
							<?php
							$storage = $licenses->get_storage_dir();
							if ( '' !== $storage ) {
								$hint_product = is_array( $product ) ? $product : array(
									'type'    => sanitize_key( wp_unslash( $_POST['type'] ?? 'plugin' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only form hint.
									'slug'    => sanitize_key( wp_unslash( $_POST['slug'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
									'version' => sanitize_text_field( wp_unslash( $_POST['version'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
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
										/* translators: 1: product type, 2: storage directory */
										esc_html__( 'Upload the ZIP to this path — it is computed as <storage>/%1$s/<slug>-<version>.zip inside the storage directory (%2$s).', 'iworks-license-gate' ),
										esc_html( (string) ( $product['type'] ?? 'plugin' ) ),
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
						<th><label for="iwp-changelog-url"><?php esc_html_e( 'Changelog URL', 'iworks-license-gate' ); ?></label></th>
						<td>
							<input type="url" name="changelog_url" id="iwp-changelog-url" value="<?php echo esc_attr( $product['changelog_url'] ?? '' ); ?>" class="large-text code" placeholder="https://github.com/user/repo/blob/master/CHANGELOG.md" />
							<p class="description"><?php esc_html_e( 'Remote CHANGELOG file (markdown). Fetched when saving and refreshed once a day. GitHub blob URLs are converted to raw automatically. Leave empty to maintain the changelog manually below.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="iwp-changelog"><?php esc_html_e( 'Changelog', 'iworks-license-gate' ); ?></label></th>
						<td><textarea name="changelog" id="iwp-changelog" rows="6" class="large-text"><?php echo esc_textarea( $product['changelog'] ?? '' ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Used as-is when no Changelog URL is set; with a URL set, this field shows the cached remote changelog.', 'iworks-license-gate' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle the product form submission (admin-post).
	 *
	 * @since 1.1.0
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
		$result = $licenses->save_product(
			array(
				'id'            => isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0,
				'name'          => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'slug'          => isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '',
				'version'       => isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '',
				'type'          => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'plugin',
				'changelog_url' => isset( $_POST['changelog_url'] ) ? sanitize_text_field( wp_unslash( $_POST['changelog_url'] ) ) : '',
				'changelog'     => isset( $_POST['changelog'] ) ? wp_kses_post( wp_unslash( $_POST['changelog'] ) ) : '',
			)
		);
		// phpcs:enable
		$redirect = admin_url( 'admin.php?page=iworks-license-gate-products' );
		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'error', rawurlencode( $result->get_error_message() ), $redirect );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Handle the license form submission (admin-post).
	 *
	 * @since 1.1.0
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
		if ( '' !== $status ) {
			$updates['status'] = $status;
		}
		if ( '' !== $expiry ) {
			$timestamp = strtotime( $expiry );
			if ( false !== $timestamp ) {
				$updates['expiry_date'] = gmdate( 'Y-m-d 23:59:59', $timestamp );
			}
		}
		$updates['product_id']      = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$updates['owner_email']     = isset( $_POST['owner_email'] ) ? sanitize_email( wp_unslash( $_POST['owner_email'] ) ) : '';
		$updates['max_activations'] = isset( $_POST['max_activations'] ) ? max( 1, absint( wp_unslash( $_POST['max_activations'] ) ) ) : 1;
		// phpcs:enable
		if ( $id > 0 ) {
			$licenses->update_license( $id, $updates );
		} else {
			$email = $updates['owner_email'];
			$user  = get_user_by( 'email', $email );
			if ( $user ) {
				iworks_iworks_license_gate_accounts::assign_role( intval( $user->ID ), iworks_iworks_license_gate_accounts::ROLE_CUSTOMER );
			}
			$licenses->create_license(
				array(
					'product_id'      => intval( $updates['product_id'] ),
					'user_id'         => $user ? intval( $user->ID ) : 0,
					'owner_email'     => $email,
					'max_activations' => intval( $updates['max_activations'] ),
					'expiry_date'     => $updates['expiry_date'] ?? '',
				)
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=iworks-license-gate' ) );
		exit;
	}
}


<?php
/**
 * iWorks License Gate - Portal Class
 *
 * Frontend "My Account" customer portal, rendered on the page selected in
 * Settings → Pages. Requires a logged-in WordPress account; shows a menu
 * (Subscriptions, Websites, Downloads, Orders, Billing Data, Settings,
 * Payments) and section content.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_portal' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Frontend customer portal for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_portal extends iworks_iworks_license_gate_base {

	/**
	 * Licenses service.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Valid portal sections (menu slugs).
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const SECTIONS = array(
		'licenses',
		'subscriptions',
		'websites',
		'downloads',
		'orders',
		'payments',
		'billing',
		'settings',
	);

	/**
	 * User meta key for billing data entries.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_BILLING = '_iw_license_gate_billing';

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'init', array( $this, 'handle_actions' ) );
		add_filter( 'the_content', array( $this, 'append_changelog_to_content' ), 20 );
		add_filter( 'login_form_bottom', array( $this, 'login_form_marker' ), 10, 2 );
		add_action( 'login_init', array( $this, 'redirect_wp_login' ) );
		add_action( 'admin_init', array( $this, 'redirect_restricted_wp_admin' ) );
		add_action( 'iworks-license-gate/cron/daily/run', array( $this, 'recheck_unverified_sites' ) );
		add_action( 'wp_ajax_iwlg_fetch_vat', array( $this, 'ajax_fetch_vat' ) );
	}

	/**
	 * Add a marker + nonce to the portal login form only.
	 *
	 * The marker lets handle_login() recognize the portal login POST (also
	 * when it is submitted to wp-login.php) and authenticate the user back
	 * on the portal page instead of the wp-login screen.
	 *
	 * @since 1.0.0
	 *
	 * @param string $html Default bottom HTML.
	 * @param array  $args wp_login_form() arguments.
	 * @return string
	 */
	public function login_form_marker( string $html, array $args ): string {
		if ( empty( $args['id_prefix'] ) || 'iworks-license-gate-' !== $args['id_prefix'] ) {
			return $html;
		}
		return $html . wp_nonce_field( 'iworks-license-gate-login', 'iwlg_login_nonce', true, false );
	}

	/**
	 * Redirect wp-login.php to the portal login.
	 *
	 * All account flows (log in, lost password, set password) live on
	 * the portal, so plain GET visits to wp-login.php are sent there.
	 * POSTs (core login processing, other plugins' hooks) and the
	 * logout / confirm actions still reach wp-login.php untouched, and
	 * nothing is redirected when no portal page is configured.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function redirect_wp_login() {
		$portal = $this->get_portal_permalink();
		if ( ! $portal ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $method ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET request.
		if ( in_array( $action, array( 'logout', 'confirmaction' ), true ) ) {
			return;
		}
		$args = array();
		if ( 'rp' === $action && isset( $_GET['key'], $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET request.
			/**
			 * Reset links still pointing at wp-login.php (old emails)
			 * keep working: forward the key to the portal form.
			 */
			$args = array(
				'iwlg-rp' => sanitize_text_field( wp_unslash( $_GET['key'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET request.
				'login'   => rawurlencode( sanitize_user( wp_unslash( $_GET['login'] ), true ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET request.
			);
		} elseif ( 'checkemail' === $action && isset( $_GET['checkemail'] ) && 'confirm' === sanitize_key( wp_unslash( $_GET['checkemail'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET request.
			$args = array( 'iwlg-lost' => 'sent' );
		}
		wp_safe_redirect( add_query_arg( $args, $portal ) . '#iwlg-portal' );
		exit;
	}

	/**
	 * Keep portal-only roles out of wp-admin.
	 *
	 * Customers and awaiting accounts have no business in the admin
	 * area: any wp-admin request redirects to the customer portal.
	 * AJAX requests are exempt (the portal itself calls admin-ajax).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function redirect_restricted_wp_admin() {
		if ( wp_doing_ajax() ) {
			return;
		}
		$user = wp_get_current_user();
		if ( ! $user->ID ) {
			return;
		}
		$restricted = array(
			iworks_iworks_license_gate_accounts::ROLE_CUSTOMER,
			iworks_iworks_license_gate_accounts::ROLE_AWAITING,
			iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR,
		);
		if ( ! array_intersect( $user->roles, $restricted ) ) {
			return;
		}
		/**
		 * The profile screen maps to the portal profile section; any
		 * other admin page lands on the portal root.
		 */
		$script = isset( $_SERVER['PHP_SELF'] ) ? sanitize_text_field( wp_unslash( $_SERVER['PHP_SELF'] ) ) : '';
		$target = ( false !== strpos( $script, 'profile.php' ) )
			? add_query_arg( 'iwlg-section', 'settings', $this->get_portal_url() )
			: $this->get_portal_url();
		wp_safe_redirect( $target . '#iwlg-portal' );
		exit;
	}

	/**
	 * Handle the portal login form: sign on in place.
	 *
	 * Wrong credentials redirect back to the portal with an inline error
	 * notice — the user never lands on wp-login.php. Runs on init (fires
	 * before wp-login.php processes the POST on its own request).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function handle_login() {
		if ( is_user_logged_in() || ! isset( $_POST['iwlg_login_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['iwlg_login_nonce'] ) );
		$back  = $this->get_portal_permalink();
		if ( ! $back ) {
			$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		}
		$back = remove_query_arg( array( 'iwlg-login', 'iwlg-register', 'iwlg-section' ), $back );
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-login' ) ) {
			wp_safe_redirect( add_query_arg( 'iwlg-login', 'failed', $back ) . '#iwlg-portal' );
			exit;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- credentials go to wp_signon(), which sanitizes the login and hashes the password; sanitizing here would break authentication.
		$login = isset( $_POST['log'] ) ? wp_unslash( $_POST['log'] ) : '';
		$creds = array(
			'user_login'    => $login,
			'user_password' => isset( $_POST['pwd'] ) ? wp_unslash( $_POST['pwd'] ) : '',
			'remember'      => ! empty( $_POST['rememberme'] ),
			// phpcs:enable
		);
		/**
		 * The portal authenticates outside wp-login.php, so the
		 * wp-login-specific throttles never see this request. Rate
		 * limit here: too many failures lock the login for a while.
		 */
		if ( ! $this->login_allowed( $login ) ) {
			$this->simple_history_logger_helper(
				'Portal login rate-limited',
				array( 'login' => $login ),
				'warning'
			);
			wp_safe_redirect( add_query_arg( 'iwlg-login', 'busy', $back ) . '#iwlg-portal' );
			exit;
		}
		$user = wp_signon( $creds, is_ssl() );
		if ( is_wp_error( $user ) ) {
			$this->login_failure( $login );
			$this->simple_history_logger_helper( 'Portal login failed', array( 'login' => $creds['user_login'] ), 'notice' );
			wp_safe_redirect( add_query_arg( 'iwlg-login', 'failed', $back ) . '#iwlg-portal' );
			exit;
		}
		$this->login_reset( $login );
		wp_safe_redirect( $back . '#iwlg-portal' );
		exit;
	}

	/**
	 * May this login attempt go ahead?
	 *
	 * Counts failed attempts per login name + IP. Buckets are hashed
	 * and expire, so an attacker cannot grow the options table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $login Login name.
	 * @return bool True when allowed.
	 */
	private function login_allowed( string $login ): bool {
		$option = $this->login_option( $login );
		if ( '' === $option ) {
			return true;
		}
		return intval( get_transient( $option ) ) < 10;
	}

	/**
	 * Record a failed login attempt.
	 *
	 * @since 1.0.0
	 *
	 * @param string $login Login name.
	 * @return void
	 */
	private function login_failure( string $login ): void {
		$option = $this->login_option( $login );
		if ( '' === $option ) {
			return;
		}
		$count = intval( get_transient( $option ) );
		set_transient( $option, $count + 1, 15 * MINUTE_IN_SECONDS );
	}

	/**
	 * Clear the failure counter after a successful login.
	 *
	 * @since 1.0.0
	 *
	 * @param string $login Login name.
	 * @return void
	 */
	private function login_reset( string $login ): void {
		$option = $this->login_option( $login );
		if ( '' !== $option ) {
			delete_transient( $option );
		}
	}

	/**
	 * Transient option name for the login failure counter.
	 *
	 * @since 1.0.0
	 *
	 * @param string $login Login name.
	 * @return string Empty when there is nothing to key on.
	 */
	private function login_option( string $login ): string {
		$login = sanitize_user( $login, true );
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' === $login || '' === $ip ) {
			return '';
		}
		return IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'login_' . md5( $login . '|' . $ip );
	}

	/**
	 * Register the portal content filter.
	 *
	 * The portal is rendered directly on the page selected in Settings →
	 * Pages (Customer portal) — there is no shortcode.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_shortcode() {
		add_filter( 'the_content', array( $this, 'maybe_render_portal' ), 10 );
		add_action( 'admin_notices', array( $this, 'admin_notice_missing_page' ) );
		add_action( 'template_redirect', array( $this, 'redirect_legacy_page' ) );
	}

	/**
	 * Redirect the legacy "My Licenses" page to the account area.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function redirect_legacy_page() {
		if ( ! is_page( 'my-licenses' ) || ( is_user_logged_in() && is_admin() ) ) {
			return;
		}
		$target = $this->get_portal_permalink();
		if ( ! $target || get_queried_object_id() === intval( $this->get_option_value( 'portal_page_id' ) ) ) {
			return;
		}
		wp_safe_redirect( add_query_arg( 'iwlg-section', 'subscriptions', $target ), 301 );
		exit;
	}

	/**
	 * Render the portal on the configured portal page.
	 *
	 * @since 1.0.0
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function maybe_render_portal( string $content ): string {
		if ( ! is_singular( 'page' ) || ! is_main_query() || ! in_the_loop() || get_the_ID() !== intval( $this->get_option_value( 'portal_page_id' ) ) ) {
			return $content;
		}
		/**
		 * Drop any legacy shortcode leftovers from the page content.
		 */
		$content = str_replace( '[license-gate-portal]', '', $content );
		return $this->render_portal() . $content;
	}

	/**
	 * Warn the admin when no portal page is configured.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function admin_notice_missing_page() {
		if ( intval( $this->get_option_value( 'portal_page_id' ) ) > 0 ) {
			return;
		}
		$screen    = get_current_screen();
		$screen_id = $screen ? (string) $screen->id : '';
		/**
		 * Keep it quiet everywhere except the dashboard and the plugin's
		 * own admin pages; the settings page has its own inline notice.
		 */
		$allowed = 'dashboard' === $screen_id
			|| str_contains( $screen_id, 'iworks-license-gate' );
		if ( ! $allowed ) {
			return;
		}
		if ( $screen && str_contains( (string) $screen->id, 'iworks-license-gate' ) === true ) {
			/**
			 * The settings page has its own inline notice.
			 */
			return;
		}
		$url = admin_url( 'admin.php?page=iworks_lg_index' );
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'iWorks License Gate:', 'iworks-license-gate' ),
			esc_html__( 'no customer portal page is selected, so the "My Account" page will not display.', 'iworks-license-gate' ),
			esc_url( $url ),
			esc_html__( 'Select it in Settings → Pages.', 'iworks-license-gate' )
		);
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
	 * Get all licenses of the current user.
	 *
	 * The email is the join key: a license may have user_id = 0 (created
	 * before the account existed, or after privacy anonymization) but a
	 * matching owner_email.
	 *
	 * @since 1.0.0
	 *
	 * @return array[]
	 */
	private function get_my_licenses(): array {
		global $wpdb;
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return array();
		}
		$user  = wp_get_current_user();
		$table = $licenses->get_db()->get_table( 'licenses' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d OR owner_email = %s ORDER BY created_at DESC, id DESC", $user->ID, $user->user_email ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Handle portal actions.
	 *
	 * Runs on init before any output.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function handle_actions() {
		/**
		 * Portal login (wrong credentials stay on this page),
		 * registration, lost password and reset password all work
		 * for logged-out visitors.
		 */
		$this->handle_login();
		$this->handle_registration();
		$this->handle_lost_password();
		$this->handle_reset_password();
		$this->handle_download();
		if ( ! is_user_logged_in() || ! isset( $_POST['iworks_license_gate_action'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_POST['iworks_license_gate_action'] ) );
		$valid  = array(
			'deactivate_site',
			'delete_site',
			'resend_key',
			'add_website',
			'edit_website',
			'save_billing',
			'delete_billing',
			'save_settings',
			'change_password',
			'generate_license',
			'delete_license',
			'connect_license_site',
			'set_license_expiry',
		);
		if ( ! in_array( $action, $valid, true ) ) {
			return;
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-portal' ) ) {
			return;
		}
		switch ( $action ) {
			case 'deactivate_site':
				$this->action_deactivate_site();
				break;
			case 'delete_site':
				$this->action_delete_site();
				break;
			case 'resend_key':
				$this->action_resend_key();
				break;
			case 'add_website':
				$this->action_add_website();
				break;
			case 'edit_website':
				$this->action_edit_website();
				break;
			case 'save_billing':
				$this->action_save_billing();
				break;
			case 'delete_billing':
				$this->action_delete_billing();
				break;
			case 'save_settings':
				$this->action_save_settings();
				break;
			case 'change_password':
				$this->action_change_password();
				break;
			case 'generate_license':
				$this->action_generate_license();
				break;
			case 'delete_license':
				$this->action_delete_license();
				break;
			case 'connect_license_site':
				$this->action_connect_license_site();
				break;
			case 'set_license_expiry':
				$this->action_set_license_expiry();
				break;
		}
	}

	/**
	 * Redirect target for portal POST actions.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Extra query args (status flags).
	 * @return void This method always exits.
	 */
	private function redirect_to_section( array $args = array() ) {
		$target = $this->get_portal_permalink();
		if ( ! $target ) {
			$target = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		}
		$args['iwlg-section'] = isset( $_POST['iwlg_section'] ) ? sanitize_key( wp_unslash( $_POST['iwlg_section'] ) ) : 'subscriptions'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		if ( ! in_array( $args['iwlg-section'], self::SECTIONS, true ) ) {
			$args['iwlg-section'] = 'subscriptions';
		}
		wp_safe_redirect( add_query_arg( $args, $target ) . '#iwlg-portal' );
		exit;
	}

	/**
	 * Disconnect a website from its subscription (portal).
	 *
	 * The site stays in the user's site list; the connector row is
	 * removed and the activations (update API) row is deactivated.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_deactivate_site() {
		global $wpdb;
		$licenses = $this->get_licenses();
		$site_id  = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$site     = $site_id ? $this->get_site_row( $site_id ) : null;
		if ( ! $site || ! $licenses || intval( $site['user_id'] ) !== get_current_user_id() ) {
			$this->redirect_to_section();
		}
		$db      = $licenses->get_db();
		$c_table = $db->get_table( 'license_sites' );
		$a_table = $db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$license_id = intval(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT license_id FROM {$c_table} WHERE site_id = %d", $site_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
		/**
		 * Generated licenses cannot change their website: the site
		 * cannot be detached either.
		 */
		if ( $license_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$origin = (string) $wpdb->get_var(
				$wpdb->prepare( "SELECT origin FROM {$db->get_table( 'licenses' )} WHERE id = %d", $license_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ( 'collaborator' === $origin ) {
				$this->redirect_to_section();
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $c_table, array( 'site_id' => $site_id ), array( '%d' ) );
		if ( $license_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$a_table,
				array(
					'status'     => 'deactivated',
					'updated_at' => current_time( 'mysql' ),
				),
				array(
					'license_id' => $license_id,
					'site_url'   => (string) $site['site_url'],
				),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);
		}
		$this->simple_history_logger_helper( 'Site deactivated from portal', array( 'site_url' => $site['site_url'] ), 'notice' );
		$this->redirect_to_section( array( 'iwlg-msg' => 'site_deactivated' ) );
	}

	/**
	 * Permanently delete a website from the portal.
	 *
	 * Only allowed when no license (product) is attached to the site;
	 * the caller is expected to hide the button otherwise, and this is
	 * re-checked server-side.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_delete_site() {
		global $wpdb;
		$licenses = $this->get_licenses();
		$site_id  = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$site     = $site_id ? $this->get_site_row( $site_id ) : null;
		if ( ! $site || ! $licenses || intval( $site['user_id'] ) !== get_current_user_id() ) {
			$this->redirect_to_section();
		}
		$db      = $licenses->get_db();
		$c_table = $db->get_table( 'license_sites' );
		$s_table = $db->get_table( 'sites' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$license_id = intval(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT license_id FROM {$c_table} WHERE site_id = %d", $site_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
		if ( $license_id ) {
			$this->redirect_to_section( array( 'iwlg-msg' => 'site_delete_attached' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $c_table, array( 'site_id' => $site_id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $s_table, array( 'id' => $site_id ), array( '%d' ) );
		$this->simple_history_logger_helper( 'Site deleted from portal', array( 'site_url' => $site['site_url'] ), 'notice' );
		$this->redirect_to_section( array( 'iwlg-msg' => 'site_deleted' ) );
	}

	/**
	 * Resend a license key by email.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	/**
	 * Is the current user a collaborator?
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	private function is_collaborator(): bool {
		$user = wp_get_current_user();
		return $user->ID && in_array( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR, (array) $user->roles, true );
	}

	/**
	 * Generate a free license (collaborators only).
	 *
	 * The key always ends with the collaborator's static ID and the
	 * license is marked with the 'collaborator' origin. Standard
	 * validity: one year, changeable afterwards via set_license_expiry.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_generate_license() {
		if ( ! $this->is_collaborator() ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		$product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$product    = $product_id ? $licenses->get_product( $product_id ) : null;
		if ( ! $product ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		/**
		 * The website is optional: without a valid site address the
		 * license is created in the "waiting" state and the user can
		 * connect a website later from the license card.
		 */
		$site_url = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$upsert   = '' !== $site_url ? $this->upsert_user_site( $licenses, $site_url ) : array();
		if ( '' !== $site_url && ( null === $upsert || empty( $upsert['site_id'] ) ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'site_invalid' ) );
		}
		$user         = wp_get_current_user();
		$collaborator = iworks_iworks_license_gate_accounts::get_collaborator_id( $user->ID );
		$created      = $licenses->create_license(
			array(
				'product_id'    => $product_id,
				'user_id'       => $user->ID,
				'owner_email'   => (string) $user->user_email,
				'validity_days' => 365,
				'origin'        => 'collaborator',
				'key_suffix'    => $collaborator,
				'status'        => empty( $upsert['site_id'] ) ? 'waiting' : 'active',
			)
		);
		if ( is_wp_error( $created ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		/**
		 * Connect the website to the freshly generated license. Any
		 * earlier connection of this site is removed first: a site
		 * serves one product at a time.
		 */
		global $wpdb;
		if ( ! empty( $upsert['site_id'] ) ) {
			$c_table = $licenses->get_db()->get_table( 'license_sites' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $c_table, array( 'site_id' => $upsert['site_id'] ), array( '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$c_table,
				array(
					'license_id' => intval( $created['id'] ),
					'site_id'    => $upsert['site_id'],
					'created_at' => current_time( 'mysql' ),
				),
				array( '%d', '%d', '%s' )
			);
		}
		$this->simple_history_logger_helper(
			'License generated from portal',
			array(
				'license_key' => $created['license_key'],
				'product_id'  => $product_id,
				'site_url'    => (string) ( $upsert['site_url'] ?? '' ),
			),
			'notice'
		);
		$this->redirect_to_section( array( 'iwlg-sub' => 'generated' ) );
	}

	/**
	 * Delete a collaborator-generated license (portal).
	 *
	 * Only the collaborator's own generated licenses can be deleted;
	 * the connector rows and activations go with the license.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_delete_license() {
		global $wpdb;
		$licenses   = $this->get_licenses();
		$license_id = isset( $_POST['license_id'] ) ? absint( wp_unslash( $_POST['license_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$license    = $this->get_license_for_user( $licenses, get_current_user_id(), $license_id );
		if ( ! $license || ! $licenses || 'collaborator' !== ( $license['origin'] ?? '' ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		$db        = $licenses->get_db();
		$l_table   = $db->get_table( 'licenses' );
		$c_table   = $db->get_table( 'license_sites' );
		$a_table   = $db->get_table( 'activations' );
		$connected = intval( $license['id'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $c_table, array( 'license_id' => $connected ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $a_table, array( 'license_id' => $connected ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $l_table, array( 'id' => $connected ), array( '%d' ) );
		$this->simple_history_logger_helper(
			'Generated license deleted from portal',
			array(
				'license_key' => $license['license_key'],
			),
			'notice'
		);
		$this->redirect_to_section( array( 'iwlg-sub' => 'license_deleted' ) );
	}

	/**
	 * Connect a website to a collaborator-generated license (portal).
	 *
	 * A "waiting" license (generated without a website) becomes active
	 * once a reachable website is connected. An unreachable-but-valid
	 * host is still connected and flagged; the license stays in the
	 * "waiting" state until the daily re-check confirms the site.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_connect_license_site() {
		global $wpdb;
		$licenses   = $this->get_licenses();
		$license_id = isset( $_POST['license_id'] ) ? absint( wp_unslash( $_POST['license_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$license    = $this->get_license_for_user( $licenses, get_current_user_id(), $license_id );
		if ( ! $license || ! $licenses || 'collaborator' !== ( $license['origin'] ?? '' ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		/**
		 * A generated license can be connected to a website only once:
		 * to use a different website, delete the license and generate
		 * a new one.
		 */
		$c_table = $licenses->get_db()->get_table( 'license_sites' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$connected = intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$c_table} WHERE license_id = %d", intval( $license['id'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $connected > 0 ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'already_connected' ) );
		}
		$site_url = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$upsert   = $this->upsert_user_site( $licenses, $site_url );
		if ( null === $upsert || empty( $upsert['site_id'] ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'site_invalid' ) );
		}
		$db      = $licenses->get_db();
		$c_table = $db->get_table( 'license_sites' );
		/**
		 * A site serves one product at a time: drop the site's previous
		 * connection and this license's previous connection.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $c_table, array( 'site_id' => $upsert['site_id'] ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $c_table, array( 'license_id' => intval( $license['id'] ) ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$c_table,
			array(
				'license_id' => intval( $license['id'] ),
				'site_id'    => $upsert['site_id'],
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s' )
		);
		$connected_notice = 'website_connected';
		if ( $upsert['available'] && 'waiting' === ( $license['status'] ?? '' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$db->get_table( 'licenses' ),
				array(
					'status'     => 'active',
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'id' => intval( $license['id'] ) ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		} elseif ( ! $upsert['available'] ) {
			$connected_notice = 'website_unverified';
		}
		$this->simple_history_logger_helper(
			'Website connected to generated license',
			array(
				'license_key' => $license['license_key'],
				'site_url'    => $upsert['site_url'],
			),
			'notice'
		);
		$this->redirect_to_section( array( 'iwlg-sub' => $connected_notice ) );
	}

	/**
	 * Change the expiry date of a collaborator-generated license.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_set_license_expiry() {
		$licenses   = $this->get_licenses();
		$license_id = isset( $_POST['license_id'] ) ? absint( wp_unslash( $_POST['license_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$license    = $this->get_license_for_user( $licenses, get_current_user_id(), $license_id );
		if ( ! $license || 'collaborator' !== ( $license['origin'] ?? '' ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'error' ) );
		}
		$expiry = isset( $_POST['expiry_date'] ) ? sanitize_text_field( wp_unslash( $_POST['expiry_date'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$result = $licenses->set_expiry_date( $license_id, $expiry . ( strlen( $expiry ) > 10 ? '' : ' 23:59:59' ) );
		if ( is_wp_error( $result ) ) {
			$this->redirect_to_section( array( 'iwlg-sub' => 'expiry_invalid' ) );
		}
		$this->redirect_to_section( array( 'iwlg-sub' => 'expiry' ) );
	}

	/**
	 * Resend a license key by email.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_resend_key() {
		$licenses = $this->get_licenses();
		$license  = $this->get_license_for_user( $licenses, get_current_user_id(), isset( $_POST['license_id'] ) ? absint( wp_unslash( $_POST['license_id'] ) ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$sent     = false;
		if ( $license ) {
			$subject = (string) $this->get_option_value( 'resend_subject' );
			$body    = (string) $this->get_option_value( 'resend_body' );
			$portal  = $this->get_portal_permalink();
			if ( '' !== $subject && '' !== $body ) {
				/**
				 * The product bound to this license: its name goes into
				 * the placeholders, linked to the product page when one
				 * is set — same shape as the renewal reminder.
				 */
				$product      = $licenses->get_product( intval( $license['product_id'] ) );
				$product_id   = intval( $product['post_id'] ?? 0 );
				$product_url  = $product_id ? (string) get_permalink( $product_id ) : '';
				$product_name = $product ? (string) $product['name'] : '';
				$placeholders = array(
					'{key}'        => (string) $license['license_key'],
					'{email}'      => (string) $license['owner_email'],
					'{expiry}'     => (string) $license['expiry_date'],
					'{site_name}'  => get_bloginfo( 'name' ),
					'{portal_url}' => $portal ? $portal : home_url( '/' ),
					'{product}'    => '' !== $product_url
						? '<a href="' . esc_url( $product_url ) . '">' . esc_html( $product_name ) . '</a>'
						: esc_html( $product_name ),
				);
				$subject      = strtr( $subject, $placeholders );
				/**
				 * Prefix the subject with the site name, like the other
				 * notifications do — it identifies the sender at a glance.
				 */
				$site_name = (string) $placeholders['{site_name}'];
				if ( '' !== $site_name && ! str_starts_with( $subject, '[' . $site_name . ']' ) ) {
					$subject = '[' . $site_name . '] ' . $subject;
				}
				/**
				 * The body keeps its raw placeholders — the email builder
				 * renders the portal URL as a link and the key as a
				 * monospace box.
				 */
				$sent = wp_mail(
					$license['owner_email'],
					$subject,
					$this->build_email_html( $body, $placeholders, array( '{portal_url}' ), array( '{product}' ), array( '{key}' ) ),
					$this->get_email_headers()
				);
			}
		}
		$this->redirect_to_section( array( 'iwlg-msg' => $sent ? 'resend_ok' : 'resend_err' ) );
	}

	/**
	 * Add a website from the portal.
	 *
	 * The form only asks for the website address. A user can add any
	 * number of websites: the site is stored in its own table (title is
	 * fetched from the remote page's <title>). Adding a website never
	 * consumes a subscription — products are connected elsewhere. An
	 * unreachable site is still added but flagged as "unverified" (the
	 * daily cron re-checks flagged sites and promotes them when they
	 * become reachable).
	 *
	 * Validate a website address and upsert it for the current user.
	 *
	 * Shared by the "add website" and "generate license" actions: the
	 * URL is validated, the page title is fetched and the site row is
	 * upserted (unique per user + URL); an unreachable site is added
	 * flagged as "unverified".
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param string                              $site_url Raw website address from the form.
	 * @return array|null Null when the address is empty or invalid;
	 *                    otherwise site_id, site_url, title, available
	 *                    and result ("added", "exists" or "unverified").
	 */
	private function upsert_user_site( iworks_iworks_license_gate_licenses $licenses, string $site_url ): ?array {
		if ( '' === $site_url || ! wp_http_validate_url( $site_url ) ) {
			return null;
		}
		$site = $this->normalize_site_url( $site_url );
		if ( '' === $site ) {
			return null;
		}
		$check = $this->fetch_site( $site );
		$now   = current_time( 'mysql' );
		$user  = wp_get_current_user();
		global $wpdb;
		$s_table = $licenses->get_db()->get_table( 'sites' );
		/**
		 * Upsert the site (unique per user + URL); a flagged or
		 * previously-disconnected site is revived and re-checked.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$s_table} WHERE user_id = %d AND site_url = %s", $user->ID, $site ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$s_table,
				array(
					'title'      => '' !== $check['title'] ? $check['title'] : (string) $existing['title'],
					'status'     => $check['available'] ? 'active' : 'unverified',
					'updated_at' => $now,
				),
				array( 'id' => intval( $existing['id'] ) ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			$site_id = intval( $existing['id'] );
			$result  = 'exists';
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$s_table,
				array(
					'site_url'   => $site,
					'title'      => $check['title'],
					'user_id'    => $user->ID,
					'token'      => wp_generate_password( 40, false, false ),
					'status'     => $check['available'] ? 'active' : 'unverified',
					'created_at' => $now,
					'updated_at' => $now,
				),
				array( '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
			);
			$site_id = intval( $wpdb->insert_id );
			$result  = $check['available'] ? 'added' : 'unverified';
		}
		return array(
			'site_id'   => $site_id,
			'site_url'  => $site,
			'title'     => $check['title'],
			'available' => $check['available'],
			'result'    => $result,
		);
	}

	/**
	 * Add a website from the portal (handler).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_add_website() {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			$this->redirect_to_section( array( 'iwlg-website' => 'error' ) );
		}
		$site_url = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$upsert   = $this->upsert_user_site( $licenses, $site_url );
		if ( null === $upsert ) {
			$this->redirect_to_section( array( 'iwlg-website' => 'invalid' ) );
		}
		$site_id   = $upsert['site_id'];
		$site      = $upsert['site_url'];
		$available = $upsert['available'];
		if ( ! $site_id ) {
			$this->redirect_to_section( array( 'iwlg-website' => 'error' ) );
		}
		$website_result = $upsert['result'];
		$check_title    = $upsert['title'];
		global $wpdb;
		$db      = $licenses->get_db();
		$c_table = $db->get_table( 'license_sites' );
		/**
		 * Already connected to a subscription? Nothing more to do.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$connected = intval(
			$wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$c_table} WHERE site_id = %d", $site_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			)
		);
		if ( $connected ) {
			$this->redirect_to_section( array( 'iwlg-website' => $website_result ) );
		}
		$this->simple_history_logger_helper(
			'Website added from portal',
			array(
				'site_url'   => $site,
				'title'      => $check_title,
				'verified'   => $available,
				'license_id' => 0,
			),
			'notice'
		);
		$this->redirect_to_section( array( 'iwlg-website' => $website_result ) );
	}

	/**
	 * Edit a website from the portal.
	 *
	 * The user can change the website name and address. Changing the
	 * address re-validates and re-checks the site (title is re-fetched
	 * unless the user typed a custom name); the matching activations
	 * (update API) row is kept in sync.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_edit_website() {
		global $wpdb;
		$licenses = $this->get_licenses();
		$site_id  = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$site     = $site_id ? $this->get_site_row( $site_id ) : null;
		if ( ! $site || ! $licenses || intval( $site['user_id'] ) !== get_current_user_id() ) {
			$this->redirect_to_section( array( 'iwlg-website' => 'error' ) );
		}
		$title   = isset( $_POST['site_title'] ) ? sanitize_text_field( wp_unslash( $_POST['site_title'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$db      = $licenses->get_db();
		$s_table = $db->get_table( 'sites' );
		$a_table = $db->get_table( 'activations' );
		$now     = current_time( 'mysql' );
		$update  = array(
			'title'      => '' !== $title ? $title : (string) $site['title'],
			'updated_at' => $now,
		);
		$format  = array( '%s', '%s' );
		$new_url = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		if ( '' !== $new_url && ! wp_http_validate_url( $new_url ) ) {
			$this->redirect_to_section( array( 'iwlg-website' => 'invalid' ) );
		}
		$normalized = '' !== $new_url ? $this->normalize_site_url( $new_url ) : '';
		if ( '' !== $normalized && $normalized !== (string) $site['site_url'] ) {
			/**
			 * URL changed: must not collide with another site of the user.
			 */
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$collision = $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$s_table} WHERE user_id = %d AND site_url = %s AND id <> %d", get_current_user_id(), $normalized, $site_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			if ( $collision ) {
				$this->redirect_to_section( array( 'iwlg-website' => 'exists' ) );
			}
			$check              = $this->fetch_site( $normalized );
			$update['site_url'] = $normalized;
			$update['status']   = $check['available'] ? 'active' : 'unverified';
			$format[]           = '%s';
			$format[]           = '%s';
			if ( '' === $title && '' !== $check['title'] ) {
				$update['title'] = $check['title'];
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $s_table, $update, array( 'id' => $site_id ), $format, array( '%d' ) );
		/**
		 * Keep the activations (update API) row in sync.
		 */
		if ( isset( $update['site_url'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$a_table,
				array(
					'site_url'   => $normalized,
					'updated_at' => $now,
				),
				array(
					'license_id' => intval( $wpdb->get_var( $wpdb->prepare( "SELECT license_id FROM {$db->get_table( 'license_sites' )} WHERE site_id = %d", $site_id ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					'site_url'   => (string) $site['site_url'],
				),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);
		}
		$this->simple_history_logger_helper( 'Website edited from portal', array( 'site_url' => $update['site_url'] ?? $site['site_url'] ), 'notice' );
		$this->redirect_to_section();
	}

	/**
	 * Validate a Polish NIP (10 digits + weighted checksum).
	 *
	 * @since 1.0.0
	 *
	 * @param string $nip Raw VAT number.
	 * @return bool True when the NIP is valid.
	 */
	private function is_valid_nip( string $nip ): bool {
		$nip = preg_replace( '/[^0-9]/', '', $nip );
		if ( ! is_string( $nip ) || 10 !== strlen( $nip ) || preg_match( '/^(\d)\1{9}$/', $nip ) ) {
			return false;
		}
		$weights = array( 6, 5, 7, 2, 3, 4, 5, 6, 7 );
		$sum     = 0;
		foreach ( $weights as $i => $weight ) {
			$sum += (int) $nip[ $i ] * $weight;
		}
		return ( $sum % 11 ) === (int) $nip[9];
	}

	/**
	 * AJAX: fetch company data from the MF VAT white list by NIP.
	 *
	 * Portal users only; the NIP is checksum-validated before the
	 * outbound request. Returns company name, street, postal code and
	 * city parsed from the registry record.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function ajax_fetch_vat() {
		check_ajax_referer( 'iworks-license-gate-portal', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in first.', 'iworks-license-gate' ) ), 403 );
		}
		$raw = isset( $_POST['nip'] ) ? sanitize_text_field( wp_unslash( $_POST['nip'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified via check_ajax_referer.
		if ( '' === $raw || ! $this->is_valid_nip( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid NIP number.', 'iworks-license-gate' ) ) );
		}
		/**
		 * The registry is a government API: keep lookups well below its
		 * rate limits. Per user + NIP, 20 per hour is generous for
		 * filling in billing data.
		 */
		$nip    = preg_replace( '/[^0-9]/', '', $raw );
		$bucket = IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'vat_' . md5( get_current_user_id() . '|' . $nip );
		if ( intval( get_transient( $bucket ) ) >= 20 ) {
			wp_send_json_error( array( 'message' => __( 'Too many registry lookups. Please try again later.', 'iworks-license-gate' ) ), 429 );
		}
		set_transient( $bucket, intval( get_transient( $bucket ) ) + 1, HOUR_IN_SECONDS );
		$url = 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/' . rawurlencode( $nip ) . '?date=' . gmdate( 'Y-m-d' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'iWorks License Gate/' . IWORKS_IWORKS_LICENSE_GATE_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not reach the registry. Please try again later.', 'iworks-license-gate' ) ) );
		}
		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		/**
		 * The registry answers with a single "subject" object; the
		 * retired wl-api host answered with a "subjects" array. Both
		 * shapes are accepted here.
		 */
		$subject = null;
		if ( isset( $body['result']['subject'] ) && is_array( $body['result']['subject'] ) ) {
			$subject = $body['result']['subject'];
		} elseif ( isset( $body['result']['subjects'][0] ) && is_array( $body['result']['subjects'][0] ) ) {
			$subject = $body['result']['subjects'][0];
		}
		if ( 200 !== $code || null === $subject ) {
			wp_send_json_error( array( 'message' => __( 'No company found for this NIP in the VAT white list.', 'iworks-license-gate' ) ) );
		}
		$subject = (array) $subject;
		$name    = sanitize_text_field( (string) ( $subject['name'] ?? '' ) );
		$street  = '';
		$zip     = '';
		$city    = '';
		/**
		 * The address may live in residenceAddress or workingAddress
		 * (one of them is often null).
		 */
		$address = trim( (string) ( $subject['residenceAddress'] ?? '' ) );
		if ( '' === $address ) {
			$address = trim( (string) ( $subject['workingAddress'] ?? '' ) );
		}
		if ( '' !== $address && preg_match( '/^(.*?)[ ,]+(\d{2}-\d{3})\s+(.+)$/u', $address, $m ) ) {
			$street = trim( $m[1] );
			$zip    = $m[2];
			$city   = trim( preg_replace( '/\s*,\s*$/', '', $m[3] ) );
		} elseif ( '' !== $address ) {
			$street = $address;
		}
		wp_send_json_success(
			array(
				'name'   => $name,
				'street' => $street,
				'zip'    => $zip,
				'city'   => $city,
			)
		);
	}

	/**
	 * Get a site row by ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $site_id Site ID.
	 * @return array|null
	 */
	private function get_site_row( int $site_id ) {
		global $wpdb;
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return null;
		}
		$s_table = $licenses->get_db()->get_table( 'sites' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$s_table} WHERE id = %d", $site_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
	}

	/**
	 * Normalize a site URL: lowercase scheme+host, no trailing slash.
	 *
	 * @since 1.0.0
	 *
	 * @param string $site_url Site URL.
	 * @return string Normalized URL or empty string.
	 */
	private function normalize_site_url( string $site_url ): string {
		$parsed = wp_parse_url( $site_url );
		if ( empty( $parsed['host'] ) ) {
			return '';
		}
		$scheme = isset( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : 'https';
		$url    = $scheme . '://' . strtolower( $parsed['host'] );
		if ( isset( $parsed['port'] ) ) {
			$url .= ':' . intval( $parsed['port'] );
		}
		if ( isset( $parsed['path'] ) && '/' !== $parsed['path'] ) {
			$url .= untrailingslashit( $parsed['path'] );
		}
		return $url;
	}

	/**
	 * Check whether a site URL is reachable.
	 *
	 * @since 1.0.0
	 *
	 * @param string $site Normalized site URL.
	 * @return bool True when reachable (2xx/3xx).
	 */
	private function check_site_available( string $site ): bool {
		$check = $this->fetch_site( $site );
		return $check['available'];
	}

	/**
	 * Fetch a site and check availability, extracting the page title.
	 *
	 * @since 1.0.0
	 *
	 * @param string $site Normalized site URL.
	 * @return array{available: bool, title: string}
	 */
	private function fetch_site( string $site ): array {
		$response = wp_safe_remote_get(
			$site,
			array(
				'timeout'     => 8,
				'redirection' => 3,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'available' => false,
				'title'     => '',
			);
		}
		$code  = intval( wp_remote_retrieve_response_code( $response ) );
		$body  = (string) wp_remote_retrieve_body( $response );
		$title = '';
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $body, $matches ) ) {
			$title = sanitize_text_field( html_entity_decode( wp_strip_all_tags( $matches[1] ), ENT_QUOTES ) );
			$title = mb_substr( $title, 0, 190 );
		}
		return array(
			'available' => $code >= 200 && $code < 400,
			'title'     => $title,
		);
	}

	/**
	 * Daily cron: re-check unverified portal-added sites.
	 *
	 * Reachable sites are promoted to active; unreachable stay flagged.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function recheck_unverified_sites() {
		global $wpdb;
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$db      = $licenses->get_db();
		$s_table = $db->get_table( 'sites' );
		$c_table = $db->get_table( 'license_sites' );
		$a_table = $db->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			"SELECT id, site_url FROM {$s_table} WHERE status = 'unverified'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		foreach ( $rows as $row ) {
			$check = $this->fetch_site( $row['site_url'] );
			if ( ! $check['available'] ) {
				continue;
			}
			$now = current_time( 'mysql' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$s_table,
				array(
					'status'     => 'active',
					'last_check' => $now,
					'updated_at' => $now,
				),
				array( 'id' => intval( $row['id'] ) ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			/**
			 * Keep the activations (update API) row in sync.
			 */
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$a_table,
				array(
					'status'     => 'active',
					'title'      => $check['title'],
					'updated_at' => $now,
				),
				array(
					'site_url' => $row['site_url'],
					'status'   => 'unverified',
				),
				array( '%s', '%s', '%s' ),
				array( '%s', '%s' )
			);
			$this->simple_history_logger_helper( 'Website verified (cron)', array( 'site_url' => $row['site_url'] ), 'notice' );
		}
	}

	/**
	 * Save a billing data entry (add or edit).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_save_billing() {
		$entry_id = isset( $_POST['billing_id'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$entries  = $this->get_billing_entries();
		$entry    = array(
			'id'      => $entry_id ? $entry_id : wp_generate_password( 12, false, false ),
			'label'   => isset( $_POST['billing_label'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_label'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'name'    => isset( $_POST['billing_name'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_name'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'vat'     => isset( $_POST['billing_vat'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_vat'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'street'  => isset( $_POST['billing_street'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_street'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'zip'     => isset( $_POST['billing_zip'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_zip'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'city'    => isset( $_POST['billing_city'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_city'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'country' => isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'email'   => isset( $_POST['billing_email'] ) ? sanitize_email( wp_unslash( $_POST['billing_email'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		);
		if ( '' === $entry['name'] ) {
			$this->redirect_to_section( array( 'iwlg-billing' => 'invalid' ) );
		}
		if ( '' !== $entry['vat'] && 'pl_PL' === get_locale() && ! $this->is_valid_nip( $entry['vat'] ) ) {
			$this->redirect_to_section( array( 'iwlg-billing' => 'invalid-nip' ) );
		}
		$updated = false;
		foreach ( $entries as $key => $existing_entry ) {
			if ( $existing_entry['id'] === $entry['id'] ) {
				$entries[ $key ] = $entry;
				$updated         = true;
				break;
			}
		}
		if ( ! $updated ) {
			$entries[] = $entry;
		}
		update_user_meta( get_current_user_id(), self::META_BILLING, $entries );
		$this->redirect_to_section( array( 'iwlg-billing' => 'saved' ) );
	}

	/**
	 * Delete a billing data entry.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_delete_billing() {
		$entry_id = isset( $_POST['billing_id'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		$entries  = array_filter(
			$this->get_billing_entries(),
			static function ( $entry ) use ( $entry_id ) {
				return $entry['id'] !== $entry_id;
			}
		);
		update_user_meta( get_current_user_id(), self::META_BILLING, array_values( $entries ) );
		$this->redirect_to_section( array( 'iwlg-billing' => 'deleted' ) );
	}

	/**
	 * Get the current user's billing entries.
	 *
	 * @since 1.0.0
	 *
	 * @return array[]
	 */
	private function get_billing_entries(): array {
		$entries = get_user_meta( get_current_user_id(), self::META_BILLING, true );
		return is_array( $entries ) ? $entries : array();
	}

	/**
	 * Save standard profile data from the portal.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_save_settings() {
		$data = array(
			'ID'           => get_current_user_id(),
			'first_name'   => isset( $_POST['profile_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_first_name'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'last_name'    => isset( $_POST['profile_last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_last_name'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'description'  => isset( $_POST['profile_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['profile_description'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
			'display_name' => isset( $_POST['profile_display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_display_name'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by the caller.
		);
		wp_update_user( $data );
		$this->redirect_to_section( array( 'iwlg-settings' => 'saved' ) );
	}

	/**
	 * Change the password from the profile dialog.
	 *
	 * The current password is required, so a hijacked session cannot
	 * silently take over the account. The user stays logged in.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function action_change_password() {
		$user    = wp_get_current_user();
		$current = isset( $_POST['password_current'] ) ? (string) wp_unslash( $_POST['password_current'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by the caller; password goes straight to the hash check.
		$pass1   = isset( $_POST['password_1'] ) ? (string) wp_unslash( $_POST['password_1'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by the caller; password goes straight to the hash.
		$pass2   = isset( $_POST['password_2'] ) ? (string) wp_unslash( $_POST['password_2'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified by the caller; password goes straight to the hash.
		if ( '' === $current || ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
			$this->redirect_to_section( array( 'iwlg-settings' => 'password_wrong' ) );
		}
		if ( '' === $pass1 || $pass1 !== $pass2 ) {
			$this->redirect_to_section( array( 'iwlg-settings' => 'password_mismatch' ) );
		}
		wp_update_user(
			array(
				'ID'        => $user->ID,
				'user_pass' => $pass1,
			)
		);
		$this->simple_history_logger_helper( 'Password changed from portal', array( 'user' => $user->user_email ), 'notice' );
		/**
		 * Mirror core's reset_password(): the update itself emails the
		 * user (branded), and this sends the admin copy.
		 */
		do_action( 'after_password_reset', $user );
		wp_password_change_notification( $user );
		$this->redirect_to_section( array( 'iwlg-settings' => 'password_changed' ) );
	}

	/**
	 * Serve a protected product download (licensed customers only).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function handle_download() {
		if ( ! is_user_logged_in() || ! isset( $_GET['iwlg-download'] ) ) {
			return;
		}
		$product_id = absint( wp_unslash( $_GET['iwlg-download'] ) );
		$nonce      = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$licenses   = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		/**
		 * Collaborators can download every product, paid or free
		 * flavor, via their 5-character collaborator ID and a nonce
		 * bound to it.
		 */
		$collaborator = '';
		if ( isset( $_GET['k'] ) && $this->is_collaborator() ) {
			$collaborator = sanitize_text_field( wp_unslash( $_GET['k'] ) );
			$expected     = iworks_iworks_license_gate_accounts::get_collaborator_id( get_current_user_id() );
			if ( '' === $expected || '' === $collaborator || ! hash_equals( $expected, $collaborator ) ) {
				wp_die( esc_html__( 'You do not have access to this download.', 'iworks-license-gate' ), '', array( 'response' => 403 ) );
			}
			if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-download-' . $product_id . '-' . $collaborator ) ) {
				return;
			}
		} else {
			if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-download-' . $product_id ) ) {
				return;
			}
			/**
			 * The FREE flavor of any product needs no license; the paid
			 * flavor requires an active one.
			 */
			$flavor = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : 'paid';
			if ( 'free' !== $flavor ) {
				$owned = false;
				foreach ( $this->get_my_licenses() as $license ) {
					if ( intval( $license['product_id'] ) === $product_id && 'active' === $license['status'] ) {
						$owned = true;
						break;
					}
				}
				if ( ! $owned ) {
					wp_die( esc_html__( 'You do not have access to this download.', 'iworks-license-gate' ), '', array( 'response' => 403 ) );
				}
			}
		}
		$product = $licenses->get_product( $product_id );
		if ( $product && ! is_wp_error( $product ) ) {
			/**
			 * A specific version may be requested (all-versions
			 * dialog): it must be a published version row of this
			 * product, and the package file check below still applies.
			 */
			$requested = '';
			if ( isset( $_GET['v'] ) ) {
				$requested = sanitize_text_field( wp_unslash( $_GET['v'] ) );
				$valid     = false;
				if ( preg_match( '/^[A-Za-z0-9._-]+$/', $requested ) ) {
					foreach ( $licenses->get_product_versions( $product_id ) as $version_row ) {
						if ( 'published' === $version_row['status'] && $version_row['version'] === $requested ) {
							$valid = true;
							break;
						}
					}
				}
				if ( ! $valid ) {
					wp_die( esc_html__( 'The package file is not available. Please contact support.', 'iworks-license-gate' ), '', array( 'response' => 404 ) );
				}
			}
			if ( '' !== $collaborator ) {
				$flavor = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : 'paid';
				if ( ! in_array( $flavor, iworks_iworks_license_gate_licenses::FLAVORS, true ) ) {
					wp_die( esc_html__( 'You do not have access to this download.', 'iworks-license-gate' ), '', array( 'response' => 403 ) );
				}
				if ( 'free' === $flavor && '' === $requested ) {
					$free = $licenses->get_free_version( $product );
					if ( ! $free ) {
						wp_die( esc_html__( 'The package file is not available. Please contact support.', 'iworks-license-gate' ), '', array( 'response' => 404 ) );
					}
					$requested = (string) $free['version'];
				}
				$product['flavor'] = $flavor;
			} else {
				/**
				 * Regular customers may download the FREE flavor of any
				 * product (it needs no license); the paid flavor stays
				 * gated by the owned-license check above.
				 */
				$flavor = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : 'paid';
				if ( 'free' === $flavor ) {
					$free = $licenses->get_free_version( $product );
					if ( ! $free ) {
						wp_die( esc_html__( 'The package file is not available. Please contact support.', 'iworks-license-gate' ), '', array( 'response' => 404 ) );
					}
					if ( '' === $requested ) {
						$requested = (string) $free['version'];
					}
					$product['flavor'] = 'free';
				}
			}
			if ( '' !== $requested ) {
				$product['version'] = $requested;
			}
		}
		$path = ( $product && ! is_wp_error( $product ) ) ? $licenses->get_product_file_path( $product ) : '';
		if ( is_wp_error( $path ) ) {
			$path = '';
		}
		if ( ! $product || '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'The package file is not available. Please contact support.', 'iworks-license-gate' ), '', array( 'response' => 404 ) );
		}
		$this->simple_history_logger_helper( 'Product downloaded from portal', array( 'product' => $product['slug'] ), 'notice' );
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * Handle portal self-registration (logged-out visitors).
	 *
	 * Creates the account without a password (the set-password link goes out
	 * by email), fires the shared account/created action so the confirmation
	 * flow applies, and redirects back with a generic, enumeration-safe
	 * notice.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function handle_registration() {
		if ( is_user_logged_in() || ! isset( $_POST['iworks_license_gate_register'] ) ) {
			return;
		}
		if ( 1 !== intval( $this->get_option_value( 'portal_allow_registration' ) ) ) {
			return;
		}
		if ( 1 !== intval( $this->get_option_value( 'create_account' ) ) ) {
			return;
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-register' ) ) {
			return;
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			$this->redirect_after_registration( 'invalid' );
		}
		if ( ! $this->register_rate_limit( $email ) ) {
			$this->redirect_after_registration( 'busy' );
		}
		$existing = get_user_by( 'email', $email );
		if ( ! $existing ) {
			$user_id = wp_insert_user(
				array(
					'user_email' => $email,
					'user_login' => $email,
					'nickname'   => $email,
					'user_pass'  => wp_generate_password( 24, true, true ),
					'role'       => apply_filters( 'iworks-license-gate/account/role', iworks_iworks_license_gate_accounts::ROLE_AWAITING, $email ),
				)
			);
			if ( ! is_wp_error( $user_id ) ) {
				/**
				 * No core new-user notification: the accounts service
				 * sends its own confirmation email, which is the only
				 * message the user needs at this point. Password setup
				 * happens after confirming, via the standard flow.
				 */
				do_action( 'iworks-license-gate/account/created', intval( $user_id ) );
				$this->simple_history_logger_helper( 'Account registered from portal', array( 'email' => $email ), 'notice' );
			}
		} else {
			/**
			 * The email is already registered: tell the owner so the
			 * duplicate attempt is not a silent dead end. The portal
			 * notice stays generic (no enumeration).
			 */
			$this->send_account_exists_email( $existing );
		}
		/**
		 * Generic notice — same for "created" and "already exists" so the
		 * form cannot be used to enumerate accounts.
		 */
		$this->redirect_after_registration( 'ok' );
	}

	/**
	 * Email the owner of an existing account when someone tries to
	 * register again with the same address.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $user Existing account owner.
	 * @return void
	 */
	private function send_account_exists_email( WP_User $user ) {
		$site_name = (string) get_bloginfo( 'name' );
		/* translators: %s: Site title. */
		$subject = sprintf( __( '[%s] An account with this email already exists', 'iworks-license-gate' ), $site_name );
		$body    = sprintf(
			/* translators: %s: Site title. */
			__(
				'Hello,

someone just tried to create a new account with your email address on %1$s. An account with this email already exists, so no new account was created and nothing has changed.

If it was you, you can log in here:
{login_url}

If you forgot your password, use the "Forgot your password?" link on that page.

If this was not you, you can safely ignore this message. No changes were made to your account.',
				'iworks-license-gate'
			),
			$site_name
		);
		wp_mail(
			$user->user_email,
			$subject,
			$this->build_email_html(
				$body,
				array(
					'{email}'     => $user->user_email,
					'{login_url}' => $this->get_portal_url(),
				),
				array( '{login_url}' )
			),
			$this->get_email_headers()
		);
	}

	/**
	 * Get the portal page permalink (the page holding the shortcode).
	 *
	 * @since 1.0.0
	 *
	 * @return string Permalink or empty string when not configured.
	 */
	private function get_portal_permalink(): string {
		$portal_page_id = intval( $this->get_option_value( 'portal_page_id' ) );
		if ( $portal_page_id > 0 && 'publish' === get_post_status( $portal_page_id ) ) {
			$permalink = get_permalink( $portal_page_id );
			if ( $permalink ) {
				return $permalink;
			}
		}
		return '';
	}

	/**
	 * Redirect back to the portal with a registration status and anchor.
	 *
	 * The configured portal page is the primary target (browsers with
	 * stripped referers must still land on the portal); the referer and the
	 * homepage are only fallbacks.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status Status key: ok, invalid or busy.
	 * @return void This method always exits.
	 */
	private function redirect_after_registration( string $status ) {
		$target = $this->get_portal_permalink();
		if ( ! $target ) {
			$target = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		}
		$target = add_query_arg( 'iwlg-register', $status, $target );
		wp_safe_redirect( $target . '#iwlg-portal' );
		exit;
	}

	/**
	 * Handle the lost-password form: email a reset link pointing at the
	 * portal.
	 *
	 * The notice is the same whether the address exists or not, so the
	 * form cannot be used to enumerate accounts (matches core behavior).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function handle_lost_password() {
		if ( is_user_logged_in() || ! isset( $_POST['iworks_license_gate_lost'] ) ) {
			return;
		}
		$back = $this->get_portal_permalink();
		if ( ! $back ) {
			$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		}
		$back  = remove_query_arg( array( 'iwlg-lost', 'iwlg-rp', 'login' ), $back );
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-lost' ) ) {
			wp_safe_redirect( add_query_arg( 'iwlg-lost', 'failed', $back ) . '#iwlg-portal' );
			exit;
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) || ! $this->register_rate_limit( $email ) ) {
			wp_safe_redirect( add_query_arg( 'iwlg-lost', 'busy', $back ) . '#iwlg-portal' );
			exit;
		}
		/**
		 * Core sends the branded reset email. Both outcomes redirect to
		 * the same generic notice — no account enumeration.
		 */
		retrieve_password( $email );
		wp_safe_redirect( add_query_arg( 'iwlg-lost', 'sent', $back ) . '#iwlg-portal' );
		exit;
	}

	/**
	 * Handle the set-password form reached from a reset link.
	 *
	 * The link carries the one-time reset key; a valid key shows the
	 * form, a valid POST sets the password, signs the user in and
	 * returns to the portal.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function handle_reset_password() {
		if ( is_user_logged_in() ) {
			return;
		}
		$login = isset( $_REQUEST['login'] ) ? sanitize_user( wp_unslash( $_REQUEST['login'] ), true ) : '';
		$key   = isset( $_REQUEST['iwlg-rp'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['iwlg-rp'] ) ) : '';
		/**
		 * Confirmation-flow variant: identity comes from the
		 * confirmation token, not the mutable reset key.
		 */
		$token = isset( $_REQUEST['iwlg-rp-token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['iwlg-rp-token'] ) ) : '';
		if ( '' !== $token ) {
			$token_user = ( new iworks_iworks_license_gate_accounts() )->get_user_by_token( $token );
			if ( $token_user instanceof WP_User ) {
				$login = $token_user->user_login;
			} else {
				$login = '';
			}
		}
		if ( '' === $login || ( '' === $key && '' === $token ) ) {
			return;
		}
		$back = $this->get_portal_permalink();
		if ( ! $back ) {
			$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		}
		$user = get_user_by( 'login', $login );
		if ( ! $user ) {
			return;
		}
		if ( '' === $token ) {
			$check = check_password_reset_key( $key, $login );
			if ( is_wp_error( $check ) ) {
				wp_safe_redirect( add_query_arg( 'iwlg-lost', 'invalid', $back ) . '#iwlg-portal' );
				exit;
			}
		}
		if ( ! isset( $_POST['iworks_license_gate_reset'] ) ) {
			return;
		}
		$nonce   = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		$rp_back = add_query_arg(
			array(
				'iwlg-rp' => $key,
				'login'   => rawurlencode( $login ),
			),
			$back
		);
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-reset' ) ) {
			wp_safe_redirect( add_query_arg( 'iwlg-lost', 'failed', $rp_back ) . '#iwlg-portal' );
			exit;
		}
		$pass1 = isset( $_POST['pass1'] ) ? (string) wp_unslash( $_POST['pass1'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password goes straight to the hash.
		$pass2 = isset( $_POST['pass2'] ) ? (string) wp_unslash( $_POST['pass2'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- password goes straight to the hash.
		if ( '' === $pass1 || $pass1 !== $pass2 ) {
			wp_safe_redirect( add_query_arg( 'iwlg-lost', 'mismatch', $rp_back ) . '#iwlg-portal' );
			exit;
		}
		reset_password( $user, $pass1 );
		$this->simple_history_logger_helper( 'Password reset from portal', array( 'user' => $user->user_email ), 'notice' );
		/**
		 * The reset link already proves the identity, so sign the user
		 * in and land on the portal without a second login step.
		 */
		wp_clear_auth_cookie();
		wp_set_current_user( intval( $user->ID ) );
		wp_set_auth_cookie( intval( $user->ID ), true, is_ssl() );
		do_action( 'wp_login', $user->user_login, $user );
		wp_safe_redirect( $back . '#iwlg-portal' );
		exit;
	}

	/**
	 * Lightweight rate limit for portal registration (5 per hour per email).
	 *
	 * @since 1.0.0
	 *
	 * @param string $email Email address.
	 * @return bool True when allowed.
	 */
	private function register_rate_limit( string $email ): bool {
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$option = IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'register_' . md5( $email . '|' . $ip );
		$count  = intval( get_transient( $option ) );
		if ( $count >= 5 ) {
			return false;
		}
		set_transient( $option, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Get a license owned by the current user.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses|null $licenses  Licenses service.
	 * @param int                                      $user_id   User ID.
	 * @param int                                      $license_id License ID.
	 * @return array|null
	 */
	private function get_license_for_user( ?iworks_iworks_license_gate_licenses $licenses, int $user_id, int $license_id ) {
		if ( ! $licenses ) {
			return null;
		}
		$user    = wp_get_current_user();
		$license = $licenses->get_license( $license_id );
		if ( ! $license ) {
			return null;
		}
		if ( intval( $license['user_id'] ) !== $user_id && ! ( 0 === intval( $license['user_id'] ) && '' !== (string) $license['owner_email'] && $license['owner_email'] === $user->user_email ) ) {
			return null;
		}
		return $license;
	}

	/**
	 * Render the portal.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function render_portal(): string {
		ob_start();
		wp_enqueue_script( 'wp-util' );
		echo '<div class="iworks-license-gate-portal" id="iwlg-portal">';
		if ( ! is_user_logged_in() ) {
			echo $this->render_logged_out(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
			echo '</div>';
			echo $this->render_busy_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
			return (string) ob_get_clean();
		}
		$section = isset( $_GET['iwlg-section'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $section ) {
			/**
			 * Collaborators land on their generated licenses; everyone
			 * else on the subscriptions overview.
			 */
			$section = $this->is_collaborator() ? 'licenses' : 'subscriptions';
		}
		if ( ! in_array( $section, self::SECTIONS, true ) ) {
			$section = $this->is_collaborator() ? 'licenses' : 'subscriptions';
		}
		echo '<div class="iworks-license-gate-account">';
		echo '<div class="iworks-license-gate-account-side">';
		echo '<nav class="iworks-license-gate-account-menu" aria-label="' . esc_attr__( 'Account menu', 'iworks-license-gate' ) . '">';
		echo '<ul>';
		foreach ( $this->get_menu_items() as $slug => $item ) {
			printf(
				'<li class="%1$s"><a href="%2$s" class="%3$s"><span>%4$s</span>%5$s</a></li>',
				esc_attr( 'iworks-license-gate-menu-' . $slug . ( $slug === $section ? ' is-active' : '' ) ),
				esc_url( $item['url'] ),
				esc_attr( $slug === $section ? 'is-active' : '' ),
				esc_html( $item['label'] ),
				wp_kses_post( $item['icon'] )
			);
		}
		echo '</ul>';
		echo '</nav>';
		echo '<p class="iworks-license-gate-account-logout"><a href="' . esc_url( wp_logout_url( $this->get_portal_permalink() ) ) . '">' . esc_html__( 'Log out', 'iworks-license-gate' ) . '</a></p>';
		echo '</div>';
		echo '<div class="iworks-license-gate-account-content">';
		echo $this->render_flash_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
		echo $this->render_section( $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo $this->render_busy_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
		echo $this->render_confirm_modal_template(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped.
		return (string) ob_get_clean();
	}

	/**
	 * Confirmation modal template for destructive actions.
	 *
	 * Rendered with wp.template (wp-util) when the user clicks a
	 * delete button; the template receives the message and the
	 * button labels.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_confirm_modal_template(): string {
		?>
		<script type="text/template" id="tmpl-iwlg-confirm">
			<div class="iwlg-confirm-overlay" role="presentation"></div>
			<div class="iwlg-confirm" role="alertdialog" aria-modal="true" aria-labelledby="iwlg-confirm-title">
				<h3 id="iwlg-confirm-title">{{ data.title }}</h3>
				<p class="iwlg-confirm-message">{{ data.message }}</p>
				<# if (data.message2) { #>
				<p class="iwlg-confirm-message iwlg-confirm-message2">{{ data.message2 }}</p>
				<# } #>
				<div class="iwlg-confirm-buttons">
					<button type="button" class="iwlg-confirm-cancel">{{ data.cancel }}</button>
					<button type="button" class="iwlg-confirm-ok">{{ data.ok }}</button>
				</div>
			</div>
		</script>
		<?php
		return '';
	}

	/**
	 * Append the cached changelog on the page selected as changelog page.
	 *
	 * Matches the post ID exactly against the products table
	 * (changelog_page_id) and appends the cached changelog text to the
	 * page content.
	 *
	 * @since 1.0.0
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_changelog_to_content( string $content ): string {
		$post_id = get_the_ID();
		if ( ! $post_id || ! is_main_query() || ! in_the_loop() ) {
			return $content;
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return $content;
		}
		/**
		 * Slug placeholders ("%omnibus:LAST_VERSION%") work on any
		 * single page; check the content before touching the database.
		 */
		$content = $this->replace_slug_placeholders( $licenses, $content );
		/**
		 * Changelog page: placeholders plus the cached changelog.
		 */
		$product = $licenses->get_product_by_changelog_page( $post_id );
		if ( $product && '' !== trim( (string) $product['changelog'] ) ) {
			$content = $this->replace_version_placeholders( $licenses, $content, $product );
			return $content
				. '<div class="iworks-license-gate-changelog">'
				. $this->get_changelog_html( $product )
				. '</div>';
		}
		/**
		 * Product description page (post_id match): placeholders only.
		 */
		$product = $licenses->get_product_by_description_post( $post_id );
		if ( $product ) {
			return $this->replace_version_placeholders( $licenses, $content, $product );
		}
		return $content;
	}

	/**
	 * Replace version placeholders in page content.
	 *
	 * "%LAST_VERSION%" becomes the newest published version and
	 * "%LAST_UPDATE%" its publish date. Unknown placeholders are left
	 * as-is when the product has no published versions.
	 *
	 * @since 1.0.0
	 *
	 * @param object $licenses Licenses service.
	 * @param string $content Page content.
	 * @param array  $product Product row.
	 * @return string
	 */
	private function replace_version_placeholders( $licenses, string $content, array $product ): string {
		$latest = $licenses->get_latest_published_version( intval( $product['id'] ) );
		if ( ! $latest ) {
			return $content;
		}
		return str_replace(
			array( '%LAST_VERSION%', '%LAST_UPDATE%' ),
			array( $latest['version'], (string) $latest['publish_date'] ),
			$content
		);
	}

	/**
	 * Replace slug-based version placeholders anywhere in the content.
	 *
	 * "%omnibus:LAST_VERSION%" becomes the newest published version of
	 * the product "omnibus" and "%omnibus:LAST_UPDATE%" its publish
	 * date. The slug is case-insensitive; unknown slugs, missing
	 * products and products without published versions are left as-is.
	 *
	 * @since 1.0.0
	 *
	 * @param object $licenses Licenses service.
	 * @param string $content Page content.
	 * @return string
	 */
	private function replace_slug_placeholders( $licenses, string $content ): string {
		if ( false === strpos( $content, '%' ) ) {
			return $content;
		}
		if ( ! preg_match_all( '/%([a-zA-Z0-9_-]+):(LAST_VERSION|LAST_UPDATE)%/', $content, $matches, PREG_SET_ORDER ) ) {
			return $content;
		}
		$done = array();
		foreach ( $matches as $match ) {
			$slug = strtolower( sanitize_key( $match[1] ) );
			if ( isset( $done[ $slug ] ) ) {
				continue;
			}
			$product       = $licenses->get_product_by_slug( $slug );
			$latest        = $product ? $licenses->get_latest_published_version( intval( $product['id'] ) ) : null;
			$done[ $slug ] = true;
			if ( ! $latest ) {
				continue;
			}
			$content       = str_ireplace(
				array(
					'%' . $match[1] . ':LAST_VERSION%',
					'%' . $match[1] . ':LAST_UPDATE%',
				),
				array( (string) $latest['version'], (string) $latest['publish_date'] ),
				$content
			);
			$done[ $slug ] = true;
		}
		return $content;
	}

	/**
	 * Get the cached block markup for a product changelog.
	 *
	 * The rendered HTML is cached for 7 days; the cache is deleted
	 * whenever the product is saved.
	 *
	 * @since 1.0.0
	 *
	 * @param array $product Product row.
	 * @return string
	 */
	private function get_changelog_html( array $product ): string {
		$key    = 'iwlg_changelog_html_' . intval( $product['id'] );
		$cached = get_transient( $key );
		if ( false !== $cached && is_string( $cached ) ) {
			return $cached;
		}
		$html = $this->render_changelog_blocks( (string) $product['changelog'] );
		/**
		 * Defense-in-depth: strip everything except the tags we generate.
		 */
		$allowed = array(
			'h2' => array(),
			'h3' => array(),
			'h4' => array(),
			'h5' => array(),
			'h6' => array(),
			'p'  => array(),
			'ul' => array(),
			'li' => array(),
			'a'  => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
		$html    = wp_kses( $html, $allowed );
		set_transient( $key, $html, 7 * DAY_IN_SECONDS );
		return $html;
	}

	/**
	 * Convert cached changelog markdown into Gutenberg block markup.
	 *
	 * Supports headings (#, ##, ###), bullet lists (-, *) and plain
	 * paragraphs — enough for typical CHANGELOG files.
	 *
	 * @since 1.0.0
	 *
	 * @param string $markdown Cached changelog text.
	 * @return string Gutenberg block markup.
	 */
	private function render_changelog_blocks( string $markdown ): string {
		$blocks = array();
		$list   = array();
		$flush  = function () use ( &$list, &$blocks ) {
			if ( empty( $list ) ) {
				return;
			}
			$items    = implode( '', array_map( fn( $item ) => '<li>' . $this->render_changelog_inline( $item ) . '</li>', $list ) );
			$blocks[] = "<!-- wp:list -->\n<ul>{$items}</ul>\n<!-- /wp:list -->";
			$list     = array();
		};
		// Drop a leading "# Title" line — the page already has its title.
		$markdown = preg_replace( '/^\s*#\s+[^\n]*\n?/', '', $markdown, 1 );
		foreach ( preg_split( '/\r\n|\r|\n/', $markdown ) as $line ) {
			$line = rtrim( $line );
			if ( preg_match( '/^(#{1,6})\s+(.*)$/', $line, $m ) ) {
				$flush();
				$level    = min( 6, strlen( $m[1] ) + 1 );
				$blocks[] = sprintf(
					"<!-- wp:heading {\"level\":%1\$d} -->\n<h%1\$d>%2\$s</h%1\$d>\n<!-- /wp:heading -->",
					$level,
					$this->render_changelog_inline( trim( $m[2] ) )
				);
				continue;
			}
			if ( preg_match( '/^[-*+]\s+(.*)$/', $line, $m ) ) {
				$list[] = trim( $m[1] );
				continue;
			}
			if ( '' === trim( $line ) ) {
				$flush();
				continue;
			}
			$flush();
			$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->render_changelog_inline( trim( $line ) ) . "</p>\n<!-- /wp:paragraph -->";
		}
		$flush();
		return implode( "\n", $blocks );
	}

	/**
	 * Escape changelog text, converting markdown links to anchors.
	 *
	 * "[label](url)" becomes a link opening in a new tab with
	 * rel="nofollow noopener"; everything else is escaped.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text Raw changelog line fragment.
	 * @return string Safe HTML.
	 */
	private function render_changelog_inline( string $text ): string {
		$parts = preg_split( '/(\[[^\]]+\]\([^)\s]+\))/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( (array) $parts as $part ) {
			if ( preg_match( '/^\[([^\]]+)\]\(([^)\s]+)\)$/', (string) $part, $m ) ) {
				$html .= '<a href="' . esc_url( $m[2] ) . '" target="_blank" rel="nofollow noopener">' . esc_html( $m[1] ) . '</a>';
				continue;
			}
			$html .= esc_html( (string) $part );
		}
		return $html;
	}

	/**
	 * Busy-state script for portal forms.
	 *
	 * On submit the clicked button is disabled and shows a spinner, so
	 * the user sees the action is in progress (add website fetches the
	 * remote page title and can take a few seconds).
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_busy_script(): string {
		$working = esc_js( __( 'Working…', 'iworks-license-gate' ) );
		$copied  = esc_js( __( 'Copied!', 'iworks-license-gate' ) );
		ob_start();
		?>
<script>
(function() {
	// Accordion: opening one section closes the others and focuses
	// its first input.
	var sections = document.querySelectorAll(
		'#iwlg-portal details.iworks-license-gate-login, #iwlg-portal details.iworks-license-gate-lost-password, #iwlg-portal details.iworks-license-gate-register'
	);
	for (var i = 0; i < sections.length; i++) {
		sections[i].addEventListener('toggle', function() {
			if (!this.open) {
				return;
			}
			for (var j = 0; j < sections.length; j++) {
				if (sections[j] !== this) {
					sections[j].open = false;
				}
			}
			var field = this.querySelector('input:not([type="hidden"])');
			if (field) {
				field.focus();
			}
		});
	}
	var forms = document.querySelectorAll('#iwlg-portal form');
	for (var i = 0; i < forms.length; i++) {
		forms[i].addEventListener('submit', function() {
			var button = this.querySelector('.wp-block-button__link[type="submit"], button[type="submit"]');
			if (!button || button.dataset.busy) {
				return;
			}
			button.dataset.busy = '1';
			button.classList.add('is-busy');
			button.setAttribute('aria-busy', 'true');
			if (!button.dataset.label) {
				button.dataset.label = button.textContent;
			}
			button.textContent = '<?php echo $working; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_js() above. ?>';
			button.disabled = true;
		});
	}
	document.querySelectorAll('#iwlg-portal form button[data-confirm]').forEach(function(button) {
		button.addEventListener('click', function(event) {
			event.preventDefault();
			var confirm2 = button.dataset.confirm2 || '';
			if (typeof wp === 'undefined' || !wp.template) {
				var fallback = button.dataset.confirm;
				if (confirm2) {
					fallback += '\n' + confirm2;
				}
				if (window.confirm(fallback)) {
					button.form.submit();
				}
				return;
			}
			var modal = document.createElement('div');
			modal.className = 'iwlg-confirm-wrap';
			/**
			 * Detail lines are collected for the window.confirm fallback
			 * message; the template modal renders them as smaller DOM
			 * lines below the question (textContent, never HTML).
			 */
			var details = [];
			if (button.dataset.key) {
				details.push('<?php echo esc_js( __( 'License:', 'iworks-license-gate' ) ); ?> ' + button.dataset.key);
			}
			/**
			 * Website delete passes data-url: the URL becomes the main
			 * detail and the name the smaller line below it.
			 */
			var hasSiteUrl = false;
			if ('dataset' in button) {
				if ('url' in button.dataset) {
					if (0 < String(button.dataset.url).length) {
						hasSiteUrl = true;
					}
				}
			}
			if (button.dataset.site) {
				if (!hasSiteUrl) {
					details.push('<?php echo esc_js( __( 'Website:', 'iworks-license-gate' ) ); ?> ' + button.dataset.site);
				}
			}
			if (button.dataset.email) {
				details.push('<?php echo esc_js( __( 'Email:', 'iworks-license-gate' ) ); ?> ' + button.dataset.email);
			}
			modal.innerHTML = wp.template('iwlg-confirm')({
				title: button.dataset.title || '',
				message: button.dataset.confirm,
				message2: confirm2,
				cancel: button.dataset.cancel || 'Cancel',
				ok: button.dataset.ok || 'OK'
			});
			// Append inside the portal account container (not the body):
			// the confirm styles are scoped there.
			var mount = document.querySelector('#iwlg-portal .iworks-license-gate-account') || document.querySelector('#iwlg-portal') || document.body;
			mount.appendChild(modal);
			var close = function() {
				modal.remove();
				document.removeEventListener('keydown', onKey);
				button.focus();
			};
			/**
			 * Esc closes and restores focus; Tab is trapped between
			 * the modal buttons. Declared as a variable (not an
			 * inline named function) so close() can remove it.
			 */
			var onKey = function(e) {
				if ('Escape' === e.key) {
					close();
					return;
				}
				if ('Tab' !== e.key) {
					return;
				}
				// Keep focus inside the modal.
				var focusable = modal.querySelectorAll('button');
				var first = focusable[0];
				var last = focusable[focusable.length - 1];
				if (e.shiftKey) {
					if (document.activeElement === first) {
						e.preventDefault();
						last.focus();
					}
					return;
				}
				if (document.activeElement === last) {
					e.preventDefault();
					first.focus();
				}
			};
			document.addEventListener('keydown', onKey);
			// The safe action gets focus first: Enter must not delete.
			modal.querySelector('.iwlg-confirm-cancel').focus();
			var messageEl = modal.querySelector('.iwlg-confirm-message');
			/**
			 * Details go into their own block appended after the
			 * question paragraphs, so both sentences stay together.
			 */
			var detailsEl = document.createElement('div');
			detailsEl.className = 'iwlg-confirm-details';
			detailsEl.id = 'iwlg-confirm-details';
			modal.querySelector('[role=alertdialog]').setAttribute('aria-describedby', 'iwlg-confirm-details');
			var addDetail = function(text) {
				var line = document.createElement('span');
				line.className = 'iwlg-confirm-detail';
				line.textContent = text;
				detailsEl.appendChild(line);
			};
			if (hasSiteUrl) {
				var extra = document.createElement('div');
				extra.className = 'iwlg-confirm-extra';
				var url = document.createElement('span');
				url.className = 'iwlg-confirm-url';
				url.textContent = button.dataset.url;
				extra.appendChild(url);
				if (button.dataset.site) {
					var name = document.createElement('span');
					name.className = 'iwlg-confirm-site';
					name.textContent = button.dataset.site;
					extra.appendChild(name);
				}
				messageEl.appendChild(extra);
			} else {
				for (var d = 0; d < details.length; d++) {
					addDetail(details[d]);
				}
			}
			// Insert the details block after the last question paragraph.
			var lastMessage = modal.querySelectorAll('.iwlg-confirm-message');
			lastMessage[lastMessage.length - 1].after(detailsEl);
			modal.querySelector('.iwlg-confirm-cancel').addEventListener('click', close);
			modal.querySelector('.iwlg-confirm-overlay').addEventListener('click', close);
			modal.querySelector('.iwlg-confirm-ok').addEventListener('click', function() {
				close();
				button.form.submit();
			});
		});
	});
	document.querySelectorAll('#iwlg-portal .iworks-license-gate-copy').forEach(function(button) {
		button.addEventListener('click', function() {
			var text = button.dataset.copy || '';
			if (navigator.clipboard) {
				if (navigator.clipboard.writeText) {
					navigator.clipboard.writeText(text);
				} else {
					var area = document.createElement('textarea');
					area.value = text;
					area.style.position = 'fixed';
					area.style.opacity = '0';
					document.body.appendChild(area);
					area.select();
					document.execCommand('copy');
					document.body.removeChild(area);
				}
			} else {
				var fallback = document.createElement('textarea');
				fallback.value = text;
				fallback.style.position = 'fixed';
				fallback.style.opacity = '0';
				document.body.appendChild(fallback);
				fallback.select();
				document.execCommand('copy');
				document.body.removeChild(fallback);
			}
			button.classList.add('is-copied');
			button.title = '<?php echo $copied; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_js() above. ?>';
			setTimeout(function() {
				button.classList.remove('is-copied');
			}, 1500);
		});
	});
	var dialogSetup = function(dialog, openCallback) {
		var close = function() { dialog.close(); };
		var cancel = dialog.querySelector('.iwlg-dialog-cancel');
		if (cancel) {
			cancel.addEventListener('click', close);
		}
		/**
		 * Click on the backdrop closes the dialog.
		 */
		dialog.addEventListener('click', function(event) {
			if (event.target === dialog) {
				close();
			}
		});
		/**
		 * Esc closes the dialog (native behavior, wired here as a
		 * fallback); Tab is trapped inside while the dialog is open.
		 */
		dialog.addEventListener('keydown', function(event) {
			if (!dialog.open) {
				return;
			}
			if ('Escape' === event.key) {
				event.preventDefault();
				close();
				return;
			}
			if ('Tab' !== event.key) {
				return;
			}
			var focusable = dialog.querySelectorAll('button, input, [href], select, textarea');
			var list = [];
			for (var i = 0; i < focusable.length; i++) {
				if (!focusable[i].disabled) {
					list.push(focusable[i]);
				}
			}
			if (!list.length) {
				return;
			}
			var first = list[0];
			var last = list[list.length - 1];
			if (event.shiftKey) {
				if (document.activeElement === first) {
					event.preventDefault();
					last.focus();
				}
			} else if (document.activeElement === last) {
				event.preventDefault();
				first.focus();
			}
		});
		if (openCallback) {
			openCallback(close);
		}
	};
	var changePasswordDialog = document.querySelector('#iwlg-portal .iwlg-change-password-dialog');
	if (changePasswordDialog) {
		dialogSetup(changePasswordDialog, function() {
			document.querySelectorAll('#iwlg-portal .iwlg-change-password').forEach(function(button) {
				button.addEventListener('click', function() {
					changePasswordDialog.querySelectorAll('input[type="password"]').forEach(function(field) {
						field.value = '';
					});
					changePasswordDialog.showModal();
					var first = changePasswordDialog.querySelector('input[type="password"]');
					if (first) {
						first.focus();
					}
				});
			});
			/**
			 * Re-open after a failed change (wrong current password,
			 * mismatch) so the user can fix it.
			 */
			if (changePasswordDialog.dataset.open) {
				changePasswordDialog.showModal();
				var first = changePasswordDialog.querySelector('input[type="password"]');
				if (first) {
					first.focus();
				}
			}
		});
	}
	var addDialog = document.querySelector('#iwlg-portal .iwlg-add-website-dialog');
	if (addDialog) {
		dialogSetup(addDialog, function() {
			document.querySelectorAll('#iwlg-portal .iwlg-add-website').forEach(function(button) {
				button.addEventListener('click', function() {
					var url = addDialog.querySelector('input[name="site_url"]');
					if (url) {
						url.value = '';
					}
					addDialog.showModal();
					if (url) {
						url.focus();
					}
				});
			});
			/**
			 * Re-open after a failed add (invalid, limit, error,
			 * unverified) so the user can fix the address.
			 */
			if (addDialog.dataset.open) {
				addDialog.showModal();
			}
		});
	}
	var generateDialog = document.querySelector('#iwlg-portal .iwlg-generate-license-dialog');
	if (generateDialog) {
		dialogSetup(generateDialog, function() {
			document.querySelectorAll('#iwlg-portal .iwlg-generate-license').forEach(function(button) {
				button.addEventListener('click', function() {
					var url = generateDialog.querySelector('input[name="site_url"]');
					if (url) {
						url.value = '';
					}
					generateDialog.showModal();
					if (url) {
						url.focus();
					}
				});
			});
			/**
			 * Re-open after a failed generate (invalid website) so the
			 * user can fix the address.
			 */
			if (generateDialog.dataset.open) {
				generateDialog.showModal();
			}
		});
	}
	/**
	 * Expiry change dialogs: one per collaborator license, opened by
	 * the pencil icon button with the matching license id.
	 */
	document.querySelectorAll('#iwlg-portal .iwlg-expiry-dialog').forEach(function(dialog) {
		dialogSetup(dialog, function(close) {
			var id = dialog.dataset.expiry;
			document.querySelectorAll('#iwlg-portal .iwlg-edit-expiry[data-expiry="' + id + '"]').forEach(function(button) {
				button.addEventListener('click', function() {
					var date = dialog.querySelector('input[name="expiry_date"]');
					dialog.showModal();
					if (date) {
						date.focus();
					}
				});
			});
		});
	});
	/**
	 * Connect-website dialogs: a "waiting" license gets a website and
	 * becomes active once the site is reachable.
	 */
	document.querySelectorAll('#iwlg-portal .iwlg-connect-site-dialog').forEach(function(dialog) {
		dialogSetup(dialog, function(close) {
			var id = dialog.dataset.license;
			document.querySelectorAll('#iwlg-portal .iwlg-connect-site[data-license="' + id + '"]').forEach(function(button) {
				button.addEventListener('click', function() {
					var url = dialog.querySelector('input[name="site_url"]');
					dialog.showModal();
					if (url) {
						url.focus();
					}
				});
			});
		});
	});
	/**
	 * Resend-key dialogs: show what will be sent, for which license
	 * and to which email before the user confirms.
	 */
	document.querySelectorAll('#iwlg-portal .iwlg-resend-dialog').forEach(function(dialog) {
		dialogSetup(dialog, function(close) {
			var id = dialog.dataset.license;
			document.querySelectorAll('#iwlg-portal .iwlg-resend[data-license="' + id + '"]').forEach(function(button) {
				button.addEventListener('click', function() {
					dialog.showModal();
				});
			});
		});
	});
	/**
	 * Show/hide masked license keys.
	 */
	document.querySelectorAll('#iwlg-portal .iwlg-show-key').forEach(function(button) {
		button.addEventListener('click', function() {
			var value = button.parentElement.querySelector('.iwlg-key-value');
			if (!value) {
				return;
			}
			var shown = 'true' === button.getAttribute('aria-pressed');
			button.setAttribute('aria-pressed', shown ? 'false' : 'true');
			value.textContent = shown ? value.dataset.masked : value.dataset.key;
			var label = shown ? button.dataset.labelShow : button.dataset.labelHide;
			if (label) {
				button.setAttribute('aria-label', label);
				button.title = label;
			}
		});
	});
	var editDialog = document.querySelector('#iwlg-portal .iwlg-edit-website-dialog');
	if (editDialog) {
		dialogSetup(editDialog, function() {
			document.querySelectorAll('#iwlg-portal .iwlg-edit-website').forEach(function(button) {
				button.addEventListener('click', function() {
					editDialog.querySelector('input[name="site_id"]').value = button.dataset.siteId || '';
					editDialog.querySelector('input[name="site_title"]').value = button.dataset.title || '';
					editDialog.querySelector('input[name="site_url"]').value = button.dataset.url || '';
					editDialog.showModal();
					var title = editDialog.querySelector('input[name="site_title"]');
					if (title) {
						title.focus();
					}
				});
			});
		});
	}
	/**
	 * All-versions dialogs: one per product, opened by the product
	 * name in the downloads table.
	 */
	document.querySelectorAll('#iwlg-portal .iwlg-versions-dialog').forEach(function(dialog) {
		dialogSetup(dialog);
		var pid = dialog.dataset.product;
		document.querySelectorAll('#iwlg-portal .iwlg-versions[data-product="' + pid + '"]').forEach(function(button) {
			button.addEventListener('click', function() {
				/**
				 * Only the flavor of the clicked row: rows of the other
				 * flavor are hidden, and the Package column becomes
				 * redundant so it is hidden too.
				 */
				var flavor = button.dataset.flavor || '';
				dialog.classList.toggle('iwlg-single-flavor', flavor !== '');
				dialog.querySelectorAll('tbody tr').forEach(function(tr) {
					tr.hidden = false;
					if (flavor !== '') {
						if (tr.dataset.flavor !== flavor) {
							tr.hidden = true;
						}
					}
				});
				dialog.showModal();
			});
		});
	});
})();
</script>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render a flash notice after a portal action.
	 *
	 * Actions redirect back with an `iwlg-msg` query arg; this turns the
	 * code into a short confirmation (or error) so the user can see the
	 * result of what they did.
	 *
	 * @since 1.0.0
	 * @return string HTML output, empty when there is no message.
	 */
	private function render_flash_notice(): string {
		$code = isset( $_GET['iwlg-msg'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only message.
		if ( '' === $code ) {
			return '';
		}
		$messages = array(
			'resend_ok'            => __( 'We sent the license key to your email address. If you do not see it, look in the spam folder.', 'iworks-license-gate' ),
			'resend_err'           => __( 'The email could not be sent. Please try again later or contact support.', 'iworks-license-gate' ),
			'site_deactivated'     => __( 'The plugin disconnected the website from the license.', 'iworks-license-gate' ),
			'site_deleted'         => __( 'The website was deleted.', 'iworks-license-gate' ),
			'site_delete_attached' => __( 'This website is connected to a product. If you want to delete it, disconnect it first.', 'iworks-license-gate' ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return '';
		}
		$class = in_array( $code, array( 'resend_err', 'site_delete_attached' ), true ) ? 'iworks-license-gate-error' : 'iworks-license-gate-notice';
		return sprintf(
			'<p class="%1$s">%2$s</p>',
			esc_attr( $class ),
			esc_html( $messages[ $code ] )
		);
	}

	/**
	 * Get the account menu items.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array{label: string, url: string, icon: string}>
	 */
	private function get_menu_items(): array {
		$base  = $this->get_portal_permalink();
		$icon  = static function ( string $path ): string {
			return sprintf(
				'<svg class="iworks-license-gate-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">%s</svg>',
				wp_kses(
					$path,
					array(
						'path'   => array(
							'd'               => true,
							'stroke-linecap'  => true,
							'stroke-linejoin' => true,
						),
						'circle' => array(
							'cx' => true,
							'cy' => true,
							'r'  => true,
						),
						'rect'   => array(
							'x'      => true,
							'y'      => true,
							'width'  => true,
							'height' => true,
							'rx'     => true,
						),
					)
				)
			);
		};
		$items = array();
		/**
		 * Collaborators get a "Licenses" section first: the licenses
		 * they generated, one page instead of a needle in the
		 * subscriptions haystack.
		 */
		if ( $this->is_collaborator() ) {
			$items['licenses'] = array(
				'label' => __( 'Generated licenses', 'iworks-license-gate' ),
				'icon'  => $icon( '<rect x="4" y="8" width="16" height="12" rx="2"/><path d="M4 12h16M8 8V6a2 2 0 012-2h4a2 2 0 012 2v2"/>' ),
			);
		}
		$items['subscriptions'] = array(
			'label' => __( 'Subscriptions', 'iworks-license-gate' ),
			'icon'  => $icon( '<circle cx="12" cy="12" r="9"/><path d="M12 7v10M9.5 9.5c0-1 1-1.7 2.5-1.7s2.5.7 2.5 1.7-1 1.5-2.5 1.8-2.5.8-2.5 1.8 1 1.7 2.5 1.7 2.5-.7 2.5-1.7"/>' ),
		);
		$items['websites']      = array(
			'label' => __( 'Websites', 'iworks-license-gate' ),
			'icon'  => $icon( '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.7 3.8 9S14.5 18.4 12 21c-2.5-2.6-3.8-5.7-3.8-9S9.5 5.6 12 3z"/>' ),
		);
		$items['downloads']     = array(
			'label' => __( 'Downloads', 'iworks-license-gate' ),
			'icon'  => $icon( '<path d="M12 4v11m0 0l-4-4m4 4l4-4M5 19h14"/>' ),
		);
		$items['orders']        = array(
			'label' => __( 'Orders', 'iworks-license-gate' ),
			'icon'  => $icon( '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M9 8h6M9 12h6M9 16h4"/>' ),
		);
		$items['billing']       = array(
			'label' => __( 'Billing Data', 'iworks-license-gate' ),
			'icon'  => $icon( '<path d="M4 10l8-6 8 6v9a1 1 0 01-1 1h-5v-6h-4v6H5a1 1 0 01-1-1z"/>' ),
		);
		$items['settings']      = array(
			'label' => __( 'Profile', 'iworks-license-gate' ),
			'icon'  => $icon( '<circle cx="12" cy="12" r="3"/><path d="M12 3v3m0 12v3M3 12h3m12 0h3M5.6 5.6l2.1 2.1m8.6 8.6l2.1 2.1m0-12.8l-2.1 2.1M7.7 16.3l-2.1 2.1"/>' ),
		);
		$items['payments']      = array(
			'label' => __( 'Payments', 'iworks-license-gate' ),
			'icon'  => $icon( '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M7 15h4"/>' ),
		);
		foreach ( $items as $slug => $item ) {
			$items[ $slug ]['url'] = add_query_arg( 'iwlg-section', $slug, $base );
		}
		return $items;
	}

	/**
	 * Render the set-password form for a valid reset key.
	 *
	 * The whole logged-out view collapses into this form: the key
	 * already proves the identity, so after setting the password the
	 * user is signed in and lands on the portal.
	 *
	 * @since 1.0.0
	 *
	 * @param string $login User login name from the reset link.
	 * @param string $key   One-time password reset key.
	 * @param string $token Confirmation token (alternative to $key,
	 *                      used by the confirmation flow).
	 * @return string
	 */
	private function render_reset_password_form( string $login, string $key, string $token = '' ): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( get_permalink() ? get_permalink() : home_url( '/' ) ); ?>" class="iworks-license-gate-reset">
			<?php wp_nonce_field( 'iworks-license-gate-reset' ); ?>
			<input type="hidden" name="login" value="<?php echo esc_attr( $login ); ?>" />
			<?php if ( '' !== $token ) : ?>
				<input type="hidden" name="iwlg-rp-token" value="<?php echo esc_attr( $token ); ?>" />
			<?php else : ?>
				<input type="hidden" name="iwlg-rp" value="<?php echo esc_attr( $key ); ?>" />
			<?php endif; ?>
			<p>
				<label for="iworks-license-gate-pass1"><?php esc_html_e( 'New password', 'iworks-license-gate' ); ?></label>
				<input type="password" name="pass1" id="iworks-license-gate-pass1" autocomplete="new-password" required />
			</p>
			<p>
				<label for="iworks-license-gate-pass2"><?php esc_html_e( 'Repeat new password', 'iworks-license-gate' ); ?></label>
				<input type="password" name="pass2" id="iworks-license-gate-pass2" autocomplete="new-password" required />
			</p>
			<input type="hidden" name="iworks_license_gate_reset" value="1" />
			<div class="wp-block-button"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Set new password', 'iworks-license-gate' ); ?></button></div>
			<p class="iworks-license-gate-register-note"><?php esc_html_e( 'This link works only once. After you save, you will be logged in.', 'iworks-license-gate' ); ?></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render the logged-out view (login + registration).
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_logged_out(): string {
		ob_start();
		$registration = isset( $_GET['iwlg-register'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-register'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$has_status   = '' !== $registration;
		if ( 'ok' === $registration ) {
			printf(
				'<p class="iworks-license-gate-notice" role="status">%s</p>',
				esc_html__( 'Check your email. We sent you a link to set your password and confirm your account.', 'iworks-license-gate' )
			);
		} elseif ( 'invalid' === $registration ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Please enter a valid email address.', 'iworks-license-gate' )
			);
		} elseif ( 'busy' === $registration ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Too many registration attempts. Please try again later.', 'iworks-license-gate' )
			);
		}
		$login_status = isset( $_GET['iwlg-login'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-login'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['iwlg-confirmed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf(
				'<p class="iworks-license-gate-notice" role="status">%s</p>',
				esc_html__( 'We confirmed your email address. Thank you! You can now log in.', 'iworks-license-gate' )
			);
		}
		if ( isset( $_GET['iwlg-confirm-status'] ) && 'failed' === sanitize_key( wp_unslash( $_GET['iwlg-confirm-status'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'This confirmation link is no longer valid. Your account may already be confirmed. Try to log in.', 'iworks-license-gate' )
			);
		}
		/**
		 * Lost-password notices. The "sent" notice is deliberately the
		 * same for existing and unknown addresses, so the form cannot
		 * be used to enumerate accounts.
		 */
		$lost_status = isset( $_GET['iwlg-lost'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-lost'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'sent' === $lost_status ) {
			printf(
				'<p class="iworks-license-gate-notice" role="status">%s</p>',
				esc_html__( 'If that email address is in our system, we sent you a link to set a new password. Check the spam folder too.', 'iworks-license-gate' )
			);
		} elseif ( 'invalid' === $lost_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'This password reset link is no longer valid. You can request a new link below.', 'iworks-license-gate' )
			);
		} elseif ( 'mismatch' === $lost_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'The passwords do not match. Please try again.', 'iworks-license-gate' )
			);
		} elseif ( 'failed' === $lost_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Something went wrong. Please try again.', 'iworks-license-gate' )
			);
		} elseif ( 'busy' === $lost_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Too many attempts. Please try again later.', 'iworks-license-gate' )
			);
		}
		/**
		 * A valid reset key (from the email link or the confirmation
		 * flow) replaces the whole login view with a set-password form.
		 */
		$rp_login = isset( $_GET['login'] ) ? sanitize_user( wp_unslash( $_GET['login'] ), true ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rp_key   = isset( $_GET['iwlg-rp'] ) ? sanitize_text_field( wp_unslash( $_GET['iwlg-rp'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $rp_login && '' !== $rp_key ) {
			$rp_check = check_password_reset_key( $rp_key, $rp_login );
			if ( $rp_check instanceof WP_User ) {
				return ob_get_clean() . $this->render_reset_password_form( $rp_login, $rp_key );
			}
		}
		/**
		 * Confirmation-flow variant: the set-password step rides on the
		 * confirmation token (idempotent, prefetch-safe) instead of the
		 * mutable reset key. See accounts::handle_confirmation().
		 */
		$rp_token = isset( $_GET['iwlg-rp-token'] ) ? sanitize_text_field( wp_unslash( $_GET['iwlg-rp-token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $rp_token ) {
			$rp_user = ( new iworks_iworks_license_gate_accounts() )->get_user_by_token( $rp_token );
			if ( $rp_user instanceof WP_User ) {
				/**
				 * Explain why the user is here: the email was just
				 * confirmed, and this is the last step before the
				 * account is ready.
				 */
				$notice = sprintf(
					'<p class="iworks-license-gate-notice" role="status">%s</p>',
					esc_html__( 'Your email address has been confirmed. Set a password for your account to finish.', 'iworks-license-gate' )
				);
				return ob_get_clean() . $notice . $this->render_reset_password_form( $rp_user->user_login, '', $rp_token );
			}
		}
		if ( 'failed' === $login_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Invalid username or password. Please try again.', 'iworks-license-gate' )
			);
		} elseif ( 'busy' === $login_status ) {
			printf(
				'<p class="iworks-license-gate-error" role="alert">%s</p>',
				esc_html__( 'Too many login attempts. Please try again later.', 'iworks-license-gate' )
			);
		}
		/**
		 * The three sections work as an accordion: the login form, the
		 * lost-password request and the registration form. Exactly one
		 * is open — the script below closes the others on toggle.
		 *
		 * Success statuses (registration accepted, reset link sent)
		 * open the LOGIN form: checking the email and coming back to
		 * log in is the next step. Error statuses keep their own form
		 * open so the user can correct and retry.
		 */
		$register_open = '' !== $registration && 'ok' !== $registration;
		$lost_open     = '' !== $lost_status && 'sent' !== $lost_status;
		$login_open    = ! $register_open && ! $lost_open;
		?>
		<details class="iworks-license-gate-login"<?php echo $login_open ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Existing account? Log in', 'iworks-license-gate' ); ?></summary>
		<?php
		echo wp_login_form(
			array(
				'echo'           => false,
				'id_prefix'      => 'iworks-license-gate-',
				'label_username' => __( 'Email', 'iworks-license-gate' ),
			)
		);
		?>
		</details>
		<details class="iworks-license-gate-lost-password"<?php echo $lost_open ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Forgot your password?', 'iworks-license-gate' ); ?></summary>
			<form method="post" action="<?php echo esc_url( get_permalink() ? get_permalink() : home_url( '/' ) ); ?>">
				<?php wp_nonce_field( 'iworks-license-gate-lost' ); ?>
				<p>
					<label for="iworks-license-gate-lost-email"><?php esc_html_e( 'Email address', 'iworks-license-gate' ); ?></label>
					<input type="email" name="email" id="iworks-license-gate-lost-email" required />
				</p>
				<input type="hidden" name="iworks_license_gate_lost" value="1" />
				<div class="wp-block-button"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Send reset link', 'iworks-license-gate' ); ?></button></div>
				<p class="iworks-license-gate-register-note"><?php esc_html_e( 'We will email you a link to set a new password.', 'iworks-license-gate' ); ?></p>
			</form>
		</details>
		<?php
		if ( 1 === intval( $this->get_option_value( 'portal_allow_registration' ) ) ) {
			if ( 1 !== intval( $this->get_option_value( 'create_account' ) ) ) {
				?>
				<details class="iworks-license-gate-register">
					<summary><?php esc_html_e( 'No account yet? Register', 'iworks-license-gate' ); ?></summary>
					<p class="iworks-license-gate-register-note">
						<?php esc_html_e( 'Account creation is currently disabled. Licenses go to your email only. After your purchase, you will get the license key at the email address that you used for payment.', 'iworks-license-gate' ); ?>
					</p>
				</details>
				<?php
			} else {
				?>
			<details class="iworks-license-gate-register"<?php echo $register_open ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'No account yet? Register', 'iworks-license-gate' ); ?></summary>
				<form method="post" action="<?php echo esc_url( get_permalink() ? get_permalink() : home_url( '/' ) ); ?>">
					<?php wp_nonce_field( 'iworks-license-gate-register' ); ?>
					<p>
						<label for="iworks-license-gate-register-email"><?php esc_html_e( 'Email address', 'iworks-license-gate' ); ?></label>
						<input type="email" name="email" id="iworks-license-gate-register-email" required />
					</p>
					<input type="hidden" name="iworks_license_gate_register" value="1" />
					<div class="wp-block-button"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Register', 'iworks-license-gate' ); ?></button></div>
					<p class="iworks-license-gate-register-note"><?php esc_html_e( 'We will email you a link to set your password. After purchase your licenses will appear here automatically.', 'iworks-license-gate' ); ?></p>
				</form>
			</details>
				<?php
			}
		} else {
			?>
			<details class="iworks-license-gate-register">
				<summary><?php esc_html_e( 'No account yet? Register', 'iworks-license-gate' ); ?></summary>
				<p class="iworks-license-gate-register-note">
					<?php esc_html_e( 'Registration on the portal is currently disabled. Please contact us if you need an account.', 'iworks-license-gate' ); ?>
				</p>
			</details>
			<?php
		}
		return (string) ob_get_clean();
	}

	/**
	 * Render one account section.
	 *
	 * @since 1.0.0
	 *
	 * @param string $section Section slug.
	 * @return string
	 */
	private function render_section( string $section ): string {
		ob_start();
		if ( isset( $_GET['iwlg-confirmed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf(
				'<p class="iworks-license-gate-notice">%s</p>',
				esc_html__( 'We confirmed your email address. Thank you! You can now log in. Use "Lost your password?" to set your password for the first time.', 'iworks-license-gate' )
			);
		}
		if ( isset( $_GET['iwlg-confirm'] ) && 'failed' === sanitize_key( wp_unslash( $_GET['iwlg-confirm'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf(
				'<p class="iworks-license-gate-error">%s</p>',
				esc_html__( 'This confirmation link is no longer valid. Your account may already be confirmed. Try to log in.', 'iworks-license-gate' )
			);
		}
		switch ( $section ) {
			case 'licenses':
				echo $this->render_section_licenses(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'websites':
				echo $this->render_section_websites(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'downloads':
				echo $this->render_section_downloads(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'orders':
				echo $this->render_section_orders(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'payments':
				echo $this->render_section_payments(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'billing':
				echo $this->render_section_billing(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			case 'settings':
				echo $this->render_section_settings(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
			default:
				echo $this->render_section_subscriptions(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal, escaped.
				break;
		}
		return (string) ob_get_clean();
	}

	/**
	 * Get the licenses of the current user joined with product data.
	 *
	 * @since 1.0.0
	 *
	 * @return array[] Each: license row + 'product' row or null.
	 */
	private function get_licenses_with_products(): array {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return array();
		}
		$rows = array();
		foreach ( $this->get_my_licenses() as $license ) {
			$license['product'] = $licenses->get_product( intval( $license['product_id'] ) );
			$rows[]             = $license;
		}
		return $rows;
	}

	/**
	 * Licenses section (collaborators only): the free licenses the
	 * collaborator generated, with the generate form and expiry
	 * controls on one page.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_licenses(): string {
		if ( ! $this->is_collaborator() ) {
			return $this->render_section_subscriptions();
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		ob_start();
		/**
		 * Status notes for the collaborator actions (generate license,
		 * change generated-license expiry).
		 */
		$sub_status = isset( $_GET['iwlg-sub'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-sub'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sub_notes  = array(
			'generated'          => array( 'iworks-license-gate-notice', __( 'New license generated.', 'iworks-license-gate' ) ),
			'site_invalid'       => array( 'iworks-license-gate-error', __( 'Please enter a valid website address.', 'iworks-license-gate' ) ),
			'website_connected'  => array( 'iworks-license-gate-notice', __( 'Website connected to the license.', 'iworks-license-gate' ) ),
			'website_unverified' => array( 'iworks-license-gate-error', __( 'Website added, but it is not reachable yet, so the license is still waiting. We will check it again automatically.', 'iworks-license-gate' ) ),
			'already_connected'  => array( 'iworks-license-gate-error', __( 'This license is already connected to a website. Delete it and generate a new one to use a different website.', 'iworks-license-gate' ) ),
			'license_deleted'    => array( 'iworks-license-gate-notice', __( 'License deleted.', 'iworks-license-gate' ) ),
			'expiry'             => array( 'iworks-license-gate-notice', __( 'License expiry date changed.', 'iworks-license-gate' ) ),
			'expiry_invalid'     => array( 'iworks-license-gate-error', __( 'Please enter a valid future expiry date.', 'iworks-license-gate' ) ),
			'error'              => array( 'iworks-license-gate-error', __( 'Something went wrong. Please try again.', 'iworks-license-gate' ) ),
		);
		if ( $sub_status && isset( $sub_notes[ $sub_status ] ) ) {
			printf(
				'<p class="%1$s">%2$s</p>',
				esc_attr( $sub_notes[ $sub_status ][0] ),
				esc_html( $sub_notes[ $sub_status ][1] )
			);
		}
		/**
		 * Generate a new free license in a dialog: the product is
		 * required, the website is optional (a license without a site
		 * stays in the "waiting" state); the key ends with the
		 * collaborator's static ID.
		 */
		$products = $licenses->get_products();
		?>
		<div class="iworks-license-gate-section-header">
			<h2><?php esc_html_e( 'Generated licenses', 'iworks-license-gate' ); ?></h2>
			<?php if ( ! empty( $products ) ) : ?>
				<button type="button" class="iworks-license-gate-button iwlg-generate-license"><span aria-hidden="true">+ </span><?php esc_html_e( 'Generate license', 'iworks-license-gate' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
		if ( ! empty( $products ) ) {
			?>
			<dialog class="iworks-license-gate-dialog iwlg-generate-license-dialog" aria-labelledby="iwlg-generate-title"<?php echo in_array( $sub_status, array( 'site_invalid' ), true ) ? ' data-open="1"' : ''; ?>>
				<form method="post" class="iworks-license-gate-form">
					<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
					<input type="hidden" name="iworks_license_gate_action" value="generate_license" />
					<input type="hidden" name="iwlg_section" value="licenses" />
					<h3 id="iwlg-generate-title"><?php esc_html_e( 'Generate license', 'iworks-license-gate' ); ?></h3>
					<p>
						<label for="iwlg-generate-product"><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></label>
						<select name="product_id" id="iwlg-generate-product">
							<?php foreach ( $products as $product ) : ?>
								<option value="<?php echo esc_attr( $product['id'] ); ?>"><?php echo esc_html( sprintf( '%s (%s)', $product['name'], $product['slug'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="iwlg-generate-site"><?php esc_html_e( 'Website address', 'iworks-license-gate' ); ?></label>
						<input type="url" name="site_url" id="iwlg-generate-site" placeholder="https://example.com" />
					</p>
					<p class="iworks-license-gate-register-note"><?php esc_html_e( 'Optional: the license starts in the waiting state and you can connect a website later. Without a website it cannot be used. The plugin fetches the website name from the page title.', 'iworks-license-gate' ); ?></p>
					<div class="iworks-license-gate-dialog-buttons">
						<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
						<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Generate license', 'iworks-license-gate' ); ?></button>
					</div>
				</form>
			</dialog>
			<?php
		}
		$generated = array_values(
			array_filter(
				$this->get_licenses_with_products(),
				static function ( $license ) {
					return 'collaborator' === ( $license['origin'] ?? '' );
				}
			)
		);
		if ( empty( $generated ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'You have not generated any licenses yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		global $wpdb;
		$c_table = $licenses->get_db()->get_table( 'license_sites' );
		foreach ( $generated as $license ) {
			$this->render_license( $licenses, $license, $c_table, 'licenses' );
		}
		return (string) ob_get_clean();
	}

	/**
	 * Subscriptions section: licenses with their sites.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_subscriptions(): string {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		/**
		 * Collaborator-generated licenses live in the Licenses section
		 * only; Subscriptions lists purchased licenses.
		 */
		$my_licenses = array_values(
			array_filter(
				$this->get_licenses_with_products(),
				static function ( $license ) {
					return 'collaborator' !== ( $license['origin'] ?? '' );
				}
			)
		);
		ob_start();
		if ( empty( $my_licenses ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'You have no subscriptions yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		echo '<h2>' . esc_html__( 'Subscriptions', 'iworks-license-gate' ) . '</h2>';
		/**
		 * Sort fresh first (in case the stored order differs) and
		 * filter by status, defaulting to active.
		 */
		usort(
			$my_licenses,
			static function ( $a, $b ) {
				return strcmp( (string) $b['created_at'], (string) $a['created_at'] );
			}
		);
		$statuses = array_values( array_unique( wp_list_pluck( $my_licenses, 'status' ) ) );
		sort( $statuses );
		$filter = isset( $_GET['iwlg-sub-filter'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-sub-filter'] ) ) : 'active'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $filter, $statuses, true ) ) {
			$filter = 'active';
		}
		$filtered = array_values(
			array_filter(
				$my_licenses,
				static function ( $license ) use ( $filter ) {
					return $filter === $license['status'];
				}
			)
		);
		if ( empty( $filtered ) ) {
			$filtered = $my_licenses;
			$filter   = '';
		}
		if ( count( $statuses ) > 1 ) {
			$base_url = add_query_arg( 'iwlg-section', 'subscriptions', $this->get_portal_permalink() );
			?>
			<nav class="iworks-license-gate-filter" aria-label="<?php esc_attr_e( 'Filter subscriptions by status', 'iworks-license-gate' ); ?>">
				<?php foreach ( $statuses as $status ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'iwlg-sub-filter', $status, $base_url ) ); ?>#iwlg-portal" class="<?php echo esc_attr( $status === $filter ? 'is-active' : '' ); ?>">
						<?php echo esc_html( $status ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php
		}
		/**
		 * Status notes for the collaborator actions (generate license,
		 * change generated-license expiry).
		 */
		$sub_status = isset( $_GET['iwlg-sub'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-sub'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sub_notes  = array(
			'generated'      => array( 'iworks-license-gate-notice', __( 'New license generated.', 'iworks-license-gate' ) ),
			'expiry'         => array( 'iworks-license-gate-notice', __( 'License expiry date changed.', 'iworks-license-gate' ) ),
			'expiry_invalid' => array( 'iworks-license-gate-error', __( 'Please enter a valid future expiry date.', 'iworks-license-gate' ) ),
			'error'          => array( 'iworks-license-gate-error', __( 'Something went wrong. Please try again.', 'iworks-license-gate' ) ),
		);
		if ( $sub_status && isset( $sub_notes[ $sub_status ] ) ) {
			printf(
				'<p class="%1$s">%2$s</p>',
				esc_attr( $sub_notes[ $sub_status ][0] ),
				esc_html( $sub_notes[ $sub_status ][1] )
			);
		}
		/**
		 * License generation lives in the Licenses section (with the
		 * product + website dialog); Subscriptions only lists them.
		 */
		global $wpdb;
		$c_table = $licenses->get_db()->get_table( 'license_sites' );
		foreach ( $filtered as $license ) {
			$this->render_license( $licenses, $license, $c_table );
		}
		return (string) ob_get_clean();
	}

	/**
	 * Render a single license with its connected site.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param array                               $license  License row (+ product).
	 * @param string                              $c_table  License-site connector table name.
	 * @param string                              $section  Portal section slug.
	 * @return void
	 */
	private function render_license( iworks_iworks_license_gate_licenses $licenses, array $license, string $c_table, string $section = 'subscriptions' ) {
		global $wpdb;
		$product = $license['product'];
		$items   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT s.* FROM {$c_table} c INNER JOIN {$licenses->get_db()->get_table( 'sites' )} s ON s.id = c.site_id WHERE c.license_id = %d ORDER BY c.created_at DESC, c.id DESC", intval( $license['id'] ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		?>
		<div class="iworks-license-gate-license">
			<div class="iworks-license-gate-license-head">
				<div class="iworks-license-gate-license-info">
					<h3><?php echo esc_html( $product ? $product['name'] : __( 'License', 'iworks-license-gate' ) ); ?></h3>
					<p class="iworks-license-gate-license-meta">
						<?php $this->render_license_key( (string) $license['license_key'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped. ?>
						<span class="iworks-license-gate-status iworks-license-gate-status-<?php echo esc_attr( $license['status'] ); ?>">
							<?php echo esc_html( $license['status'] ); ?>
						</span>
						<?php
						if ( ! empty( $license['expiry_date'] ) ) {
							printf(
								/* translators: %s: expiry date */
								esc_html__( 'Valid until %s', 'iworks-license-gate' ),
								esc_html( $license['expiry_date'] )
							);
						}
						?>
					</p>
				</div>
				<div class="iworks-license-gate-license-actions">
					<?php if ( 'collaborator' === ( $license['origin'] ?? '' ) && empty( $items ) ) : ?>
						<button type="button" class="iworks-license-gate-icon iwlg-connect-site" data-license="<?php echo esc_attr( $license['id'] ); ?>" aria-label="<?php esc_attr_e( 'Connect website', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Connect website', 'iworks-license-gate' ); ?>">
							<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M8 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13Zm-5 3h10m-11 3.5h12m-11 3.5h10M8 1.5c-1.8 1.7-2.7 3.9-2.7 6.5S6.2 13.3 8 14.5c1.8-1.2 2.7-3.9 2.7-6.5S9.8 3.2 8 1.5Z" fill="none" stroke="currentColor" stroke-width="1.1" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>
					<?php endif; ?>
					<?php if ( 'collaborator' === ( $license['origin'] ?? '' ) ) : ?>
						<button type="button" class="iworks-license-gate-icon iwlg-edit-expiry" data-expiry="<?php echo esc_attr( $license['id'] ); ?>" aria-label="<?php esc_attr_e( 'Change expiry date', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Change expiry date', 'iworks-license-gate' ); ?>">
							<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M11.3 2.2l2.5 2.5L5.5 13H3v-2.5l8.3-8.3ZM10 3.5l2.5 2.5" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>
					<?php endif; ?>
					<button type="button" class="iworks-license-gate-icon iwlg-resend" data-license="<?php echo esc_attr( $license['id'] ); ?>" aria-label="<?php esc_attr_e( 'Resend license key by email', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Resend key by email', 'iworks-license-gate' ); ?>">
						<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M1.5 3.5h13v9h-13v-9Zm0 .5 6.5 5 6.5-5" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</button>
					<dialog class="iworks-license-gate-dialog iwlg-resend-dialog" data-license="<?php echo esc_attr( $license['id'] ); ?>" aria-labelledby="iwlg-resend-title-<?php echo esc_attr( $license['id'] ); ?>">
						<form method="post" class="iworks-license-gate-form">
							<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
							<input type="hidden" name="iworks_license_gate_action" value="resend_key" />
							<input type="hidden" name="license_id" value="<?php echo esc_attr( $license['id'] ); ?>" />
							<input type="hidden" name="iwlg_section" value="<?php echo esc_attr( $section ); ?>" />
							<h3 id="iwlg-resend-title-<?php echo esc_attr( $license['id'] ); ?>"><?php esc_html_e( 'Resend license key', 'iworks-license-gate' ); ?></h3>
							<p class="iworks-license-gate-register-note"><?php esc_html_e( 'The license key will be sent again by email to the address below.', 'iworks-license-gate' ); ?></p>
							<table class="iworks-license-gate-sites">
								<tbody>
									<tr>
										<th scope="row"><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
										<td><?php echo esc_html( $product ? $product['name'] : '—' ); ?></td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'License key', 'iworks-license-gate' ); ?></th>
										<td><code><?php echo esc_html( (string) $license['license_key'] ); ?></code></td>
									</tr>
									<?php if ( ! empty( $license['expiry_date'] ) ) : ?>
										<tr>
											<th scope="row"><?php esc_html_e( 'Valid until', 'iworks-license-gate' ); ?></th>
											<td><?php echo esc_html( (string) $license['expiry_date'] ); ?></td>
										</tr>
									<?php endif; ?>
									<tr>
										<th scope="row"><?php esc_html_e( 'Email', 'iworks-license-gate' ); ?></th>
										<td><?php echo esc_html( (string) ( $license['owner_email'] ?? '' ) ); ?></td>
									</tr>
								</tbody>
							</table>
							<div class="iworks-license-gate-dialog-buttons">
								<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
								<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Send', 'iworks-license-gate' ); ?></button>
							</div>
						</form>
					</dialog>
					<?php if ( 'collaborator' === ( $license['origin'] ?? '' ) && 'licenses' === $section ) : ?>
						<form method="post" class="iworks-license-gate-delete-license">
							<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
							<input type="hidden" name="iworks_license_gate_action" value="delete_license" />
							<input type="hidden" name="license_id" value="<?php echo esc_attr( $license['id'] ); ?>" />
							<input type="hidden" name="iwlg_section" value="<?php echo esc_attr( $section ); ?>" />
							<button type="submit" class="iworks-license-gate-icon" data-title="<?php esc_attr_e( 'Delete license', 'iworks-license-gate' ); ?>" data-confirm="<?php esc_attr_e( 'Delete this license permanently?', 'iworks-license-gate' ); ?>" data-confirm2="<?php esc_attr_e( 'The connected website will be disconnected.', 'iworks-license-gate' ); ?>" data-key="<?php echo esc_attr( $license['license_key'] ); ?>" data-site="<?php echo esc_attr( ! empty( $items ) ? ( ! empty( $items[0]['title'] ) ? $items[0]['title'] : $items[0]['url'] ) : '' ); ?>" data-email="<?php echo esc_attr( (string) ( $license['owner_email'] ?? '' ) ); ?>" data-cancel="<?php esc_attr_e( 'Cancel', 'iworks-license-gate' ); ?>" data-ok="<?php esc_attr_e( 'Delete', 'iworks-license-gate' ); ?>" aria-label="<?php esc_attr_e( 'Delete license', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Delete', 'iworks-license-gate' ); ?>">
								<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M2.5 4.5h11M6.5 4.5V3a1 1 0 0 1 1-1h1a1 1 0 0 1 1 1v1.5M4 4.5l.8 9a1.5 1.5 0 0 0 1.5 1.4h3.4a1.5 1.5 0 0 0 1.5-1.4l.8-9M6.7 7.5v4.5M9.3 7.5v4.5" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
							</button>
						</form>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( empty( $items ) ) : ?>
				<p class="iworks-license-gate-no-sites"><?php esc_html_e( 'No sites are connected to this license.', 'iworks-license-gate' ); ?></p>
			<?php else : ?>
				<table class="iworks-license-gate-sites">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Website name', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Last check', 'iworks-license-gate' ); ?></th>
							<th><span class="iwlg-sr-only"><?php esc_html_e( 'Actions', 'iworks-license-gate' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td><?php echo esc_html( ! empty( $item['title'] ) ? $item['title'] : '—' ); ?></td>
								<td><a href="<?php echo esc_url( (string) $item['site_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $item['site_url'] ); ?></a></td>
								<td><?php echo esc_html( $item['status'] ); ?></td>
								<td><?php echo esc_html( (string) $item['last_check'] ); ?></td>
								<td class="iworks-license-gate-actions">
									<?php if ( 'collaborator' !== ( $license['origin'] ?? '' ) && in_array( $item['status'], array( 'active', 'unverified' ), true ) ) : ?>
										<form method="post">
											<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
											<input type="hidden" name="iworks_license_gate_action" value="deactivate_site" />
											<input type="hidden" name="site_id" value="<?php echo esc_attr( $item['id'] ); ?>" />
											<input type="hidden" name="iwlg_section" value="<?php echo esc_attr( $section ); ?>" />
											<div class="wp-block-button is-style-outline is-style-outline--2"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Deactivate', 'iworks-license-gate' ); ?></button></div>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php if ( 'collaborator' === ( $license['origin'] ?? '' ) && empty( $items ) ) : ?>
				<dialog class="iworks-license-gate-dialog iwlg-connect-site-dialog" data-license="<?php echo esc_attr( $license['id'] ); ?>" aria-labelledby="iwlg-connect-title-<?php echo esc_attr( $license['id'] ); ?>">
					<form method="post" class="iworks-license-gate-form">
						<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
						<input type="hidden" name="iworks_license_gate_action" value="connect_license_site" />
						<input type="hidden" name="license_id" value="<?php echo esc_attr( $license['id'] ); ?>" />
						<input type="hidden" name="iwlg_section" value="<?php echo esc_attr( $section ); ?>" />
						<h3 id="iwlg-connect-title-<?php echo esc_attr( $license['id'] ); ?>"><?php esc_html_e( 'Connect website', 'iworks-license-gate' ); ?></h3>
						<p>
							<label for="iwlg-connect-url-<?php echo esc_attr( $license['id'] ); ?>"><?php esc_html_e( 'Website address', 'iworks-license-gate' ); ?></label>
							<input type="url" name="site_url" id="iwlg-connect-url-<?php echo esc_attr( $license['id'] ); ?>" placeholder="https://example.com" required />
						</p>
						<p class="iworks-license-gate-register-note"><?php esc_html_e( 'This license is waiting for a website. A website can be connected only once. When a reachable website is connected, the license becomes active.', 'iworks-license-gate' ); ?></p>
						<div class="iworks-license-gate-dialog-buttons">
							<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
							<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Connect website', 'iworks-license-gate' ); ?></button>
						</div>
					</form>
				</dialog>
			<?php endif; ?>
			<?php if ( 'collaborator' === ( $license['origin'] ?? '' ) ) : ?>
				<dialog class="iworks-license-gate-dialog iwlg-expiry-dialog" data-expiry="<?php echo esc_attr( $license['id'] ); ?>" aria-labelledby="iwlg-expiry-title-<?php echo esc_attr( $license['id'] ); ?>">
					<form method="post" class="iworks-license-gate-form">
						<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
						<input type="hidden" name="iworks_license_gate_action" value="set_license_expiry" />
						<input type="hidden" name="license_id" value="<?php echo esc_attr( $license['id'] ); ?>" />
						<input type="hidden" name="iwlg_section" value="<?php echo esc_attr( $section ); ?>" />
						<h3 id="iwlg-expiry-title-<?php echo esc_attr( $license['id'] ); ?>"><?php esc_html_e( 'Change expiry date', 'iworks-license-gate' ); ?></h3>
						<p>
							<label for="iwlg-expiry-<?php echo esc_attr( $license['id'] ); ?>"><?php esc_html_e( 'Valid until', 'iworks-license-gate' ); ?></label>
							<input type="date" name="expiry_date" id="iwlg-expiry-<?php echo esc_attr( $license['id'] ); ?>" value="<?php echo esc_attr( substr( (string) ( $license['expiry_date'] ?? '' ), 0, 10 ) ); ?>" required />
						</p>
						<div class="iworks-license-gate-dialog-buttons">
							<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
							<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Save', 'iworks-license-gate' ); ?></button>
						</div>
					</form>
				</dialog>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Websites section: all sites of the user + add form.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_websites(): string {
		global $wpdb;
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		$db      = $licenses->get_db();
		$s_table = $db->get_table( 'sites' );
		$c_table = $db->get_table( 'license_sites' );
		$l_table = $db->get_table( 'licenses' );
		$user    = wp_get_current_user();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sites       = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*, c.license_id, l.license_key, l.product_id FROM {$s_table} s LEFT JOIN {$c_table} c ON c.site_id = s.id LEFT JOIN {$l_table} l ON l.id = c.license_id WHERE s.user_id = %d ORDER BY s.created_at DESC, s.id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user->ID
			),
			ARRAY_A
		);
		$status_note = array(
			'added'      => __( 'Website added and verified.', 'iworks-license-gate' ),
			'unverified' => __( 'Website added, but we could not confirm that it is reachable. We flagged it. We will check it again automatically.', 'iworks-license-gate' ),
			'invalid'    => __( 'Please enter a valid website address.', 'iworks-license-gate' ),
			'exists'     => __( 'This website is already in your list.', 'iworks-license-gate' ),
			'limit'      => __( 'Each subscription can be connected to one website. All your subscriptions already have one.', 'iworks-license-gate' ),
			'error'      => __( 'Something went wrong. Please try again.', 'iworks-license-gate' ),
		);
		ob_start();
		$website_status = isset( $_GET['iwlg-website'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-website'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $website_status && isset( $status_note[ $website_status ] ) ) {
			$class = 'iworks-license-gate-error';
			if ( in_array( $website_status, array( 'added', 'unverified' ), true ) ) {
				$class = 'iworks-license-gate-notice';
			} elseif ( 'exists' === $website_status ) {
				$class = 'iworks-license-gate-warning';
			}
			printf(
				'<p class="%1$s">%2$s</p>',
				esc_attr( $class ),
				esc_html( $status_note[ $website_status ] )
			);
		}
		?>
		<div class="iworks-license-gate-section-header">
			<h2><?php esc_html_e( 'Websites', 'iworks-license-gate' ); ?></h2>
			<button type="button" class="iworks-license-gate-button iwlg-add-website"><span aria-hidden="true">+ </span><?php esc_html_e( 'Add website', 'iworks-license-gate' ); ?></button>
		</div>
		<?php
		if ( empty( $sites ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'No websites connected yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		?>
		<?php
		// Group by website so each site appears once, with all its attached products.
		$grouped = array();
		foreach ( $sites as $site ) {
			$id = intval( $site['id'] );
			if ( ! isset( $grouped[ $id ] ) ) {
				$site['products'] = array();
				$grouped[ $id ]   = $site;
			}
			if ( ! empty( $site['license_id'] ) ) {
				$product = $licenses->get_product( intval( $site['product_id'] ) );
				if ( $product ) {
					$grouped[ $id ]['products'][ intval( $site['license_id'] ) ] = $product['name'];
				}
			}
		}
		?>
		<table class="iworks-license-gate-sites">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Website name', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Website', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
					<th><span class="iwlg-sr-only"><?php esc_html_e( 'Actions', 'iworks-license-gate' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $grouped as $site ) : ?>
					<tr>
						<td><?php echo esc_html( '' !== (string) $site['title'] ? $site['title'] : '—' ); ?></td>
						<td><a href="<?php echo esc_url( (string) $site['site_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $site['site_url'] ); ?></a></td>
						<td><?php echo esc_html( ! empty( $site['products'] ) ? implode( ', ', $site['products'] ) : '—' ); ?></td>
						<td>
							<span class="iworks-license-gate-status iworks-license-gate-status-<?php echo esc_attr( $site['status'] ); ?>">
								<?php echo esc_html( 'unverified' === $site['status'] ? __( 'unverified', 'iworks-license-gate' ) : __( 'verified', 'iworks-license-gate' ) ); ?>
							</span>
						</td>
						<td class="iworks-license-gate-actions">
							<?php if ( empty( $site['products'] ) ) : ?>
								<form method="post" class="iworks-license-gate-site-delete">
									<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
									<input type="hidden" name="iworks_license_gate_action" value="delete_site" />
									<input type="hidden" name="site_id" value="<?php echo esc_attr( $site['id'] ); ?>" />
									<input type="hidden" name="iwlg_section" value="websites" />
									<button type="submit" class="iworks-license-gate-icon" data-title="<?php esc_attr_e( 'Delete website', 'iworks-license-gate' ); ?>" data-confirm="<?php esc_attr_e( 'Delete this website permanently?', 'iworks-license-gate' ); ?>" data-cancel="<?php esc_attr_e( 'Cancel', 'iworks-license-gate' ); ?>" data-ok="<?php esc_attr_e( 'Delete', 'iworks-license-gate' ); ?>" data-site="<?php echo esc_attr( '' !== (string) $site['title'] ? $site['title'] : $site['site_url'] ); ?>" data-url="<?php echo esc_attr( (string) $site['site_url'] ); ?>" aria-label="<?php esc_attr_e( 'Delete website', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Delete', 'iworks-license-gate' ); ?>">
										<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M2.5 4.5h11M6.5 4.5V3a1 1 0 0 1 1-1h1a1 1 0 0 1 1 1v1.5M4 4.5l.8 9a1.5 1.5 0 0 0 1.5 1.4h3.4a1.5 1.5 0 0 0 1.5-1.4l.8-9M6.7 7.5v4.5M9.3 7.5v4.5" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
									</button>
								</form>
							<?php endif; ?>
							<button type="button" class="iworks-license-gate-icon iworks-license-gate-button iwlg-edit-website" aria-label="<?php esc_attr_e( 'Edit website', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Edit', 'iworks-license-gate' ); ?>" data-site="<?php echo esc_attr( '' !== (string) $site['title'] ? $site['title'] : $site['site_url'] ); ?>" data-title="<?php echo esc_attr( (string) $site['title'] ); ?>" data-url="<?php echo esc_attr( (string) $site['site_url'] ); ?>" data-site-id="<?php echo esc_attr( $site['id'] ); ?>">
									<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M11.3 2.2a1.5 1.5 0 0 1 2.1 2.1L5.6 12.1l-3 .9.9-3 7.8-7.8ZM9.9 3.6l2.5 2.5" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
							</button>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<dialog class="iworks-license-gate-dialog iwlg-add-website-dialog" aria-labelledby="iwlg-add-website-title"<?php echo in_array( $website_status, array( 'invalid', 'limit', 'error', 'unverified' ), true ) ? ' data-open="1"' : ''; ?>>
			<form method="post" class="iworks-license-gate-form">
				<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
				<input type="hidden" name="iworks_license_gate_action" value="add_website" />
				<input type="hidden" name="iwlg_section" value="websites" />
				<h3 id="iwlg-add-website-title"><?php esc_html_e( 'Add website', 'iworks-license-gate' ); ?></h3>
				<p>
					<label for="iwlg-website-url"><?php esc_html_e( 'Website address', 'iworks-license-gate' ); ?></label>
					<input type="url" name="site_url" id="iwlg-website-url" placeholder="https://example.com" required />
				</p>
				<p class="iworks-license-gate-register-note"><?php esc_html_e( 'You can add any number of websites. The plugin fetches the website name from the page title. If the website is unreachable now, the plugin adds it, flags it, and checks it again automatically.', 'iworks-license-gate' ); ?></p>
				<div class="iworks-license-gate-dialog-buttons">
					<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
					<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Add website', 'iworks-license-gate' ); ?></button>
				</div>
			</form>
		</dialog>
		<dialog class="iworks-license-gate-dialog iwlg-edit-website-dialog" aria-labelledby="iwlg-edit-website-title">
			<form method="post" class="iworks-license-gate-form">
				<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
				<input type="hidden" name="iworks_license_gate_action" value="edit_website" />
				<input type="hidden" name="site_id" value="" />
				<input type="hidden" name="iwlg_section" value="websites" />
				<h3 id="iwlg-edit-website-title"><?php esc_html_e( 'Edit website', 'iworks-license-gate' ); ?></h3>
				<p>
					<label for="iwlg-edit-title"><?php esc_html_e( 'Website name', 'iworks-license-gate' ); ?></label>
					<input type="text" name="site_title" id="iwlg-edit-title" value="" />
				</p>
				<p>
					<label for="iwlg-edit-url"><?php esc_html_e( 'Website address', 'iworks-license-gate' ); ?></label>
					<input type="url" name="site_url" id="iwlg-edit-url" value="" required />
				</p>
				<p class="iworks-license-gate-register-note"><?php esc_html_e( 'If you change the website address, the plugin checks the site again. It fetches the name from the page title, unless you type your own.', 'iworks-license-gate' ); ?></p>
				<div class="iworks-license-gate-dialog-buttons">
					<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
					<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Save changes', 'iworks-license-gate' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Downloads section: owned products with protected ZIP download.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_downloads(): string {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		$collaborator = '';
		if ( $this->is_collaborator() ) {
			$collaborator = iworks_iworks_license_gate_accounts::get_collaborator_id( get_current_user_id() );
		}
		$products       = array();
		$owned_products = array();
		if ( '' !== $collaborator ) {
			/**
			 * Collaborators: every product, in both flavors, with the
			 * download link bound to the collaborator ID + a nonce.
			 */
			foreach ( $licenses->get_products() as $product ) {
				/**
				 * The products table row carries no version of record:
				 * the current version is the newest published row in
				 * the versions table (same as get_product()).
				 */
				$version = (string) ( $product['version'] ?? '' );
				if ( '' === $version ) {
					$version = $licenses->get_current_product_version( intval( $product['id'] ) );
				}
				/**
				 * Only list packages that are actually on disk; the
				 * availability result is cached per product + flavor
				 * and flushed on product/version changes. The paid and
				 * free rows are gated independently.
				 */
				$check            = $product;
				$check['version'] = $version;
				if ( $licenses->is_package_available( $check, 'paid' ) ) {
					$products[] = array(
						'product' => $product,
						'flavor'  => 'paid',
						'version' => $version,
					);
				}
				if ( ! $licenses->is_package_available( $product, 'free' ) ) {
					continue;
				}
				$free = $licenses->get_free_version( $product );
				if ( $free ) {
					$products[] = array(
						'product' => $product,
						'flavor'  => 'free',
						'version' => (string) $free['version'],
					);
				}
			}
		} else {
			/**
			 * Regular customers: every product with a package on disk.
			 * Owned products keep their paid download; every product
			 * with a free flavor gets a free download; paid products
			 * without an owned license link to the product page to buy
			 * a license instead.
			 */
			foreach ( $licenses->get_products() as $product ) {
				$product_id = intval( $product['id'] );
				$owned      = false;
				foreach ( $this->get_my_licenses() as $license ) {
					if ( intval( $license['product_id'] ) === $product_id && 'active' === $license['status'] ) {
						$owned = true;
						break;
					}
				}
				$owned_products[ $product_id ] = $owned;
				$version                       = (string) ( $product['version'] ?? '' );
				if ( '' === $version ) {
					$version = $licenses->get_current_product_version( $product_id );
				}
				if ( $owned ) {
					$check            = $product;
					$check['version'] = $version;
					if ( $licenses->is_package_available( $check, 'paid' ) ) {
						$products[] = array(
							'product' => $product,
							'flavor'  => 'paid',
							'version' => $version,
						);
					}
				}
				if ( $licenses->is_package_available( $product, 'free' ) ) {
					$free = $licenses->get_free_version( $product );
					if ( $free ) {
						$products[] = array(
							'product' => $product,
							'flavor'  => 'free',
							'version' => (string) $free['version'],
						);
					}
				}
				if ( ! $owned ) {
					$check            = $product;
					$check['version'] = $version;
					/**
					 * Only free-only products (no paid package) get no
					 * buy row at all: there is nothing to buy.
					 */
					if ( ! $licenses->is_package_available( $check, 'paid' ) ) {
						continue;
					}
					$buy_post_id = intval( $product['post_id'] ?? 0 );
					$buy_url     = $buy_post_id > 0 && 'publish' === get_post_status( $buy_post_id )
						? (string) get_permalink( $buy_post_id )
						: '';
					/**
					 * Without a purchasable product page the row would be
					 * a dead end: only list it when there is somewhere
					 * to send the user.
					 */
					if ( '' !== $buy_url ) {
						$products[] = array(
							'product' => $product,
							'flavor'  => 'paid',
							'version' => $version,
							'buy'     => true,
							'buy_url' => $buy_url,
						);
					}
				}
			}
		}
		ob_start();
		?>
		<h2><?php esc_html_e( 'Downloads', 'iworks-license-gate' ); ?></h2>
		<?php
		if ( empty( $products ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html(
					'' !== $collaborator
						? __( 'No downloads are available yet. Please contact support.', 'iworks-license-gate' )
						: __( 'No downloads available. Purchase a license first.', 'iworks-license-gate' )
				)
			);
			return (string) ob_get_clean();
		}
		?>
		<table class="iworks-license-gate-sites">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Type', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></th>
					<?php if ( '' !== $collaborator ) : ?>
						<th><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th>
					<?php endif; ?>
					<th><span class="iwlg-sr-only"><?php esc_html_e( 'Actions', 'iworks-license-gate' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $products as $row ) : ?>
					<?php
					$product = $row['product'];
					$id      = intval( $product['id'] );
					$is_buy  = ! empty( $row['buy'] );
					if ( '' !== $collaborator ) {
						$url = add_query_arg(
							array(
								'iwlg-download' => $id,
								'k'             => $collaborator,
								'f'             => $row['flavor'],
							),
							$this->get_portal_permalink()
						);
						$url = wp_nonce_url( $url, 'iworks-license-gate-download-' . $id . '-' . $collaborator );
					} elseif ( ! $is_buy ) {
						$url = wp_nonce_url(
							add_query_arg(
								array(
									'iwlg-download' => $id,
									'f'             => $row['flavor'],
								),
								$this->get_portal_permalink()
							),
							'iworks-license-gate-download-' . $id
						);
					} else {
						$url = $is_buy ? (string) ( $row['buy_url'] ?? '' ) : '';
					}
					?>
					<tr>
						<td><?php echo esc_html( 'free' === $row['flavor'] && '' !== (string) ( $product['name_free'] ?? '' ) ? (string) $product['name_free'] : (string) $product['name'] ); ?></td>
						<td><?php echo esc_html( $product['type'] ); ?></td>
						<td><?php echo esc_html( '' !== $row['version'] ? $row['version'] : '—' ); ?></td>
						<?php if ( '' !== $collaborator ) : ?>
							<td><?php echo esc_html( 'free' === $row['flavor'] ? _x( 'Free', 'package flavor', 'iworks-license-gate' ) : _x( 'Paid', 'package flavor', 'iworks-license-gate' ) ); ?></td>
						<?php endif; ?>
						<td>
							<span class="iwlg-row-actions">
								<?php if ( ! $is_buy ) : ?>
									<button type="button" class="iwlg-versions" data-product="<?php echo esc_attr( $id ); ?>" data-flavor="<?php echo esc_attr( $row['flavor'] ); ?>">
										<?php esc_html_e( 'Versions', 'iworks-license-gate' ); ?>
									</button>
								<?php endif; ?>
								<?php if ( '' !== $url ) : ?>
									<a class="iworks-license-gate-button iworks-license-gate-download-button" href="<?php echo esc_url( $url ); ?>">
										<?php echo $is_buy ? esc_html__( 'Buy', 'iworks-license-gate' ) : esc_html__( 'Download', 'iworks-license-gate' ); ?>
									</a>
								<?php endif; ?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		/**
		 * One "all versions" dialog per product: the name cell opens
		 * it. Each published version lists a download link for every
		 * flavor whose package file is actually on disk.
		 */
		$dialog_products = array();
		foreach ( $products as $row ) {
			$pid = intval( $row['product']['id'] );
			if ( ! isset( $dialog_products[ $pid ] ) ) {
				$dialog_products[ $pid ] = $row['product'];
			}
		}
		foreach ( $dialog_products as $pid => $product ) :
			$flavors = iworks_iworks_license_gate_licenses::FLAVORS;
			if ( '' === $collaborator && isset( $owned_products[ $pid ] ) && ! $owned_products[ $pid ] ) {
				/**
				 * Not owned: paid versions stay hidden — the dialog
				 * lists only the free flavor (paid downloads remain
				 * license-gated in the handler).
				 */
				$flavors = array( 'free' );
			}
			$rows = array();
			foreach ( $licenses->get_product_versions( $pid ) as $version_row ) {
				if ( 'published' !== $version_row['status'] ) {
					continue;
				}
				foreach ( $flavors as $flavor ) {
					$check            = $product;
					$check['flavor']  = $flavor;
					$check['version'] = (string) $version_row['version'];
					$path             = $licenses->get_product_file_path( $check );
					if ( is_wp_error( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
						continue;
					}
					$rows[] = array(
						'version' => (string) $version_row['version'],
						'date'    => (string) ( $version_row['publish_date'] ?? '' ),
						'flavor'  => $flavor,
					);
				}
			}
			if ( empty( $rows ) ) {
				continue;
			}
			?>
			<dialog class="iworks-license-gate-dialog iwlg-versions-dialog" data-product="<?php echo esc_attr( $pid ); ?>">
				<h3><?php echo esc_html( (string) $product['name'] ); ?></h3>
				<p><?php esc_html_e( 'All published versions with a package available.', 'iworks-license-gate' ); ?></p>
				<table class="iwlg-versions-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Version', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Published', 'iworks-license-gate' ); ?></th>
							<th class="iwlg-versions-flavor"><?php esc_html_e( 'Package', 'iworks-license-gate' ); ?></th>
							<th><span class="iwlg-sr-only"><?php esc_html_e( 'Download', 'iworks-license-gate' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$url = add_query_arg(
								array(
									'iwlg-download' => $pid,
									'f'             => $row['flavor'],
									'v'             => $row['version'],
								),
								$this->get_portal_permalink()
							);
							if ( '' !== $collaborator ) {
								$url = add_query_arg( 'k', $collaborator, $url );
								$url = wp_nonce_url( $url, 'iworks-license-gate-download-' . $pid . '-' . $collaborator );
							} else {
								$url = wp_nonce_url( $url, 'iworks-license-gate-download-' . $pid );
							}
							?>
							<tr data-flavor="<?php echo esc_attr( $row['flavor'] ); ?>">
								<td><?php echo esc_html( $row['version'] ); ?></td>
								<td><?php echo esc_html( '' !== $row['date'] ? $row['date'] : '—' ); ?></td>
								<td class="iwlg-versions-flavor"><?php echo esc_html( 'free' === $row['flavor'] ? _x( 'Free', 'package flavor', 'iworks-license-gate' ) : _x( 'Paid', 'package flavor', 'iworks-license-gate' ) ); ?></td>
								<td><a class="iworks-license-gate-button iworks-license-gate-download-button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Download', 'iworks-license-gate' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<div class="iworks-license-gate-dialog-buttons">
					<button type="button" class="iwlg-dialog-cancel iwlg-dialog-primary"><?php esc_html_e( 'Close', 'iworks-license-gate' ); ?></button>
				</div>
			</dialog>
		<?php endforeach; ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Masked license key with show and copy buttons.
	 *
	 * The key is masked like in the admin (first 8 characters + …);
	 * the eye button reveals it, the copy button always copies the
	 * full key.
	 *
	 * @since 1.0.0
	 * @param string $license_key Full license key.
	 * @return void
	 */
	private function render_license_key( string $license_key ) {
		$masked = substr( $license_key, 0, 8 ) . '…';
		?>
		<span class="iworks-license-gate-key">
			<code class="iwlg-key-value" data-key="<?php echo esc_attr( $license_key ); ?>" data-masked="<?php echo esc_attr( $masked ); ?>"><?php echo esc_html( $masked ); ?></code>
			<button type="button" class="iworks-license-gate-icon iwlg-show-key" aria-label="<?php esc_attr_e( 'Show license key', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Show license key', 'iworks-license-gate' ); ?>" data-label-show="<?php esc_attr_e( 'Show license key', 'iworks-license-gate' ); ?>" data-label-hide="<?php esc_attr_e( 'Hide license key', 'iworks-license-gate' ); ?>" aria-pressed="false">
				<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M1.5 8s2.4-4 6.5-4 6.5 4 6.5 4-2.4 4-6.5 4S1.5 8 1.5 8Z" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/><circle cx="8" cy="8" r="1.8" fill="none" stroke="currentColor" stroke-width="1.3"/></svg>
			</button>
			<button type="button" class="iworks-license-gate-copy" data-copy="<?php echo esc_attr( $license_key ); ?>" aria-label="<?php esc_attr_e( 'Copy license key to clipboard', 'iworks-license-gate' ); ?>" title="<?php esc_attr_e( 'Copy to clipboard', 'iworks-license-gate' ); ?>">
				<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false"><path d="M5.5 5.5v-2a1 1 0 0 1 1-1h7a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-2M3.5 5.5h7a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-7a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1Z" fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
			</button>
		</span>
		<?php
	}

	/**
	 * Orders section: purchase history derived from licenses.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_orders(): string {
		$my_licenses = $this->get_licenses_with_products();
		$base_url    = add_query_arg( 'iwlg-section', 'orders', $this->get_portal_permalink() );
		ob_start();
		?>
		<h2><?php esc_html_e( 'Orders', 'iworks-license-gate' ); ?></h2>
		<?php
		if ( empty( $my_licenses ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'No orders yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		/**
		 * Status filter (default: active only) and pagination.
		 */
		$statuses = array_values( array_unique( wp_list_pluck( $my_licenses, 'status' ) ) );
		sort( $statuses );
		$filter = isset( $_GET['iwlg-orders-filter'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-orders-filter'] ) ) : 'active'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $filter, $statuses, true ) ) {
			$filter = 'active';
		}
		$filtered = 'active' === $filter && ! in_array( 'active', $statuses, true )
			? $my_licenses
			: array_values(
				array_filter(
					$my_licenses,
					static function ( $license ) use ( $filter ) {
						return $filter === $license['status'];
					}
				)
			);
		if ( empty( $filtered ) ) {
			$filtered = $my_licenses;
			$filter   = '';
		}
		$per_page = 10;
		$pages    = max( 1, intval( ceil( count( $filtered ) / $per_page ) ) );
		$page     = isset( $_GET['iwlg-orders-page'] ) ? absint( wp_unslash( $_GET['iwlg-orders-page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page     = min( max( 1, $page ), $pages );
		$offset   = ( $page - 1 ) * $per_page;
		?>
		<?php if ( count( $statuses ) > 1 ) : ?>
			<nav class="iworks-license-gate-filter" aria-label="<?php esc_attr_e( 'Filter orders by status', 'iworks-license-gate' ); ?>">
				<?php foreach ( $statuses as $status ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'iwlg-orders-filter', $status, $base_url ) ); ?>#iwlg-portal" class="<?php echo esc_attr( $status === $filter ? 'is-active' : '' ); ?>">
						<?php echo esc_html( $status ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>
		<table class="iworks-license-gate-sites">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'License key', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Payment reference', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( array_slice( $filtered, $offset, $per_page ) as $license ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $license['created_at'] ); ?></td>
						<td><?php echo esc_html( $license['product'] ? $license['product']['name'] : '—' ); ?></td>
						<td><?php $this->render_license_key( (string) $license['license_key'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal method, fully escaped. ?></td>
						<td><code><?php echo esc_html( (string) ( ! empty( $license['payment_reference'] ) ? $license['payment_reference'] : '—' ) ); ?></code></td>
						<td>
							<span class="iworks-license-gate-status iworks-license-gate-status-<?php echo esc_attr( $license['status'] ); ?>">
								<?php echo esc_html( $license['status'] ); ?>
							</span>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $pages > 1 ) : ?>
			<nav class="iworks-license-gate-pagination" aria-label="<?php esc_attr_e( 'Orders pagination', 'iworks-license-gate' ); ?>">
				<?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
					<a href="
					<?php
					echo esc_url(
						add_query_arg(
							array(
								'iwlg-orders-filter' => $filter,
								'iwlg-orders-page'   => $i,
							),
							$base_url
						)
					);
					?>
								#iwlg-portal" class="<?php echo esc_attr( $i === $page ? 'is-active' : '' ); ?>">
						<?php echo esc_html( (string) $i ); ?>
					</a>
				<?php endfor; ?>
			</nav>
		<?php endif; ?>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Payments section: payment/subscription references.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_payments(): string {
		$my_licenses = $this->get_licenses_with_products();
		ob_start();
		?>
		<h2><?php esc_html_e( 'Payments', 'iworks-license-gate' ); ?></h2>
		<?php
		if ( empty( $my_licenses ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'No payments yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		?>
		<table class="iworks-license-gate-sites">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Payment reference', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Subscription', 'iworks-license-gate' ); ?></th>
					<th><?php esc_html_e( 'Product', 'iworks-license-gate' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $my_licenses as $license ) : ?>
					<tr>
						<td><?php echo esc_html( (string) $license['created_at'] ); ?></td>
						<td><code><?php echo esc_html( (string) ( ! empty( $license['payment_reference'] ) ? $license['payment_reference'] : '—' ) ); ?></code></td>
						<td><code><?php echo esc_html( (string) ( ! empty( $license['subscription_id'] ) ? $license['subscription_id'] : '—' ) ); ?></code></td>
						<td><?php echo esc_html( $license['product'] ? $license['product']['name'] : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Billing Data section: address book with add/edit/delete.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_billing(): string {
		$entries    = $this->get_billing_entries();
		$edit_id    = isset( $_GET['iwlg-billing-edit'] ) ? sanitize_text_field( wp_unslash( $_GET['iwlg-billing-edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_entry = null;
		foreach ( $entries as $entry ) {
			if ( $entry['id'] === $edit_id ) {
				$edit_entry = $entry;
				break;
			}
		}
		$status_note    = array(
			'saved'       => __( 'Billing data saved.', 'iworks-license-gate' ),
			'deleted'     => __( 'Billing data deleted.', 'iworks-license-gate' ),
			'invalid'     => __( 'Please provide at least a name.', 'iworks-license-gate' ),
			'invalid-nip' => __( 'Please enter a valid NIP number.', 'iworks-license-gate' ),
		);
		$billing_status = isset( $_GET['iwlg-billing'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-billing'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		ob_start();
		if ( $billing_status && isset( $status_note[ $billing_status ] ) ) {
			printf(
				'<p class="%1$s">%2$s</p>',
				esc_attr( in_array( $billing_status, array( 'invalid', 'invalid-nip' ), true ) ? 'iworks-license-gate-error' : 'iworks-license-gate-notice' ),
				esc_html( $status_note[ $billing_status ] )
			);
		}
		?>
		<div class="iworks-license-gate-section-header iworks-license-gate-billing-header">
			<h2><?php esc_html_e( 'Billing Data', 'iworks-license-gate' ); ?></h2>
			<details class="iworks-license-gate-button iworks-license-gate-add-billing" <?php echo ( $edit_entry || 'new' === $edit_id ) ? 'open' : ''; ?>>
				<summary class="iworks-license-gate-button"><?php echo $edit_entry ? esc_html__( 'Edit billing data', 'iworks-license-gate' ) : esc_html__( 'Add billing data', 'iworks-license-gate' ); ?></summary>
				<form method="post" class="iworks-license-gate-form">
				<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
				<input type="hidden" name="iworks_license_gate_action" value="save_billing" />
				<input type="hidden" name="iwlg_section" value="billing" />
				<input type="hidden" name="billing_id" value="<?php echo esc_attr( $edit_entry ? $edit_entry['id'] : '' ); ?>" />
				<p>
					<label for="iwlg-billing-vat"><?php esc_html_e( 'VAT / Tax ID (optional)', 'iworks-license-gate' ); ?></label>
					<?php if ( 'pl_PL' === get_locale() ) : ?>
						<span class="iworks-license-gate-vat-row">
							<input type="text" name="billing_vat" id="iwlg-billing-vat" value="<?php echo esc_attr( $edit_entry['vat'] ?? '' ); ?>" inputmode="numeric" class="iworks-license-gate-vat-input" />
							<span class="wp-block-button is-style-outline is-style-outline--2"><button type="button" class="wp-block-button__link wp-element-button iworks-license-gate-fetch-vat" data-nonce="<?php echo esc_attr( wp_create_nonce( 'iworks-license-gate-portal' ) ); ?>"><?php esc_html_e( 'Fetch Data', 'iworks-license-gate' ); ?></button></span>
						</span>
						<span class="iworks-license-gate-fetch-vat-result" role="status"></span>
					<?php else : ?>
						<input type="text" name="billing_vat" id="iwlg-billing-vat" value="<?php echo esc_attr( $edit_entry['vat'] ?? '' ); ?>" />
					<?php endif; ?>
				</p>
				<p>
					<label for="iwlg-billing-label"><?php esc_html_e( 'Label (optional)', 'iworks-license-gate' ); ?></label>
					<input type="text" name="billing_label" id="iwlg-billing-label" value="<?php echo esc_attr( $edit_entry['label'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'For example: Company', 'iworks-license-gate' ); ?>" />
				</p>
				<p>
					<label for="iwlg-billing-name"><?php esc_html_e( 'Name / Company', 'iworks-license-gate' ); ?> *</label>
					<input type="text" name="billing_name" id="iwlg-billing-name" value="<?php echo esc_attr( $edit_entry['name'] ?? '' ); ?>" required />
				</p>
				<p>
					<label for="iwlg-billing-street"><?php esc_html_e( 'Street and number', 'iworks-license-gate' ); ?></label>
					<input type="text" name="billing_street" id="iwlg-billing-street" value="<?php echo esc_attr( $edit_entry['street'] ?? '' ); ?>" />
				</p>
				<p>
					<label for="iwlg-billing-zip"><?php esc_html_e( 'Postal code', 'iworks-license-gate' ); ?></label>
					<input type="text" name="billing_zip" id="iwlg-billing-zip" value="<?php echo esc_attr( $edit_entry['zip'] ?? '' ); ?>" />
				</p>
				<p>
					<label for="iwlg-billing-city"><?php esc_html_e( 'City', 'iworks-license-gate' ); ?></label>
					<input type="text" name="billing_city" id="iwlg-billing-city" value="<?php echo esc_attr( $edit_entry['city'] ?? '' ); ?>" />
				</p>
				<p>
					<label for="iwlg-billing-country"><?php esc_html_e( 'Country', 'iworks-license-gate' ); ?></label>
					<input type="text" name="billing_country" id="iwlg-billing-country" value="<?php echo esc_attr( $edit_entry['country'] ?? '' ); ?>" />
				</p>
				<p>
					<label for="iwlg-billing-email"><?php esc_html_e( 'Billing email', 'iworks-license-gate' ); ?></label>
					<input type="email" name="billing_email" id="iwlg-billing-email" value="<?php echo esc_attr( $edit_entry['email'] ?? '' ); ?>" />
				</p>
				<div class="wp-block-button"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Save', 'iworks-license-gate' ); ?></button></div>
			</form>
		</details>
		</div>
		<?php if ( 'pl_PL' === get_locale() ) : ?>
		<script>
		( function() {
			var button = document.querySelector( '.iworks-license-gate-fetch-vat' );
			var input  = document.getElementById( 'iwlg-billing-vat' );
			var result = document.querySelector( '.iworks-license-gate-fetch-vat-result' );
			if ( ! button || ! input || ! result ) {
				return;
			}
			var syncState = function() {
				var digits = ( input.value || '' ).replace( /[^0-9]/g, '' );
				button.disabled = ( 0 === digits.length );
			};
			syncState();
			input.addEventListener( 'input', syncState );
			button.addEventListener( 'click', function() {
				var nip = ( input.value || '' ).replace( /[^0-9]/g, '' );
				result.textContent = '';
				if ( 10 !== nip.length ) {
					result.textContent = <?php echo wp_json_encode( __( 'Please enter a valid NIP number.', 'iworks-license-gate' ) ); ?>;
					return;
				}
				button.disabled = true;
				var original = button.textContent;
				button.textContent = '…';
				var body = new URLSearchParams();
				body.append( 'action', 'iwlg_fetch_vat' );
				body.append( 'nonce', button.getAttribute( 'data-nonce' ) );
				body.append( 'nip', nip );
				fetch( <?php echo wp_json_encode( esc_url_raw( admin_url( 'admin-ajax.php' ) ) ); ?>, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: body.toString()
				} ).then( function( r ) {
					return r.json();
				} ).then( function( data ) {
					button.disabled = false;
					button.textContent = original;
					if ( ! data || ! data.success ) {
						result.textContent = ( data && data.data && data.data.message ) || <?php echo wp_json_encode( __( 'Could not reach the registry. Please try again later.', 'iworks-license-gate' ) ); ?>;
						return;
					}
					var set = function( id, value ) {
						var el = document.getElementById( id );
						if ( el && undefined !== value ) {
							el.value = value;
						}
					};
					set( 'iwlg-billing-name', data.data.name );
					set( 'iwlg-billing-street', data.data.street );
					set( 'iwlg-billing-zip', data.data.zip );
					set( 'iwlg-billing-city', data.data.city );
					set( 'iwlg-billing-country', <?php echo wp_json_encode( __( 'Polska', 'iworks-license-gate' ) ); ?> );
					result.textContent = '';
				} ).catch( function() {
					button.disabled = false;
					button.textContent = original;
					result.textContent = <?php echo wp_json_encode( __( 'Could not reach the registry. Please try again later.', 'iworks-license-gate' ) ); ?>;
				} );
			} );
		} )();
		</script>
		<?php endif; ?>
		<?php
		if ( empty( $entries ) ) {
			printf(
				'<div class="iworks-license-gate-empty"><p>%s</p></div>',
				esc_html__( 'No billing data saved yet.', 'iworks-license-gate' )
			);
			return (string) ob_get_clean();
		}
		?>
		<ul class="iworks-license-gate-billing-list">
			<?php foreach ( $entries as $entry ) : ?>
				<li>
					<strong><?php echo esc_html( '' !== $entry['label'] ? $entry['label'] : $entry['name'] ); ?></strong>
					<span>
						<?php
						echo esc_html(
							implode(
								', ',
								array_filter(
									array(
										$entry['name'],
										$entry['vat'],
										$entry['street'],
										trim( $entry['zip'] . ' ' . $entry['city'] ),
										$entry['country'],
										$entry['email'],
									)
								)
							)
						);
						?>
					</span>
					<span class="iworks-license-gate-billing-actions">
						<a href="
						<?php
						echo esc_url(
							add_query_arg(
								array(
									'iwlg-section'      => 'billing',
									'iwlg-billing-edit' => $entry['id'],
								),
								$this->get_portal_permalink()
							)
						);
						?>
									"><?php esc_html_e( 'Edit', 'iworks-license-gate' ); ?></a>
						<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this billing data?', 'iworks-license-gate' ) ); ?>');">
							<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
							<input type="hidden" name="iworks_license_gate_action" value="delete_billing" />
							<input type="hidden" name="iwlg_section" value="billing" />
							<input type="hidden" name="billing_id" value="<?php echo esc_attr( $entry['id'] ); ?>" />
						<div class="wp-block-button is-style-outline is-style-outline--2"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Delete', 'iworks-license-gate' ); ?></button></div>
						</form>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Settings section: standard profile data + change password link.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function render_section_settings(): string {
		$user          = wp_get_current_user();
		$settings_note = isset( $_GET['iwlg-settings'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-settings'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		ob_start();
		$notes         = array(
			'saved'             => __( 'Profile saved.', 'iworks-license-gate' ),
			'password_changed'  => __( 'Password changed.', 'iworks-license-gate' ),
			'password_wrong'    => __( 'The current password is not correct.', 'iworks-license-gate' ),
			'password_mismatch' => __( 'The new passwords do not match.', 'iworks-license-gate' ),
		);
		$password_note = in_array( $settings_note, array( 'password_wrong', 'password_mismatch' ), true );
		if ( $settings_note && isset( $notes[ $settings_note ] ) ) {
			$success = in_array( $settings_note, array( 'saved', 'password_changed' ), true );
			printf(
				'<p class="%1$s">%2$s</p>',
				esc_attr( $success ? 'iworks-license-gate-notice' : 'iworks-license-gate-error' ),
				esc_html( $notes[ $settings_note ] )
			);
		}
		?>
		<h2><?php esc_html_e( 'Profile', 'iworks-license-gate' ); ?></h2>
		<p class="iworks-license-gate-profile-email">
			<span class="iworks-license-gate-profile-avatar"><?php echo get_avatar( $user->ID, 96 ); ?></span>
			<span class="iworks-license-gate-profile-details">
				<span class="iworks-license-gate-profile-email-label"><?php esc_html_e( 'Email', 'iworks-license-gate' ); ?></span>
				<span class="iworks-license-gate-profile-email-value"><?php echo esc_html( $user->user_email ); ?></span>
				<span class="iworks-license-gate-profile-email-note"><?php esc_html_e( 'Your email address is your login and your license contact. To change it, contact support.', 'iworks-license-gate' ); ?></span>
			</span>
		</p>
		<?php if ( $this->is_collaborator() ) : ?>
			<?php $collaborator_suffix = iworks_iworks_license_gate_accounts::get_collaborator_id( $user->ID ); ?>
			<p class="iworks-license-gate-profile-collaborator">
				<span class="iworks-license-gate-profile-email-label"><?php esc_html_e( 'Collaborator account', 'iworks-license-gate' ); ?></span>
				<span class="iworks-license-gate-profile-email-value"><code><?php echo esc_html( $collaborator_suffix ); ?></code></span>
				<span class="iworks-license-gate-profile-email-note">
					<?php
					printf(
						/* translators: %s: collaborator suffix. */
						esc_html__( 'This is a special collaborator account. Every license you generate ends with your personal suffix %s.', 'iworks-license-gate' ),
						'<code>' . esc_html( $collaborator_suffix ) . '</code>'
					);
					?>
				</span>
			</p>
		<?php endif; ?>
		<form method="post" class="iworks-license-gate-form">
			<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
			<input type="hidden" name="iworks_license_gate_action" value="save_settings" />
			<input type="hidden" name="iwlg_section" value="settings" />
			<p>
				<label for="iwlg-profile-first-name"><?php esc_html_e( 'First name', 'iworks-license-gate' ); ?></label>
				<input type="text" name="profile_first_name" id="iwlg-profile-first-name" value="<?php echo esc_attr( $user->first_name ); ?>" />
			</p>
			<p>
				<label for="iwlg-profile-last-name"><?php esc_html_e( 'Last name', 'iworks-license-gate' ); ?></label>
				<input type="text" name="profile_last_name" id="iwlg-profile-last-name" value="<?php echo esc_attr( $user->last_name ); ?>" />
			</p>
			<p>
				<label for="iwlg-profile-display-name"><?php esc_html_e( 'Display name', 'iworks-license-gate' ); ?></label>
				<select name="profile_display_name" id="iwlg-profile-display-name">
					<?php foreach ( array_unique( array_filter( array( $user->user_login, $user->first_name, $user->last_name, $user->first_name . ' ' . $user->last_name, $user->user_nicename, $user->display_name, $user->user_email ) ) ) as $name_option ) : ?>
						<option value="<?php echo esc_attr( $name_option ); ?>" <?php selected( $user->display_name, $name_option ); ?>><?php echo esc_html( $name_option ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p>
				<label for="iwlg-profile-description"><?php esc_html_e( 'Description (optional)', 'iworks-license-gate' ); ?></label>
				<textarea name="profile_description" id="iwlg-profile-description" rows="3"><?php echo esc_textarea( $user->description ); ?></textarea>
			</p>
			<div class="iworks-license-gate-profile-buttons">
				<button type="button" class="iwlg-change-password"><?php esc_html_e( 'Change password', 'iworks-license-gate' ); ?></button>
				<div class="wp-block-button"><button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Save profile', 'iworks-license-gate' ); ?></button></div>
			</div>
		</form>
		<dialog class="iworks-license-gate-dialog iwlg-change-password-dialog" aria-labelledby="iwlg-change-password-title"<?php echo $password_note ? ' data-open="1"' : ''; ?>>
			<form method="post" class="iworks-license-gate-form">
				<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
				<input type="hidden" name="iworks_license_gate_action" value="change_password" />
				<input type="hidden" name="iwlg_section" value="settings" />
				<h3 id="iwlg-change-password-title"><?php esc_html_e( 'Change password', 'iworks-license-gate' ); ?></h3>
				<p>
					<label for="iwlg-password-current"><?php esc_html_e( 'Current password', 'iworks-license-gate' ); ?></label>
					<input type="password" name="password_current" id="iwlg-password-current" autocomplete="current-password" required />
				</p>
				<p>
					<label for="iwlg-password-1"><?php esc_html_e( 'New password', 'iworks-license-gate' ); ?></label>
					<input type="password" name="password_1" id="iwlg-password-1" autocomplete="new-password" required />
				</p>
				<p>
					<label for="iwlg-password-2"><?php esc_html_e( 'Repeat new password', 'iworks-license-gate' ); ?></label>
					<input type="password" name="password_2" id="iwlg-password-2" autocomplete="new-password" required />
				</p>
				<div class="iworks-license-gate-dialog-buttons">
					<button type="button" class="iwlg-dialog-cancel"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
					<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Change password', 'iworks-license-gate' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
		return (string) ob_get_clean();
	}
}

<?php
/**
 * iWorks License Gate - Portal Class
 *
 * Frontend "My Licenses" portal via the [license-gate-portal] shortcode.
 * Requires a logged-in WordPress account; shows licenses, activations and
 * allows deactivating a site.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since   1.1.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_portal' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Frontend portal for iWorks License Gate.
 *
 * @since 1.1.0
 */
class iworks_iworks_license_gate_portal extends iworks_iworks_license_gate_base {

	/**
	 * Licenses service.
	 *
	 * @since 1.1.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Class constructor.
	 *
	 * @since 1.1.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'init', array( $this, 'handle_actions' ) );
	}

	/**
	 * Register the portal shortcode.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function register_shortcode() {
		add_shortcode( 'license-gate-portal', array( $this, 'render_portal' ) );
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
	 * Handle portal actions (deactivate a site, resend key, register).
	 *
	 * Runs on init before any output.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	public function handle_actions() {
		/**
		 * Registration works for logged-out visitors.
		 */
		$this->handle_registration();
		if ( ! is_user_logged_in() || ! isset( $_POST['iworks_license_gate_action'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_POST['iworks_license_gate_action'] ) );
		if ( ! in_array( $action, array( 'deactivate_site', 'resend_key' ), true ) ) {
			return;
		}
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'iworks-license-gate-portal' ) ) {
			return;
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( 'deactivate_site' === $action ) {
			$activation_id = isset( $_POST['activation_id'] ) ? absint( wp_unslash( $_POST['activation_id'] ) ) : 0;
			$activation    = $this->get_activation_for_user( $licenses, $user_id, $activation_id );
			if ( $activation ) {
				$licenses->update_activation(
					$activation_id,
					array(
						'status'     => 'deactivated',
						'updated_at' => current_time( 'mysql' ),
					)
				);
				$this->simple_history_logger_helper( 'Site deactivated from portal', array( 'site_url' => $activation['site_url'] ), 'notice' );
			}
		}
		if ( 'resend_key' === $action ) {
			$license_id = isset( $_POST['license_id'] ) ? absint( wp_unslash( $_POST['license_id'] ) ) : 0;
			$license    = $this->get_license_for_user( $licenses, $user_id, $license_id );
			if ( $license ) {
				wp_mail(
					$license['owner_email'],
					sprintf( /* translators: %s: blog name */ __( 'Your license key - %s', 'iworks-license-gate' ), get_bloginfo( 'name' ) ),
					sprintf( /* translators: %s: license key */ __( 'Your license key: %s', 'iworks-license-gate' ), $license['license_key'] )
				);
			}
		}
	}

	/**
	 * Get an activation owned by the current user.
	 *
	 * @since 1.1.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses      Licenses service.
	 * @param int                                 $user_id       User ID.
	 * @param int                                 $activation_id Activation ID.
	 * @return array|null
	 */
	private function get_activation_for_user( iworks_iworks_license_gate_licenses $licenses, int $user_id, int $activation_id ) {
		global $wpdb;
		$user  = wp_get_current_user();
		$table = $licenses->get_db()->get_table( 'activations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT a.* FROM {$table} a INNER JOIN {$licenses->get_db()->get_table( 'licenses' )} l ON l.id = a.license_id WHERE a.id = %d AND ( l.user_id = %d OR ( l.user_id = 0 AND l.owner_email = %s ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$activation_id,
				$user_id,
				$user->user_email
			),
			ARRAY_A
		);
		return $row;
	}

	/**
	 * Handle portal self-registration (logged-out visitors).
	 *
	 * Creates the account without a password (the set-password link goes out
	 * by email), fires the shared account/created action so the confirmation
	 * flow applies, and redirects back with a generic, enumeration-safe
	 * notice.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	private function handle_registration() {
		if ( is_user_logged_in() || ! isset( $_POST['iworks_license_gate_register'] ) ) {
			return;
		}
		if ( 1 !== intval( $this->get_option_value( 'portal_allow_registration' ) ) ) {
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
				wp_new_user_notification( intval( $user_id ), null, 'user' );
				/**
				 * Notify the accounts service about the new unconfirmed
				 * account (confirmation email + reminders/cleanup).
				 */
				do_action( 'iworks-license-gate/account/created', intval( $user_id ) );
				$this->simple_history_logger_helper( 'Account registered from portal', array( 'email' => $email ), 'notice' );
			}
		}
		/**
		 * Generic notice — same for "created" and "already exists" so the
		 * form cannot be used to enumerate accounts.
		 */
		$this->redirect_after_registration( 'ok' );
	}

	/**
	 * Redirect back to the portal with a registration status and anchor.
	 *
	 * @since 1.2.0
	 *
	 * @param string $status Status key: ok, invalid or busy.
	 * @return void This method always exits.
	 */
	private function redirect_after_registration( string $status ) {
		$referer = wp_get_referer();
		$target  = $referer ? $referer : home_url( '/' );
		/**
		 * Never fall back to the homepage: prefer the referer, then the
		 * configured portal page (guards against stale/cached forms), then
		 * the homepage as a last resort.
		 */
		if ( ! $referer ) {
			$portal_page_id = intval( $this->get_option_value( 'portal_page_id' ) );
			if ( $portal_page_id > 0 && get_post_status( $portal_page_id ) === 'publish' ) {
				$target = get_permalink( $portal_page_id );
			}
		}
		$target = add_query_arg( 'iwlg-register', $status, $target );
		wp_safe_redirect( $target . '#iwlg-portal' );
		exit;
	}

	/**
	 * Lightweight rate limit for portal registration (5 per hour per email).
	 *
	 * @since 1.2.0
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
	 * @since 1.1.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses  Licenses service.
	 * @param int                                 $user_id   User ID.
	 * @param int                                 $license_id License ID.
	 * @return array|null
	 */
	private function get_license_for_user( iworks_iworks_license_gate_licenses $licenses, int $user_id, int $license_id ) {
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
	 * @since 1.1.0
	 * @return string
	 */
	public function render_portal(): string {
		ob_start();
		echo '<div class="iworks-license-gate-portal" id="iwlg-portal">';
		if ( ! is_user_logged_in() ) {
			$registration = isset( $_GET['iwlg-register'] ) ? sanitize_key( wp_unslash( $_GET['iwlg-register'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$has_status   = '' !== $registration;
			if ( 'ok' === $registration ) {
				printf(
					'<p class="iworks-license-gate-notice" role="status">%s</p>',
					esc_html__( 'Check your email — we have sent you a link to set your password and confirm your account.', 'iworks-license-gate' )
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
			echo wp_login_form(
				array(
					'echo'      => false,
					'id_prefix' => 'iworks-license-gate-',
				)
			);
			if ( 1 === intval( $this->get_option_value( 'portal_allow_registration' ) ) ) {
				?>
				<details class="iworks-license-gate-register"<?php echo $has_status ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'No account yet? Register', 'iworks-license-gate' ); ?></summary>
					<form method="post" action="<?php echo esc_url( get_permalink() ? get_permalink() : home_url( '/' ) ); ?>">
						<?php wp_nonce_field( 'iworks-license-gate-register' ); ?>
						<p>
							<label for="iworks-license-gate-register-email"><?php esc_html_e( 'Email address', 'iworks-license-gate' ); ?></label>
							<input type="email" name="email" id="iworks-license-gate-register-email" required />
						</p>
						<p>
							<button type="submit" name="iworks_license_gate_register" value="1"><?php esc_html_e( 'Register', 'iworks-license-gate' ); ?></button>
						</p>
						<p class="iworks-license-gate-register-note"><?php esc_html_e( 'We will email you a link to set your password. After purchase your licenses will appear here automatically.', 'iworks-license-gate' ); ?></p>
					</form>
				</details>
				<?php
			}
			echo '</div>';
			return (string) ob_get_clean();
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		$user_id = get_current_user_id();
		$user    = wp_get_current_user();
		global $wpdb;
		$table       = $licenses->get_db()->get_table( 'licenses' );
		$a_table     = $licenses->get_db()->get_table( 'activations' );
		/**
		 * The email is the join key: a license may have user_id = 0 (created
		 * before the account existed, or after privacy anonymization) but a
		 * matching owner_email.
		 */
		$my_licenses = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d OR ( user_id = 0 AND owner_email = %s ) ORDER BY created_at DESC", $user_id, $user->user_email ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		ob_start();
		echo '<div class="iworks-license-gate-portal">';
		if ( isset( $_GET['iwlg-confirmed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf(
				'<p class="iworks-license-gate-notice">%s</p>',
				esc_html__( 'Your email address has been confirmed. Thank you!', 'iworks-license-gate' )
			);
		}
		if ( empty( $my_licenses ) ) {
			printf( '<p>%s</p>', esc_html__( 'You have no licenses yet.', 'iworks-license-gate' ) );
		} else {
			foreach ( $my_licenses as $license ) {
				$this->render_license( $licenses, $license, $a_table );
			}
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/**
	 * Render a single license with its activations.
	 *
	 * @since 1.1.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @param array                               $license  License row.
	 * @param string                              $a_table  Activations table name.
	 * @return void
	 */
	private function render_license( iworks_iworks_license_gate_licenses $licenses, array $license, string $a_table ) {
		global $wpdb;
		$product = $licenses->get_product( intval( $license['product_id'] ) );
		$items   = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$a_table} WHERE license_id = %d ORDER BY created_at DESC", intval( $license['id'] ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		?>
		<div class="iworks-license-gate-license">
			<h3><?php echo esc_html( $product ? $product['name'] : __( 'License', 'iworks-license-gate' ) ); ?></h3>
			<p>
				<code><?php echo esc_html( $license['license_key'] ); ?></code><br />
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
			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No sites are connected to this license.', 'iworks-license-gate' ); ?></p>
			<?php else : ?>
				<table class="iworks-license-gate-sites">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Site', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Status', 'iworks-license-gate' ); ?></th>
							<th><?php esc_html_e( 'Last check', 'iworks-license-gate' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $item ) : ?>
							<tr>
								<td><?php echo esc_html( $item['site_url'] ); ?></td>
								<td><?php echo esc_html( $item['status'] ); ?></td>
								<td><?php echo esc_html( (string) $item['last_check'] ); ?></td>
								<td>
									<?php if ( 'active' === $item['status'] ) : ?>
										<form method="post">
											<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
											<input type="hidden" name="iworks_license_gate_action" value="deactivate_site" />
											<input type="hidden" name="activation_id" value="<?php echo esc_attr( $item['id'] ); ?>" />
											<button type="submit"><?php esc_html_e( 'Deactivate', 'iworks-license-gate' ); ?></button>
										</form>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<form method="post" class="iworks-license-gate-resend">
				<?php wp_nonce_field( 'iworks-license-gate-portal' ); ?>
				<input type="hidden" name="iworks_license_gate_action" value="resend_key" />
				<input type="hidden" name="license_id" value="<?php echo esc_attr( $license['id'] ); ?>" />
				<button type="submit"><?php esc_html_e( 'Resend key by email', 'iworks-license-gate' ); ?></button>
			</form>
		</div>
		<?php
	}
}

<?php
/**
 * iWorks License Gate - Accounts Class
 *
 * Email confirmation for customer accounts: confirmation link, reminders
 * and deletion of long-unconfirmed accounts.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_accounts' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Accounts service for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_accounts extends iworks_iworks_license_gate_base {

	/**
	 * User meta key: confirmation status.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_CONFIRMED = '_iw_license_gate_confirmed';

	/**
	 * Role slug for license holders ("Customer").
	 *
	 * Assigned on purchase and never removed — a customer without an active
	 * license is still a customer (potential).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const ROLE_CUSTOMER = 'iworks_license_gate_customer';

	/**
	 * Role slug for self-registered accounts ("Awaiting").
	 *
	 * Default role for portal registration, so new (not yet purchasing)
	 * accounts are easy to filter on the users screen.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const ROLE_AWAITING = 'iworks_license_gate_awaiting';

	/**
	 * Role slug for collaborator accounts ("Collaborator").
	 *
	 * A collaborator has the same portal access as a customer and can
	 * additionally generate free licenses (extension point; the extra
	 * rights are defined by the collaborator features).
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const ROLE_COLLABORATOR = 'iworks_license_gate_collaborator';

	/**
	 * Roles the assignment helper is allowed to replace.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const REPLACEABLE_ROLES = array( 'subscriber', self::ROLE_AWAITING, self::ROLE_CUSTOMER, self::ROLE_COLLABORATOR );

	/**
	 * User meta key: static collaborator ID (last group of generated
	 * license keys). Minted once when the role is assigned and never
	 * changed.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_COLLABORATOR_ID = '_iw_license_gate_collaborator_id';

	/**
	 * User meta key: confirmation token.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_TOKEN = '_iw_license_gate_confirm_token';

	/**
	 * User meta key: timestamp the confirmation token was issued.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_TOKEN_TIME = '_iw_license_gate_confirm_token_time';

	/**
	 * How long a confirmation token is valid.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	const TOKEN_LIFETIME = 7 * DAY_IN_SECONDS;

	/**
	 * User meta key: registration timestamp.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_REGISTERED = '_iw_license_gate_registered';

	/**
	 * User meta key: day (Y-m-d) the last confirmation reminder was sent.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_REMINDERS = '_iw_license_gate_confirm_reminders';

	/**
	 * User meta key: day (Y-m-d) the deletion warning was sent.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_WARNED = '_iw_license_gate_delete_warned';

	/**
	 * Query var for the confirmation link.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const QUERY_VAR = 'iwlg-confirm';

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'iworks-license-gate/account/created', array( $this, 'mark_new_account' ) );
		add_action( 'after_password_reset', array( $this, 'clear_confirm_token' ) );
		add_action( 'iworks-license-gate/cron/daily/run', array( $this, 'run_daily' ) );
		add_action( 'template_redirect', array( $this, 'handle_confirmation' ) );
		add_action( 'profile_update', array( $this, 'maybe_confirm_on_profile_save' ) );
		/**
		 * WordPress core sends password-change notices as plain text;
		 * route them through the branded email template.
		 */
		add_filter( 'password_change_email', array( $this, 'brand_core_password_change_email' ), 10, 2 );
		add_filter( 'wp_password_change_notification_email', array( $this, 'brand_core_admin_password_change_email' ), 10, 2 );
		add_filter( 'retrieve_password_message', array( $this, 'brand_core_reset_password_email' ), 10, 4 );
		add_filter( 'retrieve_password_notification_email', array( $this, 'reset_password_email_headers' ), 10, 1 );
		/**
		 * Roles: register on init (translations must be loaded before
		 * add_role labels) and on activation; unregister on uninstall.
		 */
		add_action( 'init', array( __CLASS__, 'register_roles' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( __CLASS__, 'register_roles' ) );
		add_action( 'iworks/iworks-license-gate/register_uninstall_hook', array( __CLASS__, 'unregister_roles' ) );
		/**
		 * After a standard wp-login.php login, send non-portal users to
		 * the dashboard; portal roles keep the requested redirect.
		 */
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
	}

	/**
	 * Redirect users without a portal role to the wp-admin dashboard
	 * after login.
	 *
	 * Portal roles (customer, awaiting) keep the requested redirect so
	 * the portal login flow lands where it should.
	 *
	 * @since 1.0.0
	 *
	 * @param string  $redirect_to           Requested redirect destination.
	 * @param string  $requested_redirect_to The original destination.
	 * @param WP_User $user                  Logged-in user.
	 * @return string
	 */
	public function login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if (
			$user instanceof WP_User
			&& $user->ID
			&& ! in_array( self::ROLE_CUSTOMER, $user->roles, true )
			&& ! in_array( self::ROLE_AWAITING, $user->roles, true )
			&& ! in_array( self::ROLE_COLLABORATOR, $user->roles, true )
		) {
			return admin_url();
		}
		return $redirect_to;
	}

	/**
	 * Register the plugin roles (idempotent).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_roles() {
		if ( ! get_role( self::ROLE_CUSTOMER ) ) {
			add_role( self::ROLE_CUSTOMER, __( 'Customer (IWL)', 'iworks-license-gate' ), array( 'read' => true ) );
		} else {
			// Refresh the stored display name (renamed in 1.3.2).
			self::rename_role( self::ROLE_CUSTOMER, __( 'Customer (IWL)', 'iworks-license-gate' ) );
		}
		if ( ! get_role( self::ROLE_AWAITING ) ) {
			add_role( self::ROLE_AWAITING, __( 'Awaiting (IWL)', 'iworks-license-gate' ), array( 'read' => true ) );
		} else {
			// Keep the label in sync with Customer (IWL).
			self::rename_role( self::ROLE_AWAITING, __( 'Awaiting (IWL)', 'iworks-license-gate' ) );
		}
		if ( ! get_role( self::ROLE_COLLABORATOR ) ) {
			add_role( self::ROLE_COLLABORATOR, __( 'Collaborator (IWL)', 'iworks-license-gate' ), array( 'read' => true ) );
		} else {
			// Keep the label in sync with Customer (IWL).
			self::rename_role( self::ROLE_COLLABORATOR, __( 'Collaborator (IWL)', 'iworks-license-gate' ) );
		}
	}

	/**
	 * Rename an existing role.
	 *
	 * Role display names live in the wp_user_roles option; core has
	 * no rename API, so the option is updated directly.
	 *
	 * @since 1.0.0
	 * @param string $role Role slug.
	 * @param string $name New display name.
	 * @return void
	 */
	private static function rename_role( string $role, string $name ): void {
		global $wp_roles;
		if ( ! isset( $wp_roles->roles[ $role ] ) || $wp_roles->roles[ $role ]['name'] === $name ) {
			return;
		}
		$wp_roles->roles[ $role ]['name'] = $name;
		$roles                            = get_option( $wp_roles->role_key, array() );
		if ( isset( $roles[ $role ] ) ) {
			$roles[ $role ]['name'] = $name;
			update_option( $wp_roles->role_key, $roles );
		}
	}

	/**
	 * Unregister the plugin roles (uninstall only).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function unregister_roles() {
		remove_role( self::ROLE_CUSTOMER );
		remove_role( self::ROLE_AWAITING );
		remove_role( self::ROLE_COLLABORATOR );
	}

	/**
	 * Assign a plugin role to a user.
	 *
	 * The role is only applied when the user's current role is a default
	 * plugin-managed one (subscriber, awaiting, customer) or empty — users
	 * with elevated roles (admin, editor, shop_manager, ...) are never
	 * downgraded.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role slug: ROLE_CUSTOMER, ROLE_AWAITING or ROLE_COLLABORATOR.
	 * @return void
	 */
	public static function assign_role( int $user_id, string $role ) {
		if ( ! in_array( $role, array( self::ROLE_CUSTOMER, self::ROLE_AWAITING, self::ROLE_COLLABORATOR ), true ) ) {
			return;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}
		$current = $user->roles ? (string) reset( $user->roles ) : '';
		if ( '' !== $current && ! in_array( $current, self::REPLACEABLE_ROLES, true ) ) {
			return;
		}
		$user->set_role( $role );
		/**
		 * A new collaborator gets their static ID immediately, even
		 * before any license exists. Users promoted to the role through
		 * the admin screen are covered by the lazy mint in
		 * get_collaborator_id().
		 */
		if ( self::ROLE_COLLABORATOR === $role ) {
			self::mint_collaborator_id( $user_id );
		}
	}

	/**
	 * Get the static collaborator ID for a user.
	 *
	 * The ID is a random 5-character group from the license key charset,
	 * minted once and stored in user meta; it is never regenerated, so
	 * generated license keys keep pointing at the same collaborator.
	 * Unique among collaborators: a fresh mint re-rolls on a clash with
	 * an existing collaborator ID.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return string Collaborator ID or '' for unknown users.
	 */
	public static function get_collaborator_id( int $user_id ): string {
		if ( $user_id < 1 ) {
			return '';
		}
		$existing = get_user_meta( $user_id, self::META_COLLABORATOR_ID, true );
		if ( is_string( $existing ) && '' !== $existing ) {
			return $existing;
		}
		return self::mint_collaborator_id( $user_id );
	}

	/**
	 * Mint (once) and store the collaborator ID for a user.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return string The collaborator ID.
	 */
	private static function mint_collaborator_id( int $user_id ): string {
		global $wpdb;
		$charset = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$meta    = self::META_COLLABORATOR_ID;
		do {
			$id = '';
			for ( $i = 0; $i < 5; $i++ ) {
				$id .= $charset[ random_int( 0, strlen( $charset ) - 1 ) ];
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$clash = $wpdb->get_var(
				$wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", $meta, $id )
			);
		} while ( $clash && intval( $clash ) !== $user_id );
		update_user_meta( $user_id, $meta, $id );
		return $id;
	}

	/**
	 * Register a newly created customer account.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function mark_new_account( int $user_id ) {
		if ( $user_id < 1 || get_user_meta( $user_id, self::META_REGISTERED, true ) ) {
			return;
		}
		update_user_meta( $user_id, self::META_REGISTERED, current_time( 'mysql' ) );
		update_user_meta( $user_id, self::META_CONFIRMED, 0 );
		$this->send_confirmation_email( $user_id );
	}

	/**
	 * Issue a fresh confirmation token.
	 *
	 * Only the HASH of the token is stored: a database read must not
	 * reveal working confirmation links. The raw token travels in the
	 * confirmation email only. Issuing also (re)starts the token
	 * lifetime.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return string Raw token (empty on failure).
	 */
	private function issue_token( int $user_id ): string {
		$token = wp_generate_password( 32, false, false );
		update_user_meta( $user_id, self::META_TOKEN, wp_hash_password( $token ) );
		update_user_meta( $user_id, self::META_TOKEN_TIME, (string) time() );
		return $token;
	}

	/**
	 * Is the account confirmed?
	 *
	 * Accounts that never went through the purchase flow (no registration
	 * meta) are treated as confirmed.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_confirmed( int $user_id ): bool {
		$registered = get_user_meta( $user_id, self::META_REGISTERED, true );
		if ( ! $registered ) {
			return true;
		}
		return (bool) get_user_meta( $user_id, self::META_CONFIRMED, true );
	}

	/**
	 * Build the confirmation URL for a user.
	 *
	 * Every call issues a FRESH token (the stored value is only a hash,
	 * so a link cannot be rebuilt from the database). Old links stop
	 * working the moment a new one is issued, and each link expires
	 * after TOKEN_LIFETIME.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public function get_confirmation_url( int $user_id ): string {
		if ( $user_id < 1 ) {
			return '';
		}
		$token = $this->issue_token( $user_id );
		return add_query_arg(
			array(
				self::QUERY_VAR => rawurlencode( $token ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Handle the confirmation link on template_redirect.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function handle_confirmation() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed token, single use.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) );
		$user  = $this->get_user_by_token( $token );
		if ( ! $user ) {
			/**
			 * Invalid or expired token: send the user to the portal
			 * with an error notice instead of a silent redirect. The
			 * flag must not reuse the confirmation query var, or the
			 * handler would re-trigger and loop.
			 */
			wp_safe_redirect( add_query_arg( 'iwlg-confirm-status', 'failed', $this->get_portal_url() ) );
			exit;
		}
		/**
		 * The token stays valid after confirmation: mail clients and
		 * security scanners prefetch links from logged emails, which
		 * would otherwise burn the single-use token before the human
		 * clicks it, leaving a confirmed account without a password
		 * and a misleading "stale link" error. Possession of the
		 * token already proves control of the email address, and the
		 * set-password screen still requires its own one-time reset
		 * key, so keeping the token leaks nothing. Re-clicks are
		 * idempotent and simply lead back to the set-password form.
		 * The token is cleared when the password is actually set
		 * (after_password_reset).
		 */
		$was_confirmed = (bool) get_user_meta( intval( $user->ID ), self::META_CONFIRMED, true );
		if ( ! $was_confirmed ) {
			update_user_meta( intval( $user->ID ), self::META_CONFIRMED, 1 );
			$this->simple_history_logger_helper(
				'Account confirmed',
				array( 'user' => $user->user_email ),
				'notice'
			);
			/**
			 * Fires after an account has been confirmed.
			 *
			 * @param int $user_id User ID.
			 * @since 1.0.0
			 */
			do_action( 'iworks-license-gate/account/confirmed', intval( $user->ID ) );
		}
		/**
		 * Send the user straight to the set-password screen: the
		 * confirmation link already proves the email address, so they
		 * choose a password and log in right away.
		 *
		 * The redirect carries the confirmation TOKEN, not a one-time
		 * reset key. Reset keys are stored as a single mutable
		 * activation-key field per user: every call to
		 * get_password_reset_key() invalidates the previous one, so
		 * when mail scanners prefetch the confirmation link, the key
		 * in the human's redirect URL can be stale by the time the
		 * page loads. The token is idempotent (multiple prefetches all
		 * carry the same value) and the portal validates the
		 * set-password POST against it directly.
		 */
		wp_safe_redirect(
			add_query_arg(
				array(
					'iwlg-rp-token' => rawurlencode( $token ),
				),
				$this->get_portal_url()
			)
		);
		exit;
	}

	/**
	 * Find a user by confirmation token.
	 *
	 * The stored value is a hash, so the token is verified per user
	 * with wp_check_password(). Tokens expire after TOKEN_LIFETIME.
	 * Public so the portal can validate the set-password step against
	 * the confirmation token directly (see handle_confirmation()).
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Token.
	 * @return WP_User|null
	 */
	public function get_user_by_token( string $token ) {
		if ( '' === $token ) {
			return null;
		}
		$query = new WP_User_Query(
			array(
				'meta_key'     => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_compare
				'number'       => 100,
				'fields'       => 'all',
			)
		);
		foreach ( $query->get_results() as $user ) {
			$hash = (string) get_user_meta( $user->ID, self::META_TOKEN, true );
			if ( '' === $hash || ! wp_check_password( $token, $hash, $user->ID ) ) {
				continue;
			}
			$issued = (int) get_user_meta( $user->ID, self::META_TOKEN_TIME, true );
			if ( $issued > 0 && ( time() - $issued ) > self::TOKEN_LIFETIME ) {
				return null;
			}
			return $user;
		}
		return null;
	}

	/**
	 * Daily cron: reminders, warnings and cleanup for unconfirmed accounts.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function run_daily() {
		$resend_days = intval( $this->get_option_value( 'confirm_resend_days' ) );
		$delete_days = intval( $this->get_option_value( 'confirm_delete_days' ) );
		$users       = get_users(
			array(
				'meta_key'   => self::META_CONFIRMED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '0', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'     => 500,
				'fields'     => 'all',
			)
		);
		foreach ( $users as $user ) {
			$registered = (string) get_user_meta( $user->ID, self::META_REGISTERED, true );
			if ( '' === $registered ) {
				continue;
			}
			$age_days = (int) floor( ( time() - strtotime( $registered ) ) / DAY_IN_SECONDS );
			/**
			 * One-time reminder: a fresh confirmation email after N days
			 * (not repeated), before the account is deleted.
			 */
			if ( $resend_days > 0 && $age_days >= $resend_days ) {
				$this->send_once_daily( intval( $user->ID ), self::META_REMINDERS, 'confirmation_reminder' );
			}
			/**
			 * Deletion warning before the deadline. A short delete period
			 * (fewer than 3 days) gives no useful lead time, so no warning
			 * is sent there.
			 */
			if ( $delete_days >= 3 ) {
				$warn_days = ( $delete_days > 4 ) ? 3 : 1;
				if ( $age_days === $delete_days - $warn_days ) {
					$this->send_once_daily( intval( $user->ID ), self::META_WARNED, 'deletion_warning' );
				}
			}
			/**
			 * Delete long-unconfirmed accounts: the deletion email goes
			 * out first, licenses are kept.
			 */
			if ( $delete_days > 0 && $age_days >= $delete_days ) {
				$this->send_account_deleted_email( intval( $user->ID ) );
				$this->delete_unconfirmed( intval( $user->ID ) );
			}
		}
	}

	/**
	 * Send a lifecycle email at most once per day.
	 *
	 * The meta key stores the day the email was last sent; a stale
	 * count from the old reminder logic simply counts as "not sent
	 * today", so nothing is lost on upgrade.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $meta    Meta key guarding the send.
	 * @param string $kind    Email kind: 'confirmation_reminder' or 'deletion_warning'.
	 * @return void
	 */
	private function send_once_daily( int $user_id, string $meta, string $kind ) {
		$today      = gmdate( 'Y-m-d' );
		$meta_value = (string) get_user_meta( $user_id, $meta, true );
		if ( $today === $meta_value ) {
			return;
		}
		$sent = false;
		if ( 'confirmation_reminder' === $kind ) {
			$sent = $this->send_confirmation_email( $user_id, true );
		} elseif ( 'deletion_warning' === $kind ) {
			$sent = $this->send_delete_warning_email( $user_id );
		}
		if ( $sent ) {
			update_user_meta( $user_id, $meta, $today );
		}
	}

	/**
	 * Send the "account will be deleted" warning email.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function send_delete_warning_email( int $user_id ): bool {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return false;
		}
		$delete_days = intval( $this->get_option_value( 'confirm_delete_days' ) );
		$days_left   = max( 1, $delete_days - (int) floor( ( time() - strtotime( (string) get_user_meta( $user_id, self::META_REGISTERED, true ) ) ) / DAY_IN_SECONDS ) );
		$url         = $this->get_confirmation_url( $user_id );
		if ( '' === $url ) {
			return false;
		}
		return $this->send_lifecycle_email(
			$user,
			'confirm_delete_warn_subject',
			'confirm_delete_warn_body',
			array(
				'{confirm_url}' => $url,
				'{days}'        => (string) $days_left,
			),
			array( '{confirm_url}' )
		);
	}

	/**
	 * Send the "account was deleted" email.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function send_account_deleted_email( int $user_id ): bool {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return false;
		}
		return $this->send_lifecycle_email(
			$user,
			'confirm_delete_subject',
			'confirm_delete_body',
			array(
				'{register_url}' => $this->get_portal_url(),
			),
			array( '{register_url}' )
		);
	}

	/**
	 * Send a lifecycle email through the branded template.
	 *
	 * Reads subject and body from the given options, replaces the
	 * placeholders and prefixes the subject with the site name.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $user               Recipient.
	 * @param string  $subject_option     Option holding the subject.
	 * @param string  $body_option        Option holding the body.
	 * @param array   $extra_placeholders Additional placeholders.
	 * @param array   $url_placeholders   Placeholders rendered as links.
	 * @return bool
	 */
	private function send_lifecycle_email( WP_User $user, string $subject_option, string $body_option, array $extra_placeholders = array(), array $url_placeholders = array() ): bool {
		$subject = (string) $this->get_option_value( $subject_option );
		$body    = (string) $this->get_option_value( $body_option );
		if ( '' === $subject || '' === $body ) {
			return false;
		}
		$site_name    = (string) get_bloginfo( 'name' );
		$placeholders = array_merge(
			array(
				'{email}'     => $user->user_email,
				'{site_name}' => $site_name,
			),
			$extra_placeholders
		);
		$subject      = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $subject );
		if ( '' !== $site_name && ! str_starts_with( $subject, '[' . $site_name . ']' ) ) {
			$subject = '[' . $site_name . '] ' . $subject;
		}
		return (bool) wp_mail(
			$user->user_email,
			$subject,
			$this->build_email_html(
				$body,
				$placeholders,
				$url_placeholders
			),
			$this->get_email_headers()
		);
	}

	/**
	 * Delete an unconfirmed account, keeping its licenses.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private function delete_unconfirmed( int $user_id ) {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user || $this->is_confirmed( $user_id ) ) {
			return;
		}
		$email = $user->user_email;
		$this->simple_history_logger_helper(
			'Unconfirmed account deleted',
			array( 'user' => $email ),
			'notice'
		);
		/**
		 * Fires before an unconfirmed account is deleted. Licenses keep the
		 * owner email and re-attach automatically when the account is
		 * recreated with the same email.
		 *
		 * @param int    $user_id User ID.
		 * @param string $email   Account email.
		 * @since 1.0.0
		 */
		do_action( 'iworks-license-gate/account/before_delete_unconfirmed', $user_id, $email );
		if ( is_multisite() ) {
			wpmu_delete_user( $user_id );
		} else {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user_id );
		}
	}

	/**
	 * Send the confirmation email.
	 *
	 * @since 1.0.0
	 *
	 * @param int  $user_id User ID.
	 * @param bool $reminder Whether this is a reminder (uses reminder template).
	 * @return bool
	 */
	private function send_confirmation_email( int $user_id, bool $reminder = false ): bool {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return false;
		}
		$url = $this->get_confirmation_url( $user_id );
		if ( '' === $url ) {
			return false;
		}
		$subject = (string) $this->get_option_value( 'confirm_subject' );
		$body    = (string) $this->get_option_value( 'confirm_body' );
		if ( '' === $subject || '' === $body ) {
			return false;
		}
		$placeholders = array(
			'{confirm_url}' => $url,
			'{email}'       => $user->user_email,
			'{site_name}'   => get_bloginfo( 'name' ),
		);
		$subject      = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $subject );
		/**
		 * Prefix the subject with the site name, like the core
		 * notifications do — it identifies the sender at a glance.
		 */
		$site_name = (string) $placeholders['{site_name}'];
		if ( '' !== $site_name && ! str_starts_with( $subject, '[' . $site_name . ']' ) ) {
			$subject = '[' . $site_name . '] ' . $subject;
		}
		/**
		 * The body keeps the raw {confirm_url} placeholder — the email
		 * builder renders it as a clickable link inside the template.
		 */
		return wp_mail(
			$user->user_email,
			$subject,
			$this->build_email_html(
				$body,
				$placeholders,
				array( '{confirm_url}' )
			),
			$this->get_email_headers()
		);
	}

	/**
	 * Wrap the core "password changed" email (sent to the user) in the
	 * branded HTML template.
	 *
	 * Core fires this filter before replacing its ###...### placeholders,
	 * so they are resolved here first and the finished body goes through
	 * the email builder.
	 *
	 * @since 1.0.0
	 *
	 * @param array $pass_change_email Email data: to, subject, message, headers.
	 * @param array $user              The original user array.
	 * @return array
	 */
	public function brand_core_password_change_email( array $pass_change_email, array $user ): array {
		$replacements = array(
			'###USERNAME###'    => $user['user_login'] ?? '',
			'###ADMIN_EMAIL###' => get_option( 'admin_email' ),
			'###EMAIL###'       => $user['user_email'] ?? '',
			'###SITENAME###'    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'###SITEURL###'     => home_url( '/' ),
		);
		/**
		 * Explain why the notice arrived, especially for first-time
		 * passwords set through the confirmation link.
		 */
		$pass_change_email['message'] .= "\r\n\r\n"
			. __(
				'This can also be the first password you chose after confirming your account. In that case, no action is needed. You can log in with your new password.',
				'iworks-license-gate'
			);
		return $this->brand_core_email( $pass_change_email, $replacements );
	}

	/**
	 * Wrap the core password-change notice (the admin copy) in the
	 * branded HTML template.
	 *
	 * @since 1.0.0
	 *
	 * @param array   $email Email data: to, subject, message, headers.
	 * @param WP_User $user  User whose password was changed.
	 * @return array
	 */
	public function brand_core_admin_password_change_email( array $email, WP_User $user ): array {
		/* translators: %s: User login name. */
		$email['message'] = sprintf( __( 'Password changed for user: %s', 'iworks-license-gate' ), $user->user_login );
		return $this->brand_core_email( $email, array() );
	}

	/**
	 * Wrap the core password-reset email (sent on "Lost your password?")
	 * in the branded HTML template.
	 *
	 * The reset link in the plain-text body is swapped for a placeholder
	 * and rendered by the email builder as a clickable link. An empty
	 * message keeps the core short-circuit (email not sent).
	 *
	 * @since 1.0.0
	 *
	 * @param string  $message    Email message.
	 * @param string  $key        The password reset key.
	 * @param string  $user_login The username for the user.
	 * @param WP_User $user_data  WP_User object.
	 * @return string
	 */
	public function brand_core_reset_password_email( string $message, string $key, string $user_login, WP_User $user_data ): string {
		if ( '' === trim( $message ) ) {
			return $message;
		}
		/**
		 * The reset link points to the customer portal, which renders
		 * the set-password form with the site layout — the user never
		 * sees the bare wp-login.php screen.
		 */
		$reset_url = add_query_arg(
			array(
				'iwlg-rp' => $key,
				'login'   => rawurlencode( $user_login ),
			),
			$this->get_portal_url()
		);
		if ( ! preg_match( '#https?://\S+#', $message, $matches ) ) {
			return $message;
		}
		$body = str_replace( $matches[0], '{reset_url}', $message );
		return $this->build_email_html(
			$body,
			array(
				'{email}'     => $user_data->user_email,
				'{reset_url}' => esc_url( $reset_url ),
			),
			array( '{reset_url}' )
		);
	}

	/**
	 * Declare the branded reset-password email as HTML (core sends it
	 * with plain-text headers by default).
	 *
	 * @since 1.0.0
	 *
	 * @param array $notification_email Email data: to, subject, message, headers.
	 * @return array
	 */
	public function reset_password_email_headers( array $notification_email ): array {
		$notification_email['headers'] = $this->get_email_headers();
		return $notification_email;
	}

	/**
	 * Resolve remaining placeholders and run a core email through the
	 * branded HTML template.
	 *
	 * @since 1.0.0
	 *
	 * @param array $email        Email data: to, subject, message, headers.
	 * @param array $replacements Placeholder name => value pairs.
	 * @return array
	 */
	private function brand_core_email( array $email, array $replacements ): array {
		$body             = strtr( (string) $email['message'], $replacements );
		$email['message'] = $this->build_email_html(
			$body,
			array(
				'{email}' => is_array( $email['to'] ) ? (string) reset( $email['to'] ) : (string) $email['to'],
			)
		);
		$email['headers'] = $this->get_email_headers();
		return $email;
	}

	/**
	 * Explicitly saving a user profile with a checked flag is not needed;
	 * admin users created in wp-admin are treated as confirmed.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function maybe_confirm_on_profile_save( int $user_id ) {
		// Users created by an admin (not through the purchase flow) count as confirmed.
		if ( ! get_user_meta( $user_id, self::META_REGISTERED, true ) && ! get_user_meta( $user_id, self::META_CONFIRMED, true ) ) {
			update_user_meta( $user_id, self::META_CONFIRMED, 1 );
		}
	}

	/**
	 * Drop the confirmation token once the password has been set.
	 *
	 * The token deliberately survives account confirmation (mail
	 * clients prefetch links), but it is no longer needed — and should
	 * not linger — after the user completes the set-password step.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $user User whose password was reset.
	 * @return void
	 */
	public function clear_confirm_token( WP_User $user ) {
		delete_user_meta( intval( $user->ID ), self::META_TOKEN );
		delete_user_meta( intval( $user->ID ), self::META_TOKEN_TIME );
	}
}

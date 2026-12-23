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
	 * Roles the assignment helper is allowed to replace.
	 *
	 * @since 1.0.0
	 * @var string[]
	 */
	const REPLACEABLE_ROLES = array( 'subscriber', self::ROLE_AWAITING, self::ROLE_CUSTOMER );

	/**
	 * User meta key: confirmation token.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_TOKEN = '_iw_license_gate_confirm_token';

	/**
	 * User meta key: registration timestamp.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_REGISTERED = '_iw_license_gate_registered';

	/**
	 * User meta key: number of reminders sent.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const META_REMINDERS = '_iw_license_gate_confirm_reminders';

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
		add_action( 'iworks-license-gate/cron/daily/run', array( $this, 'run_daily' ) );
		add_action( 'template_redirect', array( $this, 'handle_confirmation' ) );
		add_action( 'profile_update', array( $this, 'maybe_confirm_on_profile_save' ) );
		/**
		 * Roles: register on init (translations must be loaded before
		 * add_role labels) and on activation; unregister on uninstall.
		 */
		add_action( 'init', array( __CLASS__, 'register_roles' ) );
		add_action( 'iworks/iworks-license-gate/register_activation_hook', array( __CLASS__, 'register_roles' ) );
		add_action( 'iworks/iworks-license-gate/register_uninstall_hook', array( __CLASS__, 'unregister_roles' ) );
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
			add_role( self::ROLE_AWAITING, __( 'Awaiting', 'iworks-license-gate' ), array( 'read' => true ) );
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
	 * @param string $role    Role slug: ROLE_CUSTOMER or ROLE_AWAITING.
	 * @return void
	 */
	public static function assign_role( int $user_id, string $role ) {
		if ( ! in_array( $role, array( self::ROLE_CUSTOMER, self::ROLE_AWAITING ), true ) ) {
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
		update_user_meta( $user_id, self::META_TOKEN, wp_generate_password( 32, false, false ) );
		update_user_meta( $user_id, self::META_CONFIRMED, 0 );
		$this->send_confirmation_email( $user_id );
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
	 * @since 1.0.0
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public function get_confirmation_url( int $user_id ): string {
		$token = (string) get_user_meta( $user_id, self::META_TOKEN, true );
		if ( '' === $token ) {
			return '';
		}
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
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		update_user_meta( intval( $user->ID ), self::META_CONFIRMED, 1 );
		delete_user_meta( intval( $user->ID ), self::META_TOKEN );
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
		wp_safe_redirect( home_url( '/?iwlg-confirmed=1' ) );
		exit;
	}

	/**
	 * Find a user by confirmation token.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Token.
	 * @return WP_User|null
	 */
	private function get_user_by_token( string $token ) {
		if ( '' === $token ) {
			return null;
		}
		$query   = new WP_User_Query(
			array(
				'meta_key'   => self::META_TOKEN,
				'meta_value' => $token,
				'number'     => 1,
			)
		);
		$results = $query->get_results();
		if ( empty( $results ) ) {
			return null;
		}
		return $results[0];
	}

	/**
	 * Daily cron: reminders for unconfirmed accounts and cleanup.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function run_daily() {
		$reminder_days = $this->get_days_list( 'confirm_reminder_days' );
		$delete_days   = intval( $this->get_option_value( 'confirm_delete_days' ) );
		$users         = get_users(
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
			$age_days = floor( ( time() - strtotime( $registered ) ) / DAY_IN_SECONDS );
			/**
			 * Reminder emails.
			 */
			if ( in_array( intval( $age_days ), $reminder_days, true ) ) {
				$count = intval( get_user_meta( $user->ID, self::META_REMINDERS, true ) );
				if ( $count < count( $reminder_days ) ) {
					$this->send_confirmation_email( intval( $user->ID ), true );
					update_user_meta( $user->ID, self::META_REMINDERS, $count + 1 );
				}
			}
			/**
			 * Delete long-unconfirmed accounts (licenses are kept).
			 */
			if ( $delete_days > 0 && $age_days >= $delete_days ) {
				$this->delete_unconfirmed( intval( $user->ID ) );
			}
		}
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
	 * Parse a comma-separated days option into a list of integers.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Option name.
	 * @return int[]
	 */
	private function get_days_list( string $name ): array {
		$raw = (string) $this->get_option_value( $name );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		return array_filter( array_map( 'intval', array_map( 'trim', explode( ',', $raw ) ) ) );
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
}

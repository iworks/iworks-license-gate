<?php
/**
 * iWorks License Gate - Cron Class
 *
 * Scheduled tasks: license expiry, renewal reminders, account
 * confirmation reminders and cleanup.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-2.0
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_cron' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Cron functionality for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_cron extends iworks_iworks_license_gate_base {

	/**
	 * Cron hooks mapping.
	 *
	 * @since 1.0.0
	 * @var   array
	 */
	private array $hooks = array();

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		/**
		 * Register cron hooks.
		 */
		$this->hooks = array(
			'iworks-license-gate/cron/hourly'     => array(
				'method'   => 'run_event_hourly',
				'interval' => 'hourly',
			),
			'iworks-license-gate/cron/daily'      => array(
				'method'   => 'run_event_daily',
				'interval' => 'daily',
			),
			'iworks-license-gate/cron/twicedaily' => array(
				'method'   => 'run_event_twicedaily',
				'interval' => 'twicedaily',
			),
			'iworks-license-gate/cron/weekly'     => array(
				'method'   => 'run_event_weekly',
				'interval' => 'weekly',
			),
		);
		// Cron Hooks.
		foreach ( $this->hooks as $hook => $config ) {
			add_action( $hook, array( $this, $config['method'] ) );
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time(), $config['interval'], $hook );
			}
		}
		/**
		 * Daily jobs.
		 */
		add_action( 'iworks-license-gate/cron/daily/run', array( $this, 'run_daily_jobs' ), 5 );
	}

	/**
	 * Cron event hourly.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_event_hourly() {
		do_action( 'iworks-license-gate/cron/hourly/run' );
	}

	/**
	 * Cron event twicedaily.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_event_twicedaily() {
		do_action( 'iworks-license-gate/cron/twicedaily/run' );
	}

	/**
	 * Cron event daily.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_event_daily() {
		do_action( 'iworks-license-gate/cron/daily/run' );
	}

	/**
	 * Cron event weekly.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function run_event_weekly() {
		do_action( 'iworks-license-gate/cron/weekly/run' );
	}

	/**
	 * Daily maintenance jobs.
	 *
	 * - Expire licenses past their expiry date.
	 * - Send renewal reminders at configured thresholds.
	 * - Refresh changelog caches for products with a changelog URL.
	 * (Account confirmation reminders/cleanup run on the same hook via
	 * the accounts class.)
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function run_daily_jobs() {
		$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			return;
		}
		include_once $filename;
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->expire_overdue();
		$this->send_renewal_reminders( $licenses );
		$licenses->refresh_changelogs();
		$licenses->import_versions_from_changelog_all();
	}

	/**
	 * Send renewal reminder emails.
	 *
	 * @since 1.0.0
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 * @return void
	 */
	private function send_renewal_reminders( iworks_iworks_license_gate_licenses $licenses ) {
		$thresholds = (string) $this->get_option_value( 'renewal_reminder_days' );
		$thresholds = array_filter( array_map( 'intval', array_map( 'trim', explode( ',', $thresholds ) ) ) );
		if ( empty( $thresholds ) ) {
			return;
		}
		$subject = (string) $this->get_option_value( 'renewal_subject' );
		$body    = (string) $this->get_option_value( 'renewal_body' );
		if ( '' === $subject || '' === $body ) {
			return;
		}
		foreach ( $thresholds as $days ) {
			$due = $licenses->get_licenses_for_reminder( $days );
			foreach ( $due as $license ) {
				$sent = array_filter( array_map( 'intval', explode( ',', (string) $license['reminders_sent'] ) ) );
				if ( in_array( $days, $sent, true ) ) {
					continue;
				}
				if ( ! $this->send_renewal_email( $license, $days, $subject, $body ) ) {
					continue;
				}
				$licenses->mark_reminder_sent( intval( $license['id'] ), $days );
			}
		}
	}

	/**
	 * Send a single renewal reminder email.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $license  License row.
	 * @param int    $days     Threshold in days.
	 * @param string $subject  Subject template.
	 * @param string $body     Body template.
	 * @return bool
	 */
	private function send_renewal_email( array $license, int $days, string $subject, string $body ): bool {
		$to = (string) $license['owner_email'];
		if ( ! is_email( $to ) ) {
			return false;
		}
		/**
		 * The product bound to this license: its name goes into the
		 * placeholders, linked to the product page when one is set.
		 */
		$licenses     = new iworks_iworks_license_gate_licenses();
		$product      = $licenses->get_product( intval( $license['product_id'] ) );
		$product_id   = intval( $product['post_id'] ?? 0 );
		$product_url  = $product_id ? (string) get_permalink( $product_id ) : '';
		$product_name = $product ? (string) $product['name'] : '';
		$placeholders = array(
			'{key}'        => $license['license_key'],
			'{email}'      => $to,
			'{expiry}'     => $license['expiry_date'],
			'{days}'       => $days,
			'{site_name}'  => get_bloginfo( 'name' ),
			'{portal_url}' => $this->get_portal_url(),
			'{product}'    => '' !== $product_url
				? '<a href="' . esc_url( $product_url ) . '">' . esc_html( $product_name ) . '</a>'
				: esc_html( $product_name ),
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
		return wp_mail(
			$to,
			$subject,
			$this->build_email_html( $body, $placeholders, array( '{portal_url}' ), array( '{product}' ), array( '{key}' ) ),
			$this->get_email_headers()
		);
	}
}

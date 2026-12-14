<?php
/**
 * iWorks License Gate Options Configuration
 *
 * This file contains the configuration options for the iWorks License Gate.
 * It defines the structure of the plugin's options and settings pages.
 *
 * @package    Iworks_License_Gate
 * @subpackage Iworks_License_Gate
 * @author     Marcin Pietrzak <marcin@iworks.pl>
 * @copyright  2026-PLUGIN_TILL_YEAR Marcin Pietrzak
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0
 * @version    1.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get plugin options configuration
 *
 * Returns an array containing the configuration for the plugin's options pages
 * and settings.
 *
 * @return array Array of options configuration
 * @since 1.0.0
 */
function iworks_iworks_license_gate_options() {
	/**
	 * Initialize empty options array
	 */
	$options = array();

	/**
	 * Parent page placeholder
	 */
	$parent = null;

	$options['index'] = array(
		'version'    => '1.1',

		'page_title' => __( 'iWorks License Gate', 'iworks-license-gate' ),

		'menu'       => 'submenu',
		'parent'     => 'iworks-license-gate',

		'use_tabs'   => true,

		'options'    => apply_filters(
			'iworks-license-gate/etc/config/options',
			array(
				/**
				 * General.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'General', 'iworks-license-gate' ),
					'since' => '1.1.0',
				),
				array(
					'name'              => 'license_validity_days',
					'type'              => 'number',
					'th'                => __( 'Default license validity (days)', 'iworks-license-gate' ),
					'description'       => __( 'Used for new licenses and subscription renewals when no explicit period is given.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 365,
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'default_max_activations',
					'type'              => 'number',
					'th'                => __( 'Default maximum activations', 'iworks-license-gate' ),
					'description'       => __( 'Number of sites a license can be activated on, by default.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 1,
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'storage_path',
					'type'              => 'text',
					'th'                => __( 'Update storage directory', 'iworks-license-gate' ),
					'description'       => __( 'Absolute path outside the document root where plugin ZIP packages are stored. Served only after license validation.', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'portal_page_id',
					'type'              => 'number',
					'th'                => __( 'Customer portal page ID', 'iworks-license-gate' ),
					'description'       => __( 'Page containing the [license-gate-portal] shortcode; used in email links.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 0,
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'portal_allow_registration',
					'type'              => 'checkbox',
					'th'                => __( 'Allow registration on the portal', 'iworks-license-gate' ),
					'description'       => __( 'Show a registration form next to the login form on the [license-gate-portal] shortcode. New accounts get a password-set link by email and must confirm their address.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 1,
					'since'             => '1.2.0',
				),
				/**
				 * Renewal reminders.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Renewal reminders', 'iworks-license-gate' ),
					'since' => '1.1.0',
				),
				array(
					'name'              => 'renewal_reminder_days',
					'type'              => 'text',
					'th'                => __( 'Send reminders (days before expiry)', 'iworks-license-gate' ),
					'description'       => __( 'Comma-separated list, e.g. 14,7,1. Leave empty to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '14',
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'renewal_subject',
					'type'              => 'text',
					'th'                => __( 'Renewal reminder subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license is expiring soon', 'iworks-license-gate' ),
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'renewal_body',
					'type'              => 'textarea',
					'th'                => __( 'Renewal reminder body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {email}, {expiry}, {days}, {site_name}, {portal_url}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nYour license key {key} expires on {expiry} (in {days} days).\n\nRenew it here: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.1.0',
				),
				/**
				 * Account confirmation.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Account confirmation', 'iworks-license-gate' ),
					'since' => '1.1.0',
				),
				array(
					'name'              => 'confirm_reminder_days',
					'type'              => 'text',
					'th'                => __( 'Send confirmation reminders (days after registration)', 'iworks-license-gate' ),
					'description'       => __( 'Comma-separated list, e.g. 7,10. Leave empty to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '7',
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'confirm_delete_days',
					'type'              => 'number',
					'th'                => __( 'Delete unconfirmed accounts after (days)', 'iworks-license-gate' ),
					'description'       => __( 'Licenses are kept and re-attach if the account is recreated with the same email. Use 0 to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 14,
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'confirm_subject',
					'type'              => 'text',
					'th'                => __( 'Confirmation email subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Please confirm your account', 'iworks-license-gate' ),
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'confirm_body',
					'type'              => 'textarea',
					'th'                => __( 'Confirmation email body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {confirm_url}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nPlease confirm your account by clicking this link:\n{confirm_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.1.0',
				),
				/**
				 * Key delivery email.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'License key delivery email', 'iworks-license-gate' ),
					'since' => '1.1.0',
				),
				array(
					'name'              => 'key_delivery_subject',
					'type'              => 'text',
					'th'                => __( 'Key delivery subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license key', 'iworks-license-gate' ),
					'since'             => '1.1.0',
				),
				array(
					'name'              => 'key_delivery_body',
					'type'              => 'textarea',
					'th'                => __( 'Key delivery body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {email}, {expiry}, {site_name}, {portal_url}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nThank you for your purchase. Your license key:\n\n{key}\n\nManage your license here: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.1.0',
				),
			)
		),

		'metaboxes'  => apply_filters( 'iworks-license-gate/etc/config/metaboxes', array() ),

		'pages'      => apply_filters( 'iworks-license-gate/etc/config/pages', array() ),
	);

	return $options;
}

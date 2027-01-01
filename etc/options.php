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

	/**
	 * Published pages for page-selector fields.
	 *
	 * @return array<int, string> Page ID => title.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_pages_options' ) ) {
		/**
		 * Build the page-selector options list.
		 *
		 * @return array<int, string> Page ID => title.
		 */
		function iworks_iworks_license_gate_pages_options(): array {
			$pages = array( 0 => __( '— select —', 'iworks-license-gate' ) );
			foreach ( get_pages( array( 'sort_column' => 'menu_order,title' ) ) as $page ) {
				$pages[ $page->ID ] = $page->post_title . sprintf( ' (ID %d)', $page->ID );
			}
			return $pages;
		}
	}

	/**
	 * Stripe (WP Simple Pay) integration status.
	 *
	 * @return string HTML.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_stripe_info' ) ) {
		/**
		 * Build the Stripe integration status box.
		 *
		 * @return string HTML.
		 */
		function iworks_iworks_license_gate_stripe_info(): string {
			$active = class_exists( 'SimplePay\Core\SimplePay' ) || defined( 'SIMPLE_PAY_MAIN_FILE' );
			if ( ! $active ) {
				return sprintf(
					'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p></div>',
					__( 'WP Simple Pay is not active.', 'iworks-license-gate' ),
					sprintf(
						/* translators: %s: plugin URL. */
						__( 'Install and activate <a href="%s" target="_blank" rel="noopener">WP Simple Pay (Stripe)</a> to sell licenses with one-time or subscription payments.', 'iworks-license-gate' ),
						'https://wordpress.org/plugins/stripe/'
					)
				);
			}
			global $wpdb;
			$forms = (array) $wpdb->get_results( "SELECT p.ID, p.post_title, pr.name FROM {$wpdb->iworks_license_gate_products} pr JOIN {$wpdb->posts} p ON p.ID = pr.simpay_form_id WHERE pr.simpay_form_id > 0" );
			$lines = array(
				'<p>✔ ' . __( 'WP Simple Pay is active. Payments complete the purchase and issue licenses automatically.', 'iworks-license-gate' ) . '</p>',
			);
			if ( empty( $forms ) ) {
				$lines[] = sprintf(
					'<p class="description">%s</p>',
					__( 'No payment form is attached to a product yet. Edit a product and select its payment form. Purchases made with an attached form automatically create a license for that product.', 'iworks-license-gate' )
				);
			} else {
				$lines[] = '<p class="description">' . __( 'Attached payment forms:', 'iworks-license-gate' ) . '</p><ul>';
				foreach ( $forms as $form ) {
					$title   = '' !== trim( (string) $form->post_title ) ? $form->post_title : sprintf( '#%d', $form->ID );
					$lines[] = '<li>' . esc_html( $title . ' → ' . $form->name ) . '</li>';
				}
				$lines[] = '</ul>';
			}
			return implode( "\n", $lines );
		}
	}

	$options['index'] = array(
		'version'    => '1.1',

		'page_title' => __( 'iWorks License Gate', 'iworks-license-gate' ),

		'menu_title' => __( 'Settings', 'iworks-license-gate' ),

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
					'since' => '1.0.0',
				),
				array(
					'name'              => 'mode',
					'type'              => 'radio',
					'options'           => array(
						'development' => array(
							'label' => __( 'Development', 'iworks-license-gate' ),
						),
						'test'        => array(
							'label' => __( 'Test', 'iworks-license-gate' ),
						),
						'production'  => array(
							'label' => __( 'Production', 'iworks-license-gate' ),
						),
					),
					'th'                => __( 'Mode', 'iworks-license-gate' ),
					'description'       => __( 'Select the environment this license server runs in. Development is the default for local setups. Use production for live license sales.', 'iworks-license-gate' ),
					'sanitize_callback' => array( 'iworks_iworks_license_gate', 'sanitize_mode' ),
					'default'           => 'development',
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'license_validity_days',
					'type'              => 'number',
					'th'                => __( 'Default license validity (days)', 'iworks-license-gate' ),
					'description'       => __( 'Used for new licenses and subscription renewals when no explicit period is given.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 365,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'storage_path',
					'type'              => 'text',
					'th'                => __( 'Update storage directory', 'iworks-license-gate' ),
					'description'       => __( 'Absolute path outside the document root where plugin ZIP packages are stored. The server serves the packages only after license validation.', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					/**
					 * Packages sit outside the document root, so they can
					 * never be fetched directly over HTTP. Reject any
					 * path inside ABSPATH at save time.
					 */
					'sanitize_callback' => function ( $value ) {
						$path = trim( sanitize_text_field( (string) $value ) );
						if ( '' === $path ) {
							return '';
						}
						$real = realpath( $path );
						$base = wp_normalize_path( ABSPATH );
						$full = wp_normalize_path( ( false !== $real ) ? $real : $path );
						if ( '' !== $full && ( 0 === strpos( $full, $base ) || wp_normalize_path( $path ) === $base ) ) {
							add_settings_error(
								'storage_path',
								'iworks-license-gate-storage-path',
								__( 'The storage directory must be outside the WordPress installation directory.', 'iworks-license-gate' )
							);
							return '';
						}
						return $path;
					},
					'since'             => '1.0.0',
					'default'           => '',
				),
				/**
				 * Seller.
				 *
				 * The organization that sells the licenses; used as the
				 * "seller" of the schema.org Offer in the product
				 * JSON-LD. Empty values fall back to the site name and
				 * home URL.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Seller', 'iworks-license-gate' ),
					'since' => '1.1.1',
				),
				array(
					'name'              => 'seller_name',
					'type'              => 'text',
					'th'                => __( 'Seller name', 'iworks-license-gate' ),
					'description'       => __( 'Company or person selling the licenses, shown in the product structured data (schema.org Organization). Defaults to the site name.', 'iworks-license-gate' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '',
					'since'             => '1.1.1',
				),
				array(
					'name'              => 'seller_url',
					'type'              => 'url',
					'th'                => __( 'Seller URL', 'iworks-license-gate' ),
					'description'       => __( 'Website of the seller. Defaults to the home URL.', 'iworks-license-gate' ),
					'sanitize_callback' => function ( $value ) {
						return esc_url_raw( (string) $value );
					},
					'default'           => '',
					'since'             => '1.1.1',
				),
				array(
					'name'        => 'seller_logo',
					'type'        => 'image',
					'th'          => __( 'Seller logo', 'iworks-license-gate' ),
					'description' => __( 'Logo of the seller, included in the structured data when set.', 'iworks-license-gate' ),
					'max-width'   => 300,
					'max-height'  => 150,
					'default'     => '',
					'since'       => '1.1.1',
				),
				/**
				 * Users.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Users', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'create_account',
					'type'              => 'checkbox',
					'classes'           => array( 'switch-button' ),
					'th'                => __( 'Create account', 'iworks-license-gate' ),
					'description'       => __( 'Create a WordPress account for the buyer when a license is issued. If you disable the option, the plugin delivers licenses by email only.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 0,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'portal_allow_registration',
					'type'              => 'checkbox',
					'classes'           => array( 'switch-button' ),
					'th'                => __( 'Allow registration', 'iworks-license-gate' ),
					'description'       => __( 'Show a registration form next to the login form on the [license-gate-portal] shortcode. New accounts get a password-set link by email and must confirm their address.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 1,
					'since'             => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Unconfirmed Accounts', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_resend_days',
					'type'              => 'number',
					'th'                => __( 'Resend confirmation email after', 'iworks-license-gate' ),
					'label'             => __( 'days', 'iworks-license-gate' ),
					'description'       => __( 'Unconfirmed accounts get one more confirmation email after N days, before they are deleted. Use 0 to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 14,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_days',
					'type'              => 'number',
					'th'                => __( 'Delete unconfirmed accounts after', 'iworks-license-gate' ),
					'label'             => __( 'days', 'iworks-license-gate' ),
					'description'       => __( 'Licenses are kept and re-attach if the account is recreated with the same email. Use 0 to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 14,
					'since'             => '1.0.0',
				),
				/**
				 * Pages.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Pages', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'info',
					'value' => (
						intval( get_option( 'iworks_lg_portal_page_id' ) ) > 0
						? ''
						: sprintf(
							'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p></div>',
							__( 'No portal page selected.', 'iworks-license-gate' ),
							__( 'The "My Licenses" page will not display any portal content until you select a page below.', 'iworks-license-gate' )
						)
					),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'portal_page_id',
					'type'              => 'select',
					'th'                => __( 'Customer portal', 'iworks-license-gate' ),
					'description'       => __( 'Page containing the [license-gate-portal] shortcode. Used for portal redirects and links in emails.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 0,
					'since'             => '1.0.0',
					'options'           => is_admin() ? iworks_iworks_license_gate_pages_options() : array(),
				),
				/**
				 * Stripe (WP Simple Pay).
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Stripe (WP Simple Pay)', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'info',
					'value' => is_admin() ? iworks_iworks_license_gate_stripe_info() : '',
					'since' => '1.0.0',
				),
				/**
				 * Emails.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Email Messages', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Renewal reminders', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'renewal_reminder_days',
					'type'              => 'text',
					'th'                => __( 'Send reminders (days before expiry)', 'iworks-license-gate' ),
					'description'       => __( 'Comma-separated list, for example 14,7,1. Leave empty to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '14',
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'renewal_subject',
					'type'              => 'text',
					'th'                => __( 'Renewal reminder subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license expires soon', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'renewal_body',
					'type'              => 'textarea',
					'th'                => __( 'Renewal reminder body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {email}, {expiry}, {days}, {site_name}, {portal_url}, {product}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nThis is an automatic reminder: your {product} license key {key} will expire on {expiry}, which is in {days} days. After that, the license will stop receiving updates.\n\nRenew it in the customer portal: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.0.0',
				),
				/**
				 * Account confirmation.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'Account confirmation', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_subject',
					'type'              => 'text',
					'th'                => __( 'Confirmation email subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Please confirm your account', 'iworks-license-gate' ),
					'since'             => '1.0.0',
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
					'since'             => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Unconfirmed Accounts', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_warn_subject',
					'type'              => 'text',
					'th'                => __( 'Deletion warning subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your account will be deleted soon', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_warn_body',
					'type'              => 'textarea',
					'th'                => __( 'Deletion warning body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {confirm_url}, {days}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nYour account was not confirmed. If you do not confirm it within {days} days, the account will be deleted.\n\nConfirm now: {confirm_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_subject',
					'type'              => 'text',
					'th'                => __( 'Account deleted subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your account was deleted', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_body',
					'type'              => 'textarea',
					'th'                => __( 'Account deleted body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {register_url}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nYour account was not confirmed in time and has been deleted. Your licenses are safe and will be re-attached if you register again with the same email address.\n\nRegister again: {register_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.0.0',
				),
				/**
				 * Key delivery email.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'License key delivery email', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'email_footer',
					'type'              => 'textarea',
					'th'                => __( 'Email footer', 'iworks-license-gate' ),
					'description'       => __( 'Appended to every email sent by the plugin. Placeholders: {site_name}, {portal_url}, {email}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( 'This email was sent to {email} by {site_name}.<br />Manage your licenses in the <a href="{portal_url}">customer portal</a>.', 'iworks-license-gate' ),
					'rows'              => 4,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'key_delivery_subject',
					'type'              => 'text',
					'th'                => __( 'Key delivery subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license key', 'iworks-license-gate' ),
					'since'             => '1.0.0',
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
					'since'             => '1.0.0',
				),
				/**
				 * Key resend email.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'License key resend email', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'resend_subject',
					'type'              => 'text',
					'th'                => __( 'Key resend subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license key (reminder)', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'resend_body',
					'type'              => 'textarea',
					'th'                => __( 'Key resend body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {product}, {email}, {expiry}, {site_name}, {portal_url}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nAs requested, here is your license key for {product} again:\n\n{key}\n\nManage your license here: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.0.0',
				),
			)
		),

		'metaboxes'  => apply_filters( 'iworks-license-gate/etc/config/metaboxes', array() ),

		'pages'      => apply_filters( 'iworks-license-gate/etc/config/pages', array() ),
	);

	return $options;
}

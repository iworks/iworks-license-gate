<?php
/**
 * iWorks License Gate - WP Simple Pay Integration Class
 *
 * Generates licenses when a WP Simple Pay (Stripe) payment completes and
 * extends or expires them on subscription events.
 *
 * Product mapping: add a form custom field (or use the form metadata) named
 * "license_product" holding the product ID, or map forms to products via the
 * filter iworks-license-gate/simpay/form_product.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_integrations_simpay' ) ) {
	return;
}

require_once dirname( __DIR__, 3 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * WP Simple Pay integration for iWorks License Gate.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_integrations_simpay extends iworks_iworks_license_gate_base {

	/**
	 * Licenses service.
	 *
	 * @since 1.0.0
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct();
		/**
		 * One-time payments.
		 */
		add_action( 'simpay_webhook_payment_intent_succeeded', array( $this, 'handle_one_time' ), 10, 2 );
		/**
		 * Subscription started.
		 */
		add_action( 'simpay_webhook_subscription_created', array( $this, 'handle_subscription_created' ), 10, 2 );
		/**
		 * Subscription renewal (invoice paid after the first one).
		 */
		add_action( 'simpay_webhook_invoice_payment_succeeded', array( $this, 'handle_subscription_renewal' ), 10, 3 );
		/**
		 * Tag outgoing payment intents with the product's unique key.
		 * The form-request filters exist in newer/pro versions; the
		 * create-args filter is the fallback for older releases (the
		 * form is identified by metadata.simpay_form_id).
		 */
		add_filter( 'simpay_get_payment_intent_args_from_payment_form_request', array( $this, 'filter_payment_intent_args' ), 10, 2 );
		add_filter( 'simpay_get_paymentintent_args_from_payment_form_request', array( $this, 'filter_payment_intent_args' ), 10, 2 );
		add_filter( 'simpay_create_paymentintent_args', array( $this, 'filter_payment_intent_args' ) );
	}

	/**
	 * Add the product's unique key to payment intent metadata.
	 *
	 * The metadata name is the plugin prefix + "plugin_key". The product
	 * is resolved from the form ID already present in the metadata.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Payment intent arguments (includes metadata).
	 * @param mixed $form Form instance (when provided by the filter).
	 * @return array
	 */
	public function filter_payment_intent_args( $args, $form = null ) {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return $args;
		}
		$form_id = 0;
		if ( is_object( $form ) && isset( $form->id ) ) {
			$form_id = intval( $form->id );
		}
		if ( 0 >= $form_id && isset( $args['metadata']['simpay_form_id'] ) ) {
			$form_id = intval( $args['metadata']['simpay_form_id'] );
		}
		if ( 0 >= $form_id ) {
			return $args;
		}
		$product_id = $licenses->get_product_by_payment_form( $form_id );
		if ( 0 >= $product_id ) {
			return $args;
		}
		$product = $licenses->get_product( $product_id );
		if ( null === $product || '' === (string) $product['unique_key'] ) {
			return $args;
		}
		if ( ! isset( $args['metadata'] ) || ! is_array( $args['metadata'] ) ) {
			$args['metadata'] = array();
		}
		$args['metadata'][ IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'plugin_key' ] = (string) $product['unique_key'];
		/**
		 * Always tag the payment with the current user id (0 when not
		 * logged in), so the purchase can be matched to an account.
		 */
		$args['metadata'][ IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'user_id' ] = (string) get_current_user_id();
		return $args;
	}

	/**
	 * Load the licenses service on demand.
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
	 * Handle a successful one-time payment.
	 *
	 * @since 1.0.0
	 *
	 * @param object $event         Stripe event.
	 * @param object $paymentintent Stripe PaymentIntent.
	 * @return void
	 */
	public function handle_one_time( $event, $paymentintent ) {
		$email = $this->get_email( $paymentintent );
		if ( '' === $email ) {
			return;
		}
		$product_id = $this->get_product_id( $paymentintent );
		if ( $product_id < 1 ) {
			return;
		}
		$this->simple_history_logger_helper(
			'Payment received (one-time)',
			array(
				'email'             => $email,
				'product_id'        => $product_id,
				'payment_reference' => 'pi_' . ( $paymentintent->id ?? '' ),
				'stripe_event'      => (string) ( $event->type ?? 'payment_intent.succeeded' ),
			)
		);
		$this->create_license_for(
			$product_id,
			$email,
			array(
				'payment_reference' => 'pi_' . ( $paymentintent->id ?? '' ),
			)
		);
	}

	/**
	 * Handle a subscription creation.
	 *
	 * @since 1.0.0
	 *
	 * @param object $event        Stripe event.
	 * @param object $subscription Stripe subscription.
	 * @return void
	 */
	public function handle_subscription_created( $event, $subscription ) {
		$email = $this->get_email( $subscription );
		if ( '' === $email ) {
			return;
		}
		$product_id = $this->get_product_id( $subscription );
		if ( $product_id < 1 ) {
			return;
		}
		$this->simple_history_logger_helper(
			'Payment received (subscription created)',
			array(
				'email'           => $email,
				'product_id'      => $product_id,
				'subscription_id' => (string) ( $subscription->id ?? '' ),
				'stripe_event'    => (string) ( $event->type ?? 'customer.subscription.created' ),
			)
		);
		$this->create_license_for(
			$product_id,
			$email,
			array(
				'subscription_id'   => (string) ( $subscription->id ?? '' ),
				'payment_reference' => (string) ( $subscription->latest_invoice ?? '' ),
			)
		);
	}

	/**
	 * Handle a subscription renewal invoice.
	 *
	 * @since 1.0.0
	 *
	 * @param object $event        Stripe event.
	 * @param object $invoice      Stripe invoice.
	 * @param object $subscription Stripe subscription.
	 * @return void
	 */
	public function handle_subscription_renewal( $event, $invoice, $subscription ) {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$subscription_id = (string) ( $subscription->id ?? '' );
		if ( '' === $subscription_id ) {
			return;
		}
		$invoice_id = (string) ( $invoice->id ?? '' );
		/**
		 * Idempotency: the license stores the last processed invoice.
		 * A re-delivered invoice event must not extend again — and the
		 * FIRST invoice must not extend either, because subscription
		 * creation already granted the year for it.
		 */
		$license = $licenses->find_license_by_subscription_id( $subscription_id );
		if ( $license && '' !== $invoice_id && $invoice_id === (string) $license['payment_reference'] ) {
			$this->simple_history_logger_helper(
				'Duplicate invoice event ignored',
				array(
					'subscription_id' => $subscription_id,
					'invoice_id'      => $invoice_id,
				),
				'notice'
			);
			return;
		}
		$this->simple_history_logger_helper(
			'Payment received (subscription renewal)',
			array(
				'subscription_id' => $subscription_id,
				'invoice_id'      => $invoice_id,
				'stripe_event'    => (string) ( $event->type ?? 'invoice.payment_succeeded' ),
			)
		);
		$licenses->extend_license( $subscription_id );
		/**
		 * Stamp the invoice so its re-deliveries are recognized.
		 */
		if ( $license && '' !== $invoice_id ) {
			$licenses->update_license(
				intval( $license['id'] ),
				array(
					'payment_reference' => sanitize_text_field( $invoice_id ),
					'updated_at'        => current_time( 'mysql' ),
				)
			);
		}
	}

	/**
	 * Issue a license for a completed payment.
	 *
	 * Renewal-aware: when the buyer already holds an active license for
	 * the product it is extended by one year (subscriptions also get
	 * their subscription_id attached); otherwise a new one-year license
	 * is created and the key is emailed.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $product_id Product ID.
	 * @param string $email      Owner email.
	 * @param array  $extra      Extra license arguments.
	 * @return array|WP_Error License row or error.
	 */
	private function create_license_for( int $product_id, string $email, array $extra = array() ) {
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return new WP_Error( 'iworks-license-gate/no-service', __( 'Licenses service unavailable.', 'iworks-license-gate' ) );
		}
		/**
		 * Idempotency: Stripe re-delivers webhook events. A payment
		 * reference that already created or extended a license is a
		 * duplicate — do not renew again.
		 */
		$reference = sanitize_text_field( (string) ( $extra['payment_reference'] ?? '' ) );
		if ( '' !== $reference ) {
			$seen = $licenses->find_license_by_payment_reference( $reference );
			if ( $seen ) {
				$this->simple_history_logger_helper(
					'Duplicate payment event ignored',
					array(
						'email'             => $email,
						'payment_reference' => $reference,
					),
					'notice'
				);
				return $seen;
			}
		}
		$user_id  = $this->ensure_user( $email );
		$existing = $licenses->find_renewable_license( $user_id, $email, $product_id );
		/**
		 * Renewal: the buyer already holds an active license for this
		 * product — extend it by one year instead of creating a
		 * duplicate. Subscriptions also get their subscription_id
		 * attached so later invoice renewals extend the same license.
		 */
		if ( $existing ) {
			$renewed = $licenses->renew_license( intval( $existing['id'] ), 365 );
			if ( is_wp_error( $renewed ) ) {
				$this->simple_history_logger_helper( 'License renewal failed', array( 'email' => $email ), 'warning' );
				return $renewed;
			}
			$update = array();
			if ( ! empty( $extra['subscription_id'] ) && $extra['subscription_id'] !== (string) $renewed['subscription_id'] ) {
				$update['subscription_id'] = sanitize_text_field( (string) $extra['subscription_id'] );
			}
			if ( ! empty( $extra['payment_reference'] ) ) {
				$update['payment_reference'] = sanitize_text_field( (string) $extra['payment_reference'] );
			}
			if ( $update ) {
				$licenses->update_license( intval( $existing['id'] ), $update );
				$renewed = $licenses->get_license( intval( $existing['id'] ) );
			}
			$this->simple_history_logger_helper(
				'License renewed from payment',
				array(
					'email'      => $email,
					'product_id' => $product_id,
				),
				'notice'
			);
			return $renewed;
		}
		/**
		 * New purchase: one-year license, then the key email.
		 */
		$license = $licenses->create_license(
			array_merge(
				array(
					'product_id'    => $product_id,
					'user_id'       => $user_id,
					'owner_email'   => $email,
					'validity_days' => 365,
				),
				$extra
			)
		);
		if ( is_wp_error( $license ) ) {
			$this->simple_history_logger_helper( 'License creation failed', array( 'email' => $email ), 'warning' );
			return $license;
		}
		$this->send_key_email( $license );
		return $license;
	}

	/**
	 * Extract the customer email from a Stripe object.
	 *
	 * @since 1.0.0
	 *
	 * @param object $object Stripe PaymentIntent or Subscription.
	 * @return string Email or empty string.
	 */
	private function get_email( $object ): string {
		$candidates = array();
		if ( isset( $object->customer ) ) {
			if ( is_object( $object->customer ) ) {
				$candidates[] = $object->customer->email ?? '';
			}
		}
		if ( isset( $object->metadata ) && is_object( $object->metadata ) ) {
			$candidates[] = $object->metadata->email ?? '';
			$candidates[] = $object->metadata->customer_email ?? '';
		}
		if ( isset( $object->receipt_email ) ) {
			$candidates[] = $object->receipt_email;
		}
		foreach ( $candidates as $candidate ) {
			$email = sanitize_email( (string) $candidate );
			if ( is_email( $email ) ) {
				return $email;
			}
		}
		return '';
	}

	/**
	 * Resolve the product ID for a payment object.
	 *
	 * Reads the "license_product" metadata value or maps the Stripe
	 * checkout session/form through the filter.
	 *
	 * @since 1.0.0
	 *
	 * @param object $object Stripe PaymentIntent or Subscription.
	 * @return int Product ID (0 when unmapped).
	 */
	private function get_product_id( $object ): int {
		$product_id = 0;
		if ( isset( $object->metadata ) && is_object( $object->metadata ) ) {
			$product_id = intval( $object->metadata->license_product ?? 0 );
		}
		/**
		 * Fall back to the form mapping: the product form attaches a
		 * WP Simple Pay payment form (metadata.simpay_form_id) to a
		 * product, so any purchase through that form yields its license.
		 */
		if ( 0 >= $product_id && isset( $object->metadata->simpay_form_id ) ) {
			$licenses   = $this->get_licenses();
			$product_id = $licenses ? $licenses->get_product_by_payment_form( intval( $object->metadata->simpay_form_id ) ) : 0;
		}
		/**
		 * Filter the product ID for a payment.
		 *
		 * Use this to map WP Simple Pay forms to products, e.g. by form ID:
		 * return 3 when the form id is 42.
		 *
		 * @param int    $product_id Product ID.
		 * @param object $object     Stripe PaymentIntent or Subscription.
		 * @since 1.0.0
		 */
		return intval( apply_filters( 'iworks-license-gate/simpay/product_id', $product_id, $object ) );
	}

	/**
	 * Ensure a WP account exists for the buyer.
	 *
	 * Creates a subscriber account when the email is unknown and sends the
	 * standard WP user notification (set-password flow). Also schedules the
	 * confirmation reminder via the accounts service.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email Buyer email.
	 * @return int User ID.
	 */
	private function ensure_user( string $email ): int {
		/**
		 * When account creation is disabled, licenses are delivered by
		 * email only — no WordPress account is created or promoted.
		 */
		if ( 1 !== intval( $this->get_option_value( 'create_account' ) ) ) {
			return 0;
		}
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			/**
			 * Existing account: promote default roles to Customer.
			 */
			iworks_iworks_license_gate_accounts::assign_role( intval( $user->ID ), iworks_iworks_license_gate_accounts::ROLE_CUSTOMER );
			return intval( $user->ID );
		}
		$user_id = wp_insert_user(
			array(
				'user_email' => $email,
				'user_login' => $email,
				'nickname'   => $email,
				'user_pass'  => wp_generate_password( 24, true, true ),
				'role'       => apply_filters( 'iworks-license-gate/account/role', iworks_iworks_license_gate_accounts::ROLE_CUSTOMER, $email ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return 0;
		}
		wp_new_user_notification( $user_id, null, 'both' );
		/**
		 * Notify the accounts service about the new unconfirmed account.
		 */
		do_action( 'iworks-license-gate/account/created', intval( $user_id ) );
		return intval( $user_id );
	}

	/**
	 * Send the license key email to the buyer.
	 *
	 * @since 1.0.0
	 *
	 * @param array $license License row.
	 * @return bool
	 */
	private function send_key_email( array $license ): bool {
		$to      = (string) $license['owner_email'];
		$subject = (string) $this->get_option_value( 'key_delivery_subject' );
		$body    = (string) $this->get_option_value( 'key_delivery_body' );
		if ( '' === $subject || '' === $body ) {
			return false;
		}
		$placeholders = array(
			'{key}'        => $license['license_key'],
			'{email}'      => $to,
			'{expiry}'     => $license['expiry_date'],
			'{site_name}'  => get_bloginfo( 'name' ),
			'{portal_url}' => $this->get_portal_url(),
		);
		$subject = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $subject );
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
		 * renders the portal URL as a link and the key as a monospace box.
		 */
		return wp_mail(
			$to,
			$subject,
			$this->build_email_html( $body, $placeholders, array( '{portal_url}' ), array(), array( '{key}' ) ),
			$this->get_email_headers()
		);
	}

	/**
	 * Replace email template placeholders.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text         Template.
	 * @param array  $placeholders Placeholder => value.
	 * @return string
	 */
	private function replace_placeholders( string $text, array $placeholders ): string {
		return str_replace( array_keys( $placeholders ), array_values( $placeholders ), $text );
	}
}

<?php
/**
 * WP Simple Pay integration tests: license issuance and idempotency.
 *
 * @package Iworks_License_Gate
 */

/**
 * Test the Stripe webhook handlers: a payment issues one license, a
 * re-delivered event issues nothing, and subscription renewals extend
 * exactly once per invoice.
 */
class TestSimpayPayments extends WP_UnitTestCase {

	/**
	 * Licenses service.
	 *
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Integration instance.
	 *
	 * @var iworks_iworks_license_gate_integrations_simpay
	 */
	private $simpay;

	/**
	 * Product id.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/class-iworks-iworks-license-gate-licenses.php';
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/iworks-license-gate/integrations/class-iworks-iworks-license-gate-integrations-simpay.php';
		$this->licenses = new iworks_iworks_license_gate_licenses();
		$this->simpay   = new iworks_iworks_license_gate_integrations_simpay();
		$id             = $this->licenses->save_product(
			array(
				'slug'           => 'simpay-test',
				'name'           => 'Simpay Test',
				'type'           => 'plugin',
				'simpay_form_id' => 77,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_id = intval( $id );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->licenses->delete_product( $this->product_id );
		parent::tear_down();
	}

	/**
	 * A Stripe-like metadata object.
	 *
	 * @param array $metadata Metadata key => value.
	 * @return object
	 */
	private function metadata( array $metadata ): object {
		return (object) $metadata;
	}

	/**
	 * A one-time payment issues a license with the payment reference.
	 */
	public function test_one_time_payment_creates_license() {
		$pi = (object) array(
			'id'       => 'first',
			'metadata' => $this->metadata(
				array(
					'simpay_form_id' => '77',
					'email'          => 'buyer@example.com',
				)
			),
		);
		$this->simpay->handle_one_time( (object) array( 'type' => 'payment_intent.succeeded' ), $pi );
		$found = $this->licenses->find_license_by_payment_reference( 'pi_first' );
		$this->assertIsArray( $found );
		$this->assertSame( $this->product_id, intval( $found['product_id'] ) );
		$this->assertSame( 'buyer@example.com', $found['owner_email'] );
	}

	/**
	 * A re-delivered one-time payment event changes nothing: no second
	 * license and no extension of the first.
	 */
	public function test_one_time_replay_is_ignored() {
		$pi = (object) array(
			'id'       => 'replay',
			'metadata' => $this->metadata(
				array(
					'simpay_form_id' => '77',
					'email'          => 'replay@example.com',
				)
			),
		);
		$event = (object) array( 'type' => 'payment_intent.succeeded' );
		$this->simpay->handle_one_time( $event, $pi );
		$first = $this->licenses->find_license_by_payment_reference( 'pi_replay' );
		$this->assertIsArray( $first );
		$expiry = $first['expiry_date'];
		/**
		 * Re-delivery of the same event.
		 */
		$this->simpay->handle_one_time( $event, $pi );
		$second = $this->licenses->find_license_by_payment_reference( 'pi_replay' );
		$this->assertSame( intval( $first['id'] ), intval( $second['id'] ) );
		$this->assertSame( $expiry, $second['expiry_date'] );
		/**
		 * No duplicate license was created for the buyer.
		 */
		$all = $this->licenses->find_renewable_license( 0, 'replay@example.com', $this->product_id );
		$this->assertSame( intval( $first['id'] ), intval( $all['id'] ) );
	}

	/**
	 * A second, different payment from the same buyer renews the
	 * existing license (by one year) instead of creating a duplicate.
	 */
	public function test_second_payment_renews_existing_license() {
		$pi_one = (object) array(
			'id'       => 'one',
			'metadata' => $this->metadata(
				array(
					'simpay_form_id' => '77',
					'email'          => 'renewal@example.com',
				)
			),
		);
		$this->simpay->handle_one_time( (object) array( 'type' => 'payment_intent.succeeded' ), $pi_one );
		$first = $this->licenses->find_license_by_payment_reference( 'pi_one' );
		$this->assertIsArray( $first );
		$pi_two = (object) array(
			'id'       => 'two',
			'metadata' => $this->metadata(
				array(
					'simpay_form_id' => '77',
					'email'          => 'renewal@example.com',
				)
			),
		);
		$this->simpay->handle_one_time( (object) array( 'type' => 'payment_intent.succeeded' ), $pi_two );
		$licenses = $this->licenses->find_license_by_payment_reference( 'pi_two' );
		$this->assertIsArray( $licenses );
		$this->assertSame( 'pi_two', $licenses['payment_reference'] );
		$this->assertSame( intval( $first['id'] ), intval( $licenses['id'] ) );
		/**
		 * The second payment extended the expiry by roughly a year.
		 */
		$expected = gmdate( 'Y-m-d', strtotime( $first['expiry_date'] ) );
		$this->assertSame( $expected, gmdate( 'Y-m-d', strtotime( '-365 days', strtotime( $licenses['expiry_date'] ) ) ) );
	}

	/**
	 * A subscription renewal extends the license once per invoice and
	 * stamps the invoice id; the first invoice does not extend at all,
	 * because subscription creation already granted that year.
	 */
	public function test_subscription_renewal_extends_once_per_invoice() {
		$licenses = $this->licenses;
		$license  = $licenses->create_license(
			array(
				'product_id'        => $this->product_id,
				'owner_email'       => 'subscriber@example.com',
				'expiry_date'       => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
				'subscription_id'   => 'sub_test',
				'payment_reference' => 'in_first',
			)
		);
		$this->assertIsArray( $license );
		$event        = (object) array( 'type' => 'invoice.payment_succeeded' );
		$subscription = (object) array( 'id' => 'sub_test' );
		/**
		 * The first invoice: subscription creation already granted this
		 * year, so the renewal handler must be a no-op.
		 */
		$invoice = (object) array( 'id' => 'in_first' );
		$this->simpay->handle_subscription_renewal( $event, $invoice, $subscription );
		$row = $licenses->get_license( intval( $license['id'] ) );
		$this->assertSame( $license['expiry_date'], $row['expiry_date'] );
		/**
		 * The second invoice extends by a year and is stamped.
		 */
		$invoice = (object) array( 'id' => 'in_second' );
		$this->simpay->handle_subscription_renewal( $event, $invoice, $subscription );
		$row = $licenses->get_license( intval( $license['id'] ) );
		$this->assertSame( 'in_second', $row['payment_reference'] );
		$expected = gmdate( 'Y-m-d', strtotime( $license['expiry_date'] ) );
		$this->assertSame( $expected, gmdate( 'Y-m-d', strtotime( '-365 days', strtotime( $row['expiry_date'] ) ) ) );
		/**
		 * A re-delivered second invoice must not extend again.
		 */
		$this->simpay->handle_subscription_renewal( $event, $invoice, $subscription );
		$row2 = $licenses->get_license( intval( $license['id'] ) );
		$this->assertSame( $row['expiry_date'], $row2['expiry_date'] );
	}

	/**
	 * The finders return null for unknown references and empty input.
	 */
	public function test_finders_reject_unknown_input() {
		$this->assertNull( $this->licenses->find_license_by_payment_reference( 'pi_unknown' ) );
		$this->assertNull( $this->licenses->find_license_by_payment_reference( '' ) );
		$this->assertNull( $this->licenses->find_license_by_subscription_id( 'sub_unknown' ) );
		$this->assertNull( $this->licenses->find_license_by_subscription_id( '' ) );
	}

	/**
	 * Stripe metadata never names the product: a payment whose
	 * metadata carries a license_product value but no mapped form
	 * issues nothing, and a wrong form maps to the form's product.
	 */
	public function test_metadata_cannot_pick_the_product() {
		$event = (object) array( 'type' => 'payment_intent.succeeded' );
		/**
		 * Client-supplied license_product metadata without a mapped
		 * form must not issue a license.
		 */
		$pi = (object) array(
			'id'       => 'unmapped',
			'metadata' => $this->metadata(
				array(
					'license_product' => (string) $this->product_id,
					'email'           => 'attacker@example.com',
				)
			),
		);
		$this->simpay->handle_one_time( $event, $pi );
		$this->assertNull( $this->licenses->find_license_by_payment_reference( 'pi_unmapped' ) );
		/**
		 * A payment through the mapped form yields the form's product,
		 * whatever license_product claims.
		 */
		$pi = (object) array(
			'id'       => 'wrong-metadata',
			'metadata' => $this->metadata(
				array(
					'simpay_form_id'  => '77',
					'license_product' => '999999',
					'email'           => 'buyer@example.com',
				)
			),
		);
		$this->simpay->handle_one_time( $event, $pi );
		$license = $this->licenses->find_license_by_payment_reference( 'pi_wrong-metadata' );
		$this->assertIsArray( $license );
		$this->assertSame( $this->product_id, intval( $license['product_id'] ) );
	}

	/**
	 * A subscription creation issues a license with the subscription
	 * id as reference; a subscription event without an email is
	 * ignored.
	 */
	public function test_subscription_created_creates_license() {
		$sub = (object) array(
			'id'             => 'sub_123',
			'latest_invoice' => 'in_456',
			'metadata'       => $this->metadata(
				array(
					'simpay_form_id' => '77',
					'email'          => 'subscriber@example.com',
				)
			),
		);
		$this->simpay->handle_subscription_created(
			(object) array( 'type' => 'customer.subscription.created' ),
			$sub
		);
		$found = $this->licenses->find_license_by_subscription_id( 'sub_123' );
		$this->assertIsArray( $found );
		$this->assertSame( $this->product_id, intval( $found['product_id'] ) );
		$this->assertSame( 'subscriber@example.com', $found['owner_email'] );
		$this->assertSame( 'in_456', (string) $found['payment_reference'] );
		// No email: nothing is created.
		$no_email = (object) array(
			'id'       => 'sub_789',
			'metadata' => $this->metadata( array( 'simpay_form_id' => '77' ) ),
		);
		$this->simpay->handle_subscription_created(
			(object) array( 'type' => 'customer.subscription.created' ),
			$no_email
		);
		$this->assertNull( $this->licenses->find_license_by_subscription_id( 'sub_789' ) );
	}
}

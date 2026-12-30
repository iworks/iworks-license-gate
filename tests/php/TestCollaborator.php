<?php
/**
 * Collaborator role tests.
 *
 * Covers the collaborator role registration, the mint-once static
 * collaborator ID, key generation with a fixed last group, and the
 * portal generate-license / set-expiry actions.
 *
 * @package iworks_license_gate
 */

class TestCollaborator extends WP_UnitTestCase {

	/**
	 * Thrown by the captured wp_redirect handler.
	 */
	const REDIRECT_EXCEPTION = 'iwlg-test-redirect';

	/**
	 * Captured redirect target.
	 *
	 * @var string
	 */
	private $redirect = '';

	public function set_up(): void {
		parent::set_up();
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['HTTP_HOST']   = 'example.org';
		$_POST                  = array();
		$_GET                   = array();
		iworks_iworks_license_gate_accounts::register_roles();
	}

	public function tearDown(): void {
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		remove_all_filters( 'wp_redirect' );
		parent::tearDown();
	}

	/**
	 * Create a user with the given role.
	 *
	 * @param string $role Role slug.
	 * @return int User ID.
	 */
	private function make_user( string $role = 'subscriber' ): int {
		return self::factory()->user->create(
			array(
				'user_email' => 'collab' . wp_rand( 1000, 9999 ) . '@example.org',
				'role'       => $role,
			)
		);
	}

	/**
	 * Capture wp_redirect: store the target and stop execution.
	 *
	 * @return void
	 */
	private function capture_redirects(): void {
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->redirect = $location;
				throw new Exception( self::REDIRECT_EXCEPTION );
			},
			10,
			1
		);
	}

	/**
	 * Call a private portal method.
	 *
	 * @param string $name Method name.
	 * @param mixed  ...$args Arguments.
	 * @return mixed
	 */
	private function portal_private( string $name, ...$args ) {
		$portal = new iworks_iworks_license_gate_portal();
		$method = new ReflectionMethod( $portal, $name );
		return $method->invoke( $portal, ...$args );
	}

	/**
	 * The collaborator role is registered with the read capability.
	 */
	public function test_collaborator_role_registered() {
		$role = get_role( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		$this->assertNotNull( $role );
		$this->assertTrue( $role->has_cap( 'read' ) );
	}

	/**
	 * unregister_roles() removes the collaborator role too.
	 */
	public function test_collaborator_role_unregistered() {
		iworks_iworks_license_gate_accounts::unregister_roles();
		$this->assertNull( get_role( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR ) );
		iworks_iworks_license_gate_accounts::register_roles();
	}

	/**
	 * Assigning the collaborator role mints a static ID in user meta.
	 */
	public function test_assign_role_mints_collaborator_id() {
		$user_id = $this->make_user();
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		$user = get_user_by( 'id', $user_id );
		$this->assertSame( array( iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR ), $user->roles );
		$id = get_user_meta( $user_id, iworks_iworks_license_gate_accounts::META_COLLABORATOR_ID, true );
		$this->assertMatchesRegularExpression( '/^[A-HJ-NP-Z2-9]{5}$/', $id );
	}

	/**
	 * The collaborator ID is minted once and never changes.
	 */
	public function test_collaborator_id_is_stable() {
		$user_id = $this->make_user();
		$first   = iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id );
		$this->assertMatchesRegularExpression( '/^[A-HJ-NP-Z2-9]{5}$/', $first );
		$this->assertSame( $first, iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id ) );
		$this->assertSame( $first, iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id ) );
	}

	/**
	 * Two collaborators never share an ID.
	 */
	public function test_collaborator_ids_are_unique() {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = iworks_iworks_license_gate_accounts::get_collaborator_id( $this->make_user() );
		}
		$this->assertCount( 5, array_unique( $ids ) );
	}

	/**
	 * Keys generated with a collaborator suffix always end with it;
	 * plain keys keep three random groups.
	 */
	public function test_generate_key_with_suffix() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$key      = $licenses->generate_key( 'ABC23' );
		$this->assertStringEndsWith( '-ABC23', $key );
		$this->assertMatchesRegularExpression( '/^IWL-[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}-ABC23$/', $key );
		// Repeated generation keeps the suffix (collision loop only guards duplicates).
		$this->assertStringEndsWith( '-ABC23', $licenses->generate_key( 'ABC23' ) );
		// Invalid suffixes are ignored: result stays fully random.
		foreach ( array( 'TOOLONG!', 'ab', "12\n34" ) as $bad ) {
			$this->assertMatchesRegularExpression( '/^IWL-[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $licenses->generate_key( $bad ) );
		}
		// Lowercase and stray characters are sanitized, not rejected.
		$this->assertStringEndsWith( '-AB3CD', $licenses->generate_key( 'ab-3cD!' ) );
	}

	/**
	 * Collaborator-generated licenses carry the suffix key and the
	 * 'collaborator' origin; default origin is 'purchase'.
	 */
	public function test_create_license_with_origin_and_suffix() {
		$licenses  = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabtest', 'name' => 'Collab Test', 'type' => 'plugin' ) ) );
		$license   = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => 42,
				'owner_email' => 'owner@example.org',
				'origin'      => 'collaborator',
				'key_suffix'  => 'ZZZ24',
			)
		);
		$this->assertNotWPError( $license );
		$this->assertStringEndsWith( '-ZZZ24', $license['license_key'] );
		$stored = $licenses->get_license( intval( $license['id'] ) );
		$this->assertSame( 'collaborator', $stored['origin'] );
		// Default origin for the purchase flow.
		$plain = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => 43,
				'owner_email' => 'plain@example.org',
			)
		);
		$this->assertNotWPError( $plain );
		$this->assertSame( 'purchase', $licenses->get_license( intval( $plain['id'] ) )['origin'] );
		$licenses->delete_product( $product_id );
	}

	/**
	 * The portal generate action works for collaborators: license
	 * created with one-year expiry, collaborator-ID key, then redirected.
	 */
	public function test_portal_generate_license_as_collaborator() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabgen', 'name' => 'Collab Gen', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$this->capture_redirects();
		$_POST = array(
			'iworks_license_gate_action' => 'generate_license',
			'product_id'                 => $product_id,
			'iwlg_section'               => 'subscriptions',
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_generate_license' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=generated', $this->redirect );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$license = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->iworks_license_gate_licenses} WHERE user_id = %d", $user_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);
		$this->assertIsArray( $license );
		$this->assertSame( 'collaborator', $license['origin'] );
		$this->assertStringEndsWith( '-' . iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id ), $license['license_key'] );
		$expected = gmdate( 'Y-m-d', strtotime( current_time( 'mysql' ) . ' +365 days' ) );
		$this->assertStringStartsWith( $expected, $license['expiry_date'] );
		$licenses->delete_product( $product_id );
	}

	/**
	 * Non-collaborators are refused by the generate action.
	 */
	public function test_portal_generate_license_refused_for_non_collaborator() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabno', 'name' => 'Collab No', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		wp_set_current_user( $user_id );
		$this->capture_redirects();
		$_POST = array(
			'iworks_license_gate_action' => 'generate_license',
			'product_id'                 => $product_id,
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_generate_license' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=error', $this->redirect );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_licenses}" );
		$this->assertSame( '0', (string) $count );
		$licenses->delete_product( $product_id );
	}

	/**
	 * The expiry change action updates only own collaborator-generated
	 * licenses; past dates are rejected.
	 */
	public function test_portal_set_license_expiry() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabexp', 'name' => 'Collab Exp', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$license = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'exp@example.org',
				'origin'      => 'collaborator',
			)
		);
		$this->capture_redirects();
		// Past date is rejected.
		$_POST = array(
			'iworks_license_gate_action' => 'set_license_expiry',
			'license_id'                 => $license['id'],
			'expiry_date'                => '2020-01-01',
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_set_license_expiry' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=expiry_invalid', $this->redirect );
		// Future date is accepted (date-only input gets end-of-day).
		$this->redirect = '';
		$_POST['expiry_date'] = gmdate( 'Y-m-d', strtotime( '+400 days' ) );
		$_REQUEST             = $_POST;
		try {
			$this->portal_private( 'action_set_license_expiry' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=expiry', $this->redirect );
		$stored = $licenses->get_license( intval( $license['id'] ) );
		$this->assertStringStartsWith( $_POST['expiry_date'], $stored['expiry_date'] );
		$licenses->delete_product( $product_id );
	}

	/**
	 * The expiry action refuses licenses the user does not own or that
	 * are not collaborator-generated.
	 */
	public function test_portal_set_license_expiry_refuses_foreign_and_purchased() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabown', 'name' => 'Collab Own', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$this->capture_redirects();
		// Another user's collaborator license.
		$foreign = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id + 999,
				'owner_email' => 'other@example.org',
				'origin'      => 'collaborator',
			)
		);
		// Own purchase-origin license.
		$purchased = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'mine@example.org',
			)
		);
		foreach ( array( $foreign, $purchased ) as $license ) {
			$_POST = array(
				'iworks_license_gate_action' => 'set_license_expiry',
				'license_id'                 => $license['id'],
				'expiry_date'                => gmdate( 'Y-m-d', strtotime( '+400 days' ) ),
				'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
			);
			$_REQUEST = $_POST;
			try {
				$this->portal_private( 'action_set_license_expiry' );
				$this->fail( 'Expected redirect' );
			} catch ( Exception $e ) {
				$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
			}
			$this->assertStringContainsString( 'iwlg-sub=error', $this->redirect );
		}
		$licenses->delete_product( $product_id );
	}

	/**
	 * The subscriptions section shows the generate form and the expiry
	 * form only where they belong.
	 */
	public function test_portal_render_collaborator_forms() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabrender', 'name' => 'Collab Render', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'render@example.org',
				'origin'      => 'collaborator',
			)
		);
		$html = $this->portal_private( 'render_section_subscriptions' );
		$this->assertStringContainsString( 'iworks-license-gate-generate', $html );
		$this->assertStringContainsString( 'generate_license', $html );
		$this->assertStringContainsString( 'set_license_expiry', $html );
		$this->assertStringContainsString( 'type="date"', $html );
		// A plain customer sees neither form.
		$customer_id = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $customer_id, iworks_iworks_license_gate_accounts::ROLE_CUSTOMER );
		wp_set_current_user( $customer_id );
		$html = $this->portal_private( 'render_section_subscriptions' );
		$this->assertStringNotContainsString( 'generate_license', $html );
		$this->assertStringNotContainsString( 'set_license_expiry', $html );
		$licenses->delete_product( $product_id );
	}
}

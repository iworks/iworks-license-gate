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
			'site_url'                   => 'https://example.org/generated-site/',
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
		// The license is bound to the website from the form.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$site_url = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT s.site_url FROM {$wpdb->iworks_license_gate_sites} s INNER JOIN {$wpdb->iworks_license_gate_license_sites} c ON c.site_id = s.id WHERE c.license_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$license['id']
			)
		);
		$this->assertSame( 'https://example.org/generated-site', $site_url );
		$licenses->delete_product( $product_id );
	}

	/**
	 * A generated license can not exist without a website: an empty
	 * or invalid address redirects with the site_invalid flag and
	 * creates no license.
	 */
	public function test_portal_generate_license_requires_site() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabreq', 'name' => 'Collab Req', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$this->capture_redirects();
		global $wpdb;
		// An invalid site address is rejected.
		$_POST = array(
			'iworks_license_gate_action' => 'generate_license',
			'product_id'                 => $product_id,
			'site_url'                   => 'not-a-url',
			'iwlg_section'               => 'licenses',
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_generate_license' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=site_invalid', $this->redirect );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_licenses} WHERE user_id = %d", $user_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_sites} WHERE user_id = %d", $user_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Without a site the license is created in the waiting state.
		$_POST = array(
			'iworks_license_gate_action' => 'generate_license',
			'product_id'                 => $product_id,
			'site_url'                   => '',
			'iwlg_section'               => 'licenses',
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_licenses} WHERE user_id = %d AND status = 'waiting'", $user_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_sites} WHERE user_id = %d", $user_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$licenses->delete_product( $product_id );
	}

	/**
	 * Connecting a website to a waiting license activates the license
	 * (valid, reachable host) and stores the connector row.
	 */
	public function test_portal_connect_site_activates_waiting_license() {
		global $wpdb;
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabconn', 'name' => 'Collab Conn', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$license_id = intval( $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'conn@example.org',
				'origin'      => 'collaborator',
				'status'      => 'waiting',
			)
		)['id'] );
		$this->capture_redirects();
		$_POST = array(
			'iworks_license_gate_action' => 'connect_license_site',
			'license_id'                 => $license_id,
			'site_url'                   => 'https://example.org/',
			'iwlg_section'               => 'licenses',
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_connect_license_site' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=website_connected', $this->redirect );
		// The license is now active and connected to the site.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_licenses} WHERE id = %d AND status = 'active'", $license_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_license_sites} WHERE license_id = %d", $license_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// A second connect is rejected: a website can be added once.
		$this->capture_redirects();
		$_POST = array(
			'iworks_license_gate_action' => 'connect_license_site',
			'license_id'                 => $license_id,
			'site_url'                   => 'https://example.org/other',
			'iwlg_section'               => 'licenses',
			'_wpnonce'                   => wp_create_nonce( 'iworks-license-gate-portal' ),
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_connect_license_site' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=already_connected', $this->redirect );
		// The original connection is unchanged.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_license_sites} WHERE license_id = %d", $license_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$licenses->delete_product( $product_id );
	}

	/**
	 * The delete action removes only the collaborator's own generated
	 * license, with its connector rows and activations; purchased
	 * licenses can not be deleted this way.
	 */
	public function test_portal_delete_generated_license() {
		global $wpdb;
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabdel', 'name' => 'Collab Del', 'type' => 'plugin' ) ) );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$this->capture_redirects();
		$nonce = wp_create_nonce( 'iworks-license-gate-portal' );
		// A purchased license of the same user.
		$purchased = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'x@example.org',
				'key_suffix'  => '',
			)
		);
		// A generated license with a connected site.
		$generated = $licenses->create_license(
			array(
				'product_id'  => $product_id,
				'user_id'     => $user_id,
				'owner_email' => 'x@example.org',
				'origin'      => 'collaborator',
				'key_suffix'  => iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id ),
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->iworks_license_gate_sites,
			array(
				'site_url'   => 'https://example.org/delete-me/',
				'title'      => 'Delete Me',
				'user_id'    => $user_id,
				'token'      => 'tok',
				'status'     => 'active',
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			)
		);
		$site_id = intval( $wpdb->insert_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->iworks_license_gate_license_sites,
			array(
				'license_id' => $generated['id'],
				'site_id'    => $site_id,
				'created_at' => current_time( 'mysql' ),
			)
		);
		// Refuse to delete the purchased one.
		$_POST = array(
			'iworks_license_gate_action' => 'delete_license',
			'license_id'                 => $purchased['id'],
			'iwlg_section'               => 'licenses',
			'_wpnonce'                   => $nonce,
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_delete_license' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=error', $this->redirect );
		// Delete the generated one: license, connector row gone; the
		// site row stays in the user's list.
		$_POST = array(
			'iworks_license_gate_action' => 'delete_license',
			'license_id'                 => $generated['id'],
			'iwlg_section'               => 'licenses',
			'_wpnonce'                   => $nonce,
		);
		$_REQUEST = $_POST;
		try {
			$this->portal_private( 'action_delete_license' );
			$this->fail( 'Expected redirect' );
		} catch ( Exception $e ) {
			$this->assertSame( self::REDIRECT_EXCEPTION, $e->getMessage() );
		}
		$this->assertStringContainsString( 'iwlg-sub=license_deleted', $this->redirect );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->iworks_license_gate_licenses} WHERE id = %d", $generated['id'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_license_sites} WHERE license_id = %d", $generated['id'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->iworks_license_gate_sites} WHERE id = %d", $site_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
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
		// Subscriptions lists purchased licenses only; generated
		// licenses (and generation) live in the Licenses section.
		$this->assertStringNotContainsString( 'generate_license', $html );
		$this->assertStringNotContainsString( 'Collab Render', $html );
		$this->assertStringContainsString( 'You have no subscriptions yet.', $html );
		// The Licenses section shows the generated license and the
		// generate dialog.
		$html = $this->portal_private( 'render_section_licenses' );
		$this->assertStringContainsString( 'generate_license', $html );
		$this->assertStringContainsString( 'iwlg-generate-license-dialog', $html );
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

	/**
	 * The Downloads section for a collaborator lists every product in
	 * both flavors, with download links carrying the collaborator ID
	 * and a nonce bound to it — no licenses needed.
	 */
	public function test_portal_downloads_section_lists_all_products() {
		$licenses   = new iworks_iworks_license_gate_licenses();
		$product_id = intval( $licenses->save_product( array( 'slug' => 'collabdl', 'name' => 'Collab DL', 'type' => 'plugin', 'version' => '2.0.0' ) ) );
		// The package file must exist on disk for the row to render.
		$licenses->save_product_version(
			array(
				'product_id' => $product_id,
				'version'    => '2.0.0',
				'status'     => 'published',
			)
		);
		$storage  = get_temp_dir() . 'iwlg-collab-dl-storage';
		$type_dir = $storage . '/plugin/collabdl/paid';
		if ( ! is_dir( $type_dir ) ) {
			mkdir( $type_dir, 0755, true );
		}
		file_put_contents( $type_dir . '/collabdl.2.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		$user_id    = $this->make_user( 'subscriber' );
		iworks_iworks_license_gate_accounts::assign_role( $user_id, iworks_iworks_license_gate_accounts::ROLE_COLLABORATOR );
		wp_set_current_user( $user_id );
		$collaborator_id = iworks_iworks_license_gate_accounts::get_collaborator_id( $user_id );
		$html            = (string) $this->portal_private( 'render_section_downloads' );
		$this->assertStringContainsString( 'Collab DL', $html );
		$this->assertStringContainsString( 'iwlg-download=' . $product_id, $html );
		$this->assertStringContainsString( 'k=' . $collaborator_id, $html );
		$this->assertStringContainsString( 'f=paid', $html );
		$this->assertStringContainsString( '_wpnonce', $html );
		// A subscriber sees no downloads (no licenses).
		$other_id = $this->make_user( 'subscriber' );
		wp_set_current_user( $other_id );
		$html = (string) $this->portal_private( 'render_section_downloads' );
		$this->assertStringNotContainsString( 'Collab DL', $html );
		$this->assertStringContainsString( 'iworks-license-gate-empty', $html );
		delete_option( 'iworks_lg_storage_path' );
		$licenses->delete_product( $product_id );
	}
}

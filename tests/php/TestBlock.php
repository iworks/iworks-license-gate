<?php
/**
 * Gutenberg block render tests.
 *
 * The block is bound to the post: the product is looked up by the
 * current post ID (products.post_id). It renders a Download button
 * for free products and a Buy button for paid products, and nothing
 * for posts without a product or drafts.
 *
 * @package iworks_license_gate
 */

class TestBlock extends WP_UnitTestCase {

	/**
	 * The block instance.
	 *
	 * @var iworks_iworks_license_gate_block
	 */
	private $block;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->block = new iworks_iworks_license_gate_block();
	}

	/**
	 * Save a product and return its ID.
	 *
	 * @param array $args Product args.
	 * @return int Product ID.
	 */
	private function make_product( array $args = array() ): int {
		$licenses = new iworks_iworks_license_gate_licenses();
		$id       = $licenses->save_product(
			array_merge(
				array(
					'name' => 'Block Product',
					'type' => 'plugin',
				),
				$args
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		return intval( $id );
	}

	/**
	 * Publish a product version.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $version    Version.
	 * @param string $price_type Price type.
	 */
	private function publish( int $product_id, string $version, string $price_type = 'paid' ) {
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product_version(
			array(
				'product_id'   => $product_id,
				'version'      => $version,
				'publish_date' => '2026-01-01',
				'status'       => 'published',
				'price_type'   => $price_type,
			)
		);
	}

	/**
	 * Render the block for a post ID (simulates the block context).
	 *
	 * @param int   $post_id    Post ID.
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	private function render_for( int $post_id, array $attributes = array() ): string {
		$block       = new WP_Block(
			array(
				'blockName' => 'iworks-license-gate/plugin',
				'attrs'     => $attributes,
			),
			array( 'postId' => $post_id )
		);
		$block_class = new iworks_iworks_license_gate_block();
		return $block_class->render( $attributes, '', $block );
	}

	/**
	 * A post without a connected product renders nothing.
	 */
	public function test_post_without_product_renders_nothing() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( '', $this->render_for( $post_id ) );
	}

	/**
	 * No post at all renders nothing.
	 */
	public function test_no_post_renders_nothing() {
		$this->assertSame( '', $this->block->render( array() ) );
		$this->assertSame( '', $this->block->render( null ) );
	}

	/**
	 * Free product: a Download button pointing at the keyless URL.
	 */
	public function test_free_product_renders_download_button() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$id      = $this->make_product( array( 'slug' => 'block-free', 'flavor' => 'free', 'post_id' => $post_id ) );
		$this->publish( $id, '1.0.0' );
		$this->go_to( get_permalink( $post_id ) );
		$out = $this->render_for( $post_id );
		$this->assertStringContainsString( 'Download', $out );
		$this->assertStringNotContainsString( 'Buy', $out );
		$this->assertStringContainsString( 'update=block-free', $out );
		$this->assertStringContainsString( 'Version 1.0.0', $out );
	}

	/**
	 * Paid product: a Buy button pointing at the post permalink.
	 */
	public function test_paid_product_renders_buy_button() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$id      = $this->make_product( array( 'slug' => 'block-paid', 'post_id' => $post_id ) );
		$this->publish( $id, '2.0.0' );
		$this->go_to( get_permalink( $post_id ) );
		$out = $this->render_for( $post_id );
		$this->assertStringContainsString( 'Buy', $out );
		$this->assertStringContainsString( esc_url( get_permalink( $post_id ) ), $out );
		$this->assertStringNotContainsString( 'update=block-paid', $out );
	}

	/**
	 * A draft post must not leak anything.
	 */
	public function test_draft_post_renders_nothing() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$id      = $this->make_product( array( 'slug' => 'block-paid-draft', 'post_id' => $post_id ) );
		$this->publish( $id, '2.0.0' );
		$this->assertSame( '', $this->render_for( $post_id ) );
	}

	/**
	 * Paid with an available free package: the secondary free download
	 * link appears by default; the toggle hides it. The free package
	 * shares the version number with the release and lives in the
	 * "free" flavor directory.
	 */
	public function test_paid_with_free_download_toggle() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$id      = $this->make_product( array( 'slug' => 'block-paid-free', 'post_id' => $post_id, 'has_free' => true ) );
		$this->publish( $id, '2.0.0', 'paid' );
		$this->go_to( get_permalink( $post_id ) );
		// No free package on disk: no link, even with the toggle on.
		$no_package = $this->render_for( $post_id, array( 'show_free_download' => true ) );
		$this->assertStringNotContainsString( 'Download the free version', $no_package );
		// A real free package file (same version, "free" flavor) makes
		// the link appear by default.
		$storage  = get_temp_dir() . 'iwlg-block-free-storage';
		$type_dir = $storage . '/plugin/block-paid-free/free';
		if ( ! is_dir( $type_dir ) ) {
			mkdir( $type_dir, 0755, true );
		}
		file_put_contents( $type_dir . '/block-paid-free.2.0.0.zip', 'zip' );
		update_option( 'iworks_lg_storage_path', $storage );
		// Saving the product flushes the package availability cache:
		// the earlier "no package" negative result must not stick.
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product(
			array(
				'id'      => $id,
				'slug'    => 'block-paid-free',
				'name'    => 'Block Product',
				'type'    => 'plugin',
				'post_id' => $post_id,
				'has_free' => true,
			)
		);
		$on = $this->render_for( $post_id );
		$this->assertStringContainsString( 'Download the free version', $on );
		$this->assertStringContainsString( 'update=block-paid-free', $on );
		// The toggle hides the link again.
		$off = $this->render_for( $post_id, array( 'show_free_download' => false ) );
		$this->assertStringNotContainsString( 'Download the free version', $off );
		delete_option( 'iworks_lg_storage_path' );
	}

	/**
	 * Product with no published version renders nothing.
	 */
	public function test_product_without_published_version_renders_nothing() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->make_product( array( 'slug' => 'block-noversion', 'post_id' => $post_id ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( '', $this->render_for( $post_id ) );
	}

	/**
	 * register_block() registers the block from block.json with the
	 * render callback and the editor script.
	 */
	public function test_register_block() {
		if ( ! function_exists( 'register_block_type_from_metadata' ) ) {
			$this->markTestSkipped( 'register_block_type_from_metadata() is not available' );
		}
		// Another test (or the plugin bootstrap) may have registered
		// the block already: unregister for a clean registration run.
		$registry = WP_Block_Type_Registry::get_instance();
		if ( $registry->is_registered( iworks_iworks_license_gate_block::BLOCK_NAME ) ) {
			$registry->unregister( iworks_iworks_license_gate_block::BLOCK_NAME );
		}
		$this->block->register_block();
		$this->assertTrue( $registry->is_registered( iworks_iworks_license_gate_block::BLOCK_NAME ) );		$block_type = $registry->get_registered( iworks_iworks_license_gate_block::BLOCK_NAME );
		$this->assertSame( 'render', $block_type->render_callback[1] );
		$this->assertInstanceOf( iworks_iworks_license_gate_block::class, $block_type->render_callback[0] );
		// The editor script is registered with the block dependencies.
		$scripts = wp_scripts();
		$this->assertArrayHasKey( 'iworks-license-gate-block-plugin', $scripts->registered );
		$this->assertContains( 'wp-block-editor', $scripts->registered['iworks-license-gate-block-plugin']->deps );
		// The version carries the script file mtime.
		$this->assertNotEmpty( $scripts->registered['iworks-license-gate-block-plugin']->ver );
		$registry->unregister( iworks_iworks_license_gate_block::BLOCK_NAME );
		wp_deregister_script( 'iworks-license-gate-block-plugin' );
	}
}

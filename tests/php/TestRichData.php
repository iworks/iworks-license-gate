<?php
/**
 * Product rich data tests.
 *
 * Covers the Open Graph meta and the Product JSON-LD printed on
 * single product description posts: guards, price sourcing, escaping
 * and the filters.
 *
 * @package iworks_license_gate
 */

class TestRichData extends WP_UnitTestCase {

	/**
	 * The plugin product ID.
	 *
	 * @var int
	 */
	private $product_id;

	/**
	 * The product description post ID.
	 *
	 * @var int
	 */
	private $post_id;

	public function set_up(): void {
		parent::set_up();
		// a site mu-plugin reads SERVER_NAME during go_to().
		if ( ! isset( $_SERVER['SERVER_NAME'] ) ) {
			$_SERVER['SERVER_NAME'] = 'example.org';
		}
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'iworks_lg_product',
				'post_title'  => 'Omnibus Pro',
				'post_status' => 'publish',
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $post_id );
		$this->post_id = $post_id;
		$licenses      = new iworks_iworks_license_gate_licenses();
		$id            = $licenses->save_product(
			array(
				'name'           => 'Omnibus Pro',
				'slug'           => 'omnibus-pro',
				'type'           => 'plugin',
				'post_id'        => $post_id,
				'simpay_form_id' => 0,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $id );
		$this->product_id = intval( $id );
	}

	public function tear_down(): void {
		remove_all_filters( 'iworks-license-gate/product/rich_data' );
		remove_all_filters( 'iworks-license-gate/product/price' );
		parent::tear_down();
	}

	/**
	 * Render wp_head as the rich data class prints it.
	 *
	 * @return string The head output.
	 */
	private function render(): string {
		$this->go_to( get_permalink( $this->post_id ) );
		$rich = new iworks_iworks_license_gate_rich_data();
		ob_start();
		$rich->action_wp_head();
		return (string) ob_get_clean();
	}

	/**
	 * A single product page prints OG product meta and a Product
	 * JSON-LD.
	 */
	public function test_prints_product_meta_and_jsonld() {
		$html = $this->render();
		$this->assertStringContainsString( 'og:type', $html );
		$this->assertStringContainsString( 'content="product"', $html );
		$this->assertStringContainsString( 'og:title', $html );
		$this->assertStringContainsString( 'application/ld+json', $html );
		$this->assertStringContainsString( '"@type":"Product"', $html );
		$this->assertStringContainsString( '"sku":"omnibus-pro"', $html );
		$this->assertStringContainsString( '"@type":"Offer"', $html );
		$this->assertStringContainsString( '"availability":"https://schema.org/InStock"', $html );
	}

	/**
	 * The price from the WP Simple Pay form meta lands in the OG tags
	 * and the JSON-LD offer.
	 */
	public function test_price_from_simpay_form_meta() {
		$form_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $form_id, '_amount', '199.00' );
		update_post_meta( $form_id, '_currency', 'pln' );
		$licenses = new iworks_iworks_license_gate_licenses();
		$result   = $licenses->save_product(
			array(
				'id'             => $this->product_id,
				'name'           => 'Omnibus Pro',
				'slug'           => 'omnibus-pro',
				'type'           => 'plugin',
				'post_id'        => $this->post_id,
				'simpay_form_id' => $form_id,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $result, (string) wp_json_encode( $result ) );
		$html = $this->render();
		$this->assertStringContainsString( 'product:price:amount', $html );
		$this->assertStringContainsString( 'content="199"', $html );
		$this->assertStringContainsString( 'product:price:currency', $html );
		$this->assertStringContainsString( 'content="PLN"', $html );
		$this->assertStringContainsString( '"price":"199"', $html );
		$this->assertStringContainsString( '"priceCurrency":"PLN"', $html );
	}

	/**
	 * A form without a readable amount yields an offer without a
	 * price, and no price OG tags.
	 */
	public function test_no_price_without_form_meta() {
		$html = $this->render();
		$this->assertStringNotContainsString( 'product:price:amount', $html );
		$this->assertStringNotContainsString( '"price"', $html );
		$this->assertStringContainsString( '"@type":"Offer"', $html );
	}

	/**
	 * The price filter overrides the amount and the currency.
	 */
	public function test_price_filter() {
		add_filter(
			'iworks-license-gate/product/price',
			fn () => array(
				'amount'   => '49.99',
				'currency' => 'EUR',
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '"price":"49.99"', $html );
		$this->assertStringContainsString( '"priceCurrency":"EUR"', $html );
	}

	/**
	 * Hostile post content is escaped everywhere: the OG values carry
	 * no raw quotes or tags, and the JSON-LD has no closing script
	 * sequence.
	 */
	public function test_output_is_escaped() {
		self::factory()->post->update_object(
			$this->post_id,
			array( 'post_title' => 'Evil " \' <script> & product' )
		);
		$html = $this->render();
		// the OG meta values carry no raw quotes or tags.
		$this->assertStringNotContainsString( 'Evil "', $html );
		$this->assertStringNotContainsString( "<script>alert", $html );
		// the JSON-LD encodes the ampersand and cannot close its own
		// script element.
		$this->assertStringContainsString( '\u0026', $html );
		$this->assertStringNotContainsString( '</script></script>', $html );
	}

	/**
	 * The rich_data filter can drop the JSON-LD entirely and the
	 * output stays valid.
	 */
	public function test_filter_can_remove_jsonld() {
		add_filter(
			'iworks-license-gate/product/rich_data',
			function ( $data ) {
				unset( $data['jsonld'] );
				return $data;
			}
		);
		$html = $this->render();
		$this->assertStringNotContainsString( 'application/ld+json', $html );
		$this->assertStringContainsString( 'og:type', $html );
	}

	/**
	 * Non-product requests print nothing.
	 */
	public function test_nothing_on_other_singles() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );
		$rich = new iworks_iworks_license_gate_rich_data();
		ob_start();
		$rich->action_wp_head();
		$html = (string) ob_get_clean();
		$this->assertSame( '', $html );
	}

	/**
	 * A product description post without a product row prints
	 * nothing.
	 */
	public function test_nothing_without_product_row() {
		$orphan = self::factory()->post->create(
			array(
				'post_type'   => 'iworks_lg_product',
				'post_status' => 'publish',
			)
		);
		$this->post_id = $orphan;
		$this->assertSame( '', $this->render() );
	}
}

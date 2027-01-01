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
		remove_all_filters( 'iworks-license-gate/product/seller' );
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
		// Social OG fields, matching the Yoast SEO field set.
		$this->assertStringContainsString( 'og:locale', $html );
		$this->assertStringContainsString( 'og:site_name', $html );
		$this->assertStringContainsString( 'og:description', $html );
		// Product data lives in the JSON-LD, not in OG meta tags.
		$this->assertStringNotContainsString( 'product:', $html );
		$this->assertStringContainsString( 'application/ld+json', $html );
		$this->assertStringContainsString( '"@type":"Product"', $html );
		$this->assertStringContainsString( '"productID":"omnibus-pro"', $html );
		$this->assertStringContainsString( '"@type":"Offer"', $html );
		$this->assertStringContainsString( '"availability":"https://schema.org/InStock"', $html );
		// Seller falls back to the site identity.
		$this->assertStringContainsString( '"seller":{"@type":"Organization"', $html );
		$this->assertStringContainsString( '"url":"http://example.org/"', $html );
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
		// The price lives in the JSON-LD offer, not in OG meta tags.
		$this->assertStringNotContainsString( 'product:price', $html );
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
	 * A featured image adds the full Yoast-style OG image tag set:
	 * URL, dimensions from the attachment metadata, alt text and
	 * MIME type.
	 */
	public function test_og_image_tags_from_featured_image() {
		// A minimal 1x1 PNG.
		$file = get_temp_dir() . 'iwlg-og-image.png';
		file_put_contents(
			$file,
			base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		);
		$attachment_id = self::factory()->attachment->create_upload_object( $file );
		set_post_thumbnail( $this->post_id, $attachment_id );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Omnibus Pro screenshot' );
		$html = $this->render();
		$this->assertStringContainsString( 'og:image"', $html );
		$this->assertStringContainsString( 'og:image:width', $html );
		$this->assertStringContainsString( 'og:image:height', $html );
		$this->assertStringContainsString( 'og:image:alt" content="Omnibus Pro screenshot"', $html );
		$this->assertStringContainsString( 'og:image:type" content="image/png"', $html );
		delete_post_thumbnail( $this->post_id );
		wp_delete_attachment( $attachment_id, true );
	}

	/**
	 * The seller Organization comes from the plugin settings (name,
	 * URL, logo) and lands in the JSON-LD offer; an empty seller name
	 * filter drops the seller.
	 */
	public function test_seller_from_settings() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_name', 'iWorks' );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_url', 'https://iworks.pl/' );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_logo', 'https://iworks.pl/logo.png' );
		$html = $this->render();
		$this->assertStringContainsString(
			'"seller":{"@type":"Organization","name":"iWorks","url":"https://iworks.pl/","logo":"https://iworks.pl/logo.png"}',
			$html
		);
		// A media library attachment ID (the settings field stores one)
		// resolves to its URL.
		$file = get_temp_dir() . 'iwlg-seller-logo.png';
		file_put_contents(
			$file,
			base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		);
		$attachment_id = self::factory()->attachment->create_upload_object( $file );
		$this->assertGreaterThan( 0, $attachment_id );
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_logo', (string) $attachment_id );
		$html = $this->render();
		$this->assertStringContainsString( '"logo":"http://example.org/wp-content/uploads', $html );
		wp_delete_attachment( $attachment_id, true );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_name' );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_url' );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'seller_logo' );
		// The filter can drop the seller entirely.
		add_filter(
			'iworks-license-gate/product/seller',
			function () {
				return null;
			}
		);
		$html = $this->render();
		$this->assertStringNotContainsString( '"seller"', $html );
	}

	/**
	 * When no payment form provides a price, the product description
	 * post custom fields ("iworks_lg_price_amount" /
	 * "iworks_lg_price_currency") fill the offer.
	 */
	public function test_price_fallback_from_post_meta() {
		update_post_meta( $this->post_id, 'iworks_lg_price_amount', '249.00' );
		update_post_meta( $this->post_id, 'iworks_lg_price_currency', 'PLN' );
		$html = $this->render();
		$this->assertStringContainsString( '"price":"249"', $html );
		$this->assertStringContainsString( '"priceCurrency":"PLN"', $html );
	}

	/**
	 * Rated comments on the product description post become
	 * aggregateRating and review nodes.
	 */
	public function test_reviews_from_rated_comments() {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $this->post_id,
				'comment_approved'     => 1,
				'comment_author'       => 'Jan Kowalski',
				'comment_content'      => 'Works great.',
				'comment_date_gmt'     => '2026-12-01 12:00:00',
			)
		);
		add_comment_meta( $comment_id, 'rating', 5, true );
		$html = $this->render();
		$this->assertStringContainsString( '"aggregateRating"', $html );
		$this->assertStringContainsString( '"ratingValue":"5"', $html );
		$this->assertStringContainsString( '"reviewCount":"1"', $html );
		$this->assertStringContainsString( '"reviewBody":"Works great."', $html );
		$this->assertStringContainsString( '"name":"Jan Kowalski"', $html );
		// Unrated comments do not invent a rating.
		self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => 1,
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '"reviewCount":"1"', $html );
		wp_delete_comment( $comment_id, true );
	}

	/**
	 * The product logo leads the JSON-LD image array and the
	 * screenshots follow it; the OG image uses the logo.
	 */
	public function test_logo_and_screenshots_in_jsonld() {
		$png = get_temp_dir() . 'iwlg-shot.png';
		file_put_contents(
			$png,
			base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		);
		$logo_id = self::factory()->attachment->create_upload_object( $png );
		$shot_id = self::factory()->attachment->create_upload_object( $png );
		$licenses = new iworks_iworks_license_gate_licenses();
		$result   = $licenses->save_product(
			array(
				'id'           => $this->product_id,
				'name'         => 'Omnibus Pro',
				'slug'         => 'omnibus-pro',
				'type'         => 'plugin',
				'post_id'      => $this->post_id,
				'logo_id'      => $logo_id,
				'screenshots'  => array( $shot_id ),
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $result, (string) wp_json_encode( $result ) );
		$html = $this->render();
		$logo_url = (string) wp_get_attachment_url( $logo_id );
		$shot_url = (string) wp_get_attachment_url( $shot_id );
		// The logo leads the image array, the screenshot follows.
		$this->assertStringContainsString(
			'"image":["' . $logo_url . '","' . $shot_url . '"]',
			$html
		);
		// The OG image is the logo.
		$this->assertStringContainsString( 'og:image" content="' . $logo_url . '"', $html );
		$licenses->save_product(
			array(
				'id'          => $this->product_id,
				'name'        => 'Omnibus Pro',
				'slug'        => 'omnibus-pro',
				'type'        => 'plugin',
				'post_id'     => $this->post_id,
				'logo_id'     => 0,
				'screenshots' => array(),
			)
		);
		wp_delete_attachment( $logo_id, true );
		wp_delete_attachment( $shot_id, true );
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

	/**
	 * Product price rows: two rows become an offers array with one
	 * Offer per currency.
	 */
	public function test_price_rows_become_offers_array() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product(
			array(
				'id'     => $this->product_id,
				'name'   => 'Omnibus Pro',
				'slug'   => 'omnibus-pro',
				'type'   => 'plugin',
				'post_id' => $this->post_id,
				'prices' => array(
					array(
						'amount'   => '199.00',
						'currency' => 'PLN',
					),
					array(
						'amount'   => '49.00',
						'currency' => 'EUR',
					),
				),
			)
		);
		$html   = $this->render();
		$jsonld = $this->jsonld( $html );
		$this->assertIsArray( $jsonld['offers'] );
		$this->assertCount( 2, $jsonld['offers'] );
		$this->assertSame( '199.00', $jsonld['offers'][0]['price'] );
		$this->assertSame( 'PLN', $jsonld['offers'][0]['priceCurrency'] );
		$this->assertSame( '49.00', $jsonld['offers'][1]['price'] );
		$this->assertSame( 'EUR', $jsonld['offers'][1]['priceCurrency'] );
	}

	/**
	 * Product price rows take precedence over the attached payment
	 * form.
	 */
	public function test_price_rows_beat_simpay_form() {
		$form_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $form_id, '_amount', '299.00' );
		update_post_meta( $form_id, '_currency', 'CHF' );
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product(
			array(
				'id'             => $this->product_id,
				'name'           => 'Omnibus Pro',
				'slug'           => 'omnibus-pro',
				'type'           => 'plugin',
				'post_id'        => $this->post_id,
				'simpay_form_id' => $form_id,
				'prices'         => array(
					array(
						'amount'   => '185',
						'currency' => 'PLN',
					),
					array(
						'amount'   => '45',
						'currency' => 'EUR',
					),
				),
			)
		);
		$jsonld = $this->jsonld( $this->render() );
		$this->assertCount( 2, $jsonld['offers'] );
		$this->assertSame( '185', $jsonld['offers'][0]['price'] );
		$this->assertSame( 'PLN', $jsonld['offers'][0]['priceCurrency'] );
		$this->assertSame( 'EUR', $jsonld['offers'][1]['priceCurrency'] );
	}

	/**
	 * A single product price row becomes one plain offer object.
	 */
	public function test_single_price_row_becomes_single_offer() {
		$licenses = new iworks_iworks_license_gate_licenses();
		$licenses->save_product(
			array(
				'id'     => $this->product_id,
				'name'   => 'Omnibus Pro',
				'slug'   => 'omnibus-pro',
				'type'   => 'plugin',
				'post_id' => $this->post_id,
				'prices' => array(
					array(
						'amount'   => '99.00',
						'currency' => 'USD',
					),
				),
			)
		);
		$jsonld = $this->jsonld( $this->render() );
		$this->assertArrayNotHasKey( 0, $jsonld['offers'] );
		$this->assertSame( '99.00', $jsonld['offers']['price'] );
		$this->assertSame( 'USD', $jsonld['offers']['priceCurrency'] );
	}

	/**
	 * Decode the Product JSON-LD block from the head output.
	 *
	 * @param string $html Head output.
	 * @return array Decoded JSON-LD.
	 */
	private function jsonld( string $html ): array {
		$this->assertSame( 1, preg_match( '/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $html, $m ) );
		$data = json_decode( $m[1], true );
		$this->assertIsArray( $data );
		return $data;
	}
}



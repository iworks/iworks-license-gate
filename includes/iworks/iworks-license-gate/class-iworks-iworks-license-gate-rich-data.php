<?php
/**
 * Rich data: Open Graph product meta and Product JSON-LD.
 *
 * Prints Open Graph meta tags and a schema.org Product JSON-LD block
 * on single product description posts, so the pages qualify for
 * Google rich results (product snippets).
 *
 * @package Iworks_License_Gate
 * @author Marcin Pietrzak <marcin@iworks.pl>
 * @copyright 2026-PLUGIN_TILL_YEAR Marcin Pietrzak
 * @license GPL-3.0-or-later
 * @link https://iworks.pl/
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_rich_data' ) ) {
	return;
}

/**
 * Product rich data.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_rich_data extends iworks_iworks_license_gate_base {

	/**
	 * Class constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'wp_head', array( $this, 'action_wp_head' ), 9 );
	}

	/**
	 * Print the Open Graph meta and the Product JSON-LD.
	 *
	 * Runs on single product description posts only.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function action_wp_head() {
		if ( ! is_singular( 'iworks_lg_product' ) ) {
			return;
		}
		$post_id = intval( get_the_ID() );
		if ( 0 >= $post_id ) {
			return;
		}
		$data = $this->get_data( $post_id );
		if ( empty( $data ) ) {
			return;
		}
		/**
		 * Filter the rich data of a single product description page.
		 *
		 * The array has two keys: "og" (Open Graph property names as
		 * keys, values as strings) and "jsonld" (the schema.org
		 * Product object). Remove a key or set its value to null to
		 * drop a property.
		 *
		 * @since 1.0.0
		 *
		 * @param array $data    Rich data: "og" and "jsonld".
		 * @param int   $post_id The product description post ID.
		 * @param array $product The product row or null.
		 */
		$data = apply_filters( 'iworks-license-gate/product/rich_data', $data, $post_id, $data['product'] ?? null );
		if ( empty( $data ) ) {
			return;
		}
		echo "\n<!-- iWorks License Gate: product rich data -->\n";
		foreach ( (array) ( $data['og'] ?? array() ) as $property => $value ) {
			if ( null === $value || '' === $value ) {
				continue;
			}
			printf(
				'<meta property="%s" content="%s" />' . "\n",
				esc_attr( $property ),
				esc_attr( $value )
			);
		}
		if ( ! empty( $data['jsonld'] ) ) {
			printf(
				'<script type="application/ld+json">%s</script>' . "\n",
				wp_json_encode(
					$data['jsonld'],
					JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
				)
			);
		}
		echo "<!-- /iWorks License Gate: product rich data -->\n";
	}

	/**
	 * Build the rich data of one product description post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id The product description post ID.
	 * @return array The "og" and "jsonld" arrays; empty when there is
	 *               no product attached.
	 */
	private function get_data( int $post_id ): array {
		$product = $this->get_product( $post_id );
		if ( null === $product ) {
			return array();
		}
		$url   = get_permalink( $post_id );
		$title = get_the_title( $post_id );
		$image = get_the_post_thumbnail_url( $post_id, 'large' );
		$og    = array(
			'og:type'            => 'product',
			'og:title'           => $title,
			'og:url'             => $url,
			'og:description'     => $this->get_description( $post_id ),
			'product:retailer_item_id' => $product['slug'] ?? '',
		);
		if ( ! empty( $image ) ) {
			$og['og:image'] = $image;
		}
		$offer = $this->get_offer( $url, $product );
		if ( isset( $offer['price'], $offer['priceCurrency'] ) ) {
			$og['product:price:amount']   = $offer['price'];
			$og['product:price:currency'] = $offer['priceCurrency'];
		}
		$jsonld = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'name'     => $title,
			'url'      => $url,
			'brand'    => array(
				'@type' => 'Brand',
				'name'  => get_bloginfo( 'name' ),
			),
			'offers'   => $offer,
		);
		if ( ! empty( $image ) ) {
			$jsonld['image'] = $image;
		}
		$description = $og['og:description'];
		if ( '' !== $description ) {
			$jsonld['description'] = $description;
		}
		if ( ! empty( $product['slug'] ) ) {
			$jsonld['sku'] = $product['slug'];
		}
		return array(
			'og'      => $og,
			'jsonld'  => $jsonld,
			'product' => $product,
		);
	}

	/**
	 * Load the product attached to a description post.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id The product description post ID.
	 * @return array|null The product row or null.
	 */
	private function get_product( int $post_id ): ?array {
		$filename = __DIR__ . '/class-iworks-iworks-license-gate-licenses.php';
		if ( ! is_file( $filename ) ) {
			return null;
		}
		include_once $filename;
		if ( ! class_exists( 'iworks_iworks_license_gate_licenses' ) ) {
			return null;
		}
		$licenses = new iworks_iworks_license_gate_licenses();
		return $licenses->get_product_by_description_post( $post_id );
	}

	/**
	 * Build the schema.org Offer.
	 *
	 * The price comes from the attached WP Simple Pay payment form
	 * when its amount and currency are readable; a form without a
	 * static amount (e.g. a custom-amount form) yields an offer
	 * without a price.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url     The product page URL.
	 * @param array  $product The product row.
	 * @return array The Offer object.
	 */
	private function get_offer( string $url, array $product ): array {
		$offer = array(
			'@type'        => 'Offer',
			'url'          => $url,
			'availability' => 'https://schema.org/InStock',
			'itemCondition' => 'https://schema.org/NewCondition',
		);
		$price = $this->get_price( intval( $product['simpay_form_id'] ?? 0 ) );
		if ( null !== $price ) {
			$offer['price']         = $price['amount'];
			$offer['priceCurrency'] = $price['currency'];
		}
		return $offer;
	}

	/**
	 * Read the price of a WP Simple Pay payment form.
	 *
	 * Uses the Simple Pay form object when the plugin provides it,
	 * and falls back to the form post meta. Returns null when no
	 * amount or currency is readable.
	 *
	 * @since 1.0.0
	 *
	 * @param int $form_id The payment form post ID.
	 * @return array|null The "amount" and "currency" strings or null.
	 */
	private function get_price( int $form_id ): ?array {
		if ( 0 >= $form_id ) {
			return null;
		}
		$amount   = null;
		$currency = null;
		if ( 0 < $form_id ) {
			if ( function_exists( 'simpay_get_form' ) ) {
				$form = simpay_get_form( $form_id );
				if ( is_object( $form ) ) {
					if ( method_exists( $form, 'get_amount' ) ) {
						$amount = $form->get_amount();
					}
					if ( method_exists( $form, 'get_currency' ) ) {
						$currency = $form->get_currency();
					}
				}
			}
			if ( null === $amount && 'publish' === get_post_status( $form_id ) ) {
				$amount = get_post_meta( $form_id, '_amount', true );
			}
			if ( null === $currency && 'publish' === get_post_status( $form_id ) ) {
				$currency = get_post_meta( $form_id, '_currency', true );
			}
		}
		$amount   = is_numeric( $amount ) ? (string) ( floatval( $amount ) ) : '';
		$currency = is_string( $currency ) ? strtoupper( substr( $currency, 0, 3 ) ) : '';
		if ( '' === $amount || '' === $currency ) {
			$price = null;
		} else {
			$price = compact( 'amount', 'currency' );
		}
		/**
		 * Filter the price of a product offer.
		 *
		 * The default source is the attached WP Simple Pay form;
		 * sites with another pricing source can set the amount and
		 * the ISO 4217 currency code here. Return null to omit the
		 * price from the offer.
		 *
		 * @since 1.0.0
		 *
		 * @param array|null $price   The "amount" and "currency" strings or null.
		 * @param int        $form_id The payment form post ID.
		 */
		$price = apply_filters( 'iworks-license-gate/product/price', $price, $form_id );
		if ( ! is_array( $price ) || ! isset( $price['amount'], $price['currency'] ) ) {
			return null;
		}
		return $price;
	}

	/**
	 * The plain-text description of a description post.
	 *
	 * Uses the excerpt when set, otherwise trims the content.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id The product description post ID.
	 * @return string
	 */
	private function get_description( int $post_id ): string {
		$excerpt = get_the_excerpt( $post_id );
		if ( '' !== $excerpt ) {
			return wp_strip_all_tags( $excerpt );
		}
		return wp_trim_words( wp_strip_all_tags( get_post_field( 'post_content', $post_id ) ), 55 );
	}
}

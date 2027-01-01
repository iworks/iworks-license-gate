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
		$url      = get_permalink( $post_id );
		$title    = get_the_title( $post_id );
		$images   = $this->get_image_urls( $post_id, $product );
		$image    = $images[0] ?? '';
		$image_id = intval( $product['logo_id'] ?? 0 );
		if ( 0 >= $image_id ) {
			$image_id = intval( get_post_thumbnail_id( $post_id ) );
		}
		$og = array(
			'og:locale'      => get_locale(),
			'og:type'        => 'product',
			'og:title'       => $title,
			'og:url'         => $url,
			'og:site_name'   => get_bloginfo( 'name' ),
			'og:description' => $this->get_description( $post_id ),
		);
		if ( ! empty( $image ) ) {
			$og = array_merge( $og, $this->get_og_image( $post_id, $image, $image_id ) );
		}
		$offers = $this->get_offers( $url, $product );
		$jsonld = array(
			'@context' => 'https://schema.org',
			'@type'    => 'Product',
			'name'     => $title,
			'url'      => $url,
			'brand'    => array(
				'@type' => 'Brand',
				'name'  => get_bloginfo( 'name' ),
			),
			'offers'   => 1 === count( $offers ) ? $offers[0] : $offers,
		);
		/**
		 * The product identifier lands in the JSON-LD (schema.org
		 * "productID"), not in an Open Graph meta tag.
		 */
		if ( ! empty( $product['slug'] ) ) {
			$jsonld['productID'] = (string) $product['slug'];
		}
		if ( ! empty( $images ) ) {
			$jsonld['image'] = 1 === count( $images ) ? $images[0] : $images;
		}
		$description = $og['og:description'];
		if ( '' !== $description ) {
			$jsonld['description'] = $description;
		}
		$reviews = $this->get_reviews( $post_id );
		if ( isset( $reviews['aggregateRating'] ) ) {
			$jsonld['aggregateRating'] = $reviews['aggregateRating'];
		}
		if ( ! empty( $reviews['review'] ) ) {
			$jsonld['review'] = $reviews['review'];
		}
		return array(
			'og'      => $og,
			'jsonld'  => $jsonld,
			'product' => $product,
		);
	}

	/**
	 * Collect the reviews of a product description post.
	 *
	 * The source is approved comments carrying a "rating" comment
	 * meta (an integer 1-5, the WordPress product-review
	 * convention). Only rated comments become reviews; without any
	 * of them nothing is emitted, so no rating is ever invented.
	 *
	 * @since 1.1.1
	 *
	 * @param int $post_id The product description post ID.
	 * @return array Optional "aggregateRating" and "review" JSON-LD nodes.
	 */
	private function get_reviews( int $post_id ): array {
		$comments = get_comments(
			array(
				'post_id'      => $post_id,
				'status'       => 'approve',
				'meta_key'     => 'rating',
				'meta_type'    => 'UNSIGNED',
				'meta_value'   => array( 1, 5 ),
				'meta_compare' => 'BETWEEN',
				'number'       => 50,
			)
		);
		/**
		 * Filter the comments that become product reviews.
		 *
		 * @since 1.1.1
		 *
		 * @param array $comments Approved comments with a "rating" meta.
		 * @param int   $post_id  The product description post ID.
		 */
		$comments = apply_filters( 'iworks-license-gate/product/review_comments', $comments, $post_id );
		if ( ! is_array( $comments ) || array() === $comments ) {
			return array();
		}
		$reviews = array();
		$sum     = 0;
		$count   = 0;
		$min     = 5;
		$max     = 1;
		foreach ( $comments as $comment ) {
			$rating = intval( get_comment_meta( $comment->comment_ID, 'rating', true ) );
			if ( $rating < 1 || $rating > 5 ) {
				continue;
			}
			++$count;
			$sum      += $rating;
			$min       = min( $min, $rating );
			$max       = max( $max, $rating );
			$reviews[] = array(
				'@type'         => 'Review',
				'reviewRating'  => array(
					'@type'       => 'Rating',
					'ratingValue' => (string) $rating,
					'bestRating'  => '5',
					'worstRating' => '1',
				),
				'author'        => array(
					'@type' => 'Person',
					'name'  => html_entity_decode( $comment->comment_author, ENT_QUOTES ),
				),
				'reviewBody'    => wp_strip_all_tags( $comment->comment_content ),
				'datePublished' => gmdate( 'Y-m-d\TH:i:sP', strtotime( $comment->comment_date_gmt ) ),
			);
		}
		if ( 0 === $count ) {
			return array();
		}
		return array(
			'aggregateRating' => array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (string) round( $sum / $count, 1 ),
				'reviewCount' => (string) $count,
				'bestRating'  => '5',
				'worstRating' => '1',
			),
			'review'          => $reviews,
		);
	}

	/**
	 * Build the Open Graph image tags of a product description post.
	 *
	 * Mirrors the field set of Yoast SEO's Open Graph image
	 * presenter: the image URL plus its dimensions (attachment
	 * metadata), alt text (`_wp_attachment_image_alt`) and MIME type.
	 * Missing metadata simply drops the tag.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $post_id       The product description post ID.
	 * @param string $image         The image URL.
	 * @param int    $attachment_id The image attachment ID (0 if none).
	 * @return array Open Graph image property names as keys.
	 */
	private function get_og_image( int $post_id, string $image, int $attachment_id ): array {
		$og = array(
			'og:image' => $image,
		);
		if ( 0 < $attachment_id ) {
			$src = wp_get_attachment_image_src( $attachment_id, 'large' );
			if ( is_array( $src ) && intval( $src[1] ) > 0 ) {
				$og['og:image:width']  = (string) intval( $src[1] );
				$og['og:image:height'] = (string) intval( $src[2] );
			}
			$alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
			if ( is_string( $alt ) && '' !== $alt ) {
				$og['og:image:alt'] = $alt;
			}
			$mime = get_post_mime_type( $attachment_id );
			if ( is_string( $mime ) && '' !== $mime ) {
				$og['og:image:type'] = $mime;
			}
		}
		/**
		 * Filter the Open Graph image properties of a product page.
		 *
		 * @since 1.1.0
		 *
		 * @param array $og_image      The image properties ("og:image*" keys).
		 * @param int   $post_id       The product description post ID.
		 * @param int   $attachment_id The featured image attachment ID (0 if none).
		 */
		return apply_filters( 'iworks-license-gate/product/og_image', $og, $post_id, $attachment_id );
	}

	/**
	 * Collect the image URLs of a product: the product logo first
	 * (when set), then the screenshots. Falls back to the featured
	 * image of the product description post.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $post_id The product description post ID.
	 * @param array $product The product row.
	 * @return string[] Image URLs.
	 */
	private function get_image_urls( int $post_id, array $product ): array {
		$licenses = new iworks_iworks_license_gate_licenses();
		$urls     = array();
		$logo_id  = intval( $product['logo_id'] ?? 0 );
		if ( 0 < $logo_id ) {
			$logo_url = wp_get_attachment_url( $logo_id );
			if ( is_string( $logo_url ) && '' !== $logo_url ) {
				$urls[] = $logo_url;
			}
		}
		foreach ( $licenses->get_product_screenshots( $product ) as $screenshot_id ) {
			$url = wp_get_attachment_url( $screenshot_id );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		if ( array() === $urls ) {
			$featured = get_the_post_thumbnail_url( $post_id, 'large' );
			if ( is_string( $featured ) && '' !== $featured ) {
				$urls[] = $featured;
			}
		}
		/**
		 * Filter the image URLs of a product page.
		 *
		 * @since 1.1.1
		 *
		 * @param string[] $urls    Image URLs (logo first, then screenshots).
		 * @param int      $post_id The product description post ID.
		 * @param array    $product The product row.
		 */
		return apply_filters( 'iworks-license-gate/product/images', $urls, $post_id, $product );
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
		$offer  = array(
			'@type'         => 'Offer',
			'url'           => $url,
			'availability'  => 'https://schema.org/InStock',
			'itemCondition' => 'https://schema.org/NewCondition',
		);
		$seller = $this->get_seller();
		if ( null !== $seller ) {
			$offer['seller'] = $seller;
		}
		$price = $this->resolve_price( $product );
		if ( null !== $price ) {
			$offer['price']         = $price['amount'];
			$offer['priceCurrency'] = $price['currency'];
		}
		return $offer;
	}

	/**
	 * The offers of a product: one Offer per configured price row
	 * (multi-currency), or a single offer when the price comes from
	 * the payment form or the description post.
	 *
	 * @since 1.1.1
	 *
	 * @param string $url     The product page URL.
	 * @param array  $product Product row.
	 * @return array[] Offer arrays.
	 */
	private function get_offers( string $url, array $product ): array {
		$rows = $this->get_product_price_rows( $product );
		if ( count( $rows ) < 2 ) {
			return array( $this->get_offer( $url, $product ) );
		}
		$offers = array();
		foreach ( $rows as $row ) {
			$offer  = array(
				'@type'         => 'Offer',
				'url'           => $url,
				'availability'  => 'https://schema.org/InStock',
				'itemCondition' => 'https://schema.org/NewCondition',
			);
			$seller = $this->get_seller();
			if ( null !== $seller ) {
				$offer['seller'] = $seller;
			}
			$offer['price']         = $row['amount'];
			$offer['priceCurrency'] = $row['currency'];
			$offers[]               = $offer;
		}
		return $offers;
	}

	/**
	 * Resolve the price of a product: the product price rows first,
	 * then the payment form, then the description post custom
	 * fields.
	 *
	 * @since 1.1.1
	 *
	 * @param array $product Product row.
	 * @return array|null The "amount" and "currency" strings or null.
	 */
	private function resolve_price( array $product ): ?array {
		$rows = $this->get_product_price_rows( $product );
		if ( ! empty( $rows ) ) {
			return $rows[0];
		}
		$form_id = intval( $product['simpay_form_id'] ?? 0 );
		if ( 0 < $form_id ) {
			$price = $this->get_price( $form_id, intval( $product['post_id'] ?? 0 ) );
			if ( null !== $price ) {
				return $price;
			}
		}
		$post_id = intval( $product['post_id'] ?? 0 );
		if ( 0 < $post_id ) {
			return $this->get_price( 0, $post_id );
		}
		return null;
	}

	/**
	 * The product price rows (explicit admin-entered prices on the
	 * product form; they take precedence over the payment form).
	 *
	 * @since 1.1.1
	 *
	 * @param array $product Product row.
	 * @return array[] Rows of {amount, currency}.
	 */
	private function get_product_price_rows( array $product ): array {
		if ( ! class_exists( 'iworks_iworks_license_gate_licenses' ) ) {
			$filename = __DIR__ . '/class-iworks-iworks-license-gate-licenses.php';
			if ( file_exists( $filename ) ) {
				include_once $filename;
			}
		}
		if ( ! class_exists( 'iworks_iworks_license_gate_licenses' ) ) {
			return array();
		}
		$licenses = new iworks_iworks_license_gate_licenses();
		return $licenses->get_product_prices( $product );
	}

	/**
	 * The seller Organization of an offer.
	 *
	 * Reads the seller name, URL and logo from the plugin settings
	 * (Settings → Seller) and falls back to the site name and home
	 * URL when they are not configured.
	 *
	 * @since 1.1.1
	 *
	 * @return array|null The schema.org Organization or null when even
	 *                    the fallbacks are empty.
	 */
	private function get_seller(): ?array {
		$name = trim( (string) $this->get_option_value( 'seller_name' ) );
		$url  = trim( (string) $this->get_option_value( 'seller_url' ) );
		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}
		if ( '' === $url ) {
			$url = home_url( '/' );
		}
		/**
		 * Filter the seller Organization of a product offer.
		 *
		 * @since 1.1.1
		 *
		 * @param array|null $seller The schema.org Organization or null to omit.
		 */
		$seller = apply_filters(
			'iworks-license-gate/product/seller',
			array(
				'@type' => 'Organization',
				'name'  => $name,
				'url'   => $url,
			)
		);
		if ( ! is_array( $seller ) || empty( $seller['name'] ) ) {
			return null;
		}
		$logo = trim( (string) $this->get_option_value( 'seller_logo' ) );
		if ( '' !== $logo ) {
			$seller['logo'] = $this->get_logo_url( $logo );
		}
		return $seller;
	}

	/**
	 * Resolve the seller logo setting into a URL.
	 *
	 * The setting stores a media library attachment ID (the
	 * settings field uses the media uploader), but a plain URL is
	 * accepted as well.
	 *
	 * @since 1.1.1
	 *
	 * @param string $logo The raw seller_logo option value.
	 * @return string The logo URL or an empty string.
	 */
	private function get_logo_url( string $logo ): string {
		if ( preg_match( '/^\d+$/', $logo ) ) {
			$url = wp_get_attachment_url( intval( $logo ) );
			return is_string( $url ) ? $url : '';
		}
		return esc_url_raw( $logo );
	}

	/**
	 * Read the price of a WP Simple Pay payment form.
	 *
	 * Uses the Simple Pay form object when the plugin provides it,
	 * and falls back to the form post meta. Returns null when no
	 * amount or currency is readable.
	 *
	 * @since 1.1.1 Added the $post_id fallback to the product
	 * description post custom fields.
	 *
	 * @param int $form_id The payment form post ID.
	 * @param int $post_id The product description post ID.
	 * @return array|null The "amount" and "currency" strings or null.
	 */
	private function get_price( int $form_id, int $post_id = 0 ): ?array {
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
		if ( null === $amount || null === $currency ) {
			/**
			 * Per-product fallback: custom fields on the product
			 * description post ("iworks_lg_price_amount" and
			 * "iworks_lg_price_currency"), for sites whose prices do
			 * not come from a WP Simple Pay form.
			 */
			if ( null === $amount ) {
				$meta_amount = get_post_meta( $post_id, 'iworks_lg_price_amount', true );
				if ( is_numeric( $meta_amount ) ) {
					$amount = $meta_amount;
				}
			}
			if ( null === $currency ) {
				$meta_currency = get_post_meta( $post_id, 'iworks_lg_price_currency', true );
				if ( is_string( $meta_currency ) && '' !== $meta_currency ) {
					$currency = $meta_currency;
				}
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

<?php
/**
 * Gutenberg block for iWorks License Gate.
 *
 * Renders a product card with an action button: "Download" for free
 * products (keyless URL) and "Buy" for paid products (the connected
 * post permalink).
 *
 * @package iWorks License Gate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Gutenberg block for products.
 *
 * The block is used inside a product description post: the product is
 * looked up by the current post ID (products.post_id), never picked
 * by hand.
 *
 * @since 1.0.0
 */
class iworks_iworks_license_gate_block extends iworks_iworks_license_gate_base {

	/**
	 * Block namespace and name.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const BLOCK_NAME = 'iworks-license-gate/plugin';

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
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Register the Gutenberg block.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type_from_metadata' ) ) {
			return;
		}
		$filename = $this->includes_directory . '/blocks/plugin/block.json';
		if ( ! is_file( $filename ) ) {
			return;
		}
		$script  = $this->includes_directory . '/blocks/plugin/index.js';
		$version = (string) IWORKS_IWORKS_LICENSE_GATE_VERSION;
		if ( is_file( $script ) ) {
			$version .= '.' . (string) filemtime( $script );
		}
		wp_register_script(
			'iworks-license-gate-block-plugin',
			$this->url . '/includes/iworks/iworks-license-gate/blocks/plugin/index.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n', 'wp-data', 'wp-editor' ),
			$version,
			true
		);
		register_block_type_from_metadata(
			$filename,
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Render the product card.
	 *
	 * @since 1.0.0
	 *
	 * @param array         $attributes Block attributes.
	 * @param string        $content    Block content.
	 * @param WP_Block|null $block   Block instance (carries the post context).
	 * @return string
	 */
	public function render( $attributes, $content = '', $block = null ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		/**
		 * The product is bound to the post: block context first (the
		 * block editor preview), then the current post of the loop.
		 */
		$post_id = 0;
		if ( $block instanceof WP_Block && isset( $block->context['postId'] ) ) {
			$post_id = absint( $block->context['postId'] );
		}
		if ( ! $post_id ) {
			$post_id = absint( get_the_ID() );
		}
		if ( ! $post_id ) {
			return '';
		}
		$product = $this->get_licenses()->get_product_by_description_post( $post_id );
		if ( ! $product || empty( $product['id'] ) ) {
			return '';
		}
		$flavor = in_array( $product['flavor'] ?? '', iworks_iworks_license_gate_licenses::FLAVORS, true ) ? $product['flavor'] : 'paid';
		/**
		 * Drafted posts must not leak through the block.
		 */
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return '';
		}
		$version = $this->get_licenses()->get_latest_published_version( intval( $product['id'] ) );
		if ( ! $version ) {
			return '';
		}
		$slug         = (string) $product['slug'];
		$download_url = add_query_arg( 'update', rawurlencode( $slug ), home_url( '/' ) );
		$classes      = array( 'iwlg-plugin-card' );
		if ( isset( $attributes['align'] ) && is_string( $attributes['align'] ) && '' !== $attributes['align'] ) {
			$classes[] = 'align' . sanitize_key( $attributes['align'] );
		}
		$out               = '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">';
		$show_title        = ! isset( $attributes['show_title'] ) || $attributes['show_title'];
		$show_version      = ! isset( $attributes['show_version'] ) || $attributes['show_version'];
		$show_requirements = ! isset( $attributes['show_requirements'] ) || $attributes['show_requirements'];
		if ( $show_title ) {
			$out .= '<h3 class="iwlg-plugin-name">' . esc_html( (string) $product['name'] ) . '</h3>';
		}
		if ( $show_version && ! empty( $version['version'] ) ) {
			$out .= '<p class="iwlg-plugin-version">' . esc_html( sprintf( /* translators: %s: version number */ __( 'Version %s', 'iworks-license-gate' ), (string) $version['version'] ) ) . '</p>';
		}
		if ( ! empty( $attributes['show_description'] ) && ! empty( $product['description'] ) ) {
			$out .= '<div class="iwlg-plugin-description">' . wp_kses_post( wpautop( (string) $product['description'] ) ) . '</div>';
		}
		$requires = array();
		if ( $show_requirements ) {
			if ( ! empty( $product['requires'] ) ) {
				/* translators: %s: WordPress version */
				$requires[] = esc_html( sprintf( __( 'Requires WordPress %s', 'iworks-license-gate' ), (string) $product['requires'] ) );
			}
			if ( ! empty( $product['requires_php'] ) ) {
				/* translators: %s: PHP version */
				$requires[] = esc_html( sprintf( __( 'Requires PHP %s', 'iworks-license-gate' ), (string) $product['requires_php'] ) );
			}
		}
		if ( $requires ) {
			$out .= '<ul class="iwlg-plugin-requires">';
			foreach ( $requires as $requirement ) {
				$out .= '<li>' . $requirement . '</li>';
			}
			$out .= '</ul>';
		}
		if ( 'free' === $flavor ) {
			$out .= $this->button(
				$download_url,
				__( 'Download', 'iworks-license-gate' ),
				__( 'Download the free plugin', 'iworks-license-gate' )
			);
		} else {
			$buy_url = get_permalink( $post_id );
			if ( $buy_url ) {
				$out .= $this->button(
					$buy_url,
					__( 'Buy', 'iworks-license-gate' ),
					__( 'Buy the plugin', 'iworks-license-gate' )
				);
			}
			/**
			 * The free download appears automatically when the product
			 * has a published free version with its package on disk;
			 * the toggle only hides it.
			 */
			$show_free = ( ! isset( $attributes['show_free_download'] ) || $attributes['show_free_download'] )
				&& $this->get_licenses()->has_free_package( $product );
			if ( $show_free ) {
				$out .= $this->button(
					$download_url,
					__( 'Download the free version', 'iworks-license-gate' ),
					__( 'Download the free version of the plugin', 'iworks-license-gate' ),
					'iwlg-plugin-free-link'
				);
			}
		}
		$out .= '</div>';
		return $out;
	}

	/**
	 * Render an action button.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url        Link URL.
	 * @param string $label      Button text.
	 * @param string $aria_label Accessibility label.
	 * @param string $extra_class Extra class.
	 * @return string
	 */
	private function button( $url, $label, $aria_label, $extra_class = 'iwlg-plugin-button' ) {
		return '<p class="' . esc_attr( $extra_class ) . '"><a class="wp-block-button__link" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $aria_label ) . '">' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * Get the licenses service.
	 *
	 * @since 1.0.0
	 * @return iworks_iworks_license_gate_licenses
	 */
	private function get_licenses() {
		if ( ! $this->licenses instanceof iworks_iworks_license_gate_licenses ) {
			$filename = $this->includes_directory . '/class-iworks-iworks-license-gate-licenses.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
			}
			$this->licenses = new iworks_iworks_license_gate_licenses();
		}
		return $this->licenses;
	}
}

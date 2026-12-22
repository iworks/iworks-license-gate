<?php
/**
 * Download log list table.
 *
 * Read-only table of served packages: date, product, version, flavor,
 * client environment and the raw request data.
 *
 * @package Iworks_License_Gate
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Download log list table.
 *
 * @since 1.0.0
 */
class iworks_license_gate_downloads_list_table extends WP_List_Table {

	/**
	 * Licenses service.
	 *
	 * @var iworks_iworks_license_gate_licenses|null
	 */
	private $licenses;

	/**
	 * Products cache for name lookups.
	 *
	 * @var array
	 */
	private $product_names = array();

	/**
	 * Constructor.
	 *
	 * @param iworks_iworks_license_gate_licenses|null $licenses Licenses service.
	 */
	public function __construct( $licenses = null ) {
		parent::__construct(
			array(
				'singular' => 'download',
				'plural'   => 'downloads',
				'ajax'     => false,
			)
		);
		$this->licenses = $licenses;
	}

	/**
	 * Load rows and pagination.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$per_page    = 20;
		$page        = $this->get_pagenum();
		$product_id  = isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->items = $this->get_licenses()->get_download_logs(
			array(
				'product_id' => $product_id,
				'per_page'   => $per_page,
				'offset'     => ( $page - 1 ) * $per_page,
			)
		);
		$total       = $this->get_licenses()->count_download_logs( $product_id );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'created_at' );
	}

	/**
	 * Get the licenses service.
	 *
	 * @return iworks_iworks_license_gate_licenses|null
	 */
	private function get_licenses() {
		if ( ! $this->licenses instanceof iworks_iworks_license_gate_licenses ) {
			$filename = __DIR__ . '/class-iworks-iworks-license-gate-licenses.php';
			if ( is_file( $filename ) ) {
				include_once $filename;
				$this->licenses = new iworks_iworks_license_gate_licenses();
			}
		}
		return $this->licenses;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return array(
			'created_at'   => __( 'Date', 'iworks-license-gate' ),
			'product'      => __( 'Product', 'iworks-license-gate' ),
			'version'      => __( 'Version', 'iworks-license-gate' ),
			'flavor'       => __( 'Flavor', 'iworks-license-gate' ),
			'env'          => __( 'Environment', 'iworks-license-gate' ),
			'ip'           => __( 'IP', 'iworks-license-gate' ),
			'request_data' => __( 'Request data', 'iworks-license-gate' ),
		);
	}

	/**
	 * Product name lookup.
	 *
	 * @param int $product_id Product ID.
	 * @return string
	 */
	private function product_name( int $product_id ): string {
		if ( isset( $this->product_names[ $product_id ] ) ) {
			return $this->product_names[ $product_id ];
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return '';
		}
		$products = $licenses->get_products();
		foreach ( $products as $product ) {
			$this->product_names[ intval( $product['id'] ) ] = (string) $product['name'];
		}
		return $this->product_names[ $product_id ] ?? '';
	}

	/**
	 * Default column renderer.
	 *
	 * @param array  $item Row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Date column (GMT stored).
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_created_at( array $item ): string {
		$ts = strtotime( (string) ( $item['created_at'] ?? '' ) . ' UTC' );
		if ( ! $ts ) {
			return '';
		}
		return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) );
	}

	/**
	 * Product column with flavor pill.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_product( array $item ): string {
		return esc_html( $this->product_name( intval( $item['product_id'] ) ) );
	}

	/**
	 * Flavor column as pill.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_flavor( array $item ): string {
		$flavor = in_array( $item['flavor'] ?? '', iworks_iworks_license_gate_licenses::FLAVORS, true ) ? $item['flavor'] : '';
		if ( '' === $flavor ) {
			return '';
		}
		return '<span class="iwlg-flavor iwlg-flavor-' . esc_attr( $flavor ) . '">' . esc_html( $flavor ) . '</span>';
	}

	/**
	 * Environment column: WP / PHP / locale.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_env( array $item ): string {
		$parts = array();
		if ( ! empty( $item['wp_version'] ) ) {
			$parts[] = 'WP ' . $item['wp_version'];
		}
		if ( ! empty( $item['php_version'] ) ) {
			$parts[] = 'PHP ' . $item['php_version'];
		}
		if ( ! empty( $item['locale'] ) ) {
			$parts[] = $item['locale'];
		}
		if ( empty( $parts ) ) {
			return '&mdash;';
		}
		return esc_html( implode( ' · ', $parts ) );
	}

	/**
	 * Request data column: collapsed JSON in a details element.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_request_data( array $item ): string {
		$raw = (string) ( $item['request_data'] ?? '' );
		if ( '' === $raw || 'null' === $raw || '[]' === $raw ) {
			return '&mdash;';
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return '&mdash;';
		}
		$lines = array();
		foreach ( $decoded as $key => $value ) {
			$lines[] = esc_html( (string) $key ) . ': ' . esc_html( (string) $value );
		}
		$summary = esc_html( implode( ', ', array_slice( $lines, 0, 2 ) ) );
		$out     = '<details class="iwlg-download-request">';
		$out    .= '<summary>' . $summary . '</summary>';
		$out    .= '<pre>' . implode( "\n", $lines ) . '</pre>';
		$out    .= '</details>';
		return $out;
	}

	/**
	 * No items message.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No downloads logged yet.', 'iworks-license-gate' );
	}

	/**
	 * Extra controls: product filter.
	 *
	 * @param string $which Position (top or bottom).
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$licenses = $this->get_licenses();
		if ( ! $licenses ) {
			return;
		}
		$selected = isset( $_GET['product_id'] ) ? absint( wp_unslash( $_GET['product_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="alignleft actions">
			<label for="filter-by-product" class="screen-reader-text"><?php esc_html_e( 'Filter by product', 'iworks-license-gate' ); ?></label>
			<select name="product_id" id="filter-by-product">
				<option value="0"><?php esc_html_e( 'All products', 'iworks-license-gate' ); ?></option>
				<?php foreach ( $licenses->get_products() as $product ) : ?>
					<option value="<?php echo esc_attr( $product['id'] ); ?>" <?php selected( $selected, intval( $product['id'] ) ); ?>><?php echo esc_html( $product['name'] ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'iworks-license-gate' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}
}

<?php
/**
 * iWorks License Gate - Licenses List Table
 *
 * Admin list table for licenses.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-2.0
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_license_gate_licenses_list_table' ) ) {
	return;
}

/**
 * Licenses list table.
 *
 * @since 1.0.0
 */
class iworks_license_gate_licenses_list_table extends WP_List_Table {

	/**
	 * Licenses service.
	 *
	 * @var iworks_iworks_license_gate_licenses
	 */
	private $licenses;

	/**
	 * Constructor.
	 *
	 * @param iworks_iworks_license_gate_licenses $licenses Licenses service.
	 */
	public function __construct( $licenses ) {
		parent::__construct(
			array(
				'singular' => 'license',
				'plural'   => 'licenses',
				'ajax'     => false,
			)
		);
		$this->licenses = $licenses;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return array(
			'license_key' => __( 'Key', 'iworks-license-gate' ),
			'product'     => __( 'Product', 'iworks-license-gate' ),
			'site_url'    => __( 'Site', 'iworks-license-gate' ),
			'owner_email' => __( 'Owner', 'iworks-license-gate' ),
			'status'      => __( 'Status', 'iworks-license-gate' ),
			'expiry_date' => __( 'Expiry', 'iworks-license-gate' ),
			'activations' => __( 'Activations', 'iworks-license-gate' ),
		);
	}

	/**
	 * Status views.
	 *
	 * @return array
	 */
	protected function get_views(): array {
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$views   = array(
			'' => sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( admin_url( 'admin.php?page=iworks-license-gate' ) ),
				'' === $current ? ' class="current"' : '',
				esc_html__( 'All', 'iworks-license-gate' )
			),
		);
		foreach ( iworks_iworks_license_gate_licenses::STATUSES as $status ) {
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s</a>',
				esc_url( add_query_arg( 'status', $status, admin_url( 'admin.php?page=iworks-license-gate' ) ) ),
				$current === $status ? ' class="current"' : '',
				esc_html( $status )
			);
		}
		return $views;
	}

	/**
	 * Prepare items.
	 *
	 * @return void
	 */
	public function prepare_items() {
		global $wpdb;
		$per_page = 20;
		$page     = $this->get_pagenum();
		$table    = $this->licenses->get_db()->get_table( 'licenses' );
		$where    = 'WHERE 1=1';
		$args     = array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filtering.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( in_array( $status, iworks_iworks_license_gate_licenses::STATUSES, true ) ) {
			$where .= ' AND status = %s';
			$args[] = $status;
		}
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		if ( '' !== $search ) {
			$products    = $this->licenses->get_db()->get_table( 'products' );
			$activations = $this->licenses->get_db()->get_table( 'activations' );
			$where      .= ' AND ( license_key LIKE %s OR owner_email LIKE %s OR site_url LIKE %s'
				. ' OR product_id IN ( SELECT id FROM ' . $products . ' WHERE name LIKE %s OR slug LIKE %s )'
				. ' OR id IN ( SELECT license_id FROM ' . $activations . ' WHERE site_url LIKE %s OR title LIKE %s ) )';
			$like        = '%' . $wpdb->esc_like( $search ) . '%';
			$args        = array_merge( $args, array_fill( 0, 7, $like ) );
		}
		// phpcs:enable
		// Only prepare() when there are placeholders; prepare() on a
		// query without any triggers a doing_it_wrong notice.
		if ( empty( $args ) ) {
			$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$total = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} {$where}", $args ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
		}
		$args[] = $per_page;
		$args[] = ( $page - 1 ) * $per_page;
		if ( count( $args ) > 2 ) {
			$this->items = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$args
				),
				ARRAY_A
			);
		} else {
			$offset      = ( $page - 1 ) * $per_page;
			$this->items = (array) $wpdb->get_results( "SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT {$per_page} OFFSET {$offset}", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$this->set_pagination_args(
			array(
				'total_items' => intval( $total ),
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( intval( $total ) / $per_page ),
			)
		);
	}

	/**
	 * Default column rendering.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ) {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}

	/**
	 * Status column as a colored pill.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_status( array $item ): string {
		$status = in_array( $item['status'] ?? '', iworks_iworks_license_gate_licenses::STATUSES, true ) ? $item['status'] : '';
		if ( '' === $status ) {
			return esc_html( (string) ( $item['status'] ?? '' ) );
		}
		return sprintf(
			'<span class="iwlg-status iwlg-status-%1$s">%2$s</span>',
			esc_attr( $status ),
			esc_html( $status )
		);
	}

	/**
	 * Key column with actions.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_license_key( array $item ): string {
		$url  = admin_url( 'admin.php?page=iworks-license-gate&view=' . rawurlencode( $item['license_key'] ) );
		$out  = '<code><a href="' . esc_url( $url ) . '">' . esc_html( $item['license_key'] ) . '</a></code>';
		$out .= ' <button type="button" class="button-link iwlg-copy-key" data-key="' . esc_attr( $item['license_key'] ) . '" aria-label="' . esc_attr__( 'Copy license key', 'iworks-license-gate' ) . '"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>';
		$out .= '<div class="row-actions">';
		$out .= '<span class="edit"><a href="' . esc_url( admin_url( 'admin.php?page=iworks-license-gate&edit=' . $item['id'] ) ) . '">' . esc_html__( 'Edit', 'iworks-license-gate' ) . '</a></span>';
		$out .= '</div>';
		return $out;
	}

	/**
	 * Activations column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_activations( array $item ): string {
		return esc_html( (string) $this->licenses->count_activations( intval( $item['id'] ) ) );
	}

	/**
	 * Product column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_product( array $item ): string {
		$product = $this->licenses->get_product( intval( $item['product_id'] ) );
		return $product ? esc_html( $product['name'] ) : '—';
	}

	/**
	 * Site column: the site this license is bound to.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_site_url( array $item ): string {
		$site_url = (string) ( $item['site_url'] ?? '' );
		if ( '' === $site_url ) {
			return '—';
		}
		return '<a href="' . esc_url( $site_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( preg_replace( '#^https?://(www\.)?#i', '', $site_url ) ) . '</a>';
	}
}

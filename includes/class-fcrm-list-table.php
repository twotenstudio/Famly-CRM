<?php
/**
 * The enquiries table on the main admin screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class FCRM_List_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'enquiry',
				'plural'   => 'enquiries',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		$columns = array(
			'cb'          => '<input type="checkbox">',
			'child'       => __( 'Child', 'famly-crm' ),
			'parent'      => __( 'Parent / carer', 'famly-crm' ),
			'site'        => __( 'Nursery', 'famly-crm' ),
			'start_date'  => __( 'Start date', 'famly-crm' ),
			'status'      => __( 'Stage', 'famly-crm' ),
			'tour_at'     => __( 'Tour', 'famly-crm' ),
			'details'     => __( 'Details', 'famly-crm' ),
			'created_at'  => __( 'Received', 'famly-crm' ),
			'exported_at' => __( 'Exported', 'famly-crm' ),
		);
		if ( ! FCRM_Settings::get( 'full_details' ) ) {
			unset( $columns['details'] );
		}
		return $columns;
	}

	protected function get_sortable_columns() {
		return array(
			'child'       => array( 'child_last_name', false ),
			'start_date'  => array( 'start_date', false ),
			'status'      => array( 'status', false ),
			'site'        => array( 'site', false ),
			'tour_at'     => array( 'tour_at', false ),
			'created_at'  => array( 'created_at', true ),
			'exported_at' => array( 'exported_at', true ),
		);
	}

	protected function get_bulk_actions() {
		$actions = array( 'export' => __( 'Download Famly CSV', 'famly-crm' ) );
		foreach ( FCRM_DB::statuses() as $key => $label ) {
			/* translators: %s: pipeline stage */
			$actions[ 'status_' . $key ] = sprintf( __( 'Move to: %s', 'famly-crm' ), $label );
		}
		$actions['delete'] = __( 'Delete permanently', 'famly-crm' );
		return $actions;
	}

	protected function get_views() {
		// phpcs:disable WordPress.Security.NonceVerification
		$site    = isset( $_GET['site'] ) ? sanitize_key( $_GET['site'] ) : '';
		$counts  = FCRM_DB::counts( $site );
		$current = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		// phpcs:enable
		$base    = admin_url( 'admin.php?page=fcrm-enquiries' . ( $site ? '&site=' . $site : '' ) );

		$views = array(
			'all' => sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $base ), '' === $current ? ' class="current"' : '', esc_html__( 'All', 'famly-crm' ), array_sum( $counts ) ),
		);
		foreach ( FCRM_DB::statuses() as $key => $label ) {
			if ( empty( $counts[ $key ] ) ) {
				continue;
			}
			$views[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( add_query_arg( 'status', $key, $base ) ), $current === $key ? ' class="current"' : '', esc_html( $label ), $counts[ $key ] );
		}
		return $views;
	}

	public function prepare_items() {
		// phpcs:disable WordPress.Security.NonceVerification
		$per_page = 20;
		$result   = FCRM_DB::query(
			array(
				'status'   => isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '',
				'site'     => isset( $_GET['site'] ) ? sanitize_key( $_GET['site'] ) : '',
				'search'   => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'created_at',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( $_GET['order'] ) : 'DESC',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		// phpcs:enable

		$this->items = $result['rows'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'child' );
	}

	public function no_items() {
		esc_html_e( 'No enquiries found. Add the [fcrm_enquiry_form] shortcode to a page to start collecting them.', 'famly-crm' );
	}

	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="enquiry[]" value="%d">', $item->id );
	}

	protected function column_child( $item ) {
		$edit = admin_url( 'admin.php?page=fcrm-enquiries&action=edit&id=' . $item->id );
		$name = trim( $item->child_first_name . ' ' . $item->child_last_name );

		$actions = array(
			'edit'   => sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'View / edit', 'famly-crm' ) ),
			'export' => sprintf( '<a href="%s">%s</a>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_export&id=' . $item->id ), 'fcrm_export' ) ), esc_html__( 'Famly CSV', 'famly-crm' ) ),
			'delete' => sprintf(
				'<a href="%s" class="fcrm-confirm" data-confirm="%s">%s</a>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_delete&id=' . $item->id ), 'fcrm_delete' ) ),
				esc_attr__( 'Delete this enquiry permanently?', 'famly-crm' ),
				esc_html__( 'Delete', 'famly-crm' )
			),
		);

		return sprintf( '<strong><a class="row-title" href="%s">%s</a></strong>%s', esc_url( $edit ), esc_html( $name ? $name : __( '(no name)', 'famly-crm' ) ), $this->row_actions( $actions ) );
	}

	protected function column_parent( $item ) {
		$out = esc_html( $item->parent_name );
		if ( $item->parent_email ) {
			$out .= sprintf( '<br><a href="mailto:%1$s">%1$s</a>', esc_attr( $item->parent_email ) );
		}
		if ( $item->parent_phone ) {
			$out .= '<br>' . esc_html( $item->parent_phone );
		}
		return $out;
	}

	protected function column_status( $item ) {
		$statuses = FCRM_DB::statuses();
		$label    = isset( $statuses[ $item->status ] ) ? $statuses[ $item->status ] : $item->status;
		return sprintf( '<span class="fcrm-stage fcrm-stage--%s">%s</span>', esc_attr( $item->status ), esc_html( $label ) );
	}

	protected function column_site( $item ) {
		return '' !== $item->site ? esc_html( FCRM_Settings::site_name( $item->site ) ) : '—';
	}

	protected function column_details( $item ) {
		return $item->registered_at ? esc_html__( 'Full details', 'famly-crm' ) : '<span class="fcrm-muted">' . esc_html__( 'Enquiry only', 'famly-crm' ) . '</span>';
	}

	protected function column_default( $item, $column_name ) {
		$value = isset( $item->$column_name ) ? $item->$column_name : '';
		if ( ! $value ) {
			return '—';
		}
		if ( 'start_date' === $column_name ) {
			return esc_html( wp_date( get_option( 'date_format' ), strtotime( $value . ' 12:00:00' ) ) );
		}
		// created_at and exported_at are stored in UTC.
		return esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $value . ' UTC' ) ) );
	}
}

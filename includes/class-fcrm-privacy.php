<?php
/**
 * Hooks enquiries into WordPress's own Export / Erase Personal Data tools,
 * matched on parent 1's email address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['famly-crm'] = array(
			'exporter_friendly_name' => __( 'Nursery enquiries', 'famly-crm' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['famly-crm'] = array(
			'eraser_friendly_name' => __( 'Nursery enquiries', 'famly-crm' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	public static function export( $email ) {
		$items = array();
		foreach ( FCRM_DB::get_many( FCRM_DB::ids_by_email( $email ) ) as $enquiry ) {
			$data = array();
			foreach ( FCRM_Fields::stored() as $key => $def ) {
				if ( '' !== $enquiry->data[ $key ] ) {
					$data[] = array(
						'name'  => FCRM_Fields::name( $def ),
						'value' => $enquiry->data[ $key ],
					);
				}
			}
			$items[] = array(
				'group_id'    => 'famly-crm',
				'group_label' => __( 'Nursery enquiries', 'famly-crm' ),
				'item_id'     => 'fcrm-enquiry-' . $enquiry->id,
				'data'        => $data,
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	public static function erase( $email ) {
		$ids = FCRM_DB::ids_by_email( $email );
		FCRM_DB::delete( $ids );

		return array(
			'items_removed'  => count( $ids ),
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}

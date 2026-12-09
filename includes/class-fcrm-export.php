<?php
/**
 * Famly CSV export.
 *
 * Produces a file in the same shape as Famly's child import template:
 * UTF-8 with a byte-order mark, the template's exact header row, one child
 * per row, dates as dd/mm/yyyy.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Export {

	const BOM = "\xEF\xBB\xBF";

	public static function headers() {
		return array_column( FCRM_Fields::template(), 'header' );
	}

	/**
	 * One CSV row for an enquiry's data, in template column order.
	 */
	public static function row( $data ) {
		$row = array();
		foreach ( FCRM_Fields::template() as $key => $def ) {
			$value = isset( $data[ $key ] ) ? (string) $data[ $key ] : '';

			if ( 'date' === $def['type'] && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
				$value = $m[3] . '/' . $m[2] . '/' . $m[1];
			}

			// Famly reads one line per child; keep multi-line answers on one line.
			$row[] = trim( preg_replace( '/\s*[\r\n]+\s*/', '; ', $value ) );
		}
		return $row;
	}

	/**
	 * Labels of the Famly-required fields this enquiry is still missing.
	 */
	public static function missing_required( $data ) {
		$missing = array();
		foreach ( FCRM_Fields::all() as $key => $def ) {
			if ( ! empty( $def['famly_required'] ) && ( ! isset( $data[ $key ] ) || '' === $data[ $key ] ) ) {
				$missing[] = rtrim( str_replace( '(*)', '', $def['header'] ) );
			}
		}
		return $missing;
	}

	/**
	 * Build the whole CSV file as a string.
	 *
	 * @param array[] $data_rows Enquiry data arrays.
	 */
	public static function build( $data_rows ) {
		$lines = array( self::line( self::headers(), false ) );
		foreach ( $data_rows as $data ) {
			$lines[] = self::line( self::row( $data ), true );
		}
		return self::BOM . implode( "\n", $lines ) . "\n";
	}

	private static function line( $cells, $guard ) {
		$out = array();
		foreach ( $cells as $cell ) {
			if ( $guard ) {
				$cell = self::guard_formula( $cell );
			}
			if ( preg_match( '/[",\r\n]|^\s|\s$/', $cell ) ) {
				$cell = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$out[] = $cell;
		}
		return implode( ',', $out );
	}

	/**
	 * Stop a parent-supplied value being run as a formula when staff open the
	 * file in Excel or Sheets before uploading it. Phone numbers such as
	 * +44 20 7946 0000 are left alone.
	 */
	private static function guard_formula( $cell ) {
		if ( '' === $cell ) {
			return $cell;
		}
		$first = $cell[0];
		if ( in_array( $first, array( '=', '@', "\t" ), true ) ) {
			return "'" . $cell;
		}
		if ( ( '+' === $first || '-' === $first ) && ! preg_match( '/^\+?[0-9 ()\-.]+$/', $cell ) ) {
			return "'" . $cell;
		}
		return $cell;
	}

	/**
	 * Send the CSV to the browser as a download and stop.
	 *
	 * @param object[] $enquiries Hydrated enquiry rows.
	 */
	public static function download( $enquiries ) {
		$csv = self::build( wp_list_pluck( $enquiries, 'data' ) );

		if ( 1 === count( $enquiries ) ) {
			$name = sanitize_title( $enquiries[0]->data['child_first_name'] . ' ' . $enquiries[0]->data['child_last_name'] );
		} else {
			$name = count( $enquiries ) . '-children';
		}
		$filename = 'famly-import-' . ( $name ? $name . '-' : '' ) . wp_date( 'Y-m-d-Hi' ) . '.csv';

		FCRM_DB::mark_exported( wp_list_pluck( $enquiries, 'id' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $csv ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, not HTML.
		exit;
	}
}

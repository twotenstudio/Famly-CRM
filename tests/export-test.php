<?php
/**
 * Checks the Famly CSV export against Famly's own import template.
 * Runs without WordPress:  php tests/export-test.php
 */

define( 'ABSPATH', __DIR__ );
function __( $text ) { return $text; }
function apply_filters( $hook, $value ) { return $value; }

require dirname( __DIR__ ) . '/includes/class-fcrm-fields.php';
require dirname( __DIR__ ) . '/includes/class-fcrm-export.php';

$fail = 0;
function check( $label, $ok ) {
	global $fail;
	echo ( $ok ? 'ok    ' : 'FAIL  ' ) . $label . "\n";
	$fail += $ok ? 0 : 1;
}

$template = file( __DIR__ . '/famly-import-template.csv', FILE_IGNORE_NEW_LINES );
$keys     = array_keys( FCRM_Fields::template() );
$types    = array_column( FCRM_Fields::template(), 'type' );

// Turn Famly's sample row into stored data (dates are stored as Y-m-d).
$sample = array();
foreach ( str_getcsv( $template[1] ) as $i => $value ) {
	if ( 'date' === $types[ $i ] && preg_match( '#^(\d+)/(\d+)/(\d+)$#', $value, $m ) ) {
		$value = sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
	}
	$sample[ $keys[ $i ] ] = $value;
}

$lines = explode( "\n", rtrim( FCRM_Export::build( array( $sample ) ), "\n" ) );
check( 'header row is byte-identical to the template, BOM included', $lines[0] === $template[0] );
check( 'one row per child', 2 === count( $lines ) );

// The template writes dates both padded and unpadded; we always pad.
$expected = preg_replace( array( '#\b25/9/2014\b#', '#\b1/6/2016\b#' ), array( '25/09/2014', '01/06/2016' ), $template[1] );
check( 'sample row round-trips', $lines[1] === $expected );

$tricky = array(
	'child_first_name'  => '=cmd()',
	'child_last_name'   => 'O"Brien, Jr',
	'allergies'         => "Nuts\r\nEggs",
	'parent1_phone'     => '+44 7123 456 789',
	'parent1_work_phone' => '-1+1',
	'booking_note'      => 'never exported',
);
$row = str_getcsv( explode( "\n", FCRM_Export::build( array( $tricky ) ) )[1] );
check( 'formula is neutralised', "'=cmd()" === $row[0] );
check( 'quotes and commas survive', 'O"Brien, Jr' === $row[1] );
check( 'multi-line answer stays on one line', 'Nuts; Eggs' === $row[ array_search( 'allergies', $keys, true ) ] );
check( 'phone number keeps its plus sign', '+44 7123 456 789' === $row[ array_search( 'parent1_phone', $keys, true ) ] );
check( 'non-phone value starting with minus is neutralised', "'-1+1" === $row[ array_search( 'parent1_work_phone', $keys, true ) ] );
check( 'always 64 columns', 64 === count( $row ) );
check( 'missing required fields are reported (room is set in Famly, not here)', array( 'Birthday', 'Start Date' ) === FCRM_Export::missing_required( $tricky ) );
check( 'room and bank details are not collected', ! array_intersect( array( 'room', 'billpayer_account_number', 'billpayer_sort_code', 'billpayer_iban', 'billpayer_mandate_id' ), array_keys( FCRM_Fields::all() ) ) );
check( 'nine Famly-only columns', 9 === count( FCRM_Fields::template() ) - count( FCRM_Fields::all() ) );

exit( $fail ? 1 : 0 );

<?php
/**
 * Plugin settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Settings {

	const OPTION = 'fcrm_settings';

	public static function defaults() {
		return array(
			'rooms'            => '',
			'notify_email'     => get_option( 'admin_email' ),
			'collect_bank'     => 1,
			'consent_text'     => __( 'I agree to the nursery storing the details on this form so it can deal with my enquiry.', 'famly-crm' ),
			'success_message'  => __( 'Thank you. We have your enquiry and will be in touch soon.', 'famly-crm' ),
			'delete_on_remove' => 0,
			'registration_page' => 0,
			'funded_options'   => "Yes - 15 hours\nYes - 30 hours\nNo\nNot sure",
			'auto_update'      => 1,
			'github_token'     => '',
		);
	}

	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * A multi-line setting as a clean list.
	 *
	 * @return string[]
	 */
	public static function lines( $key ) {
		$lines = array_map( 'trim', preg_split( '/[\r\n]+/', (string) self::get( $key ) ) );
		return array_values( array_unique( array_filter( $lines, 'strlen' ) ) );
	}

	/**
	 * Room names exactly as they are spelled in Famly.
	 *
	 * @return string[]
	 */
	public static function rooms() {
		return self::lines( 'rooms' );
	}

	public static function sanitize( $input ) {
		$input = (array) $input;
		$email = isset( $input['notify_email'] ) ? sanitize_email( $input['notify_email'] ) : '';

		// The token is never printed back into the form, so an empty field
		// means "keep the one already saved".
		$token = isset( $input['github_token'] ) ? trim( sanitize_text_field( $input['github_token'] ) ) : '';
		if ( '' === $token && empty( $input['github_token_clear'] ) ) {
			$token = (string) self::get( 'github_token' );
		}
		delete_site_transient( 'fcrm_remote_version' );

		return array(
			'rooms'            => isset( $input['rooms'] ) ? sanitize_textarea_field( $input['rooms'] ) : '',
			'notify_email'     => $email,
			'collect_bank'     => empty( $input['collect_bank'] ) ? 0 : 1,
			'consent_text'     => isset( $input['consent_text'] ) ? sanitize_textarea_field( $input['consent_text'] ) : '',
			'success_message'  => isset( $input['success_message'] ) ? sanitize_textarea_field( $input['success_message'] ) : '',
			'delete_on_remove' => empty( $input['delete_on_remove'] ) ? 0 : 1,
			'registration_page' => isset( $input['registration_page'] ) ? absint( $input['registration_page'] ) : 0,
			'funded_options'   => isset( $input['funded_options'] ) ? sanitize_textarea_field( $input['funded_options'] ) : '',
			'auto_update'      => empty( $input['auto_update'] ) ? 0 : 1,
			'github_token'     => $token,
		);
	}
}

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
			'notify_email'     => get_option( 'admin_email' ),
			'consent_text'     => __( 'I agree to the nursery storing the details on this form so it can deal with my enquiry.', 'famly-crm' ),
			'success_message'  => __( 'Thank you. We have your enquiry and will be in touch soon.', 'famly-crm' ),
			'delete_on_remove' => 0,
			'registration_page' => 0,
			'funded_options'   => "Yes - 15 hours\nYes - 30 hours\nNo\nNot sure",
			'auto_update'      => 1,
			'github_token'     => '',
			'sites'            => '',
			'tour_page'        => 0,
			'tour_after_enquiry' => 1,
			'tour_offer'       => '',
			'spam_off'         => 0,
			'full_details'     => 0,
			'tour_length'      => 30,
			'tour_weekdays'    => array( 1, 2, 3, 4, 5 ),
			'tour_from'        => '09:00',
			'tour_to'          => '17:00',
			'tour_notice'      => 24,
			'tour_window'      => 28,
			'tour_location'    => '',
			'google_calendars' => '',
			'google_subject'   => '',
			'google_client_id' => '',
			'google_client_secret' => '',
			'tour_calendar'    => '',
			'email_logo'       => '',
			'email_colour'     => '#ffc55f',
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
	 * The nurseries this site takes enquiries for.
	 *
	 * Set as one per line: "slug | Name | Address". The slug is what goes in
	 * the shortcode, e.g. [fcrm_enquiry_form site="deptford"].
	 *
	 * @return array[] slug => array( name, address ).
	 */
	public static function sites() {
		$sites = array();
		foreach ( self::lines( 'sites' ) as $line ) {
			$parts = array_map( 'trim', explode( '|', $line ) );
			$slug  = sanitize_key( $parts[0] );
			if ( '' === $slug ) {
				continue;
			}
			$sites[ $slug ] = array(
				'name'    => isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : ucwords( str_replace( array( '-', '_' ), ' ', $slug ) ),
				'address' => isset( $parts[2] ) ? $parts[2] : '',
			);
		}
		return $sites;
	}

	/**
	 * Display name for a nursery slug; the slug itself when it is not in settings.
	 */
	public static function site_name( $slug ) {
		$sites = self::sites();
		if ( isset( $sites[ $slug ] ) ) {
			return $sites[ $slug ]['name'];
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', (string) $slug ) );
	}

	/**
	 * How parents are offered a tour:
	 *  - inline: tour times are part of the enquiry form itself.
	 *  - after:  the parent is taken to the tour page once the enquiry is sent.
	 *  - link:   only when staff send a booking link.
	 */
	public static function tour_offer() {
		$offer = (string) self::get( 'tour_offer' );
		if ( in_array( $offer, array( 'inline', 'after', 'link' ), true ) ) {
			return $offer;
		}
		// Sites set up before this choice existed had a single on/off switch.
		return self::get( 'tour_after_enquiry' ) ? 'after' : 'link';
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

		// The Google key is kept in its own encrypted option, never in this array.
		if ( ! empty( $input['google_key_clear'] ) ) {
			FCRM_Google::delete_key();
		} elseif ( isset( $input['google_key'] ) && '' !== trim( $input['google_key'] ) ) {
			// Not run through a text sanitiser: the private key's line breaks must survive.
			$saved = FCRM_Google::save_key( $input['google_key'] );
			if ( is_wp_error( $saved ) ) {
				add_settings_error( self::OPTION, 'fcrm_google_key', $saved->get_error_message() );
			}
		}
		FCRM_Google::forget_token();

		// The client secret is stored encrypted and never printed back, so an
		// empty field means "keep the one already saved".
		$secret = isset( $input['google_client_secret'] ) ? trim( sanitize_text_field( $input['google_client_secret'] ) ) : '';
		$secret = '' !== $secret ? FCRM_Crypto::encrypt( $secret ) : (string) self::get( 'google_client_secret' );

		$time = function ( $key, $default ) use ( $input ) {
			return isset( $input[ $key ] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $input[ $key ] ) ? $input[ $key ] : $default;
		};
		$length = isset( $input['tour_length'] ) ? (int) $input['tour_length'] : 30;

		return array(
			'notify_email'     => $email,
			'consent_text'     => isset( $input['consent_text'] ) ? sanitize_textarea_field( $input['consent_text'] ) : '',
			'success_message'  => isset( $input['success_message'] ) ? sanitize_textarea_field( $input['success_message'] ) : '',
			'delete_on_remove' => empty( $input['delete_on_remove'] ) ? 0 : 1,
			'registration_page' => isset( $input['registration_page'] ) ? absint( $input['registration_page'] ) : 0,
			'funded_options'   => isset( $input['funded_options'] ) ? sanitize_textarea_field( $input['funded_options'] ) : '',
			'auto_update'      => empty( $input['auto_update'] ) ? 0 : 1,
			'github_token'     => $token,
			'sites'            => isset( $input['sites'] ) ? sanitize_textarea_field( $input['sites'] ) : '',
			'tour_page'        => isset( $input['tour_page'] ) ? absint( $input['tour_page'] ) : 0,
			'tour_after_enquiry' => isset( $input['tour_offer'] ) && 'after' === $input['tour_offer'] ? 1 : 0,
			'tour_offer'       => isset( $input['tour_offer'] ) && in_array( $input['tour_offer'], array( 'inline', 'after', 'link' ), true ) ? $input['tour_offer'] : 'after',
			'spam_off'         => empty( $input['spam_off'] ) ? 0 : 1,
			'full_details'     => empty( $input['full_details'] ) ? 0 : 1,
			'tour_length'      => in_array( $length, array( 15, 30, 60 ), true ) ? $length : 30,
			'tour_weekdays'    => isset( $input['tour_weekdays'] ) ? array_values( array_intersect( array( 1, 2, 3, 4, 5, 6, 7 ), array_map( 'intval', (array) $input['tour_weekdays'] ) ) ) : array(),
			'tour_from'        => $time( 'tour_from', '09:00' ),
			'tour_to'          => $time( 'tour_to', '17:00' ),
			'tour_notice'      => isset( $input['tour_notice'] ) ? min( 720, absint( $input['tour_notice'] ) ) : 24,
			'tour_window'      => isset( $input['tour_window'] ) ? min( 90, max( 1, absint( $input['tour_window'] ) ) ) : 28,
			'tour_location'    => isset( $input['tour_location'] ) ? sanitize_text_field( $input['tour_location'] ) : '',
			'google_calendars' => isset( $input['google_calendars'] ) ? sanitize_textarea_field( $input['google_calendars'] ) : '',
			'google_subject'   => isset( $input['google_subject'] ) ? sanitize_email( $input['google_subject'] ) : '',
			'google_client_id' => isset( $input['google_client_id'] ) ? trim( sanitize_text_field( $input['google_client_id'] ) ) : '',
			'google_client_secret' => $secret,
			'tour_calendar'    => isset( $input['tour_calendar'] ) ? sanitize_text_field( $input['tour_calendar'] ) : '',
			'email_logo'       => isset( $input['email_logo'] ) ? esc_url_raw( trim( $input['email_logo'] ) ) : '',
			'email_colour'     => isset( $input['email_colour'] ) && preg_match( '/^#[0-9a-f]{6}$/i', $input['email_colour'] ) ? strtolower( $input['email_colour'] ) : '#ffc55f',
		);
	}
}

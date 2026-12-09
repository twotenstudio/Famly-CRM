<?php
/**
 * Google Calendar connection, using a Google service account.
 *
 * Two ways to give the service account access to a calendar:
 *  1. Share the calendar with the service account's email address
 *     ("Make changes to events").
 *  2. For Google Workspace: a Workspace admin authorises the service account
 *     (domain-wide delegation) for the scopes in SCOPE, and the "Act as"
 *     setting names the user whose calendar is used.
 *
 * Only two things are ever asked of Google: when the calendars are busy, and
 * to add or remove the tour events this plugin created.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Google {

	const KEY_OPTION = 'fcrm_google_key';
	const SCOPE      = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy';
	const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	const API        = 'https://www.googleapis.com/calendar/v3/';

	/**
	 * The service account key.
	 *
	 * @return array|null Decoded key file with client_email and private_key.
	 */
	public static function key() {
		if ( defined( 'FCRM_GOOGLE_KEY_FILE' ) && is_readable( FCRM_GOOGLE_KEY_FILE ) ) {
			$json = file_get_contents( FCRM_GOOGLE_KEY_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} else {
			$json = FCRM_Crypto::decrypt( get_option( self::KEY_OPTION, '' ) );
		}
		$key = $json ? json_decode( $json, true ) : null;
		return is_array( $key ) && ! empty( $key['client_email'] ) && ! empty( $key['private_key'] ) ? $key : null;
	}

	/**
	 * Store a pasted key file, encrypted.
	 *
	 * @return true|WP_Error
	 */
	public static function save_key( $json ) {
		$key = json_decode( trim( $json ), true );
		if ( ! is_array( $key ) || empty( $key['client_email'] ) || empty( $key['private_key'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'That is not a Google service account key file. Paste the whole contents of the .json file Google gave you.', 'famly-crm' ) );
		}
		if ( ! openssl_pkey_get_private( $key['private_key'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'The private key in that file could not be read.', 'famly-crm' ) );
		}
		// Keep only what is needed to sign in.
		$keep = array_intersect_key( $key, array_flip( array( 'client_email', 'private_key', 'client_id', 'project_id' ) ) );
		update_option( self::KEY_OPTION, FCRM_Crypto::encrypt( wp_json_encode( $keep ) ), false );
		self::forget_token();
		return true;
	}

	public static function delete_key() {
		delete_option( self::KEY_OPTION );
		self::forget_token();
	}

	public static function forget_token() {
		delete_transient( 'fcrm_google_token' );
		delete_transient( 'fcrm_tour_busy' );
	}

	/**
	 * Calendar IDs to check. A slot is only offered when every one is free;
	 * tours are added to the first.
	 *
	 * @return string[]
	 */
	public static function calendars() {
		return FCRM_Settings::lines( 'google_calendars' );
	}

	public static function configured() {
		return self::key() && self::calendars();
	}

	private static function b64( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * A short-lived access token, cached until shortly before it expires.
	 *
	 * @return string|WP_Error
	 */
	private static function token() {
		$key = self::key();
		if ( ! $key ) {
			return new WP_Error( 'fcrm_google', __( 'No Google service account key has been saved.', 'famly-crm' ) );
		}

		$subject = trim( (string) FCRM_Settings::get( 'google_subject' ) );
		$cache   = get_transient( 'fcrm_google_token' );
		$id      = md5( $key['client_email'] . '|' . $subject );
		if ( is_array( $cache ) && $cache['id'] === $id ) {
			$token = FCRM_Crypto::decrypt( $cache['token'] );
			if ( $token ) {
				return $token;
			}
		}

		$now    = time();
		$claims = array(
			'iss'   => $key['client_email'],
			'scope' => self::SCOPE,
			'aud'   => self::TOKEN_URL,
			'iat'   => $now,
			'exp'   => $now + 3600,
		);
		if ( '' !== $subject ) {
			$claims['sub'] = $subject;
		}

		$unsigned = self::b64( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . self::b64( wp_json_encode( $claims ) );
		if ( ! openssl_sign( $unsigned, $signature, $key['private_key'], OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'fcrm_google', __( 'Could not sign the request to Google. Check the service account key.', 'famly-crm' ) );
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $unsigned . '.' . self::b64( $signature ),
				),
			)
		);
		$body = self::decode( $response );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not return an access token.', 'famly-crm' ) );
		}

		$ttl = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		set_transient(
			'fcrm_google_token',
			array(
				'id'    => $id,
				'token' => FCRM_Crypto::encrypt( $body['access_token'] ),
			),
			max( 60, $ttl - 120 )
		);
		return $body['access_token'];
	}

	/**
	 * Turn an HTTP response into its decoded JSON body, or an error carrying Google's own message.
	 *
	 * @return array|WP_Error
	 */
	private static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message */
			return new WP_Error( 'fcrm_google', sprintf( __( 'Could not reach Google: %s', 'famly-crm' ), $response->get_error_message() ) );
		}
		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$detail = '';
			if ( isset( $body['error_description'] ) ) {
				$detail = $body['error_description'];
			} elseif ( isset( $body['error']['message'] ) ) {
				$detail = $body['error']['message'];
			} elseif ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
				$detail = $body['error'];
			}
			/* translators: 1: HTTP status code, 2: Google's error message */
			return new WP_Error( 'fcrm_google', sprintf( __( 'Google refused the request (%1$d): %2$s', 'famly-crm' ), $code, $detail ? $detail : __( 'no details given', 'famly-crm' ) ) );
		}
		return is_array( $body ) ? $body : array();
	}

	/**
	 * @return array|WP_Error
	 */
	private static function request( $method, $path, $body = null ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return self::decode( wp_remote_request( self::API . $path, $args ) );
	}

	/**
	 * When the calendars are busy between two times.
	 *
	 * If any calendar cannot be read this returns an error rather than a
	 * partial answer, so a tour is never offered on top of something unseen.
	 *
	 * @param int $from Unix time.
	 * @param int $to   Unix time.
	 * @return array[]|WP_Error List of array( start, end ) Unix times.
	 */
	public static function busy( $from, $to ) {
		$calendars = self::calendars();
		if ( ! $calendars ) {
			return new WP_Error( 'fcrm_google', __( 'No calendar has been chosen.', 'famly-crm' ) );
		}

		$items = array();
		foreach ( $calendars as $id ) {
			$items[] = array( 'id' => $id );
		}
		$result = self::request(
			'POST',
			'freeBusy',
			array(
				'timeMin' => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				'timeMax' => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
				'items'   => $items,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$busy = array();
		foreach ( $calendars as $id ) {
			$calendar = isset( $result['calendars'][ $id ] ) ? $result['calendars'][ $id ] : null;
			if ( ! $calendar || ! empty( $calendar['errors'] ) ) {
				/* translators: %s: calendar ID */
				return new WP_Error( 'fcrm_google', sprintf( __( 'The calendar "%s" could not be read. Check the ID, and that the service account has been given access to it.', 'famly-crm' ), $id ) );
			}
			foreach ( $calendar['busy'] as $block ) {
				$busy[] = array( strtotime( $block['start'] ), strtotime( $block['end'] ) );
			}
		}
		return $busy;
	}

	/**
	 * Add an event to the first calendar.
	 *
	 * @param array $event summary, description, location, start, end (Unix times).
	 * @return array|WP_Error calendar and id of the new event.
	 */
	public static function create_event( $event ) {
		$calendars = self::calendars();
		$calendar  = reset( $calendars );
		$zone      = wp_timezone_string();
		// A UTC offset such as "+01:00" is not a named zone; send plain UTC times in that case.
		$named = false === strpos( $zone, ':' );
		$time  = function ( $ts ) use ( $zone, $named ) {
			return $named
				? array(
					'dateTime' => wp_date( 'Y-m-d\TH:i:s', $ts ),
					'timeZone' => $zone,
				)
				: array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ) );
		};

		$result = self::request(
			'POST',
			'calendars/' . rawurlencode( $calendar ) . '/events',
			array_filter(
				array(
					'summary'     => $event['summary'],
					'description' => $event['description'],
					'location'    => isset( $event['location'] ) ? $event['location'] : '',
					'start'       => $time( $event['start'] ),
					'end'         => $time( $event['end'] ),
				)
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['id'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not confirm the event.', 'famly-crm' ) );
		}
		return array(
			'calendar' => $calendar,
			'id'       => $result['id'],
		);
	}

	/**
	 * Remove an event this plugin created.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_event( $calendar, $id ) {
		$result = self::request( 'DELETE', 'calendars/' . rawurlencode( $calendar ) . '/events/' . rawurlencode( $id ) );
		return is_wp_error( $result ) ? $result : true;
	}
}

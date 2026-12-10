<?php
/**
 * Google Calendar connection.
 *
 * Calendars can be connected in two ways, and both can be used together:
 *
 *  1. Sign in with Google. The calendar's owner signs in once and approves
 *     access. Needs an OAuth client ID and secret from a Google Cloud project.
 *  2. A service account: a key file, plus calendars shared with (or
 *     delegated to) that account.
 *
 * Only two things are ever asked of Google: when the calendars are busy, and
 * to add or remove the tour events this plugin created.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Google {

	const KEY_OPTION      = 'fcrm_google_key';
	const ACCOUNTS_OPTION = 'fcrm_google_accounts';
	const SCOPE           = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy';
	const AUTH_URL        = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL       = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL      = 'https://oauth2.googleapis.com/revoke';
	const API             = 'https://www.googleapis.com/calendar/v3/';

	/* ---------------------------------------------------------------------
	 * Service account
	 * ------------------------------------------------------------------- */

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

	/**
	 * Forget cached access tokens and busy times. Connections themselves are kept.
	 */
	public static function forget_token() {
		delete_transient( 'fcrm_google_token' );
		delete_transient( 'fcrm_tour_busy' );
		foreach ( array_keys( self::accounts() ) as $email ) {
			delete_transient( 'fcrm_gtok_' . md5( $email ) );
		}
	}

	/**
	 * Calendar IDs read through the service account.
	 *
	 * @return string[]
	 */
	public static function calendars() {
		return self::key() ? FCRM_Settings::lines( 'google_calendars' ) : array();
	}

	private static function b64( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * A short-lived access token for the service account.
	 *
	 * @return string|WP_Error
	 */
	private static function service_token() {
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

		$body = self::decode(
			wp_remote_post(
				self::TOKEN_URL,
				array(
					'timeout' => 15,
					'body'    => array(
						'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
						'assertion'  => $unsigned . '.' . self::b64( $signature ),
					),
				)
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not return an access token.', 'famly-crm' ) );
		}

		set_transient(
			'fcrm_google_token',
			array(
				'id'    => $id,
				'token' => FCRM_Crypto::encrypt( $body['access_token'] ),
			),
			max( 60, ( isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600 ) - 120 )
		);
		return $body['access_token'];
	}

	/* ---------------------------------------------------------------------
	 * Sign in with Google
	 * ------------------------------------------------------------------- */

	/**
	 * The OAuth client from settings.
	 *
	 * @return array|null id and secret.
	 */
	public static function client() {
		$id     = defined( 'FCRM_GOOGLE_CLIENT_ID' ) ? FCRM_GOOGLE_CLIENT_ID : trim( (string) FCRM_Settings::get( 'google_client_id' ) );
		$secret = defined( 'FCRM_GOOGLE_CLIENT_SECRET' ) ? FCRM_GOOGLE_CLIENT_SECRET : FCRM_Crypto::decrypt( (string) FCRM_Settings::get( 'google_client_secret' ) );
		return $id && $secret ? compact( 'id', 'secret' ) : null;
	}

	/**
	 * Where Google sends people back to. Must be listed, exactly, under
	 * "Authorised redirect URIs" on the OAuth client in Google Cloud.
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=fcrm_google_callback' );
	}

	/**
	 * People who have connected their calendar.
	 *
	 * @return array[] email => array( email, refresh (encrypted), connected, broken ).
	 */
	public static function accounts() {
		$accounts = get_option( self::ACCOUNTS_OPTION, array() );
		return is_array( $accounts ) ? $accounts : array();
	}

	private static function save_accounts( $accounts ) {
		update_option( self::ACCOUNTS_OPTION, $accounts, false );
		delete_transient( 'fcrm_tour_busy' );
	}

	/**
	 * Start a connection: a one-use link that sends whoever opens it to
	 * Google's sign-in. It works without a WordPress login, so it can be sent
	 * to a calendar owner who has no account on this site. Valid for 7 days.
	 *
	 * @return string|WP_Error
	 */
	public static function connect_link() {
		if ( ! self::client() ) {
			return new WP_Error( 'fcrm_google', __( 'Save the Google client ID and secret first.', 'famly-crm' ) );
		}
		$state = wp_generate_password( 40, false );
		set_transient( 'fcrm_gstate_' . $state, array( 'by' => get_current_user_id() ), WEEK_IN_SECONDS );
		return admin_url( 'admin-post.php?action=fcrm_google_start&state=' . $state );
	}

	/**
	 * Google's sign-in address for a connection that has been started.
	 *
	 * @return string|WP_Error
	 */
	public static function auth_url( $state ) {
		$client = self::client();
		if ( ! $client || ! is_array( get_transient( 'fcrm_gstate_' . $state ) ) ) {
			return new WP_Error( 'fcrm_google', __( 'This connection link has expired or has already been used. Ask for a new one.', 'famly-crm' ) );
		}
		return self::AUTH_URL . '?' . http_build_query(
			array(
				'client_id'     => $client['id'],
				'redirect_uri'  => self::redirect_uri(),
				'response_type' => 'code',
				'scope'         => 'openid email ' . self::SCOPE,
				'access_type'   => 'offline',
				// Always ask, so Google issues a long-lived refresh token and the right account is picked.
				'prompt'        => 'consent select_account',
				'state'         => $state,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Finish a connection after Google sends the person back.
	 *
	 * @return string|WP_Error The connected email address.
	 */
	public static function finish_connect( $state, $code ) {
		$client = self::client();
		$key    = 'fcrm_gstate_' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $state );
		if ( ! $client || ! is_array( get_transient( $key ) ) ) {
			return new WP_Error( 'fcrm_google', __( 'This connection link has expired or has already been used. Ask for a new one.', 'famly-crm' ) );
		}
		delete_transient( $key );

		$body = self::decode(
			wp_remote_post(
				self::TOKEN_URL,
				array(
					'timeout' => 15,
					'body'    => array(
						'grant_type'    => 'authorization_code',
						'code'          => $code,
						'client_id'     => $client['id'],
						'client_secret' => $client['secret'],
						'redirect_uri'  => self::redirect_uri(),
					),
				)
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// People can untick individual permissions on Google's screen.
		$granted = isset( $body['scope'] ) ? explode( ' ', $body['scope'] ) : array();
		if ( array_diff( explode( ' ', self::SCOPE ), $granted ) ) {
			return new WP_Error( 'fcrm_google', __( 'Not connected: both calendar permissions need to be ticked on Google\'s screen. Please try again and allow both.', 'famly-crm' ) );
		}
		if ( empty( $body['refresh_token'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not grant ongoing access. Please try again.', 'famly-crm' ) );
		}

		// The ID token came straight from Google over HTTPS, so its contents can be read as they are.
		$parts  = isset( $body['id_token'] ) ? explode( '.', $body['id_token'] ) : array();
		$claims = isset( $parts[1] ) ? json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$email  = is_array( $claims ) && ! empty( $claims['email'] ) ? sanitize_email( $claims['email'] ) : '';
		if ( ! $email ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not say which account signed in. Please try again.', 'famly-crm' ) );
		}

		$accounts           = self::accounts();
		$accounts[ $email ] = array(
			'email'     => $email,
			'refresh'   => FCRM_Crypto::encrypt( $body['refresh_token'] ),
			'connected' => time(),
		);
		self::save_accounts( $accounts );
		delete_transient( 'fcrm_gtok_' . md5( $email ) );
		return $email;
	}

	/**
	 * Remove a connection and tell Google to withdraw the access.
	 */
	public static function disconnect( $email ) {
		$accounts = self::accounts();
		if ( ! isset( $accounts[ $email ] ) ) {
			return;
		}
		$refresh = FCRM_Crypto::decrypt( $accounts[ $email ]['refresh'] );
		if ( $refresh ) {
			wp_remote_post( self::REVOKE_URL, array( 'timeout' => 10, 'body' => array( 'token' => $refresh ) ) );
		}
		unset( $accounts[ $email ] );
		self::save_accounts( $accounts );
		delete_transient( 'fcrm_gtok_' . md5( $email ) );
	}

	/**
	 * A short-lived access token for a connected person.
	 *
	 * @return string|WP_Error
	 */
	private static function account_token( $email ) {
		$accounts = self::accounts();
		$client   = self::client();
		if ( ! isset( $accounts[ $email ] ) || ! $client ) {
			/* translators: %s: email address */
			return new WP_Error( 'fcrm_google', sprintf( __( 'The calendar for %s is not connected.', 'famly-crm' ), $email ) );
		}

		$cache = FCRM_Crypto::decrypt( (string) get_transient( 'fcrm_gtok_' . md5( $email ) ) );
		if ( $cache ) {
			return $cache;
		}

		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => FCRM_Crypto::decrypt( $accounts[ $email ]['refresh'] ),
					'client_id'     => $client['id'],
					'client_secret' => $client['secret'],
				),
			)
		);
		$body = self::decode( $response );

		if ( is_wp_error( $body ) ) {
			$raw = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $raw['error'] ) && 'invalid_grant' === $raw['error'] ) {
				// The person withdrew access, changed their password, or the sign-in lapsed.
				if ( empty( $accounts[ $email ]['broken'] ) ) {
					// First time it is noticed: tell the nursery, because tours stop being offered until it is fixed.
					$to = FCRM_Settings::get( 'notify_email' );
					if ( $to ) {
						$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
						FCRM_Email::send(
							$to,
							/* translators: %s: site name */
							sprintf( __( '[%s] Tour booking has stopped: a calendar needs reconnecting', 'famly-crm' ), $site ),
							array(
								'heading'    => __( 'A calendar needs reconnecting', 'famly-crm' ),
								'paragraphs' => array(
									/* translators: %s: email address */
									sprintf( __( 'The Google Calendar for %s is no longer connected, so parents cannot book tours online until it is fixed.', 'famly-crm' ), $email ),
									/* translators: %s: email address */
									sprintf( __( '%s needs to sign in with Google again, or you can disconnect that calendar.', 'famly-crm' ), $email ),
								),
								'button'     => array( __( 'Open settings', 'famly-crm' ), admin_url( 'admin.php?page=fcrm-settings' ) ),
							)
						);
					}
				}
				$accounts[ $email ]['broken'] = time();
				update_option( self::ACCOUNTS_OPTION, $accounts, false );
				/* translators: %s: email address */
				return new WP_Error( 'fcrm_google', sprintf( __( '%s needs to sign in with Google again. Their access was withdrawn or has lapsed.', 'famly-crm' ), $email ) );
			}
			return $body;
		}
		if ( empty( $body['access_token'] ) ) {
			return new WP_Error( 'fcrm_google', __( 'Google did not return an access token.', 'famly-crm' ) );
		}
		if ( ! empty( $accounts[ $email ]['broken'] ) ) {
			unset( $accounts[ $email ]['broken'] );
			update_option( self::ACCOUNTS_OPTION, $accounts, false );
		}

		set_transient( 'fcrm_gtok_' . md5( $email ), FCRM_Crypto::encrypt( $body['access_token'] ), max( 60, ( isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600 ) - 120 ) );
		return $body['access_token'];
	}

	/* ---------------------------------------------------------------------
	 * Calendars in use
	 * ------------------------------------------------------------------- */

	/**
	 * Every calendar that is checked for free time.
	 *
	 * @return array[] key => array( id, account, label ). `account` is the
	 *                 connected person's email, or '' for the service account.
	 */
	public static function targets() {
		$targets = array();
		if ( self::client() ) {
			foreach ( self::accounts() as $email => $account ) {
				$targets[ 'user:' . $email ] = array(
					'id'      => $email,
					'account' => $email,
					'label'   => $email,
				);
			}
		}
		foreach ( self::calendars() as $id ) {
			$targets[ 'service:' . $id ] = array(
				'id'      => $id,
				'account' => '',
				/* translators: %s: calendar ID */
				'label'   => sprintf( __( '%s (service account)', 'famly-crm' ), $id ),
			);
		}
		return $targets;
	}

	public static function configured() {
		return (bool) self::targets();
	}

	/**
	 * The calendar tours are added to: the one chosen in settings, else the first.
	 *
	 * @return array|null
	 */
	public static function booking_target() {
		$targets = self::targets();
		$chosen  = (string) FCRM_Settings::get( 'tour_calendar' );
		if ( isset( $targets[ $chosen ] ) ) {
			return $targets[ $chosen ];
		}
		return $targets ? reset( $targets ) : null;
	}

	/* ---------------------------------------------------------------------
	 * Talking to the Calendar API
	 * ------------------------------------------------------------------- */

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
	 * @param string $account Connected person's email, or '' for the service account.
	 * @return array|WP_Error
	 */
	private static function request( $account, $method, $path, $body = null ) {
		$token = '' === $account ? self::service_token() : self::account_token( $account );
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
		$targets = self::targets();
		if ( ! $targets ) {
			return new WP_Error( 'fcrm_google', __( 'No calendar is connected.', 'famly-crm' ) );
		}

		// One question to Google per sign-in.
		$by_account = array();
		foreach ( $targets as $target ) {
			$by_account[ $target['account'] ][] = $target['id'];
		}

		$busy = array();
		foreach ( $by_account as $account => $ids ) {
			$items = array();
			foreach ( $ids as $id ) {
				$items[] = array( 'id' => $id );
			}
			$result = self::request(
				(string) $account,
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
			foreach ( $ids as $id ) {
				$calendar = isset( $result['calendars'][ $id ] ) ? $result['calendars'][ $id ] : null;
				if ( ! $calendar || ! empty( $calendar['errors'] ) ) {
					/* translators: %s: calendar ID */
					return new WP_Error( 'fcrm_google', sprintf( __( 'The calendar "%s" could not be read. Check that it exists and that access has been given to it.', 'famly-crm' ), $id ) );
				}
				foreach ( $calendar['busy'] as $block ) {
					$busy[] = array( strtotime( $block['start'] ), strtotime( $block['end'] ) );
				}
			}
		}
		return $busy;
	}

	/**
	 * Add an event to the booking calendar.
	 *
	 * @param array $event summary, description, location, start, end (Unix times).
	 * @return array|WP_Error calendar, account and id of the new event.
	 */
	public static function create_event( $event ) {
		$target = self::booking_target();
		if ( ! $target ) {
			return new WP_Error( 'fcrm_google', __( 'No calendar is connected.', 'famly-crm' ) );
		}

		$zone = wp_timezone_string();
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
			$target['account'],
			'POST',
			'calendars/' . rawurlencode( $target['id'] ) . '/events',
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
			'calendar' => $target['id'],
			'account'  => $target['account'],
			'id'       => $result['id'],
		);
	}

	/**
	 * Remove an event this plugin created.
	 *
	 * @param string $account Connected person's email the event was made through, or '' for the service account.
	 * @return true|WP_Error
	 */
	public static function delete_event( $calendar, $id, $account = '' ) {
		$result = self::request( (string) $account, 'DELETE', 'calendars/' . rawurlencode( $calendar ) . '/events/' . rawurlencode( $id ) );
		return is_wp_error( $result ) ? $result : true;
	}
}

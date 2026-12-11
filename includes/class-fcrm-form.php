<?php
/**
 * The public forms.
 *
 * [fcrm_enquiry_form]       The short first-contact form. Starts the pipeline.
 * [fcrm_registration_form]  The full form: the rest of the family's details.
 *                            Opened from a personal link it completes an
 *                            existing enquiry; opened directly it creates one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Form {

	/** @var array Per form type: field key => message, plus '_form' and '_consent'. */
	private static $errors = array();

	/** @var array Per form type: submitted values to refill the form with. */
	private static $values = array();

	/** @var string Nursery the form being rendered is for (the shortcode's site="" attribute). */
	private static $site = '';

	/**
	 * A nursery slug from a shortcode or a submitted form. When nurseries are
	 * listed in settings, anything else is dropped.
	 */
	private static function clean_site( $site ) {
		$site  = sanitize_key( is_scalar( $site ) ? $site : '' );
		$known = FCRM_Settings::sites();
		return ! $known || isset( $known[ $site ] ) ? substr( $site, 0, 50 ) : '';
	}

	public static function init() {
		add_shortcode( 'fcrm_enquiry_form', array( __CLASS__, 'enquiry_shortcode' ) );
		add_shortcode( 'fcrm_registration_form', array( __CLASS__, 'registration_shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ) );
	}

	/* ---------------------------------------------------------------------
	 * Spam protection
	 * ------------------------------------------------------------------- */

	private static function token( $ts ) {
		return $ts . '.' . hash_hmac( 'sha256', 'fcrm-form|' . $ts, wp_salt( 'nonce' ) );
	}

	private static function token_ok( $token ) {
		$parts = explode( '.', (string) $token, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		// Real people take more than a few seconds to fill a form in.
		return hash_equals( self::token( $parts[0] ), $token ) && ( time() - (int) $parts[0] ) >= 4;
	}

	/**
	 * Allow at most 10 submissions an hour from one address.
	 */
	private static function rate_limited() {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key   = 'fcrm_rl_' . md5( $ip . wp_salt( 'nonce' ) );
		$count = (int) get_transient( $key );
		if ( $count >= 10 ) {
			return true;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Personal registration links
	 * ------------------------------------------------------------------- */

	public static function link_key( $enquiry ) {
		return substr( hash_hmac( 'sha256', 'fcrm-reg|' . $enquiry->id . '|' . $enquiry->created_at, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * The link a parent uses to send the rest of their details.
	 *
	 * @return string Empty when no registration page has been chosen in settings.
	 */
	public static function registration_url( $enquiry ) {
		$page = (int) FCRM_Settings::get( 'registration_page' );
		$url  = $page ? get_permalink( $page ) : '';
		if ( ! $url ) {
			return '';
		}
		return add_query_arg(
			array(
				'fcrm_e' => $enquiry->id,
				'fcrm_k' => self::link_key( $enquiry ),
			),
			$url
		);
	}

	/**
	 * The enquiry a personal link points at.
	 *
	 * @return object|false|null Enquiry; false for a bad link; null when there is no link.
	 */
	public static function linked_enquiry( $source ) {
		if ( empty( $source['fcrm_e'] ) && empty( $source['fcrm_k'] ) ) {
			return null;
		}
		$enquiry = FCRM_DB::get( isset( $source['fcrm_e'] ) ? (int) $source['fcrm_e'] : 0 );
		$key     = isset( $source['fcrm_k'] ) && is_string( $source['fcrm_k'] ) ? $source['fcrm_k'] : '';

		if ( ! $enquiry || $enquiry->unreadable || ! hash_equals( self::link_key( $enquiry ), $key ) ) {
			return false;
		}
		return $enquiry;
	}

	/* ---------------------------------------------------------------------
	 * Handling a submission
	 * ------------------------------------------------------------------- */

	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- public forms; see token_ok().
		if ( empty( $_POST['fcrm_form'] ) ) {
			return;
		}
		$post = wp_unslash( $_POST );
		// phpcs:enable

		$type = 'registration' === $post['fcrm_form'] ? 'registration' : 'enquiry';
		if ( 'registration' === $type && ! FCRM_Settings::get( 'full_details' ) ) {
			return;
		}
		$done = esc_url_raw( add_query_arg( 'fcrm_sent', $type, remove_query_arg( array( 'fcrm_e', 'fcrm_k' ) ) ) ) . '#fcrm-form';

		// Spam traps can be switched off in settings so form-filler tools can be used for testing.
		$spam_on = ! FCRM_Settings::get( 'spam_off' );

		// Honeypot: bots fill it, people never see it. Tell the bot it worked.
		if ( $spam_on && ! empty( $post['fcrm_website'] ) ) {
			wp_safe_redirect( $done );
			exit;
		}

		$input      = isset( $post['fcrm'] ) && is_array( $post['fcrm'] ) ? $post['fcrm'] : array();
		$consent_on = '' !== trim( (string) FCRM_Settings::get( 'consent_text' ) );
		$enquiry    = null;

		if ( 'registration' === $type ) {
			$fields  = FCRM_Fields::public_fields();
			$enquiry = self::linked_enquiry( $post );
			if ( false === $enquiry || ( $enquiry && $enquiry->registered_at ) ) {
				return; // The shortcode explains why the form is not available.
			}
		} else {
			$fields = array();
			foreach ( FCRM_Fields::enquiry_form() as $section ) {
				$fields += $section['fields'];
			}
		}

		$required = array_keys( wp_list_filter( $fields, array( 'required' => true ) ) );
		$data     = FCRM_Fields::sanitize_all( $input, $fields );
		$payer    = isset( $post['fcrm_billpayer_is'] ) ? sanitize_key( $post['fcrm_billpayer_is'] ) : 'other';
		$p2_same  = ! empty( $post['fcrm_parent2_same_address'] );

		self::$values[ $type ] = $data + array(
			'_billpayer_is'         => $payer,
			'_parent2_same_address' => $p2_same,
			'_consent'              => ! empty( $post['fcrm_consent'] ),
			'_slot'                 => isset( $post['fcrm_slot'] ) ? (int) $post['fcrm_slot'] : 0,
		);

		if ( $spam_on && ( ! self::token_ok( isset( $post['fcrm_token'] ) ? $post['fcrm_token'] : '' ) || self::rate_limited() ) ) {
			self::$errors[ $type ] = array( '_form' => __( 'Sorry, we could not send your form. Please wait a moment and try again.', 'famly-crm' ) );
			return;
		}

		if ( 'registration' === $type ) {
			// Save parents retyping the same details.
			if ( $p2_same && '' !== $data['parent2_first_name'] ) {
				foreach ( array( 'address', 'postcode', 'city' ) as $part ) {
					$data[ "parent2_$part" ] = $data[ "parent1_$part" ];
				}
			}
			if ( in_array( $payer, array( 'parent1', 'parent2' ), true ) && '' !== $data[ "{$payer}_first_name" ] ) {
				$data['billpayer_name']     = trim( $data[ "{$payer}_first_name" ] . ' ' . $data[ "{$payer}_last_name" ] );
				$data['billpayer_email']    = $data[ "{$payer}_email" ];
				$data['billpayer_street']   = $data[ "{$payer}_address" ];
				$data['billpayer_postcode'] = $data[ "{$payer}_postcode" ];
				$data['billpayer_city']     = $data[ "{$payer}_city" ];
				$data['billpayer_phone']    = $data[ "{$payer}_phone" ];
			}
		}

		$errors = FCRM_Fields::validate( $data, $fields, $required );
		if ( $consent_on && empty( $post['fcrm_consent'] ) ) {
			$errors['_consent'] = __( 'Please tick the box to confirm.', 'famly-crm' );
		}
		if ( $errors ) {
			self::$errors[ $type ] = $errors;
			return;
		}

		if ( $enquiry ) {
			// Completing an existing enquiry: keep what staff and the enquiry form already recorded.
			$merged                   = array_merge( $enquiry->data, $data );
			$merged['_registered_at'] = gmdate( 'c' );
			$saved                    = FCRM_DB::update( $enquiry->id, $merged );
			$id                       = $enquiry->id;
			$data                     = $merged;
		} else {
			$data = array_merge( array_fill_keys( array_keys( FCRM_Fields::stored() ), '' ), $data );
			if ( $consent_on ) {
				$data['_consent_at'] = gmdate( 'c' );
			}
			$data['_site'] = self::clean_site( isset( $post['fcrm_site'] ) ? $post['fcrm_site'] : '' );
			if ( 'registration' === $type ) {
				$data['_registered_at'] = gmdate( 'c' );
			}
			$id    = FCRM_DB::insert( $data, 'form' );
			$saved = (bool) $id;
		}

		if ( ! $saved ) {
			self::$errors[ $type ] = array( '_form' => __( 'Sorry, something went wrong saving your details. Please try again or contact us directly.', 'famly-crm' ) );
			return;
		}

		if ( 'registration' === $type ) {
			FCRM_DB::mark_registered( $id );
			FCRM_DB::add_note( $id, __( 'Parent sent their full details.', 'famly-crm' ), 0 );
		}

		self::notify( $id, $data, $type, (bool) $enquiry );
		do_action( 'fcrm_form_submitted', $id, $data, $type );

		if ( 'enquiry' === $type ) {
			$offer = FCRM_Settings::tour_offer();
			$slot  = isset( $post['fcrm_slot'] ) ? (int) $post['fcrm_slot'] : 0;

			if ( 'inline' === $offer && $slot && FCRM_Tours::available() ) {
				// The parent chose a tour time in the form. Check it against the live calendar, then book it.
				$slots  = FCRM_Tours::slots( true );
				$booked = ! is_wp_error( $slots ) && in_array( $slot, $slots, true ) ? FCRM_Tours::book( FCRM_DB::get( $id ), $slot ) : false;

				if ( true === $booked ) {
					$done = esc_url_raw( add_query_arg( array( 'fcrm_sent' => 'enquiry', 'fcrm_tour' => $slot ), remove_query_arg( array( 'fcrm_e', 'fcrm_k' ) ) ) ) . '#fcrm-form';
				} else {
					// The enquiry is saved either way. Let them pick another time if there is a page for it.
					if ( is_wp_error( $booked ) || is_wp_error( $slots ) ) {
						error_log( 'Famly CRM: ' . ( is_wp_error( $booked ) ? $booked : $slots )->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
					}
					$tour = FCRM_Tours::enabled() ? FCRM_Tours::url( FCRM_DB::get( $id ), array( 'fcrm_new' => 1, 'fcrm_gone' => 1 ) ) : '';
					$done = $tour ? esc_url_raw( $tour ) . '#fcrm-form' : esc_url_raw( add_query_arg( array( 'fcrm_sent' => 'enquiry', 'fcrm_tour' => 'no' ), remove_query_arg( array( 'fcrm_e', 'fcrm_k' ) ) ) ) . '#fcrm-form';
				}
			} elseif ( 'after' === $offer && FCRM_Tours::enabled() ) {
				// Offer a tour straight after a new enquiry.
				$tour = FCRM_Tours::url( FCRM_DB::get( $id ), array( 'fcrm_new' => 1 ) );
				if ( $tour ) {
					$done = esc_url_raw( $tour ) . '#fcrm-form';
				}
			}
		}

		wp_safe_redirect( $done );
		exit;
	}

	/**
	 * Tell the nursery something arrived. The email deliberately carries no
	 * health details; staff read those in the back end.
	 */
	private static function notify( $id, $data, $type, $existing ) {
		$to = FCRM_Settings::get( 'notify_email' );
		if ( ! $to ) {
			return;
		}

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( $existing ) {
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] Full details received', 'famly-crm' ), $site );
			$heading = __( 'Full details received', 'famly-crm' );
			$intro   = __( 'A parent has sent the full details for their enquiry.', 'famly-crm' );
		} else {
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] New nursery enquiry', 'famly-crm' ), $site );
			$heading = __( 'New enquiry', 'famly-crm' );
			$intro   = __( 'A new enquiry has arrived.', 'famly-crm' );
		}

		FCRM_Email::send(
			$to,
			$subject,
			array(
				'heading'    => $heading,
				'paragraphs' => array( $intro ),
				'details'    => array(
					__( 'Nursery', 'famly-crm' )        => ! empty( $data['_site'] ) ? FCRM_Settings::site_name( $data['_site'] ) : '',
					__( 'Child', 'famly-crm' )          => trim( $data['child_first_name'] . ' ' . $data['child_last_name'] ),
					__( 'Parent', 'famly-crm' )         => trim( $data['parent1_first_name'] . ' ' . $data['parent1_last_name'] ),
					__( 'Email', 'famly-crm' )          => $data['parent1_email'],
					__( 'Phone', 'famly-crm' )          => $data['parent1_phone'],
					__( 'Desired start', 'famly-crm' )  => $data['start_date'] ? wp_date( get_option( 'date_format' ), strtotime( $data['start_date'] . ' 12:00:00' ) ) : '',
					__( 'Days wanted', 'famly-crm' )    => isset( $data['days_per_week'] ) ? $data['days_per_week'] : '',
					__( 'Preferred days', 'famly-crm' ) => isset( $data['preferred_days'] ) ? $data['preferred_days'] : '',
				),
				'button'     => array( __( 'View enquiry', 'famly-crm' ), admin_url( 'admin.php?page=fcrm-enquiries&action=edit&id=' . $id ) ),
			)
		);
	}

	/**
	 * Email a parent their personal link to the full registration form.
	 *
	 * @return bool Whether the email was handed to the mail system.
	 */
	public static function send_registration_link( $enquiry ) {
		$url = self::registration_url( $enquiry );
		$to  = $enquiry->data['parent1_email'];
		if ( ! $url || ! is_email( $to ) ) {
			return false;
		}

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( 'Your registration details for %s', 'famly-crm' ), $site );
		$content = array(
			'heading'    => __( 'One more step', 'famly-crm' ),
			'paragraphs' => array(
				/* translators: %s: parent first name */
				sprintf( __( 'Hi %s,', 'famly-crm' ), $enquiry->data['parent1_first_name'] ),
				/* translators: %s: child first name */
				sprintf( __( 'Thank you for your enquiry. To get everything ready for %s, please fill in the rest of your details.', 'famly-crm' ), $enquiry->data['child_first_name'] ),
			),
			'button'     => array( __( 'Fill in your details', 'famly-crm' ), $url ),
			'after'      => array( __( 'The link is personal to you, so please don\'t share it.', 'famly-crm' ) ),
		);

		$mail = apply_filters( 'fcrm_registration_email', compact( 'subject', 'content' ), $enquiry, $url );
		return FCRM_Email::send( $to, $mail['subject'], $mail['content'], array( 'reply_to' => FCRM_Settings::get( 'notify_email' ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------- */

	private static function open( $type ) {
		wp_enqueue_style( 'fcrm-form', FCRM_URL . 'assets/form.css', array(), FCRM_VERSION );
		wp_enqueue_script( 'fcrm-form', FCRM_URL . 'assets/form.js', array(), FCRM_VERSION, true );
		echo '<div id="fcrm-form" class="fcrm fcrm--' . esc_attr( $type ) . '">';
	}

	private static function message( $text, $class = 'fcrm-success', $role = 'status' ) {
		printf( '<p class="%s" role="%s">%s</p></div>', esc_attr( $class ), esc_attr( $role ), esc_html( $text ) );
		return ob_get_clean();
	}

	private static function was_sent( $type ) {
		// phpcs:ignore WordPress.Security.NonceVerification
		return isset( $_GET['fcrm_sent'] ) && $type === $_GET['fcrm_sent'] && empty( self::$errors[ $type ] );
	}

	public static function enquiry_shortcode( $atts = array() ) {
		self::$site = self::clean_site( isset( $atts['site'] ) ? $atts['site'] : '' );
		ob_start();
		self::open( 'enquiry' );
		if ( self::was_sent( 'enquiry' ) ) {
			$thanks = FCRM_Settings::get( 'success_message' );
			$tour   = isset( $_GET['fcrm_tour'] ) ? sanitize_key( $_GET['fcrm_tour'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( 'no' === $tour ) {
				$thanks .= ' ' . __( 'The tour time you chose had just been taken, so we will be in touch to arrange one.', 'famly-crm' );
			} elseif ( ctype_digit( $tour ) && (int) $tour > time() ) {
				/* translators: %s: date and time */
				$thanks .= ' ' . sprintf( __( 'Your tour is booked for %s, and we have emailed you the details.', 'famly-crm' ), FCRM_Tours::format( (int) $tour ) );
			}
			return self::message( $thanks );
		}

		self::form_start( 'enquiry' );
		foreach ( FCRM_Fields::enquiry_form() as $section ) {
			printf( '<fieldset class="fcrm-group"><legend>%s</legend><div class="fcrm-grid">', esc_html( $section['title'] ) );
			foreach ( $section['fields'] as $key => $def ) {
				self::field( 'enquiry', $key, $def );
			}
			echo '</div></fieldset>';
		}
		// Tour times inside the form, when that is how tours are offered.
		if ( 'inline' === FCRM_Settings::tour_offer() && FCRM_Tours::available() ) {
			$slots = FCRM_Tours::slots();
			if ( is_wp_error( $slots ) ) {
				error_log( 'Famly CRM: ' . $slots->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			} elseif ( $slots ) {
				$chosen = (int) self::value( 'enquiry', '_slot', 0 );
				echo '<fieldset class="fcrm-group fcrm-group--tour"><legend>' . esc_html__( 'Book a tour', 'famly-crm' ) . '</legend>';
				/* translators: %d: tour length in minutes */
				printf( '<p class="fcrm-hint">%s</p>', esc_html( sprintf( __( 'Come and see us. Tours take about %d minutes. Pick a day, then a time, or leave it for now.', 'famly-crm' ), FCRM_Tours::length() ) ) );
				printf(
					'<div class="fcrm-slots fcrm-slots--none"><span class="fcrm-slot"><input type="radio" name="fcrm_slot" id="fcrm-slot-0" value="0"%s><label for="fcrm-slot-0">%s</label></span></div>',
					checked( in_array( $chosen, $slots, true ), false, false ),
					esc_html__( 'I will arrange a tour later', 'famly-crm' )
				);
				echo FCRM_Tours::picker( $slots, $chosen, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in picker().
				echo '</fieldset>';
			}
		}

		self::form_end( 'enquiry', __( 'Send enquiry', 'famly-crm' ) );

		echo '</div>';
		return ob_get_clean();
	}

	public static function registration_shortcode( $atts = array() ) {
		if ( ! FCRM_Settings::get( 'full_details' ) ) {
			return ''; // The second stage is switched off.
		}
		self::$site = self::clean_site( isset( $atts['site'] ) ? $atts['site'] : '' );
		ob_start();
		self::open( 'registration' );
		if ( self::was_sent( 'registration' ) ) {
			return self::message( __( 'Thank you. We have your details.', 'famly-crm' ) );
		}

		$enquiry = self::linked_enquiry( wp_unslash( $_REQUEST ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( false === $enquiry ) {
			return self::message( __( 'Sorry, this link is not valid. Please check the link in your email or contact us.', 'famly-crm' ), 'fcrm-alert', 'alert' );
		}
		if ( $enquiry && $enquiry->registered_at ) {
			return self::message( __( 'We already have your details, thank you. If anything has changed, please contact us.', 'famly-crm' ) );
		}

		$fields = FCRM_Fields::public_fields();

		// First visit from a personal link: start from what the enquiry already told us.
		if ( $enquiry && ! isset( self::$values['registration'] ) ) {
			self::$values['registration'] = array_intersect_key( $enquiry->data, $fields );
		}

		$intro = array(
			'health'    => __( 'Tell us about anything we should know to look after your child. Leave blank if nothing applies.', 'famly-crm' ),
			'parent2'   => __( 'Optional.', 'famly-crm' ),
			'billpayer' => __( 'The person who will pay the nursery fees.', 'famly-crm' ),
		);

		self::form_start( 'registration' );
		if ( $enquiry ) {
			printf( '<input type="hidden" name="fcrm_e" value="%d"><input type="hidden" name="fcrm_k" value="%s">', (int) $enquiry->id, esc_attr( self::link_key( $enquiry ) ) );
		}

		foreach ( FCRM_Fields::groups() as $group => $title ) {
			$group_fields = wp_list_filter( $fields, array( 'group' => $group ) );
			if ( ! $group_fields ) {
				continue;
			}

			printf( '<fieldset class="fcrm-group fcrm-group--%s"><legend>%s</legend>', esc_attr( $group ), esc_html( $title ) );
			if ( isset( $intro[ $group ] ) ) {
				printf( '<p class="fcrm-hint">%s</p>', esc_html( $intro[ $group ] ) );
			}

			echo '<div class="fcrm-grid">';
			if ( 'billpayer' === $group ) {
				$payer = self::value( 'registration', '_billpayer_is', 'parent1' );
				echo '<div class="fcrm-field fcrm-field--wide"><label for="fcrm-billpayer-is">' . esc_html__( 'Who will pay the fees?', 'famly-crm' ) . '</label>';
				echo '<select id="fcrm-billpayer-is" name="fcrm_billpayer_is">';
				foreach ( array(
					'parent1' => __( 'Parent or carer 1', 'famly-crm' ),
					'parent2' => __( 'Parent or carer 2', 'famly-crm' ),
					'other'   => __( 'Someone else', 'famly-crm' ),
				) as $v => $l ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $v, $payer, false ), esc_html( $l ) );
				}
				echo '</select></div>';
			}

			foreach ( $group_fields as $key => $def ) {
				if ( 'parent2_address' === $key ) {
					printf(
						'<div class="fcrm-field fcrm-field--wide"><span class="fcrm-choice"><input type="checkbox" id="fcrm-parent2-same-address" name="fcrm_parent2_same_address" value="1"%s><label for="fcrm-parent2-same-address">%s</label></span></div>',
						checked( self::value( 'registration', '_parent2_same_address', false ), true, false ),
						esc_html__( 'Same address as parent or carer 1', 'famly-crm' )
					);
				}
				self::field( 'registration', $key, $def );
			}
			echo '</div></fieldset>';
		}
		self::form_end( 'registration', __( 'Send details', 'famly-crm' ) );

		echo '</div>';
		return ob_get_clean();
	}

	private static function value( $type, $key, $default = '' ) {
		return isset( self::$values[ $type ][ $key ] ) ? self::$values[ $type ][ $key ] : $default;
	}

	private static function form_start( $type ) {
		if ( ! empty( self::$errors[ $type ] ) ) {
			$message = isset( self::$errors[ $type ]['_form'] ) ? self::$errors[ $type ]['_form'] : __( 'Please check the highlighted fields and try again.', 'famly-crm' );
			printf( '<p class="fcrm-alert" role="alert">%s</p>', esc_html( $message ) );
		}

		echo '<form class="fcrm-form" method="post" action="#fcrm-form">';
		printf( '<input type="hidden" name="fcrm_form" value="%s">', esc_attr( $type ) );
		if ( '' !== self::$site ) {
			printf( '<input type="hidden" name="fcrm_site" value="%s">', esc_attr( self::$site ) );
		}
		printf( '<input type="hidden" name="fcrm_token" value="%s">', esc_attr( self::token( time() ) ) );
		if ( ! FCRM_Settings::get( 'spam_off' ) ) {
			echo '<p class="fcrm-hp" aria-hidden="true"><label>Website <input type="text" name="fcrm_website" tabindex="-1" autocomplete="off"></label></p>';
		}
	}

	private static function form_end( $type, $button ) {
		$consent = trim( (string) FCRM_Settings::get( 'consent_text' ) );
		if ( '' !== $consent ) {
			$error = isset( self::$errors[ $type ]['_consent'] ) ? self::$errors[ $type ]['_consent'] : '';
			printf(
				'<div class="fcrm-field fcrm-consent%s"><span class="fcrm-choice"><input type="checkbox" id="fcrm-consent-%s" name="fcrm_consent" value="1" required%s><label for="fcrm-consent-%2$s">%s <span class="fcrm-req" aria-hidden="true">*</span></label></span>%s</div>',
				$error ? ' fcrm-field--error' : '',
				esc_attr( $type ),
				checked( self::value( $type, '_consent', false ), true, false ),
				esc_html( $consent ),
				$error ? '<span class="fcrm-error">' . esc_html( $error ) . '</span>' : ''
			);
		}
		printf( '<p class="fcrm-actions"><button type="submit" class="fcrm-submit">%s</button></p></form>', esc_html( $button ) );
	}

	private static function field( $type, $key, $def ) {
		$required = ! empty( $def['required'] );
		$error    = isset( self::$errors[ $type ][ $key ] ) ? self::$errors[ $type ][ $key ] : '';
		$wide     = in_array( $def['type'], array( 'textarea', 'checkboxes' ), true ) || strlen( $def['label'] ) > 40;
		$id       = 'fcrm-' . str_replace( '_', '-', $key );
		$star     = $required ? ' <span class="fcrm-req" aria-hidden="true">*</span>' : '';

		printf( '<div class="fcrm-field%s%s" data-fcrm-field="%s">', $wide ? ' fcrm-field--wide' : '', $error ? ' fcrm-field--error' : '', esc_attr( $key ) );
		if ( 'checkboxes' === $def['type'] ) {
			printf( '<span class="fcrm-label" id="%s-label">%s%s</span>', esc_attr( $id ), esc_html( $def['label'] ), $star ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} else {
			printf( '<label class="fcrm-label" for="%s">%s%s</label>', esc_attr( $id ), esc_html( $def['label'] ), $star ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		// Browsers cannot enforce "at least one" on a checkbox group, so that is checked on the server.
		echo FCRM_Fields::render_input( $key, $def, self::value( $type, $key ), $required && 'checkboxes' !== $def['type'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render_input().
		if ( $error ) {
			printf( '<span class="fcrm-error">%s</span>', esc_html( $error ) );
		}
		echo '</div>';
	}
}

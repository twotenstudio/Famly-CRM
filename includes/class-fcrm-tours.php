<?php
/**
 * Tour booking: [fcrm_tour_booking]
 *
 * A parent reaches the booking page from their personal link, either straight
 * after sending the enquiry form or from an email staff send. Free times come
 * from the connected Google Calendar; a booking is added to it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Tours {

	/** @var string Message to show after a failed booking attempt. */
	private static $error = '';

	public static function init() {
		add_shortcode( 'fcrm_tour_booking', array( __CLASS__, 'shortcode' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Whether parents can book online at all.
	 */
	public static function enabled() {
		return (int) FCRM_Settings::get( 'tour_page' ) && FCRM_Google::configured();
	}

	/**
	 * Whether there is a calendar to book against at all. Enough for tour
	 * times inside the enquiry form; personal links also need a tour page.
	 */
	public static function available() {
		return FCRM_Google::configured();
	}

	/**
	 * The tour time chooser: a strip of days for one week at a time, with
	 * arrows to change week, and the chosen day's times underneath.
	 *
	 * Without JavaScript every day and its times are simply listed.
	 *
	 * @param int[] $slots    Start times.
	 * @param int   $selected The time already chosen, if any.
	 * @param bool  $required Whether one must be picked.
	 */
	public static function picker( $slots, $selected = 0, $required = true ) {
		$zone   = wp_timezone();
		$by_day = array();
		foreach ( $slots as $slot ) {
			$by_day[ wp_date( 'Y-m-d', $slot ) ][] = $slot;
		}
		if ( ! $by_day ) {
			return '';
		}

		$weekdays = array_map( 'intval', (array) FCRM_Settings::get( 'tour_weekdays' ) );
		$weekdays = $weekdays ? $weekdays : array( 1, 2, 3, 4, 5 );
		$today    = wp_date( 'Y-m-d' );
		$dates    = array_keys( $by_day );
		$monday   = ( new DateTimeImmutable( $dates[0], $zone ) )->modify( 'monday this week' );
		$last     = new DateTimeImmutable( end( $dates ), $zone );

		$html = sprintf(
			'<div class="fcrm-picker" data-fcrm-picker style="--fcrm-day-count:%d"><div class="fcrm-picker__nav"><button type="button" class="fcrm-picker__arrow" data-fcrm-prev aria-label="%s">&larr;</button><span class="fcrm-picker__week" aria-live="polite"></span><button type="button" class="fcrm-picker__arrow" data-fcrm-next aria-label="%s">&rarr;</button></div>',
			count( $weekdays ),
			esc_attr__( 'Earlier week', 'famly-crm' ),
			esc_attr__( 'Later week', 'famly-crm' )
		);

		for ( $week = $monday; $week <= $last; $week = $week->modify( '+7 days' ) ) {
			$days = array();
			foreach ( $weekdays as $n ) {
				$days[] = $week->modify( '+' . ( $n - 1 ) . ' days' );
			}
			// A week with nothing free (a holiday, say) is skipped.
			$free = array_filter(
				$days,
				function ( $day ) use ( $by_day ) {
					return isset( $by_day[ $day->format( 'Y-m-d' ) ] );
				}
			);
			if ( ! $free ) {
				continue;
			}

			$from  = reset( $days );
			$to    = end( $days );
			$label = $from->format( 'n' ) === $to->format( 'n' )
				? wp_date( 'j', $from->getTimestamp() ) . ' – ' . wp_date( 'j F', $to->getTimestamp() )
				: wp_date( 'j M', $from->getTimestamp() ) . ' – ' . wp_date( 'j M', $to->getTimestamp() );

			$html .= sprintf( '<div class="fcrm-week" data-fcrm-week data-label="%s"><div class="fcrm-week__days">', esc_attr( $label ) );
			foreach ( $days as $day ) {
				$date  = $day->format( 'Y-m-d' );
				$count = isset( $by_day[ $date ] ) ? count( $by_day[ $date ] ) : 0;
				if ( $count ) {
					/* translators: %d: number of free tour times */
					$note = sprintf( _n( '%d time', '%d times', $count, 'famly-crm' ), $count );
				} else {
					$note = $date > $today ? __( 'Full', 'famly-crm' ) : '';
				}
				$html .= sprintf(
					'<button type="button" class="fcrm-daybtn" data-fcrm-day="%s"%s><span class="fcrm-daybtn__w">%s</span><span class="fcrm-daybtn__n">%s</span><span class="fcrm-daybtn__note">%s</span></button>',
					esc_attr( $date ),
					$count ? '' : ' disabled',
					esc_html( wp_date( 'D', $day->getTimestamp() ) ),
					esc_html( wp_date( 'j', $day->getTimestamp() ) ),
					esc_html( $note )
				);
			}
			$html .= '</div>';

			foreach ( $days as $day ) {
				$date = $day->format( 'Y-m-d' );
				if ( ! isset( $by_day[ $date ] ) ) {
					continue;
				}
				$name  = wp_date( 'l j F', $by_day[ $date ][0] );
				$html .= sprintf( '<div class="fcrm-day" data-fcrm-times="%s"><h4 class="fcrm-day__name">%s</h4><div class="fcrm-slots">', esc_attr( $date ), esc_html( $name ) );
				foreach ( $by_day[ $date ] as $slot ) {
					$time  = wp_date( get_option( 'time_format' ), $slot );
					$html .= sprintf(
						'<span class="fcrm-slot"><input type="radio" name="fcrm_slot" id="fcrm-slot-%1$d" value="%1$d" data-fcrm-label="%5$s"%2$s%3$s><label for="fcrm-slot-%1$d">%4$s</label></span>',
						(int) $slot,
						checked( (int) $selected, (int) $slot, false ),
						$required ? ' required' : '',
						esc_html( $time ),
						/* translators: 1: day, 2: time */
						esc_attr( sprintf( __( '%1$s at %2$s', 'famly-crm' ), $name, $time ) )
					);
				}
				$html .= '</div></div>';
			}
			$html .= '</div>';
		}

		return $html . sprintf(
			'<p class="fcrm-picker__summary" data-fcrm-summary data-empty="%s" data-missing="%s" aria-live="polite"></p></div>',
			esc_attr__( 'No time chosen yet', 'famly-crm' ),
			esc_attr__( 'Please choose a time.', 'famly-crm' )
		);
	}

	public static function length() {
		$length = (int) FCRM_Settings::get( 'tour_length' );
		return in_array( $length, array( 15, 30, 60 ), true ) ? $length : 30;
	}

	/**
	 * A parent's personal booking link.
	 *
	 * @return string Empty when no tour page has been chosen in settings.
	 */
	public static function url( $enquiry, $args = array() ) {
		$page = (int) FCRM_Settings::get( 'tour_page' );
		$url  = $page ? get_permalink( $page ) : '';
		if ( ! $url ) {
			return '';
		}
		return add_query_arg(
			array_merge(
				array(
					'fcrm_e' => $enquiry->id,
					'fcrm_k' => FCRM_Form::link_key( $enquiry ),
				),
				$args
			),
			$url
		);
	}

	/**
	 * The enquiry's upcoming tour, if it has one.
	 *
	 * @return int|null Unix time.
	 */
	public static function upcoming( $enquiry ) {
		$start = isset( $enquiry->data['_tour_start'] ) ? (int) $enquiry->data['_tour_start'] : 0;
		return $start > time() ? $start : null;
	}

	public static function format( $ts ) {
		return wp_date( 'l j F Y', $ts ) . ', ' . wp_date( get_option( 'time_format' ), $ts );
	}

	/* ---------------------------------------------------------------------
	 * Free times
	 * ------------------------------------------------------------------- */

	/**
	 * Start times that can be booked, soonest first.
	 *
	 * Takes the bookable hours from settings and removes anything that
	 * overlaps a busy block on the calendar.
	 *
	 * @param bool $fresh Ask Google again rather than using the few-minute cache.
	 * @return int[]|WP_Error Unix times.
	 */
	public static function slots( $fresh = false ) {
		$now    = time();
		$first  = $now + HOUR_IN_SECONDS * max( 0, (int) FCRM_Settings::get( 'tour_notice' ) );
		$days   = min( 90, max( 1, (int) FCRM_Settings::get( 'tour_window' ) ) );
		$length = self::length() * MINUTE_IN_SECONDS;
		$zone   = wp_timezone();
		$today  = new DateTimeImmutable( 'today', $zone );
		$until  = $today->modify( '+' . ( $days + 1 ) . ' days' )->getTimestamp();

		$busy = $fresh ? false : get_transient( 'fcrm_tour_busy' );
		if ( ! is_array( $busy ) ) {
			$busy = FCRM_Google::busy( $now, $until );
			if ( is_wp_error( $busy ) ) {
				return $busy;
			}
			set_transient( 'fcrm_tour_busy', $busy, 3 * MINUTE_IN_SECONDS );
		}

		$weekdays = array_map( 'intval', (array) FCRM_Settings::get( 'tour_weekdays' ) );
		list( $from_h, $from_m ) = array_map( 'intval', explode( ':', FCRM_Settings::get( 'tour_from' ) . ':0' ) );
		list( $to_h, $to_m )     = array_map( 'intval', explode( ':', FCRM_Settings::get( 'tour_to' ) . ':0' ) );

		$slots = array();
		for ( $d = 0; $d <= $days; $d++ ) {
			$day = $today->modify( "+$d days" );
			if ( ! in_array( (int) $day->format( 'N' ), $weekdays, true ) ) {
				continue;
			}
			$close = $day->setTime( $to_h, $to_m )->getTimestamp();
			for ( $start = $day->setTime( $from_h, $from_m )->getTimestamp(); $start + $length <= $close; $start += $length ) {
				if ( $start < $first ) {
					continue;
				}
				$free = true;
				foreach ( $busy as $block ) {
					if ( $block[0] < $start + $length && $block[1] > $start ) {
						$free = false;
						break;
					}
				}
				if ( $free ) {
					$slots[] = $start;
				}
			}
		}
		return $slots;
	}

	/* ---------------------------------------------------------------------
	 * Booking and cancelling
	 * ------------------------------------------------------------------- */

	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- authorised by the personal link key.
		if ( empty( $_POST['fcrm_tour'] ) ) {
			return;
		}
		$post = wp_unslash( $_POST );
		// phpcs:enable

		$enquiry = FCRM_Form::linked_enquiry( $post );
		if ( ! $enquiry || ! self::enabled() || self::upcoming( $enquiry ) ) {
			return; // The shortcode explains.
		}

		$start = isset( $post['fcrm_slot'] ) ? (int) $post['fcrm_slot'] : 0;
		if ( ! $start ) {
			self::$error = __( 'Please choose a time.', 'famly-crm' );
			return;
		}

		// Check against the live calendar, not the cached copy, before committing.
		$slots = self::slots( true );
		if ( is_wp_error( $slots ) ) {
			error_log( 'Famly CRM: ' . $slots->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			self::$error = __( 'Sorry, we could not book that just now. Please try again in a moment or contact us.', 'famly-crm' );
			return;
		}
		if ( ! in_array( $start, $slots, true ) ) {
			self::$error = __( 'Sorry, that time has just been taken. Please choose another.', 'famly-crm' );
			return;
		}

		$booked = self::book( $enquiry, $start );
		if ( is_wp_error( $booked ) ) {
			error_log( 'Famly CRM: ' . $booked->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			self::$error = __( 'Sorry, we could not book that just now. Please try again in a moment or contact us.', 'famly-crm' );
			return;
		}

		wp_safe_redirect( esc_url_raw( self::url( $enquiry, array( 'fcrm_booked' => 1 ) ) ) . '#fcrm-form' );
		exit;
	}

	/**
	 * Put the tour on the calendar and on the enquiry, and tell everyone.
	 *
	 * @return true|WP_Error
	 */
	public static function book( $enquiry, $start ) {
		$d      = $enquiry->data;
		$end    = $start + self::length() * MINUTE_IN_SECONDS;
		$parent = trim( $d['parent1_first_name'] . ' ' . $d['parent1_last_name'] );
		$site   = isset( $d['_site'] ) ? $d['_site'] : '';
		$site_slug = $site;
		$sites  = FCRM_Settings::sites();
		// A nursery's own address wins over the general meeting place.
		$where  = isset( $sites[ $site ] ) && '' !== $sites[ $site ]['address'] ? $sites[ $site ]['address'] : trim( (string) FCRM_Settings::get( 'tour_location' ) );
		$label  = '' !== $site ? FCRM_Settings::site_name( $site ) . ' ' : '';

		$event = FCRM_Google::create_event(
			array(
				/* translators: 1: parent name, 2: child first name */
				'summary'     => ucfirst( $label . sprintf( __( 'nursery tour: %1$s (%2$s)', 'famly-crm' ), $parent, $d['child_first_name'] ) ),
				'description' => implode(
					"\n",
					array_filter(
						array(
							__( 'Parent:', 'famly-crm' ) . ' ' . $parent,
							$d['parent1_phone'] ? __( 'Phone:', 'famly-crm' ) . ' ' . $d['parent1_phone'] : '',
							__( 'Email:', 'famly-crm' ) . ' ' . $d['parent1_email'],
							__( 'Child:', 'famly-crm' ) . ' ' . trim( $d['child_first_name'] . ' ' . $d['child_last_name'] ),
							'',
							admin_url( 'admin.php?page=fcrm-enquiries&action=edit&id=' . $enquiry->id ),
						),
						'strlen'
					)
				),
				'location'    => $where,
				'start'       => $start,
				'end'         => $end,
			)
		);
		if ( is_wp_error( $event ) ) {
			return $event;
		}

		$d['_tour_start']    = $start;
		$d['_tour_event']    = $event['id'];
		$d['_tour_calendar'] = $event['calendar'];
		$d['_tour_account']  = $event['account'];
		FCRM_DB::update( $enquiry->id, $d, in_array( $enquiry->status, array( 'new', 'contacted' ), true ) ? 'visit' : null );
		FCRM_DB::set_tour( $enquiry->id, $start );
		/* translators: %s: date and time */
		FCRM_DB::add_note( $enquiry->id, sprintf( __( 'Tour booked for %s.', 'famly-crm' ), self::format( $start ) ), is_admin() ? null : 0 );
		delete_transient( 'fcrm_tour_busy' );

		self::email_parent( $enquiry, $start, $end, $where );

		$to = FCRM_Settings::get( 'notify_email' );
		if ( $to ) {
			$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$summary = ucfirst( $label . sprintf( __( 'nursery tour: %1$s (%2$s)', 'famly-crm' ), $parent, $d['child_first_name'] ) );
			$rows    = array(
				__( 'When', 'famly-crm' )    => self::format( $start ),
				__( 'Where', 'famly-crm' )   => $where,
				__( 'Nursery', 'famly-crm' ) => '' !== $site_slug ? FCRM_Settings::site_name( $site_slug ) : '',
				__( 'Parent', 'famly-crm' )  => $parent,
				__( 'Phone', 'famly-crm' )   => $d['parent1_phone'],
				__( 'Email', 'famly-crm' )   => $d['parent1_email'],
				__( 'Child', 'famly-crm' )   => trim( $d['child_first_name'] . ' ' . $d['child_last_name'] ),
			);
			$plain   = array();
			foreach ( array_filter( $rows, 'strlen' ) as $label => $value ) {
				$plain[] = $label . ': ' . $value;
			}
			self::mail_with_event(
				$to,
				/* translators: 1: site name, 2: date and time */
				sprintf( __( '[%1$s] Tour booked: %2$s', 'famly-crm' ), $site, self::format( $start ) ),
				array(
					'heading'    => __( 'Tour booked', 'famly-crm' ),
					'paragraphs' => array( __( 'A tour has been booked and added to the calendar.', 'famly-crm' ) ),
					'details'    => $rows,
					'button'     => array( __( 'View enquiry', 'famly-crm' ), admin_url( 'admin.php?page=fcrm-enquiries&action=edit&id=' . $enquiry->id ) ),
					'after'      => array( __( 'The attached calendar file is for staff who do not share that calendar.', 'famly-crm' ) ),
				),
				'',
				'staff-' . $enquiry->id,
				$start,
				$end,
				$summary,
				$where,
				implode( "\n", $plain )
			);
		}

		do_action( 'fcrm_tour_booked', $enquiry->id, $start );
		return true;
	}

	/**
	 * Confirmation to the parent, with a calendar file they can add to their own diary.
	 */
	private static function email_parent( $enquiry, $start, $end, $where ) {
		$to = $enquiry->data['parent1_email'];
		if ( ! is_email( $to ) ) {
			return;
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: %s: site name */
		$subject = sprintf( __( 'Your tour at %s', 'famly-crm' ), $site );
		$content = array(
			'heading'    => __( 'Your tour is booked', 'famly-crm' ),
			'paragraphs' => array(
				/* translators: %s: parent first name */
				sprintf( __( 'Hi %s,', 'famly-crm' ), $enquiry->data['parent1_first_name'] ),
				__( 'Thank you for booking a tour. We look forward to showing you around.', 'famly-crm' ),
			),
			'details'    => array(
				__( 'When', 'famly-crm' )  => self::format( $start ),
				__( 'Where', 'famly-crm' ) => $where,
			),
			'after'      => array( __( 'If you need to change or cancel it, please get in touch.', 'famly-crm' ) ),
		);

		$mail = apply_filters( 'fcrm_tour_email', compact( 'subject', 'content' ), $enquiry, $start );
		/* translators: %s: site name */
		self::mail_with_event( $to, $mail['subject'], $mail['content'], FCRM_Settings::get( 'notify_email' ), 'parent-' . $enquiry->id, $start, $end, sprintf( __( 'Tour at %s', 'famly-crm' ), $site ), $where );
	}

	/**
	 * Send a designed email with a calendar file (.ics) attached for one event.
	 */
	private static function mail_with_event( $to, $subject, $content, $reply_to, $uid, $start, $end, $summary, $where, $description = '' ) {
		$esc = function ( $text ) {
			return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\;', '\,', '\n' ), $text );
		};
		$ics = implode(
			"\r\n",
			array_filter(
				array(
					'BEGIN:VCALENDAR',
					'VERSION:2.0',
					'PRODID:-//Famly CRM//EN',
					'METHOD:PUBLISH',
					'BEGIN:VEVENT',
					'UID:fcrm-tour-' . $uid . '-' . $start . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
					'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
					'DTSTART:' . gmdate( 'Ymd\THis\Z', $start ),
					'DTEND:' . gmdate( 'Ymd\THis\Z', $end ),
					'SUMMARY:' . $esc( $summary ),
					$where ? 'LOCATION:' . $esc( $where ) : '',
					$description ? 'DESCRIPTION:' . $esc( $description ) : '',
					'END:VEVENT',
					'END:VCALENDAR',
				)
			)
		) . "\r\n";

		$file = trailingslashit( get_temp_dir() ) . 'nursery-tour-' . wp_generate_password( 10, false ) . '.ics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$attachments = false !== file_put_contents( $file, $ics ) ? array( $file ) : array();
		FCRM_Email::send( $to, $subject, $content, array( 'reply_to' => $reply_to, 'attachments' => $attachments ) );
		if ( $attachments ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * Cancel an enquiry's tour and take it off the calendar.
	 *
	 * @return true|WP_Error
	 */
	public static function cancel( $enquiry ) {
		$d = $enquiry->data;
		if ( ! empty( $d['_tour_event'] ) && ! empty( $d['_tour_calendar'] ) ) {
			$deleted = FCRM_Google::delete_event( $d['_tour_calendar'], $d['_tour_event'], isset( $d['_tour_account'] ) ? $d['_tour_account'] : '' );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		}
		unset( $d['_tour_start'], $d['_tour_event'], $d['_tour_calendar'], $d['_tour_account'] );
		FCRM_DB::update( $enquiry->id, $d );
		FCRM_DB::set_tour( $enquiry->id, null );
		FCRM_DB::add_note( $enquiry->id, __( 'Tour cancelled.', 'famly-crm' ) );
		delete_transient( 'fcrm_tour_busy' );
		return true;
	}

	/**
	 * Email a parent their personal booking link.
	 */
	public static function send_link( $enquiry ) {
		$url = self::url( $enquiry );
		$to  = $enquiry->data['parent1_email'];
		if ( ! $url || ! is_email( $to ) ) {
			return false;
		}
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( 'Book your tour at %s', 'famly-crm' ), $site );
		$content = array(
			'heading'    => __( 'Come and see us', 'famly-crm' ),
			'paragraphs' => array(
				/* translators: %s: parent first name */
				sprintf( __( 'Hi %s,', 'famly-crm' ), $enquiry->data['parent1_first_name'] ),
				__( 'We would love to show you around. Choose a time that suits you.', 'famly-crm' ),
			),
			'button'     => array( __( 'Choose a time', 'famly-crm' ), $url ),
			'after'      => array( __( 'The link is personal to you, so please don\'t share it.', 'famly-crm' ) ),
		);
		$mail = apply_filters( 'fcrm_tour_link_email', compact( 'subject', 'content' ), $enquiry, $url );
		return FCRM_Email::send( $to, $mail['subject'], $mail['content'], array( 'reply_to' => FCRM_Settings::get( 'notify_email' ) ) );
	}

	/* ---------------------------------------------------------------------
	 * The booking page
	 * ------------------------------------------------------------------- */

	public static function shortcode() {
		wp_enqueue_style( 'fcrm-form', FCRM_URL . 'assets/form.css', array(), FCRM_VERSION );
		wp_enqueue_script( 'fcrm-form', FCRM_URL . 'assets/form.js', array(), FCRM_VERSION, true );

		$say = function ( $text, $class = 'fcrm-success' ) {
			return sprintf( '<div id="fcrm-form" class="fcrm fcrm--tour"><p class="%s" role="status">%s</p></div>', esc_attr( $class ), esc_html( $text ) );
		};

		// phpcs:disable WordPress.Security.NonceVerification
		$request = wp_unslash( $_REQUEST );
		$enquiry = FCRM_Form::linked_enquiry( $request );
		$is_new  = ! empty( $_GET['fcrm_new'] );
		// phpcs:enable

		if ( null === $enquiry ) {
			return $say( __( 'To book a tour, please send us an enquiry first. You will then be able to choose a time.', 'famly-crm' ), 'fcrm-alert' );
		}
		if ( false === $enquiry ) {
			return $say( __( 'Sorry, this link is not valid. Please check the link in your email or contact us.', 'famly-crm' ), 'fcrm-alert' );
		}

		$booked = self::upcoming( $enquiry );
		if ( $booked ) {
			/* translators: %s: date and time */
			return $say( sprintf( __( 'Your tour is booked for %s. We have emailed you the details. If you need to change it, please contact us.', 'famly-crm' ), self::format( $booked ) ) );
		}

		$thanks = $is_new ? sprintf( '<p class="fcrm-success" role="status">%s</p>', esc_html( FCRM_Settings::get( 'success_message' ) ) ) : '';
		$slots  = self::enabled() ? self::slots() : new WP_Error( 'fcrm_tours', 'Tour booking is not set up.' );

		if ( is_wp_error( $slots ) || ! $slots ) {
			if ( is_wp_error( $slots ) ) {
				error_log( 'Famly CRM: ' . $slots->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			$text = is_wp_error( $slots )
				? __( 'Online tour booking is not available right now. Please contact us and we will arrange a time with you.', 'famly-crm' )
				: __( 'There are no tour times free in the next few weeks. Please contact us and we will arrange a time with you.', 'famly-crm' );
			return '<div id="fcrm-form" class="fcrm fcrm--tour">' . $thanks . sprintf( '<p class="fcrm-alert" role="status">%s</p></div>', esc_html( $text ) );
		}

		ob_start();
		echo '<div id="fcrm-form" class="fcrm fcrm--tour">' . $thanks; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( ! self::$error && ! empty( $_GET['fcrm_gone'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::$error = __( 'Sorry, the tour time you chose has just been taken. Please choose another.', 'famly-crm' );
		}
		if ( self::$error ) {
			printf( '<p class="fcrm-alert" role="alert">%s</p>', esc_html( self::$error ) );
		}
		?>
		<form class="fcrm-form" method="post" action="#fcrm-form">
			<input type="hidden" name="fcrm_tour" value="1">
			<input type="hidden" name="fcrm_e" value="<?php echo (int) $enquiry->id; ?>">
			<input type="hidden" name="fcrm_k" value="<?php echo esc_attr( FCRM_Form::link_key( $enquiry ) ); ?>">
			<fieldset class="fcrm-group">
				<legend><?php esc_html_e( 'Book a tour', 'famly-crm' ); ?></legend>
				<p class="fcrm-hint">
					<?php
					/* translators: %d: tour length in minutes */
					printf( esc_html__( 'Come and see us. Tours take about %d minutes. Pick a day, then a time.', 'famly-crm' ), (int) self::length() );
					?>
				</p>
				<?php echo self::picker( $slots ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in picker(). ?>
			</fieldset>
			<p class="fcrm-actions"><button type="submit" class="fcrm-submit"><?php esc_html_e( 'Book tour', 'famly-crm' ); ?></button></p>
		</form>
		</div>
		<?php
		return ob_get_clean();
	}
}

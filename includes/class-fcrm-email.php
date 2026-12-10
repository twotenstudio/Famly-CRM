<?php
/**
 * Designed emails.
 *
 * Every email the plugin sends goes through here, so they share one look:
 * the logo on a coloured band, a heading, short paragraphs, a panel of key
 * details and, where there is something to do, one button. A plain-text
 * version is sent alongside for mail programs that do not show HTML.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Email {

	/** @var string|null Plain-text version for the email being sent. */
	private static $alt = null;

	/**
	 * The logo for the top of each email: the one chosen in settings, else the site's own logo.
	 *
	 * @return string URL, or '' when there is none.
	 */
	public static function logo() {
		$logo = trim( (string) FCRM_Settings::get( 'email_logo' ) );
		if ( '' === $logo ) {
			$id   = (int) get_theme_mod( 'custom_logo' );
			$logo = $id ? (string) wp_get_attachment_image_url( $id, 'medium_large' ) : '';
		}
		return esc_url_raw( $logo );
	}

	public static function colours() {
		$header = (string) FCRM_Settings::get( 'email_colour' );
		return apply_filters(
			'fcrm_email_colours',
			array(
				'header'     => preg_match( '/^#[0-9a-f]{6}$/i', $header ) ? $header : '#ffc55f',
				'background' => '#fff6e3',
				'panel'      => '#fff6e3',
				'button'     => '#b5cc8c',
				'ink'        => '#000000',
				'text'       => '#222222',
			)
		);
	}

	/**
	 * Send one email.
	 *
	 * @param string $to      Recipient.
	 * @param string $subject Subject line.
	 * @param array  $content {
	 *     @type string   $heading    Headline.
	 *     @type string[] $paragraphs Text before the details panel.
	 *     @type array    $details    Label => value rows. Empty values are skipped.
	 *     @type array    $button     array( label, url ).
	 *     @type string[] $after      Text after the button.
	 * }
	 * @param array  $options reply_to (email), attachments (file paths).
	 * @return bool
	 */
	public static function send( $to, $subject, $content, $options = array() ) {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( ! empty( $options['reply_to'] ) && is_email( $options['reply_to'] ) ) {
			$headers[] = 'Reply-To: ' . $options['reply_to'];
		}

		self::$alt = self::text( $content );
		add_action( 'phpmailer_init', array( __CLASS__, 'add_plain_text' ) );
		$sent = wp_mail( $to, $subject, self::html( $subject, $content ), $headers, isset( $options['attachments'] ) ? $options['attachments'] : array() );
		remove_action( 'phpmailer_init', array( __CLASS__, 'add_plain_text' ) );
		self::$alt = null;

		return $sent;
	}

	public static function add_plain_text( $phpmailer ) {
		if ( null !== self::$alt ) {
			$phpmailer->AltBody = self::$alt; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		}
	}

	private static function normalise( $content ) {
		$content = wp_parse_args(
			$content,
			array(
				'heading'    => '',
				'paragraphs' => array(),
				'details'    => array(),
				'button'     => array(),
				'after'      => array(),
			)
		);
		$content['details'] = array_filter( (array) $content['details'], 'strlen' );
		return $content;
	}

	/**
	 * The plain-text version.
	 */
	public static function text( $content ) {
		$c     = self::normalise( $content );
		$lines = array_merge( array( $c['heading'], '' ), array_values( (array) $c['paragraphs'] ) );
		if ( $c['details'] ) {
			$lines[] = '';
			foreach ( $c['details'] as $label => $value ) {
				$lines[] = $label . ': ' . $value;
			}
		}
		if ( $c['button'] ) {
			$lines[] = '';
			$lines[] = $c['button'][0] . ':';
			$lines[] = $c['button'][1];
		}
		if ( $c['after'] ) {
			$lines[] = '';
			$lines   = array_merge( $lines, array_values( (array) $c['after'] ) );
		}
		$lines[] = '';
		$lines[] = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		return implode( "\n", $lines );
	}

	/**
	 * The designed version. Tables and inline styles, because that is what
	 * mail programs (Outlook especially) display reliably.
	 */
	public static function html( $subject, $content ) {
		$c    = self::normalise( $content );
		$col  = array_map( 'esc_attr', self::colours() );
		$site = get_bloginfo( 'name' );
		$logo = self::logo();
		$sans = "Arial,Helvetica,sans-serif";
		$serif = "Georgia,'Times New Roman',serif";
		$p    = 'margin:0 0 14px;font:16px/1.55 ' . $sans . ';color:' . $col['text'] . ';';

		$paragraphs = function ( $list ) use ( $p ) {
			$out = '';
			foreach ( (array) $list as $text ) {
				$out .= '<p style="' . $p . '">' . nl2br( esc_html( $text ) ) . '</p>';
			}
			return $out;
		};

		$header = $logo
			? sprintf( '<img src="%s" alt="%s" width="220" style="display:block;width:220px;max-width:70%%;height:auto;border:0;margin:0 auto;">', esc_url( $logo ), esc_attr( $site ) )
			: sprintf( '<span style="font:700 22px/1.2 %s;color:%s;">%s</span>', $serif, $col['ink'], esc_html( $site ) );

		$details = '';
		if ( $c['details'] ) {
			$rows = '';
			$last = count( $c['details'] );
			$i    = 0;
			foreach ( $c['details'] as $label => $value ) {
				$line  = ++$i < $last ? 'border-bottom:1px solid #f0e2c4;' : '';
				$rows .= sprintf(
					'<tr><td style="padding:11px 12px 11px 18px;width:34%%;vertical-align:top;font:700 14px/1.45 %1$s;color:%2$s;%5$s">%3$s</td><td style="padding:11px 18px 11px 0;vertical-align:top;font:15px/1.45 %1$s;color:%6$s;%5$s">%4$s</td></tr>',
					$sans,
					$col['ink'],
					esc_html( $label ),
					nl2br( esc_html( $value ) ),
					$line,
					$col['text']
				);
			}
			$details = sprintf( '<tr><td style="padding:6px 32px 14px;"><table role="presentation" width="100%%" cellpadding="0" cellspacing="0" style="background:%s;border-radius:16px;">%s</table></td></tr>', $col['panel'], $rows );
		}

		$button = '';
		if ( $c['button'] ) {
			$button = sprintf(
				'<tr><td style="padding:10px 32px 22px;"><a href="%1$s" style="display:inline-block;background:%2$s;color:%3$s;border:3px solid %3$s;border-radius:50px;padding:14px 28px 13px;font:700 17px/1 %4$s;text-decoration:none;">%5$s</a></td></tr>',
				esc_url( $c['button'][1] ),
				$col['button'],
				$col['ink'],
				$serif,
				esc_html( $c['button'][0] )
			);
		}

		$after = $c['after'] ? '<tr><td style="padding:0 32px 6px;">' . $paragraphs( $c['after'] ) . '</td></tr>' : '';

		return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:' . $col['background'] . ';">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $col['background'] . ';"><tr><td align="center" style="padding:28px 12px;">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border:2px solid ' . $col['ink'] . ';border-radius:24px;border-collapse:separate;overflow:hidden;">'
			. '<tr><td align="center" style="background:' . $col['header'] . ';padding:24px;border-bottom:2px solid ' . $col['ink'] . ';border-radius:22px 22px 0 0;">' . $header . '</td></tr>'
			. '<tr><td style="padding:34px 32px 6px;"><h1 style="margin:0 0 18px;font:700 27px/1.25 ' . $serif . ';color:' . $col['ink'] . ';">' . esc_html( $c['heading'] ) . '</h1>' . $paragraphs( $c['paragraphs'] ) . '</td></tr>'
			. $details . $button . $after
			. '<tr><td style="padding:8px 32px 30px;"><p style="margin:0;font:700 16px/1.4 ' . $serif . ';color:' . $col['ink'] . ';">' . esc_html( $site ) . '</p></td></tr>'
			. '</table>'
			. '<p style="margin:16px 0 0;font:12px/1.5 ' . $sans . ';color:#6b6455;">' . esc_html( $site ) . ' &middot; <a href="' . esc_url( home_url( '/' ) ) . '" style="color:#6b6455;">' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a></p>'
			. '</td></tr></table></body></html>';
	}

	/**
	 * A sample email, for the preview and "send me a test" in settings.
	 */
	public static function sample() {
		$when = FCRM_Tours::format( ( new DateTimeImmutable( 'next monday 10:30', wp_timezone() ) )->getTimestamp() );
		return array(
			'heading'    => __( 'Your tour is booked', 'famly-crm' ),
			'paragraphs' => array( __( 'Hi Sam,', 'famly-crm' ), __( 'Thank you for booking a tour. We look forward to showing you around.', 'famly-crm' ) ),
			'details'    => array(
				__( 'When', 'famly-crm' )  => $when,
				__( 'Where', 'famly-crm' ) => trim( (string) FCRM_Settings::get( 'tour_location' ) ) ? FCRM_Settings::get( 'tour_location' ) : __( '(your nursery address)', 'famly-crm' ),
			),
			'button'     => array( __( 'Example button', 'famly-crm' ), home_url( '/' ) ),
			'after'      => array( __( 'If you need to change or cancel it, please get in touch.', 'famly-crm' ) ),
		);
	}
}

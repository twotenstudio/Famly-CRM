<?php
/**
 * The field schema.
 *
 * Every column in Famly's child import template is one entry here, in the
 * template's column order. The `header` strings are copied from the template
 * exactly, because Famly matches columns on them.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Fields {

	/**
	 * Groups, in the order they appear on the form and the admin screen.
	 */
	public static function groups() {
		return array(
			'child'     => __( 'About your child', 'famly-crm' ),
			'health'    => __( 'Health and diet', 'famly-crm' ),
			'doctor'    => __( 'Doctor', 'famly-crm' ),
			'parent1'   => __( 'Parent or carer 1', 'famly-crm' ),
			'parent2'   => __( 'Parent or carer 2', 'famly-crm' ),
			'billpayer' => __( 'Bill payer', 'famly-crm' ),
		);
	}

	/**
	 * Every column of Famly's import template, keyed by storage key, in
	 * template order. The export writes all of them so the file matches.
	 *
	 * Flags:
	 *  - required:       required on the public registration form.
	 *  - famly_required: marked (*) in the Famly template.
	 *  - staff:          filled in by nursery staff in the back end, never shown to parents.
	 *  - famly_only:     managed inside Famly (room, bank details, Direct Debit).
	 *                    Not collected here; exported as an empty column.
	 */
	public static function template() {
		static $fields = null;
		if ( null !== $fields ) {
			return $fields;
		}

		$yes_no = array(
			'Yes' => __( 'Yes', 'famly-crm' ),
			'No'  => __( 'No', 'famly-crm' ),
		);

		$condition = apply_filters(
			'fcrm_condition_options',
			array(
				'None'                          => __( 'None', 'famly-crm' ),
				'Diagnosed disability'          => __( 'Diagnosed disability', 'famly-crm' ),
				'Diagnosed disability — severe' => __( 'Diagnosed disability — severe', 'famly-crm' ),
			)
		);

		// Values are what Famly receives; labels are what UK parents see.
		$relation = apply_filters(
			'fcrm_relation_options',
			array(
				'Mom'         => __( 'Mum', 'famly-crm' ),
				'Dad'         => __( 'Dad', 'famly-crm' ),
				'Guardian'    => __( 'Guardian', 'famly-crm' ),
				'Grandparent' => __( 'Grandparent', 'famly-crm' ),
				'Other'       => __( 'Other', 'famly-crm' ),
			)
		);

		$fields = array(
			// Child.
			'child_first_name'       => array( 'header' => 'Child - First Name (*)', 'label' => __( 'First name', 'famly-crm' ), 'type' => 'text', 'group' => 'child', 'required' => true, 'famly_required' => true ),
			'child_last_name'        => array( 'header' => 'Child - Last Name (*)', 'label' => __( 'Last name', 'famly-crm' ), 'type' => 'text', 'group' => 'child', 'required' => true, 'famly_required' => true ),
			'gender'                 => array( 'header' => 'Gender (M/F)', 'label' => __( 'Gender', 'famly-crm' ), 'type' => 'select', 'group' => 'child', 'options' => array( 'M' => __( 'Male', 'famly-crm' ), 'F' => __( 'Female', 'famly-crm' ) ) ),
			'room'                   => array( 'header' => 'Room (*)', 'label' => __( 'Room', 'famly-crm' ), 'type' => 'text', 'group' => 'child', 'famly_only' => true ),
			'birthday'               => array( 'header' => 'Birthday (*)', 'label' => __( 'Date of birth', 'famly-crm' ), 'type' => 'date', 'group' => 'child', 'required' => true, 'famly_required' => true ),
			'nationality'            => array( 'header' => 'Nationality', 'label' => __( 'Nationality', 'famly-crm' ), 'type' => 'text', 'group' => 'child' ),
			'language'               => array( 'header' => 'Language', 'label' => __( 'Main language', 'famly-crm' ), 'type' => 'text', 'group' => 'child' ),
			'home_language'          => array( 'header' => 'Home language', 'label' => __( 'Language spoken at home', 'famly-crm' ), 'type' => 'text', 'group' => 'child' ),
			'external_id'            => array( 'header' => 'External ID', 'label' => __( 'External ID', 'famly-crm' ), 'type' => 'text', 'group' => 'child', 'staff' => true ),
			'birthplace'             => array( 'header' => 'Birthplace', 'label' => __( 'Place of birth', 'famly-crm' ), 'type' => 'text', 'group' => 'child' ),
			'start_date'             => array( 'header' => 'Start Date (*)', 'label' => __( 'Preferred start date', 'famly-crm' ), 'type' => 'date', 'group' => 'child', 'required' => true, 'famly_required' => true ),
			'end_date'               => array( 'header' => 'End Date', 'label' => __( 'End date', 'famly-crm' ), 'type' => 'date', 'group' => 'child', 'staff' => true ),

			// Health.
			'allergies'              => array( 'header' => 'Allergies', 'label' => __( 'Allergies', 'famly-crm' ), 'type' => 'textarea', 'group' => 'health' ),
			'dietary_requirements'   => array( 'header' => 'Dietary requirements', 'label' => __( 'Dietary requirements', 'famly-crm' ), 'type' => 'textarea', 'group' => 'health' ),
			'health_notes'           => array( 'header' => 'Health notes', 'label' => __( 'Health notes', 'famly-crm' ), 'type' => 'textarea', 'group' => 'health' ),
			'cognitive_condition'    => array( 'header' => 'Cognitive condition', 'label' => __( 'Cognitive condition', 'famly-crm' ), 'type' => 'select', 'group' => 'health', 'options' => $condition ),
			'physical_condition'     => array( 'header' => 'Physical condition', 'label' => __( 'Physical condition', 'famly-crm' ), 'type' => 'select', 'group' => 'health', 'options' => $condition ),
			'psychological_condition' => array( 'header' => 'Psychological condition', 'label' => __( 'Psychological condition', 'famly-crm' ), 'type' => 'select', 'group' => 'health', 'options' => $condition ),
			'sensory_condition'      => array( 'header' => 'Sensory condition', 'label' => __( 'Sensory condition', 'famly-crm' ), 'type' => 'select', 'group' => 'health', 'options' => $condition ),

			// Doctor.
			'doctor_name'            => array( 'header' => 'Doctor name', 'label' => __( 'Doctor or surgery name', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
			'doctor_phone'           => array( 'header' => 'Doctor phone', 'label' => __( 'Phone', 'famly-crm' ), 'type' => 'tel', 'group' => 'doctor' ),
			'doctor_street'          => array( 'header' => 'Doctor street', 'label' => __( 'Street', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
			'doctor_city'            => array( 'header' => 'Doctor city', 'label' => __( 'Town or city', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
			'doctor_state'           => array( 'header' => 'Doctor state', 'label' => __( 'County', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
			'doctor_country'         => array( 'header' => 'Doctor country', 'label' => __( 'Country', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
			'doctor_zip'             => array( 'header' => 'Doctor ZIP', 'label' => __( 'Postcode', 'famly-crm' ), 'type' => 'text', 'group' => 'doctor' ),
		);

		foreach ( array( 1, 2 ) as $n ) {
			$g   = 'parent' . $n;
			$h   = 'Parent #' . $n;
			$req = 1 === $n;

			$fields += array(
				"{$g}_first_name"        => array( 'header' => "$h - First Name", 'label' => __( 'First name', 'famly-crm' ), 'type' => 'text', 'group' => $g, 'required' => $req ),
				"{$g}_last_name"         => array( 'header' => "$h - Last Name", 'label' => __( 'Last name', 'famly-crm' ), 'type' => 'text', 'group' => $g, 'required' => $req ),
				"{$g}_relation"          => array( 'header' => "$h - Relation", 'label' => __( 'Relationship to child', 'famly-crm' ), 'type' => 'select', 'group' => $g, 'options' => $relation ),
				"{$g}_email"             => array( 'header' => "$h - Email", 'label' => __( 'Email', 'famly-crm' ), 'type' => 'email', 'group' => $g, 'required' => $req ),
				"{$g}_address"           => array( 'header' => "$h - Address", 'label' => __( 'Address', 'famly-crm' ), 'type' => 'text', 'group' => $g ),
				"{$g}_postcode"          => array( 'header' => "$h - Postcode", 'label' => __( 'Postcode', 'famly-crm' ), 'type' => 'text', 'group' => $g ),
				"{$g}_city"              => array( 'header' => "$h - City", 'label' => __( 'Town or city', 'famly-crm' ), 'type' => 'text', 'group' => $g ),
				"{$g}_work_phone"        => array( 'header' => "$h - Work Phone", 'label' => __( 'Work phone', 'famly-crm' ), 'type' => 'tel', 'group' => $g ),
				"{$g}_phone"             => array( 'header' => "$h - Phone", 'label' => __( 'Mobile phone', 'famly-crm' ), 'type' => 'tel', 'group' => $g, 'required' => $req ),
				"{$g}_lives_with"        => array( 'header' => "Child Lives With $h", 'label' => __( 'Does the child live with this person?', 'famly-crm' ), 'type' => 'select', 'group' => $g, 'options' => $yes_no ),
				"{$g}_emergency_contact" => array( 'header' => "$h - Emergency Contact", 'label' => __( 'Emergency contact?', 'famly-crm' ), 'type' => 'select', 'group' => $g, 'options' => $yes_no ),
			);
		}

		$fields += array(
			'billpayer_name'              => array( 'header' => 'Bill Payer - Name', 'label' => __( 'Full name', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer' ),
			'billpayer_email'             => array( 'header' => 'Bill Payer - Email', 'label' => __( 'Email', 'famly-crm' ), 'type' => 'email', 'group' => 'billpayer' ),
			'billpayer_street'            => array( 'header' => 'Bill Payer - Street Name', 'label' => __( 'Address', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer' ),
			'billpayer_postcode'          => array( 'header' => 'Bill Payer - Postcode', 'label' => __( 'Postcode', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer' ),
			'billpayer_city'              => array( 'header' => 'Bill Payer - City', 'label' => __( 'Town or city', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer' ),
			'billpayer_phone'             => array( 'header' => 'Bill Payer - Phone', 'label' => __( 'Phone', 'famly-crm' ), 'type' => 'tel', 'group' => 'billpayer' ),
			'billpayer_billing_reference' => array( 'header' => 'Bill Payer - Billing Reference', 'label' => __( 'Billing reference', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'staff' => true ),
			'billpayer_note'              => array( 'header' => 'Bill Payer - Note', 'label' => __( 'Bill payer note', 'famly-crm' ), 'type' => 'textarea', 'group' => 'billpayer', 'staff' => true ),
			'billpayer_account_name'      => array( 'header' => 'Bill Payer - Account Name', 'label' => __( 'Name on account', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_account_number'    => array( 'header' => 'Bill Payer - Account Number', 'label' => __( 'Account number', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_sort_code'         => array( 'header' => 'Bill Payer - Sort Code', 'label' => __( 'Sort code', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_iban'              => array( 'header' => 'Bill Payer - IBAN', 'label' => __( 'IBAN', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_bic'               => array( 'header' => 'Bill Payer - BIC', 'label' => __( 'BIC', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_mandate_id'        => array( 'header' => 'Bill Payer - Mandate ID', 'label' => __( 'Mandate ID', 'famly-crm' ), 'type' => 'text', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_signature_date'    => array( 'header' => 'Bill Payer - Signature Date', 'label' => __( 'Mandate signature date', 'famly-crm' ), 'type' => 'date', 'group' => 'billpayer', 'famly_only' => true ),
			'billpayer_direct_debit'      => array( 'header' => 'Bill Payer - Direct Debit', 'label' => __( 'Pay by Direct Debit?', 'famly-crm' ), 'type' => 'select', 'group' => 'billpayer', 'options' => $yes_no, 'famly_only' => true ),
		);

		return $fields;
	}

	/**
	 * The Famly columns this plugin collects: the template minus the ones
	 * that are managed inside Famly.
	 */
	public static function all() {
		return array_filter(
			self::template(),
			function ( $def ) {
				return empty( $def['famly_only'] );
			}
		);
	}

	/**
	 * Enquiry-only questions. These are not in Famly's import template, so
	 * they stay in the CRM and are never written to the Famly CSV.
	 */
	public static function extras() {
		$days = array();
		foreach ( array( 1, 2, 3, 4, 5 ) as $n ) {
			/* translators: %d: number of days */
			$label          = sprintf( _n( '%d day a week', '%d days a week', $n, 'famly-crm' ), $n );
			$days[ $label ] = $label;
		}
		$weekdays = array();
		foreach ( array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday' ) as $day ) {
			$weekdays[ $day ] = $day;
		}
		$funded = FCRM_Settings::lines( 'funded_options' );

		return apply_filters(
			'fcrm_extra_fields',
			array(
				'booking_note'     => array( 'admin_label' => 'Booking note', 'label' => __( 'Booking note', 'famly-crm' ), 'type' => 'textarea', 'group' => 'enquiry' ),
				'funded_childcare' => array( 'admin_label' => 'Funded childcare', 'label' => __( 'Do you qualify for government funded childcare?', 'famly-crm' ), 'type' => 'select', 'group' => 'enquiry', 'options' => array_combine( $funded, $funded ) ),
				'days_per_week'    => array( 'admin_label' => 'Days per week', 'label' => __( 'How many days of the week are you looking for? (Min 2 days for 15 hours and 3 days for 30 hours)', 'famly-crm' ), 'type' => 'checkboxes', 'group' => 'enquiry', 'options' => $days ),
				'preferred_days'   => array( 'admin_label' => 'Preferred days', 'label' => __( 'Preferred days of the week', 'famly-crm' ), 'type' => 'checkboxes', 'group' => 'enquiry', 'options' => $weekdays ),
			)
		);
	}

	/**
	 * Everything an enquiry can hold: the enquiry questions plus every Famly column.
	 */
	public static function stored() {
		return self::extras() + self::all();
	}

	/**
	 * The fields staff see and edit in the back end.
	 *
	 * While the second stage (full registration details) is switched off,
	 * that is only what the enquiry form asks for. Everything else stays in
	 * the Famly CSV as an empty column.
	 */
	public static function admin_fields() {
		$stored = self::stored();
		if ( FCRM_Settings::get( 'full_details' ) ) {
			return $stored;
		}
		$keys = array_keys( self::extras() );
		foreach ( self::enquiry_form() as $section ) {
			$keys = array_merge( $keys, array_keys( $section['fields'] ) );
		}
		return array_intersect_key( $stored, array_flip( $keys ) );
	}

	/**
	 * A plain name for a field, for admin screens and messages.
	 */
	public static function name( $def ) {
		if ( isset( $def['header'] ) ) {
			return rtrim( str_replace( '(*)', '', $def['header'] ) );
		}
		return isset( $def['admin_label'] ) ? $def['admin_label'] : $def['label'];
	}

	/**
	 * The short enquiry form: sections, their fields, and which are required.
	 * Mirrors the Famly enquiry form it replaces.
	 *
	 * @return array[] Each section: title, fields (key => definition).
	 */
	public static function enquiry_form() {
		$stored   = self::stored();
		$sections = array(
			array(
				'title'    => __( 'Child', 'famly-crm' ),
				'fields'   => array( 'child_first_name', 'child_last_name', 'birthday' ),
				'required' => array( 'child_first_name', 'child_last_name', 'birthday' ),
			),
			array(
				'title'    => __( 'Your details', 'famly-crm' ),
				'fields'   => array( 'parent1_first_name', 'parent1_last_name', 'parent1_email', 'parent1_phone' ),
				'required' => array( 'parent1_first_name', 'parent1_last_name', 'parent1_email' ),
			),
			array(
				'title'    => __( 'Enrolment', 'famly-crm' ),
				'fields'   => array( 'start_date', 'booking_note', 'funded_childcare', 'days_per_week', 'preferred_days' ),
				'required' => array( 'start_date', 'days_per_week', 'preferred_days' ),
			),
		);

		foreach ( $sections as &$section ) {
			$fields = array();
			foreach ( $section['fields'] as $key ) {
				$def             = $stored[ $key ];
				$def['required'] = in_array( $key, $section['required'], true );
				$fields[ $key ]  = $def;
			}
			$section['fields'] = $fields;
		}
		unset( $section );

		$labels = array(
			'birthday'      => __( 'Date of birth', 'famly-crm' ),
			'parent1_email' => __( 'Email', 'famly-crm' ),
			'parent1_phone' => __( 'Mobile number', 'famly-crm' ),
			'start_date'    => __( 'Desired starting date', 'famly-crm' ),
		);
		foreach ( $sections as &$section ) {
			foreach ( $labels as $key => $label ) {
				if ( isset( $section['fields'][ $key ] ) ) {
					$section['fields'][ $key ]['label'] = $label;
				}
			}
		}
		unset( $section );

		return apply_filters( 'fcrm_enquiry_form', $sections );
	}

	/**
	 * Fields shown on the full registration form.
	 */
	public static function public_fields() {
		return array_filter(
			self::all(),
			function ( $def ) {
				return empty( $def['staff'] );
			}
		);
	}

	/**
	 * Clean one submitted value according to its field type.
	 */
	public static function sanitize( $def, $raw ) {
		if ( 'checkboxes' === $def['type'] ) {
			// Stored as "Monday, Tuesday", keeping only real options, in option order.
			$raw = is_array( $raw ) ? array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) : array_map( 'trim', explode( ',', is_scalar( $raw ) ? (string) $raw : '' ) );
			return implode( ', ', array_values( array_intersect( array_keys( $def['options'] ), $raw ) ) );
		}
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$raw = (string) $raw;

		switch ( $def['type'] ) {
			case 'textarea':
				return mb_substr( sanitize_textarea_field( $raw ), 0, 2000 );
			case 'email':
				return sanitize_email( $raw );
			default:
				return mb_substr( sanitize_text_field( $raw ), 0, 200 );
		}
	}

	/**
	 * Pull the known fields out of a submitted array and clean them.
	 *
	 * @param array $input   Unslashed input, keyed by field key.
	 * @param array $allowed Field definitions the submitter may set.
	 */
	public static function sanitize_all( $input, $allowed ) {
		$clean = array();
		foreach ( $allowed as $key => $def ) {
			$clean[ $key ] = isset( $input[ $key ] ) ? self::sanitize( $def, $input[ $key ] ) : '';
		}

		return $clean;
	}

	/**
	 * Validate cleaned data.
	 *
	 * @param array    $data     Cleaned data.
	 * @param array    $fields   Field definitions to check.
	 * @param string[] $required Keys that must not be empty.
	 * @return array Field key => error message.
	 */
	public static function validate( $data, $fields, $required ) {
		$errors = array();

		foreach ( $fields as $key => $def ) {
			$value = isset( $data[ $key ] ) ? $data[ $key ] : '';

			if ( '' === $value ) {
				if ( in_array( $key, $required, true ) ) {
					$errors[ $key ] = 'checkboxes' === $def['type'] ? __( 'Please choose at least one.', 'famly-crm' ) : __( 'This field is required.', 'famly-crm' );
				}
				continue;
			}

			switch ( $def['type'] ) {
				case 'email':
					if ( ! is_email( $value ) ) {
						$errors[ $key ] = __( 'Enter a valid email address.', 'famly-crm' );
					}
					break;
				case 'date':
					if ( ! self::is_date( $value ) ) {
						$errors[ $key ] = __( 'Enter a valid date.', 'famly-crm' );
					}
					break;
				case 'select':
					if ( ! isset( $def['options'][ $value ] ) ) {
						$errors[ $key ] = __( 'Choose one of the options.', 'famly-crm' );
					}
					break;
				case 'tel':
					if ( ! preg_match( '/^\+?[0-9 ()\-.]{5,25}$/', $value ) ) {
						$errors[ $key ] = __( 'Enter a valid phone number.', 'famly-crm' );
					}
					break;
			}
		}

		return $errors;
	}

	/**
	 * Whether a string is a real Y-m-d date.
	 */
	public static function is_date( $value ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * Render the input element for a field (no label or wrapper).
	 */
	public static function render_input( $key, $def, $value, $required = false ) {
		$id   = 'fcrm-' . str_replace( '_', '-', $key );
		$name = 'fcrm[' . $key . ']';
		$req  = $required ? ' required' : '';

		switch ( $def['type'] ) {
			case 'checkboxes':
				$chosen = array_map( 'trim', explode( ',', (string) $value ) );
				$html   = sprintf( '<div class="fcrm-choices" role="group" aria-labelledby="%s-label">', esc_attr( $id ) );
				$i      = 0;
				foreach ( $def['options'] as $opt_value => $opt_label ) {
					$html .= sprintf(
						'<span class="fcrm-choice"><input type="checkbox" id="%1$s-%2$d" name="%3$s[]" value="%4$s"%5$s><label for="%1$s-%2$d">%6$s</label></span>',
						esc_attr( $id ),
						++$i,
						esc_attr( $name ),
						esc_attr( $opt_value ),
						checked( in_array( (string) $opt_value, $chosen, true ), true, false ),
						esc_html( $opt_label )
					);
				}
				return $html . '</div>';

			case 'textarea':
				return sprintf( '<textarea id="%s" name="%s" rows="3" maxlength="2000"%s>%s</textarea>', esc_attr( $id ), esc_attr( $name ), $req, esc_textarea( $value ) );

			case 'select':
				$html = sprintf( '<select id="%s" name="%s"%s><option value="">%s</option>', esc_attr( $id ), esc_attr( $name ), $req, esc_html__( 'Please choose…', 'famly-crm' ) );
				foreach ( $def['options'] as $opt_value => $opt_label ) {
					$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $opt_value ), selected( (string) $opt_value, (string) $value, false ), esc_html( $opt_label ) );
				}
				return $html . '</select>';

			default:
				$type = in_array( $def['type'], array( 'email', 'tel', 'date' ), true ) ? $def['type'] : 'text';
				$hint = 'tel' === $type ? ' placeholder="+44 7123 456 789"' : '';
				return sprintf( '<input type="%s" id="%s" name="%s" value="%s" maxlength="200" class="regular-text"%s%s>', esc_attr( $type ), esc_attr( $id ), esc_attr( $name ), esc_attr( $value ), $hint, $req );
		}
	}
}

<?php
/**
 * Plugin Name:       Famly CRM
 * Description:       Captures nursery enquiries, lets parents book a tour against Google Calendar, tracks each enquiry through a simple pipeline, and exports selected enquiries as a Famly-ready CSV.
 * Version:           1.6.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            TwoTen Studio
 * Author URI:        https://twotenstudio.co.uk
 * License:           GPL-2.0-or-later
 * Update URI:        https://github.com/twotenstudio/Famly-CRM
 * Text Domain:       famly-crm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FCRM_VERSION', '1.6.0' );
define( 'FCRM_DB_VERSION', '4' );
define( 'FCRM_FILE', __FILE__ );
define( 'FCRM_DIR', plugin_dir_path( __FILE__ ) );
define( 'FCRM_URL', plugin_dir_url( __FILE__ ) );

require_once FCRM_DIR . 'includes/class-fcrm-fields.php';
require_once FCRM_DIR . 'includes/class-fcrm-crypto.php';
require_once FCRM_DIR . 'includes/class-fcrm-db.php';
require_once FCRM_DIR . 'includes/class-fcrm-export.php';
require_once FCRM_DIR . 'includes/class-fcrm-settings.php';
require_once FCRM_DIR . 'includes/class-fcrm-form.php';
require_once FCRM_DIR . 'includes/class-fcrm-email.php';
require_once FCRM_DIR . 'includes/class-fcrm-google.php';
require_once FCRM_DIR . 'includes/class-fcrm-tours.php';
require_once FCRM_DIR . 'includes/class-fcrm-privacy.php';
require_once FCRM_DIR . 'includes/class-fcrm-updater.php';

register_activation_hook( __FILE__, array( 'FCRM_DB', 'install' ) );

/**
 * Capability needed to see and manage enquiries.
 *
 * Enquiries hold children's health details, so this defaults
 * to administrators only. Use the filter to open it to another role.
 */
function fcrm_capability() {
	return apply_filters( 'fcrm_capability', 'manage_options' );
}

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'fcrm_db_version' ) !== FCRM_DB_VERSION ) {
			FCRM_DB::install();
		}

		FCRM_Form::init();
		FCRM_Tours::init();
		FCRM_Privacy::init();
		FCRM_Updater::init();

		if ( is_admin() ) {
			require_once FCRM_DIR . 'includes/class-fcrm-admin.php';
			FCRM_Admin::init();
		}
	}
);

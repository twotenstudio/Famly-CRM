<?php
/**
 * Self-updates from the plugin's GitHub repository.
 *
 * How it works: the site reads the `Version:` header of famly-crm.php on the
 * repo's release branch. When that is higher than the installed version,
 * WordPress offers (and, if auto-updates are on, installs) a zip of that
 * branch. So to ship an update: bump the version in famly-crm.php and push.
 *
 * A private repo needs a GitHub token with read access to it, set either in
 * Enquiries > Settings or as FCRM_GITHUB_TOKEN in wp-config.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Updater {

	const REPO      = 'twotenstudio/Famly-CRM';
	const CACHE_KEY = 'fcrm_remote_version';

	public static function init() {
		// "github.com" is the host of the Update URI in the plugin header.
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'http_request_args', array( __CLASS__, 'authorise' ), 10, 2 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ) );
	}

	private static function basename() {
		return plugin_basename( FCRM_FILE );
	}

	private static function branch() {
		return apply_filters( 'fcrm_update_branch', 'main' );
	}

	private static function api( $path ) {
		return 'https://api.github.com/repos/' . self::REPO . '/' . $path;
	}

	public static function token() {
		if ( defined( 'FCRM_GITHUB_TOKEN' ) && FCRM_GITHUB_TOKEN ) {
			return FCRM_GITHUB_TOKEN;
		}
		return (string) FCRM_Settings::get( 'github_token' );
	}

	/**
	 * Send the token with requests to this repo's API, and nowhere else.
	 */
	public static function authorise( $args, $url ) {
		$token = self::token();
		if ( $token && 0 === strpos( $url, self::api( '' ) ) ) {
			$args['headers']                  = isset( $args['headers'] ) ? (array) $args['headers'] : array();
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		return $args;
	}

	/**
	 * The version on the release branch.
	 *
	 * @param bool $force Skip the cache.
	 * @return string|WP_Error
	 */
	public static function remote_version( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return isset( $cached['error'] ) ? new WP_Error( 'fcrm_update', $cached['error'] ) : $cached['version'];
			}
		}

		$response = wp_remote_get(
			self::api( 'contents/famly-crm.php?ref=' . rawurlencode( self::branch() ) ),
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'               => 'application/vnd.github.raw+json',
					'X-GitHub-Api-Version' => '2022-11-28',
				),
			)
		);

		$error = '';
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} elseif ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$code  = wp_remote_retrieve_response_code( $response );
			$error = in_array( $code, array( 401, 403, 404 ), true )
				? __( 'GitHub would not let this site read the repository. If the repository is private, add a GitHub token with read access in the settings below.', 'famly-crm' )
				/* translators: %d: HTTP status code */
				: sprintf( __( 'GitHub answered with an error (HTTP %d).', 'famly-crm' ), $code );
		} elseif ( ! preg_match( '/^[ \t\/*#@]*Version:\s*([0-9][0-9A-Za-z.\-]*)/mi', wp_remote_retrieve_body( $response ), $m ) ) {
			$error = __( 'Could not find a version number in the repository.', 'famly-crm' );
		}

		if ( $error ) {
			// Remember failures briefly so a GitHub outage does not slow every admin page.
			set_site_transient( self::CACHE_KEY, array( 'error' => $error ), 15 * MINUTE_IN_SECONDS );
			return new WP_Error( 'fcrm_update', $error );
		}

		set_site_transient( self::CACHE_KEY, array( 'version' => $m[1] ), 6 * HOUR_IN_SECONDS );
		return $m[1];
	}

	/**
	 * Answer WordPress's "is there an update for this plugin?" question.
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( self::basename() !== $plugin_file ) {
			return $update;
		}

		$remote = self::remote_version();
		if ( is_wp_error( $remote ) ) {
			return $update;
		}

		return array(
			'id'      => 'https://github.com/' . self::REPO,
			'slug'    => dirname( self::basename() ),
			'version' => $remote,
			'url'     => 'https://github.com/' . self::REPO,
			'package' => self::api( 'zipball/' . rawurlencode( self::branch() ) ),
		);
	}

	/**
	 * GitHub's zip unpacks to "owner-repo-<commit>". Rename it to the folder
	 * the plugin already lives in, or WordPress would install a second copy.
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;

		if ( is_wp_error( $source ) || empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}

		$wanted = trailingslashit( $remote_source ) . dirname( self::basename() );
		if ( untrailingslashit( $source ) === $wanted ) {
			return $source;
		}
		if ( ! $wp_filesystem->move( untrailingslashit( $source ), $wanted, true ) ) {
			return new WP_Error( 'fcrm_update', __( 'Could not prepare the Famly CRM update.', 'famly-crm' ) );
		}
		return trailingslashit( $wanted );
	}

	/**
	 * Install updates without anyone clicking, unless switched off in settings.
	 */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin ) {
			return (bool) FCRM_Settings::get( 'auto_update' );
		}
		return $update;
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * The "Check for updates" button: ask GitHub now and refresh WordPress's
	 * own update list so the result shows on the Plugins screen too.
	 *
	 * @return string|WP_Error The version on GitHub.
	 */
	public static function check_now() {
		$remote = self::remote_version( true );
		if ( ! is_wp_error( $remote ) ) {
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
		}
		return $remote;
	}

	/**
	 * Link that installs the pending update.
	 */
	public static function update_url() {
		return wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( self::basename() ) ), 'upgrade-plugin_' . self::basename() );
	}
}

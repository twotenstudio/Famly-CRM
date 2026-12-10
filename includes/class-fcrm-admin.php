<?php
/**
 * Back-end screens: the enquiry list, the single enquiry, and settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Admin {

	/** @var FCRM_List_Table */
	private static $table;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_fcrm_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_fcrm_export', array( __CLASS__, 'export_one' ) );
		add_action( 'admin_post_fcrm_delete', array( __CLASS__, 'delete_one' ) );
		add_action( 'admin_post_fcrm_send_link', array( __CLASS__, 'send_link' ) );
		add_action( 'admin_post_fcrm_send_tour_link', array( __CLASS__, 'send_tour_link' ) );
		add_action( 'admin_post_fcrm_cancel_tour', array( __CLASS__, 'cancel_tour' ) );
		add_action( 'admin_post_fcrm_test_google', array( __CLASS__, 'test_google' ) );
		add_action( 'admin_post_fcrm_email_preview', array( __CLASS__, 'email_preview' ) );
		add_action( 'admin_post_fcrm_email_test', array( __CLASS__, 'email_test' ) );
		add_action( 'admin_post_fcrm_google_connect', array( __CLASS__, 'google_connect' ) );
		add_action( 'admin_post_fcrm_google_disconnect', array( __CLASS__, 'google_disconnect' ) );
		// Starting and finishing a sign-in also work without a WordPress login,
		// so a calendar owner who has no account here can use a link sent to them.
		foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $hook ) {
			add_action( $hook . 'fcrm_google_start', array( __CLASS__, 'google_start' ) );
			add_action( $hook . 'fcrm_google_callback', array( __CLASS__, 'google_callback' ) );
		}
		add_action( 'admin_post_fcrm_check_updates', array( __CLASS__, 'check_updates' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FCRM_FILE ), array( __CLASS__, 'plugin_links' ) );
	}

	private static function list_url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=fcrm-enquiries' ) );
	}

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( fcrm_capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'famly-crm' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Queue a message for the current user's next Famly CRM screen.
	 * $message may contain safe HTML (links); it is passed through wp_kses_post.
	 */
	private static function notice( $message, $type = 'success' ) {
		set_transient( 'fcrm_notice_' . get_current_user_id(), compact( 'message', 'type' ), 60 );
	}

	private static function show_notice() {
		if ( FCRM_Settings::get( 'spam_off' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Spam protection on the enquiry forms is switched off for testing.', 'famly-crm' ),
				esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ),
				esc_html__( 'Switch it back on', 'famly-crm' )
			);
		}
		foreach ( FCRM_Google::accounts() as $account ) {
			if ( ! empty( $account['broken'] ) ) {
				printf(
					'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
					/* translators: %s: email address */
					esc_html( sprintf( __( 'Parents cannot book tours online: the Google Calendar for %s needs to sign in again.', 'famly-crm' ), $account['email'] ) ),
					esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ),
					esc_html__( 'Open settings', 'famly-crm' )
				);
			}
		}
		$key    = 'fcrm_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice['type'] ), wp_kses_post( $notice['message'] ) );
		}
	}

	public static function menu() {
		$counts = FCRM_DB::counts();
		$new    = isset( $counts['new'] ) ? $counts['new'] : 0;
		$bubble = $new ? sprintf( ' <span class="awaiting-mod">%d</span>', $new ) : '';

		$hook = add_menu_page( __( 'Enquiries', 'famly-crm' ), __( 'Enquiries', 'famly-crm' ) . $bubble, fcrm_capability(), 'fcrm-enquiries', array( __CLASS__, 'page' ), 'dashicons-groups', 26 );
		add_submenu_page( 'fcrm-enquiries', __( 'Enquiries', 'famly-crm' ), __( 'All enquiries', 'famly-crm' ), fcrm_capability(), 'fcrm-enquiries', array( __CLASS__, 'page' ) );
		add_submenu_page( 'fcrm-enquiries', __( 'Famly CRM settings', 'famly-crm' ), __( 'Settings', 'famly-crm' ), fcrm_capability(), 'fcrm-settings', array( __CLASS__, 'settings_page' ) );

		add_action( 'load-' . $hook, array( __CLASS__, 'load_list' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'fcrm-' ) ) {
			return;
		}
		wp_enqueue_style( 'fcrm-admin', FCRM_URL . 'assets/admin.css', array(), FCRM_VERSION );
		if ( false !== strpos( $hook, 'fcrm-settings' ) ) {
			wp_enqueue_media();
			wp_add_inline_script(
				'media-editor',
				"jQuery(function(){var frame;jQuery('#fcrm-email-logo-pick').on('click',function(){if(!frame){frame=wp.media({title:'Email logo',library:{type:'image'},multiple:false});frame.on('select',function(){jQuery('#fcrm-email-logo').val(frame.state().get('selection').first().toJSON().url);});}frame.open();});});"
			);
		}
		wp_add_inline_script(
			'common',
			"document.addEventListener('click',function(e){var a=e.target.closest('.fcrm-confirm');if(a&&!window.confirm(a.getAttribute('data-confirm'))){e.preventDefault();}});"
		);
	}

	public static function plugin_links( $links ) {
		$links[] = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ), esc_html__( 'Settings', 'famly-crm' ) );
		$links[] = sprintf( '<a href="%s">%s</a>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_check_updates' ), 'fcrm_check_updates' ) ), esc_html__( 'Check for updates', 'famly-crm' ) );
		return $links;
	}

	/* ---------------------------------------------------------------------
	 * List screen
	 * ------------------------------------------------------------------- */

	/**
	 * Runs before any output on the list screen, so bulk actions can send a
	 * file download or redirect.
	 */
	public static function load_list() {
		require_once FCRM_DIR . 'includes/class-fcrm-list-table.php';
		self::$table = new FCRM_List_Table();

		$action = self::$table->current_action();
		if ( ! $action || 'edit' === $action ) {
			return;
		}

		check_admin_referer( 'bulk-enquiries' );
		$ids = isset( $_POST['enquiry'] ) ? array_map( 'intval', (array) $_POST['enquiry'] ) : array();

		if ( $ids ) {
			if ( 'export' === $action ) {
				self::export( $ids ); // Exits on success.
			} elseif ( 'delete' === $action ) {
				FCRM_DB::delete( $ids );
				/* translators: %d: number of enquiries */
				self::notice( sprintf( _n( '%d enquiry deleted.', '%d enquiries deleted.', count( $ids ), 'famly-crm' ), count( $ids ) ) );
			} elseif ( 0 === strpos( $action, 'status_' ) ) {
				FCRM_DB::set_status( $ids, substr( $action, 7 ) );
				/* translators: %d: number of enquiries */
				self::notice( sprintf( _n( '%d enquiry moved.', '%d enquiries moved.', count( $ids ), 'famly-crm' ), count( $ids ) ) );
			}
		} else {
			self::notice( __( 'Tick at least one enquiry first.', 'famly-crm' ), 'warning' );
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::list_url() );
		exit;
	}

	/**
	 * Download the Famly CSV for the given enquiries, or queue a notice
	 * explaining what is missing and return.
	 */
	private static function export( $ids ) {
		$enquiries = FCRM_DB::get_many( $ids );
		$problems  = array();

		foreach ( $enquiries as $enquiry ) {
			$name = trim( $enquiry->data['child_first_name'] . ' ' . $enquiry->data['child_last_name'] );
			$link = sprintf( '<a href="%s">%s</a>', esc_url( self::list_url( array( 'action' => 'edit', 'id' => $enquiry->id ) ) ), esc_html( $name ? $name : '#' . $enquiry->id ) );

			if ( $enquiry->unreadable ) {
				$problems[] = $link . ': ' . esc_html__( 'cannot be decrypted', 'famly-crm' );
				continue;
			}
			$missing = FCRM_Export::missing_required( $enquiry->data );
			if ( $missing ) {
				$problems[] = $link . ': ' . esc_html( implode( ', ', $missing ) );
			}
		}

		if ( ! $enquiries ) {
			self::notice( __( 'Nothing to export.', 'famly-crm' ), 'warning' );
			return;
		}
		if ( $problems ) {
			self::notice( esc_html__( 'Nothing was downloaded. Famly will reject the file until these required details are filled in:', 'famly-crm' ) . '<br>' . implode( '<br>', $problems ), 'error' );
			return;
		}

		FCRM_Export::download( $enquiries );
	}

	public static function export_one() {
		self::guard( 'fcrm_export' );
		self::export( array( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::list_url() );
		exit;
	}

	public static function delete_one() {
		self::guard( 'fcrm_delete' );
		FCRM_DB::delete( array( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 ) );
		self::notice( __( 'Enquiry deleted.', 'famly-crm' ) );
		wp_safe_redirect( self::list_url() );
		exit;
	}

	public static function send_link() {
		self::guard( 'fcrm_send_link' );
		$id      = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		$enquiry = FCRM_DB::get( $id );

		if ( $enquiry && ! $enquiry->unreadable && FCRM_Form::send_registration_link( $enquiry ) ) {
			/* translators: %s: email address */
			FCRM_DB::add_note( $id, sprintf( __( 'Registration link emailed to %s.', 'famly-crm' ), $enquiry->data['parent1_email'] ) );
			/* translators: %s: email address */
			self::notice( sprintf( esc_html__( 'Link emailed to %s.', 'famly-crm' ), esc_html( $enquiry->data['parent1_email'] ) ) );
		} else {
			self::notice( __( 'The email could not be sent. Copy the link and send it yourself.', 'famly-crm' ), 'error' );
		}

		wp_safe_redirect( self::list_url( array( 'action' => 'edit', 'id' => $id ) ) );
		exit;
	}

	public static function send_tour_link() {
		self::guard( 'fcrm_send_tour_link' );
		$id      = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		$enquiry = FCRM_DB::get( $id );

		if ( $enquiry && ! $enquiry->unreadable && FCRM_Tours::send_link( $enquiry ) ) {
			/* translators: %s: email address */
			FCRM_DB::add_note( $id, sprintf( __( 'Tour booking link emailed to %s.', 'famly-crm' ), $enquiry->data['parent1_email'] ) );
			/* translators: %s: email address */
			self::notice( sprintf( esc_html__( 'Link emailed to %s.', 'famly-crm' ), esc_html( $enquiry->data['parent1_email'] ) ) );
		} else {
			self::notice( __( 'The email could not be sent. Copy the link and send it yourself.', 'famly-crm' ), 'error' );
		}

		wp_safe_redirect( self::list_url( array( 'action' => 'edit', 'id' => $id ) ) );
		exit;
	}

	public static function cancel_tour() {
		self::guard( 'fcrm_cancel_tour' );
		$id      = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		$enquiry = FCRM_DB::get( $id );
		$result  = $enquiry && ! $enquiry->unreadable ? FCRM_Tours::cancel( $enquiry ) : new WP_Error( 'fcrm', __( 'Enquiry not found.', 'famly-crm' ) );

		if ( is_wp_error( $result ) ) {
			self::notice( esc_html__( 'The tour was not cancelled.', 'famly-crm' ) . ' ' . esc_html( $result->get_error_message() ), 'error' );
		} else {
			self::notice( __( 'Tour cancelled and removed from the calendar. Remember to let the parent know.', 'famly-crm' ) );
		}

		wp_safe_redirect( self::list_url( array( 'action' => 'edit', 'id' => $id ) ) );
		exit;
	}

	/**
	 * "Connect a calendar" and "Get a link to send": both start a one-use connection.
	 */
	public static function google_connect() {
		self::guard( 'fcrm_google_connect' );
		$link = FCRM_Google::connect_link();

		if ( is_wp_error( $link ) ) {
			self::notice( esc_html( $link->get_error_message() ), 'error' );
		} elseif ( empty( $_GET['share'] ) ) {
			wp_redirect( $link ); // phpcs:ignore WordPress.Security.SafeRedirect -- our own admin-post URL.
			exit;
		} else {
			self::notice(
				esc_html__( 'Send this link to the calendar\'s owner. They sign in with Google and approve access; they do not need a login here. It works once and expires in 7 days.', 'famly-crm' )
				. '<br><code>' . esc_html( $link ) . '</code>',
				'info'
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
		exit;
	}

	/**
	 * Send whoever opened a connection link on to Google's sign-in.
	 */
	public static function google_start() {
		$state = isset( $_GET['state'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security
		$url   = FCRM_Google::auth_url( $state );
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ), esc_html__( 'Connect Google Calendar', 'famly-crm' ), array( 'response' => 400 ) );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- Google's sign-in.
		exit;
	}

	/**
	 * Google sends the person back here after they approve (or refuse).
	 */
	public static function google_callback() {
		// phpcs:disable WordPress.Security.NonceVerification -- checked against the one-use state value.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		if ( $error || ! $code ) {
			$result = new WP_Error( 'fcrm_google', 'access_denied' === $error ? __( 'Not connected: access was not approved on Google\'s screen.', 'famly-crm' ) : __( 'Not connected: Google did not complete the sign-in.', 'famly-crm' ) );
		} else {
			$result = FCRM_Google::finish_connect( $state, $code );
		}

		/* translators: %s: email address */
		$message = is_wp_error( $result ) ? $result->get_error_message() : sprintf( __( 'Connected the calendar for %s.', 'famly-crm' ), $result );

		if ( current_user_can( fcrm_capability() ) ) {
			self::notice( esc_html( $message ), is_wp_error( $result ) ? 'error' : 'success' );
			wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
			exit;
		}
		wp_die(
			'<p>' . esc_html( $message ) . '</p>' . ( is_wp_error( $result ) ? '' : '<p>' . esc_html__( 'You can close this window.', 'famly-crm' ) . '</p>' ),
			esc_html__( 'Connect Google Calendar', 'famly-crm' ),
			array( 'response' => is_wp_error( $result ) ? 400 : 200 )
		);
	}

	public static function google_disconnect() {
		self::guard( 'fcrm_google_disconnect' );
		$email = isset( $_GET['email'] ) ? sanitize_email( wp_unslash( $_GET['email'] ) ) : '';
		FCRM_Google::disconnect( $email );
		/* translators: %s: email address */
		self::notice( sprintf( esc_html__( 'Disconnected %s.', 'famly-crm' ), esc_html( $email ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
		exit;
	}

	/**
	 * Show the sample email in the browser, with the saved logo and colour.
	 */
	public static function email_preview() {
		self::guard( 'fcrm_email_preview' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		echo FCRM_Email::html( __( 'Email preview', 'famly-crm' ), FCRM_Email::sample() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in html().
		exit;
	}

	public static function email_test() {
		self::guard( 'fcrm_email_test' );
		$to   = wp_get_current_user()->user_email;
		$sent = FCRM_Email::send( $to, __( 'Famly CRM test email', 'famly-crm' ), FCRM_Email::sample() );
		if ( $sent ) {
			/* translators: %s: email address */
			self::notice( sprintf( esc_html__( 'Test email sent to %s. Check spam if it does not arrive.', 'famly-crm' ), esc_html( $to ) ) );
		} else {
			self::notice( __( 'The site could not send the test email. Its mail setup needs checking.', 'famly-crm' ), 'error' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
		exit;
	}

	public static function test_google() {
		self::guard( 'fcrm_test_google' );
		FCRM_Google::forget_token();
		$slots = FCRM_Tours::slots( true );

		if ( is_wp_error( $slots ) ) {
			self::notice( esc_html__( 'Google Calendar is not connected.', 'famly-crm' ) . ' ' . esc_html( $slots->get_error_message() ), 'error' );
		} elseif ( $slots ) {
			/* translators: 1: number of free times, 2: date and time of the first one */
			self::notice( sprintf( esc_html__( 'Connected. %1$d tour times are free at the moment; the first is %2$s.', 'famly-crm' ), count( $slots ), esc_html( FCRM_Tours::format( $slots[0] ) ) ) );
		} else {
			self::notice( __( 'Connected, but no tour times are free with the current hours and calendar.', 'famly-crm' ), 'warning' );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
		exit;
	}

	public static function page() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['action'] ) && 'edit' === $_GET['action'] ) {
			self::edit_page( isset( $_GET['id'] ) ? (int) $_GET['id'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		self::$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Enquiries', 'famly-crm' ); ?></h1>
			<a href="<?php echo esc_url( self::list_url( array( 'action' => 'edit' ) ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add enquiry', 'famly-crm' ); ?></a>
			<hr class="wp-header-end">
			<?php self::show_notice(); ?>
			<p class="description"><?php esc_html_e( 'Tick the enquiries you want, choose "Download Famly CSV" and press Apply, then upload the file in Famly. Room and bank details are left blank for you to set in Famly.', 'famly-crm' ); ?></p>
			<?php
			$site_counts = FCRM_DB::site_counts();
			if ( array_filter( array_keys( $site_counts ), 'strlen' ) ) {
				// phpcs:disable WordPress.Security.NonceVerification
				$now    = isset( $_GET['site'] ) ? sanitize_key( $_GET['site'] ) : '';
				$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
				// phpcs:enable
				$link = function ( $slug, $label, $count ) use ( $now, $status ) {
					$url = self::list_url( array_filter( array( 'site' => $slug, 'status' => $status ) ) );
					return sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $now === $slug ? ' class="current"' : '', esc_html( $label ), $count );
				};
				$links = array( $link( '', __( 'All nurseries', 'famly-crm' ), array_sum( $site_counts ) ) );
				foreach ( $site_counts as $slug => $count ) {
					if ( '' !== $slug ) {
						$links[] = $link( $slug, FCRM_Settings::site_name( $slug ), $count );
					}
				}
				echo '<ul class="subsubsub fcrm-sites"><li>' . implode( ' |</li><li>', $links ) . '</li></ul><div class="clear"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
			}
			self::$table->views();
			?>
			<form method="get">
				<input type="hidden" name="page" value="fcrm-enquiries">
				<?php self::$table->search_box( __( 'Search enquiries', 'famly-crm' ), 'fcrm-search' ); ?>
			</form>
			<form method="post">
				<?php self::$table->display(); ?>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Single enquiry
	 * ------------------------------------------------------------------- */

	private static function admin_groups() {
		return array(
			'enquiry'   => __( 'Enquiry', 'famly-crm' ),
			'child'     => __( 'Child', 'famly-crm' ),
			'health'    => __( 'Health and diet', 'famly-crm' ),
			'doctor'    => __( 'Doctor', 'famly-crm' ),
			'parent1'   => __( 'Parent / carer 1', 'famly-crm' ),
			'parent2'   => __( 'Parent / carer 2', 'famly-crm' ),
			'billpayer' => __( 'Bill payer', 'famly-crm' ),
		);
	}

	private static function edit_page( $id ) {
		$enquiry = $id ? FCRM_DB::get( $id ) : null;

		echo '<div class="wrap fcrm-edit">';

		if ( $id && ! $enquiry ) {
			printf( '<h1>%s</h1><p><a href="%s">%s</a></p></div>', esc_html__( 'Enquiry not found', 'famly-crm' ), esc_url( self::list_url() ), esc_html__( 'Back to enquiries', 'famly-crm' ) );
			return;
		}

		$data   = $enquiry ? $enquiry->data : array_fill_keys( array_keys( FCRM_Fields::stored() ), '' );
		$status = $enquiry ? $enquiry->status : 'new';
		$title  = $enquiry ? trim( $data['child_first_name'] . ' ' . $data['child_last_name'] ) : __( 'Add enquiry', 'famly-crm' );

		printf( '<h1 class="wp-heading-inline">%s</h1> <a href="%s" class="page-title-action">%s</a><hr class="wp-header-end">', esc_html( $title ), esc_url( self::list_url() ), esc_html__( 'Back to enquiries', 'famly-crm' ) );
		self::show_notice();

		if ( $enquiry && $enquiry->unreadable ) {
			printf( '<div class="notice notice-error"><p>%s</p></div></div>', esc_html__( 'This enquiry cannot be decrypted. The site\'s security keys (or FCRM_ENCRYPTION_KEY) have changed since it was saved. Restore the previous key in wp-config.php to read it.', 'famly-crm' ) );
			return;
		}

		$missing = $enquiry ? FCRM_Export::missing_required( $data ) : array();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fcrm_save">
			<input type="hidden" name="id" value="<?php echo (int) $id; ?>">
			<?php wp_nonce_field( 'fcrm_save' ); ?>

			<div class="fcrm-columns">
				<div class="fcrm-main">
					<?php $admin_fields = FCRM_Fields::admin_fields(); ?>
					<?php foreach ( self::admin_groups() as $group => $group_title ) : ?>
						<?php
						if ( ! wp_list_filter( $admin_fields, array( 'group' => $group ) ) ) {
							continue;
						}
						?>
						<div class="postbox">
							<div class="postbox-header"><h2><?php echo esc_html( $group_title ); ?></h2></div>
							<div class="inside fcrm-fields">
								<?php
								foreach ( $admin_fields as $key => $def ) {
									if ( $def['group'] !== $group ) {
										continue;
									}
									$classes = 'fcrm-f' . ( in_array( $def['type'], array( 'textarea', 'checkboxes' ), true ) ? ' fcrm-f--wide' : '' );
									printf( '<div class="%s"><label for="fcrm-%s">%s', esc_attr( $classes ), esc_attr( str_replace( '_', '-', $key ) ), esc_html( str_replace( array( 'Child - ', 'Parent #1 - ', 'Parent #2 - ', 'Bill Payer - ' ), '', FCRM_Fields::name( $def ) ) ) );
									if ( ! empty( $def['famly_required'] ) ) {
										echo ' <span class="fcrm-req" title="' . esc_attr__( 'Required by Famly', 'famly-crm' ) . '">*</span>';
									}
									if ( ! empty( $def['staff'] ) ) {
										echo ' <span class="fcrm-tag">' . esc_html__( 'staff', 'famly-crm' ) . '</span>';
									}
									echo '</label>';
									echo FCRM_Fields::render_input( $key, $def, $data[ $key ], in_array( $key, array( 'child_first_name', 'child_last_name' ), true ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
									echo '</div>';
								}
								?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="fcrm-side">
					<div class="postbox">
						<div class="postbox-header"><h2><?php esc_html_e( 'Pipeline', 'famly-crm' ); ?></h2></div>
						<div class="inside">
							<?php
							$site_now = isset( $data['_site'] ) ? $data['_site'] : '';
							$site_all = FCRM_Settings::sites();
							if ( '' !== $site_now && ! isset( $site_all[ $site_now ] ) ) {
								$site_all[ $site_now ] = array( 'name' => FCRM_Settings::site_name( $site_now ) );
							}
							?>
							<?php if ( $site_all ) : ?>
								<p>
									<label for="fcrm-site"><strong><?php esc_html_e( 'Nursery', 'famly-crm' ); ?></strong></label><br>
									<select id="fcrm-site" name="site" class="widefat">
										<option value=""><?php esc_html_e( 'Not set', 'famly-crm' ); ?></option>
										<?php foreach ( $site_all as $slug => $site_def ) : ?>
											<option value="<?php echo esc_attr( $slug ); ?>"<?php selected( $slug, $site_now ); ?>><?php echo esc_html( $site_def['name'] ); ?></option>
										<?php endforeach; ?>
									</select>
								</p>
							<?php endif; ?>
							<p>
								<label for="fcrm-status"><strong><?php esc_html_e( 'Stage', 'famly-crm' ); ?></strong></label><br>
								<select id="fcrm-status" name="status" class="widefat">
									<?php foreach ( FCRM_DB::statuses() as $key => $label ) : ?>
										<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $key, $status ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</p>
							<?php if ( $enquiry ) : ?>
								<p class="fcrm-meta">
									<?php
									$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
									/* translators: %s: date and time */
									printf( esc_html__( 'Received: %s', 'famly-crm' ), esc_html( wp_date( $fmt, strtotime( $enquiry->created_at . ' UTC' ) ) ) );
									echo '<br>';
									echo esc_html( 'manual' === $enquiry->source ? __( 'Source: added by staff', 'famly-crm' ) : __( 'Source: website form', 'famly-crm' ) );
									if ( ! empty( $data['_consent_at'] ) ) {
										echo '<br>';
										/* translators: %s: date and time */
										printf( esc_html__( 'Consent given: %s', 'famly-crm' ), esc_html( wp_date( $fmt, strtotime( $data['_consent_at'] ) ) ) );
									}
									echo '<br>';
									if ( $enquiry->exported_at ) {
										/* translators: %s: date and time */
										printf( esc_html__( 'Last exported: %s', 'famly-crm' ), esc_html( wp_date( $fmt, strtotime( $enquiry->exported_at . ' UTC' ) ) ) );
									} else {
										esc_html_e( 'Not exported yet', 'famly-crm' );
									}
									?>
								</p>
							<?php endif; ?>
							<p><label for="fcrm-note"><strong><?php esc_html_e( 'Add a note', 'famly-crm' ); ?></strong></label><br>
							<textarea id="fcrm-note" name="note" rows="3" class="widefat" placeholder="<?php esc_attr_e( 'e.g. Called Tuesday, visiting on the 14th', 'famly-crm' ); ?>"></textarea></p>
							<?php submit_button( $enquiry ? __( 'Save changes', 'famly-crm' ) : __( 'Add enquiry', 'famly-crm' ), 'primary', 'submit', false ); ?>
						</div>
					</div>

					<?php if ( $enquiry ) : ?>
						<div class="postbox">
							<div class="postbox-header"><h2><?php esc_html_e( 'Tour', 'famly-crm' ); ?></h2></div>
							<div class="inside">
								<?php
								$tour_at  = isset( $data['_tour_start'] ) ? (int) $data['_tour_start'] : 0;
								$tour_url = FCRM_Tours::url( $enquiry );
								?>
								<?php if ( $tour_at ) : ?>
									<p><strong><?php echo esc_html( FCRM_Tours::format( $tour_at ) ); ?></strong><?php echo $tour_at < time() ? ' ' . esc_html__( '(past)', 'famly-crm' ) : ''; ?></p>
								<?php endif; ?>
								<?php if ( $tour_at > time() ) : ?>
									<a class="button fcrm-confirm" data-confirm="<?php esc_attr_e( 'Cancel this tour and remove it from the calendar? The parent is not told automatically.', 'famly-crm' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_cancel_tour&id=' . $id ), 'fcrm_cancel_tour' ) ); ?>"><?php esc_html_e( 'Cancel tour', 'famly-crm' ); ?></a>
								<?php elseif ( ! FCRM_Tours::enabled() ) : ?>
									<p>
										<?php
										printf(
											/* translators: %s: link to settings */
											esc_html__( 'Online tour booking is not set up yet. Connect Google Calendar and choose a tour page in %s.', 'famly-crm' ),
											'<a href="' . esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ) . '">' . esc_html__( 'Settings', 'famly-crm' ) . '</a>'
										);
										?>
									</p>
								<?php else : ?>
									<p><?php esc_html_e( 'No tour booked. This personal link lets the parent choose a time:', 'famly-crm' ); ?></p>
									<p><input type="text" readonly class="widefat" onclick="this.select()" value="<?php echo esc_attr( $tour_url ); ?>"></p>
									<?php if ( is_email( $data['parent1_email'] ) ) : ?>
										<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_send_tour_link&id=' . $id ), 'fcrm_send_tour_link' ) ); ?>">
											<?php
											/* translators: %s: email address */
											printf( esc_html__( 'Email link to %s', 'famly-crm' ), esc_html( $data['parent1_email'] ) );
											?>
										</a>
									<?php endif; ?>
								<?php endif; ?>
							</div>
						</div>

						<?php if ( FCRM_Settings::get( 'full_details' ) ) : ?>
						<div class="postbox">
							<div class="postbox-header"><h2><?php esc_html_e( 'Full details', 'famly-crm' ); ?></h2></div>
							<div class="inside">
								<?php $reg_url = FCRM_Form::registration_url( $enquiry ); ?>
								<?php if ( $enquiry->registered_at ) : ?>
									<p>
										<?php
										/* translators: %s: date and time */
										printf( esc_html__( 'The parent sent their full details on %s.', 'famly-crm' ), esc_html( wp_date( $fmt, strtotime( $enquiry->registered_at . ' UTC' ) ) ) );
										?>
									</p>
								<?php elseif ( ! $reg_url ) : ?>
									<p>
										<?php
										printf(
											/* translators: %s: link to settings */
											esc_html__( 'To ask the parent for the rest of their details, put the [fcrm_registration_form] shortcode on a page and choose that page in %s.', 'famly-crm' ),
											'<a href="' . esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ) . '">' . esc_html__( 'Settings', 'famly-crm' ) . '</a>'
										);
										?>
									</p>
								<?php else : ?>
									<p><?php esc_html_e( 'This personal link lets the parent fill in the rest of their details. It works once.', 'famly-crm' ); ?></p>
									<p><input type="text" readonly class="widefat" onclick="this.select()" value="<?php echo esc_attr( $reg_url ); ?>"></p>
									<?php if ( is_email( $data['parent1_email'] ) ) : ?>
										<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_send_link&id=' . $id ), 'fcrm_send_link' ) ); ?>">
											<?php
											/* translators: %s: email address */
											printf( esc_html__( 'Email link to %s', 'famly-crm' ), esc_html( $data['parent1_email'] ) );
											?>
										</a>
									<?php endif; ?>
								<?php endif; ?>
							</div>
						</div>
						<?php endif; ?>

						<div class="postbox">
							<div class="postbox-header"><h2><?php esc_html_e( 'Send to Famly', 'famly-crm' ); ?></h2></div>
							<div class="inside">
								<?php if ( $missing ) : ?>
									<p class="fcrm-warn">
										<?php
										/* translators: %s: list of field names */
										printf( esc_html__( 'Famly needs these before it will accept the file: %s', 'famly-crm' ), '<strong>' . esc_html( implode( ', ', $missing ) ) . '</strong>' );
										?>
									</p>
								<?php else : ?>
									<p><?php esc_html_e( 'Save any changes first, then download and upload the file in Famly.', 'famly-crm' ); ?></p>
								<?php endif; ?>
								<a class="button<?php echo $missing ? ' disabled' : ''; ?>" <?php echo $missing ? 'aria-disabled="true"' : 'href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_export&id=' . $id ), 'fcrm_export' ) ) . '"'; ?>><?php esc_html_e( 'Download Famly CSV', 'famly-crm' ); ?></a>
							</div>
						</div>

						<div class="postbox">
							<div class="postbox-header"><h2><?php esc_html_e( 'Notes', 'famly-crm' ); ?></h2></div>
							<div class="inside">
								<?php if ( ! $enquiry->notes ) : ?>
									<p class="fcrm-muted"><?php esc_html_e( 'No notes yet.', 'famly-crm' ); ?></p>
								<?php endif; ?>
								<?php foreach ( array_reverse( $enquiry->notes ) as $note ) : ?>
									<?php $user = get_userdata( (int) $note['user'] ); ?>
									<div class="fcrm-note">
										<p><?php echo nl2br( esc_html( $note['text'] ) ); ?></p>
										<span class="fcrm-muted"><?php echo esc_html( ( $user ? $user->display_name . ', ' : '' ) . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $note['time'] ) ); ?></span>
									</div>
								<?php endforeach; ?>
							</div>
						</div>

						<p><a class="fcrm-confirm fcrm-delete" data-confirm="<?php esc_attr_e( 'Delete this enquiry permanently?', 'famly-crm' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_delete&id=' . $id ), 'fcrm_delete' ) ); ?>"><?php esc_html_e( 'Delete enquiry', 'famly-crm' ); ?></a></p>
					<?php endif; ?>
				</div>
			</div>
		</form>
		</div>
		<?php
	}

	public static function save() {
		self::guard( 'fcrm_save' );

		$post    = wp_unslash( $_POST );
		$id      = isset( $post['id'] ) ? (int) $post['id'] : 0;
		$status  = isset( $post['status'] ) ? sanitize_key( $post['status'] ) : 'new';
		$fields  = FCRM_Fields::admin_fields();
		$data    = FCRM_Fields::sanitize_all( isset( $post['fcrm'] ) && is_array( $post['fcrm'] ) ? $post['fcrm'] : array(), $fields );
		$back    = self::list_url( array( 'action' => 'edit', 'id' => $id ) );
		$enquiry = $id ? FCRM_DB::get( $id ) : null;

		if ( $id && ( ! $enquiry || $enquiry->unreadable ) ) {
			wp_die( esc_html__( 'That enquiry cannot be edited.', 'famly-crm' ) );
		}

		$errors = FCRM_Fields::validate( $data, $fields, array( 'child_first_name', 'child_last_name' ) );
		if ( $errors ) {
			$names = array();
			foreach ( array_keys( $errors ) as $key ) {
				$names[] = FCRM_Fields::name( $fields[ $key ] );
			}
			/* translators: %s: list of field names */
			self::notice( sprintf( esc_html__( 'Not saved. Please check: %s', 'famly-crm' ), esc_html( implode( ', ', $names ) ) ), 'error' );
			wp_safe_redirect( $id ? $back : self::list_url( array( 'action' => 'edit' ) ) );
			exit;
		}

		if ( $enquiry ) {
			// Keep everything this screen did not show: bookkeeping values (such as
			// the consent time) and any details that are hidden at the moment.
			$data = array_merge( $enquiry->data, $data );
			if ( isset( $post['site'] ) ) {
				$data['_site'] = substr( sanitize_key( $post['site'] ), 0, 50 );
			}
			FCRM_DB::update( $id, $data, $status );
		} else {
			$data          = array_merge( array_fill_keys( array_keys( FCRM_Fields::stored() ), '' ), $data );
			$data['_site'] = isset( $post['site'] ) ? substr( sanitize_key( $post['site'] ), 0, 50 ) : '';
			$id            = FCRM_DB::insert( $data, 'manual', isset( FCRM_DB::statuses()[ $status ] ) ? $status : 'new' );
			$back = self::list_url( array( 'action' => 'edit', 'id' => $id ) );
		}

		$note = isset( $post['note'] ) ? sanitize_textarea_field( $post['note'] ) : '';
		if ( $id && '' !== $note ) {
			FCRM_DB::add_note( $id, $note );
		}

		self::notice( __( 'Enquiry saved.', 'famly-crm' ) );
		wp_safe_redirect( $id ? $back : self::list_url() );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Settings and updates
	 * ------------------------------------------------------------------- */

	public static function register_settings() {
		register_setting(
			'fcrm_settings',
			FCRM_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'FCRM_Settings', 'sanitize' ),
			)
		);
	}

	public static function check_updates() {
		self::guard( 'fcrm_check_updates' );
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to update plugins.', 'famly-crm' ), 403 );
		}

		$remote = FCRM_Updater::check_now();

		if ( is_wp_error( $remote ) ) {
			self::notice( esc_html__( 'Could not check for updates.', 'famly-crm' ) . ' ' . esc_html( $remote->get_error_message() ), 'error' );
		} elseif ( version_compare( $remote, FCRM_VERSION, '>' ) ) {
			self::notice(
				sprintf(
					/* translators: 1: new version, 2: installed version */
					esc_html__( 'Version %1$s is available (you have %2$s).', 'famly-crm' ),
					esc_html( $remote ),
					esc_html( FCRM_VERSION )
				) . sprintf( ' <a href="%s" class="button button-primary">%s</a>', esc_url( FCRM_Updater::update_url() ), esc_html__( 'Update now', 'famly-crm' ) ),
				'info'
			);
		} else {
			/* translators: %s: installed version */
			self::notice( sprintf( esc_html__( 'Famly CRM is up to date (version %s).', 'famly-crm' ), esc_html( FCRM_VERSION ) ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=fcrm-settings' ) );
		exit;
	}

	public static function settings_page() {
		$s    = FCRM_Settings::all();
		$name = FCRM_Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Famly CRM settings', 'famly-crm' ); ?></h1>
			<?php
			self::show_notice();
			settings_errors();
			?>
			<form method="post" action="options.php">
				<?php settings_fields( 'fcrm_settings' ); ?>

				<h2><?php esc_html_e( 'Enquiry form', 'famly-crm' ); ?></h2>
				<p><code>[fcrm_enquiry_form]</code> <?php esc_html_e( 'is the short first-contact form. Put it on the page where parents enquire.', 'famly-crm' ); ?><br>
				<?php if ( $s['full_details'] ) : ?><code>[fcrm_registration_form]</code> <?php esc_html_e( 'is the full form that collects the rest of the family\'s details. Put it on its own page and choose that page below.', 'famly-crm' ); ?><?php endif; ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fcrm-sites"><?php esc_html_e( 'Nurseries', 'famly-crm' ); ?></label></th>
						<td>
							<textarea id="fcrm-sites" name="<?php echo esc_attr( $name ); ?>[sites]" rows="3" class="large-text" placeholder="deptford | Deptford | 60-68 Crossfield Street, London SE8 3PH"><?php echo esc_textarea( $s['sites'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'For more than one nursery. One per line: short code | name | address. Then say which nursery each form is for in its shortcode:', 'famly-crm' ); ?> <code>[fcrm_enquiry_form site="deptford"]</code>. <?php esc_html_e( 'The address is used for that nursery\'s tours.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Second stage', 'famly-crm' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[full_details]" value="1"<?php checked( $s['full_details'] ); ?>> <?php esc_html_e( 'Collect full registration details here', 'famly-crm' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off: the plugin handles the enquiry and the tour, and Famly collects everything else after you import the CSV. On: parents can be sent a link to a longer form (health, doctor, second parent, bill payer) and staff see those details here.', 'famly-crm' ); ?></p></td>
					</tr>
					<?php if ( $s['full_details'] ) : ?>
					<tr>
						<th scope="row"><label for="fcrm-reg-page"><?php esc_html_e( 'Registration page', 'famly-crm' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( $name ) . '[registration_page]',
									'id'                => 'fcrm-reg-page',
									'selected'          => (int) $s['registration_page'],
									'show_option_none'  => esc_html__( 'None', 'famly-crm' ),
									'option_none_value' => 0,
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'The page holding [fcrm_registration_form]. Each enquiry gets a personal link to it that you can email to the parent.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<?php else : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[registration_page]" value="<?php echo (int) $s['registration_page']; ?>">
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="fcrm-funded"><?php esc_html_e( 'Funded childcare answers', 'famly-crm' ); ?></label></th>
						<td>
							<textarea id="fcrm-funded" name="<?php echo esc_attr( $name ); ?>[funded_options]" rows="4" class="regular-text"><?php echo esc_textarea( $s['funded_options'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The choices for "Do you qualify for government funded childcare?", one per line.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-notify"><?php esc_html_e( 'Send new-enquiry alerts to', 'famly-crm' ); ?></label></th>
						<td><input type="email" id="fcrm-notify" name="<?php echo esc_attr( $name ); ?>[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="regular-text">
						<p class="description"><?php esc_html_e( 'Alerts never include health details. Leave empty for no email.', 'famly-crm' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-consent"><?php esc_html_e( 'Consent wording', 'famly-crm' ); ?></label></th>
						<td><textarea id="fcrm-consent" name="<?php echo esc_attr( $name ); ?>[consent_text]" rows="3" class="large-text"><?php echo esc_textarea( $s['consent_text'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Shown beside a required tick box. Leave empty to remove the tick box.', 'famly-crm' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-success"><?php esc_html_e( 'Enquiry thank-you message', 'famly-crm' ); ?></label></th>
						<td><textarea id="fcrm-success" name="<?php echo esc_attr( $name ); ?>[success_message]" rows="2" class="large-text"><?php echo esc_textarea( $s['success_message'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Spam protection', 'famly-crm' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[spam_off]" value="1"<?php checked( $s['spam_off'] ); ?>> <?php esc_html_e( 'Switch off the spam traps (testing only)', 'famly-crm' ); ?></label>
						<p class="description"><?php esc_html_e( 'The forms normally have a hidden trap field, a short minimum time before sending, and a limit of 10 submissions an hour per visitor. Form-filler tools trip these. Switch them back on before real parents use the forms.', 'famly-crm' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Emails', 'famly-crm' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fcrm-email-logo"><?php esc_html_e( 'Logo', 'famly-crm' ); ?></label></th>
						<td>
							<input type="url" id="fcrm-email-logo" name="<?php echo esc_attr( $name ); ?>[email_logo]" value="<?php echo esc_attr( $s['email_logo'] ); ?>" class="large-text" placeholder="<?php echo esc_attr( FCRM_Email::logo() ); ?>">
							<button type="button" class="button" id="fcrm-email-logo-pick"><?php esc_html_e( 'Choose from Media Library', 'famly-crm' ); ?></button>
							<p class="description"><?php esc_html_e( 'Shown at the top of every email. Leave empty to use the site\'s own logo. A PNG about 440 pixels wide works best.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-email-colour"><?php esc_html_e( 'Colour behind the logo', 'famly-crm' ); ?></label></th>
						<td><input type="color" id="fcrm-email-colour" name="<?php echo esc_attr( $name ); ?>[email_colour]" value="<?php echo esc_attr( $s['email_colour'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Check the design', 'famly-crm' ); ?></th>
						<td>
							<a class="button" target="_blank" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_email_preview' ), 'fcrm_email_preview' ) ); ?>"><?php esc_html_e( 'Preview', 'famly-crm' ); ?></a>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_email_test' ), 'fcrm_email_test' ) ); ?>"><?php esc_html_e( 'Send me a test email', 'famly-crm' ); ?></a>
							<p class="description"><?php esc_html_e( 'Save changes first. Both use a sample tour confirmation.', 'famly-crm' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Tours', 'famly-crm' ); ?></h2>
				<p><code>[fcrm_tour_booking]</code> <?php esc_html_e( 'shows the free tour times. Put it on its own page and choose that page below. Parents reach it from a personal link.', 'famly-crm' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fcrm-tour-page"><?php esc_html_e( 'Tour booking page', 'famly-crm' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( $name ) . '[tour_page]',
									'id'                => 'fcrm-tour-page',
									'selected'          => (int) $s['tour_page'],
									'show_option_none'  => esc_html__( 'None', 'famly-crm' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-tour-offer"><?php esc_html_e( 'Offer tours', 'famly-crm' ); ?></label></th>
						<td>
							<select id="fcrm-tour-offer" name="<?php echo esc_attr( $name ); ?>[tour_offer]">
								<option value="inline"<?php selected( 'inline', FCRM_Settings::tour_offer() ); ?>><?php esc_html_e( 'Inside the enquiry form', 'famly-crm' ); ?></option>
								<option value="after"<?php selected( 'after', FCRM_Settings::tour_offer() ); ?>><?php esc_html_e( 'On the tour page, straight after the enquiry is sent', 'famly-crm' ); ?></option>
								<option value="link"<?php selected( 'link', FCRM_Settings::tour_offer() ); ?>><?php esc_html_e( 'Only by a link staff send', 'famly-crm' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Inside the form, choosing a time is optional for the parent. Whichever you pick, staff can email a booking link from any enquiry.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-tour-length"><?php esc_html_e( 'Tour length', 'famly-crm' ); ?></label></th>
						<td>
							<select id="fcrm-tour-length" name="<?php echo esc_attr( $name ); ?>[tour_length]">
								<option value="15"<?php selected( 15, (int) $s['tour_length'] ); ?>><?php esc_html_e( '15 minutes', 'famly-crm' ); ?></option>
								<option value="30"<?php selected( 30, (int) $s['tour_length'] ); ?>><?php esc_html_e( '30 minutes', 'famly-crm' ); ?></option>
								<option value="60"<?php selected( 60, (int) $s['tour_length'] ); ?>><?php esc_html_e( '1 hour', 'famly-crm' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Bookable days and hours', 'famly-crm' ); ?></th>
						<td>
							<fieldset>
								<?php
								global $wp_locale;
								foreach ( array( 1, 2, 3, 4, 5, 6, 7 ) as $day ) {
									printf(
										'<span style="display:inline-block;margin-right:14px"><label><input type="checkbox" name="%s[tour_weekdays][]" value="%d"%s> %s</label></span>',
										esc_attr( $name ),
										(int) $day,
										checked( in_array( $day, array_map( 'intval', (array) $s['tour_weekdays'] ), true ), true, false ),
										esc_html( $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day % 7 ) ) )
									);
								}
								?>
							</fieldset>
							<p>
								<input type="time" name="<?php echo esc_attr( $name ); ?>[tour_from]" value="<?php echo esc_attr( $s['tour_from'] ); ?>" aria-label="<?php esc_attr_e( 'First tour starts', 'famly-crm' ); ?>">
								<?php esc_html_e( 'to', 'famly-crm' ); ?>
								<input type="time" name="<?php echo esc_attr( $name ); ?>[tour_to]" value="<?php echo esc_attr( $s['tour_to'] ); ?>" aria-label="<?php esc_attr_e( 'Last tour ends', 'famly-crm' ); ?>">
							</p>
							<p class="description"><?php esc_html_e( 'The outer limits only. Within them, a time is offered whenever the calendar is free, so block out anything else in the calendar itself.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Booking window', 'famly-crm' ); ?></th>
						<td>
							<label><?php esc_html_e( 'At least', 'famly-crm' ); ?> <input type="number" min="0" max="720" class="small-text" name="<?php echo esc_attr( $name ); ?>[tour_notice]" value="<?php echo (int) $s['tour_notice']; ?>"> <?php esc_html_e( 'hours ahead,', 'famly-crm' ); ?></label>
							<label><?php esc_html_e( 'up to', 'famly-crm' ); ?> <input type="number" min="1" max="90" class="small-text" name="<?php echo esc_attr( $name ); ?>[tour_window]" value="<?php echo (int) $s['tour_window']; ?>"> <?php esc_html_e( 'days ahead', 'famly-crm' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-tour-location"><?php esc_html_e( 'Where tours meet', 'famly-crm' ); ?></label></th>
						<td><input type="text" id="fcrm-tour-location" name="<?php echo esc_attr( $name ); ?>[tour_location]" value="<?php echo esc_attr( $s['tour_location'] ); ?>" class="large-text">
						<p class="description"><?php esc_html_e( 'Optional. Shown in the confirmation email and on the calendar event.', 'famly-crm' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Google Calendar', 'famly-crm' ); ?></h2>
				<?php
				$google_key      = FCRM_Google::key();
				$google_client   = FCRM_Google::client();
				$google_accounts = FCRM_Google::accounts();
				$google_targets  = FCRM_Google::targets();
				$connect_url     = wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_google_connect' ), 'fcrm_google_connect' );
				?>
				<p><?php esc_html_e( 'Tour times are offered only when every connected calendar is free.', 'famly-crm' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Connected calendars', 'famly-crm' ); ?></th>
						<td>
							<?php if ( ! $google_accounts ) : ?>
								<p class="fcrm-muted"><?php esc_html_e( 'Nobody has signed in yet.', 'famly-crm' ); ?></p>
							<?php endif; ?>
							<?php foreach ( $google_accounts as $account ) : ?>
								<p>
									<strong><?php echo esc_html( $account['email'] ); ?></strong>
									<?php if ( ! empty( $account['broken'] ) ) : ?>
										<span class="fcrm-warn"><?php esc_html_e( 'needs to sign in again', 'famly-crm' ); ?></span>
									<?php else : ?>
										<span class="fcrm-muted">
											<?php
											/* translators: %s: date */
											printf( esc_html__( 'connected %s', 'famly-crm' ), esc_html( wp_date( get_option( 'date_format' ), (int) $account['connected'] ) ) );
											?>
										</span>
									<?php endif; ?>
									&nbsp;<a class="fcrm-confirm fcrm-delete" data-confirm="<?php esc_attr_e( 'Disconnect this calendar? Tours will no longer check it.', 'famly-crm' ); ?>" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_google_disconnect&email=' . rawurlencode( $account['email'] ) ), 'fcrm_google_disconnect' ) ); ?>"><?php esc_html_e( 'Disconnect', 'famly-crm' ); ?></a>
								</p>
							<?php endforeach; ?>
							<?php if ( $google_client ) : ?>
								<p>
									<a class="button button-primary" href="<?php echo esc_url( $connect_url ); ?>"><?php esc_html_e( 'Sign in with Google', 'famly-crm' ); ?></a>
									<a class="button" href="<?php echo esc_url( add_query_arg( 'share', 1, $connect_url ) ); ?>"><?php esc_html_e( 'Get a link to send to someone', 'famly-crm' ); ?></a>
								</p>
								<p class="description"><?php esc_html_e( 'Sign in yourself to connect your own calendar, or send the link to the calendar\'s owner. Tick both calendar permissions on Google\'s screen.', 'famly-crm' ); ?></p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'Save a Google client ID and secret below to switch on "Sign in with Google".', 'famly-crm' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( count( $google_targets ) > 1 ) : ?>
						<tr>
							<th scope="row"><label for="fcrm-tour-calendar"><?php esc_html_e( 'Add tours to', 'famly-crm' ); ?></label></th>
							<td>
								<select id="fcrm-tour-calendar" name="<?php echo esc_attr( $name ); ?>[tour_calendar]">
									<?php foreach ( $google_targets as $target_key => $target ) : ?>
										<option value="<?php echo esc_attr( $target_key ); ?>"<?php selected( $target_key, $s['tour_calendar'] ); ?>><?php echo esc_html( $target['label'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php else : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[tour_calendar]" value="<?php echo esc_attr( $s['tour_calendar'] ); ?>">
					<?php endif; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Connection', 'famly-crm' ); ?></th>
						<td>
							<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_test_google' ), 'fcrm_test_google' ) ); ?>"><?php esc_html_e( 'Test connection', 'famly-crm' ); ?></a>
							<p class="description"><?php esc_html_e( 'Reads the calendars and reports how many tour times are free.', 'famly-crm' ); ?></p>
						</td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Google sign-in setup', 'famly-crm' ); ?></h3>
				<p><?php esc_html_e( 'From an OAuth client (type "Web application") in your Google Cloud project.', 'famly-crm' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Redirect URI', 'famly-crm' ); ?></th>
						<td>
							<input type="text" readonly class="large-text code" onclick="this.select()" value="<?php echo esc_attr( FCRM_Google::redirect_uri() ); ?>">
							<p class="description"><?php esc_html_e( 'Add this, exactly, under "Authorised redirect URIs" on the OAuth client.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-google-client-id"><?php esc_html_e( 'Client ID', 'famly-crm' ); ?></label></th>
						<td>
							<?php if ( defined( 'FCRM_GOOGLE_CLIENT_ID' ) ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php.', 'famly-crm' ); ?></p>
							<?php else : ?>
								<input type="text" id="fcrm-google-client-id" name="<?php echo esc_attr( $name ); ?>[google_client_id]" value="<?php echo esc_attr( $s['google_client_id'] ); ?>" class="large-text code" autocomplete="off" spellcheck="false">
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-google-client-secret"><?php esc_html_e( 'Client secret', 'famly-crm' ); ?></label></th>
						<td>
							<?php if ( defined( 'FCRM_GOOGLE_CLIENT_SECRET' ) ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php.', 'famly-crm' ); ?></p>
							<?php else : ?>
								<input type="password" id="fcrm-google-client-secret" name="<?php echo esc_attr( $name ); ?>[google_client_secret]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['google_client_secret'] ? esc_attr__( 'Saved. Type to replace.', 'famly-crm' ) : ''; ?>">
								<p class="description"><?php esc_html_e( 'Stored encrypted and never shown again.', 'famly-crm' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Service account (alternative)', 'famly-crm' ); ?></h3>
				<p><?php esc_html_e( 'Only needed if you would rather not use sign-in. Leave empty otherwise.', 'famly-crm' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="fcrm-google-key"><?php esc_html_e( 'Service account key', 'famly-crm' ); ?></label></th>
						<td>
							<?php if ( defined( 'FCRM_GOOGLE_KEY_FILE' ) ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php.', 'famly-crm' ); ?> <?php echo $google_key ? '<code>' . esc_html( $google_key['client_email'] ) . '</code>' : esc_html__( 'The file could not be read.', 'famly-crm' ); ?></p>
							<?php else : ?>
								<?php if ( $google_key ) : ?>
									<p><?php esc_html_e( 'Saved. The service account is:', 'famly-crm' ); ?> <code><?php echo esc_html( $google_key['client_email'] ); ?></code></p>
									<p><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[google_key_clear]" value="1"> <?php esc_html_e( 'Remove saved key', 'famly-crm' ); ?></label></p>
								<?php endif; ?>
								<textarea id="fcrm-google-key" name="<?php echo esc_attr( $name ); ?>[google_key]" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="<?php echo $google_key ? esc_attr__( 'Paste a new key file here to replace the saved one.', 'famly-crm' ) : esc_attr__( 'Paste the whole contents of the .json key file here.', 'famly-crm' ); ?>"></textarea>
								<p class="description"><?php esc_html_e( 'Stored encrypted and never shown again.', 'famly-crm' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-google-calendars"><?php esc_html_e( 'Calendars', 'famly-crm' ); ?></label></th>
						<td>
							<textarea id="fcrm-google-calendars" name="<?php echo esc_attr( $name ); ?>[google_calendars]" rows="3" class="regular-text"><?php echo esc_textarea( $s['google_calendars'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Calendar IDs, one per line. For a person\'s main calendar the ID is their email address. Each must be shared with the service account.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-google-subject"><?php esc_html_e( 'Act as (optional)', 'famly-crm' ); ?></label></th>
						<td>
							<input type="email" id="fcrm-google-subject" name="<?php echo esc_attr( $name ); ?>[google_subject]" value="<?php echo esc_attr( $s['google_subject'] ); ?>" class="regular-text">
							<p class="description"><?php esc_html_e( 'Leave empty if the calendar has been shared with the service account. Fill in the calendar owner\'s email only if a Google Workspace admin has authorised the service account instead (domain-wide delegation).', 'famly-crm' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Updates', 'famly-crm' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Installed version', 'famly-crm' ); ?></th>
						<td>
							<p><strong><?php echo esc_html( FCRM_VERSION ); ?></strong>
							<?php if ( current_user_can( 'update_plugins' ) ) : ?>
								&nbsp; <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fcrm_check_updates' ), 'fcrm_check_updates' ) ); ?>"><?php esc_html_e( 'Check for updates', 'famly-crm' ); ?></a>
							<?php endif; ?>
							</p>
							<p class="description">
								<?php
								/* translators: %s: repository URL */
								printf( esc_html__( 'Updates come from %s.', 'famly-crm' ), '<a href="https://github.com/' . esc_attr( FCRM_Updater::REPO ) . '">github.com/' . esc_html( FCRM_Updater::REPO ) . '</a>' );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic updates', 'famly-crm' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_update]" value="1"<?php checked( $s['auto_update'] ); ?>> <?php esc_html_e( 'Install new versions automatically', 'famly-crm' ); ?></label>
						<p class="description"><?php esc_html_e( 'WordPress looks for updates about twice a day.', 'famly-crm' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-token"><?php esc_html_e( 'GitHub token', 'famly-crm' ); ?></label></th>
						<td>
							<?php if ( defined( 'FCRM_GITHUB_TOKEN' ) && FCRM_GITHUB_TOKEN ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php.', 'famly-crm' ); ?></p>
							<?php else : ?>
								<input type="password" id="fcrm-token" name="<?php echo esc_attr( $name ); ?>[github_token]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $s['github_token'] ? esc_attr__( 'Saved. Type to replace.', 'famly-crm' ) : ''; ?>">
								<?php if ( $s['github_token'] ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[github_token_clear]" value="1"> <?php esc_html_e( 'Remove saved token', 'famly-crm' ); ?></label>
								<?php endif; ?>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Only needed if the repository is made private. Use a token that can read that one repository and nothing else.', 'famly-crm' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Data', 'famly-crm' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'When the plugin is deleted', 'famly-crm' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_on_remove]" value="1"<?php checked( $s['delete_on_remove'] ); ?>> <?php esc_html_e( 'Delete all enquiries and settings', 'famly-crm' ); ?></label></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

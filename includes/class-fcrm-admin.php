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
			<p class="description"><?php esc_html_e( 'Tick the enquiries you want, choose "Download Famly CSV" and press Apply. Upload the file in Famly under Children > Import.', 'famly-crm' ); ?></p>
			<?php self::$table->views(); ?>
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
					<?php foreach ( self::admin_groups() as $group => $group_title ) : ?>
						<div class="postbox">
							<div class="postbox-header"><h2><?php echo esc_html( $group_title ); ?></h2></div>
							<div class="inside fcrm-fields">
								<?php
								foreach ( FCRM_Fields::stored() as $key => $def ) {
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
											esc_html__( 'To ask the parent for the rest of their details, put the [famly_registration_form] shortcode on a page and choose that page in %s.', 'famly-crm' ),
											'<a href="' . esc_url( admin_url( 'admin.php?page=fcrm-settings' ) ) . '">' . esc_html__( 'Settings', 'famly-crm' ) . '</a>'
										);
										?>
									</p>
								<?php else : ?>
									<p><?php esc_html_e( 'This personal link lets the parent fill in everything else Famly needs. It works once.', 'famly-crm' ); ?></p>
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
		$fields  = FCRM_Fields::stored();
		$data    = FCRM_Fields::sanitize_all( isset( $post['fcrm'] ) && is_array( $post['fcrm'] ) ? $post['fcrm'] : array(), $fields );
		$back    = self::list_url( array( 'action' => 'edit', 'id' => $id ) );
		$enquiry = $id ? FCRM_DB::get( $id ) : null;

		if ( $id && ( ! $enquiry || $enquiry->unreadable ) ) {
			wp_die( esc_html__( 'That enquiry cannot be edited.', 'famly-crm' ) );
		}

		// The room field is a select of known rooms, so other field types are
		// what can go wrong here.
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
			// Keep bookkeeping values (such as the consent time) that are not form fields.
			foreach ( $enquiry->data as $key => $value ) {
				if ( '_' === substr( $key, 0, 1 ) ) {
					$data[ $key ] = $value;
				}
			}
			FCRM_DB::update( $id, $data, $status );
		} else {
			$id   = FCRM_DB::insert( $data, 'manual', isset( FCRM_DB::statuses()[ $status ] ) ? $status : 'new' );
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
				<p><code>[famly_enquiry_form]</code> <?php esc_html_e( 'is the short first-contact form. Put it on the page where parents enquire.', 'famly-crm' ); ?><br>
				<code>[famly_registration_form]</code> <?php esc_html_e( 'is the full form that collects everything Famly needs. Put it on its own page and choose that page below.', 'famly-crm' ); ?></p>
				<table class="form-table" role="presentation">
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
							<p class="description"><?php esc_html_e( 'The page holding [famly_registration_form]. Each enquiry gets a personal link to it that you can email to the parent.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-funded"><?php esc_html_e( 'Funded childcare answers', 'famly-crm' ); ?></label></th>
						<td>
							<textarea id="fcrm-funded" name="<?php echo esc_attr( $name ); ?>[funded_options]" rows="4" class="regular-text"><?php echo esc_textarea( $s['funded_options'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The choices for "Do you qualify for government funded childcare?", one per line.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-rooms"><?php esc_html_e( 'Rooms', 'famly-crm' ); ?></label></th>
						<td>
							<textarea id="fcrm-rooms" name="<?php echo esc_attr( $name ); ?>[rooms]" rows="5" class="regular-text"><?php echo esc_textarea( $s['rooms'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line, spelled exactly as in Famly. Staff pick one for each child before exporting. Leave empty to type room names freely.', 'famly-crm' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fcrm-notify"><?php esc_html_e( 'Send new-enquiry alerts to', 'famly-crm' ); ?></label></th>
						<td><input type="email" id="fcrm-notify" name="<?php echo esc_attr( $name ); ?>[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="regular-text">
						<p class="description"><?php esc_html_e( 'Alerts never include health or bank details. Leave empty for no email.', 'famly-crm' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Bank details', 'famly-crm' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[collect_bank]" value="1"<?php checked( $s['collect_bank'] ); ?>> <?php esc_html_e( 'Ask parents for bank details on the registration form', 'famly-crm' ); ?></label>
						<p class="description"><?php esc_html_e( 'When off, staff can still add them in the back end.', 'famly-crm' ); ?></p></td>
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

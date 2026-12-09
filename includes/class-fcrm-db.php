<?php
/**
 * Storage for enquiries.
 *
 * The full enquiry is one encrypted JSON blob. A handful of columns are kept
 * in plain text alongside it so the list screen can sort, filter and search.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_DB {

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fcrm_enquiries';
	}

	/**
	 * Pipeline stages, in order.
	 */
	public static function statuses() {
		return apply_filters(
			'fcrm_statuses',
			array(
				'new'       => __( 'New', 'famly-crm' ),
				'contacted' => __( 'Contacted', 'famly-crm' ),
				'visit'     => __( 'Visit booked', 'famly-crm' ),
				'waiting'   => __( 'Waiting list', 'famly-crm' ),
				'offered'   => __( 'Place offered', 'famly-crm' ),
				'accepted'  => __( 'Accepted', 'famly-crm' ),
				'lost'      => __( 'Lost', 'famly-crm' ),
			)
		);
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			exported_at datetime DEFAULT NULL,
			registered_at datetime DEFAULT NULL,
			tour_at datetime DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'new',
			source varchar(20) NOT NULL DEFAULT 'form',
			site varchar(50) NOT NULL DEFAULT '',
			child_first_name varchar(200) NOT NULL DEFAULT '',
			child_last_name varchar(200) NOT NULL DEFAULT '',
			parent_name varchar(400) NOT NULL DEFAULT '',
			parent_email varchar(200) NOT NULL DEFAULT '',
			parent_phone varchar(200) NOT NULL DEFAULT '',
			start_date date DEFAULT NULL,
			room varchar(200) NOT NULL DEFAULT '',
			data longtext NOT NULL,
			notes longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY site (site),
			KEY created_at (created_at),
			KEY parent_email (parent_email)
			) $charset;"
		);

		update_option( 'fcrm_db_version', FCRM_DB_VERSION, false );
	}

	/**
	 * The plain-text columns derived from an enquiry's data.
	 */
	private static function index_columns( $data ) {
		$get = function ( $key ) use ( $data ) {
			return isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
		};

		return array(
			'child_first_name' => $get( 'child_first_name' ),
			'child_last_name'  => $get( 'child_last_name' ),
			'parent_name'      => trim( $get( 'parent1_first_name' ) . ' ' . $get( 'parent1_last_name' ) ),
			'parent_email'     => $get( 'parent1_email' ),
			'parent_phone'     => $get( 'parent1_phone' ),
			'start_date'       => FCRM_Fields::is_date( $get( 'start_date' ) ) ? $get( 'start_date' ) : null,
			'site'             => $get( '_site' ),
		);
	}

	/**
	 * @return int|false New enquiry ID.
	 */
	public static function insert( $data, $source = 'form', $status = 'new' ) {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$row = array_merge(
			self::index_columns( $data ),
			array(
				'created_at' => $now,
				'updated_at' => $now,
				'status'     => $status,
				'source'     => $source,
				'data'       => FCRM_Crypto::encrypt( wp_json_encode( $data ) ),
				'notes'      => FCRM_Crypto::encrypt( '[]' ),
			)
		);

		return $wpdb->insert( self::table(), $row ) ? (int) $wpdb->insert_id : false;
	}

	public static function update( $id, $data, $status = null ) {
		global $wpdb;

		$row = array_merge(
			self::index_columns( $data ),
			array(
				'updated_at' => current_time( 'mysql', true ),
				'data'       => FCRM_Crypto::encrypt( wp_json_encode( $data ) ),
			)
		);
		if ( null !== $status && isset( self::statuses()[ $status ] ) ) {
			$row['status'] = $status;
		}

		return false !== $wpdb->update( self::table(), $row, array( 'id' => (int) $id ) );
	}

	public static function set_status( $ids, $status ) {
		global $wpdb;
		if ( ! isset( self::statuses()[ $status ] ) ) {
			return;
		}
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$wpdb->update(
				self::table(),
				array(
					'status'     => $status,
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $id )
			);
		}
	}

	/**
	 * Record that the parent has sent the full registration details.
	 */
	public static function mark_registered( $id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'registered_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $id ) );
	}

	/**
	 * Record (or clear) the time of the enquiry's tour, for the list screen.
	 *
	 * @param int|null $ts Unix time, or null for no tour.
	 */
	public static function set_tour( $id, $ts ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET tour_at = ' . ( $ts ? '%s' : 'NULL' ) . ' WHERE id = %d', array_filter( array( $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null, (int) $id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function mark_exported( $ids ) {
		global $wpdb;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$wpdb->update( self::table(), array( 'exported_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
		}
	}

	/**
	 * @param int $user User ID, or 0 for a note the system wrote itself.
	 */
	public static function add_note( $id, $text, $user = null ) {
		global $wpdb;
		$enquiry = self::get( $id );
		if ( ! $enquiry ) {
			return;
		}
		$notes   = $enquiry->notes;
		$notes[] = array(
			'time' => time(),
			'user' => null === $user ? get_current_user_id() : (int) $user,
			'text' => $text,
		);
		$wpdb->update( self::table(), array( 'notes' => FCRM_Crypto::encrypt( wp_json_encode( $notes ) ) ), array( 'id' => (int) $id ) );
	}

	public static function delete( $ids ) {
		global $wpdb;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$wpdb->delete( self::table(), array( 'id' => $id ) );
		}
	}

	/**
	 * Decrypt a raw row. `data` becomes an array with every field key present.
	 */
	private static function hydrate( $row ) {
		$json = FCRM_Crypto::decrypt( $row->data );
		$data = false === $json ? null : json_decode( $json, true );

		$row->unreadable = ! is_array( $data );
		$row->data       = array_merge( array_fill_keys( array_keys( FCRM_Fields::stored() ), '' ), is_array( $data ) ? $data : array() );

		$notes      = FCRM_Crypto::decrypt( $row->notes );
		$notes      = false === $notes ? array() : json_decode( $notes, true );
		$row->notes = is_array( $notes ) ? $notes : array();

		return $row;
	}

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * @return object[] Hydrated rows, in the order of $ids.
	 */
	public static function get_many( $ids ) {
		$rows = array();
		foreach ( array_unique( array_map( 'intval', (array) $ids ) ) as $id ) {
			$row = self::get( $id );
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * List rows for the admin table (index columns only, not decrypted).
	 *
	 * @return array { rows: object[], total: int }
	 */
	public static function query( $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'site'     => '',
				'search'   => '',
				'orderby'  => 'created_at',
				'order'    => 'DESC',
				'per_page' => 20,
				'page'     => 1,
			)
		);

		$where  = array( '1=1' );
		$params = array();

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( $args['site'] ) {
			$where[]  = 'site = %s';
			$params[] = $args['site'];
		}
		if ( '' !== $args['search'] ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '(child_first_name LIKE %s OR child_last_name LIKE %s OR parent_name LIKE %s OR parent_email LIKE %s)';
			array_push( $params, $like, $like, $like, $like );
		}

		$sortable = array( 'created_at', 'child_last_name', 'start_date', 'status', 'site', 'tour_at', 'exported_at' );
		$orderby  = in_array( $args['orderby'], $sortable, true ) ? $args['orderby'] : 'created_at';
		$order    = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';
		$where    = implode( ' AND ', $where );
		$table    = self::table();

		// phpcs:disable WordPress.DB.PreparedSQL
		$count_sql = "SELECT COUNT(*) FROM $table WHERE $where";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

		$params[] = max( 1, (int) $args['per_page'] );
		$params[] = ( max( 1, (int) $args['page'] ) - 1 ) * max( 1, (int) $args['per_page'] );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, created_at, exported_at, registered_at, tour_at, status, source, site, child_first_name, child_last_name, parent_name, parent_email, parent_phone, start_date, room
				FROM $table WHERE $where ORDER BY $orderby $order, id DESC LIMIT %d OFFSET %d",
				$params
			)
		);
		// phpcs:enable

		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * @return array status => count.
	 */
	public static function counts( $site = '' ) {
		global $wpdb;
		$counts = array();
		$sql    = 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ( $site ? $wpdb->prepare( ' WHERE site = %s', $site ) : '' ) . ' GROUP BY status';
		foreach ( $wpdb->get_results( $sql ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$counts[ $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * @return array nursery slug => count ('' for enquiries with no nursery).
	 */
	public static function site_counts() {
		global $wpdb;
		$counts = array();
		foreach ( $wpdb->get_results( 'SELECT site, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY site' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$counts[ $row->site ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * IDs of enquiries where the given email is parent 1.
	 */
	public static function ids_by_email( $email ) {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE parent_email = %s', $email ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}

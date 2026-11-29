<?php
/**
 * Operations log: every order status change (from any place: MG Orders, the WooCommerce order screen, payments,
 * rules), new and paid orders, notes and tracking numbers saved in MG Orders, rule runs and settings changes.
 *
 * - Own table "{prefix}mgoms_orders_log" (orders are not touched); entries older than KEEP_DAYS days are removed once a day.
 * - The entry keeps data, not finished sentences: the text is made when the log is shown, in the reader's language.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Log {

	const DB_VERSION = '1';
	const DB_OPTION  = 'mgoms_orders_db';
	const KEEP_DAYS  = 90;
	const PER_PAGE   = 50;

	/** "mg-orders" while MG Orders itself changes an order status (the log says where it was done). */
	public static $via = '';

	/** MG Agent operation ID (e.g. "ag-20261113-0007") while the Agent saves a change; kept in the entry as "op". */
	public static $operation = '';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mgoms_orders_log';
	}

	public static function init() {
		if ( get_option( self::DB_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 30, 4 );
		add_action( 'mgoms_orders_order_created', array( __CLASS__, 'on_created' ) );
		add_action( 'mgoms_orders_order_paid', array( __CLASS__, 'on_paid' ) );
		add_action( 'mgoms_orders_note_added', array( __CLASS__, 'on_note' ), 10, 3 );
		add_action( 'mgoms_orders_tracking_saved', array( __CLASS__, 'on_tracking' ), 10, 3 );
		add_action( 'mgoms_orders_shipment_found', array( __CLASS__, 'on_shipment' ), 10, 2 );
		add_action( 'mgoms_orders_status_saved', array( __CLASS__, 'on_settings_status' ), 10, 2 );
		add_action( 'mgoms_orders_status_deleted', array( __CLASS__, 'on_settings_status_deleted' ) );
		add_action( 'mgoms_orders_rule_saved', array( __CLASS__, 'on_settings_rule' ), 10, 2 );
		add_action( 'mgoms_orders_rule_deleted', array( __CLASS__, 'on_settings_rule_deleted' ) );
		add_action( 'admin_init', array( __CLASS__, 'daily_cleanup' ) );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_gmt datetime NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL DEFAULT '',
			actor_type varchar(10) NOT NULL DEFAULT '',
			actor varchar(190) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			data longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY created_gmt (created_gmt)
		) {$charset};" );
		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	/** Operation types: type => label. */
	public static function types() {
		return array(
			'new'      => __( 'New order', 'mg-orders' ),
			'paid'     => __( 'Paid', 'mg-orders' ),
			'status'   => __( 'Status change', 'mg-orders' ),
			'note'     => __( 'Note', 'mg-orders' ),
			'tracking' => __( 'Tracking number', 'mg-orders' ),
			'rule'     => __( 'Rule', 'mg-orders' ),
			'packing'  => __( 'Packing', 'mg-orders' ),
			'refund'   => __( 'Refund', 'mg-orders' ),
			'action'   => __( 'Order action', 'mg-orders' ),
			'customer' => __( 'Customer data', 'mg-orders' ),
			'error'    => __( 'Error', 'mg-orders' ),
			'settings' => __( 'Settings', 'mg-orders' ),
		);
	}

	/* ------------------------------------------------------------------ writing */

	/**
	 * Adds an entry. Who did it is found here: the rule running now, the logged-in user or the system.
	 *
	 * @param string $type     One of types().
	 * @param int    $order_id Order ID (0 for settings).
	 * @param array  $data     Details for the text (see text()).
	 * @return int Entry ID (0 when it could not be saved).
	 */
	public static function add( $type, $order_id, array $data = array() ) {
		global $wpdb;
		$rule = class_exists( 'MGOMS_Orders_Rules' ) ? MGOMS_Orders_Rules::current_name() : '';
		$user = wp_get_current_user();
		if ( '' !== $rule ) {
			$actor_type = 'rule';
			$actor      = $rule;
		} elseif ( $user && $user->exists() ) {
			$actor_type = 'user';
			$actor      = $user->display_name;
		} else {
			$actor_type = 'system';
			$actor      = '';
		}
		if ( '' !== self::$via ) {
			$data['via'] = self::$via;
		}
		if ( '' !== self::$operation ) {
			$data['op'] = self::$operation;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own log table, no WordPress API for it.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'created_gmt' => current_time( 'mysql', true ),
				'order_id'    => absint( $order_id ),
				'type'        => sanitize_key( $type ),
				'actor_type'  => $actor_type,
				'actor'       => mb_substr( (string) $actor, 0, 190 ),
				'user_id'     => $user ? (int) $user->ID : 0,
				'data'        => (string) wp_json_encode( $data ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( in_array( $to, MGOMS_Orders_Rules::DRAFTS, true ) || in_array( $from, MGOMS_Orders_Rules::DRAFTS, true ) ) {
			return; // Placing the order is logged as "New order".
		}
		if ( $order instanceof WC_Order && 'shop_order' !== $order->get_type() ) {
			return;
		}
		self::add( 'status', $order_id, array( 'from' => $from, 'to' => $to ) );
	}

	public static function on_created( WC_Order $order ) {
		// No total here: an order created by code is saved empty first, its items come later.
		self::add( 'new', $order->get_id(), array( 'status' => $order->get_status(), 'source' => $order->get_created_via() ) );
	}

	public static function on_paid( WC_Order $order ) {
		self::add( 'paid', $order->get_id(), array( 'method' => $order->get_payment_method_title() ) );
	}

	public static function on_note( $order, $note_id, $for_customer ) {
		$note = wc_get_order_note( $note_id );
		self::add( 'note', $order->get_id(), array( 'customer' => (bool) $for_customer, 'text' => $note ? mb_substr( $note->content, 0, 200 ) : '' ) );
	}

	public static function on_tracking( $order, $after, $before ) {
		self::add( 'tracking', $order->get_id(), array(
			'to'   => $after ? $after['label'] . ' ' . $after['number'] : '',
			'from' => $before ? $before['label'] . ' ' . $before['number'] : '',
		) );
	}

	/** A tracking number from a shipping plugin (the number typed in MG Orders is logged by on_tracking()). */
	public static function on_shipment( $order, $shipment ) {
		if ( 'mg-orders' === ( $shipment['source'] ?? '' ) ) {
			return;
		}
		self::add( 'tracking', $order->get_id(), array( 'to' => trim( $shipment['carrier'] . ' ' . $shipment['number'] ), 'from' => '', 'source' => $shipment['source_label'] ) );
	}

	public static function on_settings_status( $row, $before ) {
		if ( $before && $before == $row ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same keys, values may differ in type.
			return; // The Statuses tab saves every row; only real changes go to the log.
		}
		self::add( 'settings', 0, array( 'what' => $before ? 'status_changed' : 'status_added', 'name' => MGOMS_Orders_Service::status_label( $row['slug'] ) ) );
	}

	public static function on_settings_status_deleted( $slug ) {
		self::add( 'settings', 0, array( 'what' => 'status_deleted', 'name' => $slug ) );
	}

	public static function on_settings_rule( $rule, $before ) {
		$what = 'rule_added';
		if ( $before ) {
			$what = $before['active'] !== $rule['active'] ? ( $rule['active'] ? 'rule_on' : 'rule_off' ) : 'rule_changed';
		}
		self::add( 'settings', 0, array( 'what' => $what, 'name' => $rule['name'] ) );
	}

	public static function on_settings_rule_deleted( $rule ) {
		self::add( 'settings', 0, array( 'what' => 'rule_deleted', 'name' => $rule['name'] ) );
	}

	/* ------------------------------------------------------------------ cleanup */

	public static function daily_cleanup() {
		if ( get_transient( 'mgoms_orders_log_cleanup' ) ) {
			return;
		}
		set_transient( 'mgoms_orders_log_cleanup', 1, DAY_IN_SECONDS );
		self::cleanup();
		if ( class_exists( 'MGOMS_Orders_Actions' ) ) {
			MGOMS_Orders_Actions::cleanup(); // Kept customer data of edits older than a day.
		}
	}

	/** Removes entries older than the kept number of days ("mgoms_orders_log_days" filter). */
	public static function cleanup() {
		global $wpdb;
		$days = max( 1, (int) apply_filters( 'mgoms_orders_log_days', self::KEEP_DAYS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_gmt < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	/* ------------------------------------------------------------------ reading */

	/** Reads filters (type, order, from, to) from an array, e.g. $_GET. */
	public static function clean_filters( array $in ) {
		$out  = array();
		$type = sanitize_key( wp_unslash( (string) ( $in['type'] ?? '' ) ) );
		if ( isset( self::types()[ $type ] ) ) {
			$out['type'] = $type;
		}
		$order = absint( preg_replace( '/\D/', '', (string) ( $in['order'] ?? '' ) ) );
		if ( $order ) {
			$out['order'] = $order;
		}
		foreach ( array( 'from', 'to' ) as $key ) {
			$v = (string) ( $in[ $key ] ?? '' );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
				$out[ $key ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Log entries, newest first.
	 *
	 * @return array|WP_Error { rows: object[], total, pages }
	 */
	public static function query( array $filters, $page = 1, $per_page = self::PER_PAGE ) {
		global $wpdb;
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$f        = self::clean_filters( $filters );
		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );
		$type     = $f['type'] ?? '';
		$order    = (int) ( $f['order'] ?? 0 );
		// Dates are the shop's local days; the table keeps GMT. Empty filters match everything.
		$from = isset( $f['from'] ) ? get_gmt_from_date( $f['from'] . ' 00:00:00' ) : '1970-01-01 00:00:00';
		$to   = isset( $f['to'] ) ? get_gmt_from_date( $f['to'] . ' 23:59:59' ) : '9999-12-31 23:59:59';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own log table, no WordPress API for it.
		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM %i WHERE ( %s = '' OR type = %s ) AND ( %d = 0 OR order_id = %d ) AND created_gmt BETWEEN %s AND %s",
			self::table(), $type, $type, $order, $order, $from, $to
		) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM %i WHERE ( %s = '' OR type = %s ) AND ( %d = 0 OR order_id = %d ) AND created_gmt BETWEEN %s AND %s ORDER BY id DESC LIMIT %d OFFSET %d",
			self::table(), $type, $type, $order, $order, $from, $to, $per_page, ( $page - 1 ) * $per_page
		) );
		// phpcs:enable
		return array( 'rows' => (array) $rows, 'total' => $total, 'pages' => (int) ceil( $total / $per_page ) );
	}

	/**
	 * The latest entries of one order, as plain text for the quick view (no capability check: details() checks it).
	 *
	 * @return array[] { date, type, text, who }
	 */
	public static function for_order( $order_id, $limit = 15 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT %d', self::table(), absint( $order_id ), max( 1, (int) $limit ) ) );
		$types = self::types();
		$out   = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'date' => wp_date( get_option( 'date_format' ) . ' H:i', strtotime( $row->created_gmt . ' UTC' ) ),
				'type' => $types[ $row->type ] ?? $row->type,
				'text' => self::text( $row ),
				'who'  => self::who( $row ),
			);
		}
		return $out;
	}

	/**
	 * When the order's own status began: the newest "status" or "new" entry of the order, if it says this status.
	 * Null when the log does not know (e.g. the order got the status before the log existed).
	 */
	public static function status_since( $order_id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE order_id = %d AND type IN ( 'status', 'new' ) ORDER BY id DESC LIMIT 1", self::table(), absint( $order_id ) ) );
		if ( ! $row ) {
			return null;
		}
		$d   = json_decode( (string) $row->data, true );
		$now = 'status' === $row->type ? ( $d['to'] ?? '' ) : ( $d['status'] ?? '' );
		return $now === $status ? strtotime( $row->created_gmt . ' UTC' ) : null;
	}

	/* ------------------------------------------------------------------ personal data (WordPress privacy tools) */

	/**
	 * Removes the texts of notes from the entries of one order (notes may have the customer's data). The entries stay,
	 * so the history of the order is still complete. Returns the number of entries changed.
	 */
	public static function erase_order( $order_id ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own log table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, data FROM %i WHERE order_id = %d AND type = 'note'", self::table(), absint( $order_id ) ) );
		$n    = 0;
		foreach ( $rows as $row ) {
			$d = json_decode( (string) $row->data, true );
			$d = is_array( $d ) ? $d : array();
			if ( ! empty( $d['removed'] ) ) {
				continue;
			}
			$d['text']    = '';
			$d['removed'] = 1;
			$n           += (int) $wpdb->update( self::table(), array( 'data' => (string) wp_json_encode( $d ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		}
		// phpcs:enable
		return $n;
	}

	/** Removes the name of a user (e.g. a former employee) from the entries; they show "Removed user". */
	public static function erase_user( $user_id ) {
		global $wpdb;
		if ( ! $user_id ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET actor = '' WHERE user_id = %d AND actor_type = 'user' AND actor <> ''", self::table(), absint( $user_id ) ) );
	}

	/**
	 * Entries of the given orders and of one user, oldest first (privacy export; no capability check: WordPress checks it).
	 *
	 * @param int[] $order_ids Orders of the person.
	 * @param int   $user_id   The person's user account (0: none).
	 * @return object[]
	 */
	public static function rows_for_person( array $order_ids, $user_id = 0 ) {
		global $wpdb;
		$order_ids = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
		$rows      = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own log table.
		if ( $order_ids ) {
			$in   = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE order_id IN ( {$in} ) ORDER BY id ASC", array_merge( array( self::table() ), $order_ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is only %d placeholders.
		}
		if ( $user_id ) {
			$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE user_id = %d AND actor_type = 'user' ORDER BY id ASC LIMIT 500", self::table(), absint( $user_id ) ) ) );
		}
		// phpcs:enable
		return $rows;
	}

	/** Who did it, for the screen. */
	public static function who( $row ) {
		if ( 'rule' === $row->actor_type ) {
			/* translators: %s: rule name */
			return sprintf( __( 'Rule “%s”', 'mg-orders' ), $row->actor );
		}
		if ( 'user' === $row->actor_type ) {
			return '' !== (string) $row->actor ? $row->actor : __( 'Removed user', 'mg-orders' );
		}
		return __( 'System', 'mg-orders' );
	}

	/** Text of an entry, in the reader's language (with the MG Agent operation, when there is one). */
	public static function text( $row ) {
		$d    = json_decode( (string) $row->data, true );
		$d    = is_array( $d ) ? $d : array();
		$text = self::body( $row, $d );
		if ( '' !== (string) ( $d['op'] ?? '' ) ) {
			/* translators: %s: MG Agent operation ID */
			$text .= ' · ' . sprintf( __( 'MG Agent, operation %s', 'mg-orders' ), $d['op'] );
		}
		return $text;
	}

	private static function body( $row, array $d ) {
		switch ( $row->type ) {
			case 'new':
				/* translators: 1: status, 2: source */
				return sprintf( __( 'Status: %1$s · source: %2$s', 'mg-orders' ), MGOMS_Orders_Service::status_label( $d['status'] ?? '' ), MGOMS_Orders_Service::source_label( $d['source'] ?? '' ) );
			case 'paid':
				/* translators: %s: payment method */
				return sprintf( __( 'Payment: %s', 'mg-orders' ), '' !== ( $d['method'] ?? '' ) ? $d['method'] : '–' );
			case 'status':
				$text = MGOMS_Orders_Service::status_label( $d['from'] ?? '' ) . ' → ' . MGOMS_Orders_Service::status_label( $d['to'] ?? '' );
				return 'mg-orders' === ( $d['via'] ?? '' ) ? $text . ' · ' . __( 'in MG Orders', 'mg-orders' ) : $text;
			case 'note':
				$label = empty( $d['customer'] ) ? __( 'Internal note', 'mg-orders' ) : __( 'Note to the customer', 'mg-orders' );
				return $label . ': ' . ( empty( $d['removed'] ) ? ( $d['text'] ?? '' ) : __( '(text removed with the personal data)', 'mg-orders' ) );
			case 'tracking':
				if ( ! empty( $d['source'] ) ) {
					/* translators: 1: carrier and number, 2: shipping plugin */
					return sprintf( __( 'New shipment: %1$s (from %2$s)', 'mg-orders' ), $d['to'] ?? '', $d['source'] );
				}
				return '' !== ( $d['to'] ?? '' )
					/* translators: 1: carrier and number, 2: previous value */
					? sprintf( __( 'Saved: %1$s (before: %2$s)', 'mg-orders' ), $d['to'], '' !== ( $d['from'] ?? '' ) ? $d['from'] : __( 'none', 'mg-orders' ) )
					/* translators: %s: previous value */
					: sprintf( __( 'Removed (before: %s)', 'mg-orders' ), $d['from'] ?? '' );
			case 'refund':
				return sprintf(
					/* translators: 1: amount, 2: way of the refund */
					__( '%1$s (%2$s)', 'mg-orders' ),
					$d['amount'] ?? '',
					( ! empty( $d['gateway'] ) ? __( 'through the payment gateway', 'mg-orders' ) : __( 'manual refund', 'mg-orders' ) ) . ( ! empty( $d['restock'] ) ? ', ' . __( 'back on stock', 'mg-orders' ) : '' )
				);
			case 'action':
				return (string) ( $d['label'] ?? $d['action'] ?? '' );
			case 'customer':
				return ! empty( $d['undo'] )
					? __( 'Last change undone', 'mg-orders' )
					/* translators: %d: number of changed fields */
					: sprintf( _n( '%d field changed', '%d fields changed', count( (array) ( $d['fields'] ?? array() ) ), 'mg-orders' ), count( (array) ( $d['fields'] ?? array() ) ) );
			case 'packing':
				$where = '' !== (string) ( $d['station'] ?? '' ) ? ' · ' . $d['station'] : '';
				$before = '';
				if ( ! empty( $d['before_id'] ) ) {
					$u      = get_userdata( (int) $d['before_id'] );
					$before = $u ? $u->display_name : __( 'Removed user', 'mg-orders' );
				}
				switch ( $d['action'] ?? '' ) {
					case 'start':
						return __( 'Packing started', 'mg-orders' ) . $where;
					case 'stop':
						return '' !== $before
							/* translators: %s: person */
							? sprintf( __( 'Packing stopped (it was %s)', 'mg-orders' ), $before )
							: __( 'Packing stopped', 'mg-orders' );
					case 'take':
						/* translators: %s: person */
						return sprintf( __( 'Packing taken over from %s', 'mg-orders' ), $before ) . $where;
					default:
						$time = isset( $d['seconds'] ) && null !== $d['seconds']
							/* translators: %s: minutes and seconds, e.g. 2:05 */
							? ' · ' . sprintf( __( 'in %s', 'mg-orders' ), sprintf( '%d:%02d', intdiv( (int) $d['seconds'], 60 ), (int) $d['seconds'] % 60 ) )
							: '';
						/* translators: 1: number of items, 2: scanned, 3: confirmed by hand */
						return sprintf( __( 'Packed: %1$s items (%2$s scanned, %3$s by hand)', 'mg-orders' ), wc_stock_amount( $d['items'] ?? 0 ), wc_stock_amount( $d['scanned'] ?? 0 ), wc_stock_amount( $d['manual'] ?? 0 ) ) . $time . $where;
				}
			case 'rule':
			case 'error':
				if ( 'chain' === ( $d['error'] ?? '' ) ) {
					return __( 'Too many rules in a row for one order: the chain was stopped. Check whether two rules start each other.', 'mg-orders' );
				}
				$parts = array();
				foreach ( (array) ( $d['done'] ?? array() ) as $a ) {
					if ( 'status' === $a[0] ) {
						/* translators: %s: status name */
						$parts[] = sprintf( __( 'status → %s', 'mg-orders' ), MGOMS_Orders_Service::status_label( $a[2] ?? '' ) );
					} elseif ( 'note' === $a[0] ) {
						$parts[] = __( 'internal note', 'mg-orders' );
					} elseif ( 'customer_note' === $a[0] ) {
						$parts[] = __( 'note to the customer (e-mail)', 'mg-orders' );
					}
				}
				if ( ! empty( $d['errors'] ) ) {
					$parts[] = __( 'error: the status to set does not exist any more', 'mg-orders' );
				}
				/* translators: 1: rule name, 2: what was done */
				return sprintf( __( '“%1$s”: %2$s', 'mg-orders' ), $d['rule'] ?? '', $parts ? implode( ', ', $parts ) : __( 'nothing to change', 'mg-orders' ) );
			case 'settings':
				$what = array(
					/* translators: %s: status or rule name */
					'status_added'   => __( 'Status added: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'status_changed' => __( 'Status changed: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'status_deleted' => __( 'Status deleted: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'rule_added'     => __( 'Rule added: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'rule_changed'   => __( 'Rule changed: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'rule_on'        => __( 'Rule turned on: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'rule_off'       => __( 'Rule turned off: %s', 'mg-orders' ),
					/* translators: %s: status or rule name */
					'rule_deleted'   => __( 'Rule deleted: %s', 'mg-orders' ),
					/* translators: %s: settings card */
					'settings_saved' => __( 'Settings saved: %s', 'mg-orders' ),
				);
				$key = $d['what'] ?? '';
				if ( 'backup_loaded' === $key ) {
					/* translators: 1: number of statuses and groups, 2: number of rules */
					return sprintf( __( 'Backup loaded (added or changed: statuses and groups %1$d, rules %2$d)', 'mg-orders' ), (int) ( $d['statuses'] ?? 0 ), (int) ( $d['rules'] ?? 0 ) );
				}
				if ( 'backup_undone' === $key ) {
					return __( 'Last backup load undone', 'mg-orders' );
				}
				if ( 'uninstall_delete' === $key ) {
					return __( 'Deleting the plugin will also delete its data', 'mg-orders' );
				}
				if ( 'uninstall_keep' === $key ) {
					return __( 'Deleting the plugin will keep its data', 'mg-orders' );
				}
				return isset( $what[ $key ] ) ? sprintf( $what[ $key ], $d['name'] ?? '' ) : '';
		}
		return '';
	}
}

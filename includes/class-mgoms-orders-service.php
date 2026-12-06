<?php
/**
 * All MG Orders actions as plain PHP functions, independent of the screen.
 * The admin page, AJAX, WP-CLI and any other code (e.g. a future MG Agent) call the same functions.
 *
 * Rules kept in every action:
 * - capability is checked here, not only on the screen;
 * - writes can be previewed first (dry run: "before → after", including WooCommerce e-mails that would be sent);
 * - every change leaves an order note (who, what, previous value), visible in the WooCommerce order history;
 * - only the WooCommerce order API is used (wc_get_orders, WC_Order), so it works with HPOS and with the posts storage;
 * - errors are WP_Error objects with a readable (translated) message.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Service {

	/** Capability for viewing and changing orders (administrators and shop managers have it). */
	const CAP = 'edit_shop_orders';

	/** Orders changed at once; larger sets go to Action Scheduler in parts of this size. */
	const BATCH = 20;

	const AS_GROUP = 'mg-orders';

	/** Background job ID of MG Agent (set by MGOMS_Orders_Agent around a large change); kept in the action arguments. */
	public static $job = '';

	public static function init() {
		add_action( 'mgoms_orders_bulk_status', array( __CLASS__, 'run_bulk_status' ), 10, 5 );
	}

	/* ------------------------------------------------------------------ permissions */

	/** @return true|WP_Error */
	public static function check_cap() {
		if ( current_user_can( self::CAP ) || current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return new WP_Error( 'mgoms_orders_forbidden', __( 'You are not allowed to manage orders.', 'mg-orders' ) );
	}

	/** @return WC_Order|WP_Error */
	public static function order( $id ) {
		$order = wc_get_order( absint( $id ) );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			/* translators: %d: order ID */
			return new WP_Error( 'mgoms_orders_no_order', sprintf( __( 'Order %d does not exist.', 'mg-orders' ), absint( $id ) ) );
		}
		return $order;
	}

	/**
	 * Order by the number the shop shows (also with "#") or by its ID: plugins with own order numbers
	 * show other numbers than the IDs, and a scanner reads the shown number.
	 *
	 * @return WC_Order|WP_Error
	 */
	public static function order_by_ref( $ref ) {
		$ref = trim( ltrim( trim( (string) $ref ), '#' ) );
		if ( '' === $ref ) {
			return new WP_Error( 'mgoms_orders_no_ref', __( 'Give the order number.', 'mg-orders' ) );
		}
		$is_order = function ( $order ) {
			return $order instanceof WC_Order && ! $order instanceof WC_Order_Refund;
		};
		if ( ctype_digit( $ref ) ) {
			$order = wc_get_order( (int) $ref );
			if ( $is_order( $order ) && (string) $order->get_order_number() === $ref ) {
				return $order;
			}
		}
		foreach ( array_slice( array_map( 'absint', (array) WC_Data_Store::load( 'order' )->search_orders( $ref ) ), 0, 50 ) as $id ) {
			$order = wc_get_order( $id );
			if ( $is_order( $order ) && (string) $order->get_order_number() === $ref ) {
				return $order;
			}
		}
		if ( ctype_digit( $ref ) ) {
			$order = wc_get_order( (int) $ref );
			if ( $is_order( $order ) ) {
				return $order; // An ID whose shown number differs.
			}
		}
		/* translators: %s: order number */
		return new WP_Error( 'mgoms_orders_no_order', sprintf( __( 'Order %s does not exist.', 'mg-orders' ), $ref ) );
	}

	/* ------------------------------------------------------------------ statuses */

	/** Order statuses without the "wc-" prefix => label (checkout drafts left out). */
	public static function statuses() {
		$out = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$key = 'wc-' === substr( $key, 0, 3 ) ? substr( $key, 3 ) : $key;
			if ( 'checkout-draft' !== $key ) {
				$out[ $key ] = $label;
			}
		}
		return $out;
	}

	/** Board columns, left to right: statuses marked "on the board" in the Statuses tab (filter: "mgoms_orders_board_statuses"). */
	public static function board_statuses() {
		$all  = self::statuses();
		$cols = (array) apply_filters( 'mgoms_orders_board_statuses', MGOMS_Orders_Statuses::board() );
		return array_values( array_filter( array_map( 'sanitize_key', $cols ), function ( $s ) use ( $all ) {
			return isset( $all[ $s ] );
		} ) );
	}

	public static function status_label( $status ) {
		$all = self::statuses();
		return $all[ $status ] ?? $status;
	}

	/**
	 * WooCommerce e-mails that a status change would send (only e-mails switched on in WooCommerce).
	 * WooCommerce decides by itself; this is the preview of its standard rules.
	 *
	 * @return string[] e-mail titles
	 */
	public static function emails_for( $from, $to ) {
		$rules = array(
			'customer_processing_order' => array( 'processing', array( 'pending', 'on-hold', 'failed', 'cancelled' ) ),
			'customer_completed_order'  => array( 'completed', null ),
			'customer_on_hold_order'    => array( 'on-hold', array( 'pending', 'failed', 'cancelled' ) ),
			'customer_cancelled_order'  => array( 'cancelled', array( 'processing', 'on-hold' ) ),
			'customer_failed_order'     => array( 'failed', array( 'pending', 'on-hold' ) ),
			'customer_refunded_order'   => array( 'refunded', null ),
		);
		$out = array();
		if ( $from === $to || ! function_exists( 'WC' ) || ! WC()->mailer() ) {
			return $out;
		}
		foreach ( WC()->mailer()->get_emails() as $email ) {
			if ( ! isset( $rules[ $email->id ] ) || ! $email->is_enabled() ) {
				continue;
			}
			list( $target, $sources ) = $rules[ $email->id ];
			if ( $target === $to && ( null === $sources || in_array( $from, $sources, true ) ) ) {
				$out[] = $email->get_title();
			}
		}
		return (array) apply_filters( 'mgoms_orders_status_emails', $out, $from, $to );
	}

	/**
	 * Changes the status of one or more orders with the normal WooCommerce function (its e-mails work as usual).
	 *
	 * @param int[]  $ids     Order IDs.
	 * @param string $to      New status without "wc-".
	 * @param bool   $dry_run True: only say what would change.
	 * @return array|WP_Error array( 'changes' => [ id, number, from, to, emails[] ], 'skipped' => [ id => reason ], 'queued' => int )
	 */
	public static function change_status( array $ids, $to, $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$to = sanitize_key( 'wc-' === substr( (string) $to, 0, 3 ) ? substr( (string) $to, 3 ) : (string) $to );
		if ( ! isset( self::statuses()[ $to ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_status', __( 'Unknown order status.', 'mg-orders' ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'mgoms_orders_no_orders', __( 'Choose at least one order.', 'mg-orders' ) );
		}

		$result = array( 'changes' => array(), 'skipped' => array(), 'queued' => 0 );

		// Many orders: preview all, but save in parts in the background, with progress visible in the order notes.
		if ( ! $dry_run && count( $ids ) > self::BATCH && function_exists( 'as_enqueue_async_action' ) ) {
			foreach ( array_chunk( $ids, self::BATCH ) as $chunk ) {
				$args = array( $chunk, $to, get_current_user_id() );
				if ( '' !== MGOMS_Orders_Log::$operation || '' !== self::$job ) {
					$args[] = MGOMS_Orders_Log::$operation; // MG Agent operation: the log entries of the background parts keep it.
				}
				if ( '' !== self::$job ) {
					$args[] = self::$job; // MG Agent job: its progress counts only its own parts.
				}
				as_enqueue_async_action( 'mgoms_orders_bulk_status', $args, self::AS_GROUP );
			}
			$result['queued'] = count( $ids );
			return $result;
		}

		foreach ( $ids as $id ) {
			$order = self::order( $id );
			if ( is_wp_error( $order ) ) {
				$result['skipped'][ $id ] = $order->get_error_message();
				continue;
			}
			$from = $order->get_status();
			if ( $from === $to ) {
				$result['skipped'][ $id ] = __( 'The order already has this status.', 'mg-orders' );
				continue;
			}
			$change = array(
				'id'     => $order->get_id(),
				'number' => $order->get_order_number(),
				'from'   => $from,
				'to'     => $to,
				'emails' => self::emails_for( $from, $to ),
				'warnings' => MGOMS_Orders_Empik::warnings( $order, $to ),
			);
			if ( ! $dry_run ) {
				do_action( 'mgoms_orders_before_status_change', $order, $from, $to );
				// WooCommerce appends "Order status changed from … to …" to this note, so the history shows who and what.
				MGOMS_Orders_Log::$via = 'mg-orders';
				$order->update_status( $to, self::who(), true );
				MGOMS_Orders_Log::$via = '';
				do_action( 'mgoms_orders_status_changed', $order, $from, $to );
			}
			$result['changes'][] = $change;
		}
		return $result;
	}

	/**
	 * Changes several orders, each to its own status (undoing a bulk change, restoring statuses). Same rules as change_status().
	 *
	 * @param array $map     Order ID => new status.
	 * @param bool  $dry_run True: only say what would change.
	 * @return array|WP_Error Like change_status(), for all orders together.
	 */
	public static function change_statuses( array $map, $dry_run = false ) {
		$groups = array();
		foreach ( $map as $id => $to ) {
			$groups[ sanitize_key( (string) $to ) ][] = absint( $id );
		}
		$out = array( 'changes' => array(), 'skipped' => array(), 'queued' => 0 );
		foreach ( $groups as $to => $ids ) {
			$r = self::change_status( $ids, $to, $dry_run );
			if ( is_wp_error( $r ) ) {
				if ( 'mgoms_orders_bad_status' !== $r->get_error_code() ) {
					return $r; // Permissions: nothing at all.
				}
				foreach ( $ids as $id ) {
					$out['skipped'][ $id ] = $r->get_error_message(); // A status that no longer exists: only these orders.
				}
				continue;
			}
			$out['changes']  = array_merge( $out['changes'], $r['changes'] );
			$out['skipped'] += $r['skipped'];
			$out['queued']  += $r['queued'];
		}
		return $out;
	}

	/**
	 * What undoing a status change means now: every order goes back to its old status, but only when it still has
	 * the status set then (an order changed again in the meantime is left alone, never guessed).
	 *
	 * @param array[] $done [ id, from, to ] of the change to undo.
	 * @return array { map: id => old status, skipped: id => reason }
	 */
	public static function undo_map( array $done ) {
		$out = array( 'map' => array(), 'skipped' => array() );
		foreach ( $done as $row ) {
			list( $id, $from, $to ) = array_pad( array_values( (array) $row ), 3, '' );
			$order = self::order( absint( $id ) );
			if ( is_wp_error( $order ) ) {
				$out['skipped'][ absint( $id ) ] = $order->get_error_message();
			} elseif ( $order->get_status() !== $to ) {
				/* translators: %s: status name */
				$out['skipped'][ $order->get_id() ] = sprintf( __( 'The status was changed again in the meantime (now: %s).', 'mg-orders' ), self::status_label( $order->get_status() ) );
			} else {
				$out['map'][ $order->get_id() ] = sanitize_key( (string) $from );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ statuses kept after deleting the plugin */

	/** Order meta written by uninstall.php: the own status an order had when the plugin was deleted with its data kept. */
	const BEFORE_DELETE = '_mgoms_orders_status_before_delete';

	/** IDs of orders with a remembered status (one query on the order meta table of the storage in use). */
	private static function orders_with_meta( $key ) {
		global $wpdb;
		$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$col   = $hpos ? 'order_id' : 'post_id';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- order meta of the storage in use; no WooCommerce API finds "meta exists" in both storages.
		return array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s LIMIT 1000', $col, $table, (string) $key ) ) );
	}

	/**
	 * Orders that had an own status when MG Orders was deleted (with its data kept) and can get it back now.
	 * Only orders still in the status uninstall.php gave them (Processing or On hold) and only to a status that exists again.
	 *
	 * @return array|WP_Error { map: id => status, skipped: id => reason, ids: all remembered orders }
	 */
	public static function restorable() {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$out      = array( 'map' => array(), 'skipped' => array(), 'ids' => array() );
		$statuses = self::statuses();
		foreach ( self::orders_with_meta( self::BEFORE_DELETE ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
				continue;
			}
			$was = sanitize_key( (string) $order->get_meta( self::BEFORE_DELETE ) );
			if ( '' === $was ) {
				continue;
			}
			$out['ids'][] = $id;
			if ( ! isset( $statuses[ $was ] ) ) {
				/* translators: %s: status slug */
				$out['skipped'][ $id ] = sprintf( __( 'The status “%s” does not exist now.', 'mg-orders' ), $was );
			} elseif ( ! in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
				/* translators: %s: status name */
				$out['skipped'][ $id ] = sprintf( __( 'The status was changed again in the meantime (now: %s).', 'mg-orders' ), self::status_label( $order->get_status() ) );
			} else {
				$out['map'][ $id ] = $was;
			}
		}
		return $out;
	}

	/**
	 * Gives the orders back the own status they had before MG Orders was deleted, or only forgets it ($forget).
	 * Afterwards the remembered status is removed from every order, so the question is asked once.
	 *
	 * @return array|WP_Error Like change_status(); with $dry_run nothing is changed.
	 */
	public static function restore_statuses( $dry_run = false, $forget = false ) {
		$r = self::restorable();
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$result = $forget ? array( 'changes' => array(), 'skipped' => array(), 'queued' => 0 ) : self::change_statuses( $r['map'], $dry_run );
		if ( is_wp_error( $result ) || $dry_run ) {
			return $result;
		}
		foreach ( $r['ids'] as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete_meta_data( self::BEFORE_DELETE );
				$order->save_meta_data();
			}
		}
		return $result;
	}

	/** Action Scheduler part of a large status change. */
	public static function run_bulk_status( $ids, $to, $user_id, $operation = '', $job = '' ) {
		wp_set_current_user( (int) $user_id );
		MGOMS_Orders_Log::$operation = sanitize_key( (string) $operation );
		self::change_status( (array) $ids, (string) $to );
		MGOMS_Orders_Log::$operation = '';
	}

	/** "MG Orders (user name):" prefix of the notes left by the plugin. */
	private static function who() {
		$user = wp_get_current_user();
		/* translators: %s: user display name */
		return sprintf( __( 'MG Orders (%s):', 'mg-orders' ), $user && $user->exists() ? $user->display_name : __( 'system', 'mg-orders' ) );
	}

	/* ------------------------------------------------------------------ notes */

	/**
	 * Adds an order note. A note for the customer is e-mailed by WooCommerce.
	 *
	 * @return int|WP_Error note ID
	 */
	public static function add_note( $id, $text, $for_customer = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$text = trim( sanitize_textarea_field( (string) $text ) );
		if ( '' === $text ) {
			return new WP_Error( 'mgoms_orders_empty_note', __( 'Write the note first.', 'mg-orders' ) );
		}
		$note_id = $order->add_order_note( $text, $for_customer ? 1 : 0, true );
		if ( ! $note_id ) {
			return new WP_Error( 'mgoms_orders_note_failed', __( 'The note could not be saved.', 'mg-orders' ) );
		}
		do_action( 'mgoms_orders_note_added', $order, $note_id, (bool) $for_customer );
		return (int) $note_id;
	}

	/* ------------------------------------------------------------------ tracking */

	/**
	 * Saves (or with an empty number removes) the tracking number of an order.
	 *
	 * @return array|WP_Error array( 'id', 'number', 'from' => tracking|null, 'to' => tracking|null )
	 */
	public static function save_tracking( $id, $carrier, $number, $url = '', $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$before = MGOMS_Orders_Tracking::get( $order );
		$after  = MGOMS_Orders_Tracking::build( $carrier, $number, $url );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		$result = array(
			'id'     => $order->get_id(),
			'number' => $order->get_order_number(),
			'from'   => $before,
			'to'     => $after,
		);
		if ( $dry_run || $before === $after ) {
			return $result;
		}
		MGOMS_Orders_Tracking::set( $order, $after );
		$order->add_order_note(
			self::who() . ' ' . ( $after
				/* translators: 1: carrier, 2: tracking number, 3: previous value */
				? sprintf( __( 'tracking number saved: %1$s %2$s (before: %3$s).', 'mg-orders' ), $after['label'], $after['number'], $before ? $before['label'] . ' ' . $before['number'] : __( 'none', 'mg-orders' ) )
				/* translators: %s: previous value */
				: sprintf( __( 'tracking number removed (before: %s).', 'mg-orders' ), $before['label'] . ' ' . $before['number'] ) ),
			0,
			true
		);
		do_action( 'mgoms_orders_tracking_saved', $order, $after, $before );
		return $result;
	}

	/* ------------------------------------------------------------------ search */

	/** Allowed filter keys => label (used by the screen and documented for other code). */
	public static function filter_keys() {
		return array( 's', 'status', 'product', 'shipping', 'payment', 'country', 'source', 'shipment', 'channel', 'from', 'to', 'late', 'sent' );
	}

	/** Reads filters from an array (e.g. $_GET), keeping only known, sanitized values. */
	public static function clean_filters( array $in ) {
		$out = array();
		foreach ( self::filter_keys() as $key ) {
			if ( ! isset( $in[ $key ] ) || ! is_scalar( $in[ $key ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( (string) $in[ $key ] ) ) );
			if ( in_array( $key, array( 'status', 'shipping', 'payment', 'source' ), true ) ) {
				$value = preg_replace( '/[^A-Za-z0-9_:\-]/', '', $value );
			} elseif ( 'channel' === $key ) {
				$value = preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
			} elseif ( 'shipment' === $key ) {
				$value = in_array( $value, array( 'yes', 'no' ), true ) ? $value : '';
			} elseif ( 'late' === $key ) {
				$value = 'yes' === $value ? 'yes' : ''; // 1.0: "Waiting too long" (is_overdue()), the tile of the list.
			} elseif ( 'sent' === $key ) {
				$value = 'today' === $value ? 'today' : ''; // 1.0: "Sent today" (shipped_rows()), the tile of the list.
			} elseif ( 'country' === $key ) {
				$value = strtoupper( preg_replace( '/[^A-Za-z]/', '', $value ) );
			} elseif ( in_array( $key, array( 'from', 'to' ), true ) ) {
				$value = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
			}
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Finds orders by filters: s (number, customer, e-mail…), status, product (name, SKU, EAN or ID),
	 * shipping (method ID), payment (method ID), country (shipping country), source (created_via), from/to (Y-m-d),
	 * channel (sales channel of the MG OMS Center connector 1.3.0: "sklep" = orders of no channel; ignored without channels),
	 * late ("yes": waiting too long, see is_overdue()), sent ("today": moved into a "sent" status today, see shipped()).
	 *
	 * @param array    $filters  Filters (see clean_filters()).
	 * @param int      $page     Page number.
	 * @param int      $per_page Orders per page.
	 * @param string[] $statuses Statuses to search when the filters do not say (default: all).
	 * @param string   $order    'DESC' (newest first, default) or 'ASC' (oldest first, packing queue).
	 * @return array|WP_Error array( 'orders' => WC_Order[], 'total' => int, 'pages' => int )
	 */
	public static function find( array $filters, $page = 1, $per_page = 25, array $statuses = array(), $order = 'DESC' ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$filters = self::clean_filters( $filters );
		$empty   = array( 'orders' => array(), 'total' => 0, 'pages' => 0 );
		$args    = array(
			'type'     => 'shop_order',
			'limit'    => max( 1, min( 200, (int) $per_page ) ),
			'paged'    => max( 1, (int) $page ),
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'ASC' === strtoupper( (string) $order ) ? 'ASC' : 'DESC',
			'status'   => $statuses ? $statuses : array_keys( self::statuses() ),
		);
		if ( ! empty( $filters['status'] ) ) {
			if ( ! isset( self::statuses()[ $filters['status'] ] ) ) {
				return $empty;
			}
			$args['status'] = array( $filters['status'] );
		}
		if ( ! empty( $filters['payment'] ) ) {
			$args['payment_method'] = $filters['payment'];
		}
		if ( ! empty( $filters['country'] ) ) {
			$args['shipping_country'] = $filters['country'];
		}
		if ( ! empty( $filters['source'] ) ) {
			$args['created_via'] = $filters['source'];
		}
		if ( ! empty( $filters['from'] ) || ! empty( $filters['to'] ) ) {
			$from                 = ! empty( $filters['from'] ) ? $filters['from'] : '1970-01-01';
			$to                   = ! empty( $filters['to'] ) ? $filters['to'] : '2999-12-31';
			$args['date_created'] = $from . '...' . $to;
		}
		if ( ! empty( $filters['late'] ) ) {
			// "Waiting too long" (is_overdue()): "Processing" and placed before the limit; a query condition, not a list of IDs.
			if ( ! in_array( 'processing', (array) $args['status'], true ) ) {
				return $empty;
			}
			$args['status'] = array( 'processing' );
			$cutoff         = time() - self::overdue_days() * DAY_IN_SECONDS;
			if ( isset( $args['date_created'] ) ) {
				$tz    = wp_timezone();
				$start = ( new DateTime( $from . ' 00:00:00', $tz ) )->getTimestamp();
				$end   = min( $cutoff - 1, self::day_end( ( new DateTime( $to . ' 00:00:00', $tz ) )->getTimestamp() ) - 1 );
				if ( $end < $start ) {
					return $empty;
				}
				$args['date_created'] = $start . '...' . $end;
			} else {
				$args['date_created'] = '<' . $cutoff;
			}
		}

		// Filters that need order items or the search index give a list of order IDs; all lists must match.
		$id_sets = array();
		if ( ! empty( $filters['s'] ) ) {
			$id_sets[] = array_map( 'absint', (array) WC_Data_Store::load( 'order' )->search_orders( $filters['s'] ) );
		}
		if ( ! empty( $filters['product'] ) ) {
			$id_sets[] = self::orders_with_products( self::products_matching( $filters['product'] ) );
		}
		if ( ! empty( $filters['shipping'] ) ) {
			$id_sets[] = self::orders_with_shipping( $filters['shipping'] );
		}
		if ( ! empty( $filters['shipment'] ) ) {
			$with = MGOMS_Orders_Shipments::order_ids_with_shipment();
			if ( 'yes' === $filters['shipment'] ) {
				$id_sets[] = $with ? $with : array( 0 );
			} elseif ( $with ) {
				$args['exclude'] = $with; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- only when the "no tracking number" filter is used; shops have far fewer shipped than all orders.
			}
		}
		if ( ! empty( $filters['sent'] ) ) {
			$today     = ( new DateTime( 'today', wp_timezone() ) )->getTimestamp();
			$sent      = wp_list_pluck( self::shipped_rows( $today, self::day_end( $today ), false, false ), 'id' );
			$id_sets[] = $sent ? $sent : array( 0 );
		}
		if ( ! empty( $filters['channel'] ) && isset( self::channel_choices()[ $filters['channel'] ] ) ) {
			if ( 'sklep' === $filters['channel'] ) {
				$in = array();
				foreach ( array_keys( self::channel_choices() ) as $cid ) {
					if ( 'sklep' !== $cid ) {
						$in = array_merge( $in, (array) self::channel_order_ids( $cid ) );
					}
				}
				if ( $in ) {
					$args['exclude'] = array_values( array_unique( array_merge( isset( $args['exclude'] ) ? (array) $args['exclude'] : array(), $in ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- only with the "Shop" channel filter: orders of the sales channels.
				}
			} else {
				$ids       = self::channel_order_ids( $filters['channel'] );
				$id_sets[] = $ids ? $ids : array( 0 );
			}
		}
		if ( $id_sets ) {
			$ids = array_shift( $id_sets );
			foreach ( $id_sets as $set ) {
				$ids = array_intersect( $ids, $set );
			}
			$ids = array_values( array_unique( array_filter( $ids ) ) );
			if ( ! $ids ) {
				return $empty;
			}
			$args['post__in'] = $ids; // Both order storages understand it (HPOS maps it to "id").
		}

		$res = wc_get_orders( $args );
		return array(
			'orders' => $res->orders,
			'total'  => (int) $res->total,
			'pages'  => (int) $res->max_num_pages,
		);
	}

	/** Product and variation IDs whose ID, SKU, EAN (GTIN) or name match the text. */
	public static function products_matching( $text ) {
		global $wpdb;
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return array();
		}
		$ids = array();
		if ( ctype_digit( $text ) ) {
			$ids[] = (int) $text;
		}
		$like = '%' . $wpdb->esc_like( $text ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$ids = array_merge(
			$ids,
			$wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM {$wpdb->wc_product_meta_lookup} WHERE sku LIKE %s OR global_unique_id = %s LIMIT 500", $like, $text ) ),
			$wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s LIMIT 500", $like ) ),
			$wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_mg_importownik_ean','_ean','_gtin','_barcode') AND meta_value = %s LIMIT 500", $text ) )
		);
		// phpcs:enable
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/** Orders with at least one of the products (parent product or variation). */
	public static function orders_with_products( array $product_ids ) {
		global $wpdb;
		$product_ids = array_slice( array_values( array_filter( array_map( 'absint', $product_ids ) ) ), 0, 500 );
		if ( ! $product_ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $product_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $sql has only %d placeholders and is prepared here.
		$sql = "SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
			WHERE i.order_item_type = 'line_item' AND m.meta_key IN ('_product_id','_variation_id') AND m.meta_value IN ($in)";
		return array_map( 'absint', $wpdb->get_col( $wpdb->prepare( $sql, $product_ids ) ) );
		// phpcs:enable
	}

	/** Orders with the shipping method (method ID, e.g. "flat_rate"). */
	public static function orders_with_shipping( $method_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'absint', $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
			WHERE i.order_item_type = 'shipping' AND m.meta_key = 'method_id' AND m.meta_value = %s",
			(string) $method_id
		) ) );
	}

	/* ------------------------------------------------------------------ filter choices */

	/** Shipping methods used in orders: method ID => title. */
	public static function shipping_choices() {
		global $wpdb;
		$out = array();
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			$out[ $id ] = $method->get_method_title();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$used = $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = 'method_id' LIMIT 100" );
		foreach ( $used as $id ) {
			if ( '' !== $id && ! isset( $out[ $id ] ) ) {
				$out[ $id ] = $id;
			}
		}
		asort( $out );
		return $out;
	}

	/** Payment gateways: ID => title. */
	public static function payment_choices() {
		$out = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$out[ $id ] = wp_strip_all_tags( $gateway->get_method_title() );
		}
		asort( $out );
		return $out;
	}

	/** Order sources (created_via) found in orders, plus the standard ones: value => label. */
	public static function sources() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$used = $wpdb->get_col( "SELECT DISTINCT created_via FROM {$wpdb->prefix}wc_order_operational_data LIMIT 100" );
		} else {
			$used = $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_created_via' LIMIT 100" );
		}
		// phpcs:enable
		$out = array();
		foreach ( array_merge( array( 'checkout', 'store-api', 'admin' ), (array) $used ) as $via ) {
			$via = (string) $via;
			if ( '' !== $via ) {
				$out[ $via ] = self::source_label( $via );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ sales channels (MG OMS Center connector 1.3.0, standard #42) */

	/**
	 * Sales channels reported to the MG OMS Center connector by sales modules (for example MG Allegro):
	 * id => array( name, color, icon, orders ). Empty without such modules or with an older connector, so everything stays as before.
	 */
	public static function channels() {
		if ( ! class_exists( 'MGOMS_Center', false ) || ! method_exists( 'MGOMS_Center', 'channels' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) MGOMS_Center::channels() as $c ) {
			if ( ! is_array( $c ) || empty( $c['id'] ) || 'sklep' === $c['id'] || empty( $c['nazwa'] ) ) {
				continue;
			}
			$out[ (string) $c['id'] ] = array(
				'name'   => (string) $c['nazwa'],
				'color'  => sanitize_hex_color( (string) ( $c['kolor'] ?? '' ) ) ? sanitize_hex_color( (string) $c['kolor'] ) : '#64748b',
				'icon'   => (string) ( $c['ikona'] ?? '' ),
				'orders' => ! empty( $c['zamowienia'] ),
			);
		}
		return $out;
	}

	/** Choices of the "Channel" filter: the shop itself and every channel whose orders can be found; empty without channels. */
	public static function channel_choices() {
		$out = array();
		foreach ( self::channels() as $id => $c ) {
			if ( $c['orders'] ) {
				$out[ $id ] = $c['name'];
			}
		}
		if ( MGOMS_Orders_Empik::active() && ! isset( $out['empik'] ) ) {
			$out['empik'] = 'Empik'; // Orders of the Empik plugin (read only).
		}
		return $out ? array( 'sklep' => __( 'Shop', 'mg-orders' ) ) + $out : array();
	}

	/** Sales channel of an order (name, color, icon, seller account) or null for a normal shop order or without channels. */
	public static function order_channel( WC_Order $order ) {
		$c = class_exists( 'MGOMS_Center', false ) && method_exists( 'MGOMS_Center', 'order_channel' ) ? MGOMS_Center::order_channel( $order ) : null;
		if ( ! is_array( $c ) || empty( $c['id'] ) || empty( $c['nazwa'] ) ) {
			return MGOMS_Orders_Empik::channel( $order ); // Orders of the Empik plugin (no MG module behind them).
		}
		$out = array(
			'id'      => (string) $c['id'],
			'name'    => (string) $c['nazwa'],
			'color'   => sanitize_hex_color( (string) ( $c['kolor'] ?? '' ) ) ? sanitize_hex_color( (string) $c['kolor'] ) : '#64748b',
			'icon'    => (string) ( $c['ikona'] ?? '' ),
			'account' => (string) ( $c['konto'] ?? '' ),
			'solid'   => 'pelny' === ( $c['styl'] ?? '' ), // Full badge: background in the channel colour, white text.
		);
		if ( 'empik' === $out['id'] ) {
			$out['number'] = MGOMS_Orders_Empik::order_id( $order );
		}
		return $out;
	}

	/**
	 * IDs of the orders of a sales channel. The condition comes from the connector (the meta the channel module declared),
	 * so MG Orders never reads another module's data itself (rule 8). Null when the connector cannot say.
	 */
	private static function channel_order_ids( $id ) {
		global $wpdb;
		if ( 'empik' === $id && MGOMS_Orders_Empik::active() && ! isset( self::channels()['empik'] ) ) {
			return MGOMS_Orders_Empik::order_ids();
		}
		if ( ! method_exists( 'MGOMS_Center', 'channels_ready' ) || ! MGOMS_Center::channels_ready() || ! method_exists( 'MGOMS_Center_Channels', 'order_where' ) ) {
			return null;
		}
		$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$where = MGOMS_Center_Channels::order_where( (string) $id, $hpos, $hpos ? 'o.id' : 'p.ID' );
		if ( ! is_array( $where ) || 2 !== count( $where ) || ! is_string( $where[0] ) || '' === $where[0] ) {
			return null;
		}
		$sql = $hpos
			? "SELECT o.id FROM {$wpdb->prefix}wc_orders o WHERE o.type = 'shop_order' AND ( {$where[0]} )"
			: "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'shop_order' AND ( {$where[0]} )";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the condition is built by the MG OMS Center connector with placeholders; values go through prepare().
		$ids = $where[1] ? $wpdb->get_col( $wpdb->prepare( $sql, (array) $where[1] ) ) : $wpdb->get_col( $sql );
		// phpcs:enable
		return array_map( 'absint', (array) $ids );
	}

	/** Readable name of an order source (created_via). Other plugins can name theirs with "mgoms_orders_source_label". */
	public static function source_label( $via ) {
		$known = array(
			'checkout'   => __( 'Shop', 'mg-orders' ),
			'store-api'  => __( 'Shop', 'mg-orders' ),
			'admin'      => __( 'Admin', 'mg-orders' ),
			'rest-api'   => __( 'REST API', 'mg-orders' ),
			'mg-allegro' => 'Allegro',
			'Empik Woocommerce' => 'Empik', // created_via of the Empik plugin.
			''           => __( 'Unknown', 'mg-orders' ),
		);
		$label = $known[ $via ] ?? $via;
		return (string) apply_filters( 'mgoms_orders_source_label', $label, $via );
	}

	/* ------------------------------------------------------------------ dashboard numbers */

	/** Start of the next day in the shop's time zone (23 or 25 hours on clock-change days). */
	public static function day_end( $start ) {
		return ( new DateTime( '@' . (int) $start ) )->setTimezone( wp_timezone() )->modify( '+1 day' )->getTimestamp();
	}

	/** Days after which an order "To pack" counts as overdue (Settings → Orders list, default 2; filter "mgoms_orders_overdue_days"). */
	public static function overdue_days() {
		return max( 1, (int) apply_filters( 'mgoms_orders_overdue_days', (int) get_option( 'mgoms_orders_overdue_days', 2 ) ) ); // Settings → Orders list.
	}

	/**
	 * The shop's rule for "waiting too long" (also for the MG OMS Center connector and its apps): a "Processing" order
	 * created more than overdue_days() ago. Public and stable.
	 */
	public static function is_overdue( WC_Order $order ) {
		$created = $order->get_date_created();
		return 'processing' === $order->get_status() && $created && $created->getTimestamp() < time() - self::overdue_days() * DAY_IN_SECONDS;
	}

	/** Numbers of the dashboard tile: new (24 h), to pack, overdue, shipped today. */
	public static function counts() {
		$count = function ( array $args ) {
			$res = wc_get_orders( $args + array( 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) );
			return (int) $res->total;
		};
		$today = ( new DateTime( 'today', wp_timezone() ) )->getTimestamp();
		$c     = array(
			'new'           => $count( array( 'status' => array( 'pending', 'on-hold', 'processing' ), 'date_created' => '>' . ( time() - DAY_IN_SECONDS ) ) ),
			'to_pack'       => $count( array( 'status' => array( 'processing' ) ) ),
			'overdue'       => $count( array( 'status' => array( 'processing' ), 'date_created' => '<' . ( time() - self::overdue_days() * DAY_IN_SECONDS ) ) ),
			'shipped_today' => self::shipped_rows( $today, self::day_end( $today ), true ),
		);
		return (array) apply_filters( 'mgoms_orders_counts', $c );
	}

	/**
	 * Statuses that mean "sent": "Completed", the status set after packing (for example an own "Packed" or "Sent") when it is not
	 * a status waiting to be packed, and more with the filter "mgoms_orders_shipped_statuses". Slugs without "wc-".
	 */
	public static function shipped_statuses() {
		$list = array( 'completed' );
		if ( class_exists( 'MGOMS_Orders_Packing' ) ) {
			$after = MGOMS_Orders_Packing::default_status();
			if ( ! in_array( $after, MGOMS_Orders_Packing::pack_statuses(), true ) ) {
				$list[] = $after;
			}
		}
		$known = self::statuses();
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'mgoms_orders_shipped_statuses', $list ) ), function ( $s ) use ( $known ) {
			return isset( $known[ $s ] );
		} ) ) );
	}

	/**
	 * Orders sent on one day (local date of the shop): moved into a "sent" status (shipped_statuses()) that day, from the Log,
	 * so own statuses count too; a move between two "sent" statuses is not sent again. For the MG OMS Center connector.
	 *
	 * @param string $date Y-m-d (default today).
	 * @return array|WP_Error array( date, total, seconds (average from placing the order to sending, or null), orders[ id, seconds ] )
	 */
	public static function shipped( $date = '' ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$date = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? (string) $date : wp_date( 'Y-m-d' );
		$from = ( new DateTime( $date . ' 00:00:00', wp_timezone() ) )->getTimestamp();
		$rows = self::shipped_rows( $from, self::day_end( $from ) );
		$secs = array_filter( wp_list_pluck( $rows, 'seconds' ), 'is_int' );
		return array(
			'date'    => $date,
			'total'   => count( $rows ),
			'seconds' => $secs ? (int) round( array_sum( $secs ) / count( $secs ) ) : null,
			'orders'  => $rows,
		);
	}

	/** Orders moved into a "sent" status between two times (Unix), once per order; with $count only their number; $seconds false: only the IDs. */
	private static function shipped_rows( $from, $to, $count = false, $seconds = true ) {
		global $wpdb;
		$sent = self::shipped_statuses();
		$utc  = new DateTimeZone( 'UTC' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, created_gmt, data FROM %i WHERE type = %s AND created_gmt >= %s AND created_gmt < %s ORDER BY created_gmt ASC LIMIT 5000', MGOMS_Orders_Log::table(), 'status', ( new DateTime( '@' . (int) $from ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), ( new DateTime( '@' . (int) $to ) )->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$d  = json_decode( (string) $row->data, true );
			$id = (int) $row->order_id;
			if ( ! is_array( $d ) || isset( $out[ $id ] ) || ! in_array( (string) ( $d['to'] ?? '' ), $sent, true ) || in_array( (string) ( $d['from'] ?? '' ), $sent, true ) ) {
				continue;
			}
			$out[ $id ] = array( 'id' => $id, 'seconds' => null, 'time' => strtotime( $row->created_gmt . ' UTC' ) );
		}
		if ( $count ) {
			return count( $out );
		}
		if ( ! $seconds ) {
			return array_values( $out );
		}
		foreach ( $out as $id => &$r ) {
			$order   = wc_get_order( $id );
			$created = $order instanceof WC_Order ? $order->get_date_created() : null;
			$r['seconds'] = $created ? max( 0, $r['time'] - $created->getTimestamp() ) : null;
			unset( $r['time'] );
		}
		unset( $r );
		return array_values( $out );
	}

	/** Pieces of an order line still to send: the ordered quantity minus the refunded pieces (partial refunds). */
	public static function qty_to_ship( WC_Order $order, $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return 0.0;
		}
		return max( 0.0, (float) $item->get_quantity() + (float) $order->get_qty_refunded_for_item( $item->get_id() ) ); // The refunded quantity is negative.
	}

	/* ------------------------------------------------------------------ order details */

	/** EAN of a product: WooCommerce field "GTIN, UPC, EAN or ISBN", then fields of popular plugins. */
	public static function ean( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return '';
		}
		$ean = method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '';
		foreach ( array( '_mg_importownik_ean', '_ean', '_gtin', '_barcode' ) as $key ) {
			if ( '' !== $ean ) {
				break;
			}
			$ean = (string) $product->get_meta( $key );
		}
		return $ean;
	}

	/** Plain text of a price (no HTML). */
	public static function money( $amount, WC_Order $order ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** Address lines of an order as plain text. */
	private static function address_lines( $html ) {
		$lines = preg_split( '#<br\s*/?>#i', (string) $html );
		return array_values( array_filter( array_map( function ( $l ) {
			return trim( html_entity_decode( wp_strip_all_tags( $l ), ENT_QUOTES, 'UTF-8' ) );
		}, $lines ) ) );
	}

	/**
	 * Everything the quick view shows, as plain data (the screen escapes it when showing).
	 *
	 * @return array|WP_Error
	 */
	public static function details( $id ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$img_id  = $product ? (int) $product->get_image_id() : 0;
			if ( ! $img_id && $product && $product->get_parent_id() ) { // A variation without its own picture: the product's.
				$parent = wc_get_product( $product->get_parent_id() );
				$img_id = $parent ? (int) $parent->get_image_id() : 0;
			}
			$image   = $img_id ? wp_get_attachment_image_url( $img_id, 'thumbnail' ) : '';
			$items[] = array(
				'item_id'  => (int) $item->get_id(),
				'image'    => $image ? (string) $image : '',
				'name'     => $item->get_name(),
				'sku'      => $product ? (string) $product->get_sku() : '',
				'ean'      => self::ean( $product ),
				'location' => self::location( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
				'qty'      => (float) $item->get_quantity(),
				'to_ship'  => self::qty_to_ship( $order, $item ),
				'total'    => self::money( (float) $item->get_total() + (float) $item->get_total_tax(), $order ),
			);
		}
		$notes = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'limit' => 10 ) ) as $note ) {
			$notes[] = array(
				'date'     => $note->date_created ? wc_format_datetime( $note->date_created, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '',
				'text'     => html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES, 'UTF-8' ),
				'customer' => (bool) $note->customer_note,
				'author'   => (string) $note->added_by,
			);
		}
		$shipping = array();
		foreach ( $order->get_shipping_methods() as $method ) {
			$shipping[] = $method->get_name();
		}
		$created = $order->get_date_created();
		return array(
			'id'           => $order->get_id(),
			'number'       => $order->get_order_number(),
			'status'       => $order->get_status(),
			'status_label' => self::status_label( $order->get_status() ),
			'date'         => $created ? wc_format_datetime( $created, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '',
			'edit_url'     => $order->get_edit_order_url(),
			'source'       => $order->get_created_via(),
			'source_label' => self::source_label( $order->get_created_via() ),
			'channel'      => self::order_channel( $order ),
			'empik'        => MGOMS_Orders_Empik::info( $order ),
			'customer'     => trim( $order->get_formatted_billing_full_name() ),
			'email'        => $order->get_billing_email(),
			'phone'        => $order->get_billing_phone(),
			'billing'      => self::address_lines( $order->get_formatted_billing_address() ),
			'shipping'     => self::address_lines( $order->get_formatted_shipping_address() ),
			'payment'      => $order->get_payment_method_title(),
			'paid'         => (bool) $order->get_date_paid(),
			'methods'      => $shipping,
			'items'        => $items,
			'total'        => self::money( $order->get_total(), $order ),
			'note'         => $order->get_customer_note(),
			'notes'        => $notes,
			'tracking'     => MGOMS_Orders_Tracking::get( $order ),
			'shipments'    => self::shipments_for_view( $order ),
			'send'         => MGOMS_Orders_Shipments::send_links( $order ),
			'overdue'      => self::is_overdue( $order ),
			'history'      => MGOMS_Orders_Log::for_order( $order->get_id(), 15 ),
			// Like the WooCommerce order screen: payment (transaction, payment link), refunds and order actions.
			'payment_info' => class_exists( 'MGOMS_Orders_Actions' ) ? MGOMS_Orders_Actions::payment( $order->get_id() ) : null,
			'refunded'     => $order->get_total_refunded() > 0 ? self::money( $order->get_total_refunded(), $order ) : '',
			'can_refund'   => $order->get_remaining_refund_amount() > 0,
			'actions'      => class_exists( 'MGOMS_Orders_Actions' ) ? MGOMS_Orders_Actions::actions( $order->get_id() ) : array(),
			// Packing assistant: who packs the order now and the last packing (who, how long, station).
			'packing'      => class_exists( 'MGOMS_Orders_Packing' ) ? array(
				'lock' => MGOMS_Orders_Packing::lock_info( $order ),
				'last' => MGOMS_Orders_Packing::history( $order ),
			) : null,
		);
	}

	/** Shipments of other plugins for the quick view (the number typed in MG Orders has its own section). */
	private static function shipments_for_view( WC_Order $order ) {
		MGOMS_Orders_Shipments::detect( $order ); // A number saved around the order is noticed at the latest here.
		return array_values( array_filter( MGOMS_Orders_Shipments::get( $order ), function ( $sh ) {
			return 'mg-orders' !== $sh['source'];
		} ) );
	}

	/* ------------------------------------------------------------------ pick list */

	/**
	 * Warehouse location of a product (e.g. "A1-3-12"), for the pick list and the quick view.
	 * MG Orders keeps no locations itself: a warehouse plugin (e.g. MG Magazyn) gives them with the
	 * "mgoms_orders_pick_list_location" filter. Without one the location is empty and nothing is shown.
	 */
	public static function location( $product_id, $variation_id = 0 ) {
		return trim( sanitize_text_field( (string) apply_filters( 'mgoms_orders_pick_list_location', '', (int) $product_id, (int) $variation_id ) ) );
	}

	/**
	 * Products of the orders summed up: one row per product or variation.
	 *
	 * Filters (for a warehouse plugin such as MG Magazyn; nothing depends on it):
	 * - "mgoms_orders_pick_list_location" ( '', product_id, variation_id ): location of a row;
	 * - "mgoms_orders_pick_list_rows" ( rows, order_ids ): after summing, before sorting (e.g. split kits into parts);
	 * - "mgoms_orders_pick_list_sort_key" ( key, row ): sort key; by default rows with a location first, by location, then by name.
	 *
	 * @return array|WP_Error array( 'rows' => [ product_id, variation_id, location, name, sku, ean, qty, orders[] ], 'orders' => [ numbers ], 'has_location' => bool )
	 */
	public static function pick_list( array $ids ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rows    = array();
		$numbers = array();
		foreach ( array_unique( array_filter( array_map( 'absint', $ids ) ) ) as $id ) {
			$order = self::order( $id );
			if ( is_wp_error( $order ) ) {
				continue;
			}
			$numbers[] = $order->get_order_number();
			foreach ( $order->get_items() as $item ) {
				$to_ship = self::qty_to_ship( $order, $item );
				if ( $to_ship <= 0 ) {
					continue; // Refunded in full: nothing to pick.
				}
				$product = $item->get_product();
				$key     = $item->get_variation_id() ? 'v' . $item->get_variation_id() : ( $item->get_product_id() ? 'p' . $item->get_product_id() : 'n' . md5( $item->get_name() ) );
				if ( ! isset( $rows[ $key ] ) ) {
					$rows[ $key ] = array(
						'product_id'   => (int) $item->get_product_id(),
						'variation_id' => (int) $item->get_variation_id(),
						'location'     => self::location( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
						'name'         => $item->get_name(),
						'sku'          => $product ? (string) $product->get_sku() : '',
						'ean'          => self::ean( $product ),
						'qty'          => 0,
						'orders'       => array(),
					);
				}
				$rows[ $key ]['qty']     += $to_ship; // Refunded pieces are not picked.
				$rows[ $key ]['orders'][] = $order->get_order_number();
			}
		}
		foreach ( $rows as &$row ) {
			$row['orders'] = array_values( array_unique( $row['orders'] ) );
		}
		unset( $row );
		$rows = array_values( (array) apply_filters( 'mgoms_orders_pick_list_rows', array_values( $rows ), array_map( 'absint', $ids ) ) );
		$keys = array();
		foreach ( $rows as $i => $row ) {
			$row        = (array) $row + array( 'product_id' => 0, 'variation_id' => 0, 'location' => '', 'name' => '', 'sku' => '', 'ean' => '', 'qty' => 0, 'orders' => array() );
			$rows[ $i ] = $row;
			$keys[ $i ] = (string) apply_filters( 'mgoms_orders_pick_list_sort_key', ( '' !== $row['location'] ? '0 ' . $row['location'] . ' ' : '1 ' ) . $row['name'], $row );
		}
		uksort( $rows, function ( $a, $b ) use ( $keys, $rows ) {
			return strnatcasecmp( $keys[ $a ], $keys[ $b ] ) ?: strnatcasecmp( $rows[ $a ]['name'], $rows[ $b ]['name'] );
		} );
		$has_location = (bool) array_filter( wp_list_pluck( $rows, 'location' ) );
		return array( 'rows' => array_values( $rows ), 'orders' => $numbers, 'has_location' => $has_location );
	}

	/* ------------------------------------------------------------------ list of actions */

	/**
	 * Actions of MG Orders described for other code (e.g. a future MG Agent): what they do, whether they write,
	 * and whether a dry run is available. Filter: "mgoms_orders_actions".
	 */
	public static function actions() {
		return (array) apply_filters( 'mgoms_orders_actions', array(
			'find'          => array( 'label' => __( 'Find orders', 'mg-orders' ), 'write' => false, 'callback' => array( __CLASS__, 'find' ) ),
			'details'       => array( 'label' => __( 'Order details', 'mg-orders' ), 'write' => false, 'callback' => array( __CLASS__, 'details' ) ),
			'counts'        => array( 'label' => __( 'Dashboard numbers', 'mg-orders' ), 'write' => false, 'callback' => array( __CLASS__, 'counts' ) ),
			'pick_list'     => array( 'label' => __( 'Pick list', 'mg-orders' ), 'write' => false, 'callback' => array( __CLASS__, 'pick_list' ) ),
			'change_status' => array( 'label' => __( 'Change order status', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( __CLASS__, 'change_status' ) ),
			'add_note'      => array( 'label' => __( 'Add order note', 'mg-orders' ), 'write' => true, 'dry_run' => false, 'callback' => array( __CLASS__, 'add_note' ) ),
			'save_tracking' => array( 'label' => __( 'Save tracking number', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( __CLASS__, 'save_tracking' ) ),
			'statuses'      => array( 'label' => __( 'Order statuses and groups', 'mg-orders' ), 'write' => false, 'callback' => array( 'MGOMS_Orders_Statuses', 'panel' ) ),
			'save_status'   => array( 'label' => __( 'Add or change an order status', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( 'MGOMS_Orders_Statuses', 'save_status' ) ),
			'delete_status' => array( 'label' => __( 'Delete an own order status', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( 'MGOMS_Orders_Statuses', 'delete_status' ) ),
			'rules'         => array( 'label' => __( 'Automation rules', 'mg-orders' ), 'write' => false, 'callback' => array( 'MGOMS_Orders_Rules', 'rules' ) ),
			'save_rule'     => array( 'label' => __( 'Add or change an automation rule', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( 'MGOMS_Orders_Rules', 'save_rule' ) ),
			'delete_rule'   => array( 'label' => __( 'Delete an automation rule', 'mg-orders' ), 'write' => true, 'dry_run' => true, 'callback' => array( 'MGOMS_Orders_Rules', 'delete_rule' ) ),
			'check_rule'    => array( 'label' => __( 'Check a rule on an order (no changes)', 'mg-orders' ), 'write' => false, 'callback' => array( 'MGOMS_Orders_Rules', 'check' ) ),
			'log'           => array( 'label' => __( 'Operations log', 'mg-orders' ), 'write' => false, 'callback' => array( 'MGOMS_Orders_Log', 'query' ) ),
		) );
	}
}

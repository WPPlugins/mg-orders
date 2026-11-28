<?php
/**
 * Packing: check the products of an order with a barcode scanner (EAN or SKU) before it goes out,
 * and printable packing slips.
 *
 * - A USB or Bluetooth barcode scanner types like a keyboard, so no app or driver is needed.
 * - The check is done on the screen; the server only records the result: a note in the order ("packed and checked…"),
 *   the "_mgoms_orders_packed" meta, the "mgoms_orders_packed" action and, when chosen, the next status.
 * - Nothing about stock or products is changed.
 * - Packing assistant (version 1.0, shared plan with MG OMS Desktop accepted by the owner 27.11.2026): a queue of orders to pack,
 *   a "being packed by …" marker (no status change, ends 30 minutes after the last scan, "Stop" removes it, a shop manager can take
 *   it over), finding an order by its number or tracking number, packing history (who, how long, at which station) and a day summary.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Packing {

	/** Order meta: array( 'time', 'user', 'items', 'scanned', 'manual' ) of the last packing check. */
	const META = '_mgoms_orders_packed';

	/** Status set after packing (remembered after each packing). */
	const OPTION = 'mgoms_orders_pack_status';

	/** Orders shown in "Next orders to pack". */
	const NEXT_LIMIT = 30;

	/** Order meta: array( 'user' => ID, 'name', 'station', 'since', 'seen' ) of the person packing the order now. */
	const LOCK = '_mgoms_orders_packing_lock';

	/** The marker ends this many seconds after the last scan (filter "mgoms_orders_packing_lock_minutes"). */
	const LOCK_TTL = 1800;

	/** Orders in the queue at most. */
	const QUEUE_LIMIT = 100;

	/** Codes of commands for working with the scanner only (printed command cards). */
	const COMMANDS = array(
		'MGOMS-NASTEPNE' => 'next',
		'MGOMS-PRZERWIJ' => 'stop',
		'MGOMS-ZAKONCZ'  => 'finish',
		'MGOMS-ETYKIETA' => 'label',
	);

	/** Status chosen last time; first time "completed". */
	public static function default_status() {
		$status = (string) get_option( self::OPTION, 'completed' );
		return isset( MGOMS_Orders_Service::statuses()[ $status ] ) ? $status : 'completed';
	}

	/**
	 * Orders waiting to be packed, oldest first.
	 *
	 * @return WC_Order[]|WP_Error
	 */
	public static function next_orders( $status = 'processing' ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		return wc_get_orders( array(
			'type'    => 'shop_order',
			'status'  => array( sanitize_key( $status ) ),
			'limit'   => self::NEXT_LIMIT,
			'orderby' => 'date',
			'order'   => 'ASC',
		) );
	}

	/**
	 * Codes a scanner can read for a product: EAN (GTIN) and SKU, in the form compare() uses.
	 *
	 * @return string[]
	 */
	public static function codes( array $item ) {
		$codes = array();
		foreach ( array( $item['ean'] ?? '', $item['sku'] ?? '' ) as $code ) {
			$code = self::normalize( $code );
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Same rules as the screen: no spaces, upper case, and digits without leading zeros
	 * (a scanner may read EAN-13 "0590…" as UPC "590…" or the other way round).
	 */
	public static function normalize( $code ) {
		$code = strtoupper( preg_replace( '/\s+/', '', (string) $code ) );
		if ( ctype_digit( $code ) ) {
			$code = ltrim( $code, '0' );
		}
		return $code;
	}

	/**
	 * What the packing screen needs: the quick view data with item IDs, pictures and scanner codes.
	 *
	 * @return array|WP_Error
	 */
	public static function load( $ref ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = $ref instanceof WC_Order ? $ref : MGOMS_Orders_Service::order_by_ref( $ref );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		return self::load_order( $order );
	}

	/** Packing data by the order ID (queue, MG OMS Desktop): never a search by the shown number (own numbering may differ). */
	public static function load_id( $id ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( absint( $id ) );
		return is_wp_error( $order ) ? $order : self::load_order( $order );
	}

	/** Packing data of an order the caller already found (and checked the capability for). */
	public static function load_order( WC_Order $order ) {
		$d = MGOMS_Orders_Service::details( $order->get_id() );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$virtual = self::virtual_items( $order );
		foreach ( $d['items'] as $pos => &$item ) {
			$item['codes']   = self::codes( $item );
			$item['virtual'] = isset( $virtual[ (int) $item['item_id'] ] );
			$item['pos']     = $pos;
		}
		unset( $item );
		$d['items']   = self::sort_items( $d['items'] );
		$d['status']  = $order->get_status();
		$d['packed']  = self::history( $order );
		$d['lock']    = self::lock_info( $order );
		$d['commands'] = array_keys( self::COMMANDS );
		return $d;
	}

	/**
	 * Items in packing order: with a warehouse location (MG Magazyn) by location in natural order (A2 before A11),
	 * items without a location at the end; without any location the order of the order.
	 */
	public static function sort_items( array $items ) {
		if ( ! array_filter( wp_list_pluck( $items, 'location' ) ) ) {
			return array_values( $items );
		}
		usort( $items, function ( $a, $b ) {
			$la = (string) ( $a['location'] ?? '' );
			$lb = (string) ( $b['location'] ?? '' );
			if ( ( '' === $la ) !== ( '' === $lb ) ) {
				return '' === $la ? 1 : -1;
			}
			return strnatcasecmp( $la, $lb ) ?: ( (int) ( $a['pos'] ?? 0 ) <=> (int) ( $b['pos'] ?? 0 ) );
		} );
		return array_values( $items );
	}

	/** Item IDs of products without shipping (virtual or downloadable): packed by themselves. */
	public static function virtual_items( WC_Order $order ) {
		$out = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( $product && ( $product->is_virtual() || $product->is_downloadable() ) ) {
				$out[ (int) $item_id ] = true;
			}
		}
		return $out;
	}

	/** Last packing of the order for the screens (who, when, how long, station) or null. */
	public static function history( WC_Order $order ) {
		$p = $order->get_meta( self::META );
		if ( ! is_array( $p ) ) {
			return null;
		}
		return array(
			'date'    => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $p['time'] ?? 0 ) ),
			'time'    => (int) ( $p['time'] ?? 0 ),
			'user'    => (string) ( $p['user'] ?? '' ),
			'station' => (string) ( $p['station'] ?? '' ),
			'seconds' => isset( $p['seconds'] ) ? (int) $p['seconds'] : null,
			'items'   => (float) ( $p['items'] ?? 0 ),
			'scanned' => (float) ( $p['scanned'] ?? 0 ),
			'manual'  => (float) ( $p['manual'] ?? 0 ),
			'entered' => (float) ( $p['entered'] ?? 0 ),
			'auto'    => (float) ( $p['auto'] ?? 0 ),
		);
	}

	/* ------------------------------------------------------------------ "being packed by" marker */

	private static function ttl() {
		return max( 60, 60 * (int) apply_filters( 'mgoms_orders_packing_lock_minutes', self::LOCK_TTL / 60 ) );
	}

	/** Who packs the order now: array( user, name, station, since, seen, mine ) or null (nobody or the marker ended). */
	public static function lock_info( WC_Order $order ) {
		$l = $order->get_meta( self::LOCK );
		if ( ! is_array( $l ) || empty( $l['user'] ) || (int) ( $l['seen'] ?? 0 ) + self::ttl() < time() ) {
			return null;
		}
		return array(
			'user'    => (int) $l['user'],
			'name'    => (string) ( $l['name'] ?? '' ),
			'station' => (string) ( $l['station'] ?? '' ),
			'since'   => (int) ( $l['since'] ?? 0 ),
			'seen'    => (int) $l['seen'],
			'time'    => wp_date( get_option( 'time_format' ), (int) ( $l['since'] ?? 0 ) ),
			'mine'    => (int) $l['user'] === get_current_user_id(),
		);
	}

	private static function station( $station ) {
		return mb_substr( trim( sanitize_text_field( (string) $station ) ), 0, 60 );
	}

	/**
	 * Starts packing an order (or keeps the marker alive): the marker "being packed by …" without a status change.
	 * Somebody else's marker is refused; a shop manager (manage_woocommerce) may take it over with $take, with a log entry.
	 *
	 * @return array|WP_Error The packing data (see load()) with the marker.
	 */
	public static function start( $id, $station = '', $take = false ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		// One person at a time decides about the marker of this order (two stations pressing "Next" in the same second).
		global $wpdb;
		$mutex = $wpdb->prefix . 'mgoms_orders_pack_' . $order->get_id();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a MySQL named lock for a moment, no data is read or written.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $mutex ) );
		if ( '0' === (string) $got ) {
			return new WP_Error( 'mgoms_orders_pack_busy', __( 'Try again in a moment.', 'mg-orders' ) );
		}
		try {
			return self::start_locked( wc_get_order( $order->get_id() ), $station, $take ); // Without MySQL locks (e.g. SQLite): no mutex.
		} finally {
			if ( '1' === (string) $got ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- releases the named lock taken above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $mutex ) );
			}
		}
	}

	/** The part of start() that runs while nobody else can change the marker of this order. */
	private static function start_locked( $order, $station, $take ) {
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'mgoms_orders_bad_order', __( 'Order not found.', 'mg-orders' ) );
		}
		$lock    = self::lock_info( $order );
		$station = self::station( $station );
		$user    = wp_get_current_user();
		if ( $lock && ! $lock['mine'] ) {
			if ( ! $take ) {
				return new WP_Error(
					'mgoms_orders_pack_locked',
					/* translators: 1: person, 2: time */
					sprintf( __( '%1$s has been packing this order since %2$s.', 'mg-orders' ), '' !== $lock['name'] ? $lock['name'] : __( 'Somebody', 'mg-orders' ), $lock['time'] ),
					array( 'lock' => $lock )
				);
			}
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return new WP_Error( 'mgoms_orders_pack_take', __( 'Only a shop manager can take over an order somebody else is packing.', 'mg-orders' ) );
			}
			MGOMS_Orders_Log::add( 'packing', $order->get_id(), array( 'action' => 'take', 'before_id' => $lock['user'], 'station' => $station ) );
		}
		$now = time();
		$order->update_meta_data( self::LOCK, array(
			'user'    => (int) $user->ID,
			'name'    => $user->exists() ? $user->display_name : '',
			'station' => '' !== $station ? $station : (string) ( $lock && $lock['mine'] ? $lock['station'] : '' ),
			'since'   => $lock && $lock['mine'] ? $lock['since'] : $now,
			'seen'    => $now,
		) );
		$order->save_meta_data();
		if ( ! $lock || ! $lock['mine'] ) {
			MGOMS_Orders_Log::add( 'packing', $order->get_id(), array( 'action' => 'start', 'station' => $station ) );
		}
		return self::load_order( $order );
	}

	/** Keeps the own marker alive (every scan); somebody else's marker is not touched. */
	public static function touch( $id ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$lock = self::lock_info( $order );
		if ( ! $lock || ! $lock['mine'] ) {
			return new WP_Error( 'mgoms_orders_pack_not_mine', __( 'You are not packing this order now.', 'mg-orders' ) );
		}
		if ( $lock['seen'] < time() - MINUTE_IN_SECONDS ) { // At most one write a minute, not one per scan.
			$l         = (array) $order->get_meta( self::LOCK );
			$l['seen'] = time();
			$order->update_meta_data( self::LOCK, $l );
			$order->save_meta_data();
		}
		return true;
	}

	/** "Stop": removes the own marker (a shop manager may remove anybody's). Nothing else changes. */
	public static function stop( $id ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$lock = self::lock_info( $order );
		if ( $lock && ! $lock['mine'] && ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'mgoms_orders_pack_take', __( 'Only a shop manager can stop the packing of somebody else.', 'mg-orders' ) );
		}
		$order->delete_meta_data( self::LOCK );
		$order->save_meta_data();
		if ( $lock ) {
			MGOMS_Orders_Log::add( 'packing', $order->get_id(), array( 'action' => 'stop', 'before_id' => $lock['mine'] ? 0 : $lock['user'] ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ queue and finding */

	/** Statuses of orders waiting to be packed (filter "mgoms_orders_pack_statuses"). */
	public static function pack_statuses() {
		$known = MGOMS_Orders_Service::statuses();
		$list  = array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'mgoms_orders_pack_statuses', array( 'processing' ) ) ), function ( $s ) use ( $known ) {
			return isset( $known[ $s ] );
		} ) );
		return $list ? $list : array( 'processing' ); // Never "all statuses" by mistake.
	}

	/**
	 * Orders to pack: the oldest first (so the ones waiting too long are on top), with the marker of who packs them.
	 *
	 * @param array $filters shipping (method ID), payment, country, channel – as in MGOMS_Orders_Service::find().
	 * @return array|WP_Error list of array( id, number, customer, date, overdue, shipping, items, lock )
	 */
	public static function queue( $filters = array() ) {
		$f   = array_intersect_key( MGOMS_Orders_Service::clean_filters( is_array( $filters ) ? $filters : array() ), array_flip( array( 'shipping', 'payment', 'country', 'channel', 'source' ) ) );
		$res = MGOMS_Orders_Service::find( $f, 1, self::QUEUE_LIMIT, self::pack_statuses(), 'ASC' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( $res['orders'] as $order ) {
			$created = $order->get_date_created();
			$name    = trim( $order->get_formatted_billing_full_name() );
			$out[]   = array(
				'id'       => (int) $order->get_id(),
				'number'   => (string) $order->get_order_number(),
				'customer' => '' !== $name ? $name : trim( $order->get_billing_company() ),
				'date'     => $created ? $created->date( DATE_ATOM ) : '',
				'overdue'  => MGOMS_Orders_Service::is_overdue( $order ),
				'shipping' => $order->get_shipping_method(),
				'items'    => (int) $order->get_item_count(),
				'lock'     => self::lock_info( $order ),
				'packed'   => self::is_packed( $order ),
			);
		}
		return $out;
	}

	/** Packed since its last status change (the status is still the one set when packing): not offered by "Next". */
	public static function is_packed( WC_Order $order ) {
		$p = $order->get_meta( self::META );
		return is_array( $p ) && isset( $p['status'] ) && (string) $p['status'] === $order->get_status();
	}

	/** "Next": the first order of the queue nobody else is packing and not packed yet, started for the current user. */
	public static function next( $filters = array(), $station = '' ) {
		$queue = self::queue( $filters );
		if ( is_wp_error( $queue ) ) {
			return $queue;
		}
		foreach ( $queue as $row ) {
			if ( $row['packed'] || ( $row['lock'] && ! $row['lock']['mine'] ) ) {
				continue;
			}
			$started = self::start( $row['id'], $station );
			if ( ! is_wp_error( $started ) || 'mgoms_orders_pack_locked' !== $started->get_error_code() ) {
				return $started; // Lost the order to another station in the same second: try the next one.
			}
		}
		return new WP_Error( 'mgoms_orders_pack_none', __( 'No orders are waiting to be packed.', 'mg-orders' ) );
	}

	/**
	 * Finds an order by a scanned code: the order number (or ID) or a tracking number of any shipment source
	 * (MG Orders, InPost PL, Furgonetka, Apaczka and plugins added with "mgoms_orders_shipment_sources").
	 *
	 * @return WC_Order|WP_Error
	 */
	public static function find_code( $code ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$code = trim( sanitize_text_field( (string) $code ) );
		if ( '' === $code ) {
			return new WP_Error( 'mgoms_orders_no_ref', __( 'Give the order number.', 'mg-orders' ) );
		}
		$number = preg_replace( '/\s+/', '', $code );
		// A short number looks like an order number; a long one (or with letters) like a tracking number: that search goes first.
		$short = (bool) preg_match( '/^#?\d{1,8}$/', $number );
		if ( $short ) {
			$order = MGOMS_Orders_Service::order_by_ref( $code );
			if ( ! is_wp_error( $order ) ) {
				return $order;
			}
		}
		if ( strlen( $number ) >= 6 ) {
			$order = self::find_shipment( $number );
			if ( $order ) {
				return $order;
			}
		}
		if ( ! $short ) {
			$order = MGOMS_Orders_Service::order_by_ref( $code );
			if ( ! is_wp_error( $order ) ) {
				return $order;
			}
		}
		/* translators: %s: scanned code */
		return new WP_Error( 'mgoms_orders_pack_not_found', sprintf( __( 'No order with the number or tracking number %s.', 'mg-orders' ), $code ) );
	}

	/** Order with a shipment of exactly this number: an exact meta value first, then the number inside the stored data. */
	private static function find_shipment( $number ) {
		foreach ( array( '=', 'LIKE' ) as $compare ) {
			foreach ( MGOMS_Orders_Shipments::sources() as $s ) {
				$key = is_array( $s['meta'] ?? null ) ? (string) ( $s['meta']['key'] ?? '' ) : '';
				if ( '' === $key || ( 'LIKE' === $compare && '!=' === ( $s['meta']['compare'] ?? '' ) ) ) {
					continue; // A source that keeps the number as a plain value was already checked exactly; no slow search inside it.
				}
				$ids = wc_get_orders( array(
					'type'       => 'shop_order',
					'limit'      => 25,
					'return'     => 'ids',
					'meta_query' => array( array( 'key' => $key, 'value' => $number, 'compare' => $compare ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- only for a scanned tracking number.
				) );
				foreach ( (array) $ids as $id ) {
					$o = wc_get_order( $id );
					if ( $o instanceof WC_Order ) {
						foreach ( MGOMS_Orders_Shipments::get( $o ) as $sh ) {
							if ( 0 === strcasecmp( preg_replace( '/\s+/', '', (string) $sh['number'] ), $number ) ) {
								return $o;
							}
						}
					}
				}
			}
		}
		return null;
	}

	/**
	 * Statuses to choose after packing, with the e-mails WooCommerce sends to the customer for each (shown before confirming).
	 *
	 * @return array status => array( label, emails[] )
	 */
	public static function statuses( $from = 'processing' ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$from = sanitize_key( (string) $from );
		$out  = array();
		foreach ( MGOMS_Orders_Service::statuses() as $slug => $label ) {
			$out[ $slug ] = array(
				'label'  => $label,
				'emails' => MGOMS_Orders_Service::emails_for( $from, $slug ),
			);
		}
		return $out;
	}

	/**
	 * Packing of one day (local date of the shop) from the Log: per person the number of orders and the average time.
	 *
	 * @param string $date Y-m-d (default today).
	 * @return array|WP_Error array( date, total, people[ name, orders, seconds ], orders[ id, number, who, time, seconds, station ] )
	 */
	public static function day( $date = '' ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$date = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? (string) $date : wp_date( 'Y-m-d' );
		// Times of other people are data about their work: only a shop manager sees everybody, a packer sees only his own packing.
		$only = current_user_can( 'manage_woocommerce' ) ? 0 : get_current_user_id();
		try {
			$from = new DateTime( $date . ' 00:00:00', wp_timezone() );
		} catch ( Exception $e ) {
			return new WP_Error( 'mgoms_orders_bad_date', __( 'Wrong date.', 'mg-orders' ) );
		}
		$to = clone $from;
		$to->modify( '+1 day' );
		$utc = new DateTimeZone( 'UTC' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own log table.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT order_id, created_gmt, actor, user_id, data FROM %i WHERE type = %s AND data LIKE %s AND created_gmt >= %s AND created_gmt < %s ORDER BY created_gmt ASC LIMIT 2000', MGOMS_Orders_Log::table(), 'packing', '%' . $wpdb->esc_like( '"action":"done"' ) . '%', $from->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $to->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) ) );
		$people = array();
		$orders = array();
		foreach ( (array) $rows as $row ) {
			$d = json_decode( (string) $row->data, true );
			if ( ! is_array( $d ) || 'done' !== ( $d['action'] ?? '' ) || ( $only && (int) $row->user_id !== $only ) ) {
				continue;
			}
			$who     = (string) $row->actor;
			$seconds = isset( $d['seconds'] ) ? (int) $d['seconds'] : null;
			if ( ! isset( $people[ $who ] ) ) {
				$people[ $who ] = array( 'name' => $who, 'orders' => 0, 'sum' => 0, 'timed' => 0 );
			}
			$people[ $who ]['orders']++;
			if ( null !== $seconds ) {
				$people[ $who ]['sum']   += $seconds;
				$people[ $who ]['timed'] += 1;
			}
			$orders[] = array(
				'id'      => (int) $row->order_id,
				'number'  => (string) ( $d['number'] ?? $row->order_id ),
				'who'     => $who,
				'time'    => get_date_from_gmt( $row->created_gmt, get_option( 'time_format' ) ),
				'seconds' => $seconds,
				'station' => (string) ( $d['station'] ?? '' ),
			);
		}
		$list = array();
		foreach ( $people as $p ) {
			$list[] = array( 'name' => $p['name'], 'orders' => $p['orders'], 'seconds' => $p['timed'] ? (int) round( $p['sum'] / $p['timed'] ) : null );
		}
		return array( 'date' => $date, 'total' => count( $orders ), 'people' => $list, 'orders' => $orders );
	}

	/**
	 * Records a finished packing check and (optionally) sets the next status with the normal WooCommerce function.
	 *
	 * @param int    $id      Order ID.
	 * @param array  $counts  item ID => array( 'scanned' => n, 'manual' => n, 'entered' => n ) from the screen ('entered': part of
	 *                        'scanned' given as a typed quantity before the scan). Products without shipping may be left out (packed by themselves).
	 * @param string $status  Next status ('' = keep the status).
	 * @param string $expect  Status the order had when the packing started; another status now = refused.
	 * @param string $station Name of the packing station (computer or phone), for the history.
	 * @return array|WP_Error array( 'number', 'items', 'scanned', 'manual', 'entered', 'auto', 'seconds', 'change' => status change or null )
	 */
	public static function done( $id, $counts, $status = '', $expect = '', $station = '' ) {
		$counts = is_array( $counts ) ? $counts : (array) json_decode( (string) $counts, true );
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$lock = self::lock_info( $order );
		if ( $lock && ! $lock['mine'] ) {
			return new WP_Error(
				'mgoms_orders_pack_locked',
				/* translators: 1: person, 2: time */
				sprintf( __( '%1$s has been packing this order since %2$s.', 'mg-orders' ), '' !== $lock['name'] ? $lock['name'] : __( 'Somebody', 'mg-orders' ), $lock['time'] ),
				array( 'lock' => $lock )
			);
		}
		$last = $order->get_meta( self::META );
		if ( is_array( $last ) && (int) ( $last['time'] ?? 0 ) > time() - 10 ) {
			return new WP_Error( 'mgoms_orders_pack_twice', __( 'This order was packed a moment ago.', 'mg-orders' ) ); // A double click or a repeated request.
		}
		if ( '' !== $expect && $order->get_status() !== sanitize_key( $expect ) ) {
			return new WP_Error( 'mgoms_orders_pack_changed', __( 'The order status changed while you were packing. Open the order again and check it.', 'mg-orders' ) );
		}
		$status = sanitize_key( (string) $status );
		if ( '' !== $status && ! isset( MGOMS_Orders_Service::statuses()[ $status ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_status', __( 'Unknown order status.', 'mg-orders' ) );
		}

		// Every product of the order must be counted in full: scanned or confirmed by hand.
		$items   = 0;
		$scanned = 0;
		$manual  = 0;
		$entered = 0;
		$auto    = 0;
		$virtual = self::virtual_items( $order );
		foreach ( $order->get_items() as $item_id => $item ) {
			$qty = (float) $item->get_quantity();
			$c   = isset( $counts[ $item_id ] ) && is_array( $counts[ $item_id ] ) ? $counts[ $item_id ] : array();
			$s   = max( 0, (float) ( $c['scanned'] ?? 0 ) );
			$m   = max( 0, (float) ( $c['manual'] ?? 0 ) );
			if ( isset( $virtual[ (int) $item_id ] ) && $s + $m <= 0 ) {
				$items += $qty; // Without shipping: packed by itself.
				$auto  += $qty;
				continue;
			}
			if ( abs( ( $s + $m ) - $qty ) > 0.0001 ) {
				/* translators: %s: product name */
				return new WP_Error( 'mgoms_orders_pack_incomplete', sprintf( __( 'Not everything is packed yet: %s.', 'mg-orders' ), $item->get_name() ) );
			}
			$items   += $qty;
			$scanned += $s;
			$manual  += $m;
			$entered += min( $s, max( 0, (float) ( $c['entered'] ?? 0 ) ) );
		}
		if ( ! $items ) {
			return new WP_Error( 'mgoms_orders_pack_empty', __( 'The order has no products.', 'mg-orders' ) );
		}

		$user    = wp_get_current_user();
		$station = self::station( '' !== (string) $station ? $station : ( $lock ? $lock['station'] : '' ) );
		$seconds = $lock && $lock['mine'] ? max( 0, time() - $lock['since'] ) : null;
		$order->update_meta_data( self::META, array(
			'time'    => time(),
			'user'    => $user && $user->exists() ? $user->display_name : '',
			'user_id' => $user ? (int) $user->ID : 0,
			'station' => $station,
			'seconds' => $seconds,
			'items'   => $items,
			'scanned' => $scanned,
			'manual'  => $manual,
			'entered' => $entered,
			'auto'    => $auto,
			'status'  => '' !== $status ? $status : $order->get_status(),
		) );
		$order->delete_meta_data( self::LOCK );
		$order->save_meta_data();
		MGOMS_Orders_Log::add( 'packing', $order->get_id(), array(
			'action'  => 'done',
			'number'  => (string) $order->get_order_number(),
			'station' => $station,
			'seconds' => $seconds,
			'items'   => $items,
			'scanned' => $scanned,
			'manual'  => $manual,
			'entered' => $entered,
			'auto'    => $auto,
		) );
		MGOMS_Orders_Service::add_note(
			$order->get_id(),
			$auto
				/* translators: 1: number of items, 2: scanned, 3: confirmed by hand, 4: without shipping */
				? sprintf( __( 'Packed and checked: %1$s items (%2$s scanned, %3$s confirmed by hand, %4$s without shipping).', 'mg-orders' ), wc_stock_amount( $items ), wc_stock_amount( $scanned ), wc_stock_amount( $manual ), wc_stock_amount( $auto ) )
				: ( $manual
				/* translators: 1: number of items, 2: scanned, 3: confirmed by hand */
				? sprintf( __( 'Packed and checked: %1$s items (%2$s scanned, %3$s confirmed by hand).', 'mg-orders' ), wc_stock_amount( $items ), wc_stock_amount( $scanned ), wc_stock_amount( $manual ) )
				/* translators: %s: number of items */
				: sprintf( __( 'Packed and checked: %s items, all scanned.', 'mg-orders' ), wc_stock_amount( $items ) ) )
		);
		do_action( 'mgoms_orders_packed', $order, array( 'items' => $items, 'scanned' => $scanned, 'manual' => $manual, 'station' => $station, 'seconds' => $seconds ) );

		$change  = null;
		$warning = '';
		if ( '' !== $status ) {
			update_option( self::OPTION, $status, false );
			if ( $order->get_status() !== $status ) {
				$res = MGOMS_Orders_Service::change_status( array( $order->get_id() ), $status );
				if ( is_wp_error( $res ) ) {
					// The packing is saved already: say that the status stayed, never "not packed" (a repeat would count it twice).
					/* translators: %s: reason */
					$warning = sprintf( __( 'The order is packed, but the status was not changed: %s', 'mg-orders' ), $res->get_error_message() );
				} else {
					$change = $res['changes'][0] ?? null;
				}
			}
		}
		// Rules with the event "Order packed": after the status change, once per packing.
		$fresh = wc_get_order( $order->get_id() );
		if ( $fresh instanceof WC_Order ) {
			$meta = (array) $fresh->get_meta( self::META );
			if ( ( $meta['status'] ?? '' ) !== $fresh->get_status() ) { // The status change failed: "packed" means the status it has now.
				$meta['status'] = $fresh->get_status();
				$fresh->update_meta_data( self::META, $meta );
				$fresh->save_meta_data();
			}
		}
		if ( class_exists( 'MGOMS_Orders_Rules' ) && $fresh instanceof WC_Order ) {
			$meta = (array) $fresh->get_meta( self::META );
			MGOMS_Orders_Rules::trigger( $fresh, 'packed', 'packed-' . (int) ( $meta['time'] ?? 0 ) );
		}
		return array(
			'id'      => $order->get_id(),
			'number'  => (string) $order->get_order_number(),
			'items'   => $items,
			'scanned' => $scanned,
			'manual'  => $manual,
			'entered' => $entered,
			'auto'    => $auto,
			'seconds' => $seconds,
			'change'  => $change,
			'warning' => $warning,
		);
	}

	/**
	 * Data of one packing slip: plain text, the page escapes it.
	 *
	 * @return array|WP_Error
	 */
	public static function slip( $id ) {
		$d = MGOMS_Orders_Service::details( $id );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		$order = wc_get_order( $d['id'] );
		$count = 0;
		foreach ( $d['items'] as $item ) {
			$count += $item['qty'];
		}
		return array(
			'number'   => $d['number'],
			'date'     => $d['date'],
			'ship_to'  => $d['shipping'] ? $d['shipping'] : $d['billing'],
			'phone'    => $order instanceof WC_Order && $order->get_shipping_phone() ? $order->get_shipping_phone() : $d['phone'],
			'methods'  => $d['methods'],
			'payment'  => $d['payment'],
			'paid'     => $d['paid'],
			'note'     => $d['note'],
			'items'    => $d['items'],
			'count'    => $count,
			'location' => (bool) array_filter( wp_list_pluck( $d['items'], 'location' ) ),
		);
	}

	/** An order that leaves the statuses to pack (completed, cancelled…) is not "being packed" any more. */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof WC_Order && $order->get_meta( self::LOCK ) && ! in_array( (string) $to, self::pack_statuses(), true ) ) {
			$order->delete_meta_data( self::LOCK );
			$order->save_meta_data();
		}
	}

	/**
	 * Privacy (a former employee): removes the person's name, account and station from the packing history and markers of orders.
	 *
	 * @return int Orders changed.
	 */
	public static function erase_user( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return 0;
		}
		$changed = 0;
		foreach ( array( self::META => 's:7:"user_id";i:' . $user_id . ';', self::LOCK => 's:4:"user";i:' . $user_id . ';' ) as $key => $needle ) {
			$ids = wc_get_orders( array(
				'type'       => 'shop_order',
				'limit'      => 500,
				'return'     => 'ids',
				'meta_query' => array( array( 'key' => $key, 'value' => $needle, 'compare' => 'LIKE' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- only when the personal data of a person are erased.
			) );
			foreach ( (array) $ids as $id ) {
				$order = wc_get_order( $id );
				$value = $order instanceof WC_Order ? $order->get_meta( $key ) : null;
				if ( ! is_array( $value ) ) {
					continue;
				}
				if ( self::LOCK === $key ) {
					$order->delete_meta_data( $key );
				} else {
					$value['user']    = '';
					$value['user_id'] = 0;
					$value['station'] = '';
					$order->update_meta_data( $key, $value );
				}
				$order->save_meta_data();
				$changed++;
			}
		}
		return $changed;
	}
}

add_action( 'woocommerce_order_status_changed', array( 'MGOMS_Orders_Packing', 'on_status_changed' ), 30, 4 );

<?php
/**
 * Packing: check the products of an order with a barcode scanner (EAN or SKU) before it goes out,
 * and printable packing slips.
 *
 * - A USB or Bluetooth barcode scanner types like a keyboard, so no app or driver is needed.
 * - The check is done on the screen; the server only records the result: a note in the order ("packed and checked…"),
 *   the "_mgoms_orders_packed" meta, the "mgoms_orders_packed" action and, when chosen, the next status.
 * - Nothing about stock or products is changed.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Packing {

	/** Order meta: array( 'time', 'user', 'items', 'scanned', 'manual' ) of the last packing check. */
	const META = '_mgoms_orders_packed';

	/** Status set after packing (remembered after each packing). */
	const OPTION = 'mgoms_orders_pack_status';

	/** Orders shown in "Next orders to pack". */
	const NEXT_LIMIT = 30;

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
		$order = MGOMS_Orders_Service::order_by_ref( $ref );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$d = MGOMS_Orders_Service::details( $order->get_id() );
		if ( is_wp_error( $d ) ) {
			return $d;
		}
		foreach ( $d['items'] as &$item ) {
			$item['codes'] = self::codes( $item );
		}
		unset( $item );
		$packed      = $order->get_meta( self::META );
		$d['packed'] = is_array( $packed ) ? array(
			'date' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $packed['time'] ?? 0 ) ),
			'user' => (string) ( $packed['user'] ?? '' ),
		) : null;
		return $d;
	}

	/**
	 * Records a finished packing check and (optionally) sets the next status with the normal WooCommerce function.
	 *
	 * @param int    $id      Order ID.
	 * @param array  $counts  item ID => array( 'scanned' => n, 'manual' => n ) from the screen.
	 * @param string $status  Next status ('' = keep the status).
	 * @param string $expect  Status the order had when the packing started; another status now = refused.
	 * @return array|WP_Error array( 'number', 'items', 'scanned', 'manual', 'change' => status change or null )
	 */
	public static function done( $id, array $counts, $status = '', $expect = '' ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = MGOMS_Orders_Service::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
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
		foreach ( $order->get_items() as $item_id => $item ) {
			$qty = (float) $item->get_quantity();
			$c   = isset( $counts[ $item_id ] ) && is_array( $counts[ $item_id ] ) ? $counts[ $item_id ] : array();
			$s   = max( 0, (float) ( $c['scanned'] ?? 0 ) );
			$m   = max( 0, (float) ( $c['manual'] ?? 0 ) );
			if ( abs( ( $s + $m ) - $qty ) > 0.0001 ) {
				/* translators: %s: product name */
				return new WP_Error( 'mgoms_orders_pack_incomplete', sprintf( __( 'Not everything is packed yet: %s.', 'mg-orders' ), $item->get_name() ) );
			}
			$items   += $qty;
			$scanned += $s;
			$manual  += $m;
		}
		if ( ! $items ) {
			return new WP_Error( 'mgoms_orders_pack_empty', __( 'The order has no products.', 'mg-orders' ) );
		}

		$user = wp_get_current_user();
		$order->update_meta_data( self::META, array(
			'time'    => time(),
			'user'    => $user && $user->exists() ? $user->display_name : '',
			'items'   => $items,
			'scanned' => $scanned,
			'manual'  => $manual,
		) );
		$order->save_meta_data();
		MGOMS_Orders_Service::add_note(
			$order->get_id(),
			$manual
				/* translators: 1: number of items, 2: scanned, 3: confirmed by hand */
				? sprintf( __( 'Packed and checked: %1$s items (%2$s scanned, %3$s confirmed by hand).', 'mg-orders' ), wc_stock_amount( $items ), wc_stock_amount( $scanned ), wc_stock_amount( $manual ) )
				/* translators: %s: number of items */
				: sprintf( __( 'Packed and checked: %s items, all scanned.', 'mg-orders' ), wc_stock_amount( $items ) )
		);
		do_action( 'mgoms_orders_packed', $order, array( 'items' => $items, 'scanned' => $scanned, 'manual' => $manual ) );

		$change = null;
		if ( '' !== $status ) {
			update_option( self::OPTION, $status, false );
			if ( $order->get_status() !== $status ) {
				$res = MGOMS_Orders_Service::change_status( array( $order->get_id() ), $status );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$change = $res['changes'][0] ?? null;
			}
		}
		return array(
			'id'      => $order->get_id(),
			'number'  => (string) $order->get_order_number(),
			'items'   => $items,
			'scanned' => $scanned,
			'manual'  => $manual,
			'change'  => $change,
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
}

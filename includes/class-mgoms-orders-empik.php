<?php
/**
 * Orders from Empik (the "Empik for WooCommerce" plugin by Inspire Labs, wordpress.org/plugins/empik-for-woocommerce),
 * only read: when that plugin is active, its orders get a black "Empik" sales channel badge on the board, in the list,
 * in the quick view and in the packing queue, and the "Channel" filter of the List knows them.
 *
 * - MG Orders never connects to Empik, never writes the Empik plugin's data and never replaces its functions
 *   (importing orders, sending the shipping confirmation and the tracking number to Empik stay in that plugin).
 * - An order is from Empik when it has the "_empik_order_id" meta the Empik plugin saves when it imports the order.
 * - Without the Empik plugin nothing changes (filter "mgoms_orders_empik_active").
 * - The Empik plugin sends the shipping confirmation to Empik when an Empik order gets "Completed" (also when MG Orders sets it),
 *   so every preview of such a change says so (rule 11: what cannot be taken back is described before it happens).
 * - Also read: the delivery of the Empik order, the pickup point, NIP, cash on delivery, the parcel the seller sent to Empik
 *   and the "ship by" time of Empik (for the packing queue).
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Empik {

	/** Order meta of the Empik plugin: the order number in Empik (read only). */
	const ORDER_META = '_empik_order_id';

	/** Order meta of the Empik plugin: the whole order from the Empik API (read only). */
	const OBJECT_META = '_empik_order_object';

	/** Order meta of the Empik plugin: the parcel entered for Empik (read only). */
	const TRACKING_META = '_empik_carrier_tracking_number';

	/** The Empik plugin is active. */
	public static function active() {
		return (bool) apply_filters( 'mgoms_orders_empik_active', defined( 'EMPIK_WOOCOMMERCE_PLUGIN_PATH' ) );
	}

	/** Number of the order in Empik ('' for other orders or without the Empik plugin). */
	public static function order_id( WC_Order $order ) {
		if ( ! self::active() ) {
			return '';
		}
		$id = $order->get_meta( self::ORDER_META );
		return is_scalar( $id ) ? trim( (string) $id ) : '';
	}

	/** The sales channel of an Empik order in the shape of MGOMS_Orders_Service::order_channel(), or null. */
	public static function channel( WC_Order $order ) {
		$id = self::order_id( $order );
		if ( '' === $id ) {
			return null;
		}
		return array(
			'id'      => 'empik',
			'name'    => 'Empik',
			'color'   => '#000000',
			'icon'    => '',
			'account' => '',
			'solid'   => true, // Black badge with white text, like the coloured "Ship" buttons.
			'number'  => $id,
		);
	}

	/** A field of the Empik order object (stdClass or array), or null. */
	private static function field( WC_Order $order, $key ) {
		$o = $order->get_meta( self::OBJECT_META );
		if ( is_object( $o ) && isset( $o->$key ) ) {
			return $o->$key;
		}
		return is_array( $o ) && isset( $o[ $key ] ) ? $o[ $key ] : null;
	}

	/** The parcel entered for Empik: array( number, carrier, url ) or null. */
	public static function tracking( WC_Order $order ) {
		if ( '' === self::order_id( $order ) ) {
			return null;
		}
		$number = $order->get_meta( self::TRACKING_META );
		if ( ! is_scalar( $number ) || '' === trim( (string) $number ) ) {
			return null;
		}
		$carrier = $order->get_meta( '_empik_carrier_code' );
		$url     = $order->get_meta( '_empik_carrier_url' );
		return array(
			'number'  => trim( (string) $number ),
			'carrier' => is_scalar( $carrier ) ? trim( (string) $carrier ) : '',
			'url'     => is_scalar( $url ) ? esc_url_raw( (string) $url ) : '',
		);
	}

	/**
	 * Warnings for a status change of an Empik order, shown in every preview (board, bulk change, packing, rules).
	 *
	 * @return string[]
	 */
	public static function warnings( WC_Order $order, $to ) {
		if ( 'completed' !== $to || '' === self::order_id( $order ) ) {
			return array();
		}
		$out = array( __( 'The Empik plugin will send the shipping confirmation to Empik (this cannot be taken back).', 'mg-orders' ) );
		if ( null === self::tracking( $order ) ) {
			$out[] = __( 'Enter the tracking number for Empik first (on the order screen, “Empik” box).', 'mg-orders' );
		}
		return $out;
	}

	/** For the quick view: array( number, delivery, point, nip, cod ) of an Empik order, or null. */
	public static function info( WC_Order $order ) {
		$id = self::order_id( $order );
		if ( '' === $id ) {
			return null;
		}
		$delivery = self::field( $order, 'shipping_type_label' );
		$point    = $order->get_meta( '_parcel_machine_id' );
		$nip      = $order->get_meta( 'nip' );
		return array(
			'number'   => $id,
			'delivery' => is_scalar( $delivery ) ? sanitize_text_field( (string) $delivery ) : '',
			'point'    => is_scalar( $point ) ? sanitize_text_field( (string) $point ) : '',
			'nip'      => is_scalar( $nip ) ? sanitize_text_field( (string) $nip ) : '',
			'cod'      => 'cod' === $order->get_payment_method(),
			'tracking' => self::tracking( $order ),
		);
	}

	/**
	 * "Ship by" time of an Empik order for the packing queue (filter "mgoms_orders_ship_by"): "shipping_deadline" of the Empik
	 * order object (ISO 8601 in UTC, as in the Mirakl API of Empik). To be confirmed on a real Empik order; without the field the
	 * queue uses the order date.
	 */
	public static function ship_by( $ts, $order ) {
		if ( ( is_numeric( $ts ) && (int) $ts > 0 ) || ! $order instanceof WC_Order || '' === self::order_id( $order ) ) {
			return $ts;
		}
		$raw = self::field( $order, 'shipping_deadline' );
		if ( ! is_string( $raw ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $raw ) ) {
			return $ts;
		}
		$time = strtotime( preg_replace( '/\.\d+/', '', $raw ) ); // Fractions of a second cut (PHP 7.4).
		return $time && $time > 946684800 ? $time : $ts;
	}

	/** IDs of the Empik orders (for the "Channel" filter), or null without the Empik plugin. */
	public static function order_ids() {
		if ( ! self::active() ) {
			return null;
		}
		return array_map( 'absint', (array) wc_get_orders( array(
			'type'         => 'shop_order',
			'status'       => 'any',
			'limit'        => -1,
			'return'       => 'ids',
			'meta_key'     => self::ORDER_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- only when the "Channel: Empik" filter is used.
			'meta_compare' => 'EXISTS',
		) ) );
	}
}

add_filter( 'mgoms_orders_ship_by', array( 'MGOMS_Orders_Empik', 'ship_by' ), 10, 2 );

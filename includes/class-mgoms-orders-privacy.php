<?php
/**
 * Personal data in the MG Orders log, through the WordPress privacy tools (Tools → Export / Erase Personal Data):
 *
 * - export: log entries of the person's orders (found by the billing e-mail) and entries made by their user account;
 * - erase: texts of notes in the log entries of those orders are removed, the person's user name too (the entries stay,
 *   so the order history is still complete);
 * - WooCommerce "remove personal data" of an order (also its automatic removal of old orders) removes the note texts too;
 * - a suggested text for the privacy policy page (Settings → Privacy).
 *
 * Orders themselves are WooCommerce data: WooCommerce exports and erases them with its own tools.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Privacy {

	/** Orders handled in one step of an export or erase request (WordPress asks again for the next page). */
	const PER_PAGE = 20;

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( __CLASS__, 'on_order_erased' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['mg-orders'] = array(
			'exporter_friendly_name' => __( 'MG Orders log', 'mg-orders' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['mg-orders'] = array(
			'eraser_friendly_name' => __( 'MG Orders log', 'mg-orders' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/** IDs of one page of the person's orders (by the billing e-mail, also orders of guests). */
	private static function order_ids( $email, $page ) {
		if ( ! is_email( $email ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		return array_map( 'absint', (array) wc_get_orders( array(
			'billing_email' => $email,
			'type'          => 'shop_order',
			'status'        => 'any',
			'limit'         => self::PER_PAGE,
			'page'          => max( 1, (int) $page ),
			'orderby'       => 'ID',
			'order'         => 'ASC',
			'return'        => 'ids',
		) ) );
	}

	/** The person's user account ID (0: none); its entries are handled with the first page. */
	private static function user_id( $email, $page ) {
		if ( 1 !== (int) $page ) {
			return 0;
		}
		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	public static function export( $email, $page = 1 ) {
		$ids   = self::order_ids( $email, $page );
		$items = array();
		$types = MGOMS_Orders_Log::types();
		foreach ( MGOMS_Orders_Log::rows_for_person( $ids, self::user_id( $email, $page ) ) as $row ) {
			$order   = $row->order_id ? wc_get_order( (int) $row->order_id ) : null;
			$items[] = array(
				'group_id'    => 'mgoms-orders-log',
				'group_label' => __( 'MG Orders log', 'mg-orders' ),
				'item_id'     => 'mgoms-orders-log-' . (int) $row->id,
				'data'        => array(
					array( 'name' => __( 'Date and time', 'mg-orders' ), 'value' => wp_date( 'Y-m-d H:i:s', strtotime( $row->created_gmt . ' UTC' ) ) ),
					array( 'name' => __( 'Order', 'mg-orders' ), 'value' => $order ? '#' . $order->get_order_number() : ( $row->order_id ? '#' . (int) $row->order_id : '–' ) ),
					array( 'name' => __( 'Operation', 'mg-orders' ), 'value' => $types[ $row->type ] ?? $row->type ),
					array( 'name' => __( 'Details', 'mg-orders' ), 'value' => MGOMS_Orders_Log::text( $row ) ),
					array( 'name' => __( 'Who', 'mg-orders' ), 'value' => MGOMS_Orders_Log::who( $row ) ),
				),
			);
		}
		$uid = self::user_id( $email, $page );
		if ( $uid && '' !== (string) get_user_meta( $uid, MGOMS_Orders_Packing::COUNT, true ) ) {
			$items[] = array(
				'group_id'    => 'mgoms-orders-packing',
				'group_label' => __( 'MG Orders packing', 'mg-orders' ),
				'item_id'     => 'mgoms-orders-packed-count-' . $uid,
				'data'        => array(
					array( 'name' => __( 'Packages packed', 'mg-orders' ), 'value' => (string) (int) get_user_meta( $uid, MGOMS_Orders_Packing::COUNT, true ) ),
				),
			);
		}
		return array( 'data' => $items, 'done' => count( $ids ) < self::PER_PAGE );
	}

	public static function erase( $email, $page = 1 ) {
		$ids     = self::order_ids( $email, $page );
		$changed = 0;
		foreach ( $ids as $id ) {
			$changed += MGOMS_Orders_Log::erase_order( $id );
		}
		$changed += MGOMS_Orders_Log::erase_user( self::user_id( $email, $page ) );
		$changed += MGOMS_Orders_Packing::erase_user( self::user_id( $email, $page ) ); // Packing history of a (former) employee.
		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $ids ) < self::PER_PAGE,
		);
	}

	/** WooCommerce removed the personal data of an order: the note texts in the log go too. */
	public static function on_order_erased( $order ) {
		if ( $order instanceof WC_Order ) {
			MGOMS_Orders_Log::erase_order( $order->get_id() );
			$order->delete_meta_data( '_mgoms_orders_customer_before' ); // The customer data kept for one undo.
			$order->save_meta_data();
		}
	}

	public static function policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		/* translators: %d: number of days */
		$text = '<p>' . esc_html( sprintf( __( 'MG Orders keeps a log of work on orders in this shop’s database: status changes, notes, tracking numbers and who made them (the name of the shop employee). Notes may contain a customer’s data. Entries are deleted after %d days. The log is not sent anywhere.', 'mg-orders' ), (int) apply_filters( 'mgoms_orders_log_days', MGOMS_Orders_Log::KEEP_DAYS ) ) ) . '</p>'
			. '<p>' . esc_html__( 'A customer’s log entries are included in the personal data export (Tools → Export Personal Data), and erasing personal data removes the texts of notes from them.', 'mg-orders' ) . '</p>'
			. '<p>' . esc_html__( 'When orders are packed on the Packing tab, MG Orders also saves who packed an order, how long it took and at which station, and counts the packages of each account. Erasing the personal data of an employee removes them.', 'mg-orders' ) . '</p>';
		wp_add_privacy_policy_content( __( 'MG Orders', 'mg-orders' ), wp_kses_post( $text ) );
	}
}

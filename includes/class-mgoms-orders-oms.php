<?php
/**
 * MG OMS Center: registers MG Orders on the shared MG dashboard.
 * Without the connector the page stays under WooCommerce.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Oms {

	public static function init() {
		add_filter( 'mgoms_center_modules', array( __CLASS__, 'module' ) );
	}

	/** True when the page lives under MG OMS Center. */
	public static function active() {
		return class_exists( 'MGOMS_Center', false ) && MGOMS_Center::ready();
	}

	public static function module( $modules ) {
		// Same key as the MG Zamówienia card in the connector catalogue, so the card is replaced by this module.
		$modules['zamowienia'] = array(
			'name'       => __( 'MG Orders', 'mg-orders' ),
			'version'    => MGOMS_ORDERS_RELEASE,
			'page'       => MGOMS_Orders_Admin::PAGE,
			'capability' => MGOMS_Orders_Service::CAP,
			'callback'   => array( 'MGOMS_Orders_Admin', 'render' ),
			'tile'       => array( __CLASS__, 'tile' ),
			// Dashboard 1.7.1: MG Orders has dark colours of its own; the dashboard gives the switch its look on this page.
			'motyw'      => true,
			// Backup & transfer for the dashboard ("backup of all modules") and MG Agent.
			'backup'     => array(
				'export' => array( 'MGOMS_Orders_Backup', 'export' ),
				'import' => array( 'MGOMS_Orders_Backup', 'import_for_dashboard' ),
			),
			// MG Agent tasks (MG OMS Center task contract, version 1); read only when the Agent asks for them.
			'umowa'      => 1,
			'tasks'      => array( 'MGOMS_Orders_Agent', 'tasks' ),
			// MG OMS Mobile app (connector 1.2.0, read only): changelog and the orders to pick on the phone;
			// connector 1.3.1: colours and groups of the order statuses for the order list in the app.
			'mobile'     => array(
				'dziennik'    => array( __CLASS__, 'mobile_changelog' ),
				'kompletacja' => array( __CLASS__, 'mobile_pick' ),
				'kompletacja_razem' => array( __CLASS__, 'mobile_pick_total' ),
				'statusy'     => array( __CLASS__, 'mobile_statuses' ),
			),
			// MG OMS Desktop (packing assistant, shared plan accepted by the owner 27.11.2026): the same functions as the Packing tab.
			// The connector adds the routes and the rights of the "Warehouse" profile; the order data stay in MG Orders.
			'desktop'    => array(
				'pakowanie' => array(
					'kolejka'    => array( 'MGOMS_Orders_Packing', 'queue' ),
					'razem'      => array( 'MGOMS_Orders_Packing', 'queue_total' ),
					'domyslny'   => array( 'MGOMS_Orders_Packing', 'default_status' ),
					'zalegle'    => array( 'MGOMS_Orders_Service', 'is_overdue' ),
					'wyslane'    => array( 'MGOMS_Orders_Service', 'shipped' ),
					'nastepne'   => array( 'MGOMS_Orders_Packing', 'next' ),
					'zamowienie' => array( 'MGOMS_Orders_Packing', 'load_id' ),
					'znajdz'     => array( __CLASS__, 'desktop_find' ),
					'zacznij'    => array( 'MGOMS_Orders_Packing', 'start' ),
					'dotknij'    => array( 'MGOMS_Orders_Packing', 'touch' ),
					'przerwij'   => array( 'MGOMS_Orders_Packing', 'stop' ),
					'zakoncz'    => array( 'MGOMS_Orders_Packing', 'done' ),
					'statusy'    => array( 'MGOMS_Orders_Packing', 'statuses' ),
					'dzien'      => array( 'MGOMS_Orders_Packing', 'day' ),
					'suma'       => array( 'MGOMS_Orders_Packing', 'total' ),
					'polecenia'  => MGOMS_Orders_Packing::COMMANDS,
				),
			),
		);
		// Orders of the Empik plugin as a sales channel of the MG OMS apps (rule of the family "channel of a plugin outside
		// the MG family", 29.11.2026): MG Orders only declares the meta the Empik plugin saves; only while that plugin is on.
		if ( class_exists( 'MGOMS_Orders_Empik' ) && MGOMS_Orders_Empik::active() ) {
			$modules['zamowienia']['kanaly'] = array(
				array(
					'id'         => 'empik',
					'nazwa'      => 'Empik',
					'kolor'      => '#000000',
					'styl'       => 'pelny',
					'zamowienia' => array( 'meta' => MGOMS_Orders_Empik::ORDER_META ),
				),
			);
		}
		return $modules;
	}

	/**
	 * Tile on the MG OMS Center dashboard: the same numbers as MGOMS_Orders_Service::counts().
	 * Counts only, no amounts: the tile and every fact are marked 'kwota' => false, so a phone without
	 * the right to see amounts (MG OMS Mobile) still gets the numbers and the text.
	 */
	public static function tile() {
		$c = MGOMS_Orders_Service::counts();
		return array(
			'status' => $c['overdue'] ? 'warning' : 'ok',
			'text'   => $c['overdue']
				/* translators: %d: number of overdue orders */
				? sprintf( _n( '%d order is waiting to be packed for too long.', '%d orders are waiting to be packed for too long.', $c['overdue'], 'mg-orders' ), $c['overdue'] )
				: __( 'Orders are up to date.', 'mg-orders' ),
			'link'   => MGOMS_Orders_Admin::url( 'orders' ),
			'kwota'  => false,
			'facts'  => array(
				array( __( 'New (24 h)', 'mg-orders' ), (string) $c['new'], 'kwota' => false ),
				array( __( 'To pack', 'mg-orders' ), (string) $c['to_pack'], 'kwota' => false ),
				array( __( 'Overdue', 'mg-orders' ), (string) $c['overdue'], 'kwota' => false ),
				array( __( 'Shipped today', 'mg-orders' ), (string) $c['shipped_today'], 'kwota' => false ),
			),
		);
	}

	/** MG OMS Desktop: the order of a scanned code (order number or tracking number) as packing data, or an error. */
	public static function desktop_find( $code ) {
		$order = MGOMS_Orders_Packing::find_code( $code );
		return is_wp_error( $order ) ? $order : MGOMS_Orders_Packing::load_order( $order );
	}

	/**
	 * Changelog for the MG OMS Mobile app: the same entries as the Changelog on the About tab (readme.txt),
	 * newest first, at most 30 versions. Only the installed version has a date (the readme has no dates).
	 * The changelog exists only in English (readme.txt), so the phone gets it in English in every language.
	 * Never an empty entry: empty lines and versions without changes are left out.
	 */
	public static function mobile_changelog() {
		$out = array();
		foreach ( MGOMS_Orders_Help::changelog() as $version => $lines ) {
			$version = trim( (string) $version );
			$lines   = array_values( array_filter( array_map( 'trim', array_map( 'wp_strip_all_tags', (array) $lines ) ), 'strlen' ) );
			if ( '' === $version || ! $lines ) {
				continue;
			}
			$out[] = array(
				'wersja' => $version,
				'data'   => MGOMS_ORDERS_RELEASE === $version ? MGOMS_ORDERS_RELEASE_DATE : '',
				'zmiany' => $lines,
			);
			if ( 30 === count( $out ) ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Order statuses for the MG OMS Mobile app (connector 1.3.1), the same as in the Statuses tab:
	 * 'grupy' => groups in display order [ id, nazwa ], 'statusy' => slug (without "wc-") => [ kolor, grupa (group id or '') ].
	 * Every status of the shop (WooCommerce, MG Orders and other plugins) in the order of the Statuses tab.
	 * Read only, one option; no personal data and no amounts. Status names come from WooCommerce through the connector.
	 */
	public static function mobile_statuses() {
		$groups = array();
		foreach ( MGOMS_Orders_Statuses::groups() as $id => $name ) {
			if ( '' !== (string) $id ) {
				$groups[] = array( 'id' => (string) $id, 'nazwa' => (string) $name );
			}
		}
		$known    = array_flip( wp_list_pluck( $groups, 'id' ) );
		$statuses = array();
		foreach ( MGOMS_Orders_Statuses::all() as $slug => $row ) {
			$statuses[ (string) $slug ] = array(
				'kolor' => (string) $row['color'],
				'grupa' => isset( $known[ (string) $row['group'] ] ) ? (string) $row['group'] : '',
			);
		}
		return array( 'grupy' => $groups, 'statusy' => $statuses );
	}

	/** Statuses of the orders to pick: the same as the packing queue (MGOMS_Orders_Packing::pack_statuses()). */
	private static function pick_statuses() {
		return class_exists( 'MGOMS_Orders_Packing' ) ? MGOMS_Orders_Packing::pack_statuses() : array( 'processing' );
	}

	/**
	 * Orders to pick for the MG OMS apps: the same statuses as the packing queue, oldest first, at most 100
	 * (the number of all of them: mobile_pick_total()). Read only: one query that returns ids.
	 */
	public static function mobile_pick() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$ids = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => self::pick_statuses(),
				'limit'   => 100,
				'orderby' => 'date',
				'order'   => 'ASC',
				'return'  => 'ids',
			)
		);
		return array_values( array_map( 'intval', (array) $ids ) );
	}

	/** Number of all orders to pick (mobile_pick() gives at most 100 of them). */
	public static function mobile_pick_total() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$res = wc_get_orders( array( 'type' => 'shop_order', 'status' => self::pick_statuses(), 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) );
		return (int) $res->total;
	}
}

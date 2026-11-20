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
			// Backup & transfer for the dashboard ("backup of all modules") and MG Agent.
			'backup'     => array(
				'export' => array( 'MGOMS_Orders_Backup', 'export' ),
				'import' => array( 'MGOMS_Orders_Backup', 'import_for_dashboard' ),
			),
			// MG Agent tasks (MG OMS Center task contract, version 1); read only when the Agent asks for them.
			'umowa'      => 1,
			'tasks'      => array( 'MGOMS_Orders_Agent', 'tasks' ),
		);
		return $modules;
	}

	/** Tile on the MG OMS Center dashboard: the same numbers as MGOMS_Orders_Service::counts(). */
	public static function tile() {
		$c = MGOMS_Orders_Service::counts();
		return array(
			'status' => $c['overdue'] ? 'warning' : 'ok',
			'text'   => $c['overdue']
				/* translators: %d: number of overdue orders */
				? sprintf( _n( '%d order is waiting to be packed for too long.', '%d orders are waiting to be packed for too long.', $c['overdue'], 'mg-orders' ), $c['overdue'] )
				: __( 'Orders are up to date.', 'mg-orders' ),
			'link'   => MGOMS_Orders_Admin::url( 'board' ),
			'facts'  => array(
				array( __( 'New (24 h)', 'mg-orders' ), (string) $c['new'] ),
				array( __( 'To pack', 'mg-orders' ), (string) $c['to_pack'] ),
				array( __( 'Overdue', 'mg-orders' ), (string) $c['overdue'] ),
				array( __( 'Shipped today', 'mg-orders' ), (string) $c['shipped_today'] ),
			),
		);
	}
}

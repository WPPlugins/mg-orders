<?php
/**
 * Module page: MG OMS Center → MG Orders (without the connector: WooCommerce → MG Orders).
 * Tabs: Board · List · Statuses · Rules · Log · Backup & transfer · FAQ · About (contact form and changelog inside).
 * The screen only shows data and calls MGOMS_Orders_Service; all rules (permissions, notes, dry run) live there.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Admin {

	const PAGE = 'mg-orders';
	/** Panel theme: "Zamówienia - różowy" (MG family top bar, assets/pasek.css). MG Orders never had a theme choice, so there is nothing to keep. */
	const THEME = 'rozowy';

	/** Most entries in one CSV file of the Log. */
	const LOG_CSV_MAX = 50000;

	/** Most saved filter views of one user. */
	const VIEWS_MAX = 20;

	/** Cards shown in one board column (the rest is in the List tab). */
	const COLUMN_LIMIT = 30;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_mgoms_orders_pick_list', array( __CLASS__, 'pick_list_page' ) );
		add_action( 'admin_post_mgoms_orders_packing_slip', array( __CLASS__, 'packing_slip_page' ) );
		add_action( 'admin_post_mgoms_orders_pack_cards', array( __CLASS__, 'pack_cards_page' ) );
		add_action( 'admin_post_mgoms_orders_bulk', array( __CLASS__, 'bulk_action' ) );
		add_action( 'admin_post_mgoms_orders_statuses', array( __CLASS__, 'statuses_action' ) );
		add_action( 'admin_post_mgoms_orders_rules', array( __CLASS__, 'rules_action' ) );
		add_action( 'admin_post_mgoms_orders_log_csv', array( __CLASS__, 'log_csv' ) );
		add_action( 'admin_post_mgoms_orders_views', array( __CLASS__, 'views_action' ) );
		add_action( 'admin_post_mgoms_orders_restore', array( __CLASS__, 'restore_action' ) );
		foreach ( array( 'view', 'status', 'note', 'tracking', 'pack_load', 'pack_done', 'pack_next', 'pack_touch', 'pack_stop', 'pack_queue', 'refund_info', 'refund', 'order_action', 'customer', 'customer_save', 'customer_undo' ) as $action ) {
			add_action( 'wp_ajax_mgoms_orders_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( MGOMS_ORDERS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		if ( MGOMS_Orders_Oms::active() ) {
			return; // The connector adds the page to the MG OMS Center menu.
		}
		add_submenu_page( 'woocommerce', __( 'MG Orders', 'mg-orders' ), __( 'MG Orders', 'mg-orders' ), MGOMS_Orders_Service::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function tabs() {
		return array(
			'board' => __( 'Board', 'mg-orders' ),
			'list'     => __( 'List', 'mg-orders' ),
			'pack'     => __( 'Packing', 'mg-orders' ),
			'statuses' => __( 'Statuses', 'mg-orders' ),
			'rules'    => __( 'Rules', 'mg-orders' ),
			'log'      => __( 'Log', 'mg-orders' ),
			'backup'   => __( 'Backup & transfer', 'mg-orders' ),
			'faq'      => __( 'FAQ', 'mg-orders' ),
			'about'    => __( 'About', 'mg-orders' ),
		);
	}

	public static function url( $tab = 'board', array $args = array() ) {
		$anchors = array( 'changelog' => 'mgoms-orders-changelog', 'contact' => 'mgoms-orders-contact' );
		$base    = admin_url( 'admin.php?page=' . self::PAGE );
		if ( isset( $anchors[ $tab ] ) ) {
			return $base . '&tab=about#' . $anchors[ $tab ];
		}
		return add_query_arg( array_map( 'rawurlencode', $args ), $base . '&tab=' . $tab );
	}

	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'board'; // phpcs:ignore WordPress.Security.NonceVerification
		return isset( self::tabs()[ $tab ] ) ? $tab : 'board';
	}

	/** Filters from the address bar (read only, so no nonce). */
	private static function filters() {
		return MGOMS_Orders_Service::clean_filters( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open', 'mg-orders' ) . '</a>' );
		return $links;
	}

	public static function pick_list_url( array $ids ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_pick_list&ids=' . implode( ',', array_map( 'absint', $ids ) ) ), 'mgoms_orders_pick_list' );
	}

	public static function packing_slip_url( array $ids ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_packing_slip&ids=' . implode( ',', array_map( 'absint', $ids ) ) ), 'mgoms_orders_packing_slip' );
	}

	public static function assets( $hook ) {
		$suffix = '_page_' . self::PAGE;
		if ( substr( (string) $hook, -strlen( $suffix ) ) !== $suffix ) {
			return;
		}
		wp_enqueue_style( 'mgoms-orders-admin', MGOMS_ORDERS_URL . 'assets/admin.css', array(), MGOMS_ORDERS_VERSION );
		wp_enqueue_style( 'mgoms-orders-pasek', MGOMS_ORDERS_URL . 'assets/pasek.css', array( 'mgoms-orders-admin' ), MGOMS_ORDERS_VERSION ); // Top bar "Zamówienia - różowy" (#22).
		wp_enqueue_script( 'mgoms-orders-admin', MGOMS_ORDERS_URL . 'assets/admin.js', array(), MGOMS_ORDERS_VERSION, true );
		$carriers = array();
		foreach ( MGOMS_Orders_Tracking::carriers() as $id => $c ) {
			$carriers[] = array( 'id' => $id, 'label' => $c[0], 'custom' => '' === $c[1] );
		}
		wp_localize_script( 'mgoms-orders-admin', 'mgomsOrdersData', array(
			'ajax'      => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'mgoms_orders_ajax' ),
			'pickUrl'   => wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_pick_list' ), 'mgoms_orders_pick_list' ),
			'slipUrl'   => wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_packing_slip' ), 'mgoms_orders_packing_slip' ),
			'packUrl'   => self::url( 'pack' ),
			'canTake'   => current_user_can( 'manage_woocommerce' ),
			'addressFields' => array(
				'first_name' => __( 'First name', 'mg-orders' ),
				'last_name' => __( 'Last name', 'mg-orders' ),
				'company' => __( 'Company', 'mg-orders' ),
				'address_1' => __( 'Address', 'mg-orders' ),
				'address_2' => __( 'Address line 2', 'mg-orders' ),
				'city' => __( 'City', 'mg-orders' ),
				'postcode' => __( 'Postcode', 'mg-orders' ),
				'country' => __( 'Country (code, e.g. PL)', 'mg-orders' ),
				'state' => __( 'State / county', 'mg-orders' ),
				'email' => __( 'Email', 'mg-orders' ),
				'phone' => __( 'Phone', 'mg-orders' ),
			),
			'commands'  => MGOMS_Orders_Packing::COMMANDS,
			'logUrl'    => self::url( 'log' ),
			'statuses'  => wp_list_pluck( MGOMS_Orders_Statuses::all(), 'label' ),
			'carriers'  => $carriers,
			'i18n'      => array(
				'loading'        => __( 'Loading…', 'mg-orders' ),
				'error'          => __( 'Something went wrong. Refresh the page and try again.', 'mg-orders' ),
				'saved'          => __( 'Saved.', 'mg-orders' ),
				/* translators: 1: order number, 2: old status, 3: new status, 4: e-mail names */
				'confirmEmails'  => __( 'Order #%1$s: %2$s → %3$s. WooCommerce will send: %4$s. An e-mail cannot be taken back. Continue?', 'mg-orders' ),
				/* translators: 1: order number, 2: new status */
				'moved'          => __( 'Order #%1$s: %2$s.', 'mg-orders' ),
				'undo'           => __( 'Undo', 'mg-orders' ),
				'order'          => __( 'Order', 'mg-orders' ),
				'open'           => __( 'Open the order', 'mg-orders' ),
				'close'          => __( 'Close', 'mg-orders' ),
				'status'         => __( 'Status', 'mg-orders' ),
				'saveStatus'     => __( 'Change status', 'mg-orders' ),
				'products'       => __( 'Products', 'mg-orders' ),
				'qty'            => __( 'Qty', 'mg-orders' ),
				'total'          => __( 'Total', 'mg-orders' ),
				'customer'       => __( 'Customer', 'mg-orders' ),
				'billing'        => __( 'Billing address', 'mg-orders' ),
				'shipping'       => __( 'Shipping address', 'mg-orders' ),
				'sameAddress'    => __( 'Same as billing.', 'mg-orders' ),
				'payment'        => __( 'Payment', 'mg-orders' ),
				'paid'           => __( 'paid', 'mg-orders' ),
				'notPaid'        => __( 'not paid yet', 'mg-orders' ),
				'delivery'       => __( 'Shipping method', 'mg-orders' ),
				'customerNote'   => __( 'Note from the customer', 'mg-orders' ),
				'source'         => __( 'Source', 'mg-orders' ),
				'tracking'       => __( 'Tracking number', 'mg-orders' ),
				'carrier'        => __( 'Carrier', 'mg-orders' ),
				'trackingUrl'    => __( 'Tracking link (for another carrier)', 'mg-orders' ),
				'saveTracking'   => __( 'Save tracking number', 'mg-orders' ),
				'shipments'      => __( 'Shipments', 'mg-orders' ),
				'from'           => __( 'from', 'mg-orders' ),
				/* translators: %s: shipping plugin, e.g. Furgonetka */
				'shipIn'         => __( 'Ship in %s', 'mg-orders' ),
				'shipHint'       => __( 'Labels and sending stay in the shipping plugin; MG Orders shows the tracking number as soon as it is there.', 'mg-orders' ),
				'location'       => __( 'Location', 'mg-orders' ),
				'trackingHint'   => __( 'The customer sees it with a tracking link in the “Completed order” e-mail and on their account. Leave the number empty to remove it.', 'mg-orders' ),
				'notes'          => __( 'Notes', 'mg-orders' ),
				'noNotes'        => __( 'No notes yet.', 'mg-orders' ),
				'addNote'        => __( 'Add note', 'mg-orders' ),
				'forCustomer'    => __( 'Note to the customer (WooCommerce e-mails it)', 'mg-orders' ),
				'toCustomer'     => __( 'to the customer', 'mg-orders' ),
				'pickOne'        => __( 'Print pick list', 'mg-orders' ),
				'slipOne'        => __( 'Print packing slip', 'mg-orders' ),
				'packOne'        => __( 'Pack with a scanner', 'mg-orders' ),
				'scanHere'       => __( 'Scan a product (EAN or SKU) or type its code and press Enter', 'mg-orders' ),
				/* translators: 1: packed items, 2: all items */
				'packProgress'   => __( 'Packed: %1$s of %2$s', 'mg-orders' ),
				/* translators: %s: product name */
				'scanOk'         => __( 'OK: %s', 'mg-orders' ),
				/* translators: %s: scanned code */
				'scanUnknown'    => __( 'This product is not in the order: %s', 'mg-orders' ),
				/* translators: %s: product name */
				'scanTooMany'    => __( 'Too many: %s is already packed in full.', 'mg-orders' ),
				'packAllDone'    => __( 'Everything is packed. Check the parcel and finish.', 'mg-orders' ),
				'packFinish'     => __( 'Finish packing', 'mg-orders' ),
				'packCancel'     => __( 'Back to the order list', 'mg-orders' ),
				'packPlus'       => __( 'Add one by hand (no code)', 'mg-orders' ),
				'packMinus'      => __( 'Take one back', 'mg-orders' ),
				'packNoCode'     => __( 'no code: confirm by hand', 'mg-orders' ),
				/* translators: 1: date, 2: user */
				'packedBefore'   => __( 'This order was already packed on %1$s (%2$s).', 'mg-orders' ),
				/* translators: %s: order number */
				'packedDone'     => __( 'Order #%s is packed.', 'mg-orders' ),
				'packEmpty'      => __( 'No orders are waiting to be packed.', 'mg-orders' ),
				'packTake'       => __( 'Take over', 'mg-orders' ),
				'packStop'       => __( 'Stop', 'mg-orders' ),
				/* translators: %s: time */
				'packMine'       => __( 'You have been packing since %s', 'mg-orders' ),
				/* translators: 1: person, 2: time */
				'packBy'         => __( '%1$s has been packing since %2$s', 'mg-orders' ),
				'packNoShip'     => __( 'no shipping: packed by itself', 'mg-orders' ),
				/* translators: %s: quantity */
				'packQty'        => __( 'Quantity %s: now scan the product.', 'mg-orders' ),
				/* translators: 1: quantity left, 2: product name */
				'packQtyTooMany' => __( 'Only %1$s more of %2$s are missing. Nothing was counted.', 'mg-orders' ),
				'packLabelNone'  => __( 'No shipping plugin can make a label for this order.', 'mg-orders' ),
				/* translators: 1: person, 2: minutes and seconds, 3: station */
				'packedBy'       => __( 'Packed by %1$s in %2$s (%3$s)', 'mg-orders' ),
				'packing'        => __( 'Packing', 'mg-orders' ),
				'transaction' => __( 'Transaction', 'mg-orders' ),
				'payLink' => __( 'Payment link', 'mg-orders' ),
				'copy' => __( 'Copy', 'mg-orders' ),
				'copied' => __( 'Copied.', 'mg-orders' ),
				'paySend' => __( 'Send to the customer', 'mg-orders' ),
				/* translators: 1: order action, 2: email recipients */
				'actionConfirm' => __( '%1$s: the email goes to %2$s. Click again to confirm.', 'mg-orders' ),
				/* translators: %s: order action */
				'actionConfirmNoMail' => __( '%s. Click again to confirm.', 'mg-orders' ),
				'refunded' => __( 'Refunded', 'mg-orders' ),
				'refundStart' => __( 'Refund…', 'mg-orders' ),
				'refund' => __( 'Refund', 'mg-orders' ),
				'orderActions' => __( 'Order actions', 'mg-orders' ),
				'run' => __( 'Run', 'mg-orders' ),
				'confirm' => __( 'Confirm', 'mg-orders' ),
				'refundExtra' => __( 'Extra amount', 'mg-orders' ),
				'refundReason' => __( 'Reason (optional, the customer may see it)', 'mg-orders' ),
				'refundShipping' => __( 'Refund the shipping', 'mg-orders' ),
				'restock' => __( 'Put the products back on stock', 'mg-orders' ),
				/* translators: %s: payment method */
				'refundGateway' => __( 'Return the money through %s', 'mg-orders' ),
				'refundManualOnly' => __( 'This payment method cannot return money by itself: it is a manual refund (you return the money yourself).', 'mg-orders' ),
				'refundRemaining' => __( 'Can still be refunded', 'mg-orders' ),
				'refundPreview' => __( 'Preview the refund', 'mg-orders' ),
				/* translators: %s: amount */
				'refundConfirmGateway' => __( 'Refund %s through the payment gateway: the money goes back to the customer and this cannot be taken back. Click again to confirm.', 'mg-orders' ),
				/* translators: %s: amount */
				'refundConfirmManual' => __( 'Manual refund of %s: WooCommerce records it, you return the money yourself. Click again to confirm.', 'mg-orders' ),
				'refundRestockNote' => __( 'The products go back on stock.', 'mg-orders' ),
				/* translators: %s: email name */
				'refundEmail' => __( 'WooCommerce sends: %s.', 'mg-orders' ),
				/* translators: %s: amount */
				'refundDone' => __( 'Refunded %s.', 'mg-orders' ),
				'refunds' => __( 'Refunds', 'mg-orders' ),
				'customerEdit' => __( 'Edit customer data', 'mg-orders' ),
				'accountHint' => __( 'email of a shop account (empty: guest)', 'mg-orders' ),
				'account' => __( 'Customer account', 'mg-orders' ),
				'customerPreview' => __( 'Preview the changes', 'mg-orders' ),
				/* translators: %s: changed fields */
				'customerChanges' => __( 'Changes: %s. Click again to save.', 'mg-orders' ),
				'customerNoChanges' => __( 'Nothing changed.', 'mg-orders' ),
				'customerUndo' => __( 'Undo the last change', 'mg-orders' ),
				/* translators: %s: names of fields */
				'undoSkipped' => __( 'Changed again in the meantime, these stay as they are: %s.', 'mg-orders' ),
				'checkFirst' => __( 'Check the order before trying again.', 'mg-orders' ),
				'packLeave'      => __( 'Finish or stop this order first.', 'mg-orders' ),
				/* translators: %s: e-mail names */
				'packEmails'     => __( 'WooCommerce will send the customer: %s. Finish again to confirm.', 'mg-orders' ),
				'chooseOrders'   => __( 'Tick at least one order first.', 'mg-orders' ),
				'overdue'        => __( 'Waiting too long', 'mg-orders' ),
				'history'        => __( 'History', 'mg-orders' ),
				'noHistory'      => __( 'No entries in the log yet.', 'mg-orders' ),
				'fullHistory'    => __( 'Full history in the Log', 'mg-orders' ),
			),
		) );
	}

	/* ------------------------------------------------------------------ notices */

	private static function notice_key() {
		return 'mgoms_orders_notice_' . get_current_user_id();
	}

	/** A message shown once at the top of the page (after a redirect). */
	public static function notice( $ok, $text ) {
		set_transient( self::notice_key(), array( 'ok' => (bool) $ok, 'text' => (string) $text ), 300 );
	}

	private static function show_notice() {
		$n = get_transient( self::notice_key() );
		if ( ! is_array( $n ) ) {
			return;
		}
		delete_transient( self::notice_key() );
		printf( '<p role="status" class="mgoms-orders-contact-notice %s">%s</p>', $n['ok'] ? 'is-ok' : 'is-error', esc_html( $n['text'] ) );
	}

	/* ------------------------------------------------------------------ AJAX */

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- every AJAX handler below calls ajax_guard() first (check_ajax_referer + capability).
	private static function ajax_guard() {
		check_ajax_referer( 'mgoms_orders_ajax' );
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_send_json_error( array( 'message' => $can->get_error_message() ), 403 );
		}
	}

	private static function ajax_result( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ) );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_view() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Service::details( absint( $_POST['id'] ?? 0 ) ) );
	}

	public static function ajax_status() {
		self::ajax_guard();
		$result = MGOMS_Orders_Service::change_status(
			array( absint( $_POST['id'] ?? 0 ) ),
			sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ),
			! empty( $_POST['dry_run'] )
		);
		if ( ! is_wp_error( $result ) && ! $result['changes'] && $result['skipped'] ) {
			$result = new WP_Error( 'mgoms_orders_skipped', implode( ' ', $result['skipped'] ) );
		}
		if ( ! is_wp_error( $result ) ) {
			foreach ( $result['changes'] as &$change ) {
				$change['from_label'] = MGOMS_Orders_Service::status_label( $change['from'] );
				$change['to_label']   = MGOMS_Orders_Service::status_label( $change['to'] );
			}
			unset( $change );
		}
		self::ajax_result( $result );
	}

	public static function ajax_note() {
		self::ajax_guard();
		$id     = absint( $_POST['id'] ?? 0 );
		$result = MGOMS_Orders_Service::add_note( $id, wp_unslash( $_POST['note'] ?? '' ), ! empty( $_POST['customer'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized by add_note().
		self::ajax_result( is_wp_error( $result ) ? $result : MGOMS_Orders_Service::details( $id ) );
	}

	public static function ajax_tracking() {
		self::ajax_guard();
		$id     = absint( $_POST['id'] ?? 0 );
		$result = MGOMS_Orders_Service::save_tracking(
			$id,
			sanitize_key( wp_unslash( $_POST['carrier'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['number'] ?? '' ) ),
			esc_url_raw( wp_unslash( $_POST['url'] ?? '' ) )
		);
		self::ajax_result( is_wp_error( $result ) ? $result : MGOMS_Orders_Service::details( $id ) );
	}

	/** Opens an order for packing by its number, ID or tracking number and puts the "being packed by" marker on it. */
	public static function ajax_pack_load() {
		self::ajax_guard();
		$id    = absint( $_POST['id'] ?? 0 ); // From the queue: the order ID itself, no search (own numbering may differ).
		$order = $id ? MGOMS_Orders_Service::order( $id ) : MGOMS_Orders_Packing::find_code( sanitize_text_field( wp_unslash( $_POST['ref'] ?? '' ) ) ); // Service::order() and find_code() check the capability too.
		if ( is_wp_error( $order ) ) {
			self::ajax_result( $order );
		}
		self::ajax_result( MGOMS_Orders_Packing::start( $order->get_id(), sanitize_text_field( wp_unslash( $_POST['station'] ?? '' ) ), ! empty( $_POST['take'] ) ) );
	}

	/** JSON object from the screen; every value is checked again in MGOMS_Orders_Actions. */
	private static function json_post( $key ) {
		$raw = json_decode( (string) wp_unslash( $_POST[ $key ] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, sanitized field by field in MGOMS_Orders_Actions; nonce in ajax_guard().
		return is_array( $raw ) ? $raw : array();
	}

	public static function ajax_refund_info() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::refund_info( absint( $_POST['id'] ?? 0 ) ) );
	}

	public static function ajax_refund() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::refund( absint( $_POST['id'] ?? 0 ), self::json_post( 'data' ), ! empty( $_POST['dry_run'] ) ) );
	}

	public static function ajax_order_action() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::run_action( absint( $_POST['id'] ?? 0 ), sanitize_title( wp_unslash( $_POST['order_action'] ?? '' ) ), ! empty( $_POST['dry_run'] ) ) );
	}

	public static function ajax_customer() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::customer( absint( $_POST['id'] ?? 0 ) ) );
	}

	public static function ajax_customer_save() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::update_customer( absint( $_POST['id'] ?? 0 ), self::json_post( 'data' ), ! empty( $_POST['dry_run'] ) ) );
	}

	public static function ajax_customer_undo() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Actions::undo_customer( absint( $_POST['id'] ?? 0 ), ! empty( $_POST['dry_run'] ) ) );
	}

	public static function ajax_pack_next() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Packing::next( array( 'shipping' => sanitize_text_field( wp_unslash( $_POST['shipping'] ?? '' ) ) ), sanitize_text_field( wp_unslash( $_POST['station'] ?? '' ) ) ) );
	}

	public static function ajax_pack_touch() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Packing::touch( absint( $_POST['id'] ?? 0 ) ) );
	}

	public static function ajax_pack_stop() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Packing::stop( absint( $_POST['id'] ?? 0 ) ) );
	}

	public static function ajax_pack_queue() {
		self::ajax_guard();
		self::ajax_result( MGOMS_Orders_Packing::queue( array( 'shipping' => sanitize_text_field( wp_unslash( $_POST['shipping'] ?? '' ) ) ) ) );
	}

	public static function ajax_pack_done() {
		self::ajax_guard();
		$raw    = json_decode( wp_unslash( $_POST['counts'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON, every value is cast to a number in MGOMS_Orders_Packing::done().
		$counts = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item_id => $c ) {
			if ( is_array( $c ) ) {
				$counts[ absint( $item_id ) ] = array( 'scanned' => (float) ( $c['scanned'] ?? 0 ), 'manual' => (float) ( $c['manual'] ?? 0 ), 'entered' => (float) ( $c['entered'] ?? 0 ) );
			}
		}
		self::ajax_result( MGOMS_Orders_Packing::done(
			absint( $_POST['id'] ?? 0 ),
			$counts,
			sanitize_key( wp_unslash( $_POST['status'] ?? '' ) ),
			sanitize_key( wp_unslash( $_POST['expect'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['station'] ?? '' ) )
		) );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/* ------------------------------------------------------------------ list: bulk actions, pick list */

	public static function bulk_action() {
		check_admin_referer( 'mgoms_orders_bulk' );
		$ids  = array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- absint.
		$back = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['back'] ?? '' ) ), self::url( 'list' ) );
		if ( isset( $_POST['pick'] ) || isset( $_POST['slip'] ) ) {
			if ( ! $ids ) {
				self::notice( false, __( 'Tick at least one order first.', 'mg-orders' ) );
				wp_safe_redirect( $back );
				exit;
			}
			wp_safe_redirect( isset( $_POST['slip'] ) ? self::packing_slip_url( $ids ) : self::pick_list_url( $ids ) );
			exit;
		}
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
		// Undo: the orders of the last bulk change go back, after the same preview.
		if ( isset( $_POST['undo'] ) ) {
			$undo = get_transient( self::undo_key() );
			if ( ! is_array( $undo ) ) {
				self::notice( false, __( 'There is no bulk change to undo.', 'mg-orders' ) );
				wp_safe_redirect( $back );
				exit;
			}
			$plan = MGOMS_Orders_Service::undo_map( (array) $undo['done'] );
			self::save_plan( 'undo', $plan['map'], $back, $plan['skipped'] );
			wp_safe_redirect( self::url( 'list', array( 'bulk' => 'preview' ) ) );
			exit;
		}
		if ( isset( $_POST['cancel'] ) ) {
			delete_transient( self::plan_key() );
			wp_safe_redirect( $back );
			exit;
		}
		// Step 2: the owner saw the preview and confirmed it.
		if ( isset( $_POST['confirm'] ) ) {
			$plan = get_transient( self::plan_key() );
			delete_transient( self::plan_key() );
			if ( ! is_array( $plan ) || ! hash_equals( (string) $plan['token'], sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ) ) ) {
				self::notice( false, __( 'The preview is out of date. Choose the orders and the status again.', 'mg-orders' ) );
				wp_safe_redirect( $back );
				exit;
			}
			$back   = $plan['back'];
			$before = MGOMS_Orders_Service::change_statuses( $plan['map'], true ); // What it was a moment ago: kept for "Undo".
			$result = MGOMS_Orders_Service::change_statuses( $plan['map'] );
			if ( ! is_wp_error( $result ) && ! is_wp_error( $before ) ) {
				if ( 'undo' === $plan['kind'] ) {
					delete_transient( self::undo_key() );
				} elseif ( $before['changes'] ) {
					$done = array();
					foreach ( $before['changes'] as $c ) {
						$done[] = array( $c['id'], $c['from'], $c['to'] );
					}
					set_transient( self::undo_key(), array( 'done' => $done, 'time' => time() ), DAY_IN_SECONDS );
				}
			}
			self::bulk_notice( $result );
			wp_safe_redirect( $back );
			exit;
		}
		// Step 1: nothing is changed yet, the preview comes first.
		$to = sanitize_key( wp_unslash( $_POST['status'] ?? '' ) );
		if ( '' === $to || ! $ids ) {
			self::notice( false, '' === $to ? __( 'Choose the new status first.', 'mg-orders' ) : __( 'Tick at least one order first.', 'mg-orders' ) );
			wp_safe_redirect( $back );
			exit;
		}
		self::save_plan( 'change', array_fill_keys( $ids, $to ), $back );
		wp_safe_redirect( self::url( 'list', array( 'bulk' => 'preview' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ bulk status change: preview and undo */

	private static function plan_key() {
		return 'mgoms_orders_bulk_plan_' . get_current_user_id();
	}

	private static function undo_key() {
		return 'mgoms_orders_bulk_undo_' . get_current_user_id();
	}

	/** A bulk change waiting for confirmation: order ID => new status. */
	private static function save_plan( $kind, array $map, $back, array $skipped = array() ) {
		set_transient( self::plan_key(), array(
			'kind'    => $kind,
			'map'     => array_map( 'sanitize_key', $map ),
			'back'    => $back,
			'skipped' => $skipped,
			'token'   => strtolower( wp_generate_password( 12, false ) ),
		), HOUR_IN_SECONDS );
	}

	private static function bulk_notice( $result ) {
		if ( is_wp_error( $result ) ) {
			self::notice( false, $result->get_error_message() );
		} elseif ( $result['queued'] ) {
			/* translators: %d: number of orders */
			self::notice( true, sprintf( __( '%d orders are being changed in the background, in parts. Each order gets a note when it is done.', 'mg-orders' ), $result['queued'] ) );
		} else {
			$text = sprintf(
				/* translators: %d: number of orders */
				_n( 'Status changed in %d order.', 'Status changed in %d orders.', count( $result['changes'] ), 'mg-orders' ),
				count( $result['changes'] )
			);
			if ( $result['skipped'] ) {
				/* translators: %d: number of orders */
				$text .= ' ' . sprintf( _n( '%d order skipped (it already had this status or was changed in the meantime).', '%d orders skipped (they already had this status or were changed in the meantime).', count( $result['skipped'] ), 'mg-orders' ), count( $result['skipped'] ) );
			}
			self::notice( true, $text );
		}
	}

	/** The preview of a bulk change (List tab, ?bulk=preview): what changes, which e-mails WooCommerce sends. */
	private static function bulk_preview() {
		$plan = get_transient( self::plan_key() );
		if ( ! is_array( $plan ) ) {
			echo '<p>' . esc_html__( 'The preview is out of date. Choose the orders and the status again.', 'mg-orders' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( self::url( 'list' ) ) . '">' . esc_html__( 'Back to the list', 'mg-orders' ) . '</a></p>';
			return;
		}
		$dry = MGOMS_Orders_Service::change_statuses( $plan['map'], true );
		if ( is_wp_error( $dry ) ) {
			echo '<p>' . esc_html( $dry->get_error_message() ) . '</p>';
			return;
		}
		$skipped = $plan['skipped'] + $dry['skipped'];
		$emails  = 0;
		foreach ( $dry['changes'] as $c ) {
			$emails += count( $c['emails'] );
		}
		?>
		<section class="mgoms-orders-admin-card mgoms-orders-bulk-preview">
			<h3>
				<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
				<?php echo 'undo' === $plan['kind'] ? esc_html__( 'Undo the last bulk change: preview', 'mg-orders' ) : esc_html__( 'Bulk status change: preview', 'mg-orders' ); ?>
			</h3>
			<p>
				<?php
				/* translators: %d: number of orders */
				echo esc_html( sprintf( _n( '%d order will change. Nothing is saved until you confirm.', '%d orders will change. Nothing is saved until you confirm.', count( $dry['changes'] ), 'mg-orders' ), count( $dry['changes'] ) ) );
				if ( count( $dry['changes'] ) > MGOMS_Orders_Service::BATCH ) {
					echo ' ' . esc_html__( 'They are changed in the background, in parts.', 'mg-orders' );
				}
				?>
			</p>
			<?php if ( $emails ) : ?>
				<p class="mgoms-orders-warning">
					<?php
					/* translators: %d: number of e-mails */
					echo esc_html( sprintf( _n( 'WooCommerce will send %d e-mail to customers. An e-mail cannot be taken back, also with “Undo”.', 'WooCommerce will send %d e-mails to customers. An e-mail cannot be taken back, also with “Undo”.', $emails, 'mg-orders' ), $emails ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $dry['changes'] ) : ?>
				<div class="mgoms-orders-table-wrap">
					<table class="mgoms-orders-queue-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Order', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'Status now', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'New status', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'E-mail to the customer', 'mg-orders' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $dry['changes'] as $c ) : ?>
								<tr>
									<td><a href="#" data-mgoms-orders-view="<?php echo (int) $c['id']; ?>">#<?php echo esc_html( $c['number'] ); ?></a></td>
									<td><?php echo esc_html( MGOMS_Orders_Service::status_label( $c['from'] ) ); ?></td>
									<td><strong><?php echo esc_html( MGOMS_Orders_Service::status_label( $c['to'] ) ); ?></strong></td>
									<td><?php echo $c['emails'] ? esc_html( implode( ', ', $c['emails'] ) ) : '<span class="mgoms-orders-admin-muted">' . esc_html__( 'none', 'mg-orders' ) . '</span>'; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
			<?php if ( $skipped ) : ?>
				<h4><?php esc_html_e( 'Skipped', 'mg-orders' ); ?></h4>
				<ul class="mgoms-orders-skipped">
					<?php foreach ( $skipped as $id => $why ) : ?>
						<?php $o = wc_get_order( (int) $id ); ?>
						<li>#<?php echo esc_html( $o ? $o->get_order_number() : (string) (int) $id ); ?>: <?php echo esc_html( $why ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mgoms_orders_bulk' ); ?>
				<input type="hidden" name="action" value="mgoms_orders_bulk">
				<input type="hidden" name="token" value="<?php echo esc_attr( $plan['token'] ); ?>">
				<input type="hidden" name="back" value="<?php echo esc_url( $plan['back'] ); ?>">
				<?php if ( $dry['changes'] ) : ?>
					<button class="button button-primary" name="confirm" value="1"><?php echo 'undo' === $plan['kind'] ? esc_html__( 'Undo the change', 'mg-orders' ) : esc_html__( 'Change the statuses', 'mg-orders' ); ?></button>
				<?php endif; ?>
				<button class="button" name="cancel" value="1"><?php esc_html_e( 'Cancel', 'mg-orders' ); ?></button>
			</form>
		</section>
		<?php
	}

	/** "Undo" of the last bulk change of this user (for a day). */
	private static function undo_bar() {
		$undo = get_transient( self::undo_key() );
		if ( ! is_array( $undo ) || empty( $undo['done'] ) ) {
			return;
		}
		$to = (string) ( $undo['done'][0][2] ?? '' );
		?>
		<form class="mgoms-orders-undo-bar" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mgoms_orders_bulk' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_bulk">
			<span>
				<?php
				echo esc_html( sprintf(
					/* translators: 1: number of orders, 2: status name, 3: time */
					_n( 'Last bulk change: %1$d order → %2$s (%3$s).', 'Last bulk change: %1$d orders → %2$s (%3$s).', count( $undo['done'] ), 'mg-orders' ),
					count( $undo['done'] ),
					MGOMS_Orders_Service::status_label( $to ),
					wp_date( get_option( 'time_format' ), (int) $undo['time'] )
				) );
				?>
			</span>
			<button class="button" name="undo" value="1"><?php esc_html_e( 'Undo…', 'mg-orders' ); ?></button>
		</form>
		<?php
	}

	/** Printable pick list (a separate page without the admin menu). */
	public static function pick_list_page() {
		check_admin_referer( 'mgoms_orders_pick_list' );
		$ids  = array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ?? '' ) ) ) );
		$list = MGOMS_Orders_Service::pick_list( $ids );
		if ( is_wp_error( $list ) ) {
			wp_die( esc_html( $list->get_error_message() ) );
		}
		$total = 0;
		foreach ( $list['rows'] as $row ) {
			$total += $row['qty'];
		}
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<title><?php esc_html_e( 'Pick list', 'mg-orders' ); ?> – <?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
<?php
	wp_register_style( 'mgoms-orders-print', MGOMS_ORDERS_URL . 'assets/print.css', array(), MGOMS_ORDERS_VERSION );
	wp_print_styles( 'mgoms-orders-print' );
	?>
</head>
<body class="mgoms-orders-print">
	<header>
		<h1><?php esc_html_e( 'Pick list', 'mg-orders' ); ?></h1>
		<p>
			<?php echo esc_html( get_bloginfo( 'name' ) . ' · ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?><br>
			<?php
			/* translators: 1: number of orders, 2: list of order numbers */
			echo esc_html( sprintf( _n( '%1$d order: %2$s', '%1$d orders: %2$s', count( $list['orders'] ), 'mg-orders' ), count( $list['orders'] ), '#' . implode( ', #', $list['orders'] ) ) );
			?>
		</p>
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print', 'mg-orders' ); ?></button>
	</header>
	<?php if ( ! $list['rows'] ) : ?>
		<p><?php esc_html_e( 'The chosen orders have no products.', 'mg-orders' ); ?></p>
	<?php else : ?>
		<table>
			<thead>
				<tr>
					<th class="mgoms-orders-check" aria-label="<?php esc_attr_e( 'Picked', 'mg-orders' ); ?>"></th>
					<th class="mgoms-orders-num"><?php esc_html_e( 'Qty', 'mg-orders' ); ?></th>
					<?php if ( ! empty( $list['has_location'] ) ) : ?>
						<th><?php esc_html_e( 'Location', 'mg-orders' ); ?></th>
						<?php endif; ?>
					<th><?php esc_html_e( 'Product', 'mg-orders' ); ?></th>
					<th><?php esc_html_e( 'SKU', 'mg-orders' ); ?></th>
					<th><?php esc_html_e( 'EAN', 'mg-orders' ); ?></th>
					<th><?php esc_html_e( 'Orders', 'mg-orders' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $list['rows'] as $row ) : ?>
					<tr>
						<td class="mgoms-orders-check"><span></span></td>
						<td class="mgoms-orders-num"><strong><?php echo esc_html( wc_stock_amount( $row['qty'] ) ); ?></strong></td>
						<?php if ( ! empty( $list['has_location'] ) ) : ?>
							<td><strong><?php echo esc_html( $row['location'] ); ?></strong></td>
							<?php endif; ?>
						<td><?php echo esc_html( $row['name'] ); ?></td>
						<td><?php echo esc_html( $row['sku'] ); ?></td>
						<td><?php echo esc_html( $row['ean'] ); ?></td>
						<td><?php echo esc_html( '#' . implode( ', #', $row['orders'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<td></td>
					<td class="mgoms-orders-num"><strong><?php echo esc_html( wc_stock_amount( $total ) ); ?></strong></td>
					<td colspan="<?php echo ! empty( $list['has_location'] ) ? 5 : 4; ?>">
						<?php
						/* translators: %d: number of product rows */
						echo esc_html( sprintf( _n( '%d product', '%d products', count( $list['rows'] ), 'mg-orders' ), count( $list['rows'] ) ) );
						?>
					</td>
				</tr>
			</tfoot>
		</table>
	<?php endif; ?>
</body>
</html>
		<?php
		exit;
	}

	/* ------------------------------------------------------------------ page */

	public static function render() {
		if ( is_wp_error( MGOMS_Orders_Service::check_cap() ) ) {
			return;
		}
		$tab = self::current_tab();
		?>
		<div class="wrap mgoms-orders-admin mgoms-orders-theme-<?php echo esc_attr( self::THEME ); ?>">
			<header class="mgoms-orders-admin-header">
				<div class="mgoms-orders-admin-brand">
					<span class="mgoms-orders-admin-logo"><img src="<?php echo esc_url( MGOMS_ORDERS_URL . 'assets/mg-oms-logo.webp' ); ?>" alt="MG OMS" width="58" height="58"></span>
					<div>
						<p class="mgoms-orders-admin-eyebrow"><?php esc_html_e( 'WOOCOMMERCE PLUGIN', 'mg-orders' ); ?></p>
						<h1>
							<?php esc_html_e( 'MG Orders', 'mg-orders' ); ?>
							<a class="mgoms-orders-admin-version" href="<?php echo esc_url( self::url( 'changelog' ) ); ?>" aria-label="<?php esc_attr_e( 'Version – full changelog', 'mg-orders' ); ?>"><?php echo esc_html( MGOMS_ORDERS_RELEASE ); ?></a>
						</h1>
						<p><?php esc_html_e( 'Order fulfillment desk: what to pack today, what to ship and what is waiting too long.', 'mg-orders' ); ?></p>
					</div>
				</div>
			</header>

			<nav class="mgoms-orders-admin-nav" aria-label="<?php esc_attr_e( 'MG Orders sections', 'mg-orders' ); ?>">
				<?php foreach ( self::tabs() as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $key ) ); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<main class="mgoms-orders-admin-main">
				<?php
				self::show_notice();
				if ( 'list' === $tab ) {
					self::tab_list();
				} elseif ( 'pack' === $tab ) {
					self::tab_pack();
				} elseif ( 'statuses' === $tab ) {
					self::tab_statuses();
				} elseif ( 'rules' === $tab ) {
					self::tab_rules();
				} elseif ( 'log' === $tab ) {
					self::tab_log();
				} elseif ( 'backup' === $tab ) {
					MGOMS_Orders_Backup_Screen::render();
				} elseif ( 'faq' === $tab ) {
					MGOMS_Orders_Help::faq();
				} elseif ( 'about' === $tab ) {
					MGOMS_Orders_Help::about();
				} else {
					self::tab_board();
				}
				?>
			</main>

			<footer class="mgoms-orders-admin-footer">
				<?php esc_html_e( 'MG Orders', 'mg-orders' ); ?> <?php echo esc_html( MGOMS_ORDERS_RELEASE ); ?> ·
				<a href="<?php echo esc_url( self::url( 'about' ) ); ?>"><?php esc_html_e( 'About', 'mg-orders' ); ?></a> ·
				<a href="<?php echo esc_url( self::url( 'contact' ) ); ?>"><?php esc_html_e( 'Report a bug or an idea', 'mg-orders' ); ?></a> ·
				<a href="https://mgoms.pl" target="_blank" rel="noopener">mgoms.pl</a>
			</footer>

			<aside class="mgoms-orders-drawer" data-mgoms-orders-drawer hidden aria-live="polite" aria-label="<?php esc_attr_e( 'Order quick view', 'mg-orders' ); ?>"></aside>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ filters */

	private static function filter_bar( $tab, array $f, $with_status ) {
		$select = function ( $name, $label, array $choices ) use ( $f ) {
			?>
			<label>
				<span><?php echo esc_html( $label ); ?></span>
				<select name="<?php echo esc_attr( $name ); ?>">
					<option value=""><?php esc_html_e( 'All', 'mg-orders' ); ?></option>
					<?php foreach ( $choices as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $f[ $name ] ?? '', (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php
		};
		$countries = array();
		foreach ( WC()->countries->get_countries() as $code => $name ) {
			$countries[ $code ] = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		}
		?>
		<form class="mgoms-orders-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<label class="mgoms-orders-filter-wide">
				<span><?php esc_html_e( 'Search', 'mg-orders' ); ?></span>
				<input type="search" name="s" value="<?php echo esc_attr( $f['s'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Order number, customer, e-mail…', 'mg-orders' ); ?>">
			</label>
			<label class="mgoms-orders-filter-wide">
				<span><?php esc_html_e( 'Product', 'mg-orders' ); ?></span>
				<input type="search" name="product" value="<?php echo esc_attr( $f['product'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Name, SKU or EAN', 'mg-orders' ); ?>">
			</label>
			<?php
			if ( $with_status ) {
				$select( 'status', __( 'Status', 'mg-orders' ), wp_list_pluck( MGOMS_Orders_Statuses::all(), 'label' ) );
			}
			$select( 'shipping', __( 'Shipping method', 'mg-orders' ), MGOMS_Orders_Service::shipping_choices() );
			$select( 'payment', __( 'Payment', 'mg-orders' ), MGOMS_Orders_Service::payment_choices() );
			$select( 'country', __( 'Shipping country', 'mg-orders' ), $countries );
			$select( 'source', __( 'Source', 'mg-orders' ), MGOMS_Orders_Service::sources() );
			$select( 'shipment', __( 'Shipment', 'mg-orders' ), array( 'yes' => __( 'Has a tracking number', 'mg-orders' ), 'no' => __( 'No tracking number yet', 'mg-orders' ) ) );
			// Sales channels (MG OMS Center connector 1.3.0): only when a sales module reports one; otherwise the bar stays as before.
			$channels = MGOMS_Orders_Service::channel_choices();
			if ( $channels ) {
				$select( 'channel', __( 'Channel', 'mg-orders' ), $channels );
			}
			?>
			<div class="mgoms-orders-filter-buttons">
				<button class="button button-primary"><?php esc_html_e( 'Filter', 'mg-orders' ); ?></button>
				<?php if ( $f ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( $tab ) ); ?>"><?php esc_html_e( 'Clear', 'mg-orders' ); ?></a>
				<?php endif; ?>
			</div>
		</form>
		<?php
		self::views_bar( $tab, $f );
	}

	/* ------------------------------------------------------------------ saved filter views (per user) */

	/** Saved views of the current user: [ id, name, tab, filters ]. */
	public static function views() {
		$out = array();
		foreach ( (array) get_user_meta( get_current_user_id(), 'mgoms_orders_views', true ) as $v ) {
			if ( is_array( $v ) && ! empty( $v['id'] ) && ! empty( $v['name'] ) ) {
				$out[] = array(
					'id'      => sanitize_key( $v['id'] ),
					'name'    => sanitize_text_field( $v['name'] ),
					'tab'     => 'list' === ( $v['tab'] ?? '' ) ? 'list' : 'board',
					'filters' => MGOMS_Orders_Service::clean_filters( (array) ( $v['filters'] ?? array() ) ),
				);
			}
		}
		return $out;
	}

	private static function views_bar( $tab, array $f ) {
		$views = self::views();
		if ( ! $views && ! $f ) {
			return;
		}
		?>
		<form class="mgoms-orders-views" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mgoms_orders_views' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_views">
			<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
			<input type="hidden" name="filters" value="<?php echo esc_attr( (string) wp_json_encode( $f ) ); ?>">
			<?php if ( $views ) : ?>
				<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'Saved views:', 'mg-orders' ); ?></span>
				<?php foreach ( $views as $v ) : ?>
					<span class="mgoms-orders-view-chip<?php echo $v['filters'] === $f && $v['tab'] === $tab ? ' is-current' : ''; ?>">
						<a href="<?php echo esc_url( self::url( $v['tab'], $v['filters'] ) ); ?>"><?php echo esc_html( $v['name'] ); ?></a>
						<button class="button-link" name="delete" value="<?php echo esc_attr( $v['id'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: view name */ __( 'Delete the view “%s”', 'mg-orders' ), $v['name'] ) ); ?>" data-mgoms-orders-confirm="<?php echo esc_attr( sprintf( /* translators: %s: view name */ __( 'Delete the view “%s”?', 'mg-orders' ), $v['name'] ) ); ?>">×</button>
					</span>
				<?php endforeach; ?>
			<?php endif; ?>
			<?php if ( $f ) : ?>
				<label class="mgoms-orders-view-save">
					<span class="screen-reader-text"><?php esc_html_e( 'Name of the view', 'mg-orders' ); ?></span>
					<input type="text" name="name" maxlength="40" placeholder="<?php esc_attr_e( 'Name, e.g. InPost to pack', 'mg-orders' ); ?>">
				</label>
				<button class="button" name="save" value="1"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span> <?php esc_html_e( 'Save these filters as a view', 'mg-orders' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	/** Saves or deletes a view of the current user (only their own; nothing in the shop changes). */
	public static function views_action() {
		check_admin_referer( 'mgoms_orders_views' );
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
		$tab   = 'list' === sanitize_key( wp_unslash( $_POST['tab'] ?? '' ) ) ? 'list' : 'board';
		$raw   = json_decode( wp_unslash( $_POST['filters'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- JSON, cleaned by clean_filters().
		$f     = MGOMS_Orders_Service::clean_filters( is_array( $raw ) ? $raw : array() );
		$views = self::views();
		if ( ! empty( $_POST['delete'] ) ) {
			$id    = sanitize_key( wp_unslash( $_POST['delete'] ) );
			$views = array_values( array_filter( $views, function ( $v ) use ( $id ) {
				return $v['id'] !== $id;
			} ) );
			self::notice( true, __( 'View deleted.', 'mg-orders' ) );
		} elseif ( ! empty( $_POST['save'] ) ) {
			$name = mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ), 0, 40 );
			if ( '' === $name || ! $f ) {
				self::notice( false, '' === $name ? __( 'Give the view a name.', 'mg-orders' ) : __( 'Choose some filters first.', 'mg-orders' ) );
			} elseif ( count( $views ) >= self::VIEWS_MAX ) {
				/* translators: %d: number of views */
				self::notice( false, sprintf( __( 'You can keep up to %d views. Delete one first.', 'mg-orders' ), self::VIEWS_MAX ) );
			} else {
				$views[] = array( 'id' => 'v' . substr( md5( $name . microtime() ), 0, 8 ), 'name' => $name, 'tab' => $tab, 'filters' => $f );
				/* translators: %s: view name */
				self::notice( true, sprintf( __( 'View “%s” saved.', 'mg-orders' ), $name ) );
			}
		}
		update_user_meta( get_current_user_id(), 'mgoms_orders_views', $views );
		wp_safe_redirect( self::url( $tab, $f ) );
		exit;
	}

	/** "Being packed by …" marker of the packing assistant on the board and the list. */
	private static function lock_tag( WC_Order $order ) {
		$lock = MGOMS_Orders_Packing::lock_info( $order );
		if ( ! $lock ) {
			return;
		}
		printf(
			'<span class="mgoms-orders-tag is-lock" title="%1$s"><span class="dashicons dashicons-lock" aria-hidden="true"></span> %2$s</span>',
			/* translators: 1: person, 2: time */
			esc_attr( sprintf( __( '%1$s has been packing since %2$s', 'mg-orders' ), $lock['name'], $lock['time'] ) ),
			esc_html( '' !== $lock['name'] ? $lock['name'] : __( 'Somebody', 'mg-orders' ) )
		);
	}

	/** Small pieces shared by the board and the list: the sales channel (when there is one) and the order source. */
	private static function source_badge( WC_Order $order ) {
		$via     = $order->get_created_via();
		$label   = MGOMS_Orders_Service::source_label( $via );
		$channel = MGOMS_Orders_Service::order_channel( $order );
		if ( $channel ) {
			$title = '' !== $channel['account']
				/* translators: 1: sales channel, 2: seller account in that channel */
				? sprintf( __( 'Sales channel: %1$s, account %2$s', 'mg-orders' ), $channel['name'], $channel['account'] )
				/* translators: %s: sales channel */
				: sprintf( __( 'Sales channel: %s', 'mg-orders' ), $channel['name'] );
			printf(
				'<span class="mgoms-orders-channel%1$s" style="--mgoms-orders-channel: %2$s" title="%3$s">%4$s%5$s</span>',
				'' !== $channel['icon'] ? ' has-icon' : '',
				esc_attr( $channel['color'] ),
				esc_attr( $title ),
				'' !== $channel['icon'] ? '<img src="' . esc_url( $channel['icon'] ) . '" alt="" width="14" height="14">' : '',
				esc_html( $channel['name'] )
			);
			// The source says the same as the channel (e.g. "Allegro"): one badge is enough.
			if ( 0 === strcasecmp( $label, $channel['name'] ) ) {
				return;
			}
		}
		printf( '<span class="mgoms-orders-source mgoms-orders-source-%s">%s</span>', esc_attr( sanitize_html_class( $via ? $via : 'unknown' ) ), esc_html( $label ) );
	}

	/** "Ship" buttons of the active shipping plugins (e.g. yellow InPost, orange "Wysyłam z Allegro"), only for an order without a parcel. */
	private static function send_buttons( WC_Order $order ) {
		foreach ( MGOMS_Orders_Shipments::send_links( $order ) as $l ) {
			if ( ! empty( $l['disabled'] ) ) {
				printf(
					'<span class="button button-small mgoms-orders-send is-disabled" aria-disabled="true" title="%1$s">%2$s</span> ',
					esc_attr( $l['hint'] ),
					esc_html( $l['text'] )
				);
				continue;
			}
			printf(
				'<a class="button button-small mgoms-orders-send%1$s" href="%2$s"%3$s%4$s>%5$s</a> ',
				$l['color'] ? ' has-color' : '',
				esc_url( $l['url'] ),
				$l['color'] ? ' style="--mgoms-orders-send-bg: ' . esc_attr( $l['color'] ) . '; --mgoms-orders-send-fg: ' . esc_attr( $l['text_color'] ) . '"' : '',
				'' !== $l['hint'] ? ' title="' . esc_attr( $l['hint'] ) . '"' : '',
				esc_html( $l['text'] )
			);
		}
	}

	private static function customer_name( WC_Order $order ) {
		$name = trim( $order->get_formatted_billing_full_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_company() ) ?: $order->get_billing_email();
		}
		return '' !== $name ? $name : __( 'Guest', 'mg-orders' );
	}

	private static function age( WC_Order $order ) {
		$d = $order->get_date_created();
		/* translators: %s: time, e.g. "2 hours" */
		return $d ? sprintf( __( '%s ago', 'mg-orders' ), human_time_diff( $d->getTimestamp() ) ) : '';
	}

	private static function shipping_names( WC_Order $order ) {
		$names = array();
		foreach ( $order->get_shipping_methods() as $m ) {
			$names[] = $m->get_name();
		}
		return implode( ', ', $names );
	}

	/* ------------------------------------------------------------------ Board tab */

	private static function tab_board() {
		$f = self::filters();
		unset( $f['status'] );
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Orders board', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'Drag an order to another column to change its status. Click the order number for the quick view.', 'mg-orders' ); ?></span>
		</div>
		<div class="mgoms-orders-layout">
		<?php self::status_panel( '' ); ?>
		<div class="mgoms-orders-layout-main">
		<?php self::filter_bar( 'board', $f, false ); ?>
		<div class="mgoms-orders-board-tools">
			<button type="button" class="button" data-mgoms-orders-pick-selected><span class="dashicons dashicons-printer" aria-hidden="true"></span> <?php esc_html_e( 'Print pick list for ticked orders', 'mg-orders' ); ?></button>
			<button type="button" class="button" data-mgoms-orders-slip-selected><span class="dashicons dashicons-media-text" aria-hidden="true"></span> <?php esc_html_e( 'Print packing slips for ticked orders', 'mg-orders' ); ?></button>
			<a class="button" href="<?php echo esc_url( self::url( 'pack' ) ); ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'Pack with a scanner', 'mg-orders' ); ?></a>
			<span class="mgoms-orders-admin-muted" data-mgoms-orders-toast role="status"></span>
		</div>
		<div class="mgoms-orders-board" data-mgoms-orders-board>
			<?php
			foreach ( MGOMS_Orders_Service::board_statuses() as $status ) :
				$res = MGOMS_Orders_Service::find( $f, 1, self::COLUMN_LIMIT, array( $status ) );
				if ( is_wp_error( $res ) ) {
					continue;
				}
				?>
				<section class="mgoms-orders-column mgoms-orders-column-<?php echo esc_attr( $status ); ?>" style="--mgoms-orders-status: <?php echo esc_attr( MGOMS_Orders_Statuses::color( $status ) ); ?>" data-mgoms-orders-column="<?php echo esc_attr( $status ); ?>" aria-label="<?php echo esc_attr( MGOMS_Orders_Service::status_label( $status ) ); ?>">
					<header>
						<label class="mgoms-orders-column-all">
							<input type="checkbox" data-mgoms-orders-column-all aria-label="<?php esc_attr_e( 'Tick all orders in this column', 'mg-orders' ); ?>">
							<strong><?php echo esc_html( MGOMS_Orders_Service::status_label( $status ) ); ?></strong>
						</label>
						<span class="mgoms-orders-count" data-mgoms-orders-count><?php echo (int) $res['total']; ?></span>
					</header>
					<div class="mgoms-orders-cards" data-mgoms-orders-cards>
						<?php
						foreach ( $res['orders'] as $order ) {
							self::card( $order );
						}
						?>
					</div>
					<?php if ( $res['total'] > count( $res['orders'] ) ) : ?>
						<a class="mgoms-orders-column-more" href="<?php echo esc_url( self::url( 'list', $f + array( 'status' => $status ) ) ); ?>">
							<?php
							/* translators: %d: number of orders */
							echo esc_html( sprintf( __( 'All %d in the list →', 'mg-orders' ), $res['total'] ) );
							?>
						</a>
					<?php elseif ( ! $res['orders'] ) : ?>
						<p class="mgoms-orders-column-empty"><?php esc_html_e( 'No orders.', 'mg-orders' ); ?></p>
					<?php endif; ?>
				</section>
			<?php endforeach; ?>
		</div>
		</div>
		</div>
		<?php
	}

	private static function card( WC_Order $order ) {
		$overdue  = MGOMS_Orders_Service::is_overdue( $order );
		$tracking = MGOMS_Orders_Shipments::first( $order );
		$items    = $order->get_item_count();
		?>
		<article class="mgoms-orders-card<?php echo $overdue ? ' is-overdue' : ''; ?>" draggable="true" data-mgoms-orders-card="<?php echo (int) $order->get_id(); ?>" data-number="<?php echo esc_attr( $order->get_order_number() ); ?>">
			<div class="mgoms-orders-card-head">
				<input type="checkbox" data-mgoms-orders-pick value="<?php echo (int) $order->get_id(); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: order number */ __( 'Tick order #%s', 'mg-orders' ), $order->get_order_number() ) ); ?>">
				<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>" data-mgoms-orders-view="<?php echo (int) $order->get_id(); ?>" class="mgoms-orders-card-number">#<?php echo esc_html( $order->get_order_number() ); ?></a>
				<?php self::lock_tag( $order ); ?>
				<?php self::source_badge( $order ); ?>
			</div>
			<p class="mgoms-orders-card-customer"><?php echo esc_html( self::customer_name( $order ) ); ?></p>
			<p class="mgoms-orders-card-meta">
				<?php
				/* translators: %d: number of items */
				echo esc_html( sprintf( _n( '%d item', '%d items', $items, 'mg-orders' ), $items ) . ' · ' . MGOMS_Orders_Service::money( $order->get_total(), $order ) . ' · ' . self::age( $order ) );
				?>
			</p>
			<?php $ship = self::shipping_names( $order ); ?>
			<?php if ( $ship || $tracking || $overdue ) : ?>
				<p class="mgoms-orders-card-meta">
					<?php echo esc_html( $ship ); ?>
					<?php if ( $tracking ) : ?>
						<span class="mgoms-orders-tag" title="<?php echo esc_attr( trim( $tracking['carrier'] . ' ' . $tracking['number'] . ( $tracking['status_label'] ? ' · ' . $tracking['status_label'] : '' ) ) ); ?>"><span class="dashicons dashicons-location" aria-hidden="true"></span><?php echo esc_html( '' !== $tracking['carrier'] ? $tracking['carrier'] : __( 'tracking', 'mg-orders' ) ); ?></span>
					<?php endif; ?>
					<?php if ( $overdue ) : ?>
						<span class="mgoms-orders-tag is-warn"><?php esc_html_e( 'Waiting too long', 'mg-orders' ); ?></span>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</article>
		<?php
	}

	/* ------------------------------------------------------------------ status panel (left side of board and list) */

	private static function status_panel( $current ) {
		$total = 0;
		$panel = MGOMS_Orders_Statuses::panel();
		foreach ( $panel as $g ) {
			foreach ( $g['statuses'] as $st ) {
				$total += $st['count'];
			}
		}
		?>
		<nav class="mgoms-orders-panel" aria-label="<?php esc_attr_e( 'Order statuses', 'mg-orders' ); ?>">
			<a class="mgoms-orders-panel-all<?php echo '' === $current ? ' is-current' : ''; ?>" href="<?php echo esc_url( self::url( 'list' ) ); ?>">
				<span><?php esc_html_e( 'All orders', 'mg-orders' ); ?></span>
				<span class="mgoms-orders-panel-count"><?php echo (int) $total; ?></span>
			</a>
			<?php foreach ( $panel as $g ) : ?>
				<p class="mgoms-orders-panel-group"><?php echo esc_html( $g['name'] ); ?></p>
				<ul>
					<?php foreach ( $g['statuses'] as $st ) : ?>
						<li>
							<a href="<?php echo esc_url( self::url( 'list', array( 'status' => $st['slug'] ) ) ); ?>" class="<?php echo $current === $st['slug'] ? 'is-current' : ''; ?>" <?php echo $current === $st['slug'] ? 'aria-current="page"' : ''; ?>>
								<span class="mgoms-orders-dot" style="--mgoms-orders-status: <?php echo esc_attr( $st['color'] ); ?>" aria-hidden="true"></span>
								<span class="mgoms-orders-panel-label"><?php echo esc_html( $st['label'] ); ?></span>
								<span class="mgoms-orders-panel-count"><?php echo (int) $st['count']; ?></span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endforeach; ?>
			<?php if ( ! is_wp_error( MGOMS_Orders_Statuses::check_cap() ) ) : ?>
				<a class="mgoms-orders-panel-edit" href="<?php echo esc_url( self::url( 'statuses' ) ); ?>"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span> <?php esc_html_e( 'Edit statuses', 'mg-orders' ); ?></a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/* ------------------------------------------------------------------ Statuses tab */

	/** One form for the whole Statuses tab; the pressed button says what to do. */
	public static function statuses_action() {
		check_admin_referer( 'mgoms_orders_statuses' );
		$can = MGOMS_Orders_Statuses::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- every value is sanitized by MGOMS_Orders_Statuses.
		$result = true;
		$text   = __( 'Saved.', 'mg-orders' );
		// Edits in the tables are saved first, whichever button was pressed, so nothing typed is lost.
		foreach ( (array) ( $post['groups'] ?? array() ) as $id => $name ) {
			$r = MGOMS_Orders_Statuses::save_group( (string) $id, (string) $name );
			if ( is_wp_error( $r ) ) {
				$result = $r;
				break;
			}
		}
		if ( ! is_wp_error( $result ) ) {
			foreach ( (array) ( $post['st'] ?? array() ) as $slug => $row ) {
				$r = MGOMS_Orders_Statuses::save_status( array( 'slug' => (string) $slug ) + (array) $row );
				if ( is_wp_error( $r ) ) {
					$result = $r;
					break;
				}
			}
		}
		if ( is_wp_error( $result ) ) {
			// Stop here: the message says what to fix.
			$text = '';
		} elseif ( ! empty( $post['move'] ) ) {
			list( $slug, $dir ) = array_pad( explode( ':', sanitize_text_field( $post['move'] ) ), 2, '' );
			$result             = MGOMS_Orders_Statuses::move_status( $slug, 'up' === $dir ? -1 : 1 );
			$text               = '';
		} elseif ( ! empty( $post['move_group'] ) ) {
			list( $id, $dir ) = array_pad( explode( ':', sanitize_text_field( $post['move_group'] ) ), 2, '' );
			$result           = MGOMS_Orders_Statuses::move_group( $id, 'up' === $dir ? -1 : 1 );
			$text             = '';
		} elseif ( ! empty( $post['delete'] ) ) {
			$result = MGOMS_Orders_Statuses::delete_status( sanitize_key( $post['delete'] ) );
			$text   = __( 'Status deleted.', 'mg-orders' );
		} elseif ( ! empty( $post['delete_group'] ) ) {
			$result = MGOMS_Orders_Statuses::delete_group( sanitize_key( $post['delete_group'] ) );
			$text   = __( 'Group deleted.', 'mg-orders' );
		} elseif ( ! empty( $post['add'] ) ) {
			$new    = (array) ( $post['new'] ?? array() );
			$result = MGOMS_Orders_Statuses::save_status( array( 'slug' => '' ) + $new );
			/* translators: %s: status name */
			$text = is_wp_error( $result ) ? '' : sprintf( __( 'Status “%s” added.', 'mg-orders' ), $result['after']['name'] );
		} elseif ( ! empty( $post['add_group'] ) ) {
			$result = MGOMS_Orders_Statuses::save_group( '', (string) ( $post['new_group'] ?? '' ) );
			$text   = __( 'Group added.', 'mg-orders' );
		}
		if ( is_wp_error( $result ) ) {
			self::notice( false, $result->get_error_message() );
		} elseif ( '' !== $text ) {
			self::notice( true, $text );
		}
		wp_safe_redirect( self::url( 'statuses' ) );
		exit;
	}

	/** Gives back (or forgets) the own statuses orders had before MG Orders was deleted with its data kept. */
	public static function restore_action() {
		check_admin_referer( 'mgoms_orders_restore' );
		$forget = ! empty( $_POST['forget'] );
		$result = MGOMS_Orders_Service::restore_statuses( false, $forget );
		if ( is_wp_error( $result ) ) {
			self::notice( false, $result->get_error_message() );
		} elseif ( $forget ) {
			self::notice( true, __( 'The statuses from before deleting the plugin are forgotten. Orders keep their present status.', 'mg-orders' ) );
		} else {
			self::bulk_notice( $result );
		}
		wp_safe_redirect( self::url( 'statuses' ) );
		exit;
	}

	/** The card with the orders that can get back their status from before deleting MG Orders (preview, then confirm). */
	private static function restore_card() {
		$r = MGOMS_Orders_Service::restorable();
		if ( is_wp_error( $r ) || ! $r['ids'] ) {
			return;
		}
		$dry = MGOMS_Orders_Service::change_statuses( $r['map'], true );
		if ( is_wp_error( $dry ) ) {
			return;
		}
		$skipped = $r['skipped'] + $dry['skipped'];
		?>
		<section class="mgoms-orders-admin-card mgoms-orders-bulk-preview">
			<h3><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php esc_html_e( 'Statuses from before deleting the plugin', 'mg-orders' ); ?></h3>
			<p>
				<?php
				/* translators: %d: number of orders */
				echo esc_html( sprintf( _n( 'When MG Orders was deleted, %d order in your own status was moved to Processing or On hold. The status can come back now.', 'When MG Orders was deleted, %d orders in your own statuses were moved to Processing or On hold. The statuses can come back now.', count( $r['ids'] ), 'mg-orders' ), count( $r['ids'] ) ) );
				?>
			</p>
			<?php if ( $dry['changes'] ) : ?>
				<div class="mgoms-orders-table-wrap">
					<table class="mgoms-orders-queue-table">
						<thead><tr><th><?php esc_html_e( 'Order', 'mg-orders' ); ?></th><th><?php esc_html_e( 'Status now', 'mg-orders' ); ?></th><th><?php esc_html_e( 'Status before deleting', 'mg-orders' ); ?></th><th><?php esc_html_e( 'E-mail to the customer', 'mg-orders' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( array_slice( $dry['changes'], 0, 50 ) as $c ) : ?>
								<tr>
									<td><a href="#" data-mgoms-orders-view="<?php echo (int) $c['id']; ?>">#<?php echo esc_html( $c['number'] ); ?></a></td>
									<td><?php echo esc_html( MGOMS_Orders_Service::status_label( $c['from'] ) ); ?></td>
									<td><strong><?php echo esc_html( MGOMS_Orders_Service::status_label( $c['to'] ) ); ?></strong></td>
									<td><?php echo $c['emails'] ? esc_html( implode( ', ', $c['emails'] ) ) : '<span class="mgoms-orders-admin-muted">' . esc_html__( 'none', 'mg-orders' ) . '</span>'; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php if ( count( $dry['changes'] ) > 50 ) : ?>
					<p class="mgoms-orders-admin-muted">
						<?php
						/* translators: %d: number of orders */
						echo esc_html( sprintf( _n( '…and %d more order.', '…and %d more orders.', count( $dry['changes'] ) - 50, 'mg-orders' ), count( $dry['changes'] ) - 50 ) );
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $skipped ) : ?>
				<p class="mgoms-orders-admin-muted">
					<?php
					/* translators: %d: number of orders */
					echo esc_html( sprintf( _n( '%d order stays as it is (its status changed since then, or the status does not exist now).', '%d orders stay as they are (their status changed since then, or the status does not exist now).', count( $skipped ), 'mg-orders' ), count( $skipped ) ) );
					?>
				</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mgoms_orders_restore' ); ?>
				<input type="hidden" name="action" value="mgoms_orders_restore">
				<?php if ( $dry['changes'] ) : ?>
					<button class="button button-primary" name="restore" value="1"><?php esc_html_e( 'Give the statuses back', 'mg-orders' ); ?></button>
				<?php endif; ?>
				<button class="button" name="forget" value="1" data-mgoms-orders-confirm="<?php esc_attr_e( 'Forget the old statuses? Orders keep their present status and this card disappears.', 'mg-orders' ); ?>"><?php esc_html_e( 'Keep the present statuses', 'mg-orders' ); ?></button>
			</form>
		</section>
		<?php
	}

	private static function tab_statuses() {
		$can = MGOMS_Orders_Statuses::check_cap();
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Order statuses', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'Group statuses, give them colours and choose the board columns. The order here is the order on the board and in the side panel.', 'mg-orders' ); ?></span>
		</div>
		<?php
		if ( is_wp_error( $can ) ) {
			echo '<p>' . esc_html( $can->get_error_message() ) . '</p>';
			return;
		}
		self::restore_card();
		$groups = MGOMS_Orders_Statuses::groups();
		$all    = MGOMS_Orders_Statuses::all();
		$keys   = array_keys( $all );
		$gkeys  = array_keys( $groups );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mgoms-orders-statuses">
			<?php wp_nonce_field( 'mgoms_orders_statuses' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_statuses">
			<?php // Enter in a text field presses the first button of the form: let it be "Save", not an arrow. ?>
			<button class="mgoms-orders-default-submit" name="save" value="1" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Save changes', 'mg-orders' ); ?></button>

			<section class="mgoms-orders-admin-card">
				<h3><span class="dashicons dashicons-tag" aria-hidden="true"></span> <?php esc_html_e( 'Statuses', 'mg-orders' ); ?></h3>
				<div class="mgoms-orders-table-wrap">
					<table class="mgoms-orders-queue-table mgoms-orders-status-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Position', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'Colour', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'Name', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'Group', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'On the board', 'mg-orders' ); ?></th>
								<th><?php esc_html_e( 'Paid', 'mg-orders' ); ?></th>
								<th class="mgoms-orders-num"><?php esc_html_e( 'Orders', 'mg-orders' ); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $all as $slug => $row ) :
								$i     = array_search( $slug, $keys, true );
								$field = 'st[' . $slug . ']';
								$count = MGOMS_Orders_Statuses::count( $slug );
								?>
								<tr>
									<td class="mgoms-orders-arrows">
										<button class="button-link" name="move" value="<?php echo esc_attr( $slug . ':up' ); ?>" <?php disabled( 0, $i ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: status name */ __( 'Move “%s” up', 'mg-orders' ), $row['label'] ) ); ?>">▲</button>
										<button class="button-link" name="move" value="<?php echo esc_attr( $slug . ':down' ); ?>" <?php disabled( count( $keys ) - 1, $i ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: status name */ __( 'Move “%s” down', 'mg-orders' ), $row['label'] ) ); ?>">▼</button>
									</td>
									<td><input type="color" name="<?php echo esc_attr( $field . '[color]' ); ?>" value="<?php echo esc_attr( $row['color'] ); ?>" aria-label="<?php esc_attr_e( 'Colour', 'mg-orders' ); ?>"></td>
									<td>
										<?php if ( $row['custom'] ) : ?>
											<input type="text" name="<?php echo esc_attr( $field . '[name]' ); ?>" value="<?php echo esc_attr( $row['name'] ); ?>" maxlength="<?php echo (int) MGOMS_Orders_Statuses::NAME_MAX; ?>" required aria-label="<?php esc_attr_e( 'Name', 'mg-orders' ); ?>">
										<?php else : ?>
											<strong><?php echo esc_html( $row['label'] ); ?></strong>
											<span class="mgoms-orders-source"><?php echo in_array( $slug, array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ), true ) ? 'WooCommerce' : esc_html__( 'other plugin', 'mg-orders' ); ?></span>
										<?php endif; ?>
									</td>
									<td>
										<select name="<?php echo esc_attr( $field . '[group]' ); ?>" aria-label="<?php esc_attr_e( 'Group', 'mg-orders' ); ?>">
											<option value=""><?php esc_html_e( 'Other', 'mg-orders' ); ?></option>
											<?php foreach ( $groups as $gid => $gname ) : ?>
												<option value="<?php echo esc_attr( $gid ); ?>" <?php selected( $row['group'], $gid ); ?>><?php echo esc_html( $gname ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
									<td><input type="checkbox" name="<?php echo esc_attr( $field . '[board]' ); ?>" value="1" <?php checked( $row['board'] ); ?> aria-label="<?php esc_attr_e( 'On the board', 'mg-orders' ); ?>"></td>
									<td>
										<?php if ( $row['custom'] ) : ?>
											<input type="checkbox" name="<?php echo esc_attr( $field . '[paid]' ); ?>" value="1" <?php checked( $row['paid'] ); ?> aria-label="<?php esc_attr_e( 'Paid', 'mg-orders' ); ?>">
										<?php else : ?>
											<span class="mgoms-orders-admin-muted">–</span>
										<?php endif; ?>
									</td>
									<td class="mgoms-orders-num"><?php echo (int) $count; ?></td>
									<td>
										<?php if ( $row['custom'] ) : ?>
											<button class="button-link mgoms-orders-delete" name="delete" value="<?php echo esc_attr( $slug ); ?>" <?php disabled( $count > 0 ); ?> title="<?php echo $count ? esc_attr__( 'Move the orders to another status first.', 'mg-orders' ) : ''; ?>" data-mgoms-orders-confirm="<?php echo esc_attr( sprintf( /* translators: %s: status name */ __( 'Delete the status “%s”?', 'mg-orders' ), $row['label'] ) ); ?>"><?php esc_html_e( 'Delete', 'mg-orders' ); ?></button>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="mgoms-orders-statuses-save"><button class="button button-primary" name="save" value="1"><?php esc_html_e( 'Save changes', 'mg-orders' ); ?></button></p>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( '“Paid” counts the order as paid in WooCommerce (reports, downloads). Your own statuses send no e-mails to customers; customers see their name on their account. WooCommerce statuses keep their names and e-mails.', 'mg-orders' ); ?></p>
			</section>

			<section class="mgoms-orders-admin-card">
				<h3><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> <?php esc_html_e( 'New status', 'mg-orders' ); ?></h3>
				<div class="mgoms-orders-statuses-new">
					<label><span><?php esc_html_e( 'Name', 'mg-orders' ); ?></span><input type="text" name="new[name]" maxlength="<?php echo (int) MGOMS_Orders_Statuses::NAME_MAX; ?>" placeholder="<?php esc_attr_e( 'e.g. Packed', 'mg-orders' ); ?>"></label>
					<label><span><?php esc_html_e( 'Colour', 'mg-orders' ); ?></span><input type="color" name="new[color]" value="#7c3aed"></label>
					<label><span><?php esc_html_e( 'Group', 'mg-orders' ); ?></span>
						<select name="new[group]">
							<?php foreach ( $groups as $gid => $gname ) : ?>
								<option value="<?php echo esc_attr( $gid ); ?>" <?php selected( 'progress', $gid ); ?>><?php echo esc_html( $gname ); ?></option>
							<?php endforeach; ?>
							<option value=""><?php esc_html_e( 'Other', 'mg-orders' ); ?></option>
						</select>
					</label>
					<label class="mgoms-orders-check"><input type="checkbox" name="new[board]" value="1" checked> <?php esc_html_e( 'On the board', 'mg-orders' ); ?></label>
					<label class="mgoms-orders-check"><input type="checkbox" name="new[paid]" value="1" checked> <?php esc_html_e( 'Paid', 'mg-orders' ); ?></label>
					<button class="button button-primary" name="add" value="1"><?php esc_html_e( 'Add status', 'mg-orders' ); ?></button>
				</div>
			</section>

			<section class="mgoms-orders-admin-card">
				<h3><span class="dashicons dashicons-category" aria-hidden="true"></span> <?php esc_html_e( 'Status groups', 'mg-orders' ); ?></h3>
				<p><?php esc_html_e( 'Groups order the side panel, like folders. A group can be deleted when it has no statuses.', 'mg-orders' ); ?></p>
				<ul class="mgoms-orders-groups">
					<?php
					foreach ( $groups as $gid => $gname ) :
						$gi = array_search( $gid, $gkeys, true );
						?>
						<li>
							<span class="mgoms-orders-arrows">
								<button class="button-link" name="move_group" value="<?php echo esc_attr( $gid . ':up' ); ?>" <?php disabled( 0, $gi ); ?> aria-label="<?php esc_attr_e( 'Move the group up', 'mg-orders' ); ?>">▲</button>
								<button class="button-link" name="move_group" value="<?php echo esc_attr( $gid . ':down' ); ?>" <?php disabled( count( $gkeys ) - 1, $gi ); ?> aria-label="<?php esc_attr_e( 'Move the group down', 'mg-orders' ); ?>">▼</button>
							</span>
							<input type="text" name="<?php echo esc_attr( 'groups[' . $gid . ']' ); ?>" value="<?php echo esc_attr( $gname ); ?>" maxlength="<?php echo (int) MGOMS_Orders_Statuses::NAME_MAX; ?>" aria-label="<?php esc_attr_e( 'Group name', 'mg-orders' ); ?>">
							<button class="button-link mgoms-orders-delete" name="delete_group" value="<?php echo esc_attr( $gid ); ?>" data-mgoms-orders-confirm="<?php echo esc_attr( sprintf( /* translators: %s: group name */ __( 'Delete the group “%s”?', 'mg-orders' ), $gname ) ); ?>"><?php esc_html_e( 'Delete', 'mg-orders' ); ?></button>
						</li>
					<?php endforeach; ?>
				</ul>
				<div class="mgoms-orders-statuses-new">
					<label><span><?php esc_html_e( 'New group', 'mg-orders' ); ?></span><input type="text" name="new_group" maxlength="<?php echo (int) MGOMS_Orders_Statuses::NAME_MAX; ?>" placeholder="<?php esc_attr_e( 'e.g. Problems', 'mg-orders' ); ?>"></label>
					<button class="button" name="add_group" value="1"><?php esc_html_e( 'Add group', 'mg-orders' ); ?></button>
					<button class="button button-primary" name="save" value="1"><?php esc_html_e( 'Save changes', 'mg-orders' ); ?></button>
				</div>
			</section>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ Rules tab */

	private static function check_key() {
		return 'mgoms_orders_rule_check_' . get_current_user_id();
	}

	/** One form handler for the Rules tab; the pressed button says what to do. */
	public static function rules_action() {
		check_admin_referer( 'mgoms_orders_rules' );
		$can = MGOMS_Orders_Rules::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
		$post   = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- every value is sanitized by MGOMS_Orders_Rules.
		$back   = self::url( 'rules' );
		$result = true;
		$text   = '';
		if ( ! empty( $post['save_rule'] ) ) {
			$result = MGOMS_Orders_Rules::save_rule( (array) ( $post['rule'] ?? array() ) );
			if ( is_wp_error( $result ) ) {
				// Keep what was typed, so the form can be fixed instead of filled in again.
				set_transient( 'mgoms_orders_rule_draft_' . get_current_user_id(), (array) ( $post['rule'] ?? array() ), 300 );
				$back = self::url( 'rules', array( 'edit' => sanitize_key( $post['rule']['id'] ?? '' ) ? sanitize_key( $post['rule']['id'] ) : 'new' ) );
			} else {
				/* translators: %s: rule name */
				$text = sprintf( __( 'Rule “%s” saved.', 'mg-orders' ), $result['after']['name'] );
			}
		} elseif ( ! empty( $post['toggle'] ) ) {
			$result = MGOMS_Orders_Rules::toggle_rule( sanitize_key( $post['toggle'] ) );
			if ( ! is_wp_error( $result ) ) {
				$text = $result['after']['active'] ? __( 'Rule turned on.', 'mg-orders' ) : __( 'Rule turned off.', 'mg-orders' );
			}
		} elseif ( ! empty( $post['delete'] ) ) {
			$result = MGOMS_Orders_Rules::delete_rule( sanitize_key( $post['delete'] ) );
			$text   = __( 'Rule deleted.', 'mg-orders' );
		} elseif ( ! empty( $post['move'] ) ) {
			list( $id, $dir ) = array_pad( explode( ':', sanitize_text_field( $post['move'] ) ), 2, '' );
			$result           = MGOMS_Orders_Rules::move_rule( $id, 'up' === $dir ? -1 : 1 );
		} elseif ( ! empty( $post['check'] ) ) {
			$result = MGOMS_Orders_Rules::check( sanitize_key( $post['check_rule'] ?? '' ), absint( preg_replace( '/\D/', '', (string) ( $post['check_order'] ?? '' ) ) ) );
			if ( ! is_wp_error( $result ) ) {
				set_transient( self::check_key(), $result, 300 );
			}
			$back .= '#mgoms-orders-rule-check';
		}
		if ( is_wp_error( $result ) ) {
			self::notice( false, $result->get_error_message() );
		} elseif ( '' !== $text ) {
			self::notice( true, $text );
		}
		wp_safe_redirect( $back );
		exit;
	}

	private static function tab_rules() {
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Automation rules', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'When something happens to an order and the conditions match, MG Orders does the actions for you.', 'mg-orders' ); ?></span>
		</div>
		<?php
		$can = MGOMS_Orders_Rules::check_cap();
		if ( is_wp_error( $can ) ) {
			echo '<p>' . esc_html( $can->get_error_message() ) . '</p>';
			return;
		}
		$edit  = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$rules = MGOMS_Orders_Rules::rules();
		if ( '' !== $edit ) {
			self::rule_form( 'new' === $edit ? null : MGOMS_Orders_Rules::get( $edit ) );
			return;
		}
		$ids = array_keys( $rules );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'mgoms_orders_rules' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_rules">
			<section class="mgoms-orders-admin-card">
				<h3><span class="dashicons dashicons-controls-repeat" aria-hidden="true"></span> <?php esc_html_e( 'Rules', 'mg-orders' ); ?></h3>
				<?php if ( ! $rules ) : ?>
					<p><?php esc_html_e( 'No rules yet. Example: when an order is paid and the shipping method is “Courier”, change the status to “Packed”.', 'mg-orders' ); ?></p>
				<?php else : ?>
					<div class="mgoms-orders-table-wrap">
						<table class="mgoms-orders-queue-table mgoms-orders-rules-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Position', 'mg-orders' ); ?></th>
									<th><?php esc_html_e( 'Name', 'mg-orders' ); ?></th>
									<th><?php esc_html_e( 'When', 'mg-orders' ); ?></th>
									<th><?php esc_html_e( 'If', 'mg-orders' ); ?></th>
									<th><?php esc_html_e( 'Then', 'mg-orders' ); ?></th>
									<th></th>
								</tr>
							</thead>
							<tbody>
								<?php
								foreach ( $rules as $id => $rule ) :
									$i = array_search( $id, $ids, true );
									?>
									<tr class="<?php echo $rule['active'] ? '' : 'is-off'; ?>">
										<td class="mgoms-orders-arrows">
											<button class="button-link" name="move" value="<?php echo esc_attr( $id . ':up' ); ?>" <?php disabled( 0, $i ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: rule name */ __( 'Move “%s” up', 'mg-orders' ), $rule['name'] ) ); ?>">▲</button>
											<button class="button-link" name="move" value="<?php echo esc_attr( $id . ':down' ); ?>" <?php disabled( count( $ids ) - 1, $i ); ?> aria-label="<?php echo esc_attr( sprintf( /* translators: %s: rule name */ __( 'Move “%s” down', 'mg-orders' ), $rule['name'] ) ); ?>">▼</button>
										</td>
										<td>
											<a href="<?php echo esc_url( self::url( 'rules', array( 'edit' => $id ) ) ); ?>"><strong><?php echo esc_html( $rule['name'] ); ?></strong></a>
											<?php if ( ! $rule['active'] ) : ?>
												<span class="mgoms-orders-tag"><?php esc_html_e( 'off', 'mg-orders' ); ?></span>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( MGOMS_Orders_Rules::describe_when( $rule ) ); ?></td>
										<td><?php echo esc_html( MGOMS_Orders_Rules::describe_if( $rule ) ); ?></td>
										<td><?php echo esc_html( MGOMS_Orders_Rules::describe_then( $rule ) ); ?></td>
										<td class="mgoms-orders-rule-buttons">
											<a class="button-link" href="<?php echo esc_url( self::url( 'rules', array( 'edit' => $id ) ) ); ?>"><?php esc_html_e( 'Edit', 'mg-orders' ); ?></a>
											<button class="button-link" name="toggle" value="<?php echo esc_attr( $id ); ?>"><?php echo $rule['active'] ? esc_html__( 'Turn off', 'mg-orders' ) : esc_html__( 'Turn on', 'mg-orders' ); ?></button>
											<button class="button-link mgoms-orders-delete" name="delete" value="<?php echo esc_attr( $id ); ?>" data-mgoms-orders-confirm="<?php echo esc_attr( sprintf( /* translators: %s: rule name */ __( 'Delete the rule “%s”?', 'mg-orders' ), $rule['name'] ) ); ?>"><?php esc_html_e( 'Delete', 'mg-orders' ); ?></button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
				<p><a class="button button-primary" href="<?php echo esc_url( self::url( 'rules', array( 'edit' => 'new' ) ) ); ?>"><?php esc_html_e( 'Add rule', 'mg-orders' ); ?></a></p>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'Rules work only for new events, never for past orders. They run in the background, usually within a minute. Rules of one event run from the top. A rule never starts itself again. Every run leaves a note in the order and an entry in the Log.', 'mg-orders' ); ?></p>
			</section>

			<?php if ( $rules ) : ?>
				<section class="mgoms-orders-admin-card" id="mgoms-orders-rule-check">
					<h3><span class="dashicons dashicons-visibility" aria-hidden="true"></span> <?php esc_html_e( 'Check a rule on an order', 'mg-orders' ); ?></h3>
					<p><?php esc_html_e( 'See whether the conditions of a rule match an existing order. Nothing is changed.', 'mg-orders' ); ?></p>
					<div class="mgoms-orders-statuses-new">
						<label><span><?php esc_html_e( 'Rule', 'mg-orders' ); ?></span>
							<select name="check_rule">
								<?php foreach ( $rules as $id => $rule ) : ?>
									<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $rule['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
						<label><span><?php esc_html_e( 'Order number', 'mg-orders' ); ?></span><input type="text" name="check_order" inputmode="numeric" size="10"></label>
						<button class="button" name="check" value="1"><?php esc_html_e( 'Check', 'mg-orders' ); ?></button>
					</div>
					<?php self::rule_check_result(); ?>
				</section>
			<?php endif; ?>
		</form>
		<?php
	}

	private static function rule_check_result() {
		$r = get_transient( self::check_key() );
		if ( ! is_array( $r ) ) {
			return;
		}
		delete_transient( self::check_key() );
		?>
		<div class="mgoms-orders-rule-check <?php echo $r['matches'] ? 'is-ok' : 'is-error'; ?>" role="status">
			<p><strong>
				<?php
				echo esc_html( $r['matches']
					/* translators: 1: rule name, 2: order number, 3: actions */
					? sprintf( __( '“%1$s” matches order #%2$s. When the event happens, it does: %3$s.', 'mg-orders' ), $r['rule']['name'], $r['number'], MGOMS_Orders_Rules::describe_then( $r['rule'] ) )
					/* translators: 1: rule name, 2: order number */
					: sprintf( __( '“%1$s” does not match order #%2$s.', 'mg-orders' ), $r['rule']['name'], $r['number'] ) );
				?>
			</strong></p>
			<?php if ( $r['conditions'] ) : ?>
				<ul>
					<?php foreach ( $r['conditions'] as $c ) : ?>
						<li><?php echo $c['ok'] ? '✔' : '✘'; ?> <?php echo esc_html( $c['label'] . ': ' . $c['have'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p><?php esc_html_e( 'The rule has no conditions: it works for every order.', 'mg-orders' ); ?></p>
			<?php endif; ?>
			<p class="mgoms-orders-admin-muted"><?php echo esc_html( sprintf( /* translators: %s: event */ __( 'Starts with: %s.', 'mg-orders' ), MGOMS_Orders_Rules::describe_when( $r['rule'] ) ) ); ?></p>
		</div>
		<?php
	}

	private static function rule_form( $rule ) {
		$draft = get_transient( 'mgoms_orders_rule_draft_' . get_current_user_id() );
		if ( is_array( $draft ) ) {
			delete_transient( 'mgoms_orders_rule_draft_' . get_current_user_id() );
		}
		$defaults = array(
			'id'            => '',
			'name'          => '',
			'active'        => 1,
			'event'         => 'paid',
			'status'        => '',
			'source'        => '',
			'shipping'      => '',
			'payment'       => '',
			'country'       => '',
			'carrier'       => '',
			'products'      => '',
			'category'      => '',
			'sku'           => '',
			'days'          => '',
			'min'           => '',
			'max'           => '',
			'set_status'    => '',
			'note'          => '',
			'customer_note' => '',
		);
		$flat     = function ( $v ) {
			return is_array( $v ) ? implode( ',', array_map( 'strval', $v ) ) : (string) $v; // Several choices of a draft.
		};
		$r        = array_merge( $defaults, $rule ? $rule : array(), is_array( $draft ) ? array_map( $flat, array_intersect_key( $draft, $defaults ) ) : array() );
		$statuses = wp_list_pluck( MGOMS_Orders_Statuses::all(), 'label' );
		$countries = array();
		foreach ( WC()->countries->get_countries() as $code => $name ) {
			$countries[ $code ] = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		}
		$select = function ( $name, $label, array $choices, $empty ) use ( $r ) {
			?>
			<label>
				<span><?php echo esc_html( $label ); ?></span>
				<select name="<?php echo esc_attr( 'rule[' . $name . ']' ); ?>">
					<option value=""><?php echo esc_html( $empty ); ?></option>
					<?php foreach ( $choices as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $r[ $name ], (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php
		};
		// Conditions with several values: any of the chosen ones matches (Ctrl / Cmd + click chooses more).
		$multi = function ( $name, $label, array $choices ) use ( $r ) {
			$chosen = MGOMS_Orders_Rules::values( $r[ $name ] );
			foreach ( $chosen as $value ) {
				if ( ! isset( $choices[ $value ] ) ) {
					$choices[ $value ] = $value; // A value that is gone (e.g. a payment plugin turned off) stays visible.
				}
			}
			?>
			<label class="mgoms-orders-multi">
				<span><?php echo esc_html( $label ); ?></span>
				<select name="<?php echo esc_attr( 'rule[' . $name . '][]' ); ?>" multiple size="<?php echo (int) min( 5, max( 2, count( $choices ) ) ); ?>">
					<?php foreach ( $choices as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( in_array( (string) $value, $chosen, true ) ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<?php
		};
		$any        = __( 'Any', 'mg-orders' );
		$categories = MGOMS_Orders_Rules::category_choices();
		if ( '' !== $r['category'] && ! isset( $categories[ $r['category'] ] ) ) {
			/* translators: %s: category slug */
			$categories[ $r['category'] ] = sprintf( __( 'Category “%s” no longer exists', 'mg-orders' ), $r['category'] );
		}
		?>
		<p><a href="<?php echo esc_url( self::url( 'rules' ) ); ?>">← <?php esc_html_e( 'All rules', 'mg-orders' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mgoms-orders-rule-form">
			<?php wp_nonce_field( 'mgoms_orders_rules' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_rules">
			<input type="hidden" name="rule[id]" value="<?php echo esc_attr( $r['id'] ); ?>">
			<section class="mgoms-orders-admin-card">
				<h3><?php echo $rule ? esc_html__( 'Edit rule', 'mg-orders' ) : esc_html__( 'New rule', 'mg-orders' ); ?></h3>
				<div class="mgoms-orders-statuses-new">
					<label class="mgoms-orders-filter-wide"><span><?php esc_html_e( 'Name', 'mg-orders' ); ?></span><input type="text" name="rule[name]" value="<?php echo esc_attr( $r['name'] ); ?>" maxlength="<?php echo (int) MGOMS_Orders_Rules::NAME_MAX; ?>" required placeholder="<?php esc_attr_e( 'e.g. Paid by courier → Packed', 'mg-orders' ); ?>"></label>
					<label class="mgoms-orders-check"><input type="checkbox" name="rule[active]" value="1" <?php checked( (int) $r['active'], 1 ); ?>> <?php esc_html_e( 'Rule turned on', 'mg-orders' ); ?></label>
				</div>
			</section>

			<section class="mgoms-orders-admin-card">
				<h3><span class="mgoms-orders-step">1</span> <?php esc_html_e( 'When', 'mg-orders' ); ?></h3>
				<div class="mgoms-orders-statuses-new">
					<label><span><?php esc_html_e( 'Event', 'mg-orders' ); ?></span>
						<select name="rule[event]" data-mgoms-orders-event>
							<?php foreach ( MGOMS_Orders_Rules::events() as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $r['event'], $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<span data-mgoms-orders-event-status <?php echo in_array( $r['event'], array( 'status', 'stale' ), true ) ? '' : 'hidden'; ?>>
						<?php $select( 'status', __( 'Status', 'mg-orders' ), $statuses, __( 'Choose…', 'mg-orders' ) ); ?>
					</span>
					<span data-mgoms-orders-event-days <?php echo 'stale' === $r['event'] ? '' : 'hidden'; ?>>
						<label><span><?php esc_html_e( 'For days', 'mg-orders' ); ?></span><input type="number" min="1" max="365" step="1" name="rule[days]" value="<?php echo esc_attr( $r['days'] ); ?>"></label>
					</span>
				</div>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( '“Waits in the status”: checked every hour; it runs once each time an order stays in the status for so many days (counted from the moment it got the status, as in the Log; only orders that got the status after the rule was turned on). “Parcel delivered”: when Furgonetka, InPost or Apaczka marks the parcel as delivered.', 'mg-orders' ); ?></p>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( '“Order paid” starts once per order: when it gets a paid status for the first time (Processing, Completed or your own status marked as paid).', 'mg-orders' ); ?></p>
			</section>

			<section class="mgoms-orders-admin-card">
				<h3><span class="mgoms-orders-step">2</span> <?php esc_html_e( 'If', 'mg-orders' ); ?></h3>
				<p><?php esc_html_e( 'All chosen conditions must match. Leave a field empty (or “Any”) where it does not matter. In lists you can choose several values with Ctrl (Cmd on a Mac) + click: any of them matches.', 'mg-orders' ); ?></p>
				<div class="mgoms-orders-statuses-new">
					<?php
					$multi( 'source', __( 'Source', 'mg-orders' ), MGOMS_Orders_Rules::source_choices() );
					$multi( 'shipping', __( 'Shipping method', 'mg-orders' ), MGOMS_Orders_Service::shipping_choices() );
					$multi( 'payment', __( 'Payment', 'mg-orders' ), MGOMS_Orders_Service::payment_choices() );
					$multi( 'country', __( 'Shipping country', 'mg-orders' ), $countries );
					$multi( 'carrier', __( 'Carrier', 'mg-orders' ), MGOMS_Orders_Rules::carrier_choices() );
					$select( 'products', __( 'Products in the order', 'mg-orders' ), MGOMS_Orders_Rules::products_choices(), $any );
					$select( 'category', __( 'Product category', 'mg-orders' ), $categories, $any );
					?>
					<label class="mgoms-orders-filter-wide"><span><?php esc_html_e( 'Product SKU or EAN', 'mg-orders' ); ?></span><input type="text" name="rule[sku]" maxlength="500" value="<?php echo esc_attr( $r['sku'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. KUB-01, 5901234123457', 'mg-orders' ); ?>"></label>
					<label><span><?php esc_html_e( 'Total from', 'mg-orders' ); ?></span><input type="text" inputmode="decimal" size="8" name="rule[min]" value="<?php echo esc_attr( $r['min'] ); ?>"></label>
					<label><span><?php esc_html_e( 'Total up to', 'mg-orders' ); ?></span><input type="text" inputmode="decimal" size="8" name="rule[max]" value="<?php echo esc_attr( $r['max'] ); ?>"></label>
				</div>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( '“Only without shipping”: every product of the order is virtual (the “Virtual” box in the WooCommerce product), e.g. files, codes or services. Use it to complete digital orders at once and send the others to packing. “Product category”: at least one product of the order is in this category or one of its subcategories.', 'mg-orders' ); ?></p>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( '“Carrier”: a shipment of the order (typed in MG Orders or from a shipping plugin) is sent with this carrier; use it with the “Tracking number added” or “Parcel delivered” event. “Product SKU or EAN”: at least one product of the order has one of these codes (separate them with commas).', 'mg-orders' ); ?></p>
			</section>

			<section class="mgoms-orders-admin-card">
				<h3><span class="mgoms-orders-step">3</span> <?php esc_html_e( 'Then', 'mg-orders' ); ?></h3>
				<p><?php esc_html_e( 'The actions run in this order. Fill in at least one.', 'mg-orders' ); ?></p>
				<div class="mgoms-orders-rule-actions">
					<?php $select( 'set_status', __( 'Change status to', 'mg-orders' ), $statuses, __( 'Do not change', 'mg-orders' ) ); ?>
					<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'A normal WooCommerce status change: WooCommerce sends its usual e-mails (e.g. “Completed order”).', 'mg-orders' ); ?></p>
					<label><span><?php esc_html_e( 'Internal note (only for the shop)', 'mg-orders' ); ?></span><textarea name="rule[note]" rows="2" maxlength="<?php echo (int) MGOMS_Orders_Rules::NOTE_MAX; ?>"><?php echo esc_textarea( $r['note'] ); ?></textarea></label>
					<label><span><?php esc_html_e( 'Note to the customer (WooCommerce e-mails it)', 'mg-orders' ); ?></span><textarea name="rule[customer_note]" rows="3" maxlength="<?php echo (int) MGOMS_Orders_Rules::NOTE_MAX; ?>"><?php echo esc_textarea( $r['customer_note'] ); ?></textarea></label>
					<p class="mgoms-orders-admin-muted">
						<?php esc_html_e( 'You can use in notes:', 'mg-orders' ); ?>
						<?php foreach ( MGOMS_Orders_Rules::placeholders() as $tag => $desc ) : ?>
							<code><?php echo esc_html( $tag ); ?></code> <?php echo esc_html( $desc ); ?>;
						<?php endforeach; ?>
					</p>
				</div>
			</section>
			<p>
				<button class="button button-primary" name="save_rule" value="1"><?php esc_html_e( 'Save rule', 'mg-orders' ); ?></button>
				<a class="button" href="<?php echo esc_url( self::url( 'rules' ) ); ?>"><?php esc_html_e( 'Cancel', 'mg-orders' ); ?></a>
			</p>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ Log tab */

	private static function tab_log() {
		$f    = MGOMS_Orders_Log::clean_filters( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification -- read-only filters.
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$res  = MGOMS_Orders_Log::query( $f, $page );
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Operations log', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted">
				<?php
				/* translators: %d: number of days */
				echo esc_html( sprintf( __( 'Every status change (also from WooCommerce, payments and rules), new and paid orders, notes, tracking numbers, rules and settings. Kept for %d days.', 'mg-orders' ), (int) apply_filters( 'mgoms_orders_log_days', MGOMS_Orders_Log::KEEP_DAYS ) ) );
				?>
			</span>
		</div>
		<?php
		if ( is_wp_error( $res ) ) {
			echo '<p>' . esc_html( $res->get_error_message() ) . '</p>';
			return;
		}
		$types = MGOMS_Orders_Log::types();
		?>
		<form class="mgoms-orders-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
			<input type="hidden" name="tab" value="log">
			<label>
				<span><?php esc_html_e( 'Operation', 'mg-orders' ); ?></span>
				<select name="type">
					<option value=""><?php esc_html_e( 'All', 'mg-orders' ); ?></option>
					<?php foreach ( $types as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $f['type'] ?? '', $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><span><?php esc_html_e( 'Order number', 'mg-orders' ); ?></span><input type="text" name="order" inputmode="numeric" size="10" value="<?php echo esc_attr( $f['order'] ?? '' ); ?>"></label>
			<label><span><?php esc_html_e( 'From', 'mg-orders' ); ?></span><input type="date" name="from" value="<?php echo esc_attr( $f['from'] ?? '' ); ?>"></label>
			<label><span><?php esc_html_e( 'To', 'mg-orders' ); ?></span><input type="date" name="to" value="<?php echo esc_attr( $f['to'] ?? '' ); ?>"></label>
			<div class="mgoms-orders-filter-buttons">
				<button class="button button-primary"><?php esc_html_e( 'Filter', 'mg-orders' ); ?></button>
				<?php if ( $f ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( 'log' ) ); ?>"><?php esc_html_e( 'Clear', 'mg-orders' ); ?></a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array_map( 'rawurlencode', $f ), admin_url( 'admin-post.php?action=mgoms_orders_log_csv' ) ), 'mgoms_orders_log_csv' ) ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download CSV', 'mg-orders' ); ?></a>
			</div>
		</form>
		<p class="mgoms-orders-admin-muted">
			<?php
			/* translators: %d: number of entries */
			echo esc_html( sprintf( _n( '%d entry', '%d entries', $res['total'], 'mg-orders' ), $res['total'] ) );
			?>
		</p>
		<div class="mgoms-orders-table-wrap">
			<table class="mgoms-orders-queue-table mgoms-orders-log">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date and time', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'Order', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'Operation', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'Details', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'Who', 'mg-orders' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $res['rows'] ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No entries yet.', 'mg-orders' ); ?></td></tr>
					<?php endif; ?>
					<?php
					foreach ( $res['rows'] as $row ) :
						$order = $row->order_id ? wc_get_order( (int) $row->order_id ) : null;
						$time  = strtotime( $row->created_gmt . ' UTC' );
						?>
						<tr class="mgoms-orders-log-<?php echo esc_attr( $row->type ); ?>">
							<td class="mgoms-orders-nowrap"><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' H:i:s', $time ) ); ?></td>
							<td>
								<?php if ( $order ) : ?>
									<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>" data-mgoms-orders-view="<?php echo (int) $order->get_id(); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a>
								<?php elseif ( $row->order_id ) : ?>
									#<?php echo (int) $row->order_id; ?>
								<?php else : ?>
									<span class="mgoms-orders-admin-muted">–</span>
								<?php endif; ?>
							</td>
							<td><span class="mgoms-orders-log-type"><?php echo esc_html( $types[ $row->type ] ?? $row->type ); ?></span></td>
							<td><?php echo esc_html( MGOMS_Orders_Log::text( $row ) ); ?></td>
							<td><?php echo esc_html( MGOMS_Orders_Log::who( $row ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		if ( $res['pages'] > 1 ) {
			echo '<nav class="mgoms-orders-pages">';
			echo wp_kses_post( paginate_links( array(
				'base'    => add_query_arg( 'paged', '%#%', self::url( 'log', $f ) ),
				'format'  => '',
				'current' => $page,
				'total'   => $res['pages'],
			) ) );
			echo '</nav>';
		}
	}

	/**
	 * The Log as a CSV file (the same filters as on the screen, up to LOG_CSV_MAX entries, newest first).
	 * Separator ";" when the shop writes decimals with a comma (spreadsheets in such languages expect it), otherwise ",".
	 */
	public static function log_csv() {
		check_admin_referer( 'mgoms_orders_log_csv' );
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
		$f     = MGOMS_Orders_Log::clean_filters( $_GET );
		$sep   = ',' === wc_get_price_decimal_separator() ? ';' : ',';
		$types = MGOMS_Orders_Log::types();
		$cell  = function ( $v ) use ( $sep ) {
			$v = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $v );
			if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t" ), true ) ) {
				$v = "'" . $v; // A spreadsheet must never run a value as a formula.
			}
			return '"' . str_replace( '"', '""', $v ) . '"';
		};
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="mg-orders-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- UTF-8 mark, so spreadsheets read Polish letters.
		$head = array( __( 'Date and time', 'mg-orders' ), __( 'Order', 'mg-orders' ), __( 'Operation', 'mg-orders' ), __( 'Details', 'mg-orders' ), __( 'Who', 'mg-orders' ) );
		echo implode( $sep, array_map( $cell, $head ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file, every cell quoted above.
		$per = 1000;
		for ( $page = 1; $page <= (int) ceil( self::LOG_CSV_MAX / $per ); $page++ ) {
			$res = MGOMS_Orders_Log::query( $f, $page, $per );
			if ( is_wp_error( $res ) || ! $res['rows'] ) {
				break;
			}
			foreach ( $res['rows'] as $row ) {
				$order = $row->order_id ? wc_get_order( (int) $row->order_id ) : null;
				$line  = array(
					wp_date( 'Y-m-d H:i:s', strtotime( $row->created_gmt . ' UTC' ) ),
					$order ? $order->get_order_number() : ( $row->order_id ? (string) (int) $row->order_id : '' ),
					$types[ $row->type ] ?? $row->type,
					MGOMS_Orders_Log::text( $row ),
					MGOMS_Orders_Log::who( $row ),
				);
				echo implode( $sep, array_map( $cell, $line ) ) . "\r\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file, every cell quoted above.
			}
			if ( $page >= $res['pages'] ) {
				break;
			}
		}
		exit;
	}

	/* ------------------------------------------------------------------ Packing tab */

	private static function tab_pack() {
		$open   = absint( $_GET['order'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- only opens an order on the screen.
		$status = MGOMS_Orders_Packing::default_status();
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Packing', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'Scan the order number, then every product. MG Orders checks that nothing is missing or extra before the parcel goes out.', 'mg-orders' ); ?></span>
		</div>
		<div class="mgoms-orders-pack" data-mgoms-orders-pack data-open="<?php echo (int) $open; ?>">
			<aside class="mgoms-orders-pack-queue">
				<p class="mgoms-orders-pack-queue-head"><strong><?php esc_html_e( 'To pack', 'mg-orders' ); ?></strong> <span class="mgoms-orders-admin-muted" data-mgoms-orders-pack-count aria-live="polite"></span></p>
				<button type="button" class="button button-primary mgoms-orders-pack-nextbtn" data-mgoms-orders-pack-nextbtn><?php esc_html_e( 'Next order', 'mg-orders' ); ?></button>
				<label class="mgoms-orders-pack-filter">
					<span><?php esc_html_e( 'Shipping method', 'mg-orders' ); ?></span>
					<select data-mgoms-orders-pack-shipping>
						<option value=""><?php esc_html_e( 'All', 'mg-orders' ); ?></option>
						<?php foreach ( MGOMS_Orders_Service::shipping_choices() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<ul class="mgoms-orders-pack-list" data-mgoms-orders-pack-list></ul>
				<p class="mgoms-orders-admin-muted"><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_pack_cards' ), 'mgoms_orders_pack_cards' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Print command cards (scanner only)', 'mg-orders' ); ?></a></p>
			</aside>
			<div class="mgoms-orders-pack-main">
				<form class="mgoms-orders-pack-find" data-mgoms-orders-pack-find>
					<label>
						<span><?php esc_html_e( 'Order or tracking number', 'mg-orders' ); ?></span>
						<input type="text" name="ref" autocomplete="off" data-mgoms-orders-pack-ref placeholder="<?php esc_attr_e( 'Scan or type the order or tracking number and press Enter', 'mg-orders' ); ?>" <?php echo $open ? '' : 'autofocus'; ?>>
					</label>
					<button class="button button-primary"><?php esc_html_e( 'Open', 'mg-orders' ); ?></button>
					<label>
						<span><?php esc_html_e( 'After packing set the status', 'mg-orders' ); ?></span>
						<select data-mgoms-orders-pack-status>
							<option value=""><?php esc_html_e( 'Keep the status', 'mg-orders' ); ?></option>
							<?php foreach ( wp_list_pluck( MGOMS_Orders_Statuses::all(), 'label' ) as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="mgoms-orders-pack-station">
						<span><?php esc_html_e( 'Station', 'mg-orders' ); ?></span>
						<input type="text" maxlength="60" data-mgoms-orders-pack-station placeholder="<?php esc_attr_e( 'e.g. Table 1', 'mg-orders' ); ?>">
					</label>
				</form>
				<p class="mgoms-orders-pack-options">
					<label><input type="checkbox" data-mgoms-orders-pack-autonext> <?php esc_html_e( 'After finishing open the next order', 'mg-orders' ); ?></label>
					<label><input type="checkbox" data-mgoms-orders-pack-bottom> <?php esc_html_e( 'Packed items to the bottom', 'mg-orders' ); ?></label>
				</p>
				<p class="mgoms-orders-admin-muted mgoms-orders-pack-hint"><?php esc_html_e( 'A USB or Bluetooth barcode scanner works like a keyboard: no app or setup is needed. Products without a code are confirmed by hand with the + button. For many pieces type the quantity, press Enter and scan the product.', 'mg-orders' ); ?></p>
				<div class="mgoms-orders-pack-order" data-mgoms-orders-pack-order hidden></div>
				<span class="mgoms-orders-admin-muted" data-mgoms-orders-toast role="status"></span>
			</div>
		</div>
		<?php
	}

	/** SVG of a barcode for printed pages (only rect, g and svg tags). */
	private static function barcode( $text ) {
		return wp_kses(
			MGOMS_Orders_Barcode::svg( $text ),
			array(
				'svg'  => array( 'class' => true, 'xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'role' => true, 'aria-label' => true ),
				'g'    => array( 'fill' => true ),
				'rect' => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'fill' => true ),
			)
		);
	}

	/** Printable command cards of the packing assistant: scanning one works like pressing the button. */
	public static function pack_cards_page() {
		check_admin_referer( 'mgoms_orders_pack_cards' );
		if ( is_wp_error( MGOMS_Orders_Service::check_cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to manage orders.', 'mg-orders' ) );
		}
		$cards = array(
			'MGOMS-NASTEPNE' => __( 'Next order', 'mg-orders' ),
			'MGOMS-ZAKONCZ'  => __( 'Finish packing', 'mg-orders' ),
			'MGOMS-PRZERWIJ' => __( 'Stop packing', 'mg-orders' ),
			'MGOMS-ETYKIETA' => __( 'Ship: open the label', 'mg-orders' ),
		);
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<title><?php esc_html_e( 'Command cards', 'mg-orders' ); ?> – <?php echo esc_html( get_bloginfo( 'name' ) ); ?></title>
<?php
	wp_register_style( 'mgoms-orders-print', MGOMS_ORDERS_URL . 'assets/print.css', array(), MGOMS_ORDERS_VERSION );
	wp_print_styles( 'mgoms-orders-print' );
	?>
</head>
<body class="mgoms-orders-print">
	<header class="mgoms-orders-print-tools">
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print', 'mg-orders' ); ?></button>
		<span><?php esc_html_e( 'Scan a card on the Packing screen: it works like the button with the same name.', 'mg-orders' ); ?></span>
	</header>
	<div class="mgoms-orders-cards">
		<?php foreach ( $cards as $code => $label ) : ?>
			<section class="mgoms-orders-card-cmd">
				<h2><?php echo esc_html( $label ); ?></h2>
				<?php echo self::barcode( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() in barcode(). ?>
				<p><?php echo esc_html( $code ); ?></p>
			</section>
		<?php endforeach; ?>
	</div>
</body>
</html>
		<?php
		exit;
	}

	/** Printable packing slips: one page per order, no prices. */
	public static function packing_slip_page() {
		check_admin_referer( 'mgoms_orders_packing_slip' );
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ) );
		}
		$ids   = array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ?? '' ) ) ) ) ) ), 0, 200 );
		$slips = array();
		foreach ( $ids as $id ) {
			$slip = MGOMS_Orders_Packing::slip( $id );
			if ( ! is_wp_error( $slip ) ) {
				$slips[] = $slip;
			}
		}
		if ( ! $slips ) {
			wp_die( esc_html__( 'Tick at least one order first.', 'mg-orders' ) );
		}
		$shop = get_bloginfo( 'name' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<title><?php esc_html_e( 'Packing slip', 'mg-orders' ); ?> – <?php echo esc_html( $shop ); ?></title>
<?php
	wp_register_style( 'mgoms-orders-print', MGOMS_ORDERS_URL . 'assets/print.css', array(), MGOMS_ORDERS_VERSION );
	wp_print_styles( 'mgoms-orders-print' );
	?>
</head>
<body class="mgoms-orders-print">
	<header class="mgoms-orders-print-tools">
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print', 'mg-orders' ); ?></button>
		<span>
			<?php
			/* translators: %d: number of packing slips */
			echo esc_html( sprintf( _n( '%d packing slip', '%d packing slips', count( $slips ), 'mg-orders' ), count( $slips ) ) );
			?>
		</span>
	</header>
	<?php foreach ( $slips as $slip ) : ?>
		<article class="mgoms-orders-slip">
			<div class="mgoms-orders-slip-head">
				<div>
					<p class="mgoms-orders-slip-shop"><?php echo esc_html( $shop ); ?></p>
					<h1><?php esc_html_e( 'Packing slip', 'mg-orders' ); ?></h1>
				</div>
				<div class="mgoms-orders-slip-number">
					<span><?php esc_html_e( 'Order', 'mg-orders' ); ?></span>
					<strong>#<?php echo esc_html( $slip['number'] ); ?></strong>
					<span><?php echo esc_html( $slip['date'] ); ?></span>
					<?php echo self::barcode( (string) $slip['number'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() in barcode(). ?>
				</div>
			</div>
			<div class="mgoms-orders-slip-cols">
				<section>
					<h2><?php esc_html_e( 'Ship to', 'mg-orders' ); ?></h2>
					<p>
						<?php echo wp_kses( implode( '<br>', array_map( 'esc_html', $slip['ship_to'] ) ), array( 'br' => array() ) ); ?>
						<?php if ( $slip['phone'] ) : ?>
							<br><?php echo esc_html( $slip['phone'] ); ?>
						<?php endif; ?>
					</p>
				</section>
				<section>
					<h2><?php esc_html_e( 'Shipping method', 'mg-orders' ); ?></h2>
					<p><?php echo esc_html( $slip['methods'] ? implode( ', ', $slip['methods'] ) : '–' ); ?></p>
					<h2><?php esc_html_e( 'Payment', 'mg-orders' ); ?></h2>
					<p><?php echo esc_html( ( $slip['payment'] ? $slip['payment'] : '–' ) . ' (' . ( $slip['paid'] ? __( 'paid', 'mg-orders' ) : __( 'not paid yet', 'mg-orders' ) ) . ')' ); ?></p>
				</section>
			</div>
			<?php if ( $slip['note'] ) : ?>
				<p class="mgoms-orders-slip-note"><strong><?php esc_html_e( 'Note from the customer', 'mg-orders' ); ?>:</strong> <?php echo esc_html( $slip['note'] ); ?></p>
			<?php endif; ?>
			<table>
				<thead>
					<tr>
						<th class="mgoms-orders-check" aria-label="<?php esc_attr_e( 'Packed', 'mg-orders' ); ?>"></th>
						<th class="mgoms-orders-num"><?php esc_html_e( 'Qty', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'Product', 'mg-orders' ); ?></th>
						<th><?php esc_html_e( 'SKU', 'mg-orders' ); ?></th>
						<?php if ( $slip['location'] ) : ?>
							<th><?php esc_html_e( 'Location', 'mg-orders' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $slip['items'] as $item ) : ?>
						<tr>
							<td class="mgoms-orders-check"><span></span></td>
							<td class="mgoms-orders-num"><strong><?php echo esc_html( wc_stock_amount( $item['qty'] ) ); ?></strong></td>
							<td><?php echo esc_html( $item['name'] ); ?></td>
							<td><?php echo esc_html( $item['sku'] ); ?></td>
							<?php if ( $slip['location'] ) : ?>
								<td><?php echo esc_html( $item['location'] ); ?></td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<td></td>
						<td class="mgoms-orders-num"><strong><?php echo esc_html( wc_stock_amount( $slip['count'] ) ); ?></strong></td>
						<td colspan="<?php echo $slip['location'] ? 3 : 2; ?>"><?php esc_html_e( 'items in the parcel', 'mg-orders' ); ?></td>
					</tr>
				</tfoot>
			</table>
			<p class="mgoms-orders-slip-thanks"><?php esc_html_e( 'Thank you for your order!', 'mg-orders' ); ?></p>
		</article>
	<?php endforeach; ?>
</body>
</html>
		<?php
		exit;
	}

	/* ------------------------------------------------------------------ List tab */

	private static function tab_list() {
		if ( 'preview' === sanitize_key( wp_unslash( $_GET['bulk'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only shows the preview saved for this user.
			self::bulk_preview();
			return;
		}
		$f    = self::filters();
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$res  = MGOMS_Orders_Service::find( $f, $page, 25 );
		if ( is_wp_error( $res ) ) {
			echo '<p>' . esc_html( $res->get_error_message() ) . '</p>';
			return;
		}
		$back = self::url( 'list', $f + ( $page > 1 ? array( 'paged' => $page ) : array() ) );
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Orders list', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted">
				<?php
				/* translators: %d: number of orders */
				echo esc_html( sprintf( _n( '%d order', '%d orders', $res['total'], 'mg-orders' ), $res['total'] ) );
				?>
			</span>
		</div>
		<div class="mgoms-orders-layout">
		<?php self::status_panel( $f['status'] ?? '' ); ?>
		<div class="mgoms-orders-layout-main">
		<?php self::filter_bar( 'list', $f, true ); ?>
		<?php self::undo_bar(); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-mgoms-orders-bulk>
			<?php wp_nonce_field( 'mgoms_orders_bulk' ); ?>
			<input type="hidden" name="action" value="mgoms_orders_bulk">
			<input type="hidden" name="back" value="<?php echo esc_url( $back ); ?>">
			<div class="mgoms-orders-bulk">
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'New status', 'mg-orders' ); ?></span>
					<select name="status">
						<option value=""><?php esc_html_e( 'Change status to…', 'mg-orders' ); ?></option>
						<?php foreach ( wp_list_pluck( MGOMS_Orders_Statuses::all(), 'label' ) as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button" name="change" value="1" data-mgoms-orders-bulk-status><?php esc_html_e( 'Preview the change', 'mg-orders' ); ?></button>
				<button class="button" name="pick" value="1"><span class="dashicons dashicons-printer" aria-hidden="true"></span> <?php esc_html_e( 'Print pick list', 'mg-orders' ); ?></button>
				<button class="button" name="slip" value="1"><span class="dashicons dashicons-media-text" aria-hidden="true"></span> <?php esc_html_e( 'Print packing slips', 'mg-orders' ); ?></button>
			</div>
			<div class="mgoms-orders-table-wrap">
				<table class="mgoms-orders-queue-table mgoms-orders-list">
					<thead>
						<tr>
							<th class="check-column"><input type="checkbox" data-mgoms-orders-check-all aria-label="<?php esc_attr_e( 'Tick all', 'mg-orders' ); ?>"></th>
							<th><?php esc_html_e( 'Order', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Date', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Status', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Source', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Items', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Shipping method', 'mg-orders' ); ?></th>
							<th><?php esc_html_e( 'Tracking number', 'mg-orders' ); ?></th>
							<th class="mgoms-orders-num"><?php esc_html_e( 'Total', 'mg-orders' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $res['orders'] ) : ?>
							<tr><td colspan="9"><?php esc_html_e( 'No orders match the filters.', 'mg-orders' ); ?></td></tr>
						<?php endif; ?>
						<?php
						foreach ( $res['orders'] as $order ) :
							$tracking = MGOMS_Orders_Shipments::first( $order );
							$created  = $order->get_date_created();
							?>
							<tr class="<?php echo MGOMS_Orders_Service::is_overdue( $order ) ? 'is-overdue' : ''; ?>">
								<td class="check-column"><input type="checkbox" name="ids[]" value="<?php echo (int) $order->get_id(); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: order number */ __( 'Tick order #%s', 'mg-orders' ), $order->get_order_number() ) ); ?>"></td>
								<td>
									<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>" data-mgoms-orders-view="<?php echo (int) $order->get_id(); ?>"><strong>#<?php echo esc_html( $order->get_order_number() ); ?></strong></a>
									<?php echo esc_html( self::customer_name( $order ) ); ?>
									<?php self::lock_tag( $order ); ?>
								</td>
								<td title="<?php echo esc_attr( $created ? wc_format_datetime( $created, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) : '' ); ?>"><?php echo esc_html( self::age( $order ) ); ?></td>
								<td><span class="mgoms-orders-status" style="--mgoms-orders-status: <?php echo esc_attr( MGOMS_Orders_Statuses::color( $order->get_status() ) ); ?>"><?php echo esc_html( MGOMS_Orders_Service::status_label( $order->get_status() ) ); ?></span></td>
								<td><?php self::source_badge( $order ); ?></td>
								<td><?php echo (int) $order->get_item_count(); ?></td>
								<td><?php echo esc_html( self::shipping_names( $order ) ); ?></td>
								<td>
									<?php if ( $tracking ) : ?>
										<?php echo esc_html( $tracking['carrier'] ); ?>
										<?php if ( $tracking['url'] ) : ?>
											<a href="<?php echo esc_url( $tracking['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $tracking['number'] ); ?></a>
										<?php else : ?>
											<?php echo esc_html( $tracking['number'] ); ?>
										<?php endif; ?>
										<?php if ( $tracking['status_label'] ) : ?>
											<br><span class="mgoms-orders-admin-muted"><?php echo esc_html( $tracking['status_label'] ); ?></span>
										<?php endif; ?>
									<?php else : ?>
										<?php self::send_buttons( $order ); ?>
									<?php endif; ?>
								</td>
								<td class="mgoms-orders-num"><?php echo esc_html( MGOMS_Orders_Service::money( $order->get_total(), $order ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</form>
		<?php
		if ( $res['pages'] > 1 ) {
			echo '<nav class="mgoms-orders-pages">';
			echo wp_kses_post( paginate_links( array(
				'base'    => add_query_arg( 'paged', '%#%', self::url( 'list', $f ) ),
				'format'  => '',
				'current' => $page,
				'total'   => $res['pages'],
			) ) );
			echo '</nav>';
		}
		echo '</div></div>';
	}
}

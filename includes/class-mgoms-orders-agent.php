<?php
/**
 * Tasks of MG Orders for MG Agent (MG OMS Center task contract, version 1).
 *
 * Thin wrappers around the functions the screens use (MGOMS_Orders_Service, MGOMS_Orders_Log): the logic stays there.
 * Every function gets one array: the checked parameters plus "operacja" (the Agent operation ID);
 * on save also "wiersze" (the customer's decisions from the preview), on undo "cofnij" and "na_probe".
 * Errors are WP_Error with the shared codes of the contract. Without the MG OMS Center connector nothing here is used.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Agent {

	const CAP = 'manage_woocommerce';

	/** Background status changes are reported for this long (stan step). */
	const JOB_TTL = 2 * DAY_IN_SECONDS;

	/** Task descriptions for the "tasks" key of the module entry in "mgoms_center_modules". */
	public static function tasks() {
		$statuses = array_keys( MGOMS_Orders_Service::statuses() );
		$carriers = array_keys( MGOMS_Orders_Tracking::carriers() );
		$log      = array_keys( MGOMS_Orders_Log::types() );
		$common   = array( 'rodzaj' => 'odczyt', 'poziom' => 1, 'uprawnienie' => self::CAP );
		$page     = array(
			array( 'nazwa' => 'strona', 'typ' => 'liczba', 'min' => 1, 'domyslna' => 1, 'opis' => __( 'Page of the results.', 'mg-orders' ) ),
			array( 'nazwa' => 'na_stronie', 'typ' => 'liczba', 'min' => 1, 'max' => 100, 'domyslna' => 25, 'opis' => __( 'Results per page (up to 100).', 'mg-orders' ) ),
		);
		return array(
			$common + array(
				'id'        => 'mg-orders.znajdz',
				'dane_osobowe' => true, // Customer names, addresses, e-mails or notes: MG Agent hides them from the AI company (GDPR).
				'nazwa'     => __( 'Find orders', 'mg-orders' ),
				'przyklady' => array( // What a shop owner says to MG Agent.
					__( 'Show the orders from Allegro placed this week', 'mg-orders' ),
					__( 'Find the orders of Jan Kowalski', 'mg-orders' ),
					__( 'Which orders still have no tracking number?', 'mg-orders' ),
				),
				'opis'      => __( 'Orders by number, customer, e-mail, status, product (name, SKU, EAN), shipping and payment method, country, source, tracking number and dates.', 'mg-orders' ),
				'parametry' => array_merge(
					array(
						array( 'nazwa' => 'szukaj', 'typ' => 'tekst', 'max_dlugosc' => 200, 'opis' => __( 'Order number, customer name, e-mail or phone.', 'mg-orders' ) ),
						array( 'nazwa' => 'status', 'typ' => 'wybor', 'dozwolone' => $statuses, 'opis' => __( 'Order status (without "wc-").', 'mg-orders' ) ),
						array( 'nazwa' => 'produkt', 'typ' => 'tekst', 'max_dlugosc' => 200, 'opis' => __( 'Product name, SKU, EAN or ID.', 'mg-orders' ) ),
						array( 'nazwa' => 'wysylka', 'typ' => 'tekst', 'max_dlugosc' => 100, 'opis' => __( 'Shipping method ID, e.g. flat_rate.', 'mg-orders' ) ),
						array( 'nazwa' => 'platnosc', 'typ' => 'tekst', 'max_dlugosc' => 100, 'opis' => __( 'Payment method ID, e.g. bacs.', 'mg-orders' ) ),
						array( 'nazwa' => 'kraj', 'typ' => 'tekst', 'max_dlugosc' => 2, 'opis' => __( 'Shipping country code, e.g. PL.', 'mg-orders' ) ),
						array( 'nazwa' => 'zrodlo', 'typ' => 'tekst', 'max_dlugosc' => 100, 'opis' => __( 'Order source (created_via), e.g. checkout or admin.', 'mg-orders' ) ),
						array( 'nazwa' => 'przesylka', 'typ' => 'tak_nie', 'opis' => __( 'Yes: only orders with a tracking number; no: only orders without one.', 'mg-orders' ) ),
						array( 'nazwa' => 'od', 'typ' => 'data', 'opis' => __( 'Placed on or after this day.', 'mg-orders' ) ),
						array( 'nazwa' => 'do', 'typ' => 'data', 'opis' => __( 'Placed on or before this day.', 'mg-orders' ) ),
					),
					$page
				),
				'odczyt'    => array( __CLASS__, 'find' ),
			),
			$common + array(
				'id'        => 'mg-orders.szczegoly',
				'dane_osobowe' => true, // Customer names, addresses, e-mails or notes: MG Agent hides them from the AI company (GDPR).
				'nazwa'     => __( 'Order details', 'mg-orders' ),
				'przyklady' => array( // What a shop owner says to MG Agent.
					__( 'What is in order 1024?', 'mg-orders' ),
					__( 'Where does order 1024 go and how was it paid?', 'mg-orders' ),
				),
				'opis'      => __( 'Everything the quick view shows: customer, addresses, products with location, payment, shipping, tracking numbers and the last notes.', 'mg-orders' ),
				'parametry' => array(
					array( 'nazwa' => 'zamowienie', 'typ' => 'tekst', 'wymagane' => true, 'max_dlugosc' => 40, 'opis' => __( 'Order number or ID.', 'mg-orders' ) ),
				),
				'odczyt'    => array( __CLASS__, 'details' ),
			),
			$common + array(
				'id'     => 'mg-orders.liczby',
				'nazwa'  => __( 'Order numbers', 'mg-orders' ),
				'przyklady' => array( // What a shop owner says to MG Agent.
					__( 'How many orders are waiting to be packed?', 'mg-orders' ),
					__( 'How many orders did we ship today?', 'mg-orders' ),
				),
				'opis'   => __( 'New orders (24 h), to pack, overdue, shipped today and the number of orders in each status.', 'mg-orders' ),
				'odczyt' => array( __CLASS__, 'counts' ),
			),
			$common + array(
				'id'        => 'mg-orders.lista_kompletacji',
				'nazwa'     => __( 'Pick list', 'mg-orders' ),
				'przyklady' => array( // What a shop owner says to MG Agent.
					__( 'Make a pick list of the orders to pack', 'mg-orders' ),
					__( 'What do I need from the warehouse for today\'s orders?', 'mg-orders' ),
				),
				'opis'      => __( 'Products of the chosen orders summed up, with warehouse location when a warehouse plugin gives it. Without orders: all orders in the chosen status.', 'mg-orders' ),
				'parametry' => array(
					array( 'nazwa' => 'zamowienia', 'typ' => 'lista_id', 'max' => 200, 'opis' => __( 'Order IDs.', 'mg-orders' ) ),
					array( 'nazwa' => 'status', 'typ' => 'wybor', 'dozwolone' => $statuses, 'domyslna' => 'processing', 'opis' => __( 'Status of the orders when no IDs are given (default: processing).', 'mg-orders' ) ),
				),
				'odczyt'    => array( __CLASS__, 'pick_list' ),
			),
			$common + array(
				'id'        => 'mg-orders.logi',
				'dane_osobowe' => true, // Customer names, addresses, e-mails or notes: MG Agent hides them from the AI company (GDPR).
				'nazwa'     => __( 'Operations log', 'mg-orders' ),
				'przyklady' => array( // What a shop owner says to MG Agent.
					__( 'Who changed the status of order 1024?', 'mg-orders' ),
					__( 'What happened with the orders yesterday?', 'mg-orders' ),
				),
				'opis'      => __( 'Who did what and when: status changes, new and paid orders, notes, tracking numbers, rules and settings. Kept for 90 days.', 'mg-orders' ),
				'parametry' => array_merge(
					array(
						array( 'nazwa' => 'rodzaj', 'typ' => 'wybor', 'dozwolone' => $log, 'opis' => __( 'Type of operation.', 'mg-orders' ) ),
						array( 'nazwa' => 'zamowienie', 'typ' => 'liczba', 'min' => 1, 'opis' => __( 'Order ID.', 'mg-orders' ) ),
						array( 'nazwa' => 'od', 'typ' => 'data', 'opis' => __( 'From this day.', 'mg-orders' ) ),
						array( 'nazwa' => 'do', 'typ' => 'data', 'opis' => __( 'To this day.', 'mg-orders' ) ),
					),
					$page
				),
				'odczyt'    => array( __CLASS__, 'log' ),
			),
			array(
				'id'            => 'mg-orders.zmien_status',
				'dane_osobowe'  => true, // Customer names, addresses, e-mails or notes: MG Agent hides them from the AI company (GDPR).
				'nazwa'         => __( 'Change order status', 'mg-orders' ),
				'przyklady'     => array( // What a shop owner says to MG Agent.
					__( 'Mark yesterday\'s paid orders as completed', 'mg-orders' ),
					__( 'Put order 1024 on hold', 'mg-orders' ),
				),
				'opis'          => __( 'Changes the status of the chosen orders with the normal WooCommerce function. The preview shows the e-mails to customers and the rules that will start. More than 20 orders are changed in the background.', 'mg-orders' ),
				'rodzaj'        => 'zapis',
				'poziom'        => 1,
				'uprawnienie'   => self::CAP,
				'parametry'     => array(
					array( 'nazwa' => 'zamowienia', 'typ' => 'lista_id', 'wymagane' => true, 'max' => 500, 'opis' => __( 'Order IDs.', 'mg-orders' ) ),
					array( 'nazwa' => 'status', 'typ' => 'wybor', 'wymagane' => true, 'dozwolone' => $statuses, 'opis' => __( 'New status (without "wc-").', 'mg-orders' ) ),
				),
				'podglad_przez' => 'dry_run',
				'zapisz'        => array( __CLASS__, 'change_status' ),
				'cofnij'        => array( __CLASS__, 'undo_status' ),
				'stan'          => array( __CLASS__, 'job_status' ),
			),
			array(
				'id'            => 'mg-orders.numer_przesylki',
				'dane_osobowe'  => true, // Customer names, addresses, e-mails or notes: MG Agent hides them from the AI company (GDPR).
				'nazwa'         => __( 'Save tracking number', 'mg-orders' ),
				'przyklady'     => array( // What a shop owner says to MG Agent.
					__( 'Add InPost tracking number 620012345678 to order 1024', 'mg-orders' ),
					__( 'Remove the tracking number from order 1024', 'mg-orders' ),
				),
				'opis'          => __( 'Saves, changes or removes the tracking number typed by hand (numbers from shipping plugins are not changed). The customer sees it in the "Completed order" e-mail and in the account.', 'mg-orders' ),
				'rodzaj'        => 'zapis',
				'poziom'        => 1,
				'uprawnienie'   => self::CAP,
				'parametry'     => array(
					array( 'nazwa' => 'zamowienie', 'typ' => 'tekst', 'wymagane' => true, 'max_dlugosc' => 40, 'opis' => __( 'Order number or ID.', 'mg-orders' ) ),
					array( 'nazwa' => 'przewoznik', 'typ' => 'wybor', 'dozwolone' => $carriers, 'opis' => __( 'Carrier; "other" needs the tracking link.', 'mg-orders' ) ),
					array( 'nazwa' => 'numer', 'typ' => 'tekst', 'max_dlugosc' => 64, 'opis' => __( 'Tracking number.', 'mg-orders' ) ),
					array( 'nazwa' => 'link', 'typ' => 'tekst', 'max_dlugosc' => 500, 'opis' => __( 'Tracking link, only for "other".', 'mg-orders' ) ),
					array( 'nazwa' => 'usun', 'typ' => 'tak_nie', 'domyslna' => false, 'opis' => __( 'Yes: remove the tracking number.', 'mg-orders' ) ),
				),
				'podglad_przez' => 'dry_run',
				'zapisz'        => array( __CLASS__, 'save_tracking' ),
				'cofnij'        => array( __CLASS__, 'undo_tracking' ),
			),
		);
	}

	/* ------------------------------------------------------------------ helpers */

	/** @return true|WP_Error */
	private static function can() {
		return current_user_can( self::CAP ) ? true : self::error( 'brak_uprawnien', __( 'You do not have permission to manage orders.', 'mg-orders' ) );
	}

	private static function error( $code, $message, $data = null ) {
		return new WP_Error( $code, $message, $data );
	}

	/** Module errors (mgoms_orders_*) as shared contract codes. */
	private static function shared( WP_Error $e ) {
		$map = array(
			'mgoms_orders_forbidden'   => 'brak_uprawnien',
			'mgoms_orders_no_order'    => 'nie_znaleziono',
			'mgoms_orders_bad_status'  => 'zle_parametry',
			'mgoms_orders_no_orders'   => 'zle_parametry',
			'mgoms_orders_bad_tracking' => 'zle_parametry',
			'mgoms_orders_bad_carrier' => 'zle_parametry',
			'mgoms_orders_bad_url'     => 'zle_parametry',
		);
		$code = (string) $e->get_error_code();
		return self::error( $map[ $code ] ?? 'blad', $e->get_error_message() );
	}

	/** Order by its shown number or ID (MGOMS_Orders_Service::order_by_ref), with the shared error codes. */
	private static function order( $ref ) {
		$order = MGOMS_Orders_Service::order_by_ref( $ref );
		if ( is_wp_error( $order ) ) {
			return self::error( 'mgoms_orders_no_ref' === $order->get_error_code() ? 'zle_parametry' : 'nie_znaleziono', $order->get_error_message() );
		}
		return $order;
	}

	/** "#1024 – Jan Kowalski" */
	private static function name( WC_Order $order ) {
		$who = trim( $order->get_formatted_billing_full_name() );
		return '#' . $order->get_order_number() . ( '' !== $who ? ' – ' . $who : '' );
	}

	private static function date( $date ) {
		return $date ? wc_format_datetime( $date, 'Y-m-d H:i' ) : '';
	}

	/** "InPost 6200…": a number typed in MG Orders has "label", a shipment of a shipping plugin has "carrier". */
	private static function tracking_text( $t ) {
		return $t ? trim( ( $t['label'] ?? ( $t['carrier'] ?? '' ) ) . ' ' . ( $t['number'] ?? '' ) ) : '';
	}

	/** Operation ID of MG Agent for the log entries of this request. */
	private static function with_operation( $operation, callable $fn ) {
		$before             = MGOMS_Orders_Log::$operation;
		MGOMS_Orders_Log::$operation = sanitize_key( (string) $operation );
		try {
			return $fn();
		} finally {
			MGOMS_Orders_Log::$operation = $before;
		}
	}

	/* ------------------------------------------------------------------ reading */

	public static function find( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$filters = array();
		foreach ( array( 'szukaj' => 's', 'status' => 'status', 'produkt' => 'product', 'wysylka' => 'shipping', 'platnosc' => 'payment', 'kraj' => 'country', 'zrodlo' => 'source', 'od' => 'from', 'do' => 'to' ) as $from => $to ) {
			if ( isset( $a[ $from ] ) && '' !== (string) $a[ $from ] ) {
				$filters[ $to ] = (string) $a[ $from ];
			}
		}
		if ( isset( $a['przesylka'] ) && is_bool( $a['przesylka'] ) ) {
			$filters['shipment'] = $a['przesylka'] ? 'yes' : 'no';
		}
		$res = MGOMS_Orders_Service::find( $filters, max( 1, (int) ( $a['strona'] ?? 1 ) ), max( 1, min( 100, (int) ( $a['na_stronie'] ?? 25 ) ) ) );
		if ( is_wp_error( $res ) ) {
			return self::shared( $res );
		}
		$rows = array();
		foreach ( $res['orders'] as $order ) {
			$rows[] = array(
				'id'           => $order->get_id(),
				'numer'        => (string) $order->get_order_number(),
				'status'       => $order->get_status(),
				'status_nazwa' => MGOMS_Orders_Service::status_label( $order->get_status() ),
				'data'         => self::date( $order->get_date_created() ),
				'klient'       => trim( $order->get_formatted_billing_full_name() ),
				'suma'         => MGOMS_Orders_Service::money( $order->get_total(), $order ),
				'wysylka'      => $order->get_shipping_method(),
				'przesylka'    => self::tracking_text( MGOMS_Orders_Shipments::first( $order ) ),
				'zalegle'      => MGOMS_Orders_Service::is_overdue( $order ),
			);
		}
		return array( 'zamowienia' => $rows, 'razem' => $res['total'], 'stron' => $res['pages'] );
	}

	public static function details( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = self::order( $a['zamowienie'] ?? '' );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$d = MGOMS_Orders_Service::details( $order->get_id() );
		return is_wp_error( $d ) ? self::shared( $d ) : $d;
	}

	public static function counts( array $a = array() ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$c        = MGOMS_Orders_Service::counts();
		$statusy  = array();
		foreach ( MGOMS_Orders_Service::statuses() as $slug => $label ) {
			$statusy[ $slug ] = array( 'nazwa' => $label, 'ile' => MGOMS_Orders_Statuses::count( $slug ) );
		}
		return array(
			'nowe_24h'      => (int) ( $c['new'] ?? 0 ),
			'do_spakowania' => (int) ( $c['to_pack'] ?? 0 ),
			'zalegle'       => (int) ( $c['overdue'] ?? 0 ),
			'zalegle_dni'   => MGOMS_Orders_Service::overdue_days(),
			'wyslane_dzis'  => (int) ( $c['shipped_today'] ?? 0 ),
			'statusy'       => $statusy,
		);
	}

	public static function pick_list( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$ids = array_map( 'absint', (array) ( $a['zamowienia'] ?? array() ) );
		if ( ! $ids ) {
			$status = (string) ( $a['status'] ?? 'processing' );
			if ( ! isset( MGOMS_Orders_Service::statuses()[ $status ] ) ) {
				return self::error( 'zle_parametry', __( 'Unknown order status.', 'mg-orders' ) );
			}
			$ids = wc_get_orders( array( 'type' => 'shop_order', 'status' => array( $status ), 'limit' => 200, 'return' => 'ids', 'orderby' => 'date', 'order' => 'ASC' ) );
		}
		if ( ! $ids ) {
			return array( 'rows' => array(), 'orders' => array(), 'has_location' => false );
		}
		$res = MGOMS_Orders_Service::pick_list( $ids );
		return is_wp_error( $res ) ? self::shared( $res ) : $res;
	}

	public static function log( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$res = MGOMS_Orders_Log::query(
			array(
				'type'  => (string) ( $a['rodzaj'] ?? '' ),
				'order' => (string) ( $a['zamowienie'] ?? '' ),
				'from'  => (string) ( $a['od'] ?? '' ),
				'to'    => (string) ( $a['do'] ?? '' ),
			),
			max( 1, (int) ( $a['strona'] ?? 1 ) ),
			max( 1, min( 100, (int) ( $a['na_stronie'] ?? 25 ) ) )
		);
		if ( is_wp_error( $res ) ) {
			return self::shared( $res );
		}
		$types = MGOMS_Orders_Log::types();
		$rows  = array();
		foreach ( $res['rows'] as $row ) {
			$data   = json_decode( (string) $row->data, true );
			$rows[] = array(
				'id'         => (int) $row->id,
				'czas'       => get_date_from_gmt( $row->created_gmt, 'Y-m-d H:i:s' ),
				'zamowienie' => (int) $row->order_id,
				'rodzaj'     => $types[ $row->type ] ?? $row->type,
				'kto'        => MGOMS_Orders_Log::who( $row ),
				'opis'       => MGOMS_Orders_Log::text( $row ),
				'operacja'   => is_array( $data ) ? (string) ( $data['op'] ?? '' ) : '',
			);
		}
		return array( 'wpisy' => $rows, 'razem' => $res['total'], 'stron' => $res['pages'] );
	}

	/* ------------------------------------------------------------------ status change */

	/** Things that happen at once with a status change: e-mails to customers and rules. */
	private static function status_effects( array $changes, $to ) {
		$out    = array();
		$emails = array();
		foreach ( $changes as $c ) {
			foreach ( (array) $c['emails'] as $title ) {
				$emails[ $title ] = ( $emails[ $title ] ?? 0 ) + 1;
			}
		}
		foreach ( $emails as $title => $n ) {
			/* translators: 1: e-mail title, 2: number of orders */
			$out[] = sprintf( __( 'Customers get the e-mail "%1$s" (%2$d orders). An e-mail cannot be taken back.', 'mg-orders' ), $title, $n );
		}
		if ( $changes && MGOMS_Orders_Rules::has_rules_for( 'status', $to ) ) {
			/* translators: %s: status name */
			$out[] = sprintf( __( 'Automation rules for the status "%s" start as well.', 'mg-orders' ), MGOMS_Orders_Service::status_label( $to ) );
		}
		return $out;
	}

	/**
	 * Preview (dry_run) or save of a status change. On save only the rows from the preview are used,
	 * and an order whose status changed since the preview is skipped with the code "konflikt".
	 */
	public static function change_status( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$to  = (string) ( $a['status'] ?? '' );
		$ids = array_map( 'absint', (array) ( $a['zamowienia'] ?? array() ) );
		if ( ! empty( $a['dry_run'] ) ) {
			$res = MGOMS_Orders_Service::change_status( $ids, $to, true );
			if ( is_wp_error( $res ) ) {
				return self::shared( $res );
			}
			$rows  = array();
			$state = array();
			foreach ( $res['changes'] as $c ) {
				$order          = wc_get_order( $c['id'] );
				$state[ $c['id'] ] = $c['from'];
				$rows[]         = array(
					'id'          => $c['id'],
					'nazwa'       => $order ? self::name( $order ) : '#' . $c['number'],
					'bylo'        => MGOMS_Orders_Service::status_label( $c['from'] ),
					'bedzie'      => MGOMS_Orders_Service::status_label( $c['to'] ),
					'bylo_status' => $c['from'],
					'pewnosc'     => 'pewna',
					'zaznaczony'  => true,
					'uwagi'       => array_merge( $c['emails'] ? array( sprintf( /* translators: %s: e-mail titles */ __( 'E-mail to the customer: %s', 'mg-orders' ), implode( ', ', $c['emails'] ) ) ) : array(), (array) ( $c['warnings'] ?? array() ) ),
				);
			}
			$skipped = array();
			foreach ( $res['skipped'] as $id => $why ) {
				$skipped[] = array( 'id' => (int) $id, 'powod' => $why );
			}
			$effects = self::status_effects( $res['changes'], $to );
			if ( count( $rows ) > MGOMS_Orders_Service::BATCH ) {
				/* translators: %d: orders in one part */
				$effects[] = sprintf( __( 'The change runs in the background in parts of %d orders; the progress is in the "stan" step.', 'mg-orders' ), MGOMS_Orders_Service::BATCH );
			}
			return array(
				'wiersze'      => $rows,
				'podsumowanie' => array( 'zmiany' => count( $rows ), 'pominiete' => count( $skipped ), 'pominiete_dlaczego' => $skipped ),
				'skutki'       => $effects,
				'stan_odczytu' => $state,
			);
		}

		// Save: only the chosen rows of the preview, and only orders the task was asked about.
		$asked   = array_flip( $ids );
		$chosen  = array();
		$skipped = array();
		foreach ( (array) ( $a['wiersze'] ?? array() ) as $row ) {
			$row = (array) $row;
			$id  = absint( $row['id'] ?? 0 );
			if ( ! $id || ! isset( $asked[ $id ] ) ) {
				continue;
			}
			if ( isset( $row['zaznaczony'] ) && ! $row['zaznaczony'] ) {
				$skipped[] = array( 'id' => $id, 'powod' => __( 'Not chosen in the preview.', 'mg-orders' ), 'kod' => 'odznaczony' );
				continue;
			}
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order ) {
				$skipped[] = array( 'id' => $id, 'powod' => __( 'The order does not exist any more.', 'mg-orders' ), 'kod' => 'nie_znaleziono' );
				continue;
			}
			if ( ! isset( $row['bylo_status'] ) || (string) $row['bylo_status'] !== $order->get_status() ) {
				$skipped[] = array( 'id' => $id, 'powod' => __( 'The order status changed after the preview. Make a new preview.', 'mg-orders' ), 'kod' => 'konflikt' );
				continue;
			}
			$chosen[ $id ] = $order->get_status();
		}
		if ( ! $chosen ) {
			$conflicts = array_filter( $skipped, function ( $s ) {
				return 'konflikt' === $s['kod'];
			} );
			if ( $conflicts ) {
				return self::error( 'konflikt', __( 'The orders changed after the preview. Make a new preview.', 'mg-orders' ), array( 'pominieto' => $skipped ) );
			}
			return array( 'zmieniono' => 0, 'pominieto' => $skipped, 'bledy' => array(), 'cofnij' => null );
		}

		// A large change goes to the background: its parts carry the job ID, so "stan" and undo see only this change.
		$job = count( $chosen ) > MGOMS_Orders_Service::BATCH ? 'mgoms-orders-' . strtolower( wp_generate_password( 10, false ) ) : '';
		$res = self::with_operation( $a['operacja'] ?? '', function () use ( $chosen, $to, $job ) {
			MGOMS_Orders_Service::$job = $job;
			try {
				return MGOMS_Orders_Service::change_status( array_keys( $chosen ), $to );
			} finally {
				MGOMS_Orders_Service::$job = '';
			}
		} );
		if ( is_wp_error( $res ) ) {
			return self::shared( $res );
		}
		$undo = array( 'status' => $to, 'zmiany' => array() );
		foreach ( $chosen as $id => $from ) {
			$undo['zmiany'][] = array( 'id' => $id, 'bylo' => $from );
		}
		$out = array( 'zmieniono' => 0, 'pominieto' => $skipped, 'bledy' => array(), 'cofnij' => $undo );
		if ( ! empty( $res['queued'] ) ) {
			$undo['zadanie'] = $job;
			$out['cofnij']   = $undo;
			set_transient( 'mgoms_orders_job_' . $job, array( 'ids' => array_keys( $chosen ), 'status' => $to, 'start' => time() ), self::JOB_TTL );
			$out['zadanie']    = $job;
			$out['w_kolejce']  = (int) $res['queued'];
			return $out;
		}
		$out['zmieniono'] = count( $res['changes'] );
		foreach ( $res['skipped'] as $id => $why ) {
			$out['pominieto'][] = array( 'id' => (int) $id, 'powod' => $why, 'kod' => 'pominiety' );
		}
		return $out;
	}

	/** Progress of a background status change: how many orders already have the new status. */
	public static function job_status( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$job  = sanitize_key( (string) ( $a['zadanie'] ?? '' ) );
		$data = '' !== $job ? get_transient( 'mgoms_orders_job_' . $job ) : false;
		if ( ! is_array( $data ) ) {
			return self::error( 'nie_znaleziono', __( 'There is no such background change (it is kept for 2 days).', 'mg-orders' ) );
		}
		$done = 0;
		foreach ( $data['ids'] as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && $order->get_status() === $data['status'] ) {
				++$done;
			}
		}
		$left = self::job_parts_left( $job );
		return array(
			'zadanie'        => $job,
			'gotowe'         => $done,
			'wszystkie'      => count( $data['ids'] ),
			'czesci_zostalo' => $left,
			'skonczone'      => 0 === $left,
		);
	}

	/** Background parts of this job that are still waiting or running (other background work of the shop is not counted). */
	public static function job_parts_left( $job ) {
		$job = sanitize_key( (string) $job );
		if ( '' === $job || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$left = 0;
		foreach ( array( 'pending', 'in-progress' ) as $status ) {
			$actions = as_get_scheduled_actions( array( 'hook' => 'mgoms_orders_bulk_status', 'group' => MGOMS_Orders_Service::AS_GROUP, 'status' => $status, 'per_page' => -1 ) );
			foreach ( (array) $actions as $action ) {
				$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
				if ( isset( $args[4] ) && $job === (string) $args[4] ) {
					++$left;
				}
			}
		}
		return $left;
	}

	/**
	 * Undo of a status change: every order goes back to its old status, unless someone changed it since
	 * ("pominieto_bo_zmienione"). With "na_probe" only says what would happen.
	 */
	public static function undo_status( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$data = is_array( $a['cofnij'] ?? null ) ? $a['cofnij'] : array();
		$to   = sanitize_key( (string) ( $data['status'] ?? '' ) );
		if ( '' === $to || empty( $data['zmiany'] ) || ! is_array( $data['zmiany'] ) ) {
			return self::error( 'zle_parametry', __( 'There is nothing to undo.', 'mg-orders' ) );
		}
		// While the change still runs in the background, the orders not done yet would look "changed later": wait for the end.
		if ( ! empty( $data['zadanie'] ) && self::job_parts_left( (string) $data['zadanie'] ) > 0 ) {
			return self::error( 'konflikt', __( 'The change is still running in the background. Undo it when the "stan" step shows the end.', 'mg-orders' ) );
		}
		$back    = array(); // old status => order IDs
		$rows    = array();
		$skipped = array();
		$changes = array();
		foreach ( $data['zmiany'] as $c ) {
			$id   = absint( $c['id'] ?? 0 );
			$from = sanitize_key( (string) ( $c['bylo'] ?? '' ) );
			$order = $id ? wc_get_order( $id ) : null;
			if ( ! $order instanceof WC_Order || '' === $from ) {
				$skipped[] = array( 'id' => $id, 'powod' => __( 'The order does not exist any more.', 'mg-orders' ), 'kod' => 'nie_znaleziono' );
				continue;
			}
			if ( $order->get_status() !== $to ) {
				$skipped[] = array( 'id' => $id, 'powod' => __( 'The status was changed again later, so it is left as it is.', 'mg-orders' ), 'kod' => 'pominieto_bo_zmienione' );
				continue;
			}
			$back[ $from ][] = $id;
			$emails          = MGOMS_Orders_Service::emails_for( $to, $from );
			$changes[]       = array( 'emails' => $emails );
			$rows[]          = array(
				'id'         => $id,
				'nazwa'      => self::name( $order ),
				'bylo'       => MGOMS_Orders_Service::status_label( $to ),
				'bedzie'     => MGOMS_Orders_Service::status_label( $from ),
				'pewnosc'    => 'pewna',
				'zaznaczony' => true,
				'uwagi'      => $emails ? array( sprintf( /* translators: %s: e-mail titles */ __( 'E-mail to the customer: %s', 'mg-orders' ), implode( ', ', $emails ) ) ) : array(),
			);
		}
		if ( ! empty( $a['na_probe'] ) ) {
			$effects = self::status_effects( $changes, '' );
			foreach ( array_keys( $back ) as $from ) {
				if ( MGOMS_Orders_Rules::has_rules_for( 'status', $from ) ) {
					/* translators: %s: status name */
					$effects[] = sprintf( __( 'Automation rules for the status "%s" start as well.', 'mg-orders' ), MGOMS_Orders_Service::status_label( $from ) );
				}
			}
			return array( 'wiersze' => $rows, 'podsumowanie' => array( 'zmiany' => count( $rows ), 'pominiete' => count( $skipped ) ), 'pominieto' => $skipped, 'skutki' => $effects );
		}
		$done   = 0;
		$errors = array();
		self::with_operation( $a['operacja'] ?? '', function () use ( $back, &$done, &$errors ) {
			foreach ( $back as $from => $ids ) {
				$res = MGOMS_Orders_Service::change_status( $ids, $from );
				if ( is_wp_error( $res ) ) {
					$errors[] = $res->get_error_message();
					continue;
				}
				$done += count( $res['changes'] ) + (int) $res['queued'];
			}
		} );
		return array( 'przywrocono' => $done, 'pominieto' => $skipped, 'bledy' => $errors );
	}

	/* ------------------------------------------------------------------ tracking number */

	/** Preview (dry_run) or save of the tracking number typed by hand. */
	public static function save_tracking( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$order = self::order( $a['zamowienie'] ?? '' );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$remove = ! empty( $a['usun'] );
		$number = $remove ? '' : (string) ( $a['numer'] ?? '' );
		if ( ! $remove && '' === trim( $number ) ) {
			return self::error( 'zle_parametry', __( 'Give the tracking number, or choose to remove it.', 'mg-orders' ) );
		}
		$carrier = (string) ( $a['przewoznik'] ?? '' );
		$url     = (string) ( $a['link'] ?? '' );

		if ( ! empty( $a['dry_run'] ) ) {
			$res = MGOMS_Orders_Service::save_tracking( $order->get_id(), $carrier, $number, $url, true );
			if ( is_wp_error( $res ) ) {
				return self::shared( $res );
			}
			$same    = $res['from'] === $res['to'];
			$effects = array();
			if ( ! $same && $res['to'] ) {
				$effects[] = __( 'The customer sees the number in the account and in the "Completed order" e-mail (when it is sent).', 'mg-orders' );
				if ( MGOMS_Orders_Rules::has_rules_for( 'tracking' ) ) {
					$effects[] = __( 'Automation rules for "Tracking number added" start as well (e.g. a note to the customer).', 'mg-orders' );
				}
			}
			return array(
				'wiersze'      => array(
					array(
						'id'         => $order->get_id(),
						'nazwa'      => self::name( $order ),
						'bylo'       => self::tracking_text( $res['from'] ),
						'bedzie'     => self::tracking_text( $res['to'] ),
						'bylo_dane'  => $res['from'],
						'pewnosc'    => 'pewna',
						'zaznaczony' => ! $same,
						'uwagi'      => $same ? array( __( 'The order already has this tracking number.', 'mg-orders' ) ) : array(),
					),
				),
				'podsumowanie' => array( 'zmiany' => $same ? 0 : 1, 'pominiete' => $same ? 1 : 0 ),
				'skutki'       => $effects,
				'stan_odczytu' => array( $order->get_id() => $res['from'] ),
			);
		}

		$row = null;
		foreach ( (array) ( $a['wiersze'] ?? array() ) as $r ) {
			$r = (array) $r;
			if ( absint( $r['id'] ?? 0 ) === $order->get_id() ) {
				$row = $r;
				break;
			}
		}
		if ( ! $row || ( isset( $row['zaznaczony'] ) && ! $row['zaznaczony'] ) ) {
			return array( 'zmieniono' => 0, 'pominieto' => array( array( 'id' => $order->get_id(), 'powod' => __( 'Not chosen in the preview.', 'mg-orders' ), 'kod' => 'odznaczony' ) ), 'bledy' => array(), 'cofnij' => null );
		}
		$before = MGOMS_Orders_Tracking::get( $order );
		if ( ! array_key_exists( 'bylo_dane', $row ) || $row['bylo_dane'] != $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- data came back through JSON, types may differ.
			return self::error( 'konflikt', __( 'The tracking number changed after the preview. Make a new preview.', 'mg-orders' ), array( 'pominieto' => array( array( 'id' => $order->get_id(), 'kod' => 'konflikt' ) ) ) );
		}
		$res = self::with_operation( $a['operacja'] ?? '', function () use ( $order, $carrier, $number, $url ) {
			return MGOMS_Orders_Service::save_tracking( $order->get_id(), $carrier, $number, $url );
		} );
		if ( is_wp_error( $res ) ) {
			return self::shared( $res );
		}
		return array(
			'zmieniono' => $res['from'] === $res['to'] ? 0 : 1,
			'pominieto' => array(),
			'bledy'     => array(),
			'cofnij'    => array( 'id' => $order->get_id(), 'bylo' => $res['from'], 'jest' => $res['to'] ),
		);
	}

	/** Undo of a tracking number: the old number comes back, unless the number was changed again since. */
	public static function undo_tracking( array $a ) {
		$can = self::can();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$data  = is_array( $a['cofnij'] ?? null ) ? $a['cofnij'] : array();
		$order = wc_get_order( absint( $data['id'] ?? 0 ) );
		if ( ! $order instanceof WC_Order || ! array_key_exists( 'jest', $data ) ) {
			return self::error( 'nie_znaleziono', __( 'There is nothing to undo.', 'mg-orders' ) );
		}
		$now = MGOMS_Orders_Tracking::get( $order );
		if ( $now != $data['jest'] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- data came back through JSON, types may differ.
			return array( 'przywrocono' => 0, 'pominieto' => array( array( 'id' => $order->get_id(), 'powod' => __( 'The tracking number was changed again later, so it is left as it is.', 'mg-orders' ), 'kod' => 'pominieto_bo_zmienione' ) ), 'bledy' => array() );
		}
		$old = is_array( $data['bylo'] ) ? $data['bylo'] : null;
		if ( ! empty( $a['na_probe'] ) ) {
			return array(
				'wiersze'      => array( array( 'id' => $order->get_id(), 'nazwa' => self::name( $order ), 'bylo' => self::tracking_text( $now ), 'bedzie' => self::tracking_text( $old ), 'pewnosc' => 'pewna', 'zaznaczony' => true, 'uwagi' => array() ) ),
				'podsumowanie' => array( 'zmiany' => 1, 'pominiete' => 0 ),
				'skutki'       => array(),
			);
		}
		$res = self::with_operation( $a['operacja'] ?? '', function () use ( $order, $old ) {
			return MGOMS_Orders_Service::save_tracking( $order->get_id(), $old ? $old['carrier'] : '', $old ? $old['number'] : '', $old ? $old['url'] : '' );
		} );
		if ( is_wp_error( $res ) ) {
			return array( 'przywrocono' => 0, 'pominieto' => array(), 'bledy' => array( $res->get_error_message() ) );
		}
		return array( 'przywrocono' => 1, 'pominieto' => array(), 'bledy' => array() );
	}
}

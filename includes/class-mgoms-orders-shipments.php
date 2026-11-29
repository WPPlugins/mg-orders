<?php
/**
 * Shipments of an order from every source: the tracking number entered in MG Orders and the shipments created
 * by shipping plugins (Furgonetka, InPost PL, Apaczka). MG Orders only reads what those plugins saved in the order:
 * no labels, no carrier API, nothing is sent anywhere.
 *
 * - Every source is a small adapter: "active" (is the plugin on, for the "Ship" button), "read" (shipments from the
 *   order meta) and "send_url". Other plugins add their own with the "mgoms_orders_shipment_sources" filter.
 * - Reading never fails: an unknown or empty format gives no shipment, and the data stays visible when the plugin is off.
 * - A new tracking number (any source) starts the "Tracking number added" rule event once per number and is logged.
 *   Orders that existed before this feature are marked as seen silently (rules never work backwards).
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Shipments {

	/** Order meta: tracking numbers already seen (they start the rules only once). */
	const SEEN = '_mgoms_orders_tracking_seen';

	/** Order meta: tracking numbers already reported as delivered (the "Parcel delivered" event starts once per number). */
	const DELIVERED = '_mgoms_orders_delivered_seen';

	/** Option: time this feature was first active; older orders are marked as seen without events. */
	const SINCE = 'mgoms_orders_shipments_since';

	const SWEEP_HOOK = 'mgoms_orders_shipments_sweep';

	/**
	 * When the plugin was activated last. Numbers on orders saved before that (also while the plugin was off or deleted
	 * with its data kept) are remembered quietly, so rules never start late for a parcel sent while MG Orders was away.
	 */
	const RESUMED = 'mgoms_orders_shipments_resumed';

	private static $sources = null;

	/** Result of inpost_ready() in this request (cleared by flush()). */
	private static $inpost_ready = null;

	/** Activation (first or again, also after deleting the plugin with its data kept). */
	public static function on_activate() {
		update_option( self::RESUMED, time(), false );
	}

	public static function init() {
		if ( ! get_option( self::SINCE ) ) {
			update_option( self::SINCE, time(), false );
		}
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_save' ), 30, 2 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_save' ), 30, 2 );
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::SWEEP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::SWEEP_HOOK );
		}
	}

	/* ------------------------------------------------------------------ sources */

	/**
	 * Sources: id => { label, active: callable( WC_Order ): bool, read: callable( WC_Order ): array[], send_url: callable( WC_Order ): string,
	 * meta: array (a clause { key, compare, value } that finds orders with a shipment of this source),
	 * przycisk (optional): { nazwa, kolor #rrggbb, kolor_tekstu #rrggbb, podpowiedz } – name, colours and hint of the "ship" button
	 * (without kolor_tekstu the darker or white text is chosen by contrast; without przycisk: grey "Ship in …"; optional nieaktywny
	 * = hint of a greyed-out button shown when the source is not active, only for orders where dotyczy( WC_Order ) is true) }.
	 * active() gets the order, so a module can show its button only for its own orders (e.g. MG Allegro: "Wysyłam z Allegro").
	 */
	public static function sources() {
		if ( null === self::$sources ) {
			$sources = array(
				'mg-orders'  => array(
					'label'      => __( 'MG Orders', 'mg-orders' ),
					'active'     => '__return_true',
					'read'       => array( __CLASS__, 'read_manual' ),
					'send_url'   => '__return_empty_string',
					'meta'       => array( 'key' => MGOMS_Orders_Tracking::META, 'compare' => 'EXISTS' ),
				),
				'furgonetka' => array(
					'label'      => 'Furgonetka',
					'active'     => function () {
						return defined( 'FURGONETKA_VERSION' );
					},
					'read'       => array( __CLASS__, 'read_furgonetka' ),
					'send_url'   => function () {
						return admin_url( 'admin.php?page=furgonetka_waiting_packages' );
					},
					'meta'       => array( 'key' => 'tracking_info', 'compare' => 'EXISTS' ),
				),
				'inpost'     => array(
					'label'      => 'InPost',
					// The button works only with the official InPost PL plugin switched on and set up (owner's decision 22.11.2026).
					'active'     => function () {
						return defined( 'WOOCOMMERCE_INPOST_PL_PLUGIN_VERSION' ) && self::inpost_ready();
					},
					'read'       => array( __CLASS__, 'read_inpost' ),
					'send_url'   => function ( WC_Order $order ) {
						return $order->get_edit_order_url();
					},
					// The seller's own InPost contract: yellow with dark text, clearly apart from "Wysyłam z Allegro" (owner's decision 22.11.2026).
					'przycisk'   => array(
						'nazwa'        => __( 'Ship with InPost', 'mg-orders' ),
						'kolor'        => '#ffcd00',
						'kolor_tekstu' => '#1d2327',
						'podpowiedz'   => __( 'Your own contract with InPost', 'mg-orders' ),
						// Without the plugin (or before it is set up) a greyed-out button with a hint, only for orders sent with InPost.
						'nieaktywny'   => __( 'Install and set up the InPost plugin', 'mg-orders' ),
						'dotyczy'      => array( __CLASS__, 'ships_with_inpost' ),
					),
					'meta'       => array( 'key' => '_easypack_parcel_tracking', 'value' => '', 'compare' => '!=' ),
				),
				'apaczka'    => array(
					'label'      => 'Apaczka',
					'active'     => function () {
						return defined( 'APACZKA_PL_PLUGIN_FILE' );
					},
					'read'       => array( __CLASS__, 'read_apaczka' ),
					'send_url'   => function ( WC_Order $order ) {
						return $order->get_edit_order_url();
					},
					'meta'       => array( 'key' => '_apaczka', 'value' => 'waybill_number', 'compare' => 'LIKE' ),
				),
			);
			// Empik: the parcel the seller entered for Empik in the Empik plugin (read only; it sends it to Empik itself).
			$sources['empik'] = array(
				'label'    => 'Empik',
				'active'   => '__return_false', // No "Ship" button: parcels are made elsewhere.
				'read'     => array( __CLASS__, 'read_empik' ),
				'send_url' => '__return_empty_string',
				'meta'     => array( 'key' => MGOMS_Orders_Empik::TRACKING_META, 'value' => '', 'compare' => '!=' ),
			);
			self::$sources = array();
			foreach ( (array) apply_filters( 'mgoms_orders_shipment_sources', $sources ) as $id => $s ) {
				if ( is_array( $s ) && isset( $s['read'] ) && is_callable( $s['read'] ) ) {
					self::$sources[ sanitize_key( $id ) ] = $s + array( 'label' => $id, 'active' => '__return_false', 'send_url' => '__return_empty_string', 'meta' => null );
				}
			}
		}
		return self::$sources;
	}

	/** Forgets the sources read in this request (tests, plugins switched on later). */
	public static function flush() {
		self::$sources      = null;
		self::$inpost_ready = null;
	}

	/* ------------------------------------------------------------------ reading */

	/**
	 * All shipments of an order: [ source, source_label, carrier, number, url, status, status_label ].
	 *
	 * @return array[]
	 */
	public static function get( WC_Order $order ) {
		$out  = array();
		$seen = array();
		foreach ( self::sources() as $id => $s ) {
			try {
				$list = (array) call_user_func( $s['read'], $order );
			} catch ( \Throwable $e ) {
				$list = array(); // A changed format of another plugin never breaks MG Orders.
			}
			foreach ( $list as $sh ) {
				$sh     = self::clean( (array) $sh );
				$number = $sh['number'];
				if ( '' === $number || isset( $seen[ $number ] ) ) {
					continue;
				}
				$seen[ $number ]    = true;
				$sh['source']       = $id;
				$sh['source_label'] = (string) $s['label'];
				$out[]              = $sh;
			}
		}
		return $out;
	}

	/** The first shipment (for the list column, the card and the {tracking_…} placeholders), or null. */
	public static function first( WC_Order $order ) {
		$all = self::get( $order );
		return $all ? $all[0] : null;
	}

	/**
	 * "Ship" buttons of the shipping plugins for an order without a shipment: [ source, label, url, disabled, text, color, text_color, hint ].
	 * A disabled one (url '') only says what is missing (e.g. "Install and set up the InPost plugin").
	 */
	public static function send_links( WC_Order $order ) {
		if ( self::get( $order ) ) {
			return array();
		}
		$out = array();
		foreach ( self::sources() as $id => $s ) {
			if ( 'mg-orders' === $id ) {
				continue;
			}
			if ( ! self::is_active( $s, $order ) ) {
				$p    = isset( $s['przycisk'] ) && is_array( $s['przycisk'] ) ? $s['przycisk'] : array();
				$hint = isset( $p['nieaktywny'] ) && is_scalar( $p['nieaktywny'] ) ? trim( sanitize_text_field( (string) $p['nieaktywny'] ) ) : '';
				$for  = isset( $p['dotyczy'] ) && is_callable( $p['dotyczy'] ) ? self::safe_bool( $p['dotyczy'], $order ) : true;
				if ( '' !== $hint && $for ) {
					$out[] = array( 'source' => $id, 'label' => (string) $s['label'], 'url' => '', 'disabled' => true ) + array_merge( self::button( $s ), array( 'hint' => mb_substr( $hint, 0, 200 ) ) );
				}
				continue;
			}
			$url = (string) call_user_func( $s['send_url'], $order );
			if ( '' !== $url ) {
				$out[] = array( 'source' => $id, 'label' => (string) $s['label'], 'url' => esc_url_raw( $url ), 'disabled' => false ) + self::button( $s );
			}
		}
		// A greyed-out "install the plugin" button only when the order has no working button at all (e.g. InPost sent through Furgonetka).
		if ( array_filter( $out, function ( $l ) {
			return empty( $l['disabled'] );
		} ) ) {
			$out = array_values( array_filter( $out, function ( $l ) {
				return empty( $l['disabled'] );
			} ) );
		}
		return $out;
	}

	/**
	 * The official InPost PL plugin is set up: it has an organization ID and an API key saved. The key itself is never read
	 * (only "the setting is not empty", one query per request).
	 */
	public static function inpost_ready() {
		if ( null === self::$inpost_ready ) {
			global $wpdb;
			// The plugin keeps both settings under these names in production and in sandbox mode (InPost PL 2.0, EasyPack_API).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks that two settings of the InPost plugin are filled in, without loading the API key.
			self::$inpost_ready = 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s, %s) AND option_value <> ''", 'easypack_organization_id', 'easypack_token' ) );
		}
		return self::$inpost_ready;
	}

	/**
	 * The order is sent with InPost on the shop's own contract: a method of the InPost plugin, or "InPost" or "Paczkomat"
	 * in the shipping method name; never an Allegro delivery ("Wysyłam z Allegro", method of MG Allegro).
	 */
	public static function ships_with_inpost( WC_Order $order ) {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$method = (string) $item->get_method_id();
			$name   = (string) $item->get_name();
			if ( 0 === strpos( $method, 'mga_' ) || 0 === stripos( $name, 'Allegro' ) ) {
				continue;
			}
			if ( 0 === strpos( $method, 'easypack' ) || preg_match( '/inpost|paczkomat/i', $name ) ) {
				return true;
			}
		}
		return false;
	}

	/** A yes/no callable of another plugin: an error means "no". */
	private static function safe_bool( $fn, WC_Order $order ) {
		try {
			return (bool) call_user_func( $fn, $order );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/** active() of a source for this order; older callables without arguments still work, an error means "not active". */
	private static function is_active( array $s, WC_Order $order ) {
		try {
			return (bool) call_user_func( $s['active'], $order );
		} catch ( ArgumentCountError $e ) {
			try {
				return (bool) call_user_func( $s['active'] );
			} catch ( Throwable $e ) {
				return false;
			}
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/** Button of a source: text, colours (#rrggbb or '') and hint. */
	private static function button( array $s ) {
		$p     = isset( $s['przycisk'] ) && is_array( $s['przycisk'] ) ? $s['przycisk'] : array();
		$hex   = function ( $c ) {
			return is_string( $c ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? strtolower( $c ) : '';
		};
		$name  = isset( $p['nazwa'] ) && is_scalar( $p['nazwa'] ) ? trim( sanitize_text_field( (string) $p['nazwa'] ) ) : '';
		$color = $hex( $p['kolor'] ?? '' );
		$text  = $color ? $hex( $p['kolor_tekstu'] ?? '' ) : '';
		if ( $color && '' === $text ) {
			$text = self::contrast( $color, '#1d2327' ) >= self::contrast( $color, '#ffffff' ) ? '#1d2327' : '#ffffff';
		}
		return array(
			/* translators: %s: shipping plugin, e.g. Furgonetka */
			'text'       => '' !== $name ? mb_substr( $name, 0, 60 ) : sprintf( __( 'Ship in %s', 'mg-orders' ), (string) $s['label'] ),
			'color'      => $color,
			'text_color' => $text,
			'hint'       => isset( $p['podpowiedz'] ) && is_scalar( $p['podpowiedz'] ) ? mb_substr( sanitize_text_field( (string) $p['podpowiedz'] ), 0, 200 ) : '',
		);
	}

	/** Contrast ratio of two #rrggbb colours (WCAG). */
	public static function contrast( $a, $b ) {
		$lum = function ( $hex ) {
			$out = 0;
			foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $w ) {
				$c    = hexdec( substr( $hex, 1 + 2 * $i, 2 ) ) / 255;
				$out += $w * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
			}
			return $out;
		};
		$l1 = $lum( $a );
		$l2 = $lum( $b );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	private static function clean( array $sh ) {
		$number = trim( preg_replace( '/\s+/', '', sanitize_text_field( (string) ( $sh['number'] ?? '' ) ) ) );
		$status = sanitize_key( (string) ( $sh['status'] ?? '' ) );
		$url    = esc_url_raw( (string) ( $sh['url'] ?? '' ), array( 'http', 'https' ) );
		return array(
			'carrier'      => sanitize_text_field( (string) ( $sh['carrier'] ?? '' ) ),
			'number'       => mb_substr( $number, 0, 64 ),
			'url'          => $url,
			'status'       => $status,
			'status_label' => '' !== $status ? self::status_label( $status ) : '',
		);
	}

	/** Readable names of the most common parcel states (InPost ShipX and others); the rest is shown as it is. */
	public static function status_label( $status ) {
		$known = array(
			'created'             => __( 'created', 'mg-orders' ),
			'confirmed'           => __( 'confirmed', 'mg-orders' ),
			'collected_from_sender' => __( 'collected from the sender', 'mg-orders' ),
			'taken_by_courier'    => __( 'with the courier', 'mg-orders' ),
			'out_for_delivery'    => __( 'out for delivery', 'mg-orders' ),
			'ready_to_pickup'     => __( 'ready to pick up', 'mg-orders' ),
			'delivered'           => __( 'delivered', 'mg-orders' ),
			'returned_to_sender'  => __( 'returned to the sender', 'mg-orders' ),
			'canceled'            => __( 'cancelled', 'mg-orders' ),
			'cancelled'           => __( 'cancelled', 'mg-orders' ),
		);
		return $known[ $status ] ?? str_replace( '_', ' ', $status );
	}

	/** Value of an array or object field (other plugins store both). */
	private static function field( $data, $key ) {
		if ( is_array( $data ) ) {
			return $data[ $key ] ?? null;
		}
		if ( is_object( $data ) ) {
			return $data->$key ?? null;
		}
		return null;
	}

	public static function read_manual( WC_Order $order ) {
		$t = MGOMS_Orders_Tracking::get( $order );
		return $t ? array( array( 'carrier' => $t['label'], 'number' => $t['number'], 'url' => $t['url'] ?? '' ) ) : array();
	}

	/** Furgonetka: meta "tracking_info" = [ number => [ courierService ] ] (one entry per parcel). */
	public static function read_furgonetka( WC_Order $order ) {
		$info = $order->get_meta( 'tracking_info' );
		if ( ! is_array( $info ) && ! is_object( $info ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $info as $number => $details ) {
			$number = (string) $number;
			if ( '' === $number ) {
				continue;
			}
			$courier = (string) self::field( $details, 'courierService' );
			$out[]   = array(
				'carrier' => self::carrier_name( $courier ),
				'number'  => $number,
				'url'     => 'https://furgonetka.pl/zlokalizuj/' . rawurlencode( $number ),
			);
		}
		return $out;
	}

	/** InPost PL: "_easypack_parcel_tracking"; state in "easypack_webhook_status" (ShipX) or "_easypack_status". */
	public static function read_inpost( WC_Order $order ) {
		$number = $order->get_meta( '_easypack_parcel_tracking' );
		if ( ! is_scalar( $number ) || '' === trim( (string) $number ) ) {
			return array();
		}
		$status = $order->get_meta( 'easypack_webhook_status' );
		if ( ! is_scalar( $status ) || '' === (string) $status ) {
			$status = $order->get_meta( '_easypack_status' );
		}
		return array( array(
			'carrier' => 'InPost',
			'number'  => (string) $number,
			'url'     => 'https://inpost.pl/sledzenie-przesylek?number=' . rawurlencode( trim( (string) $number ) ),
			'status'  => is_scalar( $status ) ? (string) $status : '',
		) );
	}

	/** Apaczka: "_apaczka" = [ apaczka_order => { waybill_number, tracking_url, status? } ] after the parcel is sent. */
	public static function read_apaczka( WC_Order $order ) {
		$meta  = $order->get_meta( '_apaczka' );
		$sent  = self::field( $meta, 'apaczka_order' );
		$num   = self::field( $sent, 'waybill_number' );
		if ( ! is_scalar( $num ) || '' === trim( (string) $num ) ) {
			return array();
		}
		$url    = self::field( $sent, 'tracking_url' );
		$status = self::field( $sent, 'status' );
		$name   = self::field( $sent, 'service_name' );
		return array( array(
			'carrier' => is_scalar( $name ) && '' !== (string) $name ? (string) $name : 'Apaczka',
			'number'  => (string) $num,
			'url'     => is_scalar( $url ) ? (string) $url : '',
			'status'  => is_scalar( $status ) ? strtolower( (string) $status ) : '',
		) );
	}

	public static function read_empik( WC_Order $order ) {
		$t = MGOMS_Orders_Empik::tracking( $order );
		if ( null === $t ) {
			return array();
		}
		return array( array(
			'carrier' => '' !== $t['carrier'] ? self::carrier_name( $t['carrier'] ) : 'Empik',
			'number'  => $t['number'],
			'url'     => $t['url'],
			'status'  => '',
		) );
	}

	private static function carrier_name( $code ) {
		$code  = strtolower( trim( (string) $code ) );
		$names = array(
			'inpost'    => 'InPost',
			'dpd'       => 'DPD',
			'dhl'       => 'DHL',
			'gls'       => 'GLS',
			'ups'       => 'UPS',
			'fedex'     => 'FedEx',
			'poczta'    => 'Poczta Polska',
			'pocztex'   => 'Pocztex',
			'orlen'     => 'ORLEN Paczka',
			'ruch'      => 'ORLEN Paczka',
			'meest'     => 'Meest',
			'ambroexpress' => 'Ambro Express',
		);
		return $names[ $code ] ?? ( '' !== $code ? ucfirst( $code ) : 'Furgonetka' );
	}

	/* ------------------------------------------------------------------ a new tracking number */

	public static function on_save( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
			self::detect( $order );
		}
	}

	/**
	 * Compares the tracking numbers with the ones already seen. New numbers: log entry, action
	 * "mgoms_orders_shipment_found" and the "tracking" rule event (once per number).
	 *
	 * @return array[] New shipments.
	 */
	public static function detect( WC_Order $order ) {
		$shipments = self::get( $order );
		$seen      = $order->get_meta( self::SEEN );
		$seen      = is_array( $seen ) ? $seen : null;
		$numbers   = wp_list_pluck( $shipments, 'number' );
		$modified  = $order->get_date_modified();
		if ( $modified && $modified->getTimestamp() < (int) get_option( self::RESUMED, 0 ) ) {
			// Saved before the plugin was activated last (e.g. while it was off): rules never work backwards.
			if ( $numbers && ( null === $seen || array_diff( $numbers, $seen ) ) ) {
				self::remember( $order, array_values( array_unique( array_merge( (array) $seen, $numbers ) ) ) );
			}
			self::delivered( $order, $shipments, true );
			return array();
		}
		if ( null === $seen ) {
			$created = $order->get_date_created();
			if ( $created && $created->getTimestamp() < (int) get_option( self::SINCE, 0 ) ) {
				// An order from before this feature: remember its numbers quietly, rules never work backwards.
				if ( $numbers ) {
					self::remember( $order, $numbers );
				}
				self::delivered( $order, $shipments, true );
				return array();
			}
			$seen = array();
		}
		self::delivered( $order, $shipments, false );
		$new = array();
		foreach ( $shipments as $sh ) {
			if ( ! in_array( $sh['number'], $seen, true ) ) {
				$new[] = $sh;
			}
		}
		if ( ! $new ) {
			return array();
		}
		self::remember( $order, array_values( array_unique( array_merge( $seen, $numbers ) ) ) );
		foreach ( $new as $sh ) {
			do_action( 'mgoms_orders_shipment_found', $order, $sh );
			MGOMS_Orders_Rules::trigger( $order, 'tracking', $sh['number'] );
		}
		return $new;
	}

	/**
	 * Parcels the shipping plugin marks as delivered: the "Parcel delivered" rule event, once per number.
	 * $quiet: only remember them (an old order, or one saved while MG Orders was off: rules never work backwards).
	 */
	private static function delivered( WC_Order $order, array $shipments, $quiet ) {
		$done = $order->get_meta( self::DELIVERED );
		$done = is_array( $done ) ? $done : array();
		$new  = array();
		foreach ( $shipments as $sh ) {
			if ( 'delivered' === $sh['status'] && ! in_array( $sh['number'], $done, true ) ) {
				$new[] = $sh['number'];
			}
		}
		if ( ! $new ) {
			return;
		}
		$order->update_meta_data( self::DELIVERED, array_slice( array_values( array_merge( $done, $new ) ), -50 ) );
		$order->save_meta_data();
		if ( $quiet ) {
			return;
		}
		foreach ( $new as $number ) {
			MGOMS_Orders_Rules::trigger( $order, 'delivered', $number );
		}
	}

	private static function remember( WC_Order $order, array $numbers ) {
		$order->update_meta_data( self::SEEN, array_slice( array_values( $numbers ), -50 ) );
		$order->save_meta_data(); // Only the meta: no new "order updated" round.
	}

	/** Safety net for plugins that save numbers around the order: orders changed in the last 14 days. */
	public static function sweep() {
		$orders = wc_get_orders( array(
			'type'          => 'shop_order',
			'limit'         => 200,
			'date_modified' => '>' . ( time() - 14 * DAY_IN_SECONDS ),
			'orderby'       => 'modified',
			'order'         => 'DESC',
		) );
		foreach ( $orders as $order ) {
			self::detect( $order );
		}
	}

	/**
	 * IDs of orders with a shipment from any source (for the "Shipment: yes / no" filter).
	 * One query on the order meta table of the storage in use (HPOS or posts), built from the sources' meta clauses
	 * { key, compare: EXISTS | != | LIKE, value } (wc_get_orders() ignores meta_query in the posts storage).
	 */
	public static function order_ids_with_shipment() {
		global $wpdb;
		$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
		$col   = $hpos ? 'order_id' : 'post_id';
		$ids   = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- order meta of the storage in use; no WooCommerce API finds "meta exists" in both storages.
		foreach ( wp_list_pluck( self::sources(), 'meta' ) as $c ) {
			if ( empty( $c['key'] ) ) {
				continue;
			}
			$compare = strtoupper( (string) ( $c['compare'] ?? 'EXISTS' ) );
			if ( 'LIKE' === $compare ) {
				$found = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $col, $table, (string) $c['key'], '%' . $wpdb->esc_like( (string) ( $c['value'] ?? '' ) ) . '%' ) );
			} elseif ( '!=' === $compare ) {
				$found = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s AND meta_value <> %s', $col, $table, (string) $c['key'], (string) ( $c['value'] ?? '' ) ) );
			} else {
				$found = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key = %s', $col, $table, (string) $c['key'] ) );
			}
			$ids = array_merge( $ids, (array) $found );
		}
		// phpcs:enable
		return array_values( array_unique( array_map( 'absint', $ids ) ) );
	}
}

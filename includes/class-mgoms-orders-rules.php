<?php
/**
 * Automation rules: WHEN (event) → IF (conditions) → THEN (actions).
 *
 * - Events: new order, order paid, order gets a status, tracking number added, parcel delivered, order waits in a status
 *   for N days (checked every hour).
 * - Conditions (all set ones must match, empty = any): source, shipping method, payment method, country, carrier (each may
 *   have several values: any of them matches), products, category, SKU or EAN, total from–to.
 * - Actions in this order: change status, internal note, note to the customer (WooCommerce e-mails it).
 *
 * Safety:
 * - rules work only on new events, never on past orders;
 * - they run in the background (Action Scheduler), so the checkout is not slowed down;
 * - a rule never starts itself again: a status change made by a rule may start other rules, but not the ones already in
 *   the chain (and a chain stops after MAX_CHAIN rules); the same event of one order within 5 seconds is ignored;
 * - every run leaves an order note and a log entry.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Rules {

	const OPTION = 'mgoms_orders_rules';

	/** Rules capability (administrators and shop managers). */
	const CAP = 'manage_woocommerce';

	/** Action Scheduler hook of one event of one order. */
	const HOOK = 'mgoms_orders_rule_event';

	/** Order meta: time of the first "paid" event (it starts the rules only once per order). */
	const PAID_META = '_mgoms_orders_paid_event';

	/** Hourly check of the "waits in a status for N days" event. */
	const STALE_HOOK = 'mgoms_orders_rules_stale';

	/** Order meta: rule ID => time the order got the status, for "waits N days" rules already run (once per stay). */
	const STALE_DONE = '_mgoms_orders_stale_done';

	/** Orders checked per rule in one hourly run. */
	const STALE_LIMIT = 300;

	/** Conditions that may have several values (any of them matches), kept as "a,b,c". */
	const LIST_FIELDS = array( 'source', 'shipping', 'payment', 'country', 'carrier' );

	const MAX_CHAIN = 10;
	const NAME_MAX  = 60;
	const NOTE_MAX  = 1000;

	/** Statuses of orders that are not placed yet. */
	const DRAFTS = array( '', 'checkout-draft', 'auto-draft', 'draft', 'trash' );

	private static $rules = null;

	/** Rule IDs of the chain running now (null: no rule is running). */
	private static $chain = null;

	/** Rule running now (for notes and the log). */
	private static $current = null;

	public static function init() {
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 4 );
		add_action( self::STALE_HOOK, array( __CLASS__, 'check_stale' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::STALE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::STALE_HOOK );
		}
	}

	/* ------------------------------------------------------------------ choices */

	public static function events() {
		return array(
			'new'    => __( 'New order', 'mg-orders' ),
			'paid'   => __( 'Order paid', 'mg-orders' ),
			'status'   => __( 'Order gets the status…', 'mg-orders' ),
			'tracking' => __( 'Tracking number added', 'mg-orders' ),
			'delivered' => __( 'Parcel delivered (shipping plugin)', 'mg-orders' ),
			'stale'    => __( 'Order waits in the status… for days', 'mg-orders' ),
			'packed'   => __( 'Order packed (packing with a scanner)', 'mg-orders' ),
		);
	}

	/** Condition fields: key => label. */
	public static function condition_labels() {
		return array(
			'source'   => __( 'Source', 'mg-orders' ),
			'shipping' => __( 'Shipping method', 'mg-orders' ),
			'payment'  => __( 'Payment', 'mg-orders' ),
			'country'  => __( 'Shipping country', 'mg-orders' ),
			'carrier'  => __( 'Carrier', 'mg-orders' ),
			'products' => __( 'Products in the order', 'mg-orders' ),
			'category' => __( 'Product category', 'mg-orders' ),
			'sku'      => __( 'Product SKU or EAN', 'mg-orders' ),
			'min'      => __( 'Total from', 'mg-orders' ),
			'max'      => __( 'Total up to', 'mg-orders' ),
		);
	}

	/**
	 * Choices of the "Products in the order" condition. A product without shipping is a virtual one in WooCommerce
	 * (digital products: files, codes, services); a product that no longer exists counts as one to ship.
	 */
	public static function products_choices() {
		return array(
			'virtual'  => __( 'Only without shipping (digital, virtual)', 'mg-orders' ),
			'physical' => __( 'With products to ship', 'mg-orders' ),
		);
	}

	/** Carriers for the "Carrier" condition: id => name (a shipment matches when its carrier name contains this name). */
	public static function carrier_choices() {
		$out = array();
		foreach ( MGOMS_Orders_Tracking::carriers() as $id => $c ) {
			if ( 'other' !== $id ) {
				$out[ $id ] = $c[0];
			}
		}
		return $out;
	}

	/** Values of a condition that may have several ("a,b,c" → array). */
	public static function values( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) );
	}

	/** Codes of the "SKU or EAN" condition (separated by commas, spaces or new lines). */
	public static function sku_codes( $value ) {
		return array_values( array_unique( array_filter( array_map( 'trim', (array) preg_split( '/[\s,;]+/u', (string) $value ) ), 'strlen' ) ) );
	}

	/** Product categories for the "Product category" condition: slug => name, as a tree (subcategories indented). */
	public static function category_choices() {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return array();
		}
		$children = array();
		foreach ( $terms as $t ) {
			$children[ (int) $t->parent ][] = $t;
		}
		$out  = array();
		$walk = function ( $parent, $depth ) use ( &$walk, &$out, $children ) {
			foreach ( $children[ $parent ] ?? array() as $t ) {
				$out[ $t->slug ] = str_repeat( '— ', $depth ) . html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
				$walk( (int) $t->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	/** Placeholders for notes: tag => description. */
	public static function placeholders() {
		return array(
			'{order_number}'    => __( 'order number', 'mg-orders' ),
			'{first_name}'      => __( 'customer first name', 'mg-orders' ),
			'{total}'           => __( 'order total', 'mg-orders' ),
			'{tracking_number}' => __( 'tracking number', 'mg-orders' ),
			'{tracking_link}'   => __( 'tracking link', 'mg-orders' ),
		);
	}

	/** Sources for rules: both checkouts (classic and blocks) count as one "Shop". */
	public static function source_choices() {
		$out = MGOMS_Orders_Service::sources();
		unset( $out['store-api'] );
		return $out;
	}

	private static function same_source( $via ) {
		return 'store-api' === $via ? 'checkout' : (string) $via;
	}

	/* ------------------------------------------------------------------ rules (option) */

	private static function empty_rule() {
		return array(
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
			'since'         => 0,
			'min'           => '',
			'max'           => '',
			'set_status'    => '',
			'note'          => '',
			'customer_note' => '',
		);
	}

	private static function clean_rule( array $in ) {
		$r     = self::empty_rule();
		$money = function ( $v ) {
			$v = trim( str_replace( ',', '.', (string) $v ) );
			return '' === $v || ! is_numeric( $v ) ? '' : wc_format_decimal( $v );
		};
		$code  = function ( $v ) {
			return preg_replace( '/[^A-Za-z0-9_:\-]/', '', (string) $v );
		};
		// Several values: an array (the form) or "a,b,c" (saved rules, backups); each value cleaned, no duplicates.
		$list = function ( $v, $clean ) {
			$v = is_array( $v ) ? $v : explode( ',', (string) $v );
			return implode( ',', array_values( array_unique( array_filter( array_map( $clean, array_map( 'strval', $v ) ), 'strlen' ) ) ) );
		};
		$r['id']            = sanitize_key( $in['id'] ?? '' );
		$r['name']          = mb_substr( trim( sanitize_text_field( $in['name'] ?? '' ) ), 0, self::NAME_MAX );
		$r['active']        = empty( $in['active'] ) ? 0 : 1;
		$r['event']         = isset( self::events()[ $in['event'] ?? '' ] ) ? $in['event'] : 'paid';
		$r['status']        = in_array( $r['event'], array( 'status', 'stale' ), true ) ? sanitize_key( $in['status'] ?? '' ) : '';
		$r['days']          = 'stale' === $r['event'] && '' !== (string) ( $in['days'] ?? '' ) ? max( 0, (int) $in['days'] ) : '';
		$r['since']         = absint( $in['since'] ?? 0 );
		$r['source']        = $list( $in['source'] ?? '', function ( $v ) use ( $code ) {
			return self::same_source( $code( $v ) );
		} );
		$r['shipping']      = $list( $in['shipping'] ?? '', $code );
		$r['payment']       = $list( $in['payment'] ?? '', $code );
		$r['country']       = $list( $in['country'] ?? '', function ( $v ) {
			return strtoupper( preg_replace( '/[^A-Za-z]/', '', $v ) );
		} );
		$r['carrier']       = $list( $in['carrier'] ?? '', 'sanitize_key' );
		$r['sku']           = mb_substr( implode( ', ', self::sku_codes( sanitize_textarea_field( (string) ( $in['sku'] ?? '' ) ) ) ), 0, 500 );
		$r['products']      = isset( self::products_choices()[ $in['products'] ?? '' ] ) ? $in['products'] : '';
		$r['category']      = sanitize_title( (string) ( $in['category'] ?? '' ) ); // Category slug: the same in a backup loaded in another shop.
		$r['min']           = $money( $in['min'] ?? '' );
		$r['max']           = $money( $in['max'] ?? '' );
		$r['set_status']    = sanitize_key( $in['set_status'] ?? '' );
		$r['note']          = mb_substr( trim( sanitize_textarea_field( $in['note'] ?? '' ) ), 0, self::NOTE_MAX );
		$r['customer_note'] = mb_substr( trim( sanitize_textarea_field( $in['customer_note'] ?? '' ) ), 0, self::NOTE_MAX );
		return $r;
	}

	/** All rules in their order. */
	public static function rules() {
		if ( null === self::$rules ) {
			self::$rules = array();
			foreach ( (array) get_option( self::OPTION, array() ) as $row ) {
				$row = self::clean_rule( (array) $row );
				if ( '' !== $row['id'] ) {
					self::$rules[ $row['id'] ] = $row;
				}
			}
		}
		return self::$rules;
	}

	/** Forgets the rules read in this request (after the option was changed outside this class). */
	public static function flush() {
		self::$rules = null;
	}

	public static function get( $id ) {
		$rules = self::rules();
		return $rules[ sanitize_key( $id ) ] ?? null;
	}

	private static function store( array $rules ) {
		update_option( self::OPTION, array_values( $rules ), true );
		self::$rules = null;
	}

	/** Is there an active rule for this event (and status)? Without one nothing is queued. */
	public static function has_rules_for( $event, $status = '' ) {
		foreach ( self::rules() as $r ) {
			if ( $r['active'] && $r['event'] === $event && ( 'status' !== $event || $r['status'] === $status ) ) {
				return true;
			}
		}
		return false;
	}

	/** Name of the rule running now (empty outside rules). */
	public static function current_name() {
		return self::$current ? self::$current['name'] : '';
	}

	/* ------------------------------------------------------------------ settings (capability checked here) */

	/** @return true|WP_Error */
	public static function check_cap() {
		if ( current_user_can( self::CAP ) ) {
			return true;
		}
		return new WP_Error( 'mgoms_orders_forbidden', __( 'You are not allowed to change the automation rules.', 'mg-orders' ) );
	}

	/**
	 * Adds (empty id) or changes a rule.
	 *
	 * @return array|WP_Error { id, before, after }
	 */
	public static function save_rule( array $data, $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rule = self::validate( $data );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$rules  = self::rules();
		$before = null;
		if ( '' === $rule['id'] ) {
			$rule['id'] = self::new_id( $rule['name'] );
		} elseif ( isset( $rules[ $rule['id'] ] ) ) {
			$before = $rules[ $rule['id'] ];
		} else {
			return new WP_Error( 'mgoms_orders_bad_rule', __( 'This rule does not exist.', 'mg-orders' ) );
		}
		$rule['since'] = self::since( $rule, $before );
		$result        = array( 'id' => $rule['id'], 'before' => $before, 'after' => $rule );
		if ( $dry_run ) {
			return $result;
		}
		$rules[ $rule['id'] ] = $rule;
		self::store( $rules );
		do_action( 'mgoms_orders_rule_saved', $rule, $before );
		return $result;
	}

	/**
	 * Since when a "waits N days" rule counts: the time it was saved on (turned on, or its event changed). Orders that got
	 * the status earlier are never touched, like with every other rule (rules never work backwards).
	 */
	private static function since( array $rule, $before ) {
		$same = $before && $before['active'] && $before['event'] === $rule['event'] && $before['status'] === $rule['status'] && (string) $before['days'] === (string) $rule['days'];
		return $rule['active'] && $same && ! empty( $before['since'] ) ? (int) $before['since'] : time();
	}

	/** A new rule ID. */
	public static function new_id( $name = '' ) {
		return 'r' . substr( md5( $name . microtime() . wp_rand() ), 0, 8 );
	}

	/**
	 * A rule cleaned and checked (no capability check, nothing saved).
	 *
	 * @param array    $data           Rule fields.
	 * @param string[] $extra_statuses Statuses that do not exist yet but will (a backup preview).
	 * @return array|WP_Error
	 */
	public static function validate( array $data, array $extra_statuses = array() ) {
		$rule     = self::clean_rule( $data );
		$statuses = MGOMS_Orders_Service::statuses() + array_fill_keys( $extra_statuses, '' );
		if ( '' === $rule['name'] ) {
			return new WP_Error( 'mgoms_orders_no_name', __( 'Give the rule a name.', 'mg-orders' ) );
		}
		if ( in_array( $rule['event'], array( 'status', 'stale' ), true ) && ! isset( $statuses[ $rule['status'] ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_status', __( 'Choose the status that starts the rule.', 'mg-orders' ) );
		}
		if ( 'stale' === $rule['event'] && ( (int) $rule['days'] < 1 || (int) $rule['days'] > 365 ) ) {
			return new WP_Error( 'mgoms_orders_bad_days', __( 'Give the number of days: from 1 to 365.', 'mg-orders' ) );
		}
		if ( '' !== $rule['set_status'] && ! isset( $statuses[ $rule['set_status'] ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_status', __( 'Unknown order status.', 'mg-orders' ) );
		}
		if ( in_array( $rule['event'], array( 'status', 'stale' ), true ) && $rule['set_status'] === $rule['status'] ) {
			return new WP_Error( 'mgoms_orders_same_status', __( 'The rule would set the same status that starts it. Choose another status.', 'mg-orders' ) );
		}
		if ( '' === $rule['set_status'] && '' === $rule['note'] && '' === $rule['customer_note'] ) {
			return new WP_Error( 'mgoms_orders_no_action', __( 'Choose at least one action: a status or a note.', 'mg-orders' ) );
		}
		if ( '' !== $rule['min'] && '' !== $rule['max'] && (float) $rule['min'] > (float) $rule['max'] ) {
			return new WP_Error( 'mgoms_orders_bad_total', __( '“Total from” is larger than “Total up to”.', 'mg-orders' ) );
		}
		return $rule;
	}

	/**
	 * Replaces all rules at once (loading a backup, undo). Every rule must come from validate().
	 *
	 * @param array[] $rules Rules in their order.
	 * @return true|WP_Error
	 */
	public static function write( array $rules ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$out = array();
		foreach ( $rules as $r ) {
			$r = self::clean_rule( (array) $r );
			if ( ! $r['since'] ) {
				$r['since'] = time(); // A rule loaded from a backup counts from now.
			}
			if ( '' !== $r['id'] && '' !== $r['name'] ) {
				$out[ $r['id'] ] = $r;
			}
		}
		self::store( $out );
		return true;
	}

	/** Turns a rule on or off. */
	public static function toggle_rule( $id ) {
		$rule = self::get( $id );
		if ( ! $rule ) {
			return new WP_Error( 'mgoms_orders_bad_rule', __( 'This rule does not exist.', 'mg-orders' ) );
		}
		$rule['active'] = $rule['active'] ? 0 : 1;
		return self::save_rule( $rule );
	}

	/** @return array|WP_Error { id, deleted } */
	public static function delete_rule( $id, $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rules = self::rules();
		$id    = sanitize_key( $id );
		if ( ! isset( $rules[ $id ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_rule', __( 'This rule does not exist.', 'mg-orders' ) );
		}
		if ( $dry_run ) {
			return array( 'id' => $id, 'deleted' => false );
		}
		$rule = $rules[ $id ];
		unset( $rules[ $id ] );
		self::store( $rules );
		do_action( 'mgoms_orders_rule_deleted', $rule );
		return array( 'id' => $id, 'deleted' => true );
	}

	/** Moves a rule up (-1) or down (1). Rules of one event run in this order. */
	public static function move_rule( $id, $dir ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rules = array_values( self::rules() );
		$i     = array_search( sanitize_key( $id ), array_column( $rules, 'id' ), true );
		if ( false === $i ) {
			return new WP_Error( 'mgoms_orders_bad_rule', __( 'This rule does not exist.', 'mg-orders' ) );
		}
		$j = $i + ( $dir < 0 ? -1 : 1 );
		if ( $j >= 0 && $j < count( $rules ) ) {
			$tmp         = $rules[ $i ];
			$rules[ $i ] = $rules[ $j ];
			$rules[ $j ] = $tmp;
			self::store( array_column( $rules, null, 'id' ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ events (WooCommerce hooks) */

	private static function is_order( $order ) {
		return $order instanceof WC_Order && 'shop_order' === $order->get_type();
	}

	public static function on_new_order( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! self::is_order( $order ) || in_array( $order->get_status(), self::DRAFTS, true ) ) {
			return; // A checkout draft becomes an order later, with a status change (see below).
		}
		self::created( $order );
	}

	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! self::is_order( $order ) || in_array( $to, self::DRAFTS, true ) ) {
			return;
		}
		if ( in_array( $from, self::DRAFTS, true ) ) {
			self::created( $order );
			return;
		}
		self::queue( $order, 'status', $to );
		$paid = wc_get_is_paid_statuses();
		if ( in_array( $to, $paid, true ) && ! in_array( $from, $paid, true ) ) {
			self::paid( $order );
		}
	}

	/** An order was placed (also in the admin or by the REST API). */
	private static function created( WC_Order $order ) {
		do_action( 'mgoms_orders_order_created', $order );
		self::queue( $order, 'new', '' );
		self::queue( $order, 'status', $order->get_status() );
		if ( $order->is_paid() ) {
			self::paid( $order );
		}
	}

	/** The first payment of an order (a later return to "Processing" does not count again). */
	private static function paid( WC_Order $order ) {
		if ( $order->get_meta( self::PAID_META ) ) {
			return;
		}
		$order->update_meta_data( self::PAID_META, time() );
		$order->save_meta_data();
		do_action( 'mgoms_orders_order_paid', $order );
		self::queue( $order, 'paid', '' );
	}

	/**
	 * Starts the rules of an event from outside this class (e.g. a new tracking number).
	 *
	 * @param string $key For "status": the status; for other events a value that makes the event unique (e.g. the number).
	 */
	public static function trigger( WC_Order $order, $event, $key = '' ) {
		if ( isset( self::events()[ $event ] ) && self::is_order( $order ) ) {
			self::queue( $order, $event, (string) $key );
		}
	}

	/**
	 * Hourly: orders that wait in a status for the number of days of a "waits N days" rule. Each rule runs once per stay
	 * in the status, only when the status began after the rule was turned on, and only when the log knows when it began
	 * (an order with an unknown start is never guessed).
	 *
	 * @return int Number of rule runs started.
	 */
	public static function check_stale() {
		$started = 0;
		$now     = time();
		foreach ( self::rules() as $rule ) {
			if ( ! $rule['active'] || 'stale' !== $rule['event'] || (int) $rule['days'] < 1 ) {
				continue;
			}
			$since  = max( 1, (int) $rule['since'] );
			$orders = wc_get_orders( array(
				'type'          => 'shop_order',
				'status'        => array( $rule['status'] ),
				'date_modified' => '>=' . $since, // The status began after the rule: the order was saved then.
				'limit'         => self::STALE_LIMIT,
				'orderby'       => 'modified',
				'order'         => 'ASC',
			) );
			foreach ( $orders as $order ) {
				$began = MGOMS_Orders_Log::status_since( $order->get_id(), $rule['status'] );
				if ( null === $began || $began < $since || $now - $began < (int) $rule['days'] * DAY_IN_SECONDS ) {
					continue;
				}
				$done = $order->get_meta( self::STALE_DONE );
				$done = is_array( $done ) ? $done : array();
				if ( (int) ( $done[ $rule['id'] ] ?? 0 ) === $began ) {
					continue; // Already run for this stay in the status.
				}
				$done[ $rule['id'] ] = $began;
				$order->update_meta_data( self::STALE_DONE, $done );
				$order->save_meta_data();
				$args = array( $order->get_id(), 'stale', $rule['id'], array() );
				if ( apply_filters( 'mgoms_orders_rules_async', true ) && function_exists( 'as_enqueue_async_action' ) ) {
					as_enqueue_async_action( self::HOOK, $args, MGOMS_Orders_Service::AS_GROUP );
				} else {
					self::run( ...$args );
				}
				$started++;
			}
		}
		return $started;
	}

	private static function queue( WC_Order $order, $event, $status ) {
		if ( ! self::has_rules_for( $event, $status ) ) {
			return;
		}
		$key = 'mgoms_orders_rule_' . md5( $order->get_id() . '|' . $event . '|' . $status );
		if ( get_transient( $key ) ) {
			return; // The same event of this order within 5 seconds (e.g. two plugins saving the order).
		}
		set_transient( $key, 1, 5 );
		$chain = null === self::$chain ? array() : self::$chain;
		if ( count( $chain ) >= self::MAX_CHAIN ) {
			MGOMS_Orders_Log::add( 'error', $order->get_id(), array( 'error' => 'chain' ) );
			return;
		}
		$args = array( $order->get_id(), $event, (string) $status, $chain );
		if ( apply_filters( 'mgoms_orders_rules_async', true ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, $args, MGOMS_Orders_Service::AS_GROUP );
		} else {
			self::run( ...$args );
		}
	}

	/* ------------------------------------------------------------------ running */

	/**
	 * Runs the active rules of one event for one order (Action Scheduler calls it).
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $event    new|paid|status.
	 * @param string   $status   Status for the "status" event.
	 * @param string[] $chain    Rules that already ran in this chain (they are skipped).
	 * @return array rule ID => { done[], errors[] }
	 */
	public static function run( $order_id, $event, $status = '', $chain = array() ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! self::is_order( $order ) ) {
			return array();
		}
		$chain = array_map( 'sanitize_key', (array) $chain );
		$out   = array();
		foreach ( self::rules() as $rule ) {
			// For "stale" the third argument is the ID of the one rule that is due (each rule has its own number of days).
			if ( ! $rule['active'] || $rule['event'] !== $event || ( 'status' === $event && $rule['status'] !== $status ) || ( 'stale' === $event && $rule['id'] !== $status ) || in_array( $rule['id'], $chain, true ) ) {
				continue;
			}
			$order = wc_get_order( $order->get_id() ); // Fresh data: the previous rule may have changed the order.
			if ( ! self::matches( $rule, $order ) ) {
				continue;
			}
			$chain[]       = $rule['id'];
			$prev          = array( self::$chain, self::$current );
			self::$chain   = $chain;
			self::$current = $rule;
			$out[ $rule['id'] ] = self::apply( $rule, $order );
			list( self::$chain, self::$current ) = $prev;
		}
		return $out;
	}

	/**
	 * The conditions of a rule checked on an order (only the ones that are set).
	 *
	 * @return array[] { key, label, want, have, ok }
	 */
	public static function conditions( array $rule, WC_Order $order ) {
		$labels   = self::condition_labels();
		$shipping = array();
		$names    = array();
		foreach ( $order->get_shipping_methods() as $m ) {
			$shipping[] = $m->get_method_id();
			$names[]    = $m->get_name();
		}
		$country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$total   = (float) $order->get_total();
		$items   = self::order_products( $order );
		$ships   = array_values( array_filter( wp_list_pluck( MGOMS_Orders_Shipments::get( $order ), 'carrier' ), 'strlen' ) );
		$have    = array(
			'source'   => array( self::same_source( $order->get_created_via() ), MGOMS_Orders_Service::source_label( $order->get_created_via() ) ),
			'shipping' => array( $shipping, $names ? implode( ', ', $names ) : '–' ),
			'payment'  => array( $order->get_payment_method(), $order->get_payment_method_title() ? $order->get_payment_method_title() : '–' ),
			'country'  => array( $country, self::country_name( $country ) ),
			'products' => array( $items['kind'], '' !== $items['kind'] ? self::products_choices()[ $items['kind'] ] : '–' ),
			'category' => array( $items['categories'], $items['category_names'] ? implode( ', ', $items['category_names'] ) : '–' ),
			'carrier'  => array( $ships, $ships ? implode( ', ', $ships ) : '–' ),
			'sku'      => array( $items['codes'], $items['codes'] ? implode( ', ', $items['codes'] ) : '–' ),
			'min'      => array( $total, MGOMS_Orders_Service::money( $total, $order ) ),
			'max'      => array( $total, MGOMS_Orders_Service::money( $total, $order ) ),
		);
		$out = array();
		foreach ( $labels as $key => $label ) {
			$want = $rule[ $key ] ?? '';
			if ( '' === $want ) {
				continue;
			}
			list( $value, $shown ) = $have[ $key ];
			$wants = self::values( $want );
			if ( 'shipping' === $key ) {
				$ok = (bool) array_intersect( $wants, $value );
			} elseif ( 'carrier' === $key ) {
				$ok = self::carrier_matches( $value, $wants );
			} elseif ( 'sku' === $key ) {
				$ok = (bool) array_intersect( array_map( 'mb_strtolower', self::sku_codes( $want ) ), array_map( 'mb_strtolower', $value ) );
			} elseif ( 'category' === $key ) {
				$ok = self::in_category( $value, $want );
			} elseif ( 'min' === $key ) {
				$ok = $value >= (float) $want;
			} elseif ( 'max' === $key ) {
				$ok = $value <= (float) $want;
			} elseif ( in_array( $key, self::LIST_FIELDS, true ) ) {
				$ok = in_array( (string) $value, $wants, true );
			} else {
				$ok = (string) $value === $want;
			}
			$out[] = array( 'key' => $key, 'label' => $label, 'want' => $want, 'have' => (string) $shown, 'ok' => $ok );
		}
		return $out;
	}

	/** Does a carrier of the order's shipments contain one of the chosen carrier names (e.g. "DPD Classic" for DPD)? */
	private static function carrier_matches( array $have, array $wants ) {
		$names = self::carrier_choices();
		foreach ( $wants as $id ) {
			$want = mb_strtolower( $names[ $id ] ?? $id );
			foreach ( $have as $carrier ) {
				if ( '' !== $want && false !== mb_strpos( mb_strtolower( $carrier ), $want ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function matches( array $rule, WC_Order $order ) {
		foreach ( self::conditions( $rule, $order ) as $c ) {
			if ( ! $c['ok'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * What the products of an order are: "virtual" (none needs shipping), "physical" (at least one does, or no longer
	 * exists), "" (no products), and the IDs and names of their categories (a variation counts with its parent product).
	 *
	 * @return array { kind, categories: int[], category_names: string[], codes: SKU and EAN of the products }
	 */
	private static function order_products( WC_Order $order ) {
		$ship  = false;
		$count = 0;
		$cats  = array();
		$codes = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$count++;
			$product = $item->get_product();
			if ( ! $product || $product->needs_shipping() ) {
				$ship = true;
			}
			if ( $product ) {
				$codes = array_merge( $codes, array( (string) $product->get_sku(), MGOMS_Orders_Service::ean( $product ) ) );
				$id    = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
				$cats = array_merge( $cats, (array) wc_get_product_term_ids( $id, 'product_cat' ) );
			}
		}
		$cats  = array_values( array_unique( array_map( 'intval', $cats ) ) );
		$names = array();
		foreach ( $cats as $id ) {
			$term = get_term( $id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
			}
		}
		return array(
			'kind'           => $count ? ( $ship ? 'physical' : 'virtual' ) : '',
			'categories'     => $cats,
			'category_names' => $names,
			'codes'          => array_values( array_unique( array_filter( $codes, 'strlen' ) ) ),
		);
	}

	/** Is any of these category IDs the chosen category (slug) or one of its subcategories? An unknown slug never matches. */
	private static function in_category( array $ids, $slug ) {
		$term = get_term_by( 'slug', $slug, 'product_cat' );
		if ( ! $term ) {
			return false;
		}
		$want = array_merge( array( (int) $term->term_id ), array_map( 'intval', (array) get_term_children( (int) $term->term_id, 'product_cat' ) ) );
		return (bool) array_intersect( $ids, $want );
	}

	/** Name of a product category by its slug (the slug itself when the category is gone). */
	public static function category_name( $slug ) {
		$term = get_term_by( 'slug', (string) $slug, 'product_cat' );
		return $term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : (string) $slug;
	}

	private static function country_name( $code ) {
		$all = WC()->countries->get_countries();
		return isset( $all[ $code ] ) ? html_entity_decode( $all[ $code ], ENT_QUOTES, 'UTF-8' ) : (string) $code;
	}

	/** Note text with the placeholders filled in. */
	public static function fill( $text, WC_Order $order ) {
		$tracking = MGOMS_Orders_Shipments::first( $order );
		return strtr( (string) $text, array(
			'{order_number}'    => $order->get_order_number(),
			'{first_name}'      => wp_strip_all_tags( $order->get_billing_first_name() ), // Typed by the customer: plain text only.
			'{total}'           => MGOMS_Orders_Service::money( $order->get_total(), $order ),
			'{tracking_number}' => $tracking ? $tracking['number'] : '',
			'{tracking_link}'   => $tracking && ! empty( $tracking['url'] ) ? $tracking['url'] : '',
		) );
	}

	/** Runs the actions of one rule. Each action that fails is reported; the next ones still run. */
	private static function apply( array $rule, WC_Order $order ) {
		$done   = array();
		$errors = array();
		/* translators: %s: rule name */
		$prefix = sprintf( __( 'MG Orders, rule “%s”:', 'mg-orders' ), $rule['name'] );
		if ( '' !== $rule['set_status'] ) {
			if ( ! isset( MGOMS_Orders_Service::statuses()[ $rule['set_status'] ] ) ) {
				$errors[] = 'status_missing';
			} elseif ( $order->get_status() !== $rule['set_status'] ) {
				$from = $order->get_status();
				// The normal WooCommerce status change: its e-mails work as usual; WooCommerce adds "status changed" to the note.
				// The same hooks as a change made by hand in MG Orders (e.g. for MG Magazyn).
				do_action( 'mgoms_orders_before_status_change', $order, $from, $rule['set_status'] );
				$order->update_status( $rule['set_status'], $prefix );
				do_action( 'mgoms_orders_status_changed', $order, $from, $rule['set_status'] );
				$done[] = array( 'status', $from, $rule['set_status'] );
			}
		}
		if ( '' !== $rule['note'] ) {
			$order->add_order_note( $prefix . ' ' . self::fill( $rule['note'], $order ), 0, false );
			$done[] = array( 'note' );
		}
		if ( '' !== $rule['customer_note'] ) {
			$order->add_order_note( self::fill( $rule['customer_note'], $order ), 1, false );
			$done[] = array( 'customer_note' );
		}
		if ( $errors ) {
			$order->add_order_note( $prefix . ' ' . __( 'the status to set does not exist any more. Edit the rule.', 'mg-orders' ), 0, false );
		}
		MGOMS_Orders_Log::add( $errors ? 'error' : 'rule', $order->get_id(), array( 'rule' => $rule['name'], 'done' => $done, 'errors' => $errors ) );
		do_action( 'mgoms_orders_rule_applied', $order, $rule, $done, $errors );
		return array( 'done' => $done, 'errors' => $errors );
	}

	/* ------------------------------------------------------------------ preview */

	/**
	 * Checks a rule on an existing order without changing anything.
	 *
	 * @return array|WP_Error { rule, order_id, number, conditions[], matches, event_note }
	 */
	public static function check( $rule_id, $order_id ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rule = self::get( $rule_id );
		if ( ! $rule ) {
			return new WP_Error( 'mgoms_orders_bad_rule', __( 'This rule does not exist.', 'mg-orders' ) );
		}
		$order = MGOMS_Orders_Service::order( $order_id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$conditions = self::conditions( $rule, $order );
		return array(
			'rule'       => $rule,
			'order_id'   => $order->get_id(),
			'number'     => $order->get_order_number(),
			'conditions' => $conditions,
			'matches'    => ! in_array( false, array_column( $conditions, 'ok' ), true ),
		);
	}

	/* ------------------------------------------------------------------ descriptions (screen, log) */

	public static function describe_when( array $rule ) {
		if ( 'status' === $rule['event'] ) {
			/* translators: %s: status name */
			return sprintf( __( 'Order gets the status “%s”', 'mg-orders' ), MGOMS_Orders_Service::status_label( $rule['status'] ) );
		}
		if ( 'stale' === $rule['event'] ) {
			return sprintf(
				/* translators: 1: status name, 2: number of days */
				_n( 'Order is in the status “%1$s” for %2$d day', 'Order is in the status “%1$s” for %2$d days', (int) $rule['days'], 'mg-orders' ),
				MGOMS_Orders_Service::status_label( $rule['status'] ),
				(int) $rule['days']
			);
		}
		return self::events()[ $rule['event'] ] ?? '';
	}

	public static function describe_if( array $rule ) {
		$parts    = array();
		$sources  = self::source_choices();
		$shipping = MGOMS_Orders_Service::shipping_choices();
		$payment  = MGOMS_Orders_Service::payment_choices();
		$labels   = self::condition_labels();
		$carriers = self::carrier_choices();
		foreach ( $labels as $key => $label ) {
			$v = $rule[ $key ];
			if ( '' === $v ) {
				continue;
			}
			$name = function ( $one ) use ( $key, $sources, $shipping, $payment, $carriers ) {
				$names = array( 'source' => $sources, 'shipping' => $shipping, 'payment' => $payment, 'carrier' => $carriers );
				return 'country' === $key ? self::country_name( $one ) : ( $names[ $key ][ $one ] ?? $one );
			};
			if ( in_array( $key, self::LIST_FIELDS, true ) ) {
				/* translators: separator between choices of one condition, e.g. "Poland or Germany" */
				$v = implode( __( ' or ', 'mg-orders' ), array_map( $name, self::values( $v ) ) );
			} elseif ( 'products' === $key ) {
				$v = self::products_choices()[ $v ] ?? $v;
			} elseif ( 'category' === $key ) {
				/* translators: %s: product category name */
				$v = sprintf( __( '%s (also subcategories)', 'mg-orders' ), self::category_name( $v ) );
			}
			$parts[] = $label . ': ' . $v;
		}
		return $parts ? implode( ' · ', $parts ) : __( 'every order', 'mg-orders' );
	}

	public static function describe_then( array $rule ) {
		$parts = array();
		if ( '' !== $rule['set_status'] ) {
			/* translators: %s: status name */
			$parts[] = sprintf( __( 'status → %s', 'mg-orders' ), MGOMS_Orders_Service::status_label( $rule['set_status'] ) );
			if ( 'completed' === $rule['set_status'] && MGOMS_Orders_Empik::active() ) {
				$parts[] = __( 'for Empik orders the Empik plugin sends the shipping confirmation to Empik (cannot be taken back)', 'mg-orders' );
			}
		}
		if ( '' !== $rule['note'] ) {
			$parts[] = __( 'internal note', 'mg-orders' );
		}
		if ( '' !== $rule['customer_note'] ) {
			$parts[] = __( 'note to the customer (e-mail)', 'mg-orders' );
		}
		return implode( ' · ', $parts );
	}
}

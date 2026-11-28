<?php
/**
 * What the WooCommerce order screen can do, also in MG Orders (owner's rule 28.11.2026: "MG Orders must not be worse than
 * the standard WooCommerce"): refunds, sending the order e-mails again and order actions, editing the customer and the
 * addresses, the payment link of an unpaid order.
 *
 * - Always with the WooCommerce functions (wc_create_refund, WC()->mailer(), the order setters), never with own copies.
 * - Every change: a preview first, then the change, an entry in the Log; editing the customer can be undone.
 *   A refund through the payment gateway and an e-mail cannot be taken back: the preview says so before.
 * - Amounts are always counted here from the order, never taken from the screen.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Actions {

	/** Order meta: the customer data before the last edit in MG Orders (undo). */
	const CUSTOMER_BEFORE = '_mgoms_orders_customer_before';

	/** Billing and shipping fields that can be edited. */
	const BILLING  = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state', 'email', 'phone' );
	const SHIPPING = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state', 'phone' );

	private static function order( $id ) {
		$can = MGOMS_Orders_Service::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		return MGOMS_Orders_Service::order( $id );
	}

	/* ------------------------------------------------------------------ refunds */

	/**
	 * What can still be refunded: every product line with its quantity left, the shipping, the remaining amount
	 * and whether the payment gateway can return the money itself.
	 *
	 * @return array|WP_Error
	 */
	public static function refund_info( $id ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$lines = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$qty  = (float) $item->get_quantity();
			$left = $qty + (float) $order->get_qty_refunded_for_item( $item_id ); // Refunded quantities are negative.
			$lines[] = array(
				'item_id' => (int) $item_id,
				'name'    => $item->get_name(),
				'qty'     => $qty,
				'left'    => max( 0, $left ),
				'price'   => MGOMS_Orders_Service::money( $qty ? ( (float) $item->get_total() + (float) $item->get_total_tax() ) / $qty : 0, $order ),
			);
		}
		$shipping = 0.0;
		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			$shipping += self::left_of( $order, $item_id, $item, 'shipping', 1 );
		}
		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$created   = $refund->get_date_created();
			$refunds[] = array(
				'amount' => MGOMS_Orders_Service::money( $refund->get_amount(), $order ),
				'reason' => $refund->get_reason(),
				'date'   => $created ? wc_format_datetime( $created ) : '',
				'by'     => $refund->get_refunded_by() ? (string) get_the_author_meta( 'display_name', $refund->get_refunded_by() ) : '',
			);
		}
		$gateway = self::gateway( $order );
		return array(
			'id'         => $order->get_id(),
			'lines'      => $lines,
			'shipping'   => MGOMS_Orders_Service::money( max( 0, $shipping ), $order ),
			'remaining'  => MGOMS_Orders_Service::money( $order->get_remaining_refund_amount(), $order ),
			'can_refund' => $order->get_remaining_refund_amount() > 0,
			'gateway'    => $gateway ? $gateway->get_title() : '',
			'refunds'    => $refunds,
		);
	}

	/**
	 * What is still left to refund of an order item (net and tax per rate): its share for $share of the not refunded pieces
	 * (1 = all of it). Counted from what WooCommerce already refunded for this item, so the last pieces take exactly the rest.
	 *
	 * @param WC_Order      $order Order.
	 * @param int           $item_id Item ID.
	 * @param WC_Order_Item $item Item.
	 * @param string        $type line_item or shipping.
	 * @param float         $share Part of what is left (0–1).
	 * @param array|null    $parts Filled with array( total, taxes ) when given.
	 * @return float Net plus tax.
	 */
	private static function left_of( WC_Order $order, $item_id, $item, $type, $share, &$parts = null ) {
		$decimals = wc_get_price_decimals();
		$share    = min( 1, max( 0, (float) $share ) );
		$net      = max( 0, (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item_id, $type ) );
		$total    = round( $net * $share, $decimals );
		$taxes    = array();
		foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate => $tax ) {
			$left            = max( 0, (float) $tax - (float) $order->get_tax_refunded_for_item( $item_id, $rate, $type ) );
			$taxes[ $rate ]  = round( $left * $share, $decimals );
		}
		$parts = array( $total, $taxes );
		return $total + array_sum( $taxes );
	}

	/** The payment gateway of the order when it can return the money itself, or null. */
	private static function gateway( WC_Order $order ) {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ $order->get_payment_method() ] ?? null;
		return $gateway && $gateway->supports( 'refunds' ) && $gateway->can_refund_order( $order ) ? $gateway : null;
	}

	/**
	 * A refund counted from the order: chosen product quantities (their price with tax), the shipping (all of it) and an extra amount.
	 *
	 * @param array $data qty => [ item_id => quantity ], shipping => bool, extra => amount, restock => bool, gateway => bool, reason => text.
	 * @return array|WP_Error array( amount, line_items, items, restock, gateway, reason, emails, amount_text )
	 */
	private static function refund_plan( WC_Order $order, array $data ) {
		$qty        = is_array( $data['qty'] ?? null ) ? $data['qty'] : array();
		$line_items = array();
		$items      = array();
		$amount     = 0.0;
		$decimals   = wc_get_price_decimals();
		foreach ( $order->get_items() as $item_id => $item ) {
			$want = max( 0, (float) ( $qty[ $item_id ] ?? 0 ) );
			if ( ! $want ) {
				continue;
			}
			$all  = (float) $item->get_quantity();
			$left = $all + (float) $order->get_qty_refunded_for_item( $item_id );
			if ( $want > $left + 0.0001 ) {
				/* translators: %s: product name */
				return new WP_Error( 'mgoms_orders_refund_qty', sprintf( __( 'More pieces than can still be refunded: %s.', 'mg-orders' ), $item->get_name() ) );
			}
			// The not refunded pieces share what is left of the line, so the last ones take exactly the rest (no 0.01 left over).
			$parts                  = null;
			$amount                += self::left_of( $order, $item_id, $item, 'line_item', $left > 0 ? $want / $left : 0, $parts );
			$line_items[ $item_id ] = array( 'qty' => $want, 'refund_total' => $parts[0], 'refund_tax' => $parts[1] );
			$items[]                = array( 'name' => $item->get_name(), 'qty' => $want );
		}
		if ( ! empty( $data['shipping'] ) ) {
			foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
				$parts = null;
				$left  = self::left_of( $order, $item_id, $item, 'shipping', 1, $parts );
				if ( $left <= 0 ) {
					continue;
				}
				$line_items[ $item_id ] = array( 'qty' => 0, 'refund_total' => $parts[0], 'refund_tax' => $parts[1] );
				$amount                += $left;
				$items[]                = array( 'name' => $item->get_name(), 'qty' => 0 );
			}
		}
		// "12,50" and "12.50" both mean 12.50, whatever the decimal separator of the shop.
		$extra   = max( 0, round( (float) wc_format_decimal( str_replace( ',', '.', (string) ( $data['extra'] ?? 0 ) ) ), $decimals ) );
		$amount  = round( $amount + $extra, $decimals );
		$remains = (float) $order->get_remaining_refund_amount();
		if ( $amount <= 0 ) {
			return new WP_Error( 'mgoms_orders_refund_empty', __( 'Choose what to refund: products, the shipping or an amount.', 'mg-orders' ) );
		}
		if ( $amount > $remains + 0.0001 ) {
			/* translators: %s: amount */
			return new WP_Error( 'mgoms_orders_refund_too_much', sprintf( __( 'Only %s can still be refunded.', 'mg-orders' ), MGOMS_Orders_Service::money( $remains, $order ) ) );
		}
		$gateway = ! empty( $data['gateway'] ) && self::gateway( $order );
		$emails  = array();
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mails = WC()->mailer()->get_emails();
			if ( isset( $mails['WC_Email_Customer_Refunded_Order'] ) && $mails['WC_Email_Customer_Refunded_Order']->is_enabled() ) {
				$emails[] = $mails['WC_Email_Customer_Refunded_Order']->get_title();
			}
		}
		return array(
			'amount'      => $amount,
			'amount_text' => MGOMS_Orders_Service::money( $amount, $order ),
			'line_items'  => $line_items,
			'items'       => $items,
			'extra'       => $extra,
			'restock'     => ! empty( $data['restock'] ),
			'gateway'     => $gateway,
			'reason'      => mb_substr( sanitize_text_field( (string) ( $data['reason'] ?? '' ) ), 0, 200 ),
			'emails'      => $emails,
		);
	}

	/**
	 * Refund: preview (nothing changes) or the refund itself with wc_create_refund(). With the gateway the money goes back
	 * through the payment provider and cannot be taken back; "restock" puts the products back on stock as WooCommerce does
	 * (a warehouse plugin such as MG Magazyn keeps its stock through the WooCommerce stock hooks).
	 *
	 * @return array|WP_Error
	 */
	public static function refund( $id, $data, $dry_run = true ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$plan = self::refund_plan( $order, is_array( $data ) ? $data : array() );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan['id']      = $order->get_id();
		$plan['number']  = (string) $order->get_order_number();
		$plan['dry_run'] = (bool) $dry_run;
		if ( $dry_run ) {
			unset( $plan['line_items'] );
			return $plan;
		}
		$refund = wc_create_refund( array(
			'amount'         => $plan['amount'],
			'reason'         => $plan['reason'],
			'order_id'       => $order->get_id(),
			'line_items'     => $plan['line_items'],
			'refund_payment' => $plan['gateway'],
			'restock_items'  => $plan['restock'],
		) );
		if ( is_wp_error( $refund ) ) {
			return $refund;
		}
		MGOMS_Orders_Log::add( 'refund', $order->get_id(), array(
			'amount'  => $plan['amount_text'],
			'gateway' => $plan['gateway'] ? 1 : 0,
			'restock' => $plan['restock'] ? 1 : 0,
			'items'   => count( $plan['items'] ),
		) );
		do_action( 'mgoms_orders_refunded', $order, $refund, $plan );
		unset( $plan['line_items'] );
		$plan['refund_id'] = $refund->get_id();
		return $plan;
	}

	/* ------------------------------------------------------------------ e-mails again and order actions */

	/**
	 * Order actions of the WooCommerce order screen ("Order actions"), also the ones other plugins add: action => label.
	 *
	 * @return array|WP_Error
	 */
	public static function actions( $id ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$list = array(
			'send_order_details'       => __( 'Email the order details to the customer', 'mg-orders' ),
			'send_order_details_admin' => __( 'Resend the new order notification', 'mg-orders' ),
		);
		if ( $order->has_downloadable_item() ) {
			$list['regenerate_download_permissions'] = __( 'Regenerate download permissions', 'mg-orders' );
		}
		$list = (array) apply_filters( 'woocommerce_order_actions', $list, $order );
		$out  = array();
		foreach ( $list as $key => $label ) {
			if ( is_scalar( $label ) && '' !== (string) $key ) {
				$out[ sanitize_title( (string) $key ) ] = wp_strip_all_tags( (string) $label );
			}
		}
		return $out;
	}

	/** Who gets the e-mail of an action (shown before running it); '' when the action sends nothing. */
	private static function action_recipient( WC_Order $order, $action ) {
		if ( 'send_order_details' === $action ) {
			return $order->get_billing_email();
		}
		if ( 'send_order_details_admin' === $action && function_exists( 'WC' ) && WC()->mailer() ) {
			$mails = WC()->mailer()->get_emails();
			return isset( $mails['WC_Email_New_Order'] ) ? (string) $mails['WC_Email_New_Order']->get_recipient() : '';
		}
		return '';
	}

	/**
	 * Runs an order action like the WooCommerce order screen does (preview with $dry_run: what happens and to whom).
	 *
	 * @return array|WP_Error array( action, label, recipient, dry_run )
	 */
	public static function run_action( $id, $action, $dry_run = true ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$action  = sanitize_title( (string) $action );
		$actions = self::actions( $order->get_id() );
		if ( ! isset( $actions[ $action ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_action', __( 'Unknown order action.', 'mg-orders' ) );
		}
		$result = array(
			'id'        => $order->get_id(),
			'number'    => (string) $order->get_order_number(),
			'action'    => $action,
			'label'     => $actions[ $action ],
			'recipient' => self::action_recipient( $order, $action ),
			'dry_run'   => (bool) $dry_run,
		);
		if ( $dry_run ) {
			return $result;
		}
		if ( 'send_order_details' === $action ) {
			do_action( 'woocommerce_before_resend_order_emails', $order, 'customer_invoice' );
			WC()->payment_gateways();
			WC()->shipping();
			WC()->mailer()->customer_invoice( $order );
			$order->add_order_note( __( 'Order details manually sent to customer.', 'mg-orders' ), 0, true );
			do_action( 'woocommerce_after_resend_order_email', $order, 'customer_invoice' );
		} elseif ( 'send_order_details_admin' === $action ) {
			do_action( 'woocommerce_before_resend_order_emails', $order, 'new_order' );
			WC()->payment_gateways();
			WC()->shipping();
			$mails = WC()->mailer()->get_emails();
			if ( isset( $mails['WC_Email_New_Order'] ) ) {
				// WooCommerce sends the new order e-mail only once unless a resend is allowed (as its own order action does).
				add_filter( 'woocommerce_new_order_email_allows_resend', '__return_true' );
				$mails['WC_Email_New_Order']->trigger( $order->get_id(), $order, true );
				remove_filter( 'woocommerce_new_order_email_allows_resend', '__return_true' );
			}
			do_action( 'woocommerce_after_resend_order_email', $order, 'new_order' );
		} elseif ( 'regenerate_download_permissions' === $action ) {
			$store = WC_Data_Store::load( 'customer-download' );
			$store->delete_by_order_id( $order->get_id() );
			wc_downloadable_product_permissions( $order->get_id(), true );
		} else {
			do_action( 'woocommerce_order_action_' . $action, $order ); // An action of another plugin, as on the WooCommerce screen.
		}
		MGOMS_Orders_Log::add( 'action', $order->get_id(), array( 'action' => $action, 'label' => $actions[ $action ] ) );
		return $result;
	}

	/* ------------------------------------------------------------------ customer and addresses */

	/**
	 * The customer data of the order for editing: billing and shipping fields, the customer account and whether an undo is possible.
	 *
	 * @return array|WP_Error
	 */
	public static function customer( $id ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$user = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : null;
		return array(
			'id'       => $order->get_id(),
			'billing'  => self::fields( $order, 'billing' ),
			'shipping' => self::fields( $order, 'shipping' ),
			'account'  => $user ? $user->user_email : '',
			'undo'     => (bool) self::before( $order ),
		);
	}

	private static function fields( WC_Order $order, $type ) {
		$out = array();
		foreach ( 'billing' === $type ? self::BILLING : self::SHIPPING as $f ) {
			$getter    = 'get_' . $type . '_' . $f;
			$out[ $f ] = (string) $order->$getter();
		}
		return $out;
	}

	/**
	 * Changes the customer data: preview with $dry_run (the changed fields with before and after), then the change through the
	 * order setters. The values before are kept for one undo. The Log keeps only which fields changed, not the data.
	 *
	 * @param array $data billing => [ field => value ], shipping => [ field => value ], account => e-mail of a shop account or ''.
	 * @return array|WP_Error array( changes => [ field, before, after ], dry_run )
	 */
	public static function update_customer( $id, $data, $dry_run = true ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$data    = is_array( $data ) ? $data : array();
		$changes = array();
		$set     = array();
		foreach ( array( 'billing' => self::BILLING, 'shipping' => self::SHIPPING ) as $type => $list ) {
			$in = is_array( $data[ $type ] ?? null ) ? $data[ $type ] : array();
			foreach ( $list as $f ) {
				if ( ! array_key_exists( $f, $in ) ) {
					continue;
				}
				$value = trim( sanitize_text_field( (string) $in[ $f ] ) );
				if ( 'email' === $f && '' !== $value && ! is_email( $value ) ) {
					return new WP_Error( 'mgoms_orders_bad_email', __( 'This email address is not correct.', 'mg-orders' ) );
				}
				if ( 'country' === $f && '' !== $value ) {
					$value = strtoupper( $value );
					if ( ! isset( WC()->countries->get_countries()[ $value ] ) ) {
						return new WP_Error( 'mgoms_orders_bad_country', __( 'Unknown country.', 'mg-orders' ) );
					}
				}
				$getter = 'get_' . $type . '_' . $f;
				$before = (string) $order->$getter();
				if ( $before !== $value ) {
					$changes[]            = array( 'field' => $type . '_' . $f, 'before' => $before, 'after' => $value );
					$set[ $type . '_' . $f ] = $value;
				}
			}
		}
		if ( array_key_exists( 'account', $data ) ) {
			$email   = trim( sanitize_email( (string) $data['account'] ) );
			$user    = '' !== $email ? get_user_by( 'email', $email ) : null;
			if ( '' !== $email && ! $user ) {
				return new WP_Error( 'mgoms_orders_no_account', __( 'No shop account with this email address.', 'mg-orders' ) );
			}
			$new_id = $user ? (int) $user->ID : 0;
			if ( $new_id !== (int) $order->get_customer_id() ) {
				$old       = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : null;
				$changes[] = array( 'field' => 'customer_user', 'before' => $old ? $old->user_email : '', 'after' => $user ? $user->user_email : '' );
				$set['customer_id'] = $new_id;
			}
		}
		$result = array( 'id' => $order->get_id(), 'number' => (string) $order->get_order_number(), 'changes' => $changes, 'dry_run' => (bool) $dry_run );
		if ( $dry_run || ! $changes ) {
			return $result;
		}
		// Only the changed fields, before and after: the undo gives back only what nobody changed again in the meantime.
		$before = array( 'time' => time(), 'fields' => array() );
		foreach ( $set as $key => $value ) {
			$before['fields'][ $key ] = array( self::value( $order, $key ), (string) $value );
		}
		self::apply( $order, $set );
		$order->update_meta_data( self::CUSTOMER_BEFORE, $before );
		$order->save();
		MGOMS_Orders_Log::add( 'customer', $order->get_id(), array( 'fields' => array_column( $changes, 'field' ) ) );
		return $result;
	}

	/** Values before the last edit, for one undo within a day; older ones are personal data nobody needs any more and are removed. */
	private static function before( WC_Order $order ) {
		$before = $order->get_meta( self::CUSTOMER_BEFORE );
		if ( ! is_array( $before ) ) {
			return null;
		}
		if ( (int) ( $before['time'] ?? 0 ) < time() - DAY_IN_SECONDS || ! is_array( $before['fields'] ?? null ) ) {
			$order->delete_meta_data( self::CUSTOMER_BEFORE );
			$order->save_meta_data();
			return null;
		}
		return $before;
	}

	/** Present value of a customer field (billing_city…, customer_id) as text. */
	private static function value( WC_Order $order, $key ) {
		$getter = 'get_' . $key;
		return is_callable( array( $order, $getter ) ) ? (string) $order->$getter() : '';
	}

	/**
	 * Removes the kept values of edits older than a day (personal data nobody needs any more), at most 100 orders a run.
	 * Called once a day with the Log cleanup.
	 *
	 * @return int Orders cleaned.
	 */
	public static function cleanup() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$done = 0;
		foreach ( (array) wc_get_orders( array( 'limit' => 100, 'type' => 'shop_order', 'status' => 'any', 'meta_key' => self::CUSTOMER_BEFORE, 'meta_compare' => 'EXISTS' ) ) as $order ) { // phpcs:ignore WordPress.DB.SlowDBQuery -- once a day, few orders.
			if ( $order instanceof WC_Order && null === self::before( $order ) ) {
				++$done;
			}
		}
		return $done;
	}

	private static function apply( WC_Order $order, array $set ) {
		foreach ( $set as $key => $value ) {
			$setter = 'set_' . $key;
			if ( is_callable( array( $order, $setter ) ) ) {
				$order->$setter( $value );
			}
		}
	}

	/**
	 * Undoes the last edit of the customer data in MG Orders (once): preview with $dry_run, then only the fields that still
	 * have the value of that edit go back; a field changed again in the meantime (e.g. on the WooCommerce screen) stays.
	 *
	 * @return array|WP_Error array( changes => [ field, before, after ], skipped => [ field ], dry_run )
	 */
	public static function undo_customer( $id, $dry_run = false ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$before = self::before( $order );
		if ( ! $before ) {
			return new WP_Error( 'mgoms_orders_no_undo', __( 'There is nothing to undo.', 'mg-orders' ) );
		}
		$allowed = array( 'customer_id' => true );
		foreach ( self::BILLING as $f ) {
			$allowed[ 'billing_' . $f ] = true;
		}
		foreach ( self::SHIPPING as $f ) {
			$allowed[ 'shipping_' . $f ] = true;
		}
		$set     = array();
		$changes = array();
		$skipped = array();
		foreach ( array_intersect_key( $before['fields'], $allowed ) as $key => $pair ) {
			$now = self::value( $order, $key );
			if ( $now !== (string) ( $pair[1] ?? '' ) ) {
				$skipped[] = $key;
				continue;
			}
			$set[ $key ] = 'customer_id' === $key ? (int) $pair[0] : (string) $pair[0];
			if ( 'customer_id' === $key ) {
				$was = $pair[0] ? get_userdata( (int) $pair[0] ) : null;
				$cur = $now ? get_userdata( (int) $now ) : null;
				$changes[] = array( 'field' => 'customer_user', 'before' => $cur ? $cur->user_email : '', 'after' => $was ? $was->user_email : '' );
			} else {
				$changes[] = array( 'field' => $key, 'before' => $now, 'after' => (string) $pair[0] );
			}
		}
		$result = array( 'id' => $order->get_id(), 'changes' => $changes, 'skipped' => $skipped, 'dry_run' => (bool) $dry_run );
		if ( $dry_run ) {
			return $result;
		}
		self::apply( $order, $set );
		$order->delete_meta_data( self::CUSTOMER_BEFORE );
		$order->save();
		MGOMS_Orders_Log::add( 'customer', $order->get_id(), array( 'undo' => 1, 'fields' => array_column( $changes, 'field' ) ) );
		return $result;
	}

	/* ------------------------------------------------------------------ payment */

	/**
	 * Payment of the order: the transaction ID and, for an order waiting for payment, the link where the customer pays
	 * (the same "Customer payment page" link as on the WooCommerce screen).
	 *
	 * @return array|WP_Error
	 */
	public static function payment( $id ) {
		$order = self::order( $id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		return array(
			'id'             => $order->get_id(),
			'method'         => $order->get_payment_method_title(),
			'transaction_id' => (string) $order->get_transaction_id(),
			'needs_payment'  => $order->needs_payment(),
			'pay_url'        => $order->needs_payment() ? $order->get_checkout_payment_url() : '',
		);
	}
}

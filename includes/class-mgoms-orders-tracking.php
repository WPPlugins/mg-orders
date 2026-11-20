<?php
/**
 * Tracking number entered by hand (no connection with carriers):
 * shown with a tracking link in the "Completed order" e-mail, on the customer's account page and on the order screen.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Tracking {

	/** Order meta key: array( 'carrier', 'label', 'number', 'url' ). */
	const META = '_mgoms_orders_tracking';

	public static function init() {
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email' ), 10, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'account' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'admin' ) );
	}

	/**
	 * Carriers: ID => array( name, tracking link with {number} ). "other" takes a full link entered by hand.
	 * Filter: "mgoms_orders_carriers".
	 */
	public static function carriers() {
		return (array) apply_filters( 'mgoms_orders_carriers', array(
			'inpost'        => array( 'InPost', 'https://inpost.pl/sledzenie-przesylek?number={number}' ),
			'dpd'           => array( 'DPD', 'https://tracktrace.dpd.com.pl/parcelDetails?typ=1&p1={number}' ),
			'dhl'           => array( 'DHL', 'https://www.dhl.com/global-en/home/tracking/tracking-parcel.html?tracking-id={number}' ),
			'gls'           => array( 'GLS', 'https://gls-group.com/track/{number}' ),
			'poczta-polska' => array( 'Poczta Polska', 'https://emonitoring.poczta-polska.pl/?numer={number}' ),
			'orlen'         => array( 'ORLEN Paczka', 'https://www.orlenpaczka.pl/sledz-paczke/?numer={number}' ),
			'ups'           => array( 'UPS', 'https://www.ups.com/track?tracknum={number}' ),
			'fedex'         => array( 'FedEx', 'https://www.fedex.com/fedextrack/?trknbr={number}' ),
			'other'         => array( __( 'Other carrier', 'mg-orders' ), '' ),
		) );
	}

	/** @return array|null */
	public static function get( WC_Order $order ) {
		$t = $order->get_meta( self::META );
		return is_array( $t ) && ! empty( $t['number'] ) ? $t : null;
	}

	public static function set( WC_Order $order, $tracking ) {
		if ( $tracking ) {
			$order->update_meta_data( self::META, $tracking );
		} else {
			$order->delete_meta_data( self::META );
		}
		$order->save();
	}

	/**
	 * Validated tracking data, or null for an empty number (= remove).
	 *
	 * @return array|null|WP_Error
	 */
	public static function build( $carrier, $number, $url = '' ) {
		$number = trim( preg_replace( '/\s+/', '', sanitize_text_field( (string) $number ) ) );
		if ( '' === $number ) {
			return null;
		}
		if ( strlen( $number ) > 64 || ! preg_match( '/^[A-Za-z0-9\-_.\/]+$/', $number ) ) {
			return new WP_Error( 'mgoms_orders_bad_tracking', __( 'The tracking number can contain only letters, digits and - _ . / (up to 64 characters).', 'mg-orders' ) );
		}
		$carriers = self::carriers();
		$carrier  = sanitize_key( (string) $carrier );
		if ( ! isset( $carriers[ $carrier ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_carrier', __( 'Choose the carrier.', 'mg-orders' ) );
		}
		list( $label, $template ) = $carriers[ $carrier ];
		if ( '' !== $template ) {
			$link = str_replace( '{number}', rawurlencode( $number ), $template );
		} else {
			$link = trim( (string) $url );
			if ( '' !== $link && ! wp_http_validate_url( $link ) ) {
				return new WP_Error( 'mgoms_orders_bad_url', __( 'The tracking link must be a full web address (https://…).', 'mg-orders' ) );
			}
		}
		return array(
			'carrier' => $carrier,
			'label'   => (string) $label,
			'number'  => $number,
			'url'     => '' !== $link ? esc_url_raw( $link, array( 'http', 'https' ) ) : '',
		);
	}

	/** HTML block with the carrier, number and link. */
	private static function html( array $t ) {
		$number = $t['url']
			? '<a href="' . esc_url( $t['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $t['number'] ) . '</a>'
			: esc_html( $t['number'] );
		return '<p class="mgoms-orders-tracking"><strong>' . esc_html__( 'Tracking number:', 'mg-orders' ) . '</strong> '
			. esc_html( $t['label'] ) . ' ' . $number . '</p>';
	}

	/** "Completed order" e-mail. */
	public static function email( $order, $sent_to_admin, $plain_text, $email = null ) {
		if ( ! $order instanceof WC_Order || ! $email || 'customer_completed_order' !== $email->id ) {
			return;
		}
		$t = self::get( $order );
		if ( ! $t ) {
			return;
		}
		if ( $plain_text ) {
			echo esc_html__( 'Tracking number:', 'mg-orders' ) . ' ' . esc_html( $t['label'] . ' ' . $t['number'] ) . ( $t['url'] ? "\n" . esc_url( $t['url'] ) : '' ) . "\n\n";
			return;
		}
		echo wp_kses_post( self::html( $t ) );
	}

	/** Order page on the customer's account (and the "thank you" page). */
	public static function account( $order ) {
		$t = $order instanceof WC_Order ? self::get( $order ) : null;
		if ( $t ) {
			echo '<section class="woocommerce-mgoms-orders-tracking"><h2>' . esc_html__( 'Shipment', 'mg-orders' ) . '</h2>' . wp_kses_post( self::html( $t ) ) . '</section>';
		}
	}

	/** Order screen in the admin (read only; edited in the MG Orders quick view). */
	public static function admin( $order ) {
		$t = $order instanceof WC_Order ? self::get( $order ) : null;
		if ( $t ) {
			echo wp_kses_post( self::html( $t ) );
		}
	}
}

<?php
/**
 * Order statuses and status groups.
 *
 * - Own statuses are real WooCommerce order statuses ("wc-mgoms-…"), so they work with HPOS and the posts storage,
 *   show in WooCommerce lists and on the customer's account. They send no e-mails.
 * - WooCommerce statuses keep their names; they get a colour, a group, a place in the order and on the board.
 * - Every setting change is a plain function here (capability checked here), the screen only calls it.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Statuses {

	const OPTION = 'mgoms_orders_statuses';

	/** Settings capability (administrators and shop managers). */
	const CAP = 'manage_woocommerce';

	/** Prefix of own statuses (WooCommerce limits the status to 20 characters with "wc-"). */
	const PREFIX = 'mgoms-';

	const NAME_MAX = 30;

	/** Paid orders (with a payment date) in own statuses go to this status when the plugin is deleted, the others to "on-hold" (see uninstall.php). */
	const FALLBACK = 'processing';

	private static $config = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 9 );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'wc_statuses' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'paid_statuses' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( __CLASS__, 'report_statuses' ) );
		// MG OMS Center connector (1.2+): paid own statuses count as sales in MG OMS Mobile ("Today", statistics) and in channel modules.
		add_filter( 'mgoms_center_mobile_sales_statuses', array( __CLASS__, 'report_statuses' ) );
	}

	/* ------------------------------------------------------------------ defaults */

	private static function default_groups() {
		return array(
			array( 'id' => 'new', 'name' => '' ),
			array( 'id' => 'progress', 'name' => '' ),
			array( 'id' => 'done', 'name' => '' ),
		);
	}

	/** Group names until the shop renames them (translated on display). */
	private static function default_group_name( $id ) {
		$names = array(
			'new'      => __( 'New', 'mg-orders' ),
			'progress' => __( 'In progress', 'mg-orders' ),
			'done'     => __( 'Closed', 'mg-orders' ),
		);
		return $names[ $id ] ?? '';
	}

	/** WooCommerce statuses: group, colour, board. */
	private static function default_rows() {
		return array(
			'pending'    => array( 'new', '#94a3b8', 1 ),
			'on-hold'    => array( 'new', '#d97706', 1 ),
			'processing' => array( 'progress', '#0e7490', 1 ),
			'completed'  => array( 'done', '#16a34a', 1 ),
			'cancelled'  => array( 'done', '#dc2626', 0 ),
			'refunded'   => array( 'done', '#64748b', 0 ),
			'failed'     => array( 'done', '#991b1b', 0 ),
		);
	}

	/* ------------------------------------------------------------------ configuration */

	/**
	 * The whole configuration:
	 * groups: list of { id, name } in display order;
	 * statuses: list of { slug, group, color, board, custom, name, paid } in display order.
	 * Statuses registered by other plugins are added at the end (no group, not on the board).
	 */
	public static function config() {
		if ( null !== self::$config ) {
			return self::$config;
		}
		$saved  = get_option( self::OPTION, array() );
		$groups = ! empty( $saved['groups'] ) && is_array( $saved['groups'] ) ? $saved['groups'] : self::default_groups();
		$rows   = ! empty( $saved['statuses'] ) && is_array( $saved['statuses'] ) ? $saved['statuses'] : array();
		if ( ! $rows ) {
			foreach ( self::default_rows() as $slug => $d ) {
				$rows[] = array( 'slug' => $slug, 'group' => $d[0], 'color' => $d[1], 'board' => $d[2], 'custom' => 0, 'name' => '', 'paid' => 0 );
			}
		}
		$out = array();
		foreach ( $rows as $row ) {
			$row = self::clean_row( (array) $row );
			if ( '' !== $row['slug'] && ! isset( $out[ $row['slug'] ] ) ) {
				$out[ $row['slug'] ] = $row;
			}
		}
		self::$config = array( 'groups' => array_values( $groups ), 'statuses' => $out );
		return self::$config;
	}

	private static function clean_row( array $row ) {
		$color = sanitize_hex_color( $row['color'] ?? '' );
		return array(
			'slug'   => sanitize_key( $row['slug'] ?? '' ),
			'group'  => sanitize_key( $row['group'] ?? '' ),
			'color'  => $color ? $color : '#94a3b8',
			'board'  => empty( $row['board'] ) ? 0 : 1,
			'custom' => empty( $row['custom'] ) ? 0 : 1,
			'name'   => mb_substr( sanitize_text_field( $row['name'] ?? '' ), 0, self::NAME_MAX ),
			'paid'   => empty( $row['paid'] ) ? 0 : 1,
		);
	}

	private static function save( array $config ) {
		update_option(
			self::OPTION,
			array(
				'groups'   => array_values( $config['groups'] ),
				'statuses' => array_values( $config['statuses'] ),
			),
			true
		);
		self::$config = null;
	}

	/** Own statuses: slug => row. */
	public static function custom() {
		return array_filter( self::config()['statuses'], function ( $r ) {
			return $r['custom'];
		} );
	}

	/** Groups with display names: id => name. */
	public static function groups() {
		$out = array();
		foreach ( self::config()['groups'] as $g ) {
			$id         = sanitize_key( $g['id'] ?? '' );
			$name       = trim( (string) ( $g['name'] ?? '' ) );
			$out[ $id ] = '' !== $name ? $name : self::default_group_name( $id );
		}
		return $out;
	}

	/**
	 * All order statuses in display order: slug => { label, color, group, board, custom, paid }.
	 * Includes statuses of WooCommerce and of other plugins (wc_get_order_statuses()).
	 */
	public static function all() {
		$labels = MGOMS_Orders_Service::statuses();
		$conf   = self::config()['statuses'];
		$out    = array();
		foreach ( $conf as $slug => $row ) {
			if ( isset( $labels[ $slug ] ) ) {
				$out[ $slug ] = array( 'label' => $labels[ $slug ] ) + $row;
			}
		}
		foreach ( $labels as $slug => $label ) {
			if ( ! isset( $out[ $slug ] ) ) {
				$out[ $slug ] = array( 'label' => $label ) + self::clean_row( array( 'slug' => $slug ) );
			}
		}
		return $out;
	}

	/** Statuses in board order (only the ones marked "on the board"). */
	public static function board() {
		return array_keys( array_filter( self::all(), function ( $r ) {
			return $r['board'];
		} ) );
	}

	public static function color( $slug ) {
		$all = self::all();
		return $all[ $slug ]['color'] ?? '#94a3b8';
	}

	/**
	 * Left panel: groups in order with their statuses and order counts.
	 * Statuses without a known group go to "Other" at the end.
	 *
	 * @return array[] { id, name, statuses: [ slug, label, color, count ] }
	 */
	public static function panel() {
		$groups = self::groups();
		$out    = array();
		foreach ( $groups as $id => $name ) {
			$out[ $id ] = array( 'id' => $id, 'name' => $name, 'statuses' => array() );
		}
		$other = array( 'id' => '', 'name' => __( 'Other', 'mg-orders' ), 'statuses' => array() );
		foreach ( self::all() as $slug => $row ) {
			$item = array( 'slug' => $slug, 'label' => $row['label'], 'color' => $row['color'], 'count' => self::count( $slug ) );
			if ( isset( $out[ $row['group'] ] ) ) {
				$out[ $row['group'] ]['statuses'][] = $item;
			} else {
				$other['statuses'][] = $item;
			}
		}
		if ( $other['statuses'] ) {
			$out[''] = $other;
		}
		return array_values( $out );
	}

	/** Orders in a status (a fresh count: deleting a status relies on it). */
	public static function count( $slug ) {
		$res = wc_get_orders( array( 'status' => array( 'wc-' . sanitize_key( $slug ) ), 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) );
		return is_object( $res ) ? (int) $res->total : 0;
	}

	/* ------------------------------------------------------------------ WooCommerce hooks */

	public static function register() {
		foreach ( self::custom() as $slug => $row ) {
			$name = $row['name'];
			register_post_status(
				'wc-' . $slug,
				array(
					'label'                     => $name,
					'public'                    => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					// Same shape as _n_noop(); the name is the shop's own text, so it is not translated.
					'label_count'               => array(
						0          => $name . ' <span class="count">(%s)</span>',
						1          => $name . ' <span class="count">(%s)</span>',
						'singular' => $name . ' <span class="count">(%s)</span>',
						'plural'   => $name . ' <span class="count">(%s)</span>',
						'context'  => null,
						'domain'   => null,
					),
				)
			);
		}
	}

	/** Own statuses go right after "Processing" in WooCommerce lists. */
	public static function wc_statuses( $statuses ) {
		$custom = self::custom();
		if ( ! $custom ) {
			return $statuses;
		}
		$add = array();
		foreach ( $custom as $slug => $row ) {
			$add[ 'wc-' . $slug ] = $row['name'];
		}
		$out = array();
		foreach ( $statuses as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'wc-processing' === $key ) {
				$out += $add;
				$add  = array();
			}
		}
		return $out + $add;
	}

	public static function paid_statuses( $statuses ) {
		foreach ( self::custom() as $slug => $row ) {
			if ( $row['paid'] ) {
				$statuses[] = $slug;
			}
		}
		return array_values( array_unique( $statuses ) );
	}

	public static function report_statuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		return self::paid_statuses( $statuses );
	}

	/* ------------------------------------------------------------------ actions (settings) */

	/** @return true|WP_Error */
	public static function check_cap() {
		if ( current_user_can( self::CAP ) ) {
			return true;
		}
		return new WP_Error( 'mgoms_orders_forbidden', __( 'You are not allowed to change the order statuses.', 'mg-orders' ) );
	}

	/**
	 * Replaces the whole configuration at once (loading a backup, undo). Values are cleaned here.
	 *
	 * @param array $config { groups: [ { id, name } ], statuses: [ row ] }.
	 * @return true|WP_Error
	 */
	public static function write( array $config ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$groups = array();
		foreach ( (array) ( $config['groups'] ?? array() ) as $g ) {
			$id = sanitize_key( $g['id'] ?? '' );
			if ( '' !== $id ) {
				$groups[ $id ] = array( 'id' => $id, 'name' => mb_substr( trim( sanitize_text_field( $g['name'] ?? '' ) ), 0, self::NAME_MAX ) );
			}
		}
		$rows = array();
		foreach ( (array) ( $config['statuses'] ?? array() ) as $row ) {
			$row = self::clean_row( (array) $row );
			if ( '' !== $row['slug'] && ( ! $row['custom'] || '' !== $row['name'] ) ) {
				$rows[ $row['slug'] ] = $row;
			}
		}
		self::save( array( 'groups' => array_values( $groups ), 'statuses' => $rows ) );
		self::register();
		return true;
	}

	/** Display name of a group as stored (empty = the translated default name). */
	public static function group_name( $id ) {
		$groups = self::groups();
		return $groups[ $id ] ?? '';
	}

	/**
	 * A free slug for a new own status.
	 *
	 * @param string   $name  Status name.
	 * @param string[] $taken Slugs that will be taken too (a backup being loaded).
	 */
	public static function free_slug( $name, array $taken = array() ) {
		return self::new_slug( $name, $taken );
	}

	/** A free slug for a new status, made from its name ("mgoms-" + up to 11 characters). */
	private static function new_slug( $name, array $taken = array() ) {
		$base = substr( sanitize_title( remove_accents( $name ) ), 0, 11 );
		$base = trim( $base, '-' );
		if ( '' === $base ) {
			$base = 'status';
		}
		$labels = MGOMS_Orders_Service::statuses();
		$slug   = self::PREFIX . $base;
		$taken  = array_flip( $taken );
		for ( $i = 2; isset( $labels[ $slug ] ) || isset( self::config()['statuses'][ $slug ] ) || isset( $taken[ $slug ] ); $i++ ) {
			$slug = self::PREFIX . substr( $base, 0, 11 - strlen( (string) $i ) - 1 ) . '-' . $i;
		}
		return $slug;
	}

	/**
	 * Adds an own status or changes any status.
	 *
	 * @param array $data slug (empty = new own status), name (own statuses only), color, group, board, paid (own only).
	 * @param bool  $dry_run Only check and return what would be saved.
	 * @return array|WP_Error { slug, before, after }
	 */
	public static function save_status( array $data, $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$config = self::config();
		$slug   = sanitize_key( $data['slug'] ?? '' );
		$groups = self::groups();
		$group  = sanitize_key( $data['group'] ?? '' );
		if ( '' !== $group && ! isset( $groups[ $group ] ) ) {
			return new WP_Error( 'mgoms_orders_bad_group', __( 'This status group does not exist.', 'mg-orders' ) );
		}
		if ( '' === $slug ) {
			$name = trim( sanitize_text_field( $data['name'] ?? '' ) );
			if ( '' === $name ) {
				return new WP_Error( 'mgoms_orders_no_name', __( 'Give the status a name.', 'mg-orders' ) );
			}
			$before = null;
			$row    = self::clean_row( array(
				'slug'   => self::new_slug( $name ),
				'custom' => 1,
				'name'   => $name,
				'group'  => $group,
				'color'  => $data['color'] ?? '',
				'board'  => ! empty( $data['board'] ),
				'paid'   => ! empty( $data['paid'] ),
			) );
		} else {
			$all = self::all();
			if ( ! isset( $all[ $slug ] ) ) {
				return new WP_Error( 'mgoms_orders_bad_status', __( 'Unknown order status.', 'mg-orders' ) );
			}
			$before = $all[ $slug ];
			unset( $before['label'] );
			$row          = $before;
			$row['group'] = $group;
			$row['board'] = empty( $data['board'] ) ? 0 : 1;
			if ( isset( $data['color'] ) && sanitize_hex_color( $data['color'] ) ) {
				$row['color'] = sanitize_hex_color( $data['color'] );
			}
			if ( $row['custom'] ) {
				$name = trim( sanitize_text_field( $data['name'] ?? $row['name'] ) );
				if ( '' === $name ) {
					return new WP_Error( 'mgoms_orders_no_name', __( 'Give the status a name.', 'mg-orders' ) );
				}
				$row['name'] = mb_substr( $name, 0, self::NAME_MAX );
				$row['paid'] = empty( $data['paid'] ) ? 0 : 1;
			}
			$row = self::clean_row( $row );
		}
		$result = array( 'slug' => $row['slug'], 'before' => $before, 'after' => $row );
		if ( $dry_run ) {
			return $result;
		}
		// Keep the order of all known statuses (also those of other plugins) when saving.
		$rows = array();
		foreach ( self::all() as $s => $r ) {
			unset( $r['label'] );
			$rows[ $s ] = $r;
		}
		$rows[ $row['slug'] ] = $row;
		$config['statuses']   = $rows;
		self::save( $config );
		do_action( 'mgoms_orders_status_saved', $row, $before );
		return $result;
	}

	/**
	 * Deletes an own status. Only when no order has it (move the orders first).
	 *
	 * @return array|WP_Error { slug, deleted }
	 */
	public static function delete_status( $slug, $dry_run = false ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$slug   = sanitize_key( $slug );
		$custom = self::custom();
		if ( ! isset( $custom[ $slug ] ) ) {
			return new WP_Error( 'mgoms_orders_not_custom', __( 'Only your own statuses can be deleted. WooCommerce statuses stay.', 'mg-orders' ) );
		}
		$count = self::count( $slug );
		if ( $count ) {
			return new WP_Error(
				'mgoms_orders_status_used',
				/* translators: 1: status name, 2: number of orders */
				sprintf( _n( '“%1$s” still has %2$d order. Move it to another status first.', '“%1$s” still has %2$d orders. Move them to another status first.', $count, 'mg-orders' ), $custom[ $slug ]['name'], $count )
			);
		}
		if ( $dry_run ) {
			return array( 'slug' => $slug, 'deleted' => false );
		}
		$config = self::config();
		unset( $config['statuses'][ $slug ] );
		self::save( $config );
		do_action( 'mgoms_orders_status_deleted', $slug );
		return array( 'slug' => $slug, 'deleted' => true );
	}

	/**
	 * Moves a status one place up or down (order on the board and in the panel).
	 *
	 * @param int $dir -1 up, 1 down.
	 */
	public static function move_status( $slug, $dir ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$rows = array();
		foreach ( self::all() as $s => $r ) {
			unset( $r['label'] );
			$rows[] = $r;
		}
		$keys = array_column( $rows, 'slug' );
		$i    = array_search( sanitize_key( $slug ), $keys, true );
		if ( false === $i ) {
			return new WP_Error( 'mgoms_orders_bad_status', __( 'Unknown order status.', 'mg-orders' ) );
		}
		$j = $i + ( $dir < 0 ? -1 : 1 );
		if ( $j >= 0 && $j < count( $rows ) ) {
			$tmp        = $rows[ $i ];
			$rows[ $i ] = $rows[ $j ];
			$rows[ $j ] = $tmp;
			$config             = self::config();
			$config['statuses'] = array_column( $rows, null, 'slug' );
			self::save( $config );
		}
		return true;
	}

	/**
	 * Adds a group (empty id) or renames one.
	 *
	 * @return array|WP_Error { id, name }
	 */
	public static function save_group( $id, $name ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$name   = mb_substr( trim( sanitize_text_field( $name ) ), 0, self::NAME_MAX );
		$config = self::config();
		$id     = sanitize_key( $id );
		if ( '' === $id ) {
			if ( '' === $name ) {
				return new WP_Error( 'mgoms_orders_no_name', __( 'Give the group a name.', 'mg-orders' ) );
			}
			$id = 'g' . substr( md5( $name . microtime() ), 0, 8 );
			$config['groups'][] = array( 'id' => $id, 'name' => $name );
		} else {
			$found = false;
			foreach ( $config['groups'] as &$g ) {
				if ( $g['id'] === $id ) {
					$g['name'] = $name; // Empty name of a default group brings back its default name.
					$found     = true;
				}
			}
			unset( $g );
			if ( ! $found ) {
				return new WP_Error( 'mgoms_orders_bad_group', __( 'This status group does not exist.', 'mg-orders' ) );
			}
			if ( '' === $name && '' === self::default_group_name( $id ) ) {
				return new WP_Error( 'mgoms_orders_no_name', __( 'Give the group a name.', 'mg-orders' ) );
			}
		}
		self::save( $config );
		return array( 'id' => $id, 'name' => $name );
	}

	/** Deletes an empty group. */
	public static function delete_group( $id ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$id = sanitize_key( $id );
		foreach ( self::all() as $row ) {
			if ( $row['group'] === $id ) {
				return new WP_Error( 'mgoms_orders_group_used', __( 'The group still has statuses. Move them to another group first.', 'mg-orders' ) );
			}
		}
		$config           = self::config();
		$config['groups'] = array_values( array_filter( $config['groups'], function ( $g ) use ( $id ) {
			return $g['id'] !== $id;
		} ) );
		self::save( $config );
		return true;
	}

	public static function move_group( $id, $dir ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$config = self::config();
		$keys   = array_column( $config['groups'], 'id' );
		$i      = array_search( sanitize_key( $id ), $keys, true );
		if ( false === $i ) {
			return new WP_Error( 'mgoms_orders_bad_group', __( 'This status group does not exist.', 'mg-orders' ) );
		}
		$j = $i + ( $dir < 0 ? -1 : 1 );
		if ( $j >= 0 && $j < count( $config['groups'] ) ) {
			$tmp                    = $config['groups'][ $i ];
			$config['groups'][ $i ] = $config['groups'][ $j ];
			$config['groups'][ $j ] = $tmp;
			self::save( $config );
		}
		return true;
	}
}

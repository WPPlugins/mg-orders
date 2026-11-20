<?php
/**
 * Backup & transfer of the MG Orders settings (MG family format "mg-kopia").
 *
 * - Parts: "statusy" (status groups, own statuses and the settings of the other statuses) and "reguly" (automation rules).
 * - Not in the file: orders, customers, notes, tracking numbers, the operations log (data of the shop, not settings).
 * - Loading always has a preview first; before saving, an automatic backup and the previous settings are kept,
 *   so the last load can be undone with one button.
 * - The file is data: only json_decode, every value is cleaned by the same functions as the screens use.
 * - Automatic backups: once a day (only when something changed) and before every load, in a protected folder in uploads,
 *   the last KEEP files.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Backup {

	const FORMAT         = 'mg-kopia';
	const FORMAT_VERSION = 1;
	const MODULE         = 'mg-orders';
	const MAX_SIZE       = 1048576; // 1 MB: settings only.
	const MAX_ROWS       = 500;
	const KEEP           = 14;
	const UNDO           = 'mgoms_orders_backup_undo';
	const KEY            = 'mgoms_orders_backup_key';
	const LAST           = 'mgoms_orders_backup_last';
	const HASH           = 'mgoms_orders_backup_hash';
	const DAILY_HOOK     = 'mgoms_orders_backup_daily';
	/** MG family foundation, rule 10: "yes" = deleting the plugin also deletes its data (uninstall.php). By default the data stays. */
	const UNINSTALL      = 'mgoms_orders_uninstall_data';

	public static function init() {
		add_action( self::DAILY_HOOK, array( __CLASS__, 'daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:20' ), 'daily', self::DAILY_HOOK );
		}
	}

	/** Parts of a backup: key => label. */
	public static function parts() {
		return array(
			'statusy' => __( 'Order statuses and groups', 'mg-orders' ),
			'reguly'  => __( 'Automation rules', 'mg-orders' ),
		);
	}

	/** @return true|WP_Error */
	public static function check_cap() {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return new WP_Error( 'mgoms_orders_forbidden', __( 'You are not allowed to back up or load the MG Orders settings.', 'mg-orders' ) );
	}

	/* ------------------------------------------------------------------ deleting the plugin */

	/** Whether deleting the plugin also deletes its data (box “Also delete the data when the plugin is deleted”). */
	public static function delete_on_uninstall() {
		return 'yes' === get_option( self::UNINSTALL, 'no' );
	}

	/**
	 * Saves the box “Also delete the data when the plugin is deleted”. Only an administrator decides about it.
	 *
	 * @return true|WP_Error
	 */
	public static function set_delete_on_uninstall( $on ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'mgoms_orders_forbidden', __( 'Only an administrator can change what happens when the plugin is deleted.', 'mg-orders' ) );
		}
		$on = (bool) $on;
		if ( self::delete_on_uninstall() !== $on ) {
			update_option( self::UNINSTALL, $on ? 'yes' : 'no', false );
			MGOMS_Orders_Log::add( 'settings', 0, array( 'what' => $on ? 'uninstall_delete' : 'uninstall_keep' ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ export */

	/**
	 * The backup as an array (ready for JSON).
	 *
	 * @param string[] $parts Parts to include (empty = all).
	 */
	public static function export( array $parts = array() ) {
		$parts = $parts ? array_values( array_intersect( array_keys( self::parts() ), $parts ) ) : array_keys( self::parts() );
		$data  = array(
			'format'         => self::FORMAT,
			'wersja_formatu' => self::FORMAT_VERSION,
			'modul'          => self::MODULE,
			'wersja_modulu'  => MGOMS_ORDERS_RELEASE,
			'utworzono'      => gmdate( 'c' ),
			'waluta'         => get_woocommerce_currency(),
			'czesci'         => array(),
		);
		if ( in_array( 'statusy', $parts, true ) ) {
			$conf                       = MGOMS_Orders_Statuses::config();
			$data['czesci']['statusy']  = array(
				'grupy'   => array_values( array_map( function ( $g ) {
					return array( 'id' => (string) $g['id'], 'name' => (string) ( $g['name'] ?? '' ) );
				}, $conf['groups'] ) ),
				'statusy' => array_values( array_map( function ( $r ) {
					return array(
						'slug'   => $r['slug'],
						'custom' => $r['custom'],
						'name'   => $r['custom'] ? $r['name'] : MGOMS_Orders_Service::status_label( $r['slug'] ),
						'group'  => $r['group'],
						'color'  => $r['color'],
						'board'  => $r['board'],
						'paid'   => $r['paid'],
					);
				}, array_map( function ( $r ) {
					unset( $r['label'] );
					return $r;
				}, MGOMS_Orders_Statuses::all() ) ) ),
			);
		}
		if ( in_array( 'reguly', $parts, true ) ) {
			$data['czesci']['reguly'] = array_values( array_map( function ( $r ) {
				unset( $r['id'], $r['since'] ); // "since" belongs to this shop: a loaded rule counts from the load.
				return $r;
			}, MGOMS_Orders_Rules::rules() ) );
		}
		return $data;
	}

	public static function to_json( array $data ) {
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public static function file_name() {
		return self::MODULE . '-kopia-' . wp_date( 'Y-m-d' ) . '.json';
	}

	/* ------------------------------------------------------------------ reading a file */

	/** @return array|WP_Error */
	public static function read_text( $text ) {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'The file is empty.', 'mg-orders' ) );
		}
		if ( strlen( $text ) > self::MAX_SIZE ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'The file is too big (more than 1 MB).', 'mg-orders' ) );
		}
		$data = json_decode( $text, true, 32 );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'This is not a valid MG backup file (damaged or a different file).', 'mg-orders' ) );
		}
		return self::check( $data );
	}

	/** Checks the header and keeps only known parts. Values are cleaned during the import. */
	public static function check( $data ) {
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'This is not a valid MG backup file (damaged or a different file).', 'mg-orders' ) );
		}
		if ( self::MODULE !== ( $data['modul'] ?? '' ) ) {
			/* translators: %s: module name from the file */
			return new WP_Error( 'mgoms_orders_backup', sprintf( __( 'This backup belongs to another MG module (%s). Load it in that module.', 'mg-orders' ), sanitize_text_field( (string) ( $data['modul'] ?? '' ) ) ) );
		}
		$version = (int) ( $data['wersja_formatu'] ?? 0 );
		if ( $version > self::FORMAT_VERSION ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'This backup was made by a newer version of MG Orders. Update the plugin first, then load the file again.', 'mg-orders' ) );
		}
		if ( $version < 1 || ! isset( $data['czesci'] ) || ! is_array( $data['czesci'] ) ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'This is not a valid MG backup file (damaged or a different file).', 'mg-orders' ) );
		}
		$parts = array_intersect_key( $data['czesci'], self::parts() );
		if ( ! $parts ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'The file has no MG Orders settings to load.', 'mg-orders' ) );
		}
		$rows = count( (array) ( $parts['reguly'] ?? array() ) ) + count( (array) ( $parts['statusy']['statusy'] ?? array() ) ) + count( (array) ( $parts['statusy']['grupy'] ?? array() ) );
		if ( $rows > self::MAX_ROWS ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'The file has too many rows for a settings backup.', 'mg-orders' ) );
		}
		return array(
			'wersja_modulu' => sanitize_text_field( (string) ( $data['wersja_modulu'] ?? '' ) ),
			'utworzono'     => sanitize_text_field( (string) ( $data['utworzono'] ?? '' ) ),
			'waluta'        => strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $data['waluta'] ?? '' ) ) ),
			'czesci'        => $parts,
		);
	}

	/* ------------------------------------------------------------------ import */

	/**
	 * Loads a backup. With $preview nothing is saved.
	 *
	 * @param array|WP_Error $data    Result of read_text() / check(), or a raw array.
	 * @param bool           $preview True: only the report.
	 * @param array          $opts    parts: string[] (empty = all in the file); rules_mode: merge|replace;
	 *                                rules_on: true turns the loaded rules on right away (default: they come in off).
	 * @return array|WP_Error Report: { notes[], statusy: { added[], changed[], same, missing[] }, reguly: { added[], replaced[], removed[], off[] } }
	 */
	public static function import( $data, $preview = true, array $opts = array() ) {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		if ( ! is_wp_error( $data ) && ! isset( $data['czesci'] ) ) {
			$data = self::check( $data );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$in_file = array_keys( $data['czesci'] );
		$parts   = ! empty( $opts['parts'] ) ? array_values( array_intersect( (array) $opts['parts'], $in_file ) ) : $in_file;
		if ( ! $parts ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'Choose at least one part to load.', 'mg-orders' ) );
		}
		$mode = 'replace' === ( $opts['rules_mode'] ?? '' ) ? 'replace' : 'merge';
		$on   = ! empty( $opts['rules_on'] );

		$report = array( 'notes' => array() );
		$shop   = get_woocommerce_currency();
		if ( in_array( 'reguly', $parts, true ) && '' !== $data['waluta'] && $data['waluta'] !== $shop ) {
			/* translators: 1: currency in the file, 2: currency of the shop */
			$report['notes'][] = sprintf( __( 'The amounts in the rules (“Total from / up to”) were set in %1$s; this shop uses %2$s. Amounts are not converted: check them.', 'mg-orders' ), $data['waluta'], $shop );
		}

		// Statuses first: rules point to them.
		$map    = array(); // Status slug in the file => slug in this shop.
		$extra  = array(); // Statuses that the import will add (for checking rules in the preview).
		$config = null;
		$gone   = array(); // Status slugs of the file that mean another status (or none) in this shop.
		if ( in_array( 'statusy', $parts, true ) ) {
			list( $config, $report['statusy'], $map, $extra ) = self::plan_statuses( (array) $data['czesci']['statusy'] );
		} elseif ( isset( $data['czesci']['statusy'] ) ) {
			list( $map, $gone ) = self::match_statuses( (array) $data['czesci']['statusy'] );
		}
		$rules = null;
		if ( in_array( 'reguly', $parts, true ) ) {
			list( $rules, $report['reguly'] ) = self::plan_rules( (array) $data['czesci']['reguly'], $map, $extra, $mode, $on, $gone );
		}
		if ( $preview ) {
			return $report;
		}

		$undo = array(
			'time'     => time(),
			'user'     => get_current_user_id(),
			'backup'   => self::save_auto( 'przed-wczytaniem' ),
			'statuses' => get_option( MGOMS_Orders_Statuses::OPTION, null ),
			'rules'    => get_option( MGOMS_Orders_Rules::OPTION, null ),
			'turn_on'  => $rules ? $report['reguly']['to_turn_on'] : array(),
		);
		update_option( self::UNDO, $undo, false );
		if ( null !== $config ) {
			$ok = MGOMS_Orders_Statuses::write( $config );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		if ( null !== $rules ) {
			$ok = MGOMS_Orders_Rules::write( $rules );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		MGOMS_Orders_Log::add( 'settings', 0, array(
			'what'     => 'backup_loaded',
			'statuses' => isset( $report['statusy'] ) ? count( $report['statusy']['added'] ) + count( $report['statusy']['changed'] ) : 0,
			'rules'    => isset( $report['reguly'] ) ? count( $report['reguly']['added'] ) + count( $report['reguly']['replaced'] ) : 0,
		) );
		do_action( 'mgoms_orders_backup_loaded', $report );
		return $report;
	}

	/** For the MG OMS Center dashboard ('backup' entry): import( $data, $preview ). */
	public static function import_for_dashboard( $data, $preview = true ) {
		return self::import( $data, (bool) $preview );
	}

	/**
	 * The statuses configuration after the import (merged: nothing in the shop is deleted).
	 *
	 * @return array { config, report, map, extra }
	 */
	private static function plan_statuses( array $part ) {
		$conf      = MGOMS_Orders_Statuses::config();
		$groups    = array();
		foreach ( $conf['groups'] as $g ) {
			$groups[ $g['id'] ] = array( 'id' => $g['id'], 'name' => (string) ( $g['name'] ?? '' ) );
		}
		$names     = MGOMS_Orders_Statuses::groups(); // Shown names (default groups translated).
		$gmap      = array();
		$report    = array( 'added' => array(), 'changed' => array(), 'same' => 0, 'missing' => array() );
		foreach ( array_slice( (array) ( $part['grupy'] ?? array() ), 0, self::MAX_ROWS ) as $g ) {
			$id   = sanitize_key( $g['id'] ?? '' );
			$name = mb_substr( trim( sanitize_text_field( (string) ( $g['name'] ?? '' ) ) ), 0, MGOMS_Orders_Statuses::NAME_MAX );
			if ( '' === $id ) {
				continue;
			}
			if ( isset( $groups[ $id ] ) ) {
				$gmap[ $id ] = $id;
				if ( '' !== $name && $groups[ $id ]['name'] !== $name ) {
					/* translators: 1: old group name, 2: new group name */
					$report['changed'][]    = sprintf( __( 'Group “%1$s” → “%2$s”', 'mg-orders' ), $names[ $id ] ?? $id, $name );
					$groups[ $id ]['name'] = $name;
				}
				continue;
			}
			$same_name = array_search( $name, $names, true );
			if ( '' !== $name && false !== $same_name ) {
				$gmap[ $id ] = $same_name;
				continue;
			}
			if ( '' === $name ) {
				continue; // A default group the shop has deleted: its statuses go to "Other".
			}
			$gmap[ $id ]   = $id;
			$groups[ $id ] = array( 'id' => $id, 'name' => $name );
			/* translators: %s: group name */
			$report['added'][] = sprintf( __( 'Group “%s”', 'mg-orders' ), $name );
		}

		$labels = MGOMS_Orders_Service::statuses();
		$rows   = array();
		foreach ( MGOMS_Orders_Statuses::all() as $slug => $r ) {
			unset( $r['label'] );
			$rows[ $slug ] = $r;
		}
		$custom_names = array();
		foreach ( $rows as $slug => $r ) {
			if ( $r['custom'] ) {
				$custom_names[ mb_strtolower( $r['name'] ) ] = $slug;
			}
		}
		$map   = array();
		$extra = array();
		$order = array();
		foreach ( array_slice( (array) ( $part['statusy'] ?? array() ), 0, self::MAX_ROWS ) as $in ) {
			$slug   = sanitize_key( $in['slug'] ?? '' );
			$name   = mb_substr( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ), 0, MGOMS_Orders_Statuses::NAME_MAX );
			$custom = ! empty( $in['custom'] );
			if ( '' === $slug ) {
				continue;
			}
			$group = sanitize_key( $in['group'] ?? '' );
			$group = '' === $group ? '' : ( $gmap[ $group ] ?? ( isset( $groups[ $group ] ) ? $group : '' ) );
			$color = sanitize_hex_color( (string) ( $in['color'] ?? '' ) );
			$new   = array(
				'group' => $group,
				'color' => $color ? $color : '#94a3b8',
				'board' => empty( $in['board'] ) ? 0 : 1,
			);
			if ( ! $custom ) {
				// WooCommerce or another plugin: only the settings, when the status exists here.
				if ( ! isset( $labels[ $slug ] ) ) {
					$report['missing'][] = '' !== $name ? $name : $slug;
					continue;
				}
				$map[ $slug ] = $slug;
				$order[]      = $slug;
				self::merge_row( $rows, $slug, $new, $report, $labels[ $slug ] );
				continue;
			}
			if ( '' === $name ) {
				continue;
			}
			$new['paid'] = empty( $in['paid'] ) ? 0 : 1;
			$new['name'] = $name;
			if ( isset( $rows[ $slug ] ) && $rows[ $slug ]['custom'] && mb_strtolower( $rows[ $slug ]['name'] ) === mb_strtolower( $name ) ) {
				$target = $slug;
			} elseif ( isset( $custom_names[ mb_strtolower( $name ) ] ) ) {
				$target = $custom_names[ mb_strtolower( $name ) ];
			} else {
				$target = isset( $labels[ $slug ] ) || isset( $rows[ $slug ] ) || 0 !== strpos( $slug, MGOMS_Orders_Statuses::PREFIX )
					? MGOMS_Orders_Statuses::free_slug( $name, array_keys( $rows ) )
					: $slug;
				$rows[ $target ] = array( 'slug' => $target, 'custom' => 1, 'name' => $name ) + $new;
				$custom_names[ mb_strtolower( $name ) ] = $target;
				$extra[]                                = $target;
				/* translators: %s: status name */
				$report['added'][] = sprintf( __( 'Status “%s”', 'mg-orders' ), $name );
				$map[ $slug ]      = $target;
				$order[]           = $target;
				continue;
			}
			$map[ $slug ] = $target;
			$order[]      = $target;
			self::merge_row( $rows, $target, $new, $report, $rows[ $target ]['name'] );
		}
		// The order from the file first, then the statuses the file does not know (they keep their place among themselves).
		$sorted = array();
		foreach ( array_unique( $order ) as $slug ) {
			$sorted[ $slug ] = $rows[ $slug ];
		}
		$sorted += $rows;
		return array( array( 'groups' => array_values( $groups ), 'statuses' => array_values( $sorted ) ), $report, $map, $extra );
	}

	/**
	 * Only rules are loaded: own statuses of the file are found here by name, nothing is added.
	 *
	 * @return array { map: file slug => slug here, gone: file slugs without a status of that name here }
	 */
	private static function match_statuses( array $part ) {
		$by_name = array();
		foreach ( MGOMS_Orders_Statuses::custom() as $slug => $r ) {
			$by_name[ mb_strtolower( $r['name'] ) ] = $slug;
		}
		$map  = array();
		$gone = array();
		foreach ( array_slice( (array) ( $part['statusy'] ?? array() ), 0, self::MAX_ROWS ) as $in ) {
			$slug = sanitize_key( $in['slug'] ?? '' );
			$name = mb_strtolower( trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) ) );
			if ( '' === $slug || empty( $in['custom'] ) ) {
				continue;
			}
			if ( isset( $by_name[ $name ] ) ) {
				$map[ $slug ] = $by_name[ $name ];
			} else {
				$gone[] = $slug;
			}
		}
		return array( $map, $gone );
	}

	private static function merge_row( array &$rows, $slug, array $new, array &$report, $label ) {
		$before = $rows[ $slug ];
		$after  = array_merge( $before, $new );
		if ( $after == $before ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same keys, int/string values.
			$report['same']++;
			return;
		}
		$rows[ $slug ] = $after;
		/* translators: %s: status name */
		$report['changed'][] = sprintf( __( 'Status “%s”', 'mg-orders' ), $label );
	}

	/**
	 * The rules after the import.
	 *
	 * @return array { rules, report }
	 */
	private static function plan_rules( array $part, array $map, array $extra, $mode, $on, array $gone = array() ) {
		$current = 'replace' === $mode ? array() : MGOMS_Orders_Rules::rules();
		$by_name = array();
		foreach ( $current as $id => $r ) {
			$by_name[ mb_strtolower( $r['name'] ) ] = $id;
		}
		$shipping = array_keys( WC()->shipping()->get_shipping_methods() );
		$payment  = array_keys( WC()->payment_gateways()->payment_gateways() );
		$labels   = MGOMS_Orders_Service::statuses();
		$report   = array( 'added' => array(), 'replaced' => array(), 'removed' => array(), 'off' => array(), 'to_turn_on' => array() );
		if ( 'replace' === $mode ) {
			foreach ( MGOMS_Orders_Rules::rules() as $r ) {
				$report['removed'][] = $r['name'];
			}
		}
		foreach ( array_slice( $part, 0, self::MAX_ROWS ) as $in ) {
			if ( ! is_array( $in ) ) {
				continue;
			}
			$in['id'] = '';
			foreach ( array( 'status', 'set_status' ) as $key ) {
				$s = sanitize_key( $in[ $key ] ?? '' );
				if ( '' !== $s && isset( $map[ $s ] ) ) {
					$in[ $key ] = $map[ $s ];
				}
			}
			// Statuses missing in this shop: the rule is kept, but off (the check below does not stop it).
			$why     = array();
			$missing = array();
			foreach ( array( 'status', 'set_status' ) as $key ) {
				$s = sanitize_key( $in[ $key ] ?? '' );
				$absent = ( ! isset( $labels[ $s ] ) && ! in_array( $s, $extra, true ) ) || ( in_array( $s, $gone, true ) && ! isset( $map[ $s ] ) );
				if ( '' !== $s && $absent && ( 'status' !== $key || 'status' === ( $in['event'] ?? '' ) ) ) {
					$missing[] = $s;
					/* translators: %s: status slug */
					$why[] = sprintf( __( 'no status “%s” in this shop', 'mg-orders' ), $s );
				}
			}
			$rule = MGOMS_Orders_Rules::validate( $in, array_merge( $extra, $missing ) );
			if ( is_wp_error( $rule ) ) {
				/* translators: 1: rule name, 2: reason */
				$report['off'][] = sprintf( __( '“%1$s” skipped: %2$s', 'mg-orders' ), sanitize_text_field( (string) ( $in['name'] ?? '' ) ), $rule->get_error_message() );
				continue;
			}
			foreach ( array_diff( MGOMS_Orders_Rules::values( $rule['shipping'] ), $shipping ) as $missing_method ) {
				/* translators: %s: shipping method ID */
				$why[] = sprintf( __( 'no shipping method “%s” (install its plugin or edit the rule)', 'mg-orders' ), $missing_method );
			}
			foreach ( array_diff( MGOMS_Orders_Rules::values( $rule['payment'] ), $payment ) as $missing_method ) {
				/* translators: %s: payment method ID */
				$why[] = sprintf( __( 'no payment method “%s” (install its plugin or edit the rule)', 'mg-orders' ), $missing_method );
			}
			// The category travels by its slug: a shop without it gets the rule off, never a guess.
			if ( '' !== $rule['category'] && ! get_term_by( 'slug', $rule['category'], 'product_cat' ) ) {
				/* translators: %s: product category slug */
				$why[] = sprintf( __( 'no product category “%s” (add it or edit the rule)', 'mg-orders' ), $rule['category'] );
			}
			$wanted = (bool) $rule['active'];
			$key    = mb_strtolower( $rule['name'] );
			if ( isset( $by_name[ $key ] ) ) {
				$rule['id']          = $by_name[ $key ];
				$report['replaced'][] = $rule['name'];
			} else {
				$rule['id']        = MGOMS_Orders_Rules::new_id( $rule['name'] );
				$by_name[ $key ]   = $rule['id'];
				$report['added'][] = $rule['name'];
			}
			if ( $why ) {
				$rule['active']  = 0;
				$report['off'][] = $rule['name'] . ': ' . implode( '; ', $why );
			} elseif ( ! $on ) {
				$rule['active'] = 0;
				if ( $wanted ) {
					$report['to_turn_on'][] = $rule['id'];
				}
			}
			$current[ $rule['id'] ] = $rule;
		}
		$report['to_turn_on'] = array_values( array_unique( $report['to_turn_on'] ) );
		return array( $current, $report );
	}

	/* ------------------------------------------------------------------ after a load: undo, turn rules on */

	public static function last_load() {
		$u = get_option( self::UNDO );
		return is_array( $u ) ? $u : null;
	}

	/** Brings back the settings from before the last load. */
	public static function undo() {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$u = self::last_load();
		if ( ! $u ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'There is no load to undo.', 'mg-orders' ) );
		}
		// Own statuses added by the load and used by orders since then cannot disappear: orders would be lost from the lists.
		$before = is_array( $u['statuses'] ) ? array_column( (array) ( $u['statuses']['statuses'] ?? array() ), null, 'slug' ) : array();
		$used   = array();
		foreach ( MGOMS_Orders_Statuses::custom() as $slug => $r ) {
			if ( ! isset( $before[ $slug ] ) && MGOMS_Orders_Statuses::count( $slug ) ) {
				$used[] = $r['name'];
			}
		}
		if ( $used ) {
			/* translators: %s: status names */
			return new WP_Error( 'mgoms_orders_backup', sprintf( __( 'Orders already have statuses added by the load (%s). Move them to another status first, then undo.', 'mg-orders' ), implode( ', ', $used ) ) );
		}
		if ( is_array( $u['statuses'] ) ) {
			MGOMS_Orders_Statuses::write( $u['statuses'] );
		} else {
			delete_option( MGOMS_Orders_Statuses::OPTION );
		}
		if ( is_array( $u['rules'] ) ) {
			update_option( MGOMS_Orders_Rules::OPTION, $u['rules'], true );
		} else {
			delete_option( MGOMS_Orders_Rules::OPTION );
		}
		MGOMS_Orders_Rules::flush();
		delete_option( self::UNDO );
		MGOMS_Orders_Log::add( 'settings', 0, array( 'what' => 'backup_undone' ) );
		return true;
	}

	/** Turns on the loaded rules that were on in the file (they come in off). */
	public static function turn_on_loaded() {
		$can = self::check_cap();
		if ( is_wp_error( $can ) ) {
			return $can;
		}
		$u = self::last_load();
		if ( ! $u || empty( $u['turn_on'] ) ) {
			return new WP_Error( 'mgoms_orders_backup', __( 'There are no loaded rules to turn on.', 'mg-orders' ) );
		}
		$n = 0;
		foreach ( (array) $u['turn_on'] as $id ) {
			$rule = MGOMS_Orders_Rules::get( $id );
			if ( $rule && ! $rule['active'] && ! is_wp_error( MGOMS_Orders_Rules::toggle_rule( $id ) ) ) {
				$n++;
			}
		}
		$u['turn_on'] = array();
		update_option( self::UNDO, $u, false );
		return $n;
	}

	/* ------------------------------------------------------------------ automatic backups */

	/** Protected folder in uploads (random part of the name, .htaccess, index.php). */
	public static function folder() {
		$key = get_option( self::KEY );
		if ( ! $key ) {
			$key = strtolower( wp_generate_password( 12, false ) );
			update_option( self::KEY, $key, false );
		}
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . self::MODULE . '-kopie-' . $key;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small protection files in our own folder.
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence.\n" );
		}
		// phpcs:enable
		return $dir;
	}

	/** Saves a backup of all parts and keeps the last KEEP. Returns the file name or ''. */
	public static function save_auto( $reason = 'dzienna' ) {
		$data = self::export();
		$dir  = self::folder();
		$file = self::MODULE . '-kopia-' . wp_date( 'Y-m-d-His' ) . '-' . sanitize_key( $reason ) . '-' . strtolower( wp_generate_password( 6, false ) ) . '.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- backup file in our own protected folder.
		if ( ! file_put_contents( $dir . '/' . $file, self::to_json( $data ) ) ) {
			return '';
		}
		update_option( self::LAST, time(), false );
		update_option( self::HASH, self::hash( $data ), false );
		foreach ( array_slice( self::auto_backups(), self::KEEP ) as $old ) {
			wp_delete_file( $dir . '/' . $old['file'] );
		}
		return $file;
	}

	/** Settings fingerprint without the date: the daily backup is skipped when nothing changed. */
	private static function hash( array $data ) {
		unset( $data['utworzono'], $data['wersja_modulu'] );
		return md5( (string) wp_json_encode( $data ) );
	}

	public static function daily() {
		if ( get_option( self::HASH ) === self::hash( self::export() ) && self::auto_backups() ) {
			return;
		}
		self::save_auto( 'dzienna' );
	}

	/** Automatic backups, newest first: [ file, time, size ]. */
	public static function auto_backups() {
		$dir  = self::folder();
		$list = array();
		foreach ( glob( $dir . '/' . self::MODULE . '-kopia-*.json' ) ?: array() as $f ) {
			$list[] = array( 'file' => basename( $f ), 'time' => (int) filemtime( $f ), 'size' => (int) filesize( $f ) );
		}
		usort( $list, function ( $a, $b ) {
			return $b['time'] <=> $a['time'] ?: strcmp( $b['file'], $a['file'] );
		} );
		return $list;
	}

	/** Full path of an automatic backup (only files from the list, no walking around folders). */
	public static function backup_path( $file ) {
		$file = basename( (string) $file );
		foreach ( self::auto_backups() as $b ) {
			if ( $b['file'] === $file ) {
				return self::folder() . '/' . $file;
			}
		}
		return '';
	}

	public static function last_backup() {
		return (int) get_option( self::LAST, 0 );
	}
}

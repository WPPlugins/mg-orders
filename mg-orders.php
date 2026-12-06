<?php
/**
 * Plugin Name:          MG Orders – Order Fulfillment Desk for WooCommerce
 * Description:          Order fulfillment desk for WooCommerce: orders list with a status panel, quick view, printable pick list, tracking numbers and order source badges.
 * Plugin URI:           https://mgoms.pl/mg-orders/
 * Version:              1.1.0
 * Author:               MG OMS
 * Author URI:           https://mgoms.pl
 * Text Domain:          mg-orders
 * Domain Path:          /languages
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 11.0
 * WC tested up to:      11.3
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'MGOMS_ORDERS_RELEASE', '1.1.0' );
define( 'MGOMS_ORDERS_RELEASE_DATE', '2026-12-06' );
// In WP_DEBUG the asset version changes with every edit (no stale browser cache while developing).
define( 'MGOMS_ORDERS_VERSION', MGOMS_ORDERS_RELEASE . ( defined( 'WP_DEBUG' ) && WP_DEBUG ? '.' . max( array_map( 'filemtime', glob( __DIR__ . '/assets/*' ) ?: array( __FILE__ ) ) ) : '' ) );
define( 'MGOMS_ORDERS_FILE', __FILE__ );
define( 'MGOMS_ORDERS_DIR', plugin_dir_path( __FILE__ ) );
define( 'MGOMS_ORDERS_URL', plugin_dir_url( __FILE__ ) );

require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-service.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-statuses.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-rules.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-log.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-privacy.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-backup.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-backup-screen.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-tracking.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-shipments.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-admin.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-help.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-contact.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-oms.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-agent.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-packing.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-barcode.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-actions.php';
require_once MGOMS_ORDERS_DIR . 'includes/class-mgoms-orders-empik.php';

// MG OMS Center connector: every MG module ships a copy, WordPress loads only the newest one.
// Without it the plugin still works and keeps its page under WooCommerce.
if ( is_file( MGOMS_ORDERS_DIR . 'oms-center/loader.php' ) ) {
	require_once MGOMS_ORDERS_DIR . 'oms-center/loader.php';
}
// Phone and desktop apps API (dashboard 2.0): ships only in this plugin; it starts only next to a dashboard that can carry it.
if ( is_file( MGOMS_ORDERS_DIR . 'oms-aplikacje/loader.php' ) ) {
	require_once MGOMS_ORDERS_DIR . 'oms-aplikacje/loader.php';
}

// Activation: only remembers the time (rules never start late for parcels sent while the plugin was away).
// Deactivating the plugin deletes nothing, so there is no deactivation hook.
register_activation_hook( MGOMS_ORDERS_FILE, array( 'MGOMS_Orders_Shipments', 'on_activate' ) );

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MGOMS_ORDERS_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MGOMS_ORDERS_FILE, true );
	}
} );


add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'MG Orders requires WooCommerce to be installed and active.', 'mg-orders' ) . '</p></div>';
			}
		} );
		return;
	}
	MGOMS_Orders_Service::init();
	MGOMS_Orders_Statuses::init();
	MGOMS_Orders_Rules::init();
	MGOMS_Orders_Log::init();
	MGOMS_Orders_Privacy::init();
	MGOMS_Orders_Backup::init();
	MGOMS_Orders_Backup_Screen::init();
	MGOMS_Orders_Tracking::init();
	MGOMS_Orders_Shipments::init();
	MGOMS_Orders_Admin::init();
	MGOMS_Orders_Contact::init();
	MGOMS_Orders_Oms::init();
} );

<?php
/**
 * FAQ and "About" tabs (same structure as the other MG modules).
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Help {

	/** Group => list of [question, answer]. */
	public static function faq_data() {
		return array(
			__( 'Daily work', 'mg-orders' ) => array(
				array( __( 'How do I change the status of an order?', 'mg-orders' ), __( 'Drag the order in the list onto a status in the side panel, or open the quick view and choose the new status. MG Orders uses the normal WooCommerce status change, so WooCommerce sends its usual e-mails. Before a change that sends an e-mail to the customer you see which e-mail will go out.', 'mg-orders' ) ),
				array( __( 'Can I undo a status change?', 'mg-orders' ), __( 'Yes: right after the change click “Undo” next to the list tools, or change the status back. Every change leaves a note in the order (who changed what), so it is visible in the order history. An e-mail that was already sent to the customer cannot be taken back.', 'mg-orders' ) ),
				array( __( 'Can I change the status of many orders at once?', 'mg-orders' ), __( 'Yes: tick orders in the list, choose the new status and click “Preview the change” (or drag the ticked orders onto a status in the side panel). You see every order with its present and new status and the e-mails WooCommerce will send; nothing changes until you confirm. Afterwards “Undo…” above the list brings the orders back to their previous status (for one day, after the same preview). An order changed again in the meantime is left as it is.', 'mg-orders' ) ),
				array( __( 'Can I save my filters?', 'mg-orders' ), __( 'Yes. Set the filters in the orders list, type a name and click “Save these filters as a view”. Your views are shown under the filters: one click opens a view. Every user has their own views; they change nothing in the shop.', 'mg-orders' ) ),
				array( __( 'How do I print a pick list?', 'mg-orders' ), __( 'Tick orders in the list and click “Print pick list”. You get one page with the products of all chosen orders summed up, with SKU, EAN and order numbers.', 'mg-orders' ) ),
				array( __( 'What does “Waiting too long” mean?', 'mg-orders' ), __( 'The order has the status “Processing” for more days than set in Settings → Orders list (2 by default).', 'mg-orders' ) ),
				array( __( 'What does the orders list show?', 'mg-orders' ), __( 'Each order with its number, sales channel and customer, the products with pictures, the total, the status with the shipping method, icons (paid, cash on delivery, customer note, parcel) and the dates: placed, in the present status since, and “ship by” when a sales channel gives it. Click an order to open its quick view; point at a product thumbnail to see a bigger picture. The side panel shows the statuses with the number of orders; click one to see only its orders. “Hide statuses” above the list gives the list the whole width, for example on a laptop.', 'mg-orders' ) ),
				array( __( 'What are the tiles above the list?', 'mg-orders' ), __( 'Quick views with their numbers: all orders, new today, to pack (“Processing”), waiting too long and sent today. Click a tile to see those orders; the number is always the same as the list after the click. “All orders” clears the filters.', 'mg-orders' ) ),
				array( __( 'Can several people work at the same time?', 'mg-orders' ), __( 'Yes. Everybody who can manage WooCommerce orders (administrators and shop managers) can use MG Orders. The order notes show who changed what.', 'mg-orders' ) ),
			),
			__( 'Packing', 'mg-orders' ) => array(
				array( __( 'How do I check a parcel with a barcode scanner?', 'mg-orders' ), __( 'Open the “Packing” tab (or “Pack with a scanner” in the quick view) and scan or type the order number. Then scan every product: a high beep means OK, a low beep means a product that is not in the order or one too many. When everything is packed, “Finish packing” saves a note in the order and can set the next status.', 'mg-orders' ) ),
				array( __( 'Which scanner do I need?', 'mg-orders' ), __( 'Any USB or Bluetooth barcode scanner that works like a keyboard and sends Enter after the code (most do). No app or setup is needed. MG Orders compares the code with the EAN (GTIN) and the SKU of the products.', 'mg-orders' ) ),
				array( __( 'Can two people pack at the same time?', 'mg-orders' ), __( 'Yes. An order somebody is packing shows “being packed by …” in the list and on the Packing tab, and “Next order” gives the next free one. The marker ends 30 minutes after the last scan or with “Stop”; a shop manager can take it over. The order status does not change, and the Log keeps who packed, how long it took and at which station.', 'mg-orders' ) ),
				array( __( 'Can I work with the scanner only?', 'mg-orders' ), __( 'Yes. Print the command cards on the Packing tab (Next order, Finish packing, Stop packing, Ship) and scan them like products. The packing slip has the order number as a barcode, and the tracking number from a label opens the order too. For many pieces type the quantity, press Enter and scan the product once.', 'mg-orders' ) ),
				array( __( 'What if a product has no barcode?', 'mg-orders' ), __( 'Confirm it by hand with the + button. The order note says how many items were scanned and how many confirmed by hand.', 'mg-orders' ) ),
				array( __( 'How do I print packing slips?', 'mg-orders' ), __( 'Tick orders in the list and click “Print packing slips”, or use “Print packing slip” in the quick view. Each order gets its own page: shipping address, shipping method, products with quantities and the customer note, without prices.', 'mg-orders' ) ),
				array( __( 'Does packing change the stock?', 'mg-orders' ), __( 'No. Packing only checks the parcel. Stock is changed by WooCommerce (or a warehouse plugin) as usual.', 'mg-orders' ) ),
			),
			__( 'Shipping', 'mg-orders' ) => array(
				array( __( 'How does the customer get the tracking number?', 'mg-orders' ), __( 'Enter the carrier and the number in the quick view. The customer sees the number with a tracking link in the “Completed order” e-mail and on the order page in their account. Enter it before you move the order to “Completed”.', 'mg-orders' ) ),
				array( __( 'Does MG Orders work with Furgonetka, InPost and Apaczka?', 'mg-orders' ), __( 'Yes. Parcels sent with the Furgonetka.pl, InPost PL or Apaczka plugin show up in MG Orders on their own: the carrier, the tracking number with its link and the parcel state, in the list and in the quick view. When such a plugin is active and the order has no parcel yet, the quick view has a “Ship in …” button that opens the plugin. Labels and sending stay in that plugin; MG Orders only reads what it saved in the order.', 'mg-orders' ) ),
				array( __( 'Can a rule react to a tracking number?', 'mg-orders' ), __( 'Yes: the “Tracking number added” event starts once for every new number, from any plugin or typed in MG Orders. Example: change the status to “Shipped” and send the customer a note with {tracking_link}.', 'mg-orders' ) ),
				array( __( 'Does MG Orders connect with carriers?', 'mg-orders' ), __( 'No. Without a shipping plugin you type the tracking number yourself; MG Orders only builds the tracking link of the chosen carrier. For another carrier choose “Other carrier” and paste the full tracking link.', 'mg-orders' ) ),
				array( __( 'Can I see the warehouse location of products?', 'mg-orders' ), __( 'Yes, with a warehouse plugin such as MG Magazyn: the location is shown in the quick view and in its own column of the pick list, which is then sorted by location (a walk through the warehouse). Without such a plugin nothing changes.', 'mg-orders' ) ),
			),
			__( 'Rules and log', 'mg-orders' ) => array(
				array( __( 'What are automation rules?', 'mg-orders' ), __( 'A rule says: WHEN something happens to an order (new order, order paid, order gets a status) and IF the conditions match (source, shipping method, payment, country, products without shipping or to ship, product category, total), THEN change the status and add a note (internal or to the customer). Example: paid orders sent by courier go to “Packed”. You set rules in the Rules tab.', 'mg-orders' ) ),
				array( __( 'How do I complete digital orders at once and send the others to packing?', 'mg-orders' ), __( 'Add two rules for the “Order paid” event. First: Products in the order “Only without shipping (digital, virtual)”, then change the status to “Completed”. Second: Products in the order “With products to ship”, then your status, e.g. “To pack”. A product is without shipping when the “Virtual” box is ticked in WooCommerce; an order with even one product to ship goes to packing. WooCommerce itself completes an order after an online payment only when all its products are both virtual and downloadable; the rule also covers virtual products that are not downloadable and payments you confirm by hand (e.g. a bank transfer). “Completed” sends the customer the usual “Completed order” e-mail. You can also narrow a rule to a product category: it matches when at least one product of the order is in that category or one of its subcategories.', 'mg-orders' ) ),
				array( __( 'Can a rule change past orders or start an endless loop?', 'mg-orders' ), __( 'No. Rules work only for new events. A rule never starts itself again, and a chain of rules stops after 10 rules. Before you rely on a rule, check it on an existing order with “Check a rule on an order”: nothing is changed.', 'mg-orders' ) ),
				array( __( 'When does a rule run?', 'mg-orders' ), __( 'In the background, usually within a minute after the event, so the checkout is not slowed down. Every run leaves a note in the order and an entry in the Log.', 'mg-orders' ) ),
				array( __( 'What is in the Log?', 'mg-orders' ), __( 'Every order status change with the date and time and who did it (a person, a rule or the system, e.g. a payment), also changes made outside MG Orders. Also new and paid orders, notes and tracking numbers saved in MG Orders, rule runs and changes of statuses and rules. Entries are kept for 90 days.', 'mg-orders' ) ),
				array( __( 'Can a rule react to an order that waits too long or to a delivered parcel?', 'mg-orders' ), __( 'Yes. The event “Order waits in the status… for days” runs once when an order stays in the chosen status for so many days (checked every hour, only for orders that got the status after the rule was turned on). The event “Parcel delivered” runs when Furgonetka, InPost or Apaczka marks the parcel as delivered. Conditions can also have several values (e.g. two countries), a carrier and product SKU or EAN codes.', 'mg-orders' ) ),
				array( __( 'Can I see the history of one order and download the Log?', 'mg-orders' ), __( 'Yes. The quick view of an order shows its latest Log entries, with a link to its full history. In the Log tab “Download CSV” saves the entries with the chosen filters as a file for a spreadsheet.', 'mg-orders' ) ),
			),
			__( 'Backup & transfer', 'mg-orders' ) => array(
				array( __( 'What is in the backup, and what is not?', 'mg-orders' ), __( 'In the file: your own statuses and groups, the colours and groups of all statuses, and the automation rules. Not in the file: orders, customers, notes, tracking numbers and the Log. They belong to the shop, and a normal backup of the whole site has them too.', 'mg-orders' ) ),
				array( __( 'How do I move my way of working to a new shop?', 'mg-orders' ), __( 'In the old shop: Settings → Backup & transfer → Download backup. In the new shop: Load a backup, check the preview and click Load. Loaded rules come in turned off; turn them on after a check. Statuses and shipping or payment methods are matched by name and ID, product categories by their slug; a rule whose status, method or category is missing in the new shop stays off, and the preview says why. The last load can be undone with one button.', 'mg-orders' ) ),
				array( __( 'Where are the automatic backups kept?', 'mg-orders' ), __( 'In a protected folder of your shop (wp-content/uploads/mg-orders-kopie-…): once a day when something changed, and before every load. The last 14 are kept and can be downloaded in Settings → Backup & transfer. Deleting the plugin keeps them, unless you tick “Also delete the data when the plugin is deleted”.', 'mg-orders' ) ),
			),
			__( 'Orders and data', 'mg-orders' ) => array(
				array( __( 'Does MG Orders change how orders are stored?', 'mg-orders' ), __( 'No. It works on normal WooCommerce orders, with the new order storage (HPOS) and with the older one. When you turn the plugin off, everything stays in WooCommerce; only the tracking number is kept as an extra field of the order.', 'mg-orders' ) ),
				array( __( 'Does deleting the plugin delete my data?', 'mg-orders' ), __( 'No, unless you want it to. Deactivating the plugin never deletes anything; while it is off, orders in your own statuses are not shown in the WooCommerce order lists and come back when you turn it on. Deleting the plugin (Plugins → Delete) keeps your own statuses and groups, the rules, the Log and the automatic backups, so after installing it again MG Orders works as before. Orders in your own statuses are always moved then, with an order note naming the old status: to “Processing” when the order was paid (WooCommerce saved its payment date), otherwise to “On hold”, because without the plugin WooCommerce does not know these statuses and would hide such orders. No e-mail goes to the customer for this change; if the stock of such an order was not reduced yet, WooCommerce reduces it now, as for every order in these statuses. If deleting the plugin should also delete its data, tick “Also delete the data when the plugin is deleted” in Settings → Backup & transfer (an administrator can do it). Orders, their notes and tracking numbers always stay.', 'mg-orders' ) ),
				array( __( 'I deleted MG Orders and installed it again. Do my own statuses come back?', 'mg-orders' ), __( 'Yes, when the plugin was deleted with its data kept. Deleting moves orders in your own statuses to Processing or On hold and remembers the old status. After installing again, the Statuses tab shows these orders with a preview: “Give the statuses back” restores them, “Keep the present statuses” forgets the old ones. Orders changed in the meantime are left as they are.', 'mg-orders' ) ),
				array( __( 'How does MG Orders handle personal data (GDPR)?', 'mg-orders' ), __( 'The Log is kept in your shop’s database for 90 days and is not sent anywhere. The WordPress privacy tools include it: “Export Personal Data” adds a customer’s Log entries, and “Erase Personal Data” (also WooCommerce removing the personal data of an order) removes the texts of notes from them. Settings → Privacy has a suggested text for your privacy policy.', 'mg-orders' ) ),
				array( __( 'What is the source badge?', 'mg-orders' ), __( 'It shows where the order came from: the shop checkout, the admin panel, the REST API or another plugin (for example “Allegro” for orders from MG Allegro). You can filter orders by source.', 'mg-orders' ) ),
				array( __( 'Is MG Orders really free?', 'mg-orders' ), __( 'Yes. It is a full plugin from the WordPress.org directory, without locked features and without a subscription. It also brings the MG OMS Center dashboard, where you can see the paid MG modules if you ever need them.', 'mg-orders' ) ),
				array( __( 'Does MG Orders send data outside my shop?', 'mg-orders' ), __( 'No. Nothing is sent by itself: no telemetry, no statistics. Only when you send a message with the contact form, its content goes to the author’s site mgoms.pl.', 'mg-orders' ) ),
			),
		);
	}

	public static function faq() {
		?>
		<?php MGOMS_Orders_Admin::hero( 'help', __( 'Questions and answers', 'mg-orders' ), __( 'Click a question to see the answer.', 'mg-orders' ) ); ?>
		<section class="mgoms-orders-admin-panel mgoms-orders-faq" data-mgoms-orders-faq>
			<label class="mgoms-orders-faq-search">
				<?php echo MGOMS_Orders_Admin::icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?>
				<input type="search" data-mgoms-orders-faq-search placeholder="<?php esc_attr_e( 'Search the questions…', 'mg-orders' ); ?>">
			</label>
			<nav class="mgoms-orders-faq-groups">
				<?php foreach ( array_keys( self::faq_data() ) as $i => $group ) : ?>
					<a href="#mgoms-orders-faq-<?php echo (int) $i; ?>"><?php echo esc_html( $group ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php $n = 0; foreach ( self::faq_data() as $group => $rows ) : ?>
				<section class="mgoms-orders-faq-group" id="mgoms-orders-faq-<?php echo (int) $n++; ?>" data-mgoms-orders-faq-group>
					<h3><?php echo esc_html( $group ); ?></h3>
					<?php foreach ( $rows as $row ) : ?>
						<details class="mgoms-orders-faq-item" data-mgoms-orders-faq-item>
							<summary><?php echo esc_html( $row[0] ); ?></summary>
							<p><?php echo esc_html( $row[1] ); ?></p>
						</details>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>
			<p class="mgoms-orders-faq-empty" data-mgoms-orders-faq-empty hidden><?php esc_html_e( 'No answer found. Try a shorter word.', 'mg-orders' ); ?></p>
		</section>
		<?php
	}

	/** Changelog from readme.txt: version => list of lines. */
	public static function changelog() {
		$readme = MGOMS_ORDERS_DIR . 'readme.txt';
		if ( ! is_readable( $readme ) ) {
			return array();
		}
		$text = (string) file_get_contents( $readme ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$pos  = strpos( $text, '== Changelog ==' );
		if ( false === $pos ) {
			return array();
		}
		$log     = array();
		$current = null;
		// Split on real line breaks only: without /u, \R also matches byte 0x85 inside "ą" (c4 85).
		foreach ( preg_split( "/\r\n|\r|\n/", substr( $text, $pos ) ) as $line ) {
			if ( preg_match( '/^=\s*([\d.]+)\s*=$/', trim( $line ), $m ) ) {
				$current         = $m[1];
				$log[ $current ] = array();
			} elseif ( $current && 0 === strpos( ltrim( $line ), '* ' ) ) {
				$log[ $current ][] = substr( ltrim( $line ), 2 );
			}
		}
		return $log;
	}

	public static function about() {
		$tiles = array(
			array( MGOMS_Orders_Admin::url( 'orders' ), 'box', __( 'Orders', 'mg-orders' ), __( 'Orders with products, status and dates.', 'mg-orders' ) ),
			array( MGOMS_Orders_Admin::url( 'faq' ), 'help', __( 'Questions and answers', 'mg-orders' ), __( 'Search box and the most common questions.', 'mg-orders' ) ),
			array( '#mgoms-orders-contact', 'mail', __( 'Report a bug or an idea', 'mg-orders' ), __( 'A form, no passwords or tokens.', 'mg-orders' ) ),
			array( '#mgoms-orders-changelog', 'clock', __( 'Changelog', 'mg-orders' ), __( 'What changed in each version.', 'mg-orders' ) ),
		);
		?>
		<section class="mgoms-orders-admin-panel mgoms-orders-about-card">
			<span class="mgoms-orders-monogram"><img src="<?php echo esc_url( MGOMS_ORDERS_URL . 'assets/mg-oms-logo.webp' ); ?>" alt="MG OMS" width="76" height="76"></span>
			<div>
				<p class="mgoms-orders-admin-eyebrow"><?php esc_html_e( 'MG OMS · WOOCOMMERCE PLUGINS', 'mg-orders' ); ?></p>
				<h2><?php esc_html_e( 'MG Orders', 'mg-orders' ); ?></h2>
				<p class="mgoms-orders-admin-lead"><?php esc_html_e( 'A free order fulfillment desk for WooCommerce: the queue, picking, packing and shipping in one place.', 'mg-orders' ); ?></p>
				<p><?php esc_html_e( 'Orders wait in one list with their products, status and dates. You print one pick list for many orders, pack, enter the tracking number and move the order on – WooCommerce sends its usual e-mails. MG Orders is part of MG OMS, a family of WooCommerce plugins; each one works on its own.', 'mg-orders' ); ?></p>
				<p>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: 1: author link, 2: version, 3: release date */
							__( 'Author: %1$s · Version %2$s · Release date: %3$s', 'mg-orders' ),
							'<a href="https://mgoms.pl" target="_blank" rel="noopener">MG OMS</a>',
							esc_html( MGOMS_ORDERS_RELEASE ),
							esc_html( date_i18n( get_option( 'date_format' ), strtotime( MGOMS_ORDERS_RELEASE_DATE ) ) )
						),
						array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
					);
					?>
				</p>
			</div>
		</section>

		<nav class="mgoms-orders-about-tiles" aria-label="<?php esc_attr_e( 'Quick links', 'mg-orders' ); ?>">
			<?php foreach ( $tiles as $tile ) : ?>
				<a class="mgoms-orders-about-tile" href="<?php echo esc_url( $tile[0] ); ?>">
					<span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( $tile[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span>
					<strong><?php echo esc_html( $tile[2] ); ?></strong>
					<small><?php echo esc_html( $tile[3] ); ?></small>
				</a>
			<?php endforeach; ?>
		</nav>

		<?php
		MGOMS_Orders_Contact::render();
		self::fold_data();
		self::changelog_fold();
	}

	private static function fold_open( $id, $icon, $title, $hint = '' ) {
		?>
		<details class="mgoms-orders-fold" id="<?php echo esc_attr( $id ); ?>">
			<summary>
				<strong><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( $icon, 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span><?php echo esc_html( $title ); ?></strong>
				<?php if ( $hint ) : ?>
					<small><?php echo esc_html( $hint ); ?></small>
				<?php endif; ?>
			</summary>
			<div class="mgoms-orders-fold-body">
		<?php
	}

	private static function fold_close() {
		echo '</div></details>';
	}

	private static function fold_data() {
		self::fold_open( 'mgoms-orders-data', 'info', __( 'Free plugin, data and connections', 'mg-orders' ) );
		?>
		<ul class="mgoms-orders-steps">
			<li><?php esc_html_e( 'Free, licensed under GPL-2.0-or-later, without locked features and without a subscription.', 'mg-orders' ); ?></li>
			<li><?php esc_html_e( 'Works only on WooCommerce orders in your database; nothing is sent by itself – no telemetry, no external statistics.', 'mg-orders' ); ?></li>
			<li><?php esc_html_e( 'The contact form sends your message to mgoms.pl only when you click “Send message”.', 'mg-orders' ); ?></li>
			<li><?php esc_html_e( 'Tracking links open the carrier’s page only when the customer or you click them.', 'mg-orders' ); ?></li>
			<li><?php esc_html_e( 'Help: the contact form in the plugin and the support forum on WordPress.org, without a guaranteed reply time.', 'mg-orders' ); ?></li>
			<li><?php esc_html_e( 'Requirements: WordPress 7.0+, WooCommerce 11.0+, PHP 7.4+.', 'mg-orders' ); ?></li>
		</ul>
		<?php
		self::fold_close();
	}

	/** Changelog fold: newest version open, the rest folded. */
	public static function changelog_fold() {
		$log = self::changelog();
		self::fold_open(
			'mgoms-orders-changelog',
			'clock',
			__( 'Changelog', 'mg-orders' ),
			/* translators: %d: number of versions */
			sprintf( _n( '%d version so far.', '%d versions so far.', count( $log ), 'mg-orders' ), count( $log ) )
		);
		$first = true;
		foreach ( $log as $version => $lines ) :
			?>
			<details class="mgoms-orders-faq-item mgoms-orders-version" <?php echo $first ? 'open' : ''; ?>>
				<summary>
					<span class="mgoms-orders-version-badge"><?php echo esc_html( $version ); ?></span>
					<?php if ( MGOMS_ORDERS_RELEASE === $version ) : ?>
						<span class="mgoms-orders-version-current"><?php esc_html_e( 'installed', 'mg-orders' ); ?></span>
					<?php endif; ?>
					<span class="mgoms-orders-admin-muted">
						<?php
						/* translators: %d: number of changes */
						echo esc_html( sprintf( _n( '%d change', '%d changes', count( $lines ), 'mg-orders' ), count( $lines ) ) );
						?>
					</span>
				</summary>
				<ul>
					<?php foreach ( $lines as $line ) : ?>
						<li><?php echo esc_html( $line ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
			<?php
			$first = false;
		endforeach;
		self::fold_close();
	}
}

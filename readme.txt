=== MG Orders – Order Fulfillment Desk for WooCommerce ===
Contributors: mgoms
Tags: woocommerce, orders, order management, pick list, tracking
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Order fulfillment desk for WooCommerce: orders list with a status panel, quick view, printable pick list, tracking numbers and order source badges.

== Description ==

MG Orders is a free order fulfillment desk for small and medium WooCommerce shops. It helps with the daily work after an order comes in: what to pack today, what to ship and what is waiting too long.

* **Orders list** – every order with its number, sales channel and customer, the products with pictures, the total, the status with the shipping method, icons (paid, cash on delivery, customer note, parcel) and the dates (placed, in the status since, ship by). Click an order to open its quick view; point at a product thumbnail to see a bigger picture. A side panel shows the statuses with their numbers: drag an order (or the ticked ones) onto a status and WooCommerce changes it and sends its usual e-mails. Before a change that sends an e-mail to the customer you see which e-mail will go out, and right after a change you can undo it. "Hide statuses" gives the list the whole width, for example on a laptop.
* **Order statuses and groups** – add your own order statuses (for example "Packed" or "Waiting for supplier") with a colour, group them like folders, set their order. A side panel shows the groups with the number of orders in each status. Own statuses are real WooCommerce statuses, send no e-mails and can be marked as paid.
* **Automation rules** – WHEN an order is new, paid or gets a status, IF the source, shipping method, payment method, country, products (only digital or with products to ship), product category and total match, THEN change its status, add an internal note or a note to the customer (with placeholders such as the order number or the tracking link). Rules run in the background, only for new events, never start themselves again, and can be checked on an existing order without changing it.
* **Operations log** – every order status change with the date, time and who did it (a person, a rule or the system), also changes made outside MG Orders, plus new and paid orders, notes, tracking numbers, rule runs and settings changes. Filter by operation, order and date; entries are kept for 90 days.
* **Backup & transfer** – your statuses, groups and automation rules in one JSON file: download it, load it in another shop with a preview of every change (rules come in turned off, missing statuses, shipping and payment methods or product categories are listed), undo the last load with one button. Automatic backups once a day and before every load, in a protected folder of the shop.
* **Quick view** – products with SKU and EAN, addresses, payment, shipping method, the customer's note and order notes in a side panel. Change the status, add a note (private or to the customer), enter the tracking number, edit the customer's data and addresses, refund money (through the payment gateway or by hand, with products back on stock), send order e-mails again and copy the payment link, without opening the order.
* **Printable pick list** – the products of all ticked orders summed up on one page, with SKU, EAN, quantities and order numbers.
* **Packing with a barcode scanner** – a queue of orders to pack with a "being packed by …" marker for several people; scan the order number (or the tracking number), then every product (EAN or SKU). A beep tells you right away when a product is not in the order or one too many; products without a code are confirmed by hand. When everything is packed, a note goes to the order and the next status can be set. Any USB or Bluetooth scanner that works like a keyboard; no app needed.
* **Printable packing slips** – one page per order with the shipping address, shipping method, products with quantities and the customer's note, without prices.
* **Shipping plugins: Furgonetka, InPost, Apaczka** – parcels sent with the Furgonetka.pl, InPost PL (official) or Apaczka plugin show up on their own: carrier, tracking number with its link and the parcel state in the list (filter: with / without a tracking number) and in the quick view, with a button that opens the plugin (the yellow "Ship with InPost" works when the official InPost PL plugin is set up). MG Orders only reads what those plugins saved in the order; labels and sending stay there. Other plugins can be added with a filter, with their own button colour.
* **Tracking number** – entered by hand, with a tracking link of the chosen carrier, shown in the "Completed order" e-mail, on the customer's account and on the order screen. No carrier accounts or API keys needed.
* **Filters** – order number or customer, product (name, SKU or EAN), status, shipping method, payment method, shipping country and order source.
* **Sales channels** – with a sales module such as MG Allegro, or with the official "Empik for WooCommerce" plugin, a channel badge next to each order and a "Channel" filter in the list. For Empik orders the quick view shows the Empik order number, delivery and pickup point, and every preview of a change to "Completed" says that the Empik plugin will send the shipping confirmation to Empik.
* **Order source badge** – where each order came from: shop checkout, admin, REST API or another plugin (for example orders created by other plugins with their own `created_via` value).
* **Bulk actions** in the list: status change with a preview (large sets are changed in the background in parts), pick lists and packing slips.
* **MG OMS Center dashboard** – a tile with new orders (24 h), orders to pack, orders waiting too long and orders shipped today.

MG Orders works on normal WooCommerce orders. It supports High-Performance Order Storage (HPOS) and the older posts storage, and does not change how orders are saved (the operations log has its own table). Every change made in MG Orders leaves a note in the order, so the order history shows who changed what.

MG Orders is part of MG OMS, a family of WooCommerce plugins by MG OMS (https://mgoms.pl). Each plugin works on its own. MG Orders adds the "MG OMS Center" menu with a dashboard, where the other MG modules are described; they are separate products and nothing is downloaded or installed from MG Orders.

= For developers =

All actions are plain PHP functions in the `MGOMS_Orders_Service` class (find orders, details, change status with a dry run, add a note, save a tracking number with a dry run, pick list, dashboard numbers), used by the screen and available for other code. Filters and actions:

* `mgoms_orders_status_saved`, `mgoms_orders_status_deleted` – after an order status is added, changed or deleted in the Statuses tab.
* `mgoms_orders_rule_saved`, `mgoms_orders_rule_deleted`, `mgoms_orders_rule_applied` – automation rules (class `MGOMS_Orders_Rules`: save, delete, move, check on an order without changes); `mgoms_orders_rules_async` – false runs rules right away instead of in the background.
* `mgoms_orders_order_created`, `mgoms_orders_order_paid` – an order was placed / paid for the first time (also in the admin or by the REST API).
* `mgoms_orders_shipment_sources` – add a shipping plugin: `id => [ label, active, read( $order ): [ carrier, number, url, status ], send_url( $order ), meta: [ key, compare, value ] ]`; `mgoms_orders_shipment_found` – a new tracking number (any source).
* `mgoms_orders_pick_list_location`, `mgoms_orders_pick_list_rows`, `mgoms_orders_pick_list_sort_key` – warehouse location of products (pick list and quick view), rows of the pick list and their order (e.g. for MG Magazyn).
* `mgoms_orders_backup_loaded` – after a backup is loaded; class `MGOMS_Orders_Backup`: `export( $parts )`, `import( $data, $preview, $options )`, `undo()`.
* `mgoms_orders_log_days` – days the operations log keeps its entries (default 90); class `MGOMS_Orders_Log` reads the log.
* `mgoms_orders_source_label` – name of an order source (`created_via`).
* `mgoms_orders_carriers` – carriers and their tracking links (`{number}` is replaced by the tracking number).
* `mgoms_orders_overdue_days` – days after which a "Processing" order is waiting too long (default 2).
* `mgoms_orders_shipped_statuses` – statuses counted as sent ("Completed" and the status set after packing); `mgoms_orders_ship_by` – "send by" time (Unix) of an order for the packing queue.
* `mgoms_orders_status_emails`, `mgoms_orders_counts`, `mgoms_orders_actions`.
* `mgoms_orders_before_status_change`, `mgoms_orders_status_changed`, `mgoms_orders_note_added`, `mgoms_orders_tracking_saved`.
* `mgoms_orders_packed` – an order was packed and checked (class `MGOMS_Orders_Packing`: `load( $number )`, `done( $id, $counts, $status, $expected_status )`, `slip( $id )`).

== External services ==

MG Orders does not connect to any external service without your consent. There is no telemetry and no statistics.

* **Contact form** (MG Orders → About → "Report a bug or an idea"): only when you click "Send message", the e-mail address you enter, the type of message, the message and the plugin version are sent to the author's site mgoms.pl (https://mgoms.pl/wp-json/mg-programy/v1/kontakt), so the author can reply. Nothing else is attached. Terms and privacy policy: https://mgoms.pl/regulamin/ and https://mgoms.pl/polityka-prywatnosci/
* **New version check of MG modules** (MG OMS Center dashboard): off until you answer "Yes" to the question on the dashboard. Then, at most once a day, the list of the latest version numbers of MG modules is downloaded from mgoms.pl (https://mgoms.pl/wp-json/mg-programy/v1/wersje). Nothing about your store is sent: the request carries only the "MG-OMS-Center/<version>" user agent. You can turn it off at any time in MG OMS Center → Settings. Terms and privacy policy: https://mgoms.pl/regulamin/ and https://mgoms.pl/polityka-prywatnosci/
* **Shipping plugins** (Furgonetka.pl, InPost PL, Apaczka): MG Orders only reads what those plugins saved in the order, in your own database. It does not connect to them or to any carrier.
* **Tracking links** point to the page of the carrier you choose (for example InPost, DPD, DHL, GLS, Poczta Polska, ORLEN Paczka, UPS, FedEx). They are only links: the carrier's page opens when the customer or you click them.

== Installation ==

1. Install and activate WooCommerce.
2. Install MG Orders from Plugins → Add New, or upload the plugin folder to `/wp-content/plugins/`, and activate it.
3. Open MG OMS Center → MG Orders.

== Frequently Asked Questions ==

= Can two people pack at the same time? =

Yes. An order somebody is packing shows "being packed by …" in the list and on the Packing tab, and "Next order" gives the next free one. The marker ends 30 minutes after the last scan or with "Stop"; a shop manager can take it over. The order status does not change, and the Log keeps who packed, how long it took and at which station.

= Can I work with the barcode scanner only? =

Yes. Print the command cards on the Packing tab (Next order, Finish packing, Stop packing, Ship) and scan them like products. The packing slip has the order number as a barcode, and the tracking number from a label opens the order too. For many pieces type the quantity, press Enter and scan the product once.

= Does MG Orders change how my orders are stored? =

No. It works on normal WooCommerce orders. When you turn the plugin off, everything stays in WooCommerce; only the tracking number is kept as an extra field of the order.

= Does it send e-mails? =

MG Orders uses the normal WooCommerce status change, so WooCommerce sends the e-mails you have switched on (for example "Processing order" or "Completed order"). Before a change that sends an e-mail to the customer, MG Orders asks you to confirm. In the quick view (Order actions) you can send the order details to the customer or the new order e-mail to the shop again; a refund sends the WooCommerce "Refunded order" e-mail when it is switched on.

= Can I refund an order? =

Yes, in the quick view. Choose products and quantities, shipping or an extra amount, and whether the products go back on stock. When the payment gateway can refund (for example Stripe or PayPal), you choose whether the money goes back through it; otherwise the refund is only recorded in the order and you send the money yourself. A preview shows the amount first. MG Orders uses the WooCommerce refund, so the order totals, reports and the "Refunded order" e-mail work as on the WooCommerce order screen.

= Does deleting the plugin delete my data? =

No, unless you want it to. Deactivating the plugin never deletes anything; while it is off, orders in your own statuses are not shown in the WooCommerce order lists and come back when you turn it on. Deleting the plugin (Plugins → Delete) keeps your own statuses and groups, the rules, the operations log and the automatic backups, so after installing it again MG Orders works as before. If deleting the plugin should also delete its data, tick "Also delete the data when the plugin is deleted" in Settings → Backup & transfer. Orders, their notes and tracking numbers always stay.

= What happens to my own statuses when I delete the plugin? =

Orders in your own statuses are always moved with an order note naming the old status: to "Processing" when the order was paid (WooCommerce saved its payment date), otherwise to "On hold", so an unpaid order never looks paid. WooCommerce does not know these statuses without the plugin and would hide such orders from its lists. No e-mail goes to the customer for this change; if the stock of such an order was not reduced yet, WooCommerce reduces it now, as for every order in these statuses. A status can be deleted in the Statuses tab only when no order has it.

= How do I complete digital orders at once and send the others to packing? =

Add two rules for the "Order paid" event. First: Products in the order "Only without shipping (digital, virtual)", then change the status to "Completed". Second: Products in the order "With products to ship", then your status, e.g. "To pack". A product is without shipping when the "Virtual" box is ticked in WooCommerce; an order with even one product to ship goes to packing. WooCommerce itself completes an order after an online payment only when all its products are both virtual and downloadable; the rule also covers virtual products that are not downloadable and payments you confirm by hand (e.g. a bank transfer). "Completed" sends the customer the usual "Completed order" e-mail. You can also narrow a rule to a product category: it matches when at least one product of the order is in that category or one of its subcategories.

= Can automation rules change past orders or loop forever? =

No. Rules work only for new events. A rule never starts itself again and a chain of rules stops after 10 rules. You can check a rule on an existing order first; nothing is changed by the check.

= What is kept in the operations log? =

Every order status change with the date, time and who did it (a person, a rule or the system), also changes made outside MG Orders, plus new and paid orders, notes, tracking numbers, rule runs and settings changes. Entries older than 90 days are removed automatically. The log stays when you delete the plugin, unless you tick "Also delete the data when the plugin is deleted".

= Can I move my statuses and rules to another shop? =

Yes: Backup & transfer → Download backup, then Load a backup in the other shop. You see a preview first, loaded rules come in turned off, and the last load can be undone. Orders, customers and the log are not in the file; they belong to the shop.

= Does it work with Furgonetka, InPost and Apaczka? =

Yes. Parcels sent with the Furgonetka.pl, InPost PL or Apaczka plugin are shown in MG Orders on their own, and the "Tracking number added" rule event can change the status or write to the customer. Labels and sending stay in those plugins. Checked with Furgonetka.pl 1.9.10, InPost PL 2.0.0 and Apaczka 1.4.4; an automatic weekly check watches their newer versions.

= Does it make invoices or shipping labels? =

No. Labels are made by your shipping plugin (for example Furgonetka, InPost or Apaczka), and MG Orders shows their parcels. Invoices are not part of MG Orders.

= How do I contact the author? =

Use the contact form in the plugin (MG Orders → About → "Report a bug or an idea") or write to contact@mgoms.pl.

= Who can use it? =

Everybody who can manage WooCommerce orders: administrators and shop managers.

= Is there a Polish translation? =

Yes. The plugin is written in English and ships with a Polish translation (MG Zamówienia).

== Screenshots ==

1. Orders list: tiles with numbers, products with pictures (a bigger one when you point at a thumbnail), totals, statuses with shipping, icons and dates; a side panel with the status groups, filters and an action bar at the bottom.
2. Quick view of an order (click the order): products with pictures, SKU and EAN, the customer and addresses, payment and shipping, refunds and order actions.
3. Printable pick list: the products of the ticked orders summed up, with SKU, EAN and the orders they come from.
4. Packing with a barcode scanner: the queue of orders to pack, the status after packing and the station name.
5. Settings: your own order statuses with colours and groups, in the order of the side panel.
6. Automation rules: when an order is paid or gets a tracking number, change the status and write to the customer.
7. Operations log: every status change, payment, new order and rule with the date, time and who did it.

== Changelog ==

= 1.1.0 =
* MG OMS Center dashboard: the MG OMS apps (phone and computer) now come with MG Orders, so their security updates arrive through normal WordPress updates. Paired phones and computers keep working without pairing again.
* Light, dark or like the system: a switch in the top bar of MG Orders. The choice is kept for your account and is the same in the MG OMS Center dashboard.

= 1.0.0 =
* New look: a title card on every tab, rounded buttons and fields, line icons and framed sections, like the other MG OMS modules.
* Dark look: MG Orders follows the theme chosen in the MG OMS Center dashboard (light, dark or like the system).
* Orders list: tiles at the top (all orders, new today, to pack, waiting too long, sent today) with their numbers; one click shows those orders.
* Orders list: numbered rows, bigger product pictures with the SKU, and an action bar at the bottom of the screen with the number of ticked orders, the status change and printing.
* Orders list: "More filters" with the order date (placed from / to); saved views are always shown under the filters.
* Quick view: framed sections (status, products with pictures and the sum, customer, payment and delivery, shipments, notes, history) and the packing and printing buttons at the bottom.
* Settings: a menu of sections on the left; units next to the fields and the default value under each field.
* Orders list: click anywhere on an order to open its quick view; the order open in the quick view stays highlighted.
* Orders list: a bigger product picture when you point at a thumbnail.
* Orders list: "Hide statuses" gives the list the whole width (remembered on each computer); the list fits a laptop screen without scrolling sideways.
* Orders list: when nothing matches the filters, a clear message with "Clear filters".
* Settings: more room between the fields.
* MG OMS apps: Empik orders show a black "Empik" badge, like in the list.

= 0.9.3 =
* Security fixes, recommended update.
* MG OMS Center dashboard: a new look with a light and a dark theme.

= 0.9.2 =
* New: one orders list instead of the board and the List tab. Every order shows its products with pictures, the total, the status with the shipping method, icons (paid, cash on delivery, customer note, parcel) and the dates: placed, in the status since and "ship by". Drag an order (or the ticked ones) onto a status in the side panel to change it, with the same preview and undo as before. Old addresses of the Board and List tabs open the new list.
* New: Settings tab with cards: Statuses and groups, Packing (status after packing), Orders list (days after which an order waits too long, orders on a page) and Backup & transfer (moved here, with "Also delete the data…"). The old Statuses and Backup & transfer addresses open their cards.
* New: product pictures in the quick view.
* Orders from Empik: with the "Empik for WooCommerce" plugin switched on, its orders get a black "Empik" badge in the list, in the quick view and in the packing queue, and the "Channel" filter can show only them. MG Orders only reads the Empik number of the order; importing orders and sending the parcel data to Empik stay in that plugin.
* Empik: every preview of a change to "Completed" (list, bulk change, packing, rules, MG Agent) says that the Empik plugin will send the shipping confirmation to Empik, and asks for the tracking number for Empik first when it is missing.
* Empik: the quick view shows the Empik order number, the Empik delivery, the pickup point, NIP, cash on delivery and the tracking number for Empik; that tracking number is also a shipment with the source "Empik". The packing queue puts Empik orders by their "ship by" time.

= 0.9.1 =
* Packing: every account has a package counter since the beginning (for the MG OMS Desktop app); packing done before is added once in the background. The day summary gives the account of each person. The counter is in the personal data export and erasing.
* Packing: after a partial refund only the pieces still to send are packed and picked; a line refunded in full is left out.
* Packing queue: an order with a "send by" time of its sales channel (for example Allegro) is sorted by that time, so the most urgent is on top.
* "Sent today" counts also the status set after packing (for example an own "Sent"), not only "Completed".
* The pick list of the MG OMS apps takes the same statuses as the packing queue and gives the number of all orders to pick.
* MG OMS Center dashboard: "Employees and apps" as a tab of the dashboard; in the MG OMS apps the packages of an account since the beginning, the results of the day right after packing, order details with the order's own currency, search by tracking number and MG Magazyn kits split in the pick list.

= 0.9.0 =
* New: packing assistant on the Packing tab. A queue of orders to pack (the ones waiting too long on top), "Next order" and a "being packed by …" marker, so two people never pack the same order (no status change; it ends 30 minutes after the last scan; a shop manager can take it over). An order opens by its number or by the tracking number from a label.
* Packing: a progress bar, a typed quantity before one scan for many pieces, products without shipping packed by themselves, products in the order of their warehouse locations (A2 before A11) when a warehouse plugin gives them, packed items to the bottom (option).
* New: command cards to print (Next order, Finish packing, Stop packing, Ship) for working with the scanner only; the order number as a barcode on packing slips.
* New: packing history (who packed, how long it took, at which station) in the Log and in the quick view, and the rule event "Order packed".
* The yellow "Ship with InPost" button (your own InPost contract) works only when the official InPost PL plugin is switched on and set up; otherwise a greyed-out button says what is missing, only for orders sent with InPost. Other plugins can add their own coloured button (for example "Wysyłam z Allegro" of MG Allegro). The buttons are also in the List.
* Sales channels: a channel badge next to the order and a "Channel" filter in the List, when a sales module (for example MG Allegro) reports its channel.
* Paid own statuses count as sales in the MG OMS Mobile app.
* MG OMS Center dashboard: data for the MG OMS Mobile and MG OMS Desktop apps (read only on the phone).
* New: refunds in the quick view, like on the WooCommerce order screen: products and quantities, shipping or an extra amount; the money goes back through the payment gateway when it can, otherwise the refund is recorded by hand. Products can go back on stock. A preview shows the amount and the e-mail to the customer before anything happens.
* New: order actions in the quick view: send the order details to the customer or the new order e-mail to the shop again, plus the actions other plugins add to the WooCommerce order screen.
* New: edit the customer's data and the billing and shipping addresses in the quick view, with a preview of the changes and "Undo" for the last change (for 24 hours). The Log keeps only which fields changed, not the data.
* New: the payment transaction number and, for an order waiting for payment, the payment link to copy or send to the customer.
* The Polish translation follows the Polish WordPress glossary.

= 0.8.1 =
* The MG OMS logo in the header and on the About tab instead of the plain "MG" letters.
* The address of the bulk change preview in the List is checked more strictly (Plugin Check).

= 0.8.0 =
* Bulk status change in the List shows a preview first: every order with its present and new status and the e-mails WooCommerce will send. Nothing changes until you confirm.
* "Undo…" above the list brings the orders of the last bulk change back to their previous status (for one day, after the same preview). Orders changed again in the meantime are left as they are.
* The quick view of an order shows its history from the Log, with a link to the full history.
* Log: "Download CSV" saves the entries with the chosen filters as a file for a spreadsheet.
* Saved views: save the filters of the Board or the List under a name and open them with one click (every user has their own).
* Personal data: the Log is in the WordPress privacy tools (export and erase personal data); removing the personal data of an order in WooCommerce also removes the texts of notes from its Log entries; a suggested text for the privacy policy.
* After installing again (the plugin deleted with its data kept), the Statuses tab offers to give orders back the own status they had before, with a preview.
* Rules: new events "Order waits in the status… for days" and "Parcel delivered"; conditions with several values (e.g. two countries), a carrier condition and a product SKU or EAN condition.

= 0.7.3 =
* MG OMS Center dashboard: the dashboard shows the latest version of every MG module, and the FAQ explains that paid MG modules include all future updates.

= 0.7.2 =
* MG OMS Center dashboard: an old link to the MG OMS Center dashboard opens the dashboard at its new address instead of a "not allowed" page.

= 0.7.1 =
* Own order statuses get the "mgoms-" prefix (for example "wc-mgoms-packed"), like every other name of the plugin.
* Style classes of the plugin screens use the full "mgoms-orders-" prefix.

= 0.7.0 =
* New rule conditions: "Products in the order" (only without shipping, e.g. digital or virtual products, or with products to ship) and "Product category" (also matches its subcategories). For example: paid orders with only digital products go straight to "Completed", the others to packing.
* Unique names in the code, as required by the WordPress.org plugin directory: all classes, constants, options, hooks, background tasks and order markers start with "mgoms_orders_" / "MGOMS_Orders_" (for developers: e.g. hooks "mgoms_orders_shipment_found", "mgoms_orders_pick_list_rows", tracking number meta "_mgoms_orders_tracking").
* MG OMS Center dashboard: internal names follow the WordPress.org rules; nothing changes for you.

= 0.6.0 =
* Deleting the plugin keeps its data: your own statuses and groups, the rules, the Log and the automatic backups stay, so installing it again brings everything back. To delete them too, tick "Also delete the data when the plugin is deleted" in Backup & transfer (administrators only, off by default). Deactivating the plugin never deletes anything.
* When the plugin is deleted, orders in your own statuses get a WooCommerce status: paid orders (with a payment date) go to "Processing" and the others to "On hold", so an unpaid order never looks paid. The order note names the old status and the customer gets no e-mail.
* After the plugin was off or deleted, parcels added in the meantime no longer start "Tracking number added" rules late.
* New look of the top bar, like the whole MG family: the family navy with the MG Orders pink in the corner, the version badge and the open tab (theme "MG Orders - pink"), with readable text contrast.
* MG OMS Center dashboard: new dashboard with module cards in their own colours (three in a row) and a card order of its own, separate from the menu; new "About MG OMS" tab.

= 0.5.0 =
* New: Packing tab – scan the order number, then every product (EAN or SKU) with any USB or Bluetooth barcode scanner. A beep and a message tell you right away when a product is not in the order or one too many; products without a code are confirmed by hand. "Finish packing" works only when everything matches: it adds a note to the order (how many items were scanned and how many confirmed by hand) and can set the next status. Also "Pack with a scanner" in the quick view and on the board.
* New: printable packing slips – one page per order with the shipping address, shipping method, payment, products with quantities and SKU (and warehouse location from a warehouse plugin) and the customer's note, without prices. From the board, the list and the quick view.
* New for developers: action "mgoms_orders_packed", class MGOMS_Orders_Packing; order lookup by the shown order number (MGOMS_Orders_Service::order_by_ref).
* MG Agent tasks (MG OMS Center task contract 1): find orders, order details, numbers, pick list, log, change status and save tracking number with preview, undo and the Agent operation in the Log. Used only by MG Agent, a separate plugin.
* MG OMS Center dashboard: small improvements.

= 0.4.2 =
* Plugin URI points to the plugin page (https://mgoms.pl/mg-orders/), the Author URI stays https://mgoms.pl (required by the WordPress.org directory).

= 0.4.1 =
* Ready for the WordPress.org directory: readme with screenshots, External services updated (the version check is switched in MG OMS Center → Settings), tested with WooCommerce 11.3.
* Tables in the Statuses, Rules, Log and List tabs are easier to read (spacing and lines).
* MG OMS Center dashboard: the MG OMS Center menu is collapsed by default (it can be kept open in its Settings), scripts are added the WordPress way; MG Reports card on the dashboard.

= 0.4.0 =
* New: parcels of the Furgonetka.pl, InPost PL and Apaczka plugins are shown in MG Orders (carrier, tracking number with link, parcel state) on the board, in the list and in the quick view, with a "Ship in …" button when such a plugin is active. Other shipping plugins can be added with the "mgoms_orders_shipment_sources" filter.
* New rule event "Tracking number added" (once per number, never for orders from before this version); {tracking_number} and {tracking_link} take the parcel from any source.
* List: filter "Shipment" (with or without a tracking number). Log: new parcels with the plugin they came from.
* Warehouse location of products (from a plugin such as MG Magazyn) in the quick view and in a pick list column; the pick list is then sorted by location.
* Tests: an automatic weekly check of the newest Furgonetka, InPost and Apaczka versions.
* Author shown as MG OMS (https://mgoms.pl). Contact address contact@mgoms.pl (Polish: kontakt@mgoms.pl) in the contact form and the FAQ. MG OMS Center dashboard: new MG OMS logo, dashboard tabs FAQ and About MG OMS, dashboard after login, hiding modules you do not have, who can see the dashboard.

= 0.3.0 =
* New: Backup & transfer tab. Download your statuses, groups and automation rules as one JSON file and load it in another shop.
* Loading always shows a preview first: what will be added or changed, which statuses of other plugins are missing, and which rules come in turned off (missing status, shipping or payment method). A different currency is reported.
* Loaded rules come in turned off by default; one button turns them on after a check. The last load can be undone (unless orders already use a status it added).
* Automatic backups once a day (when something changed) and before every load, the last 14 in a protected folder of the shop.
* MG OMS Center dashboard: the module offers export and import for the dashboard and MG Agent.
* MG OMS Center dashboard: Settings, Changelog and About tabs on the dashboard, version in the header, side menu names without "MG".

= 0.2.0 =
* New: automation rules (Rules tab). WHEN an order is new, paid or gets a status, IF the source, shipping method, payment method, country and total match, THEN change the status, add an internal note or a note to the customer (placeholders: order number, first name, total, tracking number and link).
* Rules run in the background (Action Scheduler), only for new events, never start themselves again (a chain stops after 10 rules), and "Order paid" starts once per order.
* "Check a rule on an order" shows which conditions match an existing order, without changing anything.
* New: operations log (Log tab). Every order status change with the date, time and who did it (a person, a rule or the system), also changes made outside MG Orders, plus new and paid orders, notes, tracking numbers, rule runs and settings changes. Filters by operation, order and date; entries kept for 90 days.
* Status changes made by rules fire the same MG Orders hooks as changes made by hand.
* Uninstall also removes the rules and the operations log table.

= 0.1.2 =
* MG OMS Center dashboard: optional check for new versions of MG modules on the dashboard (only after you agree, can be turned off), module cards lead to the module page on mgoms.pl.
* Readme: the optional version check is described under External services.

= 0.1.1 =
* Plugin Check: no errors or warnings (escaping in the MG OMS Center dashboard, pick list stylesheet enqueued, form and database checks).
* Translations load automatically from the plugin's languages folder; Polish plugin name without the word WooCommerce.
* MG OMS Center dashboard: MG Orders right under the Dashboard in the menu, new card description.
* Tests also pass with the WooCommerce posts order storage.

= 0.1.0 =
* Orders board: columns by status, drag and drop with the normal WooCommerce status change, confirmation before a customer e-mail, undo right after a move.
* Order statuses: own statuses with colours, status groups, order and board columns set in the Statuses tab, side panel with groups and order counts.
* Quick view: products with SKU and EAN, addresses, payment, shipping, customer note and order notes; status change, notes and tracking number without opening the order.
* Printable pick list for ticked orders (board, column or list).
* Tracking number with a carrier tracking link in the "Completed order" e-mail, on the customer's account and on the order screen.
* Filters: search, product (name, SKU, EAN), status, shipping method, payment method, shipping country, order source; source badge for each order.
* List view with bulk status change (large sets in the background) and pick list.
* MG OMS Center dashboard tile: new, to pack, waiting too long, shipped today.
* HPOS and posts storage supported; every change leaves an order note.
* English source with a Polish translation.

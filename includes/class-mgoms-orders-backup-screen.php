<?php
/**
 * Backup & transfer tab: download a backup, load one (preview first), undo the last load, automatic backups.
 * The screen only calls MGOMS_Orders_Backup; every form has a nonce and checks the capability there.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Backup_Screen {

	public static function init() {
		foreach ( array( 'download', 'preview', 'load', 'cancel', 'undo', 'turn_on', 'now', 'get', 'uninstall' ) as $a ) {
			add_action( 'admin_post_mgoms_orders_backup_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
	}

	private static function key() {
		return 'mgoms_orders_backup_file_' . get_current_user_id();
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( MGOMS_Orders_Admin::url( 'backup', $args ) );
		exit;
	}

	/** Nonce and capability for every action. */
	private static function guard( $action ) {
		check_admin_referer( 'mgoms_orders_backup_' . $action );
		$can = MGOMS_Orders_Backup::check_cap();
		if ( is_wp_error( $can ) ) {
			wp_die( esc_html( $can->get_error_message() ), 403 );
		}
	}

	private static function send( $name, $content ) {
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $name ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file to download.
		exit;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- every action below calls guard() first (check_admin_referer + capability).

	private static function posted_parts() {
		return isset( $_POST['parts'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['parts'] ) ) : array();
	}

	public static function action_download() {
		self::guard( 'download' );
		$parts = self::posted_parts();
		if ( ! $parts ) {
			MGOMS_Orders_Admin::notice( false, __( 'Choose at least one part.', 'mg-orders' ) );
			self::back();
		}
		self::send( MGOMS_Orders_Backup::file_name(), MGOMS_Orders_Backup::to_json( MGOMS_Orders_Backup::export( $parts ) ) );
	}

	public static function action_preview() {
		self::guard( 'preview' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the file is checked below and read only as JSON text.
		$f = $_FILES['file'] ?? null;
		if ( ! is_array( $f ) || ! empty( $f['error'] ) || empty( $f['tmp_name'] ) || ! is_uploaded_file( $f['tmp_name'] ) ) {
			MGOMS_Orders_Admin::notice( false, __( 'Choose a backup file (.json) first.', 'mg-orders' ) );
			self::back();
		}
		if ( (int) $f['size'] > MGOMS_Orders_Backup::MAX_SIZE ) {
			MGOMS_Orders_Admin::notice( false, __( 'The file is too big (more than 1 MB).', 'mg-orders' ) );
			self::back();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- uploaded temporary file, read as text.
		$data = MGOMS_Orders_Backup::read_text( (string) file_get_contents( $f['tmp_name'] ) );
		if ( is_wp_error( $data ) ) {
			MGOMS_Orders_Admin::notice( false, $data->get_error_message() );
			self::back();
		}
		$opts = array(
			'parts'      => self::posted_parts(),
			'rules_mode' => sanitize_key( wp_unslash( $_POST['rules_mode'] ?? 'merge' ) ),
			'rules_on'   => ! empty( $_POST['rules_on'] ),
		);
		set_transient( self::key(), array( 'data' => $data, 'opts' => $opts, 'file' => sanitize_file_name( (string) $f['name'] ) ), HOUR_IN_SECONDS );
		self::back( array( 'preview' => 1 ) );
	}

	public static function action_load() {
		self::guard( 'load' );
		$pending = get_transient( self::key() );
		delete_transient( self::key() );
		if ( ! is_array( $pending ) ) {
			MGOMS_Orders_Admin::notice( false, __( 'The preview has expired. Choose the file again.', 'mg-orders' ) );
			self::back();
		}
		$result = MGOMS_Orders_Backup::import( $pending['data'], false, $pending['opts'] );
		if ( is_wp_error( $result ) ) {
			MGOMS_Orders_Admin::notice( false, $result->get_error_message() );
		} else {
			MGOMS_Orders_Admin::notice( true, __( 'The backup is loaded. You can undo it below.', 'mg-orders' ) );
		}
		self::back();
	}

	public static function action_cancel() {
		self::guard( 'cancel' );
		delete_transient( self::key() );
		self::back();
	}

	public static function action_undo() {
		self::guard( 'undo' );
		$r = MGOMS_Orders_Backup::undo();
		MGOMS_Orders_Admin::notice( ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : __( 'The settings from before the load are back.', 'mg-orders' ) );
		self::back();
	}

	public static function action_turn_on() {
		self::guard( 'turn_on' );
		$r = MGOMS_Orders_Backup::turn_on_loaded();
		/* translators: %d: number of rules */
		MGOMS_Orders_Admin::notice( ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : sprintf( _n( '%d rule turned on.', '%d rules turned on.', $r, 'mg-orders' ), $r ) );
		self::back();
	}

	public static function action_now() {
		self::guard( 'now' );
		$file = MGOMS_Orders_Backup::save_auto( 'reczna' );
		MGOMS_Orders_Admin::notice( '' !== $file, '' !== $file ? __( 'Backup saved.', 'mg-orders' ) : __( 'The backup could not be saved (check that the uploads folder is writable).', 'mg-orders' ) );
		self::back();
	}

	public static function action_get() {
		self::guard( 'get' );
		$file = sanitize_file_name( wp_unslash( $_GET['file'] ?? '' ) );
		$path = MGOMS_Orders_Backup::backup_path( $file );
		if ( '' === $path ) {
			wp_die( esc_html__( 'There is no such backup.', 'mg-orders' ), 404 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own backup file.
		self::send( $file, (string) file_get_contents( $path ) );
	}

	/** Box “Also delete the data when the plugin is deleted” (MG family foundation, rule 10). Administrator only. */
	public static function action_uninstall() {
		check_admin_referer( 'mgoms_orders_backup_uninstall' );
		$r = MGOMS_Orders_Backup::set_delete_on_uninstall( ! empty( $_POST['delete_data'] ) );
		if ( is_wp_error( $r ) ) {
			wp_die( esc_html( $r->get_error_message() ), 403 );
		}
		// The message is shown in the section itself (the page opens there, below the top notices).
		wp_safe_redirect( MGOMS_Orders_Admin::url( 'backup', array( 'uninstall' => 1 ) ) . '#mgoms-orders-uninstall' );
		exit;
	}

	// phpcs:enable WordPress.Security.NonceVerification

	/* ------------------------------------------------------------------ tab */

	private static function form_open( $action, $multipart = false ) {
		printf( '<form method="post" action="%s"%s>', esc_url( admin_url( 'admin-post.php' ) ), $multipart ? ' enctype="multipart/form-data"' : '' );
		wp_nonce_field( 'mgoms_orders_backup_' . $action );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'mgoms_orders_backup_' . $action ) );
	}

	private static function part_boxes( array $checked = array() ) {
		foreach ( MGOMS_Orders_Backup::parts() as $key => $label ) {
			printf(
				'<label class="mgoms-orders-check"><input type="checkbox" name="parts[]" value="%s" %s> %s</label>',
				esc_attr( $key ),
				checked( ! $checked || in_array( $key, $checked, true ), true, false ),
				esc_html( $label )
			);
		}
	}

	public static function render() {
		?>
		<div class="mgoms-orders-admin-page-title">
			<h2><?php esc_html_e( 'Backup & transfer', 'mg-orders' ); ?></h2>
			<span class="mgoms-orders-admin-muted"><?php esc_html_e( 'Your statuses and rules in one file: a safety copy, and the same way of working in a new shop.', 'mg-orders' ); ?></span>
		</div>
		<?php
		$can = MGOMS_Orders_Backup::check_cap();
		if ( is_wp_error( $can ) ) {
			echo '<p>' . esc_html( $can->get_error_message() ) . '</p>';
			return;
		}
		$pending = get_transient( self::key() );
		if ( isset( $_GET['preview'] ) && is_array( $pending ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the stored preview of this user.
			self::preview( $pending );
			return;
		}
		$last = MGOMS_Orders_Backup::last_load();
		?>
		<?php if ( $last ) : ?>
			<section class="mgoms-orders-admin-card">
				<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'undo', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Last load', 'mg-orders' ); ?></h3>
				<p>
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'A backup was loaded on %s. The settings from before it were saved.', 'mg-orders' ), wp_date( get_option( 'date_format' ) . ' H:i', (int) $last['time'] ) ) );
					?>
				</p>
				<div class="mgoms-orders-statuses-new">
					<?php if ( ! empty( $last['turn_on'] ) ) : ?>
						<?php self::form_open( 'turn_on' ); ?>
						<button class="button button-primary">
							<?php
							/* translators: %d: number of rules */
							echo esc_html( sprintf( _n( 'Turn on %d loaded rule', 'Turn on %d loaded rules', count( $last['turn_on'] ), 'mg-orders' ), count( $last['turn_on'] ) ) );
							?>
						</button>
						</form>
					<?php endif; ?>
					<?php self::form_open( 'undo' ); ?>
					<button class="button" data-mgoms-orders-confirm="<?php esc_attr_e( 'Bring back the statuses and rules from before the load?', 'mg-orders' ); ?>"><?php esc_html_e( 'Undo the last load', 'mg-orders' ); ?></button>
					</form>
				</div>
				<?php if ( ! empty( $last['turn_on'] ) ) : ?>
					<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'Loaded rules come in turned off. Check them (Rules tab → Check a rule on an order), then turn them on.', 'mg-orders' ); ?></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>

		<section class="mgoms-orders-admin-card">
			<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'download', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Download a backup', 'mg-orders' ); ?></h3>
			<?php self::form_open( 'download' ); ?>
			<div class="mgoms-orders-statuses-new">
				<?php self::part_boxes(); ?>
				<button class="button button-primary"><?php esc_html_e( 'Download backup', 'mg-orders' ); ?></button>
			</div>
			</form>
			<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'In the file: your own statuses and groups, the colours and groups of all statuses, and the automation rules. Not in the file: orders, customers, notes, tracking numbers and the Log; they belong to the shop and are in a normal site backup.', 'mg-orders' ); ?></p>
		</section>

		<section class="mgoms-orders-admin-card">
			<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'upload', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Load a backup', 'mg-orders' ); ?></h3>
			<?php self::form_open( 'preview', true ); ?>
			<div class="mgoms-orders-statuses-new">
				<label><span><?php esc_html_e( 'Backup file', 'mg-orders' ); ?></span><input type="file" name="file" accept=".json,application/json" required></label>
				<?php self::part_boxes(); ?>
			</div>
			<div class="mgoms-orders-statuses-new">
				<label><span><?php esc_html_e( 'Rules', 'mg-orders' ); ?></span>
					<select name="rules_mode">
						<option value="merge"><?php esc_html_e( 'Add, and replace rules with the same name', 'mg-orders' ); ?></option>
						<option value="replace"><?php esc_html_e( 'Replace all rules', 'mg-orders' ); ?></option>
					</select>
				</label>
				<label class="mgoms-orders-check"><input type="checkbox" name="rules_on" value="1"> <?php esc_html_e( 'Turn the loaded rules on right away', 'mg-orders' ); ?></label>
				<button class="button button-primary"><?php esc_html_e( 'Show what will change', 'mg-orders' ); ?></button>
			</div>
			</form>
			<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'Nothing is saved before you confirm the preview. Statuses are added or changed, never deleted. Before loading, the current settings are backed up, so the load can be undone.', 'mg-orders' ); ?></p>
		</section>

		<?php self::auto_list(); ?>
		<?php
	}

	private static function auto_list() {
		$list = MGOMS_Orders_Backup::auto_backups();
		$last = MGOMS_Orders_Backup::last_backup();
		?>
		<section class="mgoms-orders-admin-card">
			<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'save', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Automatic backups', 'mg-orders' ); ?></h3>
			<p>
				<?php
				echo esc_html( $last
					/* translators: %s: date and time */
					? sprintf( __( 'Last backup: %s.', 'mg-orders' ), wp_date( get_option( 'date_format' ) . ' H:i', $last ) )
					: __( 'No backup yet.', 'mg-orders' ) );
				echo ' ';
				/* translators: %d: number of backups kept */
				echo esc_html( sprintf( __( 'Once a day (when something changed) and before every load; the last %d are kept in a protected folder of the shop.', 'mg-orders' ), MGOMS_Orders_Backup::KEEP ) );
				?>
			</p>
			<?php if ( $list ) : ?>
				<ul class="mgoms-orders-backups">
					<?php foreach ( $list as $b ) : ?>
						<li>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mgoms_orders_backup_get&file=' . rawurlencode( $b['file'] ) ), 'mgoms_orders_backup_get' ) ); ?>"><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' H:i', $b['time'] ) ); ?></a>
							<span class="mgoms-orders-admin-muted"><?php echo esc_html( self::reason( $b['file'] ) . ' · ' . size_format( $b['size'] ) ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php self::form_open( 'now' ); ?>
			<button class="button"><?php esc_html_e( 'Back up now', 'mg-orders' ); ?></button>
			</form>
			<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'Deleting the plugin keeps these backups, unless you tick “Also delete the data when the plugin is deleted” below.', 'mg-orders' ); ?></p>
		</section>
		<?php
		self::uninstall_panel();
	}

	/** Section “Deleting the plugin”: what deleting the plugin keeps, and the box to delete the data too. Administrator only. */
	private static function uninstall_panel() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$on    = MGOMS_Orders_Backup::delete_on_uninstall();
		$saved = isset( $_GET['uninstall'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only a message.
		?>
		<section class="mgoms-orders-admin-card" id="mgoms-orders-uninstall">
			<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'trash', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Deleting the plugin', 'mg-orders' ); ?></h3>
			<?php if ( $saved ) : ?>
				<p role="status" class="mgoms-orders-contact-notice is-ok">
					<?php
					echo esc_html(
						$on
							? __( 'Saved: deleting the plugin will also delete its data. Orders, their notes and tracking numbers stay.', 'mg-orders' )
							: __( 'Saved: deleting the plugin will keep its data, and installing it again brings everything back.', 'mg-orders' )
					);
					?>
				</p>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'Deactivating the plugin never deletes anything.', 'mg-orders' ); ?></strong>
				<?php esc_html_e( 'Deleting the plugin (Plugins → Delete) also keeps its data: your own statuses and groups, the automation rules, the Log and the automatic backups. After you install it again, MG Orders works as before. Only its scheduled background tasks and temporary data are removed.', 'mg-orders' ); ?></p>
			<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'Orders, their notes and tracking numbers always stay. Orders in your own statuses are always moved with a note naming the old status: to “Processing” when the order was paid (WooCommerce saved its payment date), otherwise to “On hold”, because without the plugin WooCommerce does not know these statuses and would hide such orders from its lists.', 'mg-orders' ); ?></p>
			<?php self::form_open( 'uninstall' ); ?>
			<p><label class="mgoms-orders-check"><input type="checkbox" name="delete_data" value="1" <?php checked( $on ); ?> aria-describedby="mgoms-orders-uninstall-warning"> <?php esc_html_e( 'Also delete the data when the plugin is deleted', 'mg-orders' ); ?></label></p>
			<p class="mgoms-orders-admin-muted" id="mgoms-orders-uninstall-warning"><?php esc_html_e( 'When ticked, deleting the plugin removes its statuses and groups, rules, Log and automatic backups. This cannot be undone, so download a backup first.', 'mg-orders' ); ?></p>
			<button class="button"><?php esc_html_e( 'Save', 'mg-orders' ); ?></button>
			</form>
		</section>
		<?php
	}

	private static function reason( $file ) {
		if ( false !== strpos( $file, '-przed-wczytaniem-' ) ) {
			return __( 'before a load', 'mg-orders' );
		}
		if ( false !== strpos( $file, '-reczna-' ) ) {
			return __( 'made by hand', 'mg-orders' );
		}
		return __( 'daily', 'mg-orders' );
	}

	private static function preview( array $pending ) {
		$report = MGOMS_Orders_Backup::import( $pending['data'], true, $pending['opts'] );
		$parts  = MGOMS_Orders_Backup::parts();
		?>
		<section class="mgoms-orders-admin-card">
			<h3><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'eye', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span> <?php esc_html_e( 'Preview: what will change', 'mg-orders' ); ?></h3>
			<p>
				<?php
				/* translators: 1: file name, 2: plugin version, 3: date */
				echo esc_html( sprintf( __( 'File %1$s, made by MG Orders %2$s on %3$s.', 'mg-orders' ), $pending['file'], $pending['data']['wersja_modulu'], $pending['data']['utworzono'] ? wp_date( get_option( 'date_format' ) . ' H:i', strtotime( $pending['data']['utworzono'] ) ) : '–' ) );
				?>
			</p>
			<?php if ( is_wp_error( $report ) ) : ?>
				<p class="mgoms-orders-contact-notice is-error"><?php echo esc_html( $report->get_error_message() ); ?></p>
			<?php else : ?>
				<?php foreach ( $report['notes'] as $note ) : ?>
					<p class="mgoms-orders-contact-notice is-error"><?php echo esc_html( $note ); ?></p>
				<?php endforeach; ?>
				<?php if ( isset( $report['statusy'] ) ) : ?>
					<h4><?php echo esc_html( $parts['statusy'] ); ?></h4>
					<?php
					self::list_block( __( 'Added', 'mg-orders' ), $report['statusy']['added'] );
					self::list_block( __( 'Changed', 'mg-orders' ), $report['statusy']['changed'] );
					self::list_block( __( 'Not in this shop (skipped)', 'mg-orders' ), $report['statusy']['missing'] );
					/* translators: %d: number of statuses */
					echo '<p class="mgoms-orders-admin-muted">' . esc_html( sprintf( __( 'Without changes: %d.', 'mg-orders' ), $report['statusy']['same'] ) ) . '</p>';
					?>
				<?php endif; ?>
				<?php if ( isset( $report['reguly'] ) ) : ?>
					<h4><?php echo esc_html( $parts['reguly'] ); ?></h4>
					<?php
					self::list_block( __( 'Added', 'mg-orders' ), $report['reguly']['added'] );
					self::list_block( __( 'Replace rules with the same name', 'mg-orders' ), $report['reguly']['replaced'] );
					self::list_block( __( 'Deleted (replace all)', 'mg-orders' ), $report['reguly']['removed'] );
					self::list_block( __( 'Come in turned off', 'mg-orders' ), $report['reguly']['off'] );
					if ( $report['reguly']['to_turn_on'] ) {
						echo '<p class="mgoms-orders-admin-muted">' . esc_html__( 'All loaded rules come in turned off; after the load you can turn them on with one button.', 'mg-orders' ) . '</p>';
					}
					?>
				<?php endif; ?>
			<?php endif; ?>
			<div class="mgoms-orders-statuses-new">
				<?php if ( ! is_wp_error( $report ) ) : ?>
					<?php self::form_open( 'load' ); ?>
					<button class="button button-primary"><?php esc_html_e( 'Load', 'mg-orders' ); ?></button>
					</form>
				<?php endif; ?>
				<?php self::form_open( 'cancel' ); ?>
				<button class="button"><?php esc_html_e( 'Cancel', 'mg-orders' ); ?></button>
				</form>
			</div>
		</section>
		<?php
	}

	private static function list_block( $title, array $items ) {
		if ( ! $items ) {
			return;
		}
		echo '<p><strong>' . esc_html( $title ) . ' (' . (int) count( $items ) . ')</strong></p><ul class="mgoms-orders-backup-list">';
		foreach ( $items as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
	}
}

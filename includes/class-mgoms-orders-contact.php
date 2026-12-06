<?php
/**
 * "Contact the author" form – same receiver and rules as MG Importownik.
 * Manual messages only: nothing is sent on page load.
 */

defined( 'ABSPATH' ) || exit;

final class MGOMS_Orders_Contact {

	const ENDPOINT = 'https://mgoms.pl/wp-json/mg-programy/v1/kontakt';
	const PRODUCT  = 'mg-orders';

	public static function init() {
		add_action( 'admin_post_mgoms_orders_contact', array( __CLASS__, 'submit' ) );
	}

	/** Receiver topic keys (must match the receiver) => label. */
	public static function topics() {
		return array(
			'blad'       => __( 'Bug report', 'mg-orders' ),
			'propozycja' => __( 'Change proposal', 'mg-orders' ),
			'pytanie'    => __( 'Question', 'mg-orders' ),
		);
	}

	private static function key() {
		return 'mgoms_orders_contact_' . get_current_user_id();
	}

	public static function render() {
		$saved = get_transient( self::key() );
		$data  = is_array( $saved ) ? ( $saved['data'] ?? array() ) : array();
		$data += array(
			'email'      => wp_get_current_user()->user_email,
			'topic'      => 'blad',
			'message'    => '',
			'request_id' => wp_generate_uuid4(),
		);
		?>
		<details class="mgoms-orders-fold mgoms-orders-contact" id="mgoms-orders-contact" <?php echo $saved ? 'open' : ''; ?>>
			<summary>
				<strong><span class="mgoms-orders-sq"><?php echo MGOMS_Orders_Admin::icon( 'mail', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup of ICONS. ?></span><?php esc_html_e( 'Report a bug or an idea', 'mg-orders' ); ?></strong>
				<small><?php esc_html_e( 'Write to the author without leaving the panel.', 'mg-orders' ); ?></small>
			</summary>
			<div class="mgoms-orders-fold-body">
			<p>
				<?php
				/* translators: %s: plugin version */
				echo wp_kses( sprintf( __( 'Version: <strong>%s</strong>. Write to the author without leaving the panel.', 'mg-orders' ), esc_html( MGOMS_ORDERS_RELEASE ) ), array( 'strong' => array() ) );
				?>
			</p>
			<?php if ( ! empty( $saved['notice'] ) ) : ?>
				<p role="status" class="mgoms-orders-contact-notice <?php echo ! empty( $saved['ok'] ) ? 'is-ok' : 'is-error'; ?>"><?php echo esc_html( $saved['notice'] ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'mgoms_orders_contact' ); ?>
				<input type="hidden" name="action" value="mgoms_orders_contact">
				<input type="hidden" name="request_id" value="<?php echo esc_attr( $data['request_id'] ); ?>">
				<label>
					<span><?php esc_html_e( 'Type of message', 'mg-orders' ); ?></span>
					<select name="topic">
						<?php foreach ( self::topics() as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $data['topic'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'Your e-mail for the reply', 'mg-orders' ); ?></span>
					<input type="email" name="email" autocomplete="email" maxlength="254" required value="<?php echo esc_attr( $data['email'] ); ?>">
				</label>
				<label>
					<span><?php esc_html_e( 'Message', 'mg-orders' ); ?></span>
					<textarea name="message" rows="7" minlength="10" maxlength="6000" required><?php echo esc_textarea( $data['message'] ); ?></textarea>
				</label>
				<p class="mgoms-orders-admin-muted"><?php esc_html_e( 'You will send the e-mail address, type, message and plugin version to MG OMS (mgoms.pl). Settings, the shop address and product data are not attached. Do not enter passwords or tokens.', 'mg-orders' ); ?></p>
				<button class="button button-primary"><?php esc_html_e( 'Send message', 'mg-orders' ); ?></button>
				<?php
				// The project address: "contact@mgoms.pl" in English, "kontakt@mgoms.pl" in the Polish translation.
				$mgoms_orders_mail = __( 'contact@mgoms.pl', 'mg-orders' );
				?>
				<p class="mgoms-orders-admin-muted">
					<?php
					echo wp_kses(
						/* translators: %s: e-mail address of MG OMS */
						sprintf( __( 'You can also write to %s.', 'mg-orders' ), '<a href="' . esc_url( 'mailto:' . antispambot( $mgoms_orders_mail ) ) . '">' . esc_html( antispambot( $mgoms_orders_mail ) ) . '</a>' ),
						array( 'a' => array( 'href' => array() ) )
					);
					?>
				</p>
			</form>
			</div>
		</details>
		<?php
	}

	public static function submit() {
		if ( ! current_user_can( MGOMS_Orders_Service::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'mg-orders' ) );
		}
		check_admin_referer( 'mgoms_orders_contact' );

		$data    = array();
		$ok      = false;
		$notice  = '';
		try {
			foreach ( array( 'email', 'topic', 'message', 'request_id' ) as $field ) {
				$raw = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated right below and field by field after the loop.
				if ( ! is_string( $raw ) || strlen( $raw ) > 25000 ) {
					throw new RuntimeException( __( 'Invalid form fields.', 'mg-orders' ) );
				}
				$data[ $field ] = trim( $raw );
			}
			$data['message'] = trim( wp_strip_all_tags( $data['message'] ) );
			if ( ! is_email( $data['email'] ) || strlen( $data['email'] ) > 254 || preg_match( '/[\r\n]/', $data['email'] )
				|| ! isset( self::topics()[ $data['topic'] ] )
				|| mb_strlen( $data['message'] ) < 10 || mb_strlen( $data['message'] ) > 6000
				|| ! preg_match( '/^[a-f0-9-]{36}$/Di', $data['request_id'] ) ) {
				throw new RuntimeException( __( 'Check the e-mail, type and message (10–6000 characters).', 'mg-orders' ) );
			}

			$limit = self::key() . '_rate';
			$count = (int) get_transient( $limit );
			if ( $count >= 5 ) {
				throw new RuntimeException( __( 'Message limit reached. Your text is kept – try again in 15 minutes.', 'mg-orders' ) );
			}
			set_transient( $limit, $count + 1, 900 );

			$response = wp_safe_remote_post( self::ENDPOINT, array(
				'timeout'             => 20,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 8192,
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => wp_json_encode( $data + array( 'product' => self::PRODUCT, 'version' => MGOMS_ORDERS_RELEASE ), JSON_UNESCAPED_UNICODE ),
			) );
			if ( is_wp_error( $response ) ) {
				throw new RuntimeException( __( 'Sending could not be confirmed. Your text is kept – you can send the same message again.', 'mg-orders' ) );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( in_array( $status, array( 200, 202 ), true ) && true === ( $body['accepted'] ?? false ) && ( $body['request_id'] ?? '' ) === $data['request_id'] ) {
				$ok     = true;
				$notice = __( 'Message accepted for sending. You will receive the reply at the e-mail you entered.', 'mg-orders' );
			} elseif ( 404 === $status ) {
				$notice = __( 'The receiver is not active yet. The author has to enable it on his site.', 'mg-orders' );
			} elseif ( 429 === $status ) {
				$notice = __( 'The form limit was reached. Your text is kept – try again later.', 'mg-orders' );
			} elseif ( 400 === $status ) {
				$notice = __( 'The receiver rejected the data. Check the message and remove any passwords or keys.', 'mg-orders' );
			} else {
				$notice = __( 'Sending could not be confirmed. Your text is kept – you can send the same message again.', 'mg-orders' );
			}
		} catch ( Throwable $e ) {
			$notice = $e->getMessage();
		}

		set_transient( self::key(), array( 'notice' => $notice, 'ok' => $ok, 'data' => $ok ? array() : $data ), 600 );
		wp_safe_redirect( MGOMS_Orders_Admin::url( 'contact' ) ); // About tab, #mgoms-orders-contact.
		exit;
	}
}

<?php
defined( 'ABSPATH' ) || exit;

/**
 * Passcode Protection module.
 *
 * A button can require a passcode before the download starts.
 * The code can be entered via an inline form or pre-supplied in the page URL
 * as ?qdb_code=<code> (useful for sharing links).
 *
 * Verification is server-side: the expected passcode is read from the button
 * registry (never from the browser), and a successful entry sets a signed,
 * HttpOnly cookie bound to that button. The download endpoint refuses to serve
 * a passcode-protected file without a valid cookie.
 *
 * Shortcode attributes:
 *   passcode         — the required code
 *   passcode_label   — input label
 *   passcode_btn_txt — submit button text
 *   passcode_error   — wrong code error message
 */
class QDBP_Passcode {

	/** Failed attempts allowed per IP + button within the window. */
	const MAX_ATTEMPTS   = 10;
	const ATTEMPT_WINDOW = 900; // 15 minutes.

	public static function init() {
		add_filter( 'qdb_shortcode_atts',   array( __CLASS__, 'register_atts' ), 10, 2 );
		add_filter( 'qdb_button_data_atts', array( __CLASS__, 'add_data_attr' ), 10, 2 );
		add_action( 'qdb_gate_html',        array( __CLASS__, 'output_gate_html' ) );
		add_filter( 'qdbp_localize_data',   array( __CLASS__, 'localize_data' ) );

		add_action( 'wp_ajax_qdbp_verify_passcode',        array( __CLASS__, 'handle_ajax' ) );
		add_action( 'wp_ajax_nopriv_qdbp_verify_passcode', array( __CLASS__, 'handle_ajax' ) );
	}

	public static function register_atts( $atts, $raw = array() ) {
		$atts['passcode']         = isset( $raw['passcode'] )         ? $raw['passcode']         : '';
		$atts['passcode_label']   = isset( $raw['passcode_label'] )   ? $raw['passcode_label']   : __( 'Enter passcode to download', 'quick-download-button' );
		$atts['passcode_btn_txt'] = isset( $raw['passcode_btn_txt'] ) ? $raw['passcode_btn_txt'] : __( 'Unlock', 'quick-download-button' );
		$atts['passcode_error']   = isset( $raw['passcode_error'] )   ? $raw['passcode_error']   : __( 'Incorrect passcode. Please try again.', 'quick-download-button' );
		return $atts;
	}

	public static function add_data_attr( $extra, $atts ) {
		if ( empty( $atts['passcode'] ) ) return $extra;

		$post_id = isset( $atts['qdb_post_id'] ) ? (int) $atts['qdb_post_id'] : 0;
		$ref     = isset( $atts['qdb_ref'] ) ? $atts['qdb_ref'] : '';

		// Auto-unlock via URL param.
		$url_code = isset( $_GET['qdb_code'] ) ? sanitize_text_field( wp_unslash( $_GET['qdb_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// The gate is only skipped when the signed cookie could actually be set.
		if ( $ref && $url_code && hash_equals( sanitize_text_field( (string) $atts['passcode'] ), $url_code ) && self::set_unlock_cookie( $post_id, $ref ) ) {
			$_COOKIE[ self::cookie_key( $ref ) ] = self::cookie_value( $post_id, $ref );
			return $extra;
		}

		if ( $ref && self::is_unlocked( $post_id, $ref ) ) return $extra;

		$extra['data-qdb-passcode'] = '1';
		return $extra;
	}

	public static function output_gate_html( $atts ) {
		if ( empty( $atts['passcode'] ) ) return;
		$post_id = isset( $atts['qdb_post_id'] ) ? (int) $atts['qdb_post_id'] : 0;
		$ref     = isset( $atts['qdb_ref'] ) ? $atts['qdb_ref'] : '';
		if ( $ref && self::is_unlocked( $post_id, $ref ) ) return;
		?>
		<div class="qdbp-gate qdbp-passcode-gate" hidden>
			<form class="qdbp-passcode-form">
				<label class="qdbp-gate-label"><?php echo esc_html( $atts['passcode_label'] ); ?></label>
				<div class="qdbp-passcode-field-row">
					<input type="password" class="qdbp-passcode-input" placeholder="••••••" required />
					<button type="submit" class="qdbp-gate-submit"><?php echo esc_html( $atts['passcode_btn_txt'] ); ?></button>
				</div>
				<div class="qdbp-gate-error" hidden></div>
			</form>
		</div>
		<?php
	}

	public static function handle_ajax() {
		check_ajax_referer( 'qdbp_nonce', 'security' );

		$submitted = isset( $_POST['passcode'] ) ? sanitize_text_field( wp_unslash( $_POST['passcode'] ) ) : '';
		$post_id   = isset( $_POST['post_id'] )  ? absint( $_POST['post_id'] ) : 0;
		$ref       = isset( $_POST['ref'] )      ? sanitize_key( wp_unslash( $_POST['ref'] ) ) : '';

		$button = $ref ? QDBP_Button_Registry::get( $post_id, $ref ) : null;

		if ( ! $submitted || ! $button || empty( $button['passcode_hash'] ) || ! QDBP_Button_Registry::can_access_post( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request. Please refresh the page and try again.', 'quick-download-button' ) ) );
		}

		$ip           = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$attempts_key = 'qdbp_pc_fail_' . md5( $ip . '|' . $post_id . '|' . $ref );
		$attempts     = (int) get_transient( $attempts_key );

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please try again later.', 'quick-download-button' ) ) );
		}

		if ( ! hash_equals( $button['passcode_hash'], QDBP_Button_Registry::hash_passcode( $submitted ) ) ) {
			set_transient( $attempts_key, $attempts + 1, self::ATTEMPT_WINDOW );
			$error_msg = ! empty( $button['passcode_error'] )
				? $button['passcode_error']
				: __( 'Incorrect passcode. Please try again.', 'quick-download-button' );
			wp_send_json_error( array( 'message' => $error_msg ) );
		}

		delete_transient( $attempts_key );
		self::set_unlock_cookie( $post_id, $ref );
		wp_send_json_success();
	}

	private static function cookie_key( $ref ) {
		return 'qdbp_pc_' . $ref;
	}

	private static function cookie_value( $post_id, $ref ) {
		return hash_hmac( 'sha256', 'qdbp_passcode_unlock|' . (int) $post_id . '|' . $ref, wp_salt( 'auth' ) );
	}

	/**
	 * Has the visitor entered the correct passcode for this button?
	 *
	 * @param int    $post_id Post ID.
	 * @param string $ref     Button ref.
	 * @return bool
	 */
	public static function is_unlocked( $post_id, $ref ) {
		$key = self::cookie_key( $ref );
		if ( empty( $_COOKIE[ $key ] ) || ! is_string( $_COOKIE[ $key ] ) ) {
			return false;
		}
		return hash_equals( self::cookie_value( $post_id, $ref ), sanitize_text_field( wp_unslash( $_COOKIE[ $key ] ) ) );
	}

	private static function set_unlock_cookie( $post_id, $ref ) {
		if ( headers_sent() ) {
			return false;
		}
		$expiry = time() + ( 30 * DAY_IN_SECONDS );
		return setcookie( self::cookie_key( $ref ), self::cookie_value( $post_id, $ref ), $expiry, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
	}

	public static function localize_data( $data ) {
		$data['passcode_ajax'] = 'qdbp_verify_passcode';
		return $data;
	}
}

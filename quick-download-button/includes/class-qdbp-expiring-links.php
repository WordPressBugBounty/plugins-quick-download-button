<?php
defined( 'ABSPATH' ) || exit;

/**
 * Expiring / Signed Links module.
 *
 * Generates HMAC-signed download tokens that expire after a time window
 * and/or a maximum number of clicks. The signed token is validated in
 * qdb_can_download before the file is served (cannot be bypassed).
 *
 * Flow:
 *   1. Render time — injects data-qdb-expiry="1" onto the button; expiry
 *      settings are part of the button's registry entry.
 *   2. JS click    — frontend calls AJAX qdbp_get_token (post + ref) to obtain
 *      a signed token, then appends &qdbp_token=TOKEN to the download URL.
 *   3. Server side — consume_request_token() is called by the download
 *      endpoint; a missing, foreign, expired or used-up token is refused.
 *
 * Shortcode attributes: expiry_hours, expiry_clicks, expiry_msg
 * Block attributes:     expiryHours,  expiryClicks,  expiryMsg
 */
class QDBP_Expiring_Links {

    const OPTION_SECRET  = 'qdbp_link_secret';
    const TABLE          = 'qdb_link_tokens';
    const SETTINGS_TTL   = DAY_IN_SECONDS;

    public static function init() {
        // Ensure a persistent HMAC secret exists.
        if ( ! get_option( self::OPTION_SECRET ) ) {
            update_option( self::OPTION_SECRET, wp_generate_password( 64, true, true ) );
        }

        add_filter( 'qdb_shortcode_atts',   array( __CLASS__, 'register_atts'  ), 10, 2 );
        add_filter( 'qdb_button_data_atts', array( __CLASS__, 'add_data_attr'  ), 10, 2 );

        add_action( 'wp_ajax_qdbp_get_token',        array( __CLASS__, 'ajax_get_token' ) );
        add_action( 'wp_ajax_nopriv_qdbp_get_token', array( __CLASS__, 'ajax_get_token' ) );

        // Piggyback on the existing daily cleanup cron.
        add_action( 'qdbp_daily_cleanup', array( __CLASS__, 'cleanup_expired_tokens' ) );
    }

    // ── Shortcode attribute registration ───────────────────────────────────

    public static function register_atts( $atts, $raw = array() ) {
        $atts['expiry_hours']  = isset( $raw['expiry_hours'] )  ? (int) $raw['expiry_hours']  : 0;
        $atts['expiry_clicks'] = isset( $raw['expiry_clicks'] ) ? (int) $raw['expiry_clicks'] : 0;
        $atts['expiry_msg']    = isset( $raw['expiry_msg'] )
            ? $raw['expiry_msg']
            : __( 'This download link has expired.', 'quick-download-button' );
        return $atts;
    }

    // ── Shortcode: inject data-qdb-expiry onto the button ──────────────────

    public static function add_data_attr( $extra, $atts ) {
        $hours  = (int) ( $atts['expiry_hours']  ?? 0 );
        $clicks = (int) ( $atts['expiry_clicks'] ?? 0 );

        if ( $hours <= 0 && $clicks <= 0 ) return $extra;

        $extra['data-qdb-expiry'] = '1';
        return $extra;
    }

    // ── AJAX: generate a token on demand ───────────────────────────────────

    public static function ajax_get_token() {
        check_ajax_referer( 'qdbp_nonce', 'security' );

        $post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
        $ref     = isset( $_POST['ref'] ) ? sanitize_key( wp_unslash( $_POST['ref'] ) ) : '';
        $button  = $ref ? QDBP_Button_Registry::get( $post_id, $ref ) : null;

        if ( ! $button || ! QDBP_Button_Registry::can_access_post( $post_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid request. Please refresh the page and try again.', 'quick-download-button' ) ) );
        }

        if ( $button['expiry_hours'] <= 0 && $button['expiry_clicks'] <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'This button does not use expiring links.', 'quick-download-button' ) ) );
        }

        $token = self::generate_token(
            $button['btn_id'],
            (int) $button['expiry_hours'],
            (int) $button['expiry_clicks'],
            $button['expiry_msg']
        );

        wp_send_json_success( array( 'token' => $token ) );
    }

    // ── Token generation ───────────────────────────────────────────────────

    /**
     * Generate a signed token and store it in the DB.
     *
     * @param  string $btn_id
     * @param  int    $expiry_hours  0 = no time limit
     * @param  int    $expiry_clicks 0 = unlimited
     * @param  string $expiry_msg    Message shown when link has expired
     * @return string Opaque token to append to the redirect URL
     */
    public static function generate_token( $btn_id, $expiry_hours = 0, $expiry_clicks = 0, $expiry_msg = '' ) {
        global $wpdb;
        $secret  = get_option( self::OPTION_SECRET );
        $expires = $expiry_hours > 0 ? time() + ( $expiry_hours * HOUR_IN_SECONDS ) : 0;
        $token   = bin2hex( random_bytes( 16 ) );
        $sig     = hash_hmac( 'sha256', $token, $secret );

        $wpdb->insert(
            $wpdb->prefix . self::TABLE,
            array(
                'token'      => $token,
                'signature'  => $sig,
                'btn_id'     => $btn_id,
                'expires_at' => $expires > 0 ? gmdate( 'Y-m-d H:i:s', $expires ) : null,
                'max_clicks' => (int) $expiry_clicks,
                'click_count'=> 0,
                'expiry_msg' => $expiry_msg,
                'created_at' => current_time( 'mysql' ),
            ),
            array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s' )
        );
        return $token;
    }

    // ── Server-side enforcement ─────────────────────────────────────────────

    /**
     * Validate and consume the token in the download request.
     *
     * Called by the download endpoint with the registered button configuration.
     * Fails closed: when the button has expiry settings, a valid, unexpired
     * token issued for this same button is required. One click is claimed
     * atomically so concurrent requests cannot exceed max_clicks.
     *
     * @param  array $button Registered button configuration.
     * @return true|WP_Error
     */
    public static function consume_request_token( array $button ) {
        if ( (int) ( $button['expiry_hours'] ?? 0 ) <= 0 && (int) ( $button['expiry_clicks'] ?? 0 ) <= 0 ) {
            return true; // Not an expiring-link button.
        }

        $expired_msg = ! empty( $button['expiry_msg'] )
            ? $button['expiry_msg']
            : __( 'This download link has expired.', 'quick-download-button' );
        $invalid = new WP_Error( 'qdb_token_invalid', __( 'Invalid or expired download link. Please go back and click the download button again.', 'quick-download-button' ), array( 'status' => 403 ) );

        $token = isset( $_GET['qdbp_token'] ) ? sanitize_key( wp_unslash( $_GET['qdbp_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
            return $invalid;
        }

        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s LIMIT 1", $token ) ); // phpcs:ignore

        if ( ! $row ) {
            return $invalid;
        }

        $secret = get_option( self::OPTION_SECRET );
        if ( ! hash_equals( hash_hmac( 'sha256', $row->token, $secret ), $row->signature ) ) {
            return $invalid;
        }

        // The token must have been issued for this button.
        if ( ! hash_equals( (string) $button['btn_id'], (string) $row->btn_id ) ) {
            return $invalid;
        }

        if ( $row->expires_at && strtotime( $row->expires_at . ' UTC' ) < time() ) {
            return new WP_Error( 'qdb_token_expired', $expired_msg, array( 'status' => 403 ) );
        }

        // Atomically claim one click.
        $claimed = $wpdb->query( $wpdb->prepare( // phpcs:ignore
            "UPDATE {$table} SET click_count = click_count + 1 WHERE token = %s AND ( max_clicks = 0 OR click_count < max_clicks )",
            $token
        ) );

        if ( ! $claimed ) {
            return new WP_Error( 'qdb_token_used', $expired_msg, array( 'status' => 403 ) );
        }

        return true;
    }

    // ── Token cleanup ──────────────────────────────────────────────────────

    /**
     * Delete tokens that are no longer usable — expired by time or max clicks.
     * Called daily via the qdbp_daily_cleanup cron action.
     */
    public static function cleanup_expired_tokens() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->query( // phpcs:ignore
            $wpdb->prepare(
                "DELETE FROM {$table}
                 WHERE ( expires_at IS NOT NULL AND expires_at < %s )
                    OR ( max_clicks > 0 AND click_count >= max_clicks )",
                current_time( 'mysql', true ) // expires_at is stored in UTC.
            )
        );
    }

    // ── Table creation ─────────────────────────────────────────────────────

    public static function create_table() {
        global $wpdb;
        $table           = $wpdb->prefix . self::TABLE;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            token       VARCHAR(64)         NOT NULL,
            signature   VARCHAR(64)         NOT NULL,
            btn_id      VARCHAR(64)         NOT NULL DEFAULT '',
            expires_at  DATETIME            NULL,
            max_clicks  INT UNSIGNED        NOT NULL DEFAULT 0,
            click_count INT UNSIGNED        NOT NULL DEFAULT 0,
            expiry_msg  TEXT                NOT NULL,
            created_at  DATETIME            NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY token (token),
            KEY btn_id (btn_id)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }
}

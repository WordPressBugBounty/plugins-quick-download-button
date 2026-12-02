<?php
defined( 'ABSPATH' ) || exit;

/**
 * Download Limit module.
 *
 * Caps downloads per IP (and per user if logged in) over a rolling window.
 *
 * Enforcement happens at two layers:
 *  1. Render time  — injects data-qdb-limit-reached onto the button (UX only).
 *  2. Server side  — the download endpoint calls limit_reached() with the
 *                    button configuration from QDBP_Button_Registry, so the
 *                    limit cannot be skipped by omitting request parameters.
 *
 * Count logic: always checks by IP.  If the visitor is logged in, also checks
 * by user_id and uses the higher of the two counts.  This prevents a logged-in
 * user from bypassing the limit by logging out (or vice-versa).
 */
class QDBP_Download_Limit {

    public static function init() {
        add_filter( 'qdb_shortcode_atts',   array( __CLASS__, 'register_atts'  ), 10, 2 );
        add_filter( 'qdb_button_data_atts', array( __CLASS__, 'add_data_attr'  ), 10, 2 );
    }

    public static function register_atts( $atts, $raw = array() ) {
        $atts['dl_limit']        = isset( $raw['dl_limit'] )        ? (int) $raw['dl_limit']        : 0;
        $atts['dl_limit_window'] = isset( $raw['dl_limit_window'] ) ? (int) $raw['dl_limit_window'] : 24;
        $atts['dl_limit_msg']    = isset( $raw['dl_limit_msg'] )
            ? $raw['dl_limit_msg']
            : __( 'You have reached the download limit. Please try again later.', 'quick-download-button' );
        return $atts;
    }

    public static function add_data_attr( $extra, $atts ) {
        if ( empty( $atts['dl_limit'] ) || (int) $atts['dl_limit'] <= 0 ) return $extra;

        $btn_id  = $atts['btn_id'] ?? '';
        $limit   = (int) $atts['dl_limit'];
        $window  = (int) $atts['dl_limit_window'];
        $ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $user_id = get_current_user_id();

        $count = self::get_download_count( $ip, $user_id, $window, $btn_id );

        if ( $count >= $limit ) {
            $extra['data-qdb-limit-reached'] = '1';
            $extra['data-qdb-limit-msg']     = esc_attr( $atts['dl_limit_msg'] );
        }
        return $extra;
    }

    /**
     * Server-side enforcement, called by the download endpoint.
     *
     * @param array  $button  Registered button configuration (QDBP_Button_Registry).
     * @param string $ip      Visitor IP.
     * @param int    $user_id Visitor user ID.
     * @return bool True when the visitor has used up the limit.
     */
    public static function limit_reached( array $button, $ip, $user_id ) {
        $limit = (int) ( $button['dl_limit'] ?? 0 );
        if ( $limit <= 0 ) return false;

        $btn_id = $button['btn_id'] ?? '';
        $window = (int) ( $button['dl_limit_window'] ?? 24 );

        return self::get_download_count( $ip, (int) $user_id, $window, $btn_id ) >= $limit;
    }

    /** Public wrapper used by QDBP_Block_Filter. */
    public static function get_count_for_ip( $ip, $user_id, $window_hours, $btn_id = '' ) {
        return self::get_download_count( $ip, $user_id, $window_hours, $btn_id );
    }

    /**
     * Count downloads within the rolling window.
     *
     * Always checks by IP.  For logged-in users, also checks by user_id and
     * returns the higher value so neither login state can be used to bypass.
     *
     * Queries are scoped to btn_id when available for accuracy.
     */
    private static function get_download_count( $ip, $user_id, $window_hours, $btn_id = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . QDBP_Analytics::TABLE;
        $since = gmdate( 'Y-m-d H:i:s', time() - ( (int) $window_hours * HOUR_IN_SECONDS ) );

        $btn_clause    = $btn_id ? $wpdb->prepare( ' AND btn_id = %s', $btn_id ) : '';
        $ip_clause     = $wpdb->prepare( 'ip = %s AND downloaded_at >= %s', $ip, $since );
        $ip_count      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$ip_clause}{$btn_clause}" ); // phpcs:ignore

        if ( $user_id > 0 ) {
            $user_clause  = $wpdb->prepare( 'user_id = %d AND downloaded_at >= %s', $user_id, $since );
            $user_count   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$user_clause}{$btn_clause}" ); // phpcs:ignore
            return max( $ip_count, $user_count );
        }

        return $ip_count;
    }
}

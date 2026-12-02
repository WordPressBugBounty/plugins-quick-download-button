<?php
/**
 * Download endpoint.
 *
 * Request: ?_wpnonce=…&qdb_post=<post ID>&qdb_ref=<button ref>[&qdbp_token=…]
 *
 * The download target (attachment or external URL) and every access gate are
 * looked up server-side from the button registry. Nothing about the target is
 * taken from the request, so this endpoint cannot be used to download
 * arbitrary attachments or to redirect visitors to arbitrary sites.
 *
 * @package quick-download-button
 */

defined( 'ABSPATH' ) || exit; // Exit if accessed directly

$qdb_has_request = isset( $_GET['qdb_ref'] ) || isset( $_GET['aid'] ) || isset( $_GET['external_link'] ) || isset( $_REQUEST['_wpnonce'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

// Not a download request: let the page template handle the direct visit.
if ( ! $qdb_has_request ) {
	return;
}

nocache_headers();

$qdb_nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
if ( ! wp_verify_nonce( $qdb_nonce, 'qdbutton_nonce_action' ) ) {
	wp_die(
		esc_html__( 'This download link has expired. Please go back, refresh the page and click the download button again.', 'quick-download-button' ),
		esc_html__( 'Download Error', 'quick-download-button' ),
		array( 'response' => 403 )
	);
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above.
$qdb_post_id = isset( $_GET['qdb_post'] ) ? absint( $_GET['qdb_post'] ) : 0;
$qdb_ref     = isset( $_GET['qdb_ref'] ) ? sanitize_key( wp_unslash( $_GET['qdb_ref'] ) ) : '';
// phpcs:enable

$qdb_button = '' !== $qdb_ref ? QDBP_Button_Registry::get( $qdb_post_id, $qdb_ref ) : null;

// Unknown button (including legacy ?aid= / ?external_link= requests) or a post the visitor cannot see.
if ( ! $qdb_button || ! QDBP_Button_Registry::can_access_post( $qdb_post_id ) ) {
	wp_die(
		esc_html__( 'This download is not available. Please go back, refresh the page and click the download button again.', 'quick-download-button' ),
		esc_html__( 'Download Error', 'quick-download-button' ),
		array( 'response' => 404 )
	);
}

// Context array passed to all download hooks.
$qdb_context = array(
	'attachment_id' => (int) $qdb_button['attachment_id'],
	'external_url'  => $qdb_button['external_url'],
	'btn_id'        => $qdb_button['btn_id'],
	'post_id'       => $qdb_post_id,
	'ref'           => $qdb_ref,
	'button'        => $qdb_button,
	'user_id'       => get_current_user_id(),
	'ip'            => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
	'user_agent'    => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
	'timestamp'     => current_time( 'mysql' ),
);

// Enforce role, passcode, email gate, download limit and expiring link — server-side.
$qdb_auth = QDBP_Button_Registry::authorize( $qdb_post_id, $qdb_ref, $qdb_button, $qdb_context );
if ( is_wp_error( $qdb_auth ) ) {
	$qdb_err = $qdb_auth->get_error_data();
	wp_die(
		esc_html( $qdb_auth->get_error_message() ),
		esc_html__( 'Download Error', 'quick-download-button' ),
		array( 'response' => isset( $qdb_err['status'] ) ? (int) $qdb_err['status'] : 403 )
	);
}

/**
 * Filter: qdb_can_download
 *
 * Additional gate — return false to block the download. It can only further
 * restrict access; the built-in gates above have already been enforced.
 *
 * @param bool  $can_download Whether the download is allowed.
 * @param array $context      Download context (attachment_id, external_url, btn_id, post_id, button, user_id, ip, …).
 */
if ( ! apply_filters( 'qdb_can_download', true, $qdb_context ) ) {
	wp_die( esc_html__( 'Access denied.', 'quick-download-button' ), '', array( 'response' => 403 ) );
}

/**
 * Action: qdb_before_download
 *
 * Fires when access is approved, before the file is served.
 *
 * @param array $context Download context.
 */
do_action( 'qdb_before_download', $qdb_context );

if ( $qdb_button['attachment_id'] ) {
	require_once dirname( __DIR__ ) . '/class/download.class.php';
	$qdb_download = new QDBU_DownloadFile( (int) $qdb_button['attachment_id'] );
	$qdb_download->file_from_url();
	exit;
}

// External destination configured by the site editor on this button.
wp_redirect( $qdb_button['external_url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- destination comes from the stored button configuration, never from the request.
exit;

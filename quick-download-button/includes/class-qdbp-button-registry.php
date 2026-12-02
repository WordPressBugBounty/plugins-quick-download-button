<?php
defined( 'ABSPATH' ) || exit;

/**
 * Button registry.
 *
 * The download endpoint must never trust a file ID, URL or gate setting sent
 * by the browser. Instead, every time a button is rendered from post content
 * (shortcode or block), its server-side configuration — download target and
 * every gate — is recorded here under an opaque reference ("ref").
 *
 * The download link only carries `qdb_post` + `qdb_ref`. The endpoint looks the
 * button up, and enforces every gate against the stored configuration.
 *
 * Storage:
 *   - Buttons rendered inside a post: post meta `_qdb_buttons` on that post.
 *   - Buttons rendered with no post context (widgets etc.): option `qdb_buttons_global`.
 *
 * The ref is an HMAC of the full configuration, so a ref always maps to exactly
 * one configuration (changing the file or a gate produces a new ref) and the
 * configuration (e.g. passcode) cannot be derived from it.
 *
 * @since 1.4.1
 */
class QDBP_Button_Registry {

	const META_KEY   = '_qdb_buttons';
	const OPTION_KEY = 'qdb_buttons_global';
	const MAX_GLOBAL = 200;

	/** @var array Per-request cache of loaded registries keyed by post ID. */
	private static $cache = array();

	public static function init() {
		// Content changed — forget its buttons; they are re-registered on next render.
		// This also revokes buttons (and old passcodes) removed from the post.
		add_action( 'save_post', array( __CLASS__, 'clear_post' ), 10, 1 );
	}

	/**
	 * Build the canonical button configuration.
	 *
	 * @param array $cfg Raw configuration.
	 * @return array
	 */
	public static function normalize( array $cfg ) {
		$defaults = array(
			'btn_id'          => '',
			'attachment_id'   => 0,
			'external_url'    => '',
			'user_must_be'    => '',
			'passcode'        => '',
			'passcode_error'  => '',
			'email_gate'      => false,
			'dl_limit'        => 0,
			'dl_limit_window' => 24,
			'dl_limit_msg'    => '',
			'expiry_hours'    => 0,
			'expiry_clicks'   => 0,
			'expiry_msg'      => '',
		);
		$c = wp_parse_args( array_intersect_key( $cfg, $defaults ), $defaults );

		$attachment_id = absint( $c['attachment_id'] );
		if ( $attachment_id && 'attachment' !== get_post_type( $attachment_id ) ) {
			$attachment_id = 0;
		}

		$external_url = '';
		if ( ! $attachment_id && is_string( $c['external_url'] ) && '' !== $c['external_url'] ) {
			$external_url = esc_url_raw( trim( $c['external_url'] ), array( 'http', 'https' ) );
		}

		$role = strtolower( trim( (string) $c['user_must_be'] ) );
		if ( '0' === $role || 'nothing' === $role ) {
			$role = '';
		}

		$passcode = sanitize_text_field( (string) $c['passcode'] );

		return array(
			'btn_id'          => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $c['btn_id'] ), 0, 32 ),
			'attachment_id'   => $attachment_id,
			'external_url'    => $external_url,
			'user_must_be'    => $role,
			'passcode_hash'   => '' === $passcode ? '' : self::hash_passcode( $passcode ),
			'passcode_error'  => sanitize_text_field( (string) $c['passcode_error'] ),
			'email_gate'      => (bool) $c['email_gate'],
			'dl_limit'        => max( 0, (int) $c['dl_limit'] ),
			'dl_limit_window' => max( 1, (int) $c['dl_limit_window'] ),
			'dl_limit_msg'    => sanitize_text_field( (string) $c['dl_limit_msg'] ),
			'expiry_hours'    => max( 0, (int) $c['expiry_hours'] ),
			'expiry_clicks'   => max( 0, (int) $c['expiry_clicks'] ),
			'expiry_msg'      => sanitize_text_field( (string) $c['expiry_msg'] ),
		);
	}

	/**
	 * Hash a passcode for storage / comparison.
	 *
	 * @param string $passcode Plain passcode.
	 * @return string
	 */
	public static function hash_passcode( $passcode ) {
		return hash_hmac( 'sha256', 'qdb_passcode|' . $passcode, wp_salt( 'auth' ) );
	}

	/**
	 * Record a rendered button and return its reference.
	 *
	 * @param int   $post_id Post the button is rendered in (0 = no post context).
	 * @param array $cfg     Raw configuration (see normalize()).
	 * @return string Ref, or '' when the button has no valid download target.
	 */
	public static function register( $post_id, array $cfg ) {
		$button = self::normalize( $cfg );
		if ( ! $button['attachment_id'] && '' === $button['external_url'] ) {
			return '';
		}

		$post_id = (int) $post_id;
		$ref     = substr( hash_hmac( 'sha256', $post_id . '|' . wp_json_encode( $button ), wp_salt( 'auth' ) ), 0, 24 );

		$all = self::load( $post_id );
		if ( ! isset( $all[ $ref ] ) ) {
			$all[ $ref ] = $button;
			self::store( $post_id, $all );
		}
		return $ref;
	}

	/**
	 * Look up a registered button.
	 *
	 * @param int    $post_id Post ID from the download request.
	 * @param string $ref     Ref from the download request.
	 * @return array|null
	 */
	public static function get( $post_id, $ref ) {
		$ref = (string) $ref;
		if ( ! preg_match( '/^[a-f0-9]{24}$/', $ref ) ) {
			return null;
		}
		$all = self::load( (int) $post_id );
		return isset( $all[ $ref ] ) && is_array( $all[ $ref ] ) ? $all[ $ref ] : null;
	}

	/**
	 * Can the current visitor see the post that holds the button?
	 *
	 * @param int $post_id Post ID (0 = global context).
	 * @return bool
	 */
	public static function can_access_post( $post_id ) {
		$post_id = (int) $post_id;
		if ( 0 === $post_id ) {
			return true;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		if ( post_password_required( $post ) ) {
			return false;
		}
		$public = function_exists( 'is_post_publicly_viewable' )
			? is_post_publicly_viewable( $post )
			: ( 'publish' === get_post_status( $post ) && is_post_type_viewable( $post->post_type ) );

		return $public || current_user_can( 'read_post', $post_id );
	}

	/**
	 * Does the current user satisfy the button's role / login requirement?
	 *
	 * Mirrors the render-time check: '' = anyone, 'loggedin' = any logged-in
	 * user, otherwise a role slug or (block editor) lower-cased role name.
	 *
	 * @param string $required Required role.
	 * @return bool
	 */
	public static function user_meets_role( $required ) {
		$required = strtolower( trim( (string) $required ) );
		if ( '' === $required || '0' === $required || 'nothing' === $required ) {
			return true;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( 'loggedin' === $required ) {
			return true;
		}
		$names = wp_roles()->get_names();
		foreach ( (array) wp_get_current_user()->roles as $slug ) {
			if ( $slug === $required ) {
				return true;
			}
			if ( isset( $names[ $slug ] ) && strtolower( translate_user_role( $names[ $slug ] ) ) === $required ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Enforce every gate configured on the button, server-side.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $ref     Button ref.
	 * @param array  $button  Registered button configuration.
	 * @param array  $context Download context (ip, user_id).
	 * @return true|WP_Error
	 */
	public static function authorize( $post_id, $ref, array $button, array $context ) {
		if ( ! self::user_meets_role( $button['user_must_be'] ) ) {
			return new WP_Error( 'qdb_role', __( 'You do not have permission to download this file.', 'quick-download-button' ), array( 'status' => 403 ) );
		}

		if ( '' !== $button['passcode_hash'] && ! QDBP_Passcode::is_unlocked( $post_id, $ref ) ) {
			return new WP_Error( 'qdb_passcode', __( 'A passcode is required to download this file.', 'quick-download-button' ), array( 'status' => 403 ) );
		}

		if ( ! empty( $button['email_gate'] ) && ! QDBP_Email_Gate::visitor_unlocked() ) {
			return new WP_Error( 'qdb_email', __( 'Please enter your email address on the download page first.', 'quick-download-button' ), array( 'status' => 403 ) );
		}

		if ( QDBP_Download_Limit::limit_reached( $button, $context['ip'], (int) $context['user_id'] ) ) {
			$msg = '' !== $button['dl_limit_msg'] ? $button['dl_limit_msg'] : __( 'You have reached the download limit. Please try again later.', 'quick-download-button' );
			return new WP_Error( 'qdb_limit', $msg, array( 'status' => 403 ) );
		}

		$token_check = QDBP_Expiring_Links::consume_request_token( $button );
		if ( is_wp_error( $token_check ) ) {
			return $token_check;
		}

		return true;
	}

	/**
	 * Remove the registry for a post when its content is saved.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function clear_post( $post_id ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		delete_post_meta( $post_id, self::META_KEY );
		unset( self::$cache[ (int) $post_id ] );
	}

	private static function load( $post_id ) {
		if ( isset( self::$cache[ $post_id ] ) ) {
			return self::$cache[ $post_id ];
		}
		$all = $post_id > 0
			? get_post_meta( $post_id, self::META_KEY, true )
			: get_option( self::OPTION_KEY, array() );

		self::$cache[ $post_id ] = is_array( $all ) ? $all : array();
		return self::$cache[ $post_id ];
	}

	private static function store( $post_id, array $all ) {
		if ( $post_id > 0 ) {
			update_post_meta( $post_id, self::META_KEY, wp_slash( $all ) );
		} else {
			if ( count( $all ) > self::MAX_GLOBAL ) {
				$all = array_slice( $all, -self::MAX_GLOBAL, null, true );
			}
			update_option( self::OPTION_KEY, $all, false );
		}
		self::$cache[ $post_id ] = $all;
	}
}

<?php
/**
 * Sign in with Kreosus: OAuth 2.0 code flow with PKCE (S256) on wp-login.php?action=kreosus.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * The flow keeps no PHP session. A random value goes into a short-lived, HttpOnly
 * cookie; the state, the PKCE verifier and the return address live in a
 * transient named after that value's hash and are used once. A WordPress user is
 * found by the Kreosus `sub` in user meta, never by email. The email scope is asked
 * for only while the site creates accounts, and only a new account stores it.
 */
final class Kreosus_Auth {

	const COOKIE     = 'kreosus_oauth';
	const FLOW_TTL   = 600;
	const ACTION     = 'kreosus';
	const LINK_NONCE = 'kreosus_link';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'login_form_' . self::ACTION, array( __CLASS__, 'handle_login_action' ) );
		add_action( 'login_form', array( __CLASS__, 'login_button' ) );
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'login_styles' ) );
		add_filter( 'wp_login_errors', array( __CLASS__, 'login_errors' ) );
		add_shortcode( 'kreosus_login', array( __CLASS__, 'login_shortcode' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_section' ) );
		add_action( 'admin_post_kreosus_unlink', array( __CLASS__, 'handle_unlink' ) );
		add_action( 'admin_post_kreosus_admin_unlink', array( __CLASS__, 'handle_admin_unlink' ) );
		add_action( 'delete_user', array( __CLASS__, 'revoke_user' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'revoke_user_everywhere' ) );
		add_action( 'admin_notices', array( __CLASS__, 'email_notice' ) );
	}

	/**
	 * Whether sign-in can work: the site is connected.
	 *
	 * @return bool
	 */
	public static function available() {
		return null !== Kreosus_Options::client() && null !== Kreosus_Options::client_secret();
	}

	/**
	 * The address that starts the flow.
	 *
	 * @param string $redirect_to Where to go after sign-in.
	 * @param bool   $link        Link the signed-in user instead of signing in.
	 * @return string
	 */
	public static function start_url( $redirect_to = '', $link = false ) {
		$args = array( 'action' => self::ACTION );
		if ( '' !== $redirect_to ) {
			$args['redirect_to'] = rawurlencode( $redirect_to );
		}
		if ( $link ) {
			$args['link']     = '1';
			$args['_wpnonce'] = wp_create_nonce( self::LINK_NONCE );
		}
		return add_query_arg( $args, site_url( 'wp-login.php', 'login' ) );
	}

	/**
	 * Handles wp-login.php?action=kreosus: starts the flow, or finishes it when Kreosus sent the browser back.
	 */
	public static function handle_login_action() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the OAuth state and the link nonce protect this request.
		$query = array();
		foreach ( array( 'code', 'state', 'error', 'link', '_wpnonce' ) as $field ) {
			if ( isset( $_GET[ $field ] ) && is_string( $_GET[ $field ] ) ) {
				$query[ $field ] = sanitize_text_field( wp_unslash( $_GET[ $field ] ) );
			}
		}
		foreach ( array( 'iss', 'redirect_to' ) as $field ) {
			if ( isset( $_GET[ $field ] ) && is_string( $_GET[ $field ] ) ) {
				$query[ $field ] = esc_url_raw( wp_unslash( $_GET[ $field ] ) );
			}
		}
		// phpcs:enable
		if ( isset( $query['code'] ) || isset( $query['error'] ) ) {
			$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
			self::set_cookie( '', time() - YEAR_IN_SECONDS );
			$result = self::finish( $query, $cookie );
			if ( is_wp_error( $result ) ) {
				wp_safe_redirect( add_query_arg( 'kreosus_error', $result->get_error_code(), wp_login_url() ) );
				exit;
			}
			wp_set_auth_cookie( $result['user']->ID, false );
			wp_set_current_user( $result['user']->ID );
			/** This action is documented in wp-includes/user.php */
			do_action( 'wp_login', $result['user']->user_login, $result['user'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, fired as wp-login.php does.
			wp_safe_redirect( $result['redirect'] );
			exit;
		}

		$redirect_to = isset( $query['redirect_to'] ) ? $query['redirect_to'] : '';
		$link        = ! empty( $query['link'] );
		if ( $link && ( ! is_user_logged_in() || ! wp_verify_nonce( isset( $query['_wpnonce'] ) ? $query['_wpnonce'] : '', self::LINK_NONCE ) ) ) {
			wp_safe_redirect( add_query_arg( 'kreosus_error', 'kreosus_state', wp_login_url() ) );
			exit;
		}
		$start = self::start( $redirect_to, $link ? get_current_user_id() : 0 );
		if ( is_wp_error( $start ) ) {
			wp_safe_redirect( add_query_arg( 'kreosus_error', $start->get_error_code(), wp_login_url() ) );
			exit;
		}
		self::set_cookie( $start['cookie'], time() + self::FLOW_TTL );
		wp_redirect( $start['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the Kreosus host.
		exit;
	}

	/**
	 * Prepares a flow: the cookie value and the /oauth/authorize address.
	 *
	 * @param string $redirect_to  Where to go after sign-in.
	 * @param int    $link_user_id The user to link, or 0 to sign in.
	 * @return array{cookie: string, url: string}|WP_Error
	 */
	public static function start( $redirect_to, $link_user_id = 0 ) {
		$client = Kreosus_Options::client();
		if ( ! self::available() || null === $client ) {
			return new WP_Error( 'kreosus_not_connected' );
		}
		$cookie   = bin2hex( random_bytes( 32 ) );
		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = self::base64url( random_bytes( 48 ) );
		set_transient(
			self::flow_key( $cookie ),
			array(
				'state'     => $state,
				'verifier'  => $verifier,
				'redirect'  => wp_validate_redirect( $redirect_to, '' ),
				'link_user' => (int) $link_user_id,
			),
			self::FLOW_TTL
		);
		$url = add_query_arg(
			array(
				'response_type'         => 'code',
				'client_id'             => rawurlencode( $client['client_id'] ),
				'redirect_uri'          => rawurlencode( $client['redirect_uri'] ),
				'scope'                 => rawurlencode( Kreosus_Api::sign_in_scopes() ),
				'state'                 => $state,
				'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
				'code_challenge_method' => 'S256',
			),
			Kreosus_Options::base_url() . '/oauth/authorize'
		);
		return array(
			'cookie' => $cookie,
			'url'    => $url,
		);
	}

	/**
	 * Finishes a flow: checks the state, trades the code, finds or makes the user.
	 *
	 * @param array  $query  The callback's query parameters.
	 * @param string $cookie The flow cookie.
	 * @return array{user: WP_User, redirect: string}|WP_Error The error code is one of the login_errors() codes.
	 */
	public static function finish( array $query, $cookie ) {
		$client = Kreosus_Options::client();
		if ( ! self::available() || null === $client ) {
			return new WP_Error( 'kreosus_not_connected' );
		}
		$flow = '' === $cookie ? false : get_transient( self::flow_key( $cookie ) );
		if ( ! is_array( $flow ) ) {
			return new WP_Error( 'kreosus_state' );
		}
		delete_transient( self::flow_key( $cookie ) );
		if ( ! isset( $query['state'] ) || ! is_string( $query['state'] ) || ! hash_equals( $flow['state'], $query['state'] ) ) {
			return new WP_Error( 'kreosus_state' );
		}
		if ( isset( $query['error'] ) ) {
			return new WP_Error( 'access_denied' === $query['error'] ? 'kreosus_denied' : 'kreosus_failed' );
		}
		if ( isset( $query['iss'] ) && untrailingslashit( (string) $query['iss'] ) !== Kreosus_Options::base_url() ) {
			return new WP_Error( 'kreosus_failed' );
		}
		if ( empty( $query['code'] ) || ! is_string( $query['code'] ) ) {
			return new WP_Error( 'kreosus_failed' );
		}

		$tokens = Kreosus_Api::token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $query['code'],
				'redirect_uri'  => $client['redirect_uri'],
				'code_verifier' => $flow['verifier'],
			)
		);
		if ( is_wp_error( $tokens ) || empty( $tokens['access_token'] ) ) {
			if ( is_wp_error( $tokens ) ) {
				Kreosus_Membership::log( 'token exchange', $tokens );
			}
			return new WP_Error( 'kreosus_failed' );
		}
		$info = Kreosus_Api::userinfo( (string) $tokens['access_token'] );
		if ( is_wp_error( $info ) || ! isset( $info['sub'] ) || ! preg_match( '/^[0-9]{1,20}$/', (string) $info['sub'] ) ) {
			if ( is_wp_error( $info ) ) {
				Kreosus_Membership::log( 'userinfo', $info );
			}
			return new WP_Error( 'kreosus_failed' );
		}
		$sub = (string) $info['sub'];

		$user = self::resolve_user( $sub, $info, (int) $flow['link_user'] );
		if ( ! is_wp_error( $user ) && ! self::may_sign_in( $user ) ) {
			$user = new WP_Error( 'kreosus_refused' );
		}
		if ( is_wp_error( $user ) ) {
			if ( ! empty( $tokens['refresh_token'] ) ) {
				Kreosus_Api::revoke( (string) $tokens['refresh_token'] );
			}
			return $user;
		}

		if ( ! empty( $info['preferred_username'] ) ) {
			update_user_meta( $user->ID, Kreosus_Options::META_NAME, sanitize_user( (string) $info['preferred_username'], true ) );
		}
		if ( ! Kreosus_Membership::store_tokens( $user->ID, $tokens, (string) $client['client_id'], $sub ) ) {
			// The admin connected the site to another client, or the user unlinked, while this code was traded.
			// store_tokens() revoked the new grant while its client is still connected.
			Kreosus_Membership::log( 'sign-in', new WP_Error( 'kreosus_client_changed', 'The site was connected to another Kreosus client, or the account was unlinked, during the sign-in.' ) );
			return new WP_Error( 'kreosus_failed' );
		}
		Kreosus_Access::bump( $user->ID );
		Kreosus_Membership::refresh( $user->ID, (string) $tokens['access_token'] );

		$redirect = '' !== $flow['redirect'] ? $flow['redirect'] : ( user_can( $user, 'edit_posts' ) ? admin_url() : home_url( '/' ) );
		/** This filter is documented in wp-login.php */
		$redirect = apply_filters( 'login_redirect', $redirect, $flow['redirect'], $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, fired as wp-login.php does.
		return array(
			'user'     => $user,
			'redirect' => wp_validate_redirect( $redirect, home_url( '/' ) ),
		);
	}

	/**
	 * Whether the checks of a password login let this user in: core's spam check on
	 * a network and whatever runs on the authenticate filter (a security plugin's
	 * block, for example). Sign in with Kreosus never skips them.
	 *
	 * @param WP_User $user The user Kreosus identified.
	 * @return bool
	 */
	private static function may_sign_in( WP_User $user ) {
		if ( is_multisite() && is_user_spammy( $user ) ) {
			return false;
		}
		/** This filter is documented in wp-includes/pluggable.php */
		$checked = apply_filters( 'authenticate', $user, $user->user_login, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, fired as wp-login.php does.
		return $checked instanceof WP_User && (int) $checked->ID === (int) $user->ID;
	}

	/**
	 * The WordPress user for a Kreosus sub: linked before, being linked now, or new.
	 *
	 * @param string $sub          The Kreosus user id.
	 * @param array  $info         The userinfo answer.
	 * @param int    $link_user_id The user who asked to link, or 0.
	 * @return WP_User|WP_Error
	 */
	private static function resolve_user( $sub, array $info, $link_user_id ) {
		$found  = get_users(
			array(
				'meta_key'    => Kreosus_Options::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $sub, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'number'      => 1,
				'count_total' => false,
				'blog_id'     => 0,
			)
		);
		$linked = array() !== $found ? $found[0] : null;

		if ( $link_user_id > 0 ) {
			if ( get_current_user_id() !== $link_user_id ) {
				return new WP_Error( 'kreosus_state' );
			}
			if ( null !== $linked && (int) $linked->ID !== $link_user_id ) {
				return new WP_Error( 'kreosus_taken' );
			}
			$current = (string) get_user_meta( $link_user_id, Kreosus_Options::META_SUB, true );
			if ( '' !== $current && $current !== $sub ) {
				return new WP_Error( 'kreosus_taken' );
			}
			update_user_meta( $link_user_id, Kreosus_Options::META_SUB, $sub );
			return get_user_by( 'id', $link_user_id );
		}
		if ( null !== $linked ) {
			return $linked;
		}
		if ( ! Kreosus_Options::settings()['allow_registration'] ) {
			return new WP_Error( 'kreosus_no_account' );
		}
		return self::create_user( $sub, $info );
	}

	/**
	 * Makes an account with the chosen role (Subscriber by default) for a first-time
	 * supporter, with the email Kreosus sent when the supporter shared it, it is
	 * verified and no other account uses it. Without one the profile page asks for it.
	 *
	 * @param string $sub  The Kreosus user id.
	 * @param array  $info The userinfo answer.
	 * @return WP_User|WP_Error
	 */
	private static function create_user( $sub, array $info ) {
		$base   = isset( $info['preferred_username'] ) ? sanitize_user( (string) $info['preferred_username'], true ) : '';
		$base   = '' === $base ? 'kreosus_' . $sub : substr( $base, 0, 50 );
		$login  = $base;
		$suffix = 2;
		while ( username_exists( $login ) ) {
			$login = $base . '-' . $suffix;
			++$suffix;
		}
		$role = Kreosus_Options::settings()['new_user_role'];
		if ( ! Kreosus_Options::is_safe_role( $role ) ) {
			// No safe role exists on this site (Subscriber was removed): make no account.
			Kreosus_Membership::log( 'user creation', new WP_Error( 'kreosus_role', 'No role without editing rights exists for new accounts.' ) );
			return new WP_Error( 'kreosus_failed' );
		}
		$name    = isset( $info['name'] ) ? sanitize_text_field( (string) $info['name'] ) : '';
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'user_email'   => self::new_email( $info ),
				'display_name' => '' !== $name ? $name : $login,
				'first_name'   => $name,
				'role'         => $role,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			Kreosus_Membership::log( 'user creation', $user_id );
			return new WP_Error( 'kreosus_failed' );
		}
		update_user_meta( $user_id, Kreosus_Options::META_SUB, $sub );
		return get_user_by( 'id', $user_id );
	}

	/**
	 * The email for a new account: Kreosus sent it, it is not marked unverified and
	 * no account here uses it. Accounts are never matched by email.
	 *
	 * @param array $info The userinfo answer.
	 * @return string
	 */
	private static function new_email( array $info ) {
		$email = isset( $info['email'] ) ? sanitize_email( (string) $info['email'] ) : '';
		if ( '' === $email || ! is_email( $email ) || ( isset( $info['email_verified'] ) && false === $info['email_verified'] ) || email_exists( $email ) ) {
			return '';
		}
		return $email;
	}

	/**
	 * On the user's own profile page: a notice when a Kreosus-linked account has no email.
	 */
	public static function email_notice() {
		$screen = get_current_screen();
		if ( null === $screen || 'profile' !== $screen->id ) {
			return;
		}
		$user = wp_get_current_user();
		if ( ! $user->exists() || '' !== (string) $user->user_email || '' === (string) get_user_meta( $user->ID, Kreosus_Options::META_SUB, true ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Your account has no email address. Add one below, so you can reset your password and get emails from this site.', 'kreosus' ) . '</p></div>';
	}

	/**
	 * Messages for ?kreosus_error= on the login screen.
	 *
	 * @param WP_Error $errors The login screen's errors.
	 * @return WP_Error
	 */
	public static function login_errors( $errors ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message.
		$code     = isset( $_GET['kreosus_error'] ) ? sanitize_key( wp_unslash( $_GET['kreosus_error'] ) ) : '';
		$messages = self::error_messages();
		if ( isset( $messages[ $code ] ) && $errors instanceof WP_Error ) {
			$errors->add( $code, $messages[ $code ] );
		}
		return $errors;
	}

	/**
	 * The sign-in error messages by code.
	 *
	 * @return array<string, string>
	 */
	public static function error_messages() {
		return array(
			'kreosus_not_connected' => __( 'Sign in with Kreosus is not set up on this site yet.', 'kreosus' ),
			'kreosus_state'         => __( 'The sign-in took too long or was started in another browser. Try again.', 'kreosus' ),
			'kreosus_denied'        => __( 'You did not allow this site to use your Kreosus account.', 'kreosus' ),
			'kreosus_failed'        => __( 'Signing in with Kreosus did not work. Try again in a minute.', 'kreosus' ),
			'kreosus_no_account'    => __( 'No account on this site is linked to your Kreosus account. Sign in with your password, then link Kreosus on your profile page.', 'kreosus' ),
			'kreosus_taken'         => __( 'This Kreosus account is already linked to another account on this site.', 'kreosus' ),
			'kreosus_refused'       => __( 'This account cannot sign in on this site.', 'kreosus' ),
		);
	}

	/**
	 * The button on wp-login.php.
	 */
	public static function login_button() {
		if ( ! self::available() || ! Kreosus_Options::settings()['login_button'] ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- passed through to the flow, validated there.
		$redirect_to = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		echo '<p class="kreosus-login-wrap">' . self::button_html( self::start_url( $redirect_to ), __( 'Sign in with Kreosus', 'kreosus' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes.
	}

	/**
	 * Styles for the login screen button.
	 */
	public static function login_styles() {
		wp_enqueue_style( 'kreosus', plugins_url( 'assets/css/kreosus.css', KREOSUS_FILE ), array(), KREOSUS_VERSION );
	}

	/**
	 * [kreosus_login]: the sign-in button, or a link button for a signed-in user without Kreosus.
	 *
	 * @return string
	 */
	public static function login_shortcode() {
		if ( ! self::available() ) {
			return '';
		}
		wp_enqueue_style( 'kreosus' );
		if ( ! is_user_logged_in() ) {
			return self::button_html( self::start_url( self::current_url() ), __( 'Sign in with Kreosus', 'kreosus' ) );
		}
		if ( '' !== (string) get_user_meta( get_current_user_id(), Kreosus_Options::META_SUB, true ) ) {
			return '';
		}
		return self::button_html( self::start_url( self::current_url(), true ), __( 'Link your Kreosus account', 'kreosus' ) );
	}

	/**
	 * The Kreosus section on a profile page: the user's own (link or unlink) and, for
	 * someone who manages users, another user's (status and unlink). Unlink works
	 * while the site is disconnected too, only linking needs the connection.
	 *
	 * @param WP_User $user The user.
	 */
	public static function profile_section( $user ) {
		$own = get_current_user_id() === (int) $user->ID;
		if ( ! $own && ! self::can_manage( (int) $user->ID ) ) {
			return;
		}
		$sub = (string) get_user_meta( $user->ID, Kreosus_Options::META_SUB, true );
		if ( '' === $sub && $own && ! self::available() ) {
			return;
		}
		echo '<h2 id="kreosus">' . esc_html__( 'Kreosus', 'kreosus' ) . '</h2><table class="form-table" role="presentation"><tr><th>' . esc_html__( 'Kreosus account', 'kreosus' ) . '</th><td>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a message.
		if ( isset( $_GET['kreosus_unlinked'] ) ) {
			echo '<p><strong>' . esc_html__( 'The Kreosus account was unlinked.', 'kreosus' ) . '</strong></p>';
		}
		if ( '' === $sub ) {
			if ( $own ) {
				echo self::button_html( self::start_url( admin_url( 'profile.php' ), true ), __( 'Link your Kreosus account', 'kreosus' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button_html() escapes.
				echo '<p class="description">' . esc_html__( 'Linking lets you sign in here with Kreosus and read the posts your support unlocks.', 'kreosus' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Not linked.', 'kreosus' ) . '</p>';
			}
			echo '</td></tr></table>';
			return;
		}
		$username = (string) get_user_meta( $user->ID, Kreosus_Options::META_NAME, true );
		echo '<p>' . esc_html(
			'' !== $username
				/* translators: %s: the Kreosus username. */
				? sprintf( __( 'Linked to @%s.', 'kreosus' ), $username )
				: __( 'Linked.', 'kreosus' )
		) . '</p>';
		echo '<p>' . esc_html( self::membership_text( (int) $user->ID ) ) . '</p>';
		if ( ! self::available() ) {
			echo '<p class="description">' . esc_html__( 'This site is not connected to Kreosus right now, so the support level is not checked.', 'kreosus' ) . '</p>';
		}
		if ( $own ) {
			$unlink = wp_nonce_url( admin_url( 'admin-post.php?action=kreosus_unlink' ), 'kreosus_unlink' );
			$text   = __( 'Unlink your Kreosus account? You can sign in with your password after that.', 'kreosus' );
		} else {
			$unlink = wp_nonce_url( admin_url( 'admin-post.php?action=kreosus_admin_unlink&user_id=' . (int) $user->ID ), 'kreosus_admin_unlink_' . (int) $user->ID );
			$text   = __( 'Unlink this Kreosus account? The person can link it again from their profile page.', 'kreosus' );
		}
		echo '<p><a class="button" href="' . esc_url( $unlink ) . '" onclick="return confirm(' . esc_attr( wp_json_encode( $text ) ) . ')">' . esc_html__( 'Unlink', 'kreosus' ) . '</a></p>';
		echo '</td></tr></table>';
	}

	/**
	 * What the plugin last heard about a linked user's support, without calling Kreosus.
	 *
	 * @param int $user_id The user.
	 * @return string
	 */
	public static function membership_text( $user_id ) {
		$known = Kreosus_Membership::last_known( $user_id );
		if ( null === $known ) {
			return __( 'Support level: not checked yet. It is checked when this person signs in or opens a post for supporters.', 'kreosus' );
		}
		/* translators: %s: a time span such as "5 mins". */
		$ago = sprintf( __( '%s ago', 'kreosus' ), human_time_diff( (int) $known['checked_at'] ) );
		if ( 'member' === $known['state'] ) {
			$tier = Kreosus_Membership::tier_title( $known );
			return '' !== $tier
				/* translators: 1: the tier name, 2: when it was checked, such as "5 mins ago". */
				? sprintf( __( 'Supporter, tier %1$s (checked %2$s).', 'kreosus' ), $tier, $ago )
				/* translators: %s: when it was checked, such as "5 mins ago". */
				: sprintf( __( 'Supporter (checked %s).', 'kreosus' ), $ago );
		}
		if ( 'expired' === $known['state'] ) {
			return __( 'This person has to sign in with Kreosus again before the support level can be checked.', 'kreosus' );
		}
		/* translators: %s: when it was checked, such as "5 mins ago". */
		return sprintf( __( 'Not a supporter (checked %s).', 'kreosus' ), $ago );
	}

	/**
	 * Admin-post: unlink the current user's Kreosus account.
	 */
	public static function handle_unlink() {
		check_admin_referer( 'kreosus_unlink' );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			wp_die( esc_html__( 'You are not signed in.', 'kreosus' ), 403 );
		}
		self::unlink( $user_id );
		wp_safe_redirect( add_query_arg( 'kreosus_unlinked', '1', admin_url( 'profile.php' ) ) );
		exit;
	}

	/**
	 * Admin-post: unlink another user's Kreosus account.
	 */
	public static function handle_admin_unlink() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce names this user id and is checked next.
		$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0;
		check_admin_referer( 'kreosus_admin_unlink_' . $user_id );
		$result = self::admin_unlink( $user_id );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), 403 );
		}
		wp_safe_redirect( add_query_arg( 'kreosus_unlinked', '1', get_edit_user_link( $user_id ) ) );
		exit;
	}

	/**
	 * Unlinks another user's Kreosus account for someone who manages that user.
	 *
	 * @param int $user_id The user to unlink.
	 * @return true|WP_Error
	 */
	public static function admin_unlink( $user_id ) {
		if ( $user_id <= 0 || false === get_userdata( $user_id ) || ! self::can_manage( $user_id ) ) {
			return new WP_Error( 'kreosus_forbidden', __( 'You are not allowed to change this user.', 'kreosus' ) );
		}
		self::unlink( $user_id );
		return true;
	}

	/**
	 * Whether the current user manages users and may edit this one.
	 *
	 * @param int $user_id The user.
	 * @return bool
	 */
	private static function can_manage( $user_id ) {
		return current_user_can( 'edit_users' ) && current_user_can( 'edit_user', $user_id );
	}

	/**
	 * Removes the link. The link is the same on every site of a network, so every
	 * site's tokens of the account go too, each revoked with that site's client,
	 * with every site's last known membership. The link goes first: from then on a
	 * sign-in or a refresh in another request refuses its tokens (and revokes them),
	 * and whatever such a request stored before is revoked here. Only the unlinked
	 * account's rows go: tokens of an account linked again meanwhile stay.
	 *
	 * @param int $user_id The user.
	 */
	public static function unlink( $user_id ) {
		$user_id = (int) $user_id;
		wp_cache_delete( $user_id, 'user_meta' );
		$sub = (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true );
		delete_user_meta( $user_id, Kreosus_Options::META_SUB );
		delete_user_meta( $user_id, Kreosus_Options::META_NAME );
		Kreosus_Access::bump( $user_id );
		foreach ( self::sites_of( $user_id ) as $site_id ) {
			$switched = is_multisite() && get_current_blog_id() !== $site_id;
			if ( $switched ) {
				switch_to_blog( $site_id );
			}
			Kreosus_Membership::end_tokens_of( $user_id, $sub );
			delete_user_meta( $user_id, Kreosus_Options::site_meta_key( Kreosus_Options::META_MEMBERSHIP ) );
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Revokes the refresh token this site's client issued to a user at Kreosus, for
	 * whichever account, and drops the stored tokens.
	 *
	 * @param int $user_id The user.
	 */
	public static function revoke_user( $user_id ) {
		$refresh = Kreosus_Membership::issued_refresh_token( $user_id );
		if ( null !== $refresh ) {
			Kreosus_Api::revoke( $refresh );
		}
		Kreosus_Membership::drop_tokens( $user_id );
	}

	/**
	 * Action wpmu_delete_user: the user leaves the whole network, so the tokens of
	 * every site that holds some are revoked, each with that site's client.
	 *
	 * @param int $user_id The user.
	 */
	public static function revoke_user_everywhere( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! is_multisite() ) {
			self::revoke_user( $user_id );
			return;
		}
		foreach ( self::sites_of( $user_id ) as $site_id ) {
			switch_to_blog( $site_id );
			self::revoke_user( $user_id );
			restore_current_blog();
		}
	}

	/**
	 * The sites that keep per-site values of a user (tokens, last known membership),
	 * and the current site. A single site is the only one.
	 *
	 * @param int $user_id The user.
	 * @return int[]
	 */
	private static function sites_of( $user_id ) {
		global $wpdb;
		$sites = array( get_current_blog_id() );
		if ( ! is_multisite() ) {
			return $sites;
		}
		$names   = Kreosus_Options::site_meta_names();
		$quoted  = array_map(
			static function ( $name ) {
				return preg_quote( $name, '/' );
			},
			$names
		);
		$pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '([0-9]+)_(?:' . implode( '|', $quoted ) . ')$/';
		foreach ( array_keys( (array) get_user_meta( (int) $user_id ) ) as $meta_key ) {
			if ( in_array( $meta_key, $names, true ) ) {
				$sites[] = get_main_site_id();
			} elseif ( preg_match( $pattern, (string) $meta_key, $match ) ) {
				$sites[] = (int) $match[1];
			}
		}
		return array_values( array_unique( $sites ) );
	}

	/**
	 * A Kreosus-styled link button.
	 *
	 * @param string $url   The address.
	 * @param string $label The text.
	 * @return string
	 */
	public static function button_html( $url, $label ) {
		return '<a class="kreosus-button kreosus-login-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * The address of the current front-end page.
	 *
	 * @return string
	 */
	public static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		// REQUEST_URI already holds the site's subdirectory: only the scheme and host come from the home address.
		$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return esc_url_raw( $origin . '/' . ltrim( $uri, '/' ) );
	}

	/**
	 * The transient of a flow.
	 *
	 * @param string $cookie The flow cookie.
	 * @return string
	 */
	private static function flow_key( $cookie ) {
		return 'kreosus_flow_' . substr( hash( 'sha256', (string) $cookie ), 0, 40 );
	}

	/**
	 * Sets or clears the flow cookie (SameSite=Lax, so the top-level return from Kreosus carries it).
	 *
	 * @param string $value   The value, '' to clear.
	 * @param int    $expires Unix time.
	 */
	private static function set_cookie( $value, $expires ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => SITECOOKIEPATH,
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Base64url without padding (RFC 7636).
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}

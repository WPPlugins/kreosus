<?php
/**
 * Connect with Kreosus: the browser approval, the site's own token and Disconnect.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin keeps no API key. An admin approves the site on kreosus.com
 * (/connect/site, PKCE S256 and a state tied to that admin), Kreosus sends the
 * browser back to the settings page with a one-time code, and the plugin trades
 * the code for the site client. The site then gets its own short token with
 * client_credentials for the creator profile and the posts API.
 */
final class Kreosus_Connect {

	const FLOW_TTL   = 600;
	const SITE_TOKEN = 'kreosus_site_token';

	/**
	 * The site token of this request, so a retry after a 401 asks Kreosus once.
	 *
	 * @var string|null
	 */
	private static $token = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'upgrade' ) );
	}

	/**
	 * Plugin 0.1 stored a creator API key. Delete it and ask the admin, once, to
	 * connect again with Kreosus. The old site client keeps sign-in working meanwhile.
	 */
	public static function upgrade() {
		if ( false === get_option( Kreosus_Options::LEGACY_API_KEY, false ) ) {
			return;
		}
		delete_option( Kreosus_Options::LEGACY_API_KEY );
		Kreosus_Options::put( Kreosus_Options::RECONNECT_NOTICE, 1 );
	}

	/**
	 * The site permissions to ask for: profile and tiers always, posts only while
	 * post sharing is on.
	 *
	 * @param bool $with_posts Ask for kreosus.posts:write too.
	 * @return string
	 */
	public static function wanted_scope( $with_posts ) {
		return Kreosus_Options::SCOPE_SITE_READ . ( $with_posts ? ' ' . Kreosus_Options::SCOPE_POSTS_WRITE : '' );
	}

	/**
	 * Starts an approval for an admin: stores the PKCE verifier under the state
	 * and returns the Kreosus page to send the browser to.
	 *
	 * @param int  $user_id    The admin.
	 * @param bool $with_posts Ask for kreosus.posts:write too.
	 * @return string The approval page address.
	 */
	public static function start( $user_id, $with_posts ) {
		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = self::base64url( random_bytes( 48 ) );
		$scope    = self::wanted_scope( $with_posts );
		set_transient(
			self::flow_key( $state ),
			array(
				'verifier' => $verifier,
				'user_id'  => (int) $user_id,
				'scope'    => $scope,
			),
			self::FLOW_TTL
		);
		$query = array(
			'site_url'              => self::site_url(),
			'redirect_uri'          => Kreosus_Options::redirect_uri(),
			'callback_uri'          => Kreosus_Options::callback_uri(),
			'site_name'             => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'platform'              => 'wordpress',
			'scope'                 => $scope,
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		);
		return Kreosus_Options::base_url() . '/connect/site?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Finishes an approval when Kreosus sends the admin back: checks the state
	 * against the admin who started it, trades the code and stores the client.
	 *
	 * @param array $query   The callback's query parameters.
	 * @param int   $user_id The admin on the callback.
	 * @return array|WP_Error The stored client.
	 */
	public static function finish( array $query, $user_id ) {
		$state = isset( $query['state'] ) && is_string( $query['state'] ) ? $query['state'] : '';
		$flow  = '' === $state ? false : get_transient( self::flow_key( $state ) );
		if ( ! is_array( $flow ) ) {
			return new WP_Error( 'kreosus_connect_state', __( 'The approval took too long or was started in another browser. Choose Connect with Kreosus again.', 'kreosus' ) );
		}
		// The state is used once, whoever brings it back.
		delete_transient( self::flow_key( $state ) );
		if ( (int) $flow['user_id'] !== (int) $user_id ) {
			return new WP_Error( 'kreosus_connect_state', __( 'The approval took too long or was started in another browser. Choose Connect with Kreosus again.', 'kreosus' ) );
		}
		if ( isset( $query['error'] ) ) {
			if ( 'access_denied' === $query['error'] ) {
				return new WP_Error( 'kreosus_connect_denied', __( 'You cancelled the approval on Kreosus. The site was not connected.', 'kreosus' ) );
			}
			return new WP_Error( 'kreosus_connect_failed', __( 'Kreosus could not approve the site. Try again in a minute.', 'kreosus' ) );
		}
		if ( empty( $query['code'] ) || ! is_string( $query['code'] ) ) {
			return new WP_Error( 'kreosus_connect_failed', __( 'Kreosus could not approve the site. Try again in a minute.', 'kreosus' ) );
		}

		$answer = Kreosus_Api::site_connect_token( $query['code'], (string) $flow['verifier'], Kreosus_Options::callback_uri() );
		if ( is_wp_error( $answer ) ) {
			Kreosus_Membership::log( 'site connect code exchange', $answer );
			$data = $answer->get_error_data();
			if ( is_array( $data ) && isset( $data['code'] ) && 'invalid_grant' === $data['code'] ) {
				return new WP_Error( 'kreosus_connect_expired', __( 'The approval expired or was already used. Choose Connect with Kreosus again.', 'kreosus' ) );
			}
			/* translators: %s: the reason Kreosus gave. */
			return new WP_Error( 'kreosus_connect_failed', sprintf( __( 'The site could not be connected: %s', 'kreosus' ), $answer->get_error_message() ) );
		}
		foreach ( array( 'client_id', 'client_secret', 'creator_id', 'creator_slug' ) as $field ) {
			if ( empty( $answer[ $field ] ) ) {
				return new WP_Error( 'kreosus_connect_failed', __( 'Kreosus sent an incomplete answer. Try again in a minute.', 'kreosus' ) );
			}
		}

		$before = Kreosus_Options::client();
		$client = array(
			'client_id'    => (string) $answer['client_id'],
			'creator_id'   => (int) $answer['creator_id'],
			'creator_slug' => (string) $answer['creator_slug'],
			'redirect_uri' => Kreosus_Options::redirect_uri(),
			'scope'        => Kreosus_Api::SCOPES,
			'site_scope'   => self::granted( (string) $flow['scope'], isset( $answer['scope'] ) ? (string) $answer['scope'] : '' ),
			'connected_at' => time(),
		);
		if ( null !== $before && ( $before['client_id'] !== $client['client_id'] || (int) $before['creator_id'] !== $client['creator_id'] ) ) {
			// Another client or creator: the readers' grants belong to the old one.
			self::drop_all_tokens();
			delete_transient( Kreosus_Options::PROFILE_CACHE );
			delete_option( Kreosus_Options::PROFILE );
		}
		Kreosus_Options::set_client( $client, (string) $answer['client_secret'] );
		self::forget_token();
		delete_option( Kreosus_Options::RECONNECT_NOTICE );
		Kreosus_Membership::profile( true );
		return $client;
	}

	/**
	 * The site scopes Kreosus granted: the asked ones it names in its answer, or
	 * all asked ones when its answer names no site scope.
	 *
	 * @param string $asked  The asked scopes.
	 * @param string $answer The answer's scope field.
	 * @return string
	 */
	private static function granted( $asked, $answer ) {
		$asked   = array_values( array_filter( explode( ' ', $asked ) ) );
		$named   = array_values( array_filter( explode( ' ', $answer ) ) );
		$granted = array_values( array_intersect( $asked, $named ) );
		return implode( ' ', array() === $granted ? $asked : $granted );
	}

	/**
	 * The site's own access token from a cache kept until a minute before it expires.
	 *
	 * @param bool $fresh Ask Kreosus even when a cached token exists.
	 * @return string|WP_Error
	 */
	public static function site_token( $fresh = false ) {
		$client = Kreosus_Options::client();
		if ( null === $client || null === Kreosus_Options::client_secret() ) {
			return new WP_Error( 'kreosus_not_connected', __( 'This site is not connected to Kreosus.', 'kreosus' ) );
		}
		if ( ! $fresh ) {
			if ( null !== self::$token ) {
				return self::$token;
			}
			$cached = get_transient( self::SITE_TOKEN );
			if ( is_array( $cached ) && isset( $cached['client_id'], $cached['token'] ) && $cached['client_id'] === $client['client_id'] ) {
				$token = Kreosus_Crypto::decrypt( $cached['token'] );
				if ( null !== $token ) {
					self::$token = $token;
					return $token;
				}
			}
		}
		$scopes = Kreosus_Options::site_scopes();
		if ( array() === $scopes ) {
			return new WP_Error( 'kreosus_no_site_scope', __( 'Connect with Kreosus again to approve this site.', 'kreosus' ) );
		}
		$answer = Kreosus_Api::site_token( implode( ' ', $scopes ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( empty( $answer['access_token'] ) ) {
			return new WP_Error( 'kreosus_bad_answer', __( 'Kreosus sent an incomplete answer. Try again in a minute.', 'kreosus' ) );
		}
		$token   = (string) $answer['access_token'];
		$expires = isset( $answer['expires_in'] ) ? (int) $answer['expires_in'] : 3600;
		if ( $expires > 60 ) {
			set_transient(
				self::SITE_TOKEN,
				array(
					'client_id' => $client['client_id'],
					'token'     => Kreosus_Crypto::encrypt( $token ),
				),
				$expires - 60
			);
		}
		self::$token = $token;
		return $token;
	}

	/**
	 * Runs a call with the site token, and once more with a new token when Kreosus
	 * answers 401 (the token was revoked or the site connected again).
	 *
	 * @param callable $call Receives the token, returns array|WP_Error.
	 * @return array|WP_Error
	 */
	public static function with_site_token( callable $call ) {
		$token = self::site_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$answer = call_user_func( $call, $token );
		if ( 401 !== self::status( $answer ) ) {
			return $answer;
		}
		self::forget_token();
		$token = self::site_token( true );
		return is_wp_error( $token ) ? $token : call_user_func( $call, $token );
	}

	/**
	 * Drops the cached site token.
	 */
	public static function forget_token() {
		self::$token = null;
		delete_transient( self::SITE_TOKEN );
	}

	/**
	 * Reads the creator profile with the site token and caches it.
	 *
	 * @return array|WP_Error The stored creator and tiers.
	 */
	public static function test() {
		$answer = self::with_site_token( array( 'Kreosus_Api', 'profile' ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! isset( $answer['creator'] ) ) {
			return new WP_Error( 'kreosus_bad_answer', __( 'Kreosus sent an incomplete answer. Try again in a minute.', 'kreosus' ) );
		}
		return Kreosus_Membership::store_profile( $answer );
	}

	/**
	 * Deletes the site client at Kreosus (DELETE /api/v1/site-clients/self) and
	 * forgets it here. Kreosus ends every grant of the client with it, so the stored
	 * tokens go too. The account links stay: a Kreosus user id does not change.
	 *
	 * @return true|WP_Error The Kreosus error, after the client was forgotten anyway: the
	 *                       admin then deletes the client on the Kreosus Developer Apps page.
	 */
	public static function disconnect() {
		$result = true;
		if ( null !== Kreosus_Options::client() ) {
			$token  = self::site_token();
			$answer = Kreosus_Api::delete_self( is_wp_error( $token ) ? null : $token );
			if ( 401 === self::status( $answer ) && ! is_wp_error( $token ) ) {
				// The cached token may be stale: try with the client secret.
				$answer = Kreosus_Api::delete_self( null );
			}
			// Only a client Kreosus no longer knows (404) is already gone. A 401 for both the
			// token and the secret (the secret was rotated on Kreosus) leaves the client and
			// its reader grants live there.
			if ( is_wp_error( $answer ) && 404 !== self::status( $answer ) ) {
				Kreosus_Membership::log( 'site client delete', $answer );
				$result = $answer;
			}
		}
		Kreosus_Options::clear_client();
		self::forget_token();
		self::drop_all_tokens();
		return $result;
	}

	/**
	 * Removes every user's tokens on this site, cached membership and cached access
	 * answers. Other sites of a network keep their own readers' tokens.
	 */
	public static function drop_all_tokens() {
		$linked = get_users(
			array(
				'meta_key'     => Kreosus_Options::META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
				'fields'       => 'ID',
				'number'       => -1,
				'blog_id'      => 0,
			)
		);
		foreach ( Kreosus_Options::token_meta_keys() as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}
		foreach ( $linked as $user_id ) {
			wp_cache_delete( (int) $user_id, 'user_meta' );
			Kreosus_Membership::forget( (int) $user_id );
			Kreosus_Access::bump( (int) $user_id );
		}
	}

	/**
	 * The HTTP status of a failed call, 0 otherwise.
	 *
	 * @param mixed $answer A Kreosus_Api answer.
	 * @return int
	 */
	public static function status( $answer ) {
		if ( ! is_wp_error( $answer ) ) {
			return 0;
		}
		$data = $answer->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * The site address sent to Kreosus: the home page, or the WordPress address
	 * when the login page lives on another origin.
	 *
	 * @return string
	 */
	public static function site_url() {
		$site = home_url( '/' );
		if ( self::origin( $site ) !== self::origin( Kreosus_Options::redirect_uri() ) ) {
			$site = site_url( '/' );
		}
		return $site;
	}

	/**
	 * The scheme://host[:port] of a URL.
	 *
	 * @param string $url The URL.
	 * @return string
	 */
	private static function origin( $url ) {
		$parts = wp_parse_url( $url );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return strtolower( ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) . '://' . ( isset( $parts['host'] ) ? $parts['host'] : '' ) . $port );
	}

	/**
	 * The transient of an approval.
	 *
	 * @param string $state The state.
	 * @return string
	 */
	private static function flow_key( $state ) {
		return 'kreosus_connect_' . substr( hash( 'sha256', (string) $state ), 0, 40 );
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

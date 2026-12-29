<?php
/**
 * Kreosus HTTP client on the WordPress HTTP API.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every call Kreosus answers for this plugin. Each method returns the decoded
 * JSON body as an array, or a WP_Error whose message is safe to show an admin
 * (it never holds a key, a secret or a token).
 */
final class Kreosus_Api {

	/** The sign-in scopes. email is added only while the site creates accounts (sign_in_scopes()). */
	const SCOPES = 'openid kreosus.identity kreosus.site_memberships:read';

	/**
	 * The scopes a sign-in asks for: email only while "create accounts on first
	 * sign-in" is on, because only a new account needs one.
	 *
	 * @return string
	 */
	public static function sign_in_scopes() {
		return Kreosus_Options::settings()['allow_registration'] ? self::SCOPES . ' email' : self::SCOPES;
	}

	/**
	 * GET /api/v1/profile with the site token: the creator and its tiers.
	 *
	 * @param string $site_token The site's own access token.
	 * @return array|WP_Error
	 */
	public static function profile( $site_token ) {
		return self::request( 'GET', '/api/v1/profile', array( 'headers' => self::bearer( $site_token ) ) );
	}

	/**
	 * POST /oauth/site-connect/token: trades the one-time code of the approval page
	 * for the site client.
	 *
	 * @param string $code         The code.
	 * @param string $verifier     The PKCE verifier.
	 * @param string $callback_uri The callback_uri the approval was started with.
	 * @return array|WP_Error
	 */
	public static function site_connect_token( $code, $verifier, $callback_uri ) {
		return self::request(
			'POST',
			'/oauth/site-connect/token',
			array(
				'body' => array(
					'code'          => $code,
					'code_verifier' => $verifier,
					'callback_uri'  => $callback_uri,
				),
			)
		);
	}

	/**
	 * POST /oauth/token with grant_type=client_credentials: the site's own token.
	 *
	 * @param string $scope The approved site scopes, space separated.
	 * @return array|WP_Error
	 */
	public static function site_token( $scope ) {
		return self::token(
			array(
				'grant_type' => 'client_credentials',
				'scope'      => $scope,
			)
		);
	}

	/**
	 * DELETE /api/v1/site-clients/self: Kreosus deletes this site client and every
	 * grant it gave. Authenticated with the site token, or with client_secret_post
	 * when no token could be had.
	 *
	 * @param string|null $site_token The site token, or null.
	 * @return array|WP_Error
	 */
	public static function delete_self( $site_token ) {
		$args = array( 'timeout' => 5 );
		if ( null !== $site_token ) {
			$args['headers'] = self::bearer( $site_token );
		} else {
			$client = Kreosus_Options::client();
			$secret = Kreosus_Options::client_secret();
			if ( null === $client || null === $secret ) {
				return new WP_Error( 'kreosus_not_connected', __( 'This site is not connected to Kreosus.', 'kreosus' ) );
			}
			$args['body'] = array(
				'client_id'     => $client['client_id'],
				'client_secret' => $secret,
			);
		}
		return self::request( 'DELETE', '/api/v1/site-clients/self', $args );
	}

	/**
	 * POST /api/v1/me/access: whether the reader may read content with this audience.
	 *
	 * @param string $access_token The reader's access token.
	 * @param array  $body         visibility, schedule and published_at.
	 * @return array|WP_Error
	 */
	public static function access( $access_token, array $body ) {
		return self::request(
			'POST',
			'/api/v1/me/access',
			array(
				'headers' => array_merge( self::bearer( $access_token ), array( 'Content-Type' => 'application/json' ) ),
				'body'    => wp_json_encode( $body ),
				'timeout' => 5,
			)
		);
	}

	/**
	 * POST /api/v1/posts with the site token.
	 *
	 * @param string $site_token      The site token.
	 * @param array  $body            The post fields.
	 * @param string $idempotency_key The key that makes a retry return the first answer.
	 * @return array|WP_Error
	 */
	public static function create_post( $site_token, array $body, $idempotency_key ) {
		return self::request(
			'POST',
			'/api/v1/posts',
			array(
				'headers' => array_merge(
					self::bearer( $site_token ),
					array(
						'Content-Type'    => 'application/json',
						'Idempotency-Key' => $idempotency_key,
					)
				),
				'body'    => wp_json_encode( $body ),
				'timeout' => 20,
			)
		);
	}

	/**
	 * GET /api/v1/posts with the site token: the live posts this site wrote, newest first.
	 *
	 * @param string $site_token The site token.
	 * @param int    $page       The page, from 1.
	 * @param int    $limit      Posts per page, at most 100.
	 * @return array|WP_Error items, has_more and the paging fields.
	 */
	public static function posts( $site_token, $page, $limit ) {
		return self::request(
			'GET',
			'/api/v1/posts?' . http_build_query(
				array(
					'status' => 'live',
					'page'   => (int) $page,
					'limit'  => (int) $limit,
				)
			),
			array(
				'headers' => self::bearer( $site_token ),
				'timeout' => 20,
			)
		);
	}

	/**
	 * PATCH /api/v1/posts/{id} with the site token.
	 *
	 * @param string $site_token The site token.
	 * @param int    $id         The Kreosus post id.
	 * @param array  $body       The fields to change.
	 * @return array|WP_Error
	 */
	public static function update_post( $site_token, $id, array $body ) {
		return self::request(
			'PATCH',
			'/api/v1/posts/' . (int) $id,
			array(
				'headers' => array_merge( self::bearer( $site_token ), array( 'Content-Type' => 'application/json' ) ),
				'body'    => wp_json_encode( $body ),
				'timeout' => 20,
			)
		);
	}

	/**
	 * DELETE /api/v1/posts/{id} with the site token.
	 *
	 * @param string $site_token The site token.
	 * @param int    $id         The Kreosus post id.
	 * @return array|WP_Error
	 */
	public static function delete_post( $site_token, $id ) {
		return self::request( 'DELETE', '/api/v1/posts/' . (int) $id, array( 'headers' => self::bearer( $site_token ) ) );
	}

	/**
	 * An Authorization header.
	 *
	 * @param string $token The bearer token.
	 * @return array<string, string>
	 */
	private static function bearer( $token ) {
		return array( 'Authorization' => 'Bearer ' . $token );
	}

	/**
	 * POST /oauth/token (client_secret_post).
	 *
	 * @param array $fields grant_type and the grant's fields; the client credentials are added.
	 * @return array|WP_Error
	 */
	public static function token( array $fields ) {
		$client = Kreosus_Options::client();
		$secret = Kreosus_Options::client_secret();
		if ( null === $client || null === $secret ) {
			return new WP_Error( 'kreosus_not_connected', __( 'This site is not connected to Kreosus.', 'kreosus' ) );
		}
		$fields['client_id']     = $client['client_id'];
		$fields['client_secret'] = $secret;
		return self::request( 'POST', '/oauth/token', array( 'body' => $fields ) );
	}

	/**
	 * POST /oauth/revoke for a refresh token. Kreosus answers 200 for unknown tokens too.
	 *
	 * @param string $refresh_token The token.
	 * @return array|WP_Error
	 */
	public static function revoke( $refresh_token ) {
		$client = Kreosus_Options::client();
		$secret = Kreosus_Options::client_secret();
		if ( null === $client || null === $secret ) {
			return new WP_Error( 'kreosus_not_connected', __( 'This site is not connected to Kreosus.', 'kreosus' ) );
		}
		return self::request(
			'POST',
			'/oauth/revoke',
			array(
				'body'    => array(
					'token'           => $refresh_token,
					'token_type_hint' => 'refresh_token',
					'client_id'       => $client['client_id'],
					'client_secret'   => $secret,
				),
				'timeout' => 5,
			)
		);
	}

	/**
	 * GET /api/oauth/userinfo.
	 *
	 * @param string $access_token The access token.
	 * @return array|WP_Error
	 */
	public static function userinfo( $access_token ) {
		return self::request( 'GET', '/api/oauth/userinfo', array( 'headers' => self::bearer( $access_token ) ) );
	}

	/**
	 * GET /api/v1/me/memberships.
	 *
	 * @param string $access_token The access token.
	 * @return array|WP_Error
	 */
	public static function memberships( $access_token ) {
		return self::request(
			'GET',
			'/api/v1/me/memberships',
			array(
				'headers' => self::bearer( $access_token ),
				'timeout' => 5,
			)
		);
	}

	/**
	 * Sends one request and decodes the JSON answer.
	 *
	 * @param string $method GET, POST, PATCH or DELETE.
	 * @param string $path   The path on the Kreosus host.
	 * @param array  $args   wp_remote_request() arguments.
	 * @return array|WP_Error
	 */
	private static function request( $method, $path, array $args ) {
		$args            = array_merge(
			array(
				'method'      => $method,
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'Kreosus-WordPress/' . KREOSUS_VERSION . '; ' . home_url( '/' ),
			),
			$args
		);
		$args['headers'] = array_merge( array( 'Accept' => 'application/json' ), isset( $args['headers'] ) ? $args['headers'] : array() );
		/**
		 * Filters the HTTP arguments of a Kreosus request, for example to trust a
		 * local test certificate.
		 *
		 * @param array  $args The wp_remote_request() arguments.
		 * @param string $path The path on the Kreosus host.
		 */
		$args = apply_filters( 'kreosus_http_args', $args, $path );

		$response = wp_remote_request( Kreosus_Options::base_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'kreosus_http',
				/* translators: %s: the HTTP library's error message. */
				sprintf( __( 'Kreosus could not be reached: %s', 'kreosus' ), $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $body ) ? $body : array();
		}
		return self::error( $status, is_array( $body ) ? $body : array() );
	}

	/**
	 * A WP_Error from a Kreosus error answer: the external API shape
	 * {status: false, error: {message, code}} or the OAuth shape {error, error_description}.
	 *
	 * @param int   $status The HTTP status.
	 * @param array $body   The decoded body.
	 * @return WP_Error
	 */
	private static function error( $status, array $body ) {
		$code    = '';
		$message = '';
		if ( isset( $body['error'] ) && is_array( $body['error'] ) ) {
			$code    = isset( $body['error']['code'] ) ? (string) $body['error']['code'] : '';
			$message = isset( $body['error']['message'] ) ? (string) $body['error']['message'] : '';
		} elseif ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
			$code    = $body['error'];
			$message = isset( $body['error_description'] ) ? (string) $body['error_description'] : '';
		}
		if ( '' === $message ) {
			/* translators: %d: an HTTP status code. */
			$message = sprintf( __( 'Kreosus answered with HTTP status %d.', 'kreosus' ), $status );
		}
		return new WP_Error(
			'kreosus_api',
			$message,
			array(
				'status' => $status,
				'code'   => $code,
			)
		);
	}
}

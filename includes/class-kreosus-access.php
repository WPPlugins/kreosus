<?php
/**
 * Asks Kreosus whether a signed-in reader may read gated content.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Kreosus keeps the one visibility rule. The plugin sends the audience and the
 * publish date to POST /api/v1/me/access with the reader's own token and caches
 * the answer per (user, post, post modified time) for CACHE_SECONDS. Sign-in,
 * sign-out and unlink drop a user's answers by moving a per-user generation that
 * is part of every cache key. Every failure counts as "no". Once Kreosus cannot
 * be reached in a request, the rest of that request answers "error" without a
 * call, so a slow Kreosus costs one timeout per page, not one per post.
 */
final class Kreosus_Access {

	const CACHE_SECONDS   = 600;
	const FAILURE_SECONDS = 30;

	/**
	 * Per-request answers.
	 *
	 * @var array<string, array>
	 */
	private static $memo = array();

	/**
	 * Kreosus could not be reached (transport error or timeout) in this request.
	 *
	 * @var bool
	 */
	private static $unreachable = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'bump' ) );
	}

	/**
	 * Action wp_login.
	 *
	 * @param string  $login The login.
	 * @param WP_User $user  The user.
	 */
	public static function on_login( $login, $user ) {
		if ( $user instanceof WP_User ) {
			self::bump( $user->ID );
		}
	}

	/**
	 * Drops every cached answer of a user.
	 *
	 * @param int $user_id The user.
	 */
	public static function bump( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		update_user_meta( $user_id, Kreosus_Options::META_ACCESS_GEN, self::generation( $user_id ) + 1 );
		self::$memo = array();
	}

	/**
	 * Clears the per-request state: the memo and the unreachable mark (tests).
	 */
	public static function reset_memo() {
		self::$memo        = array();
		self::$unreachable = false;
	}

	/**
	 * The answer for a signed-in user. state is allowed, denied, unlinked (no
	 * Kreosus account linked), expired (sign in with Kreosus again) or error.
	 *
	 * @param array    $audience An audience that is not public now.
	 * @param int      $user_id  The user (above 0).
	 * @param int|null $post_id  The post holding the content.
	 * @return array{state: string, unlocks_at: string|null}
	 */
	public static function check( array $audience, $user_id, $post_id = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || '' === (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true ) ) {
			return self::answer( 'unlinked' );
		}
		if ( 'invalid' === $audience['visibility'] ) {
			return self::answer( 'denied' );
		}
		if ( ! Kreosus_Membership::has_tokens( $user_id ) ) {
			// Disconnect or a revoked grant dropped the tokens: no cached answer counts any more.
			return self::answer( 'expired' );
		}
		$key = self::cache_key( $audience, $user_id, $post_id );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['state'] ) ) {
			self::$memo[ $key ] = $cached;
			return $cached;
		}

		$token = self::$unreachable ? null : Kreosus_Membership::user_token( $user_id );
		if ( is_wp_error( $token ) && 'kreosus_no_token' === $token->get_error_code() ) {
			return self::answer( 'expired' );
		}
		if ( null === $token ) {
			// Kreosus did not answer earlier in this request: do not wait for it again.
			$result = self::answer( 'error' );
		} elseif ( is_wp_error( $token ) ) {
			$result = self::failed( $user_id, $token );
		} else {
			$body                 = Kreosus_Audience::api_fields( $audience );
			$body['published_at'] = gmdate( 'c', self::published( $post_id ) );
			$answer               = Kreosus_Api::access( $token, $body );
			// Kreosus wraps the answer in a data envelope, as its other API answers.
			$reply = ! is_wp_error( $answer ) && isset( $answer['data'] ) && is_array( $answer['data'] ) ? $answer['data'] : $answer;
			if ( is_wp_error( $reply ) ) {
				$result = self::failed( $user_id, $reply );
			} elseif ( ! isset( $reply['allowed'] ) || ! is_bool( $reply['allowed'] ) ) {
				$result = self::failed( $user_id, new WP_Error( 'kreosus_bad_answer', 'The access answer has no allowed field.' ) );
			} else {
				$result = self::answer(
					$reply['allowed'] ? 'allowed' : 'denied',
					isset( $reply['unlocks_at'] ) && is_string( $reply['unlocks_at'] ) ? $reply['unlocks_at'] : null
				);
			}
		}
		set_transient( $key, $result, 'error' === $result['state'] ? self::FAILURE_SECONDS : self::CACHE_SECONDS );
		self::$memo[ $key ] = $result;
		return $result;
	}

	/**
	 * A cached answer without calling Kreosus, or null. For lists that cover many
	 * posts (comment widgets and feeds), where one call per post is too many.
	 *
	 * @param array    $audience An audience.
	 * @param int      $user_id  The user.
	 * @param int|null $post_id  The post.
	 * @return array{state: string, unlocks_at: string|null}|null
	 */
	public static function peek( array $audience, $user_id, $post_id = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || '' === (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true ) || 'invalid' === $audience['visibility'] ) {
			return null;
		}
		$key = self::cache_key( $audience, $user_id, $post_id );
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$cached = get_transient( $key );
		return is_array( $cached ) && isset( $cached['state'] ) ? $cached : null;
	}

	/**
	 * The publish time of a post (Unix), now for content outside a published post.
	 * A synced pattern (wp_block) counts as just published: its parts count from the
	 * post that shows them, so no pattern date can move a schedule past its first stage.
	 *
	 * @param int|null $post_id The post.
	 * @return int
	 */
	public static function published( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || 'wp_block' === $post->post_type || '0000-00-00 00:00:00' === $post->post_date_gmt || in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			return time();
		}
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * The transient name of an answer: user, generation, connected client, post,
	 * its modified time and the audience.
	 *
	 * @param array    $audience An audience.
	 * @param int      $user_id  The user.
	 * @param int|null $post_id  The post.
	 * @return string
	 */
	private static function cache_key( array $audience, $user_id, $post_id ) {
		$post   = $post_id ? get_post( $post_id ) : null;
		$client = Kreosus_Options::client();
		$parts  = array(
			$user_id,
			self::generation( $user_id ),
			null === $client ? '' : $client['client_id'],
			$post ? $post->ID : 0,
			$post ? $post->post_modified_gmt : '',
			wp_json_encode( $audience ),
		);
		return 'kreosus_a_' . $user_id . '_' . substr( hash( 'sha256', implode( '|', $parts ) ), 0, 32 );
	}

	/**
	 * A user's cache generation.
	 *
	 * @param int $user_id The user.
	 * @return int
	 */
	private static function generation( $user_id ) {
		return (int) get_user_meta( $user_id, Kreosus_Options::META_ACCESS_GEN, true );
	}

	/**
	 * An answer.
	 *
	 * @param string      $state      The state.
	 * @param string|null $unlocks_at When the reader's access starts, ISO 8601.
	 * @return array{state: string, unlocks_at: string|null}
	 */
	private static function answer( $state, $unlocks_at = null ) {
		return array(
			'state'      => $state,
			'unlocks_at' => $unlocks_at,
		);
	}

	/**
	 * Logs a failed check and answers "error", which counts as no.
	 *
	 * @param int      $user_id The user.
	 * @param WP_Error $error   The failure.
	 * @return array{state: string, unlocks_at: null}
	 */
	private static function failed( $user_id, WP_Error $error ) {
		if ( 'kreosus_http' === $error->get_error_code() ) {
			self::$unreachable = true;
		}
		Kreosus_Membership::log( 'access check for user ' . $user_id, $error );
		return self::answer( 'error' );
	}
}

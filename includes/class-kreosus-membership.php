<?php
/**
 * Who supports the connected creator, and at which tier.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads a signed-in user's membership of the connected creator through
 * /api/v1/me/memberships for the admin screens and the profile page, caches it
 * for CACHE_SECONDS per user, and keeps the creator's tiers for the editor. Who
 * may read gated content is not decided here: Kreosus_Access asks Kreosus.
 */
final class Kreosus_Membership {

	/** Kreosus' own cache hint for the entitlements answer (Entitlements_api::CACHE_SECONDS). */
	const CACHE_SECONDS = 60;

	/** How long a failed lookup is remembered, so an outage does not send a request per page view. */
	const FAILURE_SECONDS = 30;

	/** How often the last known membership in user meta is written again when nothing changed. */
	const REMEMBER_SECONDS = 3600;

	/** Statuses that count as a member: paying, renewal being retried, canceled or paused but paid through. */
	const MEMBER_STATUSES = array( 'active', 'grace', 'canceled_paid_through', 'paused' );

	/** How long a refresh may hold a user's lock: longer than the token request's timeout. */
	const REFRESH_LOCK_SECONDS = 30;

	/** How long a request waits for another request's refresh of the same user. */
	const REFRESH_WAIT_MS = 3000;

	/**
	 * Per-request memo of membership lookups.
	 *
	 * @var array<int, array>
	 */
	private static $memo = array();

	/**
	 * Whether the profile read failed in this request.
	 *
	 * @var bool
	 */
	private static $profile_failed = false;

	/**
	 * The membership state of a user.
	 *
	 * @param int $user_id The WordPress user.
	 * @return array{state: string, membership: array|null} state is member, none, unlinked, expired or error.
	 */
	public static function for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return array(
				'state'      => 'unlinked',
				'membership' => null,
			);
		}
		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}
		if ( '' === (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true ) ) {
			return array(
				'state'      => 'unlinked',
				'membership' => null,
			);
		}
		$cached = get_transient( self::cache_key( $user_id ) );
		if ( is_array( $cached ) && isset( $cached['state'] ) ) {
			self::$memo[ $user_id ] = $cached;
			return $cached;
		}
		return self::refresh( $user_id );
	}

	/**
	 * Asks Kreosus again and caches the answer.
	 *
	 * @param int         $user_id      The WordPress user.
	 * @param string|null $access_token A fresh token, as at sign-in; read from user meta when null.
	 * @return array{state: string, membership: array|null}
	 */
	public static function refresh( $user_id, $access_token = null ) {
		$user_id = (int) $user_id;
		$token   = null === $access_token ? self::user_token( $user_id ) : $access_token;
		if ( is_wp_error( $token ) && 'kreosus_no_token' === $token->get_error_code() ) {
			// The link stays, but Kreosus no longer accepts this site's grant: the reader signs in again.
			$result = array(
				'state'      => 'expired',
				'membership' => null,
			);
		} elseif ( is_wp_error( $token ) ) {
			$result = self::failed( $user_id, $token );
		} else {
			$answer = Kreosus_Api::memberships( $token );
			$result = is_wp_error( $answer ) ? self::failed( $user_id, $answer ) : self::from_answer( $answer );
		}
		set_transient( self::cache_key( $user_id ), $result, 'error' === $result['state'] ? self::FAILURE_SECONDS : self::CACHE_SECONDS );
		self::$memo[ $user_id ] = $result;
		if ( 'error' !== $result['state'] ) {
			self::remember( $user_id, $result );
		}
		return $result;
	}

	/**
	 * The last answer Kreosus gave for a user, for the admin screens, which never call Kreosus.
	 *
	 * @param int $user_id The WordPress user.
	 * @return array{state: string, tier_id: int|null, tier_name: string|null, checked_at: int}|null
	 */
	public static function last_known( $user_id ) {
		$stored = get_user_meta( (int) $user_id, Kreosus_Options::site_meta_key( Kreosus_Options::META_MEMBERSHIP ), true );
		return is_array( $stored ) && isset( $stored['state'], $stored['checked_at'] ) ? $stored : null;
	}

	/**
	 * The tier title of a last known membership: the connected creator's current
	 * title for that tier, else the name Kreosus sent.
	 *
	 * @param array $known A last_known() answer.
	 * @return string
	 */
	public static function tier_title( array $known ) {
		if ( ! empty( $known['tier_id'] ) ) {
			$tier = self::find_tier( (string) $known['tier_id'] );
			if ( null !== $tier && '' !== $tier['title'] ) {
				return $tier['title'];
			}
		}
		return isset( $known['tier_name'] ) ? (string) $known['tier_name'] : '';
	}

	/**
	 * Stores a lookup's state for last_known(): on a change, and at most hourly otherwise,
	 * so a page view does not write user meta each time.
	 *
	 * @param int   $user_id The WordPress user.
	 * @param array $result  A refresh() answer.
	 */
	private static function remember( $user_id, array $result ) {
		$membership = $result['membership'];
		$known      = array(
			'state'      => $result['state'],
			'tier_id'    => is_array( $membership ) && ! empty( $membership['tier_id'] ) ? (int) $membership['tier_id'] : null,
			'tier_name'  => is_array( $membership ) && isset( $membership['tier_name'] ) ? (string) $membership['tier_name'] : null,
			'checked_at' => time(),
		);
		$stored     = self::last_known( $user_id );
		if ( null !== $stored && $stored['state'] === $known['state'] && $stored['tier_id'] === $known['tier_id']
			&& $stored['checked_at'] > time() - self::REMEMBER_SECONDS ) {
			return;
		}
		update_user_meta( $user_id, Kreosus_Options::site_meta_key( Kreosus_Options::META_MEMBERSHIP ), $known );
	}

	/**
	 * Drops the cached answer of a user.
	 *
	 * @param int $user_id The WordPress user.
	 */
	public static function forget( $user_id ) {
		unset( self::$memo[ (int) $user_id ] );
		delete_transient( self::cache_key( $user_id ) );
	}

	/**
	 * Clears the per-request memo (tests and long-running processes).
	 */
	public static function reset_memo() {
		self::$memo           = array();
		self::$profile_failed = false;
	}

	/**
	 * The creator's tiers, cheapest first: id, title, amount, currency.
	 *
	 * @return array<int, array{id: int, title: string, amount: float, currency: string}>
	 */
	public static function tiers() {
		$profile = self::profile();
		if ( null === $profile || empty( $profile['tiers'] ) || ! is_array( $profile['tiers'] ) ) {
			return array();
		}
		$tiers = array();
		foreach ( $profile['tiers'] as $tier ) {
			if ( ! is_array( $tier ) || ! isset( $tier['id'], $tier['amount'] ) ) {
				continue;
			}
			$tiers[] = array(
				'id'       => (int) $tier['id'],
				'title'    => isset( $tier['title'] ) ? (string) $tier['title'] : '',
				'amount'   => (float) $tier['amount'],
				'currency' => isset( $tier['currency'] ) ? (string) $tier['currency'] : '',
			);
		}
		usort(
			$tiers,
			static function ( $a, $b ) {
				return $a['amount'] <=> $b['amount'];
			}
		);
		return $tiers;
	}

	/**
	 * One tier by id or by title (case-insensitive), or null.
	 *
	 * @param string $id_or_title The tier id or title.
	 * @return array|null
	 */
	public static function find_tier( $id_or_title ) {
		$id_or_title = trim( (string) $id_or_title );
		foreach ( self::tiers() as $tier ) {
			if ( (string) $tier['id'] === $id_or_title || 0 === strcasecmp( $tier['title'], $id_or_title ) ) {
				return $tier;
			}
		}
		return null;
	}

	/**
	 * The creator profile: a 10-minute cache, then a fresh read, then the last good
	 * copy. Tiers change rarely, so a stale copy is better than locking every
	 * member out while Kreosus is unreachable. A failed read is remembered for the
	 * rest of the request and for FAILURE_SECONDS, so an outage does not put a
	 * blocking request in every audience and tier lookup.
	 *
	 * @param bool $fresh Skip the caches, the failure one too.
	 * @return array|null
	 */
	public static function profile( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( Kreosus_Options::PROFILE_CACHE );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$failing = ! $fresh && ( self::$profile_failed || false !== get_transient( Kreosus_Options::PROFILE_FAILED ) );
		if ( null !== Kreosus_Options::client() && ! $failing ) {
			$answer = Kreosus_Connect::with_site_token( array( 'Kreosus_Api', 'profile' ) );
			if ( ! is_wp_error( $answer ) && isset( $answer['creator'] ) ) {
				return self::store_profile( $answer );
			}
			self::log( 'profile', is_wp_error( $answer ) ? $answer : new WP_Error( 'kreosus_bad_answer', 'The profile answer has no creator.' ) );
			self::$profile_failed = true;
			set_transient( Kreosus_Options::PROFILE_FAILED, 1, self::FAILURE_SECONDS );
		}
		$last = get_option( Kreosus_Options::PROFILE );
		return is_array( $last ) ? $last : null;
	}

	/**
	 * Caches a /api/v1/profile answer and keeps it as the last good copy.
	 *
	 * @param array $answer The decoded answer.
	 * @return array The stored creator and tiers.
	 */
	public static function store_profile( array $answer ) {
		$profile = array(
			'creator' => isset( $answer['creator'] ) && is_array( $answer['creator'] ) ? $answer['creator'] : array(),
			'tiers'   => isset( $answer['tiers'] ) && is_array( $answer['tiers'] ) ? $answer['tiers'] : array(),
		);
		set_transient( Kreosus_Options::PROFILE_CACHE, $profile, Kreosus_Options::PROFILE_TTL );
		self::$profile_failed = false;
		delete_transient( Kreosus_Options::PROFILE_FAILED );
		if ( false === get_option( Kreosus_Options::PROFILE, false ) ) {
			add_option( Kreosus_Options::PROFILE, $profile, '', false );
		} else {
			update_option( Kreosus_Options::PROFILE, $profile, false );
		}
		return $profile;
	}

	/**
	 * Stores the tokens of a sign-in or a refresh on this site in one user meta row,
	 * with the client that issued them and the Kreosus account they were issued for,
	 * so a reader never sees one account's token beside another account's tags.
	 * Refuses the tokens when the client is no longer this site's or the user is no
	 * longer linked to that account (another request connected another client or
	 * unlinked), before the write and again after it, and then revokes the refused
	 * refresh token at Kreosus while the client that issued it is still connected.
	 *
	 * @param int         $user_id   The WordPress user.
	 * @param array       $tokens    The /oauth/token answer.
	 * @param string|null $client_id The client the tokens were issued to; null for the current one.
	 * @param string|null $sub       The Kreosus account they were issued for; null for the user's current link.
	 * @return bool Whether the tokens were stored.
	 */
	public static function store_tokens( $user_id, array $tokens, $client_id = null, $sub = null ) {
		$user_id = (int) $user_id;
		// Read the client and the link from the database: another request may have changed them.
		$client  = self::current_client();
		$current = self::current_sub( $user_id );
		$sub     = null === $sub ? $current : (string) $sub;
		if ( null === $client || ( null !== $client_id && ! hash_equals( (string) $client['client_id'], (string) $client_id ) )
			|| '' === $sub || $current !== $sub ) {
			self::revoke_refused( $tokens, null === $client_id ? null : (string) $client_id );
			return false;
		}
		$client_id = (string) $client['client_id'];
		$previous  = self::row( $user_id );
		// A refresh answer without a new refresh token keeps the one of the same grant.
		$same = null !== $previous && $previous['client'] === $client_id && $previous['sub'] === $sub;
		$row  = array(
			'client'  => $client_id,
			'sub'     => $sub,
			'access'  => $same ? $previous['access'] : '',
			'expires' => $same ? $previous['expires'] : 0,
			'refresh' => $same ? $previous['refresh'] : '',
		);
		if ( ! empty( $tokens['access_token'] ) ) {
			$expires        = isset( $tokens['expires_in'] ) ? (int) $tokens['expires_in'] : 3600;
			$row['access']  = Kreosus_Crypto::encrypt( (string) $tokens['access_token'] );
			$row['expires'] = time() + max( 0, $expires - 60 );
		}
		if ( ! empty( $tokens['refresh_token'] ) ) {
			$row['refresh'] = Kreosus_Crypto::encrypt( (string) $tokens['refresh_token'] );
		}
		update_user_meta( $user_id, self::key( Kreosus_Options::META_TOKENS ), $row );
		$now = self::current_client();
		if ( null === $now || ! hash_equals( (string) $now['client_id'], $client_id ) || self::current_sub( $user_id ) !== $sub ) {
			// Only this write goes: a row another request stored meanwhile checks itself.
			self::delete_row( $user_id, $row );
			self::forget( $user_id );
			Kreosus_Access::bump( $user_id );
			self::revoke_refused( $tokens, $client_id );
			return false;
		}
		return true;
	}

	/**
	 * Revokes the refresh token of tokens the site refused to keep, best effort. Only
	 * the client that issued a token can revoke it, so nothing is sent once another
	 * client is connected (connecting another client ends the old one's grants).
	 *
	 * @param array       $tokens    The /oauth/token answer.
	 * @param string|null $client_id The client that issued them; null for the current one.
	 */
	private static function revoke_refused( array $tokens, $client_id ) {
		$client = self::current_client();
		if ( empty( $tokens['refresh_token'] ) || null === $client
			|| ( null !== $client_id && ! hash_equals( (string) $client['client_id'], $client_id ) ) ) {
			return;
		}
		Kreosus_Api::revoke( (string) $tokens['refresh_token'] );
	}

	/**
	 * Moves the token rows of earlier layouts on this site into one row per user, on
	 * the upgrade to 0.2.0. Rows tagged with a client and an account keep their tags
	 * (they are checked against the connected client and the link when used). Plugin
	 * 0.1's rows name no client and no account: on a single site there was only ever
	 * this site's client (connecting another one dropped every token), so they are
	 * tied to the connected client and the user's current link. On a network nothing
	 * tells which site's client issued them, and the readers sign in again, as they do
	 * for a row with only one of the two tags. The 0.2 code writes no legacy row, so
	 * nothing it writes, not even a write cut short, is adopted here.
	 */
	public static function adopt_legacy_tokens() {
		$users  = get_users(
			array(
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- runs once, on upgrade.
					'relation' => 'OR',
					array(
						'key'     => self::key( Kreosus_Options::META_REFRESH ),
						'compare' => 'EXISTS',
					),
					array(
						'key'     => self::key( Kreosus_Options::META_ACCESS ),
						'compare' => 'EXISTS',
					),
				),
				'fields'     => 'ID',
				'number'     => -1,
				'blog_id'    => 0,
			)
		);
		$client = self::current_client();
		foreach ( $users as $user_id ) {
			$user_id   = (int) $user_id;
			$issued_to = (string) get_user_meta( $user_id, self::key( Kreosus_Options::META_TOKEN_CLIENT ), true );
			$issued    = (string) get_user_meta( $user_id, self::key( Kreosus_Options::META_TOKEN_SUB ), true );
			$sub       = (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true );
			if ( '' === $issued_to && '' === $issued && ! is_multisite() && null !== $client && '' !== $sub ) {
				$issued_to = (string) $client['client_id'];
				$issued    = $sub;
			}
			if ( '' !== $issued_to && '' !== $issued ) {
				$access  = (string) get_user_meta( $user_id, self::key( Kreosus_Options::META_ACCESS ), true );
				$refresh = (string) get_user_meta( $user_id, self::key( Kreosus_Options::META_REFRESH ), true );
				// Unique: a row a sign-in stored meanwhile is newer than these.
				add_user_meta(
					$user_id,
					self::key( Kreosus_Options::META_TOKENS ),
					array(
						'client'  => $issued_to,
						'sub'     => $issued,
						'access'  => $access,
						'expires' => '' === $access ? 0 : (int) get_user_meta( $user_id, self::key( Kreosus_Options::META_ACCESS_EXPIRES ), true ),
						'refresh' => $refresh,
					),
					true
				);
			}
			foreach ( Kreosus_Options::legacy_token_names() as $name ) {
				delete_user_meta( $user_id, self::key( $name ) );
			}
		}
	}

	/**
	 * The connected client, read from the database.
	 *
	 * @return array|null
	 */
	private static function current_client() {
		wp_cache_delete( Kreosus_Options::CLIENT, 'options' );
		return Kreosus_Options::client();
	}

	/**
	 * The Kreosus account the user is linked to now, read from the database; '' when unlinked.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string
	 */
	private static function current_sub( $user_id ) {
		wp_cache_delete( $user_id, 'user_meta' );
		return (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true );
	}

	/**
	 * Removes a user's tokens on this site and cached membership, and ends every
	 * cached access answer of the user.
	 *
	 * @param int $user_id The WordPress user.
	 */
	public static function drop_tokens( $user_id ) {
		foreach ( Kreosus_Options::token_meta_keys() as $meta_key ) {
			delete_user_meta( $user_id, $meta_key );
		}
		self::forget( $user_id );
		Kreosus_Access::bump( $user_id );
	}

	/**
	 * Ends the user's tokens on this site that were issued for one Kreosus account:
	 * revokes the refresh token at Kreosus while its client is connected, then deletes
	 * exactly the row that was read. A row another request stored meanwhile (a relink
	 * to another account) is never touched, and neither is a row of another account.
	 *
	 * @param int    $user_id The WordPress user.
	 * @param string $sub     The Kreosus account being unlinked.
	 */
	public static function end_tokens_of( $user_id, $sub ) {
		$user_id = (int) $user_id;
		$sub     = (string) $sub;
		wp_cache_delete( $user_id, 'user_meta' );
		$stored = get_user_meta( $user_id, self::key( Kreosus_Options::META_TOKENS ), true );
		$row    = self::row( $user_id );
		foreach ( Kreosus_Options::legacy_token_names() as $name ) {
			delete_user_meta( $user_id, self::key( $name ) );
		}
		if ( '' === $sub || null === $row || $row['sub'] !== $sub ) {
			return;
		}
		$client  = Kreosus_Options::client();
		$refresh = Kreosus_Crypto::decrypt( $row['refresh'] );
		if ( null !== $client && null !== $refresh && hash_equals( (string) $client['client_id'], $row['client'] ) ) {
			Kreosus_Api::revoke( $refresh );
		}
		self::delete_row( $user_id, $stored );
		self::forget( $user_id );
		Kreosus_Access::bump( $user_id );
	}

	/**
	 * Deletes the user's token row on this site only while it still holds this exact
	 * value, in one statement. delete_user_meta() with a value selects the row ids
	 * first and deletes by id after, so a row another request rewrote in between
	 * (a relink storing its tokens) would go too.
	 *
	 * @param int   $user_id The WordPress user.
	 * @param mixed $value   The row as it was read or written.
	 */
	private static function delete_row( $user_id, $value ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- an atomic compare-and-delete; the cache is cleared next.
		$wpdb->delete(
			$wpdb->usermeta,
			array(
				'user_id'    => (int) $user_id,
				'meta_key'   => self::key( Kreosus_Options::META_TOKENS ),
				'meta_value' => maybe_serialize( $value ),
			)
		);
		// phpcs:enable
		wp_cache_delete( (int) $user_id, 'user_meta' );
	}

	/**
	 * Whether the user has tokens on this site for the connected client and the current link.
	 *
	 * @param int $user_id The WordPress user.
	 * @return bool
	 */
	public static function has_tokens( $user_id ) {
		$stored = self::stored( (int) $user_id, Kreosus_Options::client() );
		return null !== $stored && ( null !== $stored['refresh'] || null !== $stored['access'] );
	}

	/**
	 * The user's refresh token on this site for the connected client and the current link, or null.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string|null
	 */
	public static function refresh_token( $user_id ) {
		$stored = self::stored( (int) $user_id, Kreosus_Options::client() );
		return null === $stored ? null : $stored['refresh'];
	}

	/**
	 * The refresh token the connected client issued to the user on this site, for
	 * whichever Kreosus account, so an unlink or a deleted user can revoke it. Never
	 * used to call Kreosus on the reader's behalf.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string|null
	 */
	public static function issued_refresh_token( $user_id ) {
		$client = Kreosus_Options::client();
		$row    = self::row( (int) $user_id );
		if ( null === $client || null === $row || ! hash_equals( (string) $client['client_id'], $row['client'] ) ) {
			return null;
		}
		return Kreosus_Crypto::decrypt( $row['refresh'] );
	}

	/**
	 * A live access token for the user, refreshing it when it expired. The error
	 * code kreosus_no_token means the reader has to sign in with Kreosus again.
	 *
	 * Kreosus treats a refresh token used twice as stolen and ends the whole grant,
	 * so one request per user refreshes, under a lock; a request that finds the lock
	 * taken waits for the new token and, when it does not come in time, fails this
	 * once without dropping anything.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string|WP_Error
	 */
	public static function user_token( $user_id ) {
		$user_id = (int) $user_id;
		$client  = Kreosus_Options::client();
		$stored  = self::stored( $user_id, $client );
		if ( null !== $stored && null !== $stored['access'] && $stored['expires'] > time() ) {
			return $stored['access'];
		}
		if ( null === $stored || null === $stored['refresh'] ) {
			return self::no_token();
		}
		$lock = self::lock( $user_id );
		if ( null === $lock ) {
			return self::wait_for_refresh( $user_id, $client );
		}
		// Another request may have refreshed between the first read and the lock.
		wp_cache_delete( $user_id, 'user_meta' );
		$stored = self::stored( $user_id, $client );
		if ( null !== $stored && null !== $stored['access'] && $stored['expires'] > time() ) {
			self::unlock( $user_id, $lock );
			return $stored['access'];
		}
		if ( null === $stored || null === $stored['refresh'] ) {
			self::unlock( $user_id, $lock );
			return self::no_token();
		}
		$refresh = $stored['refresh'];
		$tokens  = Kreosus_Api::token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);
		if ( ! is_wp_error( $tokens ) && empty( $tokens['access_token'] ) ) {
			$tokens = new WP_Error( 'kreosus_bad_answer', 'The token answer has no access token.' );
		}
		if ( is_wp_error( $tokens ) ) {
			// A request that held an expired lock may have rotated the token a moment ago: use its result.
			wp_cache_delete( $user_id, 'user_meta' );
			$now = self::stored( $user_id, $client );
			if ( null !== $now && null !== $now['refresh'] && $now['refresh'] !== $refresh && null !== $now['access'] ) {
				self::unlock( $user_id, $lock );
				return $now['access'];
			}
			$data = $tokens->get_error_data();
			if ( is_array( $data ) && isset( $data['code'] ) && 'invalid_grant' === $data['code'] ) {
				self::drop_tokens( $user_id );
			}
			self::unlock( $user_id, $lock );
			return $tokens;
		}
		$stored_now = self::store_tokens( $user_id, $tokens, $client['client_id'], $stored['sub'] );
		self::unlock( $user_id, $lock );
		return $stored_now ? (string) $tokens['access_token'] : self::no_token();
	}

	/**
	 * Waits for the refresh another request is running for the user.
	 *
	 * @param int        $user_id The WordPress user.
	 * @param array|null $client  The connected client.
	 * @return string|WP_Error
	 */
	private static function wait_for_refresh( $user_id, $client ) {
		$waited = 0;
		while ( $waited < self::REFRESH_WAIT_MS ) {
			usleep( 100000 );
			$waited += 100;
			wp_cache_delete( $user_id, 'user_meta' );
			$stored = self::stored( $user_id, $client );
			if ( null === $stored || null === $stored['refresh'] ) {
				// The other request learned that Kreosus ended the grant.
				return self::no_token();
			}
			if ( null !== $stored['access'] && $stored['expires'] > time() ) {
				return $stored['access'];
			}
		}
		return new WP_Error( 'kreosus_refresh_busy', 'Another request is refreshing this user\'s token; try again in a moment.' );
	}

	/**
	 * The user's tokens on this site, when they were issued to the connected client
	 * for the Kreosus account the user is linked to now. The tokens and the client and
	 * account they belong to come from one row, read at once.
	 *
	 * @param int        $user_id The WordPress user.
	 * @param array|null $client  The connected client.
	 * @return array{access: string|null, expires: int, refresh: string|null, sub: string}|null
	 */
	private static function stored( $user_id, $client ) {
		$row = self::row( $user_id );
		if ( null === $client || null === $row ) {
			return null;
		}
		$linked = (string) get_user_meta( $user_id, Kreosus_Options::META_SUB, true );
		if ( '' === $row['sub'] || ! hash_equals( (string) $client['client_id'], $row['client'] ) || $linked !== $row['sub'] ) {
			return null;
		}
		$access  = Kreosus_Crypto::decrypt( $row['access'] );
		$refresh = Kreosus_Crypto::decrypt( $row['refresh'] );
		if ( null === $access && null === $refresh ) {
			return null;
		}
		return array(
			'access'  => $access,
			'expires' => $row['expires'],
			'refresh' => $refresh,
			'sub'     => $row['sub'],
		);
	}

	/**
	 * The user's token row on this site as stored, whoever it belongs to, or null.
	 *
	 * @param int $user_id The WordPress user.
	 * @return array{client: string, sub: string, access: string, expires: int, refresh: string}|null
	 */
	private static function row( $user_id ) {
		$row = get_user_meta( (int) $user_id, self::key( Kreosus_Options::META_TOKENS ), true );
		if ( ! is_array( $row ) || empty( $row['client'] ) ) {
			return null;
		}
		return array(
			'client'  => (string) $row['client'],
			'sub'     => isset( $row['sub'] ) ? (string) $row['sub'] : '',
			'access'  => isset( $row['access'] ) ? (string) $row['access'] : '',
			'expires' => isset( $row['expires'] ) ? (int) $row['expires'] : 0,
			'refresh' => isset( $row['refresh'] ) ? (string) $row['refresh'] : '',
		);
	}

	/**
	 * Takes the user's refresh lock on this site: a row in the options table that only
	 * one INSERT can create. A lock older than REFRESH_LOCK_SECONDS (its request died)
	 * is taken over with a compare-and-swap on its value.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string|null The lock value to release it with, or null when another request holds it.
	 */
	private static function lock( $user_id ) {
		global $wpdb;
		$name  = self::lock_name( $user_id );
		$value = ( time() + self::REFRESH_LOCK_SECONDS ) . ':' . wp_generate_password( 16, false );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- an atomic lock; the options API cannot insert only when absent.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $value ) ) ) {
			return $value;
		}
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( null !== $held && (int) strtok( (string) $held, ':' ) < time()
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $name, $held ) ) ) {
			return $value;
		}
		// phpcs:enable
		return null;
	}

	/**
	 * Releases the user's refresh lock, when it is still this request's.
	 *
	 * @param int    $user_id The WordPress user.
	 * @param string $value   The value lock() returned.
	 */
	private static function unlock( $user_id, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row lock() wrote.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::lock_name( $user_id ), $value ) );
	}

	/**
	 * The option name of a user's refresh lock.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string
	 */
	private static function lock_name( $user_id ) {
		return 'kreosus_refresh_lock_' . (int) $user_id;
	}

	/**
	 * This site's user meta key of a per-site value.
	 *
	 * @param string $name The meta name.
	 * @return string
	 */
	private static function key( $name ) {
		return Kreosus_Options::site_meta_key( $name );
	}

	/**
	 * The "sign in with Kreosus again" error.
	 *
	 * @return WP_Error
	 */
	private static function no_token() {
		return new WP_Error( 'kreosus_no_token', 'No usable token for this site; the user has to sign in with Kreosus again.' );
	}

	/**
	 * The state from a /me/memberships answer: only the connected creator's row
	 * with a member status counts.
	 *
	 * @param array $answer The decoded answer.
	 * @return array{state: string, membership: array|null}
	 */
	private static function from_answer( array $answer ) {
		$client     = Kreosus_Options::client();
		$creator_id = null === $client ? 0 : (int) $client['creator_id'];
		$rows       = isset( $answer['data'] ) && is_array( $answer['data'] ) ? $answer['data'] : array();
		$best       = null;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['creator_id'], $row['status'] ) ) {
				continue;
			}
			if ( (int) $row['creator_id'] !== $creator_id || ! in_array( $row['status'], self::MEMBER_STATUSES, true ) ) {
				continue;
			}
			$membership = array(
				'tier_id'            => isset( $row['tier_id'] ) ? (int) $row['tier_id'] : null,
				'tier_name'          => isset( $row['tier_name'] ) ? (string) $row['tier_name'] : null,
				'status'             => (string) $row['status'],
				'current_period_end' => isset( $row['current_period_end'] ) ? (string) $row['current_period_end'] : null,
			);
			if ( null === $best || self::amount_of( $membership ) > self::amount_of( $best ) ) {
				$best = $membership;
			}
		}
		return array(
			'state'      => null === $best ? 'none' : 'member',
			'membership' => $best,
		);
	}

	/**
	 * The tier amount of a membership row, -1 without a known tier. Picks the
	 * highest of several rows for the admin screens.
	 *
	 * @param array $membership The row.
	 * @return float
	 */
	private static function amount_of( array $membership ) {
		$amount = empty( $membership['tier_id'] ) ? null : self::tier_amount( (string) $membership['tier_id'] );
		return null === $amount ? -1.0 : $amount;
	}

	/**
	 * A tier's amount by id, or null for an unknown tier.
	 *
	 * @param string $tier_id The tier id.
	 * @return float|null
	 */
	private static function tier_amount( $tier_id ) {
		foreach ( self::tiers() as $tier ) {
			if ( (string) $tier['id'] === (string) $tier_id ) {
				return $tier['amount'];
			}
		}
		return null;
	}

	/**
	 * Logs a failed lookup and answers "error", which every gate treats as not a member.
	 *
	 * @param int      $user_id The WordPress user.
	 * @param WP_Error $error   The failure.
	 * @return array{state: string, membership: null}
	 */
	private static function failed( $user_id, WP_Error $error ) {
		self::log( 'memberships for user ' . $user_id, $error );
		return array(
			'state'      => 'error',
			'membership' => null,
		);
	}

	/**
	 * Writes a failure to the PHP error log and fires kreosus_api_error.
	 *
	 * @param string   $what  What failed.
	 * @param WP_Error $error The failure.
	 */
	public static function log( $what, WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? ' (HTTP ' . (int) $data['status'] . ')' : '';
		error_log( '[kreosus] ' . $what . ' failed' . $status . ': ' . $error->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		/**
		 * Fires when a Kreosus call fails.
		 *
		 * @param string   $what  What failed.
		 * @param WP_Error $error The failure.
		 */
		do_action( 'kreosus_api_error', $what, $error );
	}

	/**
	 * The transient name of a user's membership.
	 *
	 * @param int $user_id The WordPress user.
	 * @return string
	 */
	private static function cache_key( $user_id ) {
		return 'kreosus_m_' . (int) $user_id;
	}
}

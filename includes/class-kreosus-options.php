<?php
/**
 * Stored settings and the connected site client.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * One home for every option, meta key and transient name the plugin writes, so
 * uninstall.php removes exactly these. Secrets are encrypted and never autoloaded.
 */
final class Kreosus_Options {

	/** The plugin version whose upgrade steps ran on this site; plugin 0.1 stored none. */
	const VERSION = 'kreosus_version';

	/** The creator API key of plugin 0.1, deleted on upgrade: the plugin keeps no API key now. */
	const LEGACY_API_KEY      = 'kreosus_api_key';
	const RECONNECT_NOTICE    = 'kreosus_reconnect_notice';
	const CLIENT              = 'kreosus_client';
	const CLIENT_SECRET       = 'kreosus_client_secret';
	const SETTINGS            = 'kreosus_settings';
	const PROFILE             = 'kreosus_profile';
	const PROFILE_CACHE       = 'kreosus_profile_fresh';
	const PROFILE_TTL         = 600;
	const PROFILE_FAILED      = 'kreosus_profile_failed';
	const META_SUB            = 'kreosus_sub';
	const META_NAME           = 'kreosus_username';
	const META_TOKENS         = 'kreosus_tokens';
	const META_REFRESH        = 'kreosus_refresh_token';
	const META_ACCESS         = 'kreosus_access_token';
	const META_ACCESS_EXPIRES = 'kreosus_access_expires';
	const META_TOKEN_CLIENT   = 'kreosus_token_client';
	const META_TOKEN_SUB      = 'kreosus_token_sub';
	const META_MEMBERSHIP     = 'kreosus_membership';
	const META_NOTICE_OFF     = 'kreosus_notice_dismissed';
	const META_ACCESS_GEN     = 'kreosus_access_generation';
	const DEFAULT_ROLE        = 'subscriber';
	const POST_GATE           = '_kreosus_gate';
	const POST_TEASER         = '_kreosus_teaser';
	const POST_HAS_GATED      = '_kreosus_has_gated_part';
	const POST_SYNC           = '_kreosus_sync';
	const POST_REMOTE_ID      = '_kreosus_remote_id';
	const POST_REMOTE_URL     = '_kreosus_remote_url';
	const POST_SYNC_STATE     = '_kreosus_sync_state';
	const SCOPE_SITE_READ     = 'kreosus.site:read';
	const SCOPE_POSTS_WRITE   = 'kreosus.posts:write';

	/** The only capabilities a role for new accounts may hold (Subscriber's). */
	const SAFE_CAPS = array( 'read', 'level_0' );

	/**
	 * Every option name, for uninstall.
	 *
	 * @return string[]
	 */
	public static function option_names() {
		return array( self::LEGACY_API_KEY, self::RECONNECT_NOTICE, self::CLIENT, self::CLIENT_SECRET, self::SETTINGS, self::PROFILE, self::VERSION );
	}

	/**
	 * Every user meta name, for uninstall. The per-site ones (site_meta_names()) are
	 * stored under site_meta_key() on every site but the main one.
	 *
	 * @return string[]
	 */
	public static function user_meta_keys() {
		return array_merge( self::site_meta_names(), array( self::META_SUB, self::META_NAME, self::META_NOTICE_OFF, self::META_ACCESS_GEN ) );
	}

	/**
	 * The user meta a site keeps for itself: the reader's tokens with the client and the
	 * Kreosus account they were issued to (and the rows of earlier layouts), and the last
	 * known membership of this site's creator. The Kreosus account link (sub, username)
	 * is the same on every site of a network.
	 *
	 * @return string[]
	 */
	public static function site_meta_names() {
		return array_merge( array( self::META_TOKENS ), self::legacy_token_names(), array( self::META_MEMBERSHIP ) );
	}

	/**
	 * The token rows of earlier layouts: plugin 0.1's untagged tokens, then tokens and
	 * their client and account tags in separate rows.
	 *
	 * @return string[]
	 */
	public static function legacy_token_names() {
		return array( self::META_REFRESH, self::META_ACCESS, self::META_ACCESS_EXPIRES, self::META_TOKEN_CLIENT, self::META_TOKEN_SUB );
	}

	/**
	 * This site's user meta keys of the stored tokens, the earlier layouts' rows too.
	 *
	 * @return string[]
	 */
	public static function token_meta_keys() {
		return array_map( array( __CLASS__, 'site_meta_key' ), array_merge( array( self::META_TOKENS ), self::legacy_token_names() ) );
	}

	/**
	 * The user meta key of a per-site value on the current site. A single site and the
	 * main site of a network use the name itself (where plugin 0.1 kept the tokens);
	 * every other site of a network prefixes it with its table prefix, as user options do.
	 *
	 * @param string $name One of site_meta_names().
	 * @return string
	 */
	public static function site_meta_key( $name ) {
		global $wpdb;
		if ( ! is_multisite() || is_main_site() ) {
			return $name;
		}
		return $wpdb->get_blog_prefix() . $name;
	}

	/**
	 * Every post meta key, for uninstall.
	 *
	 * @return string[]
	 */
	public static function post_meta_keys() {
		return array( self::POST_GATE, self::POST_TEASER, self::POST_HAS_GATED, self::POST_SYNC, self::POST_REMOTE_ID, self::POST_REMOTE_URL, self::POST_SYNC_STATE );
	}

	/**
	 * The Kreosus host, without a trailing slash. The KREOSUS_BASE_URL constant or
	 * the kreosus_base_url filter points a test site at another host.
	 *
	 * @return string
	 */
	public static function base_url() {
		$base = defined( 'KREOSUS_BASE_URL' ) ? (string) KREOSUS_BASE_URL : 'https://kreosus.com';
		/**
		 * Filters the Kreosus base URL.
		 *
		 * @param string $base For example https://kreosus.com.
		 */
		$base = (string) apply_filters( 'kreosus_base_url', $base );
		return untrailingslashit( esc_url_raw( $base ) );
	}

	/**
	 * The connected site client: client_id, creator_id, creator_slug, redirect_uri, scope,
	 * site_scope (the site permissions the creator approved) and connected_at.
	 *
	 * @return array|null
	 */
	public static function client() {
		$client = get_option( self::CLIENT );
		return is_array( $client ) && ! empty( $client['client_id'] ) ? $client : null;
	}

	/**
	 * The client secret, or null.
	 *
	 * @return string|null
	 */
	public static function client_secret() {
		return Kreosus_Crypto::decrypt( get_option( self::CLIENT_SECRET, '' ) );
	}

	/**
	 * Stores the site client Kreosus returned.
	 *
	 * @param array  $client The client fields without the secret.
	 * @param string $secret The client secret.
	 */
	public static function set_client( array $client, $secret ) {
		self::put( self::CLIENT, $client );
		self::put( self::CLIENT_SECRET, Kreosus_Crypto::encrypt( $secret ) );
	}

	/**
	 * Forgets the site client.
	 */
	public static function clear_client() {
		delete_option( self::CLIENT );
		delete_option( self::CLIENT_SECRET );
	}

	/**
	 * The site permissions the creator approved, as a list.
	 *
	 * @return string[]
	 */
	public static function site_scopes() {
		$client = self::client();
		if ( null === $client || empty( $client['site_scope'] ) ) {
			return array();
		}
		return array_values( array_filter( explode( ' ', (string) $client['site_scope'] ) ) );
	}

	/**
	 * Whether the creator approved a site permission.
	 *
	 * @param string $scope For example kreosus.posts:write.
	 * @return bool
	 */
	public static function has_site_scope( $scope ) {
		return in_array( $scope, self::site_scopes(), true );
	}

	/**
	 * The connected creator's URL name, or ''.
	 *
	 * @return string
	 */
	public static function creator_slug() {
		$client = self::client();
		return null === $client ? '' : (string) $client['creator_slug'];
	}

	/**
	 * Plugin settings with defaults.
	 *
	 * @return array{allow_registration: bool, login_button: bool, new_user_role: string, sync_enabled: bool, sync_default: bool}
	 */
	public static function settings() {
		$stored = get_option( self::SETTINGS );
		$stored = is_array( $stored ) ? $stored : array();
		$role   = isset( $stored['new_user_role'] ) ? (string) $stored['new_user_role'] : self::DEFAULT_ROLE;
		return array(
			'allow_registration' => ! empty( $stored['allow_registration'] ),
			'login_button'       => ! isset( $stored['login_button'] ) || ! empty( $stored['login_button'] ),
			// Checked again on read: a role can gain capabilities after it was chosen.
			'new_user_role'      => self::is_safe_role( $role ) ? $role : self::DEFAULT_ROLE,
			'sync_enabled'       => ! empty( $stored['sync_enabled'] ),
			'sync_default'       => ! isset( $stored['sync_default'] ) || ! empty( $stored['sync_default'] ),
		);
	}

	/**
	 * Roles a new account made by Sign in with Kreosus may get: name by slug.
	 * A role that can write or run the site never qualifies.
	 *
	 * @return array<string, string>
	 */
	public static function safe_roles() {
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( self::is_safe_role( $slug ) ) {
				$roles[ $slug ] = translate_user_role( $role['name'] );
			}
		}
		return $roles;
	}

	/**
	 * Whether a role grants nothing but reading: every capability it holds is on the
	 * SAFE_CAPS list. Anyone can get a role like that by signing in with Kreosus, so
	 * a role that may edit, publish, delete, upload, manage or read private content
	 * never qualifies, whatever the capability is called.
	 *
	 * @param string $slug The role.
	 * @return bool
	 */
	public static function is_safe_role( $slug ) {
		$role = get_role( (string) $slug );
		if ( null === $role ) {
			return false;
		}
		foreach ( (array) $role->capabilities as $cap => $granted ) {
			if ( $granted && ! in_array( (string) $cap, self::SAFE_CAPS, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Stores the settings.
	 *
	 * @param array $settings The settings.
	 */
	public static function set_settings( array $settings ) {
		update_option(
			self::SETTINGS,
			array(
				'allow_registration' => ! empty( $settings['allow_registration'] ),
				'login_button'       => ! empty( $settings['login_button'] ),
				'new_user_role'      => isset( $settings['new_user_role'] ) && self::is_safe_role( $settings['new_user_role'] ) ? (string) $settings['new_user_role'] : self::DEFAULT_ROLE,
				'sync_enabled'       => ! empty( $settings['sync_enabled'] ),
				'sync_default'       => ! isset( $settings['sync_default'] ) || ! empty( $settings['sync_default'] ),
			)
		);
	}

	/**
	 * A creator panel page on Kreosus, for example developer-apps.
	 *
	 * @param string $page The page.
	 * @return string
	 */
	public static function panel_url( $page ) {
		return self::base_url() . '/creator/' . $page;
	}

	/**
	 * The redirect URI this site registers and signs in with.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return site_url( 'wp-login.php?action=kreosus', 'login' );
	}

	/**
	 * Where Kreosus sends the admin back after the approval page.
	 *
	 * @return string
	 */
	public static function callback_uri() {
		return admin_url( 'options-general.php?page=kreosus&kreosus_connect=1' );
	}

	/**
	 * Adds or updates an option that is never autoloaded.
	 *
	 * @param string $name  The option.
	 * @param mixed  $value The value.
	 */
	public static function put( $name, $value ) {
		if ( false === get_option( $name, false ) ) {
			add_option( $name, $value, '', false );
			return;
		}
		update_option( $name, $value, false );
	}
}

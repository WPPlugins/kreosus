<?php
/**
 * Uninstall: deletes the site client at Kreosus, the pending sync events, then every option, transient,
 * user meta and post meta of the plugin.
 *
 * @package Kreosus
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'KREOSUS_VERSION' ) ) {
	define( 'KREOSUS_VERSION', '0.2.2' );
}
if ( ! defined( 'KREOSUS_FILE' ) ) {
	define( 'KREOSUS_FILE', __DIR__ . '/kreosus.php' );
}
if ( ! defined( 'KREOSUS_DIR' ) ) {
	define( 'KREOSUS_DIR', __DIR__ . '/' );
}
require_once __DIR__ . '/includes/load.php';

// A test run loads this file more than once in one process.
if ( ! function_exists( 'kreosus_uninstall_site' ) ) {
	/**
	 * Removes the plugin's data from the current site.
	 */
	function kreosus_uninstall_site() {
		global $wpdb;
		// Kreosus deletes the client and revokes every grant it gave this site. Shared posts stay on Kreosus.
		Kreosus_Connect::disconnect();
		wp_unschedule_hook( Kreosus_Sync::HOOK );
		wp_unschedule_hook( Kreosus_Sync::RESUME_HOOK );
		foreach ( Kreosus_Options::option_names() as $name ) {
			delete_option( $name );
		}
		foreach ( Kreosus_Options::post_meta_keys() as $key ) {
			delete_post_meta_by_key( $key );
		}
		// This site's reader tokens went with the disconnect; its last known memberships go here.
		foreach ( Kreosus_Options::site_meta_names() as $name ) {
			delete_metadata( 'user', 0, Kreosus_Options::site_meta_key( $name ), '', true );
		}
		// The lost-create records, their flag (autoloaded), notice and locks go through the
		// options API, so a persistent object cache forgets them too.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the rows are named by post id; no options API lists them.
		$lost = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Kreosus_Sync::LOST_OPTION ) . '%' ) );
		foreach ( $lost as $name ) {
			delete_option( $name );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup of the plugin's transients, token refresh locks and lost-create records.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_kreosus_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_kreosus_' ) . '%',
				$wpdb->esc_like( 'kreosus_refresh_lock_' ) . '%',
				$wpdb->esc_like( Kreosus_Sync::LOST_OPTION ) . '%'
			)
		);
		// The raw delete bypassed the options cache.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $kreosus_site_id ) {
		switch_to_blog( $kreosus_site_id );
		kreosus_uninstall_site();
		restore_current_blog();
	}
} else {
	kreosus_uninstall_site();
}

foreach ( Kreosus_Options::user_meta_keys() as $kreosus_meta_key ) {
	delete_metadata( 'user', 0, $kreosus_meta_key, '', true );
}

if ( is_multisite() ) {
	global $wpdb;
	// Per-site values of sites get_sites() no longer lists ({prefix}{site id}_{name}).
	foreach ( Kreosus_Options::site_meta_names() as $kreosus_meta_key ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( '_' . $kreosus_meta_key )
			)
		);
	}
	wp_cache_flush();
}

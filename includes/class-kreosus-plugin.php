<?php
/**
 * Wires the plugin's parts.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Entry point.
 */
final class Kreosus_Plugin {

	/**
	 * Hooks every part once.
	 */
	public static function boot() {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;
		add_action( 'init', array( __CLASS__, 'upgrade' ), 1 );
		Kreosus_Embeds::init();
		Kreosus_Connect::init();
		Kreosus_Settings::init();
		Kreosus_Access::init();
		Kreosus_Auth::init();
		Kreosus_Users::init();
		Kreosus_Gate::init();
		Kreosus_Sync::init();
	}

	/**
	 * Runs the upgrade steps once per site when the stored plugin version is older
	 * than this one. Plugin 0.1 stored no version.
	 */
	public static function upgrade() {
		$stored = (string) get_option( Kreosus_Options::VERSION, '' );
		if ( KREOSUS_VERSION === $stored ) {
			return;
		}
		if ( '' === $stored || version_compare( $stored, '0.2.0', '<' ) ) {
			Kreosus_Membership::adopt_legacy_tokens();
		}
		update_option( Kreosus_Options::VERSION, KREOSUS_VERSION );
	}
}

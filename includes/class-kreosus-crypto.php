<?php
/**
 * Encrypts secrets at rest with a key derived from the WordPress salts.
 *
 * @package Kreosus
 */

defined( 'ABSPATH' ) || exit;

/**
 * Secretbox (XSalsa20-Poly1305) through libsodium. WordPress ships sodium_compat,
 * so the functions exist on every supported PHP. The key comes from wp_salt(): the
 * AUTH and SECURE_AUTH key and salt constants in wp-config.php. Where wp-config.php
 * defines them, a database dump alone does not reveal the client secret, the site
 * token or a refresh token. Where it does not, WordPress generates the salts and
 * keeps them in the options table, so a dump of that table holds the key too.
 * Rotating the salts makes stored values unreadable, and the plugin then asks the
 * admin to connect again and readers to sign in again.
 */
final class Kreosus_Crypto {

	const PREFIX = 'kr1:';

	/**
	 * Encrypts a value.
	 *
	 * @param string $plain The plain text.
	 * @return string The prefixed, base64 cipher text.
	 */
	public static function encrypt( $plain ) {
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypts a value made by encrypt().
	 *
	 * @param mixed $stored The stored value.
	 * @return string|null The plain text, or null when it cannot be read.
	 */
	public static function decrypt( $stored ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		return false === $plain ? null : $plain;
	}

	/**
	 * The 32-byte key, from the auth and secure-auth salts.
	 *
	 * @return string
	 */
	private static function key() {
		return hash_hmac( 'sha256', 'kreosus-secretbox-v1', wp_salt( 'secure_auth' ) . wp_salt( 'auth' ), true );
	}
}

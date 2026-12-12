<?php
/**
 * Encryption for secrets stored in the database (Google client secret, tokens, GitHub token).
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * AES-256-GCM encryption using a key derived from WordPress salts
 * (or the IEB_ENCRYPTION_KEY constant when defined in wp-config.php).
 */
class IEB_Crypto {

	const PREFIX = 'ieb1:';

	/**
	 * Derive the encryption key.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function key() {
		$material = defined( 'IEB_ENCRYPTION_KEY' ) && IEB_ENCRYPTION_KEY ? IEB_ENCRYPTION_KEY : wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return hash( 'sha256', 'ironeye-booking|' . $material, true );
	}

	/**
	 * Encrypt a string.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'b64:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return self::PREFIX . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * Decrypt a string. Returns '' if it cannot be decrypted (e.g. salts changed).
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			return (string) base64_decode( substr( $stored, 4 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Save an encrypted option (never autoloaded).
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value (arrays are JSON encoded).
	 */
	public static function update_option( $name, $value ) {
		if ( null === $value || '' === $value ) {
			delete_option( $name );
			return;
		}
		$plain = is_string( $value ) ? $value : wp_json_encode( $value );
		update_option( $name, self::encrypt( $plain ), false );
	}

	/**
	 * Read an encrypted option.
	 *
	 * @param string $name  Option name.
	 * @param bool   $array Decode JSON as array.
	 * @return mixed
	 */
	public static function get_option( $name, $array = false ) {
		$plain = self::decrypt( get_option( $name, '' ) );
		if ( $array ) {
			$decoded = json_decode( $plain, true );
			return is_array( $decoded ) ? $decoded : array();
		}
		return $plain;
	}
}

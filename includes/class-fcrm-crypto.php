<?php
/**
 * Encryption at rest for enquiry data.
 *
 * Enquiries include children's health details and bank details. They are
 * stored encrypted so a database dump or SQL injection elsewhere on the site
 * does not expose them in plain text.
 *
 * The key comes from FCRM_ENCRYPTION_KEY in wp-config.php when defined,
 * otherwise from WordPress's own salts. If the key changes, existing
 * enquiries can no longer be read, so define FCRM_ENCRYPTION_KEY on any site
 * whose salts might be rotated.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FCRM_Crypto {

	const PREFIX = 'fcrm1:';

	private static function key() {
		$secret = defined( 'FCRM_ENCRYPTION_KEY' ) && FCRM_ENCRYPTION_KEY ? FCRM_ENCRYPTION_KEY : wp_salt( 'secure_auth' );
		return sodium_crypto_generichash( 'famly-crm|' . $secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plaintext ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, self::key() ) );
	}

	/**
	 * @return string|false Plaintext, or false when the value cannot be decrypted.
	 */
	public static function decrypt( $stored ) {
		if ( 0 !== strpos( (string) $stored, self::PREFIX ) ) {
			return false;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
	}
}

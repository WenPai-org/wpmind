<?php
/**
 * Authenticated encryption for Multisite network provider secrets.
 *
 * Ensures API keys stored in wp_sitemeta (wpmind_network_providers) are never
 * persisted in plaintext.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

/**
 * Symmetric authenticated encryption helper for network-level secrets.
 */
final class NetworkCrypto {

	/**
	 * Ciphertext prefix for AES-256-GCM payloads.
	 */
	public const PREFIX_GCM = 'enc:v1:';

	/**
	 * Ciphertext prefix for Sodium secretbox payloads.
	 */
	public const PREFIX_SODIUM = 'enc:na1:';

	/**
	 * Additional authenticated data bound to network key ciphertexts.
	 */
	private const AAD = 'wpmind-network-providers-v1';

	/**
	 * Check whether a string is already an encrypted payload.
	 *
	 * @param string $value Candidate value.
	 * @return bool
	 */
	public static function is_encrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX_GCM ) || str_starts_with( $value, self::PREFIX_SODIUM );
	}

	/**
	 * Encrypt a plaintext secret into an authenticated ciphertext token.
	 *
	 * @param string $plaintext Plaintext API key.
	 * @return string Encrypted token or empty string.
	 */
	public static function encrypt( string $plaintext ): string {
		$plaintext = trim( $plaintext );
		if ( '' === $plaintext ) {
			return '';
		}

		if ( self::is_encrypted( $plaintext ) ) {
			return $plaintext;
		}

		$key = self::derive_key();

		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$cipher = openssl_encrypt(
				$plaintext,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				self::AAD,
				16
			);

			if ( is_string( $cipher ) && 16 === strlen( $tag ) ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Authenticated ciphertext storage.
				return self::PREFIX_GCM . base64_encode( $iv . $tag . $cipher );
			}
		}

		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Authenticated ciphertext storage.
			return self::PREFIX_SODIUM . base64_encode( $nonce . $cipher );
		}

		return '';
	}

	/**
	 * Decrypt an authenticated ciphertext token back to plaintext in memory.
	 *
	 * @param string $ciphertext Stored encrypted token.
	 * @return string Plaintext secret or empty string on failure.
	 */
	public static function decrypt( string $ciphertext ): string {
		$ciphertext = trim( $ciphertext );
		if ( '' === $ciphertext ) {
			return '';
		}

		$key = self::derive_key();

		if ( str_starts_with( $ciphertext, self::PREFIX_GCM ) ) {
			$encoded = substr( $ciphertext, strlen( self::PREFIX_GCM ) );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authenticated ciphertext decoding.
			$raw = base64_decode( $encoded, true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= 28 || ! function_exists( 'openssl_decrypt' ) ) {
				return '';
			}

			$iv      = substr( $raw, 0, 12 );
			$tag     = substr( $raw, 12, 16 );
			$payload = substr( $raw, 28 );
			$plain   = openssl_decrypt(
				$payload,
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				$iv,
				$tag,
				self::AAD
			);

			return is_string( $plain ) ? $plain : '';
		}

		if ( str_starts_with( $ciphertext, self::PREFIX_SODIUM ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$encoded = substr( $ciphertext, strlen( self::PREFIX_SODIUM ) );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Authenticated ciphertext decoding.
			$raw       = base64_decode( $encoded, true );
			$nonce_len = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
			if ( ! is_string( $raw ) || strlen( $raw ) <= $nonce_len ) {
				return '';
			}

			$nonce   = substr( $raw, 0, $nonce_len );
			$payload = substr( $raw, $nonce_len );
			$plain   = sodium_crypto_secretbox_open( $payload, $nonce, $key );

			return is_string( $plain ) ? $plain : '';
		}

		return '';
	}

	/**
	 * Derive a 32-byte encryption key from WordPress auth salts.
	 *
	 * @return string 32-byte binary key.
	 */
	private static function derive_key(): string {
		$auth_salt   = function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'wpmind-default-auth-salt';
		$secure_salt = function_exists( 'wp_salt' ) ? (string) wp_salt( 'secure_auth' ) : 'wpmind-default-secure-salt';

		if ( defined( 'AUTH_KEY' ) && is_string( constant( 'AUTH_KEY' ) ) ) {
			$auth_salt .= '|' . constant( 'AUTH_KEY' );
		}

		return hash( 'sha256', $auth_salt . '|wpmind-network-pool|' . $secure_salt, true );
	}
}

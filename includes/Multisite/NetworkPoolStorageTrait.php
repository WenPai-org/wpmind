<?php
/**
 * Storage and option persistence helpers for NetworkPool.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\Secrets;
use WPMind\Provider\WenpaiCloud;

/**
 * Encrypted site_option read/write helpers for NetworkPool.
 */
trait NetworkPoolStorageTrait {

	/**
	 * Save network providers into site_option with authenticated key encryption.
	 *
	 * Plaintext API keys are never persisted in site_option.
	 *
	 * @param array<string, mixed> $input Provider map from Network Admin.
	 * @return bool
	 */
	public static function save_providers( array $input ): bool {
		$existing  = self::raw_providers();
		$sanitized = [];
		$known_ids = array_merge( [ WenpaiCloud::PROVIDER_ID ], ProviderDefinitions::ids() );

		foreach ( $known_ids as $id ) {
			$prev = is_array( $existing[ $id ] ?? null ) ? $existing[ $id ] : [];
			if ( ! isset( $input[ $id ] ) || ! is_array( $input[ $id ] ) ) {
				if ( [] !== $prev ) {
					unset( $prev['api_key'] );
					$sanitized[ $id ] = $prev;
				}
				continue;
			}

			$row     = $input[ $id ];
			$enc_key = is_string( $prev['api_key_enc'] ?? null ) ? (string) $prev['api_key_enc'] : '';
			$fp      = is_string( $prev['key_fingerprint'] ?? null ) ? (string) $prev['key_fingerprint'] : '';

			if ( ! empty( $row['clear_api_key'] ) ) {
				$enc_key = '';
				$fp      = '';
			} else {
				$plain = is_scalar( $row['api_key'] ?? null ) ? trim( sanitize_text_field( (string) $row['api_key'] ) ) : '';
				if ( '' !== $plain ) {
					$enc_key = NetworkCrypto::encrypt( $plain );
					$fp      = Secrets::fingerprint( $plain );
				}
			}

			$raw_url   = is_string( $row['custom_base_url'] ?? null ) ? trim( (string) $row['custom_base_url'] ) : (string) ( $prev['custom_base_url'] ?? '' );
			$valid_url = '' !== $raw_url ? EndpointRepository::validate_base_url( $raw_url, $id, true ) : '';
			if ( '' !== $raw_url && '' === $valid_url ) {
				$valid_url = is_string( $prev['custom_base_url'] ?? null ) ? (string) $prev['custom_base_url'] : '';
			}

			$sanitized[ $id ] = [
				'enabled'         => ! empty( $row['enabled'] ),
				'locked'          => ! empty( $row['locked'] ),
				'api_key_enc'     => $enc_key,
				'key_fingerprint' => $fp,
				'custom_base_url' => $valid_url,
				'models'          => array_key_exists( 'models', $row ) ? EndpointRepository::normalize_models( $row['models'] ) : EndpointRepository::normalize_models( $prev['models'] ?? [] ),
				'default_model'   => array_key_exists( 'default_model', $row ) ? trim( sanitize_text_field( (string) $row['default_model'] ) ) : (string) ( $prev['default_model'] ?? '' ),
			];
		}

		return self::write_site_option( self::PROVIDERS_OPTION, $sanitized );
	}

	/**
	 * Return redacted metadata for all network providers (zero plaintext or ciphertext keys).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_providers_metadata(): array {
		$raw       = self::raw_providers();
		$out       = [];
		$known_ids = array_merge( [ WenpaiCloud::PROVIDER_ID ], ProviderDefinitions::ids() );

		foreach ( $known_ids as $id ) {
			$entry      = is_array( $raw[ $id ] ?? null ) ? $raw[ $id ] : [];
			$has_key    = is_string( $entry['api_key_enc'] ?? null ) && '' !== trim( $entry['api_key_enc'] );
			$out[ $id ] = [
				'enabled'         => ! empty( $entry['enabled'] ),
				'locked'          => ! empty( $entry['locked'] ),
				'has_key'         => $has_key,
				'key_fingerprint' => $has_key ? (string) ( $entry['key_fingerprint'] ?? '' ) : '',
				'custom_base_url' => is_string( $entry['custom_base_url'] ?? null ) ? (string) $entry['custom_base_url'] : '',
				'models'          => EndpointRepository::normalize_models( $entry['models'] ?? [] ),
				'default_model'   => is_string( $entry['default_model'] ?? null ) ? (string) $entry['default_model'] : '',
			];
		}

		return $out;
	}

	/**
	 * Build an endpoint entry backed by the Multisite network pool.
	 *
	 * @param array<string, mixed> $net_entry   Raw network entry.
	 * @param array<string, mixed> $local_entry Local subsite entry.
	 * @param string               $api_key     Decrypted network API key.
	 * @param bool                 $enabled     Effective enabled state.
	 * @param string               $source      Key source label.
	 * @return array<string, mixed>
	 */
	private static function build_network_entry( array $net_entry, array $local_entry, string $api_key, bool $enabled, string $source ): array {
		$net_models  = EndpointRepository::normalize_models( $net_entry['models'] ?? [] );
		$net_default = is_string( $net_entry['default_model'] ?? null ) ? trim( $net_entry['default_model'] ) : '';

		return [
			'enabled'         => $enabled,
			'api_key'         => $api_key,
			'custom_base_url' => is_string( $net_entry['custom_base_url'] ?? null ) ? trim( $net_entry['custom_base_url'] ) : '',
			'models'          => [] !== $net_models ? $net_models : ( $local_entry['models'] ?? [] ),
			'default_model'   => '' !== $net_default ? $net_default : (string) ( $local_entry['default_model'] ?? '' ),
			'key_meta'        => '' !== (string) ( $net_entry['key_fingerprint'] ?? '' ) ? [ 'fingerprint' => (string) $net_entry['key_fingerprint'] ] : [],
			'key_source'      => $source,
		];
	}

	/**
	 * Read raw network provider records.
	 *
	 * @return array<string, mixed>
	 */
	private static function raw_providers(): array {
		$stored = self::read_site_option( self::PROVIDERS_OPTION, [] );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * Decrypt API key from a stored network provider record.
	 *
	 * @param array<string, mixed> $entry Network provider record.
	 * @return string
	 */
	private static function decrypt_entry_key( array $entry ): string {
		$enc = is_string( $entry['api_key_enc'] ?? null ) ? trim( $entry['api_key_enc'] ) : '';
		return '' !== $enc ? NetworkCrypto::decrypt( $enc ) : '';
	}

	/**
	 * Read a network site_option safely.
	 *
	 * @param string $key      Site option key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	private static function read_site_option( string $key, $fallback = false ) {
		if ( function_exists( 'get_site_option' ) ) {
			return get_site_option( $key, $fallback );
		}

		$store = $GLOBALS['wpmind_test_site_options'] ?? [];
		return is_array( $store ) && array_key_exists( $key, $store ) ? $store[ $key ] : $fallback;
	}

	/**
	 * Write a network site_option safely.
	 *
	 * @param string $key   Site option key.
	 * @param mixed  $value Value to persist.
	 * @return bool
	 */
	private static function write_site_option( string $key, $value ): bool {
		if ( function_exists( 'update_site_option' ) ) {
			return (bool) update_site_option( $key, $value );
		}

		$GLOBALS['wpmind_test_site_options'][ $key ] = $value;
		return true;
	}

	/**
	 * Sanitize non-negative monetary amount.
	 *
	 * @param mixed $value Raw input value.
	 * @return float
	 */
	private static function sanitize_money( $value ): float {
		return max( 0.0, round( (float) $value, 4 ) );
	}
}

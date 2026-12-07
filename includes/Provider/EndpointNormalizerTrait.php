<?php
/**
 * Schema normalization, rollback mirror formatting, and Base URL validation for EndpointRepository.
 *
 * @package WPMind\Provider
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Provider;

/**
 * Pure static schema and URL helpers extracted from EndpointRepository.
 */
trait EndpointNormalizerTrait {

	/**
	 * Convert a normalized entry into its v2 storage shape (api_key stripped).
	 *
	 * @param array<string, mixed> $normalized Result of normalize_entry().
	 * @return array<string, mixed>
	 */
	public static function v2_entry( array $normalized ): array {
		$out = [
			'enabled'         => ! empty( $normalized['enabled'] ),
			'custom_base_url' => (string) ( $normalized['custom_base_url'] ?? '' ),
			'models'          => self::normalize_models( $normalized['models'] ?? [] ),
			'default_model'   => (string) ( $normalized['default_model'] ?? '' ),
		];
		if ( is_array( $normalized['key_meta'] ?? null ) && [] !== $normalized['key_meta'] ) {
			$out['key_meta'] = $normalized['key_meta'];
		}
		if ( ! empty( $normalized['needs_reconfigure'] ) ) {
			$out['needs_reconfigure'] = true;
		}
		return $out;
	}

	/**
	 * Build v1-compatible rollback mirror entry (holds plaintext api_key for local option).
	 *
	 * @param string               $id       Provider ID.
	 * @param array<string, mixed> $v2_entry v2 entry.
	 * @param string               $api_key  API key stored only in legacy option.
	 * @return array<string, mixed>
	 */
	public static function mirror_entry( string $id, array $v2_entry, string $api_key ): array {
		$definition = ProviderDefinitions::get( $id ) ?? [];
		$models     = self::normalize_models( $v2_entry['models'] ?? [] );
		if ( [] === $models ) {
			$models = ProviderDefinitions::HISTORICAL_DEFAULT_MODELS[ self::MIRROR_DEFAULT_MODELS_FROM ][ $id ] ?? [];
		}
		$legacy   = ProviderDefinitions::legacy_base_urls( $id );
		$base_url = ( ! empty( $v2_entry['needs_reconfigure'] ) && [] !== $legacy )
			? $legacy[0]
			: ProviderDefinitions::default_base_url( $id );

		$mirror = [
			'name'     => (string) ( $definition['name'] ?? $id ),
			'base_url' => $base_url,
			'models'   => $models,
			'enabled'  => ! empty( $v2_entry['enabled'] ),
			'api_key'  => $api_key,
		];

		$custom = trim( (string) ( $v2_entry['custom_base_url'] ?? '' ) );
		if ( '' !== $custom ) {
			$mirror['custom_base_url'] = $custom;
		}

		return $mirror;
	}

	/**
	 * Compute deterministic SHA-256 hash of legacy option (api_key enters by fingerprint only).
	 *
	 * @param array<string, mixed> $legacy Legacy option array.
	 * @return string
	 */
	public static function legacy_hash( array $legacy ): string {
		$normalized = [];
		foreach ( $legacy as $id => $entry ) {
			if ( is_array( $entry ) ) {
				if ( array_key_exists( 'api_key', $entry ) ) {
					$key              = $entry['api_key'];
					$entry['api_key'] = Secrets::fingerprint( is_scalar( $key ) ? (string) $key : '' );
				}
				ksort( $entry );
			}
			$normalized[ (string) $id ] = $entry;
		}
		ksort( $normalized );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Deterministic internal hash input.
		return hash( 'sha256', (string) serialize( $normalized ) );
	}

	/**
	 * Normalize a raw v1 or v2 provider entry into v2 shape.
	 *
	 * @param string $id    Provider ID.
	 * @param mixed  $entry Raw entry.
	 * @return array{enabled:bool, api_key:string, custom_base_url:string, models:list<string>, default_model:string, key_meta:array<string,mixed>, needs_reconfigure:bool}
	 */
	public static function normalize_entry( string $id, $entry ): array {
		$entry  = is_array( $entry ) ? $entry : [];
		$models = self::normalize_models( $entry['models'] ?? [] );

		if ( ProviderDefinitions::is_historical_default_models( $id, $models ) ) {
			$models = [];
		}

		$api_key = $entry['api_key'] ?? '';

		return [
			'enabled'           => ! empty( $entry['enabled'] ),
			'api_key'           => is_scalar( $api_key ) ? (string) $api_key : '',
			'custom_base_url'   => is_string( $entry['custom_base_url'] ?? null ) ? trim( $entry['custom_base_url'] ) : '',
			'models'            => $models,
			'default_model'     => is_string( $entry['default_model'] ?? null ) ? trim( $entry['default_model'] ) : '',
			'key_meta'          => is_array( $entry['key_meta'] ?? null ) ? $entry['key_meta'] : [],
			'needs_reconfigure' => ! empty( $entry['needs_reconfigure'] ),
		];
	}

	/**
	 * Check whether an entry still has v1 legacy metadata shape.
	 *
	 * @param string $id    Provider ID.
	 * @param mixed  $entry Stored entry.
	 * @return bool
	 */
	public static function is_v1_entry( string $id, $entry ): bool {
		if ( ! is_array( $entry ) ) {
			return false;
		}
		foreach ( self::LEGACY_FIELDS as $field ) {
			if ( array_key_exists( $field, $entry ) ) {
				return true;
			}
		}
		if ( array_key_exists( 'models', $entry ) && ! is_array( $entry['models'] ) ) {
			return true;
		}
		return ProviderDefinitions::is_historical_default_models( $id, self::normalize_models( $entry['models'] ?? [] ) );
	}

	/**
	 * Normalize model list from array or comma-separated string.
	 *
	 * @param mixed $models Raw models list.
	 * @return list<string>
	 */
	public static function normalize_models( $models ): array {
		if ( is_string( $models ) ) {
			$models = explode( ',', $models );
		}
		if ( ! is_array( $models ) ) {
			return [];
		}
		$out = [];
		foreach ( $models as $model ) {
			if ( ! is_string( $model ) ) {
				continue;
			}
			$model = trim( $model );
			if ( '' !== $model && ! in_array( $model, $out, true ) ) {
				$out[] = $model;
			}
		}
		return $out;
	}

	/**
	 * Validate a custom Base URL (https required unless wpmind_allow_http_base_url allows http; no credentials/query/fragment).
	 *
	 * @param string $url    Candidate URL.
	 * @param string $id     Provider ID.
	 * @param bool   $strict Whether to run save-time esc_url_raw + wp_http_validate_url checks.
	 * @return string Validated URL without trailing slash, or empty string.
	 */
	public static function validate_base_url( string $url, string $id = '', bool $strict = true ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		if ( $strict ) {
			$url = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, [ 'https', 'http' ] ) : $url;
			if ( '' === $url ) {
				return '';
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback when wp_parse_url stub absent.
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' !== $scheme ) {
			$allow_http = (bool) apply_filters( 'wpmind_allow_http_base_url', false, $url, $id );
			if ( 'http' !== $scheme || ! $allow_http ) {
				return '';
			}
		}

		if ( $strict && function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return '';
		}

		return self::untrailing( $url );
	}

	/**
	 * Strip trailing slashes.
	 *
	 * @param string $url URL string.
	 * @return string
	 */
	private static function untrailing( string $url ): string {
		return rtrim( $url, '/\\' );
	}
}

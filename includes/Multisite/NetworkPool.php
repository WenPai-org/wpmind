<?php
/**
 * Multisite shared provider key pool, 4-tier credential resolution, and subsite isolation.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

use WPMind\Provider\ConnectorCredentials;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\WenpaiCloud;

/**
 * Manages encrypted network provider credentials, network policy, and subsite isolation.
 */
final class NetworkPool {

	use NetworkPoolStorageTrait;

	/**
	 * Encrypted network providers site_option key.
	 */
	public const PROVIDERS_OPTION = 'wpmind_network_providers';

	/**
	 * Network governance policy site_option key.
	 */
	public const POLICY_OPTION = 'wpmind_network_policy';

	/**
	 * Outbound header carrying subsite blog_id to Wenpai Cloud gateway.
	 */
	public const SUBSITE_HEADER = 'X-Mind-Subsite-ID';

	/**
	 * Check whether WordPress Multisite is active.
	 *
	 * @return bool
	 */
	public static function is_multisite_enabled(): bool {
		return function_exists( 'is_multisite' ) && (bool) is_multisite();
	}

	/**
	 * Get the active blog ID (1 in single-site).
	 *
	 * @return int
	 */
	public static function current_blog_id(): int {
		return function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;
	}

	/**
	 * Default network policy values.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_policy_defaults(): array {
		return [
			'enabled'                           => false,
			'allow_subsite_keys'                => true,
			'send_subsite_header'               => true,
			'network_monthly_limit_usd'         => 0.0,
			'network_monthly_limit_cny'         => 0.0,
			'default_subsite_monthly_limit_usd' => 0.0,
			'default_subsite_monthly_limit_cny' => 0.0,
			'enforcement_mode'                  => 'disable',
			'prevent_core_prompt_on_exceeded'   => true,
		];
	}

	/**
	 * Retrieve normalized network governance policy.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_policy(): array {
		$stored = self::read_site_option( self::POLICY_OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		return array_merge( self::get_policy_defaults(), $stored );
	}

	/**
	 * Sanitize and persist network governance policy.
	 *
	 * @param array<string, mixed> $input Raw policy fields.
	 * @return bool
	 */
	public static function save_policy( array $input ): bool {
		$existing = self::get_policy();
		$modes    = [ 'disable', 'downgrade', 'alert' ];
		$mode_in  = isset( $input['enforcement_mode'] ) ? sanitize_key( (string) $input['enforcement_mode'] ) : (string) $existing['enforcement_mode'];

		$policy = [
			'enabled'                           => array_key_exists( 'enabled', $input ) ? ! empty( $input['enabled'] ) : (bool) $existing['enabled'],
			'allow_subsite_keys'                => array_key_exists( 'allow_subsite_keys', $input ) ? ! empty( $input['allow_subsite_keys'] ) : (bool) $existing['allow_subsite_keys'],
			'send_subsite_header'               => array_key_exists( 'send_subsite_header', $input ) ? ! empty( $input['send_subsite_header'] ) : (bool) $existing['send_subsite_header'],
			'network_monthly_limit_usd'         => self::sanitize_money( $input['network_monthly_limit_usd'] ?? $existing['network_monthly_limit_usd'] ),
			'network_monthly_limit_cny'         => self::sanitize_money( $input['network_monthly_limit_cny'] ?? $existing['network_monthly_limit_cny'] ),
			'default_subsite_monthly_limit_usd' => self::sanitize_money( $input['default_subsite_monthly_limit_usd'] ?? $existing['default_subsite_monthly_limit_usd'] ),
			'default_subsite_monthly_limit_cny' => self::sanitize_money( $input['default_subsite_monthly_limit_cny'] ?? $existing['default_subsite_monthly_limit_cny'] ),
			'enforcement_mode'                  => in_array( $mode_in, $modes, true ) ? $mode_in : 'disable',
			'prevent_core_prompt_on_exceeded'   => array_key_exists( 'prevent_core_prompt_on_exceeded', $input ) ? ! empty( $input['prevent_core_prompt_on_exceeded'] ) : (bool) $existing['prevent_core_prompt_on_exceeded'],
		];

		return self::write_site_option( self::POLICY_OPTION, $policy );
	}

	/**
	 * Whether subsites are allowed to configure and use their own API keys.
	 *
	 * @return bool
	 */
	public static function allows_subsite_keys(): bool {
		if ( ! self::is_multisite_enabled() ) {
			return true;
		}

		$policy = self::get_policy();
		return ! empty( $policy['allow_subsite_keys'] );
	}

	/**
	 * Check whether a provider is explicitly locked at the Multisite network level.
	 *
	 * @param string $provider_id Provider ID.
	 * @return bool
	 */
	public static function is_network_locked( string $provider_id ): bool {
		if ( ! self::is_multisite_enabled() ) {
			return false;
		}

		$raw   = self::raw_providers();
		$entry = is_array( $raw[ $provider_id ] ?? null ) ? $raw[ $provider_id ] : [];

		return ! empty( $entry['locked'] );
	}

	/**
	 * Check whether subsite administrators are forbidden from rebinding/overriding a provider.
	 *
	 * @param string $provider_id Provider ID.
	 * @return bool
	 */
	public static function is_subsite_rebind_blocked( string $provider_id ): bool {
		if ( WenpaiCloud::is_provider_locked( $provider_id ) ) {
			return true;
		}

		if ( ! self::is_multisite_enabled() ) {
			return false;
		}

		return self::is_network_locked( $provider_id ) || ! self::allows_subsite_keys();
	}

	/**
	 * List provider IDs locked by Multisite network policy (IDs only, never secret keys).
	 *
	 * @return list<string>
	 */
	public static function locked_provider_ids(): array {
		if ( ! self::is_multisite_enabled() ) {
			return [];
		}

		$known_ids = array_merge( [ WenpaiCloud::PROVIDER_ID ], ProviderDefinitions::ids() );
		if ( ! self::allows_subsite_keys() ) {
			return $known_ids;
		}

		$locked = [];
		$raw    = self::raw_providers();
		foreach ( $known_ids as $id ) {
			if ( ! empty( $raw[ $id ]['locked'] ) ) {
				$locked[] = $id;
			}
		}

		return $locked;
	}

	/**
	 * Resolve effective endpoint entry following strict 4-tier credential precedence:
	 * 1. wp-config constants (WPMIND_LOCKED_PROVIDERS / WPMIND_API_KEYS / WPMIND_CLOUD_TOKEN)
	 * 2. Multisite network locked key (subsite cannot view plaintext or override)
	 * 3. Subsite saved key (when network policy allows) + unlocked network shared pool
	 * 4. WP 7.x Connectors (connectors_ai_*_api_key)
	 *
	 * @param string               $id          Provider ID.
	 * @param array<string, mixed> $local_entry Local site/subsite option entry.
	 * @return array<string, mixed>
	 */
	public static function resolve_provider_entry( string $id, array $local_entry ): array {
		$is_cloud     = WenpaiCloud::PROVIDER_ID === $id;
		$is_multisite = self::is_multisite_enabled();

		$const_key = WenpaiCloud::locked_api_key( $id );
		if ( $is_cloud && '' === $const_key && defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$raw_const = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $raw_const ) && '' !== trim( $raw_const ) ) {
				$const_key = trim( $raw_const );
			}
		}

		if ( '' !== $const_key ) {
			$cloud_on = ! defined( 'WPMIND_CLOUD_ENABLED' ) || (bool) constant( 'WPMIND_CLOUD_ENABLED' );
			$entry    = $is_cloud ? [] : $local_entry;
			if ( $is_multisite ) {
				$entry['custom_base_url'] = '';
			}
			$entry['api_key']    = $const_key;
			$entry['enabled']    = $is_cloud ? $cloud_on : true;
			$entry['key_source'] = 'wp_config';
			return $entry;
		}

		$net_entry = $is_multisite ? ( self::raw_providers()[ $id ] ?? [] ) : [];
		$net_entry = is_array( $net_entry ) ? $net_entry : [];
		$net_key   = $is_multisite ? self::decrypt_entry_key( $net_entry ) : '';

		if ( $is_multisite && ! empty( $net_entry['locked'] ) ) {
			$net_enabled = ! empty( $net_entry['enabled'] ) && '' !== $net_key;
			return self::build_network_entry( $net_entry, $local_entry, $net_enabled ? $net_key : '', $net_enabled, 'network_locked' );
		}

		$local_key = $is_cloud
			? WenpaiCloud::derive_request_token()
			: ( is_scalar( $local_entry['api_key'] ?? null ) ? trim( (string) $local_entry['api_key'] ) : '' );

		if ( ! $is_multisite ) {
			if ( $is_cloud && '' !== $local_key ) {
				return [
					'enabled'    => WenpaiCloud::is_enabled(),
					'api_key'    => $local_key,
					'key_source' => 'site_saved',
				];
			}
			if ( ! $is_cloud && '' !== $local_key ) {
				$local_entry['api_key']    = $local_key;
				$local_entry['key_source'] = 'site_saved';
				return $local_entry;
			}
		} else {
			$allow_subsite = self::allows_subsite_keys();
			if ( $allow_subsite && '' !== $local_key ) {
				if ( $is_cloud && WenpaiCloud::is_enabled() ) {
					return [
						'enabled'    => true,
						'api_key'    => $local_key,
						'key_source' => 'subsite_saved',
					];
				}
				if ( ! $is_cloud ) {
					$local_entry['api_key']    = $local_key;
					$local_entry['key_source'] = 'subsite_saved';
					return $local_entry;
				}
			}

			if ( ! $allow_subsite ) {
				$local_entry['api_key']         = '';
				$local_entry['custom_base_url'] = '';
			}

			if ( ! empty( $net_entry['enabled'] ) && '' !== $net_key ) {
				return self::build_network_entry( $net_entry, $local_entry, $net_key, true, 'network_pool' );
			}
		}

		$connector_key = ConnectorCredentials::key_for( $id );
		if ( '' !== $connector_key ) {
			if ( $is_cloud ) {
				$cloud_allowed = ! defined( 'WPMIND_CLOUD_ENABLED' ) || (bool) constant( 'WPMIND_CLOUD_ENABLED' );
				return [
					'enabled'    => $cloud_allowed,
					'api_key'    => $connector_key,
					'key_source' => 'wp_connectors',
				];
			}
			$local_entry['api_key']    = $connector_key;
			$local_entry['enabled']    = true;
			$local_entry['key_source'] = 'wp_connectors';
			return $local_entry;
		}

		if ( $is_cloud ) {
			return [
				'enabled'    => ( ! $is_multisite || self::allows_subsite_keys() ) && WenpaiCloud::is_enabled(),
				'api_key'    => '',
				'key_source' => 'none',
			];
		}

		$local_entry['api_key']    = '';
		$local_entry['key_source'] = 'none';
		return $local_entry;
	}

	/**
	 * Determine whether X-Mind-Subsite-ID should be attached to an outbound request.
	 *
	 * @param string $provider Provider ID.
	 * @param string $url      Target request URL.
	 * @return bool
	 */
	public static function should_send_subsite_header( string $provider = '', string $url = '' ): bool {
		if ( ! self::is_multisite_enabled() ) {
			return false;
		}

		$policy  = self::get_policy();
		$enabled = ! empty( $policy['send_subsite_header'] );
		$enabled = (bool) apply_filters( 'wpmind_send_subsite_id_header', $enabled, $provider, $url );
		if ( ! $enabled ) {
			return false;
		}

		if ( '' !== $url ) {
			$host       = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			$cloud_host = strtolower( (string) wp_parse_url( WenpaiCloud::base_url(), PHP_URL_HOST ) );
			return '' !== $host && ( 'mind-api.wenpai.net' === $host || $cloud_host === $host );
		}

		return WenpaiCloud::PROVIDER_ID === $provider;
	}

	/**
	 * Attach X-Mind-Subsite-ID header when targeting mind-api.wenpai.net in Multisite.
	 *
	 * @param string               $provider Provider ID.
	 * @param string               $url      Target URL.
	 * @param array<string, mixed> $headers  Existing HTTP headers.
	 * @return array<string, mixed>
	 */
	public static function maybe_inject_subsite_header( string $provider, string $url, array $headers ): array {
		if ( ! self::should_send_subsite_header( $provider, $url ) ) {
			return $headers;
		}

		foreach ( array_keys( $headers ) as $existing_key ) {
			if ( 0 === strcasecmp( (string) $existing_key, self::SUBSITE_HEADER ) ) {
				return $headers;
			}
		}

		$headers[ self::SUBSITE_HEADER ] = (string) self::current_blog_id();
		return $headers;
	}
}

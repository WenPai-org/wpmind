<?php
/**
 * WordPress 7.0+ Connectors registration bridge (graceful no-op on WP < 7.0).
 *
 * Registers WPMind's managed Wenpai Cloud endpoint (mind-api.wenpai.net) and
 * core domestic AI providers into Settings > Connectors via wp_connectors_init
 * without writing or deleting connectors_ai_* options.
 *
 * @package WPMind\Provider\Compat
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Provider\Compat;

use WPMind\Provider\ConnectorCredentials;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\WenpaiCloud;
use WPMind\Providers\ProviderRegistrar;

/**
 * Bridges WPMind endpoints to the WordPress 7.0+ native Connectors registry.
 */
final class ConnectorsBridge {

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Check whether the running WordPress environment exposes WP 7.0+ Connectors API.
	 *
	 * @return bool
	 */
	public static function is_supported(): bool {
		return class_exists( 'WP_Connector_Registry' ) || function_exists( 'wp_register_connector' );
	}

	/**
	 * Register the wp_connectors_init listener safely across WP 6.4+.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		add_action( 'wp_connectors_init', [ self::class, 'on_connectors_init' ], 20 );
		self::$registered = true;
	}

	/**
	 * Reset hook guard (for unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$registered = false;
	}

	/**
	 * Build connector definitions for Wenpai Cloud and core domestic AI providers.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_connector_definitions(): array {
		$plugin_dir = defined( 'WPMIND_PLUGIN_DIR' ) ? (string) constant( 'WPMIND_PLUGIN_DIR' ) : '';
		$plugin_url = defined( 'WPMIND_PLUGIN_URL' ) ? (string) constant( 'WPMIND_PLUGIN_URL' ) : '';

		$cloud_svg  = $plugin_dir . 'assets/images/providers/wenpai_cloud.svg';
		$cloud_logo = ( '' !== $plugin_dir && file_exists( $cloud_svg ) )
			? $plugin_url . 'assets/images/providers/wenpai_cloud.svg'
			: ( '' !== $plugin_url ? $plugin_url . 'assets/images/wpmind-logo.webp' : null );

		$definitions = [
			WenpaiCloud::PROVIDER_ID => [
				'name'           => __( '文派心思 (Wenpai Cloud)', 'wpmind' ),
				'description'    => __( 'WPMind 托管算力网关（mind-api.wenpai.net），免维护多家第三方密钥。', 'wpmind' ),
				'type'           => 'ai_provider',
				'base_url'       => WenpaiCloud::base_url(),
				'logo_url'       => $cloud_logo,
				'authentication' => [
					'method'          => 'api_key',
					'credentials_url' => WenpaiCloud::CONNECT_URL,
					'setting_name'    => ConnectorCredentials::option_name( WenpaiCloud::PROVIDER_ID ),
				],
			],
		];

		foreach ( ProviderRegistrar::getConnectorMeta() as $provider_id => $meta ) {
			$logo_file = $plugin_dir . 'assets/images/providers/' . $provider_id . '.svg';
			$logo_url  = ( '' !== $plugin_dir && file_exists( $logo_file ) )
				? $plugin_url . 'assets/images/providers/' . $provider_id . '.svg'
				: null;

			$definitions[ $provider_id ] = [
				'name'           => $meta['name'],
				'description'    => $meta['description'],
				'type'           => 'ai_provider',
				'base_url'       => ProviderDefinitions::default_base_url( (string) $provider_id ),
				'logo_url'       => $logo_url,
				'authentication' => [
					'method'          => 'api_key',
					'credentials_url' => $meta['credentials_url'],
					'setting_name'    => ConnectorCredentials::option_name( (string) $provider_id ),
				],
			];
		}

		/**
		 * Filter WPMind connector definitions registered on wp_connectors_init.
		 *
		 * @since 0.15.0
		 * @param array<string, array<string, mixed>> $definitions Connector definitions keyed by provider ID.
		 */
		return apply_filters( 'wpmind_connectors_bridge_definitions', $definitions );
	}

	/**
	 * Handle wp_connectors_init action when WP 7.0+ Connectors API is available.
	 *
	 * @param mixed $registry Optional WP_Connector_Registry instance passed by core.
	 * @return void
	 */
	public static function on_connectors_init( $registry = null ): void {
		self::sync_connectors( $registry );
	}

	/**
	 * Register missing WPMind connectors and return newly registered IDs.
	 *
	 * Never writes or deletes connectors_ai_* options (single source of truth preserved).
	 *
	 * @param mixed $registry Optional WP_Connector_Registry instance passed by core.
	 * @return list<string> Provider IDs newly registered during this call.
	 */
	public static function sync_connectors( $registry = null ): array {
		if ( ! is_object( $registry ) && ! self::is_supported() ) {
			return [];
		}

		if ( ! is_object( $registry ) && class_exists( 'WP_Connector_Registry' ) ) {
			$registry = \WP_Connector_Registry::get_instance();
		}

		$registered_now = [];
		foreach ( self::get_connector_definitions() as $provider_id => $definition ) {
			if ( self::is_already_registered( $provider_id, $registry ) ) {
				continue;
			}

			if ( self::register_single_connector( $provider_id, $definition, $registry ) ) {
				$registered_now[] = $provider_id;
			}
		}

		return $registered_now;
	}

	/**
	 * Check whether a connector ID is already registered in core.
	 *
	 * @param string $provider_id Connector ID.
	 * @param mixed  $registry    Registry instance if available.
	 * @return bool
	 */
	private static function is_already_registered( string $provider_id, $registry ): bool {
		if ( is_object( $registry ) && method_exists( $registry, 'is_registered' ) ) {
			return (bool) $registry->is_registered( $provider_id );
		}

		if ( function_exists( 'wp_has_connector' ) ) {
			return (bool) wp_has_connector( $provider_id );
		}

		return false;
	}

	/**
	 * Register a single connector definition via registry object or core helper function.
	 *
	 * @param string               $provider_id Connector ID.
	 * @param array<string, mixed> $definition  Connector metadata array.
	 * @param mixed                $registry    Registry instance if available.
	 * @return bool
	 */
	private static function register_single_connector( string $provider_id, array $definition, $registry ): bool {
		if ( is_object( $registry ) && method_exists( $registry, 'register' ) ) {
			$result = $registry->register( $provider_id, $definition );
			return false !== $result && ! is_wp_error( $result );
		}

		if ( function_exists( 'wp_register_connector' ) ) {
			$result = wp_register_connector( $provider_id, $definition );
			return false !== $result && ! is_wp_error( $result );
		}

		return false;
	}
}

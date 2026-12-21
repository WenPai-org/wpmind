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
		return class_exists( 'WP_Connector_Registry' );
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
		$plugin_dir      = defined( 'WPMIND_PLUGIN_DIR' ) ? (string) constant( 'WPMIND_PLUGIN_DIR' ) : '';
		$plugin_url      = defined( 'WPMIND_PLUGIN_URL' ) ? (string) constant( 'WPMIND_PLUGIN_URL' ) : '';
		$plugin_basename = defined( 'WPMIND_PLUGIN_BASENAME' ) ? (string) constant( 'WPMIND_PLUGIN_BASENAME' ) : 'wpmind/wpmind.php';

		$plugin_meta = [
			'file'      => $plugin_basename,
			'is_active' => '__return_true',
		];

		$definitions = [];
		foreach ( ProviderRegistrar::getConnectorMeta() as $provider_id => $meta ) {
			$provider_id = (string) $provider_id;
			$logo_url    = self::resolve_logo_url( $provider_id, $plugin_dir, $plugin_url );
			$const_key   = strtoupper( str_replace( '-', '_', sanitize_key( $provider_id ) ) ) . '_API_KEY';

			$definition = [
				'name'           => $meta['name'],
				'description'    => $meta['description'],
				'type'           => 'ai_provider',
				'plugin'         => $plugin_meta,
				'authentication' => [
					'method'          => 'api_key',
					'credentials_url' => $meta['credentials_url'],
					'setting_name'    => ConnectorCredentials::option_name( $provider_id ),
					'constant_name'   => $const_key,
					'env_var_name'    => $const_key,
				],
			];

			if ( null !== $logo_url && '' !== $logo_url ) {
				$definition['logo_url'] = $logo_url;
			}

			$definitions[ $provider_id ] = $definition;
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
	 * Resolve optional connector logo URL for a provider ID.
	 *
	 * @param string $provider_id Provider ID.
	 * @param string $plugin_dir  Plugin directory path.
	 * @param string $plugin_url  Plugin base URL.
	 * @return string|null
	 */
	private static function resolve_logo_url( string $provider_id, string $plugin_dir, string $plugin_url ): ?string {
		if ( '' === $plugin_dir || '' === $plugin_url ) {
			return null;
		}

		$logo_file = $plugin_dir . 'assets/images/providers/' . $provider_id . '.svg';
		if ( file_exists( $logo_file ) ) {
			return $plugin_url . 'assets/images/providers/' . $provider_id . '.svg';
		}

		if ( WenpaiCloud::PROVIDER_ID === $provider_id && file_exists( $plugin_dir . 'assets/images/wpmind-logo.webp' ) ) {
			return $plugin_url . 'assets/images/wpmind-logo.webp';
		}

		return null;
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
	 * Register or refresh WPMind connectors and return registered IDs.
	 *
	 * When WordPress core auto-discovers WPMind providers at init:15, this method
	 * cleanly unregisters and re-registers them with localized labels/descriptions
	 * and plugin metadata without triggering _doing_it_wrong().
	 *
	 * Never writes or deletes connectors_ai_* options (single source of truth preserved).
	 *
	 * @param mixed $registry Optional WP_Connector_Registry instance passed by core.
	 * @return list<string> Provider IDs registered or refreshed during this call.
	 */
	public static function sync_connectors( $registry = null ): array {
		if ( ! is_object( $registry ) && ! self::is_supported() ) {
			return [];
		}

		if ( ! is_object( $registry ) && class_exists( 'WP_Connector_Registry' ) ) {
			$registry = \WP_Connector_Registry::get_instance();
		}

		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return [];
		}

		$registered_now = [];
		foreach ( self::get_connector_definitions() as $provider_id => $definition ) {
			$is_registered = method_exists( $registry, 'is_registered' ) && (bool) $registry->is_registered( $provider_id );

			if ( $is_registered ) {
				if ( ! method_exists( $registry, 'unregister' ) ) {
					continue;
				}
				if ( null === $registry->unregister( $provider_id ) ) {
					continue;
				}
			}

			$result = $registry->register( $provider_id, $definition );
			if ( null !== $result && false !== $result && ! is_wp_error( $result ) ) {
				$registered_now[] = $provider_id;
			}
		}

		return $registered_now;
	}
}

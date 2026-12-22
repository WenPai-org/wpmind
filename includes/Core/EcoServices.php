<?php
/**
 * Canonical EcoServiceGuard bridge for WPMind.
 *
 * Declares only canonical EcosystemCatalog service IDs consumed by WPMind and
 * provides zero-HTTP runtime governance state queries.
 *
 * @package WPMind\Core
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Core;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Runtime EcoServiceGuard accessor for WPMind canonical services.
 */
final class EcoServices {

	public const OPTION_KEY = 'wpmind_eco_services';
	public const ENV_PREFIX = 'WPMIND';

	/**
	 * Canonical WenPai EcosystemCatalog service IDs consumed by WPMind.
	 *
	 * @var list<string>
	 */
	public const DECLARED_SERVICES = [
		'wpbridge_updates',
		'wenpai_license',
		'wenpai_wallet',
		'wpmind_ai_gateway',
	];

	/**
	 * Cached EcoServiceGuard singleton.
	 *
	 * @var \WenPai\PluginCore\Ecosystem\EcoServiceGuard|null
	 */
	private static ?\WenPai\PluginCore\Ecosystem\EcoServiceGuard $guard = null;

	/**
	 * Ensure bundled WenPai Plugin Core is registered and booted when available.
	 *
	 * @return void
	 */
	public static function ensure_core_loaded(): void {
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) ) {
			return;
		}
		$core_loader = dirname( __DIR__, 2 ) . '/lib/wenpai-admin-ui/core/load.php';
		if ( is_readable( $core_loader ) ) {
			require_once $core_loader;
		}
		if (
			! class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' )
			&& ! ( defined( 'WPINC' ) && function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' ) )
			&& function_exists( 'wenpai_plugin_core_boot' )
		) {
			wenpai_plugin_core_boot();
		}
	}

	/**
	 * Return shared EcoServiceGuard instance for WPMind declared canonical services.
	 *
	 * @param bool $fresh Force re-instantiation (for unit tests).
	 * @return \WenPai\PluginCore\Ecosystem\EcoServiceGuard|null
	 */
	public static function guard( bool $fresh = false ): ?\WenPai\PluginCore\Ecosystem\EcoServiceGuard {
		self::ensure_core_loaded();
		if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) ) {
			return null;
		}
		if ( $fresh || null === self::$guard ) {
			self::$guard = new \WenPai\PluginCore\Ecosystem\EcoServiceGuard(
				'wpmind',
				self::DECLARED_SERVICES,
				[
					'option_key' => self::OPTION_KEY,
					'env_prefix' => self::ENV_PREFIX,
				]
			);
		}
		return self::$guard;
	}

	/**
	 * Check whether a declared canonical ecosystem service is currently enabled.
	 *
	 * @param string $service_id Canonical EcosystemCatalog service ID.
	 * @return bool
	 */
	public static function is_enabled( string $service_id ): bool {
		$guard = self::guard();
		if ( null === $guard ) {
			return in_array( $service_id, self::DECLARED_SERVICES, true );
		}
		return $guard->is_service_enabled( $service_id );
	}

	/**
	 * Return boolean enabled map keyed by canonical service ID.
	 *
	 * @return array<string, bool>
	 */
	public static function states(): array {
		$out = [];
		foreach ( self::DECLARED_SERVICES as $sid ) {
			$out[ $sid ] = self::is_enabled( $sid );
		}
		return $out;
	}

	/**
	 * Reset cached guard singleton (for unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$guard = null;
	}
}

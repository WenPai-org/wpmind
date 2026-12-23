<?php
/**
 * WP 7.0 AI provider logo path containment helper.
 *
 * @package WPMind
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Providers;

/**
 * Validates that a local logo file stays strictly inside WP_PLUGIN_DIR or WPMU_PLUGIN_DIR.
 *
 * WordPress 7.0 _wp_connectors_resolve_ai_provider_logo_url() triggers _doing_it_wrong()
 * whenever a provider logo path resolves outside WP_PLUGIN_DIR / WPMU_PLUGIN_DIR (for example
 * when the plugin is symlinked from an external workspace in dev/testbed environments).
 * Returning null preserves the security boundary and lets ConnectorsBridge::resolve_logo_url()
 * fall back cleanly to plugins_url().
 */
final class ProviderLogoPath {

	/**
	 * Normalize a filesystem path to forward slashes for cross-platform prefix checks.
	 *
	 * @param string $path Raw path.
	 * @return string
	 */
	private static function normalize( string $path ): string {
		if ( function_exists( 'wp_normalize_path' ) ) {
			return (string) wp_normalize_path( $path );
		}
		return str_replace( '\\', '/', $path );
	}

	/**
	 * Resolve a safe logo path inside WP_PLUGIN_DIR or WPMU_PLUGIN_DIR, or null if outside.
	 *
	 * @param string      $path          Candidate logo file path.
	 * @param string|null $plugin_dir    Optional WP_PLUGIN_DIR override for unit tests.
	 * @param string|null $mu_plugin_dir Optional WPMU_PLUGIN_DIR override for unit tests.
	 * @return string|null
	 */
	public static function resolve( string $path, ?string $plugin_dir = null, ?string $mu_plugin_dir = null ): ?string {
		if ( '' === $path || ! file_exists( $path ) ) {
			return null;
		}

		$real_path = realpath( $path );
		if ( false === $real_path ) {
			return null;
		}

		$roots  = [];
		$eff_mu = null !== $mu_plugin_dir
			? $mu_plugin_dir
			: ( defined( 'WPMU_PLUGIN_DIR' ) ? (string) constant( 'WPMU_PLUGIN_DIR' ) : '' );
		$eff_pl = null !== $plugin_dir
			? $plugin_dir
			: ( defined( 'WP_PLUGIN_DIR' ) ? (string) constant( 'WP_PLUGIN_DIR' ) : '' );

		if ( '' !== $eff_mu ) {
			$roots[] = $eff_mu;
		}
		if ( '' !== $eff_pl ) {
			$roots[] = $eff_pl;
		}

		if ( [] === $roots ) {
			return $path;
		}

		$norm_path = self::normalize( $path );
		$norm_real = self::normalize( $real_path );

		foreach ( $roots as $root ) {
			$norm_root = rtrim( self::normalize( $root ), '/' ) . '/';
			$real_root = realpath( $root );
			if ( false === $real_root ) {
				continue;
			}
			$norm_real_root = rtrim( self::normalize( $real_root ), '/' ) . '/';
			if ( 0 === strpos( $norm_path, $norm_root ) && 0 === strpos( $norm_real, $norm_real_root ) ) {
				return $path;
			}
		}

		return null;
	}
}

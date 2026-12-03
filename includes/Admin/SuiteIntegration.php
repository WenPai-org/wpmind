<?php
/**
 * Suite-wide integration hooks for WenPai ecosystem (WPCY display, service status, quota items).
 *
 * @package WPMind\Admin
 * @since   0.14.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Admin\Suite\SuiteEcosystemTrait;
use WPMind\Admin\Suite\SuiteQuotaTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates WPMind with WenPai Leaf (WPCY) white-label display, service status, and quota summary.
 */
final class SuiteIntegration {

	use SuiteQuotaTrait;
	use SuiteEcosystemTrait;

	/**
	 * Whether filters have been registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Register suite filters idempotently.
	 */
	public static function init(): void {
		if ( self::$initialized || ! function_exists( 'add_filter' ) ) {
			return;
		}

		add_filter( 'wpcy_service_status', [ __CLASS__, 'filter_service_status' ], 10, 2 );
		add_filter( 'wpcy_quota_items', [ __CLASS__, 'filter_quota_items' ], 10, 2 );

		self::$initialized = true;
	}

	/**
	 * Reset initialization state for unit tests.
	 *
	 * @internal
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
	}

	/**
	 * Resolve display brand and external links through `wenpai_plugin_display`.
	 *
	 * White-label mode activates when `whitelabel` is truthy, `brand` is overridden,
	 * or `WPCY_WHITELABEL` is truthy: clears `github_url` and hides default WenPai links
	 * unless explicitly replaced with custom URLs.
	 *
	 * @return array{
	 *     brand: string,
	 *     plugin_name: string,
	 *     menu_label: string,
	 *     help_url: string,
	 *     feedback_url: string,
	 *     docs_url: string,
	 *     github_url: string,
	 *     whitelabel: bool
	 * }
	 */
	public static function display(): array {
		$defaults = [
			'brand'        => __( '文派心思', 'wpmind' ),
			'plugin_name'  => 'WPMind',
			'menu_label'   => __( '心思', 'wpmind' ),
			'help_url'     => 'https://wpcy.com/mind',
			'feedback_url' => 'https://wpcy.com/support',
			'docs_url'     => 'https://wpcy.com/document',
			'github_url'   => 'https://github.com/WenPai-org/wpmind',
			'whitelabel'   => false,
		];

		$filtered = function_exists( 'apply_filters' )
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
			? apply_filters( 'wenpai_plugin_display', $defaults, 'wpmind' )
			: $defaults;

		if ( ! is_array( $filtered ) ) {
			$filtered = $defaults;
		}

		$merged = array_merge( $defaults, $filtered );

		$brand       = is_string( $merged['brand'] ) && '' !== trim( $merged['brand'] )
			? trim( $merged['brand'] )
			: $defaults['brand'];
		$plugin_name = is_string( $merged['plugin_name'] ) && '' !== trim( $merged['plugin_name'] )
			? trim( $merged['plugin_name'] )
			: $defaults['plugin_name'];
		$menu_label  = is_string( $merged['menu_label'] ) && '' !== trim( $merged['menu_label'] )
			? trim( $merged['menu_label'] )
			: $defaults['menu_label'];

		$constant_wl = defined( 'WPCY_WHITELABEL' ) && (bool) constant( 'WPCY_WHITELABEL' );
		$brand_diff  = $brand !== $defaults['brand'];
		$whitelabel  = ! empty( $merged['whitelabel'] ) || $brand_diff || $constant_wl;

		$help_url     = is_string( $merged['help_url'] ) ? trim( $merged['help_url'] ) : '';
		$feedback_url = is_string( $merged['feedback_url'] ) ? trim( $merged['feedback_url'] ) : '';
		$docs_url     = is_string( $merged['docs_url'] ) ? trim( $merged['docs_url'] ) : '';
		$github_url   = is_string( $merged['github_url'] ) ? trim( $merged['github_url'] ) : '';

		if ( $whitelabel ) {
			$github_url = '';
			if ( $help_url === $defaults['help_url'] ) {
				$help_url = '';
			}
			if ( $feedback_url === $defaults['feedback_url'] ) {
				$feedback_url = '';
			}
			if ( $docs_url === $defaults['docs_url'] ) {
				$docs_url = '';
			}
		}

		return [
			'brand'        => $brand,
			'plugin_name'  => $plugin_name,
			'menu_label'   => $menu_label,
			'help_url'     => $help_url,
			'feedback_url' => $feedback_url,
			'docs_url'     => $docs_url,
			'github_url'   => $github_url,
			'whitelabel'   => $whitelabel,
		];
	}
}

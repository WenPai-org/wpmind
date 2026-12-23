<?php
/**
 * Suite-wide integration hooks for WenPai ecosystem (WPCY display, service status, quota items).
 *
 * @package WPMind\Admin
 * @since   0.14.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Core\ModuleLoader;
use WPMind\Failover\FailoverManager;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\UsageTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates WPMind with WenPai Leaf (WPCY) white-label display, service status, and quota summary.
 */
final class SuiteIntegration {

	use SuiteIntegration\DiagnosticsTrait;
	use SuiteIntegration\QuotaPanelTrait;
	use SuiteIntegration\CloudProvisionTrait;
	use SuiteIntegration\EcosystemCatalogTrait;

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

		Telemetry::init();

		add_filter( 'wpcy_service_status', [ __CLASS__, 'filter_service_status' ], 15, 2 );
		add_filter( 'wpcy_quota_items', [ __CLASS__, 'filter_quota_items' ], 10, 2 );
		if ( defined( 'WPINC' ) && function_exists( 'add_action' ) && function_exists( 'did_action' ) && ! did_action( 'init' ) ) {
			add_action(
				'init',
				static function (): void {
					if ( ! Telemetry::register_suite() ) {
						add_filter( 'wenpai_site_diagnostics', [ self::class, 'filter_site_diagnostics' ] );
						add_filter( 'wenpai_admin_ui_site_diagnostics', [ self::class, 'filter_site_diagnostics' ] );
					}
				},
				5
			);
		} else {
			$registered = Telemetry::register_suite();
			if ( ! $registered ) {
				add_filter( 'wenpai_site_diagnostics', [ self::class, 'filter_site_diagnostics' ] );
				add_filter( 'wenpai_admin_ui_site_diagnostics', [ self::class, 'filter_site_diagnostics' ] );
			}
		}

		if ( function_exists( 'add_action' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport action.
			add_action( 'wenpai_site_unbound', [ __CLASS__, 'handle_site_unbound' ], 10, 1 );
		}

		self::$initialized = true;
	}

	/**
	 * Filter `wenpai_site_diagnostics`: register WPMind summary into unified site diagnostics hub (D-54).
	 *
	 * @param array<string|int, mixed> $entries Existing diagnostic entries.
	 * @return array<string|int, mixed>
	 */
	public static function filter_site_diagnostics( array $entries ): array {
		$modules      = class_exists( ModuleLoader::class ) ? ModuleLoader::instance()->get_modules() : [];
		$total_mods   = count( $modules );
		$enabled_mods = count(
			array_filter(
				$modules,
				static function ( array $mod ): bool {
					return ! empty( $mod['enabled'] );
				}
			)
		);

		$cloud       = self::cloud_status();
		$cloud_ready = ! empty( $cloud['enabled'] ) && ! empty( $cloud['bound'] );
		$providers   = class_exists( FailoverManager::class ) ? FailoverManager::instance()->get_status_summary() : [];
		$online      = $cloud_ready ? 1 : 0;

		foreach ( $providers as $pid => $provider ) {
			if ( 'wenpai_cloud' === (string) $pid && ! empty( $cloud['enabled'] ) ) {
				continue;
			}
			$state = (string) ( $provider['state'] ?? '' );
			if ( 'healthy' === $state || 'closed' === $state ) {
				++$online;
			}
		}

		$ai_status = $online > 0
			? sprintf(
				/* translators: %d: online AI service count */
				__( '%d 项服务在线', 'wpmind' ),
				$online
			)
			: __( '待配置', 'wpmind' );

		$entries['wpmind'] = [
			'slug'        => 'wpmind',
			'label'       => __( '文派心思', 'wpmind' ),
			'plugin_name' => 'WPMind',
			'version'     => defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '',
			'summary'     => sprintf(
				/* translators: 1: enabled module count, 2: total module count, 3: AI service status */
				__( '%1$d/%2$d 模块 · %3$s', 'wpmind' ),
				$enabled_mods,
				$total_mods,
				$ai_status
			),
		];

		return $entries;
	}

	/**
	 * Reset initialization state for unit tests.
	 *
	 * @internal
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
		Telemetry::reset_for_tests();
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			\WenPai\PluginCore\Ecosystem\SuiteRegistrar::reset_for_tests();
		}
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

		$constant_wl = ( defined( 'WPCY_WHITELABEL' ) && (bool) constant( 'WPCY_WHITELABEL' ) )
			|| ( defined( 'WPCY_WHITELABEL_HIDE_LINKS' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LINKS' ) );
		$brand_diff  = $brand !== $defaults['brand'];
		$whitelabel  = ! empty( $merged['whitelabel'] ) || ! empty( $merged['hide_links'] ) || $brand_diff || $constant_wl;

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


	/**
	 * Format an integer safely with or without WordPress i18n helper.
	 *
	 * @param int $number Integer to format.
	 * @return string
	 */
	private static function format_int( int $number ): string {
		if ( function_exists( 'number_format_i18n' ) ) {
			return number_format_i18n( $number );
		}
		return number_format( $number );
	}
}

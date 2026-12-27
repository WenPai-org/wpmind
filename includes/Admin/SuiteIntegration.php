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

		$display = self::display();

		$entries['wpmind'] = [
			'slug'        => 'wpmind',
			'label'       => $display['brand'],
			'plugin_name' => ! empty( $display['whitelabel'] ) ? $display['brand'] : $display['plugin_name'],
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
	 * White-label mode activates when `whitelabel` is truthy, `hide_links` is truthy,
	 * `brand` is overridden, or `WPCY_WHITELABEL` is truthy: clears `github_url` and
	 * hides default WenPai links when `hide_links` is active unless replaced with custom URLs.
	 *
	 * @return array{
	 *     brand: string,
	 *     plugin_name: string,
	 *     menu_label: string,
	 *     homepage_url: string,
	 *     help_url: string,
	 *     feedback_url: string,
	 *     docs_url: string,
	 *     github_url: string,
	 *     icon_style: string,
	 *     logo_url: string,
	 *     hide_logo: bool,
	 *     whitelabel: bool,
	 *     hide_links: bool
	 * }
	 */
	public static function display(): array {
		$defaults = [
			'brand'        => __( '文派心思', 'wpmind' ),
			'plugin_name'  => 'WPMind',
			'menu_label'   => __( '心思', 'wpmind' ),
			'homepage_url' => 'https://wpcy.com/mind',
			'help_url'     => 'https://wpcy.com/mind',
			'feedback_url' => 'https://wpcy.com/support',
			'docs_url'     => 'https://wpcy.com/document',
			'github_url'   => 'https://github.com/WenPai-org/wpmind',
			'icon_style'   => 'brand',
			'logo_url'     => '',
			'hide_logo'    => false,
			'whitelabel'   => false,
			'hide_links'   => null,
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

		$constant_wl         = defined( 'WPCY_WHITELABEL' ) && (bool) constant( 'WPCY_WHITELABEL' );
		$constant_hide_links = defined( 'WPCY_WHITELABEL_HIDE_LINKS' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LINKS' );
		$brand_diff          = $brand !== $defaults['brand'];
		$whitelabel          = ! empty( $merged['whitelabel'] )
			|| ! empty( $merged['hide_links'] )
			|| $brand_diff
			|| $constant_wl
			|| $constant_hide_links;

		if ( array_key_exists( 'hide_links', $filtered ) && null !== $filtered['hide_links'] ) {
			$hide_links = (bool) $filtered['hide_links'] || $constant_hide_links;
		} else {
			$hide_links = $whitelabel;
		}

		if ( $menu_label === $defaults['menu_label'] ) {
			if ( $whitelabel ) {
				$menu_label = __( '智能', 'wpmind' );
			} elseif ( function_exists( 'apply_filters' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite menu naming mode hook.
				$naming_mode = (string) apply_filters( 'wenpai_admin_menu_naming_mode', 'brand' );
				if ( 'functional' === $naming_mode ) {
					$menu_label = __( '智能', 'wpmind' );
				}
			}
		}

		$homepage_url = is_string( $merged['homepage_url'] ) ? trim( $merged['homepage_url'] ) : '';
		$help_url     = is_string( $merged['help_url'] ) ? trim( $merged['help_url'] ) : '';
		$feedback_url = is_string( $merged['feedback_url'] ) ? trim( $merged['feedback_url'] ) : '';
		$docs_url     = is_string( $merged['docs_url'] ) ? trim( $merged['docs_url'] ) : '';
		$github_url   = is_string( $merged['github_url'] ) ? trim( $merged['github_url'] ) : '';

		$raw_icon_style = is_string( $merged['icon_style'] ) ? strtolower( trim( $merged['icon_style'] ) ) : 'brand';
		$icon_style     = 'font' === $raw_icon_style ? 'font' : 'brand';
		$logo_url       = is_string( $merged['logo_url'] ) ? trim( $merged['logo_url'] ) : '';
		$hide_logo      = ! empty( $merged['hide_logo'] )
			|| ( defined( 'WPCY_WHITELABEL_HIDE_LOGO' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LOGO' ) );

		if ( $whitelabel ) {
			$github_url = '';
		}

		if ( $whitelabel && $hide_links ) {
			if ( $homepage_url === $defaults['homepage_url'] ) {
				$homepage_url = '';
			}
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
			'homepage_url' => $homepage_url,
			'help_url'     => $help_url,
			'feedback_url' => $feedback_url,
			'docs_url'     => $docs_url,
			'github_url'   => $github_url,
			'icon_style'   => $icon_style,
			'logo_url'     => $logo_url,
			'hide_logo'    => $hide_logo,
			'whitelabel'   => $whitelabel,
			'hide_links'   => $hide_links,
		];
	}


	/**
	 * Unified white-label-aware brand copy map for admin views and multisite pages.
	 *
	 * Standard mode returns canonical WenPai Chinese brand names; white-label mode
	 * (`is_whitelabel_hidden()`) neutralizes all vendor names so zero WenPai brand
	 * leaks into white-labeled client sites.
	 *
	 * @return array{
	 *     whitelabel: bool,
	 *     brand: string,
	 *     cloud_tab: string,
	 *     cloud_service: string,
	 *     passport: string,
	 *     suite_host: string,
	 *     network_menu: string,
	 *     network_title: string,
	 *     multisite_name: string,
	 *     mcp_bridge: string
	 * }
	 */
	public static function brand_copy(): array {
		$display    = self::display();
		$whitelabel = self::is_whitelabel_hidden();
		$raw_brand  = trim( (string) $display['brand'] );
		$brand      = $whitelabel
			? ( '' !== $raw_brand && __( '文派心思', 'wpmind' ) !== $raw_brand ? $raw_brand : __( '站点 AI', 'wpmind' ) )
			: __( '文派心思', 'wpmind' );

		return [
			'whitelabel'     => $whitelabel,
			'brand'          => $brand,
			'cloud_tab'      => $whitelabel ? __( '托管算力', 'wpmind' ) : __( '心思 AI', 'wpmind' ),
			'cloud_service'  => $whitelabel
				? ( __( '站点 AI', 'wpmind' ) !== $brand
					? sprintf(
						/* translators: %s: custom white-label brand name */
						__( '%s 托管算力', 'wpmind' ),
						$brand
					)
					: __( '托管 AI 算力', 'wpmind' ) )
				: __( '文派心思官方算力', 'wpmind' ),
			'passport'       => $whitelabel ? __( '托管账号', 'wpmind' ) : __( '文派通行证', 'wpmind' ),
			'suite_host'     => $whitelabel ? __( '站点套件托管', 'wpmind' ) : __( '文派叶子托管', 'wpmind' ),
			'network_menu'   => $whitelabel
				? sprintf(
					/* translators: %s: white-label brand name */
					__( '%s多站点', 'wpmind' ),
					$brand
				)
				: __( '文派心思多站点', 'wpmind' ),
			'network_title'  => $whitelabel
				? sprintf(
					/* translators: %s: white-label brand name */
					__( '%s · 多站点共享密钥池与额度账本', 'wpmind' ),
					$brand
				)
				: __( '文派心思 · 文派多站点共享密钥池与额度账本', 'wpmind' ),
			'multisite_name' => $whitelabel ? __( '多站点', 'wpmind' ) : __( '文派多站点', 'wpmind' ),
			'mcp_bridge'     => $whitelabel ? __( 'MCP 桥接插件', 'wpmind' ) : __( '文派小蜜蜂', 'wpmind' ),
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

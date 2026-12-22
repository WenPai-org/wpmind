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
		add_filter( 'wenpai_site_diagnostics', [ self::class, 'filter_site_diagnostics' ] );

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
	 * Determine whether white-label link and vendor hiding is active.
	 *
	 * Checks `SuiteIntegration::display()['whitelabel']` (including `WPCY_WHITELABEL`,
	 * `WPCY_WHITELABEL_HIDE_LINKS`, and `wenpai_plugin_display`) as well as
	 * `wenpai_admin_ui_whitelabel_config`.
	 *
	 * @return bool
	 */
	public static function is_whitelabel_hidden(): bool {
		if ( ! empty( self::display()['whitelabel'] ) ) {
			return true;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$wl_config = apply_filters(
				'wenpai_admin_ui_whitelabel_config', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai admin UI hook.
				[
					'active'     => false,
					'hide_links' => false,
				],
				'wpmind',
				[]
			);
			if ( is_array( $wl_config ) && ( ! empty( $wl_config['hide_links'] ) || ! empty( $wl_config['active'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Detect whether WPBee (文派小蜜蜂) is installed and active.
	 *
	 * @return bool
	 */
	public static function is_wpbee_active(): bool {
		return self::is_companion_active(
			[ 'wpbee/wpbee.php', 'wpbee-connect/wpbee-connect.php' ],
			[ 'WPBEE_VERSION', 'WPBEE_CONNECT_VERSION' ],
			[ 'WPBee_Connect_Admin' ]
		);
	}

	/**
	 * Check whether WPBee external MCP tools are enabled (`wpbee_connect_allow_external`).
	 *
	 * Defaults to enabled (`'1'`) when the option has not been explicitly turned off.
	 *
	 * @return bool
	 */
	public static function is_wpbee_external_enabled(): bool {
		$raw = function_exists( 'get_option' ) ? get_option( 'wpbee_connect_allow_external', '1' ) : '1';
		if ( is_bool( $raw ) ) {
			return $raw;
		}
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return 0 !== (int) $raw;
		}
		$val = strtolower( trim( (string) $raw ) );
		return ! in_array( $val, [ '', '0', 'false', 'no', 'off' ], true );
	}

	/**
	 * Resolve WPBee admin settings URL via `Wenpai_Admin_Menu::plugin_url('wpbee')`.
	 *
	 * @return string
	 */
	public static function wpbee_settings_url(): string {
		if ( ! class_exists( 'Wenpai_Admin_Menu', false ) && defined( 'WPMIND_PLUGIN_DIR' ) ) {
			$menu_kit = WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/class-wenpai-admin-menu.php';
			if ( is_readable( $menu_kit ) ) {
				require_once $menu_kit;
			}
		}
		if ( class_exists( 'Wenpai_Admin_Menu', false ) && function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
			$url = (string) \Wenpai_Admin_Menu::plugin_url( 'wpbee' );
			if ( '' !== $url ) {
				return $url;
			}
			$direct = (string) \Wenpai_Admin_Menu::url( 'wpbee' );
			if ( '' !== $direct ) {
				return $direct;
			}
		}
		if ( function_exists( 'menu_page_url' ) ) {
			$resolved = (string) menu_page_url( 'wpbee', false );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}
		if ( function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( [ 'page' => 'wpbee' ], admin_url() );
		}
		return '?page=wpbee';
	}

	/**
	 * Read-only runtime diagnostics for WordPress 7.2 AI capabilities and MCP bridge.
	 *
	 * Pure local checks, zero outbound HTTP, white-label safe.
	 *
	 * @param bool|null $whitelabel Optional explicit white-label flag.
	 * @return array{
	 *     ai_client: bool,
	 *     connectors: bool,
	 *     abilities: bool,
	 *     wpbee_active: bool,
	 *     wpbee_external: bool,
	 *     summary: string,
	 *     tip: string,
	 *     pill: array{text: string, state: string}
	 * }
	 */
	public static function wp72_mcp_diagnostics( ?bool $whitelabel = null ): array {
		$has_ai_client  = function_exists( 'wp_ai_client_prompt' );
		$has_connectors = class_exists( 'WP_Connector_Registry' );
		$has_abilities  = function_exists( 'wp_register_ability' );
		$wpbee_active   = self::is_wpbee_active();
		$wpbee_external = $wpbee_active && self::is_wpbee_external_enabled();
		$is_wl          = null !== $whitelabel ? $whitelabel : self::is_whitelabel_hidden();

		$core_parts = [];
		if ( $has_ai_client ) {
			$core_parts[] = 'AI Client';
		}
		if ( $has_connectors ) {
			$core_parts[] = __( '连接器', 'wpmind' );
		}
		if ( $has_abilities ) {
			$core_parts[] = 'Abilities';
		}
		if ( empty( $core_parts ) ) {
			$core_parts[] = __( '7.2 原生接口未启用', 'wpmind' );
		}

		if ( $wpbee_active && $wpbee_external ) {
			$bridge_text = $is_wl
				? __( 'MCP 桥接已接通', 'wpmind' )
				: __( '小蜜蜂已接通', 'wpmind' );
			$pill        = [
				'text'  => __( '已接通', 'wpmind' ),
				'state' => 'ok',
			];
		} elseif ( $wpbee_active ) {
			$bridge_text = $is_wl
				? __( 'MCP 外部工具未开启', 'wpmind' )
				: __( '小蜜蜂外部工具未开启', 'wpmind' );
			$pill        = [
				'text'  => __( '未开启', 'wpmind' ),
				'state' => 'warn',
			];
		} else {
			$bridge_text = $is_wl
				? __( 'MCP 桥接未接通', 'wpmind' )
				: __( '未接通小蜜蜂', 'wpmind' );
			$pill        = ( $has_ai_client || $has_connectors || $has_abilities )
				? [
					'text'  => __( '核心就绪', 'wpmind' ),
					'state' => 'ok',
				]
				: [
					'text'  => __( '未接通', 'wpmind' ),
					'state' => 'mute',
				];
		}

		$core_parts[] = $bridge_text;

		$tip = $is_wl
			? __( '实时检测当前站点的 WordPress AI Client、连接器注册表、Abilities 接口与 MCP 桥接运行状态（只读诊断，不发起外部请求）。', 'wpmind' )
			: __( '实时检测当前站点的 WordPress AI Client、连接器注册表、Abilities 接口与文派小蜜蜂 MCP 桥接运行状态（只读诊断，不发起外部请求）。', 'wpmind' );

		return [
			'ai_client'      => $has_ai_client,
			'connectors'     => $has_connectors,
			'abilities'      => $has_abilities,
			'wpbee_active'   => $wpbee_active,
			'wpbee_external' => $wpbee_external,
			'summary'        => implode( ' · ', $core_parts ),
			'tip'            => $tip,
			'pill'           => $pill,
		];
	}

	/**
	 * Filter `wpcy_service_status`: populate `$status['ai']`.
	 *
	 * @param mixed $status   Existing status map.
	 * @param mixed $settings Optional WPCY settings snapshot.
	 * @return array<string, array<string, string>>
	 */
	public static function filter_service_status( $status, $settings = [] ): array {
		unset( $settings );
		if ( ! is_array( $status ) ) {
			$status = [];
		}

		$cloud         = self::cloud_status();
		$cloud_enabled = ! empty( $cloud['enabled'] );
		$cloud_ready   = $cloud_enabled && ! empty( $cloud['bound'] );

		$providers = [];
		if ( class_exists( FailoverManager::class ) ) {
			$providers = FailoverManager::instance()->get_status_summary();
		}

		$total   = count( $providers );
		$healthy = 0;
		$testing = 0;
		$down    = 0;

		foreach ( $providers as $provider ) {
			$state = (string) ( $provider['state'] ?? 'unknown' );
			if ( 'healthy' === $state || 'closed' === $state ) {
				++$healthy;
			} elseif ( 'half_open' === $state ) {
				++$testing;
			} else {
				++$down;
			}
		}

		$cloud_url    = AdminPage::url( [ 'tab' => 'cloud' ] );
		$services_url = AdminPage::url( [ 'tab' => 'services' ] );
		$overview_url = AdminPage::url( [ 'tab' => 'overview' ] );

		if ( 0 === $total && ! $cloud_enabled ) {
			$entry = [
				'summary'      => __( '尚未配置 AI 服务商或官方算力', 'wpmind' ),
				'pill'         => __( '待配置', 'wpmind' ),
				'state'        => 'warn',
				'action_label' => __( '配置服务', 'wpmind' ),
				'action_url'   => $cloud_url,
			];
		} elseif ( $down > 0 && 0 === $healthy && ! $cloud_ready ) {
			$entry = [
				'summary'      => sprintf(
					/* translators: %d: circuit-open provider count */
					__( '%d 个 AI 服务熔断中', 'wpmind' ),
					$down
				),
				'pill'         => __( '异常', 'wpmind' ),
				'state'        => 'bad',
				'action_label' => __( '查看状态', 'wpmind' ),
				'action_url'   => $services_url,
			];
		} elseif ( $down > 0 || $testing > 0 ) {
			$entry = [
				'summary'      => sprintf(
					/* translators: 1: healthy count, 2: total count, 3: degraded count */
					__( '%1$d/%2$d 服务在线 · %3$d 项异常', 'wpmind' ),
					$healthy,
					$total,
					$down + $testing
				),
				'pill'         => __( '降级', 'wpmind' ),
				'state'        => 'warn',
				'action_label' => __( '查看服务', 'wpmind' ),
				'action_url'   => $services_url,
			];
		} elseif ( $cloud_enabled && ! $cloud_ready && 0 === $healthy ) {
			$entry = [
				'summary'      => __( '官方算力已开启，待绑定站点通行证', 'wpmind' ),
				'pill'         => __( '待绑定', 'wpmind' ),
				'state'        => 'warn',
				'action_label' => __( '去绑定', 'wpmind' ),
				'action_url'   => $cloud_url,
			];
		} else {
			$online  = $healthy + ( $cloud_ready ? 1 : 0 );
			$summary = $cloud_ready && isset( $cloud['credits_balance'] )
				? sprintf(
					/* translators: 1: online service count, 2: remaining credits, 3: unit label */
					__( '%1$d 项服务在线 · 剩余 %2$s %3$s', 'wpmind' ),
					max( 1, $online ),
					self::format_int( (int) $cloud['credits_balance'] ),
					(string) ( $cloud['unit_label'] ?? __( '积分', 'wpmind' ) )
				)
				: sprintf(
					/* translators: %d: online service count */
					__( '%d 项 AI 服务运行正常', 'wpmind' ),
					max( 1, $online )
				);

			$entry = [
				'summary'      => $summary,
				'pill'         => __( '运行中', 'wpmind' ),
				'state'        => 'ok',
				'action_label' => __( '进入控制台', 'wpmind' ),
				'action_url'   => $overview_url,
			];
		}

		$status['ai'] = $entry;
		return $status;
	}

	/**
	 * Filter `wpcy_quota_items`: provide real WPMind AI quota entry.
	 *
	 * @param mixed $items   Existing quota items.
	 * @param mixed $context Optional caller context.
	 * @return array<int, array<string, mixed>>
	 */
	public static function filter_quota_items( $items, $context = [] ): array {
		unset( $context );
		if ( ! is_array( $items ) ) {
			$items = [];
		}

		$entry = self::build_quota_item();

		$replaced = false;
		foreach ( $items as $index => $existing ) {
			if ( ! is_array( $existing ) ) {
				continue;
			}
			$existing_id   = isset( $existing['id'] ) ? (string) $existing['id'] : '';
			$existing_name = isset( $existing['name'] ) ? (string) $existing['name'] : '';
			if ( 'wpmind' === $existing_id || $existing_name === $entry['name'] ) {
				$items[ $index ] = $entry;
				$replaced        = true;
				break;
			}
		}

		if ( ! $replaced ) {
			$items[] = $entry;
		}

		return array_values( $items );
	}

	/**
	 * Build the primary WPMind quota item for WPCY and WPMind overview.
	 *
	 * @return array<string, mixed>
	 */
	public static function build_quota_item(): array {
		$name          = __( '心思 AI 接口服务', 'wpmind' );
		$services_url  = AdminPage::url( [ 'tab' => 'cloud' ] );
		$analytics_url = AdminPage::url( [ 'tab' => 'analytics' ] );

		$cloud = self::cloud_status();
		if ( ! empty( $cloud['enabled'] ) ) {
			$unit    = (string) ( $cloud['unit_label'] ?? __( '积分', 'wpmind' ) );
			$balance = isset( $cloud['credits_balance'] )
				? (int) $cloud['credits_balance']
				: null;
			$used    = (int) ( $cloud['credits_used_month'] ?? 0 );
			$limit   = isset( $cloud['credits_limit_month'] )
				? (int) $cloud['credits_limit_month']
				: null;

			if ( null !== $limit && $limit > 0 ) {
				$pct   = min( 100, max( 0, (int) round( $used / $limit * 100 ) ) );
				$rem   = null !== $balance ? $balance : max( 0, $limit - $used );
				$usage = sprintf(
					/* translators: 1: remaining credits, 2: unit label */
					__( '剩余 %1$s %2$s', 'wpmind' ),
					self::format_int( $rem ),
					$unit
				);
				$note = sprintf(
					/* translators: 1: used credits, 2: monthly limit, 3: unit label */
					__( '本月已用 %1$s / %2$s %3$s', 'wpmind' ),
					self::format_int( $used ),
					self::format_int( $limit ),
					$unit
				);
				return [
					'id'           => 'wpmind',
					'name'         => $name,
					'usage'        => $usage,
					'percent'      => $pct,
					'note'         => $note,
					'action_label' => __( '管理算力', 'wpmind' ),
					'action_url'   => $services_url,
				];
			}

			if ( null !== $balance ) {
				return [
					'id'           => 'wpmind',
					'name'         => $name,
					'usage'        => sprintf(
						/* translators: 1: remaining credits, 2: unit label */
						__( '剩余 %1$s %2$s', 'wpmind' ),
						self::format_int( $balance ),
						$unit
					),
					'percent'      => null,
					'note'         => sprintf(
						/* translators: 1: used credits, 2: unit label */
						__( '官方算力已启用 · 本月已用 %1$s %2$s', 'wpmind' ),
						self::format_int( $used ),
						$unit
					),
					'action_label' => __( '管理算力', 'wpmind' ),
					'action_url'   => $services_url,
				];
			}

			return [
				'id'           => 'wpmind',
				'name'         => $name,
				'usage'        => __( '官方算力已开启', 'wpmind' ),
				'percent'      => null,
				'note'         => ! empty( $cloud['bound'] )
					? __( '首次请求后自动同步积分余额', 'wpmind' )
					: __( '绑定站点通行证后即可使用官方算力', 'wpmind' ),
				'action_label' => __( '管理算力', 'wpmind' ),
				'action_url'   => $services_url,
			];
		}

		$month = class_exists( UsageTracker::class ) ? UsageTracker::get_month_stats() : [];

		if ( class_exists( BudgetManager::class ) ) {
			$budget_settings = BudgetManager::instance()->get_settings();
			$global          = is_array( $budget_settings['global'] ?? null ) ? $budget_settings['global'] : [];
			$limit_usd       = (float) ( $global['monthly_limit_usd'] ?? 0 );
			$limit_cny       = (float) ( $global['monthly_limit_cny'] ?? 0 );

			if ( $limit_usd > 0 ) {
				$used_usd = (float) ( $month['cost_usd'] ?? 0 );
				$pct      = min( 100, max( 0, (int) round( $used_usd / $limit_usd * 100 ) ) );
				return [
					'id'           => 'wpmind',
					'name'         => $name,
					'usage'        => sprintf( '$%s / $%s', number_format( $used_usd, 2 ), rtrim( rtrim( number_format( $limit_usd, 2 ), '0' ), '.' ) ),
					'percent'      => $pct,
					'note'         => __( '本月自有密钥费用占比', 'wpmind' ),
					'action_label' => __( '预算管理', 'wpmind' ),
					'action_url'   => $analytics_url,
				];
			}

			if ( $limit_cny > 0 ) {
				$used_cny = (float) ( $month['cost_cny'] ?? 0 );
				$pct      = min( 100, max( 0, (int) round( $used_cny / $limit_cny * 100 ) ) );
				return [
					'id'           => 'wpmind',
					'name'         => $name,
					'usage'        => sprintf( '¥%s / ¥%s', number_format( $used_cny, 2 ), rtrim( rtrim( number_format( $limit_cny, 2 ), '0' ), '.' ) ),
					'percent'      => $pct,
					'note'         => __( '本月自有密钥费用占比', 'wpmind' ),
					'action_label' => __( '预算管理', 'wpmind' ),
					'action_url'   => $analytics_url,
				];
			}
		}

		$requests = (int) ( $month['requests'] ?? 0 );
		return [
			'id'           => 'wpmind',
			'name'         => $name,
			'usage'        => sprintf(
				/* translators: %s: formatted monthly request count */
				__( '本月 %s 次调用', 'wpmind' ),
				self::format_int( $requests )
			),
			'percent'      => null,
			'note'         => __( '使用自有密钥 · 未设月度预算上限', 'wpmind' ),
			'action_label' => __( '查看分析', 'wpmind' ),
			'action_url'   => $analytics_url,
		];
	}

	/**
	 * Read-only site identity from WPCY Passport (`wenpai_site_identity`).
	 *
	 * Never contains raw tokens, passwords, or raw email addresses.
	 *
	 * @return array{
	 *     available: bool,
	 *     bound: bool,
	 *     site_uuid: string,
	 *     account_label: string,
	 *     wallet_status: array<string, mixed>
	 * }
	 */
	public static function site_identity(): array {
		$empty = [
			'available'     => false,
			'bound'         => false,
			'site_uuid'     => '',
			'account_label' => '',
			'wallet_status' => [],
		];

		if ( ! function_exists( 'apply_filters' ) ) {
			return $empty;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
		$raw = apply_filters( 'wenpai_site_identity', null );
		if ( ! is_array( $raw ) ) {
			return $empty;
		}

		return [
			'available'     => true,
			'bound'         => ! empty( $raw['bound'] ),
			'site_uuid'     => isset( $raw['site_uuid'] ) && is_string( $raw['site_uuid'] ) ? trim( $raw['site_uuid'] ) : '',
			'account_label' => isset( $raw['account_label'] ) && is_string( $raw['account_label'] ) ? trim( $raw['account_label'] ) : '',
			'wallet_status' => isset( $raw['wallet_status'] ) && is_array( $raw['wallet_status'] ) ? $raw['wallet_status'] : [],
		];
	}

	/**
	 * Resolve WPCY-provisioned scoped service credential (`wenpai_service_credential`).
	 *
	 * @param string $service_slug Service slug (default `wpmind`).
	 * @return array{
	 *     token: string,
	 *     prefix: string,
	 *     scopes: list<string>,
	 *     expires_at: ?string
	 * }|null
	 */
	public static function service_credential( string $service_slug = 'wpmind' ): ?array {
		$service_slug = sanitize_key( $service_slug );
		if ( '' === $service_slug || ! function_exists( 'apply_filters' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
		$raw = apply_filters( 'wenpai_service_credential', null, $service_slug );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$token = isset( $raw['token'] ) && is_string( $raw['token'] ) ? trim( $raw['token'] ) : '';
		if ( '' === $token ) {
			return null;
		}

		$scopes = [];
		if ( isset( $raw['scopes'] ) && is_array( $raw['scopes'] ) ) {
			foreach ( $raw['scopes'] as $scope ) {
				if ( is_scalar( $scope ) && '' !== trim( (string) $scope ) ) {
					$scopes[] = trim( (string) $scope );
				}
			}
		}

		$expires_at = isset( $raw['expires_at'] ) && is_string( $raw['expires_at'] ) && '' !== trim( $raw['expires_at'] )
			? trim( $raw['expires_at'] )
			: null;

		return [
			'token'      => $token,
			'prefix'     => isset( $raw['prefix'] ) && is_string( $raw['prefix'] ) ? trim( $raw['prefix'] ) : '',
			'scopes'     => $scopes,
			'expires_at' => $expires_at,
		];
	}

	/**
	 * Request a WPMind service token from WPCY Passport (`wenpai_request_service_token`) in 1 click.
	 *
	 * Requires explicit administrator trigger (`manage_options`). Never stores raw WPCY tokens
	 * in WPMind's standalone option and never returns raw tokens to the browser.
	 *
	 * @param array<int, string> $scopes Requested scopes (default `['read', 'charge', 'redeem']`).
	 * @return array{
	 *     provisioned: bool,
	 *     service_slug: string,
	 *     prefix: string,
	 *     scopes: list<string>,
	 *     credits_balance: ?int,
	 *     formatted_balance: string,
	 *     breakdown: ?array{cash: int, gift: int, scoped_promo: int, next_expiring_amount: int, next_expiring_at: ?string},
	 *     breakdown_text: string,
	 *     wallet_status: array<string, mixed>,
	 *     message: string
	 * }|\WP_Error
	 */
	public static function provision_from_wpcy( array $scopes = [ 'read', 'charge', 'redeem' ] ) {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'wpmind_forbidden', __( '权限不足，仅站点管理员可执行一键开通。', 'wpmind' ) );
		}

		$identity = self::site_identity();
		if ( empty( $identity['bound'] ) ) {
			return new \WP_Error(
				'wpmind_wpcy_unbound',
				__( '请先在文派叶子中绑定文派账号，再一键开通心思 AI。', 'wpmind' )
			);
		}

		$clean_scopes = array_values(
			array_filter(
				array_map(
					static function ( string $scope ): string {
						return trim( $scope );
					},
					$scopes
				),
				static function ( string $scope ): bool {
					return '' !== $scope;
				}
			)
		);
		if ( empty( $clean_scopes ) ) {
			$clean_scopes = [ 'read', 'charge', 'redeem' ];
		}

		$issued = function_exists( 'apply_filters' )
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai Passport hook.
			? apply_filters( 'wenpai_request_service_token', null, 'wpmind', $clean_scopes )
			: null;

		if ( is_wp_error( $issued ) ) {
			return \WPMind\Provider\Secrets::redact_wp_error( $issued );
		}

		if ( ! is_array( $issued ) ) {
			return new \WP_Error(
				'wpmind_provision_unavailable',
				__( '当前文派叶子暂不支持自动下发服务令牌，请升级文派叶子或手动绑定。', 'wpmind' )
			);
		}

		$issued_token = isset( $issued['token'] ) && is_string( $issued['token'] ) ? trim( $issued['token'] ) : '';
		$cred         = self::service_credential( 'wpmind' );
		if ( '' === $issued_token && null === $cred ) {
			return new \WP_Error(
				'wpmind_provision_empty',
				__( '文派通行证未返回有效服务令牌，请稍后重试。', 'wpmind' )
			);
		}

		update_option( \WPMind\Provider\WenpaiCloud::OPTION_ENABLED, '1' );

		$wallet_status = isset( $issued['wallet_status'] ) && is_array( $issued['wallet_status'] )
			? $issued['wallet_status']
			: $identity['wallet_status'];

		if ( ! empty( $wallet_status ) ) {
			\WPMind\Provider\WenpaiCloud::cache_wallet_status( $wallet_status );
		}

		$prefix = isset( $issued['prefix'] ) && is_string( $issued['prefix'] ) && '' !== trim( $issued['prefix'] )
			? trim( $issued['prefix'] )
			: ( is_array( $cred ) ? (string) $cred['prefix'] : '' );
		if ( '' === $prefix && '' !== $issued_token ) {
			$prefix = \WPMind\Provider\Secrets::fingerprint( $issued_token );
		}

		$returned_scopes = isset( $issued['scopes'] ) && is_array( $issued['scopes'] )
			? array_values( array_map( 'strval', $issued['scopes'] ) )
			: $clean_scopes;

		$breakdown      = \WPMind\Provider\WenpaiCloud::normalize_wallet_breakdown( $wallet_status );
		$breakdown_text = null !== $breakdown ? \WPMind\Provider\WenpaiCloud::format_wallet_breakdown( $breakdown ) : '';
		$balance        = null;
		foreach ( [ 'available_for_service', 'points_balance', 'balance', 'credits_balance' ] as $bkey ) {
			if ( isset( $wallet_status[ $bkey ] ) && is_numeric( $wallet_status[ $bkey ] ) ) {
				$balance = max( 0, (int) $wallet_status[ $bkey ] );
				break;
			}
		}

		return [
			'provisioned'       => true,
			'service_slug'      => 'wpmind',
			'prefix'            => $prefix,
			'scopes'            => $returned_scopes,
			'credits_balance'   => $balance,
			'formatted_balance' => null !== $balance ? self::format_int( $balance ) : '',
			'breakdown'         => $breakdown,
			'breakdown_text'    => $breakdown_text,
			'wallet_status'     => $wallet_status,
			'message'           => __( '已通过文派账号一键开通心思 AI 官方通道。', 'wpmind' ),
		];
	}

	/**
	 * Handle `wenpai_site_unbound` action: clear locally cached WPCY wallet status and credentials.
	 *
	 * Ensures zero stale WPCY tokens or cached balances remain after agency handoff.
	 *
	 * @param string $site_uuid Unbound site UUID.
	 * @return void
	 */
	public static function handle_site_unbound( string $site_uuid = '' ): void {
		if ( class_exists( '\\WPMind\\Provider\\WenpaiCloud' ) ) {
			\WPMind\Provider\WenpaiCloud::clear_wpcy_caches( $site_uuid );
		}
	}

	/**
	 * Check whether the site is running in pure BYOK mode without official cloud enabled or bound.
	 *
	 * Per unified credits spec §3, when running pure BYOK without official cloud,
	 * wallet balance bars, recharge card inputs, and top-up controls stay hidden.
	 *
	 * @param array<string, mixed>|null $cloud Optional pre-fetched cloud status snapshot.
	 * @return bool
	 */
	public static function is_pure_byok_mode( ?array $cloud = null ): bool {
		$cloud = null !== $cloud ? $cloud : self::cloud_status();

		if ( ! empty( $cloud['enabled'] ) || ! empty( $cloud['bound'] ) || ! empty( $cloud['wpcy_provisioned'] ) ) {
			return false;
		}

		if ( class_exists( '\\WPMind\\Provider\\EndpointRepository' ) ) {
			$repo = new \WPMind\Provider\EndpointRepository();
			foreach ( $repo->all() as $provider_id => $endpoint ) {
				if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === (string) $provider_id ) {
					continue;
				}
				if ( $endpoint->is_usable() ) {
					return true;
				}
			}
		}

		$raw_endpoints = function_exists( 'get_option' ) ? get_option( 'wpmind_custom_endpoints', [] ) : [];
		if ( is_array( $raw_endpoints ) ) {
			foreach ( $raw_endpoints as $provider_id => $cfg ) {
				if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === (string) $provider_id || ! is_array( $cfg ) ) {
					continue;
				}
				$key = isset( $cfg['api_key'] ) && is_string( $cfg['api_key'] ) ? trim( $cfg['api_key'] ) : '';
				if ( ! empty( $cfg['enabled'] ) && '' !== $key ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Safely read WenpaiCloud status with class/method guards.
	 *
	 * @return array<string, mixed>
	 */
	public static function cloud_status(): array {
		$defaults = [
			'enabled'               => get_option( 'wpmind_cloud_enabled', '0' ) === '1',
			'mode'                  => (string) get_option( 'wpmind_cloud_mode', 'primary' ),
			'bound'                 => false,
			'binding_source'        => 'none',
			'managed_by_suite'      => false,
			'wpcy_bound'            => false,
			'wpcy_provisioned'      => false,
			'wpcy_account_label'    => '',
			'site_uuid'             => '',
			'token_fingerprint'     => '',
			'credits_balance'       => null,
			'credits_used_month'    => 0,
			'credits_limit_month'   => null,
			'wallet_breakdown'      => null,
			'wallet_breakdown_text' => '',
			'wallet_level'          => '',
			'redeem_supported'      => true,
			'starter_credits'       => 500,
			'unit_label'            => __( '积分', 'wpmind' ),
			'base_url'              => 'https://mind-api.wenpai.net/v1',
			'bind_url'              => 'https://wenpai.net/connect/mind',
			'topup_url'             => 'https://wenpai.net/checkout/credits?source=wpmind',
		];

		$cloud_class = '\\WPMind\\Provider\\WenpaiCloud';
		// @phpstan-ignore function.alreadyNarrowedType
		if ( class_exists( $cloud_class ) && method_exists( $cloud_class, 'get_status' ) ) {
			$status = $cloud_class::get_status();
			// @phpstan-ignore function.alreadyNarrowedType
			if ( is_array( $status ) ) {
				return array_merge( $defaults, $status );
			}
		}

		return $defaults;
	}

	/**
	 * Check whether a provider is locked by site configuration (with class/method guard).
	 *
	 * @param string $provider_id Provider identifier.
	 * @return bool
	 */
	public static function is_provider_locked( string $provider_id ): bool {
		$cloud_class = '\\WPMind\\Provider\\WenpaiCloud';
		// @phpstan-ignore function.alreadyNarrowedType
		if ( class_exists( $cloud_class ) && method_exists( $cloud_class, 'is_provider_locked' ) ) {
			return (bool) $cloud_class::is_provider_locked( $provider_id );
		}
		return false;
	}

	/**
	 * Detect installed & active WenPai ecosystem plugins and their WPMind integration status.
	 *
	 * Uses multi-signal detection (active plugin file, version constant, or loaded class) so
	 * active companion plugins are always recognized even before WPMind has an API key configured.
	 * Ecosystem plugins may also self-register or enrich entries via the
	 * `wpmind_ecosystem_integrations` filter. Only entries with `active => true` are returned.
	 *
	 * @return array<int, array{
	 *     slug: string,
	 *     name: string,
	 *     desc: string,
	 *     feature: string,
	 *     icon: string,
	 *     version: string,
	 *     settings_url: string,
	 *     requests: int,
	 *     tokens: int,
	 *     status: string,
	 *     status_tone: string,
	 *     active: bool
	 * }>
	 */
	public static function ecosystem_integrations(): array {
		$by_caller = [];
		if ( class_exists( UsageTracker::class ) ) {
			$ctx_stats = UsageTracker::get_context_stats();
			foreach ( $ctx_stats as $ctx_key => $row ) {
				$caller = (string) ( $row['caller_plugin'] ?? '' );
				if ( '' === $caller ) {
					$caller = (string) $ctx_key;
				}
				if ( '' === $caller ) {
					continue;
				}
				if ( ! isset( $by_caller[ $caller ] ) ) {
					$by_caller[ $caller ] = [
						'requests' => 0,
						'tokens'   => 0,
					];
				}
				$by_caller[ $caller ]['requests'] += (int) ( $row['requests'] ?? 0 );
				$by_caller[ $caller ]['tokens']   += (int) ( $row['input_tokens'] ?? 0 ) + (int) ( $row['output_tokens'] ?? 0 );
			}
		}

		$menu_url = static function ( string $slug ): string {
			if ( class_exists( 'Wenpai_Admin_Menu', false ) ) {
				return (string) \Wenpai_Admin_Menu::url( $slug );
			}
			return '';
		};

		$items = [];

		// 1. 文派叶子（WPCY.COM）.
		if ( self::is_companion_active(
			[ 'wp-china-yes/wp-china-yes.php' ],
			[ 'WPCY_VERSION', 'WP_CHINA_YES_VERSION' ],
			[ 'WenPai\\ChinaYes\\Plugin', 'WP_China_Yes' ]
		) ) {
			$wpcy_ver              = defined( 'WPCY_VERSION' )
				? (string) constant( 'WPCY_VERSION' )
				: ( defined( 'WP_CHINA_YES_VERSION' ) ? (string) constant( 'WP_CHINA_YES_VERSION' ) : '' );
			$wpcy_stats            = $by_caller['wp-china-yes'] ?? ( $by_caller['wpcy'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			] );
			$items['wp-china-yes'] = [
				'slug'         => 'wp-china-yes',
				'name'         => __( '文派叶子（WPCY.COM）', 'wpmind' ),
				'desc'         => __( '共享站点通行证、服务健康汇总与官方算力托管通道。', 'wpmind' ),
				'feature'      => __( '生态中枢 / 积分托管', 'wpmind' ),
				'icon'         => 'wpcy',
				'version'      => $wpcy_ver,
				'settings_url' => $menu_url( 'wpcy' ),
				'requests'     => (int) $wpcy_stats['requests'],
				'tokens'       => (int) $wpcy_stats['tokens'],
				'status'       => __( '已联动', 'wpmind' ),
				'status_tone'  => 'ok',
				'active'       => true,
			];
		}

		// 2. 文派小蜜蜂（WPBee）.
		if ( self::is_wpbee_active() ) {
			$wpbee_ver      = defined( 'WPBEE_VERSION' )
				? (string) constant( 'WPBEE_VERSION' )
				: ( defined( 'WPBEE_CONNECT_VERSION' ) ? (string) constant( 'WPBEE_CONNECT_VERSION' ) : '' );
			$wpbee_external = self::is_wpbee_external_enabled();
			$wpbee_stats    = $by_caller['wpbee'] ?? ( $by_caller['wpbee-connect'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			] );
			$items['wpbee'] = [
				'slug'         => 'wpbee',
				'name'         => __( '文派小蜜蜂（WPBee）', 'wpmind' ),
				'desc'         => $wpbee_external
					? __( '外部 AI 客户端可通过 MCP 安全调用站点、WooCommerce 与心思治理能力。', 'wpmind' )
					: __( '已安装文派小蜜蜂，请在小蜜蜂设置中开启外部 MCP 工具接入。', 'wpmind' ),
				'feature'      => __( 'MCP 远程运维', 'wpmind' ),
				'icon'         => 'server',
				'version'      => $wpbee_ver,
				'settings_url' => self::wpbee_settings_url(),
				'requests'     => (int) $wpbee_stats['requests'],
				'tokens'       => (int) $wpbee_stats['tokens'],
				'status'       => $wpbee_external
					? __( '已联动 · 4 项治理能力', 'wpmind' )
					: __( '外部工具未开启', 'wpmind' ),
				'status_tone'  => $wpbee_external ? 'ok' : 'warn',
				'active'       => true,
			];
		}

		// 3. 笔笙编辑器（Bisheng，兼容旧版 bisheng-html）.
		$bisheng_modern = self::is_companion_active(
			[ 'bisheng/bisheng.php' ],
			[ 'BISHENG_VERSION' ],
			[ 'Bisheng_Settings', 'Bisheng_AI' ]
		);
		$bisheng_legacy = self::is_companion_active(
			[ 'bisheng-html/bisheng-html.php' ],
			[ 'BISHENG_HTML_VERSION' ],
			[ 'BishengHtml_Settings', 'BishengHtml_AI' ]
		);
		if ( $bisheng_modern || $bisheng_legacy ) {
			$bh_cb            = class_exists( 'Bisheng_AI', false ) ? [ 'Bisheng_AI', 'wpmind_available' ] : [ 'BishengHtml_AI', 'wpmind_available' ];
			$bh_ready         = is_callable( $bh_cb )
				? (bool) call_user_func( $bh_cb )
				: ( function_exists( 'wpmind_is_available' ) && wpmind_is_available() );
			$bh_req           = (int) ( $by_caller['bisheng']['requests'] ?? 0 ) + (int) ( $by_caller['bisheng-html']['requests'] ?? 0 );
			$bh_tok           = (int) ( $by_caller['bisheng']['tokens'] ?? 0 ) + (int) ( $by_caller['bisheng-html']['tokens'] ?? 0 );
			$bh_ver           = defined( 'BISHENG_VERSION' )
				? (string) constant( 'BISHENG_VERSION' )
				: ( defined( 'BISHENG_HTML_VERSION' ) ? (string) constant( 'BISHENG_HTML_VERSION' ) : '' );
			$bh_slug          = $bisheng_modern ? 'bisheng' : 'bisheng-html';
			$bh_ok            = $bh_ready || $bh_req > 0;
			$items['bisheng'] = [
				'slug'         => 'bisheng',
				'name'         => __( '笔笙编辑器（Bisheng）', 'wpmind' ),
				'desc'         => __( '前台对话改稿与页面代码生成已接入文派心思公共接口。', 'wpmind' ),
				'feature'      => __( 'AI 页面生成', 'wpmind' ),
				'icon'         => 'bisheng',
				'version'      => $bh_ver,
				'settings_url' => $menu_url( $bh_slug ),
				'requests'     => $bh_req,
				'tokens'       => $bh_tok,
				'status'       => $bh_ok ? __( '已联动', 'wpmind' ) : __( '待配置模型', 'wpmind' ),
				'status_tone'  => $bh_ok ? 'ok' : 'warn',
				'active'       => true,
			];
		}

		// 3. 文派别名（WPSlug）.
		if ( self::is_companion_active(
			[ 'wpslug/wpslug.php' ],
			[ 'WPSLUG_VERSION' ],
			[ 'WPSlug_Settings', 'WPSlug' ]
		) ) {
			$opts      = get_option( 'wpslug_options', [] );
			$opts      = is_array( $opts ) ? $opts : [];
			$mode      = (string) ( $opts['conversion_mode'] ?? 'pinyin' );
			$service   = (string) ( $opts['translation_service'] ?? 'none' );
			$pt_modes  = is_array( $opts['post_type_modes'] ?? null ) ? $opts['post_type_modes'] : [];
			$features  = [];
			$ai_modes  = [ 'semantic_pinyin', 'seo_slug', 'ai' ];
			$has_pt_ai = false;
			foreach ( $pt_modes as $pt_mode ) {
				if ( in_array( (string) $pt_mode, $ai_modes, true ) ) {
					$has_pt_ai = true;
					break;
				}
			}
			if ( in_array( $mode, $ai_modes, true ) || $has_pt_ai ) {
				$features[] = __( '语义拼音', 'wpmind' );
			}
			if ( 'wpmind' === $service ) {
				$features[] = __( 'AI 翻译', 'wpmind' );
			}
			$slug_stats      = $by_caller['wpslug'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$slug_ok         = ! empty( $features ) || $slug_stats['requests'] > 0;
			$items['wpslug'] = [
				'slug'         => 'wpslug',
				'name'         => __( '文派别名（WPSlug）', 'wpmind' ),
				'desc'         => $slug_ok
					? __( '文章、分类与媒体别名转换已接入文派心思，复用站点路由与预算。', 'wpmind' )
					: __( '已安装文派别名，开启语义拼音或 AI 翻译后自动接入文派心思。', 'wpmind' ),
				'feature'      => ! empty( $features ) ? implode( ' / ', $features ) : __( 'AI 别名转换', 'wpmind' ),
				'icon'         => 'globe',
				'version'      => defined( 'WPSLUG_VERSION' ) ? (string) constant( 'WPSLUG_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpslug' ),
				'requests'     => (int) $slug_stats['requests'],
				'tokens'       => (int) $slug_stats['tokens'],
				'status'       => $slug_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $slug_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 4. 文派文档（WPDocs）.
		if ( self::is_companion_active(
			[ 'wpdocs/wpdocs.php' ],
			[ 'WPDOCS_VERSION' ],
			[ 'WPDocs\\Plugin' ]
		) ) {
			$docs_wired      = ( function_exists( 'has_filter' ) && ( false !== has_filter( 'wpmind_llms_txt_sections' ) || false !== has_filter( 'wpmind_raw_markdown_for_post' ) ) );
			$docs_stats      = $by_caller['wpdocs'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$docs_ok         = $docs_wired || $docs_stats['requests'] > 0;
			$items['wpdocs'] = [
				'slug'         => 'wpdocs',
				'name'         => __( '文派文档（WPDocs）', 'wpmind' ),
				'desc'         => $docs_ok
					? __( '文档库已联动文派心思 GEO（llms.txt / Markdown Feed）与 AI 能力。', 'wpmind' )
					: __( '已安装文派文档，开启文档 AI 或 GEO 联动后将复用当前站点路由。', 'wpmind' ),
				'feature'      => __( 'GEO / 文档 AI', 'wpmind' ),
				'icon'         => 'doc',
				'version'      => defined( 'WPDOCS_VERSION' ) ? (string) constant( 'WPDOCS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpdocs' ),
				'requests'     => (int) $docs_stats['requests'],
				'tokens'       => (int) $docs_stats['tokens'],
				'status'       => $docs_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $docs_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 5. 文派智储（WPSSS）.
		if ( self::is_companion_active(
			[ 'wpsss/wpsss.php' ],
			[ 'WPSSS_VERSION' ],
			[ 'WPSSS', 'WPSSS\\Plugin' ]
		) ) {
			$sss_wired      = function_exists( 'has_filter' ) && false !== has_filter( 'wpsss_ci_audit_text' );
			$sss_stats      = $by_caller['wpsss'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$sss_ok         = $sss_wired || $sss_stats['requests'] > 0;
			$items['wpsss'] = [
				'slug'         => 'wpsss',
				'name'         => __( '文派智储（WPSSS）', 'wpmind' ),
				'desc'         => $sss_ok
					? __( '云端媒体与内容安全审核已联动文派心思。', 'wpmind' )
					: __( '已安装文派智储，开启内容安全审核或媒体 AI 后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '内容审核 / 媒体 AI', 'wpmind' ),
				'icon'         => 'cloud',
				'version'      => defined( 'WPSSS_VERSION' ) ? (string) constant( 'WPSSS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpsss' ),
				'requests'     => (int) $sss_stats['requests'],
				'tokens'       => (int) $sss_stats['tokens'],
				'status'       => $sss_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $sss_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 6. 文派备案（WPICP）.
		if ( self::is_companion_active(
			[ 'wpicp/wpicp.php' ],
			[ 'WPICP_VERSION' ],
			[ 'WPICP', 'WPICP\\Plugin' ]
		) ) {
			$icp_opts       = get_option( 'wpicp_settings', [] );
			$icp_opts       = is_array( $icp_opts ) ? $icp_opts : [];
			$icp_ai         = ! empty( $icp_opts['ai_review_enabled'] ) || 'wpmind' === (string) ( $icp_opts['ai_engine'] ?? '' );
			$icp_stats      = $by_caller['wpicp'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$icp_ok         = $icp_ai || $icp_stats['requests'] > 0;
			$items['wpicp'] = [
				'slug'         => 'wpicp',
				'name'         => __( '文派备案（WPICP）', 'wpmind' ),
				'desc'         => $icp_ok
					? __( '广告法极限词与合规复核已启用文派心思语义判定。', 'wpmind' )
					: __( '已安装文派备案，开启合规语义复核后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '合规语义复核', 'wpmind' ),
				'icon'         => 'shield-check',
				'version'      => defined( 'WPICP_VERSION' ) ? (string) constant( 'WPICP_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpicp' ),
				'requests'     => (int) $icp_stats['requests'],
				'tokens'       => (int) $icp_stats['tokens'],
				'status'       => $icp_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $icp_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 7. 文派评论（WPComments）.
		if ( self::is_companion_active(
			[ 'wpcomments/wpcomments.php' ],
			[ 'WPCOMMENTS_VERSION' ],
			[ 'WPComments', 'WPComments\\Plugin' ]
		) ) {
			$cmt_opts            = get_option( 'wpcomments_options', [] );
			$cmt_opts            = is_array( $cmt_opts ) ? $cmt_opts : [];
			$cmt_stats           = $by_caller['wpcomments'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$cmt_ok              = ! empty( $cmt_opts['ai_enabled'] ) || $cmt_stats['requests'] > 0;
			$items['wpcomments'] = [
				'slug'         => 'wpcomments',
				'name'         => __( '文派评论（WPComments）', 'wpmind' ),
				'desc'         => $cmt_ok
					? __( '评论辅助回复与内容过滤已接入文派心思。', 'wpmind' )
					: __( '已安装文派评论，开启评论 AI 辅助后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '评论 AI 辅助', 'wpmind' ),
				'icon'         => 'feedback',
				'version'      => defined( 'WPCOMMENTS_VERSION' ) ? (string) constant( 'WPCOMMENTS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpcomments' ),
				'requests'     => (int) $cmt_stats['requests'],
				'tokens'       => (int) $cmt_stats['tokens'],
				'status'       => $cmt_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $cmt_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wpmind_ecosystem_integrations', array_values( $items ), $by_caller );
			if ( is_array( $filtered ) ) {
				$items = $filtered;
			}
		}

		$normalized = [];
		foreach ( $items as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['active'] ) || empty( $entry['name'] ) ) {
				continue;
			}
			$slug        = sanitize_key( (string) ( $entry['slug'] ?? '' ) );
			$caller_stat = '' !== $slug && isset( $by_caller[ $slug ] ) ? $by_caller[ $slug ] : [
				'requests' => 0,
				'tokens'   => 0,
			];
			$tone        = (string) ( $entry['status_tone'] ?? 'ok' );
			if ( ! in_array( $tone, [ 'ok', 'warn', 'bad', 'mute' ], true ) ) {
				$tone = 'ok';
			}
			$status       = isset( $entry['status'] ) && '' !== (string) $entry['status']
				? (string) $entry['status']
				: __( '已联动', 'wpmind' );
			$normalized[] = [
				'slug'         => $slug,
				'name'         => (string) $entry['name'],
				'desc'         => (string) ( $entry['desc'] ?? '' ),
				'feature'      => (string) ( $entry['feature'] ?? '' ),
				'icon'         => (string) ( $entry['icon'] ?? 'plug' ),
				'version'      => (string) ( $entry['version'] ?? '' ),
				'settings_url' => (string) ( $entry['settings_url'] ?? '' ),
				'requests'     => isset( $entry['requests'] ) ? (int) $entry['requests'] : (int) $caller_stat['requests'],
				'tokens'       => isset( $entry['tokens'] ) ? (int) $entry['tokens'] : (int) $caller_stat['tokens'],
				'status'       => $status,
				'status_tone'  => $tone,
				'active'       => true,
			];
		}

		return $normalized;
	}

	/**
	 * Multi-signal active plugin check (constants, classes, is_plugin_active, active_plugins, multisite).
	 *
	 * @param array<int, string> $plugin_files Plugin basenames like `bisheng/bisheng.php`.
	 * @param array<int, string> $constants    Version or feature constants.
	 * @param array<int, string> $classes      Class names to check without autoloading.
	 * @return bool
	 */
	private static function is_companion_active( array $plugin_files, array $constants = [], array $classes = [] ): bool {
		foreach ( $constants as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}

		foreach ( $classes as $class_name ) {
			if ( class_exists( $class_name, false ) ) {
				return true;
			}
		}

		if ( empty( $plugin_files ) ) {
			return false;
		}

		if ( function_exists( 'is_plugin_active' ) ) {
			foreach ( $plugin_files as $plugin_file ) {
				if ( is_plugin_active( $plugin_file ) ) {
					return true;
				}
			}
		}

		$active = function_exists( 'get_option' ) ? get_option( 'active_plugins', [] ) : [];
		if ( is_array( $active ) ) {
			foreach ( $plugin_files as $plugin_file ) {
				if ( in_array( $plugin_file, $active, true ) ) {
					return true;
				}
			}
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$network = get_site_option( 'active_sitewide_plugins', [] );
			if ( is_array( $network ) ) {
				foreach ( $plugin_files as $plugin_file ) {
					if ( array_key_exists( $plugin_file, $network ) ) {
						return true;
					}
				}
			}
		}

		return false;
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

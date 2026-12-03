<?php
/**
 * SuiteIntegration service status, quota item builder, and cloud lock helpers.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Admin\Suite;

use WPMind\Admin\AdminPage;
use WPMind\Failover\FailoverManager;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\UsageTracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait SuiteQuotaTrait {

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
					(string) ( $cloud['unit_label'] ?? __( '心思点数', 'wpmind' ) )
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
			$unit    = (string) ( $cloud['unit_label'] ?? __( '心思点数', 'wpmind' ) );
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
					? __( '首次请求后自动同步心思点数余额', 'wpmind' )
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
	 * Safely read WenpaiCloud status with class/method guards.
	 *
	 * @return array<string, mixed>
	 */
	public static function cloud_status(): array {
		$defaults = [
			'enabled'             => get_option( 'wpmind_cloud_enabled', '0' ) === '1',
			'mode'                => (string) get_option( 'wpmind_cloud_mode', 'primary' ),
			'bound'               => false,
			'binding_source'      => 'none',
			'managed_by_suite'    => false,
			'site_uuid'           => '',
			'token_fingerprint'   => '',
			'credits_balance'     => null,
			'credits_used_month'  => 0,
			'credits_limit_month' => null,
			'starter_credits'     => 500,
			'unit_label'          => __( '心思点数', 'wpmind' ),
			'base_url'            => 'https://mind-api.wenpai.net/v1',
			'bind_url'            => 'https://wenpai.net/connect/mind',
			'topup_url'           => 'https://wenpai.net/mind-credits',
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

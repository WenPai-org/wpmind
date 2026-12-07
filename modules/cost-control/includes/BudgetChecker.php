<?php
/**
 * Budget Checker - 预算检查器（含 Multisite 全网总上限 + 当前子站上限双层拦截）。
 *
 * @package WPMind\Modules\CostControl
 * @since 1.0.0
 */

declare(strict_types=1);

namespace WPMind\Modules\CostControl;

use WPMind\Multisite\NetworkLedger;
use WPMind\Multisite\NetworkPool;

require_once __DIR__ . '/BudgetCheckerHelpersTrait.php';

/**
 * Evaluates local site budgets and Multisite dual-layer network/subsite quotas.
 */
class BudgetChecker {

	use BudgetCheckerHelpersTrait;

	/**
	 * 检查结果常量。
	 */
	public const STATUS_OK       = 'ok';
	public const STATUS_WARNING  = 'warning';
	public const STATUS_EXCEEDED = 'exceeded';

	/**
	 * 单例实例。
	 *
	 * @var BudgetChecker|null
	 */
	private static ?BudgetChecker $instance = null;

	/**
	 * 告警状态缓存键。
	 */
	protected const ALERT_TRANSIENT_KEY = 'wpmind_budget_alerts_sent';

	/**
	 * 获取单例实例。
	 *
	 * @return BudgetChecker
	 */
	public static function instance(): BudgetChecker {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 私有构造函数。
	 */
	private function __construct() {}

	/**
	 * 检查全局预算状态。
	 *
	 * @return array<string, mixed>
	 */
	public function check_global_budget(): array {
		$manager = BudgetManager::instance();

		if ( ! $manager->is_enabled() || ! $manager->has_any_limits() ) {
			return [
				'status'  => self::STATUS_OK,
				'details' => [],
			];
		}

		$global    = $manager->get_global_budget();
		$threshold = $manager->get_alert_threshold();
		$today     = UsageTracker::get_today_stats();
		$month     = UsageTracker::get_month_stats();

		$details = [];
		$status  = self::STATUS_OK;

		if ( ( $global['daily_limit_usd'] ?? 0 ) > 0 ) {
			$result               = $this->check_limit( (float) ( $today['cost_usd'] ?? 0 ), (float) $global['daily_limit_usd'], $threshold, 'daily_usd' );
			$details['daily_usd'] = $result;
			$status               = $this->merge_status( $status, $result['status'] );
		}

		if ( ( $global['daily_limit_cny'] ?? 0 ) > 0 ) {
			$result               = $this->check_limit( (float) ( $today['cost_cny'] ?? 0 ), (float) $global['daily_limit_cny'], $threshold, 'daily_cny' );
			$details['daily_cny'] = $result;
			$status               = $this->merge_status( $status, $result['status'] );
		}

		if ( ( $global['monthly_limit_usd'] ?? 0 ) > 0 ) {
			$result                 = $this->check_limit( (float) ( $month['cost_usd'] ?? 0 ), (float) $global['monthly_limit_usd'], $threshold, 'monthly_usd' );
			$details['monthly_usd'] = $result;
			$status                 = $this->merge_status( $status, $result['status'] );
		}

		if ( ( $global['monthly_limit_cny'] ?? 0 ) > 0 ) {
			$result                 = $this->check_limit( (float) ( $month['cost_cny'] ?? 0 ), (float) $global['monthly_limit_cny'], $threshold, 'monthly_cny' );
			$details['monthly_cny'] = $result;
			$status                 = $this->merge_status( $status, $result['status'] );
		}

		return [
			'status'  => $status,
			'details' => $details,
		];
	}

	/**
	 * 检查单个服务商预算状态。
	 *
	 * @param string $provider 服务商 ID.
	 * @return array<string, mixed>
	 */
	public function check_provider_budget( string $provider ): array {
		$manager = BudgetManager::instance();

		if ( ! $manager->is_enabled() ) {
			return [
				'status'  => self::STATUS_OK,
				'details' => [],
			];
		}

		$provider_budget = $manager->get_provider_budget( $provider );
		if ( ! $provider_budget ) {
			return [
				'status'  => self::STATUS_OK,
				'details' => [],
			];
		}

		$threshold      = $manager->get_alert_threshold();
		$stats          = UsageTracker::get_stats();
		$provider_stats = $stats['providers'][ $provider ] ?? null;

		if ( ! $provider_stats ) {
			return [
				'status'  => self::STATUS_OK,
				'details' => [],
			];
		}

		$details  = [];
		$status   = self::STATUS_OK;
		$currency = UsageTracker::get_currency( $provider );

		if ( ! empty( $provider_budget['daily_limit'] ) && $provider_budget['daily_limit'] > 0 ) {
			$today_cost       = $this->get_provider_today_cost( $provider );
			$result           = $this->check_limit( $today_cost, (float) $provider_budget['daily_limit'], $threshold, "provider_{$provider}_daily" );
			$details['daily'] = $result;
			$status           = $this->merge_status( $status, $result['status'] );
		}

		if ( ! empty( $provider_budget['monthly_limit'] ) && $provider_budget['monthly_limit'] > 0 ) {
			$month_cost         = $this->get_provider_month_cost( $provider );
			$result             = $this->check_limit( $month_cost, (float) $provider_budget['monthly_limit'], $threshold, "provider_{$provider}_monthly" );
			$details['monthly'] = $result;
			$status             = $this->merge_status( $status, $result['status'] );
		}

		return [
			'status'   => $status,
			'details'  => $details,
			'currency' => $currency,
		];
	}

	/**
	 * 检查是否允许发起请求。
	 *
	 * 多站点模式下优先执行「全网总月度上限 + 当前 blog_id 子站月度上限」双层拦截，
	 * 超额时按网络/子站策略执行硬阻断 (disable)、自动降级 (downgrade) 或仅告警 (alert)。
	 *
	 * @param string|null $provider 服务商 ID（可选）.
	 * @param string      $context  调用上下文（可选）.
	 * @return array{allowed: bool, mode: string, reason: ?string, fallback_model: ?string, status: array<string, mixed>}
	 */
	public function can_make_request( ?string $provider = '', string $context = '' ): array {
		$provider           = (string) ( $provider ?? '' );
		$ms_downgrade_reply = null;
		$ms_alert_reply     = null;

		if ( class_exists( NetworkPool::class ) && NetworkPool::is_multisite_enabled() ) {
			$ms_quota = NetworkLedger::evaluate_multisite_quota();
			if ( ! empty( $ms_quota['exceeded'] ) ) {
				$ms_mode   = (string) ( $ms_quota['mode'] ?? BudgetManager::MODE_DISABLE );
				$ms_reason = is_string( $ms_quota['reason'] ?? null ) ? $ms_quota['reason'] : __( '已超出多站点月度配额上限', 'wpmind' );

				if ( BudgetManager::MODE_DISABLE === $ms_mode ) {
					return [
						'allowed'        => false,
						'mode'           => $ms_mode,
						'reason'         => $ms_reason,
						'fallback_model' => null,
						'status'         => $ms_quota,
					];
				}

				if ( BudgetManager::MODE_DOWNGRADE === $ms_mode ) {
					$ms_downgrade_reply = [
						'allowed'        => true,
						'mode'           => $ms_mode,
						'reason'         => $ms_reason,
						'fallback_model' => $this->resolve_fallback_model( $provider, $context ),
						'status'         => $ms_quota,
					];
				} else {
					$ms_alert_reply = [
						'allowed'        => true,
						'mode'           => $ms_mode,
						'reason'         => $ms_reason,
						'fallback_model' => null,
						'status'         => $ms_quota,
					];
				}
			}
		}

		$manager = BudgetManager::instance();
		$mode    = $manager->get_enforcement_mode();

		if ( ! $manager->is_enabled() ) {
			if ( null !== $ms_downgrade_reply ) {
				return $ms_downgrade_reply;
			}
			if ( null !== $ms_alert_reply ) {
				return $ms_alert_reply;
			}
			return [
				'allowed'        => true,
				'mode'           => $mode,
				'reason'         => null,
				'fallback_model' => null,
				'status'         => [],
			];
		}

		$global_check   = $this->check_global_budget();
		$exceeded       = ( self::STATUS_EXCEEDED === $global_check['status'] );
		$exceeded_scope = $global_check;
		$reason         = $exceeded ? __( '已超出全局预算限额', 'wpmind' ) : null;

		if ( ! $exceeded && '' !== $provider ) {
			$provider_check = $this->check_provider_budget( $provider );
			if ( self::STATUS_EXCEEDED === $provider_check['status'] ) {
				$exceeded       = true;
				$exceeded_scope = $provider_check;
				/* translators: %s: provider ID */
				$reason = sprintf( __( '已超出 %s 的预算限额', 'wpmind' ), $provider );
			}
		}

		if ( ! $exceeded ) {
			if ( null !== $ms_downgrade_reply ) {
				return $ms_downgrade_reply;
			}
			if ( null !== $ms_alert_reply ) {
				return $ms_alert_reply;
			}
			return [
				'allowed'        => true,
				'mode'           => $mode,
				'reason'         => null,
				'fallback_model' => null,
				'status'         => $global_check,
			];
		}

		if ( BudgetManager::MODE_DISABLE === $mode ) {
			return [
				'allowed'        => false,
				'mode'           => $mode,
				'reason'         => $reason,
				'fallback_model' => null,
				'status'         => $exceeded_scope,
			];
		}

		if ( BudgetManager::MODE_DOWNGRADE === $mode ) {
			return [
				'allowed'        => true,
				'mode'           => $mode,
				'reason'         => $reason,
				'fallback_model' => $this->resolve_fallback_model( $provider, $context ),
				'status'         => $exceeded_scope,
			];
		}

		if ( class_exists( BudgetAlert::class ) ) {
			BudgetAlert::instance()->check_and_alert();
		}

		return [
			'allowed'        => true,
			'mode'           => $mode,
			'reason'         => $reason,
			'fallback_model' => null,
			'status'         => $exceeded_scope,
		];
	}

	/**
	 * 获取所有服务商的预算状态。
	 *
	 * @return array<string, mixed>
	 */
	public function get_all_provider_status(): array {
		$manager  = BudgetManager::instance();
		$settings = $manager->get_settings();
		$result   = [];

		foreach ( array_keys( $settings['providers'] ?? [] ) as $provider ) {
			$result[ (string) $provider ] = $this->check_provider_budget( (string) $provider );
		}

		return $result;
	}

	/**
	 * 获取预算摘要（用于 UI 与治理工具显示）。
	 *
	 * @return array<string, mixed>
	 */
	public function get_summary(): array {
		$manager  = BudgetManager::instance();
		$ms_quota = ( class_exists( NetworkPool::class ) && NetworkPool::is_multisite_enabled() )
			? NetworkLedger::evaluate_multisite_quota()
			: null;

		if ( ! $manager->is_enabled() ) {
			$out = [
				'enabled'   => false,
				'global'    => null,
				'providers' => [],
			];
			if ( is_array( $ms_quota ) && ! empty( $ms_quota['active'] ) ) {
				$out['multisite'] = $ms_quota;
			}
			return $out;
		}

		$global        = $this->check_global_budget();
		$providers     = $this->get_all_provider_status();
		$global_budget = $manager->get_global_budget();
		$today         = UsageTracker::get_today_stats();
		$month         = UsageTracker::get_month_stats();
		$percentages   = [];

		if ( ( $global_budget['daily_limit_usd'] ?? 0 ) > 0 ) {
			$percentages['daily_usd'] = min( 100, round( ( ( $today['cost_usd'] ?? 0 ) / $global_budget['daily_limit_usd'] ) * 100, 1 ) );
		}
		if ( ( $global_budget['daily_limit_cny'] ?? 0 ) > 0 ) {
			$percentages['daily_cny'] = min( 100, round( ( ( $today['cost_cny'] ?? 0 ) / $global_budget['daily_limit_cny'] ) * 100, 1 ) );
		}
		if ( ( $global_budget['monthly_limit_usd'] ?? 0 ) > 0 ) {
			$percentages['monthly_usd'] = min( 100, round( ( ( $month['cost_usd'] ?? 0 ) / $global_budget['monthly_limit_usd'] ) * 100, 1 ) );
		}
		if ( ( $global_budget['monthly_limit_cny'] ?? 0 ) > 0 ) {
			$percentages['monthly_cny'] = min( 100, round( ( ( $month['cost_cny'] ?? 0 ) / $global_budget['monthly_limit_cny'] ) * 100, 1 ) );
		}

		$summary = [
			'enabled'     => true,
			'global'      => $global,
			'providers'   => $providers,
			'percentages' => $percentages,
			'threshold'   => $manager->get_alert_threshold(),
			'mode'        => $manager->get_enforcement_mode(),
		];

		if ( is_array( $ms_quota ) && ! empty( $ms_quota['active'] ) ) {
			$summary['multisite'] = $ms_quota;
		}

		return $summary;
	}
}

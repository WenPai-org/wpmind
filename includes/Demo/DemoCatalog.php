<?php
/**
 * Deterministic zero-PII fixture catalog for WPMind Demo Pack (DEMO-STD-2026-21).
 *
 * Supplies realistic Chinese-station synthetic AI usage stats, quota settings,
 * routing config, and multisite fixtures with ZERO real API keys and ZERO PII.
 *
 * @package WPMind\Demo
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Demo;

use WPMind\Multisite\MultisiteStore;
use WPMind\Multisite\NetworkPool;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds tracked option lists and deterministic state fixture payloads.
 */
final class DemoCatalog {

	/**
	 * Site options tracked in pre-demo backup snapshot (never stores secret keys).
	 *
	 * @return list<string>
	 */
	public static function tracked_site_options(): array {
		return [
			'wpmind_usage_stats',
			'wpmind_usage_history',
			'wpmind_budget_settings',
			'wpmind_routing_settings',
			'wpmind_default_provider',
			'wpmind_request_timeout',
			'wpmind_cloud_enabled',
			'wpmind_cloud_mode',
			'wpmind_exact_cache_enabled',
			'wpmind_exact_cache_default_ttl',
			'wpmind_exact_cache_stats',
			'wpmind_telemetry_opt_in',
			MultisiteStore::STORE_OPTION,
		];
	}

	/**
	 * Network site options tracked in pre-demo backup snapshot.
	 *
	 * @return list<string>
	 */
	public static function tracked_network_options(): array {
		return [
			NetworkPool::POLICY_OPTION,
			MultisiteStore::STORE_OPTION,
			'wenpai_core_hide_subsite_menu_wpmind',
		];
	}

	/**
	 * Return deterministic zero-PII fixture definition for a given state.
	 *
	 * @param string $state One of: empty, demo, error, multisite.
	 * @return array<string, mixed>
	 */
	public static function fixture_for_state( string $state ): array {
		$today = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		$month = function_exists( 'wp_date' ) ? wp_date( 'Y-m' ) : gmdate( 'Y-m' );
		$now   = time();

		$presets = [
			'empty'     => [ 0.0, 0, false, 0.0, 'alert', 'balanced', '', 60, 'primary', 900, 0, 0, '', '' ],
			'error'     => [ 188.40, 2940, true, 200.0, 'downgrade', 'performance', 'deepseek', 30, 'fallback', 600, 312, 198, 'warn', __( '演示故障态：主力模型通道因连续报错暂停并自动降级，月度预算已达 94%（纯本地合成数据，无外部请求）。', 'wpmind' ) ],
			'multisite' => [ 64.20, 1860, true, 300.0, 'downgrade', 'balanced', 'deepseek', 45, 'primary', 900, 840, 210, '', '' ],
			'demo'      => [ 38.40, 1420, true, 200.0, 'alert', 'economic', 'deepseek', 60, 'primary', 900, 612, 188, '', '' ],
		];
		$key     = isset( $presets[ $state ] ) ? $state : 'demo';
		$p       = $presets[ $key ];
		$history = $p[1] > 0 ? self::synthetic_history( $now ) : [];

		$fixture = [
			'site' => [
				'wpmind_usage_stats'             => self::usage_stats( $today, $month, $now, (float) $p[0], (int) $p[1] ),
				'wpmind_usage_history'           => $history,
				'wpmind_budget_settings'         => self::budget_payload( (bool) $p[2], (float) $p[3], (string) $p[4] ),
				'wpmind_routing_settings'        => [ 'strategy' => (string) $p[5] ],
				'wpmind_default_provider'        => (string) $p[6],
				'wpmind_request_timeout'         => (int) $p[7],
				'wpmind_cloud_enabled'           => '0',
				'wpmind_cloud_mode'              => (string) $p[8],
				'wpmind_exact_cache_enabled'     => '1',
				'wpmind_exact_cache_default_ttl' => (int) $p[9],
				'wpmind_exact_cache_stats'       => [
					'hits'   => (int) $p[10],
					'misses' => (int) $p[11],
				],
			],
			'meta' => [
				'state'        => $key,
				'notice_level' => (string) $p[12],
				'notice_text'  => (string) $p[13],
			],
		];

		if ( 'multisite' === $key ) {
			$policy                                      = NetworkPool::get_policy_defaults();
			$policy['enabled']                           = true;
			$policy['allow_subsite_keys']                = true;
			$policy['send_subsite_header']               = true;
			$policy['network_monthly_limit_cny']         = 1000.0;
			$policy['default_subsite_monthly_limit_cny'] = 300.0;
			$policy['enforcement_mode']                  = 'downgrade';

			$fixture['network']         = array_merge(
				MultisiteStore::defaults(),
				[
					'wpmind_default_provider'         => 'deepseek',
					'wpmind_request_timeout'          => 45,
					'wpmind_routing_strategy'         => 'balanced',
					'wpmind_budget_enforcement_mode'  => 'downgrade',
					'wpmind_budget_monthly_limit_cny' => 300.0,
				]
			);
			$fixture['network_policy']  = $policy;
			$fixture['locked']          = [
				'wpmind_default_provider',
				'wpmind_request_timeout',
				'wpmind_routing_strategy',
				'wpmind_budget_enforcement_mode',
				'wpmind_budget_monthly_limit_cny',
			];
			$fixture['blog_2_override'] = [
				'wpmind_cloud_mode'              => 'fallback',
				'wpmind_exact_cache_default_ttl' => 1800,
			];
		}

		return $fixture;
	}

	/**
	 * Build UsageTracker stats payload (empty when $month_reqs <= 0, else synthetic Chinese-station stats).
	 *
	 * @param string $today      Current Y-m-d date.
	 * @param string $month      Current Y-m month.
	 * @param int    $timestamp  Current unix timestamp.
	 * @param float  $month_cny  Synthetic monthly CNY cost.
	 * @param int    $month_reqs Synthetic monthly request count.
	 * @return array<string, mixed>
	 */
	private static function usage_stats( string $today, string $month, int $timestamp, float $month_cny, int $month_reqs ): array {
		$bucket = static function ( int $in_tok, int $out_tok, float $cny, int $reqs, string $count_key = 'requests' ): array {
			return [
				'input_tokens'  => $in_tok,
				'output_tokens' => $out_tok,
				'cost_usd'      => 0.0,
				'cost_cny'      => $cny,
				'credits'       => 0,
				$count_key      => $reqs,
			];
		};

		if ( $month_reqs <= 0 ) {
			return [
				'providers'    => [],
				'daily'        => [],
				'monthly'      => [],
				'contexts'     => [],
				'total'        => $bucket( 0, 0, 0.0, 0 ),
				'last_updated' => $timestamp,
			];
		}

		$total = $bucket( 2718000, 926000, $month_cny, $month_reqs );
		return [
			'providers'    => [
				'deepseek' => $bucket( 1482000, 512000, round( $month_cny * 0.58, 4 ), (int) round( $month_reqs * 0.55 ), 'request_count' ),
				'qwen'     => $bucket( 824000, 276000, round( $month_cny * 0.27, 4 ), (int) round( $month_reqs * 0.30 ), 'request_count' ),
				'zhipu'    => $bucket( 412000, 138000, round( $month_cny * 0.15, 4 ), (int) round( $month_reqs * 0.15 ), 'request_count' ),
			],
			'daily'        => [ $today => $bucket( 142800, 48600, round( $month_cny * 0.05, 4 ), max( 12, (int) round( $month_reqs * 0.05 ) ) ) ],
			'monthly'      => [ $month => $total ],
			'contexts'     => [
				'wpslug_seo_slug' => $bucket( 860000, 210000, 0.0, (int) round( $month_reqs * 0.40 ) ),
				'bisheng_rewrite' => $bucket( 1120000, 480000, 0.0, (int) round( $month_reqs * 0.35 ) ),
				'wpicp_audit'     => $bucket( 738000, 236000, 0.0, (int) round( $month_reqs * 0.25 ) ),
			],
			'total'        => $total,
			'last_updated' => $timestamp,
		];
	}

	/**
	 * Build zero-PII synthetic recent call history entries.
	 *
	 * @param int $timestamp Current unix timestamp.
	 * @return list<array<string, mixed>>
	 */
	private static function synthetic_history( int $timestamp ): array {
		$row = static function ( string $provider, string $model, int $in_tok, int $out_tok, float $cost, int $latency, string $context, string $caller, int $ts ): array {
			return [
				'provider'      => $provider,
				'model'         => $model,
				'input_tokens'  => $in_tok,
				'output_tokens' => $out_tok,
				'cost'          => $cost,
				'latency_ms'    => $latency,
				'context'       => $context,
				'caller_plugin' => $caller,
				'payer'         => 'byok',
				'credits'       => 0,
				'timestamp'     => $ts,
			];
		};

		return [
			$row( 'deepseek', 'deepseek-chat', 1820, 640, 0.0042, 780, 'bisheng_rewrite', 'bisheng', $timestamp - 180 ),
			$row( 'qwen', 'qwen-plus', 420, 64, 0.0011, 420, 'wpslug_seo_slug', 'wpslug', $timestamp - 540 ),
			$row( 'zhipu', 'glm-4-air', 960, 280, 0.0019, 610, 'wpicp_audit', 'wpicp', $timestamp - 1200 ),
		];
	}

	/**
	 * Build deterministic BudgetManager settings payload (zero email PII).
	 *
	 * @param bool   $enabled   Whether budget guard is enabled.
	 * @param float  $limit_cny Monthly CNY limit.
	 * @param string $mode      Enforcement mode: alert|downgrade|disable.
	 * @return array<string, mixed>
	 */
	private static function budget_payload( bool $enabled, float $limit_cny, string $mode ): array {
		return [
			'enabled'          => $enabled,
			'global'           => [
				'daily_limit_usd'   => 0.0,
				'daily_limit_cny'   => $limit_cny > 0 ? round( $limit_cny / 15, 2 ) : 0.0,
				'monthly_limit_usd' => 0.0,
				'monthly_limit_cny' => $limit_cny,
				'alert_threshold'   => 80,
			],
			'enforcement_mode' => $mode,
			'providers'        => [],
			'notifications'    => [
				'admin_notice'  => true,
				'email_alert'   => false,
				'email_address' => '',
			],
		];
	}
}

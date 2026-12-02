<?php
/**
 * AjaxController usage, budget, analytics, routing, and config transfer endpoints trait.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Provider\Diagnostics;
use WPMind\Provider\ConfigTransfer;
use WPMind\Core\ModuleLoader;
use WPMind\Failover\FailoverManager;
use WPMind\Routing\IntelligentRouter;
use WPMind\Routing\RoutingContext;
use WPMind\Modules\CostControl\UsageTracker;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\BudgetChecker;
use WPMind\Modules\Analytics\AnalyticsManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AjaxOperationsTrait {

	/**
	 * AJAX 获取用量统计
	 *
	 * @since 1.6.0
	 */
	public function ajax_get_usage_stats(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$stats   = UsageTracker::get_stats();
		$today   = UsageTracker::get_today_stats();
		$month   = UsageTracker::get_month_stats();
		$history = UsageTracker::get_history( 20 );

		wp_send_json_success(
			[
				'stats'   => $stats,
				'today'   => $today,
				'month'   => $month,
				'history' => $history,
			]
		);
	}

	/**
	 * AJAX 保存预算设置
	 *
	 * @since 1.7.0
	 */
	public function ajax_save_budget_settings(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		// 检查 Cost Control 模块是否启用
		$module_loader = ModuleLoader::instance();
		if ( ! $module_loader->is_module_enabled( 'cost-control' ) ) {
			wp_send_json_error( [ 'message' => __( 'Cost Control 模块未启用', 'wpmind' ) ] );
		}

		// 解析 JSON 数据
		$json_input = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		$input      = json_decode( $json_input, true );

		if ( ! is_array( $input ) ) {
			wp_send_json_error( [ 'message' => __( '无效的数据格式', 'wpmind' ) ] );
		}

		// 构建设置数组
		$settings            = [];
		$settings['enabled'] = ! empty( $input['enabled'] );

		$settings['global'] = [
			'daily_limit_usd'   => (float) ( $input['global']['daily_limit_usd'] ?? 0 ),
			'daily_limit_cny'   => (float) ( $input['global']['daily_limit_cny'] ?? 0 ),
			'monthly_limit_usd' => (float) ( $input['global']['monthly_limit_usd'] ?? 0 ),
			'monthly_limit_cny' => (float) ( $input['global']['monthly_limit_cny'] ?? 0 ),
			'alert_threshold'   => (int) ( $input['global']['alert_threshold'] ?? 80 ),
		];

		$settings['enforcement_mode'] = sanitize_text_field( $input['enforcement_mode'] ?? 'alert' );

		$settings['notifications'] = [
			'admin_notice'  => ! empty( $input['notifications']['admin_notice'] ),
			'email_alert'   => ! empty( $input['notifications']['email_alert'] ),
			'email_address' => sanitize_email( $input['notifications']['email_address'] ?? '' ),
		];

		// 按服务商设置
		$settings['providers'] = [];
		if ( ! empty( $input['providers'] ) && is_array( $input['providers'] ) ) {
			foreach ( $input['providers'] as $provider => $limits ) {
				$provider                           = sanitize_key( $provider );
				$settings['providers'][ $provider ] = [
					'daily_limit'   => (float) ( $limits['daily_limit'] ?? 0 ),
					'monthly_limit' => (float) ( $limits['monthly_limit'] ?? 0 ),
				];
			}
		}

		$manager = BudgetManager::instance();
		$result  = $manager->save_settings( $settings );

		if ( $result ) {
			wp_send_json_success( [ 'message' => __( '预算设置已保存', 'wpmind' ) ] );
		} else {
			wp_send_json_error( [ 'message' => __( '保存失败', 'wpmind' ) ] );
		}
	}

	/**
	 * AJAX 获取预算状态
	 *
	 * @since 1.7.0
	 */
	public function ajax_get_budget_status(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		// 检查 Cost Control 模块是否启用
		$module_loader = ModuleLoader::instance();
		if ( ! $module_loader->is_module_enabled( 'cost-control' ) ) {
			wp_send_json_error( [ 'message' => __( 'Cost Control 模块未启用', 'wpmind' ) ] );
		}

		$checker = BudgetChecker::instance();
		$summary = $checker->get_summary();

		wp_send_json_success( $summary );
	}

	/**
	 * AJAX 获取分析数据
	 *
	 * @since 1.8.0
	 */
	public function ajax_get_analytics_data(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$range = isset( $_POST['range'] ) ? sanitize_text_field( $_POST['range'] ) : '7d';

		if ( ! class_exists( AnalyticsManager::class ) ) {
			wp_send_json_error( [ 'message' => __( 'Analytics 模块未启用', 'wpmind' ) ] );
		}

		$analytics = AnalyticsManager::instance();
		$data      = $analytics->get_analytics_data( $range );

		wp_send_json_success( $data );
	}

	/**
	 * AJAX 获取路由状态
	 *
	 * @since 1.9.0
	 */
	public function ajax_get_routing_status(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$router = IntelligentRouter::instance();
		$status = $router->get_status_summary();

		wp_send_json_success( $status );
	}

	/**
	 * AJAX 设置路由策略
	 *
	 * @since 1.9.0
	 */
	public function ajax_set_routing_strategy(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$strategy = sanitize_text_field( $_POST['strategy'] ?? '' );

		if ( empty( $strategy ) ) {
			wp_send_json_error( [ 'message' => __( '请选择路由策略', 'wpmind' ) ] );
		}

		$router = IntelligentRouter::instance();
		$result = $router->set_strategy( $strategy );

		if ( $result ) {
			wp_send_json_success(
				[
					'message'  => __( '路由策略已更新', 'wpmind' ),
					'strategy' => $strategy,
				]
			);
		} else {
			wp_send_json_error( [ 'message' => __( '无效的路由策略', 'wpmind' ) ] );
		}
	}

	/**
	 * AJAX 设置 Provider 优先级
	 *
	 * @since 2.3.0
	 */
	public function ajax_set_provider_priority(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$priority = isset( $_POST['priority'] ) ? array_map( 'sanitize_text_field', (array) $_POST['priority'] ) : [];
		$clear    = ! empty( $_POST['clear'] );

		$router = IntelligentRouter::instance();

		if ( $clear ) {
			$result  = $router->clear_manual_priority();
			$message = __( '已清除手动优先级设置', 'wpmind' );
		} else {
			$result  = $router->set_manual_priority( $priority );
			$message = __( 'Provider 优先级已更新', 'wpmind' );
		}

		if ( $result ) {
			// 刷新 FailoverManager
			FailoverManager::instance()->refresh();

			wp_send_json_success(
				[
					'message'  => $message,
					'priority' => $router->get_manual_priority(),
				]
			);
		} else {
			wp_send_json_error( [ 'message' => __( '保存失败', 'wpmind' ) ] );
		}
	}

	/**
	 * AJAX 路由请求（获取推荐 Provider）
	 *
	 * @since 1.9.0
	 */
	public function ajax_route_request(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$preferred     = sanitize_text_field( $_POST['preferred'] ?? '' );
		$excluded      = isset( $_POST['excluded'] ) ? array_slice( array_map( 'sanitize_text_field', (array) $_POST['excluded'] ), 0, 50 ) : [];
		$input_tokens  = absint( $_POST['input_tokens'] ?? 0 );
		$output_tokens = absint( $_POST['output_tokens'] ?? 0 );

		$context = RoutingContext::create()
			->with_preferred_provider( $preferred ?: null )
			->with_excluded_providers( $excluded )
			->with_estimated_tokens( $input_tokens, $output_tokens );

		$router        = IntelligentRouter::instance();
		$selected      = $router->route( $context );
		$failoverChain = $router->get_failover_chain( $context );
		$scores        = $router->get_provider_scores( $context );

		wp_send_json_success(
			[
				'selected'       => $selected,
				'failover_chain' => $failoverChain,
				'scores'         => $scores,
			]
		);
	}

	/**
	 * AJAX: export diagnostics JSON (redacted; no keys/fingerprints).
	 *
	 * @since 0.13.0
	 */
	public function ajax_export_diagnostics(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}
		$payload = Diagnostics::export();
		wp_send_json_success(
			[
				'filename' => 'wpmind-diagnostics-' . gmdate( 'Ymd-His' ) . '.json',
				'data'     => $payload,
			]
		);
	}

	/**
	 * AJAX: export provider config (no api_key / key_meta).
	 *
	 * @since 0.13.0
	 */
	public function ajax_export_provider_config(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}
		wp_send_json_success(
			[
				'filename' => 'wpmind-provider-config-' . gmdate( 'Ymd-His' ) . '.json',
				'data'     => ConfigTransfer::export(),
			]
		);
	}

	/**
	 * AJAX: import provider config. Default dry-run; confirm=1 writes and keeps local keys.
	 *
	 * @since 0.13.0
	 */
	public function ajax_import_provider_config(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$raw = wp_unslash( $_POST['config'] ?? '' );
		if ( is_array( $raw ) ) {
			$payload = $raw;
		} else {
			$decoded = json_decode( (string) $raw, true );
			if ( ! is_array( $decoded ) ) {
				wp_send_json_error( [ 'message' => __( '配置 JSON 无效', 'wpmind' ) ] );
			}
			$payload = $decoded;
		}

		$confirm = ! empty( $_POST['confirm'] ) && ( '1' === (string) $_POST['confirm'] || 'true' === (string) $_POST['confirm'] );
		$result  = ConfigTransfer::import( $payload, $confirm );
		if ( ! $result['ok'] ) {
			wp_send_json_error(
				[
					'message' => $result['message'],
					'errors'  => $result['errors'],
					'diff'    => $result['diff'],
				]
			);
		}
		wp_send_json_success(
			[
				'message' => $result['message'],
				'diff'    => $result['diff'],
				'applied' => $confirm,
			]
		);
	}
}

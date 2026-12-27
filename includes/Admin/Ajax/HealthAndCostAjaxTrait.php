<?php
/**
 * 图像连接测试、熔断器状态、用量统计与预算设置 AJAX 处理 Trait.
 *
 * @package WPMind\Admin\Ajax
 */

declare( strict_types=1 );

namespace WPMind\Admin\Ajax;

use WPMind\Core\ModuleLoader;
use WPMind\ErrorHandler;
use WPMind\Failover\FailoverManager;
use WPMind\Modules\Analytics\AnalyticsManager;
use WPMind\Modules\CostControl\BudgetChecker;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\UsageTracker;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\Secrets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 图像端点连通性测试、服务商健康状态、成本分析与预算管理接口.
 */
trait HealthAndCostAjaxTrait {

	/**
	 * AJAX 测试图像服务连接
	 *
	 * @since 2.4.0
	 */
	public function ajax_test_image_connection(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$provider   = sanitize_key( wp_unslash( (string) ( $_POST['provider'] ?? '' ) ) );
		$posted_key = trim( sanitize_text_field( wp_unslash( (string) ( $_POST['api_key'] ?? '' ) ) ) );
		$posted_url = trim( (string) wp_unslash( $_POST['custom_url'] ?? '' ) );

		if ( '' === $provider ) {
			wp_send_json_error( [ 'message' => __( '缺少服务标识', 'wpmind' ) ] );
		}

		// 获取已保存的图像端点配置，支持未保存新密钥提前测试连接并保持 B13 SSRF 防护.
		$image_endpoints = get_option( 'wpmind_image_endpoints', [] );
		$saved_config    = ( is_array( $image_endpoints ) && isset( $image_endpoints[ $provider ] ) && is_array( $image_endpoints[ $provider ] ) )
			? $image_endpoints[ $provider ]
			: [];
		$saved_key       = isset( $saved_config['api_key'] ) && is_string( $saved_config['api_key'] ) ? trim( $saved_config['api_key'] ) : '';
		$saved_url       = isset( $saved_config['custom_base_url'] ) && is_string( $saved_config['custom_base_url'] ) ? trim( $saved_config['custom_base_url'] ) : '';

		$effective_key = '' !== $posted_key ? $posted_key : $saved_key;
		if ( '' === $effective_key ) {
			wp_send_json_error( [ 'message' => __( '请先填写或保存 API Key', 'wpmind' ) ] );
		}

		$effective_url = $saved_url;
		if ( '' !== $posted_url ) {
			$normalized_posted = rtrim( $posted_url, '/\\' );
			$normalized_saved  = rtrim( $saved_url, '/\\' );
			if ( '' === $posted_key && $normalized_posted !== $normalized_saved ) {
				wp_send_json_error( [ 'message' => __( '安全限制：使用已保存密钥时仅可测试已保存接口地址，请先保存设置或重新填入密钥后再测试。', 'wpmind' ) ] );
			}
			$valid_url = EndpointRepository::validate_base_url( $posted_url, $provider, true );
			if ( '' === $valid_url ) {
				wp_send_json_error( [ 'message' => __( '自定义接口地址无效：仅允许公网 HTTPS 地址，且不能包含账号、查询参数或内网地址。', 'wpmind' ) ] );
			}
			$effective_url = $valid_url;
		}

		$config = [
			'api_key'         => $effective_key,
			'custom_base_url' => $effective_url,
		];

		// 根据不同的服务商进行测试.
		$result = $this->test_image_provider_connection( $provider, $config );

		if ( $result['success'] ) {
			wp_send_json_success(
				[
					'message' => __( '连接成功', 'wpmind' ),
				]
			);
		} else {
			wp_send_json_error(
				[
					'message' => Secrets::redact( (string) ( $result['message'] ?? __( '连接失败', 'wpmind' ) ), [ $effective_key ] ),
				]
			);
		}
	}

	/**
	 * AJAX 获取 Provider 状态
	 *
	 * @since 1.5.0
	 */
	public function ajax_get_provider_status(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$failover = FailoverManager::instance();
		$status   = $failover->get_status_summary();

		wp_send_json_success(
			[
				'providers' => $status,
				'available' => $failover->get_available_providers(),
			]
		);
	}

	/**
	 * AJAX 重置熔断器
	 *
	 * @since 1.5.0
	 */
	public function ajax_reset_circuit_breaker(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$provider = sanitize_text_field( $_POST['provider'] ?? '' );
		$failover = FailoverManager::instance();

		if ( empty( $provider ) || 'all' === $provider ) {
			$failover->reset_all();
			wp_send_json_success( [ 'message' => __( '所有通道状态已重置', 'wpmind' ) ] );
		} else {
			$failover->reset_provider( $provider );
			wp_send_json_success( [ 'message' => __( '通道状态已重置', 'wpmind' ) ] );
		}
	}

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

		// 检查 Cost Control 模块是否启用.
		$module_loader = ModuleLoader::instance();
		if ( ! $module_loader->is_module_enabled( 'cost-control' ) ) {
			wp_send_json_error( [ 'message' => __( 'Cost Control 模块未启用', 'wpmind' ) ] );
		}

		// 解析 JSON 数据.
		$json_input = isset( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : '';
		$input      = json_decode( $json_input, true );

		if ( ! is_array( $input ) ) {
			wp_send_json_error( [ 'message' => __( '无效的数据格式', 'wpmind' ) ] );
		}

		// 构建设置数组.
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

		// 按服务商设置.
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

		// 检查 Cost Control 模块是否启用.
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
			$analytics_manager_file = defined( 'WPMIND_PLUGIN_DIR' )
				? WPMIND_PLUGIN_DIR . 'modules/analytics/includes/AnalyticsManager.php'
				: '';
			if ( '' !== $analytics_manager_file && file_exists( $analytics_manager_file ) ) {
				require_once $analytics_manager_file;
			}
		}

		if ( ! class_exists( AnalyticsManager::class ) ) {
			wp_send_json_error( [ 'message' => __( 'Analytics 模块未启用', 'wpmind' ) ] );
		}

		$analytics = AnalyticsManager::instance();
		$data      = $analytics->get_analytics_data( $range );

		wp_send_json_success( $data );
	}


	/**
	 * 测试图像服务商连接
	 *
	 * @param string $provider 服务商 ID.
	 * @param array  $config 配置.
	 * @return array
	 * @since 2.4.0
	 */
	private function test_image_provider_connection( string $provider, array $config ): array {
		$api_key    = $config['api_key'];
		$custom_url = $config['custom_base_url'] ?? '';

		// 服务商测试端点映射（已通过 Gemini CLI 核实 2026-02-01）.
		$test_endpoints = [
			'openai_gpt_image'    => 'https://api.openai.com/v1/models',
			'google_gemini_image' => 'https://generativelanguage.googleapis.com/v1beta/models',
			'tencent_hunyuan'     => 'https://hunyuan.tencentcloudapi.com/',
			'bytedance_reve'      => 'https://api.reve.com/v1/models',
			'bytedance_seedream'  => 'https://ark.cn-beijing.volces.com/api/v3/models',
			'bytedance_doubao'    => 'https://ark.cn-beijing.volces.com/api/v3/models',
			'flux'                => 'https://fal.run/fal-ai/flux/dev',
			'midjourney'          => 'https://api.midjourney.com/v1/models',
			'qwen_image'          => 'https://dashscope.aliyuncs.com/api/v1/models',
		];

		$test_url = ! empty( $custom_url )
			? rtrim( $custom_url, '/' ) . '/models'
			: ( $test_endpoints[ $provider ] ?? '' );

		if ( empty( $test_url ) ) {
			return [
				'success' => false,
				'message' => '未知的服务商',
			];
		}

		// 特殊处理：部分服务商使用不同的认证方式.
		$headers = [
			'Authorization' => 'Bearer ' . $api_key,
			'Content-Type'  => 'application/json',
		];

		// Google Gemini 使用 API Key 作为查询参数.
		if ( 'google_gemini_image' === $provider ) {
			$test_url .= '?key=' . $api_key;
			unset( $headers['Authorization'] );
		}

		$req_args = [
			'headers'            => $headers,
			'timeout'            => 30,
			'reject_unsafe_urls' => true,
		];
		$response = function_exists( 'wp_safe_remote_get' )
			? wp_safe_remote_get( $test_url, $req_args )
			: wp_remote_get( $test_url, $req_args );

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( 200 === $status_code ) {
			return [
				'success' => true,
				'message' => '连接成功',
			];
		}

		if ( 401 === $status_code || 403 === $status_code ) {
			return [
				'success' => false,
				'message' => 'API Key 无效或无权限',
			];
		}

		return [
			'success' => false,
			'message' => '连接失败 (HTTP ' . $status_code . ')',
		];
	}
}

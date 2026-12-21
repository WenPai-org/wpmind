<?php
/**
 * Admin AJAX controller.
 *
 * @package WPMind\Admin
 * @since 3.3.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\Catalog\RemoteModelLister;
use WPMind\Provider\Secrets;
use WPMind\Provider\Health\HealthChecker;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\Diagnostics;
use WPMind\Provider\ConfigTransfer;
use WPMind\WPMind;
use WPMind\Core\ModuleLoader;
use WPMind\ErrorHandler;
use WPMind\Failover\FailoverManager;
use WPMind\Routing\IntelligentRouter;
use WPMind\Routing\RoutingContext;
use WPMind\Modules\CostControl\UsageTracker;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\BudgetChecker;
use WPMind\Modules\Analytics\AnalyticsManager;

/**
 * Class AjaxController
 */
final class AjaxController {

	/**
	 * Singleton instance.
	 *
	 * @var AjaxController|null
	 */
	private static ?AjaxController $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return AjaxController
	 */
	public static function instance(): AjaxController {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {}

	/**
	 * Register AJAX hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_wpmind_test_connection', [ $this, 'ajax_test_connection' ] );
		add_action( 'wp_ajax_wpmind_rotate_key', [ $this, 'ajax_rotate_key' ] );
		add_action( 'wp_ajax_wpmind_test_image_connection', [ $this, 'ajax_test_image_connection' ] );
		add_action( 'wp_ajax_wpmind_get_provider_status', [ $this, 'ajax_get_provider_status' ] );
		add_action( 'wp_ajax_wpmind_reset_circuit_breaker', [ $this, 'ajax_reset_circuit_breaker' ] );
		add_action( 'wp_ajax_wpmind_get_usage_stats', [ $this, 'ajax_get_usage_stats' ] );
		// wpmind_clear_usage_stats is handled by CostControlModule.
		add_action( 'wp_ajax_wpmind_save_budget_settings', [ $this, 'ajax_save_budget_settings' ] );
		add_action( 'wp_ajax_wpmind_get_budget_status', [ $this, 'ajax_get_budget_status' ] );
		add_action( 'wp_ajax_wpmind_get_analytics_data', [ $this, 'ajax_get_analytics_data' ] );
		add_action( 'wp_ajax_wpmind_get_routing_status', [ $this, 'ajax_get_routing_status' ] );
		add_action( 'wp_ajax_wpmind_set_routing_strategy', [ $this, 'ajax_set_routing_strategy' ] );
		add_action( 'wp_ajax_wpmind_route_request', [ $this, 'ajax_route_request' ] );
		add_action( 'wp_ajax_wpmind_set_provider_priority', [ $this, 'ajax_set_provider_priority' ] );
		add_action( 'wp_ajax_wpmind_export_diagnostics', [ $this, 'ajax_export_diagnostics' ] );
		add_action( 'wp_ajax_wpmind_export_provider_config', [ $this, 'ajax_export_provider_config' ] );
		add_action( 'wp_ajax_wpmind_import_provider_config', [ $this, 'ajax_import_provider_config' ] );
		add_action( 'wp_ajax_wpmind_fetch_models', [ $this, 'ajax_fetch_models' ] );
		add_action( 'wp_ajax_wpmind_cloud_refresh', [ $this, 'ajax_cloud_refresh' ] );
		add_action( 'wp_ajax_wpmind_provision_from_wpcy', [ $this, 'ajax_provision_from_wpcy' ] );
		add_action( 'wp_ajax_wpmind_redeem_card', [ $this, 'ajax_redeem_card' ] );
		// GEO settings are handled by GeoModule.
	}

	/**
	 * AJAX 刷新共享积分余额并检测官方网关连通性（不扣费）。
	 *
	 * 遵循 B13 与官方宿主白名单：未显式提交自有密钥时严禁向未保存或非官方地址外发受管令牌。
	 *
	 * @since 0.14.0
	 */
	public function ajax_cloud_refresh(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$posted_token = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) ) : '';
		$posted_url   = isset( $_POST['base_url'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['base_url'] ) ) ) : '';

		// B13 前置守卫：token 留空时仅允许已保存网关地址；相等时清空覆盖参数，不等时由 refresh_balance 拦截报错.
		if ( '' === $posted_token && '' !== $posted_url ) {
			$saved_base     = rtrim( trim( (string) get_option( \WPMind\Provider\WenpaiCloud::OPTION_BASE_URL, '' ) ), '/\\' );
			$effective_base = \WPMind\Provider\WenpaiCloud::base_url();
			$candidate_base = rtrim( $posted_url, '/\\' );
			if ( $candidate_base === $effective_base || ( '' !== $saved_base && $candidate_base === $saved_base ) ) {
				$posted_url = '';
			}
		}

		$res = \WPMind\Provider\WenpaiCloud::refresh_balance(
			'' !== $posted_token ? $posted_token : null,
			'' !== $posted_url ? $posted_url : null
		);

		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				[
					'code'    => $res->get_error_code(),
					'message' => Secrets::redact( $res->get_error_message(), '' !== $posted_token ? [ $posted_token ] : [] ),
				]
			);
		}

		wp_send_json_success(
			array_merge(
				$res,
				[
					'formatted_balance' => number_format_i18n( (int) $res['credits_balance'] ),
					'formatted_used'    => number_format_i18n( (int) $res['credits_used_month'] ),
					'message'           => sprintf(
						/* translators: 1: balance formatted, 2: latency in ms */
						__( '连接正常（%2$d ms），剩余 %1$s 积分。', 'wpmind' ),
						number_format_i18n( (int) $res['credits_balance'] ),
						(int) $res['latency_ms']
					),
				]
			)
		);
	}

	/**
	 * AJAX：通过 WPCY 通行证一键授权开通心思 AI 官方服务令牌（`wenpai_request_service_token`）。
	 *
	 * @since 0.15.0
	 */
	public function ajax_provision_from_wpcy(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$res = SuiteIntegration::provision_from_wpcy( [ 'read', 'charge', 'redeem' ] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				[
					'code'    => $res->get_error_code(),
					'message' => $res->get_error_message(),
				]
			);
		}

		wp_send_json_success( $res );
	}

	/**
	 * AJAX：核销文派充值卡（WP-CASH / WP-GIFT / WP-PROMO）。
	 *
	 * 输入经 Crockford Base32 规范化校验，绝不记录明文卡密日志。
	 *
	 * @since 0.15.0
	 */
	public function ajax_redeem_card(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$raw_code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['code'] ) ) : '';
		$res      = \WPMind\Provider\WenpaiCloud::redeem_card( $raw_code );

		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				[
					'code'    => $res->get_error_code(),
					'message' => $res->get_error_message(),
				]
			);
		}

		wp_send_json_success( $res );
	}

	/**
	 * AJAX 测试连接
	 *
	 * @since 1.4.0
	 */
	public function ajax_test_connection(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$provider   = sanitize_text_field( wp_unslash( $_POST['provider'] ?? '' ) );
		$posted_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) );
		$custom_url = trim( (string) wp_unslash( $_POST['custom_url'] ?? '' ) );
		$deep       = ! empty( $_POST['deep'] ) && ( '1' === (string) $_POST['deep'] || 'true' === (string) $_POST['deep'] );

		if ( empty( $provider ) ) {
			wp_send_json_error( [ 'message' => __( '缺少服务标识', 'wpmind' ) ] );
		}

		// B13：用已保存的 key 时只能测已保存的地址；POST 里的新地址必须和新 key 一起提交.
		$target = ( new EndpointRepository() )->connection_test_target( $provider, $posted_key, $custom_url );
		if ( is_wp_error( $target ) ) {
			wp_send_json_error( [ 'message' => $target->get_error_message() ] );
		}

		$checker = new HealthChecker();
		$result  = $checker->probe(
			$provider,
			$deep,
			[
				'api_key'  => $target['api_key'],
				'base_url' => $target['base_url'],
			]
		);

		if ( $result['ok'] ) {
			wp_send_json_success(
				[
					'message' => $result['message'],
					'latency' => $result['latency_ms'],
					'deep'    => $result['deep'],
				]
			);
		}

		wp_send_json_error(
			[
				'message'     => Secrets::redact( $result['message'], [ $target['api_key'] ] ),
				'error_class' => $result['error_class'],
				'deep'        => $result['deep'],
				'latency'     => $result['latency_ms'],
			]
		);
	}


	/**
	 * AJAX：验证并替换 API Key（新 key 只在内存探测，成功后原子落库）.
	 *
	 * @since 0.13.0
	 */
	public function ajax_rotate_key(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$provider   = sanitize_text_field( wp_unslash( $_POST['provider'] ?? '' ) );
		$posted_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) );
		$custom_url = trim( (string) wp_unslash( $_POST['custom_url'] ?? '' ) );

		if ( '' === $provider ) {
			wp_send_json_error( [ 'message' => __( '缺少服务标识', 'wpmind' ) ] );
		}

		$result = ( new KeyRotation() )->rotate( $provider, $posted_key, $custom_url );

		if ( $result['ok'] ) {
			wp_send_json_success(
				[
					'message'     => $result['message'],
					'latency'     => $result['latency_ms'],
					'fingerprint' => $result['fingerprint'] ?? '',
					'set_at'      => $result['set_at'] ?? 0,
				]
			);
		}

		wp_send_json_error(
			[
				'message'     => $result['message'],
				'error_class' => $result['error_class'],
				'latency'     => $result['latency_ms'],
			]
		);
	}

	/**
	 * AJAX：拉取端点远程模型列表（服务页「拉取远程模型」按钮）.
	 *
	 * 地址和 key 的解析复用 connection_test_target 的 B13 规则：已保存 key 只能
	 * 配已保存地址；表单里未保存的新地址需要同时提交新 key。命中 transient
	 * 缓存时直接返回，不重复请求上游。
	 *
	 * @since 0.14.0
	 */
	public function ajax_fetch_models(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$provider   = sanitize_text_field( wp_unslash( $_POST['provider'] ?? '' ) );
		$posted_key = sanitize_text_field( wp_unslash( $_POST['api_key'] ?? '' ) );
		$posted_url = trim( (string) wp_unslash( $_POST['custom_url'] ?? '' ) );

		if ( '' === $provider ) {
			wp_send_json_error( [ 'message' => __( '缺少服务标识', 'wpmind' ) ] );
		}

		$repo   = new EndpointRepository();
		$target = $repo->connection_test_target( $provider, $posted_key, $posted_url );
		if ( is_wp_error( $target ) ) {
			wp_send_json_error( [ 'message' => $target->get_error_message() ] );
		}

		$same_url = untrailingslashit( $target['base_url'] ) === untrailingslashit( $repo->resolved_base_url( $provider ) );

		$lister = new RemoteModelLister();
		$ids    = $same_url ? $lister->ids_if_valid( $provider, $target['api_key'] ) : [];
		$cached = [] !== $ids;
		if ( ! $cached ) {
			$result = $lister->refresh(
				$provider,
				$target['api_key'],
				$same_url ? null : $target['base_url'],
				$same_url
			);
			if ( empty( $result['ok'] ) ) {
				wp_send_json_error(
					[
						'message' => sprintf(
							/* translators: %s: upstream error code */
							__( '拉取失败（%s），请检查 Key 和 Base URL', 'wpmind' ),
							(string) ( $result['error'] ?? 'unknown' )
						),
					]
				);
			}
			$ids = $result['ids'];
		}

		$chat = $lister->chat_candidates( $ids, $provider );
		if ( [] === $chat ) {
			wp_send_json_error( [ 'message' => __( '未获取到可用的 chat 模型', 'wpmind' ) ] );
		}

		wp_send_json_success(
			[
				'ids'        => $chat,
				'total'      => count( $ids ),
				'filtered'   => count( $ids ) - count( $chat ),
				'from_cache' => $cached,
			]
		);
	}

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

		$provider = sanitize_text_field( $_POST['provider'] ?? '' );

		if ( empty( $provider ) ) {
			wp_send_json_error( [ 'message' => __( '缺少服务标识', 'wpmind' ) ] );
		}

		// 获取图像端点配置
		$image_endpoints = get_option( 'wpmind_image_endpoints', [] );

		if ( ! isset( $image_endpoints[ $provider ] ) ) {
			wp_send_json_error( [ 'message' => __( '服务未配置', 'wpmind' ) ] );
		}

		$config = $image_endpoints[ $provider ];

		if ( empty( $config['api_key'] ) ) {
			wp_send_json_error( [ 'message' => __( '请先配置 API Key', 'wpmind' ) ] );
		}

		// 根据不同的服务商进行测试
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
					'message' => $result['message'] ?? __( '连接失败', 'wpmind' ),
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

		if ( empty( $provider ) || $provider === 'all' ) {
			$failover->reset_all();
			wp_send_json_success( [ 'message' => __( '所有熔断器已重置', 'wpmind' ) ] );
		} else {
			$failover->reset_provider( $provider );
			wp_send_json_success( [ 'message' => __( '熔断器已重置', 'wpmind' ) ] );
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
	 * 测试图像服务商连接
	 *
	 * @param string $provider 服务商 ID
	 * @param array  $config 配置
	 * @return array
	 * @since 2.4.0
	 */
	private function test_image_provider_connection( string $provider, array $config ): array {
		$api_key    = $config['api_key'];
		$custom_url = $config['custom_base_url'] ?? '';

		// 服务商测试端点映射（已通过 Gemini CLI 核实 2026-02-01）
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

		// 特殊处理：部分服务商使用不同的认证方式
		$headers = [
			'Authorization' => 'Bearer ' . $api_key,
			'Content-Type'  => 'application/json',
		];

		// Google Gemini 使用 API Key 作为查询参数
		if ( $provider === 'google_gemini_image' ) {
			$test_url .= '?key=' . $api_key;
			unset( $headers['Authorization'] );
		}

		$response = wp_remote_get(
			$test_url,
			[
				'headers' => $headers,
				'timeout' => 30,
			]
		);

		if ( is_wp_error( $response ) ) {
			return [
				'success' => false,
				'message' => $response->get_error_message(),
			];
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( $status_code === 200 ) {
			return [
				'success' => true,
				'message' => '连接成功',
			];
		}

		if ( $status_code === 401 || $status_code === 403 ) {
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

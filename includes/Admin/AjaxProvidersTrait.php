<?php
/**
 * AjaxController provider connection, key rotation, model fetch, and health endpoints trait.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\Catalog\RemoteModelLister;
use WPMind\Provider\Secrets;
use WPMind\Provider\Health\HealthChecker;
use WPMind\Provider\KeyRotation;
use WPMind\WPMind;
use WPMind\Failover\FailoverManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AjaxProvidersTrait {

	/**
	 * AJAX 刷新心思点数余额并检测官方网关连通性（不扣费）。
	 *
	 * @since 0.14.0
	 */
	public function ajax_cloud_refresh(): void {
		check_ajax_referer( 'wpmind_ajax', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => __( '权限不足', 'wpmind' ) ] );
		}

		$posted_token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';
		$posted_url   = isset( $_POST['base_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['base_url'] ) ) ) : '';

		$res = \WPMind\Provider\WenpaiCloud::refresh_balance(
			'' !== $posted_token ? $posted_token : null,
			'' !== $posted_url ? $posted_url : null
		);

		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				[
					'code'    => $res->get_error_code(),
					'message' => $res->get_error_message(),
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
						__( '连接正常（%2$d ms），剩余 %1$s 心思点数。', 'wpmind' ),
						number_format_i18n( (int) $res['credits_balance'] ),
						(int) $res['latency_ms']
					),
				]
			)
		);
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
}

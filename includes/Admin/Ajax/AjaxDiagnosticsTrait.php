<?php
/**
 * Image connection testing and diagnostics/config transfer AJAX handlers for AjaxController.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Admin\Ajax;

use WPMind\Provider\ConfigTransfer;
use WPMind\Provider\Diagnostics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AjaxDiagnosticsTrait {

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

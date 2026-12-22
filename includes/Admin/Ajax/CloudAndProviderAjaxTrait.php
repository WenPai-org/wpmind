<?php
/**
 * 云端余额、WPCY 通行证、充值与服务商连接 AJAX 处理 Trait.
 *
 * @package WPMind\Admin\Ajax
 */

declare( strict_types=1 );

namespace WPMind\Admin\Ajax;

use WPMind\Admin\SuiteIntegration;
use WPMind\Provider\Catalog\RemoteModelLister;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\Health\HealthChecker;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\Secrets;
use WPMind\WPMind;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 云端刷新、通行证开通、卡密兑换、连通性测试、密钥轮换与模型拉取.
 */
trait CloudAndProviderAjaxTrait {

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
}

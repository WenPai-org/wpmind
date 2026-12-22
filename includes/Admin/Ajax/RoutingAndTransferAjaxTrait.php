<?php
/**
 * 智能路由策略、诊断导出与服务商配置迁移 AJAX 处理 Trait.
 *
 * @package WPMind\Admin\Ajax
 */

declare( strict_types=1 );

namespace WPMind\Admin\Ajax;

use WPMind\Failover\FailoverManager;
use WPMind\Provider\ConfigTransfer;
use WPMind\Provider\Diagnostics;
use WPMind\Routing\IntelligentRouter;
use WPMind\Routing\RoutingContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 路由策略配置、优先级调整、诊断信息导出与配置导入导出接口.
 */
trait RoutingAndTransferAjaxTrait {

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
			// 刷新 FailoverManager.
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

		$router         = IntelligentRouter::instance();
		$selected       = $router->route( $context );
		$failover_chain = $router->get_failover_chain( $context );
		$scores         = $router->get_provider_scores( $context );

		wp_send_json_success(
			[
				'selected'       => $selected,
				'failover_chain' => $failover_chain,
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

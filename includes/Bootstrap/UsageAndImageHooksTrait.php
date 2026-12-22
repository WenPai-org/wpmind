<?php
/**
 * WPMind 图像生成与 HTTP 请求用量追踪钩子 Trait.
 *
 * @package WPMind\Bootstrap
 */

declare( strict_types=1 );

namespace WPMind\Bootstrap;

use WPMind\Failover;
use WPMind\Provider;
use WPMind\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 图像生成过滤、AI HTTP 请求状态追踪与 Token 消耗记录.
 */
trait UsageAndImageHooksTrait {

	/**
	 * 处理图像生成请求
	 *
	 * 连接 AI Experiments Image Generation 能力与 WPMind 图像路由器
	 *
	 * @param mixed  $result 原始结果.
	 * @param string $prompt 图像生成提示词.
	 * @return array 图像生成结果
	 * @since 2.4.0
	 */
	public function handle_image_generation( $result, string $prompt ): array {
		// 如果已有结果，直接返回.
		if ( ! empty( $result ) && is_array( $result ) && ! empty( $result['url'] ) ) {
			return $result;
		}

		// 检查是否有可用的图像服务.
		$image_endpoints = get_option( 'wpmind_image_endpoints', [] );
		$has_enabled     = false;

		foreach ( $image_endpoints as $config ) {
			if ( ! empty( $config['enabled'] ) && ! empty( $config['api_key'] ) ) {
				$has_enabled = true;
				break;
			}
		}

		if ( ! $has_enabled ) {
			return [
				'success' => false,
				'error'   => __( '没有配置图像生成服务', 'wpmind' ),
			];
		}

		// 使用图像路由器.
		$router    = Providers\Image\ImageRouter::instance();
		$generated = $router->generate(
			$prompt,
			[
				'size' => '1024x1024',
			]
		);

		if ( is_wp_error( $generated ) ) {
			return [
				'success' => false,
				'error'   => $generated->get_error_message(),
			];
		}

		return $generated;
	}

	/**
	 * 追踪 AI 请求结果
	 *
	 * 通过 HTTP API 钩子监控发往 AI 服务的请求，记录成功/失败状态
	 *
	 * @param array|\WP_Error $response HTTP 响应或错误.
	 * @param string          $context  请求上下文.
	 * @param string          $class    传输类名.
	 * @param array           $parsed_args 请求参数.
	 * @param string          $url      请求 URL.
	 * @since 1.5.0
	 */
	public function track_ai_request_result( $response, string $context, string $class, array $parsed_args, string $url ): void { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.classFound -- Preserves WordPress http_api_debug callback signature.
		// 只处理响应阶段.
		if ( 'response' !== $context ) {
			return;
		}

		// 跳过已标记的请求（避免与手动 record_result 双重计数）.
		if ( ! empty( $parsed_args['_wpmind_skip_tracking'] ) ) {
			return;
		}

		// 识别 AI Provider.
		$provider = $this->identify_provider_from_url( $url );
		if ( ! $provider ) {
			return;
		}

		// 计算延迟（从请求开始时间，如果可用）.
		$latency_ms = 0;
		if ( isset( $parsed_args['_wpmind_start_time'] ) ) {
			$latency_ms = (int) ( ( microtime( true ) - $parsed_args['_wpmind_start_time'] ) * 1000 );
		}

		// 判断成功/失败.
		$success = false;
		if ( ! is_wp_error( $response ) ) {
			$status_code = wp_remote_retrieve_response_code( $response );
			$success     = ( $status_code >= 200 && $status_code < 300 );
		}

		// WP 7.0+ Core AI Client 调用内：成功时交由 after_generate_* 单次记账与熔断更新，
		// 失败时（after_generate_* 不会触发）在此归零深度并在非 SDKAdapter 路径记一次失败.
		if ( self::$core_ai_depth > 0 ) {
			if ( ! $success ) {
				--self::$core_ai_depth;
				$start = array_pop( self::$core_ai_start_times );
				if ( 0 === $latency_ms && is_float( $start ) ) {
					$latency_ms = max( 0, (int) round( ( microtime( true ) - $start ) * 1000 ) );
				}
				if ( 0 === self::$sdk_call_depth ) {
					Failover\FailoverManager::instance()->record_result( $provider, false, $latency_ms );
				}
			}
			return;
		}

		// 记录 Token 用量.
		if ( $success ) {
			$this->track_token_usage( $response, $provider, $latency_ms );
		}

		// SDKAdapter 路径由 ChatService 统一调用 record_result()，避免重复记录.
		if ( 0 === self::$sdk_call_depth ) {
			Failover\FailoverManager::instance()->record_result( $provider, $success, $latency_ms );
		}
	}

	/**
	 * 追踪 Token 用量
	 *
	 * 使用事件驱动架构，触发 wpmind_usage_record action hook
	 * Cost Control 模块会监听此 hook 并处理用量记录
	 *
	 * @param array  $response HTTP 响应.
	 * @param string $provider Provider ID.
	 * @param int    $latency_ms 延迟（毫秒）.
	 * @since 1.6.0
	 * @since 3.3.0 改用事件驱动架构
	 */
	private function track_token_usage( array $response, string $provider, int $latency_ms ): void {
		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return;
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return;
		}

		// 提取 usage 信息.
		$usage = $data['usage'] ?? null;
		if ( ! $usage ) {
			return;
		}

		// 兼容不同 Provider 的格式
		// OpenAI/国内服务: prompt_tokens / completion_tokens
		// Anthropic: input_tokens / output_tokens.
		$input_tokens  = (int) ( $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0 );
		$output_tokens = (int) ( $usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0 );

		// 验证 tokens 非负.
		$input_tokens  = max( 0, $input_tokens );
		$output_tokens = max( 0, $output_tokens );

		if ( 0 === $input_tokens && 0 === $output_tokens ) {
			return;
		}

		// 提取模型名称.
		$model = $data['model'] ?? 'unknown';

		/**
		 * 触发用量记录事件
		 *
		 * Cost Control 模块会监听此 hook 并处理：
		 * - 记录用量统计
		 * - 检查预算限制
		 * - 发送告警通知
		 *
		 * @since 3.3.0
		 *
		 * @param string $provider Provider ID.
		 * @param string $model 模型名称.
		 * @param int    $input_tokens 输入 tokens.
		 * @param int    $output_tokens 输出 tokens.
		 * @param int    $latency_ms 延迟（毫秒）.
		 * @param string $context 调用上下文.
		 * @param string $payer 计费方（wenpai_cloud 或 byok）.
		 */
		do_action(
			'wpmind_usage_record',
			$provider,
			$model,
			$input_tokens,
			$output_tokens,
			$latency_ms,
			'',
			Provider\WenpaiCloud::payer_for( $provider )
		);
	}

	/**
	 * 从 URL 识别 AI Provider
	 *
	 * 支持默认域名和用户自定义的 base_url
	 *
	 * @param string $url 请求 URL.
	 * @return string|null Provider ID 或 null
	 */
	private function identify_provider_from_url( string $url ): ?string {
		// 默认域名模式.
		$default_patterns = [
			'wenpai_cloud' => 'mind-api.wenpai.net',
			'openai'       => 'api.openai.com',
			'anthropic'    => 'api.anthropic.com',
			'google'       => 'generativelanguage.googleapis.com',
			'deepseek'     => 'api.deepseek.com',
			'qwen'         => 'dashscope.aliyuncs.com',
			'zhipu'        => 'open.bigmodel.cn',
			'moonshot'     => 'api.moonshot.cn',
			'doubao'       => 'ark.cn-beijing.volces.com',
			'siliconflow'  => 'api.siliconflow.cn',
			'baidu'        => 'baidubce.com',
			'minimax'      => 'api.minimax.chat',
		];

		// 首先检查实际使用的 base_url（自定义地址优先，统一由 EndpointRepository 解析）.
		foreach ( $this->custom_endpoints as $provider => $config ) {
			if ( empty( $config['enabled'] ) ) {
				continue;
			}

			$resolved = (string) ( $config['resolved_base_url'] ?? '' );
			if ( '' !== $resolved ) {
				$host = wp_parse_url( $resolved, PHP_URL_HOST );
				if ( is_string( $host ) && '' !== $host && str_contains( $url, $host ) ) {
					return $provider;
				}
			}
		}

		// 回退到默认域名模式.
		foreach ( $default_patterns as $provider => $pattern ) {
			if ( str_contains( $url, $pattern ) ) {
				if ( isset( $this->custom_endpoints[ $provider ] ) && ! empty( $this->custom_endpoints[ $provider ]['enabled'] ) ) {
					return $provider;
				}
			}
		}

		return null;
	}

	/**
	 * 清理当前站点的全部 WPMind Cron 定时任务（含带参单次事件）.
	 */
	public static function clear_scheduled_hooks(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( $hook );
			}
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			}
		}
	}

	/**
	 * 插件停用清理：移除重写规则并清理全部 5 个 Cron 钩子（覆盖单站与多站点网络级停用）.
	 *
	 * @param bool $network_wide 是否为多站点网络级停用.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		\WPMind\Core\RewriteFlush::on_deactivate();
		self::clear_scheduled_hooks();

		if (
			$network_wide
			&& function_exists( 'is_multisite' )
			&& is_multisite()
			&& function_exists( 'get_sites' )
			&& function_exists( 'switch_to_blog' )
			&& function_exists( 'restore_current_blog' )
		) {
			$batch  = 100;
			$offset = 0;
			do {
				$sites = get_sites(
					[
						'fields' => 'ids',
						'number' => $batch,
						'offset' => $offset,
					]
				);
				foreach ( $sites as $site_id ) {
					switch_to_blog( (int) $site_id );
					\WPMind\Core\RewriteFlush::on_deactivate();
					self::clear_scheduled_hooks();
					restore_current_blog();
				}
				$got     = count( $sites );
				$offset += $batch;
			} while ( $got === $batch );
		}
	}
}

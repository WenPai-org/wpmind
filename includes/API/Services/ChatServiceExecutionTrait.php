<?php
/**
 * ChatService request normalization, provider execution, and response parsing trait.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\API\Services;

use WP_Error;
use WPMind\Provider\Health\ErrorClass;
use WPMind\Provider\Health\ErrorClassifier;
use WPMind\Provider\ProviderClient;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ChatServiceExecutionTrait {

	/**
	 * 标准化消息格式
	 *
	 * @param array|string $messages 原始消息
	 * @param array        $options  选项
	 * @return array
	 */
	public function normalize_messages( $messages, array $options ): array {
		if ( is_string( $messages ) ) {
			$normalized = [];

			if ( ! empty( $options['system'] ) ) {
				$normalized[] = [
					'role'    => 'system',
					'content' => $options['system'],
				];
			}

			$normalized[] = [
				'role'    => 'user',
				'content' => $messages,
			];

			return $normalized;
		}

		return $messages;
	}

	/**
	 * 判断是否应该使用 SDK 执行请求
	 *
	 * @since 3.6.0
	 * @param string $provider 服务商 ID
	 * @param array  $args     请求参数
	 * @return bool
	 */
	private function should_use_sdk( string $provider, array $args ): bool {
		if ( ! class_exists( '\\WPMind\\SDK\\SDKAdapter' ) ) {
			return false;
		}

		if ( ! class_exists( 'WordPress\\AiClient\\AiClient' ) ) {
			return false;
		}

		if ( ! get_option( 'wpmind_sdk_enabled', true ) ) {
			return false;
		}

		if ( ! empty( $args['tools'] ) ) {
			return false;
		}

		$sdk_providers = apply_filters( 'wpmind_sdk_providers', [ 'anthropic', 'google' ] );
		return in_array( $provider, $sdk_providers, true );
	}

	/**
	 * 执行 Chat 请求（路由方法）
	 *
	 * @since 3.6.0
	 * @param array  $args     请求参数.
	 * @param string $provider 服务商.
	 * @param string $model    模型.
	 * @param int    $timeout  超时秒数.
	 * @param string $context  调用上下文.
	 * @return array|WP_Error
	 */
	private function execute_chat_request( array $args, string $provider, string $model, int $timeout = 0, string $context = '' ) {
		if ( $this->should_use_sdk( $provider, $args ) ) {
			$sdk        = new \WPMind\SDK\SDKAdapter();
			$start_time = microtime( true );
			$result     = $sdk->chat( $args, $provider, $model );
			$latency_ms = (int) ( ( microtime( true ) - $start_time ) * 1000 );

			if ( ! is_wp_error( $result ) ) {
				$this->record_result( $provider, true, $latency_ms );
				return $result;
			}

			$error_code = $result->get_error_code();

			if ( $error_code === 'wpmind_sdk_invalid_args' || $error_code === 'wpmind_sdk_unavailable' ) {
				do_action( 'wpmind_sdk_fallback', $provider, $error_code, $result->get_error_message() );
			} else {
				$this->record_result( $provider, false, $latency_ms );
				return $result;
			}
		}

		return $this->execute_chat_request_native( $args, $provider, $model, $timeout, $context );
	}

	/**
	 * 通过原生 HTTP 执行 chat 请求
	 *
	 * @since 3.6.0
	 * @param array  $args     请求参数.
	 * @param string $provider 服务商.
	 * @param string $model    模型.
	 * @param int    $timeout  超时秒数.
	 * @param string $context  调用上下文.
	 * @return array|WP_Error
	 */
	private function execute_chat_request_native( array $args, string $provider, string $model, int $timeout = 0, string $context = '' ) {
		$endpoints = $this->get_endpoints();

		if ( ! isset( $endpoints[ $provider ] ) ) {
			return new WP_Error(
				'wpmind_provider_not_found',
				sprintf( __( '服务商 %s 未配置', 'wpmind' ), $provider )
			);
		}

		$endpoint = $endpoints[ $provider ];
		$api_key  = $endpoint['api_key'] ?? '';

		if ( empty( $api_key ) ) {
			return new WP_Error(
				'wpmind_api_key_missing',
				sprintf( __( '服务商 %s 未配置 API Key', 'wpmind' ), $provider ),
				[ 'error_class' => ErrorClass::AuthFailed->value ]
			);
		}

		$custom_url = '' !== trim( (string) ( $endpoint['custom_base_url'] ?? '' ) );
		if ( $custom_url ) {
			// Custom endpoint: foreign model namespace, skip catalog resolution.
			$model = $this->resolve_attempt_model( $provider, (string) $model, false );
		} else {
			if ( 'auto' === $model || empty( $model ) || 'default' === $model ) {
				$model = $this->get_current_model( $provider );
			}
			$model = \WPMind\Provider\Catalog\ModelCatalog::instance()->resolve( $provider, (string) $model )->model;
		}

		$request_body = [
			'model'       => $model,
			'messages'    => $args['messages'],
			'max_tokens'  => $args['max_tokens'],
			'temperature' => $args['temperature'],
		];

		if ( ! empty( $args['json_mode'] ) ) {
			$request_body['response_format'] = [ 'type' => 'json_object' ];
		}

		if ( ! empty( $args['tools'] ) ) {
			$request_body['tools'] = $args['tools'];
			if ( ! empty( $args['tool_choice'] ) && $args['tool_choice'] !== 'auto' ) {
				$request_body['tool_choice'] = $args['tool_choice'];
			}
		}

		if ( $timeout <= 0 ) {
			$timeout = (int) get_option( 'wpmind_request_timeout', 60 );
		}

		$client = new ProviderClient();
		$result = $client->request(
			$provider,
			'POST',
			'chat/completions',
			[
				'body'    => $request_body,
				'timeout' => $timeout,
				'model'   => $model,
				'context' => $context,
			]
		);

		if ( ! $result['ok'] ) {
			return $result['wp_error'];
		}

		if ( ! is_array( $result['data'] ) ) {
			return new WP_Error(
				'wpmind_invalid_response',
				__( '服务商返回了无效的响应格式', 'wpmind' ),
				[
					'status'      => $result['status'],
					'body'        => ErrorClassifier::safe_body( (string) $result['body'] ),
					'error_class' => ErrorClass::ServerError->value,
				]
			);
		}

		return $this->parse_chat_response( $result['data'], $provider, $model );
	}

	public function parse_chat_response( array $response, string $provider, string $model ): array {
		$content       = '';
		$tool_calls    = [];
		$finish_reason = '';
		$usage         = [
			'prompt_tokens'     => 0,
			'completion_tokens' => 0,
			'total_tokens'      => 0,
		];

		$message       = $response['choices'][0]['message'] ?? [];
		$finish_reason = $response['choices'][0]['finish_reason'] ?? '';

		if ( isset( $message['content'] ) ) {
			$content = $message['content'];
		} elseif ( isset( $response['content'][0]['text'] ) ) {
			$content = $response['content'][0]['text'];
		}

		if ( isset( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) ) {
			foreach ( $message['tool_calls'] as $call ) {
				$tool_calls[] = [
					'id'       => $call['id'] ?? '',
					'type'     => $call['type'] ?? 'function',
					'function' => [
						'name'      => $call['function']['name'] ?? '',
						'arguments' => $call['function']['arguments'] ?? '{}',
					],
				];
			}
		}

		if ( isset( $response['usage'] ) ) {
			$usage = [
				'prompt_tokens'     => $response['usage']['prompt_tokens'] ?? 0,
				'completion_tokens' => $response['usage']['completion_tokens'] ?? 0,
				'total_tokens'      => $response['usage']['total_tokens'] ?? 0,
			];
		}

		$result = [
			'content'       => $content,
			'provider'      => $provider,
			'model'         => $model,
			'usage'         => $usage,
			'finish_reason' => $finish_reason,
		];

		if ( ! empty( $tool_calls ) ) {
			$result['tool_calls'] = $tool_calls;
		}

		return $result;
	}

	/**
	 * 默认响应过滤器
	 *
	 * @param array  $response 响应
	 * @param array  $args     参数
	 * @param string $context  上下文
	 * @return array
	 */
	public function filter_chat_response( array $response, array $args, string $context ): array {
		return $response;
	}

	/**
	 * 解析一次尝试要发给 provider 的模型 ID。
	 *
	 * 配置了 custom_base_url 的端点不走静态模型目录：显式模型原样透传
	 * （中转站/Token Plan 的模型命名与官方目录无关），auto/default 回落到
	 * 端点自己配置的 default_model，未配置则传字面量 'auto' 由 provider 决定。
	 * 官方端点维持原有行为：auto 取当前模型，显式模型不在已选列表时回落默认。
	 *
	 * @param string $provider  服务商.
	 * @param string $requested 请求的模型（可能是 'auto'/'default'）.
	 * @param bool   $is_auto   是否 auto 模式.
	 * @return string
	 */
	private function resolve_attempt_model( string $provider, string $requested, bool $is_auto ): string {
		$endpoints = $this->get_endpoints();
		$endpoint  = $endpoints[ $provider ] ?? [];
		$custom    = '' !== trim( (string) ( $endpoint['custom_base_url'] ?? '' ) );

		if ( $custom ) {
			if ( $is_auto || 'auto' === $requested || 'default' === $requested || '' === $requested ) {
				$default_model = trim( (string) ( $endpoint['default_model'] ?? '' ) );
				if ( '' !== $default_model ) {
					return $default_model;
				}
				return $this->remote_fallback_model( $provider, (string) ( $endpoint['api_key'] ?? '' ) );
			}
			return $requested;
		}

		if ( $is_auto ) {
			$try_model = $this->get_current_model( $provider );
		} else {
			$try_model       = $requested;
			$provider_models = $endpoint['models'] ?? [];
			if ( is_array( $provider_models ) && [] !== $provider_models && ! in_array( $requested, $provider_models, true ) ) {
				$try_model = $this->get_current_model( $provider );
			}
		}

		return \WPMind\Provider\Catalog\ModelCatalog::instance()->resolve( $provider, (string) $try_model )->model;
	}

	/**
	 * Custom endpoint auto 模式的兜底模型：查远端 /models 列表取第一个可用 ID。
	 *
	 * 先读 transient 缓存（key/base_url 指纹校验），未命中时实时拉一次
	 * （RemoteModelLister 内部 5s 超时、跳过用量记账，12h 缓存）。
	 * 全部失败回落字面量 'auto'，由 provider 自行决定或报错。
	 *
	 * @param string $provider Provider id.
	 * @param string $api_key  Endpoint API key.
	 * @return string
	 */
	private function remote_fallback_model( string $provider, string $api_key ): string {
		if ( '' === $api_key ) {
			return 'auto';
		}

		$lister = new \WPMind\Provider\Catalog\RemoteModelLister();
		$ids    = $lister->chat_candidates( $lister->ids_if_valid( $provider, $api_key ), $provider );
		if ( [] === $ids ) {
			$refresh = $lister->refresh( $provider, $api_key );
			$ids     = ! empty( $refresh['ok'] ) ? $lister->chat_candidates( $refresh['ids'], $provider ) : [];
		}

		return [] !== $ids ? (string) $ids[0] : 'auto';
	}

	/**
	 * 公共访问器：获取当前模型（供 Facade 的 get_status() 使用）
	 *
	 * @param string $provider 服务商.
	 * @return string
	 */
	public function get_current_model_public( string $provider ): string {
		return $this->get_current_model( $provider );
	}
}

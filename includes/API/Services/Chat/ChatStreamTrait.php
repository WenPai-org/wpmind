<?php
/**
 * Streaming chat execution and failover loop for ChatService.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\API\Services\Chat;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ChatStreamTrait {

	/**
	 * 流式输出
	 *
	 * @since 2.6.0
	 * @param array|string $messages 消息
	 * @param callable     $callback 回调函数
	 * @param array        $options  选项
	 * @return bool|WP_Error
	 */
	public function stream( $messages, callable $callback, array $options = [] ) {
		$defaults = [
			'context'     => '',
			'system'      => '',
			'max_tokens'  => 2000,
			'temperature' => 0.7,
			'model'       => 'auto',
			'provider'    => 'auto',
		];
		$options  = wp_parse_args( $options, $defaults );

		$context             = $options['context'];
		$normalized_messages = $this->normalize_messages( $messages, $options );

		$original_model = $options['model'];
		$model_is_auto  = ( $original_model === 'auto' );

		$provider       = $this->resolve_provider( $options['provider'], $context );
		$failover_chain = $this->get_failover_chain( $provider );

		if ( ! empty( $failover_chain ) && $failover_chain[0] !== $provider ) {
			do_action( 'wpmind_provider_failover', $provider, $failover_chain[0], $context, 'preferred_unavailable' );
		}

		// 发上游请求前执行站内预算强控.
		$budget_check = $this->check_budget_before_request( $provider, (string) $context );
		if ( is_wp_error( $budget_check ) ) {
			do_action( 'wpmind_error', $budget_check, 'stream', compact( 'messages', 'options' ) );
			return $budget_check;
		}
		$budget_fallback_model = $budget_check['fallback_model'];
		if ( '' !== $budget_fallback_model ) {
			$original_model = $budget_fallback_model;
			$model_is_auto  = false;
		}

		do_action( 'wpmind_before_request', 'stream', compact( 'messages', 'options' ), $context );

		$endpoints             = $this->get_endpoints();
		$last_error            = null;
		$stream_output_started = false;

		foreach ( $failover_chain as $index => $try_provider ) {
			if ( ! isset( $endpoints[ $try_provider ] ) ) {
				$last_error = new WP_Error(
					'wpmind_provider_not_found',
					sprintf( __( '服务商 %s 未配置', 'wpmind' ), $try_provider )
				);
				continue;
			}

			$endpoint = $endpoints[ $try_provider ];
			$api_key  = $endpoint['api_key'] ?? '';

			if ( empty( $api_key ) ) {
				$last_error = new WP_Error(
					'wpmind_api_key_missing',
					sprintf( __( '服务商 %s 未配置 API Key', 'wpmind' ), $try_provider )
				);
				continue;
			}

			$custom_url = '' !== trim( (string) ( $endpoint['custom_base_url'] ?? '' ) );
			if ( '' !== $budget_fallback_model ) {
				$model = $budget_fallback_model;
			} elseif ( $custom_url ) {
				// Custom endpoint: foreign model namespace, skip catalog resolution.
				$model = $this->resolve_attempt_model( $try_provider, (string) $original_model, $model_is_auto );
			} else {
				$model = $model_is_auto
					? $this->get_current_model( $try_provider )
					: $original_model;

				if ( $model === 'auto' || $model === 'default' ) {
					$model = $this->get_current_model( $try_provider );
				}
				$model = \WPMind\Provider\Catalog\ModelCatalog::instance()->resolve( $try_provider, (string) $model )->model;
			}

			$base_url = $this->resolve_base_url( $try_provider );
			$api_url  = trailingslashit( $base_url ) . 'chat/completions';

			$request_body = [
				'model'          => $model,
				'messages'       => $normalized_messages,
				'max_tokens'     => $options['max_tokens'],
				'temperature'    => $options['temperature'],
				'stream'         => true,
				'stream_options' => [ 'include_usage' => true ],
			];

			$stream_context_options = [
				'http' => [
					'method'  => 'POST',
					'header'  => [
						'Content-Type: application/json',
						'Authorization: Bearer ' . $api_key,
					],
					'content' => wp_json_encode( $request_body ),
					'timeout' => 120,
				],
				'ssl'  => [
					'verify_peer' => true,
				],
			];

			$start_time = microtime( true );

			// 检查 allow_url_fopen 是否启用
			if ( ! ini_get( 'allow_url_fopen' ) ) {
				$last_error = new WP_Error(
					'wpmind_stream_unsupported',
					__( '流式输出需要 PHP allow_url_fopen 配置启用', 'wpmind' )
				);
				continue;
			}

			$stream_ctx = stream_context_create( $stream_context_options );
			$stream     = @fopen( $api_url, 'r', false, $stream_ctx );

			if ( ! $stream ) {
				$latency_ms = (int) ( ( microtime( true ) - $start_time ) * 1000 );
				$this->record_result( $try_provider, false, $latency_ms );

				$last_error = new WP_Error(
					'wpmind_stream_failed',
					sprintf( __( '服务商 %s 无法建立流式连接', 'wpmind' ), $try_provider )
				);
				continue; // 建连前可回退
			}

			// 流式响应首包到达后同步心思 AI 响应头点数余额.
			if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === $try_provider ) {
				$stream_meta = stream_get_meta_data( $stream );
				if ( isset( $stream_meta['wrapper_data'] ) && is_array( $stream_meta['wrapper_data'] ) ) {
					\WPMind\Provider\WenpaiCloud::update_balance_from_headers( $stream_meta['wrapper_data'] );
				}
			}

			$full_content    = '';
			$content_started = false;
			$stream_usage    = [
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
			];

			while ( ! feof( $stream ) ) {
				$line = fgets( $stream );
				if ( empty( $line ) ) {
					continue;
				}

				$line = trim( $line );
				if ( strpos( $line, 'data: ' ) !== 0 ) {
					continue;
				}

				$data = substr( $line, 6 );
				if ( $data === '[DONE]' ) {
					break;
				}

				$json = json_decode( $data, true );
				if ( ! $json ) {
					continue;
				}

				if ( isset( $json['usage'] ) && is_array( $json['usage'] ) ) {
					$stream_usage['prompt_tokens']     = max( 0, (int) ( $json['usage']['prompt_tokens'] ?? $json['usage']['input_tokens'] ?? $stream_usage['prompt_tokens'] ) );
					$stream_usage['completion_tokens'] = max( 0, (int) ( $json['usage']['completion_tokens'] ?? $json['usage']['output_tokens'] ?? $stream_usage['completion_tokens'] ) );
				}

				$delta = $json['choices'][0]['delta']['content'] ?? '';
				if ( ! empty( $delta ) ) {
					$content_started        = true;
					$stream_output_started  = true;
					$full_content          .= $delta;
					call_user_func( $callback, $delta, $json );
				}
			}

			fclose( $stream );

			$latency_ms = (int) ( ( microtime( true ) - $start_time ) * 1000 );

			if ( $stream_output_started || '' !== $full_content ) {
				$this->record_result( $try_provider, true, $latency_ms );

				$in_tokens  = $stream_usage['prompt_tokens'];
				$out_tokens = $stream_usage['completion_tokens'];
				if ( 0 === $in_tokens && 0 === $out_tokens ) {
					$prompt_text = wp_json_encode( $normalized_messages );
					$in_tokens   = max( 1, (int) ceil( mb_strlen( is_string( $prompt_text ) ? $prompt_text : '' ) / 3 ) );
					$out_tokens  = max( 1, (int) ceil( mb_strlen( $full_content ) / 3 ) );
				}

				do_action(
					'wpmind_usage_record',
					$try_provider,
					$model,
					$in_tokens,
					$out_tokens,
					$latency_ms,
					(string) $context,
					\WPMind\Provider\WenpaiCloud::payer_for( $try_provider )
				);

				do_action(
					'wpmind_after_request',
					'stream',
					[ 'content' => $full_content ],
					compact( 'messages', 'options' ),
					[
						'prompt_tokens'     => $in_tokens,
						'completion_tokens' => $out_tokens,
						'total_tokens'      => $in_tokens + $out_tokens,
					]
				);
				return true;
			}

			// 已建连但未出字：记失败；若本家曾出字则不回退（上面已 return）。
			$this->record_result( $try_provider, false, $latency_ms );
			$last_error = new WP_Error(
				'wpmind_stream_empty',
				sprintf( __( '服务商 %s 流式响应为空', 'wpmind' ), $try_provider )
			);
			continue;
		}

		if ( $last_error ) {
			do_action( 'wpmind_error', $last_error, 'stream', compact( 'messages', 'options' ) );
			return $last_error;
		}

		return new WP_Error( 'wpmind_stream_failed', __( '无法建立流式连接', 'wpmind' ) );
	}
}

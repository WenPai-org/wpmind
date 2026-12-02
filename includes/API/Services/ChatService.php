<?php
/**
 * Chat Service
 *
 * 处理 AI 对话和流式输出
 *
 * @package WPMind
 * @subpackage API\Services
 * @since 3.7.0
 */

declare(strict_types=1);

namespace WPMind\API\Services;

use WP_Error;
use WPMind\Provider\Health\ErrorClass;
use WPMind\Provider\Health\ErrorClassifier;
use WPMind\Provider\ProviderClient;

require_once __DIR__ . '/ChatServiceStreamTrait.php';
require_once __DIR__ . '/ChatServiceExecutionTrait.php';

/**
 * Chat Service
 *
 * @since 3.7.0
 */
class ChatService extends AbstractService {

	use ChatServiceStreamTrait;
	use ChatServiceExecutionTrait;

	/**
	 * AI 对话（核心实现）
	 *
	 * @param string|array $messages 消息
	 * @param array        $options  选项
	 * @return array|WP_Error
	 */
	public function chat( $messages, array $options = [] ) {
		$defaults = [
			'context'            => '',
			'system'             => '',
			'max_tokens'         => 1000,
			'temperature'        => 0.7,
			'model'              => 'auto',
			'provider'           => 'auto',
			'json_mode'          => false,
			'cache_ttl'          => 0,
			'tools'              => [],
			'tool_choice'        => 'auto',
			'failover_providers' => [],
		];
		$options  = wp_parse_args( $options, $defaults );

		$context = $options['context'];

		$normalized_messages = $this->normalize_messages( $messages, $options );

		$args = [
			'messages'    => $normalized_messages,
			'max_tokens'  => $options['max_tokens'],
			'temperature' => $options['temperature'],
			'json_mode'   => $options['json_mode'],
			'tools'       => $options['tools'],
			'tool_choice' => $options['tool_choice'],
		];

		$args = apply_filters( 'wpmind_chat_args', $args, $context, $messages );

		$original_model = $options['model'];
		$model_is_auto  = ( $original_model === 'auto' );

		if ( $model_is_auto ) {
			$model = $this->get_default_model();
		} else {
			$model = $original_model;
		}
		$model = apply_filters( 'wpmind_select_model', $model, $context, get_current_user_id() );

		$provider       = $this->resolve_provider( $options['provider'], $context );
		$failover_chain = $this->get_failover_chain( $provider );

		// Filter failover chain to only supported providers (e.g. vision-capable).
		if ( ! empty( $options['failover_providers'] ) ) {
			$allowed        = $options['failover_providers'];
			$failover_chain = array_values(
				array_filter(
					$failover_chain,
					function ( $p ) use ( $allowed ) {
						return in_array( $p, $allowed, true );
					}
				)
			);

			if ( empty( $failover_chain ) ) {
				return new WP_Error(
					'wpmind_no_supported_provider',
					__( '没有可用的服务商支持此请求类型', 'wpmind' )
				);
			}
		}

		if ( empty( $failover_chain ) ) {
			return new WP_Error(
				'wpmind_no_available_provider',
				__( '没有可用的 AI 服务商，请先配置并启用至少一个服务商', 'wpmind' )
			);
		}

		if ( $failover_chain[0] !== $provider ) {
			do_action( 'wpmind_provider_failover', $provider, $failover_chain[0], $context, 'preferred_unavailable' );
		}

		$cache_key    = $this->generate_cache_key( 'chat', $args, $provider, $model );
		$cache_lookup = $this->get_cached_value( $cache_key, (int) $options['cache_ttl'] );
		if ( $cache_lookup['hit'] ) {
			return $cache_lookup['value'];
		}

		// 缓存未命中、发上游请求前执行站内预算强控.
		$budget_check = $this->check_budget_before_request( $provider, (string) $context );
		if ( is_wp_error( $budget_check ) ) {
			do_action( 'wpmind_error', $budget_check, 'chat', $args );
			return $budget_check;
		}
		$budget_fallback_model = $budget_check['fallback_model'];
		if ( '' !== $budget_fallback_model ) {
			$model         = $budget_fallback_model;
			$model_is_auto = false;
		}

		do_action( 'wpmind_before_request', 'chat', $args, $context );

		$result          = null;
		$last_error      = null;
		$tried_providers = [];
		$attempts        = [];
		$budget_ms       = max( 1000, (int) get_option( 'wpmind_request_timeout', 60 ) * 1000 );
		$deadline        = (int) ( microtime( true ) * 1000 ) + $budget_ms;
		$hop_cap_ms      = 30000;

		foreach ( $failover_chain as $index => $try_provider ) {
			$remaining = $deadline - (int) ( microtime( true ) * 1000 );
			if ( $remaining <= 0 ) {
				break;
			}

			$tried_providers[] = $try_provider;

			$try_model = '' !== $budget_fallback_model
				? $budget_fallback_model
				: $this->resolve_attempt_model( $try_provider, (string) $model, $model_is_auto );

			$provider_attempts = 0;
			$max_attempts      = 2; // 每家最多 2 次
			$model_swapped     = false;

			while ( $provider_attempts < $max_attempts ) {
				$remaining = $deadline - (int) ( microtime( true ) * 1000 );
				if ( $remaining <= 0 ) {
					break 2;
				}
				$hop_timeout = max( 1, (int) floor( min( $remaining, $hop_cap_ms ) / 1000 ) );

				++$provider_attempts;
				$result = $this->execute_chat_request( $args, $try_provider, $try_model, $hop_timeout, (string) $context );

				if ( ! is_wp_error( $result ) ) {
					$failover_meta = [
						'original_provider' => $provider,
						'actual_provider'   => $try_provider,
						'tried_providers'   => $tried_providers,
						'attempts'          => $attempts,
					];
					if ( $try_provider !== $provider || count( $tried_providers ) > 1 || [] !== $attempts ) {
						$result['failover'] = $failover_meta;
					}

					if ( $try_model !== $model ) {
						$result['model_fallback'] = true;
						$result['original_model'] = $model;
					}
					break 2;
				}

				$last_error = $result;
				$error_data = $result->get_error_data();
				$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;
				$body       = is_array( $error_data ) ? (string) ( $error_data['body'] ?? '' ) : '';
				$error_class_value = is_array( $error_data ) ? (string) ( $error_data['error_class'] ?? '' ) : '';
				$retry_after = is_array( $error_data ) ? (int) ( $error_data['retry_after'] ?? 0 ) : 0;

				if ( '' !== $error_class_value ) {
					$error_class = ErrorClass::tryFrom( $error_class_value ) ?? ErrorClass::ServerError;
				} else {
					$classified  = ErrorClassifier::classify( $result, $status, $body );
					$error_class = $classified['class'];
					$retry_after = $classified['retry_after'];
				}

				$attempts[] = [
					'provider'    => $try_provider,
					'error_class' => $error_class->value,
				];

				$error_code = $result->get_error_code();
				if ( in_array( $error_code, [ 'wpmind_api_key_missing', 'wpmind_provider_not_found' ], true ) ) {
					break;
				}

				if ( ! $error_class->should_failover() ) {
					// bad_request：不回退
					break 2;
				}

				// model_unavailable：同一家换 default_model 试 1 次
				if ( ErrorClass::ModelUnavailable === $error_class && ! $model_swapped ) {
					$default_model = $this->get_current_model( $try_provider );
					if ( $default_model !== $try_model ) {
						$try_model     = $default_model;
						$model_swapped = true;
						continue;
					}
				}

				if ( ErrorClass::RateLimited === $error_class && $retry_after > 0 && $retry_after <= 2 && $provider_attempts < $max_attempts ) {
					$remaining = $deadline - (int) ( microtime( true ) * 1000 );
					$wait_ms   = min( $retry_after * 1000, max( 0, $remaining ) );
					if ( $wait_ms > 0 ) {
						usleep( $wait_ms * 1000 );
					}
					do_action( 'wpmind_retry', $try_provider, $provider_attempts, $status );
					continue;
				}

				if ( ErrorClass::ServerError === $error_class && $provider_attempts < $max_attempts ) {
					$remaining = $deadline - (int) ( microtime( true ) * 1000 );
					if ( $remaining > 0 ) {
						do_action( 'wpmind_retry', $try_provider, $provider_attempts, $status );
						continue;
					}
				}

				break; // 换下一家
			}

			// 准备跳到下一家
			$next = $failover_chain[ $index + 1 ] ?? null;
			if ( null !== $next ) {
				$last_class = $attempts[ count( $attempts ) - 1 ]['error_class'] ?? 'server_error';
				do_action( 'wpmind_provider_failover', $try_provider, $next, $context, $last_class );
			}
		}

		if ( is_wp_error( $result ) && [] !== $attempts ) {
			$data = $result->get_error_data();
			if ( ! is_array( $data ) ) {
				$data = [];
			}
			$data['failover'] = [
				'original_provider' => $provider,
				'tried_providers'   => $tried_providers,
				'attempts'          => $attempts,
			];
			$result = new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
		}

		if ( is_wp_error( $result ) ) {
			do_action( 'wpmind_error', $result, 'chat', $args );
			return $result;
		}

		if ( ! is_array( $result ) ) {
			$fallback_error = $last_error instanceof WP_Error
				? $last_error
				: new WP_Error(
					'wpmind_no_available_provider',
					__( '没有可用的 AI 服务商，或请求已超出预算时间', 'wpmind' )
				);
			do_action( 'wpmind_error', $fallback_error, 'chat', $args );
			return $fallback_error;
		}

		$result = apply_filters( 'wpmind_chat_response', $result, $args, $context );

		$usage = $result['usage'] ?? [];
		do_action( 'wpmind_after_request', 'chat', $result, $args, $usage );

		$has_cacheable_payload = ! is_wp_error( $result ) && is_array( $result )
			&& ( '' !== trim( (string) ( $result['content'] ?? '' ) ) || ! empty( $result['tool_calls'] ) );
		if ( $has_cacheable_payload ) {
			$this->set_cached_value(
				$cache_key,
				$result,
				(int) $options['cache_ttl'],
				[
					'type'     => 'chat',
					'context'  => $context,
					'provider' => $provider,
					'model'    => $model,
				]
			);
		}

		return $result;
	}
}

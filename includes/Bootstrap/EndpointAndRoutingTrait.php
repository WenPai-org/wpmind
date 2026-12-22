<?php
/**
 * WPMind 端点加载、路由过滤与核心 AI Client 钩子 Trait.
 *
 * @package WPMind\Bootstrap
 */

declare( strict_types=1 );

namespace WPMind\Bootstrap;

use WPMind\Admin;
use WPMind\Failover;
use WPMind\Provider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 自定义端点初始化、钩子注册、偏好模型过滤与核心 AI 事件捕获.
 */
trait EndpointAndRoutingTrait {

	/**
	 * 加载自定义端点配置
	 *
	 * Endpoint schema v2 起通过 EndpointRepository 读取（迁移后读 wpmind_custom_endpoints_v2，迁移前按旧 option 现场转换），
	 * 再和代码默认值拼成旧的数组结构，供模板、服务层和第三方继续使用。
	 */
	private function load_custom_endpoints(): void {
		// 后台首次构造 ModelCatalog 前先让 RemoteCatalog 有机会刷新，避免过期后首个请求读旧表.
		if ( is_admin() && ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) ) {
			Provider\Catalog\RemoteCatalog::schedule_refresh_if_stale();
		}

		$repository = new Provider\EndpointRepository();
		$defaults   = $this->get_default_endpoints();

		$this->custom_endpoints = [];
		foreach ( $defaults as $key => $default ) {
			$endpoint = $repository->get( $key );

			$merged                      = $default;
			$merged['enabled']           = $endpoint->enabled;
			$merged['api_key']           = $endpoint->api_key;
			$merged['custom_base_url']   = $endpoint->custom_base_url;
			$merged['models']            = [] !== $endpoint->models ? $endpoint->models : $default['models'];
			$merged['default_model']     = $endpoint->default_model;
			$merged['key_meta']          = $endpoint->key_meta;
			$merged['needs_reconfigure'] = $endpoint->needs_reconfigure;
			$merged['resolved_base_url'] = $repository->resolved_base_url( $key );

			$this->custom_endpoints[ $key ] = $merged;
		}
	}

	/**
	 * 获取默认端点配置
	 *
	 * 兼容外壳：签名和返回结构保持 0.12 不变（模板、AdminPage 和第三方在调）。
	 * 元数据来自 ProviderDefinitions，模型来自 ModelCatalog 推荐列表（不含 retired）。
	 *
	 * @return array
	 */
	public function get_default_endpoints(): array {
		$catalog   = Provider\Catalog\ModelCatalog::instance();
		$endpoints = [];
		foreach ( Provider\ProviderDefinitions::all() as $key => $definition ) {
			$endpoint = [
				'name'         => $definition['name'],
				'display_name' => $definition['display_name'],
				'icon'         => $definition['icon'],
				'base_url'     => $definition['base_url'],
				'models'       => $catalog->recommended_ids( $key ),
				'enabled'      => false,
				'api_key'      => '',
			];
			if ( ! empty( $definition['is_official'] ) ) {
				$endpoint['is_official'] = true;
			}
			if ( ! empty( $definition['is_cloud'] ) ) {
				$endpoint['is_cloud'] = true;
			}
			$endpoints[ $key ] = $endpoint;
		}
		return $endpoints;
	}

	/**
	 * 初始化钩子
	 */
	private function init_hooks(): void {
		// 翻译加载挂在 init 优先级 1（符合 WP 6.7+ 规范）.
		add_action( 'init', [ $this, 'load_textdomain' ], 1 );

		// 文派套件集成（文件存在时加载并初始化）.
		$suite_integration = WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration.php';
		if ( file_exists( $suite_integration ) ) {
			require_once $suite_integration;
			if ( class_exists( '\\WPMind\\Admin\\SuiteIntegration' ) ) {
				\WPMind\Admin\SuiteIntegration::init();
			}
		}

		// 管理后台.
		if ( is_admin() || wp_doing_ajax() ) {
			Admin\AdminBoot::instance()->init();
		}

		// AI 过滤器 - 对齐官方 WordPress AI 插件 filter hook.
		add_filter( 'ai_experiments_preferred_models_for_text_generation', [ $this, 'filter_preferred_models' ] );
		add_filter( 'wp_ai_client_default_request_timeout', [ $this, 'filter_request_timeout' ] );

		// WP 7.0+ core AI prompt & WP 7.2+ embedding lifecycle hooks (usage capture + anti-double-counting).
		add_action( 'wp_ai_client_before_generate_result', [ $this, 'on_before_core_ai_call' ] );
		add_action( 'wp_ai_client_after_generate_result', [ $this, 'capture_core_ai_usage' ] );
		add_action( 'wp_ai_client_before_generate_embedding', [ $this, 'on_before_core_ai_call' ] );
		add_action( 'wp_ai_client_after_generate_embedding', [ $this, 'capture_core_embedding_usage' ] );

		$this->init_mcp_gateway();

		// 图像生成能力.
		add_filter( 'ai_experiments_image_generation_handler', [ $this, 'handle_image_generation' ], 10, 2 );

		// HTTP API 钩子 - 追踪 AI 请求结果.
		add_action( 'http_api_debug', [ $this, 'track_ai_request_result' ], 10, 5 );

		// 智能路由集成.
		$this->init_routing_hooks();
	}

	/**
	 * 初始化智能路由钩子
	 *
	 * @since 3.2.0
	 */
	private function init_routing_hooks(): void {
		// 初始化路由钩子（类通过 autoloader 自动加载）.
		\WPMind\Routing\RoutingHooks::instance();
	}


	/**
	 * 过滤首选模型
	 *
	 * 集成故障转移：排除熔断中的 Provider
	 *
	 * @param array $models 现有模型列表.
	 * @return array 合并后的模型列表
	 */
	public function filter_preferred_models( array $models ): array {
		$custom_models = [];
		$failover      = Failover\FailoverManager::instance();

		foreach ( $this->custom_endpoints as $key => $endpoint ) {
			if ( empty( $endpoint['enabled'] ) || empty( $endpoint['api_key'] ) ) {
				continue;
			}

			// 检查熔断器状态，排除不可用的 Provider（使用只读方法避免状态转换）.
			$breaker = $failover->get_circuit_breaker( $key );
			if ( $breaker && ! $breaker->is_available_read_only() ) {
				continue;
			}

			$catalog   = Provider\Catalog\ModelCatalog::instance();
			$model_ids = (array) $endpoint['models'];
			if ( [] === $model_ids ) {
				$default = $endpoint['default_model'] ?? '';
				if ( is_string( $default ) && '' !== $default ) {
					$model_ids = [ $default ];
				} else {
					$model_ids = $catalog->recommended_ids( $key );
				}
			}
			foreach ( $model_ids as $model ) {
				$model = trim( (string) $model );
				if ( '' === $model ) {
					continue;
				}
				$resolved = $catalog->resolve( $key, $model );
				if ( '' === $resolved->model ) {
					continue;
				}
				$meta = $catalog->model_meta( $key, $resolved->model );
				if ( is_array( $meta ) && 'retired' === ( $meta['status'] ?? '' ) ) {
					continue;
				}
				$custom_models[] = [ $key, $resolved->model ];
			}
		}

		return array_merge( $custom_models, $models );
	}

	/**
	 * 过滤请求超时
	 *
	 * @param int $timeout 默认超时.
	 * @return int 配置的超时值
	 */
	public function filter_request_timeout( int $timeout ): int {
		$custom_timeout = get_option( 'wpmind_request_timeout' );
		return ! empty( $custom_timeout ) ? (int) $custom_timeout : $timeout;
	}


	/**
	 * Track entry into a WP 7.0+ Core AI Client prompt or WP 7.2+ embedding call.
	 *
	 * Prevents http_api_debug from double-counting token usage and failover state
	 * when the underlying HTTP request completes.
	 *
	 * @param mixed $event Optional BeforeGenerateResultEvent or BeforeGenerateEmbeddingEvent.
	 * @since 0.16.0
	 */
	public function on_before_core_ai_call( $event = null ): void {
		unset( $event );
		++self::$core_ai_depth;
		self::$core_ai_start_times[] = microtime( true );
	}

	/**
	 * Capture token usage from WP 7.0 core AI prompt calls into Cost Control.
	 *
	 * WP 7.0 dispatches AfterGenerateResultEvent after every AI call made
	 * through wp_ai_client_prompt(). This hook records the token usage once
	 * while http_api_debug skips in-flight core AI calls.
	 *
	 * @param object $event AfterGenerateResultEvent from WP 7.0 core.
	 * @since 4.2.0
	 */
	public function capture_core_ai_usage( $event ): void {
		$this->capture_core_ai_event_usage( $event, 'wp_core_ai' );
	}

	/**
	 * Capture token usage from WP 7.2+ core AI embedding calls into Cost Control.
	 *
	 * @param object $event AfterGenerateEmbeddingEvent from WP 7.2 core.
	 * @since 0.16.0
	 */
	public function capture_core_embedding_usage( $event ): void {
		$this->capture_core_ai_event_usage( $event, 'wp_core_embedding' );
	}

	/**
	 * Shared handler for AfterGenerateResultEvent and AfterGenerateEmbeddingEvent.
	 *
	 * @param object $event   Core AI Client after-generate event object.
	 * @param string $context Usage context tag (wp_core_ai or wp_core_embedding).
	 * @return void
	 */
	private function capture_core_ai_event_usage( $event, string $context ): void {
		$latency_ms = 0;
		if ( self::$core_ai_depth > 0 ) {
			--self::$core_ai_depth;
		}
		$start = array_pop( self::$core_ai_start_times );
		if ( is_float( $start ) ) {
			$latency_ms = max( 0, (int) round( ( microtime( true ) - $start ) * 1000 ) );
		}

		if ( ! is_object( $event ) ) {
			return;
		}

		$provider_id = '';
		$model_name  = '';

		try {
			$model       = $event->getModel();
			$provider_id = (string) $model->providerMetadata()->getId();
			$model_name  = (string) $model->metadata()->getName();
		} catch ( \Throwable $e ) {
			return;
		}

		if ( '' !== $provider_id && 0 === self::$sdk_call_depth && class_exists( Failover\FailoverManager::class ) ) {
			Failover\FailoverManager::instance()->record_result( $provider_id, true, $latency_ms );
		}

		$input_tokens  = 0;
		$output_tokens = 0;

		try {
			$result = $event->getResult();
			$usage  = $result->getTokenUsage();
			if ( null !== $usage ) {
				$input_tokens  = max( 0, (int) $usage->getPromptTokens() );
				$output_tokens = max( 0, (int) $usage->getCompletionTokens() );
				if ( 0 === $input_tokens && 0 === $output_tokens && method_exists( $usage, 'getTotalTokens' ) ) {
					$input_tokens = max( 0, (int) $usage->getTotalTokens() );
				}
			}
		} catch ( \Throwable $e ) {
			return;
		}

		if ( $input_tokens > 0 || $output_tokens > 0 ) {
			/** This action is documented in modules/cost-control/CostControlModule.php */
			do_action(
				'wpmind_usage_record',
				$provider_id,
				$model_name,
				$input_tokens,
				$output_tokens,
				$latency_ms,
				$context,
				Provider\WenpaiCloud::payer_for( $provider_id )
			);
		}
	}

	/**
	 * Initialize MCP Gateway.
	 *
	 * @return void
	 */
	private function init_mcp_gateway(): void {
		if ( ! class_exists( '\WPMind\MCP\Gateway' ) ) {
			return;
		}

		\WPMind\MCP\Gateway::instance()->init();
	}
}

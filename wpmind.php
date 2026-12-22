<?php
/**
 * Plugin Name: 文派心思
 * Plugin URI: https://wpcy.com/mind
 * Description: 文派心思（WPMind）：多模型站内 AI 网关与内容智能中枢，统一管理国内外模型路由、预算控费、精确缓存与寻鹿 GEO 搜索优化。
 * Version: 0.12.0
 * Author: 文派开源
 * Author URI: https://wpcy.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wpmind
 * Domain Path: /languages
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Update URI: https://updates.wenpai.net
 *
 * @package WPMind
 */

declare( strict_types=1 );

namespace WPMind;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 插件常量（防止重复定义）
if ( ! defined( 'WPMIND_VERSION' ) ) {
	define( 'WPMIND_VERSION', '0.12.0' );
}
if ( ! defined( 'WPMIND_PLUGIN_FILE' ) ) {
	define( 'WPMIND_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'WPMIND_PLUGIN_DIR' ) ) {
	define( 'WPMIND_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'WPMIND_PLUGIN_URL' ) ) {
	define( 'WPMIND_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'WPMIND_PLUGIN_BASENAME' ) ) {
	define( 'WPMIND_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}
// Alias for module compatibility.
if ( ! defined( 'WPMIND_PATH' ) ) {
	define( 'WPMIND_PATH', WPMIND_PLUGIN_DIR );
}
// Per-site DB schema version (integer, decoupled from the plugin version; +1 when routes or tables change).
if ( ! defined( 'WPMIND_DB_VERSION' ) ) {
	define( 'WPMIND_DB_VERSION', 2 );
}

/**
 * 插件主类
 *
 * @since 1.0.0
 */
final class WPMind {

	/**
	 * 全仓调度的 WP-Cron 钩子清单（停用与卸载统一清理）.
	 *
	 * @var list<string>
	 */
	public const CRON_HOOKS = [
		'wpmind_refresh_remote_catalog',
		'wpmind_health_check',
		'wpmind_generate_auto_meta',
		'wpmind_generate_alt_text',
		'wpmind_check_nsfw_attachment',
	];

	/**
	 * 单例实例
	 *
	 * @var WPMind|null
	 */
	private static ?WPMind $instance = null;

	/**
	 * 自定义端点配置
	 *
	 * @var array
	 */
	private array $custom_endpoints = [];

	/**
	 * In-flight WP 7.0+ Core AI Client call depth (prompt + embedding).
	 *
	 * @var int
	 */
	private static int $core_ai_depth = 0;

	/**
	 * Start timestamps (microtime(true)) for active WP Core AI Client calls.
	 *
	 * @var list<float>
	 */
	private static array $core_ai_start_times = [];

	/**
	 * In-flight WPMind SDKAdapter call depth (prevents duplicate failover recording).
	 *
	 * @var int
	 */
	private static int $sdk_call_depth = 0;

	/**
	 * Saved core AI depths before entering SDKAdapter calls for exception-safe cleanup.
	 *
	 * @var list<int>
	 */
	private static array $sdk_saved_core_depths = [];

	/**
	 * Mark entry into an SDKAdapter call (paired with end_sdk_call() in finally).
	 *
	 * @return void
	 */
	public static function begin_sdk_call(): void {
		self::$sdk_saved_core_depths[] = self::$core_ai_depth;
		++self::$sdk_call_depth;
	}

	/**
	 * Mark exit from an SDKAdapter call and restore any leaked core AI depth on error.
	 *
	 * @return void
	 */
	public static function end_sdk_call(): void {
		if ( self::$sdk_call_depth > 0 ) {
			--self::$sdk_call_depth;
		}
		$saved_depth = array_pop( self::$sdk_saved_core_depths );
		if ( is_int( $saved_depth ) && self::$core_ai_depth > $saved_depth ) {
			self::$core_ai_depth       = $saved_depth;
			self::$core_ai_start_times = array_slice( self::$core_ai_start_times, 0, $saved_depth );
		}
	}

	/**
	 * Whether execution is currently inside a WP 7.0+ Core AI Client call.
	 *
	 * @return bool
	 */
	public static function is_in_core_ai_call(): bool {
		return self::$core_ai_depth > 0;
	}

	/**
	 * Reset in-flight core AI / SDK tracking counters (for unit tests).
	 *
	 * @return void
	 */
	public static function reset_core_ai_tracking(): void {
		self::$core_ai_depth         = 0;
		self::$core_ai_start_times   = [];
		self::$sdk_call_depth        = 0;
		self::$sdk_saved_core_depths = [];
	}

	/**
	 * 获取单例实例
	 *
	 * @return WPMind
	 */
	public static function instance(): WPMind {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * 构造函数
	 */
	private function __construct() {
		$this->load_core();
		$this->load_custom_endpoints();
		$this->load_public_api();
		$this->load_modules();
		$this->init_hooks();
	}

	/**
	 * 加载核心类
	 *
	 * @since 3.2.0
	 */
	private function load_core(): void {
		require_once WPMIND_PLUGIN_DIR . 'includes/Core/ModuleInterface.php';
		require_once WPMIND_PLUGIN_DIR . 'includes/Core/ModuleLoader.php';
	}

	/**
	 * 加载公共 API
	 *
	 * @since 2.5.0
	 */
	private function load_public_api(): void {
		// 加载公共 API 类（ErrorHandler 必须在 PublicAPI 之前加载）
		require_once WPMIND_PLUGIN_DIR . 'includes/API/ErrorHandler.php';
		require_once WPMIND_PLUGIN_DIR . 'includes/API/PublicAPI.php';
		require_once WPMIND_PLUGIN_DIR . 'includes/API/functions.php';

		// 初始化 API 单例
		\WPMind\API\PublicAPI::instance();

		// 开发环境：加载测试端点
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && file_exists( WPMIND_PLUGIN_DIR . 'tests/ajax-test-endpoint.php' ) ) {
			define( 'WPMIND_DEV_MODE', true );
			require_once WPMIND_PLUGIN_DIR . 'tests/ajax-test-endpoint.php';
		}
	}

	/**
	 * 加载模块
	 *
	 * @since 3.2.0
	 */
	private function load_modules(): void {
		$module_loader = \WPMind\Core\ModuleLoader::instance();
		$module_loader->init();

		/**
		 * Fires after all modules are loaded.
		 *
		 * @since 3.2.0
		 */
		do_action( 'wpmind_loaded' );
	}

	/**
	 * 禁止克隆
	 */
	private function __clone() {}

	/**
	 * 禁止反序列化
	 *
	 * @throws \Exception 禁止反序列化
	 */
	public function __wakeup() {
		throw new \Exception( 'Cannot unserialize singleton' );
	}

	/**
	 * 加载翻译文件（挂在 init 优先级 1，避免 WP 6.7+ JIT 警告）。
	 *
	 * @since 1.1.0
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'wpmind',
			false,
			dirname( plugin_basename( WPMIND_PLUGIN_FILE ) ) . '/languages'
		);
	}

	// Default models now come from Provider\Catalog\ModelCatalog (bundled models.json).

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

		// 管理后台
		if ( is_admin() || wp_doing_ajax() ) {
			Admin\AdminBoot::instance()->init();
		}

		// AI 过滤器 - 对齐官方 WordPress AI 插件 filter hook
		add_filter( 'ai_experiments_preferred_models_for_text_generation', [ $this, 'filter_preferred_models' ] );
		add_filter( 'wp_ai_client_default_request_timeout', [ $this, 'filter_request_timeout' ] );

		// WP 7.0+ core AI prompt & WP 7.2+ embedding lifecycle hooks (usage capture + anti-double-counting).
		add_action( 'wp_ai_client_before_generate_result', [ $this, 'on_before_core_ai_call' ] );
		add_action( 'wp_ai_client_after_generate_result', [ $this, 'capture_core_ai_usage' ] );
		add_action( 'wp_ai_client_before_generate_embedding', [ $this, 'on_before_core_ai_call' ] );
		add_action( 'wp_ai_client_after_generate_embedding', [ $this, 'capture_core_embedding_usage' ] );

		$this->init_mcp_gateway();

		// 图像生成能力
		add_filter( 'ai_experiments_image_generation_handler', [ $this, 'handle_image_generation' ], 10, 2 );

		// HTTP API 钩子 - 追踪 AI 请求结果
		add_action( 'http_api_debug', [ $this, 'track_ai_request_result' ], 10, 5 );

		// 智能路由集成
		$this->init_routing_hooks();
	}

	/**
	 * 初始化智能路由钩子
	 *
	 * @since 3.2.0
	 */
	private function init_routing_hooks(): void {
		// 初始化路由钩子（类通过 autoloader 自动加载）
		\WPMind\Routing\RoutingHooks::instance();
	}


	/**
	 * 过滤首选模型
	 *
	 * 集成故障转移：排除熔断中的 Provider
	 *
	 * @param array $models 现有模型列表
	 * @return array 合并后的模型列表
	 */
	public function filter_preferred_models( array $models ): array {
		$custom_models = [];
		$failover      = Failover\FailoverManager::instance();

		foreach ( $this->custom_endpoints as $key => $endpoint ) {
			if ( empty( $endpoint['enabled'] ) || empty( $endpoint['api_key'] ) ) {
				continue;
			}

			// 检查熔断器状态，排除不可用的 Provider（使用只读方法避免状态转换）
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
	 * @param int $timeout 默认超时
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

	/**
	 * 处理图像生成请求
	 *
	 * 连接 AI Experiments Image Generation 能力与 WPMind 图像路由器
	 *
	 * @param mixed  $result 原始结果
	 * @param string $prompt 图像生成提示词
	 * @return array 图像生成结果
	 * @since 2.4.0
	 */
	public function handle_image_generation( $result, string $prompt ): array {
		// 如果已有结果，直接返回
		if ( ! empty( $result ) && is_array( $result ) && ! empty( $result['url'] ) ) {
			return $result;
		}

		// 检查是否有可用的图像服务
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

		// 使用图像路由器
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
	 * @param array|\WP_Error $response HTTP 响应或错误
	 * @param string          $context  请求上下文
	 * @param string          $class    传输类名
	 * @param array           $parsed_args 请求参数
	 * @param string          $url      请求 URL
	 * @since 1.5.0
	 */
	public function track_ai_request_result( $response, string $context, string $class, array $parsed_args, string $url ): void {
		// 只处理响应阶段
		if ( $context !== 'response' ) {
			return;
		}

		// 跳过已标记的请求（避免与手动 record_result 双重计数）
		if ( ! empty( $parsed_args['_wpmind_skip_tracking'] ) ) {
			return;
		}

		// 识别 AI Provider
		$provider = $this->identify_provider_from_url( $url );
		if ( ! $provider ) {
			return;
		}

		// 计算延迟（从请求开始时间，如果可用）
		$latency_ms = 0;
		if ( isset( $parsed_args['_wpmind_start_time'] ) ) {
			$latency_ms = (int) ( ( microtime( true ) - $parsed_args['_wpmind_start_time'] ) * 1000 );
		}

		// 判断成功/失败
		$success = false;
		if ( ! is_wp_error( $response ) ) {
			$status_code = wp_remote_retrieve_response_code( $response );
			$success     = ( $status_code >= 200 && $status_code < 300 );
		}

		// WP 7.0+ Core AI Client 调用内：成功时交由 after_generate_* 单次记账与熔断更新，
		// 失败时（after_generate_* 不会触发）在此归零深度并在非 SDKAdapter 路径记一次失败。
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

		// 记录 Token 用量
		if ( $success ) {
			$this->track_token_usage( $response, $provider, $latency_ms );
		}

		// SDKAdapter 路径由 ChatService 统一调用 record_result()，避免重复记录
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
	 * @param array  $response HTTP 响应
	 * @param string $provider Provider ID
	 * @param int    $latency_ms 延迟（毫秒）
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

		// 提取 usage 信息
		$usage = $data['usage'] ?? null;
		if ( ! $usage ) {
			return;
		}

		// 兼容不同 Provider 的格式
		// OpenAI/国内服务: prompt_tokens / completion_tokens
		// Anthropic: input_tokens / output_tokens
		$input_tokens  = (int) ( $usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0 );
		$output_tokens = (int) ( $usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0 );

		// 验证 tokens 非负
		$input_tokens  = max( 0, $input_tokens );
		$output_tokens = max( 0, $output_tokens );

		if ( $input_tokens === 0 && $output_tokens === 0 ) {
			return;
		}

		// 提取模型名称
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
	 * @param string $url 请求 URL
	 * @return string|null Provider ID 或 null
	 */
	private function identify_provider_from_url( string $url ): ?string {
		// 默认域名模式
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

		// 回退到默认域名模式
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
	 * 获取自定义端点配置
	 *
	 * @return array 端点配置
	 */
	public function get_custom_endpoints(): array {
		return $this->custom_endpoints;
	}

	/**
	 * 检查端点是否已配置 API Key（含锁 Key、Connectors 回退与官方算力令牌）。
	 *
	 * @param string $endpoint_key 端点标识.
	 * @return bool 是否已配置
	 * @since 1.2.0
	 */
	public function has_api_key( string $endpoint_key ): bool {
		return ( new Provider\EndpointRepository() )->has_api_key( $endpoint_key );
	}

	/**
	 * 获取指定端点的 API Key（含锁 Key、Connectors 回退与官方算力令牌）。
	 *
	 * @param string $endpoint_key 端点标识.
	 * @return string API Key
	 * @since 1.1.0
	 */
	public function get_api_key( string $endpoint_key ): string {
		return ( new Provider\EndpointRepository() )->get_api_key( $endpoint_key );
	}

	/**
	 * 检查端点是否可用（已启用且有可用凭证）。
	 *
	 * @param string $endpoint_key 端点标识.
	 * @return bool 是否可用
	 * @since 1.1.0
	 */
	public function is_endpoint_available( string $endpoint_key ): bool {
		return ( new Provider\EndpointRepository() )->get( $endpoint_key )->is_usable();
	}

	/**
	 * 清理当前站点的全部 WPMind Cron 定时任务（含带参单次事件）.
	 */
	public static function clear_scheduled_hooks(): void {
		$hooks = [
			'wpmind_refresh_remote_catalog',
			'wpmind_health_check',
			'wpmind_generate_auto_meta',
			'wpmind_generate_alt_text',
			'wpmind_check_nsfw_attachment',
		];
		foreach ( $hooks as $hook ) {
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

/**
 * 获取插件实例
 *
 * @return WPMind 插件实例
 */
function wpmind(): WPMind {
	return WPMind::instance();
}

// Deferred rewrite flush; activation/deactivation hooks use it too, so load it here.
require_once WPMIND_PLUGIN_DIR . 'includes/Core/RewriteFlush.php';

/**
 * 插件激活钩子
 *
 * @since 1.1.0
 */
function activate(): void {
	if ( false === get_option( 'wpmind_installed_version' ) ) {
		add_option( 'wpmind_installed_version', WPMIND_VERSION, '', false );
	} else {
		update_option( 'wpmind_installed_version', WPMIND_VERSION, false );
	}

	if ( false === get_option( 'wpmind_request_timeout' ) ) {
		add_option( 'wpmind_request_timeout', 60, '', false ); // autoload = false.
	}

	// 版本化数据迁移（自动更新不会走到这里，所以 plugins_loaded 上也挂了一份）.
	Provider\Migrations\Migrator::maybe_run();

	// Schedule rewrite rules flush for after plugin is fully loaded.
	// This ensures module routes are registered before flushing.
	\WPMind\Core\RewriteFlush::request_flush();
}
register_activation_hook( WPMIND_PLUGIN_FILE, __NAMESPACE__ . '\\activate' );

require_once WPMIND_PLUGIN_DIR . 'includes/Core/SiteDefaults.php';

/**
 * Preserve legacy module behavior once when upgrading from pre-0.12 releases.
 * Sites created while network-active are stamped as fresh installs.
 */
function maybe_upgrade_module_defaults(): void {
	\WPMind\Core\SiteDefaults::maybe_upgrade_module_defaults();
}
\WPMind\Core\SiteDefaults::register_hooks();

/**
 * 版本化数据迁移（endpoint schema v2 起）。
 *
 * 自动更新不触发激活钩子，所以在 plugins_loaded:2 懒执行：没有待办时只多一次
 * get_option 比较；数据形状仍是旧版（比如降级到 0.12 又保存过）时会重新迁移。
 *
 * @since endpoint schema v2
 */
function maybe_run_migrations(): void {
	Provider\Migrations\Migrator::maybe_run();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\maybe_run_migrations', 2 );

/**
 * 后台再按数据检查一次（回滚后在旧版本里改过设置 → 重新迁移）。
 */
function maybe_run_migrations_admin(): void {
	Provider\Migrations\Migrator::maybe_run_admin();
}
add_action( 'admin_init', __NAMESPACE__ . '\\maybe_run_migrations_admin' );

/**
 * Register provider health-check cron (disabled by default).
 *
 * @since 0.13.0
 */
function register_provider_health_cron(): void {
	\WPMind\Provider\Health\HealthChecker::register_cron();
}

/**
 * Register AI Client environment Site Health checks (no keys).
 */
function register_ai_client_site_health(): void {
	Provider\Compat\SiteHealth::register();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\register_ai_client_site_health', 30 );
add_action( 'plugins_loaded', __NAMESPACE__ . '\register_provider_health_cron', 31 );
// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- interval defined in HealthChecker::cron_schedules.
add_filter( 'cron_schedules', array( '\WPMind\Provider\Health\HealthChecker', 'cron_schedules' ) );

/**
 * 插件停用钩子
 *
 * @param bool $network_wide 是否为多站点网络级停用.
 * @since 1.1.0
 */
function deactivate( bool $network_wide = false ): void {
	// Drop the stored rules; core rebuilds them without WPMind routes on the next request.
	// Flushing here would write the still-registered routes back.
	WPMind::deactivate( $network_wide );
}
register_deactivation_hook( WPMIND_PLUGIN_FILE, [ WPMind::class, 'deactivate' ] );

// 初始化插件
add_action( 'plugins_loaded', __NAMESPACE__ . '\\wpmind' );

// Deferred rewrite flush: route-related option changes only set a per-site flag;
// the single consumer runs on wp_loaded (after every module's init, before
// admin_init and parse_request), deletes the flag, then soft flushes.
\WPMind\Core\RewriteFlush::register_hooks();

/**
 * Per-site db_version upgrade; runs after modules load (plugins_loaded/10).
 */
function maybe_upgrade_db(): void {
	\WPMind\Core\RewriteFlush::maybe_upgrade_db( (int) WPMIND_DB_VERSION );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\maybe_upgrade_db', 20 );

/**
 * PSR-4 自动加载器
 *
 * @since 1.3.0
 */
spl_autoload_register(
	function ( string $class ): void {
		// WPMind 根命名空间
		$prefix = 'WPMind\\';
		$len    = strlen( $prefix );

		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
				return;
		}

		// 获取相对类名
		$relative_class = substr( $class, $len );

		// 转换为文件路径
		$file = WPMIND_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( file_exists( $file ) ) {
			require $file;
		}
	}
);

// 加载 WenPai 更新器（跨插件共享组件，不走 PSR-4）
require_once WPMIND_PLUGIN_DIR . 'includes/class-wenpai-updater.php';

// wenpai-admin-ui kit（lib/ 回吃；load.php 只注册候选，plugins_loaded 取最高 VERSION）
if ( file_exists( WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/load.php' ) ) {
	require_once WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/load.php';
}
if ( file_exists( WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/core/load.php' ) ) {
	require_once WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/core/load.php';
}

/**
 * Register WPMind Cloud Bridge self-updater after PluginCore SemVer boot (priority 0).
 *
 * @since 0.16.0
 */
function register_updater(): void {
	new \WPMind_Updater( WPMIND_PLUGIN_BASENAME, WPMIND_VERSION );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\register_updater', 5 );

// 加载 Provider 注册模块
require_once WPMIND_PLUGIN_DIR . 'includes/Providers/register.php';

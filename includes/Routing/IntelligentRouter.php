<?php
/**
 * Intelligent Router - 智能路由器
 *
 * 基于策略的 Provider 路由选择
 *
 * @package WPMind
 * @since 1.9.0
 */

declare(strict_types=1);

namespace WPMind\Routing;

use WPMind\Routing\Strategies\AvailabilityStrategy;
use WPMind\Routing\Strategies\CompositeStrategy;
use WPMind\Routing\Strategies\CostStrategy;
use WPMind\Routing\Strategies\LatencyStrategy;
use WPMind\Routing\Strategies\LoadBalancedStrategy;

class IntelligentRouter {

	private static ?IntelligentRouter $instance = null;

	/** @var array<string, RoutingStrategyInterface> 已注册的策略 */
	private array $strategies = [];

	/** @var string 当前激活的策略名称 */
	private string $activeStrategy = 'balanced';

	/** @var array Provider 配置 */
	private array $providers = [];

	/**
	 * 获取单例实例
	 */
	public static function instance(): IntelligentRouter {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_default_strategies();
		$this->load_providers();
		$this->load_settings();
	}

	/**
	 * 注册默认策略
	 */
	private function register_default_strategies(): void {
		// 复合策略（推荐）
		$this->register_strategy( CompositeStrategy::create_balanced() );      // 平衡策略
		$this->register_strategy( CompositeStrategy::create_performance() );   // 性能优先
		$this->register_strategy( CompositeStrategy::create_economic() );      // 经济策略

		// 基础策略
		$this->register_strategy( new LoadBalancedStrategy() );               // 负载均衡

		/**
		 * 允许第三方注册自定义路由策略
		 *
		 * @since 3.7.0
		 * @param IntelligentRouter $router 路由器实例
		 */
		do_action( 'wpmind_register_routing_strategies', $this );
	}

	/**
	 * 加载 Provider 配置（统一走 EndpointRepository，识别锁 Key、Connectors 回退与官方算力）。
	 */
	private function load_providers(): void {
		$endpoints = [];
		if ( class_exists( '\\WPMind\\Provider\\EndpointRepository' ) ) {
			$repo = new \WPMind\Provider\EndpointRepository();
			foreach ( $repo->enabled() as $id => $endpoint ) {
				$def              = \WPMind\Provider\ProviderDefinitions::get( $id ) ?? [];
				$endpoints[ $id ] = [
					'name'            => $def['name'] ?? $id,
					'display_name'    => $def['display_name'] ?? $id,
					'enabled'         => $endpoint->enabled,
					'api_key'         => $endpoint->api_key,
					'custom_base_url' => $endpoint->custom_base_url,
					'models'          => $endpoint->models,
					'default_model'   => $endpoint->default_model,
					'is_cloud'        => ! empty( $def['is_cloud'] ),
				];
			}
		} elseif ( function_exists( 'WPMind\\wpmind' ) ) {
			$endpoints = \WPMind\wpmind()->get_custom_endpoints();
		}

		foreach ( $endpoints as $id => $config ) {
			if ( ! empty( $config['enabled'] ) && ! empty( $config['api_key'] ) ) {
				$this->providers[ $id ] = $config;
			}
		}
	}

	/**
	 * 加载路由设置
	 */
	private function load_settings(): void {
		$settings = get_option( 'wpmind_routing_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$strategy = isset( $settings['strategy'] ) && is_string( $settings['strategy'] ) ? $settings['strategy'] : '';

		if ( class_exists( '\\WPMind\\Multisite\\MultisiteStore' ) ) {
			if ( \WPMind\Multisite\MultisiteStore::is_key_locked( 'wpmind_routing_strategy' ) || '' === $strategy ) {
				$effective = \WPMind\Multisite\MultisiteStore::read_effective_option( 'wpmind_routing_strategy', 'balanced' );
				if ( is_string( $effective ) && '' !== $effective ) {
					$strategy = $effective;
				}
			}
		}

		$normalized = self::map_legacy_strategy( $strategy );
		// 验证策略是否存在，否则回退到默认
		if ( ! isset( $this->strategies[ $normalized ] ) ) {
			$normalized = 'balanced';
		}
		if ( isset( $settings['strategy'] ) && $settings['strategy'] !== $normalized ) {
			$settings['strategy'] = $normalized;
			update_option( 'wpmind_routing_settings', $settings );
		}

		$this->activeStrategy = $normalized;
	}

	/**
	 * 获取全部已注册路由策略的「键值 => 中文显示名」映射（供多站点与后台统一复用）。
	 *
	 * @return array<string, string>
	 */
	public static function get_strategies(): array {
		$strategies = self::instance()->get_available_strategies();
		$out        = [];
		foreach ( $strategies as $key => $info ) {
			$out[ (string) $key ] = (string) $info['display_name'];
		}
		return $out;
	}

	/**
	 * 将历史遗留路由策略键名平滑映射到当前合法策略键。
	 *
	 * @param string $strategy Raw strategy key.
	 * @return string
	 */
	public static function map_legacy_strategy( string $strategy ): string {
		$key = sanitize_key( $strategy );
		$map = [
			'cost'         => 'economic',
			'latency'      => 'performance',
			'composite'    => 'balanced',
			'availability' => 'balanced',
			'manual'       => 'balanced',
		];
		return $map[ $key ] ?? $key;
	}

	/**
	 * 规范化并校验路由策略键值，非法值统一回退到 balanced。
	 *
	 * @param string $strategy Candidate strategy key.
	 * @return string
	 */
	public static function normalize_strategy( string $strategy ): string {
		$mapped = self::map_legacy_strategy( $strategy );
		$valid  = self::get_strategies();
		return isset( $valid[ $mapped ] ) ? $mapped : 'balanced';
	}

	/**
	 * 注册路由策略
	 *
	 * @param RoutingStrategyInterface $strategy 策略实例
	 */
	public function register_strategy( RoutingStrategyInterface $strategy ): void {
		$this->strategies[ $strategy->get_name() ] = $strategy;
	}

	/**
	 * 获取所有已注册的策略
	 *
	 * @return array<string, array{name: string, display_name: string, description: string}>
	 */
	public function get_available_strategies(): array {
		$result = [];
		foreach ( $this->strategies as $name => $strategy ) {
			$result[ $name ] = [
				'name'         => $strategy->get_name(),
				'display_name' => $strategy->get_display_name(),
				'description'  => $strategy->get_description(),
			];
		}
		return $result;
	}

	/**
	 * 设置当前策略
	 *
	 * @param string $strategyName 策略名称
	 * @return bool 是否设置成功
	 */
	public function set_strategy( string $strategyName ): bool {
		if ( ! isset( $this->strategies[ $strategyName ] ) ) {
			return false;
		}

		$this->activeStrategy = $strategyName;

		// 保存设置
		$settings             = get_option( 'wpmind_routing_settings', [] );
		$settings['strategy'] = $strategyName;
		update_option( 'wpmind_routing_settings', $settings );

		return true;
	}

	/**
	 * 获取当前策略名称
	 */
	public function get_current_strategy(): string {
		return $this->activeStrategy;
	}

	/**
	 * 获取当前策略实例
	 */
	public function get_strategy( ?string $name = null ): ?RoutingStrategyInterface {
		$name = $name ?? $this->activeStrategy;

		// 如果请求的策略不存在，尝试回退到 'balanced'
		if ( ! isset( $this->strategies[ $name ] ) && $name !== 'balanced' ) {
			// 如果 balanced 也不存在，返回第一个可用策略
			if ( isset( $this->strategies['balanced'] ) ) {
				$name = 'balanced';
			} else {
				$name = array_key_first( $this->strategies );
			}
		}

		return $this->strategies[ $name ] ?? null;
	}

	/**
	 * 路由请求到最佳 Provider
	 *
	 * @param RoutingContext|null $context 路由上下文
	 * @return string|null 选中的 Provider ID
	 */
	public function route( ?RoutingContext $context = null ): ?string {
		$context  = $context ?? RoutingContext::create();
		$strategy = $this->get_strategy();

		if ( $strategy === null ) {
			// 无策略时，返回第一个可用的 Provider
			return array_key_first( $this->providers );
		}

		// Preferred provider takes priority, but skip if circuit breaker is open.
		$preferred = $context->get_preferred_provider();
		if ( $preferred !== null && isset( $this->providers[ $preferred ] ) ) {
			if ( ! $context->is_excluded( $preferred ) && $this->is_provider_available( $preferred ) ) {
				return $preferred;
			}
		}

		// Filter out circuit-broken providers when healthy candidates exist.
		$candidates = array_filter(
			$this->providers,
			fn( array $config, string $id ): bool => ! $context->is_excluded( $id ) && $this->is_provider_available( $id ),
			ARRAY_FILTER_USE_BOTH
		);

		if ( [] === $candidates ) {
			$candidates = $this->providers;
		}

		// 手动优先级启用时，先检查手动列表是否显式包含心思 AI.
		$manual_priority  = $this->get_manual_priority();
		$cloud_id         = \WPMind\Provider\WenpaiCloud::PROVIDER_ID;
		$manual_has_cloud = in_array( $cloud_id, $manual_priority, true );

		// 心思 AI 与自备 Key 混用策略：只要手动优先级未显式排布 wenpai_cloud，即优先按混用模式生效.
		if ( isset( $candidates[ $cloud_id ] ) && ! $manual_has_cloud ) {
			$cloud_mode = \WPMind\Provider\WenpaiCloud::routing_mode();
			$byok_only  = $candidates;
			unset( $byok_only[ $cloud_id ] );

			if ( \WPMind\Provider\WenpaiCloud::MODE_PRIMARY === $cloud_mode ) {
				return $cloud_id;
			}

			if ( \WPMind\Provider\WenpaiCloud::MODE_FALLBACK === $cloud_mode && ! empty( $byok_only ) ) {
				$candidates = $byok_only;
			} elseif ( \WPMind\Provider\WenpaiCloud::MODE_CAPABILITY === $cloud_mode ) {
				$model_type = strtolower( (string) ( $context->get_model_type() ?? '' ) );
				$advanced   = in_array( $model_type, [ 'vision', 'image', 'reasoning', 'multimodal', 'overseas' ], true );
				if ( $advanced ) {
					return $cloud_id;
				}
				if ( ! empty( $byok_only ) ) {
					$candidates = $byok_only;
				}
			}
		}

		// 手动优先级启用时，严格按手动顺序命中首个可用候选项（避免与「优先级与排名」状态冲突）.
		if ( ! empty( $manual_priority ) ) {
			foreach ( $manual_priority as $pid ) {
				if ( isset( $candidates[ $pid ] ) ) {
					return $pid;
				}
			}
		}

		return $strategy->select_provider( $context, $candidates );
	}

	/**
	 * 获取故障转移链
	 *
	 * 返回按策略排序的 Provider 列表
	 *
	 * @param RoutingContext|null $context 路由上下文
	 * @return array<string> Provider ID 列表
	 */
	public function get_failover_chain( ?RoutingContext $context = null ): array {
		$context  = $context ?? RoutingContext::create();
		$strategy = $this->get_strategy();

		if ( $strategy === null ) {
			return array_keys( $this->providers );
		}

		$ranked          = $strategy->rank_providers( $context, $this->providers );
		$manual_priority = $this->get_manual_priority();

		// 手动优先级启用时，故障转移链遵循手动顺序，未列出的已启用服务追加在末尾.
		if ( ! empty( $manual_priority ) ) {
			$ordered = [];
			foreach ( $manual_priority as $pid ) {
				if ( isset( $this->providers[ $pid ] ) && ! in_array( $pid, $ordered, true ) ) {
					$ordered[] = $pid;
				}
			}
			foreach ( $ranked as $pid ) {
				if ( ! in_array( $pid, $ordered, true ) ) {
					$ordered[] = $pid;
				}
			}
			$ranked = $ordered;
		}

		// 按心思 AI 混用模式调整故障转移链位置（手动优先级未显式排布 wenpai_cloud 时生效）.
		$cloud_id         = \WPMind\Provider\WenpaiCloud::PROVIDER_ID;
		$manual_has_cloud = in_array( $cloud_id, $manual_priority, true );
		if ( in_array( $cloud_id, $ranked, true ) && ! $manual_has_cloud ) {
			$cloud_mode = \WPMind\Provider\WenpaiCloud::routing_mode();
			$without    = array_values( array_diff( $ranked, [ $cloud_id ] ) );
			if ( \WPMind\Provider\WenpaiCloud::MODE_PRIMARY === $cloud_mode ) {
				array_unshift( $without, $cloud_id );
				$ranked = $without;
			} elseif ( \WPMind\Provider\WenpaiCloud::MODE_FALLBACK === $cloud_mode ) {
				$without[] = $cloud_id;
				$ranked    = $without;
			} elseif ( \WPMind\Provider\WenpaiCloud::MODE_CAPABILITY === $cloud_mode ) {
				$model_type = strtolower( (string) ( $context->get_model_type() ?? '' ) );
				if ( in_array( $model_type, [ 'vision', 'image', 'reasoning', 'multimodal', 'overseas' ], true ) ) {
					array_unshift( $without, $cloud_id );
				} else {
					$without[] = $cloud_id;
				}
				$ranked = $without;
			}
		}

		// 如果有首选 Provider，放在最前面
		$preferred = $context->get_preferred_provider();
		if ( $preferred !== null && in_array( $preferred, $ranked, true ) ) {
			$ranked = array_values( array_diff( $ranked, [ $preferred ] ) );
			array_unshift( $ranked, $preferred );
		}

		return $ranked;
	}

	/**
	 * 获取所有 Provider 的路由得分
	 *
	 * @param RoutingContext|null $context 路由上下文
	 * @return array<string, array{score: float, rank: int}>
	 */
	public function get_provider_scores( ?RoutingContext $context = null ): array {
		$context  = $context ?? RoutingContext::create();
		$strategy = $this->get_strategy();

		if ( $strategy === null ) {
			return [];
		}

		$scores = [];
		foreach ( $this->providers as $providerId => $config ) {
			$scores[ $providerId ] = [
				'score' => $strategy->calculate_score( $providerId, $context ),
				'name'  => $config['display_name'] ?? $providerId,
			];
		}

		// 按得分排序并添加排名
		uasort( $scores, fn( $a, $b ) => $b['score'] <=> $a['score'] );

		$rank = 1;
		foreach ( $scores as $providerId => &$data ) {
			$data['rank'] = $rank++;
		}

		return $scores;
	}

	/**
	 * 获取路由状态摘要
	 *
	 * @return array 状态信息
	 */
	public function get_status_summary(): array {
		$context  = RoutingContext::create();
		$strategy = $this->get_strategy();

		return [
			'active_strategy'      => [
				'name'         => $this->activeStrategy,
				'display_name' => $strategy?->get_display_name() ?? '未知',
				'description'  => $strategy?->get_description() ?? '',
			],
			'available_strategies' => $this->get_available_strategies(),
			'provider_count'       => count( $this->providers ),
			'provider_scores'      => $this->get_provider_scores( $context ),
			'recommended'          => $this->route( $context ),
			'failover_chain'       => $this->get_failover_chain( $context ),
		];
	}

	/**
	 * 刷新路由器状态
	 */
	public function refresh(): void {
		self::$instance = null;
		self::instance();
	}

	/**
	 * 获取手动设置的 Provider 优先级
	 *
	 * @return array<string> Provider ID 列表，按优先级排序
	 */
	public function get_manual_priority(): array {
		$raw   = [];
		$order = get_option( 'wpmind_failover_order', null );
		if ( is_array( $order ) && [] !== $order ) {
			$raw = array_values( array_filter( $order, 'is_string' ) );
		} else {
			$settings = get_option( 'wpmind_routing_settings', [] );
			if ( is_array( $settings ) && ! empty( $settings['provider_priority'] ) && is_array( $settings['provider_priority'] ) ) {
				$raw = array_values( array_filter( $settings['provider_priority'], 'is_string' ) );
			}
		}

		if ( [] === $raw || [] === $this->providers ) {
			return $raw;
		}

		return array_values(
			array_filter(
				$raw,
				fn( string $id ): bool => isset( $this->providers[ $id ] )
			)
		);
	}

	/**
	 * 设置手动 Provider 优先级
	 *
	 * @param array<string> $priority Provider ID 列表，按优先级排序
	 * @return bool 是否设置成功
	 */
	public function set_manual_priority( array $priority ): bool {
		// 验证所有 Provider ID 都有效
		$valid_providers = array_keys( $this->providers );
		$priority        = array_values( array_filter( $priority, fn( $id ) => in_array( $id, $valid_providers, true ) ) );

		// 0.13：明确顺序写入 wpmind_failover_order；同时回写 routing_settings 以便降级。
		update_option( 'wpmind_failover_order', $priority, false );

		$settings                      = get_option( 'wpmind_routing_settings', [] );
		$settings['provider_priority'] = $priority;

		return update_option( 'wpmind_routing_settings', $settings );
	}

	/**
	 * 清除手动优先级设置
	 *
	 * @return bool 是否清除成功
	 */
	public function clear_manual_priority(): bool {
		delete_option( 'wpmind_failover_order' );
		$settings = get_option( 'wpmind_routing_settings', [] );
		unset( $settings['provider_priority'] );

		return update_option( 'wpmind_routing_settings', $settings );
	}

	/**
	 * 检查是否启用了手动优先级
	 *
	 * @return bool
	 */
	public function has_manual_priority(): bool {
		$priority = $this->get_manual_priority();
		return ! empty( $priority );
	}

	/**
	 * Check if a provider is available (not circuit-broken).
	 *
	 * @param string $provider_id Provider ID.
	 * @return bool
	 */
	private function is_provider_available( string $provider_id ): bool {
		if ( ! class_exists( '\\WPMind\\Failover\\FailoverManager' ) ) {
			return true;
		}

		$breaker = \WPMind\Failover\FailoverManager::instance()->get_circuit_breaker( $provider_id );
		if ( null === $breaker ) {
			return true;
		}

		return $breaker->is_available();
	}
}

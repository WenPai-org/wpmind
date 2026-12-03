<?php
/**
 * MCP ability execution callbacks for Gateway.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\MCP\Gateway;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait GatewayAbilitiesTrait {

	/**
	 * Ability: mind/chat
	 *
	 * @param mixed ...$args Callback args.
	 * @return array
	 */
	public function execute_chat_ability( ...$args ): array {
		$input = $this->normalize_input( $args[0] ?? [] );

		$messages = $input['messages'] ?? ( $input['prompt'] ?? '' );
		$options  = isset( $input['options'] ) && is_array( $input['options'] ) ? $input['options'] : [];

		if ( isset( $input['model'] ) && is_string( $input['model'] ) && '' !== $input['model'] ) {
			$options['model'] = $input['model'];
		}

		if ( '' === $messages || [] === $messages ) {
			return $this->error_result(
				'wpmind_mcp_chat_missing_prompt',
				__( 'Missing prompt/messages for mind/chat ability.', 'wpmind' )
			);
		}

		if ( ! function_exists( 'wpmind_chat' ) ) {
			return $this->error_result(
				'wpmind_mcp_api_unavailable',
				__( 'WPMind public API is not available.', 'wpmind' )
			);
		}

		$result = wpmind_chat( $messages, $options );

		if ( is_wp_error( $result ) ) {
			return $this->error_from_wp_error( $result );
		}

		return [
			'success' => true,
			'data'    => $result,
		];
	}

	/**
	 * Ability: mind/get-providers
	 *
	 * @param mixed ...$args Callback args.
	 * @return array
	 */
	public function execute_get_providers_ability( ...$args ): array {
		unset( $args );

		$providers = [];
		if ( function_exists( 'WPMind\\wpmind' ) ) {
			$endpoints = \WPMind\wpmind()->get_custom_endpoints();
			foreach ( $endpoints as $id => $endpoint ) {
				if ( empty( $endpoint['enabled'] ) || empty( $endpoint['api_key'] ) ) {
					continue;
				}

				$providers[] = [
					'id'          => $id,
					'name'        => $endpoint['display_name'] ?? $endpoint['name'] ?? $id,
					'base_url'    => \WPMind\Provider\EndpointRepository::resolve( (string) $id ),
					'model_count' => is_array( $endpoint['models'] ?? null ) ? count( $endpoint['models'] ) : 0,
					'is_official' => ! empty( $endpoint['is_official'] ),
				];
			}
		}

		$router_status = class_exists( '\WPMind\\Routing\\IntelligentRouter' )
			? \WPMind\Routing\IntelligentRouter::instance()->get_status_summary()
			: [];

		$failover_status = class_exists( '\WPMind\\Failover\\FailoverManager' )
			? \WPMind\Failover\FailoverManager::instance()->get_status_summary()
			: [];

		return [
			'success' => true,
			'data'    => [
				'providers' => $providers,
				'routing'   => $router_status,
				'failover'  => $failover_status,
			],
		];
	}

	/**
	 * Ability: mind/get-usage-stats
	 *
	 * @param mixed ...$args Callback args.
	 * @return array
	 */
	public function execute_get_usage_stats_ability( ...$args ): array {
		unset( $args );

		$data = [
			'today'  => [],
			'month'  => [],
			'total'  => [],
			'status' => [],
			'cache'  => [],
		];

		if ( class_exists( '\WPMind\\Modules\\CostControl\\UsageTracker' ) ) {
			$data['today'] = \WPMind\Modules\CostControl\UsageTracker::get_today_stats();
			$data['month'] = \WPMind\Modules\CostControl\UsageTracker::get_month_stats();
			$data['total'] = \WPMind\Modules\CostControl\UsageTracker::get_stats();
		}

		if ( function_exists( 'wpmind_get_status' ) ) {
			$data['status'] = wpmind_get_status();
		}

		if ( function_exists( 'wpmind_get_cache_stats' ) ) {
			$data['cache'] = wpmind_get_cache_stats();
		}

		return [
			'success' => true,
			'data'    => $data,
		];
	}

	/**
	 * Ability: mind/get-budget-status
	 *
	 * @param mixed ...$args Callback args.
	 * @return array
	 */
	public function execute_get_budget_status_ability( ...$args ): array {
		unset( $args );

		if ( ! class_exists( '\WPMind\\Modules\\CostControl\\BudgetChecker' ) ) {
			return [
				'success' => true,
				'data'    => [
					'enabled'   => false,
					'global'    => null,
					'providers' => [],
				],
			];
		}

		$summary = \WPMind\Modules\CostControl\BudgetChecker::instance()->get_summary();

		return [
			'success' => true,
			'data'    => $summary,
		];
	}

	/**
	 * Ability: mind/switch-strategy
	 *
	 * @param mixed ...$args Callback args.
	 * @return array
	 */
	public function execute_switch_strategy_ability( ...$args ): array {
		$input    = $this->normalize_input( $args[0] ?? [] );
		$strategy = sanitize_key( (string) ( $input['strategy'] ?? '' ) );

		if ( '' === $strategy ) {
			return $this->error_result(
				'wpmind_mcp_switch_strategy_missing',
				__( 'Missing strategy for mind/switch-strategy ability.', 'wpmind' )
			);
		}

		if ( ! class_exists( '\WPMind\\Routing\\IntelligentRouter' ) ) {
			return $this->error_result(
				'wpmind_router_unavailable',
				__( 'Routing engine is unavailable.', 'wpmind' )
			);
		}

		$router   = \WPMind\Routing\IntelligentRouter::instance();
		$switched = $router->set_strategy( $strategy );

		if ( ! $switched ) {
			return $this->error_result(
				'wpmind_invalid_strategy',
				__( 'Invalid routing strategy.', 'wpmind' ),
				[
					'available' => array_keys( $router->get_available_strategies() ),
				]
			);
		}

		return [
			'success' => true,
			'data'    => [
				'strategy'  => $router->get_current_strategy(),
				'available' => $router->get_available_strategies(),
			],
		];
	}
}

<?php
/**
 * Ability definitions, registration discovery, and input/error helpers for Gateway.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\MCP\Gateway;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait GatewaySchemaTrait {

	/**
	 * Get ability registration definitions.
	 *
	 * @return array<string,array>
	 */
	private function get_ability_definitions(): array {
		$read_annotations = [
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		];

		$definitions = [
			'mind/chat'              => [
				'label'               => __( 'WPMind Chat', 'wpmind' ),
				'description'         => __( 'Execute routed chat completions via WPMind.', 'wpmind' ),
				'category'            => self::ABILITY_CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'messages' => [
							'description' => __( 'Prompt string or chat message array.', 'wpmind' ),
						],
						'prompt'   => [
							'type'        => 'string',
							'description' => __( 'Shortcut prompt string.', 'wpmind' ),
						],
						'model'    => [
							'type'        => 'string',
							'description' => __( 'Optional model override, forwarded to wpmind_chat() options.model.', 'wpmind' ),
						],
						'options'  => [
							'type'        => 'object',
							'description' => __( 'Chat options forwarded to wpmind_chat().', 'wpmind' ),
						],
					],
				],
				'output_schema'       => [
					'type'        => 'object',
					'description' => __( 'Chat execution result payload.', 'wpmind' ),
				],
				'permission_callback' => [ $this, 'can_read_gateway_data' ],
				'execute_callback'    => [ $this, 'execute_chat_ability' ],
				'meta'                => [
					'annotations'  => $read_annotations,
					'show_in_rest' => true,
					'mcp'          => [
						'public' => true,
					],
				],
			],
			'mind/get-providers'     => [
				'label'               => __( 'WPMind Get Providers', 'wpmind' ),
				'description'         => __( 'Get provider availability, routing and failover status.', 'wpmind' ),
				'category'            => self::ABILITY_CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [],
				],
				'output_schema'       => [
					'type'        => 'object',
					'description' => __( 'Provider status payload.', 'wpmind' ),
				],
				'permission_callback' => [ $this, 'can_read_gateway_data' ],
				'execute_callback'    => [ $this, 'execute_get_providers_ability' ],
				'meta'                => [
					'annotations'  => $read_annotations,
					'show_in_rest' => true,
					'mcp'          => [
						'public' => true,
					],
				],
			],
			'mind/get-usage-stats'   => [
				'label'               => __( 'WPMind Get Usage Stats', 'wpmind' ),
				'description'         => __( 'Get usage, cost, and cache statistics.', 'wpmind' ),
				'category'            => self::ABILITY_CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [],
				],
				'output_schema'       => [
					'type'        => 'object',
					'description' => __( 'Usage statistics payload.', 'wpmind' ),
				],
				'permission_callback' => [ $this, 'can_read_gateway_data' ],
				'execute_callback'    => [ $this, 'execute_get_usage_stats_ability' ],
				'meta'                => [
					'annotations'  => $read_annotations,
					'show_in_rest' => true,
					'mcp'          => [
						'public' => true,
					],
				],
			],
			'mind/get-budget-status' => [
				'label'               => __( 'WPMind Get Budget Status', 'wpmind' ),
				'description'         => __( 'Get budget guardrail status and thresholds.', 'wpmind' ),
				'category'            => self::ABILITY_CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [],
				],
				'output_schema'       => [
					'type'        => 'object',
					'description' => __( 'Budget summary payload.', 'wpmind' ),
				],
				'permission_callback' => [ $this, 'can_read_gateway_data' ],
				'execute_callback'    => [ $this, 'execute_get_budget_status_ability' ],
				'meta'                => [
					'annotations'  => $read_annotations,
					'show_in_rest' => true,
					'mcp'          => [
						'public' => true,
					],
				],
			],
			'mind/switch-strategy'   => [
				'label'               => __( 'WPMind Switch Strategy', 'wpmind' ),
				'description'         => __( 'Switch active routing strategy.', 'wpmind' ),
				'category'            => self::ABILITY_CATEGORY,
				'input_schema'        => [
					'type'       => 'object',
					'required'   => [ 'strategy' ],
					'properties' => [
						'strategy' => [
							'type'        => 'string',
							'description' => __( 'Routing strategy slug.', 'wpmind' ),
						],
					],
				],
				'output_schema'       => [
					'type'        => 'object',
					'description' => __( 'Routing strategy switch result payload.', 'wpmind' ),
				],
				'permission_callback' => [ $this, 'can_manage_gateway' ],
				'execute_callback'    => [ $this, 'execute_switch_strategy_ability' ],
				'meta'                => [
					'annotations'  => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					],
					'show_in_rest' => true,
					'mcp'          => [
						'public' => true,
					],
				],
			],
		];

		/**
		 * Filter MCP ability definitions.
		 *
		 * @since 4.0.0
		 * @param array<string,array> $definitions Ability definitions.
		 */
		return apply_filters( 'wpmind_mcp_gateway_ability_definitions', $definitions );
	}

	/**
	 * Get ability names that are already registered.
	 *
	 * @return array<string>
	 */
	private function get_registered_ability_names(): array {
		$names = array_keys( $this->get_ability_definitions() );

		if ( ! function_exists( 'wp_has_ability' ) ) {
			return [];
		}

		return array_values(
			array_filter(
				$names,
				static fn( string $name ): bool => wp_has_ability( $name )
			)
		);
	}

	/**
	 * Collect registered abilities belonging to the wpmind-content category.
	 *
	 * @return list<string>
	 */
	private function get_registered_content_ability_names(): array {
		$names = [];

		if ( function_exists( 'wp_get_abilities' ) ) {
			foreach ( wp_get_abilities() as $ability ) {
				if ( self::CONTENT_ABILITY_CATEGORY === $ability->get_category() ) {
					$name = $ability->get_name();
					if ( '' !== $name ) {
						$names[] = $name;
					}
				}
			}
		}

		if ( function_exists( 'wp_has_ability' ) ) {
			foreach ( self::KNOWN_CONTENT_ABILITIES as $known_name ) {
				if ( wp_has_ability( $known_name ) ) {
					$names[] = $known_name;
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Normalize callback input payload.
	 *
	 * @param mixed $input Raw callback input.
	 * @return array
	 */
	private function normalize_input( $input ): array {
		if ( is_array( $input ) ) {
			return $input;
		}

		if ( is_object( $input ) ) {
			if ( method_exists( $input, 'get_params' ) ) {
				$params = $input->get_params();
				if ( is_array( $params ) ) {
					return $params;
				}
			}

			if ( method_exists( $input, 'to_array' ) ) {
				$params = $input->to_array();
				if ( is_array( $params ) ) {
					return $params;
				}
			}

			$vars = get_object_vars( $input );
			if ( is_array( $vars ) ) {
				return $vars;
			}
		}

		return [];
	}

	/**
	 * Build a normalized error payload.
	 *
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param array  $data Extra data.
	 * @return array
	 */
	private function error_result( string $code, string $message, array $data = [] ): array {
		return [
			'success' => false,
			'error'   => [
				'code'    => $code,
				'message' => $message,
				'data'    => $data,
			],
		];
	}

	/**
	 * Convert WP_Error to MCP payload.
	 *
	 * @param WP_Error $error WP error instance.
	 * @return array
	 */
	private function error_from_wp_error( WP_Error $error ): array {
		return $this->error_result(
			$error->get_error_code(),
			$error->get_error_message(),
			[
				'details' => $error->get_error_data(),
			]
		);
	}
}

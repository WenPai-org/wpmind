<?php
/**
 * WPBee external tools bridge and WP 6.9+ Core Abilities registration for WPMind governance.
 *
 * Exposes ONLY 4 read-only wpmind/* governance/ledger tools. Strictly forbids exposing
 * mind/chat or any generative AI tool via wpbee_connect_external_tools to prevent
 * recursive AI-to-AI billing loops.
 *
 * @package WPMind\MCP
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\MCP;

/**
 * Registers the 4 read-only wpmind/* governance tools on WPBee Connect and WP Core Abilities.
 */
final class GovernanceToolsBridge {

	use GovernanceToolsExecutorsTrait;

	/**
	 * WPBee Connect external tools filter name.
	 */
	public const WPBEE_FILTER = 'wpbee_connect_external_tools';

	/**
	 * Tool namespace and WP Core Ability category slug (must match prefix before '/').
	 */
	public const CATEGORY = 'wpmind';

	/**
	 * Allowed read-only governance tool names (hard allowlist; mind/chat is permanently excluded).
	 *
	 * @var list<string>
	 */
	public const ALLOWED_TOOLS = [
		'wpmind/get-providers',
		'wpmind/get-usage-stats',
		'wpmind/get-budget-status',
		'wpmind/network-usage-summary',
	];

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Register WPBee filter and WP 6.9+ Core Abilities hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}

		add_filter( self::WPBEE_FILTER, [ self::class, 'filter_wpbee_external_tools' ] );
		add_action( 'wp_abilities_api_categories_init', [ self::class, 'register_ability_category' ] );
		add_action( 'wp_abilities_api_init', [ self::class, 'register_core_abilities' ] );

		self::$initialized = true;
	}

	/**
	 * Reset hook state (for unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$initialized = false;
	}

	/**
	 * Filter callback for wpbee_connect_external_tools.
	 *
	 * Merges the 4 read-only wpmind/* governance tools (never mind/chat or wpmind/chat).
	 *
	 * @param mixed $tools Existing external tools map keyed by "vendor/name".
	 * @return array<string, array<string, mixed>>
	 */
	public static function filter_wpbee_external_tools( $tools ): array {
		$tools = is_array( $tools ) ? $tools : [];

		foreach ( self::get_tool_definitions() as $name => $definition ) {
			if ( ! in_array( $name, self::ALLOWED_TOOLS, true ) ) {
				continue;
			}
			if ( ! array_key_exists( $name, $tools ) ) {
				$tools[ $name ] = $definition;
			}
		}

		return $tools;
	}

	/**
	 * Register the 'wpmind' Core Ability category on WordPress 6.9+.
	 *
	 * @return void
	 */
	public static function register_ability_category(): void {
		$reg_cat = 'wp_register_ability_category';
		if ( ! function_exists( $reg_cat ) ) {
			return;
		}

		$has_cat = 'wp_has_ability_category';
		if ( function_exists( $has_cat ) && $has_cat( self::CATEGORY ) ) {
			return;
		}

		$reg_cat(
			self::CATEGORY,
			[
				'label'       => __( '文派心思 (WPMind)', 'wpmind' ),
				'description' => __( 'WPMind 服务商状态、用量归因、预算门禁与多站点额度账本只读治理能力。', 'wpmind' ),
			]
		);
	}

	/**
	 * Register the 4 wpmind/* governance abilities on WordPress 6.9+ Core Abilities API.
	 *
	 * @return void
	 */
	public static function register_core_abilities(): void {
		self::register_abilities_and_collect();
	}

	/**
	 * Register the 4 wpmind/* governance abilities and return registered names.
	 *
	 * @return list<string> Registered ability names.
	 */
	public static function register_abilities_and_collect(): array {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return [];
		}

		$registered = [];

		foreach ( self::get_tool_definitions() as $name => $tool ) {
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ) {
				$registered[] = $name;
				continue;
			}

			$ability = wp_register_ability(
				$name,
				[
					'label'               => $tool['label'],
					'description'         => $tool['description'],
					'category'            => $tool['category'],
					'input_schema'        => $tool['input_schema'],
					'output_schema'       => $tool['output_schema'],
					'permission_callback' => $tool['permission_callback'],
					'execute_callback'    => $tool['execute_callback'],
					'meta'                => [
						'public'                => true,
						'show_in_rest'          => true,
						'required_capabilities' => $tool['required_capabilities'],
						'annotations'           => $tool['annotations'],
						'mcp'                   => [ 'public' => true ],
					],
				]
			);

			if ( null !== $ability ) {
				$registered[] = $name;
			}
		}

		return $registered;
	}

	/**
	 * Normalized tool definitions compliant with both WPBee Connect external-tools contract
	 * and WordPress 6.9+ Core Abilities API.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_tool_definitions(): array {
		$readonly_annotations = [
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		];

		$output_schema = [
			'type'                 => 'object',
			'additionalProperties' => true,
		];

		return [
			'wpmind/get-providers'         => [
				'label'                 => __( 'WPMind 获取服务商与网络锁定状态', 'wpmind' ),
				'description'           => __( '只读查询当前站点可用的文本/生图 AI 服务商、路由故障转移及多站点网络锁定状态（不含任何密钥明文）。', 'wpmind' ),
				'category'              => self::CATEGORY,
				'annotations'           => $readonly_annotations,
				'input_schema'          => [
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => [
						'type'             => [
							'type'        => 'string',
							'enum'        => [ 'all', 'text', 'image' ],
							'description' => __( '服务商类型过滤：all、text 或 image。', 'wpmind' ),
						],
						'include_disabled' => [
							'type'        => 'boolean',
							'description' => __( '是否包含未启用且未锁定的服务商条目。', 'wpmind' ),
						],
					],
				],
				'output_schema'         => $output_schema,
				'required_capabilities' => [ 'manage_options' ],
				'permission_callback'   => [ self::class, 'can_read_site_governance' ],
				'execute_callback'      => [ self::class, 'execute_get_providers' ],
			],
			'wpmind/get-usage-stats'       => [
				'label'                 => __( 'WPMind 获取站点用量与插件归因统计', 'wpmind' ),
				'description'           => __( '只读返回当前站点的今日/本月/累计 AI Token 与费用消耗，以及按调用插件（caller_plugin）的归因拆解。', 'wpmind' ),
				'category'              => self::CATEGORY,
				'annotations'           => $readonly_annotations,
				'input_schema'          => [
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => [
						'month' => [
							'type'        => 'string',
							'description' => __( '查询月份（格式 YYYY-MM，默认当前月）。', 'wpmind' ),
						],
					],
				],
				'output_schema'         => $output_schema,
				'required_capabilities' => [ 'manage_options' ],
				'permission_callback'   => [ self::class, 'can_read_site_governance' ],
				'execute_callback'      => [ self::class, 'execute_get_usage_stats' ],
			],
			'wpmind/get-budget-status'     => [
				'label'                 => __( 'WPMind 获取预算与额度触顶状态', 'wpmind' ),
				'description'           => __( '只读返回当前站点月度消耗、站内预算限额、多站点双层额度及是否触顶或触发降级。', 'wpmind' ),
				'category'              => self::CATEGORY,
				'annotations'           => $readonly_annotations,
				'input_schema'          => [
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => [
						'provider' => [
							'type'        => 'string',
							'description' => __( '可选的指定服务商标识。', 'wpmind' ),
						],
					],
				],
				'output_schema'         => $output_schema,
				'required_capabilities' => [ 'manage_options' ],
				'permission_callback'   => [ self::class, 'can_read_site_governance' ],
				'execute_callback'      => [ self::class, 'execute_get_budget_status' ],
			],
			'wpmind/network-usage-summary' => [
				'label'                 => __( 'WPMind 获取多站点全网用量与子站额度汇总', 'wpmind' ),
				'description'           => __( '仅限多站点超级管理员只读查询全网 AI 月度总消耗，以及按 blog_id 拆解的子站消耗与额度触顶状态。', 'wpmind' ),
				'category'              => self::CATEGORY,
				'annotations'           => $readonly_annotations,
				'input_schema'          => [
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => [
						'month'   => [
							'type'        => 'string',
							'description' => __( '查询月份（格式 YYYY-MM，默认当前月）。', 'wpmind' ),
						],
						'blog_id' => [
							'type'        => 'integer',
							'description' => __( '可选的单个子站 blog_id 过滤。', 'wpmind' ),
						],
					],
				],
				'output_schema'         => $output_schema,
				'required_capabilities' => [ 'manage_network_options' ],
				'permission_callback'   => [ self::class, 'can_read_network_governance' ],
				'execute_callback'      => [ self::class, 'execute_network_usage_summary' ],
			],
		];
	}
}

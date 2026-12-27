<?php
/**
 * Admin page rendering and settings.
 *
 * @package WPMind\Admin
 * @since 3.3.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Multisite\MultisiteStore;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\Secrets;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\WenpaiCloud;
use WPMind\WPMind;

/**
 * Class AdminPage
 */
final class AdminPage {

	/**
	 * Singleton instance.
	 *
	 * @var AdminPage|null
	 */
	private static ?AdminPage $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return AdminPage
	 */
	public static function instance(): AdminPage {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {}

	/**
	 * 一级视图（?page=wpmind&tab=）。模块设置走 tab=module&module=<id>。
	 *
	 * @var list<string>
	 */
	private const VIEWS = [
		'overview',
		'services',
		'cloud',
		'routing',
		'modules',
		'module',
		'analytics',
		'workflow',
		'tools',
		'help',
	];

	/**
	 * 旧 hash tab → 新视图（外部链接/书签兼容）。
	 *
	 * @var array<string, string>
	 */
	private const LEGACY_TAB_MAP = [
		'overview'          => 'overview',
		'services'          => 'services',
		'cloud'             => 'cloud',
		'images'            => 'services',
		'routing'           => 'routing',
		'analytics'         => 'analytics',
		'dashboard'         => 'analytics',
		'budget'            => 'analytics',
		'workflow'          => 'workflow',
		'modules'           => 'modules',
		'geo'               => 'module',
		'api-gateway'       => 'module',
		'exact-cache'       => 'module',
		'media-intelligence'=> 'module',
		'auto-meta'         => 'module',
		'cost-control'      => 'module',
	];

	/**
	 * 后台 URL（kit Menu 优先，退回 options 页 slug）。
	 *
	 * @param array<string, string> $args Query args.
	 * @return string
	 */
	public static function url( array $args = [] ): string {
		if ( class_exists( 'Wenpai_Admin_Menu', false ) && function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
			return \Wenpai_Admin_Menu::url( 'wpmind', $args );
		}
		if ( function_exists( 'menu_page_url' ) && function_exists( 'add_query_arg' ) ) {
			$base = menu_page_url( 'wpmind', false );
			return $base ? add_query_arg( $args, $base ) : '';
		}
		$query = array_merge( [ 'page' => 'wpmind' ], $args );
		return '?' . http_build_query( $query );
	}

	/**
	 * 当前请求解析出的视图 id。
	 *
	 * @return string
	 */
	public static function current_view(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view routing.
		$raw = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$view = self::LEGACY_TAB_MAP[ $raw ] ?? $raw;
		if ( ! in_array( $view, self::VIEWS, true ) ) {
			return 'overview';
		}
		if ( 'module' === $view ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$module = isset( $_GET['module'] ) ? sanitize_key( wp_unslash( $_GET['module'] ) ) : '';
			if ( '' === $module && isset( self::LEGACY_TAB_MAP[ $raw ] ) && 'module' === self::LEGACY_TAB_MAP[ $raw ] ) {
				$module = $raw; // 旧链接 ?tab=geo 直接当模块 id。
			}
			$loader  = \WPMind\Core\ModuleLoader::instance();
			$modules = $loader->get_modules();
			if ( '' === $module || ! isset( $modules[ $module ] ) ) {
				return 'modules';
			}
		}
		return $view;
	}

	/**
	 * 当前模块设置视图的模块 id（tab=module&module=<id> 或旧 tab=<module-id>）。
	 *
	 * @return string
	 */
	public static function current_module(): string {
		if ( 'module' !== self::current_view() ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$module = isset( $_GET['module'] ) ? sanitize_key( wp_unslash( $_GET['module'] ) ) : '';
		if ( '' === $module ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
			if ( isset( self::LEGACY_TAB_MAP[ $raw ] ) && 'module' === self::LEGACY_TAB_MAP[ $raw ] ) {
				$module = $raw;
			}
		}
		return $module;
	}

	/**
	 * 添加管理菜单（kit 顶级中枢菜单；kit 未加载时退回 options 页）
	 */
	public function add_admin_menu(): void {
		if ( MultisiteStore::should_hide_subsite_menu() ) {
			return;
		}

		$display = SuiteIntegration::display();
		$label   = $display['menu_label'];
		if ( '' === $label || ( ! empty( $display['whitelabel'] ) && __( '心思', 'wpmind' ) === $label ) ) {
			$label = __( '智能', 'wpmind' );
		}
		$title = $display['brand'];

		if ( class_exists( 'Wenpai_Admin_Menu', false ) ) {
			\Wenpai_Admin_Menu::register(
				[
					'slug'       => 'wpmind',
					'top_level'  => true,
					'label'      => $label,
					'title'      => $title,
					'capability' => 'manage_options',
					'icon'       => self::menu_icon_data_uri(),
					'render'     => [ $this, 'render_settings_page' ],
				]
			);
			return;
		}
		add_options_page(
			$title,
			$label,
			'manage_options',
			'wpmind',
			[ $this, 'render_settings_page' ]
		);
	}

	/**
	 * WordPress 左侧菜单空心线框 SVG 图标（base64 data URI，遵循 WP 7.2 侧边栏空心线宽与 svg-painter.js 重染规则）。
	 *
	 * @return string
	 */
	private static function menu_icon_data_uri(): string {
		$heart_outline = 'M12.001 4.52853C14.35 2.42 17.98 2.49 20.2426 4.75736C22.5053 7.02472 22.583 10.637 20.4786 12.993L11.9999 21.485L3.52138 12.993C1.41705 10.637 1.49571 7.01901 3.75736 4.75736C6.02157 2.49315 9.64519 2.41687 12.001 4.52853ZM18.827 6.1701C17.3279 4.66794 14.9076 4.60701 13.337 6.01687L12.0019 7.21524L10.6661 6.01781C9.09098 4.60597 6.67506 4.66808 5.17157 6.17157C3.68183 7.66131 3.60704 10.0473 4.97993 11.6232L11.9999 18.6543L19.0201 11.6232C20.3935 10.0467 20.319 7.66525 18.827 6.1701Z';
		$inner_arc     = 'M14.3 6.95A2.65 2.65 0 0 1 16.17 11.47L15.18 10.48A1.25 1.25 0 0 0 14.3 8.35Z';
		$svg           = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="white"><path fill-rule="evenodd" clip-rule="evenodd" d="' . $heart_outline . '"/><path d="' . $inner_arc . '"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress admin menu SVG icon data URI.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * 注册设置
	 */
	public function register_settings(): void {
		register_setting(
			'wpmind_settings',
			'wpmind_custom_endpoints',
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_endpoints' ],
				'default'           => [],
			]
		);

		register_setting(
			'wpmind_settings',
			'wpmind_exact_cache_enabled',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_exact_cache_enabled' ],
				'default'           => '1',
			]
		);

		register_setting(
			'wpmind_settings',
			'wpmind_exact_cache_default_ttl',
			[
				'type'              => 'integer',
				'sanitize_callback' => [ $this, 'sanitize_exact_cache_ttl' ],
				'default'           => 900,
			]
		);

		register_setting(
			'wpmind_settings',
			'wpmind_exact_cache_max_entries',
			[
				'type'              => 'integer',
				'sanitize_callback' => [ $this, 'sanitize_exact_cache_max_entries' ],
				'default'           => 500,
			]
		);

		// 心思 AI 官方算力独立设置组（避免覆盖第三方端点与路由参数）.
		register_setting(
			'wpmind_cloud_settings',
			'wpmind_cloud_enabled',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_exact_cache_enabled' ],
				'default'           => '0',
			]
		);

		register_setting(
			'wpmind_cloud_settings',
			'wpmind_cloud_mode',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_cloud_mode' ],
				'default'           => 'primary',
			]
		);

		register_setting(
			'wpmind_cloud_settings',
			'wpmind_cloud_base_url',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_cloud_base_url' ],
				'default'           => '',
			]
		);

		register_setting(
			'wpmind_cloud_settings',
			'wpmind_cloud_token',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_cloud_token' ],
				'default'           => '',
			]
		);

		// 智能路由独立参数表单（统一保存策略、超时与默认服务，避免覆盖端点列表与手动排序）.
		register_setting(
			'wpmind_routing_settings',
			'wpmind_routing_settings',
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_routing_settings' ],
				'default'           => [ 'strategy' => 'balanced' ],
			]
		);

		register_setting(
			'wpmind_routing_settings',
			'wpmind_request_timeout',
			[
				'type'              => 'integer',
				'sanitize_callback' => [ $this, 'sanitize_timeout' ],
				'default'           => 60,
			]
		);

		register_setting(
			'wpmind_routing_settings',
			'wpmind_default_provider',
			[
				'type'              => 'string',
				'sanitize_callback' => [ $this, 'sanitize_default_provider' ],
				'default'           => '',
			]
		);

		// 图像服务设置
		register_setting(
			'wpmind_image_settings',
			'wpmind_image_endpoints',
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize_image_endpoints' ],
				'default'           => [],
			]
		);

		register_setting(
			'wpmind_image_settings',
			'wpmind_default_image_provider',
			[
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			]
		);

		// GEO settings are managed by GeoModule via AJAX.
	}

	/**
	 * 清理心思 AI 与自备 Key 混用模式.
	 *
	 * @param mixed $input 输入值.
	 * @return string primary|fallback|capability
	 */
	public function sanitize_cloud_mode( $input ): string {
		$mode = sanitize_key( (string) $input );
		return in_array( $mode, [ 'primary', 'fallback', 'capability' ], true ) ? $mode : 'primary';
	}

	/**
	 * 清理心思 AI 自定义网关地址（强制公网 HTTPS 且遵循常量锁定，若存在受管令牌则仅允许官方白名单宿主）.
	 *
	 * @param mixed $input 输入值.
	 * @return string 清理后的 URL（空字符串表示使用默认地址）.
	 */
	public function sanitize_cloud_base_url( $input ): string {
		$existing     = get_option( WenpaiCloud::OPTION_BASE_URL, '' );
		$existing_str = is_string( $existing ) ? trim( $existing ) : '';

		if ( defined( 'WPMIND_CLOUD_BASE_URL' ) && is_string( constant( 'WPMIND_CLOUD_BASE_URL' ) ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_BASE_URL' ) ) ) {
			return $existing_str;
		}

		$raw = trim( (string) $input );
		if ( '' === $raw ) {
			return '';
		}

		$valid = WenpaiCloud::validate_https_url( $raw, false );
		if ( '' === $valid ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error(
					'wpmind_messages',
					'wpmind_invalid_cloud_base_url',
					__( '自定义网关地址无效：仅允许公网 HTTPS 地址，且不能包含账号、查询参数或内网地址。', 'wpmind' )
				);
			}
			return '' !== WenpaiCloud::validate_https_url( $existing_str, false ) ? $existing_str : '';
		}

		return $valid;
	}

	/**
	 * 清理默认提供者（允许列表校验）
	 *
	 * @param mixed $input 输入值
	 * @return string 清理后的值
	 * @since 1.2.0
	 */
	public function sanitize_default_provider( $input ): string {
		$key = sanitize_key( $input );

		// 允许空值
		if ( empty( $key ) ) {
			return '';
		}

		// 只允许已定义的端点
		$allowed = array_keys( WPMind::instance()->get_default_endpoints() );
		return in_array( $key, $allowed, true ) ? $key : '';
	}

	/**
	 * 清理端点配置
	 *
	 * @param mixed $input 输入数据
	 * @return array 清理后的数据
	 * @since 1.1.0
	 */
	public function sanitize_endpoints( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$repository = new EndpointRepository();
		$sanitized  = [];
		$providers  = [];

		// 和 get_default_endpoints() 的键相同，直接用元数据定义，避免依赖插件主类实例.
		foreach ( ProviderDefinitions::ids() as $key ) {
			$endpoint_input = is_array( $input[ $key ] ?? null ) ? $input[ $key ] : [];
			$current        = $repository->get( $key );
			$previous       = [
				'custom_base_url'   => $current->custom_base_url,
				'models'            => $current->models,
				'default_model'     => $current->default_model,
				'key_meta'          => $current->key_meta,
				'needs_reconfigure' => $current->needs_reconfigure,
			];
			$api_key        = $this->sanitize_api_key( $endpoint_input, $key );

			// v2 只保存用户的选择（写进 wpmind_custom_endpoints_v2，不含 key）；
			// 原 option 写回滚镜像（name/base_url/models/enabled/api_key），旧版本能直接读.
			$entry = [
				'enabled'         => ! empty( $endpoint_input['enabled'] ),
				'custom_base_url' => $this->sanitize_custom_base_url( $endpoint_input, $key, $previous['custom_base_url'] ),
				// models/default_model 由服务页高级设置表单提交；字段缺省时保留库中值.
				'models'          => array_key_exists( 'models', $endpoint_input )
					? EndpointRepository::normalize_models( $endpoint_input['models'] )
					: $previous['models'],
				'default_model'   => array_key_exists( 'default_model', $endpoint_input )
					? trim( sanitize_text_field( (string) $endpoint_input['default_model'] ) )
					: $previous['default_model'],
			];
			// key_meta: rewrite on fingerprint change; drop when cleared; else keep or lazy-fill.
			$old_fp = Secrets::fingerprint( $current->api_key );
			$new_fp = Secrets::fingerprint( $api_key );
			if ( '' !== $api_key ) {
				if ( $old_fp !== $new_fp || [] === $previous['key_meta'] ) {
					$entry['key_meta'] = KeyRotation::make_meta( $api_key );
				} else {
					$entry['key_meta'] = $previous['key_meta'];
				}
			}

			// 「需要重新配置」在管理员填了新 key、清除 key 或填了自定义地址后解除.
			$new_key = '' !== trim( (string) ( $endpoint_input['api_key'] ?? '' ) );
			if ( $previous['needs_reconfigure']
				&& ! $new_key
				&& empty( $endpoint_input['clear_api_key'] )
				&& '' === $entry['custom_base_url'] ) {
				$entry['needs_reconfigure'] = true;
			}

			$providers[ $key ] = $entry;
			$sanitized[ $key ] = EndpointRepository::mirror_entry( $key, $entry, $api_key );
		}

		// 自己写的镜像先记下 hash，admin_init 时就不会被当成「旧版本改过」而重新迁移.
		$repository->save_v2( $providers, EndpointRepository::legacy_hash( $sanitized ) );

		return $sanitized;
	}

	/**
	 * 清理自定义 Base URL（B1）
	 *
	 * 只允许 https；http 需要 `wpmind_allow_http_base_url` 过滤器放开。
	 * 提交了不合法的地址时提示错误，并保留原来保存的值。
	 *
	 * @param array  $endpoint_input 端点输入数据.
	 * @param string $endpoint_key   端点标识.
	 * @param string $previous       原来保存的值.
	 * @return string
	 * @since endpoint schema v2
	 */
	private function sanitize_custom_base_url( array $endpoint_input, string $endpoint_key, string $previous ): string {
		if ( ! array_key_exists( 'custom_base_url', $endpoint_input ) ) {
			return $previous;
		}

		$raw = trim( (string) $endpoint_input['custom_base_url'] );
		if ( '' === $raw ) {
			return '';
		}

		$valid = EndpointRepository::validate_base_url( $raw, $endpoint_key, true );
		if ( '' === $valid ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error(
					EndpointRepository::OPTION,
					'wpmind_invalid_base_url_' . $endpoint_key,
					sprintf(
						/* translators: %s: provider id */
						__( '%s 的自定义 Base URL 无效：只允许 https 地址，不能带账号、查询参数或锚点。已保留原来的设置。', 'wpmind' ),
						$endpoint_key
					)
				);
			}
			return $previous;
		}

		return $valid;
	}

	/**
	 * 清理 API Key（支持清除功能）
	 *
	 * @param array  $endpoint_input 端点输入数据
	 * @param string $endpoint_key   端点标识
	 * @return string 处理后的 API Key
	 * @since 1.2.0
	 */
	private function sanitize_api_key( array $endpoint_input, string $endpoint_key ): string {
		// 如果勾选了清除，返回空字符串
		if ( ! empty( $endpoint_input['clear_api_key'] ) ) {
			return '';
		}

		$api_key = trim( (string) ( $endpoint_input['api_key'] ?? '' ) );

		// 如果为空，保留原有值
		if ( $api_key === '' ) {
			$existing = get_option( 'wpmind_custom_endpoints', [] );
			return $existing[ $endpoint_key ]['api_key'] ?? '';
		}

		return sanitize_text_field( $api_key );
	}

	/**
	 * 清理图像端点配置
	 *
	 * @param mixed $input 输入数据
	 * @return array 清理后的图像端点配置
	 * @since 2.4.0
	 */
	public function sanitize_image_endpoints( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$sanitized           = [];
		$available_providers = [
			'openai_gpt_image',
			'google_gemini_image',
			'tencent_hunyuan',
			'bytedance_reve',
			'bytedance_seedream',
			'bytedance_doubao',
			'flux',
			'midjourney',
			'qwen_image',
		];

		foreach ( $available_providers as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}

			$provider_input = $input[ $key ];

			// 处理清除 API Key
			$api_key = $this->sanitize_image_api_key( $provider_input, $key );
			if ( ! empty( $provider_input['clear_api_key'] ) ) {
				$api_key = '';
			}

			$sanitized[ $key ] = [
				'enabled'         => ! empty( $provider_input['enabled'] ),
				'api_key'         => $api_key,
				'custom_base_url' => esc_url_raw( $provider_input['custom_base_url'] ?? '' ),
			];
		}

		return $sanitized;
	}

	/**
	 * 清理图像服务 API Key
	 *
	 * @param array  $provider_input 服务商输入数据
	 * @param string $provider_key   服务商标识
	 * @return string 处理后的 API Key
	 * @since 2.4.0
	 */
	private function sanitize_image_api_key( array $provider_input, string $provider_key ): string {
		$api_key = trim( (string) ( $provider_input['api_key'] ?? '' ) );

		// 如果是掩码值（********），保留原有值
		if ( $api_key === '' || $api_key === str_repeat( '*', 8 ) ) {
			$existing = get_option( 'wpmind_image_endpoints', [] );
			return $existing[ $provider_key ]['api_key'] ?? '';
		}

		return sanitize_text_field( $api_key );
	}

	/**
	 * 清理智能路由设置（统一保存策略，保留既有 provider_priority 等字段，遵循多站点锁项）.
	 *
	 * @param mixed $input 提交数据.
	 * @return array<string, mixed>
	 */
	public function sanitize_routing_settings( $input ): array {
		$existing = get_option( 'wpmind_routing_settings', [] );
		$merged   = is_array( $existing ) ? $existing : [];

		if ( ! is_array( $input ) ) {
			return $merged;
		}

		if ( isset( $input['strategy'] ) && is_scalar( $input['strategy'] ) ) {
			$locked = class_exists( MultisiteStore::class ) && MultisiteStore::is_key_locked( 'wpmind_routing_strategy' );
			if ( ! $locked ) {
				$raw                = sanitize_key( (string) $input['strategy'] );
				$merged['strategy'] = class_exists( '\\WPMind\\Routing\\IntelligentRouter' )
					? \WPMind\Routing\IntelligentRouter::normalize_strategy( $raw )
					: ( in_array( $raw, [ 'balanced', 'performance', 'economic', 'load_balanced' ], true ) ? $raw : 'balanced' );
			}
		}

		// 若用户在同页同时拖动了优先级排序，随主表单一并提交以免整页刷新丢失排序。
		if ( ! empty( $input['manual_priority_dirty'] ) && isset( $input['manual_priority_csv'] ) && is_string( $input['manual_priority_csv'] ) ) {
			$items = array_values(
				array_filter(
					array_map( 'sanitize_key', explode( ',', $input['manual_priority_csv'] ) ),
					static fn( string $id ): bool => '' !== $id
				)
			);
			if ( [] !== $items ) {
				$allowed = array_merge( [ WenpaiCloud::PROVIDER_ID ], ProviderDefinitions::ids() );
				$clean   = array_values( array_intersect( $items, $allowed ) );
				if ( [] !== $clean ) {
					$merged['provider_priority'] = $clean;
					update_option( 'wpmind_failover_order', $clean, false );
				}
			}
		}

		return $merged;
	}

	/**
	 * 清理超时设置
	 *
	 * @param mixed $input 输入值
	 * @return int 清理后的超时值
	 * @since 1.1.0
	 */
	public function sanitize_timeout( $input ): int {
		$timeout = absint( $input );
		return max( 10, min( 300, $timeout ) );
	}

	/**
	 * 清理 Exact Cache 开关
	 *
	 * @param mixed $input 输入值
	 * @return string
	 */
	public function sanitize_exact_cache_enabled( $input ): string {
		if ( ! empty( $input ) && in_array( (string) $input, [ '1', 'true', 'on', 'yes' ], true ) ) {
			return '1';
		}

		return '0';
	}

	/**
	 * 清理 Exact Cache 默认 TTL
	 *
	 * @param mixed $input 输入值
	 * @return int
	 */
	public function sanitize_exact_cache_ttl( $input ): int {
		$ttl = (int) $input;
		return max( 0, min( 86400, $ttl ) );
	}

	/**
	 * 清理 Exact Cache 最大条目
	 *
	 * @param mixed $input 输入值
	 * @return int
	 */
	public function sanitize_exact_cache_max_entries( $input ): int {
		$entries = (int) $input;

		if ( $entries <= 0 ) {
			return 500;
		}

		return min( 50000, max( 100, $entries ) );
	}

	/**
	 * 清理独立授权令牌：统一通过 Secrets::encrypt() 认证加密存库（Sodium 优先，失败关闭），
	 * 表单留空时保留（并平滑升级加密）原有令牌，且强制 autoload=false。
	 *
	 * @param mixed $input 输入值.
	 * @return string 加密后的密文或空串.
	 */
	public function sanitize_cloud_token( $input ): string {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( WenpaiCloud::OPTION_TOKEN, false );
		}

		$existing_raw = get_option( WenpaiCloud::OPTION_TOKEN, '' );
		$existing_str = is_string( $existing_raw ) ? trim( $existing_raw ) : '';

		if ( defined( 'WPMIND_CLOUD_TOKEN' ) && is_string( constant( 'WPMIND_CLOUD_TOKEN' ) ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_TOKEN' ) ) ) {
			return '' !== $existing_str && Secrets::is_encrypted( $existing_str )
				? $existing_str
				: Secrets::encrypt( $existing_str );
		}

		$trimmed = is_string( $input ) ? trim( $input ) : '';
		if ( '' === $trimmed ) {
			if ( '' === $existing_str ) {
				return '';
			}
			return Secrets::is_encrypted( $existing_str )
				? $existing_str
				: Secrets::encrypt( $existing_str );
		}

		$clean = sanitize_text_field( $trimmed );
		if ( '' === $clean ) {
			return '';
		}

		return Secrets::encrypt( $clean );
	}

	/**
	 * 发起独立站点网页授权绑定：生成一次性 state 并跳转 wenpai.net 授权页。
	 *
	 * @return void
	 */
	public function handle_cloud_connect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '权限不足。', 'wpmind' ), 403 );
		}
		check_admin_referer( 'wpmind_cloud_connect' );

		$user_id = get_current_user_id();
		$state   = bin2hex( random_bytes( 16 ) );
		set_transient( WenpaiCloud::CONNECT_STATE_PREFIX . $user_id, $state, 10 * MINUTE_IN_SECONDS );

		$return_url  = admin_url( 'admin-post.php?action=wpmind_cloud_callback' );
		$connect_url = WenpaiCloud::connect_url( $state, $return_url );

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Intentional external redirect to wenpai.net OAuth connect page.
		wp_redirect( esc_url_raw( $connect_url ) );
		exit;
	}

	/**
	 * 处理文派云授权回调：校验一次性 state、仅允许通过一次性授权码 code 服务端换取令牌并加密存库。
	 *
	 * 安全红线：严禁接收 URL Query 明文 `?token=` 参数，防止令牌泄露至访问日志、代理日志与 Referer。
	 *
	 * @return void
	 */
	public function handle_cloud_callback(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '权限不足。', 'wpmind' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Protected by one-time cryptographic state bound to user_id.
		$state     = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code      = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$site_uuid = isset( $_GET['site_uuid'] ) ? sanitize_text_field( wp_unslash( $_GET['site_uuid'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$user_id   = get_current_user_id();
		$state_key = WenpaiCloud::CONNECT_STATE_PREFIX . $user_id;
		$expected  = get_transient( $state_key );
		delete_transient( $state_key );

		if ( ! is_string( $expected ) || '' === $expected || '' === $state || ! hash_equals( $expected, $state ) ) {
			wp_safe_redirect(
				self::url(
					[
						'tab'          => 'cloud',
						'cloud_notice' => 'state_invalid',
					]
				)
			);
			exit;
		}

		if ( '' === $code ) {
			wp_safe_redirect(
				self::url(
					[
						'tab'          => 'cloud',
						'cloud_notice' => 'missing_token',
					]
				)
			);
			exit;
		}

		$exchanged = WenpaiCloud::exchange_connect_code( $code, $site_uuid );
		if ( is_wp_error( $exchanged ) ) {
			wp_safe_redirect(
				self::url(
					[
						'tab'          => 'cloud',
						'cloud_notice' => 'exchange_failed',
					]
				)
			);
			exit;
		}

		$token = $exchanged['token'];
		if ( '' === $token || ! WenpaiCloud::save_standalone_token( $token ) ) {
			wp_safe_redirect(
				self::url(
					[
						'tab'          => 'cloud',
						'cloud_notice' => 'missing_token',
					]
				)
			);
			exit;
		}

		if ( '' !== $exchanged['site_uuid'] ) {
			update_option( WenpaiCloud::OPTION_SITE_UUID, $exchanged['site_uuid'], false );
		}
		if ( null !== $exchanged['credits_balance'] || null !== $exchanged['credits_limit_month'] ) {
			$credits = [
				'updated_at' => time(),
			];
			if ( null !== $exchanged['credits_balance'] ) {
				$credits['remaining']             = $exchanged['credits_balance'];
				$credits['available_for_service'] = $exchanged['credits_balance'];
			}
			if ( null !== $exchanged['credits_limit_month'] ) {
				$credits['limit'] = $exchanged['credits_limit_month'];
			}
			update_option( WenpaiCloud::OPTION_CREDITS, $credits, false );
		}

		update_option( WenpaiCloud::OPTION_ENABLED, '1' );

		wp_safe_redirect(
			self::url(
				[
					'tab'          => 'cloud',
					'cloud_notice' => 'connected',
				]
			)
		);
		exit;
	}

	/**
	 * 解除独立站点授权绑定（仅作用于非 WPCY 托管的独立令牌）。
	 *
	 * @return void
	 */
	public function handle_cloud_disconnect(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '权限不足。', 'wpmind' ), 403 );
		}
		check_admin_referer( 'wpmind_cloud_disconnect' );

		WenpaiCloud::clear_standalone_binding();

		wp_safe_redirect(
			self::url(
				[
					'tab'          => 'cloud',
					'cloud_notice' => 'disconnected',
				]
			)
		);
		exit;
	}

	/**
	 * 渲染设置页面（kit 壳 + 视图路由）
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 显示保存成功消息.
		settings_errors( 'wpmind_messages' );

		$view = self::current_view();
		$template = WPMIND_PLUGIN_DIR . 'templates/admin/views/' . $view . '.php';
		if ( ! file_exists( $template ) ) {
			$template = WPMIND_PLUGIN_DIR . 'templates/admin/views/overview.php';
		}

		include WPMIND_PLUGIN_DIR . 'templates/admin/page.php';
	}

	/**
	 * 通过套件统一注册 WordPress 插件列表（plugins.php）操作链接与行元信息
	 *
	 * @since 1.1.0
	 */
	public function register_plugin_list_links(): void {
		if ( ! defined( 'WPMIND_PLUGIN_FILE' ) || ! class_exists( '\Wenpai_Admin_Shell', false ) ) {
			return;
		}
		$display    = SuiteIntegration::display();
		$hide_links = ! empty( $display['whitelabel'] ) && ! empty( $display['hide_links'] );

		\Wenpai_Admin_Shell::register_plugin_links(
			WPMIND_PLUGIN_FILE,
			[
				'slug'         => 'wpmind',
				'settings_url' => self::url(),
				'homepage_url' => $hide_links ? '' : $display['homepage_url'],
				'docs_url'     => $display['docs_url'],
				'support_url'  => $display['feedback_url'],
			]
		);
	}
}

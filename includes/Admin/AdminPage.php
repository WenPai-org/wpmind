<?php
/**
 * Admin page rendering and settings.
 *
 * @package WPMind\Admin
 * @since 3.3.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\Secrets;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\WenpaiCloud;
use WPMind\WPMind;

require_once __DIR__ . '/AdminPageSanitizeTrait.php';
require_once __DIR__ . '/AdminPageCloudTrait.php';

/**
 * Class AdminPage
 */
final class AdminPage {

	use AdminPageSanitizeTrait;
	use AdminPageCloudTrait;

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
		$display = SuiteIntegration::display();
		$label   = $display['menu_label'];
		$title   = $display['brand'];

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
	 * WordPress 左侧菜单单色 SVG 图标（base64 data URI）。
	 *
	 * @return string
	 */
	private static function menu_icon_data_uri(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="8" width="16" height="12" rx="2"/><path d="M12 8V4"/><circle cx="12" cy="3" r="1"/><circle cx="9" cy="13" r="1" fill="currentColor" stroke="none"/><circle cx="15" cy="13" r="1" fill="currentColor" stroke="none"/><path d="M9 17h6"/></svg>';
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

		// 智能路由独立参数表单（仅保存超时与默认服务，避免覆盖端点列表）.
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
	 * 渲染设置页面（kit 壳 + 视图路由）
	 */
	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 显示保存成功消息
		settings_errors( 'wpmind_messages' );

		$view = self::current_view();
		$template = WPMIND_PLUGIN_DIR . 'templates/admin/views/' . $view . '.php';
		if ( ! file_exists( $template ) ) {
			$template = WPMIND_PLUGIN_DIR . 'templates/admin/views/overview.php';
		}

		include WPMIND_PLUGIN_DIR . 'templates/admin/page.php';
	}

	/**
	 * 插件操作链接
	 *
	 * @param array $links 现有链接
	 * @return array 修改后的链接
	 */
	public function plugin_action_links( array $links ): array {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::url() ),
			esc_html__( '设置', 'wpmind' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * 插件行元信息
	 *
	 * @param array  $links 现有链接
	 * @param string $file  插件文件
	 * @return array 修改后的链接
	 * @since 1.1.0
	 */
	public function plugin_row_meta( array $links, string $file ): array {
		if ( plugin_basename( WPMIND_PLUGIN_FILE ) !== $file ) {
			return $links;
		}

		$display  = SuiteIntegration::display();
		$docs_url = $display['docs_url'];
		if ( '' !== $docs_url ) {
			$links[] = sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( $docs_url ),
				esc_html__( '文档', 'wpmind' )
			);
		}

		return $links;
	}
}

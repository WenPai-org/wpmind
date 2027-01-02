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
 * Tested up to: 7.2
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

if ( version_compare( PHP_VERSION, '8.1.0', '<' ) ) {
	if ( function_exists( 'add_action' ) ) {
		$wpmind_php_notice = static function (): void {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( '文派心思（WPMind）需要 PHP 8.1 或更高版本，当前环境版本过低，插件已暂停加载。', 'wpmind' );
			echo '</p></div>';
		};
		add_action( 'admin_notices', $wpmind_php_notice );
		add_action( 'network_admin_notices', $wpmind_php_notice );
	}
	return;
}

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


	use Bootstrap\EndpointAndRoutingTrait;
	use Bootstrap\UsageAndImageHooksTrait;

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

// WP-CLI Demo-Data Fixture Pack (DEMO-STD-2026-21): `wp wpmind demo <seed|reset|status>`.
if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) && is_callable( [ '\WP_CLI', 'add_command' ] ) ) {
	call_user_func( [ '\WP_CLI', 'add_command' ], 'wpmind demo', Demo\DemoCliCommand::class );
}

// 加载 Provider 注册模块
require_once WPMIND_PLUGIN_DIR . 'includes/Providers/register.php';

// Bisheng Open Plugin Editable Contract v1.0 (zero lock-in; lazy path registration only).
if ( function_exists( 'add_filter' ) ) {
	$wpmind_bisheng_manifest = static function ( $manifests ) {
		if ( is_array( $manifests ) ) {
			$manifests['wpmind'] = __DIR__ . '/bisheng.json';
		}
		return $manifests;
	};
	add_filter( 'bisheng_plugin_manifests', $wpmind_bisheng_manifest );
}

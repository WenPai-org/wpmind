<?php
/**
 * Provider 注册入口
 *
 * @package WPMind
 * @since 1.3.0
 */

declare(strict_types=1);

namespace WPMind\Providers;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 判断是否开启 Provider 注册调试日志（需显式开启 WPMIND_DEBUG_PROVIDERS 或 WPMIND_DEBUG，避免在 WP_DEBUG 下每次请求刷屏）.
 *
 * @return bool
 */
function is_provider_debug_enabled(): bool {
	if ( defined( 'WPMIND_DEBUG_PROVIDERS' ) ) {
		return (bool) constant( 'WPMIND_DEBUG_PROVIDERS' );
	}

	return defined( 'WPMIND_DEBUG' ) && (bool) constant( 'WPMIND_DEBUG' );
}

/**
 * 调试日志（仅在显式开启 WPMIND_DEBUG_PROVIDERS 或 WPMIND_DEBUG 时输出）.
 *
 * @param string $message 调试消息.
 * @return void
 */
function debug_log( string $message ): void {
	if ( is_provider_debug_enabled() ) {
		error_log( '[WPMind] ' . $message );
	}
}

/**
 * 注册 WPMind Providers 到 WP AI Client
 */
function register_wpmind_providers(): void {
	static $registered = false;

	if ( $registered ) {
		return;
	}

	// WP 7.0+ 禁用 AI 时跳过注册
	if ( function_exists( 'wp_supports_ai' ) && ! wp_supports_ai() ) {
		debug_log( 'AI support disabled by wp_supports_ai()' );
		return;
	}

	// 检查 WP AI Client 是否可用
	if ( ! class_exists( 'WordPress\\AiClient\\AiClient' ) ) {
		debug_log( 'AiClient class not found' );
		return;
	}

	// 检查 OpenAI 兼容抽象基类与契约是否完整（防止 WP 7.x 归档路径截断触发致命错误）.
	if (
		! ProviderRegistrar::has_required_ai_client_classes() ||
		! class_exists( 'WordPress\\AiClient\\Providers\\OpenAiCompatibleImplementation\\AbstractOpenAiCompatibleModelMetadataDirectory' )
	) {
		debug_log( 'WP AI Client OpenAI-compatible base classes not found; skipping provider registration' );
		return;
	}

	// 检查 WPMind 是否已初始化
	if ( ! function_exists( 'WPMind\\wpmind' ) ) {
		debug_log( 'WPMind not initialized' );
		return;
	}

	// 检查 HTTP 发现策略是否可用（WP 7.0 核心 或 旧 AI 插件）
	$has_core_strategy   = class_exists( 'WP_AI_Client_Discovery_Strategy' );
	$has_plugin_strategy = class_exists( 'WordPress\\AI_Client\\HTTP\\WP_AI_Client_Discovery_Strategy' );

	if ( ! $has_core_strategy && ! $has_plugin_strategy ) {
		debug_log( 'WP_AI_Client_Discovery_Strategy not found (neither core nor plugin)' );
		return;
	}

	$registered = true;

	// WP 7.0 核心已在 wp-settings.php 调用 init()，仅旧 AI 插件需要手动初始化
	if ( ! $has_core_strategy && $has_plugin_strategy ) {
		\WordPress\AI_Client\HTTP\WP_AI_Client_Discovery_Strategy::init();
	}

	$plugin    = \WPMind\wpmind();
	$endpoints = $plugin->get_custom_endpoints();

	debug_log( 'Registering providers. Endpoints: ' . implode( ', ', array_keys( $endpoints ) ) );

	// 获取 ProviderRegistry 实例
	$registry = \WordPress\AiClient\AiClient::defaultRegistry();

	// 使用 ProviderRegistrar 注册所有已启用的 Provider
	ProviderRegistrar::registerProviders( $registry, $endpoints );

	// 调试：列出已注册的 Provider
	$registeredIds = $registry->getRegisteredProviderIds();
	debug_log( 'Registered provider IDs: ' . implode( ', ', $registeredIds ) );
}

// 在 init 钩子以优先级 5 注册 Provider
add_action( 'init', __NAMESPACE__ . '\\register_wpmind_providers', 5 );

// 备用：REST API 请求时也需要注册
add_action(
	'rest_api_init',
	function (): void {
		register_wpmind_providers();
	},
	5
);

// 远程模型目录：admin_init 低频刷新，transient 兜底，前台零网络开销.
\WPMind\Provider\Catalog\RemoteCatalog::boot();

/**
 * 获取 WPMind 配置的 API Key 凭据
 */
function get_wpmind_credentials(): array {
	static $cache = null;

	if ( $cache !== null ) {
		return $cache;
	}

	$cache = [];

	if ( ! function_exists( 'WPMind\\wpmind' ) ) {
		return $cache;
	}

	$plugin    = \WPMind\wpmind();
	$endpoints = $plugin->get_custom_endpoints();

	foreach ( $endpoints as $provider_id => $endpoint ) {
		if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === $provider_id ) {
			continue;
		}
		if ( ! empty( $endpoint['enabled'] ) && ! empty( $endpoint['api_key'] ) ) {
			$cache[ $provider_id ] = $endpoint['api_key'];
		}
	}

	// WP 7.x: fall back to the Connectors-stored key (read-only) when the
	// wpmind option has no key for a provider.
	foreach ( ProviderRegistrar::getSupportedProviderIds() as $provider_id ) {
		if ( isset( $cache[ $provider_id ] ) && '' !== (string) $cache[ $provider_id ] ) {
			continue;
		}
		$connector_key = \WPMind\Provider\ConnectorCredentials::key_for( $provider_id );
		if ( '' !== $connector_key ) {
			$cache[ $provider_id ] = $connector_key;
		}
	}

	return $cache;
}

/**
 * 使用 pre_option 过滤器短路返回合并后的凭据
 */
function pre_option_credentials( $pre_option ) {
	static $in_filter = false;
	if ( $in_filter ) {
		return $pre_option;
	}

	$wpmind_creds = get_wpmind_credentials();

	if ( empty( $wpmind_creds ) ) {
		return $pre_option;
	}

	$in_filter = true;

	remove_filter( 'pre_option_wp_ai_client_provider_credentials', __NAMESPACE__ . '\\pre_option_credentials' );
	$original = get_option( 'wp_ai_client_provider_credentials', [] );
	add_filter( 'pre_option_wp_ai_client_provider_credentials', __NAMESPACE__ . '\\pre_option_credentials' );

	$in_filter = false;

	if ( ! is_array( $original ) ) {
		$original = [];
	}

	return array_merge( $original, $wpmind_creds );
}

// WordPress 7.0+ owns provider credentials through Connectors. The legacy
// option bridge remains available only when the Connectors API is absent.
if ( ! class_exists( 'WP_Connector_Registry' ) ) {
	add_filter( 'pre_option_wp_ai_client_provider_credentials', __NAMESPACE__ . '\\pre_option_credentials', 1 );
}

// WP 7.0+ native Settings > Connectors metadata bridge (graceful no-op on WP < 7.0).
\WPMind\Provider\Compat\ConnectorsBridge::register();

// Multisite shared key pool, base_prefix quota ledger, and subsite isolation hooks.
\WPMind\Multisite\NetworkBootstrap::init();

// WPBee external governance tools & WP 6.9+ Core Abilities bridge (read-only governance only).
\WPMind\MCP\GovernanceToolsBridge::init();

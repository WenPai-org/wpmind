<?php
/**
 * 文派心思官方算力（Wenpai Cloud）与代理商锁 Key 配置中心。
 *
 * 负责官方托管算力端点参数、令牌派生、状态聚合、响应头余额回写，
 * 以及代理商/运维在 wp-config.php 中锁定 Provider 与注入 Key 的统一读取。
 *
 * @package WPMind\Provider
 * @since 0.14.0
 */

declare(strict_types=1);

namespace WPMind\Provider;

require_once __DIR__ . '/WenpaiCloudConfigTrait.php';
require_once __DIR__ . '/WenpaiCloudStatusBalanceTrait.php';
require_once __DIR__ . '/WenpaiCloudLockingTrait.php';

/**
 * 官方托管算力与锁定凭证辅助类。
 *
 * @since 0.14.0
 */
final class WenpaiCloud {

	use WenpaiCloudConfigTrait;
	use WenpaiCloudStatusBalanceTrait;
	use WenpaiCloudLockingTrait;

	/**
	 * 官方算力 Provider 标识。
	 */
	public const PROVIDER_ID = 'wenpai_cloud';

	/**
	 * 官方算力默认网关地址。
	 */
	public const DEFAULT_BASE_URL = 'https://mind-api.wenpai.net/v1';

	/**
	 * 心思点数补充页地址。
	 */
	public const TOPUP_URL = 'https://wenpai.net/mind-credits';

	/**
	 * 独立站点网页授权绑定入口地址（未安装 WPCY 时使用）。
	 */
	public const CONNECT_URL = 'https://wenpai.net/connect/mind';

	/**
	 * 启用状态 option 名。
	 */
	public const OPTION_ENABLED = 'wpmind_cloud_enabled';

	/**
	 * 混用路由策略 option 名（primary / fallback / capability）。
	 */
	public const OPTION_MODE = 'wpmind_cloud_mode';

	/**
	 * 自定义网关地址 option 名。
	 */
	public const OPTION_BASE_URL = 'wpmind_cloud_base_url';

	/**
	 * 独立站点 UUID option 名（未安装 WPCY 时按需生成）。
	 */
	public const OPTION_SITE_UUID = 'wpmind_cloud_site_uuid';

	/**
	 * 独立授权一次性 state transient 前缀。
	 */
	public const CONNECT_STATE_PREFIX = 'wpmind_cloud_connect_state_';

	/**
	 * 混用模式：全托管优先（优先走心思 AI，异常可回退自备 Key）。
	 */
	public const MODE_PRIMARY = 'primary';

	/**
	 * 混用模式：自备 Key 优先，心思 AI 作为熔断/缺省备援。
	 */
	public const MODE_FALLBACK = 'fallback';

	/**
	 * 混用模式：仅补齐缺失能力（常规文本走自备 Key，视觉/图像/高阶推理走心思 AI）。
	 */
	public const MODE_CAPABILITY = 'capability';

	/**
	 * 本地回退令牌 option 名。
	 */
	public const OPTION_TOKEN = 'wpmind_cloud_token';

	/**
	 * 心思点数缓存 option 名（autoload=false）。
	 */
	public const OPTION_CREDITS = 'wpmind_cloud_credits';
}

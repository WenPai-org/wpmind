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

/**
 * 官方托管算力与锁定凭证辅助类。
 *
 * @since 0.14.0
 */
final class WenpaiCloud {

	use WenpaiCloud\ConfigAndLockTrait;
	use WenpaiCloud\TokenAndBindingTrait;
	use WenpaiCloud\WalletStatusTrait;
	use WenpaiCloud\CardRedeemTrait;
	use WenpaiCloud\ConnectFlowTrait;
	use WenpaiCloud\BalanceRefreshTrait;

	/**
	 * 官方算力 Provider 标识。
	 */
	public const PROVIDER_ID = 'wenpai_cloud';

	/**
	 * 官方算力默认网关地址。
	 */
	public const DEFAULT_BASE_URL = 'https://mind-api.wenpai.net/v1';

	/**
	 * 统一积分收银台默认地址（1 元 = 1,000 积分）。
	 */
	public const TOPUP_URL = 'https://wenpai.net/checkout/credits?source=wpmind';

	/**
	 * 独立站点网页授权绑定入口地址（未安装 WPCY 时使用）。
	 */
	public const CONNECT_URL = 'https://wenpai.net/connect/mind';

	/**
	 * 共享钱包充值卡核销端点地址。
	 */
	public const WALLET_REDEEM_URL = 'https://license.wenpai.net/api/v1/wallet/redeem';

	/**
	 * 允许携带受管令牌的官方网关宿主白名单。
	 *
	 * @var list<string>
	 */
	public const OFFICIAL_HOSTS = [
		'mind-api.wenpai.net',
		'license.wenpai.net',
		'custom-mind.wenpai.net',
	];

	/**
	 * 交互式钱包/账户/换票请求超时上限（秒，<= 5s 防阻塞 PHP-FPM）。
	 */
	public const INTERACTIVE_TIMEOUT = 5;

	/**
	 * WPCY 托管钱包状态瞬态缓存键。
	 */
	public const TRANSIENT_WALLET_STATUS = 'wpmind_wpcy_wallet_status';

	/**
	 * 核销 429 速率限制本地冷却瞬态键（15 分钟）。
	 */
	public const TRANSIENT_REDEEM_COOLDOWN = 'wpmind_redeem_cooldown';

	/**
	 * 核销上游 5xx/网络超时短期退避瞬态键（30 秒）。
	 */
	public const TRANSIENT_REDEEM_BACKOFF = 'wpmind_redeem_backoff';

	/**
	 * 单卡并发防抖锁瞬态前缀。
	 */
	public const TRANSIENT_REDEEM_LOCK_PREFIX = 'wpmind_redeem_lock_';

	/**
	 * 余额刷新 429 短期冷却瞬态键（60 秒）。
	 */
	public const TRANSIENT_REFRESH_COOLDOWN = 'wpmind_cloud_refresh_cooldown';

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
	 * 统一积分缓存 option 名（autoload=false）。
	 */
	public const OPTION_CREDITS = 'wpmind_cloud_credits';
}

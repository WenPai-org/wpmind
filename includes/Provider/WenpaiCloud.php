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

	/**
	 * 获取官方网关 Base URL（去除结尾斜杠）。
	 *
	 * 优先级：常量 WPMIND_CLOUD_BASE_URL > option wpmind_cloud_base_url > filter wpmind_cloud_base_url > 默认地址。
	 *
	 * @return string
	 */
	public static function base_url(): string {
		if ( defined( 'WPMIND_CLOUD_BASE_URL' ) ) {
			$const_url = constant( 'WPMIND_CLOUD_BASE_URL' );
			if ( is_string( $const_url ) && '' !== trim( $const_url ) ) {
				$valid_const = self::validate_https_url( $const_url, false );
				return '' !== $valid_const ? $valid_const : self::DEFAULT_BASE_URL;
			}
		}

		$option_url = get_option( self::OPTION_BASE_URL, '' );
		$valid_opt  = is_string( $option_url ) && '' !== trim( $option_url )
			? self::validate_https_url( $option_url, false )
			: '';
		$default    = '' !== $valid_opt ? $valid_opt : self::DEFAULT_BASE_URL;

		$filtered = apply_filters( 'wpmind_cloud_base_url', $default );
		if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
			$valid_filtered = self::validate_https_url( $filtered, false );
			if ( '' !== $valid_filtered ) {
				return $valid_filtered;
			}
		}

		return rtrim( $default, '/' );
	}

	/**
	 * 校验公网 HTTPS 端点 URL（拒绝 http、内网/回环/链路本地 IP、账号密码、锚点及非法查询串）。
	 *
	 * @param string $url         待校验 URL.
	 * @param bool   $allow_query 是否允许带查询参数.
	 * @return string 规范化后的无尾斜杠 URL；不合法时返回空串.
	 */
	public static function validate_https_url( string $url, bool $allow_query = false ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$cleaned = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, [ 'https' ] ) : $url;
		if ( '' === $cleaned ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback when wp_parse_url stub is absent.
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $cleaned ) : parse_url( $cleaned );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
			return '';
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}

		if ( ! $allow_query && isset( $parts['query'] ) ) {
			return '';
		}

		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		if ( '' === $host || 'localhost' === $host ) {
			return '';
		}
		foreach ( [ '.localhost', '.local', '.internal', '.arpa' ] as $blocked_suffix ) {
			$slen = strlen( $blocked_suffix );
			if ( strlen( $host ) > $slen && substr( $host, -$slen ) === $blocked_suffix ) {
				return '';
			}
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return '';
			}
			// Reject RFC 6598 Carrier-Grade NAT 100.64.0.0/10.
			if ( 1 === preg_match( '/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $host ) ) {
				return '';
			}
		}

		if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $cleaned ) ) {
			return '';
		}

		return isset( $parts['query'] ) ? $cleaned : rtrim( $cleaned, '/\\' );
	}

	/**
	 * 判断目标 URL 是否属于允许附带受管令牌的文派官方 HTTPS 宿主白名单。
	 *
	 * @param string $url         目标 URL.
	 * @param bool   $allow_query 是否允许查询串.
	 * @return bool
	 */
	public static function is_official_url( string $url, bool $allow_query = false ): bool {
		$valid = self::validate_https_url( $url, $allow_query );
		if ( '' === $valid ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $valid ) : parse_url( $valid );
		$host  = is_array( $parts ) && isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		if ( '' === $host ) {
			return false;
		}

		$raw_hosts = apply_filters( 'wpmind_cloud_official_hosts', self::OFFICIAL_HOSTS );
		$allowed   = self::OFFICIAL_HOSTS;
		if ( is_array( $raw_hosts ) ) {
			foreach ( $raw_hosts as $item ) {
				if ( is_string( $item ) && '' !== trim( $item ) ) {
					$allowed[] = strtolower( trim( $item ) );
				}
			}
		}

		return in_array( $host, $allowed, true );
	}

	/**
	 * 获取心思 AI 与自备 Key 的混用路由模式。
	 *
	 * @return string primary|fallback|capability
	 */
	public static function routing_mode(): string {
		$raw = get_option( self::OPTION_MODE, self::MODE_PRIMARY );
		$raw = is_string( $raw ) ? sanitize_key( $raw ) : self::MODE_PRIMARY;

		if ( in_array( $raw, [ self::MODE_PRIMARY, self::MODE_FALLBACK, self::MODE_CAPABILITY ], true ) ) {
			return $raw;
		}

		return self::MODE_PRIMARY;
	}

	/**
	 * 获取三种混用模式的展示文案。
	 *
	 * @return array<string, array{label: string, desc: string}>
	 */
	public static function mode_options(): array {
		return [
			self::MODE_PRIMARY    => [
				'label' => __( '全托管优先', 'wpmind' ),
				'desc'  => __( '优先使用文派心思官方算力，免维护第三方 Key；异常时自动回退自备 Key。', 'wpmind' ),
			],
			self::MODE_FALLBACK   => [
				'label' => __( '自备优先', 'wpmind' ),
				'desc'  => __( '平时走自备 Key，仅在主服务熔断或限流时由文派心思官方算力顶上。', 'wpmind' ),
			],
			self::MODE_CAPABILITY => [
				'label' => __( '按能力补充', 'wpmind' ),
				'desc'  => __( '常规文本走自备 Key，视觉、生图与深度推理自动走文派心思官方算力。', 'wpmind' ),
			],
		];
	}

	/**
	 * 获取计费单位文案（全生态统一计价单位：1 元 = 1,000 积分）。
	 *
	 * @return string
	 */
	public static function unit_label(): string {
		return __( '积分', 'wpmind' );
	}

	/**
	 * 判断官方算力是否已启用。
	 *
	 * 优先级：常量 WPMIND_CLOUD_ENABLED > option wpmind_cloud_enabled === '1'。
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		if ( defined( 'WPMIND_CLOUD_ENABLED' ) ) {
			return (bool) constant( 'WPMIND_CLOUD_ENABLED' );
		}

		$raw = get_option( self::OPTION_ENABLED, '0' );
		return '1' === $raw || 1 === $raw || true === $raw;
	}

	/**
	 * 派生本次请求使用的官方算力令牌。
	 *
	 * 安全边界：受管/站点保存的文派令牌（常量 WPMIND_CLOUD_TOKEN、WPCY 服务令牌 wpw_*、
	 * wenpai_sign_cloud_request 派生令牌与本地加密独立令牌）仅允许发往官方宿主白名单。
	 *
	 * @param string|null $target_url 目标网关地址（默认读取 self::base_url()）.
	 * @return string
	 */
	public static function derive_request_token( ?string $target_url = null ): string {
		$effective_target = null !== $target_url && '' !== trim( $target_url )
			? trim( $target_url )
			: self::base_url();

		if ( ! self::is_official_url( $effective_target, true ) ) {
			return '';
		}

		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) ) {
				return trim( $const_token );
			}
		}

		if ( class_exists( '\\WPMind\\Admin\\SuiteIntegration' ) ) {
			$cred = \WPMind\Admin\SuiteIntegration::service_credential( 'wpmind' );
			if ( null !== $cred && '' !== $cred['token'] ) {
				return $cred['token'];
			}
		}

		$signed = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
			'wenpai_sign_cloud_request',
			'',
			[
				'scope'  => 'mind:gateway',
				'target' => $effective_target,
			]
		);

		if ( is_string( $signed ) && '' !== trim( $signed ) ) {
			return trim( $signed );
		}

		if ( is_array( $signed ) && isset( $signed['token'] ) && is_string( $signed['token'] ) && '' !== trim( $signed['token'] ) ) {
			return trim( $signed['token'] );
		}

		return self::read_standalone_token();
	}

	/**
	 * 读取无 WPCY 独立站直连钱包核销可用的服务令牌（绝不调用 mind-api 网关派生钩子）。
	 *
	 * @return string
	 */
	private static function derive_direct_redeem_token(): string {
		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) ) {
				return trim( $const_token );
			}
		}

		return self::read_standalone_token();
	}

	/**
	 * 判断给定令牌是否属于受管或文派官方签发令牌（严禁发往非官方白名单宿主）。
	 *
	 * @param string $token 待检测令牌.
	 * @return bool
	 */
	public static function is_managed_token_value( string $token ): bool {
		$token = trim( $token );
		if ( '' === $token ) {
			return false;
		}

		if ( 0 === strpos( $token, 'wpw_' ) || 0 === strpos( $token, 'wmc_' ) || 0 === strpos( $token, 'v1.' ) ) {
			return true;
		}

		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) && hash_equals( trim( $const_token ), $token ) ) {
				return true;
			}
		}

		if ( class_exists( '\\WPMind\\Admin\\SuiteIntegration' ) ) {
			$cred = \WPMind\Admin\SuiteIntegration::service_credential( 'wpmind' );
			if ( null !== $cred && '' !== $cred['token'] && hash_equals( $cred['token'], $token ) ) {
				return true;
			}
		}

		$saved = self::read_standalone_token();
		if ( '' !== $saved && hash_equals( $saved, $token ) ) {
			return true;
		}

		return false;
	}

	/**
	 * 读取并解密本地独立授权令牌；若检测到历史明文存量则自动平滑重加密写回（autoload=false）。
	 *
	 * @return string 解密后的明文令牌，不存在或解密失败时返回空串.
	 */
	public static function read_standalone_token(): string {
		$raw = get_option( self::OPTION_TOKEN, '' );
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}

		if ( Secrets::is_encrypted( $raw ) ) {
			return Secrets::decrypt( $raw );
		}

		$sealed = Secrets::encrypt( $raw );
		if ( '' !== $sealed ) {
			update_option( self::OPTION_TOKEN, $sealed, false );
		}

		return $raw;
	}

	/**
	 * 判断是否存在独立站点授权令牌（常量或本地加密 option）。
	 *
	 * @return bool
	 */
	public static function has_standalone_token(): bool {
		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) ) {
				return true;
			}
		}

		return '' !== self::read_standalone_token();
	}

	/**
	 * 返回独立授权令牌的脱敏指纹（不包含原文）。
	 *
	 * @return string
	 */
	public static function standalone_token_fingerprint(): string {
		$raw = '';
		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) ) {
				$raw = trim( $const_token );
			}
		}
		if ( '' === $raw ) {
			$raw = self::read_standalone_token();
		}

		return '' !== $raw ? Secrets::fingerprint( $raw ) : '';
	}

	/**
	 * 加密保存独立站点授权令牌（Sodium 优先认证加密，失败关闭绝不明文落库，禁止 autoload）。
	 *
	 * @param string $token 授权令牌原文或已封装密文.
	 * @return bool
	 */
	public static function save_standalone_token( string $token ): bool {
		$token = trim( $token );
		if ( '' === $token ) {
			return false;
		}
		$sealed = Secrets::encrypt( $token );
		if ( '' === $sealed ) {
			return false;
		}
		update_option( self::OPTION_TOKEN, $sealed, false );
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION_TOKEN, false );
		}
		return true;
	}

	/**
	 * 清除独立站点授权令牌与积分缓存，并在无 WPCY 托管凭据时关闭官方算力启用态。
	 *
	 * @return void
	 */
	public static function clear_standalone_binding(): void {
		delete_option( self::OPTION_TOKEN );
		delete_option( self::OPTION_CREDITS );
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_WALLET_STATUS );
			delete_transient( self::TRANSIENT_REDEEM_COOLDOWN );
			delete_transient( self::TRANSIENT_REDEEM_BACKOFF );
			delete_transient( self::TRANSIENT_REFRESH_COOLDOWN );
		}

		$has_wpcy_cred = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			&& null !== \WPMind\Admin\SuiteIntegration::service_credential( 'wpmind' );
		if ( ! $has_wpcy_cred && ! self::has_standalone_token() && ! defined( 'WPMIND_CLOUD_ENABLED' ) ) {
			update_option( self::OPTION_ENABLED, '0' );
		}
	}

	/**
	 * 站点解绑 WPCY 通行证时，清空本地缓存的钱包状态、瞬态、WPCY 下发令牌与残留启用态。
	 *
	 * 不影响站点已配置的自有密钥（BYOK）端点；无剩余独立令牌时同步重置 wpmind_cloud_enabled = '0'，
	 * 防止代理商解绑交付后出现「待绑定」假告警并自动恢复纯 BYOK 隐身。
	 *
	 * @param string $site_uuid 解绑的站点 UUID（可选）.
	 * @return void
	 */
	public static function clear_wpcy_caches( string $site_uuid = '' ): void {
		delete_option( self::OPTION_CREDITS );

		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_WALLET_STATUS );
			delete_transient( self::TRANSIENT_REDEEM_COOLDOWN );
			delete_transient( self::TRANSIENT_REDEEM_BACKOFF );
			delete_transient( self::TRANSIENT_REFRESH_COOLDOWN );
		}

		$plain_token = self::read_standalone_token();
		if ( '' !== $plain_token && 0 === strpos( $plain_token, 'wpw_' ) ) {
			delete_option( self::OPTION_TOKEN );
		} else {
			$raw_opt = get_option( self::OPTION_TOKEN, '' );
			if ( is_string( $raw_opt ) && 0 === strpos( trim( $raw_opt ), 'wpw_' ) ) {
				delete_option( self::OPTION_TOKEN );
			}
		}

		$site_uuid = trim( $site_uuid );
		if ( '' !== $site_uuid ) {
			$stored_uuid = get_option( self::OPTION_SITE_UUID, '' );
			if ( is_string( $stored_uuid ) && trim( $stored_uuid ) === $site_uuid ) {
				delete_option( self::OPTION_SITE_UUID );
			}
		}

		if ( ! self::has_standalone_token() && ! defined( 'WPMIND_CLOUD_ENABLED' ) ) {
			update_option( self::OPTION_ENABLED, '0' );
		}
	}

	/**
	 * 规范化 wallet_status v2 分桶明细。
	 *
	 * @param mixed $raw 原始 breakdown 或包含 breakdown 的 wallet_status 数组.
	 * @return array{
	 *     cash: int,
	 *     gift: int,
	 *     scoped_promo: int,
	 *     next_expiring_amount: int,
	 *     next_expiring_at: ?string
	 * }|null
	 */
	public static function normalize_wallet_breakdown( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$bd = isset( $raw['breakdown'] ) && is_array( $raw['breakdown'] )
			? $raw['breakdown']
			: $raw;

		$has_nested = array_key_exists( 'cash', $bd )
			|| array_key_exists( 'gift', $bd )
			|| array_key_exists( 'scoped_promo', $bd );

		$has_flat = array_key_exists( 'cash_balance_points', $raw )
			|| array_key_exists( 'promo_balance_points', $raw )
			|| array_key_exists( 'gift_balance_points', $raw )
			|| array_key_exists( 'scoped_promo_balance_points', $raw );

		if ( ! $has_nested && ! $has_flat ) {
			return null;
		}

		if ( $has_nested ) {
			$next_exp_at = isset( $bd['next_expiring_at'] ) && is_string( $bd['next_expiring_at'] )
				? trim( $bd['next_expiring_at'] )
				: '';

			return [
				'cash'                 => isset( $bd['cash'] ) && is_numeric( $bd['cash'] ) ? max( 0, (int) $bd['cash'] ) : 0,
				'gift'                 => isset( $bd['gift'] ) && is_numeric( $bd['gift'] ) ? max( 0, (int) $bd['gift'] ) : 0,
				'scoped_promo'         => isset( $bd['scoped_promo'] ) && is_numeric( $bd['scoped_promo'] ) ? max( 0, (int) $bd['scoped_promo'] ) : 0,
				'next_expiring_amount' => isset( $bd['next_expiring_amount'] ) && is_numeric( $bd['next_expiring_amount'] ) ? max( 0, (int) $bd['next_expiring_amount'] ) : 0,
				'next_expiring_at'     => '' !== $next_exp_at ? $next_exp_at : null,
			];
		}

		$next_exp_at = isset( $raw['promo_next_expiry_at'] ) && is_string( $raw['promo_next_expiry_at'] )
			? trim( $raw['promo_next_expiry_at'] )
			: ( isset( $raw['next_expiring_at'] ) && is_string( $raw['next_expiring_at'] ) ? trim( $raw['next_expiring_at'] ) : '' );

		$scoped_raw = $raw['scoped_promo_balance_points'] ?? ( $raw['promo_balance_points'] ?? 0 );

		return [
			'cash'                 => isset( $raw['cash_balance_points'] ) && is_numeric( $raw['cash_balance_points'] ) ? max( 0, (int) $raw['cash_balance_points'] ) : 0,
			'gift'                 => isset( $raw['gift_balance_points'] ) && is_numeric( $raw['gift_balance_points'] ) ? max( 0, (int) $raw['gift_balance_points'] ) : 0,
			'scoped_promo'         => is_numeric( $scoped_raw ) ? max( 0, (int) $scoped_raw ) : 0,
			'next_expiring_amount' => isset( $raw['promo_expiring_soon_points'] ) && is_numeric( $raw['promo_expiring_soon_points'] ) ? max( 0, (int) $raw['promo_expiring_soon_points'] ) : 0,
			'next_expiring_at'     => '' !== $next_exp_at ? $next_exp_at : null,
		];
	}

	/**
	 * 格式化 wallet_status v2 分桶构成摘要（遵循 FEFO 顺序：定向体验 -> 通用赠送 -> 通用实付）。
	 *
	 * @param array<string, mixed> $breakdown 已规范化的分桶数组.
	 * @return string
	 */
	public static function format_wallet_breakdown( array $breakdown ): string {
		$fmt = static function ( int $value ): string {
			return function_exists( 'number_format_i18n' )
				? number_format_i18n( $value )
				: number_format( $value );
		};

		$parts        = [];
		$scoped_promo = max( 0, $breakdown['scoped_promo'] );
		$gift         = max( 0, $breakdown['gift'] );
		$cash         = max( 0, $breakdown['cash'] );

		if ( $scoped_promo > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: formatted scoped promo credits */
				__( '定向体验 %s', 'wpmind' ),
				$fmt( $scoped_promo )
			);
		}
		if ( $gift > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: formatted gift credits */
				__( '通用赠送 %s', 'wpmind' ),
				$fmt( $gift )
			);
		}
		if ( $cash > 0 || empty( $parts ) ) {
			$parts[] = sprintf(
				/* translators: %s: formatted cash credits */
				__( '通用实付 %s', 'wpmind' ),
				$fmt( $cash )
			);
		}

		$summary = sprintf(
			/* translators: %s: joined wallet bucket breakdown items */
			__( '含%s', 'wpmind' ),
			implode( ' + ', $parts )
		);

		$next_exp_at = isset( $breakdown['next_expiring_at'] )
			? trim( $breakdown['next_expiring_at'] )
			: '';
		if ( '' !== $next_exp_at && ( $scoped_promo > 0 || $gift > 0 ) ) {
			$date_only = preg_match( '/^\d{4}-\d{2}-\d{2}/', $next_exp_at, $m ) ? $m[0] : $next_exp_at;
			$summary  .= sprintf(
				/* translators: %s: next expiring date (YYYY-MM-DD) */
				__( '，最近到期 %s', 'wpmind' ),
				$date_only
			);
		}

		return $summary;
	}

	/**
	 * 将 wallet_status v2 快照写入本地点数缓存（autoload=false）。
	 *
	 * @param array<string, mixed> $wallet_status 共享钱包状态快照.
	 * @return void
	 */
	public static function cache_wallet_status( array $wallet_status ): void {
		if ( empty( $wallet_status ) ) {
			return;
		}

		$stored = get_option( self::OPTION_CREDITS, [] );
		$stored = is_array( $stored ) ? $stored : [];

		$balance = self::extract_nullable_int(
			[
				$wallet_status['available_for_service'] ?? null,
				$wallet_status['points_balance'] ?? null,
				$wallet_status['balance'] ?? null,
				$wallet_status['credits_balance'] ?? null,
				$wallet_status['remaining'] ?? null,
			]
		);
		if ( null !== $balance ) {
			$stored['remaining']             = max( 0, $balance );
			$stored['available_for_service'] = max( 0, $balance );
		}

		$limit = self::extract_nullable_int(
			[
				$wallet_status['monthly_cap'] ?? null,
				$wallet_status['credits_limit_month'] ?? null,
				$wallet_status['limit'] ?? null,
			]
		);
		if ( null !== $limit && $limit > 0 ) {
			$stored['limit'] = $limit;
		}

		$used = self::extract_nullable_int(
			[
				$wallet_status['credits_used_month'] ?? null,
				$wallet_status['used_month'] ?? null,
			]
		);
		if ( null !== $used ) {
			$stored['used_month'] = max( 0, $used );
		}

		$breakdown = self::normalize_wallet_breakdown( $wallet_status );
		if ( null !== $breakdown ) {
			$stored['breakdown'] = $breakdown;
		}

		if ( isset( $wallet_status['status'] ) && is_string( $wallet_status['status'] ) && '' !== trim( $wallet_status['status'] ) ) {
			$stored['wallet_level'] = sanitize_key( $wallet_status['status'] );
		}

		if ( isset( $wallet_status['topup_url'] ) && is_string( $wallet_status['topup_url'] ) && self::is_allowed_topup_url( $wallet_status['topup_url'] ) ) {
			$stored['topup_url'] = trim( $wallet_status['topup_url'] );
		}

		$stored['updated_at'] = time();

		update_option( self::OPTION_CREDITS, $stored, false );
	}

	/**
	 * 校验收银台地址是否属于官方 https://wenpai.net/ 白名单。
	 *
	 * @param string $url 待校验收银台地址.
	 * @return bool
	 */
	public static function is_allowed_topup_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || 0 !== strpos( $url, 'https://wenpai.net/' ) ) {
			return false;
		}
		return '' !== self::validate_https_url( $url, true );
	}

	/**
	 * 规范化充值卡卡密（与 wp-china-yes ServiceProvisioningSanitizer 100% 对齐）。
	 *
	 * 遵循 Schema v16 Crockford Base32：去除空白/连字符/下划线/破折号并转大写，
	 * 主体 12 位自动映射 O->0、I/L->1，接受 0/1，拒绝字母 U，返回 `WP-<KIND>-XXXX-XXXX-XXXX`。
	 *
	 * @param string $raw 用户输入的原始卡密.
	 * @return string
	 */
	public static function normalize_card_code( string $raw ): string {
		$stripped = strtoupper( trim( $raw ) );
		$compact  = (string) preg_replace( '/[\s\-_\x{2013}\x{2014}]+/u', '', $stripped );

		if ( 1 !== preg_match( '/^WP(CASH|GIFT|PROMO)([A-Z0-9]{12})$/', $compact, $matches ) ) {
			return '';
		}

		$kind = $matches[1];
		$body = strtr(
			$matches[2],
			[
				'O' => '0',
				'I' => '1',
				'L' => '1',
			]
		);

		if ( 1 !== preg_match( '/^[0-9A-HJKMNP-TV-Z]{12}$/', $body ) ) {
			return '';
		}

		return 'WP-' . $kind . '-' . substr( $body, 0, 4 ) . '-' . substr( $body, 4, 4 ) . '-' . substr( $body, 8, 4 );
	}

	/**
	 * 校验充值卡卡密是否符合 Crockford Base32 规范格式。
	 *
	 * @param string $raw 原始或已规范化的卡密.
	 * @return bool
	 */
	public static function validate_card_code( string $raw ): bool {
		return '' !== self::normalize_card_code( $raw );
	}

	/**
	 * 返回脱敏后的卡密提示（如 `WP-CASH-****-9K2M`），绝不暴露完整卡密。
	 *
	 * @param string $normalized 标准格式卡密.
	 * @return string
	 */
	public static function mask_card_code( string $normalized ): string {
		$canonical = self::normalize_card_code( $normalized );
		if ( '' === $canonical ) {
			return '';
		}
		$parts = explode( '-', $canonical );
		if ( 5 !== count( $parts ) ) {
			return '';
		}
		return sprintf( 'WP-%s-****-%s', $parts[1], $parts[4] );
	}

	/**
	 * 按规范化卡密 + 站点标识 + 15 分钟时间窗确定性派生不可逆幂等键（重试复用同一键，绝不含明文卡密）。
	 *
	 * @param string $normalized 规范化卡密.
	 * @param string $site_uuid  站点 UUID（可选）.
	 * @return string
	 */
	public static function build_redeem_idempotency_key( string $normalized, string $site_uuid = '' ): string {
		$site_scope = '' !== trim( $site_uuid )
			? trim( $site_uuid )
			: ( function_exists( 'home_url' ) ? (string) home_url( '/' ) : 'wpmind-local' );
		$bucket     = (string) (int) floor( time() / 900 );
		$digest     = Secrets::fingerprint( 'wpmind_redeem|' . $site_scope . '|' . $normalized . '|' . $bucket )
			. Secrets::fingerprint( 'wpmind_redeem_v2|' . $normalized . '|' . $site_scope . '|' . $bucket );

		return 'redeem_' . $digest;
	}

	/**
	 * 核销文派充值卡（WP-CASH / WP-GIFT / WP-PROMO）。
	 *
	 * 优先通过 `wenpai_wallet_redeem_card` 委托文派叶子处理（透传 `$code` 与 `source_service => 'wpmind'`）；
	 * 仅在未安装 WPCY 且拥有有效独立服务令牌时直连 `POST /api/v1/wallet/redeem`（绝不将 mind-api 派生令牌发往 license.wenpai.net）。
	 * 全程不写入明文卡密日志，返回结果与错误信息均做脱敏处理。
	 *
	 * @param string $raw_code 用户输入的原始卡密.
	 * @return array{
	 *     redeemed: bool,
	 *     code_hint: string,
	 *     card_kind: string,
	 *     added_points: int,
	 *     credits_balance: ?int,
	 *     formatted_balance: string,
	 *     breakdown: ?array{cash: int, gift: int, scoped_promo: int, next_expiring_amount: int, next_expiring_at: ?string},
	 *     breakdown_text: string,
	 *     wallet_status: array<string, mixed>,
	 *     message: string
	 * }|\WP_Error
	 */
	public static function redeem_card( string $raw_code ) {
		$raw_trimmed = trim( $raw_code );
		$normalized  = self::normalize_card_code( $raw_trimmed );
		if ( '' === $normalized ) {
			return new \WP_Error(
				'wpmind_invalid_card_code',
				__( '卡密格式无效，请检查 WP-CASH / WP-GIFT / WP-PROMO 及 12 位 Crockford Base32 编码（不含字母 U）。', 'wpmind' )
			);
		}

		if ( class_exists( '\\WPMind\\Multisite\\NetworkPool' )
			&& \WPMind\Multisite\NetworkPool::is_multisite_enabled()
			&& \WPMind\Multisite\NetworkPool::is_subsite_rebind_blocked( self::PROVIDER_ID )
			&& function_exists( 'current_user_can' )
			&& ! current_user_can( 'manage_network_options' )
		) {
			return new \WP_Error(
				'wpmind_provider_network_locked',
				__( '官方算力已由多站点网络锁定，仅网络超管可执行充值卡核销。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		if ( function_exists( 'get_transient' ) ) {
			$cooldown_until = get_transient( self::TRANSIENT_REDEEM_COOLDOWN );
			if ( is_numeric( $cooldown_until ) && (int) $cooldown_until > time() ) {
				return new \WP_Error(
					'wpmind_redeem_rate_limited',
					__( '核销尝试过于频繁，请 15 分钟后再试。', 'wpmind' ),
					[
						'status'      => 429,
						'retry_after' => max( 1, (int) $cooldown_until - time() ),
					]
				);
			}

			$backoff_until = get_transient( self::TRANSIENT_REDEEM_BACKOFF );
			if ( is_numeric( $backoff_until ) && (int) $backoff_until > time() ) {
				return new \WP_Error(
					'wpmind_redeem_temporarily_unavailable',
					__( '钱包核销服务繁忙，请稍后重试。', 'wpmind' ),
					[
						'status'      => 503,
						'retry_after' => max( 1, (int) $backoff_until - time() ),
					]
				);
			}
		}

		$parts           = explode( '-', $normalized );
		$card_kind       = strtolower( $parts[1] ?? '' );
		$code_hint       = self::mask_card_code( $normalized );
		$identity        = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::site_identity()
			: [
				'available'     => false,
				'bound'         => false,
				'site_uuid'     => '',
				'account_label' => '',
				'wallet_status' => [],
			];
		$status          = self::get_status();
		$bound_site_uuid = trim( $status['site_uuid'] );
		$idempotency_key = self::build_redeem_idempotency_key( $normalized, $bound_site_uuid );
		$lock_key        = self::TRANSIENT_REDEEM_LOCK_PREFIX . substr( $idempotency_key, 7, 16 );

		if ( function_exists( 'get_transient' ) && false !== get_transient( $lock_key ) ) {
			return new \WP_Error(
				'wpmind_redeem_in_progress',
				__( '当前充值卡正在核销中，请勿重复提交。', 'wpmind' ),
				[ 'status' => 409 ]
			);
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $lock_key, 1, 10 );
		}

		$body = null;
		try {
			// 优先委托 WPCY 接管核销请求（同步刷新 wpcy_wallet_status 缓存并携带站点签名凭证）.
			$delegated = apply_filters(
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai wallet hook.
				'wenpai_wallet_redeem_card',
				null,
				$normalized,
				[
					'source_service'  => 'wpmind',
					'service_slug'    => 'wpmind',
					'site_uuid'       => $bound_site_uuid,
					'idempotency_key' => $idempotency_key,
				]
			);

			if ( is_wp_error( $delegated ) ) {
				$del_data   = $delegated->get_error_data();
				$del_status = is_array( $del_data ) && isset( $del_data['status'] ) ? (int) $del_data['status'] : 0;
				if ( 429 === $del_status || false !== strpos( $delegated->get_error_code(), 'rate_limit' ) ) {
					if ( function_exists( 'set_transient' ) ) {
						set_transient( self::TRANSIENT_REDEEM_COOLDOWN, time() + 900, 900 );
					}
				}
				return Secrets::redact_wp_error( $delegated, [ $raw_trimmed, $normalized ] );
			}

			if ( is_array( $delegated ) ) {
				$body = $delegated;
			} else {
				// P0-2：若站点已启用 WPCY 通行证但未接管核销钩子，严禁绕过 WPCY 或错发 mind-api 派生令牌到 license.wenpai.net.
				if ( ! empty( $identity['available'] ) ) {
					return new \WP_Error(
						'wpmind_wpcy_redeem_unavailable',
						__( '当前文派叶子版本暂未接管充值卡核销，请升级文派叶子后重试。', 'wpmind' )
					);
				}

				$token = self::derive_direct_redeem_token();
				if ( '' === $token ) {
					return new \WP_Error(
						'wpmind_cloud_unbound',
						__( '请先绑定独立授权令牌，再核销充值卡。', 'wpmind' )
					);
				}

				$endpoint = apply_filters( 'wpmind_wallet_redeem_url', self::WALLET_REDEEM_URL );
				$endpoint = is_string( $endpoint ) && '' !== trim( $endpoint ) ? trim( $endpoint ) : self::WALLET_REDEEM_URL;
				if ( ! self::is_official_url( $endpoint, false ) ) {
					return new \WP_Error(
						'wpmind_untrusted_cloud_host',
						__( '充值卡核销仅允许请求文派官方账本网关。', 'wpmind' )
					);
				}

				$headers = [
					'Authorization'   => 'Bearer ' . $token,
					'Idempotency-Key' => $idempotency_key,
					'Content-Type'    => 'application/json',
					'Accept'          => 'application/json',
				];
				$payload = [
					'code'            => $normalized,
					'source_service'  => 'wpmind',
					'idempotency_key' => $idempotency_key,
				];
				if ( '' !== $bound_site_uuid ) {
					$headers['X-WenPai-Site-UUID'] = $bound_site_uuid;
					$payload['site_uuid']          = $bound_site_uuid;
				}

				$req_args = [
					'timeout'            => self::INTERACTIVE_TIMEOUT,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
					'headers'            => $headers,
					'body'               => wp_json_encode( $payload ),
				];
				$response = function_exists( 'wp_safe_remote_post' )
					? wp_safe_remote_post( $endpoint, $req_args )
					: wp_remote_post( $endpoint, $req_args );

				if ( is_wp_error( $response ) ) {
					if ( function_exists( 'set_transient' ) ) {
						set_transient( self::TRANSIENT_REDEEM_BACKOFF, time() + 30, 30 );
					}
					return Secrets::redact_wp_error( $response, [ $raw_trimmed, $normalized, $token ] );
				}

				$status_code = (int) wp_remote_retrieve_response_code( $response );
				$decoded     = json_decode( (string) wp_remote_retrieve_body( $response ), true );

				if ( 429 === $status_code ) {
					if ( function_exists( 'set_transient' ) ) {
						set_transient( self::TRANSIENT_REDEEM_COOLDOWN, time() + 900, 900 );
					}
					return new \WP_Error(
						'wpmind_redeem_rate_limited',
						__( '核销尝试过于频繁，请 15 分钟后再试。', 'wpmind' ),
						[ 'status' => 429 ]
					);
				}

				if ( $status_code >= 500 && function_exists( 'set_transient' ) ) {
					set_transient( self::TRANSIENT_REDEEM_BACKOFF, time() + 30, 30 );
				}

				if ( 401 === $status_code || 403 === $status_code ) {
					return new \WP_Error(
						'wpmind_cloud_unauthorized',
						__( '授权令牌无效或已过期，请重新授权后再核销充值卡。', 'wpmind' ),
						[ 'status' => $status_code ]
					);
				}

				if ( $status_code < 200 || $status_code >= 300 || ! is_array( $decoded ) ) {
					$raw_msg = is_array( $decoded )
						? (string) ( $decoded['error']['message'] ?? $decoded['message'] ?? __( '充值卡核销失败，请确认卡密状态后重试。', 'wpmind' ) )
						: __( '充值卡核销失败，请确认卡密状态后重试。', 'wpmind' );
					return new \WP_Error(
						'wpmind_redeem_failed',
						Secrets::redact( $raw_msg, [ $raw_trimmed, $normalized, $token ] ),
						[ 'status' => $status_code ]
					);
				}

				$body = $decoded;
			}
		} finally {
			if ( function_exists( 'delete_transient' ) ) {
				delete_transient( $lock_key );
			}
		}

		$wallet_status = isset( $body['wallet_status'] ) && is_array( $body['wallet_status'] )
			? $body['wallet_status']
			: $body;
		self::cache_wallet_status( $wallet_status );

		$balance = self::extract_nullable_int(
			[
				$wallet_status['available_for_service'] ?? null,
				$wallet_status['points_balance'] ?? null,
				$wallet_status['balance'] ?? null,
				$wallet_status['credits_balance'] ?? null,
				$body['available_for_service'] ?? null,
				$body['points_balance'] ?? null,
				$body['balance'] ?? null,
			]
		);

		$added_points = self::extract_nullable_int(
			[
				$body['added_points'] ?? null,
				$body['points_added'] ?? null,
				$body['face_value_points'] ?? null,
				$body['points'] ?? null,
			]
		);
		$added_points = null !== $added_points ? max( 0, $added_points ) : 0;

		$breakdown      = self::normalize_wallet_breakdown( $wallet_status );
		$breakdown_text = null !== $breakdown ? self::format_wallet_breakdown( $breakdown ) : '';
		$fmt_balance    = null !== $balance
			? ( function_exists( 'number_format_i18n' ) ? number_format_i18n( $balance ) : number_format( $balance ) )
			: '';

		$message = $added_points > 0 && '' !== $fmt_balance
			? sprintf(
				/* translators: 1: added points, 2: formatted total balance */
				__( '核销成功，入账 %1$s 积分，当前可用总积分 %2$s。', 'wpmind' ),
				function_exists( 'number_format_i18n' ) ? number_format_i18n( $added_points ) : number_format( $added_points ),
				$fmt_balance
			)
			: __( '充值卡已核销，共享积分余额已刷新。', 'wpmind' );

		return [
			'redeemed'          => true,
			'code_hint'         => $code_hint,
			'card_kind'         => $card_kind,
			'added_points'      => $added_points,
			'credits_balance'   => $balance,
			'formatted_balance' => $fmt_balance,
			'breakdown'         => $breakdown,
			'breakdown_text'    => $breakdown_text,
			'wallet_status'     => $wallet_status,
			'message'           => $message,
		];
	}

	/**
	 * 获取或生成独立站点 UUID（优先复用 WPCY 套件提供的 UUID）。
	 *
	 * @param string $suite_uuid WPCY 提供的 site_uuid（可为空）.
	 * @return string
	 */
	public static function ensure_site_uuid( string $suite_uuid = '' ): string {
		$suite_uuid = trim( $suite_uuid );
		if ( '' !== $suite_uuid ) {
			return $suite_uuid;
		}

		$stored = get_option( self::OPTION_SITE_UUID, '' );
		if ( is_string( $stored ) && '' !== trim( $stored ) ) {
			return trim( $stored );
		}

		$uuid = self::generate_uuid_v4();
		update_option( self::OPTION_SITE_UUID, $uuid, false );
		return $uuid;
	}

	/**
	 * 构造独立站点跳转 wenpai.net 网页授权绑定地址。
	 *
	 * @param string $state      一次性防 CSRF 状态值.
	 * @param string $return_url WP 后台回调地址.
	 * @return string
	 */
	public static function connect_url( string $state, string $return_url ): string {
		$base = apply_filters( 'wpmind_cloud_connect_url', self::CONNECT_URL );
		$base = is_string( $base ) && '' !== trim( $base ) ? trim( $base ) : self::CONNECT_URL;

		$site_uuid = self::ensure_site_uuid();
		$site_url  = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$site_name = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
		$version   = defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '';

		$params = [
			'plugin'         => 'wpmind',
			'site_url'       => $site_url,
			'site_uuid'      => $site_uuid,
			'site_name'      => $site_name,
			'return_url'     => $return_url,
			'state'          => $state,
			'plugin_version' => $version,
		];

		if ( function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( $params, $base );
		}

		$sep = false === strpos( $base, '?' ) ? '?' : '&';
		return $base . $sep . http_build_query( $params );
	}

	/**
	 * 构造带站点上下文的统一积分收银台充值/了解网址（优先使用经 https://wenpai.net/ 校验的 wallet_status['topup_url']）。
	 *
	 * @param string      $site_uuid     当前站点 UUID（可选）.
	 * @param string|null $preferred_url 服务端 wallet_status 返回的优先收银台地址（可选）.
	 * @return string
	 */
	public static function topup_url( string $site_uuid = '', ?string $preferred_url = null ): string {
		$base = '';
		if ( null !== $preferred_url && self::is_allowed_topup_url( $preferred_url ) ) {
			$base = trim( $preferred_url );
		}

		if ( '' === $base ) {
			$credits = get_option( self::OPTION_CREDITS, [] );
			if ( is_array( $credits ) && isset( $credits['topup_url'] ) && is_string( $credits['topup_url'] ) && self::is_allowed_topup_url( $credits['topup_url'] ) ) {
				$base = trim( $credits['topup_url'] );
			}
		}

		if ( '' === $base && class_exists( '\\WPMind\\Admin\\SuiteIntegration' ) ) {
			$identity = \WPMind\Admin\SuiteIntegration::site_identity();
			$id_topup = isset( $identity['wallet_status']['topup_url'] ) && is_string( $identity['wallet_status']['topup_url'] )
				? $identity['wallet_status']['topup_url']
				: '';
			if ( self::is_allowed_topup_url( $id_topup ) ) {
				$base = trim( $id_topup );
			}
		}

		if ( '' === $base ) {
			$filtered  = apply_filters( 'wpmind_cloud_topup_url', self::TOPUP_URL );
			$candidate = is_string( $filtered ) ? trim( $filtered ) : '';
			if ( '' === $candidate ) {
				return '';
			}
			$base = self::is_allowed_topup_url( $candidate ) ? $candidate : self::TOPUP_URL;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$query_str = (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $base, PHP_URL_QUERY ) : parse_url( $base, PHP_URL_QUERY ) );
		$existing  = [];
		if ( '' !== $query_str ) {
			parse_str( $query_str, $existing );
		}

		$params = [];
		if ( ! isset( $existing['source'] ) ) {
			$params['source'] = 'wpmind';
		}
		$uuid = trim( $site_uuid );
		if ( '' !== $uuid && ! isset( $existing['site_uuid'] ) ) {
			$params['site_uuid'] = $uuid;
		}

		if ( [] === $params ) {
			return $base;
		}

		if ( function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( $params, $base );
		}

		$sep = false === strpos( $base, '?' ) ? '?' : '&';
		return $base . $sep . http_build_query( $params );
	}

	/**
	 * 用网站授权回调的临时 code 向官方网关换取站点长期令牌（服务端直连，令牌不落浏览器地址栏）。
	 *
	 * @param string $code      一次性授权码.
	 * @param string $site_uuid 站点 UUID（可选）.
	 * @return array{token: string, site_uuid: string, credits_balance: ?int, credits_limit_month: ?int}|\WP_Error
	 */
	public static function exchange_connect_code( string $code, string $site_uuid = '' ) {
		$code = trim( $code );
		if ( '' === $code ) {
			return new \WP_Error( 'wpmind_cloud_missing_code', __( '缺少授权码。', 'wpmind' ) );
		}

		$base = self::base_url();
		if ( ! self::is_official_url( $base, false ) ) {
			return new \WP_Error(
				'wpmind_untrusted_cloud_host',
				__( '文派通行证授权码交换仅允许请求官方网关白名单域名。', 'wpmind' )
			);
		}

		$endpoint = $base . '/auth/exchange';
		$payload  = [
			'code'           => $code,
			'site_uuid'      => self::ensure_site_uuid( $site_uuid ),
			'site_url'       => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
			'plugin_version' => defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '',
		];

		$req_args = [
			'timeout'            => self::INTERACTIVE_TIMEOUT,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'headers'            => [
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			],
			'body'               => wp_json_encode( $payload ),
		];
		$response = function_exists( 'wp_safe_remote_post' )
			? wp_safe_remote_post( $endpoint, $req_args )
			: wp_remote_post( $endpoint, $req_args );

		if ( is_wp_error( $response ) ) {
			return Secrets::redact_wp_error( $response, [ $code ] );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status_code < 200 || $status_code >= 300 || ! is_array( $body ) ) {
			$raw_msg = is_array( $body ) && isset( $body['error']['message'] ) && is_string( $body['error']['message'] )
				? $body['error']['message']
				: ( is_array( $body ) && isset( $body['message'] ) && is_string( $body['message'] )
					? $body['message']
					: __( '文派通行证授权换取令牌失败，请重试。', 'wpmind' ) );
			return new \WP_Error(
				'wpmind_cloud_exchange_failed',
				Secrets::redact( $raw_msg, [ $code ] ),
				[ 'status' => $status_code ]
			);
		}

		$token = isset( $body['token'] ) && is_string( $body['token'] ) ? trim( $body['token'] ) : '';
		if ( '' === $token ) {
			return new \WP_Error( 'wpmind_cloud_empty_token', __( '文派通行证未返回有效令牌。', 'wpmind' ) );
		}

		return [
			'token'               => $token,
			'site_uuid'           => isset( $body['site_uuid'] ) && is_string( $body['site_uuid'] ) ? trim( $body['site_uuid'] ) : '',
			'credits_balance'     => isset( $body['credits_balance'] ) && is_numeric( $body['credits_balance'] ) ? max( 0, (int) $body['credits_balance'] ) : null,
			'credits_limit_month' => isset( $body['credits_limit_month'] ) && is_numeric( $body['credits_limit_month'] ) ? max( 0, (int) $body['credits_limit_month'] ) : null,
		];
	}

	/**
	 * 生成 RFC 4122 UUID v4。
	 *
	 * @return string
	 */
	private static function generate_uuid_v4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return (string) wp_generate_uuid4();
		}

		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );

		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
	}

	/**
	 * 判断官方算力当前是否可用（已启用且有可用令牌）。
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		if ( ! self::is_enabled() ) {
			return false;
		}

		if ( '' !== self::locked_api_key( self::PROVIDER_ID ) ) {
			return true;
		}

		return '' !== self::derive_request_token();
	}

	/**
	 * 根据 Provider ID 返回用量事件归属方（wenpai_cloud 或 byok）。
	 *
	 * @param string $provider Provider ID.
	 * @return string
	 */
	public static function payer_for( string $provider ): string {
		return self::PROVIDER_ID === $provider ? 'wenpai_cloud' : 'byok';
	}

	/**
	 * 获取官方算力状态摘要（渲染期零远程请求）。
	 *
	 * @return array{
	 *     enabled: bool,
	 *     mode: string,
	 *     bound: bool,
	 *     binding_source: string,
	 *     managed_by_suite: bool,
	 *     wpcy_bound: bool,
	 *     wpcy_provisioned: bool,
	 *     wpcy_account_label: string,
	 *     site_uuid: string,
	 *     token_fingerprint: string,
	 *     credits_balance: ?int,
	 *     credits_used_month: int,
	 *     credits_limit_month: ?int,
	 *     wallet_breakdown: ?array{cash: int, gift: int, scoped_promo: int, next_expiring_amount: int, next_expiring_at: ?string},
	 *     wallet_breakdown_text: string,
	 *     wallet_level: string,
	 *     redeem_supported: bool,
	 *     starter_credits: int,
	 *     unit_label: string,
	 *     base_url: string,
	 *     bind_url: string,
	 *     topup_url: string
	 * }
	 */
	public static function get_status(): array {
		$identity     = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::site_identity()
			: [
				'available'     => false,
				'bound'         => false,
				'site_uuid'     => '',
				'account_label' => '',
				'wallet_status' => [],
			];
		$service_cred = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::service_credential( 'wpmind' )
			: null;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
		$binding = apply_filters( 'wenpai_site_binding', [] );
		$binding = is_array( $binding ) ? $binding : [];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
		$entitlements = apply_filters( 'wenpai_site_entitlements', [] );
		$entitlements = is_array( $entitlements ) ? $entitlements : [];
		$credits      = get_option( self::OPTION_CREDITS, [] );
		$credits      = is_array( $credits ) ? $credits : [];

		$passport_available = ! empty( $identity['available'] );
		$wpcy_bound         = ! empty( $identity['bound'] );
		$wpcy_account_label = $identity['account_label'];
		$identity_wallet    = $identity['wallet_status'];
		$wpcy_provisioned   = null !== $service_cred && '' !== $service_cred['token'];

		$identity_uuid    = $identity['site_uuid'];
		$binding_uuid     = isset( $binding['site_uuid'] ) && is_string( $binding['site_uuid'] ) ? trim( $binding['site_uuid'] ) : '';
		$suite_uuid       = '' !== $identity_uuid ? $identity_uuid : $binding_uuid;
		$managed_by_suite = $passport_available || ! empty( $binding['managed'] ) || ! empty( $binding['managed_by_suite'] );
		$legacy_bound     = array_key_exists( 'bound', $binding )
			? (bool) $binding['bound']
			: '' !== $binding_uuid;

		$standalone_token = self::has_standalone_token();
		if ( $wpcy_provisioned || ( $managed_by_suite && $legacy_bound ) ) {
			$binding_source = 'suite';
		} elseif ( $standalone_token ) {
			$binding_source = 'standalone';
		} elseif ( $legacy_bound ) {
			$binding_source = 'suite';
		} else {
			$binding_source = 'none';
		}

		$bound = 'none' !== $binding_source;

		$stored_uuid = get_option( self::OPTION_SITE_UUID, '' );
		$site_uuid   = '' !== $suite_uuid
			? $suite_uuid
			: ( is_string( $stored_uuid ) ? trim( $stored_uuid ) : '' );

		$entitlement_mind = is_array( $entitlements['mind'] ?? null )
			? $entitlements['mind']
			: ( is_array( $entitlements['wpmind'] ?? null ) ? $entitlements['wpmind'] : [] );

		$credits_balance = self::extract_nullable_int(
			[
				$credits['available_for_service'] ?? null,
				$credits['remaining'] ?? null,
				$credits['points_balance'] ?? null,
				$credits['balance'] ?? null,
				$credits['credits_balance'] ?? null,
				$identity_wallet['available_for_service'] ?? null,
				$identity_wallet['points_balance'] ?? null,
				$identity_wallet['balance'] ?? null,
				$entitlements['credits_balance'] ?? null,
				$entitlements['mind_credits_balance'] ?? null,
				$entitlement_mind['credits_balance'] ?? null,
				$entitlement_mind['balance'] ?? null,
			]
		);

		$credits_limit_month = self::extract_nullable_int(
			[
				$credits['limit'] ?? null,
				$credits['limit_month'] ?? null,
				$credits['credits_limit_month'] ?? null,
				$identity_wallet['monthly_cap'] ?? null,
				$entitlements['credits_limit_month'] ?? null,
				$entitlements['mind_credits_limit'] ?? null,
				$entitlement_mind['credits_limit_month'] ?? null,
				$entitlement_mind['limit_month'] ?? null,
			]
		);

		$used_raw           = self::extract_nullable_int(
			[
				$credits['used_month'] ?? null,
				$credits['credits_used_month'] ?? null,
				$identity_wallet['credits_used_month'] ?? null,
				$entitlements['credits_used_month'] ?? null,
				$entitlement_mind['credits_used_month'] ?? null,
			]
		);
		$credits_used_month = null !== $used_raw ? max( 0, $used_raw ) : 0;

		$wallet_breakdown = self::normalize_wallet_breakdown( $credits );
		if ( null === $wallet_breakdown ) {
			$wallet_breakdown = self::normalize_wallet_breakdown( $identity_wallet );
		}
		if ( null === $wallet_breakdown ) {
			$wallet_breakdown = self::normalize_wallet_breakdown( $entitlement_mind );
		}
		if ( null === $wallet_breakdown ) {
			$wallet_breakdown = self::normalize_wallet_breakdown( $entitlements );
		}
		$wallet_breakdown_text = null !== $wallet_breakdown ? self::format_wallet_breakdown( $wallet_breakdown ) : '';

		$wallet_level = '';
		if ( isset( $credits['wallet_level'] ) && is_string( $credits['wallet_level'] ) && '' !== trim( $credits['wallet_level'] ) ) {
			$wallet_level = sanitize_key( $credits['wallet_level'] );
		} elseif ( isset( $identity_wallet['status'] ) && is_string( $identity_wallet['status'] ) && '' !== trim( $identity_wallet['status'] ) ) {
			$wallet_level = sanitize_key( $identity_wallet['status'] );
		}

		$redeem_supported = ! array_key_exists( 'redeem_supported', $identity_wallet ) || ! empty( $identity_wallet['redeem_supported'] );

		if ( $managed_by_suite && isset( $binding['manage_url'] ) && is_string( $binding['manage_url'] ) && '' !== trim( $binding['manage_url'] ) ) {
			$bind_url = trim( $binding['manage_url'] );
		} elseif ( isset( $binding['manage_url'] ) && is_string( $binding['manage_url'] ) && '' !== trim( $binding['manage_url'] ) ) {
			$bind_url = trim( $binding['manage_url'] );
		} elseif ( $managed_by_suite ) {
			if ( class_exists( 'Wenpai_Admin_Menu' ) ) {
				$bind_url = \Wenpai_Admin_Menu::url( 'wpcy-services' );
			} elseif ( function_exists( 'menu_page_url' ) ) {
				$bind_url = (string) menu_page_url( 'wpcy-services', false );
			} else {
				$bind_url = '';
			}
		} elseif ( function_exists( 'admin_url' ) && function_exists( 'wp_nonce_url' ) ) {
			// 未安装 WPCY：走本插件 admin-post 发起 wenpai.net 一次性 state 授权回跳.
			$bind_url = (string) wp_nonce_url(
				admin_url( 'admin-post.php?action=wpmind_cloud_connect' ),
				'wpmind_cloud_connect'
			);
		} else {
			$bind_url = self::CONNECT_URL;
		}

		$token_fp = '';
		if ( null !== $service_cred && '' !== $service_cred['token'] ) {
			$cred_prefix = $service_cred['prefix'];
			$token_fp    = '' !== $cred_prefix
				? $cred_prefix . '…'
				: Secrets::fingerprint( $service_cred['token'] );
		} elseif ( 'standalone' === $binding_source ) {
			$token_fp = self::standalone_token_fingerprint();
		}

		$preferred_topup = '';
		if ( isset( $credits['topup_url'] ) && is_string( $credits['topup_url'] ) && self::is_allowed_topup_url( $credits['topup_url'] ) ) {
			$preferred_topup = trim( $credits['topup_url'] );
		} elseif ( isset( $identity_wallet['topup_url'] ) && is_string( $identity_wallet['topup_url'] ) && self::is_allowed_topup_url( $identity_wallet['topup_url'] ) ) {
			$preferred_topup = trim( $identity_wallet['topup_url'] );
		}
		$topup_url = self::topup_url( $site_uuid, '' !== $preferred_topup ? $preferred_topup : null );

		$starter_credits = (int) apply_filters( 'wpmind_cloud_starter_credits', 500 );

		return [
			'enabled'               => self::is_enabled(),
			'mode'                  => self::routing_mode(),
			'bound'                 => $bound,
			'binding_source'        => $binding_source,
			'managed_by_suite'      => $managed_by_suite,
			'wpcy_bound'            => $wpcy_bound,
			'wpcy_provisioned'      => $wpcy_provisioned,
			'wpcy_account_label'    => $wpcy_account_label,
			'site_uuid'             => $site_uuid,
			'token_fingerprint'     => $token_fp,
			'credits_balance'       => $credits_balance,
			'credits_used_month'    => $credits_used_month,
			'credits_limit_month'   => $credits_limit_month,
			'wallet_breakdown'      => $wallet_breakdown,
			'wallet_breakdown_text' => $wallet_breakdown_text,
			'wallet_level'          => $wallet_level,
			'redeem_supported'      => $redeem_supported,
			'starter_credits'       => max( 0, $starter_credits ),
			'unit_label'            => self::unit_label(),
			'base_url'              => self::base_url(),
			'bind_url'              => $bind_url,
			'topup_url'             => $topup_url,
		];
	}

	/**
	 * 从官方网关响应头解析统一积分余额并持久化到 option（autoload=false）。
	 *
	 * 兼容普通数组与 Requests CaseInsensitiveDictionary。
	 *
	 * @param mixed $headers HTTP 响应头集合.
	 * @return void
	 */
	public static function update_balance_from_headers( $headers ): void {
		$map = self::normalize_headers( $headers );

		$remaining_val = null;
		foreach ( [ 'x-mind-credits-remaining', 'x-wpmind-credits-remaining' ] as $rkey ) {
			if ( array_key_exists( $rkey, $map ) && is_numeric( $map[ $rkey ] ) ) {
				$remaining_val = max( 0, (int) $map[ $rkey ] );
				break;
			}
		}

		$limit_val = null;
		foreach ( [ 'x-mind-credits-limit', 'x-wpmind-credits-limit' ] as $lkey ) {
			if ( array_key_exists( $lkey, $map ) && is_numeric( $map[ $lkey ] ) ) {
				$limit_val = max( 0, (int) $map[ $lkey ] );
				break;
			}
		}

		if ( null === $remaining_val && null === $limit_val ) {
			return;
		}

		$stored = get_option( self::OPTION_CREDITS, [] );
		$stored = is_array( $stored ) ? $stored : [];

		$charged_val = self::extract_charged_credits( $headers );

		if ( null !== $remaining_val ) {
			$stored['remaining']             = $remaining_val;
			$stored['available_for_service'] = $remaining_val;
		}

		if ( null !== $limit_val ) {
			$stored['limit'] = $limit_val;
		}

		if ( $charged_val > 0 ) {
			$stored['used_month'] = (int) ( $stored['used_month'] ?? 0 ) + $charged_val;
		}

		$stored['updated_at'] = time();

		update_option( self::OPTION_CREDITS, $stored, false );
	}

	/**
	 * 从官方网关响应头解析本次请求实扣的统一积分数。
	 *
	 * @param mixed $headers HTTP 响应头集合.
	 * @return int 本次实扣点数（无对应响应头时返回 0）.
	 */
	public static function extract_charged_credits( $headers ): int {
		$map = self::normalize_headers( $headers );

		foreach ( [ 'x-mind-credits-charged', 'x-wpmind-credits-charged' ] as $ckey ) {
			if ( array_key_exists( $ckey, $map ) && is_numeric( $map[ $ckey ] ) ) {
				return max( 0, (int) $map[ $ckey ] );
			}
		}

		return 0;
	}

	/**
	 * 主动向官方网关 GET /account 查询当前积分余额与连通性，不扣费并刷新本地缓存。
	 *
	 * 严格遵循 B13、HTTPS 强制、SSRF 防护与官方宿主白名单（受管令牌绝不外发至非官方白名单地址）。
	 *
	 * @param string|null $override_token    可选临时测试令牌（不落库）.
	 * @param string|null $override_base_url 可选临时网关地址（不落库）.
	 * @return array{
	 *     site_uuid: string,
	 *     credits_balance: int,
	 *     credits_limit_month: int,
	 *     credits_used_month: int,
	 *     breakdown: ?array{cash: int, gift: int, scoped_promo: int, next_expiring_amount: int, next_expiring_at: ?string},
	 *     breakdown_text: string,
	 *     status: string,
	 *     latency_ms: int
	 * }|\WP_Error
	 */
	public static function refresh_balance( ?string $override_token = null, ?string $override_base_url = null ) {
		$is_override_token = null !== $override_token && '' !== trim( $override_token );
		$has_override_url  = null !== $override_base_url && '' !== trim( $override_base_url );
		$effective_base    = self::base_url();

		if ( class_exists( '\\WPMind\\Multisite\\NetworkPool' )
			&& \WPMind\Multisite\NetworkPool::is_multisite_enabled()
			&& \WPMind\Multisite\NetworkPool::is_subsite_rebind_blocked( self::PROVIDER_ID )
			&& function_exists( 'current_user_can' )
			&& ! current_user_can( 'manage_network_options' )
			&& ( $is_override_token || $has_override_url )
		) {
			return new \WP_Error(
				'wpmind_provider_network_locked',
				__( '官方算力已由多站点网络锁定，子站不可覆盖网关地址或令牌。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$is_base_const  = defined( 'WPMIND_CLOUD_BASE_URL' ) && is_string( constant( 'WPMIND_CLOUD_BASE_URL' ) ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_BASE_URL' ) );
		$is_token_const = defined( 'WPMIND_CLOUD_TOKEN' ) && is_string( constant( 'WPMIND_CLOUD_TOKEN' ) ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_TOKEN' ) );

		if ( $is_base_const && $has_override_url && rtrim( trim( (string) $override_base_url ), '/\\' ) !== $effective_base ) {
			return new \WP_Error(
				'wpmind_cloud_base_url_locked',
				__( '当前网关地址已由 wp-config.php 常量锁定，禁止覆盖。', 'wpmind' )
			);
		}

		if ( $is_token_const && ( $is_override_token || ( $has_override_url && rtrim( trim( (string) $override_base_url ), '/\\' ) !== $effective_base ) ) ) {
			return new \WP_Error(
				'wpmind_cloud_token_locked',
				__( '当前授权令牌已由 wp-config.php 常量锁定，禁止临时覆盖网关地址或令牌。', 'wpmind' )
			);
		}

		if ( $has_override_url ) {
			$raw_candidate = trim( (string) $override_base_url );
			$validated_url = self::validate_https_url( $raw_candidate, false );
			if ( '' === $validated_url ) {
				return new \WP_Error(
					'wpmind_invalid_base_url',
					__( '自定义网关地址无效：仅允许公网 HTTPS 地址，禁止内网地址或附加查询参数。', 'wpmind' )
				);
			}

			// B13：未显式传入新令牌时，仅允许请求已保存的网关地址，绝不将受管/已保存令牌发往未保存地址.
			if ( ! $is_override_token ) {
				$saved_opt_raw = get_option( self::OPTION_BASE_URL, '' );
				$saved_opt     = is_string( $saved_opt_raw ) ? rtrim( trim( $saved_opt_raw ), '/\\' ) : '';
				if ( $validated_url !== $effective_base && ( '' === $saved_opt || $validated_url !== $saved_opt ) ) {
					return new \WP_Error(
						'wpmind_unsaved_base_url',
						__( '使用已保存或受管令牌时，禁止向未保存的自定义网关地址发送请求。', 'wpmind' )
					);
				}
			}
			$base = $validated_url;
		} else {
			$base = self::validate_https_url( $effective_base, false );
			if ( '' === $base ) {
				return new \WP_Error(
					'wpmind_invalid_base_url',
					__( '网关地址无效：仅允许公网 HTTPS 地址。', 'wpmind' )
				);
			}
		}

		$is_official = self::is_official_url( $base, false );
		if ( ! $is_official ) {
			if ( ! $is_override_token ) {
				return new \WP_Error(
					'wpmind_untrusted_cloud_host',
					__( '受管令牌仅允许发往文派官方网关白名单域名；测试自定义网关请同时显式传入自有密钥。', 'wpmind' )
				);
			}
			$candidate_token = trim( (string) $override_token );
			if ( self::is_managed_token_value( $candidate_token ) ) {
				return new \WP_Error(
					'wpmind_untrusted_cloud_host',
					__( '文派受管或官方签发令牌严禁发往非官方白名单地址。', 'wpmind' )
				);
			}
			$token = $candidate_token;
		} else {
			$token = $is_override_token ? trim( (string) $override_token ) : self::derive_request_token( $base );
		}

		if ( '' === $token ) {
			return new \WP_Error(
				'wpmind_cloud_unbound',
				__( '当前站点尚未绑定文派通行证或填写独立授权令牌。', 'wpmind' )
			);
		}

		if ( ! $is_override_token && function_exists( 'get_transient' ) ) {
			$refresh_cooldown = get_transient( self::TRANSIENT_REFRESH_COOLDOWN );
			if ( is_numeric( $refresh_cooldown ) && (int) $refresh_cooldown > time() ) {
				return new \WP_Error(
					'wpmind_cloud_rate_limited',
					__( '余额查询过于频繁，请稍后再试。', 'wpmind' ),
					[ 'status' => 429 ]
				);
			}
		}

		$req_args = [
			'timeout'            => self::INTERACTIVE_TIMEOUT,
			'redirection'        => 0,
			'reject_unsafe_urls' => true,
			'headers'            => [
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			],
		];
		$start    = microtime( true );
		$response = function_exists( 'wp_safe_remote_get' )
			? wp_safe_remote_get( $base . '/account', $req_args )
			: wp_remote_get( $base . '/account', $req_args );
		$latency  = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return Secrets::redact_wp_error( $response, [ $token ] );
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 429 === $status_code ) {
			if ( ! $is_override_token && function_exists( 'set_transient' ) ) {
				set_transient( self::TRANSIENT_REFRESH_COOLDOWN, time() + 60, 60 );
			}
			return new \WP_Error(
				'wpmind_cloud_rate_limited',
				__( '余额查询过于频繁，请稍后再试。', 'wpmind' ),
				[ 'status' => 429 ]
			);
		}

		if ( 401 === $status_code || 403 === $status_code ) {
			return new \WP_Error(
				'wpmind_cloud_unauthorized',
				__( '授权令牌无效或已过期，请重新绑定文派通行证。', 'wpmind' ),
				[ 'status' => $status_code ]
			);
		}

		if ( $status_code < 200 || $status_code >= 300 || ! is_array( $body ) ) {
			$msg = is_array( $body )
				? (string) ( $body['error']['message'] ?? $body['message'] ?? __( '无法读取积分余额，请稍后重试。', 'wpmind' ) )
				: __( '无法读取积分余额，请稍后重试。', 'wpmind' );
			return new \WP_Error(
				'wpmind_cloud_account_failed',
				Secrets::redact( $msg, [ $token ] ),
				[ 'status' => $status_code ]
			);
		}

		$balance    = self::extract_nullable_int(
			[
				$body['available_for_service'] ?? null,
				$body['points_balance'] ?? null,
				$body['credits_balance'] ?? null,
				$body['balance'] ?? null,
				is_array( $body['wallet_status'] ?? null ) ? ( $body['wallet_status']['available_for_service'] ?? null ) : null,
				is_array( $body['wallet_status'] ?? null ) ? ( $body['wallet_status']['points_balance'] ?? null ) : null,
				is_array( $body['wallet_status'] ?? null ) ? ( $body['wallet_status']['balance'] ?? null ) : null,
			]
		);
		$balance    = null !== $balance ? max( 0, $balance ) : 0;
		$limit      = isset( $body['credits_limit_month'] ) && is_numeric( $body['credits_limit_month'] )
			? max( 0, (int) $body['credits_limit_month'] )
			: ( isset( $body['monthly_cap'] ) && is_numeric( $body['monthly_cap'] ) ? max( 0, (int) $body['monthly_cap'] ) : 0 );
		$used_month = isset( $body['credits_used_month'] ) && is_numeric( $body['credits_used_month'] )
			? max( 0, (int) $body['credits_used_month'] )
			: 0;
		$site_uuid  = isset( $body['site_uuid'] ) && is_string( $body['site_uuid'] )
			? trim( $body['site_uuid'] )
			: '';
		$status     = isset( $body['status'] ) && is_string( $body['status'] )
			? trim( $body['status'] )
			: 'active';

		$wallet_payload = isset( $body['wallet_status'] ) && is_array( $body['wallet_status'] )
			? $body['wallet_status']
			: $body;
		$breakdown      = self::normalize_wallet_breakdown( $wallet_payload );
		$breakdown_text = null !== $breakdown ? self::format_wallet_breakdown( $breakdown ) : '';

		// 仅使用已保存凭证时回写缓存；表单临时试连不污染站点缓存.
		if ( ! $is_override_token ) {
			$stored                          = get_option( self::OPTION_CREDITS, [] );
			$stored                          = is_array( $stored ) ? $stored : [];
			$stored['remaining']             = $balance;
			$stored['available_for_service'] = $balance;
			$stored['used_month']            = $used_month;
			if ( $limit > 0 ) {
				$stored['limit'] = $limit;
			}
			if ( null !== $breakdown ) {
				$stored['breakdown'] = $breakdown;
			}
			if ( isset( $wallet_payload['topup_url'] ) && is_string( $wallet_payload['topup_url'] ) && self::is_allowed_topup_url( $wallet_payload['topup_url'] ) ) {
				$stored['topup_url'] = trim( $wallet_payload['topup_url'] );
			}
			$stored['updated_at'] = time();
			update_option( self::OPTION_CREDITS, $stored, false );
		}

		return [
			'site_uuid'           => $site_uuid,
			'credits_balance'     => $balance,
			'credits_limit_month' => $limit,
			'credits_used_month'  => $used_month,
			'breakdown'           => $breakdown,
			'breakdown_text'      => $breakdown_text,
			'status'              => $status,
			'latency_ms'          => $latency,
		];
	}

	/**
	 * 判断指定 Provider 是否被站点配置锁定（代理商/wp-config 锁 Key）。
	 *
	 * @param string $id Provider ID.
	 * @return bool
	 */
	public static function is_provider_locked( string $id ): bool {
		$id = trim( $id );
		if ( '' === $id ) {
			return false;
		}

		$locked = self::base_locked_providers();

		/**
		 * 过滤被站点配置锁定的 Provider 列表或 Provider => Key 映射。
		 *
		 * @since 0.14.0
		 * @param array<int|string, mixed> $locked 锁定的 Provider ID 列表.
		 */
		$filtered = apply_filters( 'wpmind_locked_providers', $locked );
		// @phpstan-ignore function.alreadyNarrowedType
		if ( ! is_array( $filtered ) ) {
			return false;
		}

		foreach ( $filtered as $key => $value ) {
			if ( is_int( $key ) && is_string( $value ) ) {
				$item = trim( $value );
				if ( '*' === $item || 'all' === $item || $item === $id ) {
					return true;
				}
				continue;
			}

			if ( is_string( $key ) && trim( $key ) === $id && false !== $value && '' !== $value && null !== $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 读取被站点配置锁定的 API Key。
	 *
	 * 优先级：WPMIND_API_KEYS 常量 > wpmind_locked_providers 关联数组值。
	 *
	 * @param string $id Provider ID.
	 * @return string 未锁定时返回空串。
	 */
	public static function locked_api_key( string $id ): string {
		$id = trim( $id );
		if ( '' === $id ) {
			return '';
		}

		if ( defined( 'WPMIND_API_KEYS' ) ) {
			$const_keys = constant( 'WPMIND_API_KEYS' );
			if ( is_array( $const_keys ) && isset( $const_keys[ $id ] ) && is_string( $const_keys[ $id ] ) ) {
				$key = trim( $const_keys[ $id ] );
				if ( '' !== $key ) {
					return $key;
				}
			}
		}

		$filtered = apply_filters( 'wpmind_locked_providers', self::base_locked_providers() );
		if ( is_array( $filtered ) && array_key_exists( $id, $filtered ) && is_string( $filtered[ $id ] ) ) {
			$key = trim( $filtered[ $id ] );
			if ( '' !== $key ) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * 收集常量中声明的锁定 Provider 列表。
	 *
	 * @return list<string>
	 */
	private static function base_locked_providers(): array {
		$locked = [];

		if ( defined( 'WPMIND_LOCKED_PROVIDERS' ) ) {
			$raw = constant( 'WPMIND_LOCKED_PROVIDERS' );
			if ( is_string( $raw ) ) {
				$raw = explode( ',', $raw );
			}
			if ( is_array( $raw ) ) {
				foreach ( $raw as $item ) {
					if ( is_string( $item ) && '' !== trim( $item ) ) {
						$locked[] = trim( $item );
					}
				}
			}
		}

		if ( defined( 'WPMIND_API_KEYS' ) ) {
			$const_keys = constant( 'WPMIND_API_KEYS' );
			if ( is_array( $const_keys ) ) {
				foreach ( $const_keys as $provider_id => $api_key ) {
					if ( is_string( $provider_id ) && is_string( $api_key ) && '' !== trim( $provider_id ) && '' !== trim( $api_key ) ) {
						$locked[] = trim( $provider_id );
					}
				}
			}
		}

		return array_values( array_unique( $locked ) );
	}

	/**
	 * 从候选值中提取第一个数值并转为 int，全部为空时返回 null。
	 *
	 * @param array<int, mixed> $candidates 候选值列表.
	 * @return int|null
	 */
	private static function extract_nullable_int( array $candidates ): ?int {
		foreach ( $candidates as $value ) {
			if ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( $value ) ) ) {
				return (int) $value;
			}
		}
		return null;
	}

	/**
	 * 将数组或 CaseInsensitiveDictionary 规范化为小写键 => 标量值映射。
	 *
	 * @param mixed $headers 原始响应头.
	 * @return array<string, string>
	 */
	private static function normalize_headers( $headers ): array {
		$entries = [];

		if ( is_array( $headers ) ) {
			$entries = $headers;
		} elseif ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$all = $headers->getAll();
			if ( is_array( $all ) ) {
				$entries = $all;
			}
		} elseif ( $headers instanceof \Traversable ) {
			foreach ( $headers as $k => $v ) {
				$entries[ $k ] = $v;
			}
		}

		$map = [];
		foreach ( $entries as $key => $value ) {
			// 支持 PHP stream_get_meta_data()['wrapper_data'] 原始 HTTP 响应头行.
			if ( is_int( $key ) && is_string( $value ) ) {
				$colon = strpos( $value, ':' );
				if ( false !== $colon ) {
					$hname         = strtolower( trim( substr( $value, 0, $colon ) ) );
					$hval          = trim( substr( $value, $colon + 1 ) );
					$map[ $hname ] = $hval;
				}
				continue;
			}
			$lower = strtolower( (string) $key );
			if ( is_array( $value ) ) {
				$value = end( $value );
			}
			if ( is_scalar( $value ) ) {
				$map[ $lower ] = trim( (string) $value );
			}
		}

		// 兜底：若对象仅实现了 ArrayAccess（如部分自定义字典桩），直接按目标键读取.
		if ( [] === $map && $headers instanceof \ArrayAccess ) {
			foreach ( [ 'x-mind-credits-remaining', 'x-mind-credits-limit', 'x-wpmind-credits-remaining', 'x-wpmind-credits-limit' ] as $target ) {
				if ( isset( $headers[ $target ] ) ) {
					$val = $headers[ $target ];
					if ( is_array( $val ) ) {
						$val = end( $val );
					}
					if ( is_scalar( $val ) ) {
						$map[ $target ] = trim( (string) $val );
					}
				}
			}
		}

		return $map;
	}
}

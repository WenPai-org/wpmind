<?php
/**
 * 文派云桥令牌派生与独立绑定管理 Trait.
 *
 * @package WPMind\Provider\WenpaiCloud
 */

declare( strict_types=1 );

namespace WPMind\Provider\WenpaiCloud;

use WPMind\Provider\Secrets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 令牌解析、加密存储、指纹与绑定清理逻辑.
 */
trait TokenAndBindingTrait {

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
}

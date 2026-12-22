<?php
/**
 * 文派云桥钱包余额拆分与状态汇总 Trait.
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
 * 钱包明细规范化、状态缓存与完整状态组装逻辑.
 */
trait WalletStatusTrait {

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
}

<?php
/**
 * 文派云桥充值卡校验与兑换 Trait.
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
 * 卡密格式规范化、幂等键构建与远程兑换逻辑.
 */
trait CardRedeemTrait {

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
					// wenpai-lint-disable-next-line no-sync-http-on-render -- on-demand AJAX/POST/API provider call, never invoked during admin GET render.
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
}

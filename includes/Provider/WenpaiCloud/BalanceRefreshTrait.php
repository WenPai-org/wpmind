<?php
/**
 * 文派云桥实时余额刷新与响应头解析 Trait.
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
 * 响应头积分扣减同步、远程余额刷新与数值解析辅助逻辑.
 */
trait BalanceRefreshTrait {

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
			// wenpai-lint-disable-next-line no-sync-http-on-render -- on-demand AJAX/POST/API provider call, never invoked during admin GET render.
			: wp_remote_get( $base . '/account', $req_args );
		$latency = (int) round( ( microtime( true ) - $start ) * 1000 );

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

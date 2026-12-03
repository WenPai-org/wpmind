<?php
/**
 * Status inspection, header balance parsing, and credit refresh for WenpaiCloud.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Provider\WenpaiCloud;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait WenpaiCloudBalanceTrait {

	/**
	 * 获取官方算力状态摘要（渲染期零远程请求）。
	 *
	 * @return array{
	 *     enabled: bool,
	 *     mode: string,
	 *     bound: bool,
	 *     binding_source: string,
	 *     managed_by_suite: bool,
	 *     site_uuid: string,
	 *     token_fingerprint: string,
	 *     credits_balance: ?int,
	 *     credits_used_month: int,
	 *     credits_limit_month: ?int,
	 *     starter_credits: int,
	 *     unit_label: string,
	 *     base_url: string,
	 *     bind_url: string,
	 *     topup_url: string
	 * }
	 */
	public static function get_status(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
		$binding = apply_filters( 'wenpai_site_binding', [] );
		$binding = is_array( $binding ) ? $binding : [];
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
		$entitlements = apply_filters( 'wenpai_site_entitlements', [] );
		$entitlements = is_array( $entitlements ) ? $entitlements : [];
		$credits      = get_option( self::OPTION_CREDITS, [] );
		$credits      = is_array( $credits ) ? $credits : [];

		$suite_uuid       = isset( $binding['site_uuid'] ) && is_string( $binding['site_uuid'] ) ? trim( $binding['site_uuid'] ) : '';
		$managed_by_suite = ! empty( $binding['managed'] ) || ! empty( $binding['managed_by_suite'] );
		$suite_bound      = array_key_exists( 'bound', $binding )
			? (bool) $binding['bound']
			: '' !== $suite_uuid;

		$standalone_token = self::has_standalone_token();
		if ( $managed_by_suite && $suite_bound ) {
			$binding_source = 'suite';
		} elseif ( ! $managed_by_suite && $standalone_token ) {
			$binding_source = 'standalone';
		} elseif ( $suite_bound ) {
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
				$credits['remaining'] ?? null,
				$credits['balance'] ?? null,
				$credits['credits_balance'] ?? null,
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
				$entitlements['credits_used_month'] ?? null,
				$entitlement_mind['credits_used_month'] ?? null,
			]
		);
		$credits_used_month = null !== $used_raw ? max( 0, $used_raw ) : 0;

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

		$starter_credits = (int) apply_filters( 'wpmind_cloud_starter_credits', 500 );

		return [
			'enabled'             => self::is_enabled(),
			'mode'                => self::routing_mode(),
			'bound'               => $bound,
			'binding_source'      => $binding_source,
			'managed_by_suite'    => $managed_by_suite,
			'site_uuid'           => $site_uuid,
			'token_fingerprint'   => 'standalone' === $binding_source ? self::standalone_token_fingerprint() : '',
			'credits_balance'     => $credits_balance,
			'credits_used_month'  => $credits_used_month,
			'credits_limit_month' => $credits_limit_month,
			'starter_credits'     => max( 0, $starter_credits ),
			'unit_label'          => self::unit_label(),
			'base_url'            => self::base_url(),
			'bind_url'            => $bind_url,
			'topup_url'           => self::TOPUP_URL,
		];
	}

	/**
	 * 从官方网关响应头解析心思点数余额并持久化到 option（autoload=false）。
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
			$stored['remaining'] = $remaining_val;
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
	 * 从官方网关响应头解析本次请求实扣的心思点数。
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
	 * 主动向官方网关 GET /account 查询当前心思点数余额与连通性，不扣费并刷新本地缓存。
	 *
	 * @param string|null $override_token    可选临时测试令牌（不落库）.
	 * @param string|null $override_base_url 可选临时网关地址（不落库）.
	 * @return array{
	 *     site_uuid: string,
	 *     credits_balance: int,
	 *     credits_limit_month: int,
	 *     credits_used_month: int,
	 *     status: string,
	 *     latency_ms: int
	 * }|\WP_Error
	 */
	public static function refresh_balance( ?string $override_token = null, ?string $override_base_url = null ) {
		$is_override_token = null !== $override_token && '' !== trim( $override_token );
		$token             = $is_override_token ? trim( $override_token ) : self::derive_request_token();
		if ( '' === $token ) {
			return new \WP_Error(
				'wpmind_cloud_unbound',
				__( '当前站点尚未绑定文派云或填写独立授权令牌。', 'wpmind' )
			);
		}

		$base = null !== $override_base_url && '' !== trim( $override_base_url )
			? rtrim( trim( $override_base_url ), '/' )
			: self::base_url();

		$start    = microtime( true );
		$response = wp_remote_get(
			$base . '/account',
			[
				'timeout' => 15,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				],
			]
		);
		$latency  = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 401 === $status_code || 403 === $status_code ) {
			return new \WP_Error(
				'wpmind_cloud_unauthorized',
				__( '授权令牌无效或已过期，请重新绑定文派云。', 'wpmind' ),
				[ 'status' => $status_code ]
			);
		}

		if ( $status_code < 200 || $status_code >= 300 || ! is_array( $body ) ) {
			$msg = is_array( $body )
				? (string) ( $body['error']['message'] ?? $body['message'] ?? __( '无法读取心思点数余额，请稍后重试。', 'wpmind' ) )
				: __( '无法读取心思点数余额，请稍后重试。', 'wpmind' );
			return new \WP_Error(
				'wpmind_cloud_account_failed',
				$msg,
				[ 'status' => $status_code ]
			);
		}

		$balance    = isset( $body['credits_balance'] ) && is_numeric( $body['credits_balance'] )
			? max( 0, (int) $body['credits_balance'] )
			: 0;
		$limit      = isset( $body['credits_limit_month'] ) && is_numeric( $body['credits_limit_month'] )
			? max( 0, (int) $body['credits_limit_month'] )
			: 0;
		$used_month = isset( $body['credits_used_month'] ) && is_numeric( $body['credits_used_month'] )
			? max( 0, (int) $body['credits_used_month'] )
			: 0;
		$site_uuid  = isset( $body['site_uuid'] ) && is_string( $body['site_uuid'] )
			? trim( $body['site_uuid'] )
			: '';
		$status     = isset( $body['status'] ) && is_string( $body['status'] )
			? trim( $body['status'] )
			: 'active';

		// 仅使用已保存凭证时回写缓存；表单临时试连不污染站点缓存.
		if ( ! $is_override_token ) {
			$stored               = get_option( self::OPTION_CREDITS, [] );
			$stored               = is_array( $stored ) ? $stored : [];
			$stored['remaining']  = $balance;
			$stored['used_month'] = $used_month;
			if ( $limit > 0 ) {
				$stored['limit'] = $limit;
			}
			$stored['updated_at'] = time();
			update_option( self::OPTION_CREDITS, $stored, false );
		}

		return [
			'site_uuid'           => $site_uuid,
			'credits_balance'     => $balance,
			'credits_limit_month' => $limit,
			'credits_used_month'  => $used_month,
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

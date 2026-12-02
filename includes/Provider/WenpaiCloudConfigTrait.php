<?php
/**
 * Wenpai Cloud endpoint config, token derivation, and standalone connect flow.
 *
 * @package WPMind\Provider
 * @since 0.14.0
 */

declare(strict_types=1);

namespace WPMind\Provider;

trait WenpaiCloudConfigTrait {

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
				return rtrim( trim( $const_url ), '/' );
			}
		}

		$option_url = get_option( self::OPTION_BASE_URL, '' );
		$default    = is_string( $option_url ) && '' !== trim( $option_url )
			? trim( $option_url )
			: self::DEFAULT_BASE_URL;

		$filtered = apply_filters( 'wpmind_cloud_base_url', $default );
		$url      = is_string( $filtered ) && '' !== trim( $filtered )
			? trim( $filtered )
			: $default;

		return rtrim( $url, '/' );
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
				'desc'  => __( '优先走心思 AI，免维护第三方 Key；异常时自动回退自备 Key。', 'wpmind' ),
			],
			self::MODE_FALLBACK   => [
				'label' => __( '自备优先 · 心思备援', 'wpmind' ),
				'desc'  => __( '平时走自备 Key，仅在主服务熔断或限流时由心思 AI 自动顶上。', 'wpmind' ),
			],
			self::MODE_CAPABILITY => [
				'label' => __( '按能力补充', 'wpmind' ),
				'desc'  => __( '常规文本走自备 Key，视觉、生图与深度推理自动走心思 AI。', 'wpmind' ),
			],
		];
	}

	/**
	 * 获取计费单位文案。
	 *
	 * @return string
	 */
	public static function unit_label(): string {
		return __( '心思点数', 'wpmind' );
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
	 * 优先级：常量 WPMIND_CLOUD_TOKEN > filter wenpai_sign_cloud_request > option wpmind_cloud_token。
	 *
	 * @return string
	 */
	public static function derive_request_token(): string {
		if ( defined( 'WPMIND_CLOUD_TOKEN' ) ) {
			$const_token = constant( 'WPMIND_CLOUD_TOKEN' );
			if ( is_string( $const_token ) && '' !== trim( $const_token ) ) {
				return trim( $const_token );
			}
		}

		$signed = apply_filters(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite hook.
			'wenpai_sign_cloud_request',
			'',
			[
				'scope'  => 'mind:gateway',
				'target' => self::base_url(),
			]
		);

		if ( is_string( $signed ) && '' !== trim( $signed ) ) {
			return trim( $signed );
		}

		if ( is_array( $signed ) && isset( $signed['token'] ) && is_string( $signed['token'] ) && '' !== trim( $signed['token'] ) ) {
			return trim( $signed['token'] );
		}

		$option_token = get_option( self::OPTION_TOKEN, '' );
		return is_string( $option_token ) ? trim( $option_token ) : '';
	}

	/**
	 * 判断是否存在独立站点授权令牌（常量或本地 option）。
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

		$option_token = get_option( self::OPTION_TOKEN, '' );
		return is_string( $option_token ) && '' !== trim( $option_token );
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
			$opt = get_option( self::OPTION_TOKEN, '' );
			if ( is_string( $opt ) && '' !== trim( $opt ) ) {
				$raw = trim( $opt );
			}
		}

		return '' !== $raw ? Secrets::fingerprint( $raw ) : '';
	}

	/**
	 * 保存独立站点授权令牌（禁止 autoload，避免敏感信息常驻全站内存）。
	 *
	 * @param string $token 授权令牌原文.
	 * @return bool
	 */
	public static function save_standalone_token( string $token ): bool {
		$token = trim( $token );
		if ( '' === $token ) {
			return false;
		}
		update_option( self::OPTION_TOKEN, $token, false );
		return true;
	}

	/**
	 * 清除独立站点授权令牌与点数缓存。
	 *
	 * @return void
	 */
	public static function clear_standalone_binding(): void {
		delete_option( self::OPTION_TOKEN );
		delete_option( self::OPTION_CREDITS );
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
	 * 构造带站点上下文的心思点数充值/了解网址（一律跳转 wenpai.net 网站）。
	 *
	 * @param string $site_uuid 当前站点 UUID（可选）.
	 * @return string
	 */
	public static function topup_url( string $site_uuid = '' ): string {
		$base = apply_filters( 'wpmind_cloud_topup_url', self::TOPUP_URL );
		$base = is_string( $base ) && '' !== trim( $base ) ? trim( $base ) : '';
		if ( '' === $base ) {
			return '';
		}

		$params = [ 'from' => 'mind' ];
		$uuid   = trim( $site_uuid );
		if ( '' !== $uuid ) {
			$params['site_uuid'] = $uuid;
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

		$endpoint = self::base_url() . '/auth/exchange';
		$payload  = [
			'code'           => $code,
			'site_uuid'      => self::ensure_site_uuid( $site_uuid ),
			'site_url'       => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
			'plugin_version' => defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '',
		];

		$response = wp_remote_post(
			$endpoint,
			[
				'timeout' => 15,
				'headers' => [
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				],
				'body'    => wp_json_encode( $payload ),
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $status_code < 200 || $status_code >= 300 || ! is_array( $body ) ) {
			return new \WP_Error(
				'wpmind_cloud_exchange_failed',
				__( '文派云授权换取令牌失败，请重试。', 'wpmind' ),
				[ 'status' => $status_code ]
			);
		}

		$token = isset( $body['token'] ) && is_string( $body['token'] ) ? trim( $body['token'] ) : '';
		if ( '' === $token ) {
			return new \WP_Error( 'wpmind_cloud_empty_token', __( '文派云未返回有效令牌。', 'wpmind' ) );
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
}

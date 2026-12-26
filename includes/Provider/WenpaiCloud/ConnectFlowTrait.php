<?php
/**
 * 文派云桥站点标识、连接授权与充值跳转 Trait.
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
 * 站点 UUID、OAuth 风格连接码换取与充值链接构建逻辑.
 */
trait ConnectFlowTrait {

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
			// wenpai-lint-disable-next-line no-sync-http-on-render -- on-demand AJAX/POST/API provider call, never invoked during admin GET render.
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
}

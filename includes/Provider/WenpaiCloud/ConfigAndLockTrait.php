<?php
/**
 * 文派云桥配置、路由模式与托管锁定 Trait.
 *
 * @package WPMind\Provider\WenpaiCloud
 */

declare( strict_types=1 );

namespace WPMind\Provider\WenpaiCloud;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * URL 校验、路由模式、可用性与托管服务商锁定逻辑.
 */
trait ConfigAndLockTrait {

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
}

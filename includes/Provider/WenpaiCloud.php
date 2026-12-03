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

use WPMind\Provider\WenpaiCloud\WenpaiCloudBindingTrait;
use WPMind\Provider\WenpaiCloud\WenpaiCloudBalanceTrait;

/**
 * 官方托管算力与锁定凭证辅助类。
 *
 * @since 0.14.0
 */
final class WenpaiCloud {

	use WenpaiCloudBindingTrait;
	use WenpaiCloudBalanceTrait;

	/**
	 * 官方算力 Provider 标识。
	 */
	public const PROVIDER_ID = 'wenpai_cloud';

	/**
	 * 官方算力默认网关地址。
	 */
	public const DEFAULT_BASE_URL = 'https://mind-api.wenpai.net/v1';

	/**
	 * 心思点数补充页地址。
	 */
	public const TOPUP_URL = 'https://wenpai.net/mind-credits';

	/**
	 * 独立站点网页授权绑定入口地址（未安装 WPCY 时使用）。
	 */
	public const CONNECT_URL = 'https://wenpai.net/connect/mind';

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
	 * 心思点数缓存 option 名（autoload=false）。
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

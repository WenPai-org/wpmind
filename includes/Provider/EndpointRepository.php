<?php
/**
 * 端点配置仓库
 *
 * `wpmind_custom_endpoints` 的唯一读写入口：负责读取、规范化（兼容 v1 形状）、
 * 四级密钥优先级解析（wp-config 常量 > Multisite 网络锁定 > 子站自存 > WP 7.x Connectors）、
 * 解析实际使用的 Base URL，以及校验自定义地址。
 *
 * @package WPMind
 * @since endpoint schema v2
 */

declare(strict_types=1);

namespace WPMind\Provider;

use WP_Error;
use WPMind\Multisite\NetworkPool;

/**
 * 端点配置仓库。
 *
 * @since endpoint schema v2
 */
final class EndpointRepository {

	use EndpointNormalizerTrait;

	/**
	 * 原 option：回滚镜像（旧版本直接读它），也是单站/子站自存 api_key 的位置。
	 */
	public const OPTION = 'wpmind_custom_endpoints';

	/**
	 * Endpoint schema v2 的新结构（autoload=false，不含 api_key）。
	 */
	public const V2_OPTION = 'wpmind_custom_endpoints_v2';

	/**
	 * V2 结构版本。
	 */
	public const V2_SCHEMA = 2;

	/**
	 * 回滚镜像里 models 为空时写入的历史默认列表版本。
	 */
	public const MIRROR_DEFAULT_MODELS_FROM = '0.12.0';

	/**
	 * 旧版 v1（0.12 及以前）写进 option、v2 不再保存的元数据字段。
	 */
	public const LEGACY_FIELDS = [ 'name', 'base_url', 'display_name', 'icon', 'is_official' ];

	/**
	 * 读取全部原始配置。
	 *
	 * @return array<string, mixed>
	 */
	public function raw(): array {
		$saved = get_option( self::OPTION, [] );
		return is_array( $saved ) ? $saved : [];
	}

	/**
	 * 取一家的配置。未知或未保存的 Provider 返回全默认值。
	 *
	 * @param string $id Provider ID.
	 * @return Endpoint
	 */
	public function get( string $id ): Endpoint {
		return Endpoint::from_array( $id, $this->entry( $id, $this->raw(), $this->v2() ) );
	}

	/**
	 * V2 option；不存在或结构不对时返回 null（还没迁移）。
	 *
	 * @return array<string, mixed>|null 含 schema、legacy_hash、providers。
	 */
	public function v2(): ?array {
		$v2 = get_option( self::V2_OPTION, false );
		return ( is_array( $v2 ) && is_array( $v2['providers'] ?? null ) ) ? $v2 : null;
	}

	/**
	 * 读取指定 Provider 的生效 API Key（统一出口）。
	 *
	 * 优先级：wp-config 常量 > Multisite 网络锁定密钥 > 子站自存密钥（当网络策略允许）> WP 7.x Connectors。
	 *
	 * @param string $id Provider ID.
	 * @return string
	 */
	public function get_api_key( string $id ): string {
		return $this->get( $id )->api_key;
	}

	/**
	 * 判断指定 Provider 是否已有生效 API Key。
	 *
	 * @param string $id Provider ID.
	 * @return bool
	 */
	public function has_api_key( string $id ): bool {
		return $this->get( $id )->has_api_key();
	}

	/**
	 * 获取指定 Provider 生效凭证的来源标识（不含密钥本身）。
	 *
	 * @param string $id Provider ID.
	 * @return string wp_config|network_locked|subsite_saved|site_saved|network_pool|wp_connectors|none
	 */
	public function key_source( string $id ): string {
		$resolved = $this->resolve_raw_entry( $id, $this->raw(), $this->v2() );
		return is_string( $resolved['key_source'] ?? null ) ? $resolved['key_source'] : 'none';
	}

	/**
	 * 一家的规范化配置。
	 *
	 * @param string                    $id  Provider ID.
	 * @param array<string, mixed>      $raw 原 option.
	 * @param array<string, mixed>|null $v2  v2 option.
	 * @return array<string, mixed>
	 */
	private function entry( string $id, array $raw, ?array $v2 ): array {
		$resolved = $this->resolve_raw_entry( $id, $raw, $v2 );
		unset( $resolved['key_source'] );

		return self::normalize_entry( $id, $resolved );
	}

	/**
	 * 解析一家的原始合并条目（保留 key_source 供治理工具查询）。
	 *
	 * @param string                    $id  Provider ID.
	 * @param array<string, mixed>      $raw 原 option.
	 * @param array<string, mixed>|null $v2  v2 option.
	 * @return array<string, mixed>
	 */
	private function resolve_raw_entry( string $id, array $raw, ?array $v2 ): array {
		if ( WenpaiCloud::PROVIDER_ID === $id ) {
			return NetworkPool::resolve_provider_entry( $id, [] );
		}

		$legacy = is_array( $raw[ $id ] ?? null ) ? $raw[ $id ] : [];
		if ( null === $v2 ) {
			$local_entry = $legacy;
		} else {
			$local_entry            = is_array( $v2['providers'][ $id ] ?? null ) ? $v2['providers'][ $id ] : [];
			$local_entry['api_key'] = $legacy['api_key'] ?? '';
		}

		return NetworkPool::resolve_provider_entry( $id, $local_entry );
	}

	/**
	 * 写 v2（autoload=false）。任何 api_key 字段都会被去掉。
	 *
	 * @param array<string, mixed> $providers   每家的 v2 条目.
	 * @param string               $legacy_hash 原 option 旧字段的 hash.
	 * @return bool
	 */
	public function save_v2( array $providers, string $legacy_hash ): bool {
		foreach ( $providers as $id => $entry ) {
			if ( is_array( $entry ) ) {
				unset( $entry['api_key'] );
				$providers[ $id ] = $entry;
			}
		}
		return update_option(
			self::V2_OPTION,
			[
				'schema'      => self::V2_SCHEMA,
				'legacy_hash' => $legacy_hash,
				'providers'   => $providers,
			],
			false
		);
	}

	/**
	 * 全部已知 Provider 的配置（按 ProviderDefinitions 的顺序）。
	 *
	 * @return array<string, Endpoint>
	 */
	public function all(): array {
		$raw = $this->raw();
		$v2  = $this->v2();
		$all = [];
		foreach ( ProviderDefinitions::ids() as $id ) {
			$all[ $id ] = Endpoint::from_array( $id, $this->entry( $id, $raw, $v2 ) );
		}
		return $all;
	}

	/**
	 * 已启用且配置了 key 的 Provider（含可用的官方算力端点）。
	 *
	 * @return array<string, Endpoint>
	 */
	public function enabled(): array {
		$enabled = array_filter(
			$this->all(),
			static function ( Endpoint $endpoint ): bool {
				return $endpoint->is_usable();
			}
		);

		$cloud = $this->get( WenpaiCloud::PROVIDER_ID );
		if ( $cloud->is_usable() ) {
			$enabled[ WenpaiCloud::PROVIDER_ID ] = $cloud;
		}

		return $enabled;
	}

	/**
	 * 实际使用的 Base URL（不带结尾斜杠）。
	 *
	 * @param string $id Provider ID.
	 * @return string
	 */
	public function resolved_base_url( string $id ): string {
		$endpoint = $this->get( $id );

		if ( '' !== $endpoint->custom_base_url ) {
			$custom = self::validate_base_url( $endpoint->custom_base_url, $id, false );
			if ( '' !== $custom ) {
				return $custom;
			}
		}

		if ( $endpoint->needs_reconfigure ) {
			$legacy = ProviderDefinitions::legacy_base_urls( $id );
			if ( [] !== $legacy ) {
				return self::untrailing( $legacy[0] );
			}
		}

		return self::untrailing( ProviderDefinitions::default_base_url( $id ) );
	}

	/**
	 * 静态便捷方法：给 SDK Provider 类的 baseUrl() 用。
	 *
	 * @param string $id       Provider ID.
	 * @param string $fallback 取不到时的回退值.
	 * @return string
	 */
	public static function resolve( string $id, string $fallback = '' ): string {
		if ( ! function_exists( 'get_option' ) ) {
			return $fallback;
		}
		$url = ( new self() )->resolved_base_url( $id );
		return '' !== $url ? $url : $fallback;
	}

	/**
	 * 保存整份配置（autoload=false，B20）。
	 *
	 * @param array<string, mixed> $data 配置数组.
	 * @return bool
	 */
	public function save( array $data ): bool {
		$result = update_option( self::OPTION, $data, false );
		self::ensure_no_autoload();
		return $result;
	}

	/**
	 * 把主存储改成不自动加载（含明文 key，不该每个请求都进内存）。
	 *
	 * @return void
	 */
	public static function ensure_no_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, false );
		}
	}

	/**
	 * 决定「测试连接」用哪个地址和哪个 key（B13 + Multisite 子站锁防泄漏）。
	 *
	 * @param string $id         Provider ID.
	 * @param string $posted_key POST 里的 key（可能为空）.
	 * @param string $posted_url POST 里的 URL（可能为空）.
	 * @return array{base_url:string, api_key:string, uses_saved_key:bool}|WP_Error
	 */
	public function connection_test_target( string $id, string $posted_key, string $posted_url ) {
		if ( ! ProviderDefinitions::has( $id ) ) {
			return new WP_Error( 'wpmind_unknown_provider', __( '服务不存在', 'wpmind' ) );
		}

		$posted_key = trim( $posted_key );
		$posted_url = trim( $posted_url );

		if ( NetworkPool::is_multisite_enabled()
			&& NetworkPool::is_subsite_rebind_blocked( $id )
			&& ! current_user_can( 'manage_network_options' )
			&& ( '' !== $posted_key || '' !== $posted_url )
		) {
			return new WP_Error(
				'wpmind_provider_network_locked',
				__( '该服务商已由多站点网络锁定，子站不可改绑 API Key 或测试自定义地址。', 'wpmind' )
			);
		}

		$endpoint = $this->get( $id );

		if ( '' === $posted_key ) {
			if ( ! $endpoint->has_api_key() ) {
				return new WP_Error( 'wpmind_api_key_missing', __( '请先配置 API Key', 'wpmind' ) );
			}
			if ( '' !== $posted_url && self::untrailing( $posted_url ) !== self::untrailing( $endpoint->custom_base_url ) ) {
				return new WP_Error(
					'wpmind_unsaved_base_url',
					__( '使用已保存的 API Key 时只能测试已保存的 Base URL。请先保存设置，或同时填写新的 API Key。', 'wpmind' )
				);
			}
			return [
				'base_url'       => $this->resolved_base_url( $id ),
				'api_key'        => $endpoint->api_key,
				'uses_saved_key' => true,
			];
		}

		$base_url = $this->resolved_base_url( $id );
		if ( '' !== $posted_url ) {
			$base_url = self::validate_base_url( $posted_url, $id, true );
			if ( '' === $base_url ) {
				return new WP_Error( 'wpmind_invalid_base_url', __( 'Base URL 无效：只允许 https 地址，且不能带查询参数。', 'wpmind' ) );
			}
		}

		return [
			'base_url'       => $base_url,
			'api_key'        => $posted_key,
			'uses_saved_key' => false,
		];
	}
}

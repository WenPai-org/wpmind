<?php
/**
 * 端点配置仓库
 *
 * `wpmind_custom_endpoints` 的唯一读写入口：负责读取、规范化（兼容 v1 形状）、
 * 解析实际使用的 Base URL，以及校验自定义地址。
 *
 * @package WPMind
 * @since endpoint schema v2
 */

declare(strict_types=1);

namespace WPMind\Provider;

use WPMind\Provider\Endpoint\EndpointNormalizerTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 端点配置仓库。
 *
 * @since endpoint schema v2
 */
final class EndpointRepository {

	use EndpointNormalizerTrait;

	/**
	 * 原 option：回滚镜像（旧版本直接读它），也是 api_key 唯一的明文位置。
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
	 * 优先级：WenpaiCloud::locked_api_key > wpmind 自存（或云令牌）> ConnectorCredentials::key_for。
	 *
	 * @param string $id Provider ID.
	 * @return string
	 */
	public function get_api_key( string $id ): string {
		return $this->get( $id )->api_key;
	}

	/**
	 * 判断指定 Provider 是否已有生效 API Key（含锁 Key 与 Connectors 回退）。
	 *
	 * @param string $id Provider ID.
	 * @return bool
	 */
	public function has_api_key( string $id ): bool {
		return $this->get( $id )->has_api_key();
	}

	/**
	 * 一家的规范化配置：迁移后读 v2（api_key 取自原 option），迁移前按原 option 现场转换（不写库）。
	 *
	 * Key 解析优先级：WenpaiCloud::locked_api_key > wpmind 自存 > ConnectorCredentials::key_for。
	 *
	 * @param string                    $id  Provider ID.
	 * @param array<string, mixed>      $raw 原 option.
	 * @param array<string, mixed>|null $v2  v2 option.
	 * @return array<string, mixed>
	 */
	private function entry( string $id, array $raw, ?array $v2 ): array {
		if ( WenpaiCloud::PROVIDER_ID === $id ) {
			$locked_key = WenpaiCloud::locked_api_key( $id );
			$token      = '' !== $locked_key ? $locked_key : WenpaiCloud::derive_request_token();
			return self::normalize_entry(
				$id,
				[
					'enabled' => WenpaiCloud::is_enabled(),
					'api_key' => $token,
				]
			);
		}

		$legacy = is_array( $raw[ $id ] ?? null ) ? $raw[ $id ] : [];
		if ( null === $v2 ) {
			$entry = $legacy;
		} else {
			$entry            = is_array( $v2['providers'][ $id ] ?? null ) ? $v2['providers'][ $id ] : [];
			$entry['api_key'] = $legacy['api_key'] ?? '';
		}

		$saved_key  = is_scalar( $entry['api_key'] ?? null ) ? trim( (string) $entry['api_key'] ) : '';
		$locked_key = WenpaiCloud::locked_api_key( $id );

		if ( '' !== $locked_key ) {
			$entry['api_key'] = $locked_key;
			$entry['enabled'] = true;
		} elseif ( '' !== $saved_key ) {
			$entry['api_key'] = $saved_key;
		} else {
			$connector_key = ConnectorCredentials::key_for( $id );
			if ( '' !== $connector_key ) {
				$entry['api_key'] = $connector_key;
				$entry['enabled'] = true;
			}
		}

		return self::normalize_entry( $id, $entry );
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
	 * 规范化结果 → 存进 v2 的条目（去掉 api_key 和空的可选字段）。
	 *
	 * @param array<string, mixed> $normalized normalize_entry() 的结果.
	 * @return array<string, mixed>
	 */
	public static function v2_entry( array $normalized ): array {
		$out = [
			'enabled'         => ! empty( $normalized['enabled'] ),
			'custom_base_url' => (string) ( $normalized['custom_base_url'] ?? '' ),
			'models'          => self::normalize_models( $normalized['models'] ?? [] ),
			'default_model'   => (string) ( $normalized['default_model'] ?? '' ),
		];
		if ( is_array( $normalized['key_meta'] ?? null ) && [] !== $normalized['key_meta'] ) {
			$out['key_meta'] = $normalized['key_meta'];
		}
		if ( ! empty( $normalized['needs_reconfigure'] ) ) {
			$out['needs_reconfigure'] = true;
		}
		return $out;
	}

	/**
	 * 回滚镜像条目：旧版本能直接读的 name/base_url/models/enabled/api_key。
	 *
	 * Models：用户配过就写用户的，没配过写历史默认列表（保证旧版本 models 非空）。
	 *
	 * @param string               $id       Provider ID.
	 * @param array<string, mixed> $v2_entry v2 条目.
	 * @param string               $api_key  API key（只在原 option 里保存）.
	 * @return array{name:string, base_url:string, models:list<string>, enabled:bool, api_key:string}
	 */
	public static function mirror_entry( string $id, array $v2_entry, string $api_key ): array {
		$definition = ProviderDefinitions::get( $id ) ?? [];
		$models     = self::normalize_models( $v2_entry['models'] ?? [] );
		if ( [] === $models ) {
			$models = ProviderDefinitions::HISTORICAL_DEFAULT_MODELS[ self::MIRROR_DEFAULT_MODELS_FROM ][ $id ] ?? [];
		}
		$legacy   = ProviderDefinitions::legacy_base_urls( $id );
		$base_url = ( ! empty( $v2_entry['needs_reconfigure'] ) && [] !== $legacy ) ? $legacy[0] : ProviderDefinitions::default_base_url( $id );

		$mirror = [
			'name'     => (string) ( $definition['name'] ?? $id ),
			'base_url' => $base_url,
			'models'   => $models,
			'enabled'  => ! empty( $v2_entry['enabled'] ),
			'api_key'  => $api_key,
		];

		// F5：v0.11.5 取地址用 custom_base_url ?? base_url，自定义地址必须进镜像（也就进了 legacy_hash）.
		$custom = trim( (string) ( $v2_entry['custom_base_url'] ?? '' ) );
		if ( '' !== $custom ) {
			$mirror['custom_base_url'] = $custom;
		}

		return $mirror;
	}

	/**
	 * 原 option 旧字段的 hash：所有字段都参与，api_key 只按指纹参与。
	 *
	 * @param array<string, mixed> $legacy 原 option.
	 * @return string
	 */
	public static function legacy_hash( array $legacy ): string {
		$normalized = [];
		foreach ( $legacy as $id => $entry ) {
			if ( is_array( $entry ) ) {
				if ( array_key_exists( 'api_key', $entry ) ) {
					$key              = $entry['api_key'];
					$entry['api_key'] = Secrets::fingerprint( is_scalar( $key ) ? (string) $key : '' );
				}
				ksort( $entry );
			}
			$normalized[ (string) $id ] = $entry;
		}
		ksort( $normalized );
		return hash( 'sha256', (string) serialize( $normalized ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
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
	 * 1. custom_base_url 非空并且校验通过 → 用它；
	 * 2. 默认地址已更换且站点被标记 needs_reconfigure → 继续用旧默认地址（不自动切换）；
	 * 3. 否则用代码里的默认地址。未知 Provider 返回空串。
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
	 * @param string $fallback 取不到时的回退值（原来写死的常量）.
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
	 * @param array<string, mixed> $data v2 配置.
	 * @return bool
	 */
	public function save( array $data ): bool {
		$result = update_option( self::OPTION, $data, false );
		self::ensure_no_autoload();
		return $result;
	}
}

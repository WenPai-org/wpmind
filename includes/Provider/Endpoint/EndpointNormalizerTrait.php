<?php
/**
 * EndpointRepository normalization, base URL validation, and connection test target helpers.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Provider\Endpoint;

use WPMind\Provider\ProviderDefinitions;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait EndpointNormalizerTrait {

	/**
	 * 把主存储改成不自动加载（含明文 key，不该每个请求都进内存）。
	 *
	 * 注意：update_option() 在值没变时不会更新 autoload，所以单独调一次。
	 *
	 * @return void
	 */
	public static function ensure_no_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, false );
		}
	}

	/**
	 * 把一条已保存的配置（v1 或 v2）规范化成 v2 结构。
	 *
	 * 不做任何网络/数据库操作；api_key 原样返回（只转成字符串）。
	 *
	 * @param string $id    Provider ID.
	 * @param mixed  $entry 已保存的条目.
	 * @return array{enabled:bool, api_key:string, custom_base_url:string, models:list<string>, default_model:string, key_meta:array<string,mixed>, needs_reconfigure:bool}
	 */
	public static function normalize_entry( string $id, $entry ): array {
		$entry  = is_array( $entry ) ? $entry : [];
		$models = self::normalize_models( $entry['models'] ?? [] );

		if ( ProviderDefinitions::is_historical_default_models( $id, $models ) ) {
			// 0.12 强制写进库的默认副本，不是用户的选择.
			$models = [];
		}

		$api_key = $entry['api_key'] ?? '';

		return [
			'enabled'           => ! empty( $entry['enabled'] ),
			'api_key'           => is_scalar( $api_key ) ? (string) $api_key : '',
			'custom_base_url'   => is_string( $entry['custom_base_url'] ?? null ) ? trim( $entry['custom_base_url'] ) : '',
			'models'            => $models,
			'default_model'     => is_string( $entry['default_model'] ?? null ) ? trim( $entry['default_model'] ) : '',
			'key_meta'          => is_array( $entry['key_meta'] ?? null ) ? $entry['key_meta'] : [],
			'needs_reconfigure' => ! empty( $entry['needs_reconfigure'] ),
		];
	}

	/**
	 * 条目是不是 v1 形状。
	 *
	 * 有 name/base_url 等元数据字段，或者 models 和任意一份历史默认列表完全相等。
	 *
	 * @param string $id    Provider ID.
	 * @param mixed  $entry 已保存的条目.
	 * @return bool
	 */
	public static function is_v1_entry( string $id, $entry ): bool {
		if ( ! is_array( $entry ) ) {
			return false;
		}
		foreach ( self::LEGACY_FIELDS as $field ) {
			if ( array_key_exists( $field, $entry ) ) {
				return true;
			}
		}
		if ( array_key_exists( 'models', $entry ) && ! is_array( $entry['models'] ) ) {
			// 更早的版本可能存成逗号分隔字符串.
			return true;
		}
		return ProviderDefinitions::is_historical_default_models( $id, self::normalize_models( $entry['models'] ?? [] ) );
	}

	/**
	 * 规范化模型列表：接受数组或逗号分隔字符串，去空白、去空、去重，保持顺序。
	 *
	 * @param mixed $models 原始值.
	 * @return list<string>
	 */
	public static function normalize_models( $models ): array {
		if ( is_string( $models ) ) {
			$models = explode( ',', $models );
		}
		if ( ! is_array( $models ) ) {
			return [];
		}
		$out = [];
		foreach ( $models as $model ) {
			if ( ! is_string( $model ) ) {
				continue;
			}
			$model = trim( $model );
			if ( '' !== $model && ! in_array( $model, $out, true ) ) {
				$out[] = $model;
			}
		}
		return $out;
	}

	/**
	 * 校验自定义 Base URL。
	 *
	 * 只允许 https；http 需要 `wpmind_allow_http_base_url` 过滤器显式放开（比如内网网关）。
	 * 不允许带用户名密码、查询串和锚点（会被拼进请求路径，也可能夹带密钥）。
	 * $strict=true（保存时）再额外过 esc_url_raw() + wp_http_validate_url()；
	 * 读取时用 $strict=false，避免每个请求都做 DNS 解析。
	 *
	 * @param string $url    待校验地址.
	 * @param string $id     Provider ID（传给过滤器）.
	 * @param bool   $strict 是否做保存时的完整校验.
	 * @return string 合法时返回去掉结尾斜杠的地址，否则空串。
	 */
	public static function validate_base_url( string $url, string $id = '', bool $strict = true ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		if ( $strict ) {
			$url = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, [ 'https', 'http' ] ) : $url;
			if ( '' === $url ) {
				return '';
			}
		}

		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' !== $scheme ) {
			/**
			 * 是否允许 http:// 的自定义 Base URL（默认不允许）。
			 *
			 * 只建议对内网网关放开；注意 wp_http_validate_url() 默认还会拒绝
			 * 内网地址和非 80/443/8080 端口，需要配合 `http_request_host_is_external`
			 * / `http_allowed_safe_ports` 过滤器。
			 *
			 * @since endpoint schema v2
			 *
			 * @param bool   $allow 是否允许.
			 * @param string $url   待校验地址.
			 * @param string $id    Provider ID.
			 */
			$allow_http = (bool) apply_filters( 'wpmind_allow_http_base_url', false, $url, $id );
			if ( 'http' !== $scheme || ! $allow_http ) {
				return '';
			}
		}

		if ( $strict && function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return '';
		}

		return self::untrailing( $url );
	}

	/**
	 * 决定「测试连接」用哪个地址和哪个 key（B13）。
	 *
	 * - 没有提交新 key（用已保存的 key）：只能测已保存的地址。提交的 URL 和已保存的
	 *   custom_base_url 不一致就拒绝，防止已保存的 key 被发到任意地址。
	 * - 提交了新 key：可以连同提交的 URL 一起测，URL 走保存时同样的校验。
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

		$endpoint   = $this->get( $id );
		$posted_key = trim( $posted_key );
		$posted_url = trim( $posted_url );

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

	/**
	 * 去掉结尾斜杠。
	 *
	 * @param string $url 地址.
	 * @return string
	 */
	private static function untrailing( string $url ): string {
		return rtrim( $url, '/\\' );
	}
}

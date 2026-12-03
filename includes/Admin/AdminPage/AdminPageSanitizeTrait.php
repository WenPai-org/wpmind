<?php
/**
 * Settings sanitization callbacks for AdminPage.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Admin\AdminPage;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\Secrets;
use WPMind\Provider\WenpaiCloud;
use WPMind\WPMind;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait AdminPageSanitizeTrait {

	/**
	 * 清理心思 AI 与自备 Key 混用模式.
	 *
	 * @param mixed $input 输入值.
	 * @return string primary|fallback|capability
	 */
	public function sanitize_cloud_mode( $input ): string {
		$mode = sanitize_key( (string) $input );
		return in_array( $mode, [ 'primary', 'fallback', 'capability' ], true ) ? $mode : 'primary';
	}

	/**
	 * 清理心思 AI 自定义网关地址.
	 *
	 * @param mixed $input 输入值.
	 * @return string 清理后的 URL（空字符串表示使用默认地址）.
	 */
	public function sanitize_cloud_base_url( $input ): string {
		$raw = trim( (string) $input );
		if ( '' === $raw ) {
			return '';
		}
		$url = esc_url_raw( $raw, [ 'https', 'http' ] );
		return '' !== $url ? untrailingslashit( $url ) : '';
	}

	/**
	 * 清理默认提供者（允许列表校验）
	 *
	 * @param mixed $input 输入值
	 * @return string 清理后的值
	 * @since 1.2.0
	 */
	public function sanitize_default_provider( $input ): string {
		$key = sanitize_key( $input );

		// 允许空值
		if ( empty( $key ) ) {
			return '';
		}

		// 只允许已定义的端点
		$allowed = array_keys( WPMind::instance()->get_default_endpoints() );
		return in_array( $key, $allowed, true ) ? $key : '';
	}

	/**
	 * 清理端点配置
	 *
	 * @param mixed $input 输入数据
	 * @return array 清理后的数据
	 * @since 1.1.0
	 */
	public function sanitize_endpoints( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$repository = new EndpointRepository();
		$sanitized  = [];
		$providers  = [];

		// 和 get_default_endpoints() 的键相同，直接用元数据定义，避免依赖插件主类实例.
		foreach ( ProviderDefinitions::ids() as $key ) {
			$endpoint_input = is_array( $input[ $key ] ?? null ) ? $input[ $key ] : [];
			$current        = $repository->get( $key );
			$previous       = [
				'custom_base_url'   => $current->custom_base_url,
				'models'            => $current->models,
				'default_model'     => $current->default_model,
				'key_meta'          => $current->key_meta,
				'needs_reconfigure' => $current->needs_reconfigure,
			];
			$api_key        = $this->sanitize_api_key( $endpoint_input, $key );

			// v2 只保存用户的选择（写进 wpmind_custom_endpoints_v2，不含 key）；
			// 原 option 写回滚镜像（name/base_url/models/enabled/api_key），旧版本能直接读.
			$entry = [
				'enabled'         => ! empty( $endpoint_input['enabled'] ),
				'custom_base_url' => $this->sanitize_custom_base_url( $endpoint_input, $key, $previous['custom_base_url'] ),
				// models/default_model 由服务页高级设置表单提交；字段缺省时保留库中值.
				'models'          => array_key_exists( 'models', $endpoint_input )
					? EndpointRepository::normalize_models( $endpoint_input['models'] )
					: $previous['models'],
				'default_model'   => array_key_exists( 'default_model', $endpoint_input )
					? trim( sanitize_text_field( (string) $endpoint_input['default_model'] ) )
					: $previous['default_model'],
			];
			// key_meta: rewrite on fingerprint change; drop when cleared; else keep or lazy-fill.
			$old_fp = Secrets::fingerprint( $current->api_key );
			$new_fp = Secrets::fingerprint( $api_key );
			if ( '' !== $api_key ) {
				if ( $old_fp !== $new_fp || [] === $previous['key_meta'] ) {
					$entry['key_meta'] = KeyRotation::make_meta( $api_key );
				} else {
					$entry['key_meta'] = $previous['key_meta'];
				}
			}

			// 「需要重新配置」在管理员填了新 key、清除 key 或填了自定义地址后解除.
			$new_key = '' !== trim( (string) ( $endpoint_input['api_key'] ?? '' ) );
			if ( $previous['needs_reconfigure']
				&& ! $new_key
				&& empty( $endpoint_input['clear_api_key'] )
				&& '' === $entry['custom_base_url'] ) {
				$entry['needs_reconfigure'] = true;
			}

			$providers[ $key ] = $entry;
			$sanitized[ $key ] = EndpointRepository::mirror_entry( $key, $entry, $api_key );
		}

		// 自己写的镜像先记下 hash，admin_init 时就不会被当成「旧版本改过」而重新迁移.
		$repository->save_v2( $providers, EndpointRepository::legacy_hash( $sanitized ) );

		return $sanitized;
	}

	/**
	 * 清理自定义 Base URL（B1）
	 *
	 * 只允许 https；http 需要 `wpmind_allow_http_base_url` 过滤器放开。
	 * 提交了不合法的地址时提示错误，并保留原来保存的值。
	 *
	 * @param array  $endpoint_input 端点输入数据.
	 * @param string $endpoint_key   端点标识.
	 * @param string $previous       原来保存的值.
	 * @return string
	 * @since endpoint schema v2
	 */
	private function sanitize_custom_base_url( array $endpoint_input, string $endpoint_key, string $previous ): string {
		if ( ! array_key_exists( 'custom_base_url', $endpoint_input ) ) {
			return $previous;
		}

		$raw = trim( (string) $endpoint_input['custom_base_url'] );
		if ( '' === $raw ) {
			return '';
		}

		$valid = EndpointRepository::validate_base_url( $raw, $endpoint_key, true );
		if ( '' === $valid ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error(
					EndpointRepository::OPTION,
					'wpmind_invalid_base_url_' . $endpoint_key,
					sprintf(
						/* translators: %s: provider id */
						__( '%s 的自定义 Base URL 无效：只允许 https 地址，不能带账号、查询参数或锚点。已保留原来的设置。', 'wpmind' ),
						$endpoint_key
					)
				);
			}
			return $previous;
		}

		return $valid;
	}

	/**
	 * 清理 API Key（支持清除功能）
	 *
	 * @param array  $endpoint_input 端点输入数据
	 * @param string $endpoint_key   端点标识
	 * @return string 处理后的 API Key
	 * @since 1.2.0
	 */
	private function sanitize_api_key( array $endpoint_input, string $endpoint_key ): string {
		// 如果勾选了清除，返回空字符串
		if ( ! empty( $endpoint_input['clear_api_key'] ) ) {
			return '';
		}

		$api_key = trim( (string) ( $endpoint_input['api_key'] ?? '' ) );

		// 如果为空，保留原有值
		if ( $api_key === '' ) {
			$existing = get_option( 'wpmind_custom_endpoints', [] );
			return $existing[ $endpoint_key ]['api_key'] ?? '';
		}

		return sanitize_text_field( $api_key );
	}

	/**
	 * 清理图像端点配置
	 *
	 * @param mixed $input 输入数据
	 * @return array 清理后的图像端点配置
	 * @since 2.4.0
	 */
	public function sanitize_image_endpoints( $input ): array {
		if ( ! is_array( $input ) ) {
			return [];
		}

		$sanitized           = [];
		$available_providers = [
			'openai_gpt_image',
			'google_gemini_image',
			'tencent_hunyuan',
			'bytedance_reve',
			'bytedance_seedream',
			'bytedance_doubao',
			'flux',
			'midjourney',
			'qwen_image',
		];

		foreach ( $available_providers as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}

			$provider_input = $input[ $key ];

			// 处理清除 API Key
			$api_key = $this->sanitize_image_api_key( $provider_input, $key );
			if ( ! empty( $provider_input['clear_api_key'] ) ) {
				$api_key = '';
			}

			$sanitized[ $key ] = [
				'enabled'         => ! empty( $provider_input['enabled'] ),
				'api_key'         => $api_key,
				'custom_base_url' => esc_url_raw( $provider_input['custom_base_url'] ?? '' ),
			];
		}

		return $sanitized;
	}

	/**
	 * 清理图像服务 API Key
	 *
	 * @param array  $provider_input 服务商输入数据
	 * @param string $provider_key   服务商标识
	 * @return string 处理后的 API Key
	 * @since 2.4.0
	 */
	private function sanitize_image_api_key( array $provider_input, string $provider_key ): string {
		$api_key = trim( (string) ( $provider_input['api_key'] ?? '' ) );

		// 如果是掩码值（********），保留原有值
		if ( $api_key === '' || $api_key === '********' ) {
			$existing = get_option( 'wpmind_image_endpoints', [] );
			return $existing[ $provider_key ]['api_key'] ?? '';
		}

		return sanitize_text_field( $api_key );
	}

	/**
	 * 清理超时设置
	 *
	 * @param mixed $input 输入值
	 * @return int 清理后的超时值
	 * @since 1.1.0
	 */
	public function sanitize_timeout( $input ): int {
		$timeout = absint( $input );
		return max( 10, min( 300, $timeout ) );
	}

	/**
	 * 清理 Exact Cache 开关
	 *
	 * @param mixed $input 输入值
	 * @return string
	 */
	public function sanitize_exact_cache_enabled( $input ): string {
		if ( ! empty( $input ) && in_array( (string) $input, [ '1', 'true', 'on', 'yes' ], true ) ) {
			return '1';
		}

		return '0';
	}

	/**
	 * 清理 Exact Cache 默认 TTL
	 *
	 * @param mixed $input 输入值
	 * @return int
	 */
	public function sanitize_exact_cache_ttl( $input ): int {
		$ttl = (int) $input;
		return max( 0, min( 86400, $ttl ) );
	}

	/**
	 * 清理 Exact Cache 最大条目
	 *
	 * @param mixed $input 输入值
	 * @return int
	 */
	public function sanitize_exact_cache_max_entries( $input ): int {
		$entries = (int) $input;

		if ( $entries <= 0 ) {
			return 500;
		}

		return min( 50000, max( 100, $entries ) );
	}

	/**
	 * 清理独立授权令牌：表单留空时保留原有令牌，避免简单模式保存或未改密码框时被清空。
	 *
	 * @param mixed $input 输入值.
	 * @return string
	 */
	public function sanitize_cloud_token( $input ): string {
		$trimmed = is_string( $input ) ? trim( $input ) : '';
		if ( '' === $trimmed ) {
			$existing = get_option( WenpaiCloud::OPTION_TOKEN, '' );
			return is_string( $existing ) ? trim( $existing ) : '';
		}
		return sanitize_text_field( $trimmed );
	}
}

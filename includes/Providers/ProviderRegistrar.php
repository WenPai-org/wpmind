<?php
/**
 * Provider 注册器
 *
 * @package WPMind
 * @since 1.3.0
 */

declare(strict_types=1);

namespace WPMind\Providers;

use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\ProviderRegistry;

/**
 * Provider 注册器
 */
class ProviderRegistrar {

	private const PROVIDER_MAP = [
		'wenpai_cloud' => 'WPMind\\Providers\\WenpaiCloudProvider',
		'deepseek'     => 'WPMind\\Providers\\DeepSeek\\DeepSeekProvider',
		'qwen'         => 'WPMind\\Providers\\Qwen\\QwenProvider',
		'zhipu'        => 'WPMind\\Providers\\Zhipu\\ZhipuProvider',
		'moonshot'     => 'WPMind\\Providers\\Moonshot\\MoonshotProvider',
		'doubao'       => 'WPMind\\Providers\\Doubao\\DoubaoProvider',
		'siliconflow'  => 'WPMind\\Providers\\SiliconFlow\\SiliconFlowProvider',
		'baidu'        => 'WPMind\\Providers\\Baidu\\BaiduProvider',
		'minimax'      => 'WPMind\\Providers\\MiniMax\\MiniMaxProvider',
	];

	/**
	 * Required WP AI Client interfaces for WPMind OpenAI-compatible providers.
	 *
	 * @var list<string>
	 */
	private const REQUIRED_AI_CLIENT_INTERFACES = [
		'WordPress\\AiClient\\Providers\\Contracts\\ModelMetadataDirectoryInterface',
		'WordPress\\AiClient\\Providers\\Contracts\\ProviderAvailabilityInterface',
		'WordPress\\AiClient\\Providers\\Http\\Contracts\\WithHttpTransporterInterface',
		'WordPress\\AiClient\\Providers\\Http\\Contracts\\WithRequestAuthenticationInterface',
	];

	/**
	 * Required WP AI Client traits for WPMind OpenAI-compatible providers.
	 *
	 * @var list<string>
	 */
	private const REQUIRED_AI_CLIENT_TRAITS = [
		'WordPress\\AiClient\\Providers\\Http\\Traits\\WithHttpTransporterTrait',
		'WordPress\\AiClient\\Providers\\Http\\Traits\\WithRequestAuthenticationTrait',
	];

	/**
	 * Required WP AI Client base classes for WPMind OpenAI-compatible providers.
	 *
	 * @var list<string>
	 */
	private const REQUIRED_AI_CLIENT_CLASSES = [
		'WordPress\\AiClient\\Providers\\ProviderRegistry',
		'WordPress\\AiClient\\Providers\\Http\\DTO\\ApiKeyRequestAuthentication',
		'WordPress\\AiClient\\Providers\\ApiBasedImplementation\\AbstractApiProvider',
		'WordPress\\AiClient\\Providers\\OpenAiCompatibleImplementation\\AbstractOpenAiCompatibleModelMetadataDirectory',
		'WordPress\\AiClient\\Providers\\OpenAiCompatibleImplementation\\AbstractOpenAiCompatibleTextGenerationModel',
	];

	/**
	 * Check whether all WP AI Client base classes, interfaces, and traits required by
	 * WPMind's custom providers are present.
	 *
	 * Prevents PHP fatal errors when a WordPress 7.x archive truncates long
	 * `wp-includes/php-ai-client/` file paths (such as POSIX ustar 100-byte limits).
	 *
	 * @return bool
	 */
	public static function has_required_ai_client_classes(): bool {
		foreach ( self::REQUIRED_AI_CLIENT_INTERFACES as $interface_name ) {
			if ( ! interface_exists( $interface_name ) ) {
				return false;
			}
		}

		foreach ( self::REQUIRED_AI_CLIENT_TRAITS as $trait_name ) {
			if ( ! trait_exists( $trait_name ) ) {
				return false;
			}
		}

		foreach ( self::REQUIRED_AI_CLIENT_CLASSES as $class_name ) {
			if ( ! class_exists( $class_name ) ) {
				return false;
			}
		}

		return true;
	}

	public static function registerProviders( ProviderRegistry $registry, array $endpoints ): void {
		if ( ! self::has_required_ai_client_classes() ) {
			return;
		}

		/**
		 * 过滤 Provider 映射表，允许第三方注册自定义 Provider
		 *
		 * @since 3.7.0
		 * @param array<string, string> $map Provider ID => FQCN 映射
		 */
		$map = apply_filters( 'wpmind_provider_map', self::PROVIDER_MAP );

		foreach ( $map as $key => $provider_class ) {
			if ( ! class_exists( $provider_class ) ) {
				continue;
			}

			// All WPMind OpenAI-compatible providers resolve their actual baseUrl()
			// via EndpointRepository::resolve(), so custom_base_url endpoints stay
			// registered in AiClient::defaultRegistry() and WP 7.2 Connectors UI
			// can validate credentials without wiping keys.
			$resolved_ep = class_exists( '\WPMind\Provider\EndpointRepository' )
				? ( new \WPMind\Provider\EndpointRepository() )->get( (string) $key )
				: null;

			$registry->registerProvider( $provider_class );

			// Credential resolution (4-tier): wp-config > Multisite network locked > site/subsite > WP 7.x Connectors.
			$api_key = null !== $resolved_ep ? trim( $resolved_ep->api_key ) : '';
			if ( '' === $api_key ) {
				$api_key = \WPMind\Provider\WenpaiCloud::locked_api_key( (string) $key );
			}
			if ( '' === $api_key ) {
				$api_key = isset( $endpoints[ $key ]['api_key'] ) && is_string( $endpoints[ $key ]['api_key'] )
					? trim( $endpoints[ $key ]['api_key'] )
					: '';
			}
			if ( '' === $api_key ) {
				$api_key = \WPMind\Provider\ConnectorCredentials::key_for( (string) $key );
			}

			// Inject API key auth only when a key exists; otherwise Connectors UI
			// or env vars can still supply credentials later.
			if ( '' !== $api_key ) {
				$registry->setProviderRequestAuthentication(
					$provider_class,
					new ApiKeyRequestAuthentication( $api_key )
				);
			}
		}
	}

	public static function getSupportedProviderIds(): array {
		$map = apply_filters( 'wpmind_provider_map', self::PROVIDER_MAP );
		return array_keys( $map );
	}

	public static function getProviderClass( string $providerId ): ?string {
		$map = apply_filters( 'wpmind_provider_map', self::PROVIDER_MAP );
		return $map[ $providerId ] ?? null;
	}

	/**
	 * 获取 WP 7.0+ Connectors 注册所需的元数据
	 *
	 * @since 3.8.0
	 * @return array<string, array{name: string, description: string, credentials_url: string}>
	 */
	public static function getConnectorMeta(): array {
		return apply_filters(
			'wpmind_connector_meta',
			[
				'wenpai_cloud' => [
					'name'            => __( '文派心思 (Wenpai Cloud)', 'wpmind' ),
					'description'     => __( 'WPMind 托管算力网关（mind-api.wenpai.net），免维护多家第三方密钥。', 'wpmind' ),
					'credentials_url' => \WPMind\Provider\WenpaiCloud::CONNECT_URL,
				],
				'deepseek'     => [
					'name'            => 'DeepSeek',
					'description'     => __( '使用 DeepSeek 系列模型进行文本与推理生成。', 'wpmind' ),
					'credentials_url' => 'https://platform.deepseek.com/api_keys',
				],
				'qwen'         => [
					'name'            => __( '千问 (Qwen)', 'wpmind' ),
					'description'     => __( '使用阿里云通义千问系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://dashscope.console.aliyun.com/apiKey',
				],
				'zhipu'        => [
					'name'            => __( '智谱 AI (GLM)', 'wpmind' ),
					'description'     => __( '使用智谱 GLM 系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://open.bigmodel.cn/usercenter/apikeys',
				],
				'moonshot'     => [
					'name'            => __( 'Moonshot (月之暗面)', 'wpmind' ),
					'description'     => __( '使用 Moonshot Kimi 系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://platform.moonshot.cn/console/api-keys',
				],
				'doubao'       => [
					'name'            => __( '豆包 (Doubao)', 'wpmind' ),
					'description'     => __( '使用火山引擎豆包系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://console.volcengine.com/ark/region:ark+cn-beijing/apiKey',
				],
				'siliconflow'  => [
					'name'            => __( '硅基流动 (SiliconFlow)', 'wpmind' ),
					'description'     => __( '通过硅基流动模型平台调用开源与商业大模型。', 'wpmind' ),
					'credentials_url' => 'https://cloud.siliconflow.cn/account/ak',
				],
				'baidu'        => [
					'name'            => __( '百度文心 (ERNIE)', 'wpmind' ),
					'description'     => __( '使用百度千帆文心系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://console.bce.baidu.com/qianfan/ais/console/applicationConsole/application',
				],
				'minimax'      => [
					'name'            => 'MiniMax',
					'description'     => __( '使用 MiniMax 系列模型进行文本生成。', 'wpmind' ),
					'credentials_url' => 'https://platform.minimaxi.com/user-center/basic-information/interface-key',
				],
			]
		);
	}
}

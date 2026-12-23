<?php
/**
 * 文派心思官方算力（Wenpai Cloud）WP AI Client Provider。
 *
 * @package WPMind
 * @since 0.16.0
 */

declare(strict_types=1);

namespace WPMind\Providers;

use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\WenpaiCloud;
use WPMind\Providers\WenpaiCloud\WenpaiCloudModelMetadataDirectory;
use WPMind\Providers\WenpaiCloud\WenpaiCloudTextGenerationModel;

/**
 * Wenpai Cloud AI Provider（mind-api.wenpai.net/v1）。
 *
 * @since 0.16.0
 */
class WenpaiCloudProvider extends AbstractOpenAiCompatibleProvider {

	/**
	 * 实际 Base URL：优先经由 EndpointRepository 解析（默认 mind-api.wenpai.net/v1）。
	 *
	 * {@inheritDoc}
	 */
	protected static function baseUrl(): string {
		return EndpointRepository::resolve( static::providerId(), WenpaiCloud::DEFAULT_BASE_URL );
	}

	/**
	 * {@inheritDoc}
	 */
	public static function providerId(): string {
		return WenpaiCloud::PROVIDER_ID;
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function providerName(): string {
		return '文派心思 (Wenpai Cloud)';
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function credentialsUrl(): ?string {
		return WenpaiCloud::CONNECT_URL;
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function textGenerationModelClass(): string {
		return WenpaiCloudTextGenerationModel::class;
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function logoPath(): ?string {
		$plugin_dir = defined( 'WPMIND_PLUGIN_DIR' ) ? (string) constant( 'WPMIND_PLUGIN_DIR' ) : '';
		if ( '' === $plugin_dir ) {
			return null;
		}

		$svg = ProviderLogoPath::resolve( $plugin_dir . 'assets/images/providers/wenpai_cloud.svg' );
		if ( null !== $svg ) {
			return $svg;
		}

		return ProviderLogoPath::resolve( $plugin_dir . 'assets/images/wpmind-logo.webp' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new WenpaiCloudModelMetadataDirectory();
	}
}

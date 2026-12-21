<?php
/**
 * 文派心思官方算力模型元数据目录。
 *
 * @package WPMind
 * @since 0.16.0
 */

declare(strict_types=1);

namespace WPMind\Providers\WenpaiCloud;

use WPMind\Providers\AbstractOpenAiCompatibleModelMetadataDirectory;
use WPMind\Providers\WenpaiCloudProvider;

/**
 * Wenpai Cloud 模型元数据目录。
 *
 * @since 0.16.0
 */
class WenpaiCloudModelMetadataDirectory extends AbstractOpenAiCompatibleModelMetadataDirectory {

	/**
	 * {@inheritDoc}
	 */
	protected static function providerClass(): string {
		return WenpaiCloudProvider::class;
	}
}

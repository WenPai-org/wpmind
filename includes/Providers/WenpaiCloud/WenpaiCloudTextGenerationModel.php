<?php
/**
 * 文派心思官方算力文本生成模型。
 *
 * @package WPMind
 * @since 0.16.0
 */

declare(strict_types=1);

namespace WPMind\Providers\WenpaiCloud;

use WPMind\Providers\AbstractOpenAiCompatibleTextGenerationModel;
use WPMind\Providers\WenpaiCloudProvider;

/**
 * Wenpai Cloud 文本生成模型。
 *
 * @since 0.16.0
 */
class WenpaiCloudTextGenerationModel extends AbstractOpenAiCompatibleTextGenerationModel {

	/**
	 * {@inheritDoc}
	 */
	protected static function providerClass(): string {
		return WenpaiCloudProvider::class;
	}
}

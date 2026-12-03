<?php
/**
 * WPMind Public API core procedural functions.
 *
 * @package WPMind\API
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 检查 WPMind 是否可用
 *
 * @since 2.5.0
 * @return bool
 *
 * @example
 * if (wpmind_is_available()) {
 *     $result = wpmind_chat('Hello');
 * }
 */
if ( ! function_exists( 'wpmind_is_available' ) ) {
	function wpmind_is_available(): bool {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return false;
		}
		return \WPMind\API\PublicAPI::instance()->is_available();
	}
}

/**
 * 获取 WPMind 状态
 *
 * @since 2.5.0
 * @return array {
 *     @type bool   $available 是否可用
 *     @type string $provider  当前服务商
 *     @type string $model     当前模型
 *     @type array  $usage     用量统计
 * }
 *
 * @example
 * $status = wpmind_get_status();
 * echo $status['usage']['today'];
 */
if ( ! function_exists( 'wpmind_get_status' ) ) {
	function wpmind_get_status(): array {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return [
				'available' => false,
				'provider'  => '',
				'model'     => '',
				'usage'     => [
					'today' => 0,
					'month' => 0,
					'limit' => 0,
				],
			];
		}
		return \WPMind\API\PublicAPI::instance()->get_status();
	}
}


/**
 * 获取精确缓存统计
 *
 * @since 4.0.0
 * @return array
 */
if ( ! function_exists( 'wpmind_get_cache_stats' ) ) {
	function wpmind_get_cache_stats(): array {
		if ( ! class_exists( 'WPMind\API\PublicAPI' ) ) {
			return [
				'enabled'     => false,
				'hits'        => 0,
				'misses'      => 0,
				'writes'      => 0,
				'hit_rate'    => 0,
				'entries'     => 0,
				'max_entries' => 0,
			];
		}

		return \WPMind\API\PublicAPI::instance()->get_exact_cache_stats();
	}
}

/**
 * AI 对话
 *
 * @since 2.5.0
 * @param array|string $messages 消息数组或简单 Prompt 字符串
 * @param array        $options {
 *     可选参数
 *     @type string $context     上下文标识，用于 Hook 区分场景
 *     @type string $system      系统提示词（简单模式）
 *     @type int    $max_tokens  最大 token 数，默认 1000
 *     @type float  $temperature 温度 (0-1)，默认 0.7
 *     @type string $model       模型，默认 'auto'
 *     @type string $provider    服务商，默认 'auto'
 *     @type bool   $json_mode   JSON 模式，默认 false
 *     @type int    $cache_ttl   缓存秒数，默认 0（不缓存）
 * }
 * @return array|WP_Error {
 *     成功时返回数组
 *     @type string $content  AI 生成的内容
 *     @type string $provider 使用的服务商
 *     @type string $model    使用的模型
 *     @type array  $usage    Token 用量
 * }
 *
 * @example 简单模式
 * $result = wpmind_chat('写一首关于春天的诗');
 * echo $result['content'];
 *
 * @example 多轮对话
 * $result = wpmind_chat([
 *     ['role' => 'system', 'content' => '你是一个 SEO 专家'],
 *     ['role' => 'user', 'content' => '为这篇文章生成标题：...'],
 * ], [
 *     'context' => 'seo_generation',
 * ]);
 */
if ( ! function_exists( 'wpmind_chat' ) ) {
	function wpmind_chat( $messages, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error(
				'wpmind_not_available',
				__( 'WPMind 插件未激活', 'wpmind' )
			);
		}
		return \WPMind\API\PublicAPI::instance()->chat( $messages, $options );
	}
}

/**
 * 翻译文本
 *
 * @since 2.5.0
 * @param string $text    要翻译的文本
 * @param string $from    源语言代码 (auto/zh/en/ja...)，默认 'auto'
 * @param string $to      目标语言代码，默认 'en'
 * @param array  $options {
 *     可选参数
 *     @type string $context   上下文标识，默认 'translation'
 *     @type string $format    输出格式 (text/slug)，默认 'text'
 *     @type string $hint      翻译提示
 *     @type int    $cache_ttl 缓存秒数，默认 86400（1天）
 * }
 * @return string|WP_Error 翻译结果或错误
 *
 * @example 普通翻译
 * $english = wpmind_translate('你好世界', 'zh', 'en');
 * // 返回: "Hello World"
 *
 * @example Slug 格式
 * $slug = wpmind_translate('WordPress 性能优化', 'zh', 'en', [
 *     'format' => 'slug',
 * ]);
 * // 返回: "wordpress-performance-optimization"
 */
if ( ! function_exists( 'wpmind_translate' ) ) {
	function wpmind_translate( string $text, string $from = 'auto', string $to = 'en', array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error(
				'wpmind_not_available',
				__( 'WPMind 插件未激活', 'wpmind' )
			);
		}
		return \WPMind\API\PublicAPI::instance()->translate( $text, $from, $to, $options );
	}
}

/**
 * 将中文转换为语义化拼音
 *
 * 与普通拼音不同，语义化拼音按词语分隔而非按字分隔。
 * 例如 "你好世界" 会转换为 "nihao-shijie" 而不是 "ni-hao-shi-jie"。
 *
 * @since 2.5.0
 * @param string $text    要转换的中文文本
 * @param array  $options {
 *     可选参数
 *     @type string $context   上下文标识，默认 'pinyin_conversion'
 *     @type int    $cache_ttl 缓存时间（秒），默认 604800（7天）
 * }
 * @return string|WP_Error 成功返回拼音字符串，失败返回 WP_Error
 *
 * @example
 * $pinyin = wpmind_pinyin('你好世界');
 * // 返回: "nihao-shijie"
 *
 * @example
 * $pinyin = wpmind_pinyin('WordPress性能优化指南');
 * // 返回: "WordPress-xingneng-youhua-zhinan"
 */
if ( ! function_exists( 'wpmind_pinyin' ) ) {
	function wpmind_pinyin( string $text, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error(
				'wpmind_not_available',
				__( 'WPMind 插件未激活', 'wpmind' )
			);
		}

		// 设置 format 为 pinyin
		$options = wp_parse_args(
			$options,
			[
				'context'   => 'pinyin_conversion',
				'format'    => 'pinyin',
				'cache_ttl' => 604800, // 7 天
			]
		);

		// 调用 translate 方法，但 format=pinyin 会触发拼音转换逻辑
		return \WPMind\API\PublicAPI::instance()->translate( $text, 'zh', 'zh', $options );
	}
}

/**
 * 生成图像
 *
 * @since 2.5.0
 * @param string $prompt  图像描述
 * @param array  $options {
 *     可选参数
 *     @type string $context       上下文标识
 *     @type string $size          尺寸，默认 '1024x1024'
 *     @type string $quality       质量 (standard/hd)，默认 'standard'
 *     @type string $style         风格 (natural/vivid)，默认 'natural'
 *     @type string $provider      服务商，默认 'auto'
 *     @type string $return_format 返回格式 (url/attachment_id)，默认 'url'
 * }
 * @return array|WP_Error {
 *     成功时返回数组
 *     @type string $url            图像 URL
 *     @type string $provider       使用的服务商
 *     @type string $revised_prompt 修改后的提示词（部分服务商）
 * }
 *
 * @example
 * $image = wpmind_generate_image('一只可爱的熊猫在竹林中', [
 *     'size' => '1024x1024',
 * ]);
 * echo '<img src="' . $image['url'] . '">';
 */
if ( ! function_exists( 'wpmind_generate_image' ) ) {
	function wpmind_generate_image( string $prompt, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error(
				'wpmind_not_available',
				__( 'WPMind 插件未激活', 'wpmind' )
			);
		}
		return \WPMind\API\PublicAPI::instance()->generate_image( $prompt, $options );
	}
}

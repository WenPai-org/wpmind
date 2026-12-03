<?php
/**
 * WPMind Public API multimodal and extended procedural functions.
 *
 * @package WPMind\API
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AI 图像理解（Vision）
 *
 * 利用多模态 chat 能力分析图片内容。
 *
 * @since 4.3.0
 * @param string $image_url 图片 URL 或 base64 data URI
 * @param string $prompt    提示词，描述需要对图片做什么
 * @param array  $options {
 *     可选参数
 *     @type string $system      系统提示词
 *     @type int    $max_tokens  最大 token 数，默认 300
 *     @type float  $temperature 温度，默认 0.3
 *     @type string $provider    服务商，默认 'auto'（自动选择支持 vision 的）
 *     @type string $language    语言，默认根据 locale 自动判断
 *     @type string $context     上下文标识
 * }
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_vision(
 *     'https://example.com/photo.jpg',
 *     '为这张图片生成简洁的 alt text'
 * );
 * echo $result['content'];
 */
if ( ! function_exists( 'wpmind_vision' ) ) {
	function wpmind_vision( string $image_url, string $prompt = '', array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error(
				'wpmind_not_available',
				__( 'WPMind 插件未激活', 'wpmind' )
			);
		}
		return \WPMind\API\PublicAPI::instance()->vision( $image_url, $prompt, $options );
	}
}

// ============================================
// v2.6.0 增强 API 全局函数
// ============================================

/**
 * 流式输出
 *
 * @since 2.6.0
 * @param array|string $messages 消息
 * @param callable     $callback 回调函数，每收到一个 chunk 调用一次
 * @param array        $options  选项
 * @return bool|WP_Error
 *
 * @example
 * wpmind_stream('写一个故事', function($chunk, $json) {
 *     echo $chunk;
 *     flush();
 * });
 */
if ( ! function_exists( 'wpmind_stream' ) ) {
	function wpmind_stream( $messages, callable $callback, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->stream( $messages, $callback, $options );
	}
}

/**
 * 结构化输出（JSON Schema）
 *
 * @since 2.6.0
 * @param array|string $messages 消息
 * @param array        $schema   JSON Schema 定义
 * @param array        $options  选项
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_structured('提取这段文本的关键信息：...', [
 *     'type' => 'object',
 *     'required' => ['title', 'date', 'summary'],
 *     'properties' => [
 *         'title'   => ['type' => 'string'],
 *         'date'    => ['type' => 'string'],
 *         'summary' => ['type' => 'string'],
 *     ],
 * ]);
 * // 返回: ['data' => ['title' => '...', 'date' => '...', 'summary' => '...'], ...]
 */
if ( ! function_exists( 'wpmind_structured' ) ) {
	function wpmind_structured( $messages, array $schema, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->structured( $messages, $schema, $options );
	}
}

/**
 * 批量处理
 *
 * @since 2.6.0
 * @param array  $items          要处理的项目数组
 * @param string $prompt_template Prompt 模板，{{item}} 为占位符
 * @param array  $options         选项
 * @return array|WP_Error
 *
 * @example
 * $titles = ['标题1', '标题2', '标题3'];
 * $result = wpmind_batch($titles, '将这个标题翻译成英文：{{item}}');
 * // 返回: ['results' => [...], 'total_items' => 3, ...]
 */
if ( ! function_exists( 'wpmind_batch' ) ) {
	function wpmind_batch( array $items, string $prompt_template, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->batch( $items, $prompt_template, $options );
	}
}

/**
 * 文本嵌入向量
 *
 * @since 2.6.0
 * @param string|array $texts   要嵌入的文本
 * @param array        $options 选项
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_embed('WordPress 是一个开源 CMS');
 * // 返回: ['embeddings' => [[0.123, 0.456, ...]], 'dimensions' => 1536, ...]
 */
if ( ! function_exists( 'wpmind_embed' ) ) {
	function wpmind_embed( $texts, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->embed( $texts, $options );
	}
}

/**
 * 估算 Token 数量
 *
 * @since 2.6.0
 * @param string|array $content 文本或消息数组
 * @return int 估算的 token 数量
 *
 * @example
 * $tokens = wpmind_count_tokens('这是一段中文文本');
 * // 返回: 约 8
 */
if ( ! function_exists( 'wpmind_count_tokens' ) ) {
	function wpmind_count_tokens( $content ): int {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			// 简易估算
			$text = is_array( $content ) ? json_encode( $content ) : $content;
			return max( 1, (int) ( mb_strlen( $text ) / 3 ) );
		}
		return \WPMind\API\PublicAPI::instance()->count_tokens( $content );
	}
}

// ============================================
// v2.7.0 专用 API 全局函数
// ============================================

/**
 * 文本摘要
 *
 * @since 2.7.0
 * @param string $text    要摘要的文本
 * @param array  $options 选项
 * @return string|WP_Error
 *
 * @example
 * $summary = wpmind_summarize('这是一篇很长的文章...', [
 *     'style' => 'bullet',  // paragraph/bullet/title
 *     'max_length' => 100,
 * ]);
 */
if ( ! function_exists( 'wpmind_summarize' ) ) {
	function wpmind_summarize( string $text, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->summarize( $text, $options );
	}
}

/**
 * 内容审核
 *
 * @since 2.7.0
 * @param string $content 要审核的内容
 * @param array  $options 选项
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_moderate('用户提交的评论...');
 * if (!$result['safe']) {
 *     // 内容不安全
 * }
 */
if ( ! function_exists( 'wpmind_moderate' ) ) {
	function wpmind_moderate( string $content, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->moderate( $content, $options );
	}
}

/**
 * 音频转录（语音转文字）
 *
 * @since 2.7.0
 * @param string $audio_file 音频文件路径或 URL
 * @param array  $options    选项
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_transcribe('/path/to/audio.mp3');
 * echo $result['text'];
 */
if ( ! function_exists( 'wpmind_transcribe' ) ) {
	function wpmind_transcribe( string $audio_file, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->transcribe( $audio_file, $options );
	}
}

/**
 * 文本转语音
 *
 * @since 2.7.0
 * @param string $text    要转换的文本
 * @param array  $options 选项
 * @return array|WP_Error
 *
 * @example
 * $result = wpmind_speech('欢迎使用 WordPress', [
 *     'voice' => 'nova',
 * ]);
 * echo $result['url']; // 音频 URL
 */
if ( ! function_exists( 'wpmind_speech' ) ) {
	function wpmind_speech( string $text, array $options = [] ) {
		if ( ! class_exists( 'WPMind\\API\\PublicAPI' ) ) {
			return new WP_Error( 'wpmind_not_available', __( 'WPMind 插件未激活', 'wpmind' ) );
		}
		return \WPMind\API\PublicAPI::instance()->speech( $text, $options );
	}
}

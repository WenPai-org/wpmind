<?php
/**
 * Meta Generator
 *
 * Core logic for auto-generating post metadata via AI:
 * excerpt, tags, category, FAQ Schema, SEO description.
 *
 * @package WPMind\Modules\AutoMeta
 * @since 1.0.0
 */

declare(strict_types=1);

namespace WPMind\Modules\AutoMeta;

use WP_Post;
use WP_Error;
use WPMind\API\PublicAPI;

/**
 * Class MetaGenerator
 *
 * Handles hook registration, trigger logic, content extraction,
 * AI generation, and metadata persistence.
 */
final class MetaGenerator {

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks(): void {
		// First publish trigger.
		add_action( 'transition_post_status', [ $this, 'on_publish' ], 20, 3 );

		// Content update trigger.
		add_action( 'post_updated', [ $this, 'on_update' ], 20, 3 );

		// WP-Cron async handler.
		add_action( 'wpmind_generate_auto_meta', [ $this, 'process_single' ] );

		// FAQ Schema injection into GEO module.
		add_filter( 'wpmind_article_schema', [ $this, 'inject_faq_schema' ], 15, 2 );

		// Output meta description when no third-party SEO plugin manages it.
		add_action( 'wp_head', [ $this, 'output_meta_description' ], 5 );

		// Slim SEO fallback integration.
		add_filter( 'slim_seo_meta_description', [ $this, 'filter_slim_seo_description' ], 10, 2 );
	}

	/**
	 * Handle first-time publish.
	 *
	 * @param string  $new  New post status.
	 * @param string  $old  Old post status.
	 * @param WP_Post $post Post object.
	 */
	public function on_publish( string $new, string $old, WP_Post $post ): void {
		if ( $new !== 'publish' ) {
			return;
		}
		if ( $old === 'publish' ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->get_supported_types(), true ) ) {
			return;
		}
		if ( ! PublicAPI::instance()->is_available() ) {
			return;
		}
		if ( wp_next_scheduled( 'wpmind_generate_auto_meta', [ $post->ID ] ) ) {
			return;
		}

		wp_schedule_single_event( time() + 30, 'wpmind_generate_auto_meta', [ $post->ID ] );
	}

	/**
	 * Handle content updates on published posts.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after update.
	 * @param WP_Post $before  Post before update.
	 */
	public function on_update( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( $after->post_status !== 'publish' ) {
			return;
		}
		if ( ! in_array( $after->post_type, $this->get_supported_types(), true ) ) {
			return;
		}
		if ( ! PublicAPI::instance()->is_available() ) {
			return;
		}
		$old_hash = get_post_meta( $post_id, '_wpmind_auto_meta_hash', true );
		$new_hash = md5( $after->post_title . $after->post_content );
		if ( $old_hash === $new_hash ) {
			return;
		}
		// Only regenerate if metadata was auto-generated, or if initial generation failed (source empty).
		$source = get_post_meta( $post_id, '_wpmind_auto_meta_source', true );
		if ( $source !== 'auto' && $source !== '' ) {
			return;
		}
		if ( wp_next_scheduled( 'wpmind_generate_auto_meta', [ $post_id ] ) ) {
			return;
		}

		wp_schedule_single_event( time() + 30, 'wpmind_generate_auto_meta', [ $post_id ] );
	}

	/**
	 * Check whether WooCommerce product support is active.
	 *
	 * @return bool
	 */
	public static function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) || ( function_exists( 'post_type_exists' ) && post_type_exists( 'product' ) );
	}

	/**
	 * Resolve the tag taxonomy slug for a given post type.
	 *
	 * Maps WooCommerce `product` posts to `product_tag` when WooCommerce is active;
	 * defaults to `post_tag` with zero overhead otherwise.
	 *
	 * @param string $post_type Post type slug.
	 * @return string Taxonomy slug.
	 */
	public function resolve_tag_taxonomy( string $post_type ): string {
		if ( 'product' === $post_type && self::is_woocommerce_active() ) {
			return 'product_tag';
		}

		return 'post_tag';
	}

	/**
	 * Resolve the category taxonomy slug for a given post type.
	 *
	 * Maps WooCommerce `product` posts to `product_cat` when WooCommerce is active;
	 * defaults to `category` with zero overhead otherwise.
	 *
	 * @param string $post_type Post type slug.
	 * @return string Taxonomy slug.
	 */
	public function resolve_category_taxonomy( string $post_type ): string {
		if ( 'product' === $post_type && self::is_woocommerce_active() ) {
			return 'product_cat';
		}

		return 'category';
	}

	/**
	 * Preview WooCommerce product copy (short description, SEO description, suggested tags)
	 * without mutating the product post, meta, or terms.
	 *
	 * @param int $product_id WooCommerce product post ID.
	 * @return array{product_id:int,short_description:string,seo_description:string,suggested_tags:list<string>}|WP_Error
	 */
	public function preview_product_copy( int $product_id ) {
		if ( ! self::is_woocommerce_active() ) {
			return new WP_Error( 'wpmind_product_copy_wc_inactive', __( 'WooCommerce 未启用，无法预览商品文案', 'wpmind' ) );
		}

		$post = get_post( $product_id );
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type ) {
			return new WP_Error( 'wpmind_product_copy_bad_product', __( '商品不存在或类型不是 product', 'wpmind' ) );
		}
		if ( ! in_array( $post->post_status, [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
			return new WP_Error( 'wpmind_product_copy_bad_status', __( '商品状态不可用于文案预览', 'wpmind' ) );
		}

		$mocked = apply_filters( 'wpmind_product_copy_proposed_override', null, $product_id );
		if ( is_array( $mocked ) ) {
			return $this->normalize_product_copy_payload( $product_id, $mocked );
		}
		if ( is_wp_error( $mocked ) ) {
			return $mocked;
		}

		$meta_mocked = apply_filters( 'wpmind_meta_proposed_override', null, $product_id );
		if ( is_array( $meta_mocked ) ) {
			return $this->normalize_product_copy_payload( $product_id, $meta_mocked );
		}
		if ( is_wp_error( $meta_mocked ) ) {
			return $meta_mocked;
		}

		$content = $this->extract_content( $post );
		$result  = $this->generate_all_meta( $post, $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		return $this->normalize_product_copy_payload( $product_id, $data );
	}

	/**
	 * Normalize product copy preview payload without mutating any state.
	 *
	 * @param int                 $product_id Product post ID.
	 * @param array<string,mixed> $data       Raw preview data.
	 * @return array{product_id:int,short_description:string,seo_description:string,suggested_tags:list<string>}
	 */
	private function normalize_product_copy_payload( int $product_id, array $data ): array {
		$raw_tags       = $data['suggested_tags'] ?? $data['tags'] ?? [];
		$suggested_tags = [];
		if ( is_array( $raw_tags ) ) {
			foreach ( $raw_tags as $tag ) {
				$clean = sanitize_text_field( (string) $tag );
				if ( '' !== $clean ) {
					$suggested_tags[] = $clean;
				}
			}
		}

		$short_desc = $data['short_description'] ?? $data['excerpt'] ?? '';

		return [
			'product_id'        => $product_id,
			'short_description' => sanitize_text_field( (string) $short_desc ),
			'seo_description'   => sanitize_text_field( (string) ( $data['seo_description'] ?? '' ) ),
			'suggested_tags'    => $suggested_tags,
		];
	}

	/**
	 * Preview metadata for a post without writing anything.
	 *
	 * Aligns with process_single preflight; never calls save_meta, lock, stats, or actions.
	 *
	 * @param int $post_id Post ID.
	 * @return array{excerpt?:string,seo_description?:string,tags?:list<string>,category?:string,faq?:list<array<string,string>>}|\WP_Error
	 */
	public function preview_meta( int $post_id ) {
		$mocked = apply_filters( 'wpmind_meta_proposed_override', null, $post_id );
		if ( is_array( $mocked ) ) {
			return $this->normalize_preview_payload( $mocked );
		}
		if ( is_wp_error( $mocked ) ) {
			return $mocked;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new WP_Error( 'wpmind_meta_preview_bad_post', __( '文章不可用或不在已发布状态', 'wpmind' ) );
		}
		if ( ! in_array( $post->post_type, $this->get_supported_types(), true ) ) {
			return new WP_Error( 'wpmind_meta_preview_bad_type', __( '文章类型不在 Auto Meta 支持范围内', 'wpmind' ) );
		}
		if ( ! $this->has_enabled_features() ) {
			return new WP_Error( 'wpmind_meta_preview_disabled', __( '未启用任何 Auto Meta 功能', 'wpmind' ) );
		}

		$content = $this->extract_content( $post );
		$result  = $this->generate_all_meta( $post, $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$data = is_array( $result['data'] ?? null ) ? $result['data'] : [];
		return $this->normalize_preview_payload( $data );
	}

	/**
	 * Normalize preview payload shape.
	 *
	 * @param array<string,mixed> $data Raw structured data.
	 * @return array{excerpt:string,seo_description:string,tags:list<string>,category:string,faq:list<array<string,string>>}
	 */
	private function normalize_preview_payload( array $data ): array {
		$tags = [];
		if ( ! empty( $data['tags'] ) && is_array( $data['tags'] ) ) {
			foreach ( $data['tags'] as $tag ) {
				$tags[] = sanitize_text_field( (string) $tag );
			}
		}

		$faq = [];
		if ( ! empty( $data['faq'] ) && is_array( $data['faq'] ) ) {
			foreach ( $data['faq'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$faq[] = [
					'question' => sanitize_text_field( (string) ( $item['question'] ?? '' ) ),
					'answer'   => sanitize_text_field( (string) ( $item['answer'] ?? '' ) ),
				];
			}
		}

		return [
			'excerpt'         => sanitize_text_field( (string) ( $data['excerpt'] ?? '' ) ),
			'seo_description' => sanitize_text_field( (string) ( $data['seo_description'] ?? '' ) ),
			'tags'            => $tags,
			'category'        => sanitize_text_field( (string) ( $data['category'] ?? '' ) ),
			'faq'             => $faq,
		];
	}

	/**
	 * Process a single post: generate and save all metadata.
	 *
	 * @param int $post_id Post ID.
	 */
	public function process_single( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		// Preflight: skip AI call if no features are enabled or no AI provider is available.
		if ( ! $this->has_enabled_features() ) {
			return;
		}
		if ( ! PublicAPI::instance()->is_available() ) {
			return;
		}

		$lock_key = '_wpmind_auto_meta_lock';
		if ( get_post_meta( $post_id, $lock_key, true ) === '1' ) {
			return;
		}
		update_post_meta( $post_id, $lock_key, '1' );

		try {
			$content = $this->extract_content( $post );
			$result  = $this->generate_all_meta( $post, $content );
			if ( ! is_wp_error( $result ) ) {
				$this->save_meta( $post_id, $result );
			}
		} finally {
			delete_post_meta( $post_id, $lock_key );
		}
	}

	/**
	 * Extract clean text content from a post.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Plain text content.
	 */
	private function extract_content( WP_Post $post ): string {
		$content = $post->post_content;
		if ( has_blocks( $content ) ) {
			$content = do_blocks( $content );
		}
		$content = strip_shortcodes( $content );
		$content = wp_strip_all_tags( $content );
		$content = (string) preg_replace( '/\s+/', ' ', $content );
		if ( mb_strlen( $content ) > 3000 ) {
			$content = mb_substr( $content, 0, 3000 ) . '...';
		}
		return trim( $content );
	}

	/**
	 * Generate all metadata via a single structured API call.
	 *
	 * @param WP_Post $post    Post object.
	 * @param string  $content Extracted plain text.
	 * @return array|WP_Error Structured result or error.
	 */
	private function generate_all_meta( WP_Post $post, string $content ): array|WP_Error {
		$is_product   = 'product' === $post->post_type && self::is_woocommerce_active();
		$cat_taxonomy = $this->resolve_category_taxonomy( $post->post_type );

		if ( 'category' === $cat_taxonomy ) {
			$categories = get_categories(
				[
					'hide_empty' => false,
					'fields'     => 'names',
				]
			);
		} else {
			$terms      = get_terms(
				[
					'taxonomy'   => $cat_taxonomy,
					'hide_empty' => false,
					'fields'     => 'names',
					'number'     => 30,
				]
			);
			$categories = is_array( $terms ) ? $terms : [];
		}
		$cat_list = implode( '、', array_slice( $categories, 0, 30 ) );

		$locale = get_locale();
		$lang   = str_starts_with( $locale, 'zh' ) ? '中文' : 'English';

		if ( $is_product ) {
			$prompt  = "分析以下 WooCommerce 商品信息，用{$lang}生成电商元数据。\n\n";
			$prompt .= "商品名称：{$post->post_title}\n\n";
			$prompt .= "商品详情：{$content}\n\n";
			if ( '' !== $cat_list ) {
				$prompt .= "已有商品分类：{$cat_list}\n\n";
			}
			$prompt .= "要求：\n";
			$prompt .= "- excerpt: 50-120字精炼商品简短描述（post_excerpt），突出核心卖点与适用场景\n";
			$prompt .= "- seo_description: 120-160字符商品 SEO 描述\n";
			$prompt .= "- tags: 3-5个商品关键词标签\n";
			$prompt .= "- category: 从已有商品分类中选择最匹配的1个（必须是已有分类，若无则返回空字符串）\n";
			$prompt .= "- faq: 3个买家常见选购问题及简短回答\n";
		} else {
			$prompt  = "分析以下文章，用{$lang}生成元数据。\n\n";
			$prompt .= "标题：{$post->post_title}\n\n";
			$prompt .= "内容：{$content}\n\n";
			$prompt .= "已有分类：{$cat_list}\n\n";
			$prompt .= "要求：\n";
			$prompt .= "- excerpt: 100-150字摘要\n";
			$prompt .= "- seo_description: 120-160字符 SEO 描述\n";
			$prompt .= "- tags: 3-5个关键词标签\n";
			$prompt .= "- category: 从已有分类中选择最匹配的1个（必须是已有分类）\n";
			$prompt .= "- faq: 3个常见问题及简短回答\n";
		}

		$schema = [
			'type'       => 'object',
			'required'   => [ 'excerpt', 'seo_description', 'tags', 'category', 'faq' ],
			'properties' => [
				'excerpt'         => [ 'type' => 'string' ],
				'seo_description' => [ 'type' => 'string' ],
				'tags'            => [
					'type'  => 'array',
					'items' => [ 'type' => 'string' ],
				],
				'category'        => [ 'type' => 'string' ],
				'faq'             => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'question' => [ 'type' => 'string' ],
							'answer'   => [ 'type' => 'string' ],
						],
					],
				],
			],
		];

		/** @var string $prompt */
		$prompt = apply_filters( 'wpmind_auto_meta_prompt', $prompt, $post );

		return wpmind_structured(
			$prompt,
			$schema,
			[
				'context'     => 'auto_meta',
				'max_tokens'  => 800,
				'temperature' => 0.3,
			]
		);
	}

	/**
	 * Save generated metadata to the post.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $result  Structured API result.
	 */
	private function save_meta( int $post_id, array $result ): void {
		$data = $result['data'];
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		// 1. Excerpt / WooCommerce product short description (only when empty).
		if ( get_option( 'wpmind_auto_meta_excerpt', '1' ) === '1'
			&& empty( $post->post_excerpt )
			&& ! empty( $data['excerpt'] )
		) {
			remove_action( 'post_updated', [ $this, 'on_update' ], 20 );
			wp_update_post(
				[
					'ID'           => $post_id,
					'post_excerpt' => sanitize_text_field( (string) $data['excerpt'] ),
				]
			);
			add_action( 'post_updated', [ $this, 'on_update' ], 20, 3 );
		}

		// 2. Tags (only when no tags exist; product -> product_tag, others -> post_tag).
		$tag_taxonomy = $this->resolve_tag_taxonomy( $post->post_type );
		if ( get_option( 'wpmind_auto_meta_tags', '1' ) === '1'
			&& ! empty( $data['tags'] )
			&& is_array( $data['tags'] )
			&& is_object_in_taxonomy( $post->post_type, $tag_taxonomy )
		) {
			if ( 'post_tag' === $tag_taxonomy ) {
				$existing = wp_get_post_tags( $post_id, [ 'fields' => 'names' ] );
				if ( empty( $existing ) ) {
					$tags = array_map( 'sanitize_text_field', $data['tags'] );
					wp_set_post_tags( $post_id, $tags, true );
				}
			} else {
				$existing = wp_get_object_terms( $post_id, $tag_taxonomy, [ 'fields' => 'names' ] );
				if ( ! is_wp_error( $existing ) && empty( $existing ) ) {
					$tags = array_map( 'sanitize_text_field', $data['tags'] );
					wp_set_object_terms( $post_id, $tags, $tag_taxonomy, true );
				}
			}
		}

		// 3. Category (only when unassigned or only default category; product -> product_cat, others -> category).
		$cat_taxonomy = $this->resolve_category_taxonomy( $post->post_type );
		if ( get_option( 'wpmind_auto_meta_category', '0' ) === '1'
			&& ! empty( $data['category'] )
			&& is_object_in_taxonomy( $post->post_type, $cat_taxonomy )
		) {
			if ( 'category' === $cat_taxonomy ) {
				$current_cats = wp_get_post_categories( $post_id );
				$default_cat  = (int) get_option( 'default_category' );
				if ( count( $current_cats ) === 1 && $current_cats[0] === $default_cat ) {
					$cat = get_cat_ID( sanitize_text_field( (string) $data['category'] ) );
					if ( $cat > 0 ) {
						wp_set_post_categories( $post_id, [ $cat ] );
					}
				}
			} else {
				$current_terms = wp_get_object_terms( $post_id, $cat_taxonomy, [ 'fields' => 'ids' ] );
				$default_term  = (int) get_option( 'default_product_cat', 0 );
				$is_unassigned = is_array( $current_terms )
					&& ( empty( $current_terms ) || ( 1 === count( $current_terms ) && (int) $current_terms[0] === $default_term ) );
				if ( $is_unassigned ) {
					$matched = get_term_by( 'name', sanitize_text_field( (string) $data['category'] ), $cat_taxonomy );
					if ( $matched instanceof \WP_Term ) {
						wp_set_object_terms( $post_id, [ (int) $matched->term_id ], $cat_taxonomy );
					}
				}
			}
		}

		// 4. FAQ Schema.
		if ( get_option( 'wpmind_auto_meta_faq', '1' ) === '1' && ! empty( $data['faq'] ) ) {
			update_post_meta( $post_id, '_wpmind_faq_schema', wp_json_encode( $data['faq'] ) );
		}

		// 5. SEO description.
		if ( get_option( 'wpmind_auto_meta_seo_desc', '1' ) === '1' && ! empty( $data['seo_description'] ) ) {
			update_post_meta( $post_id, '_wpmind_seo_description', sanitize_text_field( $data['seo_description'] ) );
		}

		// 6. Tracking metadata.
		update_post_meta( $post_id, '_wpmind_auto_meta_source', 'auto' );
		update_post_meta( $post_id, '_wpmind_auto_meta_hash', md5( $post->post_title . $post->post_content ) );
		update_post_meta( $post_id, '_wpmind_auto_meta_generated_at', current_time( 'mysql' ) );

		// 7. Statistics.
		do_action( 'wpmind_auto_meta_generated', $post_id, $data );
		$this->increment_stat( 'generated' );
	}

	/**
	 * Inject FAQ Schema into GEO article schema.
	 *
	 * @param array   $schema Existing schema data.
	 * @param WP_Post $post   Post object.
	 * @return array Modified schema.
	 */
	public function inject_faq_schema( array $schema, WP_Post $post ): array {
		if ( get_option( 'wpmind_auto_meta_faq', '1' ) !== '1' ) {
			return $schema;
		}

		$faq_json = get_post_meta( $post->ID, '_wpmind_faq_schema', true );
		if ( empty( $faq_json ) ) {
			return $schema;
		}

		$faq_items = json_decode( $faq_json, true );
		if ( ! is_array( $faq_items ) || empty( $faq_items ) ) {
			return $schema;
		}

		$faq_entities = [];
		foreach ( $faq_items as $item ) {
			if ( empty( $item['question'] ) || empty( $item['answer'] ) ) {
				continue;
			}
			$faq_entities[] = [
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $item['answer'],
				],
			];
		}

		if ( ! empty( $faq_entities ) ) {
			$schema['mainEntity'] = $faq_entities;
		}

		return $schema;
	}

	/**
	 * Output <meta name="description"> in wp_head when no third-party SEO plugin is active.
	 */
	public function output_meta_description(): void {
		if ( get_option( 'wpmind_auto_meta_seo_desc', '1' ) !== '1' ) {
			return;
		}
		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return;
		}
		if ( $this->has_third_party_seo_plugin() ) {
			return;
		}

		$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $post_id <= 0 ) {
			return;
		}

		$description = trim( (string) get_post_meta( $post_id, '_wpmind_seo_description', true ) );
		if ( '' === $description ) {
			return;
		}

		echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
	}

	/**
	 * Provide _wpmind_seo_description as a fallback for Slim SEO when Slim SEO has no custom description.
	 *
	 * @param mixed $description Existing Slim SEO meta description.
	 * @param int   $post_id     Optional post ID passed by Slim SEO.
	 * @return mixed Fallback description or original value.
	 */
	public function filter_slim_seo_description( $description, int $post_id = 0 ) {
		if ( get_option( 'wpmind_auto_meta_seo_desc', '1' ) !== '1' ) {
			return $description;
		}
		if ( is_string( $description ) && '' !== trim( $description ) ) {
			return $description;
		}

		if ( $post_id <= 0 && function_exists( 'get_queried_object_id' ) ) {
			$post_id = (int) get_queried_object_id();
		}
		if ( $post_id <= 0 ) {
			return $description;
		}

		$fallback = trim( (string) get_post_meta( $post_id, '_wpmind_seo_description', true ) );
		return '' !== $fallback ? $fallback : $description;
	}

	/**
	 * Detect whether a third-party SEO plugin is active to avoid duplicate meta description tags.
	 *
	 * @return bool True if a third-party SEO plugin is detected.
	 */
	private function has_third_party_seo_plugin(): bool {
		$detected = defined( 'WPSEO_VERSION' )
			|| defined( 'RANK_MATH_VERSION' )
			|| defined( 'AIOSEO_VERSION' )
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' )
			|| defined( 'SLIM_SEO_VER' )
			|| defined( 'SEOPRESS_VERSION' )
			|| class_exists( 'SlimSEO\\Plugin', false );

		if ( ! $detected ) {
			if ( ! function_exists( 'is_plugin_active' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( function_exists( 'is_plugin_active' ) ) {
				$seo_plugins = [
					'wordpress-seo/wp-seo.php',
					'seo-by-rank-math/rank-math.php',
					'all-in-one-seo-pack/all_in_one_seo_pack.php',
					'the-seo-framework/autodescription.php',
					'squirrly-seo/squirrly.php',
					'slim-seo/slim-seo.php',
					'wp-seopress/seopress.php',
				];
				foreach ( $seo_plugins as $plugin ) {
					if ( is_plugin_active( $plugin ) ) {
						$detected = true;
						break;
					}
				}
			}
		}

		return (bool) apply_filters( 'wpmind_auto_meta_has_seo_plugin', $detected );
	}

	/**
	 * Check if at least one auto-meta feature is enabled.
	 *
	 * @return bool True if any feature toggle is on.
	 */
	private function has_enabled_features(): bool {
		return get_option( 'wpmind_auto_meta_excerpt', '1' ) === '1'
			|| get_option( 'wpmind_auto_meta_tags', '1' ) === '1'
			|| get_option( 'wpmind_auto_meta_category', '0' ) === '1'
			|| get_option( 'wpmind_auto_meta_faq', '1' ) === '1'
			|| get_option( 'wpmind_auto_meta_seo_desc', '1' ) === '1';
	}

	/**
	 * Get supported post types from settings.
	 *
	 * @return array<string> Post type slugs.
	 */
	private function get_supported_types(): array {
		$types = get_option( 'wpmind_auto_meta_post_types', [ 'post', 'page' ] );
		if ( ! is_array( $types ) ) {
			$types = [ 'post', 'page' ];
		}
		return $types;
	}

	/**
	 * Increment an auto-meta statistic counter.
	 *
	 * @param string $key Stat key (e.g. 'generated').
	 */
	private function increment_stat( string $key ): void {
		$stats = get_option( 'wpmind_auto_meta_stats', [] );
		if ( ! is_array( $stats ) ) {
			$stats = [];
		}
		$stats[ $key ]       = ( $stats[ $key ] ?? 0 ) + 1;
		$month_key           = 'month_' . gmdate( 'Y_m' );
		$stats[ $month_key ] = ( $stats[ $month_key ] ?? 0 ) + 1;
		update_option( 'wpmind_auto_meta_stats', $stats, false );
	}
}

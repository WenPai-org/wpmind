<?php
/**
 * Unit tests for Phase C: WooCommerce Content AI & Xunlu GEO On-Demand Alignment.
 *
 * Covers:
 * - MetaGenerator taxonomy resolution (post -> category/post_tag vs product -> product_cat/product_tag)
 * - Abilities API WP 7.1 meta.public & WP 7.2 required_capabilities metadata
 * - Read-only wpmind/product-copy-preview ability registration & non-mutating execution
 * - Media Intelligence product parent & gallery prompt enrichment
 * - GEO MarkdownProcessor structured product summary, LlmsTxtGenerator product catalog,
 *   and SchemaGenerator WC_Structured_Data deduplication guard.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace {
	$GLOBALS['wpmind_test_abilities']    = [];
	$GLOBALS['wpmind_test_object_terms'] = [];
	$GLOBALS['wpmind_test_wc_products']  = [];
	$GLOBALS['wpmind_test_wc_currency']  = 'CNY';
	$GLOBALS['wpmind_test_wc_instance']  = null;
	$GLOBALS['wpmind_test_post_types']   = [];

	if ( ! function_exists( 'post_type_exists' ) ) {
		function post_type_exists( string $post_type ): bool {
			return ! empty( $GLOBALS['wpmind_test_post_types'][ $post_type ] );
		}
	}

	if ( ! function_exists( 'wp_register_ability' ) ) {
		function wp_register_ability( string $name, array $args = [] ) {
			$GLOBALS['wpmind_test_abilities'][ $name ] = $args;
			return (object) array_merge( [ 'name' => $name ], $args );
		}
	}

	if ( ! function_exists( 'wp_get_object_terms' ) ) {
		function wp_get_object_terms( $object_ids, $taxonomies, array $args = [] ): array {
			$id  = is_array( $object_ids ) ? (int) ( $object_ids[0] ?? 0 ) : (int) $object_ids;
			$tax = is_array( $taxonomies ) ? (string) ( $taxonomies[0] ?? '' ) : (string) $taxonomies;
			return $GLOBALS['wpmind_test_object_terms'][ $id ][ $tax ] ?? [];
		}
	}

	if ( ! function_exists( 'wc_get_product' ) ) {
		function wc_get_product( $product_id ) {
			return $GLOBALS['wpmind_test_wc_products'][ (int) $product_id ] ?? false;
		}
	}

	if ( ! function_exists( 'get_woocommerce_currency' ) ) {
		function get_woocommerce_currency(): string {
			return (string) ( $GLOBALS['wpmind_test_wc_currency'] ?? 'CNY' );
		}
	}

	if ( ! function_exists( 'WC' ) ) {
		function WC() {
			return $GLOBALS['wpmind_test_wc_instance'] ?? null;
		}
	}

	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( string $text, bool $remove_breaks = false ): string {
			$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
			$text = strip_tags( (string) $text );
			if ( $remove_breaks ) {
				$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );
			}
			return trim( $text );
		}
	}

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( string $text ): string {
			return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
		}
	}

	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( string $url ): string {
			return $url;
		}
	}

	if ( ! function_exists( 'get_bloginfo' ) ) {
		function get_bloginfo( string $show = '' ): string {
			return 'description' === $show ? 'Test Store Description' : 'Test Store';
		}
	}

	if ( ! function_exists( 'get_locale' ) ) {
		function get_locale(): string {
			return 'zh_CN';
		}
	}

	if ( ! function_exists( 'home_url' ) ) {
		function home_url( string $path = '' ): string {
			return 'https://example.org' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
		}
	}

	if ( ! function_exists( 'get_feed_link' ) ) {
		function get_feed_link(): string {
			return 'https://example.org/feed/';
		}
	}

	if ( ! function_exists( 'get_categories' ) ) {
		function get_categories( array $args = [] ): array {
			return [];
		}
	}

	if ( ! function_exists( 'get_pages' ) ) {
		function get_pages( array $args = [] ): array {
			return [];
		}
	}

	if ( ! function_exists( 'get_post_types' ) ) {
		function get_post_types( array $args = [], string $output = 'names' ): array {
			if ( 'objects' === $output ) {
				return [
					'post' => (object) [
						'name'   => 'post',
						'labels' => (object) [ 'name' => 'Posts' ],
					],
				];
			}
			return [
				'post' => 'post',
				'page' => 'page',
			];
		}
	}

	if ( ! function_exists( 'get_permalink' ) ) {
		function get_permalink( $post ): string {
			$id = is_object( $post ) ? (int) $post->ID : (int) $post;
			return 'https://example.org/?p=' . $id;
		}
	}

	if ( ! function_exists( 'get_the_title' ) ) {
		function get_the_title( $post ): string {
			return is_object( $post ) ? (string) ( $post->post_title ?? '' ) : '';
		}
	}

	if ( ! function_exists( 'get_the_excerpt' ) ) {
		function get_the_excerpt( $post ): string {
			return is_object( $post ) ? (string) ( $post->post_excerpt ?? '' ) : '';
		}
	}

	if ( ! function_exists( 'wp_trim_words' ) ) {
		function wp_trim_words( string $text, int $num_words = 55, string $more = '...' ): string {
			return trim( $text );
		}
	}

	if ( ! function_exists( 'get_the_author_meta' ) ) {
		function get_the_author_meta( string $field = '', $user_id = false ): string {
			return 'display_name' === $field ? 'Test Author' : '';
		}
	}

	if ( ! function_exists( 'get_the_date' ) ) {
		function get_the_date( string $format = 'Y-m-d', $post = null ): string {
			return '2026-12-21';
		}
	}

	if ( ! function_exists( 'get_the_modified_date' ) ) {
		function get_the_modified_date( string $format = 'Y-m-d', $post = null ): string {
			return '2026-12-21';
		}
	}

	if ( ! function_exists( 'get_the_category' ) ) {
		function get_the_category( int $post_id = 0 ): array {
			return [];
		}
	}

	if ( ! function_exists( 'get_the_tags' ) ) {
		function get_the_tags( int $post_id = 0 ) {
			return false;
		}
	}

	if ( ! function_exists( 'get_post_type' ) ) {
		function get_post_type( $post = null ) {
			if ( is_object( $post ) && isset( $post->post_type ) ) {
				return (string) $post->post_type;
			}
			$p = get_post( $post );
			return $p ? (string) $p->post_type : false;
		}
	}

	if ( ! function_exists( 'get_post_time' ) ) {
		function get_post_time( string $format = 'U', bool $gmt = false, $post = null ) {
			return time() - 86400 * 10;
		}
	}

	if ( ! function_exists( 'get_userdata' ) ) {
		function get_userdata( $user_id ) {
			return false;
		}
	}

	if ( ! function_exists( 'get_theme_mod' ) ) {
		function get_theme_mod( string $name, $default = false ) {
			return $default;
		}
	}

	if ( ! function_exists( 'has_post_thumbnail' ) ) {
		function has_post_thumbnail( $post = null ): bool {
			return false;
		}
	}
}

namespace WPMind\Tests\Unit {

	use PHPUnit\Framework\TestCase;
	use WPMind\Modules\AutoMeta\AutoMetaModule;
	use WPMind\Modules\AutoMeta\MetaGenerator;
	use WPMind\Modules\Geo\LlmsTxtGenerator;
	use WPMind\Modules\Geo\MarkdownProcessor;
	use WPMind\Modules\Geo\ProcessOptions;
	use WPMind\Modules\Geo\SchemaGenerator;
	use WPMind\Modules\MediaIntelligence\AltTextGenerator;
	use WPMind\Modules\MediaIntelligence\MediaIntelligenceModule;

	require_once WPMIND_PLUGIN_DIR . 'modules/auto-meta/AutoMetaModule.php';
	require_once WPMIND_PLUGIN_DIR . 'modules/media-intelligence/MediaIntelligenceModule.php';
	require_once WPMIND_PLUGIN_DIR . 'modules/geo/GeoModule.php';

	/**
	 * Lightweight fake WC product attribute for Markdown summary tests.
	 */
	final class FakeWcAttribute {
		private string $name;

		/** @var list<string> */
		private array $options;

		private bool $visible;

		/**
		 * @param string       $name    Attribute name.
		 * @param list<string> $options Attribute options.
		 * @param bool         $visible Whether attribute is visible on product page.
		 */
		public function __construct( string $name, array $options, bool $visible = true ) {
			$this->name    = $name;
			$this->options = $options;
			$this->visible = $visible;
		}

		public function get_name(): string {
			return $this->name;
		}

		public function get_visible(): bool {
			return $this->visible;
		}

		public function is_taxonomy(): bool {
			return false;
		}

		/** @return list<string> */
		public function get_options(): array {
			return $this->options;
		}
	}

	/**
	 * Lightweight fake WC_Product double for Markdown summary tests.
	 */
	final class FakeWcProduct {
		private string $sku;
		private string $regular_price;
		private string $sale_price;
		private string $stock_status;

		/** @var list<object> */
		private array $attributes;

		/**
		 * @param string       $sku           Product SKU.
		 * @param string       $regular_price Regular price.
		 * @param string       $sale_price    Sale price.
		 * @param string       $stock_status  Stock status slug.
		 * @param list<object> $attributes    Product attributes.
		 */
		public function __construct(
			string $sku,
			string $regular_price,
			string $sale_price,
			string $stock_status,
			array $attributes = []
		) {
			$this->sku           = $sku;
			$this->regular_price = $regular_price;
			$this->sale_price    = $sale_price;
			$this->stock_status  = $stock_status;
			$this->attributes    = $attributes;
		}

		public function get_sku(): string {
			return $this->sku;
		}

		public function get_regular_price(): string {
			return $this->regular_price;
		}

		public function get_sale_price(): string {
			return $this->sale_price;
		}

		public function get_price(): string {
			return '' !== $this->sale_price ? $this->sale_price : $this->regular_price;
		}

		public function get_stock_status(): string {
			return $this->stock_status;
		}

		/** @return list<object> */
		public function get_attributes(): array {
			return $this->attributes;
		}
	}

	/**
	 * Fake WC_Structured_Data stand-in for class_alias testing.
	 */
	final class FakeWcStructuredData {}

	/**
	 * @covers \WPMind\Modules\AutoMeta\AutoMetaModule
	 * @covers \WPMind\Modules\AutoMeta\MetaGenerator
	 * @covers \WPMind\Modules\MediaIntelligence\MediaIntelligenceModule
	 * @covers \WPMind\Modules\MediaIntelligence\AltTextGenerator
	 * @covers \WPMind\Modules\Geo\MarkdownProcessor
	 * @covers \WPMind\Modules\Geo\LlmsTxtGenerator
	 * @covers \WPMind\Modules\Geo\SchemaGenerator
	 */
	final class WooCommerceAlignmentTest extends TestCase {

		protected function setUp(): void {
			$GLOBALS['wpmind_test_options']              = [
				'wpmind_auto_meta_enabled' => '1',
				'wpmind_geo_enabled'       => '1',
			];
			$GLOBALS['wpmind_test_transients']           = [];
			$GLOBALS['wpmind_test_actions']              = [];
			$GLOBALS['wpmind_test_filters']              = [];
			$GLOBALS['wpmind_test_posts']                = [];
			$GLOBALS['wpmind_test_postmeta']             = [];
			$GLOBALS['wpmind_test_post_autoinc'] = 100;
			$GLOBALS['wpmind_test_abilities']    = [];
			$GLOBALS['wpmind_test_object_terms'] = [];
			$GLOBALS['wpmind_test_wc_products']          = [];
			$GLOBALS['wpmind_test_wc_currency']          = 'CNY';
			$GLOBALS['wpmind_test_wc_instance']          = null;
			$GLOBALS['wpmind_test_post_types']           = [];
		}

		public function test_meta_generator_taxonomy_resolution_post_vs_product(): void {
			$generator = new MetaGenerator();

			// WooCommerce inactive -> zero overhead, always standard taxonomies.
			self::assertSame( 'category', $generator->resolve_category_taxonomy( 'post' ) );
			self::assertSame( 'post_tag', $generator->resolve_tag_taxonomy( 'post' ) );
			self::assertSame( 'category', $generator->resolve_category_taxonomy( 'product' ) );
			self::assertSame( 'post_tag', $generator->resolve_tag_taxonomy( 'product' ) );

			// Activate WooCommerce product post type.
			$GLOBALS['wpmind_test_post_types']['product'] = [ 'public' => true ];

			self::assertSame( 'category', $generator->resolve_category_taxonomy( 'post' ) );
			self::assertSame( 'post_tag', $generator->resolve_tag_taxonomy( 'post' ) );
			self::assertSame( 'product_cat', $generator->resolve_category_taxonomy( 'product' ) );
			self::assertSame( 'product_tag', $generator->resolve_tag_taxonomy( 'product' ) );
		}

		public function test_abilities_metadata_for_auto_meta_and_media_without_woocommerce(): void {
			$auto_meta = new AutoMetaModule();
			$auto_meta->init();
			$auto_meta->register_abilities();

			$media = new MediaIntelligenceModule();
			$media->register_abilities();

			$registered = $GLOBALS['wpmind_test_abilities'];

			self::assertArrayHasKey( 'wpmind/auto-meta-preview', $registered );
			self::assertArrayHasKey( 'wpmind/media-alt-text-preview', $registered );
			self::assertArrayNotHasKey( 'wpmind/product-copy-preview', $registered );

			$am_def = $registered['wpmind/auto-meta-preview'];
			self::assertSame( 'wpmind-content', $am_def['category'] );
			self::assertArrayNotHasKey( 'required_capabilities', $am_def );
			self::assertSame( [ 'edit_posts' ], $am_def['meta']['required_capabilities'] );
			self::assertTrue( $am_def['meta']['public'] );
			self::assertTrue( $am_def['meta']['show_in_rest'] );
			self::assertTrue( $am_def['meta']['annotations']['readonly'] );
			self::assertFalse( $am_def['meta']['annotations']['destructive'] );
			self::assertTrue( $am_def['meta']['annotations']['idempotent'] );

			$media_def = $registered['wpmind/media-alt-text-preview'];
			self::assertSame( 'wpmind-content', $media_def['category'] );
			self::assertArrayNotHasKey( 'required_capabilities', $media_def );
			self::assertSame( [ 'upload_files' ], $media_def['meta']['required_capabilities'] );
			self::assertTrue( $media_def['meta']['public'] );
			self::assertTrue( $media_def['meta']['show_in_rest'] );
			self::assertTrue( $media_def['meta']['annotations']['readonly'] );
			self::assertFalse( $media_def['meta']['annotations']['destructive'] );
			self::assertTrue( $media_def['meta']['annotations']['idempotent'] );
		}

		public function test_product_copy_preview_ability_metadata_and_readonly_behavior(): void {
			$GLOBALS['wpmind_test_post_types']['product'] = [ 'public' => true ];

			$auto_meta = new AutoMetaModule();
			$auto_meta->init();
			$auto_meta->register_abilities();

			$registered = $GLOBALS['wpmind_test_abilities'];
			self::assertArrayHasKey( 'wpmind/product-copy-preview', $registered );

			$def = $registered['wpmind/product-copy-preview'];
			self::assertSame( 'wpmind-content', $def['category'] );
			self::assertArrayNotHasKey( 'required_capabilities', $def );
			self::assertSame( [ 'edit_products' ], $def['meta']['required_capabilities'] );
			self::assertTrue( $def['meta']['public'] );
			self::assertTrue( $def['meta']['show_in_rest'] );
			self::assertTrue( $def['meta']['annotations']['readonly'] );
			self::assertFalse( $def['meta']['annotations']['destructive'] );
			self::assertTrue( $def['meta']['annotations']['idempotent'] );

			$product_id = wp_insert_post(
				[
					'post_type'    => 'product',
					'post_status'  => 'publish',
					'post_title'   => '智能机械键盘 Pro',
					'post_content' => '全铝机身热插拔三模机械键盘',
					'post_excerpt' => '',
				]
			);

			$GLOBALS['wpmind_test_filters']['wpmind_product_copy_proposed_override'] = static function ( $override, int $pid ): array {
				return [
					'short_description' => '全铝机身三模热插拔机械键盘，支持多设备无缝切换。',
					'seo_description'   => '购买智能机械键盘 Pro，全铝 CNC 机身与三模无线连接。',
					'suggested_tags'    => [ '机械键盘', '三模无线', '热插拔' ],
				];
			};

			$response = $auto_meta->execute_product_copy_preview_ability( [ 'product_id' => $product_id ] );
			self::assertTrue( $response['success'] );
			self::assertSame( '全铝机身三模热插拔机械键盘，支持多设备无缝切换。', $response['data']['short_description'] );
			self::assertSame( '购买智能机械键盘 Pro，全铝 CNC 机身与三模无线连接。', $response['data']['seo_description'] );
			self::assertSame( [ '机械键盘', '三模无线', '热插拔' ], $response['data']['suggested_tags'] );

			// Verify strictly read-only: product excerpt & SEO meta must remain untouched.
			$product_after = get_post( $product_id );
			self::assertNotNull( $product_after );
			self::assertSame( '', (string) $product_after->post_excerpt );
			self::assertSame( '', (string) get_post_meta( $product_id, '_wpmind_seo_description', true ) );

			// Non-product post must be rejected cleanly.
			$article_id   = wp_insert_post(
				[
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => '普通文章',
				]
			);
			$bad_response = $auto_meta->execute_product_copy_preview_ability( [ 'product_id' => $article_id ] );
			self::assertFalse( $bad_response['success'] );
			self::assertSame( 'wpmind_product_copy_bad_product', $bad_response['error']['code'] );
		}

		public function test_media_alt_text_enriches_prompt_with_product_context(): void {
			$alt_gen = new AltTextGenerator( false );

			$product_id = wp_insert_post(
				[
					'post_type'   => 'product',
					'post_status' => 'publish',
					'post_title'  => '降噪蓝牙耳机 Air',
				]
			);
			$GLOBALS['wpmind_test_object_terms'][ $product_id ]['product_cat'] = [ '音频设备', '蓝牙耳机' ];

			$parent_attachment_id = wp_insert_post(
				[
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_parent'    => $product_id,
					'post_mime_type' => 'image/jpeg',
				]
			);

			// Inactive WooCommerce -> zero overhead, no product hint.
			self::assertNull( $alt_gen->resolve_product_context( $parent_attachment_id ) );
			self::assertStringNotContainsString( '降噪蓝牙耳机 Air', $alt_gen->build_alt_text_prompt( $parent_attachment_id, '中文' ) );

			// Enable WooCommerce product post type.
			$GLOBALS['wpmind_test_post_types']['product'] = [ 'public' => true ];

			$prompt = $alt_gen->build_alt_text_prompt( $parent_attachment_id, '中文' );
			self::assertStringContainsString( '降噪蓝牙耳机 Air', $prompt );
			self::assertStringContainsString( '音频设备、蓝牙耳机', $prompt );

			$title_prompt = $alt_gen->build_title_caption_prompt( $parent_attachment_id );
			self::assertStringContainsString( '降噪蓝牙耳机 Air', $title_prompt );

			// Gallery attachment (no post_parent, referenced via _product_image_gallery).
			$gallery_attachment_id = wp_insert_post(
				[
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_parent'    => 0,
					'post_mime_type' => 'image/png',
				]
			);
			update_post_meta( $product_id, '_product_image_gallery', (string) $gallery_attachment_id );

			$gallery_ctx = $alt_gen->resolve_product_context( $gallery_attachment_id );
			self::assertNotNull( $gallery_ctx );
			self::assertSame( $product_id, $gallery_ctx['product_id'] );
			self::assertSame( '降噪蓝牙耳机 Air', $gallery_ctx['title'] );
		}

		public function test_geo_markdown_processor_builds_structured_product_summary(): void {
			$processor = new MarkdownProcessor();

			$post_obj = new \WP_Post(
				[
					'ID'           => 501,
					'post_type'    => 'post',
					'post_title'   => '普通博客文章',
					'post_content' => '正文内容',
				]
			);
			self::assertSame( '', $processor->build_product_markdown_summary( $post_obj ) );

			$product_post = new \WP_Post(
				[
					'ID'           => 502,
					'post_type'    => 'product',
					'post_title'   => '手冲咖啡壶',
					'post_content' => '食品级不锈钢细口壶',
				]
			);

			$GLOBALS['wpmind_test_wc_currency']                         = 'CNY';
			$GLOBALS['wpmind_test_object_terms'][502]['product_cat']    = [ '咖啡器具', '居家生活' ];
			$GLOBALS['wpmind_test_wc_products'][502]                    = new FakeWcProduct(
				'COFFEE-POT-01',
				'299.00',
				'239.00',
				'instock',
				[
					new FakeWcAttribute( '容量', [ '600ml', '800ml' ], true ),
					new FakeWcAttribute( '内部批次', [ 'B2026' ], false ),
				]
			);

			$summary = $processor->build_product_markdown_summary( $product_post );
			self::assertStringContainsString( '## 商品信息', $summary );
			self::assertStringContainsString( '**SKU**: COFFEE-POT-01', $summary );
			self::assertStringContainsString( '**原价**: 299.00 CNY', $summary );
			self::assertStringContainsString( '**促销价**: 239.00 CNY', $summary );
			self::assertStringContainsString( '**库存状态**: 有货 (instock)', $summary );
			self::assertStringContainsString( '**商品分类**: 咖啡器具、居家生活', $summary );
			self::assertStringContainsString( '**商品属性**: 容量: 600ml, 800ml', $summary );
			self::assertStringNotContainsString( '内部批次', $summary );

			$options  = ProcessOptions::from_array(
				[
					'add_metadata'      => false,
					'allow_rewrite'     => false,
					'skip_language_opt' => true,
					'skip_geo_signals'  => true,
				]
			);
			$sections = $processor->process(
				[
					'title'   => "# 手冲咖啡壶\n\n",
					'content' => '食品级不锈钢细口壶',
				],
				$product_post,
				$options
			);
			self::assertArrayHasKey( 'wpmind_product_summary', $sections );
			self::assertStringContainsString( 'COFFEE-POT-01', $sections['wpmind_product_summary'] );
		}

		public function test_llms_txt_lists_products_capped_at_20_and_excludes_noai(): void {
			$GLOBALS['wpmind_test_post_types']['product'] = [ 'public' => true ];

			for ( $i = 1; $i <= 22; $i++ ) {
				wp_insert_post(
					[
						'post_type'    => 'product',
						'post_status'  => 'publish',
						'post_title'   => '商品 #' . $i,
						'post_excerpt' => '商品简介 ' . $i,
					]
				);
			}

			$noai_product_id = wp_insert_post(
				[
					'post_type'    => 'product',
					'post_status'  => 'publish',
					'post_title'   => '隐藏商品 NoAI',
					'post_excerpt' => '禁止收录',
				]
			);
			update_post_meta( $noai_product_id, '_wpmind_ai_indexing', 'noai' );

			$gen     = new LlmsTxtGenerator();
			$content = $gen->generate_content();

			self::assertStringContainsString( '## 商品目录', $content );
			self::assertStringNotContainsString( '隐藏商品 NoAI', $content );

			// Count product lines inside the 商品目录 section.
			preg_match( '/## 商品目录\n\n(.*?)\n\n/s', $content, $matches );
			self::assertNotEmpty( $matches[1] ?? '' );
			$product_lines = array_filter( explode( "\n", trim( $matches[1] ) ) );
			self::assertLessThanOrEqual( 20, count( $product_lines ) );
			self::assertGreaterThanOrEqual( 19, count( $product_lines ) );
		}

		public function test_schema_generator_skips_woocommerce_product_when_wc_structured_data_active(): void {
			$schema_gen = new SchemaGenerator();

			$article = new \WP_Post(
				[
					'ID'           => 601,
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_title'   => '技术文章',
					'post_content' => '文章内容正文测试',
				]
			);

			$product = new \WP_Post(
				[
					'ID'           => 602,
					'post_type'    => 'product',
					'post_status'  => 'publish',
					'post_title'   => '便携显示器',
					'post_content' => '高清 IPS 便携屏',
				]
			);

			// 1. Neither WC()->structured_data nor WC_Structured_Data exists -> do not skip.
			if ( ! class_exists( 'WC_Structured_Data', false ) ) {
				self::assertFalse( $schema_gen->should_skip_for_woocommerce_product( $product ) );
				self::assertNotEmpty( $schema_gen->generate_article_schema( $product ) );
			}

			// 2. WC()->structured_data active -> skip product, keep normal post.
			$GLOBALS['wpmind_test_wc_instance'] = (object) [
				'structured_data' => new \stdClass(),
			];
			self::assertFalse( $schema_gen->should_skip_for_woocommerce_product( $article ) );
			self::assertTrue( $schema_gen->should_skip_for_woocommerce_product( $product ) );
			self::assertSame( [], $schema_gen->generate_article_schema( $product ) );
			self::assertNotEmpty( $schema_gen->generate_article_schema( $article ) );

			// 3. WC_Structured_Data class active -> skip product even without WC() instance.
			$GLOBALS['wpmind_test_wc_instance'] = null;
			if ( ! class_exists( 'WC_Structured_Data', false ) ) {
				class_alias( FakeWcStructuredData::class, 'WC_Structured_Data' );
			}
			self::assertTrue( $schema_gen->should_skip_for_woocommerce_product( $product ) );
			self::assertSame( [], $schema_gen->generate_article_schema( $product ) );
			self::assertFalse( $schema_gen->should_skip_for_woocommerce_product( $article ) );
		}
	}
}

<?php
/**
 * Markdown Processor
 *
 * Unified core pipeline for Markdown processing.
 *
 * @package WPMind\Modules\Geo
 * @since 3.1.0
 */

declare(strict_types=1);

namespace WPMind\Modules\Geo;

/**
 * Class MarkdownProcessor
 *
 * Unified processing pipeline for both MarkdownFeed and MarkdownEnhancer.
 * Ensures consistent output regardless of mode (standalone or enhancement).
 */
class MarkdownProcessor {

	/**
	 * Processed marker to prevent duplicate processing.
	 */
	private const PROCESSED_MARKER = '<!-- wpmind-geo-processed -->';

	/**
	 * Chinese optimizer instance.
	 *
	 * @var ChineseOptimizer
	 */
	private ChineseOptimizer $chinese_optimizer;

	/**
	 * GEO signal injector instance.
	 *
	 * @var GeoSignalInjector
	 */
	private GeoSignalInjector $geo_injector;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->chinese_optimizer = new ChineseOptimizer();
		$this->geo_injector      = new GeoSignalInjector();
	}

	/**
	 * Process Markdown sections with GEO enhancements.
	 *
	 * Input contract: $sections must be an associative array with keys like:
	 * - 'title': The post title in Markdown format
	 * - 'content': The main content in Markdown format
	 * - Other optional sections
	 *
	 * @param array               $sections The content sections (already converted to Markdown).
	 * @param \WP_Post            $post     The post object.
	 * @param ProcessOptions|null $options  Processing options (null = use settings).
	 * @return array Processed sections.
	 */
	public function process( array $sections, \WP_Post $post, ?ProcessOptions $options = null ): array {
		// Use settings-based options if not provided.
		if ( null === $options ) {
			$options = ProcessOptions::from_settings();
		}

		// Idempotency check: if already processed, return as-is.
		if ( $this->is_already_processed( $sections ) ) {
			return $sections;
		}

		// Check if GEO enhancement is globally enabled.
		// Support both legacy boolean and new string format.
		$geo_enabled = get_option( 'wpmind_geo_enabled', '1' );
		if ( $geo_enabled !== '1' && $geo_enabled !== true && $geo_enabled !== 1 ) {
			return $this->mark_as_processed( $sections );
		}

		// 1. Chinese content optimization (if enabled).
		if ( ! $options->skip_language_opt && $options->allow_rewrite ) {
			$sections = $this->chinese_optimizer->optimize( $sections );
		}

		// 2. GEO signal injection (if enabled).
		if ( ! $options->skip_geo_signals ) {
			$sections = $this->geo_injector->inject( $sections, $post );
		}

		// 3. Add metadata section (if enabled).
		if ( $options->add_metadata ) {
			$sections = $this->add_metadata_section( $sections, $post );
		}

		// 3.5. Append WooCommerce product structured summary when applicable.
		if ( 'product' === $post->post_type ) {
			$product_summary = $this->build_product_markdown_summary( $post );
			if ( '' !== $product_summary ) {
				$sections['wpmind_product_summary'] = $product_summary;
			}
		}

		// 4. Mark as processed to prevent duplicate processing.
		$sections = $this->mark_as_processed( $sections );

		/**
		 * Filter the processed sections.
		 *
		 * @param array               $sections The processed sections.
		 * @param \WP_Post            $post     The post object.
		 * @param ProcessOptions      $options  The processing options.
		 */
		return apply_filters( 'wpmind_geo_processed_sections', $sections, $post, $options );
	}

	/**
	 * Check if sections have already been processed.
	 *
	 * @param array $sections The content sections.
	 * @return bool True if already processed.
	 */
	private function is_already_processed( array $sections ): bool {
		// Check for marker in any section.
		foreach ( $sections as $content ) {
			if ( is_string( $content ) && false !== strpos( $content, self::PROCESSED_MARKER ) ) {
				return true;
			}
		}

		// Check for marker key.
		return isset( $sections['_wpmind_processed'] ) && true === $sections['_wpmind_processed'];
	}

	/**
	 * Mark sections as processed.
	 *
	 * @param array $sections The content sections.
	 * @return array Sections with processed marker.
	 */
	private function mark_as_processed( array $sections ): array {
		// Add internal marker (not visible in output).
		$sections['_wpmind_processed'] = true;

		return $sections;
	}

	/**
	 * Add metadata section to content.
	 *
	 * @param array    $sections The content sections.
	 * @param \WP_Post $post     The post object.
	 * @return array Sections with metadata.
	 */
	private function add_metadata_section( array $sections, \WP_Post $post ): array {
		$metadata = '';

		// Get excerpt.
		$excerpt = get_the_excerpt( $post );
		if ( ! empty( $excerpt ) ) {
			$metadata .= "\n\n**摘要**: " . esc_html( $excerpt ) . "\n";
		}

		// Calculate reading time.
		// Chinese: ~400 characters/minute, English: ~200 words/minute.
		$content      = isset( $sections['content'] ) ? $sections['content'] : '';
		$word_counts  = $this->count_words( $content );
		$reading_time = max( 1, ceil( $word_counts['chinese'] / 400 + $word_counts['english'] / 200 ) );
		$metadata    .= sprintf( "\n**阅读时间**: 约 %d 分钟\n", $reading_time );

		// Get custom fields count (if ACF is available).
		if ( function_exists( 'get_fields' ) ) {
			$acf_fields = get_fields( $post->ID );
			if ( is_array( $acf_fields ) && ! empty( $acf_fields ) ) {
				$metadata .= sprintf( "\n**自定义字段**: %d 个\n", count( $acf_fields ) );
			}
		}

		if ( ! empty( $metadata ) ) {
			$sections['wpmind_metadata'] = $metadata;
		}

		return $sections;
	}

	/**
	 * Count words in content (supports Chinese).
	 *
	 * @param string $content The content to count.
	 * @return array Word counts with 'chinese' and 'english' keys.
	 */
	private function count_words( string $content ): array {
		// Strip Markdown formatting.
		$text = wp_strip_all_tags( $content );

		// Count Chinese characters.
		$chinese_count = preg_match_all( '/[\x{4e00}-\x{9fff}]/u', $text, $matches );

		// Count English words.
		$english_text  = preg_replace( '/[\x{4e00}-\x{9fff}]/u', ' ', $text );
		$english_count = str_word_count( $english_text );

		return array(
			'chinese' => $chinese_count,
			'english' => $english_count,
		);
	}

	/**
	 * Build a structured Markdown summary block for a WooCommerce product post.
	 *
	 * Includes SKU, regular/sale price, stock status, product categories, and visible attributes.
	 * Degrades cleanly to an empty string with zero overhead when WooCommerce is inactive.
	 *
	 * @param \WP_Post $post The post object.
	 * @return string Structured Markdown block or empty string.
	 */
	public function build_product_markdown_summary( \WP_Post $post ): string {
		if ( 'product' !== $post->post_type ) {
			return '';
		}

		if ( ! class_exists( 'WooCommerce' ) && ! function_exists( 'wc_get_product' ) ) {
			return '';
		}

		$product = self::call_optional_function( 'wc_get_product', array( $post->ID ) );
		if ( ! is_object( $product ) ) {
			return '';
		}

		$currency_raw = self::call_optional_function( 'get_woocommerce_currency' );
		$currency     = is_string( $currency_raw ) ? trim( sanitize_text_field( $currency_raw ) ) : '';

		$format_price = static function ( string $price ) use ( $currency ): string {
			$price = trim( sanitize_text_field( $price ) );
			if ( '' === $price ) {
				return '';
			}
			return '' !== $currency ? $price . ' ' . $currency : $price;
		};

		$lines = array();

		$sku = trim( sanitize_text_field( (string) self::call_object_method( $product, 'get_sku' ) ) );
		if ( '' !== $sku ) {
			$lines[] = '- **SKU**: ' . $sku;
		}

		$regular_price = $format_price( (string) self::call_object_method( $product, 'get_regular_price' ) );
		$sale_price    = $format_price( (string) self::call_object_method( $product, 'get_sale_price' ) );
		if ( '' !== $regular_price ) {
			$lines[] = '- **原价**: ' . $regular_price;
		}
		if ( '' !== $sale_price ) {
			$lines[] = '- **促销价**: ' . $sale_price;
		}
		if ( '' === $regular_price && '' === $sale_price ) {
			$fallback_price = $format_price( (string) self::call_object_method( $product, 'get_price' ) );
			if ( '' !== $fallback_price ) {
				$lines[] = '- **价格**: ' . $fallback_price;
			}
		}

		$stock_status = trim( sanitize_text_field( (string) self::call_object_method( $product, 'get_stock_status' ) ) );
		if ( '' !== $stock_status ) {
			$stock_map = array(
				'instock'     => '有货 (instock)',
				'outofstock'  => '缺货 (outofstock)',
				'onbackorder' => '可预订 (onbackorder)',
			);
			$lines[]   = '- **库存状态**: ' . ( $stock_map[ $stock_status ] ?? $stock_status );
		}

		if ( function_exists( 'wp_get_object_terms' ) ) {
			$cat_terms = wp_get_object_terms( $post->ID, 'product_cat', array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $cat_terms ) ) {
				$cat_names = array();
				foreach ( $cat_terms as $cat_name ) {
					$clean_cat = trim( sanitize_text_field( (string) $cat_name ) );
					if ( '' !== $clean_cat ) {
						$cat_names[] = $clean_cat;
					}
				}
				if ( ! empty( $cat_names ) ) {
					$lines[] = '- **商品分类**: ' . implode( '、', $cat_names );
				}
			}
		}

		$raw_attributes = self::call_object_method( $product, 'get_attributes' );
		if ( is_array( $raw_attributes ) && ! empty( $raw_attributes ) ) {
			$attr_pairs = $this->extract_visible_product_attributes( $post->ID, $product, $raw_attributes );
			if ( ! empty( $attr_pairs ) ) {
				$lines[] = '- **商品属性**: ' . implode( '；', $attr_pairs );
			}
		}

		if ( empty( $lines ) ) {
			return '';
		}

		return "\n\n## 商品信息\n\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * Extract visible WooCommerce product attributes into readable "Name: v1, v2" strings.
	 *
	 * @param int          $post_id        Product post ID.
	 * @param object       $product        WC_Product instance.
	 * @param array<mixed> $raw_attributes Product attributes array.
	 * @return list<string> Formatted visible attribute pairs.
	 */
	private function extract_visible_product_attributes( int $post_id, object $product, array $raw_attributes ): array {
		$pairs = array();

		foreach ( $raw_attributes as $attr_key => $attribute ) {
			$attr_name = '';
			$values    = array();

			if ( is_object( $attribute ) ) {
				$visible = self::call_object_method( $attribute, 'get_visible' );
				if ( null !== $visible && ! $visible ) {
					continue;
				}

				$attr_name = trim( (string) self::call_object_method( $attribute, 'get_name' ) );
				$is_tax    = (bool) self::call_object_method( $attribute, 'is_taxonomy' );

				if ( $is_tax ) {
					$terms = self::call_object_method( $attribute, 'get_terms' );
					if ( is_array( $terms ) ) {
						foreach ( $terms as $term ) {
							if ( is_object( $term ) && isset( $term->name ) ) {
								$clean = trim( sanitize_text_field( (string) $term->name ) );
								if ( '' !== $clean ) {
									$values[] = $clean;
								}
							}
						}
					} elseif ( '' !== $attr_name && function_exists( 'wp_get_object_terms' ) ) {
						$tax_names = wp_get_object_terms( $post_id, $attr_name, array( 'fields' => 'names' ) );
						if ( ! is_wp_error( $tax_names ) ) {
							foreach ( $tax_names as $tax_name ) {
								$clean = trim( sanitize_text_field( (string) $tax_name ) );
								if ( '' !== $clean ) {
									$values[] = $clean;
								}
							}
						}
					}
				} else {
					$options = self::call_object_method( $attribute, 'get_options' );
					if ( is_array( $options ) ) {
						foreach ( $options as $opt ) {
							$clean = trim( sanitize_text_field( (string) $opt ) );
							if ( '' !== $clean ) {
								$values[] = $clean;
							}
						}
					}
				}
			} elseif ( is_array( $attribute ) ) {
				if ( array_key_exists( 'visible', $attribute ) && ! $attribute['visible'] ) {
					continue;
				}
				$attr_name = trim( (string) ( $attribute['name'] ?? $attr_key ) );
				$options   = isset( $attribute['options'] ) && is_array( $attribute['options'] ) ? $attribute['options'] : array();
				foreach ( $options as $opt ) {
					$clean = trim( sanitize_text_field( (string) $opt ) );
					if ( '' !== $clean ) {
						$values[] = $clean;
					}
				}
			}

			if ( '' === $attr_name || empty( $values ) ) {
				continue;
			}

			$resolved_label = self::call_optional_function( 'wc_attribute_label', array( $attr_name, $product ) );
			$label          = is_string( $resolved_label ) && '' !== trim( $resolved_label )
				? trim( sanitize_text_field( $resolved_label ) )
				: trim( sanitize_text_field( preg_replace( '/^pa_/', '', $attr_name ) ?? $attr_name ) );

			if ( '' === $label ) {
				$label = sanitize_text_field( $attr_name );
			}

			$pairs[] = $label . ': ' . implode( ', ', $values );
		}

		return $pairs;
	}

	/**
	 * Safely invoke an optional third-party global function without requiring static stubs.
	 *
	 * @param string            $function_name Global function name.
	 * @param array<int, mixed> $args          Optional arguments.
	 * @return mixed Return value or null when function does not exist.
	 */
	private static function call_optional_function( string $function_name, array $args = array() ) {
		if ( ! function_exists( $function_name ) ) {
			return null;
		}

		return $function_name( ...$args );
	}

	/**
	 * Safely invoke a method on an external object without requiring third-party PHPStan stubs.
	 *
	 * @param object            $target Object instance.
	 * @param string            $method Method name.
	 * @param array<int, mixed> $args   Optional arguments.
	 * @return mixed Return value or null when method is unavailable.
	 */
	private static function call_object_method( object $target, string $method, array $args = array() ) {
		$callable = array( $target, $method );
		if ( ! is_callable( $callable ) ) {
			return null;
		}

		return $callable( ...$args );
	}

	/**
	 * Get the Chinese optimizer instance.
	 *
	 * @return ChineseOptimizer
	 */
	public function get_chinese_optimizer(): ChineseOptimizer {
		return $this->chinese_optimizer;
	}

	/**
	 * Get the GEO signal injector instance.
	 *
	 * @return GeoSignalInjector
	 */
	public function get_geo_injector(): GeoSignalInjector {
		return $this->geo_injector;
	}
}

<?php
/**
 * Schema Generator
 *
 * Generates Schema.org structured data for WordPress content.
 *
 * @package WPMind\Modules\Geo
 * @since 3.1.0
 */

declare(strict_types=1);

namespace WPMind\Modules\Geo;

/**
 * Class SchemaGenerator
 *
 * Generates Article schema following Google's structured data guidelines.
 * Supports compatibility modes to avoid conflicts with SEO plugins.
 */
class SchemaGenerator {

	/**
	 * Schema output mode.
	 */
	public const MODE_AUTO  = 'auto';   // Detect SEO plugins, skip if found.
	public const MODE_MERGE = 'merge';  // Merge with existing @graph.
	public const MODE_FORCE = 'force';  // Force output (may duplicate).

	/**
	 * Known SEO plugins that output schema.
	 */
	private const SEO_PLUGINS = array(
		'wordpress-seo/wp-seo.php',                     // Yoast SEO.
		'seo-by-rank-math/rank-math.php',               // Rank Math.
		'all-in-one-seo-pack/all_in_one_seo_pack.php',  // AIOSEO.
		'the-seo-framework/autodescription.php',        // The SEO Framework.
		'squirrly-seo/squirrly.php',                    // Squirrly SEO.
		'slim-seo/slim-seo.php',                        // Slim SEO.
	);

	/**
	 * Current output mode.
	 *
	 * @var string
	 */
	private string $mode;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->mode = get_option( 'wpmind_schema_mode', self::MODE_AUTO );

		add_action( 'wp_head', array( $this, 'maybe_output_schema' ), 1 );

		// Author social profile fields.
		add_filter( 'user_contactmethods', [ $this, 'add_author_social_fields' ] );
	}

	/**
	 * Maybe output schema based on mode and context.
	 */
	public function maybe_output_schema(): void {
		// Check if schema is enabled.
		if ( ! get_option( 'wpmind_schema_enabled', true ) ) {
			return;
		}

		// Only output on singular content pages.
		if ( ! is_singular() ) {
			return;
		}

		// Check if we should output based on mode.
		if ( ! $this->should_output_schema() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( $this->should_skip_for_woocommerce_product( $post ) ) {
			return;
		}

		$this->output_schema( $post );
	}

	/**
	 * Check whether schema output should be skipped for a WooCommerce product page
	 * when WooCommerce's native WC_Structured_Data is active.
	 *
	 * Prevents duplicate or conflicting Article/Product JSON-LD output.
	 * Degrades with zero overhead for non-product post types.
	 *
	 * @param \WP_Post $post The post object.
	 * @return bool True when WPMind schema output should be skipped.
	 */
	public function should_skip_for_woocommerce_product( \WP_Post $post ): bool {
		if ( 'product' !== $post->post_type ) {
			return false;
		}

		$wc_structured_data_active = class_exists( 'WC_Structured_Data' );
		if ( ! $wc_structured_data_active ) {
			$wc = self::call_optional_function( 'WC' );
			if ( is_object( $wc ) && isset( $wc->structured_data ) && is_object( $wc->structured_data ) ) {
				$wc_structured_data_active = true;
			}
		}

		/**
		 * Filter whether to skip WPMind JSON-LD schema output for a WooCommerce product page.
		 *
		 * @param bool     $skip True to skip output when WooCommerce structured data is active.
		 * @param \WP_Post $post The product post object.
		 */
		return (bool) apply_filters( 'wpmind_schema_skip_wc_product', $wc_structured_data_active, $post );
	}

	/**
	 * Safely invoke an optional third-party global function without requiring static stubs.
	 *
	 * @param string $function_name Global function name.
	 * @return mixed Return value or null when function does not exist.
	 */
	private static function call_optional_function( string $function_name ) {
		if ( ! function_exists( $function_name ) ) {
			return null;
		}

		return $function_name();
	}

	/**
	 * Check if schema should be output based on mode.
	 *
	 * @return bool True if should output.
	 */
	private function should_output_schema(): bool {
		// Force mode always outputs.
		if ( self::MODE_FORCE === $this->mode ) {
			return true;
		}

		// Check for active SEO plugins.
		if ( $this->has_seo_plugin_active() ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if any known SEO plugin is active.
	 *
	 * @return bool True if SEO plugin is active.
	 */
	private function has_seo_plugin_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( self::SEO_PLUGINS as $plugin ) {
			if ( is_plugin_active( $plugin ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Output schema for a post.
	 *
	 * @param \WP_Post $post The post object.
	 */
	private function output_schema( \WP_Post $post ): void {
		$schema = $this->generate_article_schema( $post );

		if ( empty( $schema ) ) {
			return;
		}

		$json = wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );

		echo "\n<!-- WPMind Schema.org -->\n";
		echo '<script type="application/ld+json">' . "\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD schema must be output raw; data is generated internally via wp_json_encode.
		echo $json . "\n";
		echo '</script>' . "\n";

		// BreadcrumbList schema.
		$breadcrumb = $this->generate_breadcrumb_schema( $post );
		if ( ! empty( $breadcrumb ) ) {
			$breadcrumb_json = wp_json_encode( $breadcrumb, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
			echo "\n<!-- WPMind BreadcrumbList -->\n";
			echo '<script type="application/ld+json">' . "\n";
			echo $breadcrumb_json . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</script>' . "\n";
		}
	}

	/**
	 * Generate Article schema for a post.
	 *
	 * @param \WP_Post $post The post object.
	 * @return array Schema data.
	 */
	public function generate_article_schema( \WP_Post $post ): array {
		if ( $this->should_skip_for_woocommerce_product( $post ) ) {
			return array();
		}

		$schema = array(
			'@context' => 'https://schema.org',
			'@type'    => $this->get_article_type( $post ),
		);

		// Headline (required).
		$schema['headline'] = wp_strip_all_tags( get_the_title( $post ) );

		// Author (recommended).
		$author = $this->get_author_schema( $post );
		if ( ! empty( $author ) ) {
			$schema['author'] = $author;
		}

		// Dates (recommended).
		$schema['datePublished'] = get_the_date( 'c', $post );
		$schema['dateModified']  = get_the_modified_date( 'c', $post );

		// Publisher (recommended).
		$publisher = $this->get_publisher_schema();
		if ( ! empty( $publisher ) ) {
			$schema['publisher'] = $publisher;
		}

		// Image (recommended).
		$image = $this->get_image_schema( $post );
		if ( ! empty( $image ) ) {
			$schema['image'] = $image;
		}

		// Main entity of page.
		$schema['mainEntityOfPage'] = array(
			'@type' => 'WebPage',
			'@id'   => get_permalink( $post ),
		);

		// Description (optional but helpful).
		$excerpt = get_the_excerpt( $post );
		if ( ! empty( $excerpt ) ) {
			$schema['description'] = wp_strip_all_tags( $excerpt );
		}

		// Word count (optional, CJK characters + Latin words).
		$word_count = self::count_words( (string) $post->post_content );
		if ( $word_count > 0 ) {
			$schema['wordCount'] = $word_count;
		}

		// Article section (category).
		$categories = get_the_category( $post->ID );
		if ( ! empty( $categories ) ) {
			$schema['articleSection'] = $categories[0]->name;
		}

		// Keywords (tags).
		$tags = get_the_tags( $post->ID );
		if ( ! empty( $tags ) ) {
			$keywords           = array_map(
				function ( $tag ) {
					return $tag->name;
				},
				$tags
			);
			$schema['keywords'] = implode( ', ', $keywords );
		}

		// Language (helps AI understand content language).
		$schema['inLanguage'] = get_locale();

		/**
		 * Filter the generated schema.
		 *
		 * @param array    $schema The schema data.
		 * @param \WP_Post $post   The post object.
		 */
		return apply_filters( 'wpmind_article_schema', $schema, $post );
	}

	/**
	 * Generate BreadcrumbList schema for a post.
	 *
	 * @param \WP_Post $post The post object.
	 * @return array BreadcrumbList schema data.
	 */
	private function generate_breadcrumb_schema( \WP_Post $post ): array {
		$items    = [];
		$position = 1;

		// Home.
		$items[] = [
			'@type'    => 'ListItem',
			'position' => $position++,
			'name'     => get_bloginfo( 'name' ),
			'item'     => home_url( '/' ),
		];

		// Category (for posts).
		if ( 'post' === get_post_type( $post ) ) {
			$categories = get_the_category( $post->ID );
			if ( ! empty( $categories ) ) {
				$cat = $categories[0];
				// Include parent categories.
				$ancestors = get_ancestors( $cat->term_id, 'category' );
				$ancestors = array_reverse( $ancestors );
				foreach ( $ancestors as $ancestor_id ) {
					$ancestor = get_term( $ancestor_id, 'category' );
					if ( $ancestor && ! is_wp_error( $ancestor ) ) {
						$items[] = [
							'@type'    => 'ListItem',
							'position' => $position++,
							'name'     => $ancestor->name,
							'item'     => get_term_link( $ancestor ),
						];
					}
				}
				$items[] = [
					'@type'    => 'ListItem',
					'position' => $position++,
					'name'     => $cat->name,
					'item'     => get_term_link( $cat ),
				];
			}
		}

		// Page hierarchy (for pages).
		if ( 'page' === get_post_type( $post ) && $post->post_parent ) {
			$ancestors = get_post_ancestors( $post );
			$ancestors = array_reverse( $ancestors );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_post( $ancestor_id );
				if ( $ancestor ) {
					$items[] = [
						'@type'    => 'ListItem',
						'position' => $position++,
						'name'     => get_the_title( $ancestor ),
						'item'     => get_permalink( $ancestor ),
					];
				}
			}
		}

		// Current post/page (no item URL per Google spec).
		$items[] = [
			'@type'    => 'ListItem',
			'position' => $position,
			'name'     => get_the_title( $post ),
		];

		return [
			'@context'        => 'https://schema.org',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		];
	}

	/**
	 * Get the most specific Article type.
	 *
	 * @param \WP_Post $post The post object.
	 * @return string Article type.
	 */
	private function get_article_type( \WP_Post $post ): string {
		// Check post type.
		$post_type = get_post_type( $post );

		// News-like content.
		if ( 'post' === $post_type ) {
			// Check if it's recent (within 48 hours).
			$post_time = get_post_time( 'U', true, $post );
			$now       = time();

			if ( ( $now - $post_time ) < 172800 ) {
				return 'NewsArticle';
			}

			return 'BlogPosting';
		}

		// Pages and other content.
		return 'Article';
	}

	/**
	 * Get author schema.
	 *
	 * @param \WP_Post $post The post object.
	 * @return array|null Author schema or null.
	 */
	private function get_author_schema( \WP_Post $post ): ?array {
		$author_id = $post->post_author;

		if ( empty( $author_id ) ) {
			return null;
		}

		$author = get_userdata( $author_id );

		if ( ! $author ) {
			return null;
		}

		$schema = array(
			'@type' => 'Person',
			'name'  => $author->display_name,
		);

		// Author URL.
		$author_url = get_author_posts_url( $author_id );
		if ( ! empty( $author_url ) ) {
			$schema['url'] = $author_url;
		}

		// Author sameAs (social profiles from user meta).
		$same_as     = [];
		$social_keys = [
			'wpmind_social_twitter',
			'wpmind_social_linkedin',
			'wpmind_social_github',
			'wpmind_social_weibo',
			'wpmind_social_facebook',
		];
		foreach ( $social_keys as $key ) {
			$val = get_user_meta( $author_id, $key, true );
			if ( ! empty( $val ) && filter_var( $val, FILTER_VALIDATE_URL ) ) {
				$same_as[] = $val;
			}
		}

		// Also check WordPress built-in URL field.
		$user_url = $author->user_url;
		if ( ! empty( $user_url ) && $user_url !== $author_url ) {
			$same_as[] = $user_url;
		}

		if ( ! empty( $same_as ) ) {
			$schema['sameAs'] = $same_as;
		}

		return $schema;
	}

	/**
	 * Get publisher schema.
	 *
	 * @return array Publisher schema.
	 */
	private function get_publisher_schema(): array {
		$schema = array(
			'@type' => 'Organization',
			'name'  => get_bloginfo( 'name' ),
		);

		// Try to get site logo.
		$logo_id = get_theme_mod( 'custom_logo' );

		if ( $logo_id ) {
			$logo_url = wp_get_attachment_image_url( $logo_id, 'full' );

			if ( $logo_url ) {
				$schema['logo'] = array(
					'@type' => 'ImageObject',
					'url'   => $logo_url,
				);
			}
		}

		return $schema;
	}

	/**
	 * Get image schema.
	 *
	 * @param \WP_Post $post The post object.
	 * @return string|null Image URL or null.
	 */
	private function get_image_schema( \WP_Post $post ): ?string {
		// Try featured image first.
		if ( has_post_thumbnail( $post ) ) {
			// get_the_post_thumbnail_url() can return false (e.g. attachment missing the
			// 'large' size metadata); the declared return type is ?string, so returning it
			// verbatim triggers a TypeError fatal. Fall through to the content-image branch.
			$thumb_url = get_the_post_thumbnail_url( $post, 'large' );
			if ( $thumb_url ) {
				return $thumb_url;
			}
		}

		// Try to find first image in content.
		preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/', $post->post_content, $matches );

		if ( ! empty( $matches[1] ) ) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Get current mode.
	 *
	 * @return string Current mode.
	 */
	public function get_mode(): string {
		return $this->mode;
	}

	/**
	 * Set mode.
	 *
	 * @param string $mode New mode.
	 */
	public function set_mode( string $mode ): void {
		if ( in_array( $mode, array( self::MODE_AUTO, self::MODE_MERGE, self::MODE_FORCE ), true ) ) {
			$this->mode = $mode;
		}
	}

	/**
	 * Count words in mixed CJK and Latin content.
	 *
	 * Counts each CJK character as one word plus space/punctuation-delimited Latin/alphanumeric words.
	 *
	 * @param string $content Raw post content (HTML allowed).
	 * @return int Total word count.
	 */
	public static function count_words( string $content ): int {
		$text = trim( wp_strip_all_tags( $content ) );
		if ( '' === $text ) {
			return 0;
		}

		$cjk_pattern = '/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u';
		$cjk_count   = (int) preg_match_all( $cjk_pattern, $text );
		$non_cjk     = (string) preg_replace( $cjk_pattern, ' ', $text );
		$latin_count = (int) preg_match_all( '/[A-Za-z0-9]+(?:[\'’.-][A-Za-z0-9]+)*/u', $non_cjk );

		return $cjk_count + $latin_count;
	}

	/**
	 * Add social profile fields to user profile page.
	 *
	 * @param array $methods Existing contact methods.
	 * @return array Modified contact methods.
	 */
	public function add_author_social_fields( array $methods ): array {
		$methods['wpmind_social_twitter']  = 'X (Twitter) URL';
		$methods['wpmind_social_linkedin'] = 'LinkedIn URL';
		$methods['wpmind_social_github']   = 'GitHub URL';
		$methods['wpmind_social_weibo']    = __( '微博 URL', 'wpmind' );
		$methods['wpmind_social_facebook'] = 'Facebook URL';
		return $methods;
	}
}

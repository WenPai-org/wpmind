<?php
/**
 * 批量元数据工作流文章字段与分类标签写入 Trait.
 *
 * @package WPMind\Workflow\MetaBulk
 */

declare( strict_types=1 );

namespace WPMind\Workflow\MetaBulk;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 文章摘要、SEO 元数据、FAQ、标签与默认分类写入及还原辅助.
 */
trait FieldMutationTrait {

	/**
	 * Apply approved fields to a post (save_meta-aligned guards). Never leaves lock meta.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $applied Applied snapshot.
	 * @param array<string,mixed> $before  Before snapshot.
	 * @return true|\WP_Error
	 */
	private function apply_fields( int $post_id, array $applied, array $before ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'wpmind_meta_apply_bad_post', __( '文章不存在', 'wpmind' ) );
		}

		// 1. Excerpt (only when empty, or still equals before).
		if ( get_option( 'wpmind_auto_meta_excerpt', '1' ) === '1'
			&& '' !== trim( (string) ( $applied['excerpt'] ?? '' ) )
		) {
			$current_excerpt = (string) $post->post_excerpt;
			if ( '' === trim( $current_excerpt )
				|| (string) ( $before['excerpt'] ?? '' ) === $current_excerpt
			) {
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_excerpt' => sanitize_text_field( (string) $applied['excerpt'] ),
					)
				);
			}
		}

		// 2. Tags (only when empty, or still equals before).
		if ( get_option( 'wpmind_auto_meta_tags', '1' ) === '1'
			&& ! empty( $applied['tags'] ) && is_array( $applied['tags'] )
		) {
			$current_tags = $this->get_post_tag_names( $post_id );
			$before_tags  = $this->normalize_tags( (array) ( $before['tags'] ?? array() ) );
			if ( empty( $current_tags )
				|| $before_tags === $this->normalize_tags( $current_tags )
			) {
				$tags = array_map( 'sanitize_text_field', array_map( 'strval', $applied['tags'] ) );
				$this->set_post_tag_names( $post_id, $tags );
			}
		}

		// 3. Category (only when default-only, or still equals before).
		if ( get_option( 'wpmind_auto_meta_category', '0' ) === '1'
			&& '' !== (string) ( $applied['category'] ?? '' )
		) {
			$current_cat = (string) $this->snapshot_fields( $post_id )['category'];
			$before_cat  = (string) ( $before['category'] ?? '' );
			if ( $current_cat === $before_cat || $this->is_default_category_only( $post_id ) ) {
				$this->set_post_category_by_name( $post_id, (string) $applied['category'] );
			}
		}

		// 4. FAQ Schema.
		if ( get_option( 'wpmind_auto_meta_faq', '1' ) === '1' && ! empty( $applied['faq'] ) ) {
			update_post_meta( $post_id, '_wpmind_faq_schema', wp_json_encode( $applied['faq'] ) );
		}

		// 5. SEO description.
		if ( get_option( 'wpmind_auto_meta_seo_desc', '1' ) === '1'
			&& '' !== (string) ( $applied['seo_description'] ?? '' )
		) {
			update_post_meta(
				$post_id,
				'_wpmind_seo_description',
				sanitize_text_field( (string) $applied['seo_description'] )
			);
		}

		// 6. Tracking metadata (no lock).
		$post = get_post( $post_id );
		update_post_meta( $post_id, '_wpmind_auto_meta_source', 'auto' );
		$hash_src = $post
			? (string) $post->post_title . (string) $post->post_content
			: '';
		update_post_meta( $post_id, '_wpmind_auto_meta_hash', md5( $hash_src ) );
		$generated_at = function_exists( 'current_time' )
			? (string) current_time( 'mysql' )
			: gmdate( 'Y-m-d H:i:s' );
		update_post_meta( $post_id, '_wpmind_auto_meta_generated_at', $generated_at );
		delete_post_meta( $post_id, '_wpmind_auto_meta_lock' );

		return true;
	}

	/**
	 * Restore post fields/meta from before snapshot.
	 *
	 * Empty before values clear excerpt/tags/FAQ/SEO; tracking deleted when before.source empty.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $before  Before snapshot.
	 * @return void
	 */
	private function restore_fields( int $post_id, array $before ): void {
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_excerpt' => (string) ( $before['excerpt'] ?? '' ),
			)
		);

		$this->set_post_tag_names( $post_id, array_map( 'strval', (array) ( $before['tags'] ?? array() ) ) );

		$before_cat = (string) ( $before['category'] ?? '' );
		if ( '' === $before_cat ) {
			$this->reset_post_to_default_category( $post_id );
		} else {
			$this->set_post_category_by_name( $post_id, $before_cat );
		}

		$faq = $before['faq'] ?? array();
		if ( empty( $faq ) ) {
			delete_post_meta( $post_id, '_wpmind_faq_schema' );
		} else {
			update_post_meta( $post_id, '_wpmind_faq_schema', wp_json_encode( $faq ) );
		}

		$seo = (string) ( $before['seo_description'] ?? '' );
		if ( '' === $seo ) {
			delete_post_meta( $post_id, '_wpmind_seo_description' );
		} else {
			update_post_meta( $post_id, '_wpmind_seo_description', $seo );
		}

		$source = (string) ( $before['source'] ?? '' );
		if ( '' === $source ) {
			delete_post_meta( $post_id, '_wpmind_auto_meta_source' );
			delete_post_meta( $post_id, '_wpmind_auto_meta_hash' );
			delete_post_meta( $post_id, '_wpmind_auto_meta_generated_at' );
		} else {
			update_post_meta( $post_id, '_wpmind_auto_meta_source', $source );
		}
		delete_post_meta( $post_id, '_wpmind_auto_meta_lock' );
	}

	/**
	 * Get post tag names (WP or test stub).
	 *
	 * @param int $post_id Post ID.
	 * @return list<string>
	 */
	private function get_post_tag_names( int $post_id ): array {
		if ( function_exists( 'wp_get_post_tags' ) ) {
			$raw = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
			return is_array( $raw ) ? array_map( 'strval', $raw ) : array();
		}
		if ( isset( $GLOBALS['wpmind_test_post_tags'][ $post_id ] ) && is_array( $GLOBALS['wpmind_test_post_tags'][ $post_id ] ) ) {
			return array_map( 'strval', $GLOBALS['wpmind_test_post_tags'][ $post_id ] );
		}
		return array();
	}

	/**
	 * Set post tags (WP or test stub).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $tags    Tag names.
	 * @return void
	 */
	private function set_post_tag_names( int $post_id, array $tags ): void {
		if ( function_exists( 'wp_set_post_tags' ) ) {
			wp_set_post_tags( $post_id, $tags, false );
			return;
		}
		$GLOBALS['wpmind_test_post_tags'][ $post_id ] = $tags;
	}

	/**
	 * Whether the post has only the default category (WP) or empty (tests).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_default_category_only( int $post_id ): bool {
		if ( function_exists( 'wp_get_post_categories' ) ) {
			$cats        = wp_get_post_categories( $post_id );
			$default_cat = (int) get_option( 'default_category', 1 );
			return is_array( $cats ) && 1 === count( $cats ) && (int) $cats[0] === $default_cat;
		}
		$cat = (string) ( $GLOBALS['wpmind_test_post_categories'][ $post_id ] ?? '' );
		return '' === $cat || 'Uncategorized' === $cat;
	}

	/**
	 * Set post category by name (WP or test stub).
	 *
	 * @param int    $post_id Post ID.
	 * @param string $name    Category name.
	 * @return void
	 */
	private function set_post_category_by_name( int $post_id, string $name ): void {
		if ( function_exists( 'get_cat_ID' ) && function_exists( 'wp_set_post_categories' ) ) {
			$cat = (int) get_cat_ID( sanitize_text_field( $name ) );
			if ( $cat > 0 ) {
				wp_set_post_categories( $post_id, array( $cat ) );
			}
			return;
		}
		$GLOBALS['wpmind_test_post_categories'][ $post_id ] = $name;
	}

	/**
	 * Reset post category to default / empty.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function reset_post_to_default_category( int $post_id ): void {
		if ( function_exists( 'wp_set_post_categories' ) ) {
			$default_cat = (int) get_option( 'default_category', 1 );
			wp_set_post_categories( $post_id, array( $default_cat ) );
			return;
		}
		$GLOBALS['wpmind_test_post_categories'][ $post_id ] = '';
		$GLOBALS['wpmind_test_post_cat_ids'][ $post_id ]    = array();
	}
}

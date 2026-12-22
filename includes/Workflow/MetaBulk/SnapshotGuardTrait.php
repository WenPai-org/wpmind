<?php
/**
 * 批量元数据工作流快照与写保护 Trait.
 *
 * @package WPMind\Workflow\MetaBulk
 */

declare( strict_types=1 );

namespace WPMind\Workflow\MetaBulk;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 文章元数据需求判断、快照采集、回滚守护与字段差异比对.
 */
trait SnapshotGuardTrait {

	/**
	 * Whether a post matches the "missing meta" heuristic.
	 *
	 * @param int  $post_id      Post ID.
	 * @param bool $want_excerpt Excerpt feature on.
	 * @param bool $want_seo     SEO feature on.
	 * @param bool $want_faq     FAQ feature on.
	 * @return bool
	 */
	private function post_needs_meta( int $post_id, bool $want_excerpt, bool $want_seo, bool $want_faq ): bool {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		if ( $want_excerpt && '' === trim( (string) $post->post_excerpt ) ) {
			return true;
		}
		if ( $want_seo && '' === (string) get_post_meta( $post_id, '_wpmind_seo_description', true ) ) {
			return true;
		}
		if ( $want_faq && '' === (string) get_post_meta( $post_id, '_wpmind_faq_schema', true ) ) {
			return true;
		}
		if ( '' === (string) get_post_meta( $post_id, '_wpmind_auto_meta_source', true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Snapshot current meta fields for before/proposed storage.
	 *
	 * @param int $post_id Post ID.
	 * @return array{excerpt:string,seo_description:string,tags:list<string>,category:string,faq:list<mixed>,source:string}
	 */
	private function snapshot_fields( int $post_id ): array {
		$post    = get_post( $post_id );
		$excerpt = $post ? (string) $post->post_excerpt : '';

		$tags = array();
		if ( function_exists( 'wp_get_post_tags' ) ) {
			$raw = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
			if ( is_array( $raw ) ) {
				foreach ( $raw as $tag ) {
					$tags[] = (string) $tag;
				}
			}
		} elseif ( isset( $GLOBALS['wpmind_test_post_tags'][ $post_id ] ) && is_array( $GLOBALS['wpmind_test_post_tags'][ $post_id ] ) ) {
			$tags = array_map( 'strval', $GLOBALS['wpmind_test_post_tags'][ $post_id ] );
		}

		$category = '';
		if ( function_exists( 'wp_get_post_categories' ) ) {
			$cats = wp_get_post_categories( $post_id );
			if ( is_array( $cats ) && $cats ) {
				$cid = (int) $cats[0];
				if ( function_exists( 'get_cat_name' ) ) {
					$category = (string) get_cat_name( $cid );
				} else {
					$category = (string) $cid;
				}
			}
		} elseif ( isset( $GLOBALS['wpmind_test_post_categories'][ $post_id ] ) ) {
			$category = (string) $GLOBALS['wpmind_test_post_categories'][ $post_id ];
		}

		$faq_raw = get_post_meta( $post_id, '_wpmind_faq_schema', true );
		$faq     = array();
		if ( is_string( $faq_raw ) && '' !== $faq_raw ) {
			$decoded = json_decode( $faq_raw, true );
			if ( is_array( $decoded ) ) {
				$faq = $decoded;
			}
		} elseif ( is_array( $faq_raw ) ) {
			$faq = $faq_raw;
		}

		return array(
			'excerpt'         => $excerpt,
			'seo_description' => (string) get_post_meta( $post_id, '_wpmind_seo_description', true ),
			'tags'            => array_values( $tags ),
			'category'        => $category,
			'faq'             => $faq,
			'source'          => (string) get_post_meta( $post_id, '_wpmind_auto_meta_source', true ),
		);
	}

	/**
	 * Capture writable state for dry-run mutation guard.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>
	 */
	private function capture_writable_state( int $post_id ): array {
		$post = get_post( $post_id );
		$tags = array();
		if ( function_exists( 'wp_get_post_tags' ) ) {
			$raw  = wp_get_post_tags( $post_id, array( 'fields' => 'names' ) );
			$tags = is_array( $raw ) ? array_map( 'strval', $raw ) : array();
		} elseif ( isset( $GLOBALS['wpmind_test_post_tags'][ $post_id ] ) ) {
			$tags = array_map( 'strval', (array) $GLOBALS['wpmind_test_post_tags'][ $post_id ] );
		}
		sort( $tags );

		$cats = array();
		if ( function_exists( 'wp_get_post_categories' ) ) {
			$raw  = wp_get_post_categories( $post_id );
			$cats = is_array( $raw ) ? array_map( 'intval', $raw ) : array();
		} elseif ( isset( $GLOBALS['wpmind_test_post_cat_ids'][ $post_id ] ) ) {
			$cats = array_map( 'intval', (array) $GLOBALS['wpmind_test_post_cat_ids'][ $post_id ] );
		}
		sort( $cats );

		return array(
			'excerpt'         => $post ? (string) $post->post_excerpt : '',
			'tags'            => $tags,
			'categories'      => $cats,
			'seo_description' => (string) get_post_meta( $post_id, '_wpmind_seo_description', true ),
			'faq_schema'      => (string) get_post_meta( $post_id, '_wpmind_faq_schema', true ),
			'source'          => (string) get_post_meta( $post_id, '_wpmind_auto_meta_source', true ),
			'hash'            => (string) get_post_meta( $post_id, '_wpmind_auto_meta_hash', true ),
			'generated_at'    => (string) get_post_meta( $post_id, '_wpmind_auto_meta_generated_at', true ),
			'lock'            => (string) get_post_meta( $post_id, '_wpmind_auto_meta_lock', true ),
		);
	}

	/**
	 * Restore post fields/meta if dry-run mutated them. Returns true if a mutation was found.
	 *
	 * @param int                 $post_id Post ID.
	 * @param array<string,mixed> $guard   Captured state.
	 * @return bool
	 */
	private function restore_if_mutated( int $post_id, array $guard ): bool {
		$after   = $this->capture_writable_state( $post_id );
		$mutated = false;

		if ( (string) $after['excerpt'] !== (string) $guard['excerpt'] ) {
			$mutated = true;
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_excerpt' => (string) $guard['excerpt'],
				)
			);
		}

		if ( (array) $after['tags'] !== (array) $guard['tags'] ) {
			$mutated = true;
			if ( function_exists( 'wp_set_post_tags' ) ) {
				wp_set_post_tags( $post_id, (array) $guard['tags'], false );
			} else {
				$GLOBALS['wpmind_test_post_tags'][ $post_id ] = (array) $guard['tags'];
			}
		}

		if ( (array) $after['categories'] !== (array) $guard['categories'] ) {
			$mutated = true;
			if ( function_exists( 'wp_set_post_categories' ) ) {
				wp_set_post_categories( $post_id, (array) $guard['categories'] );
			} else {
				$GLOBALS['wpmind_test_post_cat_ids'][ $post_id ] = (array) $guard['categories'];
			}
		}

		foreach (
			array(
				'_wpmind_seo_description'        => 'seo_description',
				'_wpmind_faq_schema'             => 'faq_schema',
				'_wpmind_auto_meta_source'       => 'source',
				'_wpmind_auto_meta_hash'         => 'hash',
				'_wpmind_auto_meta_generated_at' => 'generated_at',
				'_wpmind_auto_meta_lock'         => 'lock',
			) as $meta_key => $guard_key
		) {
			$before_val = (string) ( $guard[ $guard_key ] ?? '' );
			$after_val  = (string) ( $after[ $guard_key ] ?? '' );
			if ( $before_val === $after_val ) {
				continue;
			}
			$mutated = true;
			if ( '' === $before_val ) {
				delete_post_meta( $post_id, $meta_key );
			} else {
				update_post_meta( $post_id, $meta_key, $before_val );
			}
		}

		return $mutated;
	}


	/**
	 * Coerce a snapshot value to the Meta array shape.
	 *
	 * @param mixed $value Raw snapshot.
	 * @return array{excerpt:string,seo_description:string,tags:list<string>,category:string,faq:list<mixed>,source:string}
	 */
	private function as_snapshot_array( $value ): array {
		if ( ! is_array( $value ) ) {
			$value = array();
		}
		$tags = array();
		if ( ! empty( $value['tags'] ) && is_array( $value['tags'] ) ) {
			foreach ( $value['tags'] as $tag ) {
				$tags[] = (string) $tag;
			}
		}
		$faq = array();
		if ( ! empty( $value['faq'] ) && is_array( $value['faq'] ) ) {
			$faq = $value['faq'];
		}
		return array(
			'excerpt'         => (string) ( $value['excerpt'] ?? '' ),
			'seo_description' => (string) ( $value['seo_description'] ?? '' ),
			'tags'            => $tags,
			'category'        => (string) ( $value['category'] ?? '' ),
			'faq'             => $faq,
			'source'          => (string) ( $value['source'] ?? '' ),
		);
	}

	/**
	 * Field keys that apply_fields would attempt to write.
	 *
	 * @param array<string,mixed> $applied Applied snapshot.
	 * @param array<string,mixed> $before  Before snapshot.
	 * @param array<string,mixed> $current Current snapshot.
	 * @return list<string>
	 */
	private function writable_field_keys( array $applied, array $before, array $current ): array {
		// Intended write keys from options + applied payload (ignore current empty-guards).
		// Empty/default guards live in apply_fields; concurrency compares these vs before.
		unset( $before, $current );
		$keys = array();

		if ( get_option( 'wpmind_auto_meta_excerpt', '1' ) === '1'
			&& '' !== trim( (string) ( $applied['excerpt'] ?? '' ) )
		) {
			$keys[] = 'excerpt';
		}

		if ( get_option( 'wpmind_auto_meta_tags', '1' ) === '1'
			&& ! empty( $applied['tags'] ) && is_array( $applied['tags'] )
		) {
			$keys[] = 'tags';
		}

		if ( get_option( 'wpmind_auto_meta_category', '0' ) === '1'
			&& '' !== (string) ( $applied['category'] ?? '' )
		) {
			$keys[] = 'category';
		}

		if ( get_option( 'wpmind_auto_meta_faq', '1' ) === '1' && ! empty( $applied['faq'] ) ) {
			$keys[] = 'faq';
		}

		if ( get_option( 'wpmind_auto_meta_seo_desc', '1' ) === '1'
			&& '' !== (string) ( $applied['seo_description'] ?? '' )
		) {
			$keys[] = 'seo_description';
		}

		$unique = array();
		foreach ( array_unique( $keys ) as $key ) {
			$unique[] = (string) $key;
		}
		return $unique;
	}

	/**
	 * Whether snapshots differ on any of the given keys.
	 *
	 * @param array $a    Left snapshot.
	 * @param array $b    Right snapshot.
	 * @param array $keys Keys to compare.
	 * @return bool
	 */
	private function snapshots_differ_on( array $a, array $b, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( 'tags' === $key ) {
				if ( $this->normalize_tags( (array) ( $a['tags'] ?? array() ) )
					!== $this->normalize_tags( (array) ( $b['tags'] ?? array() ) ) ) {
					return true;
				}
				continue;
			}
			if ( 'faq' === $key ) {
				$left  = wp_json_encode( $a['faq'] ?? array() );
				$right = wp_json_encode( $b['faq'] ?? array() );
				if ( (string) $left !== (string) $right ) {
					return true;
				}
				continue;
			}
			if ( (string) ( $a[ $key ] ?? '' ) !== (string) ( $b[ $key ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalize tag list for comparison.
	 *
	 * @param array<int|string,mixed> $tags Tags.
	 * @return list<string>
	 */
	private function normalize_tags( array $tags ): array {
		$out = array();
		foreach ( $tags as $tag ) {
			$out[] = (string) $tag;
		}
		sort( $out );
		return $out;
	}
}

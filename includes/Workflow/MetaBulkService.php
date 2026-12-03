<?php
/**
 * Meta bulk workflow: scan → task → dry-run → review → apply → undo.
 *
 * @package WPMind\Workflow
 * @since 0.14.0
 */

declare(strict_types=1);

namespace WPMind\Workflow;

use WPMind\Modules\AutoMeta\MetaGenerator;
use WPMind\Workflow\MetaBulk\MetaBulkReviewApplyTrait;
use WPMind\Workflow\MetaBulk\MetaBulkSnapshotTrait;
use WPMind\Workflow\MetaBulk\MetaBulkPostWriterTrait;

/**
 * Meta bulk create + dry-run + review/apply/undo service.
 *
 * @since 0.14.0
 */
final class MetaBulkService {

	use MetaBulkReviewApplyTrait;
	use MetaBulkSnapshotTrait;
	use MetaBulkPostWriterTrait;

	/**
	 * Max candidates per meta_bulk task.
	 */
	public const MAX_CANDIDATES = 50;

	/**
	 * Items processed per dry-run AJAX round.
	 */
	public const DRY_RUN_BATCH = 5;

	/**
	 * Items applied per apply AJAX round.
	 */
	public const APPLY_BATCH = 5;

	/**
	 * Approximate max_tokens per generate_all_meta call.
	 */
	public const ESTIMATED_TOKENS_PER_CALL = 800;

	/**
	 * Task repository.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $repo;

	/**
	 * Constructor.
	 *
	 * @param TaskRepository|null $repo Repository.
	 */
	public function __construct( ?TaskRepository $repo = null ) {
		$this->repo = $repo ?? new TaskRepository();
	}

	/**
	 * Find published posts that look like they are missing Auto Meta.
	 *
	 * Heuristic (any one qualifies): empty excerpt (if excerpt on), missing SEO
	 * desc (if on), missing FAQ (if on), or no `_wpmind_auto_meta_source`.
	 * Excludes posts with `_wpmind_auto_meta_lock=1`.
	 *
	 * @param int $limit Max IDs (capped at MAX_CANDIDATES).
	 * @return list<int>
	 */
	public function find_candidate_post_ids( int $limit = self::MAX_CANDIDATES ): array {
		$limit = max( 1, min( self::MAX_CANDIDATES, $limit ) );
		$types = get_option( 'wpmind_auto_meta_post_types', array( 'post', 'page' ) );
		if ( ! is_array( $types ) || ! $types ) {
			$types = array( 'post', 'page' );
		}

		$want_excerpt = get_option( 'wpmind_auto_meta_excerpt', '1' ) === '1';
		$want_seo     = get_option( 'wpmind_auto_meta_seo_desc', '1' ) === '1';
		$want_faq     = get_option( 'wpmind_auto_meta_faq', '1' ) === '1';

		$ids = array();
		foreach ( $types as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' === $type ) {
				continue;
			}
			$found = get_posts(
				array(
					'post_type'              => $type,
					'post_status'            => 'publish',
					'posts_per_page'         => $limit + 1,
					'fields'                 => 'ids',
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $found as $pid ) {
				$ids[] = (int) $pid;
			}
		}

		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );

		$candidates = array();
		foreach ( $ids as $pid ) {
			if ( '1' === (string) get_post_meta( $pid, '_wpmind_auto_meta_lock', true ) ) {
				continue;
			}
			if ( ! $this->post_needs_meta( $pid, $want_excerpt, $want_seo, $want_faq ) ) {
				continue;
			}
			$candidates[] = $pid;
			if ( count( $candidates ) > $limit ) {
				break;
			}
		}

		$capped = count( $candidates ) > $limit;
		if ( $capped ) {
			$candidates = array_slice( $candidates, 0, $limit );
		}

		$GLOBALS['wpmind_meta_bulk_last_capped'] = $capped;

		return $candidates;
	}

	/**
	 * Create a meta_bulk task from current missing-meta scan.
	 *
	 * @param int|null $limit Optional candidate cap.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create_task_from_scan( ?int $limit = null ) {
		$limit  = $limit ?? self::MAX_CANDIDATES;
		$ids    = $this->find_candidate_post_ids( $limit );
		$capped = ! empty( $GLOBALS['wpmind_meta_bulk_last_capped'] );
		$count  = count( $ids );

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = array(
				'object_id'   => $id,
				'before'      => $this->snapshot_fields( $id ),
				'proposed'    => array(),
				'item_status' => TaskRepository::ITEM_PENDING,
			);
		}

		return $this->repo->create_task(
			array(
				'type'    => TaskRepository::TYPE_META_BULK,
				'status'  => TaskRepository::STATUS_DRAFT,
				'items'   => $items,
				'summary' => array(
					'candidates'           => $count,
					'previewed'            => 0,
					'errors'               => 0,
					'capped'               => $capped,
					'limit'                => self::MAX_CANDIDATES,
					'estimated_calls'      => $count,
					'estimated_max_tokens' => $count * self::ESTIMATED_TOKENS_PER_CALL,
				),
			)
		);
	}

	/**
	 * Dry-run a batch: write proposed meta into task items only (never post fields/meta).
	 *
	 * @param int $task_id    Task ID.
	 * @param int $batch_size Batch size.
	 * @return array{task:array<string,mixed>,processed:int,errors:int,done:bool}|\WP_Error
	 */
	public function dry_run_batch( int $task_id, int $batch_size = self::DRY_RUN_BATCH ) {
		$task = $this->repo->get_task( $task_id );
		if ( ! $task ) {
			return new \WP_Error( 'wpmind_task_not_found', __( '任务不存在', 'wpmind' ) );
		}
		if ( TaskRepository::TYPE_META_BULK !== ( $task['type'] ?? '' ) ) {
			return new \WP_Error( 'wpmind_task_wrong_type', __( '不是 Meta 批量任务', 'wpmind' ) );
		}

		$batch_size = max( 1, min( 20, $batch_size ) );
		$pending    = array();
		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_PENDING === ( $item['item_status'] ?? '' ) ) {
				$pending[] = $item;
			}
		}

		$slice     = array_slice( $pending, 0, $batch_size );
		$processed = 0;
		$errors    = 0;
		$updates   = array();

		if ( ! class_exists( MetaGenerator::class ) ) {
			$autoload = dirname( __DIR__, 2 ) . '/modules/auto-meta/includes/MetaGenerator.php';
			if ( is_readable( $autoload ) ) {
				require_once $autoload;
			}
		}
		$generator = new MetaGenerator();

		foreach ( $slice as $item ) {
			$oid    = (int) $item['object_id'];
			$guard  = $this->capture_writable_state( $oid );
			$before = is_array( $item['before'] ?? null )
				? $item['before']
				: $this->snapshot_fields( $oid );

			$result = $generator->preview_meta( $oid );

			$restored = $this->restore_if_mutated( $oid, $guard );
			if ( $restored ) {
				++$errors;
				$updates[] = array(
					'object_id'     => $oid,
					'before'        => $before,
					'proposed'      => array(),
					'item_status'   => TaskRepository::ITEM_ERROR,
					'error_message' => __( '预演意外改写了文章 Meta，已还原', 'wpmind' ),
				);
				continue;
			}

			if ( is_wp_error( $result ) ) {
				++$errors;
				$updates[] = array(
					'object_id'     => $oid,
					'before'        => $before,
					'proposed'      => array(),
					'item_status'   => TaskRepository::ITEM_ERROR,
					'error_message' => $result->get_error_message(),
				);
				continue;
			}

			++$processed;
			$updates[] = array(
				'object_id'   => $oid,
				'before'      => $before,
				'proposed'    => $result,
				'item_status' => TaskRepository::ITEM_PREVIEWED,
			);
		}

		if ( $updates ) {
			$updated = $this->repo->add_or_update_items( $task_id, $updates );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$task = $updated;
		}

		$this->repo->update_task(
			$task_id,
			array( 'status' => TaskRepository::STATUS_DRY_RUN )
		);
		$task = $this->repo->get_task( $task_id );
		if ( ! $task ) {
			return new \WP_Error( 'wpmind_task_missing', __( '任务读取失败', 'wpmind' ) );
		}

		$still_pending = 0;
		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_PENDING === ( $item['item_status'] ?? '' ) ) {
				++$still_pending;
			}
		}

		return array(
			'task'      => $task,
			'processed' => $processed,
			'errors'    => $errors,
			'done'      => 0 === $still_pending,
		);
	}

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
	 * Require an existing meta_bulk task.
	 *
	 * @param int $task_id Task ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function require_meta_bulk( int $task_id ) {
		$task = $this->repo->get_task( $task_id );
		if ( ! $task ) {
			return new \WP_Error( 'wpmind_task_not_found', __( '任务不存在', 'wpmind' ) );
		}
		if ( TaskRepository::TYPE_META_BULK !== ( $task['type'] ?? '' ) ) {
			return new \WP_Error( 'wpmind_task_wrong_type', __( '不是 Meta 批量任务', 'wpmind' ) );
		}
		return $task;
	}

}

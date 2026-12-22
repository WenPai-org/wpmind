<?php
/**
 * 批量元数据工作流审核、写入与撤销 Trait.
 *
 * @package WPMind\Workflow\MetaBulk
 */

declare( strict_types=1 );

namespace WPMind\Workflow\MetaBulk;

use WPMind\Workflow\TaskRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 待审流转、审核决策、批量应用与撤销回滚逻辑.
 */
trait ReviewAndApplyTrait {

	/**
	 * Move task from dry_run to pending_review when no pending items remain.
	 *
	 * @param int $task_id Task ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function mark_pending_review( int $task_id ) {
		$task = $this->require_meta_bulk( $task_id );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		$status = (string) ( $task['status'] ?? '' );
		if ( TaskRepository::STATUS_PENDING_REVIEW === $status ) {
			return $task;
		}
		if ( TaskRepository::STATUS_DRY_RUN !== $status ) {
			return new \WP_Error( 'wpmind_task_bad_status', __( '仅预演完成的任务可提交审核', 'wpmind' ) );
		}

		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_PENDING === ( $item['item_status'] ?? '' ) ) {
				return new \WP_Error( 'wpmind_task_still_pending', __( '仍有未预览项，无法提交审核', 'wpmind' ) );
			}
		}

		return $this->repo->update_task(
			$task_id,
			array( 'status' => TaskRepository::STATUS_PENDING_REVIEW )
		);
	}

	/**
	 * Approve or reject previewed (or already-approved) items.
	 *
	 * @param int              $task_id   Task ID.
	 * @param array<int,mixed> $decisions Decisions (object_id, decision, optional applied array).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function review_items( int $task_id, array $decisions ) {
		$task = $this->require_meta_bulk( $task_id );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		$by_id = array();
		foreach ( $task['items'] as $item ) {
			$by_id[ (int) $item['object_id'] ] = $item;
		}

		$updates = array();
		foreach ( $decisions as $decision ) {
			if ( ! is_array( $decision ) ) {
				continue;
			}
			$oid  = (int) ( $decision['object_id'] ?? 0 );
			$verb = sanitize_key( (string) ( $decision['decision'] ?? '' ) );
			if ( $oid <= 0 || ! isset( $by_id[ $oid ] ) ) {
				return new \WP_Error( 'wpmind_review_bad_item', __( '审核项无效', 'wpmind' ) );
			}
			if ( ! in_array( $verb, array( 'approve', 'reject' ), true ) ) {
				return new \WP_Error( 'wpmind_review_bad_decision', __( '审核决定无效', 'wpmind' ) );
			}

			$item   = $by_id[ $oid ];
			$status = (string) ( $item['item_status'] ?? '' );
			$ok     = in_array(
				$status,
				array(
					TaskRepository::ITEM_PREVIEWED,
					TaskRepository::ITEM_APPROVED,
				),
				true
			);
			if ( ! $ok ) {
				return new \WP_Error(
					'wpmind_review_bad_status',
					sprintf(
						/* translators: %d: post ID */
						__( '文章 %d 当前状态不可审核', 'wpmind' ),
						$oid
					)
				);
			}

			$before   = $this->as_snapshot_array( $item['before'] ?? array() );
			$proposed = $this->as_snapshot_array( $item['proposed'] ?? array() );

			if ( 'reject' === $verb ) {
				$updates[] = array(
					'object_id'   => $oid,
					'before'      => $before,
					'proposed'    => $proposed,
					'item_status' => TaskRepository::ITEM_REJECTED,
				);
				continue;
			}

			$applied = array_key_exists( 'applied', $decision ) && is_array( $decision['applied'] )
				? $this->as_snapshot_array( $decision['applied'] )
				: $proposed;

			$updates[] = array(
				'object_id'   => $oid,
				'before'      => $before,
				'proposed'    => $proposed,
				'applied'     => $applied,
				'item_status' => TaskRepository::ITEM_APPROVED,
			);
		}

		if ( ! $updates ) {
			return new \WP_Error( 'wpmind_review_empty', __( '没有可审核的项', 'wpmind' ) );
		}

		$header_status = (string) ( $task['status'] ?? '' );
		if ( TaskRepository::STATUS_DRY_RUN === $header_status ) {
			$still_pending = false;
			foreach ( $task['items'] as $item ) {
				if ( TaskRepository::ITEM_PENDING === ( $item['item_status'] ?? '' ) ) {
					$still_pending = true;
					break;
				}
			}
			if ( ! $still_pending ) {
				$this->repo->update_task(
					$task_id,
					array( 'status' => TaskRepository::STATUS_PENDING_REVIEW )
				);
			}
		}

		return $this->repo->add_or_update_items( $task_id, $updates );
	}

	/**
	 * Write approved items to post fields/meta (batched).
	 *
	 * Concurrent before mismatch on writable fields → ITEM_ERROR (no silent overwrite).
	 *
	 * @param int $task_id    Task ID.
	 * @param int $batch_size Batch size.
	 * @return array{task:array<string,mixed>,processed:int,errors:int,done:bool}|\WP_Error
	 */
	public function apply_approved( int $task_id, int $batch_size = self::APPLY_BATCH ) {
		$task = $this->require_meta_bulk( $task_id );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		$batch_size = max( 1, min( 20, $batch_size ) );
		$approved   = array();
		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_APPROVED === ( $item['item_status'] ?? '' ) ) {
				$approved[] = $item;
			}
		}

		$slice     = array_slice( $approved, 0, $batch_size );
		$processed = 0;
		$errors    = 0;
		$updates   = array();

		foreach ( $slice as $item ) {
			$oid      = (int) $item['object_id'];
			$before   = $this->as_snapshot_array( $item['before'] ?? array() );
			$proposed = $this->as_snapshot_array( $item['proposed'] ?? array() );
			$applied  = array_key_exists( 'applied', $item ) && is_array( $item['applied'] )
				? $this->as_snapshot_array( $item['applied'] )
				: $proposed;

			$current = $this->snapshot_fields( $oid );
			$keys    = $this->writable_field_keys( $applied, $before, $current );

			if ( $this->snapshots_differ_on( $current, $before, $keys ) ) {
				++$errors;
				$updates[] = array(
					'object_id'     => $oid,
					'before'        => $before,
					'proposed'      => $proposed,
					'applied'       => $applied,
					'item_status'   => TaskRepository::ITEM_ERROR,
					'error_message' => __( '文章 Meta 已变更，跳过写入以防覆盖', 'wpmind' ),
				);
				continue;
			}

			$write = $this->apply_fields( $oid, $applied, $before );
			if ( is_wp_error( $write ) ) {
				++$errors;
				$updates[] = array(
					'object_id'     => $oid,
					'before'        => $before,
					'proposed'      => $proposed,
					'applied'       => $applied,
					'item_status'   => TaskRepository::ITEM_APPROVED,
					'error_message' => $write->get_error_message(),
				);
				continue;
			}

			++$processed;
			$updates[] = array(
				'object_id'   => $oid,
				'before'      => $before,
				'proposed'    => $proposed,
				'applied'     => $applied,
				'applied_at'  => gmdate( 'Y-m-d H:i:s' ),
				'item_status' => TaskRepository::ITEM_APPLIED,
			);
		}

		if ( $updates ) {
			$updated = $this->repo->add_or_update_items( $task_id, $updates );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$task = $updated;
		} else {
			$task = $this->repo->get_task( $task_id );
			if ( ! $task ) {
				return new \WP_Error( 'wpmind_task_missing', __( '任务读取失败', 'wpmind' ) );
			}
		}

		$still_approved = 0;
		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_APPROVED === ( $item['item_status'] ?? '' ) ) {
				++$still_approved;
			}
		}

		$done = 0 === $still_approved;
		if ( $done ) {
			$this->repo->update_task(
				$task_id,
				array( 'status' => TaskRepository::STATUS_APPLIED )
			);
			$task = $this->repo->get_task( $task_id );
			if ( ! $task ) {
				return new \WP_Error( 'wpmind_task_missing', __( '任务读取失败', 'wpmind' ) );
			}
		}

		return array(
			'task'      => $task,
			'processed' => $processed,
			'errors'    => $errors,
			'done'      => $done,
		);
	}

	/**
	 * Restore applied items' fields/meta to before snapshot.
	 *
	 * If current values differ from applied on restored fields, skip that item.
	 *
	 * @param int            $task_id    Task ID.
	 * @param list<int>|null $object_ids Optional subset; null = all applied.
	 * @return array{task:array<string,mixed>,processed:int,errors:int}|\WP_Error
	 */
	public function undo_applied( int $task_id, ?array $object_ids = null ) {
		$task = $this->require_meta_bulk( $task_id );
		if ( is_wp_error( $task ) ) {
			return $task;
		}

		$filter = null;
		if ( null !== $object_ids ) {
			$filter = array();
			foreach ( $object_ids as $id ) {
				$filter[ (int) $id ] = true;
			}
		}

		$processed = 0;
		$errors    = 0;
		$updates   = array();

		foreach ( $task['items'] as $item ) {
			if ( TaskRepository::ITEM_APPLIED !== ( $item['item_status'] ?? '' ) ) {
				continue;
			}
			$oid = (int) $item['object_id'];
			if ( null !== $filter && ! isset( $filter[ $oid ] ) ) {
				continue;
			}

			$before   = $this->as_snapshot_array( $item['before'] ?? array() );
			$proposed = $this->as_snapshot_array( $item['proposed'] ?? array() );
			$applied  = array_key_exists( 'applied', $item ) && is_array( $item['applied'] )
				? $this->as_snapshot_array( $item['applied'] )
				: $proposed;
			$current  = $this->snapshot_fields( $oid );

			// Guard: if user changed fields after apply, skip.
			// Skip 'source' (tracking): apply always writes source=auto while proposed may omit it.
			$check_keys = array( 'excerpt', 'seo_description', 'tags', 'category', 'faq' );
			if ( $this->snapshots_differ_on( $current, $applied, $check_keys ) ) {
				++$errors;
				$row = array(
					'object_id'     => $oid,
					'before'        => $before,
					'proposed'      => $proposed,
					'applied'       => $applied,
					'item_status'   => TaskRepository::ITEM_APPLIED,
					'error_message' => __( '文章 Meta 已变更，跳过撤销', 'wpmind' ),
				);
				if ( ! empty( $item['applied_at'] ) ) {
					$row['applied_at'] = (string) $item['applied_at'];
				}
				$updates[] = $row;
				continue;
			}

			$this->restore_fields( $oid, $before );

			++$processed;
			$row = array(
				'object_id'   => $oid,
				'before'      => $before,
				'proposed'    => $proposed,
				'applied'     => $applied,
				'item_status' => TaskRepository::ITEM_UNDONE,
			);
			if ( ! empty( $item['applied_at'] ) ) {
				$row['applied_at'] = (string) $item['applied_at'];
			}
			$updates[] = $row;
		}

		if ( $updates ) {
			$updated = $this->repo->add_or_update_items( $task_id, $updates );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
			$task = $updated;
		}

		return array(
			'task'      => $task,
			'processed' => $processed,
			'errors'    => $errors,
		);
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

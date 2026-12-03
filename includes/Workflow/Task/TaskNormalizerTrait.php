<?php
/**
 * TaskRepository status validation, JSON decoding, item/summary normalization, and title helpers.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Workflow\Task;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait TaskNormalizerTrait {

	/**
	 * Whether status is allowed.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	private function is_valid_status( string $status ): bool {
		return in_array(
			$status,
			array(
				self::STATUS_DRAFT,
				self::STATUS_DRY_RUN,
				self::STATUS_PENDING_REVIEW,
				self::STATUS_APPLIED,
				self::STATUS_CANCELLED,
			),
			true
		);
	}

	/**
	 * Decode JSON/array meta into an associative array.
	 *
	 * @param mixed $raw Raw JSON or array.
	 * @return array<string,mixed>
	 */
	private function decode_array( $raw ): array {
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			return is_array( $decoded ) ? $decoded : array();
		}
		return array();
	}

	/**
	 * Decode JSON/array meta into a list.
	 *
	 * @param mixed $raw Raw JSON or array.
	 * @return list<mixed>
	 */
	private function decode_list( $raw ): array {
		$arr = $this->decode_array( $raw );
		return array_values( $arr );
	}

	/**
	 * Normalize task items.
	 *
	 * @param array<int|string,mixed> $items Items.
	 * @return list<array<string,mixed>>
	 */
	private function normalize_items( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$oid = (int) ( $item['object_id'] ?? 0 );
			if ( $oid <= 0 ) {
				continue;
			}
			$status = sanitize_key( (string) ( $item['item_status'] ?? self::ITEM_PENDING ) );
			if ( ! in_array(
				$status,
				array(
					self::ITEM_PENDING,
					self::ITEM_PREVIEWED,
					self::ITEM_SKIPPED,
					self::ITEM_ERROR,
					self::ITEM_APPROVED,
					self::ITEM_REJECTED,
					self::ITEM_APPLIED,
					self::ITEM_UNDONE,
				),
				true
			) ) {
				$status = self::ITEM_PENDING;
			}
			$row = array(
				'object_id'   => $oid,
				'before'      => $this->normalize_snapshot_value( $item['before'] ?? '' ),
				'proposed'    => $this->normalize_snapshot_value( $item['proposed'] ?? '' ),
				'item_status' => $status,
			);
			if ( array_key_exists( 'applied', $item ) ) {
				$row['applied'] = $this->normalize_snapshot_value( $item['applied'] );
			}
			if ( ! empty( $item['applied_at'] ) ) {
				$row['applied_at'] = sanitize_text_field( (string) $item['applied_at'] );
			}
			if ( ! empty( $item['error_message'] ) ) {
				$row['error_message'] = sanitize_text_field( (string) $item['error_message'] );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Keep string snapshots (Alt) or array snapshots (Meta); never cast array to "Array".
	 *
	 * @param mixed $value Raw before/proposed/applied.
	 * @return string|array<string,mixed>
	 */
	private function normalize_snapshot_value( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( null === $value ) {
			return '';
		}
		return (string) $value;
	}

	/**
	 * Normalize summary counters from items.
	 *
	 * @param array<string,mixed>       $summary Summary.
	 * @param list<array<string,mixed>> $items   Items.
	 * @return array<string,mixed>
	 */
	private function normalize_summary( array $summary, array $items ): array {
		$candidates = (int) ( $summary['candidates'] ?? count( $items ) );
		$previewed  = 0;
		$errors     = 0;
		$approved   = 0;
		$rejected   = 0;
		$applied    = 0;
		$undone     = 0;
		foreach ( $items as $item ) {
			$status = (string) ( $item['item_status'] ?? '' );
			if ( self::ITEM_PREVIEWED === $status ) {
				++$previewed;
			}
			if ( self::ITEM_ERROR === $status ) {
				++$errors;
			}
			if ( self::ITEM_APPROVED === $status ) {
				++$approved;
			}
			if ( self::ITEM_REJECTED === $status ) {
				++$rejected;
			}
			if ( self::ITEM_APPLIED === $status ) {
				++$applied;
			}
			if ( self::ITEM_UNDONE === $status ) {
				++$undone;
			}
		}
		$out = array(
			'candidates' => max( $candidates, count( $items ) ),
			'previewed'  => $previewed,
			'errors'     => $errors,
			'approved'   => $approved,
			'rejected'   => $rejected,
			'applied'    => $applied,
			'undone'     => $undone,
			'capped'     => ! empty( $summary['capped'] ),
			'limit'      => isset( $summary['limit'] ) ? (int) $summary['limit'] : null,
		);
		if ( isset( $summary['estimated_calls'] ) ) {
			$out['estimated_calls'] = (int) $summary['estimated_calls'];
		}
		if ( isset( $summary['estimated_max_tokens'] ) ) {
			$out['estimated_max_tokens'] = (int) $summary['estimated_max_tokens'];
		}
		return $out;
	}

	/**
	 * Build a short post title for the task.
	 *
	 * @param string              $type    Task type.
	 * @param array<string,mixed> $summary Summary.
	 * @return string
	 */
	private function title_for( string $type, array $summary ): string {
		$n = (int) ( $summary['candidates'] ?? 0 );
		if ( self::TYPE_ALT_BULK === $type ) {
			return sprintf(
				/* translators: %d: candidate count */
				__( 'Alt 批量任务（%d）', 'wpmind' ),
				$n
			);
		}
		if ( self::TYPE_META_BULK === $type ) {
			return sprintf(
				/* translators: %d: candidate count */
				__( 'Meta 批量任务（%d）', 'wpmind' ),
				$n
			);
		}
		return sprintf(
			/* translators: 1: type, 2: count */
			__( '任务 %1$s（%2$d）', 'wpmind' ),
			$type,
			$n
		);
	}
}

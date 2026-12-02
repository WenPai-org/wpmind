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

require_once __DIR__ . '/MetaBulkScanTrait.php';
require_once __DIR__ . '/MetaBulkApplyTrait.php';
require_once __DIR__ . '/MetaBulkSnapshotTrait.php';
require_once __DIR__ . '/MetaBulkFieldWriterTrait.php';

/**
 * Meta bulk create + dry-run + review/apply/undo service.
 *
 * @since 0.14.0
 */
final class MetaBulkService {

	use MetaBulkScanTrait;
	use MetaBulkApplyTrait;
	use MetaBulkSnapshotTrait;
	use MetaBulkFieldWriterTrait;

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
}

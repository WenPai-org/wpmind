<?php
/**
 * Wave 28 M-113 modularity regression check for MetaBulkService & WenpaiCloud.
 *
 * Verifies:
 * 1. php -l passes on both thin main classes and all 6 extracted Traits.
 * 2. Line budgets: main classes <= 250L, all 8 files <= 500L, zero eval().
 * 3. Direct require_once loading (without Composer autoload) and Reflection
 *    completeness for constants, traits, and method visibility/modifiers.
 *
 * @package WPMind
 */

declare(strict_types=1);

$root = dirname( __DIR__, 2 );
$fail = 0;

$assert = static function ( bool $cond, string $label ) use ( &$fail ): void {
	if ( $cond ) {
		echo "ok  {$label}\n";
		return;
	}
	++$fail;
	fwrite( STDERR, "FAIL {$label}\n" );
};

$files = [
	'includes/Workflow/MetaBulkService.php'             => 250,
	'includes/Workflow/MetaBulkScanDryRunTrait.php'     => 500,
	'includes/Workflow/MetaBulkReviewApplyTrait.php'    => 500,
	'includes/Workflow/MetaBulkFieldsTrait.php'         => 500,
	'includes/Provider/WenpaiCloud.php'                 => 250,
	'includes/Provider/WenpaiCloudConfigTrait.php'      => 500,
	'includes/Provider/WenpaiCloudStatusBalanceTrait.php' => 500,
	'includes/Provider/WenpaiCloudLockingTrait.php'     => 500,
];

foreach ( $files as $rel => $budget ) {
	$full = $root . '/' . $rel;
	$assert( is_file( $full ), "exists: {$rel}" );
	if ( ! is_file( $full ) ) {
		continue;
	}

	$lines = count( file( $full ) );
	$assert( $lines <= $budget, "line budget ({$lines} <= {$budget}): {$rel}" );

	$src = (string) file_get_contents( $full );
	$assert( ! preg_match( '/\beval\s*\(/i', $src ), "no eval(): {$rel}" );

	$cmd  = escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $full ) . ' 2>&1';
	$out  = [];
	$code = 0;
	exec( $cmd, $out, $code );
	$assert( 0 === $code, "php -l clean: {$rel}" );
}

// Direct require_once without Composer autoload.
require_once $root . '/includes/Workflow/TaskRepository.php';
require_once $root . '/includes/Workflow/MetaBulkService.php';
require_once $root . '/includes/Provider/WenpaiCloud.php';

$assert( class_exists( \WPMind\Workflow\MetaBulkService::class, false ), 'class loaded: MetaBulkService' );
$assert( class_exists( \WPMind\Provider\WenpaiCloud::class, false ), 'class loaded: WenpaiCloud' );

// Reflection checks for MetaBulkService.
$mb_ref = new ReflectionClass( \WPMind\Workflow\MetaBulkService::class );
$assert( $mb_ref->isFinal(), 'MetaBulkService is final' );

$mb_traits = $mb_ref->getTraitNames();
foreach ( [
	\WPMind\Workflow\MetaBulkScanDryRunTrait::class,
	\WPMind\Workflow\MetaBulkReviewApplyTrait::class,
	\WPMind\Workflow\MetaBulkFieldsTrait::class,
] as $trait ) {
	$assert( in_array( $trait, $mb_traits, true ), "MetaBulkService uses {$trait}" );
}

foreach ( [ 'MAX_CANDIDATES', 'DRY_RUN_BATCH', 'APPLY_BATCH', 'ESTIMATED_TOKENS_PER_CALL' ] as $const_name ) {
	$assert( $mb_ref->hasConstant( $const_name ), "MetaBulkService::{$const_name}" );
}

$mb_methods = [
	'__construct'                    => 'public',
	'find_candidate_post_ids'        => 'public',
	'create_task_from_scan'          => 'public',
	'dry_run_batch'                  => 'public',
	'post_needs_meta'                => 'private',
	'snapshot_fields'                => 'private',
	'capture_writable_state'         => 'private',
	'restore_if_mutated'             => 'private',
	'mark_pending_review'            => 'public',
	'review_items'                   => 'public',
	'apply_approved'                 => 'public',
	'undo_applied'                   => 'public',
	'require_meta_bulk'              => 'private',
	'as_snapshot_array'              => 'private',
	'writable_field_keys'            => 'private',
	'snapshots_differ_on'            => 'private',
	'normalize_tags'                 => 'private',
	'apply_fields'                   => 'private',
	'restore_fields'                 => 'private',
	'get_post_tag_names'             => 'private',
	'set_post_tag_names'             => 'private',
	'is_default_category_only'       => 'private',
	'set_post_category_by_name'      => 'private',
	'reset_post_to_default_category' => 'private',
];

foreach ( $mb_methods as $method => $vis ) {
	$has = $mb_ref->hasMethod( $method );
	$assert( $has, "MetaBulkService::{$method} exists" );
	if ( $has ) {
		$m = $mb_ref->getMethod( $method );
		$ok_vis = 'public' === $vis ? $m->isPublic() : $m->isPrivate();
		$assert( $ok_vis, "MetaBulkService::{$method} visibility={$vis}" );
	}
}

// Reflection checks for WenpaiCloud.
$wc_ref = new ReflectionClass( \WPMind\Provider\WenpaiCloud::class );
$assert( $wc_ref->isFinal(), 'WenpaiCloud is final' );

$wc_traits = $wc_ref->getTraitNames();
foreach ( [
	\WPMind\Provider\WenpaiCloudConfigTrait::class,
	\WPMind\Provider\WenpaiCloudStatusBalanceTrait::class,
	\WPMind\Provider\WenpaiCloudLockingTrait::class,
] as $trait ) {
	$assert( in_array( $trait, $wc_traits, true ), "WenpaiCloud uses {$trait}" );
}

foreach ( [
	'PROVIDER_ID',
	'DEFAULT_BASE_URL',
	'TOPUP_URL',
	'CONNECT_URL',
	'OPTION_ENABLED',
	'OPTION_MODE',
	'OPTION_BASE_URL',
	'OPTION_SITE_UUID',
	'CONNECT_STATE_PREFIX',
	'MODE_PRIMARY',
	'MODE_FALLBACK',
	'MODE_CAPABILITY',
	'OPTION_TOKEN',
	'OPTION_CREDITS',
] as $const_name ) {
	$assert( $wc_ref->hasConstant( $const_name ), "WenpaiCloud::{$const_name}" );
}

$wc_methods = [
	'base_url'                     => 'public',
	'routing_mode'                 => 'public',
	'mode_options'                 => 'public',
	'unit_label'                   => 'public',
	'is_enabled'                   => 'public',
	'derive_request_token'         => 'public',
	'has_standalone_token'         => 'public',
	'standalone_token_fingerprint' => 'public',
	'save_standalone_token'        => 'public',
	'clear_standalone_binding'     => 'public',
	'ensure_site_uuid'             => 'public',
	'connect_url'                  => 'public',
	'topup_url'                    => 'public',
	'exchange_connect_code'        => 'public',
	'generate_uuid_v4'             => 'private',
	'is_available'                 => 'public',
	'payer_for'                    => 'public',
	'get_status'                   => 'public',
	'update_balance_from_headers'  => 'public',
	'extract_charged_credits'      => 'public',
	'refresh_balance'              => 'public',
	'is_provider_locked'           => 'public',
	'locked_api_key'               => 'public',
	'base_locked_providers'        => 'private',
	'extract_nullable_int'         => 'private',
	'normalize_headers'            => 'private',
];

foreach ( $wc_methods as $method => $vis ) {
	$has = $wc_ref->hasMethod( $method );
	$assert( $has, "WenpaiCloud::{$method} exists" );
	if ( $has ) {
		$m = $wc_ref->getMethod( $method );
		$ok_vis = 'public' === $vis ? $m->isPublic() : $m->isPrivate();
		$assert( $ok_vis && $m->isStatic(), "WenpaiCloud::{$method} static {$vis}" );
	}
}

if ( $fail > 0 ) {
	fwrite( STDERR, "{$fail} assertion(s) failed\n" );
	exit( 1 );
}

echo "all m113 modularity assertions passed\n";

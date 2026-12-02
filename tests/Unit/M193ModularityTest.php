<?php
/**
 * Modularity, line-budget, autoload, and reflection integrity test for Wave 44 M-193.
 *
 * @package WPMind
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WPMind\Admin\AdminPage;
use WPMind\Admin\AjaxController;
use WPMind\API\Services\ChatService;
use WPMind\Provider\WenpaiCloud;
use WPMind\Workflow\MetaBulkService;

final class M193ModularityTest extends TestCase {

	private const MAX_LINES = 500;

	/**
	 * All M-193 refactored class files and extracted traits.
	 *
	 * @var list<string>
	 */
	private const FILES = [
		'includes/Workflow/MetaBulkService.php',
		'includes/Workflow/MetaBulkScanTrait.php',
		'includes/Workflow/MetaBulkApplyTrait.php',
		'includes/Workflow/MetaBulkSnapshotTrait.php',
		'includes/Workflow/MetaBulkFieldWriterTrait.php',
		'includes/Provider/WenpaiCloud.php',
		'includes/Provider/WenpaiCloudBindingTrait.php',
		'includes/Provider/WenpaiCloudBalanceTrait.php',
		'includes/API/Services/ChatService.php',
		'includes/API/Services/ChatServiceStreamTrait.php',
		'includes/API/Services/ChatServiceExecutionTrait.php',
		'includes/Admin/AdminPage.php',
		'includes/Admin/AdminPageSanitizeTrait.php',
		'includes/Admin/AdminPageCloudTrait.php',
		'includes/Admin/AjaxController.php',
		'includes/Admin/AjaxProvidersTrait.php',
		'includes/Admin/AjaxOperationsTrait.php',
	];

	public function test_all_refactored_files_exist_and_stay_under_line_budget(): void {
		$root = rtrim( WPMIND_PLUGIN_DIR, '/' );
		foreach ( self::FILES as $rel ) {
			$abs = $root . '/' . $rel;
			self::assertFileExists( $abs, "Missing expected file: {$rel}" );
			$lines = count( (array) file( $abs ) );
			self::assertLessThanOrEqual(
				self::MAX_LINES,
				$lines,
				"{$rel} exceeds " . self::MAX_LINES . "L budget ({$lines}L)"
			);
			$src = (string) file_get_contents( $abs );
			self::assertDoesNotMatchRegularExpression( '/\beval\s*\(/i', $src, "Unexpected eval() in {$rel}" );
		}
	}

	public function test_meta_bulk_service_reflection_and_constants(): void {
		$ref = new ReflectionClass( MetaBulkService::class );
		self::assertSame( 50, $ref->getConstant( 'MAX_CANDIDATES' ) );
		self::assertSame( 5, $ref->getConstant( 'DRY_RUN_BATCH' ) );
		self::assertSame( 5, $ref->getConstant( 'APPLY_BATCH' ) );
		self::assertSame( 800, $ref->getConstant( 'ESTIMATED_TOKENS_PER_CALL' ) );

		$traits = $ref->getTraitNames();
		self::assertContains( 'WPMind\\Workflow\\MetaBulkScanTrait', $traits );
		self::assertContains( 'WPMind\\Workflow\\MetaBulkApplyTrait', $traits );
		self::assertContains( 'WPMind\\Workflow\\MetaBulkSnapshotTrait', $traits );
		self::assertContains( 'WPMind\\Workflow\\MetaBulkFieldWriterTrait', $traits );

		foreach ( [
			'find_candidate_post_ids',
			'create_task_from_scan',
			'dry_run_batch',
			'mark_pending_review',
			'review_items',
			'apply_approved',
			'undo_applied',
		] as $method ) {
			self::assertTrue( $ref->hasMethod( $method ), "MetaBulkService missing {$method}" );
			self::assertTrue( $ref->getMethod( $method )->isPublic(), "MetaBulkService::{$method} must be public" );
		}
	}

	public function test_wenpai_cloud_reflection_and_constants(): void {
		$ref = new ReflectionClass( WenpaiCloud::class );
		self::assertSame( 'wenpai_cloud', $ref->getConstant( 'PROVIDER_ID' ) );
		self::assertSame( 'primary', $ref->getConstant( 'MODE_PRIMARY' ) );
		self::assertSame( 'fallback', $ref->getConstant( 'MODE_FALLBACK' ) );
		self::assertSame( 'capability', $ref->getConstant( 'MODE_CAPABILITY' ) );
		self::assertSame( 'wpmind_cloud_enabled', $ref->getConstant( 'OPTION_ENABLED' ) );
		self::assertSame( 'wpmind_cloud_token', $ref->getConstant( 'OPTION_TOKEN' ) );

		$traits = $ref->getTraitNames();
		self::assertContains( 'WPMind\\Provider\\WenpaiCloudBindingTrait', $traits );
		self::assertContains( 'WPMind\\Provider\\WenpaiCloudBalanceTrait', $traits );

		foreach ( [
			'base_url',
			'routing_mode',
			'mode_options',
			'unit_label',
			'is_enabled',
			'derive_request_token',
			'has_standalone_token',
			'standalone_token_fingerprint',
			'save_standalone_token',
			'clear_standalone_binding',
			'ensure_site_uuid',
			'connect_url',
			'topup_url',
			'exchange_connect_code',
			'is_available',
			'payer_for',
			'get_status',
			'update_balance_from_headers',
			'extract_charged_credits',
			'refresh_balance',
			'is_provider_locked',
			'locked_api_key',
		] as $method ) {
			self::assertTrue( $ref->hasMethod( $method ), "WenpaiCloud missing {$method}" );
			$rm = $ref->getMethod( $method );
			self::assertTrue( $rm->isPublic() && $rm->isStatic(), "WenpaiCloud::{$method} must be public static" );
		}
	}

	public function test_chat_service_reflection(): void {
		$ref    = new ReflectionClass( ChatService::class );
		$traits = $ref->getTraitNames();
		self::assertContains( 'WPMind\\API\\Services\\ChatServiceStreamTrait', $traits );
		self::assertContains( 'WPMind\\API\\Services\\ChatServiceExecutionTrait', $traits );

		foreach ( [
			'chat',
			'stream',
			'normalize_messages',
			'parse_chat_response',
			'filter_chat_response',
			'get_current_model_public',
		] as $method ) {
			self::assertTrue( $ref->hasMethod( $method ), "ChatService missing {$method}" );
			self::assertTrue( $ref->getMethod( $method )->isPublic(), "ChatService::{$method} must be public" );
		}
	}

	public function test_admin_page_reflection(): void {
		$ref    = new ReflectionClass( AdminPage::class );
		$traits = $ref->getTraitNames();
		self::assertContains( 'WPMind\\Admin\\AdminPageSanitizeTrait', $traits );
		self::assertContains( 'WPMind\\Admin\\AdminPageCloudTrait', $traits );

		foreach ( [
			'instance',
			'url',
			'current_view',
			'current_module',
			'add_admin_menu',
			'register_settings',
			'sanitize_cloud_mode',
			'sanitize_cloud_base_url',
			'sanitize_default_provider',
			'sanitize_endpoints',
			'sanitize_image_endpoints',
			'sanitize_timeout',
			'sanitize_exact_cache_enabled',
			'sanitize_exact_cache_ttl',
			'sanitize_exact_cache_max_entries',
			'sanitize_cloud_token',
			'handle_cloud_connect',
			'handle_cloud_callback',
			'handle_cloud_disconnect',
			'render_settings_page',
			'plugin_action_links',
			'plugin_row_meta',
		] as $method ) {
			self::assertTrue( $ref->hasMethod( $method ), "AdminPage missing {$method}" );
			self::assertTrue( $ref->getMethod( $method )->isPublic(), "AdminPage::{$method} must be public" );
		}
	}

	public function test_ajax_controller_reflection(): void {
		$ref    = new ReflectionClass( AjaxController::class );
		$traits = $ref->getTraitNames();
		self::assertContains( 'WPMind\\Admin\\AjaxProvidersTrait', $traits );
		self::assertContains( 'WPMind\\Admin\\AjaxOperationsTrait', $traits );

		foreach ( [
			'instance',
			'register_hooks',
			'ajax_cloud_refresh',
			'ajax_test_connection',
			'ajax_rotate_key',
			'ajax_fetch_models',
			'ajax_test_image_connection',
			'ajax_get_provider_status',
			'ajax_reset_circuit_breaker',
			'ajax_get_usage_stats',
			'ajax_save_budget_settings',
			'ajax_get_budget_status',
			'ajax_get_analytics_data',
			'ajax_get_routing_status',
			'ajax_set_routing_strategy',
			'ajax_set_provider_priority',
			'ajax_route_request',
			'ajax_export_diagnostics',
			'ajax_export_provider_config',
			'ajax_import_provider_config',
		] as $method ) {
			self::assertTrue( $ref->hasMethod( $method ), "AjaxController missing {$method}" );
			self::assertTrue( $ref->getMethod( $method )->isPublic(), "AjaxController::{$method} must be public" );
		}
	}
}

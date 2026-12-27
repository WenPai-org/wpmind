<?php
/**
 * R1 surgical P0/P1 audit remediation regression tests.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;
use WPMind\Multisite\MultisiteStore;
use WPMind\Routing\IntelligentRouter;

/**
 * Verifies all R1 P0/P1 audit fixes and guards against regressions.
 */
final class R1AuditRemediationTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_multisite']  = false;
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		SuiteIntegration::reset_for_tests();
		MultisiteStore::reset_for_tests();
	}

	protected function tearDown(): void {
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_multisite']  = false;
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		SuiteIntegration::reset_for_tests();
		MultisiteStore::reset_for_tests();
		parent::tearDown();
	}

	public function test_p0_01_analytics_routes_to_analytics_tab_and_enqueues_bookmark_assets(): void {
		$modules_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/modules.php' );
		$assets_php  = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Admin/AdminAssets.php' );

		$this->assertStringContainsString( "elseif ( 'analytics' === \$mod_id )", $modules_tpl );
		$this->assertStringContainsString( "'tab' => 'analytics'", $modules_tpl );
		$this->assertStringContainsString( "'analytics' === \$module", $assets_php );
	}

	public function test_p0_02_multisite_routing_strategies_match_router_and_map_legacy_keys(): void {
		$strategies = IntelligentRouter::get_strategies();
		$this->assertArrayHasKey( 'balanced', $strategies );
		$this->assertArrayHasKey( 'performance', $strategies );
		$this->assertArrayHasKey( 'economic', $strategies );
		$this->assertArrayHasKey( 'load_balanced', $strategies );
		$this->assertArrayNotHasKey( 'composite', $strategies );
		$this->assertArrayNotHasKey( 'manual', $strategies );

		$this->assertSame( 'economic', IntelligentRouter::map_legacy_strategy( 'cost' ) );
		$this->assertSame( 'performance', IntelligentRouter::map_legacy_strategy( 'latency' ) );
		$this->assertSame( 'balanced', IntelligentRouter::map_legacy_strategy( 'composite' ) );
		$this->assertSame( 'balanced', IntelligentRouter::map_legacy_strategy( 'availability' ) );
		$this->assertSame( 'balanced', IntelligentRouter::map_legacy_strategy( 'manual' ) );

		$clean_real = MultisiteStore::sanitize_values( [ 'wpmind_routing_strategy' => 'performance' ] );
		$this->assertSame( 'performance', $clean_real['wpmind_routing_strategy'] );

		$clean_legacy = MultisiteStore::sanitize_values( [ 'wpmind_routing_strategy' => 'cost' ] );
		$this->assertSame( 'economic', $clean_legacy['wpmind_routing_strategy'] );

		$ms_ui = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Multisite/MultisiteUI.php' );
		$this->assertStringContainsString( 'IntelligentRouter::get_strategies()', $ms_ui );
		$this->assertStringNotContainsString( "'composite'", $ms_ui );
		$this->assertStringNotContainsString( "'icon' => 'sliders'", $ms_ui );
	}

	public function test_p0_03_services_splits_single_form_sub_views_and_image_test_forwards_unsaved_key(): void {
		$services_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/services.php' );
		$endpoints_js = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'assets/js/admin-endpoints.js' );

		$this->assertStringContainsString( "if ( 'text' === \$sub )", $services_tpl );
		$this->assertStringContainsString( "'images' === \$raw_tab ? 'image' : 'text'", $services_tpl );
		$this->assertStringContainsString( 'aria-pressed="false"', $services_tpl );

		$this->assertStringContainsString( '#wpmind-settings-form, #wpmind-image-settings-form', $endpoints_js );
		$this->assertStringContainsString( "action: 'wpmind_test_image_connection'", $endpoints_js );
		$this->assertStringContainsString( "attr( 'aria-pressed'", $endpoints_js );
	}

	public function test_p0_04_geo_client_side_tabs_and_depends_on_without_reload(): void {
		$geo_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/geo/templates/settings.php' );
		$geo_js  = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'assets/js/admin-geo.js' );

		$this->assertStringNotContainsString( 'if ( $schema_enabled )', $geo_tpl );
		$this->assertStringNotContainsString( 'if ( $robots_ai_enabled )', $geo_tpl );
		$this->assertStringContainsString( 'data-wenpai-depends-on="wpmind_schema_enabled"', $geo_tpl );
		$this->assertStringContainsString( 'data-wenpai-depends-on="wpmind_robots_ai_enabled"', $geo_tpl );
		$this->assertStringNotContainsString( 'hello@wenpai.org', $geo_tpl );

		$this->assertStringContainsString( 'history.replaceState', $geo_js );
		$this->assertStringContainsString( 'aria-controls', $geo_js );
		$this->assertStringNotContainsString( 'location.reload()', $geo_js );
	}

	public function test_p0_05_routing_unified_form_and_sanitize_preserves_or_syncs_priority(): void {
		$page = AdminPage::instance();

		// Preserves existing provider_priority when manual priority was not dirtied.
		$GLOBALS['wpmind_test_options']['wpmind_routing_settings'] = [
			'strategy'          => 'balanced',
			'provider_priority' => [ 'deepseek', 'qwen' ],
		];
		$saved = $page->sanitize_routing_settings(
			[
				'strategy'              => 'economic',
				'manual_priority_dirty' => '0',
				'manual_priority_csv'   => '',
			]
		);
		$this->assertSame( 'economic', $saved['strategy'] );
		$this->assertSame( [ 'deepseek', 'qwen' ], $saved['provider_priority'] );

		// Syncs new order when manual priority was dirtied alongside routing params.
		$synced = $page->sanitize_routing_settings(
			[
				'strategy'              => 'performance',
				'manual_priority_dirty' => '1',
				'manual_priority_csv'   => 'qwen,deepseek',
			]
		);
		$this->assertSame( 'performance', $synced['strategy'] );
		$this->assertSame( [ 'qwen', 'deepseek' ], $synced['provider_priority'] );

		$routing_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/routing.php' );
		$routing_js  = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'assets/js/admin-routing.js' );
		$this->assertStringContainsString( "'name'     => 'wpmind_routing_settings[strategy]'", $routing_tpl );
		$this->assertStringNotContainsString( "input[name=\"routing_strategy\"]", $routing_js );
		$this->assertStringContainsString( 'syncPriorityIntoForm', $routing_js );
	}

	public function test_p0_06_and_p0_07_icons_and_calm_onboarding_and_whitelabel(): void {
		$GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] = static function ( array $defaults ): array {
			$defaults['whitelabel'] = true;
			$defaults['brand']      = '星辰智能';
			return $defaults;
		};
		$copy = SuiteIntegration::brand_copy();
		$this->assertTrue( $copy['whitelabel'] );
		$this->assertSame( '星辰智能', $copy['brand'] );
		$this->assertStringNotContainsString( '文派', $copy['cloud_tab'] );
		$this->assertStringNotContainsString( '文派', $copy['cloud_service'] );
		$this->assertStringNotContainsString( '文派', $copy['passport'] );
		$this->assertStringNotContainsString( '心思', $copy['cloud_tab'] );

		$net_page = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Multisite/NetworkAdminPage.php' );
		$this->assertStringNotContainsString( "'icon' => 'key'", $net_page );
	}

	public function test_p1_workflow_media_and_terminology_fixes(): void {
		$wf_js = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'assets/js/admin-workflow.js' );
		$this->assertStringNotContainsString( "Toast.success( 'pending_review' )", $wf_js );
		$this->assertStringNotContainsString( "Toast.error( 'network' )", $wf_js );
		$this->assertStringNotContainsString( "Toast.error( 'no task' )", $wf_js );
		$this->assertStringContainsString( 'wpmind-workflow-approve-all', $wf_js );
		$this->assertStringContainsString( 'btn-secondary wpmind-workflow-approve', $wf_js );
		$this->assertStringNotContainsString( 'btn-primary wpmind-workflow-approve', $wf_js );

		$media_js = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'assets/js/admin-media-intelligence.js' );
		$this->assertStringContainsString( 'finishBulk: function( message, isError )', $media_js );
		$this->assertStringContainsString( "Toast.error( message || '处理失败' )", $media_js );

		$card_php = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Provider/WenpaiCloud/CardRedeemTrait.php' );
		$this->assertStringContainsString( '卡密应为 12 位数字和字母（不含字母 U）', $card_php );
		$this->assertStringNotContainsString( '不是有效的 12 位 Crockford Base32 字符', $card_php );

		$media_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/media-intelligence/templates/settings.php' );
		$this->assertStringNotContainsString( 'NSFW 异步检测', $media_tpl );
		$this->assertStringContainsString( '敏感图片自动审核', $media_tpl );
	}
}

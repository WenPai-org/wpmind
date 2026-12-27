<?php
/**
 * Wave-7 S2 unlock gate (wp-china-yes), KPI 3-tier classification, and GEO out-of-shell embed tests.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Admin\SuiteIntegration;
use WPMind\Modules\Geo\GeoModule;

/**
 * Verifies WPMind Wave-7 S2 unlock gate, KPI 3-tier classification, and classic editor embed loading.
 */
final class Wave7UnlockGateAndKpiTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		SuiteIntegration::reset_for_tests();
		$this->ensureKitLoaded();
	}

	protected function tearDown(): void {
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		SuiteIntegration::reset_for_tests();
		parent::tearDown();
	}

	private function ensureKitLoaded(): void {
		$kit_dir = WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/';
		if ( ! class_exists( 'Wenpai_Admin_Icons', false ) && file_exists( $kit_dir . 'class-wenpai-admin-icons.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-icons.php';
		}
		if ( ! class_exists( 'Wenpai_Admin_Settings', false ) && file_exists( $kit_dir . 'class-wenpai-admin-settings.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-settings.php';
		}
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) && file_exists( $kit_dir . 'class-wenpai-admin-ui.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-ui.php';
		}
	}

	private function renderCloudView(): string {
		if ( ! function_exists( 'wpmind_page_head' ) ) {
			require_once WPMIND_PLUGIN_DIR . 'tests/Unit/PassportAndWalletTest.php';
		}
		ob_start();
		include WPMIND_PLUGIN_DIR . 'templates/admin/views/cloud.php';
		return (string) ob_get_clean();
	}

	public function test_cloud_view_renders_wpcy_unlock_gate_locked_and_unlocked_and_whitelabel(): void {
		// 1. Locked state when wp-china-yes is inactive.
		$GLOBALS['wpmind_test_filters']['wenpai_is_wp_china_yes_active'] = static fn(): bool => false;
		$locked_html                                                        = $this->renderCloudView();
		$this->assertStringContainsString( 'data-wenpai-unlock-gate="wp-china-yes"', $locked_html );
		$this->assertStringContainsString( 'data-wenpai-unlock-state="locked"', $locked_html );
		$this->assertStringContainsString( '启用文派叶子后解锁', $locked_html );

		// Server-side guard rejects provision when WPCY is inactive.
		$err = SuiteIntegration::provision_from_wpcy();
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 'wpmind_wpcy_inactive', $err->get_error_code() );

		// 2. Unlocked state when wp-china-yes is active.
		$GLOBALS['wpmind_test_filters']['wenpai_is_wp_china_yes_active'] = static fn(): bool => true;
		$unlocked_html                                                      = $this->renderCloudView();
		$this->assertStringContainsString( 'data-wenpai-unlock-gate="wp-china-yes"', $unlocked_html );
		$this->assertStringContainsString( 'data-wenpai-unlock-state="unlocked"', $unlocked_html );
		$this->assertStringContainsString( '已联动', $unlocked_html );

		// 3. White-label suppresses external official wpcy.com / wenpai.org links in unlock gate.
		$GLOBALS['wpmind_test_filters']['wenpai_is_wp_china_yes_active'] = static fn(): bool => false;
		$GLOBALS['wpmind_test_filters']['wenpai_plugin_display']        = static function ( array $defaults ): array {
			$defaults['whitelabel'] = true;
			return $defaults;
		};
		$wl_html = $this->renderCloudView();
		$this->assertStringContainsString( 'data-wenpai-unlock-gate="wp-china-yes"', $wl_html );
		$this->assertStringNotContainsString( 'wpcy.com', $wl_html );
		$this->assertStringNotContainsString( 'wenpai.org', $wl_html );
	}

	public function test_cloud_kpi_three_tier_classes_for_text_empty_and_zero(): void {
		// Unbound state progressively hides empty em-dash KPI strip and places unlock gate below form.
		$GLOBALS['wpmind_test_filters']['wenpai_is_wp_china_yes_active'] = static fn(): bool => false;
		$unbound_html                                                       = $this->renderCloudView();
		$this->assertStringNotContainsString( 'wpmind-cloud-stat-site', $unbound_html );
		$form_pos = strpos( $unbound_html, 'id="wpmind-cloud-settings-form"' );
		$gate_pos = strpos( $unbound_html, 'data-wenpai-unlock-gate="wp-china-yes"' );
		$this->assertIsInt( $form_pos );
		$this->assertIsInt( $gate_pos );
		$this->assertGreaterThan( $form_pos, $gate_pos, 'unlock_gate should render below main settings form' );

		// Bound state renders silent numeric KPI strip (zero Chinese enum words in big stat values).
		$GLOBALS['wpmind_test_options']['wpmind_cloud_token'] = 'wpm_test_token_123456';
		$html                                                 = $this->renderCloudView();

		// Unsynced balance and unset monthly limit render muted empty em-dash class.
		$this->assertMatchesRegularExpression(
			'/<div class="wpmind-ov__stat-v is-empty"><span id="wpmind-cloud-stat-balance">—<\/span>/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<div class="wpmind-ov__stat-v is-empty"><span id="wpmind-cloud-stat-limit">—<\/span>/',
			$html
		);

		// Zero monthly usage gets .is-zero muted numeric class.
		$this->assertMatchesRegularExpression(
			'/<div class="wpmind-ov__stat-v is-zero"><span id="wpmind-cloud-stat-used">0<\/span>/',
			$html
		);

		// No Chinese words inside big numeric stat values.
		$this->assertStringNotContainsString( 'wpmind-cloud-stat-gateway', $html );
		$this->assertStringNotContainsString( 'wpmind-cloud-stat-site', $html );
	}

	public function test_api_gateway_rpm_splits_unit_and_geo_markdown_feed_uses_empty_state(): void {
		$api_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/api-gateway/templates/settings.php' );
		$this->assertStringNotContainsString( "' / 分'", $api_tpl );
		$this->assertStringContainsString( "'unit'  => __( '次/分', 'wpmind' )", $api_tpl );

		$rpm_stat = \Wenpai_Admin_UI::statbar_html(
			[
				'items' => [
					[
						'label' => '默认速率上限',
						'value' => '60',
						'unit'  => '次/分',
					],
				],
			]
		);
		$this->assertStringNotContainsString( 'wenpai-stat__val--text', $rpm_stat );
		$this->assertStringContainsString( '60', $rpm_stat );
		$this->assertStringContainsString( '次/分', $rpm_stat );

		$geo_tpl = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/geo/templates/settings.php' );
		$this->assertStringContainsString( "'empty'      => true", $geo_tpl );
		$this->assertStringContainsString( "'empty_text' => __( '未开启', 'wpmind' )", $geo_tpl );
	}

	public function test_geo_module_uses_full_false_embed_loader_for_classic_editor(): void {
		$geo_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/geo/GeoModule.php' );
		$this->assertStringContainsString( "'full' => false", $geo_src );
		$this->assertStringContainsString( 'is_block_editor', $geo_src );
		$this->assertTrue( method_exists( GeoModule::class, 'enqueue_admin_assets' ) );
	}
}

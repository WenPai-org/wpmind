<?php
/**
 * WPBee MCP 联动与三处推荐位单元测试。
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Admin\SuiteIntegration;

/**
 * 验证文派小蜜蜂（WPBee）识别、外部工具状态、白标收敛、
 * 联属插件卡与模板语法/规范合规性。
 */
final class WpbeeIntegrationSlotsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		SuiteIntegration::reset_for_tests();
		$this->ensureKitLoaded();
	}

	protected function tearDown(): void {
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		SuiteIntegration::reset_for_tests();
		parent::tearDown();
	}

	/**
	 * Load Wenpai_Admin_UI kit + minimal WP escaping stubs so affiliated_plugins_html() can run in PHPUnit.
	 */
	private function ensureKitLoaded(): void {
		if ( ! function_exists( 'esc_html' ) ) {
			eval( 'function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, "UTF-8" ); }' );
		}
		if ( ! function_exists( 'esc_attr' ) ) {
			eval( 'function esc_attr( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, "UTF-8" ); }' );
		}
		if ( ! function_exists( 'esc_url' ) ) {
			eval( 'function esc_url( string $url ): string { return htmlspecialchars( trim( $url ), ENT_QUOTES, "UTF-8" ); }' );
		}
		if ( ! function_exists( 'admin_url' ) ) {
			eval( 'function admin_url( string $path = "" ): string { return "http://example.org/wp-admin/" . ltrim( $path, "/" ); }' );
		}
		if ( ! function_exists( 'add_query_arg' ) ) {
			eval( 'function add_query_arg( array $args, string $url ): string { return $url . ( strpos( $url, "?" ) === false ? "?" : "&" ) . http_build_query( $args ); }' );
		}
		if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
			eval( 'function wp_kses_allowed_html( string $context = "post" ): array { return []; }' );
		}
		if ( ! function_exists( 'wp_kses' ) ) {
			eval( 'function wp_kses( string $html, $allowed ): string { return $html; }' );
		}
		if ( ! function_exists( 'sanitize_html_class' ) ) {
			eval( 'function sanitize_html_class( string $cls, string $fallback = "" ): string { $clean = (string) preg_replace( "/[^A-Za-z0-9_-]/", "", $cls ); return "" !== $clean ? $clean : $fallback; }' );
		}

		$kit_dir = WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/';
		if ( ! class_exists( 'Wenpai_Admin_Icons', false ) && is_readable( $kit_dir . 'class-wenpai-admin-icons.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-icons.php';
		}
		if ( ! class_exists( 'Wenpai_Admin_Menu', false ) && is_readable( $kit_dir . 'class-wenpai-admin-menu.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-menu.php';
		}
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) && is_readable( $kit_dir . 'class-wenpai-admin-ui.php' ) ) {
			require_once $kit_dir . 'class-wenpai-admin-ui.php';
		}
	}

	public function test_wpbee_absent_is_not_reported_in_ecosystem_integrations(): void {
		$this->assertFalse( SuiteIntegration::is_wpbee_active() );

		$list  = SuiteIntegration::ecosystem_integrations();
		$slugs = array_column( $list, 'slug' );
		$this->assertNotContains( 'wpbee', $slugs );
	}

	public function test_wpbee_active_with_external_tools_enabled_default_and_explicit(): void {
		$GLOBALS['wpmind_test_options']['active_plugins'] = [
			'wpslug/wpslug.php',
			'wpbee/wpbee.php',
		];

		$this->assertTrue( SuiteIntegration::is_wpbee_active() );
		$this->assertTrue( SuiteIntegration::is_wpbee_external_enabled() );

		$list = SuiteIntegration::ecosystem_integrations();
		$this->assertNotEmpty( $list );
		// Placed prominently ahead of wpslug.
		$this->assertSame( 'wpbee', $list[0]['slug'] );
		$this->assertSame( '文派小蜜蜂（WPBee）', $list[0]['name'] );
		$this->assertSame( 'server', $list[0]['icon'] );
		$this->assertSame( '已联动 · 4 项治理能力', $list[0]['status'] );
		$this->assertSame( 'ok', $list[0]['status_tone'] );
		$this->assertStringContainsString( 'page=wpbee', $list[0]['settings_url'] );

		// Explicit boolean true + legacy wpbee-connect basename.
		$GLOBALS['wpmind_test_options']['active_plugins']               = [ 'wpbee-connect/wpbee-connect.php' ];
		$GLOBALS['wpmind_test_options']['wpbee_connect_allow_external'] = true;

		$list_connect = SuiteIntegration::ecosystem_integrations();
		$this->assertCount( 1, $list_connect );
		$this->assertSame( 'wpbee', $list_connect[0]['slug'] );
		$this->assertSame( '已联动 · 4 项治理能力', $list_connect[0]['status'] );
		$this->assertSame( 'ok', $list_connect[0]['status_tone'] );
	}

	public function test_wpbee_active_with_external_tools_disabled_reports_warn(): void {
		$GLOBALS['wpmind_test_options']['active_plugins']               = [ 'wpbee/wpbee.php' ];
		$GLOBALS['wpmind_test_options']['wpbee_connect_allow_external'] = '0';

		$this->assertFalse( SuiteIntegration::is_wpbee_external_enabled() );

		$list = SuiteIntegration::ecosystem_integrations();
		$this->assertCount( 1, $list );
		$this->assertSame( 'wpbee', $list[0]['slug'] );
		$this->assertSame( '外部工具未开启', $list[0]['status'] );
		$this->assertSame( 'warn', $list[0]['status_tone'] );

		// Explicit boolean false.
		$GLOBALS['wpmind_test_options']['wpbee_connect_allow_external'] = false;
		$this->assertFalse( SuiteIntegration::is_wpbee_external_enabled() );
		$list_false = SuiteIntegration::ecosystem_integrations();
		$this->assertSame( '外部工具未开启', $list_false[0]['status'] );
		$this->assertSame( 'warn', $list_false[0]['status_tone'] );
	}

	public function test_whitelabel_detection_honors_display_and_kit_filters(): void {
		$this->assertFalse( SuiteIntegration::is_whitelabel_hidden() );

		$GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] = static function ( array $defaults ): array {
			$defaults['whitelabel'] = true;
			return $defaults;
		};
		$this->assertTrue( SuiteIntegration::is_whitelabel_hidden() );

		$GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] = static function ( array $defaults ): array {
			$defaults['hide_links'] = true;
			return $defaults;
		};
		$this->assertTrue( SuiteIntegration::is_whitelabel_hidden() );

		unset( $GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] );
		$GLOBALS['wpmind_test_filters']['wenpai_admin_ui_whitelabel_config'] = static function ( array $defaults ): array {
			$defaults['hide_links'] = true;
			return $defaults;
		};
		$this->assertTrue( SuiteIntegration::is_whitelabel_hidden() );
	}

	public function test_affiliated_plugins_card_respects_whitelabel_and_wpbee_state(): void {
		$args = [
			'current_slug'    => 'wpmind',
			'title'           => '文派联属插件',
			'only'            => [ 'wpbee', 'bisheng', 'wpslug', 'wpdocs', 'wpsss', 'wpicp' ],
			'show_all_drawer' => false,
			'show_partners'   => false,
			'show_learn_more' => true,
			'whitelabel'      => false,
			'synergies'       => [
				'wpbee' => '将站点、WooCommerce 与心思治理能力安全接入 Claude、ChatGPT、Cursor 等外部 MCP 客户端（权限收敛、二次确认、30 天撤销）。',
			],
		];

		// Uninstalled + non-whitelabel: shows WPBee with tailored MCP synergy & https://wpbee.com.
		$html = \Wenpai_Admin_UI::affiliated_plugins_html( $args );
		$this->assertStringContainsString( '文派小蜜蜂（WPBee）', $html );
		$this->assertStringContainsString( 'https://wpbee.com', $html );
		$this->assertStringNotContainsString( 'mcp.wpbee.com', $html );
		$this->assertStringContainsString( '权限收敛、二次确认、30 天撤销', $html );

		// Uninstalled + whitelabel: renders empty string (zero vendor leak).
		$args['whitelabel'] = true;
		$wl_html            = \Wenpai_Admin_UI::affiliated_plugins_html( $args );
		$this->assertSame( '', $wl_html );

		// Installed + non-whitelabel: shows active pill & settings button, no external wpbee.com link.
		$GLOBALS['wpmind_test_options']['active_plugins'] = [ 'wpbee/wpbee.php' ];
		$args['whitelabel']                               = false;
		$active_html                                      = \Wenpai_Admin_UI::affiliated_plugins_html( $args );
		$this->assertStringContainsString( '已启用', $active_html );
		$this->assertStringContainsString( 'page=wpbee', $active_html );
		$this->assertStringNotContainsString( 'https://wpbee.com', $active_html );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp72_mcp_diagnostics_reflects_runtime_and_whitelabel(): void {
		// Uninstalled + non-whitelabel.
		$diag = SuiteIntegration::wp72_mcp_diagnostics( false );
		$this->assertFalse( $diag['wpbee_active'] );
		$this->assertFalse( $diag['wpbee_external'] );
		$this->assertStringContainsString( '未接通小蜜蜂', $diag['summary'] );
		$this->assertStringContainsString( '文派小蜜蜂', $diag['tip'] );
		$this->assertSame( 'mute', $diag['pill']['state'] );

		// Uninstalled + whitelabel: zero vendor/brand leak.
		$diag_wl = SuiteIntegration::wp72_mcp_diagnostics( true );
		$this->assertStringNotContainsString( '小蜜蜂', $diag_wl['summary'] );
		$this->assertStringNotContainsString( '文派', $diag_wl['summary'] );
		$this->assertStringNotContainsString( '小蜜蜂', $diag_wl['tip'] );
		$this->assertStringNotContainsString( '文派', $diag_wl['tip'] );
		$this->assertStringContainsString( 'MCP 桥接未接通', $diag_wl['summary'] );

		// Active WPBee + external tools enabled.
		$GLOBALS['wpmind_test_options']['active_plugins'] = [ 'wpbee/wpbee.php' ];
		$diag_ok                                          = SuiteIntegration::wp72_mcp_diagnostics( false );
		$this->assertTrue( $diag_ok['wpbee_active'] );
		$this->assertTrue( $diag_ok['wpbee_external'] );
		$this->assertStringContainsString( '小蜜蜂已接通', $diag_ok['summary'] );
		$this->assertSame( 'ok', $diag_ok['pill']['state'] );

		// Active WPBee + external tools disabled.
		$GLOBALS['wpmind_test_options']['wpbee_connect_allow_external'] = '0';
		$diag_warn                                                      = SuiteIntegration::wp72_mcp_diagnostics( false );
		$this->assertTrue( $diag_warn['wpbee_active'] );
		$this->assertFalse( $diag_warn['wpbee_external'] );
		$this->assertStringContainsString( '小蜜蜂外部工具未开启', $diag_warn['summary'] );
		$this->assertSame( 'warn', $diag_warn['pill']['state'] );
	}

	public function test_templates_pass_syntax_and_copy_and_style_rules(): void {
		$files = [
			WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration.php',
			WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration/DiagnosticsTrait.php',
			WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration/QuotaPanelTrait.php',
			WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration/CloudProvisionTrait.php',
			WPMIND_PLUGIN_DIR . 'includes/Admin/SuiteIntegration/EcosystemCatalogTrait.php',
			WPMIND_PLUGIN_DIR . 'templates/admin/views/modules.php',
			WPMIND_PLUGIN_DIR . 'templates/admin/views/tools.php',
			WPMIND_PLUGIN_DIR . 'modules/api-gateway/templates/settings.php',
		];

		foreach ( $files as $file ) {
			$this->assertFileExists( $file );

			$output = [];
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file ) . ' 2>&1', $output, $code );
			$this->assertSame( 0, $code, implode( "\n", $output ) );

			$source = (string) file_get_contents( $file );
			$this->assertStringNotContainsString( 'mcp.wpbee.com', $source, "Forbidden URL in {$file}" );
			$this->assertStringNotContainsString( 'style="', $source, "Inline style attribute found in {$file}" );
			$this->assertStringNotContainsString( "style='", $source, "Inline style attribute found in {$file}" );

			foreach ( [ "\u{914d}\u{989d}", "\u{8d4b}\u{80fd}", "\u{95ed}\u{73af}", "\u{843d}\u{76d8}", "\u{6293}\u{624b}" ] as $banned ) {
				$this->assertStringNotContainsString( $banned, $source, "Banned copy '{$banned}' found in {$file}" );
			}
		}

		// Verify Slot 2 template contains all 3 contextual branches.
		$gw_source = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'modules/api-gateway/templates/settings.php' );
		$this->assertStringContainsString( 'MCP 远程运维协同', $gw_source );
		$this->assertStringContainsString( '需要让 AI 客户端通过 MCP 管理站点？', $gw_source );
		$this->assertStringContainsString( 'https://wpbee.com', $gw_source );
		$this->assertStringContainsString( 'is_whitelabel_hidden', $gw_source );

		// Verify Slot 3 template renders the WP 7.2 & MCP diagnostic row.
		$tools_source = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/tools.php' );
		$this->assertStringContainsString( 'WordPress 7.2 能力与 MCP 桥接', $tools_source );
		$this->assertStringContainsString( 'wp72_mcp_diagnostics', $tools_source );
	}
}

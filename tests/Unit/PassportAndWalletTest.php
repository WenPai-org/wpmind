<?php
/**
 * WPCY Passport auto-provisioning, wallet v2 breakdown, white-label/BYOK hiding,
 * and recharge card redemption unit tests.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace {

	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ): string {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'esc_attr' ) ) {
		function esc_attr( $text ): string {
			return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'esc_url' ) ) {
		function esc_url( $url ): string {
			return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
		}
	}
	if ( ! function_exists( 'esc_html__' ) ) {
		function esc_html__( string $text, string $domain = 'default' ): string {
			unset( $domain );
			return esc_html( $text );
		}
	}
	if ( ! function_exists( 'esc_attr__' ) ) {
		function esc_attr__( string $text, string $domain = 'default' ): string {
			unset( $domain );
			return esc_attr( $text );
		}
	}
	if ( ! function_exists( 'esc_html_e' ) ) {
		function esc_html_e( string $text, string $domain = 'default' ): void {
			unset( $domain );
			echo esc_html( $text );
		}
	}
	if ( ! function_exists( 'number_format_i18n' ) ) {
		function number_format_i18n( $number, int $decimals = 0 ): string {
			return number_format( (float) $number, $decimals );
		}
	}
	if ( ! function_exists( 'disabled' ) ) {
		function disabled( $disabled, $current = true, bool $display = true ): string {
			$out = ( (string) $disabled === (string) $current ) ? ' disabled="disabled"' : '';
			if ( $display ) {
				echo $out;
			}
			return $out;
		}
	}
	if ( ! function_exists( 'checked' ) ) {
		function checked( $checked, $current = true, bool $display = true ): string {
			$out = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
			if ( $display ) {
				echo $out;
			}
			return $out;
		}
	}
	if ( ! function_exists( 'settings_fields' ) ) {
		function settings_fields( string $group ): void {
			echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '">';
		}
	}
	if ( ! function_exists( 'sanitize_html_class' ) ) {
		function sanitize_html_class( string $cls, string $fallback = '' ): string {
			$sanitized = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $cls );
			return '' !== $sanitized ? $sanitized : $fallback;
		}
	}
	if ( ! function_exists( 'wp_kses' ) ) {
		function wp_kses( string $html, $allowed_html ): string {
			unset( $allowed_html );
			return $html;
		}
	}
	if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
		function wp_kses_allowed_html( string $context = '' ): array {
			unset( $context );
			return [];
		}
	}
	if ( ! function_exists( 'wp_remote_post' ) ) {
		function wp_remote_post( string $url, array $args = [] ) {
			$args['method'] = 'POST';
			return wp_remote_request( $url, $args );
		}
	}
	if ( ! function_exists( 'wp_remote_get' ) ) {
		function wp_remote_get( string $url, array $args = [] ) {
			$args['method'] = 'GET';
			return wp_remote_request( $url, $args );
		}
	}
	if ( ! function_exists( 'wpmind_page_head' ) ) {
		function wpmind_page_head( string $title, string $lede = '', string $aside = '', string $lede_extra_html = '' ): void {
			echo '<div class="wenpai-page-head"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $lede ) . '</p>' . $aside . $lede_extra_html . '</div>';
		}
	}
	if ( ! function_exists( 'wpmind_notice' ) ) {
		function wpmind_notice( array $args ): void {
			echo '<div class="notice">' . esc_html( (string) ( $args['text'] ?? '' ) ) . '</div>';
		}
	}
	if ( ! function_exists( 'wpmind_confirm_attrs' ) ) {
		function wpmind_confirm_attrs( string $text, array $args = [] ): string {
			unset( $args );
			return ' data-wenpai-confirm="' . esc_attr( $text ) . '"';
		}
	}
}

namespace WPMind\Tests\Unit {

use PHPUnit\Framework\TestCase;
use WPMind\Admin\AdminPage;
use WPMind\Admin\AjaxController;
use WPMind\Admin\SuiteIntegration;
use WPMind\Provider\Secrets;
use WPMind\Provider\WenpaiCloud;

/**
 * Tests WPCY Passport integration, wallet v2 breakdown, white-label/BYOK hiding, and card redemption.
 */
final class PassportAndWalletTest extends TestCase {

	private const FAKE_WPCY_TOKEN       = 'wpw_wpmind_000000000000000000000000000000000000000000000000';
	private const FAKE_STANDALONE_TOKEN = 'wmc_standalone_fallback_token_999';
	private const FAKE_PROMO_CARD       = 'WP-PROMO-7K4M-9P2Q-3V8X';
	private const FAKE_CASH_CARD        = 'WP-CASH-2A3B-4C5D-6E7F';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		unset( $GLOBALS['wpmind_test_http_handler'] );
		SuiteIntegration::reset_for_tests();
	}

	protected function tearDown(): void {
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];
		$GLOBALS['wpmind_test_autoload']   = [];
		$GLOBALS['wpmind_test_can']        = [ 'manage_options' => true ];
		unset( $GLOBALS['wpmind_test_http_handler'] );
		SuiteIntegration::reset_for_tests();
		parent::tearDown();
	}

	/**
	 * Load vendored kit UI helpers so cloud.php renders real markup in unit tests.
	 */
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
		$this->ensureKitLoaded();
		ob_start();
		include WPMIND_PLUGIN_DIR . 'templates/admin/views/cloud.php';
		return (string) ob_get_clean();
	}

	public function test_site_identity_absent_unbound_and_bound(): void {
		// Absent (filter returns null).
		$absent = SuiteIntegration::site_identity();
		$this->assertFalse( $absent['available'] );
		$this->assertFalse( $absent['bound'] );
		$this->assertSame( '', $absent['site_uuid'] );
		$this->assertSame( '', $absent['account_label'] );
		$this->assertSame( [], $absent['wallet_status'] );

		// Unbound WPCY.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => false,
			'site_uuid'     => 'wp_site_unbound_01',
			'account_label' => '',
			'wallet_status' => [],
		];
		$unbound = SuiteIntegration::site_identity();
		$this->assertTrue( $unbound['available'] );
		$this->assertFalse( $unbound['bound'] );
		$this->assertSame( 'wp_site_unbound_01', $unbound['site_uuid'] );

		// Bound WPCY with wallet_status v2.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_bound_02',
			'account_label' => 'feibisi@wenpai',
			'wallet_status' => [
				'configured'            => true,
				'balance'               => 19500,
				'available_for_service' => 19500,
				'status'                => 'healthy',
				'breakdown'             => [
					'cash'                 => 14500,
					'gift'                 => 0,
					'scoped_promo'         => 5000,
					'next_expiring_amount' => 5000,
					'next_expiring_at'     => '2027-01-20T23:59:59+08:00',
				],
			],
		];
		$bound = SuiteIntegration::site_identity();
		$this->assertTrue( $bound['available'] );
		$this->assertTrue( $bound['bound'] );
		$this->assertSame( 'wp_site_bound_02', $bound['site_uuid'] );
		$this->assertSame( 'feibisi@wenpai', $bound['account_label'] );
		$this->assertSame( 19500, $bound['wallet_status']['available_for_service'] );
	}

	public function test_service_credential_auto_resolution_and_standalone_fallback(): void {
		// Save standalone token first.
		WenpaiCloud::save_standalone_token( self::FAKE_STANDALONE_TOKEN );

		// 1. WPCY absent -> falls back to standalone token.
		$this->assertNull( SuiteIntegration::service_credential( 'wpmind' ) );
		$this->assertSame( self::FAKE_STANDALONE_TOKEN, WenpaiCloud::derive_request_token() );
		$status_standalone = WenpaiCloud::get_status();
		$this->assertTrue( $status_standalone['bound'] );
		$this->assertSame( 'standalone', $status_standalone['binding_source'] );
		$this->assertFalse( $status_standalone['wpcy_provisioned'] );

		// 2. WPCY present and unbound -> still directly falls back to standalone token.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => false,
			'site_uuid'     => 'wp_site_03',
			'account_label' => '',
			'wallet_status' => [],
		];
		$this->assertSame( self::FAKE_STANDALONE_TOKEN, WenpaiCloud::derive_request_token() );
		$this->assertSame( 'standalone', WenpaiCloud::get_status()['binding_source'] );

		// 3. WPCY provisions wpw_wpmind_* token -> automatically takes priority over standalone token!
		$GLOBALS['wpmind_test_filters']['wenpai_service_credential'] = static function ( $val, string $slug ) {
			if ( 'wpmind' !== $slug ) {
				return $val;
			}
			return [
				'token'      => self::FAKE_WPCY_TOKEN,
				'prefix'     => 'wpw_wpmind_0000',
				'scopes'     => [ 'read', 'charge' ],
				'expires_at' => null,
			];
		};

		$cred = SuiteIntegration::service_credential( 'wpmind' );
		$this->assertIsArray( $cred );
		$this->assertSame( self::FAKE_WPCY_TOKEN, $cred['token'] );
		$this->assertSame( 'wpw_wpmind_0000', $cred['prefix'] );
		$this->assertSame( [ 'read', 'charge' ], $cred['scopes'] );

		// Cross-service request does not leak wpmind credential.
		$this->assertNull( SuiteIntegration::service_credential( 'motusnap' ) );

		// derive_request_token resolves WPCY-provisioned token automatically.
		$this->assertSame( self::FAKE_WPCY_TOKEN, WenpaiCloud::derive_request_token() );
		$status_wpcy = WenpaiCloud::get_status();
		$this->assertTrue( $status_wpcy['bound'] );
		$this->assertTrue( $status_wpcy['wpcy_provisioned'] );
		$this->assertSame( 'suite', $status_wpcy['binding_source'] );
		$this->assertSame( 'wpw_wpmind_0000…', $status_wpcy['token_fingerprint'] );
		$this->assertStringNotContainsString( self::FAKE_WPCY_TOKEN, $status_wpcy['token_fingerprint'] );

		// 4. When both WPCY credential and standalone token are absent -> empty token (BYOK fallback).
		unset( $GLOBALS['wpmind_test_filters']['wenpai_service_credential'] );
		WenpaiCloud::clear_standalone_binding();
		$this->assertSame( '', WenpaiCloud::derive_request_token() );
		$this->assertFalse( WenpaiCloud::is_available() );
	}

	public function test_one_click_provisioning_via_wenpai_request_service_token(): void {
		// 1. Fails when user lacks manage_options.
		$GLOBALS['wpmind_test_can']['manage_options'] = false;
		$forbidden = SuiteIntegration::provision_from_wpcy();
		$this->assertInstanceOf( \WP_Error::class, $forbidden );
		$this->assertSame( 'wpmind_forbidden', $forbidden->get_error_code() );
		$GLOBALS['wpmind_test_can']['manage_options'] = true;

		// 2. Fails cleanly when WPCY is unbound.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => false,
			'site_uuid'     => 'wp_site_04',
			'account_label' => '',
			'wallet_status' => [],
		];
		$unbound_err = SuiteIntegration::provision_from_wpcy();
		$this->assertInstanceOf( \WP_Error::class, $unbound_err );
		$this->assertSame( 'wpmind_wpcy_unbound', $unbound_err->get_error_code() );

		// 3. Bound WPCY: invokes wenpai_request_service_token('wpmind', ['read', 'charge']).
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_04',
			'account_label' => 'studio-owner',
			'wallet_status' => [],
		];

		$captured_slug   = '';
		$captured_scopes = [];
		$GLOBALS['wpmind_test_filters']['wenpai_request_service_token'] = static function ( $val, string $slug, array $scopes ) use ( &$captured_slug, &$captured_scopes ) {
			unset( $val );
			$captured_slug   = $slug;
			$captured_scopes = $scopes;
			return [
				'credential_id' => 'cred_01JTEST',
				'service_slug'  => 'wpmind',
				'token'         => self::FAKE_WPCY_TOKEN,
				'prefix'        => 'wpw_wpmind_0000',
				'scopes'        => [ 'read', 'charge' ],
				'wallet_status' => [
					'configured'            => true,
					'balance'               => 19500,
					'available_for_service' => 19500,
					'status'                => 'healthy',
					'breakdown'             => [
						'cash'                 => 14500,
						'gift'                 => 0,
						'scoped_promo'         => 5000,
						'next_expiring_amount' => 5000,
						'next_expiring_at'     => '2027-01-20T23:59:59+08:00',
					],
				],
			];
		};

		$res = SuiteIntegration::provision_from_wpcy( [ 'read', 'charge' ] );
		$this->assertIsArray( $res );
		$this->assertTrue( $res['provisioned'] );
		$this->assertSame( 'wpmind', $captured_slug );
		$this->assertSame( [ 'read', 'charge' ], $captured_scopes );
		$this->assertSame( 'wpw_wpmind_0000', $res['prefix'] );
		$this->assertSame( 19500, $res['credits_balance'] );
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 14,500', $res['breakdown_text'] );

		// Raw token MUST NOT be leaked in response or saved to standalone option.
		$this->assertArrayNotHasKey( 'token', $res );
		$this->assertStringNotContainsString( self::FAKE_WPCY_TOKEN, (string) wp_json_encode( $res ) );
		$this->assertSame( '', (string) get_option( WenpaiCloud::OPTION_TOKEN, '' ) );

		// Cloud gateway is enabled and wallet status v2 is cached with autoload=false.
		$this->assertSame( '1', get_option( WenpaiCloud::OPTION_ENABLED ) );
		$this->assertFalse( $GLOBALS['wpmind_test_autoload'][ WenpaiCloud::OPTION_CREDITS ] );
		$cached = get_option( WenpaiCloud::OPTION_CREDITS, [] );
		$this->assertSame( 19500, $cached['available_for_service'] );
		$this->assertSame( 5000, $cached['breakdown']['scoped_promo'] );
	}

	public function test_wenpai_site_unbound_action_clears_wpcy_caches_without_touching_byok(): void {
		SuiteIntegration::init();
		$this->assertArrayHasKey( 'wenpai_site_unbound', $GLOBALS['wpmind_test_actions'] );

		// Seed enabled cloud state, cached WPCY wallet status, transient, encrypted WPCY token, site_uuid, and a BYOK endpoint.
		update_option( WenpaiCloud::OPTION_ENABLED, '1' );
		WenpaiCloud::cache_wallet_status(
			[
				'available_for_service' => 8800,
				'breakdown'             => [
					'cash'         => 8800,
					'gift'         => 0,
					'scoped_promo' => 0,
				],
			]
		);
		set_transient( WenpaiCloud::TRANSIENT_WALLET_STATUS, [ 'balance' => 8800 ], 300 );
		WenpaiCloud::save_standalone_token( self::FAKE_WPCY_TOKEN );
		update_option( WenpaiCloud::OPTION_SITE_UUID, 'wp_site_handoff_99', false );
		update_option(
			'wpmind_custom_endpoints',
			[
				'deepseek' => [
					'enabled' => true,
					'api_key' => 'sk-byok-deepseek-keep',
				],
			]
		);

		// Invoke registered unbind handler.
		SuiteIntegration::handle_site_unbound( 'wp_site_handoff_99' );

		$this->assertSame( [], get_option( WenpaiCloud::OPTION_CREDITS, [] ) );
		$this->assertFalse( get_transient( WenpaiCloud::TRANSIENT_WALLET_STATUS ) );
		$this->assertSame( '', (string) get_option( WenpaiCloud::OPTION_TOKEN, '' ) );
		$this->assertSame( '', (string) get_option( WenpaiCloud::OPTION_SITE_UUID, '' ) );
		// P1-7: resets wpmind_cloud_enabled to '0' so pure BYOK stealth resumes and zero '待绑定' warning remains.
		$this->assertSame( '0', get_option( WenpaiCloud::OPTION_ENABLED ) );
		$this->assertTrue( SuiteIntegration::is_pure_byok_mode() );

		// BYOK endpoint remains untouched.
		$byok = get_option( 'wpmind_custom_endpoints', [] );
		$this->assertSame( 'sk-byok-deepseek-keep', $byok['deepseek']['api_key'] ?? '' );
	}

	public function test_wallet_v2_breakdown_formatting_and_cloud_view_rendering(): void {
		// 1. Format check across bucket combinations.
		$formatted = WenpaiCloud::format_wallet_breakdown(
			[
				'cash'                 => 14500,
				'gift'                 => 0,
				'scoped_promo'         => 5000,
				'next_expiring_amount' => 5000,
				'next_expiring_at'     => '2027-01-20T23:59:59+08:00',
			]
		);
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 14,500', $formatted );
		$this->assertStringContainsString( '2027-01-20', $formatted );

		$all_buckets = WenpaiCloud::format_wallet_breakdown(
			[
				'cash'         => 10000,
				'gift'         => 2000,
				'scoped_promo' => 3000,
			]
		);
		$this->assertSame( '含定向体验 3,000 + 通用赠送 2,000 + 通用实付 10,000', $all_buckets );

		// 2. WPCY bound & NOT yet provisioned -> renders crisp 1-row 1-click activation button.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_ui_01',
			'account_label' => 'demo-owner',
			'wallet_status' => [
				'available_for_service' => 19500,
				'balance'               => 19500,
				'status'                => 'healthy',
				'breakdown'             => [
					'cash'                 => 14500,
					'gift'                 => 0,
					'scoped_promo'         => 5000,
					'next_expiring_amount' => 5000,
					'next_expiring_at'     => '2027-01-20T23:59:59+08:00',
				],
			],
		];

		$html = $this->renderCloudView();
		$this->assertStringContainsString( '使用文派账号一键开通', $html );
		$this->assertStringContainsString( 'data-wpmind-action="provision-from-wpcy"', $html );
		$this->assertStringContainsString( '可用总积分', $html );
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 14,500', $html );
		$this->assertStringContainsString( '核销充值卡', $html );
		$this->assertStringContainsString( 'WP-CASH / WP-GIFT / WP-PROMO', $html );
		$this->assertStringContainsString( 'data-wpmind-action="redeem-card"', $html );

		// 3. Once WPMind is provisioned, 1-click activation row disappears, while breakdown & redeem remain.
		$GLOBALS['wpmind_test_filters']['wenpai_service_credential'] = static fn() => [
			'token'      => self::FAKE_WPCY_TOKEN,
			'prefix'     => 'wpw_wpmind_0000',
			'scopes'     => [ 'read', 'charge' ],
			'expires_at' => null,
		];
		$html_provisioned = $this->renderCloudView();
		$this->assertStringNotContainsString( 'data-wpmind-action="provision-from-wpcy"', $html_provisioned );
		$this->assertStringContainsString( '可用总积分', $html_provisioned );
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 14,500', $html_provisioned );
		$this->assertStringContainsString( 'data-wpmind-action="redeem-card"', $html_provisioned );
	}

	public function test_cloud_view_hides_wallet_ui_when_whitelabeled_or_pure_byok(): void {
		// 1. White-label mode hides 1-click provision, wallet breakdown, topup, and recharge card redemption.
		$GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] = static function ( array $defaults ): array {
			$defaults['whitelabel'] = true;
			return $defaults;
		};
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_wl_01',
			'account_label' => 'agency-owner',
			'wallet_status' => [
				'available_for_service' => 19500,
				'breakdown'             => [
					'cash'         => 14500,
					'gift'         => 0,
					'scoped_promo' => 5000,
				],
			],
		];

		$this->assertTrue( SuiteIntegration::is_whitelabel_hidden() );
		$html_wl = $this->renderCloudView();
		$this->assertStringNotContainsString( 'data-wpmind-action="provision-from-wpcy"', $html_wl );
		$this->assertStringNotContainsString( 'data-wpmind-action="redeem-card"', $html_wl );
		$this->assertStringNotContainsString( '核销充值卡', $html_wl );
		$this->assertStringNotContainsString( 'wenpai.net/checkout/credits', $html_wl );
		$this->assertStringNotContainsString( '文派心思官方算力', $html_wl );
		$this->assertStringNotContainsString( 'wpmind-cloud-wallet-breakdown', $html_wl );

		// 2. Pure BYOK mode (not whitelabeled, official cloud disabled & unbound, BYOK key configured) hides ALL wallet, binding, and shared-pool cards.
		unset( $GLOBALS['wpmind_test_filters']['wenpai_plugin_display'] );
		unset( $GLOBALS['wpmind_test_filters']['wenpai_site_identity'] );
		$GLOBALS['wpmind_test_options']['wpmind_cloud_enabled']   = '0';
		$GLOBALS['wpmind_test_options']['wpmind_custom_endpoints'] = [
			'qwen' => [
				'enabled' => true,
				'api_key' => 'sk-pure-byok-qwen-key',
				'models'  => [ 'qwen-plus' ],
			],
		];

		$this->assertTrue( SuiteIntegration::is_pure_byok_mode() );
		$html_byok = $this->renderCloudView();
		$this->assertStringNotContainsString( 'data-wpmind-action="provision-from-wpcy"', $html_byok );
		$this->assertStringNotContainsString( 'data-wpmind-action="redeem-card"', $html_byok );
		$this->assertStringNotContainsString( '核销充值卡', $html_byok );
		$this->assertStringNotContainsString( '前往文派通行证绑定', $html_byok );
		$this->assertStringNotContainsString( '前往文派叶子绑定', $html_byok );
		$this->assertStringNotContainsString( '生态共用与多站托管', $html_byok );
		$this->assertStringNotContainsString( '全站文派生态插件共用', $html_byok );
		$this->assertStringNotContainsString( '心思点数', $html_byok );
		$this->assertStringNotContainsString( 'wpmind-cloud-wallet-breakdown', $html_byok );
	}

	public function test_recharge_card_code_validation_and_redemption_flow(): void {
		// 1. Schema v16 Crockford Base32 alignment with wp-china-yes: accepts 0/1, maps O->0 & I/L->1, strips _/spaces/dashes, rejects U.
		$this->assertSame(
			self::FAKE_PROMO_CARD,
			WenpaiCloud::normalize_card_code( '  wp-promo  7k4m--9p2q_3v8x  ' )
		);
		$this->assertSame(
			self::FAKE_CASH_CARD,
			WenpaiCloud::normalize_card_code( 'wpcash2a3b4c5d6e7f' )
		);
		$this->assertSame(
			'WP-CASH-0K4M-1P1Q-0V1X',
			WenpaiCloud::normalize_card_code( 'wp_cash_ok4m—ip1q–0vlx' )
		);
		$this->assertTrue( WenpaiCloud::validate_card_code( 'WP-GIFT-0A1B-4C5D-6E7F' ) );
		$this->assertSame( 'WP-PROMO-****-3V8X', WenpaiCloud::mask_card_code( self::FAKE_PROMO_CARD ) );

		// Rejects invalid prefixes, wrong length, and letter U.
		$this->assertFalse( WenpaiCloud::validate_card_code( '' ) );
		$this->assertFalse( WenpaiCloud::validate_card_code( 'WP-FAKE-7K4M-9P2Q-3V8X' ) );
		$this->assertFalse( WenpaiCloud::validate_card_code( 'WP-CASH-7K4M-9P2Q-3V8' ) );
		$this->assertFalse( WenpaiCloud::validate_card_code( 'WP-CASH-UK4M-9P2Q-3V8X' ) );
		$this->assertFalse( WenpaiCloud::validate_card_code( 'WP-CASH-uk4m-9p2q-3v8x' ) );

		$invalid_err = WenpaiCloud::redeem_card( 'WP-CASH-UUUU-9P2Q-3V8X' );
		$this->assertInstanceOf( \WP_Error::class, $invalid_err );
		$this->assertSame( 'wpmind_invalid_card_code', $invalid_err->get_error_code() );

		// 2. P0-2: When WPCY is active (`wenpai_site_identity` present) without `wenpai_wallet_redeem_card` hook,
		// WPMind MUST NOT send `mind-api` derived tokens (`wenpai_sign_cloud_request`) to `license.wenpai.net`.
		$http_calls = 0;
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity']      = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_redeem_guard',
			'account_label' => 'owner',
			'wallet_status' => [],
		];
		$GLOBALS['wpmind_test_filters']['wenpai_sign_cloud_request'] = static fn() => 'v1.mind_gateway_derived_token_do_not_send';
		$GLOBALS['wpmind_test_http_handler']                         = static function () use ( &$http_calls ) {
			++$http_calls;
			return [
				'response' => [ 'code' => 200 ],
				'body'     => '{}',
				'headers'  => [],
			];
		};

		$blocked_direct = WenpaiCloud::redeem_card( self::FAKE_PROMO_CARD );
		$this->assertInstanceOf( \WP_Error::class, $blocked_direct );
		$this->assertSame( 'wpmind_wpcy_redeem_unavailable', $blocked_direct->get_error_code() );
		$this->assertSame( 0, $http_calls, 'mind-api derived token must never be sent to license.wenpai.net' );

		// 3. WPCY filter delegation path (`wenpai_wallet_redeem_card`) receives normalized `$code` & `source_service => 'wpmind'`.
		$delegated_ctx = [];
		$GLOBALS['wpmind_test_filters']['wenpai_wallet_redeem_card'] = static function ( $val, string $code, array $ctx ) use ( &$delegated_ctx ) {
			unset( $val );
			$delegated_ctx = $ctx;
			if ( 'wpmind' !== ( $ctx['source_service'] ?? '' ) || self::FAKE_CASH_CARD !== $code ) {
				return new \WP_Error( 'bad_args', 'unexpected args' );
			}
			return [
				'added_points'  => 20000,
				'wallet_status' => [
					'available_for_service' => 39500,
					'breakdown'             => [
						'cash'         => 34500,
						'gift'         => 0,
						'scoped_promo' => 5000,
					],
				],
			];
		};

		$delegated_res = WenpaiCloud::redeem_card( self::FAKE_CASH_CARD );
		$this->assertIsArray( $delegated_res );
		$this->assertSame( 'wpmind', $delegated_ctx['source_service'] ?? '' );
		$this->assertSame( 39500, $delegated_res['credits_balance'] );
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 34,500', $delegated_res['breakdown_text'] );

		// 4. Standalone site (no WPCY installed) with encrypted standalone token -> direct POST /api/v1/wallet/redeem.
		unset(
			$GLOBALS['wpmind_test_filters']['wenpai_site_identity'],
			$GLOBALS['wpmind_test_filters']['wenpai_sign_cloud_request'],
			$GLOBALS['wpmind_test_filters']['wenpai_wallet_redeem_card']
		);
		update_option( WenpaiCloud::OPTION_SITE_UUID, 'wp_site_standalone_01', false );
		WenpaiCloud::save_standalone_token( self::FAKE_STANDALONE_TOKEN );

		$captured_url     = '';
		$captured_timeout = 0;
		$captured_headers = [];
		$captured_body    = [];
		$GLOBALS['wpmind_test_http_handler'] = static function ( string $url, array $args ) use ( &$captured_url, &$captured_timeout, &$captured_headers, &$captured_body ) {
			$captured_url     = $url;
			$captured_timeout = (int) ( $args['timeout'] ?? 0 );
			$captured_headers = (array) ( $args['headers'] ?? [] );
			$captured_body    = (array) json_decode( (string) ( $args['body'] ?? '{}' ), true );
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode(
					[
						'added_points'  => 5000,
						'wallet_status' => [
							'configured'            => true,
							'balance'               => 19500,
							'available_for_service' => 19500,
							'status'                => 'healthy',
							'breakdown'             => [
								'cash'                 => 14500,
								'gift'                 => 0,
								'scoped_promo'         => 5000,
								'next_expiring_amount' => 5000,
								'next_expiring_at'     => '2027-01-20T23:59:59+08:00',
							],
						],
					]
				),
				'headers'  => [],
			];
		};

		$redeemed = WenpaiCloud::redeem_card( '  wp-promo 7k4m-9p2q-3v8x ' );
		$this->assertIsArray( $redeemed );
		$this->assertTrue( $redeemed['redeemed'] );
		$this->assertSame( 'https://license.wenpai.net/api/v1/wallet/redeem', $captured_url );
		$this->assertLessThanOrEqual( 5, $captured_timeout );
		$this->assertSame( 'Bearer ' . self::FAKE_STANDALONE_TOKEN, $captured_headers['Authorization'] ?? '' );
		$this->assertSame( 'wp_site_standalone_01', $captured_headers['X-WenPai-Site-UUID'] ?? '' );
		$this->assertSame( self::FAKE_PROMO_CARD, $captured_body['code'] ?? '' );
		$this->assertSame( 'wpmind', $captured_body['source_service'] ?? '' );
		$this->assertSame( 'wp_site_standalone_01', $captured_body['site_uuid'] ?? '' );
		$this->assertStringStartsWith( 'redeem_', (string) ( $captured_body['idempotency_key'] ?? '' ) );
		$this->assertSame( $captured_body['idempotency_key'], $captured_headers['Idempotency-Key'] ?? '' );
		$this->assertSame(
			WenpaiCloud::build_redeem_idempotency_key( self::FAKE_PROMO_CARD, 'wp_site_standalone_01' ),
			$captured_headers['Idempotency-Key'] ?? ''
		);
		$this->assertStringNotContainsString( '7K4M', (string) ( $captured_headers['Idempotency-Key'] ?? '' ) );

		// Response never contains plaintext card code or raw token.
		$encoded_resp = (string) wp_json_encode( $redeemed );
		$this->assertStringNotContainsString( self::FAKE_PROMO_CARD, $encoded_resp );
		$this->assertStringNotContainsString( self::FAKE_STANDALONE_TOKEN, $encoded_resp );
		$this->assertSame( 'WP-PROMO-****-3V8X', $redeemed['code_hint'] );
		$this->assertSame( 5000, $redeemed['added_points'] );
		$this->assertSame( 19500, $redeemed['credits_balance'] );

		// 5. Upstream error echoing plaintext code is redacted; 429 writes 15-min cooldown transient and short-circuits retry.
		$GLOBALS['wpmind_test_http_handler'] = static fn() => [
			'response' => [ 'code' => 400 ],
			'body'     => wp_json_encode( [ 'message' => 'Card ' . self::FAKE_CASH_CARD . ' already redeemed' ] ),
			'headers'  => [],
		];
		$err_400 = WenpaiCloud::redeem_card( self::FAKE_CASH_CARD );
		$this->assertInstanceOf( \WP_Error::class, $err_400 );
		$this->assertStringNotContainsString( self::FAKE_CASH_CARD, $err_400->get_error_message() );

		$rate_calls                          = 0;
		$GLOBALS['wpmind_test_http_handler'] = static function () use ( &$rate_calls ) {
			++$rate_calls;
			return [
				'response' => [ 'code' => 429 ],
				'body'     => wp_json_encode( [ 'message' => 'Too many attempts' ] ),
				'headers'  => [],
			];
		};
		$err_429 = WenpaiCloud::redeem_card( self::FAKE_CASH_CARD );
		$this->assertInstanceOf( \WP_Error::class, $err_429 );
		$this->assertSame( 'wpmind_redeem_rate_limited', $err_429->get_error_code() );
		$this->assertSame( 1, $rate_calls );

		// Subsequent retry during 15-min cooldown is blocked locally without hitting network!
		$err_cooldown = WenpaiCloud::redeem_card( self::FAKE_PROMO_CARD );
		$this->assertInstanceOf( \WP_Error::class, $err_cooldown );
		$this->assertSame( 'wpmind_redeem_rate_limited', $err_cooldown->get_error_code() );
		$this->assertSame( 1, $rate_calls );
	}

	public function test_license_server_flat_wallet_v2_fields_are_normalized(): void {
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_flat_v2',
			'account_label' => 'flat-owner',
			'wallet_status' => [
				'configured'                 => true,
				'points_balance'             => 19500,
				'cash_balance_points'        => 14500,
				'promo_balance_points'       => 5000,
				'promo_expiring_soon_points' => 5000,
				'promo_next_expiry_at'       => '2027-01-20T23:59:59+08:00',
				'status'                     => 'healthy',
			],
		];

		$status = WenpaiCloud::get_status();
		$this->assertSame( 19500, $status['credits_balance'] );
		$this->assertIsArray( $status['wallet_breakdown'] );
		$this->assertSame( 14500, $status['wallet_breakdown']['cash'] );
		$this->assertSame( 5000, $status['wallet_breakdown']['scoped_promo'] );
		$this->assertSame( 5000, $status['wallet_breakdown']['next_expiring_amount'] );
		$this->assertSame( '2027-01-20T23:59:59+08:00', $status['wallet_breakdown']['next_expiring_at'] );
		$this->assertStringContainsString( '含定向体验 5,000 + 通用实付 14,500', $status['wallet_breakdown_text'] );
		$this->assertStringContainsString( '2027-01-20', $status['wallet_breakdown_text'] );
	}

	public function test_ajax_controller_registers_passport_and_redeem_hooks(): void {
		AjaxController::instance()->register_hooks();
		$this->assertArrayHasKey( 'wp_ajax_wpmind_provision_from_wpcy', $GLOBALS['wpmind_test_actions'] );
		$this->assertArrayHasKey( 'wp_ajax_wpmind_redeem_card', $GLOBALS['wpmind_test_actions'] );
	}

	public function test_p0_1_refresh_balance_blocks_ssrf_http_and_managed_token_exfiltration(): void {
		$GLOBALS['wpmind_test_filters']['wenpai_service_credential'] = static fn() => [
			'token'      => self::FAKE_WPCY_TOKEN,
			'prefix'     => 'wpw_wpmind_0000',
			'scopes'     => [ 'read', 'charge' ],
			'expires_at' => null,
		];

		$sent_urls = [];
		$GLOBALS['wpmind_test_http_handler'] = static function ( string $url, array $args ) use ( &$sent_urls ) {
			$sent_urls[] = [
				'url'  => $url,
				'args' => $args,
			];
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode(
					[
						'credits_balance'     => 1000,
						'credits_limit_month' => 5000,
						'credits_used_month'  => 0,
					]
				),
				'headers'  => [],
			];
		};

		// 1. Empty token + attacker custom base_url -> blocked by B13 before any token resolution or HTTP call.
		$err_b13 = WenpaiCloud::refresh_balance( null, 'https://attacker.example.com/v1' );
		$this->assertInstanceOf( \WP_Error::class, $err_b13 );
		$this->assertSame( 'wpmind_unsaved_base_url', $err_b13->get_error_code() );
		$this->assertSame( [], $sent_urls );

		// 2. Even if option `wpmind_cloud_base_url` was saved to an external host, managed WPCY/standalone tokens are NEVER sent.
		update_option( WenpaiCloud::OPTION_BASE_URL, 'https://attacker.example.com/v1' );
		$this->assertSame( '', WenpaiCloud::derive_request_token() );
		$err_untrusted = WenpaiCloud::refresh_balance();
		$this->assertInstanceOf( \WP_Error::class, $err_untrusted );
		$this->assertSame( 'wpmind_untrusted_cloud_host', $err_untrusted->get_error_code() );
		$this->assertSame( [], $sent_urls );

		// 3. Explicitly passing a `wpw_*` or `wmc_*` token to a non-official host is also blocked.
		$err_wpw_leak = WenpaiCloud::refresh_balance( self::FAKE_WPCY_TOKEN, 'https://attacker.example.com/v1' );
		$this->assertInstanceOf( \WP_Error::class, $err_wpw_leak );
		$this->assertSame( 'wpmind_untrusted_cloud_host', $err_wpw_leak->get_error_code() );
		$this->assertSame( [], $sent_urls );

		// 4. Non-HTTPS (`http://`) and private/loopback/metadata SSRF hosts are blocked even with an explicit BYOK key.
		delete_option( WenpaiCloud::OPTION_BASE_URL );
		foreach (
			[
				'http://mind-api.wenpai.net/v1',
				'http://proxy.example.com/v1',
				'https://127.0.0.1/v1',
				'https://localhost/v1',
				'https://169.254.169.254/latest/meta-data',
				'https://192.168.1.10/v1',
				'https://10.0.0.8/v1',
				'https://100.64.0.1/v1',
			] as $unsafe_url
		) {
			$err_ssrf = WenpaiCloud::refresh_balance( 'sk-user-own-byok-key-12345', $unsafe_url );
			$this->assertInstanceOf( \WP_Error::class, $err_ssrf, "Expected SSRF/HTTPS rejection for {$unsafe_url}" );
			$this->assertSame( 'wpmind_invalid_base_url', $err_ssrf->get_error_code() );
		}
		$this->assertSame( [], $sent_urls );

		// 5. Explicit user-owned non-managed BYOK key + valid public HTTPS custom gateway succeeds with <=5s timeout & reject_unsafe_urls=true.
		$ok_byok = WenpaiCloud::refresh_balance( 'sk-user-own-byok-key-12345', 'https://gateway.example.com/v1' );
		$this->assertIsArray( $ok_byok );
		$this->assertCount( 1, $sent_urls );
		$this->assertSame( 'https://gateway.example.com/v1/account', $sent_urls[0]['url'] );
		$this->assertTrue( ! empty( $sent_urls[0]['args']['reject_unsafe_urls'] ) );
		$this->assertSame( 0, $sent_urls[0]['args']['redirection'] ?? null );
		$this->assertLessThanOrEqual( 5, (int) ( $sent_urls[0]['args']['timeout'] ?? 99 ) );
	}

	public function test_p1_1_standalone_token_encrypted_storage_migration_and_callback_rejects_get_token(): void {
		// 1. save_standalone_token seals with Sodium `enc:na1:` and autoload=false.
		$this->assertTrue( WenpaiCloud::save_standalone_token( self::FAKE_STANDALONE_TOKEN ) );
		$raw_stored = (string) get_option( WenpaiCloud::OPTION_TOKEN, '' );
		$this->assertNotSame( self::FAKE_STANDALONE_TOKEN, $raw_stored );
		$this->assertTrue( Secrets::is_encrypted( $raw_stored ) );
		$expected_prefix = function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			? Secrets::ENC_PREFIX_SODIUM
			: 'enc:v1:';
		$this->assertStringStartsWith( $expected_prefix, $raw_stored );
		$this->assertFalse( $GLOBALS['wpmind_test_autoload'][ WenpaiCloud::OPTION_TOKEN ] );
		$this->assertSame( self::FAKE_STANDALONE_TOKEN, WenpaiCloud::read_standalone_token() );
		$this->assertSame( Secrets::fingerprint( self::FAKE_STANDALONE_TOKEN ), WenpaiCloud::standalone_token_fingerprint() );

		// 2. Legacy plaintext stored in wp_options is transparently migrated to ciphertext on first read.
		$GLOBALS['wpmind_test_options'][ WenpaiCloud::OPTION_TOKEN ] = 'wmc_legacy_plaintext_token_01';
		$this->assertSame( 'wmc_legacy_plaintext_token_01', WenpaiCloud::read_standalone_token() );
		$migrated = (string) get_option( WenpaiCloud::OPTION_TOKEN, '' );
		$this->assertTrue( Secrets::is_encrypted( $migrated ) );
		$this->assertNotSame( 'wmc_legacy_plaintext_token_01', $migrated );
		$this->assertSame( 'wmc_legacy_plaintext_token_01', Secrets::decrypt( $migrated ) );

		// 3. AdminPage::sanitize_cloud_base_url rejects http/private IPs and AdminPage::handle_cloud_callback has zero $_GET['token'] branch.
		$admin = AdminPage::instance();
		$this->assertSame( '', $admin->sanitize_cloud_base_url( 'http://insecure.example.com/v1' ) );
		$this->assertSame( '', $admin->sanitize_cloud_base_url( 'https://127.0.0.1/v1' ) );
		$this->assertSame( 'https://mind-api.wenpai.net/v1', $admin->sanitize_cloud_base_url( 'https://mind-api.wenpai.net/v1/' ) );

		$ref_method  = new \ReflectionMethod( AdminPage::class, 'handle_cloud_callback' );
		$file_lines  = (array) file( (string) $ref_method->getFileName() );
		$method_body = implode(
			'',
			array_slice(
				$file_lines,
				$ref_method->getStartLine() - 1,
				$ref_method->getEndLine() - $ref_method->getStartLine() + 1
			)
		);
		$this->assertStringNotContainsString( "\$_GET['token']", $method_body );
		$this->assertStringContainsString( 'exchange_connect_code', $method_body );
	}

	public function test_p1_4_secrets_redacts_wpw_tokens_card_formats_and_upstream_errors(): void {
		$dirty = implode(
			' | ',
			[
				'token=wpw_wpmind_' . '00001111222233334444',
				'bare wpw_motusnap_abcdef0123456789 token',
				'standalone wmc_secret_standalone_abc12345',
				'hyphen WP-CASH-7K4M-9P2Q-3V8X',
				'spaces WP GIFT 0A1B 2C3D 4E5F',
				'underscore wp_promo_7k4m_9p2q_3v8x',
				'emdash WP—CASH—7K4M—9P2Q—3V8X',
				'compact WPCASH2A3B4C5D6E7F',
				'safe_hint WP-PROMO-****-3V8X',
			]
		);

		$redacted = Secrets::redact( $dirty );
		$this->assertStringNotContainsString( 'wpw_wpmind_' . '00001111222233334444', $redacted );
		$this->assertStringNotContainsString( 'wpw_motusnap_abcdef0123456789', $redacted );
		$this->assertStringNotContainsString( 'wmc_secret_standalone_abc12345', $redacted );
		$this->assertStringNotContainsString( '7K4M', $redacted );
		$this->assertStringNotContainsString( '0A1B', $redacted );
		$this->assertStringNotContainsString( '2A3B4C5D6E7F', $redacted );
		$this->assertStringContainsString( 'WP-PROMO-****-3V8X', $redacted );

		// Upstream error redaction in refresh_balance() and exchange_connect_code().
		WenpaiCloud::save_standalone_token( self::FAKE_STANDALONE_TOKEN );
		$GLOBALS['wpmind_test_http_handler'] = static fn() => new \WP_Error(
			'http_request_failed',
			'cURL error with Bearer ' . self::FAKE_WPCY_TOKEN . ' and card WP CASH 7K4M 9P2Q 3V8X',
			[ 'debug_header' => self::FAKE_STANDALONE_TOKEN ]
		);

		$refresh_err = WenpaiCloud::refresh_balance();
		$this->assertInstanceOf( \WP_Error::class, $refresh_err );
		$this->assertStringNotContainsString( self::FAKE_WPCY_TOKEN, $refresh_err->get_error_message() );
		$this->assertStringNotContainsString( '7K4M', $refresh_err->get_error_message() );
		$this->assertStringNotContainsString( self::FAKE_STANDALONE_TOKEN, (string) wp_json_encode( $refresh_err->get_error_data() ) );

		$exchange_err = WenpaiCloud::exchange_connect_code( 'oauth_secret_code_xyz987654' );
		$this->assertInstanceOf( \WP_Error::class, $exchange_err );
		$this->assertStringNotContainsString( 'oauth_secret_code_xyz987654', $exchange_err->get_error_message() );
		$this->assertStringNotContainsString( self::FAKE_WPCY_TOKEN, $exchange_err->get_error_message() );
	}

	public function test_p1_5_and_p1_7_unified_credits_server_topup_url_and_unbind_clean_handoff(): void {
		// 1. Server-provided wallet_status['topup_url'] on https://wenpai.net/ takes priority and appends site_uuid.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_topup_01',
			'account_label' => 'agency-team',
			'wallet_status' => [
				'configured'            => true,
				'available_for_service' => 5000,
				'topup_url'             => 'https://wenpai.net/checkout/credits?source=wpmind&pack=20000',
			],
		];

		$status = WenpaiCloud::get_status();
		$this->assertSame( '积分', $status['unit_label'] );
		$this->assertSame(
			'https://wenpai.net/checkout/credits?source=wpmind&pack=20000&site_uuid=wp_site_topup_01',
			$status['topup_url']
		);

		$html = $this->renderCloudView();
		$this->assertStringContainsString( 'https://wenpai.net/checkout/credits', $html );
		$this->assertStringContainsString( 'pack=20000', $html );
		$this->assertStringContainsString( 'site_uuid=wp_site_topup_01', $html );
		$this->assertStringNotContainsString( '心思点数', $html );

		// Malicious non-wenpai.net topup_url is rejected back to canonical checkout URL.
		$GLOBALS['wpmind_test_filters']['wenpai_site_identity'] = static fn() => [
			'bound'         => true,
			'site_uuid'     => 'wp_site_topup_02',
			'account_label' => 'agency-team',
			'wallet_status' => [
				'configured' => true,
				'topup_url'  => 'https://evil.example.com/phish',
			],
		];
		$safe_status = WenpaiCloud::get_status();
		$this->assertSame(
			'https://wenpai.net/checkout/credits?source=wpmind&site_uuid=wp_site_topup_02',
			$safe_status['topup_url']
		);

		// 2. P1-7: Agency provisions via WPCY (auto-enabling wpmind_cloud_enabled='1'), configures client BYOK key,
		// then unbinds WPCY before delivery -> wpmind_cloud_enabled resets to '0', no '待绑定' false warning!
		unset( $GLOBALS['wpmind_test_filters']['wenpai_site_identity'] );
		update_option( WenpaiCloud::OPTION_ENABLED, '1' );
		update_option(
			'wpmind_custom_endpoints',
			[
				'deepseek' => [
					'enabled' => true,
					'api_key' => 'sk-client-byok-key-99999',
					'models'  => [ 'deepseek-chat' ],
				],
			]
		);

		SuiteIntegration::handle_site_unbound( 'wp_site_topup_02' );
		$this->assertSame( '0', get_option( WenpaiCloud::OPTION_ENABLED ) );
		$this->assertTrue( SuiteIntegration::is_pure_byok_mode() );
		$svc_status = SuiteIntegration::filter_service_status( [] );
		$this->assertNotSame( '待绑定', $svc_status['ai']['pill'] ?? '' );

		// Standalone disconnect without WPCY also resets wpmind_cloud_enabled to '0'.
		WenpaiCloud::save_standalone_token( self::FAKE_STANDALONE_TOKEN );
		update_option( WenpaiCloud::OPTION_ENABLED, '1' );
		WenpaiCloud::clear_standalone_binding();
		$this->assertSame( '0', get_option( WenpaiCloud::OPTION_ENABLED ) );
	}
}
}

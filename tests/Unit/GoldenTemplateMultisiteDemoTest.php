<?php
/**
 * Unit tests for WPMind Golden Template: Multisite M1, SuiteRegistrar + D-54 UsageBeacon,
 * Demo-Data Fixture Pack (DEMO-STD-2026-21), and Tushuo recipe + packaging guardrails.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Error;
use WPMind\Admin\SuiteIntegration;
use WPMind\Admin\Telemetry;
use WPMind\Demo\DemoCatalog;
use WPMind\Demo\DemoFixtures;
use WPMind\Multisite\MultisiteStore;
use WPMind\Multisite\MultisiteUI;
use WPMind\Multisite\NetworkAdminPage;
use WPMind\Multisite\NetworkBootstrap;

require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';

/**
 * Verifies M1 multisite locks, hide-subsite-menu, SuiteRegistrar, telemetry opt-in, DemoFixtures, and Tushuo recipe.
 */
final class GoldenTemplateMultisiteDemoTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
			define( 'WENPAI_CORE_UNIT_TEST', true );
		}
		unset( $GLOBALS['wpmind_test_options'] );
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_blog']            = 1;
		$GLOBALS['wpmind_test_blog_stack']      = [];
		$GLOBALS['wpmind_test_site_options']    = [ 1 => [] ];
		$GLOBALS['wpmind_test_options']         = &$GLOBALS['wpmind_test_site_options'][1];
		$GLOBALS['wpmind_test_network_options'] = [];
		$GLOBALS['wpmind_test_transients']      = [];
		$GLOBALS['wpmind_test_actions']         = [];
		$GLOBALS['wpmind_test_filters']         = [];
		$GLOBALS['wpmind_test_autoload']        = [];
		$GLOBALS['wpmind_test_object_cache']    = [];
		$GLOBALS['wpmind_test_can']             = [
			'manage_options'         => true,
			'manage_network_options' => true,
		];
		MultisiteStore::reset_for_tests();
		NetworkBootstrap::reset();
		SuiteIntegration::reset_for_tests();
		Telemetry::reset_for_tests();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpmind_test_options'] );
		$GLOBALS['wpmind_test_options']         = [];
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_blog']            = 1;
		$GLOBALS['wpmind_test_blog_stack']      = [];
		$GLOBALS['wpmind_test_site_options']    = [];
		$GLOBALS['wpmind_test_network_options'] = [];
		$GLOBALS['wpmind_test_filters']         = [];
		$GLOBALS['wpmind_test_can']             = [];
		MultisiteStore::reset_for_tests();
		NetworkBootstrap::reset();
		SuiteIntegration::reset_for_tests();
		Telemetry::reset_for_tests();
		parent::tearDown();
	}

	public function test_multisite_store_locks_and_server_side_tamper_protection(): void {
		$store = MultisiteStore::store( true );
		$this->assertNotNull( $store );
		$this->assertSame(
			\WenPai\PluginCore\Storage\MultisiteOptionStore::MODE_NETWORK_DEFAULT_SITE_OVERRIDE,
			$store->get_mode()
		);

		// Single-site: locks and hide-subsite-menu remain inactive.
		$this->assertFalse( MultisiteStore::is_key_locked( 'wpmind_request_timeout' ) );
		$this->assertFalse( MultisiteStore::should_hide_subsite_menu() );

		// Enable Multisite and configure network defaults + locks via NetworkAdminPage.
		$GLOBALS['wpmind_test_multisite'] = true;
		$save_res                         = NetworkAdminPage::process_save_request(
			[
				NetworkAdminPage::NONCE_FIELD => 'valid_nonce_' . NetworkAdminPage::NONCE_ACTION,
				'_wpmind_m1_locks_present'    => '1',
				'ms_defaults'                 => [
					'wpmind_default_provider'         => 'deepseek',
					'wpmind_request_timeout'          => 45,
					'wpmind_routing_strategy'         => 'composite',
					'wpmind_budget_enforcement_mode'  => 'downgrade',
					'wpmind_budget_monthly_limit_cny' => 250.5,
				],
				'_wenpai_locked_keys'         => [
					'wpmind_request_timeout',
					'wpmind_routing_strategy',
					'wpmind_budget_enforcement_mode',
					'wpmind_budget_monthly_limit_cny',
				],
				'_wenpai_hide_subsite_menu'   => '1',
			]
		);

		$this->assertIsArray( $save_res );
		$this->assertTrue( $save_res['saved'] );
		$this->assertTrue( MultisiteStore::is_key_locked( 'wpmind_request_timeout' ) );
		$this->assertTrue( MultisiteStore::is_key_locked( 'wpmind_routing_strategy' ) );
		$this->assertFalse( MultisiteStore::is_key_locked( 'wpmind_default_provider' ) );
		$this->assertSame( 45, MultisiteStore::read_effective_option( 'wpmind_request_timeout' ) );

		// Server-side tamper protection blocks subsite edits to locked scalar, routing, and budget keys.
		$this->assertSame(
			45,
			MultisiteStore::enforce_subsite_option_save( 120, 45, 'wpmind_request_timeout' )
		);
		$routing_guarded = MultisiteStore::enforce_subsite_routing_save(
			[ 'strategy' => 'manual' ],
			[ 'strategy' => 'composite' ]
		);
		$this->assertSame( 'composite', $routing_guarded['strategy'] );

		$budget_guarded = MultisiteStore::enforce_subsite_budget_save(
			[
				'enforcement_mode' => 'alert',
				'global'           => [ 'monthly_limit_cny' => 9999.0 ],
			],
			[
				'enforcement_mode' => 'downgrade',
				'global'           => [ 'monthly_limit_cny' => 250.5 ],
			]
		);
		$this->assertSame( 'downgrade', $budget_guarded['enforcement_mode'] );
		$this->assertSame( 250.5, $budget_guarded['global']['monthly_limit_cny'] );

		// Hide subsite menu: visible to Super Admin, hidden for regular subsite admin.
		$this->assertTrue( MultisiteStore::is_subsite_menu_hidden() );
		$this->assertFalse( MultisiteStore::should_hide_subsite_menu() );

		$GLOBALS['wpmind_test_can']['manage_network_options'] = false;
		$this->assertTrue( MultisiteStore::should_hide_subsite_menu() );
		$this->assertInstanceOf( WP_Error::class, MultisiteStore::set_locked_keys( [] ) );
		$this->assertInstanceOf( WP_Error::class, MultisiteStore::set_subsite_menu_hidden( false ) );

		// Provenance summary reflects locked vs inherited vs overridden fields.
		$this->assertSame( 'network_locked', MultisiteUI::field_provenance( 'wpmind_request_timeout' ) );
		$this->assertSame( 'network_default', MultisiteUI::field_provenance( 'wpmind_default_provider' ) );
		update_option( 'wpmind_default_provider', 'qwen' );
		$this->assertSame( 'site_override', MultisiteUI::field_provenance( 'wpmind_default_provider' ) );

		$summary = MultisiteUI::provenance_summary(
			[
				'wpmind_request_timeout',
				'wpmind_default_provider',
				'wpmind_cloud_mode',
			]
		);
		$this->assertSame( 1, $summary['locked'] );
		$this->assertSame( 1, $summary['overridden'] );
		$this->assertSame( 1, $summary['inherited'] );
	}

	public function test_site_delete_cleanup_removes_deleted_blog_extras_only(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		update_option( 'wpmind_telemetry_opt_in', 1, false );

		switch_to_blog( 2 );
		update_option( 'wpmind_telemetry_opt_in', 1, false );
		update_option( DemoFixtures::STATE_OPTION, 'demo', false );
		restore_current_blog();

		MultisiteStore::cleanup_deleted_site_extras( 2 );

		// Blog 1 untouched, blog 2 cleaned.
		$this->assertSame( 1, get_option( 'wpmind_telemetry_opt_in' ) );
		switch_to_blog( 2 );
		$this->assertFalse( get_option( 'wpmind_telemetry_opt_in', false ) );
		$this->assertFalse( get_option( DemoFixtures::STATE_OPTION, false ) );
		restore_current_blog();
	}

	public function test_suite_registrar_and_telemetry_opt_in_default_off(): void {
		// Strictly default OFF.
		$this->assertFalse( Telemetry::is_opted_in() );

		$registered = Telemetry::register_suite();
		$this->assertTrue( $registered );

		$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon( 'wpmind' );
		$this->assertNotNull( $beacon );
		$this->assertFalse( $beacon->is_opted_in() );

		$spec = Telemetry::beacon_spec();
		$this->assertSame( 'https://updates.wenpai.net/api/v1/telemetry', $spec['endpoint'] );
		$this->assertSame( 'wpmind_telemetry_opt_in', $spec['opt_in_option'] );

		// Zero-PII features list.
		$features = Telemetry::enabled_features();
		$this->assertIsArray( $features );
		foreach ( $features as $feature ) {
			$this->assertStringNotContainsString( '@', $feature );
			$this->assertStringNotContainsString( 'http', $feature );
			$this->assertStringNotContainsString( 'sk-', $feature );
		}

		// Help page config reflects default OFF and white-label suppression.
		$cfg = Telemetry::help_page_config( [ 'whitelabel' => false ] );
		$this->assertFalse( $cfg['enabled'] );
		$this->assertSame( 'updates.wenpai.net', $cfg['endpoint_label'] );
		$this->assertFalse( $cfg['whitelabel'] );

		// Capability and nonce guard on POST save.
		$GLOBALS['wpmind_test_can']['manage_options'] = false;
		$err_cap                                      = Telemetry::process_post_save(
			[
				'_wpnonce'                     => 'valid_nonce_' . Telemetry::NONCE_ACTION,
				Telemetry::OPT_IN_OPTION => '1',
			]
		);
		$this->assertInstanceOf( WP_Error::class, $err_cap );
		$this->assertSame( 'wpmind_telemetry_forbidden', $err_cap->get_error_code() );

		$GLOBALS['wpmind_test_can']['manage_options'] = true;
		$err_nonce                                    = Telemetry::process_post_save(
			[
				'_wpnonce'                     => 'invalid_nonce',
				Telemetry::OPT_IN_OPTION => '1',
			]
		);
		$this->assertInstanceOf( WP_Error::class, $err_nonce );
		$this->assertSame( 'wpmind_telemetry_bad_nonce', $err_nonce->get_error_code() );

		$ok = Telemetry::process_post_save(
			[
				'_wpnonce'                     => 'valid_nonce_' . Telemetry::NONCE_ACTION,
				Telemetry::OPT_IN_OPTION => '1',
			]
		);
		$this->assertIsArray( $ok );
		$this->assertTrue( $ok['saved'] );
		$this->assertTrue( $ok['enabled'] );
		$this->assertTrue( Telemetry::is_opted_in() );
		$this->assertFalse( $GLOBALS['wpmind_test_autoload'][ Telemetry::OPT_IN_OPTION ] ?? true );
	}

	public function test_demo_fixtures_prod_guard_idempotent_backup_and_clean_reset(): void {
		// Default environment in offline unit tests is production: refused without allow_prod.
		$refused_seed = DemoFixtures::seed( 'demo', false );
		$this->assertInstanceOf( WP_Error::class, $refused_seed );
		$this->assertSame( 'wpmind_demo_prod_refused', $refused_seed->get_error_code() );

		$refused_reset = DemoFixtures::reset( false );
		$this->assertInstanceOf( WP_Error::class, $refused_reset );
		$this->assertSame( 'wpmind_demo_prod_refused', $refused_reset->get_error_code() );

		// Invalid state rejected.
		$bad_state = DemoFixtures::seed( 'bogus', true );
		$this->assertInstanceOf( WP_Error::class, $bad_state );
		$this->assertSame( 'wpmind_demo_invalid_state', $bad_state->get_error_code() );

		// Pre-demo baseline options.
		update_option( 'wpmind_request_timeout', 75, false );
		update_option( 'wpmind_default_provider', 'qwen', false );
		$this->assertFalse( get_option( 'wpmind_budget_settings', false ) );

		// Seed demo, then error, then multisite; backup snapshot must remain original.
		$st_demo = DemoFixtures::seed( 'demo', true );
		$this->assertIsArray( $st_demo );
		$this->assertTrue( $st_demo['active'] );
		$this->assertSame( 'demo', $st_demo['state'] );
		$this->assertTrue( $st_demo['has_backup'] );
		$this->assertSame( 60, get_option( 'wpmind_request_timeout' ) );
		$this->assertNull( DemoFixtures::active_notice() );

		$st_err = DemoFixtures::seed( 'error', true );
		$this->assertIsArray( $st_err );
		$this->assertSame( 'error', $st_err['state'] );
		$notice = DemoFixtures::active_notice();
		$this->assertIsArray( $notice );
		$this->assertSame( 'warn', $notice['level'] );
		$this->assertStringContainsString( '演示故障态', $notice['text'] );

		$GLOBALS['wpmind_test_multisite'] = true;
		$st_ms                            = DemoFixtures::seed( 'multisite', true );
		$this->assertIsArray( $st_ms );
		$this->assertSame( 'multisite', $st_ms['state'] );
		$this->assertContains( 'wpmind_routing_strategy', MultisiteStore::get_locked_keys() );

		// Verify zero real API keys or PII in all 4 catalog states.
		foreach ( DemoFixtures::VALID_STATES as $state_name ) {
			$json = (string) json_encode( DemoCatalog::fixture_for_state( $state_name ), JSON_UNESCAPED_UNICODE );
			$this->assertStringNotContainsString( 'sk-', $json );
			$this->assertStringNotContainsString( '@', $json );
		}

		// Reset restores exact pre-demo state and leaves zero _wpmind_demo_* residue.
		$after = DemoFixtures::reset( true );
		$this->assertIsArray( $after );
		$this->assertFalse( $after['active'] );
		$this->assertSame( 'none', $after['state'] );
		$this->assertFalse( $after['has_backup'] );
		$this->assertSame( 75, get_option( 'wpmind_request_timeout' ) );
		$this->assertSame( 'qwen', get_option( 'wpmind_default_provider' ) );
		$this->assertFalse( get_option( 'wpmind_budget_settings', false ) );
		$this->assertFalse( get_option( DemoFixtures::BACKUP_OPTION, false ) );
		$this->assertFalse( get_option( DemoFixtures::STATE_OPTION, false ) );
		$this->assertFalse( get_option( DemoFixtures::META_OPTION, false ) );
	}

	public function test_tushuo_recipe_and_distignore_guardrails(): void {
		$recipe_path = WPMIND_PLUGIN_DIR . '.tushuo/wpmind.json';
		$this->assertFileExists( $recipe_path );
		$raw  = (string) file_get_contents( $recipe_path );
		$data = json_decode( $raw, true );

		$this->assertIsArray( $data );
		$this->assertSame( 'wpmind', $data['name'] ?? '' );
		$this->assertSame( 'tutorial', $data['preset'] ?? '' );
		$this->assertSame( 'admin.php?page=wpmind', $data['wpAdminPath'] ?? '' );
		$this->assertCount( 4, $data['shots'] ?? [] );

		// Providers shot must mask API key / secret fields.
		$providers_shot = $data['shots'][1] ?? [];
		$this->assertSame( 'providers', $providers_shot['name'] ?? '' );
		$this->assertNotEmpty( $providers_shot['masks'] ?? [] );

		// Brand & zero-jargon checks (Unicode-escaped to keep test source clean-copy compliant).
		$banned_tokens = [
			"\u{6587}\u{6D3E}\u{7AD9}\u{7FA4}",
			'docs.cocobook.com',
			"\u{2014}\u{2014}",
			"\u{6536}\u{53E3}",
			"\u{95ED}\u{73AF}",
			"\u{62C9}\u{9F50}",
			"\u{6253}\u{7A7F}",
			"\u{843D}\u{76D8}",
			"\u{843D}\u{5730}",
			"\u{8D4B}\u{80FD}",
			"\u{62CD}\u{677F}",
			"\u{780D}\u{6389}",
		];
		foreach ( $banned_tokens as $banned ) {
			$this->assertStringNotContainsString( $banned, $raw );
		}

		// .distignore must exclude .tushuo.
		$distignore = (string) file_get_contents( WPMIND_PLUGIN_DIR . '.distignore' );
		$this->assertStringContainsString( '.tushuo', $distignore );
	}
}

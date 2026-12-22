<?php
/**
 * Unit tests for WPMind PluginCore UpdaterClient and EcoServiceGuard adoption.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Core\EcoServices;

/**
 * Verifies WPMind_Updater delegates to UpdaterClient and EcoServices uses canonical catalog IDs.
 */
final class PluginCoreAdoptionTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
			define( 'WENPAI_CORE_UNIT_TEST', true );
		}
		$GLOBALS['wpmind_test_options']    = [];
		$GLOBALS['wpmind_test_transients'] = [];
		$GLOBALS['wpmind_test_filters']    = [];
		$GLOBALS['wpmind_test_actions']    = [];

		if ( ! class_exists( '\WPMind_Updater', false ) ) {
			require_once WPMIND_PLUGIN_DIR . 'includes/class-wenpai-updater.php';
		}
		EcoServices::reset();
		EcoServices::ensure_core_loaded();
	}

	protected function tearDown(): void {
		EcoServices::reset();
		$GLOBALS['wpmind_test_filters'] = [];
		parent::tearDown();
	}

	public function test_declared_eco_services_are_canonical_catalog_ids(): void {
		$catalog_ids = \WenPai\PluginCore\Registry\EcosystemCatalog::ids();
		$this->assertNotEmpty( EcoServices::DECLARED_SERVICES );
		foreach ( EcoServices::DECLARED_SERVICES as $sid ) {
			$this->assertContains( $sid, $catalog_ids, "Service ID {$sid} must exist in EcosystemCatalog" );
		}
	}

	public function test_eco_service_guard_enforces_tier0_lock_and_wallet_cascade(): void {
		$guard = EcoServices::guard( true );
		$this->assertInstanceOf( \WenPai\PluginCore\Ecosystem\EcoServiceGuard::class, $guard );
		$this->assertTrue( EcoServices::is_enabled( 'wpbridge_updates' ) );
		$this->assertTrue( EcoServices::is_enabled( 'wenpai_license' ) );
		$this->assertTrue( EcoServices::is_enabled( 'wpmind_ai_gateway' ) );

		$tier0_err = $guard->set_service_enabled( 'wpbridge_updates', false );
		$this->assertTrue( is_wp_error( $tier0_err ) );
		$this->assertSame( 'wenpai_tier0_locked', $tier0_err->get_error_code() );

		$lic_err = $guard->set_service_enabled( 'wenpai_license', false );
		$this->assertTrue( is_wp_error( $lic_err ) );
		$this->assertSame( 'wenpai_tier0_locked', $lic_err->get_error_code() );

		$wallet_off = $guard->set_service_enabled( 'wenpai_wallet', false );
		$this->assertIsArray( $wallet_off );
		$this->assertFalse( EcoServices::is_enabled( 'wenpai_wallet' ) );
		$this->assertFalse( EcoServices::is_enabled( 'wpmind_ai_gateway' ) );

		$states = EcoServices::states();
		$this->assertTrue( $states['wpbridge_updates'] );
		$this->assertFalse( $states['wpmind_ai_gateway'] );
	}

	public function test_updater_delegates_to_plugincore_and_sanitizes_sections(): void {
		$fake_sha  = str_repeat( 'b', 64 );
		$transport = static function ( string $url, array $args ) use ( $fake_sha ): array {
			$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
			if ( 'POST' === $method && false !== strpos( $url, '/update-check' ) ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => (string) json_encode(
						[
							'plugins' => [
								'wpmind/wpmind.php' => [
									'id'           => 'updates.wenpai.net/wpmind',
									'slug'         => 'wpmind',
									'version'      => '99.0.0',
									'url'          => 'https://wpcy.com/mind',
									'package'      => 'https://updates.wenpai.net/packages/wpmind-99.0.0.zip',
									'sha256'       => $fake_sha,
									'requires'     => '6.4',
									'tested'       => '7.1',
									'requires_php' => '8.1',
								],
							],
						]
					),
				];
			}
			if ( 'GET' === $method && false !== strpos( $url, '/plugins/wpmind/info' ) ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => (string) json_encode(
						[
							'name'     => 'WPMind E2E Fake',
							'slug'     => 'wpmind',
							'version'  => '99.0.0',
							'homepage' => 'https://wpcy.com/mind',
							'sections' => [
								'description' => '<p>WPMIND-E2E-FAKE-DESCRIPTION</p><script>alert(1)</script>',
								'changelog'   => '<p>Release notes</p><script>bad()</script>',
							],
						]
					),
				];
			}
			return [
				'response' => [ 'code' => 404 ],
				'body'     => '{}',
			];
		};

		$updater = new \WPMind_Updater(
			'wpmind/wpmind.php',
			'0.12.0',
			[
				'transport'    => $transport,
				'plugins_root' => dirname( WPMIND_PLUGIN_DIR ),
			]
		);

		$this->assertTrue( $updater->is_registered() );
		$this->assertInstanceOf( \WenPai\PluginCore\Updater\UpdaterClient::class, $updater->client() );
		$this->assertSame( '1.2.0', \WPMind_Updater::VERSION );
		$this->assertSame( 'https://updates.wenpai.net/api/v1', \WPMind_Updater::API_URL );

		$upd = $updater->check_update( false, [ 'Version' => '0.12.0' ], 'wpmind/wpmind.php', [ 'zh_CN' ] );
		$this->assertIsObject( $upd );
		$this->assertSame( '99.0.0', $upd->new_version );
		$this->assertSame( $fake_sha, $upd->sha256 );

		$info = $updater->plugin_info( false, 'plugin_information', (object) [ 'slug' => 'wpmind' ] );
		$this->assertIsObject( $info );
		$this->assertSame( 'WPMind E2E Fake', $info->name );
		$this->assertStringContainsString( 'WPMIND-E2E-FAKE-DESCRIPTION', (string) $info->sections['description'] );
		$this->assertStringNotContainsString( '<script>', (string) $info->sections['description'] );
		$this->assertStringNotContainsString( '<script>', (string) $info->sections['changelog'] );
	}

	public function test_updater_yields_on_override_filters(): void {
		$GLOBALS['wpmind_test_filters']['wpmind_updater_override'] = static fn(): bool => true;
		$u1 = new \WPMind_Updater( 'wpmind/wpmind.php', '0.12.0' );
		$this->assertFalse( $u1->is_registered() );

		$GLOBALS['wpmind_test_filters'] = [];
		$GLOBALS['wpmind_test_filters']['wenpai_updater_override'] = static fn(): bool => true;
		$u2 = new \WPMind_Updater( 'wpmind/wpmind.php', '0.12.0' );
		$this->assertFalse( $u2->is_registered() );
	}
}

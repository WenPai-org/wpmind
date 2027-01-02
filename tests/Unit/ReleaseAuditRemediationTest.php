<?php
/**
 * Release Audit P0/P1 remediation regression tests for WPMind.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Modules\ApiGateway\SchemaManager;
use WPMind\Multisite\NetworkCrypto;
use WPMind\Provider\Catalog\RemoteModelLister;
use WPMind\Provider\ProviderClient;

/**
 * Verifies release audit P0/P1 security, multisite, schema, and admin UI fixes.
 */
final class ReleaseAuditRemediationTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpmind_test_options']      = [];
		$GLOBALS['wpmind_test_transients']   = [];
		$GLOBALS['wpmind_test_http_handler'] = null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpmind_test_http_handler'] = null;
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_network_admin_css_resolves_to_plugin_root_and_overview_avoids_invalid_info_tile(): void {
		$assets_php   = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Admin/AdminAssets.php' );
		$overview_php = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/overview.php' );
		$main_php     = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'wpmind.php' );

		$this->assertStringContainsString( "dirname( __DIR__, 2 ) . '/wpmind.php'", $assets_php );
		$this->assertStringNotContainsString( "dirname( __DIR__ ) . '/wpmind.php'", $assets_php );
		$this->assertStringNotContainsString( "'state'   => 'info'", $overview_php );
		$this->assertStringContainsString( "version_compare( PHP_VERSION, '8.1.0', '<' )", $main_php );
	}

	public function test_network_crypto_rejects_hardcoded_fallback_and_roundtrips_under_test_salt(): void {
		$src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Multisite/NetworkCrypto.php' );
		$this->assertStringNotContainsString( 'wpmind-default-auth-salt', $src );
		$this->assertStringNotContainsString( 'wpmind-default-secure-salt', $src );
		$this->assertStringContainsString( 'put your unique phrase here', $src );

		$cipher = NetworkCrypto::encrypt( 'sk-network-secret-998877' );
		$this->assertNotSame( '', $cipher );
		$this->assertTrue( NetworkCrypto::is_encrypted( $cipher ) );
		$this->assertSame( 'sk-network-secret-998877', NetworkCrypto::decrypt( $cipher ) );
	}

	public function test_provider_client_and_model_lister_use_safe_http_without_redirects(): void {
		$captured                           = [];
		$GLOBALS['wpmind_test_http_handler'] = static function ( string $url, array $args ) use ( &$captured ): array {
			$captured[] = [
				'url'  => $url,
				'args' => $args,
			];
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => '{"data":[{"id":"gpt-4o"}]}',
			];
		};

		// Public endpoint passes and enforces reject_unsafe_urls + redirection=0.
		$lister = new RemoteModelLister();
		$res    = $lister->refresh( 'openai', 'sk-test-key', 'https://api.openai.com/v1', false );
		$this->assertTrue( $res['ok'] );
		$this->assertCount( 1, $captured );
		$this->assertTrue( ! empty( $captured[0]['args']['reject_unsafe_urls'] ) );
		$this->assertSame( 0, $captured[0]['args']['redirection'] ?? -1 );

		// Loopback/private SSRF endpoint is rejected before HTTP handler runs.
		$ssrf = $lister->refresh( 'openai', 'sk-test-key', 'http://127.0.0.1/v1', false );
		$this->assertFalse( $ssrf['ok'] );
		$this->assertCount( 1, $captured );

		// ProviderClient enforces safe HTTP and redirection=0 as well.
		$client     = new ProviderClient();
		$client_res = $client->request(
			'openai',
			'POST',
			'https://api.openai.com/v1/chat/completions',
			[
				'api_key'     => 'sk-test-key',
				'body'        => [ 'model' => 'gpt-4o' ],
				'skip_record' => true,
			]
		);
		$this->assertTrue( $client_res['ok'] );
		$this->assertCount( 2, $captured );
		$this->assertTrue( ! empty( $captured[1]['args']['reject_unsafe_urls'] ) );
		$this->assertSame( 0, $captured[1]['args']['redirection'] ?? -1 );

		$client_ssrf = $client->request(
			'openai',
			'POST',
			'http://10.0.0.5/v1/chat/completions',
			[
				'api_key'     => 'sk-test-key',
				'body'        => [ 'model' => 'gpt-4o' ],
				'skip_record' => true,
			]
		);
		$this->assertFalse( $client_ssrf['ok'] );
		$this->assertCount( 2, $captured );
	}

	public function test_api_gateway_schema_manager_verifies_all_tables_before_persisting_version(): void {
		if ( ! class_exists( SchemaManager::class ) ) {
			require_once WPMIND_PLUGIN_DIR . 'modules/api-gateway/includes/SchemaManager.php';
		}

		$fake_wpdb = new class() {
			public string $prefix = 'wp_';
			/** @var list<string> */
			public array $tables = [];

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			public function prepare( string $query, string $arg ): string {
				return str_replace( '%s', $arg, $query );
			}

			public function get_var( string $sql ): ?string {
				foreach ( $this->tables as $table ) {
					if ( false !== strpos( $sql, $table ) ) {
						return $table;
					}
				}
				return null;
			}
		};

		$GLOBALS['wpdb'] = $fake_wpdb;

		// Only 2 of 3 tables present -> tables_exist() must return false.
		$fake_wpdb->tables = [ 'wp_wpmind_api_keys', 'wp_wpmind_api_key_usage' ];
		$this->assertFalse( SchemaManager::tables_exist() );

		// All 3 tables present -> tables_exist() returns true.
		$fake_wpdb->tables[] = 'wp_wpmind_api_audit_log';
		$this->assertTrue( SchemaManager::tables_exist() );
	}

	public function test_module_view_guards_disabled_modules_before_including_template(): void {
		$src = file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/module.php' );
		$this->assertIsString( $src );
		$this->assertMatchesRegularExpression( '/if\s*\(\s*!\s*\$wpmind_on\s*\)\s*:/', $src );
		$this->assertStringContainsString( 'Wenpai_Admin_UI::empty_state(', $src );
		$guard_pos   = strpos( $src, 'if ( ! $wpmind_on )' );
		$include_pos = strpos( $src, 'include $wpmind_tpl;' );
		$this->assertNotFalse( $guard_pos );
		$this->assertNotFalse( $include_pos );
		$this->assertGreaterThan( $guard_pos, $include_pos );
	}
}

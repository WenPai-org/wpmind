<?php
/**
 * Provider registration compatibility contract tests.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RegisterTest extends TestCase {

	private string $source;

	protected function setUp(): void {
		$this->source = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Providers/register.php' );
	}

	public function test_wordpress_connector_options_are_never_written_or_deleted(): void {
		self::assertStringNotContainsString( 'connectors_ai_', $this->source );
		self::assertStringNotContainsString( 'sync_api_key_to_connector', $this->source );
		self::assertStringNotContainsString( 'wp_connectors_init', $this->source );
		self::assertStringNotContainsString( 'register_wpmind_connectors', $this->source );
	}

	public function test_legacy_credentials_bridge_is_disabled_when_connectors_exist(): void {
		self::assertStringContainsString(
			"if ( ! class_exists( 'WP_Connector_Registry' ) )",
			$this->source
		);
		self::assertStringContainsString( 'pre_option_wp_ai_client_provider_credentials', $this->source );
	}

	public function test_provider_registry_registration_is_preserved(): void {
		self::assertStringContainsString( 'ProviderRegistrar::registerProviders', $this->source );
		self::assertStringContainsString( "add_action( 'init'", $this->source );
	}

	public function test_provider_debug_log_is_not_gated_on_bare_wp_debug(): void {
		self::assertStringNotContainsString( "defined( 'WP_DEBUG' )", $this->source );
		self::assertStringNotContainsString( '&& WP_DEBUG', $this->source );
		self::assertStringContainsString( 'WPMIND_DEBUG_PROVIDERS', $this->source );
		self::assertStringContainsString( 'WPMIND_DEBUG', $this->source );
		self::assertStringNotContainsString( 'print_r(', $this->source );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_debug_disabled_under_bare_wp_debug(): void {
		if ( ! defined( 'WP_DEBUG' ) ) {
			define( 'WP_DEBUG', true );
		}
		if ( ! function_exists( 'add_action' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}
		if ( ! function_exists( 'add_filter' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}
		require_once WPMIND_PLUGIN_DIR . 'includes/Providers/register.php';

		self::assertFalse( \WPMind\Providers\is_provider_debug_enabled() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_debug_enabled_with_explicit_opt_in_constant(): void {
		define( 'WPMIND_DEBUG_PROVIDERS', true );
		if ( ! function_exists( 'add_action' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}
		if ( ! function_exists( 'add_filter' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}
		require_once WPMIND_PLUGIN_DIR . 'includes/Providers/register.php';

		self::assertTrue( \WPMind\Providers\is_provider_debug_enabled() );
	}
}

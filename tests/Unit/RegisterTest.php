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

	public function test_provider_registration_guards_ai_client_base_classes(): void {
		self::assertStringContainsString(
			"class_exists( 'WordPress\\\\AiClient\\\\Providers\\\\OpenAiCompatibleImplementation\\\\AbstractOpenAiCompatibleModelMetadataDirectory' )",
			$this->source
		);
		self::assertStringContainsString( 'ProviderRegistrar::has_required_ai_client_classes()', $this->source );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_register_wpmind_providers_degrades_safely_when_openai_compatible_base_missing(): void {
		$GLOBALS['wpmind_test_default_registry_calls'] = 0;
		$GLOBALS['wpmind_test_wpmind_calls']           = 0;

		if ( ! function_exists( 'add_action' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}
		if ( ! function_exists( 'add_filter' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }' );
		}

		// Simulate truncated WP 7.x php-ai-client archive: short-path AiClient & strategy exist,
		// while long-path OpenAiCompatibleImplementation base classes are missing.
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
		eval( '
			namespace WordPress\\AiClient {
				class AiClient {
					public static function defaultRegistry() {
						++$GLOBALS["wpmind_test_default_registry_calls"];
						return new \\stdClass();
					}
				}
			}
			namespace {
				class WP_AI_Client_Discovery_Strategy {}
			}
			namespace WPMind {
				function wpmind() {
					++$GLOBALS["wpmind_test_wpmind_calls"];
					return new class() {
						public function get_custom_endpoints(): array {
							return [];
						}
					};
				}
			}
		' );

		require_once WPMIND_PLUGIN_DIR . 'includes/Providers/register.php';

		self::assertFalse( \WPMind\Providers\ProviderRegistrar::has_required_ai_client_classes() );

		\WPMind\Providers\register_wpmind_providers();

		self::assertSame( 0, $GLOBALS['wpmind_test_default_registry_calls'] );
		self::assertSame( 0, $GLOBALS['wpmind_test_wpmind_calls'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_registrar_skips_when_required_base_class_missing(): void {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
		eval( '
			namespace WordPress\\AiClient\\Providers {
				class ProviderRegistry {
					/** @var list<string> */
					public array $registered = [];
					public function registerProvider( string $provider_class ): void {
						$this->registered[] = $provider_class;
					}
				}
			}
			namespace WordPress\\AiClient\\Providers\\ApiBasedImplementation {
				abstract class AbstractApiProvider {}
			}
		' );

		$registry = new \WordPress\AiClient\Providers\ProviderRegistry();

		\WPMind\Providers\ProviderRegistrar::registerProviders( $registry, [] );

		self::assertSame( [], $registry->registered );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_provider_base_files_degrade_safely_when_ai_client_parents_absent(): void {
		self::assertFalse( class_exists( 'WPMind\\Providers\\AbstractOpenAiCompatibleModelMetadataDirectory' ) );
		self::assertFalse( class_exists( 'WPMind\\Providers\\AbstractOpenAiCompatibleTextGenerationModel' ) );
		self::assertFalse( class_exists( 'WPMind\\Providers\\AbstractOpenAiCompatibleProvider' ) );
		self::assertFalse( class_exists( 'WPMind\\Providers\\AuthenticatedProviderAvailability' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_has_required_ai_client_classes_returns_true_when_sdk_is_complete(): void {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
		eval( '
			namespace WordPress\\AiClient\\Providers\\Contracts {
				interface ModelMetadataDirectoryInterface {}
				interface ProviderAvailabilityInterface {}
			}
			namespace WordPress\\AiClient\\Providers\\Http\\Contracts {
				interface WithHttpTransporterInterface {}
				interface WithRequestAuthenticationInterface {}
			}
			namespace WordPress\\AiClient\\Providers\\Http\\Traits {
				trait WithHttpTransporterTrait {}
				trait WithRequestAuthenticationTrait {}
			}
			namespace WordPress\\AiClient\\Providers {
				class ProviderRegistry {}
			}
			namespace WordPress\\AiClient\\Providers\\Http\\DTO {
				class ApiKeyRequestAuthentication {}
			}
			namespace WordPress\\AiClient\\Providers\\ApiBasedImplementation {
				abstract class AbstractApiProvider {}
			}
			namespace WordPress\\AiClient\\Providers\\OpenAiCompatibleImplementation {
				abstract class AbstractOpenAiCompatibleModelMetadataDirectory {}
				abstract class AbstractOpenAiCompatibleTextGenerationModel {}
			}
		' );

		self::assertTrue( \WPMind\Providers\ProviderRegistrar::has_required_ai_client_classes() );
	}

	public function test_readme_matches_vendored_kit_version_and_includes_opcache_upgrade_notice(): void {
		$kit_version = trim( (string) file_get_contents( WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/VERSION' ) );
		$readme      = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'readme.txt' );

		self::assertNotSame( '', $kit_version );
		self::assertStringContainsString( '`wenpai-admin-ui` v' . $kit_version, $readme );
		self::assertStringNotContainsString( 'v0.18.8', $readme );
		self::assertStringContainsString( '== Upgrade Notice ==', $readme );
		self::assertStringContainsString( '0.6.0', $readme );
		self::assertStringContainsString( 'OPcache', $readme );
	}
}

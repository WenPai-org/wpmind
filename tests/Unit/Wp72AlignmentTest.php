<?php
/**
 * WordPress 7.2 Core Alignment & P0 Bugfix unit tests.
 *
 * Covers:
 * 1. WenpaiCloudProvider + ProviderRegistrar (wenpai_cloud registered, custom_base_url not skipped).
 * 2. ConnectorsBridge WP 7.2 schema (no base_url, plugin/constant_name/env_var_name, clean re-registration).
 * 3. MCP Gateway mind/chat HTTP 405 fix (readonly=false, idempotent=false), WP 7.1 meta.public,
 *    WP 7.2 required_capabilities, and deduplication of mind/get-* vs canonical wpmind/*.
 * 4. Anti-double-counting guard for WP 7.0+ Core AI prompt & WP 7.2+ embedding lifecycle hooks.
 * 5. WP 7.2 Embedding API environment detection, Site Health debug info, Multisite prevent filter,
 *    and Services admin Connectors provenance UI contract.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use WPMind\Failover\FailoverManager;
use WPMind\MCP\Gateway;
use WPMind\MCP\GovernanceToolsBridge;
use WPMind\Multisite\NetworkBootstrap;
use WPMind\Multisite\NetworkPool;
use WPMind\Provider\Compat\AiClientEnvironment;
use WPMind\Provider\Compat\ConnectorsBridge;
use WPMind\Provider\Compat\SiteHealth;
use WPMind\Provider\WenpaiCloud;
use WPMind\Providers\ProviderRegistrar;
use WPMind\WPMind;

final class Wp72AlignmentTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpmind_test_options']      = [];
		$GLOBALS['wpmind_test_site_options'] = [];
		$GLOBALS['wpmind_test_transients']   = [];
		$GLOBALS['wpmind_test_actions']      = [];
		$GLOBALS['wpmind_test_filters']      = [];
		$GLOBALS['wpmind_test_abilities']    = [];
		$GLOBALS['wpmind_test_multisite']    = false;
		$GLOBALS['wpmind_test_blog_id']      = 1;
		$GLOBALS['wpmind_test_can']          = [
			'manage_options'         => true,
			'manage_network_options' => true,
		];

		ConnectorsBridge::reset();
		NetworkBootstrap::reset();
		GovernanceToolsBridge::reset();
		$this->reset_singletons();
		if ( class_exists( WPMind::class ) ) {
			WPMind::reset_core_ai_tracking();
		}
	}

	private function reset_singletons(): void {
		foreach ( [ Gateway::class, FailoverManager::class ] as $class ) {
			if ( ! class_exists( $class ) ) {
				continue;
			}
			$ref = new ReflectionClass( $class );
			if ( $ref->hasProperty( 'instance' ) ) {
				$prop = $ref->getProperty( 'instance' );
				$prop->setAccessible( true );
				$prop->setValue( null, null );
			}
		}
	}

	public function test_wenpai_cloud_provider_registered_and_custom_base_url_not_skipped(): void {
		$supported = ProviderRegistrar::getSupportedProviderIds();
		self::assertContains( WenpaiCloud::PROVIDER_ID, $supported );
		self::assertSame(
			'WPMind\\Providers\\WenpaiCloudProvider',
			ProviderRegistrar::getProviderClass( WenpaiCloud::PROVIDER_ID )
		);
		self::assertFileExists( WPMIND_PLUGIN_DIR . 'includes/Providers/WenpaiCloudProvider.php' );
		self::assertFileExists( WPMIND_PLUGIN_DIR . 'includes/Providers/WenpaiCloud/WenpaiCloudTextGenerationModel.php' );
		self::assertFileExists( WPMIND_PLUGIN_DIR . 'includes/Providers/WenpaiCloud/WenpaiCloudModelMetadataDirectory.php' );

		$provider_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Providers/WenpaiCloudProvider.php' );
		self::assertStringContainsString( 'extends AbstractOpenAiCompatibleProvider', $provider_src );
		self::assertStringContainsString( 'EndpointRepository::resolve(', $provider_src );
		self::assertStringContainsString( 'WenpaiCloud::PROVIDER_ID', $provider_src );

		$registrar_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Providers/ProviderRegistrar.php' );
		self::assertStringNotContainsString( "['custom_base_url']", $registrar_src );
		self::assertStringNotContainsString( '->custom_base_url', $registrar_src );
		self::assertStringNotContainsString( 'if ( \WPMind\Provider\WenpaiCloud::PROVIDER_ID === $key )', $registrar_src );

		$abstract_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Providers/AbstractOpenAiCompatibleProvider.php' );
		self::assertStringContainsString( 'isEmbeddingGeneration()', $abstract_src );
		self::assertStringContainsString( 'embeddingGenerationModelClass()', $abstract_src );

		$meta = ProviderRegistrar::getConnectorMeta();
		self::assertArrayHasKey( 'wenpai_cloud', $meta );
		self::assertArrayHasKey( 'deepseek', $meta );
		self::assertStringContainsString( 'DeepSeek', $meta['deepseek']['description'] );
	}

	public function test_connectors_bridge_wp72_schema_and_clean_reregistration(): void {
		$bridge_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Provider/Compat/ConnectorsBridge.php' );
		self::assertStringNotContainsString( 'wp_has_connector', $bridge_src );
		self::assertStringNotContainsString( 'wp_register_connector', $bridge_src );

		$defs = ConnectorsBridge::get_connector_definitions();
		self::assertArrayHasKey( 'wenpai_cloud', $defs );
		self::assertArrayHasKey( 'deepseek', $defs );

		foreach ( $defs as $id => $def ) {
			self::assertArrayNotHasKey( 'base_url', $def, "Connector {$id} must not pass stripped base_url" );
			self::assertSame( 'ai_provider', $def['type'], $id );
			self::assertSame( WPMIND_PLUGIN_BASENAME, $def['plugin']['file'], $id );
			self::assertSame( '__return_true', $def['plugin']['is_active'], $id );
			$expected_env = strtoupper( str_replace( '-', '_', $id ) ) . '_API_KEY';
			self::assertSame( $expected_env, $def['authentication']['constant_name'], $id );
			self::assertSame( $expected_env, $def['authentication']['env_var_name'], $id );
			self::assertSame( "connectors_ai_{$id}_api_key", $def['authentication']['setting_name'], $id );
		}

		// Simulate WP 7.2 WP_Connector_Registry where core auto-discovered providers at init:15.
		$registry = new class() {
			/** @var array<string, array<string, mixed>> */
			public array $items = [];

			/** @var list<string> */
			public array $unregistered = [];

			public int $duplicate_errors = 0;

			public function is_registered( string $id ): bool {
				return isset( $this->items[ $id ] );
			}

			public function unregister( string $id ): ?array {
				if ( ! isset( $this->items[ $id ] ) ) {
					return null;
				}
				$prev = $this->items[ $id ];
				unset( $this->items[ $id ] );
				$this->unregistered[] = $id;
				return $prev;
			}

			/**
			 * @param array<string, mixed> $args Connector metadata.
			 * @return array<string, mixed>|null
			 */
			public function register( string $id, array $args ): ?array {
				if ( isset( $this->items[ $id ] ) ) {
					++$this->duplicate_errors;
					return null;
				}
				$this->items[ $id ] = $args;
				return $args;
			}
		};

		// Seed auto-discovered English stubs for wenpai_cloud and qwen.
		$registry->register( 'wenpai_cloud', [ 'name' => 'Auto Wenpai', 'description' => '' ] );
		$registry->register( 'qwen', [ 'name' => 'Auto Qwen', 'description' => '' ] );

		$synced = ConnectorsBridge::sync_connectors( $registry );

		self::assertSame( 0, $registry->duplicate_errors, 'Re-registration must unregister first to avoid _doing_it_wrong()' );
		self::assertContains( 'wenpai_cloud', $registry->unregistered );
		self::assertContains( 'qwen', $registry->unregistered );
		self::assertContains( 'wenpai_cloud', $synced );
		self::assertContains( 'qwen', $synced );
		self::assertSame( '文派心思 (Wenpai Cloud)', $registry->items['wenpai_cloud']['name'] );
		self::assertSame( WPMIND_PLUGIN_BASENAME, $registry->items['qwen']['plugin']['file'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_abilities_http_405_fix_public_flag_required_capabilities_and_dedup(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub for WP Abilities API.
			eval( 'function wp_register_ability( string $name, array $args ): array { $GLOBALS["wpmind_test_abilities"][ $name ] = $args; return $args; }' );
		}
		if ( ! function_exists( 'wp_has_ability' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub for WP Abilities API.
			eval( 'function wp_has_ability( string $name ): bool { return isset( $GLOBALS["wpmind_test_abilities"][ $name ] ); }' );
		}

		$gateway = Gateway::instance();
		$gateway->register_abilities();

		// Duplicate mind/get-* abilities are removed in favor of canonical wpmind/* governance abilities.
		self::assertArrayNotHasKey( 'mind/get-providers', $GLOBALS['wpmind_test_abilities'] );
		self::assertArrayNotHasKey( 'mind/get-usage-stats', $GLOBALS['wpmind_test_abilities'] );
		self::assertArrayNotHasKey( 'mind/get-budget-status', $GLOBALS['wpmind_test_abilities'] );

		$allowed_ability_properties = [
			'label',
			'description',
			'category',
			'execute_callback',
			'permission_callback',
			'input_schema',
			'output_schema',
			'meta',
			'ability_class',
		];

		// mind/chat must NOT be readonly or idempotent (prevents WP 7.2 REST HTTP 405 on POST).
		self::assertArrayHasKey( 'mind/chat', $GLOBALS['wpmind_test_abilities'] );
		$chat = $GLOBALS['wpmind_test_abilities']['mind/chat'];
		self::assertFalse( $chat['meta']['annotations']['readonly'] );
		self::assertFalse( $chat['meta']['annotations']['destructive'] );
		self::assertFalse( $chat['meta']['annotations']['idempotent'] );
		self::assertTrue( $chat['meta']['public'] );
		self::assertArrayNotHasKey( 'required_capabilities', $chat );
		self::assertSame( [ 'manage_options' ], $chat['meta']['required_capabilities'] );
		self::assertIsCallable( $chat['permission_callback'] );

		// mind/switch-strategy also has meta.public and meta.required_capabilities.
		self::assertArrayHasKey( 'mind/switch-strategy', $GLOBALS['wpmind_test_abilities'] );
		$switch = $GLOBALS['wpmind_test_abilities']['mind/switch-strategy'];
		self::assertTrue( $switch['meta']['public'] );
		self::assertArrayNotHasKey( 'required_capabilities', $switch );
		self::assertSame( [ 'manage_options' ], $switch['meta']['required_capabilities'] );

		// GovernanceToolsBridge registers the 4 canonical wpmind/* abilities with meta.required_capabilities & meta.public.
		$gov_registered = GovernanceToolsBridge::register_abilities_and_collect();
		self::assertSame( GovernanceToolsBridge::ALLOWED_TOOLS, $gov_registered );

		foreach ( [ 'wpmind/get-providers', 'wpmind/get-usage-stats', 'wpmind/get-budget-status' ] as $site_ability ) {
			$def = $GLOBALS['wpmind_test_abilities'][ $site_ability ];
			self::assertTrue( $def['meta']['public'], $site_ability );
			self::assertArrayNotHasKey( 'required_capabilities', $def, $site_ability );
			self::assertSame( [ 'manage_options' ], $def['meta']['required_capabilities'], $site_ability );
			self::assertIsCallable( $def['permission_callback'], $site_ability );
		}

		$net_def = $GLOBALS['wpmind_test_abilities']['wpmind/network-usage-summary'];
		self::assertTrue( $net_def['meta']['public'] );
		self::assertArrayNotHasKey( 'required_capabilities', $net_def );
		self::assertSame( [ 'manage_network_options' ], $net_def['meta']['required_capabilities'] );
		self::assertIsCallable( $net_def['permission_callback'] );

		// Guard against WP 6.9+/7.1 WP_Ability::__construct _doing_it_wrong invalid property notices.
		foreach ( $GLOBALS['wpmind_test_abilities'] as $ability_name => $ability_args ) {
			$invalid_keys = array_diff( array_keys( $ability_args ), $allowed_ability_properties );
			self::assertSame( [], array_values( $invalid_keys ), 'Invalid WP_Ability top-level property on ' . $ability_name );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_core_ai_prompt_and_embedding_avoid_double_counting(): void {
		if ( ! function_exists( 'register_activation_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub for plugin main file.
			eval( 'function register_activation_hook( string $file, callable $callback ): void {}' );
		}
		if ( ! function_exists( 'register_deactivation_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub for plugin main file.
			eval( 'function register_deactivation_hook( string $file, callable $callback ): void {}' );
		}
		if ( ! function_exists( 'wp_doing_ajax' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub for plugin main file.
			eval( 'function wp_doing_ajax(): bool { return false; }' );
		}
		if ( ! class_exists( WPMind::class ) ) {
			require_once WPMIND_PLUGIN_DIR . 'wpmind.php';
		}

		$ref    = new ReflectionClass( WPMind::class );
		$plugin = $ref->newInstanceWithoutConstructor();
		$prop   = $ref->getProperty( 'custom_endpoints' );
		$prop->setAccessible( true );
		$prop->setValue(
			$plugin,
			[
				'deepseek' => [
					'enabled'           => true,
					'resolved_base_url' => 'https://api.deepseek.com/v1',
				],
			]
		);

		$http_ok = [
			'response' => [ 'code' => 200 ],
			'body'     => (string) wp_json_encode(
				[
					'model' => 'deepseek-chat',
					'usage' => [
						'prompt_tokens'     => 100,
						'completion_tokens' => 40,
					],
				]
			),
		];

		// 1. Prompt lifecycle: before -> http_api_debug -> after_generate_result => usage fired ONCE.
		WPMind::reset_core_ai_tracking();
		$plugin->on_before_core_ai_call();
		self::assertTrue( WPMind::is_in_core_ai_call() );

		$plugin->track_ai_request_result( $http_ok, 'response', 'Requests', [], 'https://api.deepseek.com/v1/chat/completions' );
		self::assertEmpty( $GLOBALS['wpmind_test_actions']['wpmind_usage_record'] ?? [], 'http_api_debug must skip usage during core AI call' );

		$prompt_event = $this->make_mock_core_event( 'deepseek', 'deepseek-chat', 100, 40, 140 );
		$plugin->capture_core_ai_usage( $prompt_event );
		self::assertFalse( WPMind::is_in_core_ai_call() );

		$records = $GLOBALS['wpmind_test_actions']['wpmind_usage_record'] ?? [];
		self::assertCount( 1, $records, 'Core AI prompt call must record usage exactly once' );
		self::assertSame( 'deepseek', $records[0][0] );
		self::assertSame( 'deepseek-chat', $records[0][1] );
		self::assertSame( 100, $records[0][2] );
		self::assertSame( 40, $records[0][3] );
		self::assertSame( 'wp_core_ai', $records[0][5] );

		// 2. Embedding lifecycle: before -> http_api_debug -> after_generate_embedding => usage fired ONCE with wp_core_embedding.
		$GLOBALS['wpmind_test_actions'] = [];
		$plugin->on_before_core_ai_call();
		$plugin->track_ai_request_result( $http_ok, 'response', 'Requests', [], 'https://api.deepseek.com/v1/embeddings' );
		self::assertEmpty( $GLOBALS['wpmind_test_actions']['wpmind_usage_record'] ?? [] );

		$embed_event = $this->make_mock_core_event( 'deepseek', 'text-embedding-3-small', 0, 0, 64 );
		$plugin->capture_core_embedding_usage( $embed_event );
		self::assertFalse( WPMind::is_in_core_ai_call() );

		$embed_records = $GLOBALS['wpmind_test_actions']['wpmind_usage_record'] ?? [];
		self::assertCount( 1, $embed_records, 'Core AI embedding call must record usage exactly once' );
		self::assertSame( 64, $embed_records[0][2], 'Embedding totalTokens fallback populates input_tokens' );
		self::assertSame( 0, $embed_records[0][3] );
		self::assertSame( 'wp_core_embedding', $embed_records[0][5] );

		// 3. Failed HTTP call during core AI call cleans up depth (after_generate_* never fires on error).
		$GLOBALS['wpmind_test_actions'] = [];
		$plugin->on_before_core_ai_call();
		self::assertTrue( WPMind::is_in_core_ai_call() );
		$plugin->track_ai_request_result(
			new \WP_Error( 'http_request_failed', 'timeout' ),
			'response',
			'Requests',
			[],
			'https://api.deepseek.com/v1/chat/completions'
		);
		self::assertFalse( WPMind::is_in_core_ai_call(), 'Depth must decrement on HTTP failure so state never leaks' );
		self::assertEmpty( $GLOBALS['wpmind_test_actions']['wpmind_usage_record'] ?? [] );

		// 4. SDKAdapter guard cleans up leaked depth on early exception.
		WPMind::begin_sdk_call();
		$plugin->on_before_core_ai_call();
		self::assertTrue( WPMind::is_in_core_ai_call() );
		WPMind::end_sdk_call();
		self::assertFalse( WPMind::is_in_core_ai_call() );
	}

	public function test_embedding_environment_site_health_multisite_guard_and_services_provenance(): void {
		// AiClientEnvironment exposes has_embedding_fn.
		$env = AiClientEnvironment::detect();
		self::assertArrayHasKey( 'has_embedding_fn', $env );
		self::assertFalse( $env['has_embedding_fn'] );

		// SiteHealth debug info exposes wp_ai_client_embedding().
		$info = SiteHealth::debug_information( [] );
		self::assertArrayHasKey( 'has_embedding_fn', $info['wpmind-ai-client']['fields'] );
		self::assertSame( 'wp_ai_client_embedding()', $info['wpmind-ai-client']['fields']['has_embedding_fn']['label'] );
		self::assertSame( 'no', $info['wpmind-ai-client']['fields']['has_embedding_fn']['value'] );

		// NetworkBootstrap::filter_prevent_embedding() single-site never blocks; already-prevented stays true.
		self::assertFalse( NetworkBootstrap::filter_prevent_embedding( false ) );
		self::assertTrue( NetworkBootstrap::filter_prevent_embedding( true ) );

		// Verify hook registration in NetworkBootstrap::init().
		$bootstrap_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Multisite/NetworkBootstrap.php' );
		self::assertStringContainsString( "'wp_ai_client_prevent_embedding'", $bootstrap_src );

		// Services template Connectors provenance contract (zero inline styles, clean Chinese copy).
		$services_src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'templates/admin/views/services.php' );
		self::assertStringContainsString( '来源：WordPress 连接器', $services_src );
		self::assertStringContainsString( '管理 WordPress 连接器', $services_src );
		self::assertStringContainsString( "admin_url( 'options-connectors.php' )", $services_src );
		self::assertStringContainsString( "class_exists( 'WP_Connector_Registry' )", $services_src );
		self::assertStringNotContainsString( 'style=', $services_src );
	}

	/**
	 * Build a minimal mock event matching WP 7.0/7.2 AfterGenerate*Event contract.
	 */
	private function make_mock_core_event( string $provider_id, string $model_name, int $prompt_tokens, int $completion_tokens, int $total_tokens ): object {
		return new class( $provider_id, $model_name, $prompt_tokens, $completion_tokens, $total_tokens ) {
			public function __construct(
				private string $provider_id,
				private string $model_name,
				private int $prompt_tokens,
				private int $completion_tokens,
				private int $total_tokens
			) {}

			public function getModel(): object {
				$pid  = $this->provider_id;
				$name = $this->model_name;
				return new class( $pid, $name ) {
					public function __construct( private string $pid, private string $name ) {}

					public function providerMetadata(): object {
						$pid = $this->pid;
						return new class( $pid ) {
							public function __construct( private string $pid ) {}
							public function getId(): string {
								return $this->pid;
							}
						};
					}

					public function metadata(): object {
						$name = $this->name;
						return new class( $name ) {
							public function __construct( private string $name ) {}
							public function getName(): string {
								return $this->name;
							}
						};
					}
				};
			}

			public function getResult(): object {
				$in    = $this->prompt_tokens;
				$out   = $this->completion_tokens;
				$total = $this->total_tokens;
				return new class( $in, $out, $total ) {
					public function __construct( private int $in, private int $out, private int $total ) {}

					public function getTokenUsage(): object {
						$in    = $this->in;
						$out   = $this->out;
						$total = $this->total;
						return new class( $in, $out, $total ) {
							public function __construct( private int $in, private int $out, private int $total ) {}
							public function getPromptTokens(): int {
								return $this->in;
							}
							public function getCompletionTokens(): int {
								return $this->out;
							}
							public function getTotalTokens(): int {
								return $this->total;
							}
						};
					}
				};
			}
		};
	}
}

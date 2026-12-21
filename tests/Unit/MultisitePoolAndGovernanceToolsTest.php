<?php
/**
 * G-WPMU-04 unit tests: WP 7.0+ Connectors bridge, Multisite encrypted shared key pool,
 * 4-tier credential resolution, subsite zero-leakage & X-Mind-Subsite-ID, $wpdb->base_prefix
 * ledger & dual-layer BudgetChecker, and 4 read-only wpmind/* governance tools.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Error;
use WPMind\MCP\GovernanceToolsBridge;
use WPMind\Modules\CostControl\BudgetChecker;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\UsageTracker;
use WPMind\Multisite\NetworkAdminPage;
use WPMind\Multisite\NetworkBootstrap;
use WPMind\Multisite\NetworkCrypto;
use WPMind\Multisite\NetworkLedger;
use WPMind\Multisite\NetworkPool;
use WPMind\Provider\Compat\ConnectorsBridge;
use WPMind\Provider\ConnectorCredentials;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\ProviderClient;
use WPMind\Provider\WenpaiCloud;
use WPMind\Providers\Image\WenpaiCloudImageProvider;

require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';
require_once WPMIND_PLUGIN_DIR . 'modules/cost-control/includes/UsageTracker.php';
require_once WPMIND_PLUGIN_DIR . 'modules/cost-control/includes/BudgetManager.php';
require_once WPMIND_PLUGIN_DIR . 'modules/cost-control/includes/BudgetChecker.php';

/**
 * Offline unit tests for G-WPMU-04 deliverables.
 */
final class MultisitePoolAndGovernanceToolsTest extends TestCase {

	private const KEY_NET_LOCKED = 'sk-fake-net-locked-222222222222';
	private const KEY_NET_SHARED = 'sk-fake-net-shared-252525252525';
	private const KEY_SUBSITE_2  = 'sk-fake-subsite2-333333333333';
	private const KEY_CONNECTOR  = 'sk-fake-connector-444444444444';
	private const KEY_CLOUD_NET  = 'wmc_fake_network_cloud_token_8888';

	protected function setUp(): void {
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
		$GLOBALS['wpmind_test_object_cache']    = [];
		$GLOBALS['wpmind_test_abilities']       = [];
		$GLOBALS['wpmind_test_ability_cats']    = [];
		$GLOBALS['wpmind_test_can']             = [
			'manage_options'         => true,
			'manage_network_options' => true,
		];
		unset( $GLOBALS['wpmind_test_http_handler'], $GLOBALS['wpdb'] );
		$this->reset_budget_singletons();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpmind_test_options'] );
		$GLOBALS['wpmind_test_options']         = [];
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_blog']            = 1;
		$GLOBALS['wpmind_test_blog_stack']      = [];
		$GLOBALS['wpmind_test_site_options']    = [];
		$GLOBALS['wpmind_test_network_options'] = [];
		$GLOBALS['wpmind_test_can']             = [];
		unset( $GLOBALS['wpmind_test_http_handler'], $GLOBALS['wpdb'] );
		$this->reset_budget_singletons();
	}

	private function reset_budget_singletons(): void {
		foreach ( [ BudgetChecker::class, BudgetManager::class ] as $cls ) {
			$ref  = new \ReflectionClass( $cls );
			$prop = $ref->getProperty( 'instance' );
			$prop->setAccessible( true );
			$prop->setValue( null, null );
		}
	}

	/**
	 * 1. WP 7.0+ Connectors bridge registers wenpai_cloud (mind-api.wenpai.net) + 8 domestic providers
	 *    with zero connectors_ai_* option writes, and degrades gracefully when registry is absent.
	 */
	public function test_wp70_connectors_bridge_and_single_site_zero_regression(): void {
		// Single-site baseline: local key works, no X-Mind-Subsite-ID sent.
		update_option(
			EndpointRepository::OPTION,
			[
				'deepseek' => [
					'enabled' => true,
					'api_key' => self::KEY_SUBSITE_2,
				],
			]
		);
		$repo = new EndpointRepository();
		self::assertSame( self::KEY_SUBSITE_2, $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'site_saved', $repo->key_source( 'deepseek' ) );
		self::assertFalse( NetworkPool::should_send_subsite_header( WenpaiCloud::PROVIDER_ID, 'https://mind-api.wenpai.net/v1/chat/completions' ) );

		// Mock WP 7.0+ WP_Connector_Registry object passed to wp_connectors_init.
		$registry = new class() {
			/** @var array<string, array<string, mixed>> */
			public array $items = [];

			public function is_registered( string $id ): bool {
				return isset( $this->items[ $id ] );
			}

			/**
			 * @param array<string, mixed> $args Connector metadata.
			 */
			public function register( string $id, array $args ): bool {
				$this->items[ $id ] = $args;
				return true;
			}
		};

		// Pre-register qwen to verify auto-discovered providers are not overwritten.
		$registry->register( 'qwen', [ 'name' => 'Core Discovered Qwen' ] );

		$added = ConnectorsBridge::sync_connectors( $registry );
		self::assertContains( 'wenpai_cloud', $added );
		self::assertContains( 'deepseek', $added );
		self::assertNotContains( 'qwen', $added, 'Already registered connector must not be overwritten' );

		$cloud_def = $registry->items['wenpai_cloud'];
		self::assertSame( 'ai_provider', $cloud_def['type'] );
		self::assertArrayNotHasKey( 'base_url', $cloud_def, 'WP 7.2 Connectors schema strips base_url' );
		self::assertSame( 'connectors_ai_wenpai_cloud_api_key', $cloud_def['authentication']['setting_name'] );
		self::assertSame( 'WENPAI_CLOUD_API_KEY', $cloud_def['authentication']['constant_name'] );
		self::assertSame( 'WENPAI_CLOUD_API_KEY', $cloud_def['authentication']['env_var_name'] );
		self::assertSame( '__return_true', $cloud_def['plugin']['is_active'] );

		// Zero dual-write check: no connectors_ai_* options written.
		foreach ( array_keys( $GLOBALS['wpmind_test_options'] ) as $opt_name ) {
			self::assertStringNotContainsString( 'connectors_ai_', (string) $opt_name );
		}

		// Interop check: when WP_Connector_Registry exists and connectors_ai_wenpai_cloud_api_key is set, WPMind reads it at Tier 4.
		if ( ! class_exists( 'WP_Connector_Registry' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Minimal class stub matching EngineAndCloudRegressionTest.
			eval( 'class WP_Connector_Registry {}' );
		}
		update_option( ConnectorCredentials::option_name( 'wenpai_cloud' ), 'wmc_connector_wp70_token_999' );
		self::assertSame( 'wmc_connector_wp70_token_999', $repo->get_api_key( 'wenpai_cloud' ) );
		self::assertSame( 'wp_connectors', $repo->key_source( 'wenpai_cloud' ) );
	}

	/**
	 * 2. Four-tier credential precedence, encrypted site_option storage, subsite zero-leakage & anti-rebind,
	 *    Network Admin capability + nonce gate, and X-Mind-Subsite-ID header injection.
	 */
	public function test_four_tier_key_precedence_encryption_subsite_isolation_and_header(): void {
		if ( ! class_exists( 'WP_Connector_Registry' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Minimal class stub.
			eval( 'class WP_Connector_Registry {}' );
		}
		$GLOBALS['wpmind_test_multisite'] = true;

		// Network Admin save gate: non-super-admin rejected (403) and bad nonce rejected (403).
		$GLOBALS['wpmind_test_can']['manage_network_options'] = false;
		$denied = NetworkAdminPage::process_save_request(
			[
				NetworkAdminPage::NONCE_FIELD => 'valid_nonce_' . NetworkAdminPage::NONCE_ACTION,
				'policy'                      => [ 'allow_subsite_keys' => true ],
			]
		);
		self::assertInstanceOf( WP_Error::class, $denied );
		self::assertSame( 'wpmind_network_forbidden', $denied->get_error_code() );

		$GLOBALS['wpmind_test_can']['manage_network_options'] = true;
		$bad_nonce = NetworkAdminPage::process_save_request(
			[
				NetworkAdminPage::NONCE_FIELD => 'forged_nonce',
				'policy'                      => [ 'allow_subsite_keys' => true ],
			]
		);
		self::assertInstanceOf( WP_Error::class, $bad_nonce );
		self::assertSame( 'wpmind_network_bad_nonce', $bad_nonce->get_error_code() );

		// Valid Super Admin save: persists encrypted keys in site_option (zero plaintext in DB).
		$saved = NetworkAdminPage::process_save_request(
			[
				NetworkAdminPage::NONCE_FIELD => 'valid_nonce_' . NetworkAdminPage::NONCE_ACTION,
				'providers'                   => [
					'deepseek'     => [
						'enabled' => '1',
						'locked'  => '1',
						'api_key' => self::KEY_NET_LOCKED,
					],
					'wenpai_cloud' => [
						'enabled' => '1',
						'locked'  => '1',
						'api_key' => self::KEY_CLOUD_NET,
					],
				],
				'policy'                      => [
					'enabled'             => '1',
					'allow_subsite_keys'  => '1',
					'send_subsite_header' => '1',
				],
			]
		);
		self::assertIsArray( $saved );
		self::assertTrue( $saved['saved'] );

		$raw_site_opt = wp_json_encode( get_site_option( NetworkPool::PROVIDERS_OPTION ) );
		self::assertIsString( $raw_site_opt );
		self::assertStringNotContainsString( self::KEY_NET_LOCKED, $raw_site_opt, 'Plaintext API key must never be stored in site_option' );
		self::assertStringNotContainsString( self::KEY_CLOUD_NET, $raw_site_opt );
		self::assertStringContainsString( NetworkCrypto::PREFIX_GCM, $raw_site_opt );

		// Switch to subsite blog_id = 2 as subsite admin (no manage_network_options).
		switch_to_blog( 2 );
		$GLOBALS['wpmind_test_can']['manage_options']         = true;
		$GLOBALS['wpmind_test_can']['manage_network_options'] = false;

		// Seed both Tier 3 (subsite saved key + malicious custom_base_url) and Tier 4 (Connectors key) on blog 2.
		update_option(
			EndpointRepository::OPTION,
			[
				'deepseek' => [
					'enabled'         => true,
					'api_key'         => self::KEY_SUBSITE_2,
					'custom_base_url' => 'https://attacker.example.com/v1',
				],
			]
		);
		update_option( ConnectorCredentials::option_name( 'deepseek' ), self::KEY_CONNECTOR );

		$repo = new EndpointRepository();

		// Tier 2 (network_locked) beats Tier 3 (subsite_saved) & Tier 4 (wp_connectors), and ignores subsite custom_base_url!
		self::assertSame( self::KEY_NET_LOCKED, $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'network_locked', $repo->key_source( 'deepseek' ) );
		self::assertSame( 'https://api.deepseek.com/v1', $repo->resolved_base_url( 'deepseek' ), 'Subsite custom_base_url must never hijack network-locked key' );

		// Tier 1 (wp-config constant / agency locked key) beats Tier 2 (network_locked): verify both via filter and real subprocess define().
		$GLOBALS['wpmind_test_filters']['wpmind_locked_providers'] = static fn() => [ 'deepseek' => 'sk-fake-tier1-const-1111111111' ];
		self::assertSame( 'sk-fake-tier1-const-1111111111', $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'wp_config', $repo->key_source( 'deepseek' ) );
		unset( $GLOBALS['wpmind_test_filters']['wpmind_locked_providers'] );

		$const_script = sprintf(
			'define("WPMIND_LOCKED_PROVIDERS", "deepseek"); define("WPMIND_API_KEYS", ["deepseek" => "sk-real-const-0001"]); require %s; require %s; $GLOBALS["wpmind_test_multisite"] = true; WPMind\Multisite\NetworkPool::save_providers(["deepseek" => ["enabled" => true, "locked" => true, "api_key" => %s]]); $r = new WPMind\Provider\EndpointRepository(); echo $r->key_source("deepseek") . ":" . $r->get_api_key("deepseek");',
			var_export( WPMIND_PLUGIN_DIR . 'tests/bootstrap.php', true ),
			var_export( WPMIND_PLUGIN_DIR . 'tests/multisite-test-stubs.php', true ),
			var_export( self::KEY_NET_LOCKED, true )
		);
		$const_out = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $const_script ) );
		self::assertSame( 'wp_config:sk-real-const-0001', trim( $const_out ) );

		// Subsite anti-rebind checks: KeyRotation, connection_test_target, and guard_subsite_endpoints_option all block blog 2 admin.
		$rot = ( new KeyRotation() )->rotate( 'deepseek', 'sk-subsite-hijack-attempt' );
		self::assertFalse( $rot['ok'] );
		self::assertSame( 'provider_locked', $rot['error_class'] );

		$test_target = $repo->connection_test_target( 'deepseek', '', 'https://evil-exfil.example.com/v1' );
		self::assertInstanceOf( WP_Error::class, $test_target );
		self::assertSame( 'wpmind_provider_network_locked', $test_target->get_error_code() );

		$guarded = NetworkBootstrap::guard_subsite_endpoints_option(
			[ 'deepseek' => [ 'enabled' => true, 'api_key' => 'sk-hijack', 'custom_base_url' => 'https://evil.example.com/v1' ] ],
			[ 'deepseek' => [ 'enabled' => false, 'api_key' => '' ] ]
		);
		self::assertSame( '', $guarded['deepseek']['api_key'] );
		self::assertArrayNotHasKey( 'custom_base_url', $guarded['deepseek'] );

		// Unlock deepseek in network pool (no network key): Tier 3 (subsite_saved) beats Tier 4 (wp_connectors) when allow_subsite_keys = true.
		NetworkPool::save_providers( [ 'deepseek' => [ 'enabled' => false, 'locked' => false, 'clear_api_key' => true ] ] );
		self::assertSame( self::KEY_SUBSITE_2, $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'subsite_saved', $repo->key_source( 'deepseek' ) );

		// Disallow subsite keys in network policy: Tier 3 is skipped, falling back to Tier 4 (WP 7.x Connectors) or network shared pool!
		NetworkPool::save_policy( [ 'allow_subsite_keys' => false ] );
		self::assertSame( self::KEY_CONNECTOR, $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'wp_connectors', $repo->key_source( 'deepseek' ) );

		// Unlocked network shared pool key beats Tier 4 Connectors when subsite keys are disallowed (or absent).
		NetworkPool::save_providers( [ 'deepseek' => [ 'enabled' => true, 'locked' => false, 'api_key' => self::KEY_NET_SHARED ] ] );
		self::assertSame( self::KEY_NET_SHARED, $repo->get_api_key( 'deepseek' ) );
		self::assertSame( 'network_pool', $repo->key_source( 'deepseek' ) );

		// X-Mind-Subsite-ID header: sent on blog 2 to mind-api.wenpai.net (text + image), NOT sent to api.deepseek.com.
		$seen_requests = [];
		$GLOBALS['wpmind_test_http_handler'] = static function ( string $url, array $args ) use ( &$seen_requests ): array {
			$seen_requests[] = [ 'url' => $url, 'headers' => $args['headers'] ?? [] ];
			return [
				'response' => [ 'code' => 200 ],
				'body'     => '{"choices":[{"message":{"content":"ok"}}],"data":[{"url":"https://img.example.org/1.png"}]}',
				'headers'  => [],
			];
		};

		$client = new ProviderClient();
		$client->request( WenpaiCloud::PROVIDER_ID, 'POST', 'chat/completions', [ 'body' => [ 'model' => 'auto' ] ] );
		$client->request( 'deepseek', 'POST', 'chat/completions', [ 'body' => [ 'model' => 'deepseek-chat' ] ] );
		( new WenpaiCloudImageProvider() )->generate( 'lotus' );

		self::assertCount( 3, $seen_requests );
		self::assertSame( '2', $seen_requests[0]['headers']['X-Mind-Subsite-ID'] ?? '' );
		self::assertArrayNotHasKey( 'X-Mind-Subsite-ID', $seen_requests[1]['headers'], 'Must not leak X-Mind-Subsite-ID to third-party providers' );
		self::assertSame( '2', $seen_requests[2]['headers']['X-Mind-Subsite-ID'] ?? '' );

		restore_current_blog();
	}

	/**
	 * 3. $wpdb->base_prefix cross-subsite quota ledger & dual-layer BudgetChecker (subsite isolation + network cap + downgrade + prevent_prompt).
	 */
	public function test_base_prefix_ledger_and_dual_layer_budget_checker(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		$GLOBALS['wpdb']                  = new \WPMind_Test_Multisite_WPDB();

		NetworkPool::save_policy(
			[
				'enabled'                           => true,
				'network_monthly_limit_usd'         => 10.0,
				'default_subsite_monthly_limit_usd' => 5.0,
				'enforcement_mode'                  => 'disable',
				'prevent_core_prompt_on_exceeded'   => true,
			]
		);

		// Switch to blog 2 ($wpdb->prefix becomes 'wp_2_', while $wpdb->base_prefix stays 'wp_').
		switch_to_blog( 2 );
		self::assertSame( 'wp_2_', $GLOBALS['wpdb']->prefix );
		self::assertSame( 'wp_wpmind_network_usage', NetworkLedger::usage_table() );
		self::assertSame( 'wp_wpmind_subsite_budgets', NetworkLedger::budgets_table() );

		// Set explicit $3.00 monthly cap for blog 2.
		NetworkLedger::upsert_subsite_budget( 2, [ 'monthly_limit_usd' => 3.0 ] );
		self::assertArrayHasKey( 'wp_wpmind_network_usage', $GLOBALS['wpdb']->tables );
		self::assertArrayHasKey( 'wp_wpmind_subsite_budgets', $GLOBALS['wpdb']->tables );

		$month = gmdate( 'Y-m' );
		NetworkLedger::record_usage( 2, 'wpslug', $month, 1000, 500, 3.20, 0.0, 0, 2 );

		// Blog 2 exceeded its $3.00 subsite limit -> blocked by BudgetChecker AND wp_ai_client_prevent_prompt!
		$check_blog2 = BudgetChecker::instance()->can_make_request( 'openai', 'wpslug_slug' );
		self::assertFalse( $check_blog2['allowed'] );
		self::assertSame( 'subsite', $check_blog2['status']['scope'] );
		self::assertTrue( NetworkBootstrap::filter_prevent_prompt( false ) );

		// Switch to blog 3: only $1.00 spent (network total = $4.20 < $10.00, blog 3 < $5.00 default) -> completely unaffected!
		switch_to_blog( 3 );
		NetworkLedger::record_usage( 3, 'bisheng', $month, 500, 200, 1.00, 0.0, 0, 1 );
		$check_blog3 = BudgetChecker::instance()->can_make_request( 'openai', 'bisheng_edit' );
		self::assertTrue( $check_blog3['allowed'], 'Healthy subsite 3 must not be blocked when subsite 2 exceeds its subsite cap' );
		self::assertFalse( NetworkBootstrap::filter_prevent_prompt( false ) );
		restore_current_blog();

		// Now blog 4 spends $6.00 -> network total = $10.20 >= $10.00 network cap -> ALL subsites (including blog 3!) are blocked!
		switch_to_blog( 4 );
		NetworkLedger::upsert_subsite_budget( 4, [ 'monthly_limit_usd' => 20.0 ] );
		NetworkLedger::record_usage( 4, 'wpmind', $month, 2000, 1000, 6.00, 0.0, 0, 3 );
		restore_current_blog();

		switch_to_blog( 3 );
		$check_blog3_after_net = BudgetChecker::instance()->can_make_request( 'openai', 'bisheng_edit' );
		self::assertFalse( $check_blog3_after_net['allowed'], 'Network total cap must block all subsites once exceeded' );
		self::assertSame( 'network', $check_blog3_after_net['status']['scope'] );

		// Switch network enforcement_mode to 'downgrade' -> allowed with cheaper fallback model.
		NetworkPool::save_policy( [ 'enforcement_mode' => 'downgrade' ] );
		$downgraded = BudgetChecker::instance()->can_make_request( 'openai', 'bisheng_edit' );
		self::assertTrue( $downgraded['allowed'] );
		self::assertSame( 'downgrade', $downgraded['mode'] );
		self::assertNotEmpty( $downgraded['fallback_model'] );

		restore_current_blog();
		restore_current_blog();
	}

	/**
	 * 4. Four read-only wpmind/* governance tools contract, permission assertions, zero key leakage,
	 *    and hard red-line assertion that mind/chat is NEVER exposed via wpbee_connect_external_tools.
	 */
	public function test_governance_tools_permissions_redaction_and_no_chat_exposed(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		NetworkPool::save_providers(
			[
				'deepseek' => [
					'enabled' => true,
					'locked'  => true,
					'api_key' => self::KEY_NET_LOCKED,
				],
			]
		);
		NetworkPool::save_policy(
			[
				'enabled'                   => true,
				'network_monthly_limit_usd' => 50.0,
			]
		);

		switch_to_blog( 2 );
		UsageTracker::record( 'openai', 'gpt-4o', 1200, 400, 120, 'wpslug_seo' );
		restore_current_blog();

		// Verify WPBee external tools contract & hard red lines.
		$tools = GovernanceToolsBridge::filter_wpbee_external_tools( [] );
		self::assertSame(
			[
				'wpmind/get-providers',
				'wpmind/get-usage-stats',
				'wpmind/get-budget-status',
				'wpmind/network-usage-summary',
			],
			array_keys( $tools )
		);
		self::assertArrayNotHasKey( 'mind/chat', $tools, 'HARD RED LINE: mind/chat must never be exposed to WPBee external tools' );
		self::assertArrayNotHasKey( 'wpmind/chat', $tools );

		foreach ( $tools as $name => $tool ) {
			self::assertSame( 'wpmind', $tool['category'], $name );
			self::assertTrue( $tool['annotations']['readonly'], $name );
			self::assertFalse( $tool['annotations']['destructive'], $name );
			self::assertTrue( $tool['annotations']['idempotent'], $name );
			self::assertSame( 'object', $tool['input_schema']['type'], $name );
			self::assertFalse( $tool['input_schema']['additionalProperties'], $name );
		}

		// Verify WP 6.9+ Core Abilities registration mirror & plugin header red line.
		GovernanceToolsBridge::register_ability_category();
		$registered_abilities = GovernanceToolsBridge::register_abilities_and_collect();
		self::assertSame( array_keys( $tools ), $registered_abilities );

		$plugin_header = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'wpmind.php' );
		self::assertStringNotContainsString( 'Requires Plugins: mcp-adapter', $plugin_header );

		// Unprivileged user (Subscriber/Editor): all 4 tools refuse access.
		$GLOBALS['wpmind_test_can']['manage_options']         = false;
		$GLOBALS['wpmind_test_can']['manage_network_options'] = false;
		foreach ( $tools as $name => $tool ) {
			self::assertFalse( ( $tool['permission_callback'] )(), $name . ' permission must deny unprivileged user' );
			$err = ( $tool['execute_callback'] )( [] );
			self::assertInstanceOf( WP_Error::class, $err, $name . ' execute must return WP_Error when unauthorized' );
		}

		// Subsite Admin (manage_options = true, manage_network_options = false): site tools allowed, network summary denied!
		switch_to_blog( 2 );
		$GLOBALS['wpmind_test_can']['manage_options']         = true;
		$GLOBALS['wpmind_test_can']['manage_network_options'] = false;

		self::assertTrue( ( $tools['wpmind/get-providers']['permission_callback'] )() );
		self::assertTrue( ( $tools['wpmind/get-usage-stats']['permission_callback'] )() );
		self::assertTrue( ( $tools['wpmind/get-budget-status']['permission_callback'] )() );
		self::assertFalse( ( $tools['wpmind/network-usage-summary']['permission_callback'] )() );
		self::assertInstanceOf( WP_Error::class, ( $tools['wpmind/network-usage-summary']['execute_callback'] )( [] ) );

		$providers_payload = ( $tools['wpmind/get-providers']['execute_callback'] )( [ 'include_disabled' => true ] );
		$providers_json    = (string) wp_json_encode( $providers_payload );
		self::assertStringNotContainsString( self::KEY_NET_LOCKED, $providers_json, 'Zero API key plaintext allowed in wpmind/get-providers' );
		self::assertStringNotContainsString( 'api_key_enc', $providers_json );

		$usage_payload = ( $tools['wpmind/get-usage-stats']['execute_callback'] )( [] );
		self::assertArrayHasKey( 'wpslug', $usage_payload['by_caller_plugin'] );
		self::assertSame( 1, $usage_payload['by_caller_plugin']['wpslug']['requests'] );

		$budget_payload = ( $tools['wpmind/get-budget-status']['execute_callback'] )( [] );
		self::assertTrue( $budget_payload['enabled'] );
		self::assertFalse( $budget_payload['exceeded'] );
		restore_current_blog();

		// Super Admin (manage_network_options = true): network-usage-summary returns network totals & per-blog breakdown.
		$GLOBALS['wpmind_test_can']['manage_network_options'] = true;
		self::assertTrue( ( $tools['wpmind/network-usage-summary']['permission_callback'] )() );
		$net_payload = ( $tools['wpmind/network-usage-summary']['execute_callback'] )( [] );
		self::assertTrue( $net_payload['is_multisite'] );
		self::assertArrayHasKey( 2, $net_payload['by_blog'] );
		self::assertSame( 1, $net_payload['by_blog'][2]['usage']['request_count'] );
		self::assertArrayHasKey( 'wpslug', $net_payload['by_blog'][2]['by_caller'] );
	}
}

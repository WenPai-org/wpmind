<?php
/**
 * Wave 2 W2-6 regression tests:
 * - D-56 pure-Chinese Plugin Name (`文派心思`) and 0.12.0 metadata parity
 * - Full 5-Cron inventory parity against all `wp_schedule_*` calls in business code
 * - Single-site and Multisite Cron cleanup on plugin deactivation (`wpmind.php`)
 * - Single-site and Multisite Cron cleanup on plugin uninstall (`uninstall.php`)
 * - Refreshed `languages/wpmind.pot` coverage
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WPMind\WPMind;

final class PluginHeaderAndCronCleanupTest extends TestCase {

	private const EXPECTED_CRON_HOOKS = [
		'wpmind_refresh_remote_catalog',
		'wpmind_health_check',
		'wpmind_generate_auto_meta',
		'wpmind_generate_alt_text',
		'wpmind_check_nsfw_attachment',
	];

	public function test_d56_plugin_header_and_version_metadata_parity(): void {
		$main_source   = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'wpmind.php' );
		$readme_source = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'readme.txt' );

		self::assertMatchesRegularExpression( '/^\s*\*\s*Plugin Name:\s*文派心思\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Description:\s*文派心思（WPMind）：/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Version:\s*0\.12\.0\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Requires PHP:\s*8\.1\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Domain Path:\s*\/languages\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Text Domain:\s*wpmind\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Update URI:\s*https:\/\/updates\.wenpai\.net\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Author:\s*文派开源\s*$/m', $main_source );
		self::assertMatchesRegularExpression( '/^\s*\*\s*Author URI:\s*https:\/\/wpcy\.com\s*$/m', $main_source );

		self::assertSame( '0.12.0', WPMIND_VERSION );
		self::assertMatchesRegularExpression( '/^Stable tag:\s*0\.12\.0\s*$/m', $readme_source );
		self::assertMatchesRegularExpression( '/^Requires PHP:\s*8\.1\s*$/m', $readme_source );
	}

	public function test_pot_catalog_is_refreshed_and_covers_updated_copy(): void {
		$pot_file = WPMIND_PLUGIN_DIR . 'languages/wpmind.pot';
		self::assertFileExists( $pot_file );

		$pot_content = (string) file_get_contents( $pot_file );
		$msgid_count = preg_match_all( '/^msgid\s+"[^"\n]+"/m', $pot_content );

		self::assertGreaterThan( 1000, $msgid_count, 'Refreshed languages/wpmind.pot should exceed 1,000 msgid entries' );
		self::assertStringContainsString( 'msgid "文派心思"', $pot_content );
		self::assertStringContainsString( '每千积分约 150 次合规复核', $pot_content );
	}

	public function test_cron_inventory_matches_all_scheduled_hooks_in_codebase(): void {
		$skip_dirs  = [ 'vendor', 'node_modules', 'tests', 'lib', 'prototypes', '.git' ];
		$discovered = [];
		$root       = rtrim( WPMIND_PLUGIN_DIR, '/\\' );
		$iterator   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root ) );

		foreach ( $iterator as $file_info ) {
			if ( ! $file_info->isFile() || 'php' !== strtolower( $file_info->getExtension() ) ) {
				continue;
			}
			$rel_path = ltrim( substr( $file_info->getPathname(), strlen( $root ) ), '/\\' );
			$parts    = explode( '/', str_replace( '\\', '/', $rel_path ) );
			if ( array_intersect( $parts, $skip_dirs ) ) {
				continue;
			}

			$code      = (string) file_get_contents( $file_info->getPathname() );
			$constants = [];
			if ( preg_match_all( '/\bconst\s+([A-Z0-9_]+)\s*=\s*[\'"]([a-z0-9_]+)[\'"]\s*;/', $code, $const_matches, PREG_SET_ORDER ) ) {
				foreach ( $const_matches as $cm ) {
					$constants[ $cm[1] ] = $cm[2];
				}
			}

			if ( preg_match_all( '/\bwp_schedule_(?:single_)?event\s*\(([^;]+)\)/s', $code, $call_matches ) ) {
				foreach ( $call_matches[1] as $raw_args ) {
					if ( preg_match( '/[\'"](wpmind_[a-z0-9_]+)[\'"]/', $raw_args, $lit ) ) {
						$discovered[] = $lit[1];
					} elseif ( preg_match( '/self::([A-Z0-9_]+)/', $raw_args, $cref ) && isset( $constants[ $cref[1] ] ) ) {
						$discovered[] = $constants[ $cref[1] ];
					}
				}
			}
		}

		$unique_discovered = array_values( array_unique( $discovered ) );
		sort( $unique_discovered );

		$expected = self::EXPECTED_CRON_HOOKS;
		sort( $expected );

		self::assertSame( $expected, $unique_discovered, 'Every scheduled wpmind_* cron hook must be accounted for' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_deactivation_clears_all_five_crons_on_single_site_and_multisite(): void {
		require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';

		$GLOBALS['wpmind_test_registered_deactivations'] = [];
		$GLOBALS['wpmind_test_cleared_crons']            = [];
		$GLOBALS['wpmind_test_unscheduled_hooks']        = [];
		$GLOBALS['wpmind_test_sites_list']               = [ 1, 2 ];

		if ( ! function_exists( 'register_activation_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function register_activation_hook( string $file, $callback ): void {}' );
		}
		if ( ! function_exists( 'register_deactivation_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function register_deactivation_hook( string $file, $callback ): void { $GLOBALS["wpmind_test_registered_deactivations"][] = [ $file, $callback ]; }' );
		}
		if ( ! function_exists( 'wp_doing_ajax' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function wp_doing_ajax(): bool { return false; }' );
		}
		if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function wp_clear_scheduled_hook( string $hook, array $args = [] ): int { $blog = function_exists( "get_current_blog_id" ) ? get_current_blog_id() : 1; $GLOBALS["wpmind_test_cleared_crons"][ $blog ][] = $hook; return 1; }' );
		}
		if ( ! function_exists( 'wp_unschedule_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function wp_unschedule_hook( string $hook ): int { $blog = function_exists( "get_current_blog_id" ) ? get_current_blog_id() : 1; $GLOBALS["wpmind_test_unscheduled_hooks"][ $blog ][] = $hook; return 1; }' );
		}
		if ( ! function_exists( 'get_sites' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function get_sites( array $args = [] ): array { $offset = (int) ( $args["offset"] ?? 0 ); $number = (int) ( $args["number"] ?? 100 ); return array_slice( $GLOBALS["wpmind_test_sites_list"] ?? [], $offset, $number ); }' );
		}

		require_once WPMIND_PLUGIN_DIR . 'wpmind.php';

		self::assertSame( self::EXPECTED_CRON_HOOKS, WPMind::CRON_HOOKS );
		self::assertNotEmpty( $GLOBALS['wpmind_test_registered_deactivations'] );
		$callback = $GLOBALS['wpmind_test_registered_deactivations'][0][1];
		self::assertIsCallable( $callback );

		// 1. Single-site deactivation.
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_blog']            = 1;
		$GLOBALS['wpmind_test_site_options'][1] = [ 'rewrite_rules' => [ '^llms\.txt$' => 'index.php?wpmind_llms_txt=1' ] ];
		$GLOBALS['wpmind_test_options']         = &$GLOBALS['wpmind_test_site_options'][1];

		$callback( false );

		self::assertArrayNotHasKey( 'rewrite_rules', $GLOBALS['wpmind_test_site_options'][1] );
		self::assertSame( self::EXPECTED_CRON_HOOKS, $GLOBALS['wpmind_test_cleared_crons'][1] ?? [] );
		self::assertSame( self::EXPECTED_CRON_HOOKS, $GLOBALS['wpmind_test_unscheduled_hooks'][1] ?? [] );

		// 2. Multisite network-wide deactivation across blogs 1 & 2.
		$GLOBALS['wpmind_test_cleared_crons']     = [];
		$GLOBALS['wpmind_test_unscheduled_hooks'] = [];
		$GLOBALS['wpmind_test_multisite']         = true;
		$GLOBALS['wpmind_test_blog']              = 1;
		$GLOBALS['wpmind_test_blog_stack']        = [];
		$GLOBALS['wpmind_test_site_options']      = [
			1 => [ 'rewrite_rules' => [ 'r1' => '1' ] ],
			2 => [ 'rewrite_rules' => [ 'r2' => '1' ] ],
		];
		$GLOBALS['wpmind_test_options']           = &$GLOBALS['wpmind_test_site_options'][1];

		\WPMind\deactivate( true );

		self::assertSame( 1, get_current_blog_id() );
		self::assertArrayNotHasKey( 'rewrite_rules', $GLOBALS['wpmind_test_site_options'][1] );
		self::assertArrayNotHasKey( 'rewrite_rules', $GLOBALS['wpmind_test_site_options'][2] );
		foreach ( [ 1, 2 ] as $blog_id ) {
			foreach ( self::EXPECTED_CRON_HOOKS as $hook ) {
				self::assertContains( $hook, $GLOBALS['wpmind_test_cleared_crons'][ $blog_id ] ?? [] );
				self::assertContains( $hook, $GLOBALS['wpmind_test_unscheduled_hooks'][ $blog_id ] ?? [] );
			}
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_clears_all_five_crons_across_single_and_multisite_blogs(): void {
		require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wpmind/wpmind.php' );
		}

		$GLOBALS['wpdb']                          = new \WPMind_Test_Multisite_WPDB();
		$GLOBALS['wpmind_test_cleared_crons']     = [];
		$GLOBALS['wpmind_test_unscheduled_hooks'] = [];
		$GLOBALS['wpmind_test_sites_list']        = [ 1, 2, 3 ];
		$GLOBALS['wpmind_test_multisite']         = true;
		$GLOBALS['wpmind_test_blog']              = 1;
		$GLOBALS['wpmind_test_blog_stack']        = [];
		$GLOBALS['wpmind_test_site_options']      = [
			1 => [ 'wpmind_default_provider' => 'deepseek' ],
			2 => [ 'wpmind_default_provider' => 'qwen' ],
			3 => [ 'wpmind_default_provider' => 'zhipu' ],
		];
		$GLOBALS['wpmind_test_options']           = &$GLOBALS['wpmind_test_site_options'][1];

		if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function wp_clear_scheduled_hook( string $hook, array $args = [] ): int { $blog = function_exists( "get_current_blog_id" ) ? get_current_blog_id() : 1; $GLOBALS["wpmind_test_cleared_crons"][ $blog ][] = $hook; return 1; }' );
		}
		if ( ! function_exists( 'wp_unschedule_hook' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function wp_unschedule_hook( string $hook ): int { $blog = function_exists( "get_current_blog_id" ) ? get_current_blog_id() : 1; $GLOBALS["wpmind_test_unscheduled_hooks"][ $blog ][] = $hook; return 1; }' );
		}
		if ( ! function_exists( 'get_sites' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated subprocess stub.
			eval( 'function get_sites( array $args = [] ): array { $offset = (int) ( $args["offset"] ?? 0 ); $number = (int) ( $args["number"] ?? 100 ); return array_slice( $GLOBALS["wpmind_test_sites_list"] ?? [], $offset, $number ); }' );
		}

		require WPMIND_PLUGIN_DIR . 'uninstall.php';

		self::assertSame( 1, get_current_blog_id() );
		foreach ( [ 1, 2, 3 ] as $blog_id ) {
			self::assertArrayNotHasKey( 'wpmind_default_provider', $GLOBALS['wpmind_test_site_options'][ $blog_id ] );
			foreach ( self::EXPECTED_CRON_HOOKS as $hook ) {
				self::assertContains( $hook, $GLOBALS['wpmind_test_cleared_crons'][ $blog_id ] ?? [], "Blog {$blog_id} must clear {$hook} on uninstall" );
				self::assertContains( $hook, $GLOBALS['wpmind_test_unscheduled_hooks'][ $blog_id ] ?? [], "Blog {$blog_id} must unschedule all args for {$hook} on uninstall" );
			}
		}
	}
}

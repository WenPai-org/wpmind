<?php
/**
 * Regression tests for Defect #6 (P1):
 * Ensures {$wpdb->base_prefix}wpmind_subsite_budgets and wpmind_network_usage are
 * created during network activation and lazily on first read/write, cached by the
 * site_option schema version marker without per-request SHOW TABLES overhead.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Multisite\NetworkBootstrap;
use WPMind\Multisite\NetworkLedger;

require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';

/**
 * Unit tests for NetworkLedger activation and lazy table initialization.
 */
final class NetworkLedgerTableInitTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['wpmind_test_options'] );
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_blog']            = 1;
		$GLOBALS['wpmind_test_blog_stack']      = [];
		$GLOBALS['wpmind_test_site_options']    = [ 1 => [] ];
		$GLOBALS['wpmind_test_options']         = &$GLOBALS['wpmind_test_site_options'][1];
		$GLOBALS['wpmind_test_network_options'] = [];
		$GLOBALS['wpmind_test_actions']         = [];
		$GLOBALS['wpmind_test_filters']         = [];
		$GLOBALS['wpmind_test_object_cache']    = [];
		unset( $GLOBALS['wpdb'] );
		NetworkBootstrap::reset();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$GLOBALS['wpmind_test_multisite']       = false;
		$GLOBALS['wpmind_test_network_options'] = [];
		NetworkBootstrap::reset();
	}

	/**
	 * Build a strict multisite $wpdb double that fails if SELECT hits a missing table.
	 *
	 * @return \WPMind_Test_Multisite_WPDB
	 */
	private function create_strict_wpdb(): \WPMind_Test_Multisite_WPDB {
		return new class() extends \WPMind_Test_Multisite_WPDB {
			/** @var list<string> */
			public array $missing_table_errors = [];

			/** @var bool */
			public bool $reject_ddl = false;

			public function query( string $sql ) {
				if ( $this->reject_ddl && 1 === preg_match( '/CREATE TABLE/i', $sql ) ) {
					$this->executed_sql[] = $sql;
					return false;
				}
				return parent::query( $sql );
			}

			public function get_row( string $sql, string $output = 'OBJECT' ) {
				if ( 1 === preg_match( '/SELECT \* FROM\s+([a-zA-Z0-9_]+)/i', $sql, $m ) && empty( $this->tables[ $m[1] ] ) ) {
					$this->missing_table_errors[] = "Table 'wpmu.{$m[1]}' doesn't exist";
					return null;
				}
				return parent::get_row( $sql, $output );
			}

			public function get_results( string $sql, string $output = 'OBJECT' ): array {
				if ( 1 === preg_match( '/SELECT \* FROM\s+([a-zA-Z0-9_]+)/i', $sql, $m ) && empty( $this->tables[ $m[1] ] ) ) {
					$this->missing_table_errors[] = "Table 'wpmu.{$m[1]}' doesn't exist";
					return [];
				}
				return parent::get_results( $sql, $output );
			}
		};
	}

	public function test_lazy_table_init_on_first_subsite_budget_read_and_site_option_cache(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		$wpdb                             = $this->create_strict_wpdb();
		$GLOBALS['wpdb']                  = $wpdb;

		// Read subsite budget BEFORE any write or admin_init has ever run.
		$row = NetworkLedger::get_subsite_budget( 2 );
		self::assertNull( $row );
		self::assertSame( [], $wpdb->missing_table_errors, 'First read must lazily create budgets table before SELECT' );
		self::assertArrayHasKey( 'wp_wpmind_network_usage', $wpdb->tables );
		self::assertArrayHasKey( 'wp_wpmind_subsite_budgets', $wpdb->tables );
		self::assertSame( NetworkLedger::SCHEMA_VERSION, get_site_option( NetworkLedger::VERSION_SITE_OPTION ) );

		// Subsequent reads and maybe_upgrade() calls must NOT run DDL or SHOW TABLES again.
		$wpdb->executed_sql = [];
		self::assertFalse( NetworkLedger::maybe_upgrade() );
		NetworkLedger::get_subsite_budget( 2 );
		NetworkLedger::get_network_month_usage( '2026-12' );

		$ddl_or_show = array_filter(
			$wpdb->executed_sql,
			static fn( string $sql ): bool => 1 === preg_match( '/CREATE TABLE|SHOW TABLES/i', $sql )
		);
		self::assertSame( [], $ddl_or_show, 'Cached site_option version prevents per-request SHOW TABLES / DDL queries' );
		self::assertSame( [], $wpdb->missing_table_errors );
	}

	public function test_lazy_table_init_on_first_usage_read(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		$wpdb                             = $this->create_strict_wpdb();
		$GLOBALS['wpdb']                  = $wpdb;

		$usage = NetworkLedger::get_subsite_month_usage( 3, '2026-12' );
		self::assertSame( 0, $usage['request_count'] );
		self::assertSame( [], $wpdb->missing_table_errors );
		self::assertArrayHasKey( 'wp_wpmind_network_usage', $wpdb->tables );
		self::assertArrayHasKey( 'wp_wpmind_subsite_budgets', $wpdb->tables );
	}

	public function test_network_activation_hook_creates_tables_and_single_site_skips(): void {
		$wpdb            = $this->create_strict_wpdb();
		$GLOBALS['wpdb'] = $wpdb;

		// Single-site activation must be a clean no-op.
		$GLOBALS['wpmind_test_multisite'] = false;
		NetworkBootstrap::on_plugin_activate( false );
		self::assertSame( [], $wpdb->tables, 'Single-site activation should not create multisite tables' );

		// Network activation creates both base_prefix tables immediately (even in WP-CLI without admin_init).
		$GLOBALS['wpmind_test_multisite'] = true;
		NetworkBootstrap::on_plugin_activate( true );
		self::assertArrayHasKey( 'wp_wpmind_network_usage', $wpdb->tables );
		self::assertArrayHasKey( 'wp_wpmind_subsite_budgets', $wpdb->tables );
		self::assertSame( NetworkLedger::SCHEMA_VERSION, get_site_option( NetworkLedger::VERSION_SITE_OPTION ) );
	}

	public function test_recovers_from_previous_schema_version_and_does_not_stamp_on_ddl_failure(): void {
		$GLOBALS['wpmind_test_multisite'] = true;
		$wpdb                             = $this->create_strict_wpdb();
		$GLOBALS['wpdb']                  = $wpdb;

		// Simulate a site previously stamped at 1.0.0 where budgets table was missing.
		update_site_option( NetworkLedger::VERSION_SITE_OPTION, '1.0.0' );

		// First attempt fails DDL: version must NOT advance so next call can retry.
		$wpdb->reject_ddl = true;
		self::assertFalse( NetworkLedger::maybe_upgrade() );
		self::assertSame( '1.0.0', get_site_option( NetworkLedger::VERSION_SITE_OPTION ) );

		// Retry with healthy DB succeeds and creates both tables.
		$wpdb->reject_ddl = false;
		self::assertTrue( NetworkLedger::maybe_upgrade() );
		self::assertArrayHasKey( 'wp_wpmind_subsite_budgets', $wpdb->tables );
		self::assertSame( NetworkLedger::SCHEMA_VERSION, get_site_option( NetworkLedger::VERSION_SITE_OPTION ) );
	}
}

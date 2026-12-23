<?php
/**
 * Wave-4B P1 regression tests:
 *  1. NetworkLedger cross-engine SQL compatibility (real PDO SQLite + zero ON DUPLICATE KEY UPDATE / VALUES()).
 *  2. CrawlerTracker client IP validation & trusted-proxy anti-spoofing.
 *
 * @package WPMind\Tests\Unit
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use WPMind\Modules\Geo\CrawlerTracker;
use WPMind\Multisite\NetworkBootstrap;
use WPMind\Multisite\NetworkLedger;

require_once dirname( __DIR__ ) . '/multisite-test-stubs.php';
require_once dirname( __DIR__, 2 ) . '/modules/geo/includes/CrawlerTracker.php';

/**
 * Unit tests for NetworkLedger SQLite/ANSI SQL compatibility and CrawlerTracker IP spoofing defense.
 */
final class Wave4bSqlAndCrawlerIpTest extends TestCase {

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
		$GLOBALS['wpmind_test_filters']         = [];
		NetworkBootstrap::reset();
	}

	/**
	 * Build a real PDO SQLite-backed $wpdb test double.
	 *
	 * @return object
	 */
	private function create_real_sqlite_wpdb(): object {
		$pdo = new PDO( 'sqlite::memory:' );
		$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );

		$pdo->exec(
			"CREATE TABLE wp_wpmind_network_usage (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				blog_id INTEGER NOT NULL,
				caller_plugin TEXT NOT NULL DEFAULT 'wpmind',
				month TEXT NOT NULL,
				request_count INTEGER NOT NULL DEFAULT 0,
				input_tokens INTEGER NOT NULL DEFAULT 0,
				output_tokens INTEGER NOT NULL DEFAULT 0,
				cost_usd REAL NOT NULL DEFAULT 0.0,
				cost_cny REAL NOT NULL DEFAULT 0.0,
				credits INTEGER NOT NULL DEFAULT 0,
				updated_at TEXT NOT NULL,
				UNIQUE (blog_id, caller_plugin, month)
			)"
		);
		$pdo->exec(
			"CREATE TABLE wp_wpmind_subsite_budgets (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				blog_id INTEGER NOT NULL UNIQUE,
				monthly_limit_usd REAL NOT NULL DEFAULT 0.0,
				monthly_limit_cny REAL NOT NULL DEFAULT 0.0,
				monthly_limit_tokens INTEGER NOT NULL DEFAULT 0,
				monthly_limit_credits INTEGER NOT NULL DEFAULT 0,
				enforcement_mode TEXT NOT NULL DEFAULT '',
				status TEXT NOT NULL DEFAULT 'active',
				updated_at TEXT NOT NULL
			)"
		);

		return new class( $pdo ) {
			public string $base_prefix = 'wp_';
			public string $prefix      = 'wp_';
			/** @var list<string> */
			public array $executed_sql = [];
			private PDO $pdo;

			public function __construct( PDO $pdo ) {
				$this->pdo = $pdo;
			}

			public function get_charset_collate(): string {
				return '';
			}

			public function esc_like( string $text ): string {
				return $text;
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( string $query, ...$args ): string {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$idx = 0;
				return (string) preg_replace_callback(
					'/%[dfs]/',
					function ( array $m ) use ( $args, &$idx ): string {
						$val = $args[ $idx++ ] ?? '';
						if ( '%d' === $m[0] ) {
							return (string) (int) $val;
						}
						if ( '%f' === $m[0] ) {
							return (string) (float) $val;
						}
						return (string) $this->pdo->quote( (string) $val );
					},
					$query
				);
			}

			public function get_var( string $sql ) {
				$this->executed_sql[] = $sql;
				if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $sql, $m ) ) {
					$stmt = $this->pdo->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?" );
					$stmt->execute( [ $m[1] ] );
					$val = $stmt->fetchColumn();
					return false === $val ? null : (string) $val;
				}
				$stmt = $this->pdo->query( $sql );
				if ( false === $stmt ) {
					return null;
				}
				$val = $stmt->fetchColumn();
				return false === $val ? null : $val;
			}

			public function query( string $sql ) {
				$this->executed_sql[] = $sql;
				$stmt                 = $this->pdo->prepare( $sql );
				$stmt->execute();
				return $stmt->rowCount();
			}

			public function get_row( string $sql, string $output = 'OBJECT' ) {
				unset( $output );
				$this->executed_sql[] = $sql;
				$stmt                 = $this->pdo->query( $sql );
				if ( false === $stmt ) {
					return null;
				}
				$row = $stmt->fetch( PDO::FETCH_ASSOC );
				return is_array( $row ) ? $row : null;
			}

			/**
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( string $sql, string $output = 'OBJECT' ): array {
				unset( $output );
				$this->executed_sql[] = $sql;
				$stmt                 = $this->pdo->query( $sql );
				if ( false === $stmt ) {
					return [];
				}
				$rows = $stmt->fetchAll( PDO::FETCH_ASSOC );
				return is_array( $rows ) ? $rows : [];
			}
		};
	}

	public function test_network_ledger_executes_real_sqlite_upsert_and_usage_accumulation(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::markTestSkipped( 'pdo_sqlite extension not available' );
		}

		$GLOBALS['wpmind_test_multisite'] = true;
		$wpdb                             = $this->create_real_sqlite_wpdb();
		$GLOBALS['wpdb']                  = $wpdb;
		update_site_option( NetworkLedger::VERSION_SITE_OPTION, NetworkLedger::SCHEMA_VERSION );

		// 1. Insert then update subsite budget via real SQLite.
		self::assertTrue(
			NetworkLedger::upsert_subsite_budget(
				2,
				[
					'monthly_limit_usd'     => 10.5,
					'monthly_limit_cny'     => 75.0,
					'monthly_limit_tokens'  => 50000,
					'monthly_limit_credits' => 100,
					'enforcement_mode'      => 'alert',
					'status'                => 'active',
				]
			)
		);
		self::assertTrue(
			NetworkLedger::upsert_subsite_budget(
				2,
				[
					'monthly_limit_usd'     => 25.25,
					'monthly_limit_cny'     => 180.0,
					'monthly_limit_tokens'  => 90000,
					'monthly_limit_credits' => 250,
					'enforcement_mode'      => 'disable',
					'status'                => 'active',
				]
			)
		);

		$budget = NetworkLedger::get_subsite_budget( 2 );
		self::assertIsArray( $budget );
		self::assertEqualsWithDelta( 25.25, $budget['monthly_limit_usd'], 0.0001 );
		self::assertSame( 90000, $budget['monthly_limit_tokens'] );
		self::assertSame( 'disable', $budget['enforcement_mode'] );

		// 2. Insert then accumulate usage across two calls for same (blog_id, caller_plugin, month).
		NetworkLedger::record_usage( 2, 'wpslug', '2026-12', 1000, 400, 1.25, 9.0, 10, 1 );
		NetworkLedger::record_usage( 2, 'wpslug', '2026-12', 500, 100, 0.75, 5.5, 5, 2 );

		$usage = NetworkLedger::get_subsite_month_usage( 2, '2026-12' );
		self::assertSame( 3, $usage['request_count'] );
		self::assertSame( 1500, $usage['input_tokens'] );
		self::assertSame( 500, $usage['output_tokens'] );
		self::assertEqualsWithDelta( 2.0, $usage['cost_usd'], 0.0001 );
		self::assertEqualsWithDelta( 14.5, $usage['cost_cny'], 0.0001 );
		self::assertSame( 15, $usage['credits'] );

		// 3. Assert zero MySQL-only ON DUPLICATE KEY UPDATE or deprecated VALUES() SQL was emitted.
		foreach ( $wpdb->executed_sql as $sql ) {
			self::assertStringNotContainsStringIgnoringCase( 'ON DUPLICATE KEY UPDATE', $sql );
			self::assertDoesNotMatchRegularExpression( '/\bVALUES\s*\(\s*[a-z_]+\s*\)/i', $sql );
		}
	}

	public function test_crawler_tracker_ignores_spoofed_proxy_headers_by_default(): void {
		$ip = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'           => '203.0.113.42',
				'HTTP_CF_CONNECTING_IP' => '198.51.100.1',
				'HTTP_X_FORWARDED_FOR'  => '198.51.100.2, 198.51.100.3',
				'HTTP_X_REAL_IP'        => '198.51.100.4',
			],
			[]
		);
		self::assertSame( '203.0.113.42', $ip );

		// Even loopback must not blindly trust X-Forwarded-For unless explicitly configured.
		$loopback = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'          => '127.0.0.1',
				'HTTP_X_FORWARDED_FOR' => '198.51.100.99',
			],
			[]
		);
		self::assertSame( '127.0.0.1', $loopback );
	}

	public function test_crawler_tracker_accepts_proxy_headers_only_from_trusted_proxies(): void {
		// Exact proxy IP match with spoofed leftmost XFF entry: picks rightmost untrusted IP.
		$ip_xff = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'          => '10.0.0.5',
				'HTTP_X_FORWARDED_FOR' => '1.1.1.1, 198.51.100.77, 10.0.0.2',
			],
			[ '10.0.0.0/24' ]
		);
		self::assertSame( '198.51.100.77', $ip_xff );

		// Cloudflare header honored when REMOTE_ADDR is in trusted proxy list.
		$ip_cf = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'           => '172.16.0.10',
				'HTTP_CF_CONNECTING_IP' => '2001:db8::42',
			],
			[ '172.16.0.10' ]
		);
		self::assertSame( '2001:db8::42', $ip_cf );

		// IPv6 CIDR proxy match + X-Real-IP fallback.
		$ip_v6 = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'    => 'fd00::1',
				'HTTP_X_REAL_IP' => '198.51.100.55',
			],
			[ 'fd00::/8' ]
		);
		self::assertSame( '198.51.100.55', $ip_v6 );
	}

	public function test_crawler_tracker_rejects_invalid_ip_values(): void {
		$ip_fallback = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR'          => '10.0.0.5',
				'HTTP_X_FORWARDED_FOR' => 'not-an-ip, <script>alert(1)</script>',
				'HTTP_X_REAL_IP'       => '999.999.999.999',
			],
			[ '10.0.0.5' ]
		);
		self::assertSame( '10.0.0.5', $ip_fallback );

		$unknown = CrawlerTracker::resolve_client_ip(
			[
				'REMOTE_ADDR' => 'invalid-addr',
			],
			[]
		);
		self::assertSame( 'unknown', $unknown );
	}
}

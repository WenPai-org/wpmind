<?php
/**
 * SQL DDL and row normalization helpers for NetworkLedger.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

/**
 * Schema upgrade and SQL / fallback storage primitives for NetworkLedger.
 */
trait NetworkLedgerStoreTrait {

	/**
	 * Run idempotent network schema creation / upgrade when version differs.
	 *
	 * Cached via the network site_option version marker so subsequent requests
	 * avoid SHOW TABLES or DDL queries once both ledger tables exist.
	 *
	 * @param bool $force Force table creation during explicit network activation.
	 * @return bool True when schema upgrade executed and verified.
	 */
	public static function maybe_upgrade( bool $force = false ): bool {
		if ( ! $force && ! NetworkPool::is_multisite_enabled() ) {
			return false;
		}

		$installed = (string) self::read_site_option( self::VERSION_SITE_OPTION, '' );
		if ( ! $force && self::SCHEMA_VERSION === $installed ) {
			return false;
		}

		self::create_tables();

		if ( self::has_sql_driver() && ! self::tables_exist() ) {
			return false;
		}

		self::write_site_option( self::VERSION_SITE_OPTION, self::SCHEMA_VERSION );

		return true;
	}

	/**
	 * Create or upgrade the two network tables on $wpdb->base_prefix.
	 *
	 * Runs dbDelta() when available and falls back to direct CREATE TABLE IF NOT EXISTS
	 * if dbDelta() is unavailable or left either network ledger table missing.
	 *
	 * @return void
	 */
	public static function create_tables(): void {
		global $wpdb;

		$base_prefix     = self::base_prefix();
		$charset_collate = ( is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) )
			? (string) $wpdb->get_charset_collate()
			: '';

		$sql = self::get_schema_sql( $base_prefix, $charset_collate );

		$upgrade_file = defined( 'ABSPATH' ) ? (string) constant( 'ABSPATH' ) . 'wp-admin/includes/upgrade.php' : '';
		if ( ! function_exists( 'dbDelta' ) && '' !== $upgrade_file && file_exists( $upgrade_file ) ) {
			require_once $upgrade_file;
		}

		if ( function_exists( 'dbDelta' ) ) {
			$delta_fn = 'dbDelta';
			$delta_fn( $sql );
			if ( ! self::has_sql_driver() || self::tables_exist() ) {
				return;
			}
		}

		if ( self::has_sql_driver() ) {
			foreach ( array_filter( array_map( 'trim', explode( ';', $sql ) ) ) as $statement ) {
				$safe_stmt = (string) preg_replace( '/^CREATE\s+TABLE\s+(?!IF\s+NOT\s+EXISTS\b)/i', 'CREATE TABLE IF NOT EXISTS ', $statement );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL generated from trusted base_prefix.
				$wpdb->query( $safe_stmt );
			}
		}
	}

	/**
	 * Verify both network ledger tables exist on $wpdb->base_prefix.
	 *
	 * @return bool
	 */
	/**
	 * Detect whether the active WordPress database drop-in is SQLite.
	 *
	 * @return bool
	 */
	public static function is_sqlite_driver(): bool {
		return defined( 'SQLITE_DB_DROPIN_VERSION' )
			|| ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) constant( 'DB_ENGINE' ) ) )
			|| ( defined( 'DATABASE_TYPE' ) && 'sqlite' === strtolower( (string) constant( 'DATABASE_TYPE' ) ) );
	}

	/**
	 * Verify both network ledger tables exist on $wpdb->base_prefix.
	 *
	 * @return bool
	 */
	public static function tables_exist(): bool {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}

		foreach ( [ self::usage_table(), self::budgets_table() ] as $table ) {
			$like  = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
			$query = method_exists( $wpdb, 'prepare' )
				? $wpdb->prepare( 'SHOW TABLES LIKE %s', $like )
				: "SHOW TABLES LIKE '{$table}'";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above when $wpdb->prepare is available.
			$found = $wpdb->get_var( $query );
			if ( $found !== $table && self::is_sqlite_driver() ) {
				$sqlite_query = method_exists( $wpdb, 'prepare' )
					? $wpdb->prepare( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = %s", $table )
					: "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '{$table}'";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above when $wpdb->prepare is available.
				$found = $wpdb->get_var( $sqlite_query );
			}
			if ( $found !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Build dbDelta-compatible SQL DDL for wpmind_network_usage and wpmind_subsite_budgets.
	 *
	 * @param string $base_prefix     Network base table prefix ($wpdb->base_prefix).
	 * @param string $charset_collate Database charset/collation clause.
	 * @return string
	 */
	public static function get_schema_sql( string $base_prefix, string $charset_collate = '' ): string {
		$usage_table   = $base_prefix . 'wpmind_network_usage';
		$budgets_table = $base_prefix . 'wpmind_subsite_budgets';

		return "CREATE TABLE {$usage_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			blog_id BIGINT UNSIGNED NOT NULL,
			caller_plugin VARCHAR(64) NOT NULL DEFAULT 'wpmind',
			month CHAR(7) NOT NULL,
			request_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
			input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
			output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
			cost_usd DECIMAL(14,6) NOT NULL DEFAULT 0.000000,
			cost_cny DECIMAL(14,6) NOT NULL DEFAULT 0.000000,
			credits BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uk_blog_caller_month (blog_id, caller_plugin, month),
			KEY idx_month_blog (month, blog_id)
		) {$charset_collate};\n"
		. "CREATE TABLE {$budgets_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			blog_id BIGINT UNSIGNED NOT NULL,
			monthly_limit_usd DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
			monthly_limit_cny DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
			monthly_limit_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
			monthly_limit_credits BIGINT UNSIGNED NOT NULL DEFAULT 0,
			enforcement_mode VARCHAR(20) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uk_blog_id (blog_id)
		) {$charset_collate};\n";
	}

	/**
	 * Fetch usage rows for a month (and optional blog_id) from $wpdb or fallback store.
	 *
	 * @param string   $month   Normalized YYYY-MM month.
	 * @param int|null $blog_id Optional blog ID filter.
	 * @return list<array<string, mixed>>
	 */
	private static function fetch_month_rows( string $month, ?int $blog_id ): array {
		self::maybe_upgrade();

		if ( self::has_sql_driver() ) {
			global $wpdb;
			$table = self::usage_table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name derived from trusted $wpdb->base_prefix.
			$sql  = null !== $blog_id
				? $wpdb->prepare( "SELECT * FROM {$table} WHERE blog_id = %d AND month = %s", $blog_id, $month )
				: $wpdb->prepare( "SELECT * FROM {$table} WHERE month = %s", $month );
			$rows = $wpdb->get_results( $sql, 'ARRAY_A' );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return is_array( $rows ) ? array_values( $rows ) : [];
		}

		$stored = self::read_site_option( self::FALLBACK_USAGE_OPTION, [] );
		if ( ! is_array( $stored ) ) {
			return [];
		}

		$out = [];
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) || ( $row['month'] ?? '' ) !== $month ) {
				continue;
			}
			if ( null !== $blog_id && (int) ( $row['blog_id'] ?? 0 ) !== $blog_id ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Check whether $wpdb exposes full SQL query methods for network ledger tables.
	 *
	 * @return bool
	 */
	private static function has_sql_driver(): bool {
		global $wpdb;
		return is_object( $wpdb )
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'query' )
			&& method_exists( $wpdb, 'get_results' )
			&& method_exists( $wpdb, 'get_row' );
	}

	/**
	 * Normalize YYYY-MM month key.
	 *
	 * @param string|null $month Optional month input.
	 * @return string
	 */
	private static function normalize_month( ?string $month ): string {
		if ( is_string( $month ) && 1 === preg_match( '/^\d{4}-\d{2}$/', trim( $month ) ) ) {
			return trim( $month );
		}
		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m' ) : gmdate( 'Y-m' );
	}

	/**
	 * Build empty usage counter shape.
	 *
	 * @return array{request_count:int, input_tokens:int, output_tokens:int, cost_usd:float, cost_cny:float, credits:int}
	 */
	private static function empty_usage_totals(): array {
		return [
			'request_count' => 0,
			'input_tokens'  => 0,
			'output_tokens' => 0,
			'cost_usd'      => 0.0,
			'cost_cny'      => 0.0,
			'credits'       => 0,
		];
	}

	/**
	 * Normalize a single usage row.
	 *
	 * @param array<string, mixed> $row Raw DB or fallback row.
	 * @return array{request_count:int, input_tokens:int, output_tokens:int, cost_usd:float, cost_cny:float, credits:int}
	 */
	private static function normalize_usage_row( array $row ): array {
		return [
			'request_count' => (int) ( $row['request_count'] ?? 0 ),
			'input_tokens'  => (int) ( $row['input_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $row['output_tokens'] ?? 0 ),
			'cost_usd'      => round( (float) ( $row['cost_usd'] ?? 0.0 ), 6 ),
			'cost_cny'      => round( (float) ( $row['cost_cny'] ?? 0.0 ), 6 ),
			'credits'       => (int) ( $row['credits'] ?? 0 ),
		];
	}

	/**
	 * Accumulate two usage totals arrays.
	 *
	 * @param array<string, mixed> $base  Running totals.
	 * @param array<string, mixed> $delta Row increment.
	 * @return array<string, mixed>
	 */
	private static function accumulate_totals( array $base, array $delta ): array {
		$base['request_count'] = (int) ( $base['request_count'] ?? 0 ) + (int) ( $delta['request_count'] ?? 0 );
		$base['input_tokens']  = (int) ( $base['input_tokens'] ?? 0 ) + (int) ( $delta['input_tokens'] ?? 0 );
		$base['output_tokens'] = (int) ( $base['output_tokens'] ?? 0 ) + (int) ( $delta['output_tokens'] ?? 0 );
		$base['cost_usd']      = round( (float) ( $base['cost_usd'] ?? 0.0 ) + (float) ( $delta['cost_usd'] ?? 0.0 ), 6 );
		$base['cost_cny']      = round( (float) ( $base['cost_cny'] ?? 0.0 ) + (float) ( $delta['cost_cny'] ?? 0.0 ), 6 );
		$base['credits']       = (int) ( $base['credits'] ?? 0 ) + (int) ( $delta['credits'] ?? 0 );
		return $base;
	}

	/**
	 * Normalize a subsite budget row.
	 *
	 * @param array<string, mixed> $row Raw DB or fallback row.
	 * @return array<string, mixed>
	 */
	private static function normalize_budget_row( array $row ): array {
		return [
			'blog_id'               => max( 1, (int) ( $row['blog_id'] ?? 1 ) ),
			'monthly_limit_usd'     => round( (float) ( $row['monthly_limit_usd'] ?? 0.0 ), 4 ),
			'monthly_limit_cny'     => round( (float) ( $row['monthly_limit_cny'] ?? 0.0 ), 4 ),
			'monthly_limit_tokens'  => max( 0, (int) ( $row['monthly_limit_tokens'] ?? 0 ) ),
			'monthly_limit_credits' => max( 0, (int) ( $row['monthly_limit_credits'] ?? 0 ) ),
			'enforcement_mode'      => sanitize_key( (string) ( $row['enforcement_mode'] ?? '' ) ),
			'status'                => 'inactive' === ( $row['status'] ?? 'active' ) ? 'inactive' : 'active',
		];
	}

	/**
	 * Read a network site_option safely.
	 *
	 * @param string $key      Site option name.
	 * @param mixed  $fallback Default value.
	 * @return mixed
	 */
	private static function read_site_option( string $key, $fallback = false ) {
		if ( function_exists( 'get_site_option' ) ) {
			return get_site_option( $key, $fallback );
		}
		$store = $GLOBALS['wpmind_test_site_options'] ?? [];
		return is_array( $store ) && array_key_exists( $key, $store ) ? $store[ $key ] : $fallback;
	}

	/**
	 * Write a network site_option safely.
	 *
	 * @param string $key   Site option name.
	 * @param mixed  $value Stored value.
	 * @return bool
	 */
	private static function write_site_option( string $key, $value ): bool {
		if ( function_exists( 'update_site_option' ) ) {
			return (bool) update_site_option( $key, $value );
		}
		$GLOBALS['wpmind_test_site_options'][ $key ] = $value;
		return true;
	}
}

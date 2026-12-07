<?php
/**
 * Cross-subsite AI usage ledger and subsite budget repository on $wpdb->base_prefix.
 *
 * Defines and manages {$wpdb->base_prefix}wpmind_network_usage and
 * {$wpdb->base_prefix}wpmind_subsite_budgets aggregated by blog_id + caller_plugin + month.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

/**
 * Manages network-wide AI usage aggregation and per-subsite monthly budgets.
 */
final class NetworkLedger {

	use NetworkLedgerStoreTrait;

	/**
	 * Current network ledger schema version.
	 */
	public const SCHEMA_VERSION = '1.0.1';

	/**
	 * Site option storing the installed network ledger schema version.
	 */
	public const VERSION_SITE_OPTION = 'wpmind_network_ledger_schema_version';

	/**
	 * Fallback site option for DB-less unit test environments.
	 */
	private const FALLBACK_USAGE_OPTION = 'wpmind_network_usage_fallback';

	/**
	 * Fallback subsite budget site option for DB-less unit test environments.
	 */
	private const FALLBACK_BUDGET_OPTION = 'wpmind_subsite_budgets_fallback';

	/**
	 * Resolve the network-wide base table prefix ($wpdb->base_prefix).
	 *
	 * @return string
	 */
	public static function base_prefix(): string {
		global $wpdb;

		if ( is_object( $wpdb ) && isset( $wpdb->base_prefix ) && '' !== (string) $wpdb->base_prefix ) {
			return (string) $wpdb->base_prefix;
		}

		if ( is_object( $wpdb ) && isset( $wpdb->prefix ) && '' !== (string) $wpdb->prefix ) {
			return (string) $wpdb->prefix;
		}

		return 'wp_';
	}

	/**
	 * Network usage table name on $wpdb->base_prefix.
	 *
	 * @return string
	 */
	public static function usage_table(): string {
		return self::base_prefix() . 'wpmind_network_usage';
	}

	/**
	 * Subsite budgets table name on $wpdb->base_prefix.
	 *
	 * @return string
	 */
	public static function budgets_table(): string {
		return self::base_prefix() . 'wpmind_subsite_budgets';
	}

	/**
	 * Record aggregated AI consumption for (blog_id, caller_plugin, month).
	 *
	 * @param int    $blog_id       Subsite blog ID.
	 * @param string $caller_plugin Normalized caller plugin slug.
	 * @param string $month         Month key in YYYY-MM format.
	 * @param int    $input_tokens  Prompt tokens consumed.
	 * @param int    $output_tokens Completion tokens consumed.
	 * @param float  $cost_usd      Estimated cost in USD.
	 * @param float  $cost_cny      Estimated cost in CNY.
	 * @param int    $credits       Mind Credits consumed.
	 * @param int    $requests      Request count increment.
	 * @return void
	 */
	public static function record_usage(
		int $blog_id,
		string $caller_plugin,
		string $month,
		int $input_tokens,
		int $output_tokens,
		float $cost_usd,
		float $cost_cny,
		int $credits = 0,
		int $requests = 1
	): void {
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return;
		}

		$blog_id       = max( 1, $blog_id );
		$caller_plugin = '' !== sanitize_key( $caller_plugin ) ? sanitize_key( $caller_plugin ) : 'wpmind';
		$month         = self::normalize_month( $month );
		$input_tokens  = max( 0, $input_tokens );
		$output_tokens = max( 0, $output_tokens );
		$cost_usd      = max( 0.0, round( $cost_usd, 6 ) );
		$cost_cny      = max( 0.0, round( $cost_cny, 6 ) );
		$credits       = max( 0, $credits );
		$requests      = max( 1, $requests );
		$now           = gmdate( 'Y-m-d H:i:s' );

		self::maybe_upgrade();

		if ( self::has_sql_driver() ) {
			global $wpdb;
			$table = self::usage_table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name derived from trusted $wpdb->base_prefix.
			$sql = $wpdb->prepare(
				"INSERT INTO {$table}
					(blog_id, caller_plugin, month, request_count, input_tokens, output_tokens, cost_usd, cost_cny, credits, updated_at)
				VALUES (%d, %s, %s, %d, %d, %d, %s, %s, %d, %s)
				ON DUPLICATE KEY UPDATE
					request_count = request_count + VALUES(request_count),
					input_tokens = input_tokens + VALUES(input_tokens),
					output_tokens = output_tokens + VALUES(output_tokens),
					cost_usd = cost_usd + VALUES(cost_usd),
					cost_cny = cost_cny + VALUES(cost_cny),
					credits = credits + VALUES(credits),
					updated_at = VALUES(updated_at)",
				$blog_id,
				$caller_plugin,
				$month,
				$requests,
				$input_tokens,
				$output_tokens,
				number_format( $cost_usd, 6, '.', '' ),
				number_format( $cost_cny, 6, '.', '' ),
				$credits,
				$now
			);
			$wpdb->query( $sql );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return;
		}

		$rows = self::read_site_option( self::FALLBACK_USAGE_OPTION, [] );
		$rows = is_array( $rows ) ? $rows : [];
		$key  = "{$blog_id}|{$caller_plugin}|{$month}";
		$prev = is_array( $rows[ $key ] ?? null ) ? $rows[ $key ] : [];

		$rows[ $key ] = [
			'blog_id'       => $blog_id,
			'caller_plugin' => $caller_plugin,
			'month'         => $month,
			'request_count' => (int) ( $prev['request_count'] ?? 0 ) + $requests,
			'input_tokens'  => (int) ( $prev['input_tokens'] ?? 0 ) + $input_tokens,
			'output_tokens' => (int) ( $prev['output_tokens'] ?? 0 ) + $output_tokens,
			'cost_usd'      => round( (float) ( $prev['cost_usd'] ?? 0.0 ) + $cost_usd, 6 ),
			'cost_cny'      => round( (float) ( $prev['cost_cny'] ?? 0.0 ) + $cost_cny, 6 ),
			'credits'       => (int) ( $prev['credits'] ?? 0 ) + $credits,
			'updated_at'    => $now,
		];

		self::write_site_option( self::FALLBACK_USAGE_OPTION, $rows );
	}

	/**
	 * Fetch monthly usage summary and caller_plugin breakdown for a single subsite.
	 *
	 * @param int         $blog_id Subsite blog ID.
	 * @param string|null $month   Optional YYYY-MM month (defaults to current month).
	 * @return array<string, mixed>
	 */
	public static function get_subsite_month_usage( int $blog_id, ?string $month = null ): array {
		$blog_id   = max( 1, $blog_id );
		$month     = self::normalize_month( $month );
		$rows      = self::fetch_month_rows( $month, $blog_id );
		$totals    = self::empty_usage_totals();
		$by_caller = [];

		foreach ( $rows as $row ) {
			$caller = (string) ( $row['caller_plugin'] ?? 'wpmind' );
			$entry  = self::normalize_usage_row( $row );
			$totals = self::accumulate_totals( $totals, $entry );

			$by_caller[ $caller ] = isset( $by_caller[ $caller ] )
				? self::accumulate_totals( $by_caller[ $caller ], $entry )
				: $entry;
		}

		return array_merge(
			$totals,
			[
				'blog_id'   => $blog_id,
				'month'     => $month,
				'by_caller' => $by_caller,
			]
		);
	}

	/**
	 * Fetch network-wide monthly usage totals and per-blog breakdown.
	 *
	 * @param string|null $month Optional YYYY-MM month (defaults to current month).
	 * @return array<string, mixed>
	 */
	public static function get_network_month_usage( ?string $month = null ): array {
		$month   = self::normalize_month( $month );
		$rows    = self::fetch_month_rows( $month, null );
		$totals  = self::empty_usage_totals();
		$by_blog = [];

		foreach ( $rows as $row ) {
			$bid    = max( 1, (int) ( $row['blog_id'] ?? 1 ) );
			$caller = (string) ( $row['caller_plugin'] ?? 'wpmind' );
			$entry  = self::normalize_usage_row( $row );
			$totals = self::accumulate_totals( $totals, $entry );

			if ( ! isset( $by_blog[ $bid ] ) ) {
				$by_blog[ $bid ] = array_merge(
					self::empty_usage_totals(),
					[
						'blog_id'   => $bid,
						'by_caller' => [],
					]
				);
			}

			$merged                         = self::accumulate_totals( $by_blog[ $bid ], $entry );
			$merged['blog_id']              = $bid;
			$merged['by_caller']            = $by_blog[ $bid ]['by_caller'];
			$merged['by_caller'][ $caller ] = isset( $merged['by_caller'][ $caller ] )
				? self::accumulate_totals( $merged['by_caller'][ $caller ], $entry )
				: $entry;
			$by_blog[ $bid ]                = $merged;
		}

		ksort( $by_blog, SORT_NUMERIC );

		return [
			'month'   => $month,
			'totals'  => $totals,
			'by_blog' => $by_blog,
		];
	}

	/**
	 * Upsert a subsite monthly quota row into {$wpdb->base_prefix}wpmind_subsite_budgets.
	 *
	 * @param int                  $blog_id Subsite blog ID.
	 * @param array<string, mixed> $budget  Quota fields.
	 * @return bool
	 */
	public static function upsert_subsite_budget( int $blog_id, array $budget ): bool {
		$blog_id = max( 1, $blog_id );
		$modes   = [ '', 'disable', 'downgrade', 'alert' ];
		$mode_in = isset( $budget['enforcement_mode'] ) ? sanitize_key( (string) $budget['enforcement_mode'] ) : '';
		$status  = isset( $budget['status'] ) && 'inactive' === sanitize_key( (string) $budget['status'] ) ? 'inactive' : 'active';
		$now     = gmdate( 'Y-m-d H:i:s' );

		$record = [
			'blog_id'               => $blog_id,
			'monthly_limit_usd'     => max( 0.0, round( (float) ( $budget['monthly_limit_usd'] ?? 0.0 ), 4 ) ),
			'monthly_limit_cny'     => max( 0.0, round( (float) ( $budget['monthly_limit_cny'] ?? 0.0 ), 4 ) ),
			'monthly_limit_tokens'  => max( 0, (int) ( $budget['monthly_limit_tokens'] ?? 0 ) ),
			'monthly_limit_credits' => max( 0, (int) ( $budget['monthly_limit_credits'] ?? 0 ) ),
			'enforcement_mode'      => in_array( $mode_in, $modes, true ) ? $mode_in : '',
			'status'                => $status,
			'updated_at'            => $now,
		];

		self::maybe_upgrade();

		if ( self::has_sql_driver() ) {
			global $wpdb;
			$table = self::budgets_table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name derived from trusted $wpdb->base_prefix.
			$sql = $wpdb->prepare(
				"INSERT INTO {$table}
					(blog_id, monthly_limit_usd, monthly_limit_cny, monthly_limit_tokens, monthly_limit_credits, enforcement_mode, status, updated_at)
				VALUES (%d, %s, %s, %d, %d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE
					monthly_limit_usd = VALUES(monthly_limit_usd),
					monthly_limit_cny = VALUES(monthly_limit_cny),
					monthly_limit_tokens = VALUES(monthly_limit_tokens),
					monthly_limit_credits = VALUES(monthly_limit_credits),
					enforcement_mode = VALUES(enforcement_mode),
					status = VALUES(status),
					updated_at = VALUES(updated_at)",
				$record['blog_id'],
				number_format( $record['monthly_limit_usd'], 4, '.', '' ),
				number_format( $record['monthly_limit_cny'], 4, '.', '' ),
				$record['monthly_limit_tokens'],
				$record['monthly_limit_credits'],
				$record['enforcement_mode'],
				$record['status'],
				$record['updated_at']
			);
			$ok  = false !== $wpdb->query( $sql );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			return $ok;
		}

		$all             = self::read_site_option( self::FALLBACK_BUDGET_OPTION, [] );
		$all             = is_array( $all ) ? $all : [];
		$all[ $blog_id ] = $record;

		return self::write_site_option( self::FALLBACK_BUDGET_OPTION, $all );
	}

	/**
	 * Fetch explicit subsite budget row if configured.
	 *
	 * @param int $blog_id Subsite blog ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_subsite_budget( int $blog_id ): ?array {
		$blog_id = max( 1, $blog_id );
		self::maybe_upgrade();

		if ( self::has_sql_driver() ) {
			global $wpdb;
			$table = self::budgets_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from trusted $wpdb->base_prefix.
			$row = $wpdb->get_row(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from trusted $wpdb->base_prefix.
				$wpdb->prepare( "SELECT * FROM {$table} WHERE blog_id = %d LIMIT 1", $blog_id ),
				'ARRAY_A'
			);
			return is_array( $row ) ? self::normalize_budget_row( $row ) : null;
		}

		$all = self::read_site_option( self::FALLBACK_BUDGET_OPTION, [] );
		if ( ! is_array( $all ) || ! isset( $all[ $blog_id ] ) || ! is_array( $all[ $blog_id ] ) ) {
			return null;
		}

		return self::normalize_budget_row( $all[ $blog_id ] );
	}

	/**
	 * Resolve effective subsite budget (explicit subsite row merged with network defaults).
	 *
	 * @param int $blog_id Subsite blog ID.
	 * @return array<string, mixed>
	 */
	public static function get_effective_subsite_budget( int $blog_id ): array {
		$policy   = NetworkPool::get_policy();
		$explicit = self::get_subsite_budget( $blog_id );
		$net_mode = (string) ( $policy['enforcement_mode'] ?? 'disable' );

		if ( null !== $explicit && 'active' === ( $explicit['status'] ?? 'active' ) ) {
			$mode = '' !== $explicit['enforcement_mode'] ? $explicit['enforcement_mode'] : $net_mode;
			return array_merge(
				$explicit,
				[
					'enforcement_mode' => $mode,
					'source'           => 'subsite_override',
				]
			);
		}

		return [
			'blog_id'               => max( 1, $blog_id ),
			'monthly_limit_usd'     => (float) ( $policy['default_subsite_monthly_limit_usd'] ?? 0.0 ),
			'monthly_limit_cny'     => (float) ( $policy['default_subsite_monthly_limit_cny'] ?? 0.0 ),
			'monthly_limit_tokens'  => 0,
			'monthly_limit_credits' => 0,
			'enforcement_mode'      => $net_mode,
			'status'                => 'active',
			'source'                => 'network_default',
		];
	}

	/**
	 * Evaluate dual-layer Multisite quota (Layer 1: network total monthly cap; Layer 2: subsite monthly cap).
	 *
	 * @param int|null    $blog_id Optional blog ID (defaults to current_blog_id).
	 * @param string|null $month   Optional YYYY-MM month.
	 * @return array<string, mixed>
	 */
	public static function evaluate_multisite_quota( ?int $blog_id = null, ?string $month = null ): array {
		$blog_id = null !== $blog_id ? max( 1, $blog_id ) : NetworkPool::current_blog_id();
		$month   = self::normalize_month( $month );

		if ( ! NetworkPool::is_multisite_enabled() ) {
			return [
				'active'   => false,
				'exceeded' => false,
				'scope'    => 'none',
				'mode'     => 'alert',
				'reason'   => null,
				'network'  => [],
				'subsite'  => [],
			];
		}

		$policy         = NetworkPool::get_policy();
		$net_limit_usd  = (float) ( $policy['network_monthly_limit_usd'] ?? 0.0 );
		$net_limit_cny  = (float) ( $policy['network_monthly_limit_cny'] ?? 0.0 );
		$sub_budget     = self::get_effective_subsite_budget( $blog_id );
		$has_net_limits = $net_limit_usd > 0 || $net_limit_cny > 0;
		$has_sub_limits = $sub_budget['monthly_limit_usd'] > 0
			|| $sub_budget['monthly_limit_cny'] > 0
			|| $sub_budget['monthly_limit_tokens'] > 0
			|| $sub_budget['monthly_limit_credits'] > 0;

		if ( ! $has_net_limits && ! $has_sub_limits ) {
			return [
				'active'   => false,
				'exceeded' => false,
				'scope'    => 'none',
				'mode'     => (string) ( $policy['enforcement_mode'] ?? 'disable' ),
				'reason'   => null,
				'network'  => [],
				'subsite'  => [],
			];
		}

		$net_summary  = self::get_network_month_usage( $month );
		$net_totals   = $net_summary['totals'];
		$sub_totals   = $net_summary['by_blog'][ $blog_id ] ?? array_merge(
			self::empty_usage_totals(),
			[
				'blog_id'   => $blog_id,
				'by_caller' => [],
			]
		);
		$net_exceeded = ( $net_limit_usd > 0 && $net_totals['cost_usd'] >= $net_limit_usd )
			|| ( $net_limit_cny > 0 && $net_totals['cost_cny'] >= $net_limit_cny );

		$sub_tokens   = (int) $sub_totals['input_tokens'] + (int) $sub_totals['output_tokens'];
		$sub_exceeded = ( $sub_budget['monthly_limit_usd'] > 0 && $sub_totals['cost_usd'] >= $sub_budget['monthly_limit_usd'] )
			|| ( $sub_budget['monthly_limit_cny'] > 0 && $sub_totals['cost_cny'] >= $sub_budget['monthly_limit_cny'] )
			|| ( $sub_budget['monthly_limit_tokens'] > 0 && $sub_tokens >= $sub_budget['monthly_limit_tokens'] )
			|| ( $sub_budget['monthly_limit_credits'] > 0 && $sub_totals['credits'] >= $sub_budget['monthly_limit_credits'] );

		$network_info = [
			'month'             => $month,
			'usage'             => $net_totals,
			'monthly_limit_usd' => $net_limit_usd,
			'monthly_limit_cny' => $net_limit_cny,
			'exceeded'          => $net_exceeded,
			'status'            => $net_exceeded ? 'exceeded' : 'ok',
		];
		$subsite_info = [
			'blog_id'  => $blog_id,
			'month'    => $month,
			'usage'    => $sub_totals,
			'limits'   => $sub_budget,
			'exceeded' => $sub_exceeded,
			'status'   => $sub_exceeded ? 'exceeded' : 'ok',
		];

		if ( $net_exceeded ) {
			return [
				'active'   => true,
				'exceeded' => true,
				'scope'    => 'network',
				'mode'     => (string) ( $policy['enforcement_mode'] ?? 'disable' ),
				'reason'   => __( '已超出多站点全网月度总配额上限', 'wpmind' ),
				'network'  => $network_info,
				'subsite'  => $subsite_info,
			];
		}

		if ( $sub_exceeded ) {
			return [
				'active'   => true,
				'exceeded' => true,
				'scope'    => 'subsite',
				'mode'     => (string) $sub_budget['enforcement_mode'],
				/* translators: %d: subsite blog ID */
				'reason'   => sprintf( __( '当前子站 (blog_id=%d) 已超出月度配额上限', 'wpmind' ), $blog_id ),
				'network'  => $network_info,
				'subsite'  => $subsite_info,
			];
		}

		return [
			'active'   => true,
			'exceeded' => false,
			'scope'    => 'none',
			'mode'     => (string) $sub_budget['enforcement_mode'],
			'reason'   => null,
			'network'  => $network_info,
			'subsite'  => $subsite_info,
		];
	}
}

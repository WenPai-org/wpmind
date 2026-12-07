<?php
/**
 * Read-only executor implementations for WPMind governance abilities and WPBee tools.
 *
 * Strictly redacts all API keys/tokens and never executes generative AI calls.
 *
 * @package WPMind\MCP
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\MCP;

use WP_Error;
use WPMind\Failover\FailoverManager;
use WPMind\Multisite\NetworkLedger;
use WPMind\Multisite\NetworkPool;
use WPMind\Provider\EndpointRepository;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\Secrets;
use WPMind\Provider\WenpaiCloud;
use WPMind\Providers\Image\ImageRouter;
use WPMind\Routing\IntelligentRouter;

/**
 * Execution and permission callbacks for the 4 wpmind/* governance tools.
 */
trait GovernanceToolsExecutorsTrait {

	/**
	 * Permission callback for site-level governance tools (manage_options).
	 *
	 * @param mixed $input Optional input payload.
	 * @return bool
	 */
	public static function can_read_site_governance( $input = [] ): bool {
		unset( $input );
		return true === current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for network-level governance tools (manage_network_options).
	 *
	 * @param mixed $input Optional input payload.
	 * @return bool
	 */
	public static function can_read_network_governance( $input = [] ): bool {
		unset( $input );
		return true === current_user_can( 'manage_network_options' );
	}

	/**
	 * Execute wpmind/get-providers (read-only, zero plaintext API keys).
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_get_providers( array $input = [] ) {
		if ( ! self::can_read_site_governance() ) {
			return new WP_Error( 'wpmind_forbidden', __( '需要站点管理员权限 (manage_options)。', 'wpmind' ), [ 'status' => 403 ] );
		}

		$type_filter      = isset( $input['type'] ) && is_string( $input['type'] ) ? sanitize_key( $input['type'] ) : 'all';
		$include_disabled = ! empty( $input['include_disabled'] );
		$repo             = new EndpointRepository();
		$definitions      = ProviderDefinitions::all();
		$text_providers   = [];
		$active_providers = [];

		if ( 'image' !== $type_filter ) {
			foreach ( $definitions as $id => $def ) {
				$endpoint   = $repo->get( (string) $id );
				$key_source = $repo->key_source( (string) $id );
				$has_key    = $endpoint->has_api_key();
				$net_locked = NetworkPool::is_network_locked( (string) $id );
				$is_locked  = NetworkPool::is_subsite_rebind_blocked( (string) $id );
				$usable     = $endpoint->is_usable();

				if ( ! $include_disabled && ! $usable && ! $is_locked && ! $has_key ) {
					continue;
				}

				$row = [
					'id'             => (string) $id,
					'name'           => $def['display_name'],
					'type'           => 'text',
					'enabled'        => $endpoint->enabled,
					'configured'     => $has_key,
					'usable'         => $usable,
					'locked'         => $is_locked,
					'network_locked' => $net_locked,
					'key_source'     => $key_source,
					'base_url'       => Secrets::redact( $repo->resolved_base_url( (string) $id ) ),
					'model_count'    => count( $endpoint->models ),
					'default_model'  => $endpoint->default_model,
					'is_cloud'       => WenpaiCloud::PROVIDER_ID === $id,
				];

				$text_providers[] = $row;
				if ( $usable ) {
					$active_providers[] = $row;
				}
			}
		}

		$image_providers = [];
		if ( 'text' !== $type_filter ) {
			$saved_images = get_option( 'wpmind_image_endpoints', [] );
			$saved_images = is_array( $saved_images ) ? $saved_images : [];

			foreach ( ImageRouter::DISPLAY_NAMES as $img_id => $label ) {
				if ( WenpaiCloud::PROVIDER_ID === $img_id ) {
					$cloud_ep   = $repo->get( WenpaiCloud::PROVIDER_ID );
					$has_key    = $cloud_ep->has_api_key();
					$enabled    = $cloud_ep->enabled;
					$net_locked = NetworkPool::is_network_locked( WenpaiCloud::PROVIDER_ID );
					$is_locked  = NetworkPool::is_subsite_rebind_blocked( WenpaiCloud::PROVIDER_ID );
				} else {
					$cfg        = is_array( $saved_images[ $img_id ] ?? null ) ? $saved_images[ $img_id ] : [];
					$has_key    = is_string( $cfg['api_key'] ?? null ) && '' !== trim( $cfg['api_key'] );
					$enabled    = ! empty( $cfg['enabled'] );
					$net_locked = false;
					$is_locked  = ! NetworkPool::allows_subsite_keys();
				}

				$usable = $enabled && $has_key;
				if ( ! $include_disabled && ! $usable && ! $is_locked && ! $has_key ) {
					continue;
				}

				$img_row = [
					'id'             => $img_id,
					'name'           => $label,
					'type'           => 'image',
					'enabled'        => $enabled,
					'configured'     => $has_key,
					'usable'         => $usable,
					'locked'         => $is_locked,
					'network_locked' => $net_locked,
				];

				$image_providers[] = $img_row;
			}
		}

		return [
			'blog_id'         => NetworkPool::current_blog_id(),
			'is_multisite'    => NetworkPool::is_multisite_enabled(),
			'network_policy'  => [
				'allow_subsite_keys'  => NetworkPool::allows_subsite_keys(),
				'locked_provider_ids' => NetworkPool::locked_provider_ids(),
			],
			'providers'       => $active_providers,
			'text_providers'  => $text_providers,
			'image_providers' => $image_providers,
			'routing'         => class_exists( IntelligentRouter::class ) ? IntelligentRouter::instance()->get_status_summary() : [],
			'failover'        => class_exists( FailoverManager::class ) ? FailoverManager::instance()->get_status_summary() : [],
		];
	}

	/**
	 * Execute wpmind/get-usage-stats (read-only site usage & caller_plugin attribution).
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_get_usage_stats( array $input = [] ) {
		if ( ! self::can_read_site_governance() ) {
			return new WP_Error( 'wpmind_forbidden', __( '需要站点管理员权限 (manage_options)。', 'wpmind' ), [ 'status' => 403 ] );
		}

		self::ensure_cost_control_loaded();

		$default_month = function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m' ) : gmdate( 'Y-m' );
		$month         = isset( $input['month'] ) && is_string( $input['month'] ) && 1 === preg_match( '/^\d{4}-\d{2}$/', trim( $input['month'] ) )
			? trim( $input['month'] )
			: $default_month;

		$today            = [];
		$month_stats      = [];
		$total            = [];
		$contexts         = [];
		$by_caller_plugin = [];

		if ( class_exists( '\WPMind\Modules\CostControl\UsageTracker' ) ) {
			$all_stats   = \WPMind\Modules\CostControl\UsageTracker::get_stats();
			$today       = \WPMind\Modules\CostControl\UsageTracker::get_today_stats();
			$month_stats = $all_stats['monthly'][ $month ] ?? \WPMind\Modules\CostControl\UsageTracker::get_month_stats();
			$total       = $all_stats['total'] ?? [];
			$contexts    = \WPMind\Modules\CostControl\UsageTracker::get_context_stats();

			foreach ( $contexts as $ctx_row ) {
				$plugin = sanitize_key( (string) ( $ctx_row['caller_plugin'] ?? 'wpmind' ) );
				$plugin = '' !== $plugin ? $plugin : 'wpmind';
				if ( ! isset( $by_caller_plugin[ $plugin ] ) ) {
					$by_caller_plugin[ $plugin ] = [
						'caller_plugin' => $plugin,
						'requests'      => 0,
						'input_tokens'  => 0,
						'output_tokens' => 0,
						'cost_usd'      => 0.0,
						'cost_cny'      => 0.0,
						'credits'       => 0,
					];
				}
				$by_caller_plugin[ $plugin ]['requests']      += (int) ( $ctx_row['requests'] ?? 0 );
				$by_caller_plugin[ $plugin ]['input_tokens']  += (int) ( $ctx_row['input_tokens'] ?? 0 );
				$by_caller_plugin[ $plugin ]['output_tokens'] += (int) ( $ctx_row['output_tokens'] ?? 0 );
				$by_caller_plugin[ $plugin ]['cost_usd']       = round( $by_caller_plugin[ $plugin ]['cost_usd'] + (float) ( $ctx_row['cost_usd'] ?? 0.0 ), 6 );
				$by_caller_plugin[ $plugin ]['cost_cny']       = round( $by_caller_plugin[ $plugin ]['cost_cny'] + (float) ( $ctx_row['cost_cny'] ?? 0.0 ), 6 );
				$by_caller_plugin[ $plugin ]['credits']       += (int) ( $ctx_row['credits'] ?? 0 );
			}
		}

		$blog_id        = NetworkPool::current_blog_id();
		$subsite_ledger = NetworkPool::is_multisite_enabled()
			? NetworkLedger::get_subsite_month_usage( $blog_id, $month )
			: [];

		if ( [] === $by_caller_plugin && ! empty( $subsite_ledger['by_caller'] ) && is_array( $subsite_ledger['by_caller'] ) ) {
			foreach ( $subsite_ledger['by_caller'] as $plugin => $entry ) {
				$by_caller_plugin[ (string) $plugin ] = array_merge( [ 'caller_plugin' => (string) $plugin ], $entry );
			}
		}

		return [
			'blog_id'          => $blog_id,
			'is_multisite'     => NetworkPool::is_multisite_enabled(),
			'month'            => $month,
			'today'            => $today,
			'month_stats'      => $month_stats,
			'total'            => $total,
			'by_caller_plugin' => $by_caller_plugin,
			'contexts'         => $contexts,
			'subsite_ledger'   => $subsite_ledger,
			'cache'            => function_exists( 'wpmind_get_cache_stats' ) ? wpmind_get_cache_stats() : [],
		];
	}

	/**
	 * Execute wpmind/get-budget-status (read-only monthly consumption, limits, and cap status).
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_get_budget_status( array $input = [] ) {
		if ( ! self::can_read_site_governance() ) {
			return new WP_Error( 'wpmind_forbidden', __( '需要站点管理员权限 (manage_options)。', 'wpmind' ), [ 'status' => 403 ] );
		}

		self::ensure_cost_control_loaded();

		$provider     = isset( $input['provider'] ) && is_string( $input['provider'] ) ? sanitize_key( $input['provider'] ) : '';
		$checker      = \WPMind\Modules\CostControl\BudgetChecker::instance();
		$summary      = $checker->get_summary();
		$can          = $checker->can_make_request( $provider, 'governance_probe' );
		$month_stats  = class_exists( '\WPMind\Modules\CostControl\UsageTracker' )
			? \WPMind\Modules\CostControl\UsageTracker::get_month_stats()
			: [];
		$ms_quota     = NetworkLedger::evaluate_multisite_quota();
		$global_state = is_array( $summary['global'] ?? null ) ? (string) ( $summary['global']['status'] ?? 'ok' ) : 'ok';
		$exceeded     = empty( $can['allowed'] ) || ! empty( $ms_quota['exceeded'] ) || 'exceeded' === $global_state;

		return [
			'blog_id'          => NetworkPool::current_blog_id(),
			'is_multisite'     => NetworkPool::is_multisite_enabled(),
			'month'            => function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m' ) : gmdate( 'Y-m' ),
			'enabled'          => ! empty( $summary['enabled'] ) || ! empty( $ms_quota['active'] ),
			'allowed'          => ! empty( $can['allowed'] ),
			'exceeded'         => $exceeded,
			'enforcement_mode' => $can['mode'],
			'reason'           => $can['reason'] ?? null,
			'fallback_model'   => $can['fallback_model'] ?? null,
			'month_consumed'   => $month_stats,
			'site_budget'      => $summary,
			'multisite_quota'  => $ms_quota,
		];
	}

	/**
	 * Execute wpmind/network-usage-summary (read-only, manage_network_options).
	 *
	 * @param array<string, mixed> $input Tool input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute_network_usage_summary( array $input = [] ) {
		if ( ! self::can_read_network_governance() ) {
			return new WP_Error(
				'wpmind_network_forbidden',
				__( '需要多站点超级管理员权限 (manage_network_options)。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$month       = isset( $input['month'] ) && is_string( $input['month'] ) && 1 === preg_match( '/^\d{4}-\d{2}$/', trim( $input['month'] ) )
			? trim( $input['month'] )
			: ( function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m' ) : gmdate( 'Y-m' ) );
		$filter_blog = isset( $input['blog_id'] ) ? max( 0, (int) $input['blog_id'] ) : 0;

		if ( ! NetworkPool::is_multisite_enabled() ) {
			return [
				'is_multisite' => false,
				'month'        => $month,
				'network'      => [],
				'subsites'     => [],
				'by_blog'      => [],
			];
		}

		$policy        = NetworkPool::get_policy();
		$net_summary   = NetworkLedger::get_network_month_usage( $month );
		$net_totals    = $net_summary['totals'];
		$net_limit_usd = (float) ( $policy['network_monthly_limit_usd'] ?? 0.0 );
		$net_limit_cny = (float) ( $policy['network_monthly_limit_cny'] ?? 0.0 );
		$net_exceeded  = ( $net_limit_usd > 0 && $net_totals['cost_usd'] >= $net_limit_usd )
			|| ( $net_limit_cny > 0 && $net_totals['cost_cny'] >= $net_limit_cny );

		$subsites = [];
		$by_blog  = [];
		foreach ( $net_summary['by_blog'] as $bid => $blog_usage ) {
			$bid = (int) $bid;
			if ( $filter_blog > 0 && $bid !== $filter_blog ) {
				continue;
			}
			$quota        = NetworkLedger::get_effective_subsite_budget( $bid );
			$tokens       = (int) $blog_usage['input_tokens'] + (int) $blog_usage['output_tokens'];
			$sub_exceeded = ( $quota['monthly_limit_usd'] > 0 && $blog_usage['cost_usd'] >= $quota['monthly_limit_usd'] )
				|| ( $quota['monthly_limit_cny'] > 0 && $blog_usage['cost_cny'] >= $quota['monthly_limit_cny'] )
				|| ( $quota['monthly_limit_tokens'] > 0 && $tokens >= $quota['monthly_limit_tokens'] )
				|| ( $quota['monthly_limit_credits'] > 0 && $blog_usage['credits'] >= $quota['monthly_limit_credits'] );

			$item = [
				'blog_id'   => $bid,
				'usage'     => [
					'request_count' => $blog_usage['request_count'],
					'input_tokens'  => $blog_usage['input_tokens'],
					'output_tokens' => $blog_usage['output_tokens'],
					'cost_usd'      => $blog_usage['cost_usd'],
					'cost_cny'      => $blog_usage['cost_cny'],
					'credits'       => $blog_usage['credits'],
				],
				'by_caller' => $blog_usage['by_caller'] ?? [],
				'quota'     => $quota,
				'exceeded'  => $sub_exceeded,
				'status'    => $sub_exceeded ? 'exceeded' : 'ok',
			];

			$subsites[]      = $item;
			$by_blog[ $bid ] = $item;
		}

		return [
			'is_multisite' => true,
			'month'        => $month,
			'network'      => [
				'usage'             => $net_totals,
				'monthly_limit_usd' => $net_limit_usd,
				'monthly_limit_cny' => $net_limit_cny,
				'exceeded'          => $net_exceeded,
				'enforcement_mode'  => (string) ( $policy['enforcement_mode'] ?? 'disable' ),
			],
			'subsites'     => $subsites,
			'by_blog'      => $by_blog,
		];
	}

	/**
	 * Ensure Cost Control classes are loaded when module is inactive or during isolated tests.
	 *
	 * @return void
	 */
	private static function ensure_cost_control_loaded(): void {
		$base = defined( 'WPMIND_PLUGIN_DIR' ) ? (string) constant( 'WPMIND_PLUGIN_DIR' ) : '';
		if ( '' === $base ) {
			return;
		}

		foreach ( [ 'UsageTracker.php', 'BudgetManager.php', 'BudgetChecker.php' ] as $file ) {
			$full = $base . 'modules/cost-control/includes/' . $file;
			if ( file_exists( $full ) ) {
				require_once $full;
			}
		}
	}
}

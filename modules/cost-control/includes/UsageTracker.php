<?php
/**
 * Usage Tracker - Token usage, caller attribution, and Multisite network ledger sync.
 *
 * @package WPMind\Modules\CostControl
 * @since 1.0.0
 */

declare(strict_types=1);

namespace WPMind\Modules\CostControl;

use WPMind\Multisite\NetworkLedger;
use WPMind\Multisite\NetworkPool;
use WPMind\Usage\Pricing;

require_once __DIR__ . '/UsageTrackerQueryTrait.php';

/**
 * Tracks AI request token consumption, estimated cost, and caller attribution.
 */
class UsageTracker {

	use UsageTrackerQueryTrait;

	private const OPTION_KEY  = 'wpmind_usage_stats';
	private const HISTORY_KEY = 'wpmind_usage_history';
	private const MAX_HISTORY = 1000;

	/**
	 * Legacy provider pricing table (per 1M tokens).
	 *
	 * @deprecated Use WPMind\Usage\Pricing::DATA instead.
	 */
	private const PRICING = [];

	/**
	 * Record token usage for a single AI request (and sync to Multisite base_prefix ledger).
	 *
	 * @param string $provider      Provider ID.
	 * @param string $model         Model identifier.
	 * @param int    $input_tokens  Input token count.
	 * @param int    $output_tokens Output token count.
	 * @param int    $latency_ms    Request latency in milliseconds.
	 * @param string $context       Call context string (e.g. wpslug_seo_slug, api_gateway:sk_xxxx).
	 * @param string $payer         Payer identifier (byok or wenpai_cloud); derived when empty.
	 * @param int    $credits       Official cloud credits consumed.
	 */
	public static function record(
		string $provider,
		string $model,
		int $input_tokens,
		int $output_tokens,
		int $latency_ms = 0,
		string $context = '',
		string $payer = '',
		int $credits = 0
	): void {
		$input_tokens  = max( 0, $input_tokens );
		$output_tokens = max( 0, $output_tokens );
		$latency_ms    = max( 0, $latency_ms );
		$credits       = max( 0, $credits );
		$context       = trim( $context );

		if ( '' === $payer ) {
			$payer = 'wenpai_cloud' === $provider ? 'wenpai_cloud' : 'byok';
		}

		$caller_plugin = self::resolve_caller_plugin( $context );
		$cost          = self::calculate_cost( $provider, $model, $input_tokens, $output_tokens );

		self::update_stats(
			$provider,
			$model,
			$input_tokens,
			$output_tokens,
			$cost,
			$context,
			$caller_plugin,
			$payer,
			$credits
		);

		if ( $input_tokens > 0 || $output_tokens > 0 || $credits > 0 ) {
			self::add_to_history(
				$provider,
				$model,
				$input_tokens,
				$output_tokens,
				$cost,
				$latency_ms,
				$context,
				$caller_plugin,
				$payer,
				$credits
			);
		}

		if ( class_exists( NetworkPool::class ) && NetworkPool::is_multisite_enabled() ) {
			$currency = self::get_currency( $provider, $model );
			$cost_usd = 'CNY' === $currency ? 0.0 : $cost;
			$cost_cny = 'CNY' === $currency ? $cost : 0.0;
			$month    = wp_date( 'Y-m' );

			NetworkLedger::record_usage(
				NetworkPool::current_blog_id(),
				$caller_plugin,
				$month,
				$input_tokens,
				$output_tokens,
				$cost_usd,
				$cost_cny,
				$credits,
				1
			);
		}
	}

	/**
	 * Calculate request cost using Pricing (ModelCatalog-backed).
	 *
	 * @param string $provider      Provider ID.
	 * @param string $model         Model identifier.
	 * @param int    $input_tokens  Input token count.
	 * @param int    $output_tokens Output token count.
	 * @return float Cost in provider currency.
	 */
	public static function calculate_cost(
		string $provider,
		string $model,
		int $input_tokens,
		int $output_tokens
	): float {
		self::ensure_pricing_loaded();
		return Pricing::calculate_cost( $provider, $model, $input_tokens, $output_tokens );
	}

	/**
	 * Get the billing currency for a provider.
	 *
	 * @param string $provider Provider ID.
	 * @param string $model    Optional model identifier.
	 * @return string Currency code (USD or CNY).
	 */
	public static function get_currency( string $provider, string $model = '' ): string {
		self::ensure_pricing_loaded();
		if ( '' !== $model ) {
			return Pricing::resolve_currency( $provider, $model );
		}
		return Pricing::get_currency( $provider );
	}

	/**
	 * Update aggregated usage statistics with transient lock protection.
	 *
	 * @param string $provider      Provider ID.
	 * @param string $model         Model identifier.
	 * @param int    $input_tokens  Input token count.
	 * @param int    $output_tokens Output token count.
	 * @param float  $cost          Cost in provider currency.
	 * @param string $context       Call context string.
	 * @param string $caller_plugin Resolved caller plugin slug.
	 * @param string $payer         Payer identifier.
	 * @param int    $credits       Official cloud credits consumed.
	 */
	private static function update_stats(
		string $provider,
		string $model,
		int $input_tokens,
		int $output_tokens,
		float $cost,
		string $context = '',
		string $caller_plugin = 'wpmind',
		string $payer = 'byok',
		int $credits = 0
	): void {
		$lock_key    = 'wpmind_usage_stats_lock';
		$max_retries = 3;
		$retry_delay = 50000;
		$acquired    = false;

		for ( $i = 0; $i < $max_retries; $i++ ) {
			if ( false === get_transient( $lock_key ) ) {
				set_transient( $lock_key, true, 5 );
				$acquired = true;
				break;
			}
			usleep( $retry_delay );
		}

		try {
			$stats = get_option( self::OPTION_KEY, [] );
			if ( ! is_array( $stats ) ) {
				$stats = [];
			}

			$today    = wp_date( 'Y-m-d' );
			$month    = wp_date( 'Y-m' );
			$currency = self::get_currency( $provider, $model );

			if ( ! isset( $stats['providers'] ) || ! is_array( $stats['providers'] ) ) {
				$stats['providers'] = [];
			}
			if ( ! isset( $stats['providers'][ $provider ] ) ) {
				$stats['providers'][ $provider ] = [
					'total_input_tokens'  => 0,
					'total_output_tokens' => 0,
					'total_cost'          => 0,
					'total_credits'       => 0,
					'request_count'       => 0,
					'models'              => [],
				];
			}

			if ( ! isset( $stats['daily'] ) || ! is_array( $stats['daily'] ) ) {
				$stats['daily'] = [];
			}
			if ( ! isset( $stats['daily'][ $today ] ) ) {
				$stats['daily'][ $today ] = [
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'cost_usd'      => 0,
					'cost_cny'      => 0,
					'requests'      => 0,
				];
			}

			if ( ! isset( $stats['monthly'] ) || ! is_array( $stats['monthly'] ) ) {
				$stats['monthly'] = [];
			}
			if ( ! isset( $stats['monthly'][ $month ] ) ) {
				$stats['monthly'][ $month ] = [
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'cost_usd'      => 0,
					'cost_cny'      => 0,
					'requests'      => 0,
				];
			}

			$stats['providers'][ $provider ]['total_input_tokens']  += $input_tokens;
			$stats['providers'][ $provider ]['total_output_tokens'] += $output_tokens;
			$stats['providers'][ $provider ]['total_cost']          += $cost;
			$stats['providers'][ $provider ]['total_credits']        = (int) ( $stats['providers'][ $provider ]['total_credits'] ?? 0 ) + $credits;
			++$stats['providers'][ $provider ]['request_count'];

			if ( ! isset( $stats['providers'][ $provider ]['models'][ $model ] ) ) {
				$stats['providers'][ $provider ]['models'][ $model ] = [
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'cost'          => 0,
					'requests'      => 0,
				];
			}
			$stats['providers'][ $provider ]['models'][ $model ]['input_tokens']  += $input_tokens;
			$stats['providers'][ $provider ]['models'][ $model ]['output_tokens'] += $output_tokens;
			$stats['providers'][ $provider ]['models'][ $model ]['cost']          += $cost;
			++$stats['providers'][ $provider ]['models'][ $model ]['requests'];

			$stats['daily'][ $today ]['input_tokens']  += $input_tokens;
			$stats['daily'][ $today ]['output_tokens'] += $output_tokens;
			if ( 'CNY' === $currency ) {
				$stats['daily'][ $today ]['cost_cny'] = ( $stats['daily'][ $today ]['cost_cny'] ?? 0 ) + $cost;
			} else {
				$stats['daily'][ $today ]['cost_usd'] = ( $stats['daily'][ $today ]['cost_usd'] ?? 0 ) + $cost;
			}
			++$stats['daily'][ $today ]['requests'];

			$stats['monthly'][ $month ]['input_tokens']  += $input_tokens;
			$stats['monthly'][ $month ]['output_tokens'] += $output_tokens;
			if ( 'CNY' === $currency ) {
				$stats['monthly'][ $month ]['cost_cny'] = ( $stats['monthly'][ $month ]['cost_cny'] ?? 0 ) + $cost;
			} else {
				$stats['monthly'][ $month ]['cost_usd'] = ( $stats['monthly'][ $month ]['cost_usd'] ?? 0 ) + $cost;
			}
			++$stats['monthly'][ $month ]['requests'];

			if ( ! isset( $stats['contexts'] ) || ! is_array( $stats['contexts'] ) ) {
				$stats['contexts'] = [];
			}
			$context_key = '' !== $context ? $context : 'default';
			if ( ! isset( $stats['contexts'][ $context_key ] ) || ! is_array( $stats['contexts'][ $context_key ] ) ) {
				$stats['contexts'][ $context_key ] = [
					'context'       => $context_key,
					'caller_plugin' => $caller_plugin,
					'payer'         => $payer,
					'requests'      => 0,
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'cost_usd'      => 0.0,
					'cost_cny'      => 0.0,
					'credits'       => 0,
					'last_used'     => 0,
				];
			}
			$stats['contexts'][ $context_key ]['caller_plugin'] = $caller_plugin;
			$stats['contexts'][ $context_key ]['payer']         = $payer;
			$stats['contexts'][ $context_key ]['requests']      = (int) ( $stats['contexts'][ $context_key ]['requests'] ?? 0 ) + 1;
			$stats['contexts'][ $context_key ]['input_tokens']  = (int) ( $stats['contexts'][ $context_key ]['input_tokens'] ?? 0 ) + $input_tokens;
			$stats['contexts'][ $context_key ]['output_tokens'] = (int) ( $stats['contexts'][ $context_key ]['output_tokens'] ?? 0 ) + $output_tokens;
			$stats['contexts'][ $context_key ]['credits']       = (int) ( $stats['contexts'][ $context_key ]['credits'] ?? 0 ) + $credits;
			$stats['contexts'][ $context_key ]['last_used']     = time();
			if ( 'CNY' === $currency ) {
				$stats['contexts'][ $context_key ]['cost_cny'] = (float) ( $stats['contexts'][ $context_key ]['cost_cny'] ?? 0.0 ) + $cost;
			} else {
				$stats['contexts'][ $context_key ]['cost_usd'] = (float) ( $stats['contexts'][ $context_key ]['cost_usd'] ?? 0.0 ) + $cost;
			}

			if ( ! isset( $stats['total'] ) || ! is_array( $stats['total'] ) ) {
				$stats['total'] = [
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'cost_usd'      => 0,
					'cost_cny'      => 0,
					'credits'       => 0,
					'requests'      => 0,
				];
			}
			$stats['total']['input_tokens']  = ( $stats['total']['input_tokens'] ?? 0 ) + $input_tokens;
			$stats['total']['output_tokens'] = ( $stats['total']['output_tokens'] ?? 0 ) + $output_tokens;
			$stats['total']['credits']       = (int) ( $stats['total']['credits'] ?? 0 ) + $credits;
			if ( 'CNY' === $currency ) {
				$stats['total']['cost_cny'] = ( $stats['total']['cost_cny'] ?? 0 ) + $cost;
			} else {
				$stats['total']['cost_usd'] = ( $stats['total']['cost_usd'] ?? 0 ) + $cost;
			}
			$stats['total']['requests'] = ( $stats['total']['requests'] ?? 0 ) + 1;
			$stats['last_updated']      = time();

			$cutoff_date = wp_date( 'Y-m-d', (int) strtotime( '-30 days' ) );
			foreach ( array_keys( $stats['daily'] ) as $date ) {
				if ( $date < $cutoff_date ) {
					unset( $stats['daily'][ $date ] );
				}
			}

			$cutoff_month = wp_date( 'Y-m', (int) strtotime( '-12 months' ) );
			foreach ( array_keys( $stats['monthly'] ) as $m ) {
				if ( $m < $cutoff_month ) {
					unset( $stats['monthly'][ $m ] );
				}
			}

			update_option( self::OPTION_KEY, $stats, false );
			wp_cache_set( 'wpmind_usage_stats', $stats, '', 300 );
		} finally {
			if ( $acquired ) {
				delete_transient( $lock_key );
			}
		}
	}

	/**
	 * Append a record to usage history with transient lock protection.
	 *
	 * @param string $provider      Provider ID.
	 * @param string $model         Model identifier.
	 * @param int    $input_tokens  Input token count.
	 * @param int    $output_tokens Output token count.
	 * @param float  $cost          Cost in provider currency.
	 * @param int    $latency_ms    Request latency in milliseconds.
	 * @param string $context       Call context string.
	 * @param string $caller_plugin Resolved caller plugin slug.
	 * @param string $payer         Payer identifier.
	 * @param int    $credits       Official cloud credits consumed.
	 */
	private static function add_to_history(
		string $provider,
		string $model,
		int $input_tokens,
		int $output_tokens,
		float $cost,
		int $latency_ms,
		string $context = '',
		string $caller_plugin = 'wpmind',
		string $payer = 'byok',
		int $credits = 0
	): void {
		$lock_key    = 'wpmind_usage_history_lock';
		$max_retries = 3;
		$retry_delay = 50000;
		$acquired    = false;

		for ( $i = 0; $i < $max_retries; $i++ ) {
			if ( false === get_transient( $lock_key ) ) {
				set_transient( $lock_key, true, 5 );
				$acquired = true;
				break;
			}
			usleep( $retry_delay );
		}

		try {
			$history = get_option( self::HISTORY_KEY, [] );
			if ( ! is_array( $history ) ) {
				$history = [];
			}

			$history[] = [
				'provider'      => $provider,
				'model'         => $model,
				'input_tokens'  => $input_tokens,
				'output_tokens' => $output_tokens,
				'cost'          => $cost,
				'latency_ms'    => $latency_ms,
				'context'       => $context,
				'caller_plugin' => $caller_plugin,
				'payer'         => $payer,
				'credits'       => $credits,
				'timestamp'     => time(),
			];

			if ( count( $history ) > self::MAX_HISTORY ) {
				$history = array_slice( $history, -self::MAX_HISTORY );
			}

			update_option( self::HISTORY_KEY, $history, false );
			wp_cache_set( 'wpmind_usage_history', $history, '', 300 );
		} finally {
			if ( $acquired ) {
				delete_transient( $lock_key );
			}
		}
	}

	/**
	 * Ensure the Pricing class file is loaded.
	 */
	private static function ensure_pricing_loaded(): void {
		if ( ! class_exists( Pricing::class ) ) {
			require_once WPMIND_PATH . 'includes/Usage/Pricing.php';
		}
	}
}

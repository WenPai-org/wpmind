<?php
/**
 * Read-only queries, caller attribution mapping, and formatting helpers for UsageTracker.
 *
 * @package WPMind\Modules\CostControl
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Modules\CostControl;

use WPMind\Usage\Pricing;

/**
 * Caller resolution, aggregated read queries, and formatting methods for UsageTracker.
 */
trait UsageTrackerQueryTrait {

	/**
	 * Resolve caller plugin identifier from a context string.
	 *
	 * @param string $context Call context string.
	 * @return string Normalized caller plugin slug.
	 */
	public static function resolve_caller_plugin( string $context ): string {
		$normalized = strtolower( trim( $context ) );
		if ( '' === $normalized ) {
			return 'wpmind';
		}

		$prefix_map = [
			'api_gateway:' => 'api-gateway',
			'api_gateway_' => 'api-gateway',
			'api-gateway:' => 'api-gateway',
			'api-gateway_' => 'api-gateway',
			'api_gateway'  => 'api-gateway',
			'api-gateway'  => 'api-gateway',
			'wpslug_'      => 'wpslug',
			'wpslug:'      => 'wpslug',
			'bisheng_'     => 'bisheng',
			'bisheng:'     => 'bisheng',
			'wpicp_'       => 'wpicp',
			'wpicp:'       => 'wpicp',
			'wpdocs_'      => 'wpdocs',
			'wpdocs:'      => 'wpdocs',
			'wpsss_'       => 'wpsss',
			'wpsss:'       => 'wpsss',
			'wpavatar_'    => 'wpavatar',
			'wpavatar:'    => 'wpavatar',
			'wpcomments_'  => 'wpcomments',
			'wpcomments:'  => 'wpcomments',
		];

		foreach ( $prefix_map as $prefix => $plugin ) {
			if ( str_starts_with( $normalized, $prefix ) ) {
				return $plugin;
			}
		}

		$exact_map = [
			'wpslug'     => 'wpslug',
			'bisheng'    => 'bisheng',
			'wpicp'      => 'wpicp',
			'wpdocs'     => 'wpdocs',
			'wpsss'      => 'wpsss',
			'wpavatar'   => 'wpavatar',
			'wpcomments' => 'wpcomments',
		];
		if ( isset( $exact_map[ $normalized ] ) ) {
			return $exact_map[ $normalized ];
		}

		$internal_prefixes = [
			'wpmind',
			'auto_meta',
			'media_',
			'geo_',
			'chat',
			'stream',
			'embed',
			'vision',
			'structured',
			'summarize',
			'translate',
			'moderate',
			'pinyin',
			'speech',
			'transcribe',
			'image',
		];
		foreach ( $internal_prefixes as $internal ) {
			if ( $normalized === $internal || str_starts_with( $normalized, $internal ) ) {
				return 'wpmind';
			}
		}

		if ( preg_match( '/^([a-z0-9-]+)[_:]/', $normalized, $matches ) ) {
			return sanitize_key( $matches[1] );
		}

		return 'wpmind';
	}

	/**
	 * Get aggregated usage statistics.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_stats(): array {
		$cache_key = 'wpmind_usage_stats';
		$stats     = wp_cache_get( $cache_key );

		if ( false === $stats ) {
			$stats = get_option( self::OPTION_KEY, [] );
			wp_cache_set( $cache_key, $stats, '', 300 );
		}

		if ( ! is_array( $stats ) ) {
			$stats = [];
		}

		return $stats ?: [
			'providers' => [],
			'daily'     => [],
			'monthly'   => [],
			'contexts'  => [],
			'total'     => [
				'input_tokens'  => 0,
				'output_tokens' => 0,
				'cost_usd'      => 0,
				'cost_cny'      => 0,
				'credits'       => 0,
				'requests'      => 0,
			],
		];
	}

	/**
	 * Get per-context / caller plugin usage statistics sorted by request count descending.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_context_stats(): array {
		$stats    = self::get_stats();
		$contexts = isset( $stats['contexts'] ) && is_array( $stats['contexts'] ) ? $stats['contexts'] : [];

		uasort(
			$contexts,
			static function ( $a, $b ): int {
				$req_a = is_array( $a ) ? (int) ( $a['requests'] ?? 0 ) : 0;
				$req_b = is_array( $b ) ? (int) ( $b['requests'] ?? 0 ) : 0;
				return $req_b <=> $req_a;
			}
		);

		return $contexts;
	}

	/**
	 * Get today's usage statistics.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_today_stats(): array {
		$stats = self::get_stats();
		$today = wp_date( 'Y-m-d' );

		return $stats['daily'][ $today ] ?? [
			'input_tokens'  => 0,
			'output_tokens' => 0,
			'cost_usd'      => 0,
			'cost_cny'      => 0,
			'requests'      => 0,
		];
	}

	/**
	 * Get current month's usage statistics.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_month_stats(): array {
		$stats = self::get_stats();
		$month = wp_date( 'Y-m' );

		return $stats['monthly'][ $month ] ?? [
			'input_tokens'  => 0,
			'output_tokens' => 0,
			'cost_usd'      => 0,
			'cost_cny'      => 0,
			'requests'      => 0,
		];
	}

	/**
	 * Get current week's usage statistics (Monday to today).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_week_stats(): array {
		$stats      = self::get_stats();
		$daily      = is_array( $stats['daily'] ?? null ) ? $stats['daily'] : [];
		$week_start = wp_date( 'Y-m-d', (int) strtotime( 'monday this week' ) );
		$today      = wp_date( 'Y-m-d' );

		$result = [
			'input_tokens'  => 0,
			'output_tokens' => 0,
			'cost_usd'      => 0,
			'cost_cny'      => 0,
			'requests'      => 0,
		];

		foreach ( $daily as $date => $day_stats ) {
			if ( $date >= $week_start && $date <= $today && is_array( $day_stats ) ) {
				$result['input_tokens']  += $day_stats['input_tokens'] ?? 0;
				$result['output_tokens'] += $day_stats['output_tokens'] ?? 0;
				$result['cost_usd']      += $day_stats['cost_usd'] ?? 0;
				$result['cost_cny']      += $day_stats['cost_cny'] ?? 0;
				$result['requests']      += $day_stats['requests'] ?? 0;
			}
		}

		return $result;
	}

	/**
	 * Get recent usage history records in reverse chronological order.
	 *
	 * @param int $limit Maximum number of records to return.
	 * @return array<int, mixed>
	 */
	public static function get_history( int $limit = 50 ): array {
		$cache_key = 'wpmind_usage_history';
		$history   = wp_cache_get( $cache_key );

		if ( false === $history ) {
			$history = get_option( self::HISTORY_KEY, [] );
			wp_cache_set( $cache_key, $history, '', 300 );
		}

		if ( ! is_array( $history ) ) {
			$history = [];
		}

		return array_slice( array_reverse( $history ), 0, $limit );
	}

	/**
	 * Get legacy fallback pricing table.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_pricing(): array {
		self::ensure_pricing_loaded();
		return Pricing::DATA;
	}

	/**
	 * Clear all stored usage statistics and history.
	 *
	 * @return void
	 */
	public static function clear_all(): void {
		delete_option( self::OPTION_KEY );
		delete_option( self::HISTORY_KEY );
		wp_cache_delete( 'wpmind_usage_stats' );
		wp_cache_delete( 'wpmind_usage_history' );
	}

	/**
	 * Format a token count into a compact human-readable string.
	 *
	 * @param int $tokens Token count.
	 * @return string
	 */
	public static function format_tokens( int $tokens ): string {
		if ( $tokens >= 1_000_000 ) {
			return round( $tokens / 1_000_000, 2 ) . 'M';
		}
		if ( $tokens >= 1_000 ) {
			return round( $tokens / 1_000, 1 ) . 'K';
		}
		return (string) $tokens;
	}

	/**
	 * Format a monetary cost value with currency symbol.
	 *
	 * @param float  $cost     Monetary cost.
	 * @param string $currency Currency code (USD or CNY).
	 * @return string
	 */
	public static function format_cost( float $cost, string $currency = 'USD' ): string {
		$symbol = 'CNY' === $currency ? '¥' : '$';
		if ( $cost < 0.01 ) {
			return $symbol . number_format( $cost, 4 );
		}
		return $symbol . number_format( $cost, 2 );
	}

	/**
	 * Format combined USD and CNY costs for display.
	 *
	 * @param float $cost_usd Cost in USD.
	 * @param float $cost_cny Cost in CNY.
	 * @return string
	 */
	public static function format_cost_by_currency( float $cost_usd, float $cost_cny ): string {
		$parts = [];
		if ( $cost_usd > 0 ) {
			$parts[] = self::format_cost( $cost_usd, 'USD' );
		}
		if ( $cost_cny > 0 ) {
			$parts[] = self::format_cost( $cost_cny, 'CNY' );
		}
		if ( empty( $parts ) ) {
			$locale = function_exists( 'get_locale' ) ? (string) get_locale() : '';
			return 0 === strpos( $locale, 'zh_' ) ? '¥0.00' : '$0.00';
		}
		return implode( ' / ', $parts );
	}

	/**
	 * Get the display name for a provider ID.
	 *
	 * @param string $provider Provider ID.
	 * @return string
	 */
	public static function get_provider_display_name( string $provider ): string {
		$names = [
			'wenpai_cloud' => '文派心思官方算力',
			'openai'       => 'OpenAI',
			'anthropic'    => 'Anthropic',
			'google'       => 'Google AI',
			'deepseek'     => 'DeepSeek',
			'qwen'         => '千问',
			'zhipu'        => '智谱 AI',
			'moonshot'     => 'Moonshot',
			'doubao'       => '豆包',
			'siliconflow'  => '硅基流动',
			'baidu'        => '百度文心',
			'minimax'      => 'MiniMax',
		];
		return $names[ $provider ] ?? $provider;
	}
}

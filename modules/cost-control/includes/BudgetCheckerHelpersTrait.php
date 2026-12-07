<?php
/**
 * Helper methods for BudgetChecker (fallback model selection, alerts, and display helpers).
 *
 * @package WPMind\Modules\CostControl
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Modules\CostControl;

/**
 * Budget calculation, alert deduplication, and UI helpers for BudgetChecker.
 */
trait BudgetCheckerHelpersTrait {

	/**
	 * Resolve a cheaper fallback model for budget downgrade mode.
	 *
	 * @param string $provider Provider ID.
	 * @param string $context  Call context.
	 * @return string Cheaper model identifier.
	 */
	private function resolve_fallback_model( string $provider, string $context ): string {
		$filtered = (string) apply_filters( 'wpmind_budget_downgrade_model', '', $provider, $context );
		if ( '' !== $filtered ) {
			return $filtered;
		}

		if ( '' !== $provider && class_exists( \WPMind\Provider\Catalog\ModelCatalog::class ) ) {
			$catalog = \WPMind\Provider\Catalog\ModelCatalog::instance();
			$models  = $catalog->for_provider( $provider );
			$best_id = null;
			$best_px = null;
			foreach ( $models as $model_id => $meta ) {
				$pricing = $meta['pricing'] ?? null;
				if ( ! is_array( $pricing ) || ! isset( $pricing['input'], $pricing['output'] ) ) {
					continue;
				}
				$total = (float) $pricing['input'] + (float) $pricing['output'];
				if ( null === $best_px || $total < $best_px ) {
					$best_px = $total;
					$best_id = (string) $model_id;
				}
			}
			if ( null !== $best_id && '' !== $best_id ) {
				return $best_id;
			}
		}

		$fallback_map = [
			'openai'      => 'gpt-4o-mini',
			'anthropic'   => 'claude-3-haiku',
			'google'      => 'gemini-2.0-flash',
			'deepseek'    => 'deepseek-chat',
			'qwen'        => 'qwen-turbo',
			'zhipu'       => 'glm-4-flash',
			'moonshot'    => 'moonshot-v1-8k',
			'doubao'      => 'doubao-pro-4k',
			'siliconflow' => 'deepseek-ai/DeepSeek-V3',
			'baidu'       => 'ernie-3.5',
			'minimax'     => 'abab6.5s-chat',
		];

		return $fallback_map[ $provider ] ?? 'gpt-4o-mini';
	}

	/**
	 * Check a single spend value against a configured limit and warning threshold.
	 *
	 * @param float  $current   Current spend amount.
	 * @param float  $limit     Configured limit amount.
	 * @param int    $threshold Alert percentage threshold.
	 * @param string $key       Limit identifier.
	 * @return array{status:string, current:float, limit:float, percentage:float|int}
	 */
	private function check_limit( float $current, float $limit, int $threshold, string $key ): array {
		unset( $key );
		if ( $limit <= 0 ) {
			return [
				'status'     => self::STATUS_OK,
				'current'    => $current,
				'limit'      => $limit,
				'percentage' => 0,
			];
		}

		$percentage = ( $current / $limit ) * 100;

		if ( $percentage >= 100 ) {
			$status = self::STATUS_EXCEEDED;
		} elseif ( $percentage >= $threshold ) {
			$status = self::STATUS_WARNING;
		} else {
			$status = self::STATUS_OK;
		}

		return [
			'status'     => $status,
			'current'    => $current,
			'limit'      => $limit,
			'percentage' => round( $percentage, 1 ),
		];
	}

	/**
	 * Merge two budget status strings, returning the more severe status.
	 *
	 * @param string $current_status Existing status.
	 * @param string $candidate      Candidate status.
	 * @return string
	 */
	private function merge_status( string $current_status, string $candidate ): string {
		$priority = [
			self::STATUS_OK       => 0,
			self::STATUS_WARNING  => 1,
			self::STATUS_EXCEEDED => 2,
		];

		return ( $priority[ $candidate ] ?? 0 ) > ( $priority[ $current_status ] ?? 0 ) ? $candidate : $current_status;
	}

	/**
	 * Compute today's total spend for a single provider from usage history.
	 *
	 * @param string $provider Provider ID.
	 * @return float
	 */
	private function get_provider_today_cost( string $provider ): float {
		$history     = UsageTracker::get_history( 1000 );
		$today       = wp_date( 'Y-m-d' );
		$today_start = (int) strtotime( $today );
		$cost        = 0.0;

		foreach ( $history as $record ) {
			if ( ( $record['provider'] ?? '' ) !== $provider ) {
				continue;
			}
			if ( (int) ( $record['timestamp'] ?? 0 ) >= $today_start ) {
				$cost += (float) ( $record['cost'] ?? 0.0 );
			}
		}

		return $cost;
	}

	/**
	 * Compute current month's total spend for a single provider from usage history.
	 *
	 * @param string $provider Provider ID.
	 * @return float
	 */
	private function get_provider_month_cost( string $provider ): float {
		$history     = UsageTracker::get_history( 1000 );
		$month_start = (int) strtotime( wp_date( 'Y-m' ) . '-01' );
		$cost        = 0.0;

		foreach ( $history as $record ) {
			if ( ( $record['provider'] ?? '' ) !== $provider ) {
				continue;
			}
			if ( (int) ( $record['timestamp'] ?? 0 ) >= $month_start ) {
				$cost += (float) ( $record['cost'] ?? 0.0 );
			}
		}

		return $cost;
	}

	/**
	 * Check whether a daily deduplicated budget alert should be emitted.
	 *
	 * @param string $alert_key Alert key slug.
	 * @return bool
	 */
	public function should_send_alert( string $alert_key ): bool {
		$sent = get_transient( self::ALERT_TRANSIENT_KEY );
		if ( ! is_array( $sent ) ) {
			$sent = [];
		}

		$today = wp_date( 'Y-m-d' );
		$key   = "{$alert_key}_{$today}";

		return ! isset( $sent[ $key ] );
	}

	/**
	 * Record that a budget alert has been emitted for today.
	 *
	 * @param string $alert_key Alert key slug.
	 * @return void
	 */
	public function mark_alert_sent( string $alert_key ): void {
		$sent = get_transient( self::ALERT_TRANSIENT_KEY );
		if ( ! is_array( $sent ) ) {
			$sent = [];
		}

		$today        = wp_date( 'Y-m-d' );
		$key          = "{$alert_key}_{$today}";
		$sent[ $key ] = time();

		$yesterday = wp_date( 'Y-m-d', (int) strtotime( '-1 day' ) );
		foreach ( array_keys( $sent ) as $stored_key ) {
			$stored_str = (string) $stored_key;
			if ( ! str_contains( $stored_str, $today ) && ! str_contains( $stored_str, $yesterday ) ) {
				unset( $sent[ $stored_key ] );
			}
		}

		$ttl = defined( 'DAY_IN_SECONDS' ) ? (int) constant( 'DAY_IN_SECONDS' ) * 2 : 172800;
		set_transient( self::ALERT_TRANSIENT_KEY, $sent, $ttl );
	}

	/**
	 * Get localized human-readable label for a budget status code.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	public static function get_status_label( string $status ): string {
		$labels = [
			self::STATUS_OK       => __( '正常', 'wpmind' ),
			self::STATUS_WARNING  => __( '接近限额', 'wpmind' ),
			self::STATUS_EXCEEDED => __( '已超限', 'wpmind' ),
		];
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Get CSS class name for a budget status code.
	 *
	 * @param string $status Status code.
	 * @return string
	 */
	public static function get_status_class( string $status ): string {
		$classes = [
			self::STATUS_OK       => 'wpmind-budget-ok',
			self::STATUS_WARNING  => 'wpmind-budget-warning',
			self::STATUS_EXCEEDED => 'wpmind-budget-exceeded',
		];
		return $classes[ $status ] ?? '';
	}
}

<?php
/**
 * AI Crawler Tracker
 *
 * Tracks AI crawler access to Markdown feeds for analytics.
 *
 * @package WPMind\Modules\Geo
 * @since 3.0.0
 */

declare(strict_types=1);

namespace WPMind\Modules\Geo;

/**
 * Class CrawlerTracker
 *
 * Identifies and tracks AI crawler access patterns.
 */
class CrawlerTracker {

	/**
	 * Known AI crawler user agents.
	 *
	 * @var array
	 */
	private const AI_CRAWLERS = array(
		'GPTBot'             => 'OpenAI',
		'ChatGPT-User'       => 'OpenAI',
		'Google-Extended'    => 'Google AI',
		'Googlebot'          => 'Google',
		'Bingbot'            => 'Microsoft',
		'ClaudeBot'          => 'Anthropic',
		'Claude-Web'         => 'Anthropic',
		'PerplexityBot'      => 'Perplexity',
		'Bytespider'         => 'ByteDance',
		'CCBot'              => 'Common Crawl',
		'anthropic-ai'       => 'Anthropic',
		'cohere-ai'          => 'Cohere',
		'Applebot'           => 'Apple',
		'FacebookBot'        => 'Meta',
		'Meta-ExternalAgent' => 'Meta',
		'Amazonbot'          => 'Amazon',
		'Baiduspider'        => '百度',
		'Sogou web spider'   => '搜狗',
		'360Spider'          => '360',
		'YisouSpider'        => '神马搜索',
		'DuckAssistBot'      => 'DuckDuckGo',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( ! get_option( 'wpmind_crawler_tracking', true ) ) {
			return;
		}

		// Track markdown feed, llms.txt, and ai-sitemap.xml access.
		add_action( 'wpmind_markdown_feed_accessed', array( $this, 'track_access' ) );
		add_action( 'wpmind_llms_txt_accessed', array( $this, 'track_access' ) );
		add_action( 'wpmind_ai_sitemap_accessed', array( $this, 'track_access' ) );

		// Hook into feed rendering.
		add_action( 'do_feed_markdown', array( $this, 'on_feed_access' ), 1 );
	}

	/**
	 * Called when markdown feed is accessed.
	 */
	public function on_feed_access(): void {
		$this->track_access();
	}

	/**
	 * Track crawler access (with transient throttle before option writes).
	 */
	public function track_access(): void {
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		$crawler_info = $this->identify_crawler( $user_agent );

		if ( ! $crawler_info ) {
			return;
		}

		$throttle_seconds = (int) apply_filters( 'wpmind_crawler_track_throttle_seconds', 60 );
		if ( $throttle_seconds > 0 ) {
			$uri          = isset( $_SERVER['REQUEST_URI'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
				: '';
			$throttle_key = 'wpmind_crawler_hit_' . md5( $crawler_info['pattern'] . '|' . $uri . '|' . $this->get_client_ip() );
			if ( false !== get_transient( $throttle_key ) ) {
				return;
			}
			set_transient( $throttle_key, 1, $throttle_seconds );
		}

		// Log the access.
		$this->log_access( $crawler_info, $user_agent );

		// Update statistics.
		$this->update_stats( $crawler_info );
	}

	/**
	 * Identify crawler from user agent.
	 *
	 * @param string $user_agent The user agent string.
	 * @return array|null Crawler info or null if not identified.
	 */
	public function identify_crawler( string $user_agent ): ?array {
		foreach ( self::AI_CRAWLERS as $pattern => $company ) {
			if ( false !== stripos( $user_agent, $pattern ) ) {
				return array(
					'pattern' => $pattern,
					'company' => $company,
					'is_ai'   => $this->is_ai_crawler( $pattern ),
				);
			}
		}

		return null;
	}

	/**
	 * Check if crawler is specifically an AI crawler.
	 *
	 * @param string $pattern The crawler pattern.
	 * @return bool True if AI crawler.
	 */
	private function is_ai_crawler( string $pattern ): bool {
		$ai_specific = array(
			'GPTBot',
			'ChatGPT-User',
			'Google-Extended',
			'ClaudeBot',
			'Claude-Web',
			'PerplexityBot',
			'anthropic-ai',
			'cohere-ai',
			'Bytespider',
			'DuckAssistBot',
		);

		return in_array( $pattern, $ai_specific, true );
	}

	/**
	 * Log crawler access.
	 *
	 * @param array  $crawler_info Crawler information.
	 * @param string $user_agent   Full user agent string.
	 */
	private function log_access( array $crawler_info, string $user_agent ): void {
		$log_entry = array(
			'timestamp'  => current_time( 'mysql' ),
			'crawler'    => $crawler_info['pattern'],
			'company'    => $crawler_info['company'],
			'is_ai'      => $crawler_info['is_ai'],
			'user_agent' => $user_agent,
			'url'        => isset( $_SERVER['REQUEST_URI'] )
				? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
				: '',
			'ip'         => $this->get_client_ip(),
		);

		// Get existing logs.
		$logs   = get_option( 'wpmind_crawler_logs', array() );
		$logs[] = $log_entry;

		// Keep only last 1000 entries.
		if ( count( $logs ) > 1000 ) {
			$logs = array_slice( $logs, -1000 );
		}

		update_option( 'wpmind_crawler_logs', $logs, false );
	}

	/**
	 * Update crawler statistics.
	 *
	 * @param array $crawler_info Crawler information.
	 */
	private function update_stats( array $crawler_info ): void {
		$stats = get_option( 'wpmind_crawler_stats', array() );

		$key = $crawler_info['pattern'];

		if ( ! isset( $stats[ $key ] ) ) {
			$stats[ $key ] = array(
				'company'    => $crawler_info['company'],
				'is_ai'      => $crawler_info['is_ai'],
				'total_hits' => 0,
				'first_seen' => current_time( 'mysql' ),
				'last_seen'  => current_time( 'mysql' ),
				'daily_hits' => array(),
			);
		}

		++$stats[ $key ]['total_hits'];
		$stats[ $key ]['last_seen'] = current_time( 'mysql' );

		// Track daily hits.
		$today = current_time( 'Y-m-d' );
		if ( ! isset( $stats[ $key ]['daily_hits'][ $today ] ) ) {
			$stats[ $key ]['daily_hits'][ $today ] = 0;
		}
		++$stats[ $key ]['daily_hits'][ $today ];

		// Keep only last 30 days.
		$stats[ $key ]['daily_hits'] = array_slice(
			$stats[ $key ]['daily_hits'],
			-30,
			30,
			true
		);

		update_option( 'wpmind_crawler_stats', $stats, false );
	}

	/**
	 * Get client IP address.
	 *
	 * Never blindly trusts proxy headers unless REMOTE_ADDR matches a configured
	 * trusted proxy via the `wpmind_crawler_trusted_proxies` filter.
	 *
	 * @return string Client IP.
	 */
	private function get_client_ip(): string {
		$headers = array(
			'REMOTE_ADDR'           => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'HTTP_CF_CONNECTING_IP' => isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : '',
			'HTTP_X_FORWARDED_FOR'  => isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '',
			'HTTP_X_REAL_IP'        => isset( $_SERVER['HTTP_X_REAL_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) : '',
		);

		return self::resolve_client_ip( $headers );
	}

	/**
	 * Resolve client IP from sanitized request headers with trusted-proxy validation.
	 *
	 * @param array<string, string>  $headers         Sanitized server header map.
	 * @param array<int, mixed>|null $trusted_proxies Optional explicit trusted proxy IPs or CIDRs.
	 * @return string Validated IP address or 'unknown'.
	 */
	public static function resolve_client_ip( array $headers, ?array $trusted_proxies = null ): string {
		$remote_addr  = trim( (string) ( $headers['REMOTE_ADDR'] ?? '' ) );
		$valid_remote = ( '' !== $remote_addr && false !== filter_var( $remote_addr, FILTER_VALIDATE_IP ) )
			? $remote_addr
			: '';

		if ( null === $trusted_proxies ) {
			$filtered        = apply_filters( 'wpmind_crawler_trusted_proxies', array() );
			$trusted_proxies = is_array( $filtered ) ? $filtered : array();
		}

		if ( '' !== $valid_remote && self::is_trusted_proxy( $valid_remote, $trusted_proxies ) ) {
			$cf_ip = trim( (string) ( $headers['HTTP_CF_CONNECTING_IP'] ?? '' ) );
			if ( '' !== $cf_ip && false !== filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
				return $cf_ip;
			}

			$xff_raw = trim( (string) ( $headers['HTTP_X_FORWARDED_FOR'] ?? '' ) );
			if ( '' !== $xff_raw ) {
				$valid_chain = array();
				foreach ( explode( ',', $xff_raw ) as $part ) {
					$candidate = trim( $part );
					if ( '' !== $candidate && false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
						$valid_chain[] = $candidate;
					}
				}
				// Walk right-to-left to pick the first client IP outside trusted proxies.
				for ( $i = count( $valid_chain ) - 1; $i >= 0; --$i ) {
					if ( ! self::is_trusted_proxy( $valid_chain[ $i ], $trusted_proxies ) ) {
						return $valid_chain[ $i ];
					}
				}
				if ( ! empty( $valid_chain ) ) {
					return $valid_chain[0];
				}
			}

			$real_ip = trim( (string) ( $headers['HTTP_X_REAL_IP'] ?? '' ) );
			if ( '' !== $real_ip && false !== filter_var( $real_ip, FILTER_VALIDATE_IP ) ) {
				return $real_ip;
			}
		}

		return '' !== $valid_remote ? $valid_remote : 'unknown';
	}

	/**
	 * Check whether an IP matches any exact IP or CIDR range in the trusted proxy list.
	 *
	 * @param string            $ip              Validated IP address.
	 * @param array<int, mixed> $trusted_proxies Trusted proxy IPs or CIDRs.
	 * @return bool
	 */
	private static function is_trusted_proxy( string $ip, array $trusted_proxies ): bool {
		foreach ( $trusted_proxies as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false === strpos( $entry, '/' ) ) {
				if ( $ip === $entry ) {
					return true;
				}
				continue;
			}
			if ( self::ip_in_cidr( $ip, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check whether an IPv4/IPv6 address belongs to a CIDR range.
	 *
	 * @param string $ip   Validated IP address.
	 * @param string $cidr CIDR string (e.g. 10.0.0.0/8 or 2001:db8::/32).
	 * @return bool
	 */
	private static function ip_in_cidr( string $ip, string $cidr ): bool {
		$parts = explode( '/', $cidr, 2 );
		if ( 2 !== count( $parts ) || ! is_numeric( $parts[1] ) ) {
			return false;
		}
		$subnet = trim( $parts[0] );
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) || false === filter_var( $subnet, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$ip_bin     = inet_pton( $ip );
		$subnet_bin = inet_pton( $subnet );
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}
		$max_bits = strlen( $ip_bin ) * 8;
		$prefix   = (int) $parts[1];
		if ( $prefix < 0 || $prefix > $max_bits ) {
			return false;
		}
		$full_bytes = intdiv( $prefix, 8 );
		$rem_bits   = $prefix % 8;
		if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
			return false;
		}
		if ( $rem_bits > 0 ) {
			$mask = ( 0xFF << ( 8 - $rem_bits ) ) & 0xFF;
			if ( ( ord( $ip_bin[ $full_bytes ] ) & $mask ) !== ( ord( $subnet_bin[ $full_bytes ] ) & $mask ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Get crawler statistics.
	 *
	 * @return array Crawler statistics.
	 */
	public function get_stats(): array {
		return get_option( 'wpmind_crawler_stats', array() );
	}

	/**
	 * Get recent crawler logs.
	 *
	 * @param int $limit Number of logs to return.
	 * @return array Recent logs.
	 */
	public function get_recent_logs( int $limit = 100 ): array {
		$logs = get_option( 'wpmind_crawler_logs', array() );
		return array_slice( $logs, -$limit );
	}

	/**
	 * Get AI crawler summary.
	 *
	 * @return array Summary of AI crawler activity.
	 */
	public function get_ai_summary(): array {
		$stats   = $this->get_stats();
		$summary = array(
			'total_ai_hits'     => 0,
			'total_search_hits' => 0,
			'ai_crawlers'       => array(),
			'search_crawlers'   => array(),
		);

		foreach ( $stats as $crawler => $data ) {
			if ( $data['is_ai'] ) {
				$summary['total_ai_hits']          += $data['total_hits'];
				$summary['ai_crawlers'][ $crawler ] = $data['total_hits'];
			} else {
				$summary['total_search_hits']          += $data['total_hits'];
				$summary['search_crawlers'][ $crawler ] = $data['total_hits'];
			}
		}

		// Sort by hits.
		arsort( $summary['ai_crawlers'] );
		arsort( $summary['search_crawlers'] );

		return $summary;
	}
}

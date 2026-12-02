<?php
/**
 * 统一出站 HTTP 安全封装（SSRF / 云元数据地址守卫）。
 *
 * @package WPMind\Provider
 * @since   0.13.0
 */

declare(strict_types=1);

namespace WPMind\Provider;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Outbound HTTP helper that enforces scheme & metadata/link-local SSRF guards.
 */
final class SafeHttpClient {

	/**
	 * Built-in local inference provider IDs permitted to reach loopback hosts.
	 *
	 * @var list<string>
	 */
	private const LOCAL_PROVIDER_IDS = array( 'ollama', 'lmstudio', 'local', 'vllm' );

	/**
	 * Loopback hostnames / literals.
	 *
	 * @var list<string>
	 */
	private const LOOPBACK_HOSTS = array( 'localhost', '127.0.0.1', '::1', '::ffff:127.0.0.1' );

	/**
	 * Hard-blocked metadata hostnames.
	 *
	 * @var list<string>
	 */
	private const BLOCKED_HOSTS = array(
		'metadata.google.internal',
		'metadata.goog',
		'169.254.169.254',
		'100.100.100.200',
		'0.0.0.0',
		'::',
		'::ffff:0.0.0.0',
	);

	/**
	 * Validate an outbound provider URL before dispatching HTTP.
	 *
	 * @param string      $url      Target URL.
	 * @param string|null $provider Optional provider identifier.
	 * @return true|WP_Error
	 */
	public static function validate_url( string $url, ?string $provider = null ) {
		$trimmed = trim( $url );
		if ( '' === $trimmed ) {
			return new WP_Error( 'wpmind_unsafe_url', 'Empty outbound URL is not allowed.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone fallback when WP is not loaded.
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $trimmed ) : parse_url( $trimmed );
		if ( ! is_array( $parts ) ) {
			return new WP_Error( 'wpmind_unsafe_url', 'Malformed outbound URL.' );
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return new WP_Error(
				'wpmind_unsafe_url_scheme',
				sprintf( 'Outbound URL scheme "%s" is not allowed.', $scheme )
			);
		}

		$host = self::normalize_host( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return new WP_Error( 'wpmind_unsafe_url_host', 'Outbound URL must include a valid host.' );
		}

		if ( self::is_hard_blocked_host( $host ) ) {
			return new WP_Error(
				'wpmind_unsafe_url_blocked',
				'Outbound requests to link-local, metadata, or unspecified addresses are blocked.'
			);
		}

		if ( self::is_loopback_host( $host ) && ! self::is_local_host_allowed( $host, $provider ) ) {
			return new WP_Error(
				'wpmind_unsafe_url_loopback',
				'Loopback provider requests are disabled unless explicitly allowed.'
			);
		}

		return true;
	}

	/**
	 * Execute a guarded HTTP request.
	 *
	 * @param string               $url             Target URL.
	 * @param array<string, mixed> $args            WordPress HTTP args.
	 * @param string|null          $provider        Optional provider ID.
	 * @param callable|null        $safe_transport  Optional test stub for wp_safe_remote_request.
	 * @param callable|null        $local_transport Optional test stub for loopback wp_remote_request.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function request(
		string $url,
		array $args = array(),
		?string $provider = null,
		?callable $safe_transport = null,
		?callable $local_transport = null
	) {
		$check = self::validate_url( $url, $provider );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone fallback when WP is not loaded.
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( trim( $url ) ) : parse_url( trim( $url ) );
		$host  = is_array( $parts ) ? self::normalize_host( (string) ( $parts['host'] ?? '' ) ) : '';

		if ( self::is_loopback_host( $host ) ) {
			if ( null !== $local_transport ) {
				return $local_transport( $url, $args );
			}
			return wp_remote_request( $url, $args );
		}

		if ( null !== $safe_transport ) {
			return $safe_transport( $url, $args );
		}

		return function_exists( 'wp_safe_remote_request' )
			? wp_safe_remote_request( $url, $args )
			: wp_remote_request( $url, $args );
	}

	/**
	 * Execute a guarded HTTP GET request.
	 *
	 * @param string               $url             Target URL.
	 * @param array<string, mixed> $args            WordPress HTTP args.
	 * @param string|null          $provider        Optional provider ID.
	 * @param callable|null        $safe_transport  Optional test stub for wp_safe_remote_get.
	 * @param callable|null        $local_transport Optional test stub for loopback wp_remote_get.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get(
		string $url,
		array $args = array(),
		?string $provider = null,
		?callable $safe_transport = null,
		?callable $local_transport = null
	) {
		$args['method'] = 'GET';
		return self::request( $url, $args, $provider, $safe_transport, $local_transport );
	}

	/**
	 * Normalize host string (lowercase, strip IPv6 brackets and trailing dot).
	 *
	 * @param string $host Raw host.
	 * @return string
	 */
	private static function normalize_host( string $host ): string {
		$host = strtolower( trim( $host ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}
		return rtrim( $host, '.' );
	}

	/**
	 * Whether host is a loopback address or localhost.
	 *
	 * @param string $host Normalized host.
	 * @return bool
	 */
	public static function is_loopback_host( string $host ): bool {
		if ( in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
			return true;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return str_starts_with( $host, '127.' );
		}
		return false;
	}

	/**
	 * Whether loopback access is explicitly allowed for this host / provider.
	 *
	 * @param string      $host     Normalized host.
	 * @param string|null $provider Provider ID.
	 * @return bool
	 */
	private static function is_local_host_allowed( string $host, ?string $provider = null ): bool {
		$provider_id = strtolower( trim( (string) $provider ) );
		$allowed     = '' !== $provider_id && in_array( $provider_id, self::LOCAL_PROVIDER_IDS, true );
		if ( function_exists( 'apply_filters' ) ) {
			$allowed = (bool) apply_filters( 'wpmind_allow_local_provider_hosts', $allowed, $host, $provider );
		}
		return $allowed;
	}

	/**
	 * Hard-reject cloud metadata, link-local, and unspecified IP ranges.
	 *
	 * Covers: 169.254.0.0/16, fe80::/10, ::ffff:169.254.0.0/112, 0.0.0.0, ::, 100.100.100.200.
	 *
	 * @param string $host Normalized host.
	 * @return bool
	 */
	public static function is_hard_blocked_host( string $host ): bool {
		if ( in_array( $host, self::BLOCKED_HOSTS, true ) ) {
			return true;
		}

		// IPv4 checks: 169.254.0.0/16 and 0.0.0.0/8.
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return str_starts_with( $host, '169.254.' ) || str_starts_with( $host, '0.' );
		}

		// IPv6 checks: fe80::/10, ::, and IPv4-mapped ::ffff:169.254.0.0/112 / ::ffff:0.0.0.0/104.
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $host );
			if ( is_string( $bin ) && 16 === strlen( $bin ) ) {
				// Unspecified :: address.
				if ( str_repeat( "\x00", 16 ) === $bin ) {
					return true;
				}
				// Link-local fe80::/10 (first 10 bits = 1111111010 -> byte0=0xfe, byte1&0xc0=0x80).
				$b0 = ord( $bin[0] );
				$b1 = ord( $bin[1] );
				if ( 0xfe === $b0 && 0x80 === ( $b1 & 0xc0 ) ) {
					return true;
				}
				// IPv4-mapped ::ffff:a.b.c.d (first 10 bytes 0x00, bytes 10-11 0xff).
				if ( str_repeat( "\x00", 10 ) . "\xff\xff" === substr( $bin, 0, 12 ) ) {
					$v4_b0 = ord( $bin[12] );
					$v4_b1 = ord( $bin[13] );
					if ( ( 169 === $v4_b0 && 254 === $v4_b1 ) || 0 === $v4_b0 ) {
						return true;
					}
					if ( 100 === $v4_b0 && 100 === $v4_b1 && 100 === ord( $bin[14] ) && 200 === ord( $bin[15] ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}
}

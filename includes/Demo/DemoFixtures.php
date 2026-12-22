<?php
/**
 * Standard Demo-Data Fixture Pack engine for WPMind (DEMO-STD-2026-21).
 *
 * Provides idempotent seed/reset/status lifecycle across 4 standard states
 * (empty, demo, error, multisite), production refusal unless --allow-prod,
 * exact snapshot backup/restore with zero _wpmind_demo_* residue, and zero PII.
 *
 * @package WPMind\Demo
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Demo;

use WP_Error;
use WPMind\Multisite\MultisiteStore;
use WPMind\Multisite\NetworkPool;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages deterministic zero-PII demo states for tutorials, QA, and Tushuo captures.
 */
final class DemoFixtures {

	public const BACKUP_OPTION = '_wpmind_demo_backup';
	public const STATE_OPTION  = '_wpmind_demo_state';
	public const META_OPTION   = '_wpmind_demo_meta';
	public const VALID_STATES  = [ 'empty', 'demo', 'error', 'multisite' ];
	private const MISSING_MARK = '__wpmind_demo_missing__';

	/**
	 * Detect current WordPress environment type safely.
	 *
	 * @return string
	 */
	public static function environment_type(): string {
		if ( function_exists( 'wp_get_environment_type' ) ) {
			return strtolower( trim( (string) wp_get_environment_type() ) );
		}
		if ( defined( 'WP_ENVIRONMENT_TYPE' ) ) {
			return strtolower( trim( (string) constant( 'WP_ENVIRONMENT_TYPE' ) ) );
		}
		return 'production';
	}

	/**
	 * Whether the current runtime is a production site.
	 *
	 * @return bool
	 */
	public static function is_production_environment(): bool {
		return 'production' === self::environment_type();
	}

	/**
	 * Seed one of the four deterministic zero-PII fixture states.
	 *
	 * @param string $state      State name: empty|demo|error|multisite.
	 * @param bool   $allow_prod Must be true when running in production.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function seed( string $state = 'demo', bool $allow_prod = false ) {
		if ( self::is_production_environment() && ! $allow_prod ) {
			return new WP_Error(
				'wpmind_demo_prod_refused',
				__( '生产环境默认禁止写入演示数据；如确需演练请显式传入 --allow-prod。', 'wpmind' )
			);
		}

		$clean_state = strtolower( trim( $state ) );
		if ( ! in_array( $clean_state, self::VALID_STATES, true ) ) {
			return new WP_Error(
				'wpmind_demo_invalid_state',
				sprintf(
					/* translators: %s: valid states list */
					__( '不支持的演示状态，可选值：%s。', 'wpmind' ),
					implode( ', ', self::VALID_STATES )
				)
			);
		}

		self::ensure_backup_snapshot( 'multisite' === $clean_state );

		$fixture   = DemoCatalog::fixture_for_state( $clean_state );
		$site_opts = isset( $fixture['site'] ) && is_array( $fixture['site'] ) ? $fixture['site'] : [];
		foreach ( $site_opts as $key => $val ) {
			update_option( (string) $key, $val, false );
		}

		if ( 'multisite' === $clean_state ) {
			self::apply_multisite_fixture( $fixture );
		}

		$meta              = isset( $fixture['meta'] ) && is_array( $fixture['meta'] ) ? $fixture['meta'] : [];
		$meta['active']    = true;
		$meta['state']     = $clean_state;
		$meta['seeded_at'] = gmdate( 'c' );

		update_option( self::STATE_OPTION, $clean_state, false );
		update_option( self::META_OPTION, $meta, false );
		self::flush_runtime_cache();

		return self::status();
	}

	/**
	 * Restore exact pre-demo options and remove every _wpmind_demo_* key cleanly.
	 *
	 * @param bool $allow_prod Must be true when running in production.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function reset( bool $allow_prod = false ) {
		if ( self::is_production_environment() && ! $allow_prod ) {
			return new WP_Error(
				'wpmind_demo_prod_refused',
				__( '生产环境默认禁止重置演示数据；如确需操作请显式传入 --allow-prod。', 'wpmind' )
			);
		}

		$backup = get_option( self::BACKUP_OPTION, self::MISSING_MARK );
		if ( is_array( $backup ) ) {
			if ( isset( $backup['site'] ) && is_array( $backup['site'] ) ) {
				self::restore_option_map( $backup['site'], false );
			}
			if ( isset( $backup['network'] ) && is_array( $backup['network'] ) ) {
				self::restore_option_map( $backup['network'], true );
			}
			if ( isset( $backup['blog_2'] ) && is_array( $backup['blog_2'] ) && self::has_blog( 2 ) ) {
				switch_to_blog( 2 );
				try {
					self::restore_option_map( $backup['blog_2'], false );
				} finally {
					restore_current_blog();
				}
			}
		}

		delete_option( self::BACKUP_OPTION );
		delete_option( self::STATE_OPTION );
		delete_option( self::META_OPTION );
		self::flush_runtime_cache();

		return self::status();
	}

	/**
	 * Inspect current demo fixture state without mutating options.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$state     = get_option( self::STATE_OPTION, '' );
		$backup    = get_option( self::BACKUP_OPTION, self::MISSING_MARK );
		$meta      = get_option( self::META_OPTION, [] );
		$meta      = is_array( $meta ) ? $meta : [];
		$state_str = is_string( $state ) ? trim( $state ) : '';
		return [
			'active'       => '' !== $state_str,
			'state'        => '' !== $state_str ? $state_str : 'none',
			'has_backup'   => is_array( $backup ),
			'environment'  => self::environment_type(),
			'is_multisite' => NetworkPool::is_multisite_enabled(),
			'seeded_at'    => isset( $meta['seeded_at'] ) && is_string( $meta['seeded_at'] ) ? $meta['seeded_at'] : '',
			'notice_level' => isset( $meta['notice_level'] ) && is_string( $meta['notice_level'] ) ? $meta['notice_level'] : '',
			'notice_text'  => isset( $meta['notice_text'] ) && is_string( $meta['notice_text'] ) ? $meta['notice_text'] : '',
		];
	}

	/**
	 * Return active demo notice banner payload when present (e.g. error state).
	 *
	 * @return array{level: string, text: string}|null
	 */
	public static function active_notice(): ?array {
		$meta = function_exists( 'get_option' ) ? get_option( self::META_OPTION, false ) : false;
		if ( ! is_array( $meta ) || empty( $meta['notice_text'] ) ) {
			return null;
		}
		return [
			'level' => ! empty( $meta['notice_level'] ) ? (string) $meta['notice_level'] : 'warn',
			'text'  => (string) $meta['notice_text'],
		];
	}

	/**
	 * Capture initial pre-demo snapshot once without ever overwriting an existing backup.
	 *
	 * @param bool $include_network Whether to also capture network and blog 2 options.
	 * @return void
	 */
	private static function ensure_backup_snapshot( bool $include_network ): void {
		if ( is_array( get_option( self::BACKUP_OPTION, self::MISSING_MARK ) ) ) {
			return;
		}
		$snapshot = [
			'captured_at' => gmdate( 'c' ),
			'site'        => self::capture_option_map( DemoCatalog::tracked_site_options(), false ),
		];
		if ( ( NetworkPool::is_multisite_enabled() || $include_network ) && function_exists( 'get_site_option' ) ) {
			$snapshot['network'] = self::capture_option_map( DemoCatalog::tracked_network_options(), true );
		}
		if ( self::has_blog( 2 ) ) {
			switch_to_blog( 2 );
			try {
				$snapshot['blog_2'] = self::capture_option_map( DemoCatalog::tracked_site_options(), false );
			} finally {
				restore_current_blog();
			}
		}
		update_option( self::BACKUP_OPTION, $snapshot, false );
	}

	/**
	 * Capture existence and exact values for a list of options.
	 *
	 * @param string[] $keys       Option keys.
	 * @param bool     $is_network Whether to read site_option.
	 * @return array<string, array{exists: bool, value: mixed}>
	 */
	private static function capture_option_map( array $keys, bool $is_network ): array {
		$map = [];
		foreach ( $keys as $key ) {
			$val         = $is_network ? get_site_option( $key, self::MISSING_MARK ) : get_option( $key, self::MISSING_MARK );
			$exists      = self::MISSING_MARK !== $val;
			$map[ $key ] = [
				'exists' => $exists,
				'value'  => $exists ? $val : null,
			];
		}
		return $map;
	}

	/**
	 * Restore option map exactly, deleting keys that did not exist before seeding.
	 *
	 * @param array<string, array{exists: bool, value: mixed}> $map        Snapshot map.
	 * @param bool                                             $is_network Whether to restore site_option.
	 * @return void
	 */
	private static function restore_option_map( array $map, bool $is_network ): void {
		foreach ( $map as $key => $entry ) {
			if ( ! empty( $entry['exists'] ) ) {
				if ( $is_network && function_exists( 'update_site_option' ) ) {
					update_site_option( $key, $entry['value'] );
				} else {
					update_option( $key, $entry['value'], false );
				}
			} elseif ( $is_network && function_exists( 'delete_site_option' ) ) {
				delete_site_option( $key );
			} else {
				delete_option( $key );
			}
		}
	}

	/**
	 * Apply network defaults, locked fields, and blog 2 override for multisite fixture state.
	 *
	 * @param array<string, mixed> $fixture Fixture definition.
	 * @return void
	 */
	private static function apply_multisite_fixture( array $fixture ): void {
		if ( function_exists( 'update_site_option' ) ) {
			if ( isset( $fixture['network_policy'] ) && is_array( $fixture['network_policy'] ) ) {
				update_site_option( NetworkPool::POLICY_OPTION, $fixture['network_policy'] );
			}
			update_site_option( 'wenpai_core_hide_subsite_menu_wpmind', false );
			$net_vals                    = isset( $fixture['network'] ) && is_array( $fixture['network'] ) ? $fixture['network'] : [];
			$locked                      = isset( $fixture['locked'] ) && is_array( $fixture['locked'] ) ? $fixture['locked'] : [];
			$net_vals['_network_locked'] = $locked;
			update_site_option( MultisiteStore::STORE_OPTION, $net_vals );
		}
		$override = isset( $fixture['blog_2_override'] ) && is_array( $fixture['blog_2_override'] ) ? $fixture['blog_2_override'] : [];
		if ( self::has_blog( 2 ) ) {
			switch_to_blog( 2 );
			try {
				foreach ( $override as $k => $v ) {
					update_option( (string) $k, $v, false );
				}
				update_option( MultisiteStore::STORE_OPTION, $override, false );
			} finally {
				restore_current_blog();
			}
			return;
		}
		update_option( MultisiteStore::STORE_OPTION, $override, false );
	}

	/**
	 * Clear object cache entries for usage stats so seeded/restored values appear immediately.
	 *
	 * @return void
	 */
	private static function flush_runtime_cache(): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'wpmind_usage_stats' );
		}
	}

	/**
	 * Check whether a target multisite blog ID exists and can be switched to.
	 *
	 * @param int $blog_id Target blog ID.
	 * @return bool
	 */
	private static function has_blog( int $blog_id ): bool {
		return NetworkPool::is_multisite_enabled()
			&& function_exists( 'get_site' )
			&& function_exists( 'switch_to_blog' )
			&& function_exists( 'restore_current_blog' )
			&& (bool) get_site( $blog_id );
	}
}

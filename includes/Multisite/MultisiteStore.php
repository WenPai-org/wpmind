<?php
/**
 * Multisite M1 option store, lock enforcement, menu visibility, and site cleanup.
 *
 * Bridges WenPai\PluginCore\Storage\MultisiteOptionStore (v0.2.0) with WPMind
 * single-site and multisite options under MODE_NETWORK_DEFAULT_SITE_OVERRIDE.
 *
 * @package WPMind\Multisite
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

use WPMind\Core\EcoServices;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages M1 multisite defaults, field locks, subsite menu visibility, and cleanup.
 */
final class MultisiteStore {

	/**
	 * Option name used by MultisiteOptionStore for network/site M1 storage.
	 */
	public const STORE_OPTION = 'wpmind_ms_store';

	/**
	 * Key provider, routing, cache, and quota fields lockable at Network Admin.
	 *
	 * @var list<string>
	 */
	public const LOCKABLE_KEYS = [
		'wpmind_default_provider',
		'wpmind_request_timeout',
		'wpmind_routing_strategy',
		'wpmind_cloud_mode',
		'wpmind_exact_cache_enabled',
		'wpmind_exact_cache_default_ttl',
		'wpmind_budget_enforcement_mode',
		'wpmind_budget_monthly_limit_cny',
		'wpmind_budget_monthly_limit_usd',
	];

	/**
	 * Cached MultisiteOptionStore instance.
	 *
	 * @var \WenPai\PluginCore\Storage\MultisiteOptionStore|null
	 */
	private static ?\WenPai\PluginCore\Storage\MultisiteOptionStore $store = null;

	/**
	 * Whether wp_delete_site cleanup hook has been wired.
	 *
	 * @var bool
	 */
	private static bool $cleanup_registered = false;

	/**
	 * Canonical default values for M1-governed WPMind options.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'wpmind_default_provider'         => '',
			'wpmind_request_timeout'          => 60,
			'wpmind_routing_strategy'         => 'balanced',
			'wpmind_cloud_mode'               => 'primary',
			'wpmind_exact_cache_enabled'      => '1',
			'wpmind_exact_cache_default_ttl'  => 900,
			'wpmind_budget_enforcement_mode'  => 'alert',
			'wpmind_budget_monthly_limit_cny' => 0.0,
			'wpmind_budget_monthly_limit_usd' => 0.0,
		];
	}

	/**
	 * Optional wp-config.php constant overrides for critical keys.
	 *
	 * @return array<string, string>
	 */
	public static function constant_map(): array {
		return [
			'wpmind_cloud_mode'      => 'WPMIND_CLOUD_MODE',
			'wpmind_request_timeout' => 'WPMIND_REQUEST_TIMEOUT',
		];
	}

	/**
	 * Return the shared MultisiteOptionStore instance (M1: network_default_site_override).
	 *
	 * @param bool $fresh Force a fresh store instance (for unit tests).
	 * @return \WenPai\PluginCore\Storage\MultisiteOptionStore|null
	 */
	public static function store( bool $fresh = false ): ?\WenPai\PluginCore\Storage\MultisiteOptionStore {
		EcoServices::ensure_core_loaded();
		if ( ! class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) ) {
			return null;
		}

		if ( $fresh || null === self::$store ) {
			self::$store = new \WenPai\PluginCore\Storage\MultisiteOptionStore(
				'wpmind',
				self::STORE_OPTION,
				\WenPai\PluginCore\Storage\MultisiteOptionStore::MODE_NETWORK_DEFAULT_SITE_OVERRIDE,
				[
					'defaults'      => self::defaults(),
					'constant_map'  => self::constant_map(),
					'autoload'      => false,
					'lock_meta_key' => '_network_locked',
				]
			);
		}

		return self::$store;
	}

	/**
	 * Reset cached store and hook state for isolated unit tests.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$store              = null;
		self::$cleanup_registered = false;
	}

	/**
	 * Wire wp_delete_site cleanup hook cleanly via MultisiteOptionStore.
	 *
	 * @return void
	 */
	public static function register_cleanup_hook(): void {
		if ( self::$cleanup_registered ) {
			return;
		}
		$store = self::store();
		if ( null !== $store ) {
			$store->register_site_delete_cleanup( [ self::class, 'cleanup_deleted_site_extras' ] );
			self::$cleanup_registered = true;
		}
	}

	/**
	 * Clean extra per-site options (telemetry, demo state) when a subsite is deleted.
	 *
	 * @param int $blog_id Deleted subsite blog ID.
	 * @return void
	 */
	public static function cleanup_deleted_site_extras( int $blog_id ): void {
		if ( $blog_id <= 0 || ! function_exists( 'delete_option' ) ) {
			return;
		}
		$extra_keys = [
			'wpmind_telemetry_opt_in',
			'_wpmind_demo_backup',
			'_wpmind_demo_state',
			'_wpmind_demo_meta',
			'wpmind_eco_services',
		];
		$switched   = function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' );
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			foreach ( $extra_keys as $key ) {
				delete_option( $key );
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Return list of field keys currently locked at Network Admin.
	 *
	 * @return list<string>
	 */
	public static function get_locked_keys(): array {
		$store = self::store();
		if ( null === $store ) {
			return [];
		}
		$net_raw = $store->read_raw( true );
		$raw     = $net_raw['_network_locked'] ?? [];
		if ( ! is_array( $raw ) ) {
			return [];
		}
		if ( in_array( '*', $raw, true ) ) {
			return self::LOCKABLE_KEYS;
		}
		$clean = [];
		foreach ( $raw as $k ) {
			if ( is_string( $k ) && in_array( $k, self::LOCKABLE_KEYS, true ) ) {
				$clean[] = $k;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Persist network-locked field keys (requires manage_network_options).
	 *
	 * @param array<int, string> $keys Field keys to lock.
	 * @return bool|\WP_Error
	 */
	public static function set_locked_keys( array $keys ) {
		$clean = array_values(
			array_unique(
				array_intersect( self::LOCKABLE_KEYS, array_map( 'strval', $keys ) )
			)
		);
		$store = self::store();
		if ( null !== $store ) {
			return $store->set_network_locked_keys( $clean );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Check whether a specific field key is locked by constant or network policy.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public static function is_key_locked( string $key ): bool {
		$consts = self::constant_map();
		if ( isset( $consts[ $key ] ) && defined( $consts[ $key ] ) ) {
			return true;
		}
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return false;
		}
		return in_array( $key, self::get_locked_keys(), true );
	}

	/**
	 * Return whether Super Admin configured hiding the subsite admin menu.
	 *
	 * @return bool
	 */
	public static function is_subsite_menu_hidden(): bool {
		$store = self::store();
		return null !== $store && $store->is_subsite_menu_hidden();
	}

	/**
	 * Return whether the menu should be hidden for the current user (Super Admins keep access).
	 *
	 * @return bool
	 */
	public static function should_hide_subsite_menu(): bool {
		$store = self::store();
		return null !== $store && $store->should_hide_subsite_menu();
	}

	/**
	 * Toggle subsite menu visibility policy in network meta (Super Admin only).
	 *
	 * @param bool $hidden True to hide plugin menu from subsite admins.
	 * @return bool|\WP_Error
	 */
	public static function set_subsite_menu_hidden( bool $hidden ) {
		$store = self::store();
		if ( null !== $store ) {
			return $store->set_subsite_menu_hidden( $hidden );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Persist network default values through MultisiteOptionStore.
	 *
	 * @param array<string, mixed> $values Key => sanitized value map.
	 * @return bool|\WP_Error
	 */
	public static function save_network_values( array $values ) {
		$clean = self::sanitize_values( $values );
		if ( [] === $clean ) {
			return true;
		}
		$store = self::store();
		if ( null !== $store ) {
			return $store->save( $clean, true );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Sanitize M1 option values against canonical defaults.
	 *
	 * @param array<string, mixed> $values Raw submitted values.
	 * @return array<string, mixed>
	 */
	public static function sanitize_values( array $values ): array {
		$allowed = self::defaults();
		$clean   = [];
		foreach ( $values as $key => $val ) {
			if ( ! array_key_exists( $key, $allowed ) ) {
				continue;
			}
			if ( 'wpmind_request_timeout' === $key ) {
				$clean[ $key ] = max( 5, min( 300, (int) $val ) );
			} elseif ( 'wpmind_exact_cache_default_ttl' === $key ) {
				$clean[ $key ] = max( 60, min( 86400, (int) $val ) );
			} elseif ( 'wpmind_exact_cache_enabled' === $key ) {
				$clean[ $key ] = ! empty( $val ) ? '1' : '0';
			} elseif ( 'wpmind_cloud_mode' === $key ) {
				$mode          = sanitize_key( (string) $val );
				$clean[ $key ] = in_array( $mode, [ 'primary', 'fallback', 'capability' ], true ) ? $mode : 'primary';
			} elseif ( 'wpmind_routing_strategy' === $key ) {
				$strat         = sanitize_key( (string) $val );
				$clean[ $key ] = class_exists( '\\WPMind\\Routing\\IntelligentRouter' )
					? \WPMind\Routing\IntelligentRouter::normalize_strategy( $strat )
					: ( in_array( $strat, [ 'balanced', 'performance', 'economic', 'load_balanced' ], true ) ? $strat : 'balanced' );
			} elseif ( 'wpmind_budget_enforcement_mode' === $key ) {
				$mode          = sanitize_key( (string) $val );
				$clean[ $key ] = in_array( $mode, [ 'alert', 'disable', 'downgrade' ], true ) ? $mode : 'alert';
			} elseif ( 'wpmind_budget_monthly_limit_cny' === $key || 'wpmind_budget_monthly_limit_usd' === $key ) {
				$clean[ $key ] = max( 0.0, round( (float) $val, 4 ) );
			} else {
				$clean[ $key ] = sanitize_key( (string) $val );
			}
		}
		return $clean;
	}

	/**
	 * Read effective option value respecting constant > network lock > subsite override > network default > default.
	 *
	 * @param string $key      Option key.
	 * @param mixed  $fallback Fallback default.
	 * @return mixed
	 */
	public static function read_effective_option( string $key, $fallback = null ) {
		$defaults = self::defaults();
		$default  = null !== $fallback ? $fallback : ( $defaults[ $key ] ?? null );

		$consts = self::constant_map();
		if ( isset( $consts[ $key ] ) && defined( $consts[ $key ] ) ) {
			return constant( $consts[ $key ] );
		}

		$is_ms = NetworkPool::is_multisite_enabled();
		$store = self::store();
		if ( $is_ms && self::is_key_locked( $key ) && null !== $store ) {
			$net_raw = $store->read_raw( true );
			if ( array_key_exists( $key, $net_raw ) ) {
				return $net_raw[ $key ];
			}
		}

		$sentinel = '__wpmind_opt_missing__';
		$site_val = function_exists( 'get_option' ) ? get_option( $key, $sentinel ) : $sentinel;
		if ( $sentinel !== $site_val ) {
			return $site_val;
		}

		if ( $is_ms && null !== $store ) {
			$net_raw = $store->read_raw( true );
			if ( array_key_exists( $key, $net_raw ) ) {
				return $net_raw[ $key ];
			}
		}

		return $default;
	}

	/**
	 * Server-side tamper protection for scalar M1 options on subsite saves.
	 *
	 * @param mixed  $value     Submitted new value.
	 * @param mixed  $old_value Previous stored value.
	 * @param string $option    Option key name.
	 * @return mixed
	 */
	public static function enforce_subsite_option_save( $value, $old_value, string $option ) {
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return $value;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return $value;
		}
		if ( self::is_key_locked( $option ) ) {
			return $old_value;
		}
		$store = self::store();
		if ( null !== $store && array_key_exists( $option, self::defaults() ) ) {
			$store->save( [ $option => $value ], false );
		}
		return $value;
	}

	/**
	 * Server-side tamper protection for wpmind_routing_settings['strategy'] when locked by Network Admin.
	 *
	 * @param mixed $new_value Candidate routing settings array.
	 * @param mixed $old_value Previous routing settings array.
	 * @return mixed
	 */
	public static function enforce_subsite_routing_save( $new_value, $old_value ) {
		if ( ! NetworkPool::is_multisite_enabled() || ! is_array( $new_value ) ) {
			return $new_value;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return $new_value;
		}
		if ( self::is_key_locked( 'wpmind_routing_strategy' ) ) {
			$old_arr = is_array( $old_value ) ? $old_value : [];
			$net_val = self::read_effective_option( 'wpmind_routing_strategy', 'balanced' );
			if ( isset( $old_arr['strategy'] ) && is_string( $old_arr['strategy'] ) && '' !== $old_arr['strategy'] ) {
				$new_value['strategy'] = $old_arr['strategy'];
			} else {
				$new_value['strategy'] = is_string( $net_val ) ? $net_val : 'balanced';
			}
		} elseif ( isset( $new_value['strategy'] ) && is_string( $new_value['strategy'] ) ) {
			$store = self::store();
			if ( null !== $store ) {
				$store->save( [ 'wpmind_routing_strategy' => sanitize_key( $new_value['strategy'] ) ], false );
			}
		}
		return $new_value;
	}

	/**
	 * Server-side tamper protection for locked quota keys inside wpmind_budget_settings.
	 *
	 * @param mixed $new_value Candidate budget settings array.
	 * @param mixed $old_value Previous budget settings array.
	 * @return mixed
	 */
	public static function enforce_subsite_budget_save( $new_value, $old_value ) {
		if ( ! NetworkPool::is_multisite_enabled() || ! is_array( $new_value ) ) {
			return $new_value;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return $new_value;
		}
		$old_arr = is_array( $old_value ) ? $old_value : [];
		if ( self::is_key_locked( 'wpmind_budget_enforcement_mode' ) ) {
			$new_value['enforcement_mode'] = $old_arr['enforcement_mode'] ?? self::read_effective_option( 'wpmind_budget_enforcement_mode', 'alert' );
		}
		$old_global = is_array( $old_arr['global'] ?? null ) ? $old_arr['global'] : [];
		if ( isset( $new_value['global'] ) && is_array( $new_value['global'] ) ) {
			if ( self::is_key_locked( 'wpmind_budget_monthly_limit_cny' ) ) {
				$new_value['global']['monthly_limit_cny'] = $old_global['monthly_limit_cny'] ?? self::read_effective_option( 'wpmind_budget_monthly_limit_cny', 0.0 );
			}
			if ( self::is_key_locked( 'wpmind_budget_monthly_limit_usd' ) ) {
				$new_value['global']['monthly_limit_usd'] = $old_global['monthly_limit_usd'] ?? self::read_effective_option( 'wpmind_budget_monthly_limit_usd', 0.0 );
			}
		}
		return $new_value;
	}
}

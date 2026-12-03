<?php
/**
 * ExactCache key hashing, index management, eviction, and buffered stats flush helpers.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Cache\Exact;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ExactCacheIndexTrait {

	/**
	 * 构建缓存作用域（避免跨站点/跨角色污染）
	 *
	 * @return array
	 */
	private function build_scope(): array {
		$scope = [
			'blog_id' => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
			'locale'  => function_exists( 'get_locale' ) ? (string) get_locale() : '',
		];

		$scope_mode = (string) apply_filters( 'wpmind_exact_cache_scope_mode', 'role' );
		if ( $scope_mode === 'user' ) {
			$scope['user_id'] = get_current_user_id();
			return $scope;
		}

		if ( $scope_mode === 'none' ) {
			$scope['segment'] = 'global';
			return $scope;
		}

		$user  = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$roles = [];
		if ( $user && ! empty( $user->roles ) && is_array( $user->roles ) ) {
			$roles = array_values( $user->roles );
			sort( $roles );
		}

		$scope['roles'] = $roles;

		return $scope;
	}

	/**
	 * 归一化数组/对象，保证哈希稳定
	 *
	 * @param mixed $value 原始值
	 * @return mixed
	 */
	private function normalize_for_hash( $value ) {
		if ( is_array( $value ) ) {
			if ( $this->is_assoc_array( $value ) ) {
				ksort( $value );
			}

			foreach ( $value as $key => $child ) {
				$value[ $key ] = $this->normalize_for_hash( $child );
			}

			return $value;
		}

		if ( is_object( $value ) ) {
			return $this->normalize_for_hash( get_object_vars( $value ) );
		}

		return $value;
	}

	/**
	 * 判断数组是否为关联数组
	 *
	 * @param array $array 数组
	 * @return bool
	 */
	private function is_assoc_array( array $array ): bool {
		if ( $array === [] ) {
			return false;
		}

		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}

	/**
	 * 懒加载索引到内存
	 *
	 * @return array<string,int>
	 */
	private function load_index(): array {
		if ( $this->pending_index === null ) {
			$index               = get_option( self::OPTION_INDEX, [] );
			$this->pending_index = is_array( $index ) ? $index : [];
		}

		return $this->pending_index;
	}

	/**
	 * 检查索引中是否存在指定键
	 *
	 * @param string $cache_key 缓存键
	 * @return bool
	 */
	private function index_has( string $cache_key ): bool {
		$index = $this->load_index();
		return isset( $index[ $cache_key ] );
	}

	/**
	 * 更新索引访问时间（内存操作，shutdown 时写入）
	 *
	 * @param string $cache_key 缓存键
	 * @return void
	 */
	private function touch_index( string $cache_key ): void {
		$this->load_index();
		$this->pending_index[ $cache_key ] = time();
		$this->index_dirty                 = true;
		$this->register_shutdown();
	}

	/**
	 * 从索引中移除键（内存操作，shutdown 时写入）
	 *
	 * @param string $cache_key 缓存键
	 * @return void
	 */
	private function remove_from_index( string $cache_key ): void {
		$this->load_index();
		if ( ! isset( $this->pending_index[ $cache_key ] ) ) {
			return;
		}

		unset( $this->pending_index[ $cache_key ] );
		$this->index_dirty = true;
		$this->register_shutdown();
	}

	/**
	 * 强制执行容量上限（LRU 近似：最早写入优先淘汰）
	 *
	 * @return void
	 */
	private function enforce_max_entries(): void {
		$max_entries   = $this->get_max_entries();
		$index         = $this->load_index();
		$current_count = count( $index );

		if ( $current_count <= $max_entries ) {
			return;
		}

		asort( $index, SORT_NUMERIC );
		$remove_count = $current_count - $max_entries;
		$expired_keys = array_slice( array_keys( $index ), 0, $remove_count );

		foreach ( $expired_keys as $cache_key ) {
			delete_transient( $cache_key );
			unset( $index[ $cache_key ] );
		}

		$this->pending_index = $index;
		$this->index_dirty   = true;
		$this->register_shutdown();
	}

	/**
	 * 累积统计增量到内存（shutdown 时批量写入）
	 *
	 * @param string      $metric 命中项（hits/misses/writes）
	 * @param string|null $cache_key 缓存键
	 * @return void
	 */
	private function buffer_stat( string $metric, ?string $cache_key = null ): void {
		if ( ! isset( $this->pending_stats[ $metric ] ) ) {
			$this->pending_stats[ $metric ] = 0;
		}
		++$this->pending_stats[ $metric ];

		$timestamp_fields = [
			'hits'   => 'last_hit_at',
			'misses' => 'last_miss_at',
			'writes' => 'last_write_at',
		];

		if ( isset( $timestamp_fields[ $metric ] ) ) {
			$this->pending_stats[ $timestamp_fields[ $metric ] ] = time();
		}

		if ( $cache_key !== null ) {
			$this->pending_stats['last_key'] = $cache_key;
		}

		$this->register_shutdown();
	}

	/**
	 * 注册 shutdown hook（仅一次）
	 *
	 * @return void
	 */
	private function register_shutdown(): void {
		if ( $this->shutdown_registered ) {
			return;
		}

		add_action( 'shutdown', [ $this, 'flush_pending' ] );
		$this->shutdown_registered = true;
	}

	/**
	 * 将内存中的统计和索引批量写入数据库。
	 *
	 * 由 shutdown hook 调用，每次请求最多写入 2 次 DB（stats + index）。
	 *
	 * @return void
	 */
	public function flush_pending(): void {
		// 写入统计增量
		if ( ! empty( $this->pending_stats ) ) {
			$stats = get_option( self::OPTION_STATS, [] );
			$stats = wp_parse_args( is_array( $stats ) ? $stats : [], $this->get_default_stats() );

			foreach ( [ 'hits', 'misses', 'writes' ] as $metric ) {
				if ( isset( $this->pending_stats[ $metric ] ) ) {
					$stats[ $metric ] = (int) $stats[ $metric ] + (int) $this->pending_stats[ $metric ];
				}
			}

			foreach ( [ 'last_hit_at', 'last_miss_at', 'last_write_at', 'last_key' ] as $field ) {
				if ( isset( $this->pending_stats[ $field ] ) ) {
					$stats[ $field ] = $this->pending_stats[ $field ];
				}
			}

			update_option( self::OPTION_STATS, $stats, false );
			$this->pending_stats = [];
		}

		// 写入索引变更
		if ( $this->index_dirty && $this->pending_index !== null ) {
			update_option( self::OPTION_INDEX, $this->pending_index, false );
			$this->index_dirty = false;
		}
	}

	/**
	 * 默认统计结构
	 *
	 * @return array
	 */
	private function get_default_stats(): array {
		return [
			'hits'          => 0,
			'misses'        => 0,
			'writes'        => 0,
			'last_hit_at'   => 0,
			'last_miss_at'  => 0,
			'last_write_at' => 0,
			'last_key'      => '',
		];
	}
}

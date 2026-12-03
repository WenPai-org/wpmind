<?php
/**
 * Exact Cache Manager
 *
 * 为 AI 请求提供精确匹配缓存能力（请求哈希命中）。
 *
 * @package WPMind
 * @subpackage Cache
 * @since 4.0.0
 */

declare(strict_types=1);

namespace WPMind\Cache;

use WPMind\Cache\Exact\ExactCacheIndexTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exact Cache 管理器
 *
 * @since 4.0.0
 */
final class ExactCache {

	use ExactCacheIndexTrait;

	private const OPTION_ENABLED      = 'wpmind_exact_cache_enabled';
	private const OPTION_DEFAULT_TTL  = 'wpmind_exact_cache_default_ttl';
	private const OPTION_MAX_ENTRIES  = 'wpmind_exact_cache_max_entries';
	private const OPTION_INDEX        = 'wpmind_exact_cache_index';
	private const OPTION_STATS        = 'wpmind_exact_cache_stats';
	private const KEY_PREFIX          = 'wpmind_ec_';
	private const DEFAULT_MAX_ENTRIES = 500;

	private static ?ExactCache $instance = null;

	/**
	 * 内存中累积的统计增量，shutdown 时批量写入。
	 *
	 * @var array{hits:int,misses:int,writes:int,last_hit_at:int,last_miss_at:int,last_write_at:int,last_key:string}
	 */
	private array $pending_stats = [];

	/**
	 * 内存中的索引快照（懒加载），shutdown 时批量写入。
	 *
	 * @var array<string,int>|null null 表示尚未加载
	 */
	private ?array $pending_index = null;

	/**
	 * 索引是否有变更需要写入。
	 *
	 * @var bool
	 */
	private bool $index_dirty = false;

	/**
	 * shutdown hook 是否已注册。
	 *
	 * @var bool
	 */
	private bool $shutdown_registered = false;

	/**
	 * 获取单例
	 *
	 * @return ExactCache
	 */
	public static function instance(): ExactCache {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * 禁止外部实例化
	 */
	private function __construct() {}

	/**
	 * 缓存是否启用
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		if ( class_exists( '\\WPMind\\Core\\ModuleLoader' )
			&& ! \WPMind\Core\ModuleLoader::instance()->is_module_enabled( 'exact-cache', true )
		) {
			return (bool) apply_filters( 'wpmind_exact_cache_enabled', false );
		}

		$raw_value       = get_option( self::OPTION_ENABLED, '1' );
		$disabled_values = [ false, 0, '0', 'false', 'no', 'off' ];
		$enabled         = ! in_array( $raw_value, $disabled_values, true );

		return (bool) apply_filters( 'wpmind_exact_cache_enabled', $enabled );
	}

	/**
	 * 获取最大缓存条目限制
	 *
	 * @return int
	 */
	public function get_max_entries(): int {
		$max_entries = (int) get_option( self::OPTION_MAX_ENTRIES, self::DEFAULT_MAX_ENTRIES );
		if ( $max_entries <= 0 ) {
			$max_entries = self::DEFAULT_MAX_ENTRIES;
		}

		return (int) apply_filters( 'wpmind_exact_cache_max_entries', $max_entries );
	}

	/**
	 * 获取默认缓存 TTL
	 *
	 * @return int
	 */
	public function get_default_ttl(): int {
		$default_ttl = (int) get_option( self::OPTION_DEFAULT_TTL, 900 );
		$default_ttl = max( 0, min( 86400, $default_ttl ) );

		return (int) apply_filters( 'wpmind_exact_cache_default_ttl', $default_ttl );
	}

	/**
	 * 生成精确缓存键
	 *
	 * @param string $type 请求类型
	 * @param array  $args 请求参数
	 * @param string $provider Provider
	 * @param string $model 模型
	 * @return string
	 */
	public function build_key( string $type, array $args, string $provider = '', string $model = '' ): string {
		$key_data = [
			'v'        => 1,
			'type'     => $type,
			'provider' => $provider !== '' ? $provider : 'auto',
			'model'    => $model !== '' ? $model : 'auto',
			'scope'    => $this->build_scope(),
			'args'     => $this->normalize_for_hash( $args ),
		];

		$json = wp_json_encode( $key_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || $json === '' ) {
			$json = serialize( $key_data );
		}

		$key = self::KEY_PREFIX . substr( hash( 'sha256', $json ), 0, 40 );

		return (string) apply_filters( 'wpmind_exact_cache_key', $key, $key_data );
	}

	/**
	 * 读取缓存
	 *
	 * @param string $cache_key 缓存键
	 * @return mixed|null
	 */
	public function get( string $cache_key ) {
		if ( ! $this->is_enabled() ) {
			return null;
		}

		$cached = get_transient( $cache_key );
		if ( $cached === false || ! is_array( $cached ) || ! array_key_exists( 'payload', $cached ) ) {
			$this->buffer_stat( 'misses', $cache_key );
			if ( $this->index_has( $cache_key ) ) {
				$this->remove_from_index( $cache_key );
			}
			do_action( 'wpmind_exact_cache_miss', $cache_key );

			return null;
		}

		$this->buffer_stat( 'hits', $cache_key );
		do_action( 'wpmind_exact_cache_hit', $cache_key, $cached['meta'] ?? [] );

		return $cached['payload'];
	}

	/**
	 * 写入缓存
	 *
	 * @param string $cache_key 缓存键
	 * @param mixed  $value 缓存值
	 * @param int    $ttl TTL 秒数
	 * @param array  $meta 元数据
	 * @return bool
	 */
	public function set( string $cache_key, $value, int $ttl, array $meta = [] ): bool {
		if ( ! $this->is_enabled() || $ttl <= 0 ) {
			return false;
		}

		$stored_payload = [
			'payload'    => $value,
			'meta'       => $meta,
			'stored_at'  => time(),
			'expires_in' => $ttl,
		];

		$saved = set_transient( $cache_key, $stored_payload, $ttl );
		if ( ! $saved ) {
			return false;
		}

		$this->touch_index( $cache_key );
		$this->enforce_max_entries();
		$this->buffer_stat( 'writes', $cache_key );
		do_action( 'wpmind_exact_cache_store', $cache_key, $meta, $ttl );

		return true;
	}

	/**
	 * 删除单个缓存
	 *
	 * @param string $cache_key 缓存键
	 * @return void
	 */
	public function delete( string $cache_key ): void {
		delete_transient( $cache_key );
		$this->remove_from_index( $cache_key );
	}

	/**
	 * 清空所有精确缓存（按索引）
	 *
	 * @return void
	 */
	public function flush(): void {
		$index = $this->load_index();

		foreach ( array_keys( $index ) as $cache_key ) {
			delete_transient( $cache_key );
		}

		$this->pending_index = [];
		$this->index_dirty   = false;
		$this->pending_stats = [];

		delete_option( self::OPTION_INDEX );
		update_option( self::OPTION_STATS, $this->get_default_stats(), false );
	}

	/**
	 * 获取缓存统计
	 *
	 * @return array
	 */
	public function get_stats(): array {
		$stats = get_option( self::OPTION_STATS, [] );
		$stats = wp_parse_args( is_array( $stats ) ? $stats : [], $this->get_default_stats() );

		// 合并尚未写入的内存增量
		foreach ( [ 'hits', 'misses', 'writes' ] as $metric ) {
			if ( isset( $this->pending_stats[ $metric ] ) ) {
				$stats[ $metric ] = (int) $stats[ $metric ] + (int) $this->pending_stats[ $metric ];
			}
		}

		$total_requests = (int) $stats['hits'] + (int) $stats['misses'];
		$hit_rate       = $total_requests > 0
			? round( ( (int) $stats['hits'] / $total_requests ) * 100, 2 )
			: 0.0;

		$stats['enabled']     = $this->is_enabled();
		$stats['hit_rate']    = $hit_rate;
		$stats['entries']     = count( $this->load_index() );
		$stats['max_entries'] = $this->get_max_entries();

		return $stats;
	}

	/**
	 * 获取索引条目列表（供管理界面使用）
	 *
	 * @return array<int, array{key: string, last_access: int}>
	 */
	public function get_entries(): array {
		$index = $this->load_index();
		arsort( $index, SORT_NUMERIC );
		$entries = [];
		foreach ( $index as $key => $timestamp ) {
			$entries[] = [
				'key'         => $key,
				'last_access' => (int) $timestamp,
			];
		}
		return $entries;
	}
}

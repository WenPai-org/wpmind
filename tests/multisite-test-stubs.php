<?php
/**
 * Multisite and in-memory $wpdb->base_prefix test stubs for offline unit tests.
 *
 * Compatible with SiteDefaultsTest.php ($GLOBALS['wpmind_test_blog'] and
 * $GLOBALS['wpmind_test_site_options'][$blog_id]) while storing network-wide
 * wp_sitemeta options in $GLOBALS['wpmind_test_network_options'].
 *
 * @package WPMind\Tests
 */

declare(strict_types=1);

spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 === strncmp( 'WPMind\\', $class, 7 ) && defined( 'WPMIND_PLUGIN_DIR' ) ) {
			$file = (string) constant( 'WPMIND_PLUGIN_DIR' ) . 'includes/' . str_replace( '\\', '/', substr( $class, 7 ) ) . '.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
	}
);

$GLOBALS['wpmind_test_multisite']       = $GLOBALS['wpmind_test_multisite'] ?? false;
$GLOBALS['wpmind_test_blog']            = $GLOBALS['wpmind_test_blog'] ?? 1;
$GLOBALS['wpmind_test_blog_stack']      = $GLOBALS['wpmind_test_blog_stack'] ?? [];
$GLOBALS['wpmind_test_network_options'] = $GLOBALS['wpmind_test_network_options'] ?? [];
$GLOBALS['wpmind_test_nonces']          = $GLOBALS['wpmind_test_nonces'] ?? [];
$GLOBALS['wpmind_test_abilities']       = $GLOBALS['wpmind_test_abilities'] ?? [];
$GLOBALS['wpmind_test_ability_cats']    = $GLOBALS['wpmind_test_ability_cats'] ?? [];

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite(): bool {
		return (bool) ( $GLOBALS['wpmind_test_multisite'] ?? false );
	}
}

if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
	function is_plugin_active_for_network( string $plugin ): bool {
		unset( $plugin );
		return (bool) ( $GLOBALS['wpmind_test_network_active'] ?? false );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id(): int {
		return max( 1, (int) ( $GLOBALS['wpmind_test_blog'] ?? 1 ) );
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( int $blog_id ): bool {
		$current = (int) ( $GLOBALS['wpmind_test_blog'] ?? 1 );
		if ( ! isset( $GLOBALS['wpmind_test_site_options'][ $current ] ) ) {
			$GLOBALS['wpmind_test_site_options'][ $current ] = $GLOBALS['wpmind_test_options'] ?? [];
		}
		$GLOBALS['wpmind_test_blog_stack'][] = $current;
		$GLOBALS['wpmind_test_blog']         = $blog_id;
		if ( ! isset( $GLOBALS['wpmind_test_site_options'][ $blog_id ] ) ) {
			$GLOBALS['wpmind_test_site_options'][ $blog_id ] = [];
		}
		$GLOBALS['wpmind_test_options']      = &$GLOBALS['wpmind_test_site_options'][ $blog_id ];
		$GLOBALS['wpmind_test_object_cache'] = [];

		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && property_exists( $GLOBALS['wpdb'], 'prefix' ) ) {
			$base                     = $GLOBALS['wpdb']->base_prefix ?? 'wp_';
			$GLOBALS['wpdb']->prefix  = 1 === $blog_id ? $base : "{$base}{$blog_id}_";
			$GLOBALS['wpdb']->options = $GLOBALS['wpdb']->prefix . 'options';
		}
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog(): bool {
		$prev                           = (int) ( array_pop( $GLOBALS['wpmind_test_blog_stack'] ) ?? 1 );
		$GLOBALS['wpmind_test_blog']    = $prev;
		if ( ! isset( $GLOBALS['wpmind_test_site_options'][ $prev ] ) ) {
			$GLOBALS['wpmind_test_site_options'][ $prev ] = [];
		}
		$GLOBALS['wpmind_test_options']      = &$GLOBALS['wpmind_test_site_options'][ $prev ];
		$GLOBALS['wpmind_test_object_cache'] = [];

		if ( isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && property_exists( $GLOBALS['wpdb'], 'prefix' ) ) {
			$base                     = $GLOBALS['wpdb']->base_prefix ?? 'wp_';
			$GLOBALS['wpdb']->prefix  = 1 === $prev ? $base : "{$base}{$prev}_";
			$GLOBALS['wpdb']->options = $GLOBALS['wpdb']->prefix . 'options';
		}
		return true;
	}
}

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( string $option, $fallback = false ) {
		$store = $GLOBALS['wpmind_test_network_options'] ?? [];
		return array_key_exists( $option, $store ) ? $store[ $option ] : $fallback;
	}
}

if ( ! function_exists( 'update_site_option' ) ) {
	function update_site_option( string $option, $value ): bool {
		$GLOBALS['wpmind_test_network_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_site_option' ) ) {
	function delete_site_option( string $option ): bool {
		unset( $GLOBALS['wpmind_test_network_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( string $nonce, $action = -1 ) {
		$expected = $GLOBALS['wpmind_test_nonces'][ (string) $action ] ?? ( 'valid_nonce_' . (string) $action );
		return hash_equals( (string) $expected, $nonce ) ? 1 : false;
	}
}

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( string $slug, array $args ) {
		$GLOBALS['wpmind_test_ability_cats'][ $slug ] = $args;
		return (object) array_merge( [ 'slug' => $slug ], $args );
	}
}

if ( ! function_exists( 'wp_has_ability_category' ) ) {
	function wp_has_ability_category( string $slug ): bool {
		return isset( $GLOBALS['wpmind_test_ability_cats'][ $slug ] );
	}
}

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $name, array $args ) {
		$GLOBALS['wpmind_test_abilities'][ $name ] = $args;
		return (object) array_merge( [ 'name' => $name ], $args );
	}
}

if ( ! function_exists( 'wp_has_ability' ) ) {
	function wp_has_ability( string $name ): bool {
		return isset( $GLOBALS['wpmind_test_abilities'][ $name ] );
	}
}

if ( ! class_exists( 'WPMind_Test_Multisite_WPDB' ) ) {
	/**
	 * Stateful in-memory $wpdb double verifying $wpdb->base_prefix SQL isolation across subsites.
	 */
	class WPMind_Test_Multisite_WPDB extends WPMind_Test_WPDB {
		/** @var string */
		public $base_prefix = 'wp_';

		/** @var string */
		public $prefix = 'wp_';

		/** @var list<string> */
		public $executed_sql = [];

		/** @var array<string, bool> */
		public $tables = [];

		/** @var array<string, array<string, mixed>> */
		public $usage_rows = [];

		/** @var array<int, array<string, mixed>> */
		public $budget_rows = [];

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4';
		}

		public function get_var( string $query ) {
			$this->executed_sql[] = $query;
			if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/i", $query, $m ) ) {
				$table = str_replace( [ '\\\\_', '\\_', '\\\\%', '\\%' ], [ '_', '_', '%', '%' ], $m[1] );
				return ! empty( $this->tables[ $table ] ) ? $table : null;
			}
			return parent::get_var( $query );
		}

		public function query( string $sql ) {
			$this->executed_sql[] = $sql;
			if ( preg_match( '/CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $m ) ) {
				$this->tables[ $m[1] ] = true;
				return 1;
			}
			if ( preg_match( '/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+request_count\s*=\s*request_count\s*\+\s*(\d+),\s*input_tokens\s*=\s*input_tokens\s*\+\s*(\d+),\s*output_tokens\s*=\s*output_tokens\s*\+\s*(\d+),\s*cost_usd\s*=\s*cost_usd\s*\+\s*\'([^\']+)\',\s*cost_cny\s*=\s*cost_cny\s*\+\s*\'([^\']+)\',\s*credits\s*=\s*credits\s*\+\s*(\d+),\s*updated_at\s*=\s*\'([^\']+)\'\s+WHERE\s+blog_id\s*=\s*(\d+)\s+AND\s+caller_plugin\s*=\s*\'([^\']+)\'\s+AND\s+month\s*=\s*\'([^\']+)\'/is', $sql, $m ) ) {
				$table = $m[1];
				$key   = "{$table}|{$m[9]}|{$m[10]}|{$m[11]}";
				if ( ! isset( $this->usage_rows[ $key ] ) ) {
					return 0;
				}
				$prev                     = $this->usage_rows[ $key ];
				$this->usage_rows[ $key ] = [
					'table'         => $table,
					'blog_id'       => (int) $m[9],
					'caller_plugin' => $m[10],
					'month'         => $m[11],
					'request_count' => $prev['request_count'] + (int) $m[2],
					'input_tokens'  => $prev['input_tokens'] + (int) $m[3],
					'output_tokens' => $prev['output_tokens'] + (int) $m[4],
					'cost_usd'      => $prev['cost_usd'] + (float) $m[5],
					'cost_cny'      => $prev['cost_cny'] + (float) $m[6],
					'credits'       => $prev['credits'] + (int) $m[7],
					'updated_at'    => $m[8],
				];
				return 1;
			}
			if ( preg_match( '/UPDATE\s+([a-zA-Z0-9_]+)\s+SET\s+monthly_limit_usd\s*=\s*\'([^\']+)\',\s*monthly_limit_cny\s*=\s*\'([^\']+)\',\s*monthly_limit_tokens\s*=\s*(\d+),\s*monthly_limit_credits\s*=\s*(\d+),\s*enforcement_mode\s*=\s*\'([^\']*)\',\s*status\s*=\s*\'([^\']+)\',\s*updated_at\s*=\s*\'([^\']+)\'\s+WHERE\s+blog_id\s*=\s*(\d+)/is', $sql, $m ) ) {
				$bid = (int) $m[9];
				if ( ! isset( $this->budget_rows[ $bid ] ) ) {
					return 0;
				}
				$this->budget_rows[ $bid ] = [
					'table'                 => $m[1],
					'blog_id'               => $bid,
					'monthly_limit_usd'     => (float) $m[2],
					'monthly_limit_cny'     => (float) $m[3],
					'monthly_limit_tokens'  => (int) $m[4],
					'monthly_limit_credits' => (int) $m[5],
					'enforcement_mode'      => $m[6],
					'status'                => $m[7],
					'updated_at'            => $m[8],
				];
				return 1;
			}
			if ( preg_match( '/INSERT INTO\s+([a-zA-Z0-9_]+)\s*\([^)]+\)\s*VALUES\s*\((\d+),\s*\'([^\']+)\',\s*\'([^\']+)\',\s*(\d+),\s*(\d+),\s*(\d+),\s*\'([^\']+)\',\s*\'([^\']+)\',\s*(\d+),\s*\'([^\']+)\'\)/is', $sql, $m ) ) {
				$table                    = $m[1];
				$key                      = "{$table}|{$m[2]}|{$m[3]}|{$m[4]}";
				$prev                     = $this->usage_rows[ $key ] ?? [ 'request_count' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cost_usd' => 0.0, 'cost_cny' => 0.0, 'credits' => 0 ];
				$this->usage_rows[ $key ] = [
					'table'         => $table,
					'blog_id'       => (int) $m[2],
					'caller_plugin' => $m[3],
					'month'         => $m[4],
					'request_count' => $prev['request_count'] + (int) $m[5],
					'input_tokens'  => $prev['input_tokens'] + (int) $m[6],
					'output_tokens' => $prev['output_tokens'] + (int) $m[7],
					'cost_usd'      => $prev['cost_usd'] + (float) $m[8],
					'cost_cny'      => $prev['cost_cny'] + (float) $m[9],
					'credits'       => $prev['credits'] + (int) $m[10],
					'updated_at'    => $m[11],
				];
				return 1;
			}
			if ( preg_match( '/INSERT INTO\s+([a-zA-Z0-9_]+)\s*\([^)]+\)\s*VALUES\s*\((\d+),\s*\'([^\']+)\',\s*\'([^\']+)\',\s*(\d+),\s*(\d+),\s*\'([^\']*)\',\s*\'([^\']+)\',\s*\'([^\']+)\'\)/is', $sql, $m ) ) {
				$this->budget_rows[ (int) $m[2] ] = [
					'table'                 => $m[1],
					'blog_id'               => (int) $m[2],
					'monthly_limit_usd'     => (float) $m[3],
					'monthly_limit_cny'     => (float) $m[4],
					'monthly_limit_tokens'  => (int) $m[5],
					'monthly_limit_credits' => (int) $m[6],
					'enforcement_mode'      => $m[7],
					'status'                => $m[8],
					'updated_at'            => $m[9],
				];
				return 1;
			}
			return 1;
		}

		public function get_results( string $sql, string $output = 'OBJECT' ): array {
			unset( $output );
			$this->executed_sql[] = $sql;
			if ( preg_match( '/SELECT \* FROM\s+([a-zA-Z0-9_]+)\s+WHERE blog_id = (\d+) AND month = \'([^\']+)\'/i', $sql, $m ) ) {
				return array_values( array_filter( $this->usage_rows, static fn( array $r ): bool => $r['table'] === $m[1] && $r['blog_id'] === (int) $m[2] && $r['month'] === $m[3] ) );
			}
			if ( preg_match( '/SELECT \* FROM\s+([a-zA-Z0-9_]+)\s+WHERE month = \'([^\']+)\'/i', $sql, $m ) ) {
				return array_values( array_filter( $this->usage_rows, static fn( array $r ): bool => $r['table'] === $m[1] && $r['month'] === $m[2] ) );
			}
			return [];
		}

		public function get_row( string $sql, string $output = 'OBJECT' ) {
			unset( $output );
			$this->executed_sql[] = $sql;
			if ( preg_match( '/SELECT (?:\*|blog_id) FROM\s+([a-zA-Z0-9_]+)\s+WHERE blog_id = (\d+)/i', $sql, $m ) ) {
				$row = $this->budget_rows[ (int) $m[2] ] ?? null;
				return ( null !== $row && $row['table'] === $m[1] ) ? $row : null;
			}
			return null;
		}
	}
}

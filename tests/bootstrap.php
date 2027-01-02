<?php
/**
 * PHPUnit bootstrap file for WPMind unit tests.
 *
 * @package WPMind
 */

declare(strict_types=1);

// Plugin constants.
if ( ! defined( 'WPMIND_VERSION' ) ) {
	define( 'WPMIND_VERSION', '0.12.0' );
}
if ( ! defined( 'WPMIND_PLUGIN_FILE' ) ) {
	define( 'WPMIND_PLUGIN_FILE', __DIR__ . '/../wpmind.php' );
}
if ( ! defined( 'WPMIND_PLUGIN_DIR' ) ) {
	define( 'WPMIND_PLUGIN_DIR', __DIR__ . '/../' );
}
if ( ! defined( 'WPMIND_PATH' ) ) {
	define( 'WPMIND_PATH', WPMIND_PLUGIN_DIR );
}
if ( ! defined( 'WPMIND_PLUGIN_URL' ) ) {
	define( 'WPMIND_PLUGIN_URL', 'http://example.org/wp-content/plugins/wpmind/' );
}
if ( ! defined( 'WPMIND_PLUGIN_BASENAME' ) ) {
	define( 'WPMIND_PLUGIN_BASENAME', 'wpmind/wpmind.php' );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}

// WP function stubs.
$GLOBALS['wpmind_test_options'] = [];
$GLOBALS['wpmind_test_transients'] = [];
$GLOBALS['wpmind_test_actions'] = [];
$GLOBALS['wpmind_test_autoload'] = [];
$GLOBALS['wpmind_test_filters']  = [];
$GLOBALS['wpmind_test_settings_errors']       = [];
$GLOBALS['wpmind_test_update_option_filters'] = [];
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['wpmind_test_options'] ) ? $GLOBALS['wpmind_test_options'][ $key ] : $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $key, $value, $autoload = null ): bool {
		// 测试可以用 $GLOBALS['wpmind_test_update_option_filters'][ $key ] 模拟 pre_update_option 过滤器或并发写入。
		if ( isset( $GLOBALS['wpmind_test_update_option_filters'][ $key ] ) ) {
			$value = ( $GLOBALS['wpmind_test_update_option_filters'][ $key ] )( $value );
		}
		$GLOBALS['wpmind_test_options'][ $key ] = $value;
		if ( func_num_args() >= 3 && null !== $autoload ) {
			$GLOBALS['wpmind_test_autoload'][ $key ] = (bool) $autoload;
		}
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $key, $value, string $deprecated = '', bool $autoload = true ): bool {
		if ( array_key_exists( $key, $GLOBALS['wpmind_test_options'] ) ) {
			return false;
		}
		$GLOBALS['wpmind_test_options'][ $key ]  = $value;
		$GLOBALS['wpmind_test_autoload'][ $key ] = (bool) $autoload;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $key ): bool {
		unset( $GLOBALS['wpmind_test_options'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool {
		return false;
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache(): bool {
		return (bool) ( $GLOBALS['wpmind_test_ext_cache'] ?? false );
	}
}

if ( ! function_exists( 'wp_cache_add' ) ) {
	function wp_cache_add( string $key, $value, string $group = '', int $expire = 0 ): bool {
		return (bool) ( $GLOBALS['wpmind_test_cache_add_result'] ?? false );
	}
}

if ( ! function_exists( 'plugin_dir_path' ) ) {
	function plugin_dir_path( string $file ): string {
		return dirname( $file ) . '/';
	}
}

if ( ! function_exists( 'plugin_dir_url' ) ) {
	function plugin_dir_url( string $file ): string {
		return 'http://example.org/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( string $file ): string {
		return 'wpmind/wpmind.php';
	}
}

if ( ! function_exists( 'load_plugin_textdomain' ) ) {
	function load_plugin_textdomain( string $domain, string $deprecated = '', string $path = '' ): bool {
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $tag, $value, ...$args ) {
		// 测试可以用 $GLOBALS['wpmind_test_filters'][ $tag ] = callable 挂一个过滤器。
		if ( isset( $GLOBALS['wpmind_test_filters'][ $tag ] ) ) {
			return ( $GLOBALS['wpmind_test_filters'][ $tag ] )( $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $tag, callable $callback, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['wpmind_test_actions'][ $tag ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $tag, callable $callback, int $priority = 10, int $args = 1 ): bool {
		return true;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( string $str ): string {
		return strip_tags( $str );
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( array $args, array $defaults = [] ): array {
		return array_merge( $defaults, $args );
	}
}

// WP_Error stub.
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors = [];
		public $error_data = [];

		public function __construct( string $code = '', string $message = '', $data = '' ) {
			if ( $code ) {
				$this->errors[ $code ][] = $message;
				if ( $data ) {
					$this->error_data[ $code ] = $data;
				}
			}
		}

		public function get_error_code(): string {
			$codes = array_keys( $this->errors );
			return $codes[0] ?? '';
		}

		public function get_error_message( string $code = '' ): string {
			if ( ! $code ) {
				$code = $this->get_error_code();
			}
			return $this->errors[ $code ][0] ?? '';
		}

		public function get_error_data( string $code = '' ) {
			if ( ! $code ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}
	}
}

// endpoint schema v2 / 迁移相关的共享桩（PR1 wpmind-endpoint-schema）。
if ( ! function_exists( 'wp_set_option_autoload' ) ) {
	function wp_set_option_autoload( string $option, $autoload ): bool {
		$GLOBALS['wpmind_test_autoload'][ $option ] = (bool) $autoload;
		return true;
	}
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( string $scheme = 'auth' ): string {
		return 'wpmind-unit-test-salt-' . $scheme;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( string $value ): string {
		return rtrim( $value, '/\\' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	// 近似 WP：只放行允许的协议，去掉首尾空白。
	function esc_url_raw( string $url, ?array $protocols = null ): string {
		$url       = trim( $url );
		$protocols = $protocols ?? [ 'http', 'https' ];
		$scheme    = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( '' === $url || ! in_array( $scheme, $protocols, true ) ) {
			return '';
		}
		return str_replace( ' ', '%20', $url );
	}
}

if ( ! function_exists( 'wp_http_validate_url' ) ) {
	// 近似 WP：只允许 http/https、有主机、非内网/回环地址、端口 80/443/8080。
	function wp_http_validate_url( string $url ) {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		if ( 'localhost' === $host || preg_match( '/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $host ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], [ 80, 443, 8080 ], true ) ) {
			return false;
		}
		return $url;
	}
}

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
		$GLOBALS['wpmind_test_settings_errors'][] = compact( 'setting', 'code', 'message', 'type' );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}


if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $key ) {
		$store = $GLOBALS['wpmind_test_transients'] ?? [];
		return array_key_exists( $key, $store ) ? $store[ $key ] : false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $key, $value, int $expiration = 0 ): bool {
		$GLOBALS['wpmind_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $key ): bool {
		unset( $GLOBALS['wpmind_test_transients'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $tag, ...$args ): void {
		$GLOBALS['wpmind_test_actions'][ $tag ][] = $args;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ): int {
		if ( is_array( $response ) ) {
			return (int) ( $response['response']['code'] ?? 0 );
		}
		return 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ): string {
		if ( is_array( $response ) ) {
			return (string) ( $response['body'] ?? '' );
		}
		return '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( $response ): array {
		if ( is_array( $response ) ) {
			return (array) ( $response['headers'] ?? [] );
		}
		return [];
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, int $options = 0, int $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( string $url, array $args = [] ) {
		if ( ! empty( $args['reject_unsafe_urls'] ) && function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		}
		if ( isset( $GLOBALS['wpmind_test_http_handler'] ) && is_callable( $GLOBALS['wpmind_test_http_handler'] ) ) {
			return ( $GLOBALS['wpmind_test_http_handler'] )( $url, $args );
		}
		return new WP_Error( 'http_request_failed', 'no test http handler' );
	}
}

if ( ! function_exists( 'wp_safe_remote_request' ) ) {
	function wp_safe_remote_request( string $url, array $args = [] ) {
		$args['reject_unsafe_urls'] = true;
		return wp_remote_request( $url, $args );
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( string $url, array $args = [] ) {
		$args['method']             = 'GET';
		$args['reject_unsafe_urls'] = true;
		return wp_remote_request( $url, $args );
	}
}

if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( string $url, array $args = [] ) {
		$args['method']             = 'POST';
		$args['reject_unsafe_urls'] = true;
		return wp_remote_request( $url, $args );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = [] ) {
		return false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, string $recurrence, string $hook, array $args = [] ): bool {
		return true;
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, string $hook, array $args = [] ): bool {
		return true;
	}
}

// Post / postmeta stubs for Workflow TaskRepository unit tests.
$GLOBALS['wpmind_test_posts'] = [];
$GLOBALS['wpmind_test_postmeta'] = [];
$GLOBALS['wpmind_test_post_autoinc'] = 1;

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['wpmind_test_user_id'] ?? 1 );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $cap ): bool {
		return (bool) ( $GLOBALS['wpmind_test_can'][ $cap ] ?? true );
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	#[\AllowDynamicProperties]
	class WP_Post {
		public $ID;
		public $post_type = 'post';
		public $post_status = 'publish';
		public $post_title = '';
		public $post_content = '';
		public $post_name = '';
		public $post_parent = 0;
		public $post_author = 0;
		public $post_date = '';
		public $post_date_gmt = '';
		public $post_modified = '';
		public $post_modified_gmt = '';
		public $post_excerpt = '';
		public $post_mime_type = '';

		public function __construct( $data = null ) {
			if ( is_object( $data ) ) {
				foreach ( get_object_vars( $data ) as $k => $v ) {
					$this->$k = $v;
				}
			} elseif ( is_array( $data ) ) {
				foreach ( $data as $k => $v ) {
					$this->$k = $v;
				}
			}
		}
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( $postarr, bool $wp_error = false ) {
		$postarr = (array) $postarr;
		$id      = (int) ( $GLOBALS['wpmind_test_post_autoinc']++ );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$post    = (object) [
			'ID'                => $id,
			'post_type'         => (string) ( $postarr['post_type'] ?? 'post' ),
			'post_status'       => (string) ( $postarr['post_status'] ?? 'publish' ),
			'post_title'        => (string) ( $postarr['post_title'] ?? '' ),
			'post_content'      => (string) ( $postarr['post_content'] ?? '' ),
			'post_name'         => (string) ( $postarr['post_name'] ?? '' ),
			'post_parent'       => (int) ( $postarr['post_parent'] ?? 0 ),
			'post_author'       => (int) ( $postarr['post_author'] ?? 0 ),
			'post_date'         => (string) ( $postarr['post_date'] ?? $now ),
			'post_date_gmt'     => (string) ( $postarr['post_date_gmt'] ?? $now ),
			'post_modified'     => (string) ( $postarr['post_modified'] ?? $now ),
			'post_modified_gmt' => (string) ( $postarr['post_date_gmt'] ?? $now ),
			'post_excerpt'      => (string) ( $postarr['post_excerpt'] ?? '' ),
			'post_mime_type'    => (string) ( $postarr['post_mime_type'] ?? '' ),
		];
		$GLOBALS['wpmind_test_posts'][ $id ] = $post;
		return $id;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $postarr, bool $wp_error = false ) {
		$postarr = (array) $postarr;
		$id      = (int) ( $postarr['ID'] ?? 0 );
		if ( $id <= 0 || ! isset( $GLOBALS['wpmind_test_posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'invalid_post', 'invalid' ) : 0;
		}
		$post = $GLOBALS['wpmind_test_posts'][ $id ];
		foreach ( [ 'post_title', 'post_content', 'post_status', 'post_excerpt', 'post_author' ] as $field ) {
			if ( array_key_exists( $field, $postarr ) ) {
				$post->$field = $postarr[ $field ];
			}
		}
		$post->post_modified_gmt = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpmind_test_posts'][ $id ] = $post;
		return $id;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( int $post_id, bool $force = false ) {
		unset( $GLOBALS['wpmind_test_posts'][ $post_id ], $GLOBALS['wpmind_test_postmeta'][ $post_id ] );
		return true;
	}
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post = null, $output = OBJECT, $filter = 'raw' ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		if ( ! isset( $GLOBALS['wpmind_test_posts'][ $id ] ) ) {
			return null;
		}
		return new WP_Post( $GLOBALS['wpmind_test_posts'][ $id ] );
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = [] ) {
		$type   = $args['post_type'] ?? 'post';
		$status = $args['post_status'] ?? 'publish';
		$limit  = (int) ( $args['posts_per_page'] ?? $args['numberposts'] ?? 5 );
		$offset = (int) ( $args['offset'] ?? 0 );
		$fields = $args['fields'] ?? 'all';
		$meta_q = $args['meta_query'] ?? [];

		$matched = [];
		foreach ( $GLOBALS['wpmind_test_posts'] as $id => $post ) {
			if ( is_array( $type ) ) {
				if ( ! empty( $type ) && ! in_array( $post->post_type, $type, true ) ) {
					continue;
				}
			} elseif ( $type && $post->post_type !== $type ) {
				continue;
			}
			if ( 'any' !== $status && $post->post_status !== $status ) {
				continue;
			}
			$ok = true;
			foreach ( $meta_q as $mq ) {
				if ( ! is_array( $mq ) || empty( $mq['key'] ) ) {
					continue;
				}
				$val = get_post_meta( (int) $id, (string) $mq['key'], true );
				if ( array_key_exists( 'value', $mq ) && (string) $val !== (string) $mq['value'] ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				$matched[] = (int) $id;
			}
		}
		rsort( $matched, SORT_NUMERIC );
		if ( $limit >= 0 ) {
			$matched = array_slice( $matched, $offset, $limit < 0 ? null : $limit );
		}
		if ( 'ids' === $fields ) {
			return $matched;
		}
		return array_map(
			static function ( int $id ) {
				return get_post( $id );
			},
			$matched
		);
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, $value, $prev = '' ): bool {
		if ( ! isset( $GLOBALS['wpmind_test_postmeta'][ $post_id ] ) ) {
			$GLOBALS['wpmind_test_postmeta'][ $post_id ] = [];
		}
		$GLOBALS['wpmind_test_postmeta'][ $post_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key = '', bool $single = false ) {
		$all = $GLOBALS['wpmind_test_postmeta'][ $post_id ] ?? [];
		if ( '' === $key ) {
			return $all;
		}
		if ( ! array_key_exists( $key, $all ) ) {
			return $single ? '' : [];
		}
		return $single ? $all[ $key ] : [ $all[ $key ] ];
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( int $post_id, string $key, $value = '' ): bool {
		unset( $GLOBALS['wpmind_test_postmeta'][ $post_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'register_post_type' ) ) {
	function register_post_type( string $post_type, array $args = [] ) {
		$GLOBALS['wpmind_test_post_types'][ $post_type ] = $args;
		return $post_type;
	}
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}


// Autoload the plugin classes.
require_once WPMIND_PLUGIN_DIR . 'includes/SDK/SDKAdapter.php';

if ( ! class_exists( 'WPMind_Test_WPDB' ) ) {
	/**
	 * Minimal $wpdb double backed by $GLOBALS['wpmind_test_options'].
	 *
	 * Supports esc_like(), prepare() with %s/%d and get_var() for
	 * "SELECT option_name FROM {options} WHERE option_name LIKE %s LIMIT 1".
	 * Not installed as $GLOBALS['wpdb'] by default; tests opt in.
	 */
	class WPMind_Test_WPDB {
		/** @var string */
		public $options = 'wp_options';

		/** @var list<string> Queries passed to get_var(). */
		public $queries = [];

		/** @var list<string> Raw LIKE patterns seen by prepare(). */
		public $like_args = [];

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ): string {
			$args = ( 1 === count( $args ) && is_array( $args[0] ) ) ? $args[0] : $args;
			foreach ( $args as $arg ) {
				$this->like_args[] = (string) $arg;
			}
			$i = 0;
			return (string) preg_replace_callback(
				'/%[sd]/',
				static function ( array $m ) use ( $args, &$i ): string {
					$value = $args[ $i++ ] ?? '';
					return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
				},
				$query
			);
		}

		/**
		 * @return string|null
		 */
		public function get_var( string $query ) {
			$this->queries[] = $query;
			if ( ! preg_match( "/option_name LIKE '((?:[^'\\\\]|\\\\.)*)'/", $query, $m ) ) {
				return null;
			}
			$pattern = stripslashes( $m[1] );
			$regex   = '';
			$len     = strlen( $pattern );
			for ( $k = 0; $k < $len; $k++ ) {
				$c = $pattern[ $k ];
				if ( '\\' === $c && $k + 1 < $len ) {
					$regex .= preg_quote( $pattern[ ++$k ], '/' );
				} elseif ( '%' === $c ) {
					$regex .= '.*';
				} elseif ( '_' === $c ) {
					$regex .= '.';
				} else {
					$regex .= preg_quote( $c, '/' );
				}
			}
			foreach ( array_keys( $GLOBALS['wpmind_test_options'] ) as $name ) {
				if ( preg_match( '/^' . $regex . '$/s', (string) $name ) ) {
					return (string) $name;
				}
			}
			return null;
		}
	}
}

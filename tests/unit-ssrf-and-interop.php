<?php
/**
 * 离线安全与互操作单元测试：SafeHttpClient（SSRF 守卫）与 SuiteIntegration（去跨仓私有 option）。
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$GLOBALS['wpmind_test_filters'] = array();
$GLOBALS['wpmind_test_options'] = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @var string */
		public $code;
		/** @var string */
		public $message;

		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code(): string {
			return $this->code;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		if ( isset( $GLOBALS['wpmind_test_filters'][ $hook ] ) && is_callable( $GLOBALS['wpmind_test_filters'][ $hook ] ) ) {
			return ( $GLOBALS['wpmind_test_filters'][ $hook ] )( $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['wpmind_test_options'] ) ? $GLOBALS['wpmind_test_options'][ $key ] : $default;
	}
}

require_once dirname( __DIR__ ) . '/includes/Provider/SafeHttpClient.php';

use WPMind\Provider\SafeHttpClient;

$failed = 0;
$assert = static function ( bool $cond, string $label ) use ( &$failed ): void {
	if ( $cond ) {
		echo "ok  {$label}\n";
	} else {
		$failed++;
		fwrite( STDERR, "FAIL {$label}\n" );
	}
};

// 1. 负向 SSRF 测试：云元数据 / 非法协议 / 未指定地址 / IPv6 链路本地与映射地址均被硬拦截
$blocked_urls = array(
	'AWS/GCP/Aliyun IMDS'       => 'http://169.254.169.254/latest/meta-data/',
	'Aliyun ECS IMDS'           => 'http://100.100.100.200/latest/meta-data/',
	'file:// scheme'            => 'file:///etc/passwd',
	'gopher:// scheme'          => 'gopher://127.0.0.1:6379/_INFO',
	'ftp:// scheme'             => 'ftp://example.org/file',
	'0.0.0.0 unspecified'       => 'http://0.0.0.0:8080/v1/models',
	'IPv6 link-local fe80::'    => 'http://[fe80::1]/meta',
	'IPv4-mapped metadata IPv6' => 'http://[::ffff:169.254.169.254]/latest/meta-data/',
	'GCP metadata hostname'     => 'http://metadata.google.internal/computeMetadata/v1/',
);
foreach ( $blocked_urls as $label => $url ) {
	$res = SafeHttpClient::request(
		$url,
		array(),
		'ollama', // 即使显式本地 provider 也绝不放行元数据或非法协议
		static function (): array {
			return array( 'transport' => 'safe' );
		},
		static function (): array {
			return array( 'transport' => 'local' );
		}
	);
	$assert( is_wp_error( $res ), "hard-blocks {$label}" );
}

// 2. 公网合法 HTTPS URL 走安全通道（safe_transport / wp_safe_remote_request）
$public_res = SafeHttpClient::get(
	'https://api.openai.com/v1/models',
	array(),
	'openai',
	static function ( string $url, array $args ): array {
		return array( 'transport' => 'safe', 'url' => $url, 'method' => $args['method'] ?? '' );
	},
	static function (): array {
		return array( 'transport' => 'local' );
	}
);
$assert(
	is_array( $public_res ) && $public_res['transport'] === 'safe' && $public_res['method'] === 'GET',
	'allows public https://api.openai.com/v1/models via safe transport'
);

// 3. 环回地址：默认 provider 被拒，显式本地 ollama 放行，filter 可显式放行
$loopback_denied = SafeHttpClient::get(
	'http://127.0.0.1:11434/api/tags',
	array(),
	'openai',
	static function (): array {
		return array( 'transport' => 'safe' );
	},
	static function (): array {
		return array( 'transport' => 'local' );
	}
);
$assert( is_wp_error( $loopback_denied ), 'blocks loopback 127.0.0.1 for non-local provider by default' );

$loopback_ollama = SafeHttpClient::get(
	'http://127.0.0.1:11434/api/tags',
	array(),
	'ollama',
	static function (): array {
		return array( 'transport' => 'safe' );
	},
	static function ( string $url ): array {
		return array( 'transport' => 'local', 'url' => $url );
	}
);
$assert(
	is_array( $loopback_ollama ) && $loopback_ollama['transport'] === 'local',
	'allows http://127.0.0.1:11434/api/tags for explicit local ollama provider'
);

$GLOBALS['wpmind_test_filters']['wpmind_allow_local_provider_hosts'] = static function (): bool {
	return true;
};
$loopback_filtered = SafeHttpClient::get(
	'http://localhost:11434/api/tags',
	array(),
	'custom',
	static function (): array {
		return array( 'transport' => 'safe' );
	},
	static function (): array {
		return array( 'transport' => 'local' );
	}
);
$assert(
	is_array( $loopback_filtered ) && $loopback_filtered['transport'] === 'local',
	'allows loopback when wpmind_allow_local_provider_hosts filter returns true'
);
$GLOBALS['wpmind_test_filters'] = array();

// 4. 静态契约校验：3 处调用方已接入 SafeHttpClient，SuiteIntegration 不再直读跨仓私有 option，wpmind.php 含 Tested up to: 7.2
$provider_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Provider/ProviderClient.php' );
$image_src    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Providers/Image/AbstractImageProvider.php' );
$lister_src   = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Provider/Catalog/RemoteModelLister.php' );
$suite_src    = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin/SuiteIntegration.php' );
$main_src     = (string) file_get_contents( dirname( __DIR__ ) . '/wpmind.php' );

$assert( strpos( $provider_src, 'SafeHttpClient::request(' ) !== false, 'ProviderClient uses SafeHttpClient::request' );
$assert( strpos( $image_src, 'SafeHttpClient::request(' ) !== false, 'AbstractImageProvider uses SafeHttpClient::request' );
$assert( strpos( $lister_src, 'SafeHttpClient::get(' ) !== false, 'RemoteModelLister uses SafeHttpClient::get' );
$assert( strpos( $suite_src, "get_option( 'wpslug_options'" ) === false, 'SuiteIntegration no longer reads wpslug_options' );
$assert( strpos( $suite_src, "get_option( 'wpicp_settings'" ) === false, 'SuiteIntegration no longer reads wpicp_settings' );
$assert( strpos( $suite_src, 'wpslug_is_available' ) !== false && strpos( $suite_src, 'wpicp_is_available' ) !== false, 'SuiteIntegration uses public interop probes' );
$assert( strpos( $main_src, 'Tested up to: 7.2' ) !== false, 'wpmind.php declares Tested up to: 7.2' );
$assert( strpos( $main_src, 'Update URI: https://updates.wenpai.net' ) !== false, 'wpmind.php keeps Update URI' );
$assert( strpos( $main_src, 'Plugin Name: WPMind' ) !== false, 'wpmind.php keeps Plugin Name' );

if ( $failed > 0 ) {
	fwrite( STDERR, "{$failed} failed\n" );
	exit( 1 );
}
echo "all passed\n";

<?php
/**
 * Standalone offline CLI test runner for G-WPMU-04:
 *   php tests/unit-multisite-pool-and-governance-tools.php
 *
 * Executes every test method in MultisitePoolAndGovernanceToolsTest without
 * requiring network access, WordPress database, or external services.
 *
 * @package WPMind\Tests
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

if ( ! class_exists( 'PHPUnit\Framework\TestCase' ) ) {
	$vendor_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
	if ( file_exists( $vendor_autoload ) ) {
		require_once $vendor_autoload;
	}
}

// Minimal TestCase polyfill when run on bare PHP without vendor/phpunit installed.
if ( ! class_exists( 'PHPUnit\Framework\TestCase' ) ) {
	// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Offline CLI fallback polyfill for bare PHP environments.
	eval(
		'namespace PHPUnit\Framework;
		abstract class TestCase {
			public static int $assertions = 0;
			protected function setUp(): void {}
			protected function tearDown(): void {}
			private static function fail( string $msg ): void { throw new \RuntimeException( $msg ); }
			public static function assertTrue( $cond, string $msg = "" ): void { ++self::$assertions; if ( true !== $cond ) self::fail( $msg ?: "Expected true" ); }
			public static function assertFalse( $cond, string $msg = "" ): void { ++self::$assertions; if ( false !== $cond ) self::fail( $msg ?: "Expected false" ); }
			public static function assertSame( $exp, $act, string $msg = "" ): void { ++self::$assertions; if ( $exp !== $act ) self::fail( ( $msg ? "$msg: " : "" ) . "Expected " . var_export( $exp, true ) . ", got " . var_export( $act, true ) ); }
			public static function assertNull( $val, string $msg = "" ): void { ++self::$assertions; if ( null !== $val ) self::fail( $msg ?: "Expected null" ); }
			public static function assertIsArray( $val, string $msg = "" ): void { ++self::$assertions; if ( ! is_array( $val ) ) self::fail( $msg ?: "Expected array" ); }
			public static function assertIsString( $val, string $msg = "" ): void { ++self::$assertions; if ( ! is_string( $val ) ) self::fail( $msg ?: "Expected string" ); }
			public static function assertNotEmpty( $val, string $msg = "" ): void { ++self::$assertions; if ( empty( $val ) ) self::fail( $msg ?: "Expected non-empty" ); }
			public static function assertCount( int $n, $arr, string $msg = "" ): void { ++self::$assertions; if ( count( $arr ) !== $n ) self::fail( $msg ?: "Expected count $n" ); }
			public static function assertContains( $needle, iterable $haystack, string $msg = "" ): void { ++self::$assertions; foreach ( $haystack as $v ) { if ( $v === $needle ) return; } self::fail( $msg ?: "Missing expected element" ); }
			public static function assertNotContains( $needle, iterable $haystack, string $msg = "" ): void { ++self::$assertions; foreach ( $haystack as $v ) { if ( $v === $needle ) self::fail( $msg ?: "Unexpected element present" ); } }
			public static function assertArrayHasKey( $key, array $arr, string $msg = "" ): void { ++self::$assertions; if ( ! array_key_exists( $key, $arr ) ) self::fail( $msg ?: "Missing key $key" ); }
			public static function assertArrayNotHasKey( $key, array $arr, string $msg = "" ): void { ++self::$assertions; if ( array_key_exists( $key, $arr ) ) self::fail( $msg ?: "Unexpected key $key" ); }
			public static function assertInstanceOf( string $cls, $obj, string $msg = "" ): void { ++self::$assertions; if ( ! ( $obj instanceof $cls ) ) self::fail( $msg ?: "Expected instance of $cls" ); }
			public static function assertStringContainsString( string $needle, string $haystack, string $msg = "" ): void { ++self::$assertions; if ( ! str_contains( $haystack, $needle ) ) self::fail( $msg ?: "Missing substring $needle" ); }
			public static function assertStringNotContainsString( string $needle, string $haystack, string $msg = "" ): void { ++self::$assertions; if ( str_contains( $haystack, $needle ) ) self::fail( $msg ?: "Forbidden substring $needle found" ); }
		}'
	);
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( string $format, ?int $timestamp = null ): string {
		return gmdate( $format, $timestamp ?? time() );
	}
}
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( string $key, string $group = '' ) {
		return $GLOBALS['wpmind_test_object_cache'][ $group ][ $key ] ?? false;
	}
}
if ( ! function_exists( 'wp_cache_set' ) ) {
	function wp_cache_set( string $key, $value, string $group = '', int $expire = 0 ): bool {
		unset( $expire );
		$GLOBALS['wpmind_test_object_cache'][ $group ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( string $key, string $group = '' ): bool {
		unset( $GLOBALS['wpmind_test_object_cache'][ $group ][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( string $url, array $args = [] ) {
		$args['method'] = 'POST';
		return wp_remote_request( $url, $args );
	}
}

// Register PSR-4 autoloader when running without vendor/autoload.php.
spl_autoload_register(
	static function ( string $class ): void {
		if ( 0 !== strncmp( 'WPMind\\', $class, 7 ) ) {
			return;
		}
		$file = WPMIND_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, 7 ) ) . '.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

require_once __DIR__ . '/Unit/MultisitePoolAndGovernanceToolsTest.php';
require_once __DIR__ . '/Unit/NetworkLedgerTableInitTest.php';

$passed = 0;
foreach ( [
	\WPMind\Tests\Unit\MultisitePoolAndGovernanceToolsTest::class,
	\WPMind\Tests\Unit\NetworkLedgerTableInitTest::class,
] as $suite_class ) {
	$suite = new $suite_class( 'standalone' );
	$ref   = new ReflectionClass( $suite );
	$setup = $ref->getMethod( 'setUp' );
	$tear  = $ref->getMethod( 'tearDown' );
	$setup->setAccessible( true );
	$tear->setAccessible( true );

	foreach ( $ref->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
		if ( ! str_starts_with( $method->getName(), 'test_' ) ) {
			continue;
		}
		$setup->invoke( $suite );
		try {
			$method->invoke( $suite );
			echo '[PASS] ' . $ref->getShortName() . '::' . $method->getName() . PHP_EOL;
			++$passed;
		} finally {
			$tear->invoke( $suite );
		}
	}
}

echo "G-WPMU-04 standalone offline unit suite OK ({$passed} test groups passed)." . PHP_EOL;

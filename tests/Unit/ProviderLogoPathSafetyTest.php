<?php
/**
 * Unit tests for WP 7.0 provider logo path containment & symlink fallback guard.
 *
 * @package WPMind
 */

declare(strict_types=1);

namespace WPMind\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPMind\Provider\Compat\ConnectorsBridge;
use WPMind\Providers\ProviderLogoPath;

final class ProviderLogoPathSafetyTest extends TestCase {

	private string $tmp_base = '';

	protected function setUp(): void {
		$this->tmp_base = sys_get_temp_dir() . '/wpmind-logo-test-' . uniqid( '', true );
		mkdir( $this->tmp_base . '/wp-content/plugins/wpmind/assets/images/providers', 0755, true );
		mkdir( $this->tmp_base . '/external-checkout/wpmind/assets/images/providers', 0755, true );
		file_put_contents( $this->tmp_base . '/wp-content/plugins/wpmind/assets/images/providers/deepseek.svg', '<svg/>' );
		file_put_contents( $this->tmp_base . '/external-checkout/wpmind/assets/images/providers/deepseek.svg', '<svg/>' );
		file_put_contents( $this->tmp_base . '/external-checkout/wpmind/assets/images/wpmind-logo.webp', 'webp' );
		symlink(
			$this->tmp_base . '/external-checkout/wpmind',
			$this->tmp_base . '/wp-content/plugins/wpmind-symlink'
		);
	}

	protected function tearDown(): void {
		if ( '' !== $this->tmp_base && is_dir( $this->tmp_base ) ) {
			$symlink = $this->tmp_base . '/wp-content/plugins/wpmind-symlink';
			if ( is_link( $symlink ) ) {
				unlink( $symlink );
			}
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->tmp_base, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $item ) {
				$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			rmdir( $this->tmp_base );
		}
	}

	public function test_accepts_logo_physically_inside_wp_plugin_dir(): void {
		$plugin_dir = $this->tmp_base . '/wp-content/plugins';
		$logo       = $plugin_dir . '/wpmind/assets/images/providers/deepseek.svg';

		self::assertSame(
			$logo,
			ProviderLogoPath::resolve( $logo, $plugin_dir, '' )
		);
	}

	public function test_returns_null_for_symlinked_checkout_outside_wp_plugin_dir(): void {
		$plugin_dir = $this->tmp_base . '/wp-content/plugins';

		// Case 1: __FILE__ resolves directly to external checkout directory.
		$external_logo = $this->tmp_base . '/external-checkout/wpmind/assets/images/providers/deepseek.svg';
		self::assertNull(
			ProviderLogoPath::resolve( $external_logo, $plugin_dir, '' )
		);

		// Case 2: Path appears under WP_PLUGIN_DIR via symlink, but realpath escapes it.
		$symlinked_logo = $plugin_dir . '/wpmind-symlink/assets/images/providers/deepseek.svg';
		self::assertNull(
			ProviderLogoPath::resolve( $symlinked_logo, $plugin_dir, '' )
		);
	}

	public function test_rejects_path_traversal_and_missing_files(): void {
		$plugin_dir = $this->tmp_base . '/wp-content/plugins';
		$traversal  = $plugin_dir . '/../../external-checkout/wpmind/assets/images/wpmind-logo.webp';

		self::assertNull(
			ProviderLogoPath::resolve( $traversal, $plugin_dir, '' )
		);
		self::assertNull(
			ProviderLogoPath::resolve( $plugin_dir . '/wpmind/missing.svg', $plugin_dir, '' )
		);
	}

	public function test_connectors_bridge_retains_plugins_url_logo_fallback(): void {
		$defs = ConnectorsBridge::get_connector_definitions();
		self::assertArrayHasKey( 'wenpai_cloud', $defs );
		self::assertArrayHasKey( 'logo_url', $defs['wenpai_cloud'] );
		self::assertStringContainsString( 'assets/images/', (string) $defs['wenpai_cloud']['logo_url'] );

		$src = (string) file_get_contents( WPMIND_PLUGIN_DIR . 'includes/Providers/WenpaiCloudProvider.php' );
		self::assertStringContainsString( 'ProviderLogoPath::resolve(', $src );
	}
}

<?php
/**
 * WenPai Cloud Bridge self-updater adapter for WPMind.
 *
 * Delegates Update URI checks, plugin details modal formatting, SHA-256 / Ed25519
 * integrity verification, and negative caching to
 * `\WenPai\PluginCore\Updater\UpdaterClient`, while preserving the global
 * `\WPMind_Updater` contract, `wpmind_updater_override` / `wenpai_updater_override`
 * takeover hooks, and `wp_kses_post()` sanitization on modal sections.
 *
 * @package  WPMind
 * @requires WordPress 6.4+
 * @requires PHP 8.1+
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

if ( class_exists( 'WPMind_Updater' ) ) {
	return;
}

/**
 * Thin global adapter wrapping `\WenPai\PluginCore\Updater\UpdaterClient`.
 */
class WPMind_Updater {

	/**
	 * Updater adapter version.
	 *
	 * @var string
	 */
	const VERSION = '1.2.0';

	/**
	 * Cloud Bridge base API URL.
	 *
	 * @var string
	 */
	const API_URL = 'https://updates.wenpai.net/api/v1';

	/**
	 * Default plugin homepage URL.
	 *
	 * @var string
	 */
	const PLUGIN_HOME_URL = 'https://wpcy.com/mind';

	/**
	 * Plugin basename (`wpmind/wpmind.php`).
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Plugin directory slug (`wpmind`).
	 *
	 * @var string
	 */
	private string $slug;

	/**
	 * Current installed plugin version.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Underlying Plugin Core UpdaterClient instance.
	 *
	 * @var \WenPai\PluginCore\Updater\UpdaterClient|null
	 */
	private ?\WenPai\PluginCore\Updater\UpdaterClient $client = null;

	/**
	 * Whether WordPress update hooks were registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Initialize updater and attach WordPress hooks unless overridden.
	 *
	 * @param string               $plugin_file Plugin basename.
	 * @param string               $version     Current installed plugin version.
	 * @param array<string, mixed> $options     Optional UpdaterClient overrides.
	 */
	public function __construct( string $plugin_file, string $version, array $options = [] ) {
		$this->plugin_file = ltrim( $plugin_file, '/\\' );
		$dir               = dirname( $this->plugin_file );
		$this->slug        = ( '' !== $dir && '.' !== $dir ) ? $dir : 'wpmind';
		$this->version     = $version;

		self::ensure_core_loaded();

		if ( class_exists( '\WenPai\PluginCore\Updater\UpdaterClient' ) ) {
			$defaults = [
				'slug'            => $this->slug,
				'home_url'        => self::PLUGIN_HOME_URL,
				'api_url'         => self::API_URL,
				'override_filter' => 'wpmind_updater_override',
				'brand_callback'  => [ __CLASS__, 'resolve_whitelabel_brand' ],
			];
			if ( defined( 'WPMIND_PLUGIN_DIR' ) ) {
				$defaults['plugins_root'] = dirname( rtrim( (string) WPMIND_PLUGIN_DIR, '/\\' ) );
			}

			if ( ! isset( $options['transport'] ) && function_exists( 'apply_filters' ) ) {
				$filtered_transport = apply_filters( 'wpmind_updater_http_transport', null, $this->slug );
				if ( is_callable( $filtered_transport ) ) {
					$defaults['transport'] = $filtered_transport;
				}
			}

			$this->client     = new \WenPai\PluginCore\Updater\UpdaterClient(
				$this->plugin_file,
				$this->version,
				array_merge( $defaults, $options )
			);
			$this->registered = $this->client->register();
			if ( $this->registered && function_exists( 'add_filter' ) ) {
				add_filter( 'plugins_api', [ $this, 'sanitize_plugin_info_result' ], 21, 3 );
			}
			return;
		}

		$is_overridden = false;
		if ( function_exists( 'apply_filters' ) ) {
			$is_overridden = (bool) apply_filters( 'wpmind_updater_override', false, $this->slug, $this->plugin_file );
			if ( ! $is_overridden ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite takeover hook.
				$is_overridden = (bool) apply_filters( 'wenpai_updater_override', false, $this->slug, $this->plugin_file );
			}
		}

		if ( ! $is_overridden && function_exists( 'add_filter' ) ) {
			add_filter( 'update_plugins_updates.wenpai.net', [ $this, 'check_update' ], 10, 4 );
			add_filter( 'plugins_api', [ $this, 'plugin_info' ], 20, 3 );
			$this->registered = true;
		}
	}

	/**
	 * Ensure bundled WenPai Plugin Core is registered and booted when available.
	 *
	 * @return void
	 */
	public static function ensure_core_loaded(): void {
		if ( class_exists( '\WenPai\PluginCore\Updater\UpdaterClient' ) ) {
			return;
		}
		$core_loader = dirname( __DIR__ ) . '/lib/wenpai-admin-ui/core/load.php';
		if ( is_readable( $core_loader ) ) {
			require_once $core_loader;
		}
		if (
			! class_exists( '\WenPai\PluginCore\Updater\UpdaterClient' )
			&& ! ( defined( 'WPINC' ) && function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' ) )
			&& function_exists( 'wenpai_plugin_core_boot' )
		) {
			wenpai_plugin_core_boot();
		}
	}

	/**
	 * Resolve active white-label brand name from SuiteIntegration when loaded.
	 *
	 * @return string
	 */
	public static function resolve_whitelabel_brand(): string {
		if ( class_exists( '\WPMind\Admin\SuiteIntegration', false ) ) {
			$display = \WPMind\Admin\SuiteIntegration::display();
			if ( ! empty( $display['whitelabel'] ) && '' !== trim( $display['brand'] ) ) {
				return trim( $display['brand'] );
			}
			return '';
		}
		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai suite display hook.
			$filtered = apply_filters( 'wenpai_plugin_display', [], 'wpmind' );
			if ( is_array( $filtered ) && ! empty( $filtered['brand'] ) && is_string( $filtered['brand'] ) ) {
				$brand = trim( $filtered['brand'] );
				if ( '' !== $brand && '文派心思' !== $brand && 'WPMind' !== $brand ) {
					return $brand;
				}
			}
		}
		return '';
	}

	/**
	 * Expose underlying Plugin Core UpdaterClient instance.
	 *
	 * @return \WenPai\PluginCore\Updater\UpdaterClient|null
	 */
	public function client(): ?\WenPai\PluginCore\Updater\UpdaterClient {
		return $this->client;
	}

	/**
	 * Whether update hooks were registered (false when yielded to override filter).
	 *
	 * @return bool
	 */
	public function is_registered(): bool {
		return $this->registered;
	}

	/**
	 * Check for plugin updates via Update URI (`update_plugins_updates.wenpai.net`).
	 *
	 * @param array<string, mixed>|object|false $update      Existing update payload.
	 * @param array<string, mixed>              $plugin_data Local plugin header data.
	 * @param string                            $plugin_file Plugin basename.
	 * @param string[]                          $locales     Installed locales.
	 * @return array<string, mixed>|object|false
	 */
	public function check_update( $update, array $plugin_data, string $plugin_file, array $locales ) {
		if ( $plugin_file !== $this->plugin_file || null === $this->client ) {
			return $update;
		}
		if ( ! isset( $plugin_data['Version'] ) || '' === trim( (string) $plugin_data['Version'] ) ) {
			$plugin_data['Version'] = $this->version;
		}
		return $this->client->check_update( $update, $plugin_data, $plugin_file, $locales );
	}

	/**
	 * Plugin details modal metadata (`plugins_api`) with `wp_kses_post()` sanitization.
	 *
	 * @param false|object|array<string, mixed> $result Existing result.
	 * @param string                            $action API action.
	 * @param object                            $args   Request arguments.
	 * @return false|object|array<string, mixed>
	 */
	public function plugin_info( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || (string) $args->slug !== $this->slug || null === $this->client ) {
			return $result;
		}
		$info = $this->client->plugin_info( $result, $action, $args );
		return $this->postprocess_plugin_info( $info );
	}

	/**
	 * Filter callback (`plugins_api`, priority 21): preserve remote description & sanitize HTML sections.
	 *
	 * @param false|object|array<string, mixed> $result Result returned by UpdaterClient.
	 * @param string                            $action API action.
	 * @param object                            $args   Request arguments.
	 * @return false|object|array<string, mixed>
	 */
	public function sanitize_plugin_info_result( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || (string) $args->slug !== $this->slug ) {
			return $result;
		}
		return $this->postprocess_plugin_info( $result );
	}

	/**
	 * Preserve non-empty remote description when fetched and sanitize all sections with `wp_kses_post()`.
	 *
	 * @param mixed $info Candidate `plugins_api` payload.
	 * @return mixed
	 */
	private function postprocess_plugin_info( $info ) {
		if ( ! is_object( $info ) || ! isset( $info->sections ) || ! is_array( $info->sections ) ) {
			return $info;
		}

		if ( function_exists( 'get_site_transient' ) ) {
			$remote = get_site_transient( 'wenpai_upd_inf_' . md5( $this->plugin_file ) );
			if ( is_array( $remote ) && '' === self::resolve_whitelabel_brand() && isset( $remote['name'] ) && is_string( $remote['name'] ) && '' !== trim( $remote['name'] ) ) {
				$info->name = trim( $remote['name'] );
			}
			if ( is_array( $remote ) && isset( $remote['sections']['description'] ) && is_string( $remote['sections']['description'] ) && '' !== trim( $remote['sections']['description'] ) ) {
				$raw_desc = $remote['sections']['description'];
				if ( class_exists( '\WenPai\PluginCore\Updater\UpdaterInfoFormatter' ) ) {
					$info->sections['description'] = \WenPai\PluginCore\Updater\UpdaterInfoFormatter::markdown_to_html( $raw_desc );
				} else {
					$info->sections['description'] = $raw_desc;
				}
			}
		}

		return self::sanitize_info_sections( $info );
	}

	/**
	 * Apply `wp_kses_post()` to every HTML section string on a `plugins_api` payload.
	 *
	 * @param mixed $info Candidate `plugins_api` payload.
	 * @return mixed
	 */
	public static function sanitize_info_sections( $info ) {
		if ( ! is_object( $info ) || ! isset( $info->sections ) || ! is_array( $info->sections ) ) {
			return $info;
		}
		$sanitized = [];
		foreach ( $info->sections as $key => $html ) {
			if ( ! is_string( $html ) ) {
				$sanitized[ $key ] = $html;
				continue;
			}
			if ( function_exists( 'wp_kses_post' ) ) {
				$sanitized[ $key ] = wp_kses_post( $html );
			} else {
				$clean             = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
				$sanitized[ $key ] = strip_tags( $clean, '<p><br><ul><ol><li><strong><em><code><pre><a><h1><h2><h3><h4><h5><h6><blockquote>' );
			}
		}
		$info->sections = $sanitized;
		return $info;
	}
}

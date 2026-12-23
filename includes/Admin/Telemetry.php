<?php
/**
 * D-54 Help Page opt-in zero-PII UsageBeacon and SuiteRegistrar controller for WPMind.
 *
 * Strictly opt-in (default OFF), zero PII, suppressed in white-label mode,
 * and targets https://updates.wenpai.net/api/v1/telemetry via WP-Cron only.
 *
 * @package WPMind\Admin
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WP_Error;
use WPMind\Core\EcoServices;
use WPMind\Core\ModuleLoader;
use WPMind\Failover\FailoverManager;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Multisite\MultisiteStore;
use WPMind\Multisite\NetworkPool;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates SuiteRegistrar registration, UsageBeacon cron, and Help page opt-in save flow.
 */
final class Telemetry {

	/**
	 * Non-autoload option key storing opt-in state (strictly false by default).
	 */
	public const OPT_IN_OPTION = 'wpmind_telemetry_opt_in';

	/**
	 * Admin-post action slug for Help page telemetry toggle form.
	 */
	public const POST_ACTION = 'wpmind_save_telemetry';

	/**
	 * Nonce action name for telemetry toggle form.
	 */
	public const NONCE_ACTION = 'wpmind_telemetry_opt_in';

	/**
	 * Official anonymous telemetry collector endpoint.
	 */
	public const ENDPOINT_URL = 'https://updates.wenpai.net/api/v1/telemetry';

	/**
	 * Whether admin_post handler has been registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Register admin_post handler idempotently.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'admin_post_' . self::POST_ACTION, [ self::class, 'handle_post_save' ] );
		self::$initialized = true;
	}

	/**
	 * Reset initialization flag for isolated unit tests.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
	}

	/**
	 * Whether user has explicitly opted into anonymous usage telemetry (default OFF).
	 *
	 * @return bool
	 */
	public static function is_opted_in(): bool {
		$val = function_exists( 'get_option' ) ? get_option( self::OPT_IN_OPTION, false ) : false;
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) ) {
			return 1 === $val;
		}
		if ( is_string( $val ) ) {
			return in_array( strtolower( trim( $val ) ), [ '1', 'true', 'yes', 'on' ], true );
		}
		return false;
	}

	/**
	 * Update opt-in preference (non-autoload) and reconcile UsageBeacon weekly cron.
	 *
	 * @param bool $enabled Desired opt-in state.
	 * @return bool
	 */
	public static function set_opt_in( bool $enabled ): bool {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPT_IN_OPTION, $enabled ? 1 : 0, false );
		}
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon( 'wpmind' );
			if ( null !== $beacon ) {
				$beacon->register_cron();
			}
		}
		return true;
	}

	/**
	 * Register WPMind with WenPai\PluginCore\Ecosystem\SuiteRegistrar (M1 + UsageBeacon).
	 *
	 * @return bool True when SuiteRegistrar was available and registered.
	 */
	public static function register_suite(): bool {
		EcoServices::ensure_core_loaded();
		if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			return false;
		}

		\WenPai\PluginCore\Ecosystem\SuiteRegistrar::register(
			[
				'slug'              => 'wpmind',
				'name'              => ( function_exists( 'did_action' ) && did_action( 'init' ) ) ? __( '文派心思', 'wpmind' ) : '文派心思',
				'plugin_name'       => 'WPMind',
				'version'           => defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '',
				'homepage_url'      => 'https://wpcy.com/mind',
				'docs_url'          => 'https://wpcy.com/document',
				'support_url'       => 'https://wpcy.com/support',
				'multisite_profile' => 'M1',
				'store'             => MultisiteStore::store(),
				'diagnostics'       => [ self::class, 'diagnostics_payload' ],
				'status'            => [ self::class, 'suite_status_payload' ],
				'telemetry'         => self::beacon_spec(),
			]
		);

		return true;
	}

	/**
	 * Build secret-free diagnostic payload consumed by SuiteRegistrar.
	 *
	 * @return array<string, mixed>
	 */
	public static function diagnostics_payload(): array {
		$modules      = class_exists( ModuleLoader::class ) ? ModuleLoader::instance()->get_modules() : [];
		$total_mods   = count( $modules );
		$enabled_mods = count(
			array_filter(
				$modules,
				static function ( array $mod ): bool {
					return ! empty( $mod['enabled'] );
				}
			)
		);

		$cloud       = SuiteIntegration::cloud_status();
		$cloud_ready = ! empty( $cloud['enabled'] ) && ! empty( $cloud['bound'] );
		$providers   = class_exists( FailoverManager::class ) ? FailoverManager::instance()->get_status_summary() : [];
		$online      = $cloud_ready ? 1 : 0;

		foreach ( $providers as $pid => $provider ) {
			if ( 'wenpai_cloud' === (string) $pid && ! empty( $cloud['enabled'] ) ) {
				continue;
			}
			$state = (string) ( $provider['state'] ?? '' );
			if ( 'healthy' === $state || 'closed' === $state ) {
				++$online;
			}
		}

		$ai_status = $online > 0
			? sprintf(
				/* translators: %d: online AI service count */
				__( '%d 项服务在线', 'wpmind' ),
				$online
			)
			: __( '待配置', 'wpmind' );

		return [
			'version' => defined( 'WPMIND_VERSION' ) ? (string) constant( 'WPMIND_VERSION' ) : '',
			'health'  => $online > 0 ? 'ok' : 'warn',
			'summary' => sprintf(
				/* translators: 1: enabled module count, 2: total module count, 3: AI service status */
				__( '%1$d/%2$d 模块 · %3$s', 'wpmind' ),
				$enabled_mods,
				$total_mods,
				$ai_status
			),
			'details' => [
				'modules_enabled' => $enabled_mods,
				'modules_total'   => $total_mods,
				'online_services' => $online,
				'cloud_enabled'   => ! empty( $cloud['enabled'] ),
				'multisite'       => NetworkPool::is_multisite_enabled(),
			],
		];
	}

	/**
	 * Build SuiteRegistrar service status payload from WPCY service status entry.
	 *
	 * @return array<string, string>
	 */
	public static function suite_status_payload(): array {
		$statuses = SuiteIntegration::filter_service_status( [] );
		$entry    = $statuses['wpmind'] ?? [];
		$raw      = isset( $entry['state'] ) ? (string) $entry['state'] : 'inactive';

		return [
			'status'       => 'off' === $raw ? 'inactive' : $raw,
			'summary'      => isset( $entry['summary'] ) ? (string) $entry['summary'] : '',
			'action_label' => isset( $entry['action_label'] ) ? (string) $entry['action_label'] : '',
			'action_url'   => isset( $entry['action_url'] ) ? (string) $entry['action_url'] : '',
		];
	}

	/**
	 * Build SuiteRegistrar telemetry spec array for UsageBeacon.
	 *
	 * @return array<string, mixed>
	 */
	public static function beacon_spec(): array {
		return [
			'endpoint'          => self::ENDPOINT_URL,
			'opt_in_option'     => self::OPT_IN_OPTION,
			'features_callback' => [ self::class, 'enabled_features' ],
		];
	}

	/**
	 * Return strictly zero-PII list of active feature slugs for UsageBeacon payload.
	 *
	 * @return list<string>
	 */
	public static function enabled_features(): array {
		$features = [];
		$cloud_on = function_exists( 'get_option' ) ? (string) get_option( 'wpmind_cloud_enabled', '0' ) : '0';
		if ( '1' === $cloud_on ) {
			$features[] = 'cloud_enabled';
		}

		$cache_on = function_exists( 'get_option' ) ? (string) get_option( 'wpmind_exact_cache_enabled', '1' ) : '1';
		if ( '1' === $cache_on ) {
			$features[] = 'exact_cache';
		}

		if ( class_exists( BudgetManager::class ) ) {
			$budget = BudgetManager::instance()->get_settings();
			if ( ! empty( $budget['enabled'] ) ) {
				$features[] = 'budget_guard';
			}
		}

		if ( class_exists( ModuleLoader::class ) ) {
			foreach ( ModuleLoader::instance()->get_modules() as $mod_id => $mod ) {
				if ( ! empty( $mod['enabled'] ) ) {
					$slug = sanitize_key( (string) $mod_id );
					if ( '' !== $slug ) {
						$features[] = 'module_' . $slug;
					}
				}
			}
		}

		if ( NetworkPool::is_multisite_enabled() ) {
			$features[] = 'multisite_m1';
		}

		return array_values( array_unique( $features ) );
	}

	/**
	 * Build the D-54 help_page() telemetry_opt_in configuration array.
	 *
	 * @param array<string, mixed> $display Resolved plugin display metadata.
	 * @return array<string, mixed>
	 */
	public static function help_page_config( array $display ): array {
		$action_url = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';
		$nonce      = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::NONCE_ACTION ) : '';

		return [
			'enabled'        => self::is_opted_in(),
			'option_name'    => self::OPT_IN_OPTION,
			'action_url'     => $action_url,
			'ajax_action'    => self::POST_ACTION,
			'nonce'          => $nonce,
			'nonce_name'     => '_wpnonce',
			'endpoint_label' => 'updates.wenpai.net',
			'whitelabel'     => ! empty( $display['whitelabel'] ),
			'hide_links'     => ! empty( $display['hide_links'] ) || ! empty( $display['whitelabel'] ),
		];
	}

	/**
	 * Validate capability + nonce and persist telemetry opt-in preference.
	 *
	 * @param array<string, mixed> $post Unslashed POST payload.
	 * @return array{saved: bool, enabled: bool}|WP_Error
	 */
	public static function process_post_save( array $post ) {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpmind_telemetry_forbidden',
				__( '您没有足够权限修改此设置。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$nonce = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] )
			? trim( $post['_wpnonce'] )
			: '';

		if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || false === wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new WP_Error(
				'wpmind_telemetry_bad_nonce',
				__( '安全校验失败，请刷新页面后重试。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$raw_val = isset( $post[ self::OPT_IN_OPTION ] ) ? sanitize_text_field( (string) $post[ self::OPT_IN_OPTION ] ) : '0';
		$enabled = in_array( strtolower( trim( $raw_val ) ), [ '1', 'true', 'yes', 'on' ], true );
		self::set_opt_in( $enabled );

		return [
			'saved'   => true,
			'enabled' => $enabled,
		];
	}

	/**
	 * Handle admin-post.php submission from the Help page telemetry opt-in card.
	 *
	 * @return void
	 */
	public static function handle_post_save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is strictly verified inside process_post_save().
		$raw_post = wp_unslash( $_POST );
		$result   = self::process_post_save( $raw_post );

		if ( is_wp_error( $result ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html( $result->get_error_message() ), '', [ 'response' => 403 ] );
			}
			return;
		}

		$target = AdminPage::url(
			[
				'tab'              => 'help',
				'settings-updated' => 'true',
			]
		);
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $target );
			exit;
		}
	}
}

<?php
/**
 * AJAX 控制器
 *
 * 处理所有 WPMind 后台 AJAX 请求。
 *
 * @package WPMind\Admin
 * @since 3.3.0
 */

declare( strict_types=1 );

namespace WPMind\Admin;

// 防止直接访问.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX 控制器类
 *
 * @since 3.3.0
 */
final class AjaxController {

	use Ajax\CloudAndProviderAjaxTrait;
	use Ajax\HealthAndCostAjaxTrait;
	use Ajax\RoutingAndTransferAjaxTrait;

	/**
	 * Singleton instance.
	 *
	 * @var AjaxController|null
	 */
	private static ?AjaxController $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return AjaxController
	 */
	public static function instance(): AjaxController {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {}

	/**
	 * Register AJAX hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_wpmind_test_connection', [ $this, 'ajax_test_connection' ] );
		add_action( 'wp_ajax_wpmind_rotate_key', [ $this, 'ajax_rotate_key' ] );
		add_action( 'wp_ajax_wpmind_test_image_connection', [ $this, 'ajax_test_image_connection' ] );
		add_action( 'wp_ajax_wpmind_get_provider_status', [ $this, 'ajax_get_provider_status' ] );
		add_action( 'wp_ajax_wpmind_reset_circuit_breaker', [ $this, 'ajax_reset_circuit_breaker' ] );
		add_action( 'wp_ajax_wpmind_get_usage_stats', [ $this, 'ajax_get_usage_stats' ] );
		// wpmind_clear_usage_stats is handled by CostControlModule.
		add_action( 'wp_ajax_wpmind_save_budget_settings', [ $this, 'ajax_save_budget_settings' ] );
		add_action( 'wp_ajax_wpmind_get_budget_status', [ $this, 'ajax_get_budget_status' ] );
		add_action( 'wp_ajax_wpmind_get_analytics_data', [ $this, 'ajax_get_analytics_data' ] );
		add_action( 'wp_ajax_wpmind_get_routing_status', [ $this, 'ajax_get_routing_status' ] );
		add_action( 'wp_ajax_wpmind_set_routing_strategy', [ $this, 'ajax_set_routing_strategy' ] );
		add_action( 'wp_ajax_wpmind_route_request', [ $this, 'ajax_route_request' ] );
		add_action( 'wp_ajax_wpmind_set_provider_priority', [ $this, 'ajax_set_provider_priority' ] );
		add_action( 'wp_ajax_wpmind_export_diagnostics', [ $this, 'ajax_export_diagnostics' ] );
		add_action( 'wp_ajax_wpmind_export_provider_config', [ $this, 'ajax_export_provider_config' ] );
		add_action( 'wp_ajax_wpmind_import_provider_config', [ $this, 'ajax_import_provider_config' ] );
		add_action( 'wp_ajax_wpmind_fetch_models', [ $this, 'ajax_fetch_models' ] );
		add_action( 'wp_ajax_wpmind_cloud_refresh', [ $this, 'ajax_cloud_refresh' ] );
		add_action( 'wp_ajax_wpmind_provision_from_wpcy', [ $this, 'ajax_provision_from_wpcy' ] );
		add_action( 'wp_ajax_wpmind_redeem_card', [ $this, 'ajax_redeem_card' ] );
		// GEO settings are handled by GeoModule.
	}
}

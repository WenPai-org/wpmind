<?php
/**
 * Admin AJAX controller.
 *
 * @package WPMind\Admin
 * @since 3.3.0
 */

declare(strict_types=1);

namespace WPMind\Admin;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\Catalog\RemoteModelLister;
use WPMind\Provider\Secrets;
use WPMind\Provider\Health\HealthChecker;
use WPMind\Provider\KeyRotation;
use WPMind\Provider\Diagnostics;
use WPMind\Provider\ConfigTransfer;
use WPMind\WPMind;
use WPMind\Core\ModuleLoader;
use WPMind\ErrorHandler;
use WPMind\Failover\FailoverManager;
use WPMind\Routing\IntelligentRouter;
use WPMind\Routing\RoutingContext;
use WPMind\Modules\CostControl\UsageTracker;
use WPMind\Modules\CostControl\BudgetManager;
use WPMind\Modules\CostControl\BudgetChecker;
use WPMind\Modules\Analytics\AnalyticsManager;

require_once __DIR__ . '/AjaxProvidersTrait.php';
require_once __DIR__ . '/AjaxOperationsTrait.php';

/**
 * Class AjaxController
 */
final class AjaxController {

	use AjaxProvidersTrait;
	use AjaxOperationsTrait;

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
		// GEO settings are handled by GeoModule.
	}
}

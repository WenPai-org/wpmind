<?php
/**
 * MCP Gateway bootstrap and Ability registration.
 *
 * @package WPMind\MCP
 * @since 4.0.0
 */

declare(strict_types=1);

namespace WPMind\MCP;

use WP_Error;
use WPMind\MCP\Gateway\GatewayAbilitiesTrait;
use WPMind\MCP\Gateway\GatewaySchemaTrait;

/**
 * Class Gateway
 */
final class Gateway {

	use GatewayAbilitiesTrait;
	use GatewaySchemaTrait;

	/**
	 * Ability category slug.
	 */
	private const ABILITY_CATEGORY = 'wpmind-ai-gateway';

	/**
	 * Singleton instance.
	 *
	 * @var Gateway|null
	 */
	private static ?Gateway $instance = null;

	/**
	 * Whether gateway hooks are initialized.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Registered ability names.
	 *
	 * @var array<string>
	 */
	private array $ability_names = [];

	/**
	 * Get singleton instance.
	 *
	 * @return Gateway
	 */
	public static function instance(): Gateway {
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
	 * Content abilities category slug (registered by content modules).
	 */
	private const CONTENT_ABILITY_CATEGORY = 'wpmind-content';

	/**
	 * Known content ability names fallback when wp_get_abilities() is unavailable.
	 *
	 * @var list<string>
	 */
	private const KNOWN_CONTENT_ABILITIES = [
		'wpmind/auto-meta-preview',
		'wpmind/media-alt-text-preview',
	];

	/**
	 * Register MCP Gateway hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		/**
		 * Master switch for WPMind MCP Gateway & Abilities registration.
		 *
		 * @since 0.14.0
		 * @param bool $enabled Whether MCP Gateway is enabled.
		 */
		if ( ! (bool) apply_filters( 'wpmind_mcp_enabled', true ) ) {
			return;
		}

		add_filter( 'mcp_adapter_default_server_config', [ $this, 'filter_server_config' ] );
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_ability_categories' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
		add_action( 'mcp_adapter_init', [ $this, 'register_server' ] );

		$this->initialized = true;
	}

	/**
	 * Filter MCP server config.
	 *
	 * @param array $config Server config.
	 * @return array
	 */
	public function filter_server_config( array $config ): array {
		$config['name']    = 'wpmind-mcp';
		$config['version'] = WPMIND_VERSION;

		return $config;
	}

	/**
	 * Register gateway ability category.
	 *
	 * @return void
	 */
	public function register_ability_categories(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::ABILITY_CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::ABILITY_CATEGORY,
			[
				'label'       => __( 'WPMind AI Gateway', 'wpmind' ),
				'description' => __( 'AI routing, provider health, usage and budget control abilities.', 'wpmind' ),
			]
		);
	}

	/**
	 * Register WPMind abilities when Abilities API is available.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! (bool) apply_filters( 'wpmind_mcp_enabled', true ) ) {
			return;
		}

		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$definitions         = $this->get_ability_definitions();
		$this->ability_names = [];

		foreach ( $definitions as $ability_name => $definition ) {
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( $ability_name ) ) {
				$this->ability_names[] = $ability_name;
				continue;
			}

			$ability = wp_register_ability( $ability_name, $definition );
			if ( null === $ability ) {
				do_action( 'wpmind_mcp_gateway_ability_registration_failed', $ability_name, $definition );
				continue;
			}

			$this->ability_names[] = $ability_name;
		}
	}

	/**
	 * Register MCP server when adapter is initialized.
	 *
	 * @param mixed $adapter MCP adapter instance.
	 * @return void
	 */
	public function register_server( $adapter ): void {
		if ( ! (bool) apply_filters( 'wpmind_mcp_enabled', true ) ) {
			return;
		}

		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}

		if ( class_exists( '\WP_Abilities_Registry' ) ) {
			\WP_Abilities_Registry::get_instance();
		}

		if ( empty( $this->ability_names ) ) {
			$this->ability_names = $this->get_registered_ability_names();
		}

		$server_abilities = array_values(
			array_unique(
				array_merge(
					$this->ability_names,
					$this->get_registered_content_ability_names()
				)
			)
		);

		if ( empty( $server_abilities ) ) {
			do_action( 'wpmind_mcp_gateway_registration_failed', 'No abilities registered for gateway.' );
			return;
		}

		$transports = [];
		if ( class_exists( '\WP\MCP\Transport\HttpTransport' ) ) {
			$transports[] = \WP\MCP\Transport\HttpTransport::class;
		}

		try {
			$adapter->create_server(
				'wpmind-ai-gateway',
				'wpmind',
				'mcp',
				'WPMind AI Gateway',
				'Intelligent AI routing with multi-provider support',
				WPMIND_VERSION,
				$transports,
				null,
				$server_abilities
			);

			do_action( 'wpmind_mcp_gateway_registered', $server_abilities );
			return;
		} catch ( \ArgumentCountError $error ) {
			// Backward-compatible fallback for older adapter signatures.
			do_action( 'wpmind_mcp_gateway_adapter_fallback', $error->getMessage() );
		} catch ( \Throwable $error ) {
			do_action( 'wpmind_mcp_gateway_registration_failed', $error->getMessage() );
			return;
		}

		try {
			$adapter->create_server(
				'wpmind-ai-gateway',
				'wpmind',
				'mcp'
			);

			do_action( 'wpmind_mcp_gateway_registered', $server_abilities );
		} catch ( \Throwable $error ) {
			do_action( 'wpmind_mcp_gateway_registration_failed', $error->getMessage() );
		}
	}

	/**
	 * Permission callback for read-only MCP abilities.
	 *
	 * @param mixed ...$args Callback args.
	 * @return bool
	 */
	public function can_read_gateway_data( ...$args ): bool {
		unset( $args );

		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission callback for write MCP abilities.
	 *
	 * @param mixed ...$args Callback args.
	 * @return bool
	 */
	public function can_manage_gateway( ...$args ): bool {
		unset( $args );

		return current_user_can( 'manage_options' );
	}

	/**
	 * Check if WordPress Abilities API is available.
	 *
	 * @return bool
	 */
	private function is_abilities_api_available(): bool {
		return function_exists( 'wp_register_ability' );
	}

}

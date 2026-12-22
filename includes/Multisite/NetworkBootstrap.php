<?php
/**
 * Multisite runtime hook bootstrap for WPMind.
 *
 * Registers Network Admin hooks, lazy base_prefix ledger upgrades, subsite
 * anti-rebind / zero-leakage option guards, X-Mind-Subsite-ID HTTP header
 * injection, and optional wp_ai_client_prevent_prompt subsite over-quota guard.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

use WPMind\Provider\EndpointRepository;
use WPMind\Provider\WenpaiCloud;

/**
 * Coordinates Multisite runtime hooks without polluting single-site behavior.
 */
final class NetworkBootstrap {

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Initialize Multisite hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}

		add_action( 'network_admin_menu', [ NetworkAdminPage::class, 'register_menu' ] );
		add_action( 'network_admin_edit_' . NetworkAdminPage::EDIT_ACTION, [ NetworkAdminPage::class, 'handle_save' ] );
		add_action( 'admin_init', [ self::class, 'maybe_upgrade_ledger' ], 5 );

		if ( function_exists( 'register_activation_hook' ) && defined( 'WPMIND_PLUGIN_FILE' ) ) {
			register_activation_hook( (string) constant( 'WPMIND_PLUGIN_FILE' ), [ self::class, 'on_plugin_activate' ] );
		}

		// Mark network-locked provider IDs (IDs only, never secret keys) so subsite UI hides key inputs.
		add_filter( 'wpmind_locked_providers', [ self::class, 'filter_locked_provider_ids' ] );

		// Subsite anti-rebind & anti-SSRF guards on local endpoint options.
		add_filter( 'pre_update_option_' . EndpointRepository::OPTION, [ self::class, 'guard_subsite_endpoints_option' ], 10, 2 );
		add_filter( 'pre_update_option_' . EndpointRepository::V2_OPTION, [ self::class, 'guard_subsite_v2_option' ], 10, 2 );
		add_filter( 'pre_update_option_' . WenpaiCloud::OPTION_TOKEN, [ self::class, 'guard_subsite_cloud_scalar' ], 10, 2 );
		add_filter( 'pre_update_option_' . WenpaiCloud::OPTION_BASE_URL, [ self::class, 'guard_subsite_cloud_scalar' ], 10, 2 );

		// Fallback WP HTTP header filter for outbound requests to mind-api.wenpai.net.
		add_filter( 'http_request_args', [ self::class, 'filter_http_request_args' ], 10, 2 );

		// Optional WP 7.0+ Core AI Client prompt & WP 7.2+ embedding guards for over-quota subsites in Multisite.
		add_filter( 'wp_ai_client_prevent_prompt', [ self::class, 'filter_prevent_prompt' ], 10, 2 );
		add_filter( 'wp_ai_client_prevent_embedding', [ self::class, 'filter_prevent_embedding' ], 10, 2 );

		// MULTISITE-STD-2026-20 M1: wp_delete_site cleanup and server-side lock tamper protection.
		// Defer PluginCore boot until after plugins_loaded@1 SemVer arbitration in live WordPress.
		if ( defined( 'WPINC' ) && function_exists( 'add_action' ) && function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' ) ) {
			add_action( 'plugins_loaded', [ MultisiteStore::class, 'register_cleanup_hook' ], 12 );
		} else {
			MultisiteStore::register_cleanup_hook();
		}
		foreach ( [
			'wpmind_default_provider',
			'wpmind_request_timeout',
			'wpmind_cloud_mode',
			'wpmind_exact_cache_enabled',
			'wpmind_exact_cache_default_ttl',
		] as $m1_scalar_option ) {
			add_filter(
				'pre_update_option_' . $m1_scalar_option,
				[ MultisiteStore::class, 'enforce_subsite_option_save' ],
				10,
				3
			);
		}
		add_filter( 'pre_update_option_wpmind_routing_settings', [ MultisiteStore::class, 'enforce_subsite_routing_save' ], 10, 2 );
		add_filter( 'pre_update_option_wpmind_budget_settings', [ MultisiteStore::class, 'enforce_subsite_budget_save' ], 10, 2 );

		self::$initialized = true;
	}

	/**
	 * Reset hook initialization state (for unit tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$initialized = false;
		MultisiteStore::reset_for_tests();
	}

	/**
	 * Action wrapper for NetworkLedger::maybe_upgrade().
	 *
	 * @return void
	 */
	public static function maybe_upgrade_ledger(): void {
		NetworkLedger::maybe_upgrade();
	}

	/**
	 * Activation hook handler ensuring network ledger tables exist on network activation.
	 *
	 * @param mixed $network_wide Whether the plugin is being activated network-wide.
	 * @return void
	 */
	public static function on_plugin_activate( $network_wide = false ): void {
		$is_network_wide = (bool) $network_wide;
		if ( $is_network_wide || NetworkPool::is_multisite_enabled() ) {
			NetworkLedger::maybe_upgrade( $is_network_wide );
		}
	}

	/**
	 * Append network-locked provider IDs (without secrets) to wpmind_locked_providers.
	 *
	 * @param mixed $locked Existing locked list or map.
	 * @return array<int|string, mixed>
	 */
	public static function filter_locked_provider_ids( $locked ): array {
		$locked = is_array( $locked ) ? $locked : [];
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return $locked;
		}

		foreach ( NetworkPool::locked_provider_ids() as $provider_id ) {
			if ( ! array_key_exists( $provider_id, $locked ) && ! in_array( $provider_id, $locked, true ) ) {
				$locked[] = $provider_id;
			}
		}

		return $locked;
	}

	/**
	 * Prevent subsites from saving/rebinding API keys or custom_base_url on network-locked providers.
	 *
	 * @param mixed $new_value Candidate wpmind_custom_endpoints option value.
	 * @param mixed $old_value Previous wpmind_custom_endpoints option value.
	 * @return mixed
	 */
	public static function guard_subsite_endpoints_option( $new_value, $old_value ) {
		if ( ! NetworkPool::is_multisite_enabled() || ! is_array( $new_value ) ) {
			return $new_value;
		}

		$old_arr = is_array( $old_value ) ? $old_value : [];

		foreach ( $new_value as $provider_id => $entry ) {
			if ( ! is_string( $provider_id ) || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! NetworkPool::is_subsite_rebind_blocked( $provider_id ) ) {
				continue;
			}

			$prev_entry       = is_array( $old_arr[ $provider_id ] ?? null ) ? $old_arr[ $provider_id ] : [];
			$entry['api_key'] = is_string( $prev_entry['api_key'] ?? null ) ? $prev_entry['api_key'] : '';
			$entry['enabled'] = ! empty( $prev_entry['enabled'] );
			unset( $entry['custom_base_url'] );
			if ( isset( $prev_entry['custom_base_url'] ) && is_string( $prev_entry['custom_base_url'] ) && '' !== $prev_entry['custom_base_url'] ) {
				$entry['custom_base_url'] = $prev_entry['custom_base_url'];
			}
			$new_value[ $provider_id ] = $entry;
		}

		return $new_value;
	}

	/**
	 * Prevent subsites from writing custom_base_url into v2 option for network-locked providers.
	 *
	 * @param mixed $new_value Candidate wpmind_custom_endpoints_v2 value.
	 * @param mixed $old_value Previous wpmind_custom_endpoints_v2 value.
	 * @return mixed
	 */
	public static function guard_subsite_v2_option( $new_value, $old_value ) {
		if ( ! NetworkPool::is_multisite_enabled() || ! is_array( $new_value ) || ! is_array( $new_value['providers'] ?? null ) ) {
			return $new_value;
		}

		$old_providers = is_array( $old_value ) && is_array( $old_value['providers'] ?? null ) ? $old_value['providers'] : [];
		foreach ( $new_value['providers'] as $provider_id => $entry ) {
			if ( ! is_string( $provider_id ) || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! NetworkPool::is_subsite_rebind_blocked( $provider_id ) ) {
				continue;
			}

			$prev                                   = is_array( $old_providers[ $provider_id ] ?? null ) ? $old_providers[ $provider_id ] : [];
			$entry['custom_base_url']               = is_string( $prev['custom_base_url'] ?? null ) ? $prev['custom_base_url'] : '';
			$entry['enabled']                       = ! empty( $prev['enabled'] );
			$new_value['providers'][ $provider_id ] = $entry;
		}

		return $new_value;
	}

	/**
	 * Prevent subsites from rebinding Wenpai Cloud token or base URL when network-locked.
	 *
	 * @param mixed $new_value Candidate option value.
	 * @param mixed $old_value Previous option value.
	 * @return mixed
	 */
	public static function guard_subsite_cloud_scalar( $new_value, $old_value ) {
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return $new_value;
		}

		if ( NetworkPool::is_subsite_rebind_blocked( WenpaiCloud::PROVIDER_ID ) ) {
			return $old_value;
		}

		return $new_value;
	}

	/**
	 * Attach X-Mind-Subsite-ID to any WP HTTP request targeting mind-api.wenpai.net in Multisite.
	 *
	 * @param array<string, mixed> $parsed_args Request args.
	 * @param string               $url         Request URL.
	 * @return array<string, mixed>
	 */
	public static function filter_http_request_args( array $parsed_args, string $url ): array {
		if ( ! NetworkPool::should_send_subsite_header( '', $url ) ) {
			return $parsed_args;
		}

		$headers                = is_array( $parsed_args['headers'] ?? null ) ? $parsed_args['headers'] : [];
		$parsed_args['headers'] = NetworkPool::maybe_inject_subsite_header( '', $url, $headers );

		return $parsed_args;
	}

	/**
	 * Optional wp_ai_client_prevent_prompt filter blocking over-quota Multisite subsites.
	 *
	 * Never blocks single-site prompts or unconfigured networks.
	 *
	 * @param bool  $prevent        Current prevent state.
	 * @param mixed $prompt_builder Optional WP_AI_Client_Prompt_Builder instance.
	 * @return bool
	 */
	public static function filter_prevent_prompt( $prevent, $prompt_builder = null ): bool {
		return self::evaluate_core_ai_prevent( $prevent, $prompt_builder, 'wp_core_ai', 'wpmind_multisite_prompt_prevented' );
	}

	/**
	 * Optional wp_ai_client_prevent_embedding filter blocking over-quota Multisite subsites (WP 7.2+).
	 *
	 * Never blocks single-site embedding calls or unconfigured networks.
	 *
	 * @param bool  $prevent           Current prevent state.
	 * @param mixed $embedding_builder Optional WP_AI_Client_Embedding_Builder instance.
	 * @return bool
	 */
	public static function filter_prevent_embedding( $prevent, $embedding_builder = null ): bool {
		return self::evaluate_core_ai_prevent( $prevent, $embedding_builder, 'wp_core_embedding', 'wpmind_multisite_embedding_prevented' );
	}

	/**
	 * Shared Multisite over-quota prevention evaluator for Core AI Client prompt/embedding hooks.
	 *
	 * @param mixed  $prevent     Current prevent state.
	 * @param mixed  $builder     Optional WP AI Client builder instance.
	 * @param string $context     Usage context tag.
	 * @param string $action_hook Action hook fired when execution is prevented.
	 * @return bool
	 */
	private static function evaluate_core_ai_prevent( $prevent, $builder, string $context, string $action_hook ): bool {
		if ( (bool) $prevent ) {
			return true;
		}

		if ( ! NetworkPool::is_multisite_enabled() ) {
			return false;
		}

		$policy = NetworkPool::get_policy();
		if ( empty( $policy['prevent_core_prompt_on_exceeded'] ) ) {
			return false;
		}

		$provider_id = self::extract_prompt_provider_id( $builder );

		if ( class_exists( '\WPMind\Modules\CostControl\BudgetChecker' ) ) {
			$decision = \WPMind\Modules\CostControl\BudgetChecker::instance()->can_make_request( $provider_id, $context );
			if ( empty( $decision['allowed'] ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Validated wpmind_* hook.
				do_action( $action_hook, $decision, NetworkPool::current_blog_id() );
				return true;
			}
			return false;
		}

		$quota = NetworkLedger::evaluate_multisite_quota();
		if ( ! empty( $quota['exceeded'] ) && 'disable' === ( $quota['mode'] ?? 'disable' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Validated wpmind_* hook.
			do_action( $action_hook, $quota, NetworkPool::current_blog_id() );
			return true;
		}

		return false;
	}

	/**
	 * Best-effort extraction of target provider ID from a WP AI Client prompt builder.
	 *
	 * @param mixed $prompt_builder Prompt builder object.
	 * @return string
	 */
	private static function extract_prompt_provider_id( $prompt_builder ): string {
		if ( ! is_object( $prompt_builder ) ) {
			return '';
		}

		foreach ( [ 'getProviderId', 'get_provider_id', 'providerId' ] as $method ) {
			if ( method_exists( $prompt_builder, $method ) ) {
				try {
					$val = $prompt_builder->$method();
					if ( is_string( $val ) && '' !== trim( $val ) ) {
						return sanitize_key( $val );
					}
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
					// Ignore incompatible builder inspection errors.
				}
			}
		}

		return '';
	}
}

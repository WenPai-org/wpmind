<?php
/**
 * WPMind 套件白标与 WP 7.2 / MCP 诊断 Trait.
 *
 * @package WPMind\Admin\SuiteIntegration
 */

declare( strict_types=1 );

namespace WPMind\Admin\SuiteIntegration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 白标检测、WPBee 伴生状态与 WP 7.2 MCP 诊断条目构建.
 */
trait DiagnosticsTrait {

	/**
	 * Determine whether white-label link and vendor hiding is active.
	 *
	 * Checks `SuiteIntegration::display()['whitelabel']` (including `WPCY_WHITELABEL`,
	 * `WPCY_WHITELABEL_HIDE_LINKS`, and `wenpai_plugin_display`) as well as
	 * `wenpai_admin_ui_whitelabel_config`.
	 *
	 * @return bool
	 */
	public static function is_whitelabel_hidden(): bool {
		if ( ! empty( self::display()['whitelabel'] ) ) {
			return true;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$wl_config = apply_filters(
				'wenpai_admin_ui_whitelabel_config', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared WenPai admin UI hook.
				[
					'active'     => false,
					'hide_links' => false,
				],
				'wpmind',
				[]
			);
			if ( is_array( $wl_config ) && ( ! empty( $wl_config['hide_links'] ) || ! empty( $wl_config['active'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Detect whether WPBee (文派小蜜蜂) is installed and active.
	 *
	 * @return bool
	 */
	public static function is_wpbee_active(): bool {
		return self::is_companion_active(
			[ 'wpbee/wpbee.php', 'wpbee-connect/wpbee-connect.php' ],
			[ 'WPBEE_VERSION', 'WPBEE_CONNECT_VERSION' ],
			[ 'WPBee_Connect_Admin' ]
		);
	}

	/**
	 * Check whether WPBee external MCP tools are enabled (`wpbee_connect_allow_external`).
	 *
	 * Defaults to enabled (`'1'`) when the option has not been explicitly turned off.
	 *
	 * @return bool
	 */
	public static function is_wpbee_external_enabled(): bool {
		$raw = function_exists( 'get_option' ) ? get_option( 'wpbee_connect_allow_external', '1' ) : '1';
		if ( is_bool( $raw ) ) {
			return $raw;
		}
		if ( is_int( $raw ) || is_float( $raw ) ) {
			return 0 !== (int) $raw;
		}
		$val = strtolower( trim( (string) $raw ) );
		return ! in_array( $val, [ '', '0', 'false', 'no', 'off' ], true );
	}

	/**
	 * Resolve WPBee admin settings URL via `Wenpai_Admin_Menu::plugin_url('wpbee')`.
	 *
	 * @return string
	 */
	public static function wpbee_settings_url(): string {
		if ( ! class_exists( 'Wenpai_Admin_Menu', false ) && defined( 'WPMIND_PLUGIN_DIR' ) ) {
			$kit_loader = WPMIND_PLUGIN_DIR . 'lib/wenpai-admin-ui/php/load.php';
			if ( ! function_exists( 'wenpai_admin_ui_boot' ) && is_readable( $kit_loader ) ) {
				require_once $kit_loader;
			}
			if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
				wenpai_admin_ui_boot();
			}
		}
		if ( class_exists( 'Wenpai_Admin_Menu', false ) && function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
			$url = (string) \Wenpai_Admin_Menu::plugin_url( 'wpbee' );
			if ( '' !== $url ) {
				return $url;
			}
			$direct = (string) \Wenpai_Admin_Menu::url( 'wpbee' );
			if ( '' !== $direct ) {
				return $direct;
			}
		}
		if ( function_exists( 'menu_page_url' ) ) {
			$resolved = (string) menu_page_url( 'wpbee', false );
			if ( '' !== $resolved ) {
				return $resolved;
			}
		}
		if ( function_exists( 'admin_url' ) && function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( [ 'page' => 'wpbee' ], admin_url() );
		}
		return '?page=wpbee';
	}

	/**
	 * Read-only runtime diagnostics for WordPress 7.2 AI capabilities and MCP bridge.
	 *
	 * Pure local checks, zero outbound HTTP, white-label safe.
	 *
	 * @param bool|null $whitelabel Optional explicit white-label flag.
	 * @return array{
	 *     ai_client: bool,
	 *     connectors: bool,
	 *     abilities: bool,
	 *     wpbee_active: bool,
	 *     wpbee_external: bool,
	 *     summary: string,
	 *     tip: string,
	 *     pill: array{text: string, state: string}
	 * }
	 */
	public static function wp72_mcp_diagnostics( ?bool $whitelabel = null ): array {
		$has_ai_client  = function_exists( 'wp_ai_client_prompt' );
		$has_connectors = class_exists( 'WP_Connector_Registry' );
		$has_abilities  = function_exists( 'wp_register_ability' );
		$wpbee_active   = self::is_wpbee_active();
		$wpbee_external = $wpbee_active && self::is_wpbee_external_enabled();
		$is_wl          = null !== $whitelabel ? $whitelabel : self::is_whitelabel_hidden();

		$core_parts = [];
		if ( $has_ai_client ) {
			$core_parts[] = 'AI Client';
		}
		if ( $has_connectors ) {
			$core_parts[] = __( '连接器', 'wpmind' );
		}
		if ( $has_abilities ) {
			$core_parts[] = 'Abilities';
		}
		if ( empty( $core_parts ) ) {
			$core_parts[] = __( '7.2 原生接口未启用', 'wpmind' );
		}

		if ( $wpbee_active && $wpbee_external ) {
			$bridge_text = $is_wl
				? __( 'MCP 桥接已接通', 'wpmind' )
				: __( '文派小蜜蜂已接通', 'wpmind' );
			$pill        = [
				'text'  => __( '已接通', 'wpmind' ),
				'state' => 'ok',
			];
		} elseif ( $wpbee_active ) {
			$bridge_text = $is_wl
				? __( 'MCP 外部工具未开启', 'wpmind' )
				: __( '文派小蜜蜂外部工具未开启', 'wpmind' );
			$pill        = [
				'text'  => __( '未开启', 'wpmind' ),
				'state' => 'warn',
			];
		} else {
			$bridge_text = $is_wl
				? __( 'MCP 桥接未接通', 'wpmind' )
				: __( '未接通小蜜蜂', 'wpmind' );
			$pill        = ( $has_ai_client || $has_connectors || $has_abilities )
				? [
					'text'  => __( '核心就绪', 'wpmind' ),
					'state' => 'ok',
				]
				: [
					'text'  => __( '未接通', 'wpmind' ),
					'state' => 'mute',
				];
		}

		$core_parts[] = $bridge_text;

		$tip = $is_wl
			? __( '实时检测当前站点的 WordPress AI Client、连接器注册表、Abilities 接口与 MCP 桥接运行状态（只读诊断，不发起外部请求）。', 'wpmind' )
			: __( '实时检测当前站点的 WordPress AI Client、连接器注册表、Abilities 接口与文派小蜜蜂 MCP 桥接运行状态（只读诊断，不发起外部请求）。', 'wpmind' );

		return [
			'ai_client'      => $has_ai_client,
			'connectors'     => $has_connectors,
			'abilities'      => $has_abilities,
			'wpbee_active'   => $wpbee_active,
			'wpbee_external' => $wpbee_external,
			'summary'        => implode( ' · ', $core_parts ),
			'tip'            => $tip,
			'pill'           => $pill,
		];
	}
}

<?php
/**
 * Multisite M1 UI helpers (scope banner, field provenance badge, lock toggle, hide-menu row).
 *
 * Delegates rendering to wenpai-admin-ui v0.16.2 multisite primitives with safe HTML fallbacks.
 *
 * @package WPMind\Multisite
 * @since   0.16.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders MULTISITE-STD-2026-20 scope banners, provenance pills, and inline lock controls.
 */
final class MultisiteUI {

	/**
	 * Human-readable catalog of M1 lockable fields.
	 *
	 * @return array<string, array{label: string, group: string}>
	 */
	public static function lock_catalog(): array {
		$copy = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::brand_copy()
			: [ 'cloud_tab' => __( '心思 AI', 'wpmind' ) ];
		return [
			'wpmind_default_provider'         => [
				'label' => __( '默认模型服务商', 'wpmind' ),
				'group' => __( '模型与路由', 'wpmind' ),
			],
			'wpmind_request_timeout'          => [
				'label' => __( 'AI 请求超时上限（秒）', 'wpmind' ),
				'group' => __( '模型与路由', 'wpmind' ),
			],
			'wpmind_routing_strategy'         => [
				'label' => __( '智能路由策略', 'wpmind' ),
				'group' => __( '模型与路由', 'wpmind' ),
			],
			'wpmind_cloud_mode'               => [
				'label' => sprintf(
					/* translators: %s: cloud service tab label */
					__( '%s 混用策略', 'wpmind' ),
					$copy['cloud_tab']
				),
				'group' => __( '模型与路由', 'wpmind' ),
			],
			'wpmind_exact_cache_enabled'      => [
				'label' => __( '精确缓存开关', 'wpmind' ),
				'group' => __( '缓存', 'wpmind' ),
			],
			'wpmind_exact_cache_default_ttl'  => [
				'label' => __( '精确缓存默认有效期（秒）', 'wpmind' ),
				'group' => __( '缓存', 'wpmind' ),
			],
			'wpmind_budget_enforcement_mode'  => [
				'label' => __( '子站预算超限策略', 'wpmind' ),
				'group' => __( '预算与额度', 'wpmind' ),
			],
			'wpmind_budget_monthly_limit_cny' => [
				'label' => __( '子站月度预算上限（CNY）', 'wpmind' ),
				'group' => __( '预算与额度', 'wpmind' ),
			],
			'wpmind_budget_monthly_limit_usd' => [
				'label' => __( '子站月度预算上限（USD）', 'wpmind' ),
				'group' => __( '预算与额度', 'wpmind' ),
			],
		];
	}

	/**
	 * Build Network Admin settings page URL.
	 *
	 * @param array<string, string> $args Optional extra query args.
	 * @return string
	 */
	public static function network_settings_url( array $args = [] ): string {
		$query = array_merge( [ 'page' => NetworkAdminPage::MENU_SLUG ], $args );
		if ( function_exists( 'network_admin_url' ) && function_exists( 'add_query_arg' ) ) {
			return (string) add_query_arg( $query, network_admin_url( 'settings.php' ) );
		}
		return 'settings.php?' . http_build_query( $query );
	}

	/**
	 * Resolve field provenance source for subsite display.
	 *
	 * @param string $key Option key.
	 * @return string 'constant'|'network_locked'|'site_override'|'network_default'
	 */
	public static function field_provenance( string $key ): string {
		$consts = MultisiteStore::constant_map();
		if ( isset( $consts[ $key ] ) && defined( $consts[ $key ] ) ) {
			return 'constant';
		}
		if ( MultisiteStore::is_key_locked( $key ) ) {
			return 'network_locked';
		}

		$store    = MultisiteStore::store();
		$site_raw = null !== $store ? $store->read_raw( false ) : [];
		if ( array_key_exists( $key, $site_raw ) ) {
			return 'site_override';
		}

		$sentinel = '__wpmind_opt_missing__';
		$site_val = function_exists( 'get_option' ) ? get_option( $key, $sentinel ) : $sentinel;
		if ( $sentinel !== $site_val ) {
			return 'site_override';
		}

		return 'network_default';
	}

	/**
	 * Summarize locked, inherited, and overridden counts for a set of keys.
	 *
	 * @param string[] $keys Option keys to inspect.
	 * @return array{locked: int, inherited: int, overridden: int}
	 */
	public static function provenance_summary( array $keys = [] ): array {
		$target = [] !== $keys ? $keys : MultisiteStore::LOCKABLE_KEYS;
		$counts = [
			'locked'     => 0,
			'inherited'  => 0,
			'overridden' => 0,
		];
		foreach ( $target as $key ) {
			$src = self::field_provenance( $key );
			if ( 'network_locked' === $src || 'constant' === $src ) {
				++$counts['locked'];
			} elseif ( 'site_override' === $src ) {
				++$counts['overridden'];
			} else {
				++$counts['inherited'];
			}
		}
		return $counts;
	}

	/**
	 * Render compact multisite scope banner (Network Admin or Subsite Admin).
	 *
	 * @param bool     $is_network Whether rendering in Network Admin.
	 * @param string[] $keys       Optional keys to count for subsite summary.
	 * @return void
	 */
	public static function render_scope_banner( bool $is_network = false, array $keys = [] ): void {
		if ( ! $is_network && ! NetworkPool::is_multisite_enabled() ) {
			return;
		}
		$copy = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::brand_copy()
			: [ 'multisite_name' => __( '文派多站点', 'wpmind' ) ];
		$args = [
			'scope' => $is_network ? 'network' : 'site',
		];
		if ( $is_network ) {
			$args['title'] = sprintf(
				/* translators: %s: multisite label */
				__( '%s全网默认策略', 'wpmind' ),
				$copy['multisite_name']
			);
			$args['desc'] = __( '此处保存作为全网默认策略；勾选「锁定全网」的字段将禁止子站修改。', 'wpmind' );
		} else {
			$summary       = self::provenance_summary( $keys );
			$args['title'] = sprintf(
				/* translators: %s: multisite label */
				__( '当前子站配置（%s）', 'wpmind' ),
				$copy['multisite_name']
			);
			$args['locked_count']    = $summary['locked'];
			$args['inherited_count'] = $summary['inherited'];
			$args['network_url']     = self::network_settings_url();
			$args['network_label']   = __( '网络设置', 'wpmind' );
		}

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::multisite_scope_banner( $args );
			return;
		}

		echo '<div class="notice notice-info" data-wenpai-ms-scope="' . esc_attr( (string) $args['scope'] ) . '"><p>' . esc_html( (string) $args['title'] ) . '</p></div>';
	}

	/**
	 * Return field provenance badge HTML for subsite fields.
	 *
	 * @param string $key Option key.
	 * @return string
	 */
	public static function provenance_badge_html( string $key ): string {
		if ( ! NetworkPool::is_multisite_enabled() ) {
			return '';
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return '';
		}
		$source = self::field_provenance( $key );
		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			return (string) \Wenpai_Admin_UI::field_provenance_badge_html( $source );
		}
		$labels = [
			'constant'        => __( '常量锁定', 'wpmind' ),
			'network_locked'  => __( '网络已锁定', 'wpmind' ),
			'site_override'   => __( '子站自定义', 'wpmind' ),
			'network_default' => __( '继承网络默认', 'wpmind' ),
		];
		$label  = $labels[ $source ] ?? $labels['network_default'];
		return '<span class="wenpai-ms-provenance" data-wenpai-provenance="' . esc_attr( $source ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Return inline network-lock checkbox HTML for Network Admin rows.
	 *
	 * @param string $key Field key to lock network-wide.
	 * @return string
	 */
	public static function lock_toggle_html( string $key ): string {
		$locked = MultisiteStore::is_key_locked( $key );
		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			return (string) \Wenpai_Admin_UI::network_lock_toggle_html( $key, $locked, '_wenpai_locked_keys[]' );
		}
		return '<label><input type="checkbox" name="_wenpai_locked_keys[]" value="' . esc_attr( $key ) . '"' . ( $locked ? ' checked="checked"' : '' ) . ' /> ' . esc_html__( '锁定全网', 'wpmind' ) . '</label>';
	}

	/**
	 * Render standard Network Admin toggle row for hiding subsite plugin menu.
	 *
	 * @return void
	 */
	public static function render_hide_subsite_menu_row(): void {
		$hidden = MultisiteStore::is_subsite_menu_hidden();
		$copy   = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::brand_copy()
			: [
				'brand'          => __( '文派心思', 'wpmind' ),
				'multisite_name' => __( '文派多站点', 'wpmind' ),
			];
		$args   = [
			'name'    => '_wenpai_hide_subsite_menu',
			'id'      => 'wpmind-hide-subsite-menu',
			'checked' => $hidden,
			'title'   => sprintf(
				/* translators: %s: brand name */
				__( '对子站管理员隐藏%s后台菜单', 'wpmind' ),
				$copy['brand']
			),
			'desc'    => sprintf(
				/* translators: %s: multisite label */
				__( '开启后子站管理员无法看到本插件菜单，%s超级管理员仍可正常访问。', 'wpmind' ),
				$copy['multisite_name']
			),
		];

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::network_hide_subsite_menu_row( $args );
			return;
		}

		echo '<div class="wenpai-field wenpai-field--toggle wenpai-field--row field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-hide-subsite-menu">' . esc_html( $args['title'] ) . '</label></div><div class="field-ctl">';
		echo '<input type="hidden" name="_wenpai_hide_subsite_menu" value="0" />';
		echo '<label><input type="checkbox" id="wpmind-hide-subsite-menu" name="_wenpai_hide_subsite_menu" value="1"' . ( $hidden ? ' checked="checked"' : '' ) . ' /> ' . esc_html( $args['desc'] ) . '</label>';
		echo '</div></div>';
	}

	/**
	 * Render the M1 network defaults and inline field lock section inside Network Admin.
	 *
	 * @param array<string, array<string, mixed>> $definitions Provider definitions map.
	 * @return void
	 */
	public static function render_network_defaults_section( array $definitions ): void {
		$store   = MultisiteStore::store();
		$net_raw = null !== $store ? array_merge( MultisiteStore::defaults(), $store->read_raw( true ) ) : MultisiteStore::defaults();

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '全网默认参数与字段锁定', 'wpmind' ),
					'tip'   => __( '勾选「锁定全网」后，子站后台对应字段将变为只读并继承此处设定。', 'wpmind' ),
					'icon'  => 'equalizer',
				]
			);
		}
		echo '<input type="hidden" name="_wpmind_m1_locks_present" value="1" />';

		$def_provider = (string) ( $net_raw['wpmind_default_provider'] ?? '' );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-def-provider">' . esc_html__( '默认模型服务商', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight"><select id="wpmind-ms-def-provider" name="ms_defaults[wpmind_default_provider]">';
		echo '<option value="">' . esc_html__( '自动选择', 'wpmind' ) . '</option>';
		foreach ( $definitions as $pid => $def ) {
			$pid_s = (string) $pid;
			$label = (string) ( $def['name'] ?? $pid_s );
			$sel   = ( $def_provider === $pid_s ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( $pid_s ) . '"' . $sel . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select>' . self::lock_toggle_html( 'wpmind_default_provider' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$strategy_options = class_exists( '\\WPMind\\Routing\\IntelligentRouter' )
			? \WPMind\Routing\IntelligentRouter::get_strategies()
			: [
				'balanced'      => __( '平衡策略', 'wpmind' ),
				'performance'   => __( '性能优先', 'wpmind' ),
				'economic'      => __( '经济策略', 'wpmind' ),
				'load_balanced' => __( '负载均衡', 'wpmind' ),
			];
		$raw_strategy     = (string) ( $net_raw['wpmind_routing_strategy'] ?? 'balanced' );
		$strategy         = class_exists( '\\WPMind\\Routing\\IntelligentRouter' )
			? \WPMind\Routing\IntelligentRouter::normalize_strategy( $raw_strategy )
			: ( isset( $strategy_options[ $raw_strategy ] ) ? $raw_strategy : 'balanced' );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-strategy">' . esc_html__( '智能路由策略', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight"><select id="wpmind-ms-strategy" name="ms_defaults[wpmind_routing_strategy]">';
		foreach ( $strategy_options as $val => $label ) {
			$sel = ( $strategy === (string) $val ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( (string) $val ) . '"' . $sel . '>' . esc_html( (string) $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select>' . self::lock_toggle_html( 'wpmind_routing_strategy' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$timeout = (int) ( $net_raw['wpmind_request_timeout'] ?? 60 );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-timeout">' . esc_html__( 'AI 请求超时上限（秒）', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight">';
		echo '<input type="number" id="wpmind-ms-timeout" min="5" max="300" name="ms_defaults[wpmind_request_timeout]" value="' . esc_attr( (string) $timeout ) . '" class="wpmind-num" />';
		echo self::lock_toggle_html( 'wpmind_request_timeout' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$cloud_mode = (string) ( $net_raw['wpmind_cloud_mode'] ?? 'primary' );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-cloud-mode">' . esc_html__( '官方算力混用策略', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight"><select id="wpmind-ms-cloud-mode" name="ms_defaults[wpmind_cloud_mode]">';
		foreach ( [
			'primary'    => __( '官方算力优先', 'wpmind' ),
			'fallback'   => __( '自备 Key 优先，官方兜底', 'wpmind' ),
			'capability' => __( '按模型能力分流', 'wpmind' ),
		] as $val => $label ) {
			$sel = ( $cloud_mode === $val ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( $val ) . '"' . $sel . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select>' . self::lock_toggle_html( 'wpmind_cloud_mode' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$cache_on = '1' === (string) ( $net_raw['wpmind_exact_cache_enabled'] ?? '1' );
		$cache_sw = class_exists( 'Wenpai_Admin_Settings', false )
			? \Wenpai_Admin_Settings::switch_html(
				[
					'id'      => 'wpmind-ms-exact-cache',
					'name'    => 'ms_defaults[wpmind_exact_cache_enabled]',
					'checked' => $cache_on,
				]
			)
			: '<input type="hidden" name="ms_defaults[wpmind_exact_cache_enabled]" value="0" /><input type="checkbox" id="wpmind-ms-exact-cache" name="ms_defaults[wpmind_exact_cache_enabled]" value="1"' . ( $cache_on ? ' checked="checked"' : '' ) . ' />';
		echo '<div class="wenpai-field wenpai-field--toggle wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-exact-cache">' . esc_html__( '精确缓存', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight">' . $cache_sw . self::lock_toggle_html( 'wpmind_exact_cache_enabled' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$cache_ttl = (int) ( $net_raw['wpmind_exact_cache_default_ttl'] ?? 3600 );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-cache-ttl">' . esc_html__( '精确缓存默认有效期（秒）', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight">';
		echo '<input type="number" id="wpmind-ms-cache-ttl" min="0" max="86400" step="60" name="ms_defaults[wpmind_exact_cache_default_ttl]" value="' . esc_attr( (string) $cache_ttl ) . '" class="wpmind-num" />';
		echo self::lock_toggle_html( 'wpmind_exact_cache_default_ttl' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$b_mode = (string) ( $net_raw['wpmind_budget_enforcement_mode'] ?? 'alert' );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-budget-mode">' . esc_html__( '子站预算超限策略', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight"><select id="wpmind-ms-budget-mode" name="ms_defaults[wpmind_budget_enforcement_mode]">';
		foreach ( [
			'alert'     => __( '仅告警放行', 'wpmind' ),
			'downgrade' => __( '自动降级经济模型', 'wpmind' ),
			'disable'   => __( '超限阻断', 'wpmind' ),
		] as $val => $label ) {
			$sel = ( $b_mode === $val ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( $val ) . '"' . $sel . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select>' . self::lock_toggle_html( 'wpmind_budget_enforcement_mode' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$limit_cny = (float) ( $net_raw['wpmind_budget_monthly_limit_cny'] ?? 0.0 );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-limit-cny">' . esc_html__( '子站月度预算上限（CNY）', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight">';
		echo '<input type="number" id="wpmind-ms-limit-cny" step="0.01" min="0" name="ms_defaults[wpmind_budget_monthly_limit_cny]" value="' . esc_attr( (string) $limit_cny ) . '" class="wpmind-num" />';
		echo self::lock_toggle_html( 'wpmind_budget_monthly_limit_cny' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$limit_usd = (float) ( $net_raw['wpmind_budget_monthly_limit_usd'] ?? 0.0 );
		echo '<div class="wenpai-field wenpai-field--row wenpai-field--center field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-ms-limit-usd">' . esc_html__( '子站月度预算上限（USD）', 'wpmind' ) . '</label></div><div class="field-ctl"><div class="wenpai-row wenpai-row--tight">';
		echo '<input type="number" id="wpmind-ms-limit-usd" step="0.01" min="0" name="ms_defaults[wpmind_budget_monthly_limit_usd]" value="' . esc_attr( (string) $limit_usd ) . '" class="wpmind-num" />';
		echo self::lock_toggle_html( 'wpmind_budget_monthly_limit_usd' ) . '</div></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		self::render_hide_subsite_menu_row();

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_close();
		}
	}
}

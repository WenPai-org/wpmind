<?php
/**
 * Multisite Network Admin page and form submission handler.
 *
 * Enforces manage_network_options capability + nonce verification and never
 * renders plaintext API keys in HTML output.
 *
 * @package WPMind\Multisite
 * @since 0.15.0
 */

declare(strict_types=1);

namespace WPMind\Multisite;

use WP_Error;
use WPMind\Provider\ProviderDefinitions;
use WPMind\Provider\WenpaiCloud;

/**
 * Network Admin UI and save controller for WPMind shared key pool & subsite quotas.
 */
final class NetworkAdminPage {

	/**
	 * Network Admin menu slug.
	 */
	public const MENU_SLUG = 'wpmind-network';

	/**
	 * Action slug for network_admin_edit_{action}.
	 */
	public const EDIT_ACTION = 'wpmind_save_network_settings';

	/**
	 * Nonce action name.
	 */
	public const NONCE_ACTION = 'wpmind_network_settings_save';

	/**
	 * Nonce request field name.
	 */
	public const NONCE_FIELD = '_wpmind_network_nonce';

	/**
	 * Register the Network Admin submenu under Settings.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		if ( ! NetworkPool::is_multisite_enabled() || ! function_exists( 'add_submenu_page' ) ) {
			return;
		}

		$copy = class_exists( '\\WPMind\\Admin\\SuiteIntegration' )
			? \WPMind\Admin\SuiteIntegration::brand_copy()
			: [
				'network_title' => __( '文派心思 · 文派多站点共享密钥池与额度账本', 'wpmind' ),
				'network_menu'  => __( '文派心思多站点', 'wpmind' ),
			];

		add_submenu_page(
			'settings.php',
			$copy['network_title'],
			$copy['network_menu'],
			'manage_network_options',
			self::MENU_SLUG,
			[ self::class, 'render_page' ]
		);
	}

	/**
	 * Validate capability + nonce and persist network pool, policy, and subsite budgets.
	 *
	 * Pure method suitable for direct offline unit test invocation as well as HTTP POST handling.
	 *
	 * @param array<string, mixed> $post Unslashed POST payload.
	 * @return array{saved:bool, updated_subsites:int}|WP_Error
	 */
	public static function process_save_request( array $post ) {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return new WP_Error(
				'wpmind_network_forbidden',
				__( '权限不足：仅多站点超级管理员可执行此操作。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$nonce = isset( $post[ self::NONCE_FIELD ] ) && is_string( $post[ self::NONCE_FIELD ] )
			? trim( $post[ self::NONCE_FIELD ] )
			: '';

		if ( '' === $nonce || ! self::verify_nonce( $nonce ) ) {
			return new WP_Error(
				'wpmind_network_bad_nonce',
				__( '安全校验失败，请刷新页面后重试。', 'wpmind' ),
				[ 'status' => 403 ]
			);
		}

		$providers_in = isset( $post['providers'] ) && is_array( $post['providers'] ) ? $post['providers'] : [];
		if ( [] !== $providers_in ) {
			NetworkPool::save_providers( $providers_in );
		}

		if ( isset( $post['policy'] ) && is_array( $post['policy'] ) ) {
			$policy_raw = $post['policy'];
			// Explicit checkbox normalization for HTML form submissions.
			if ( ! empty( $post['_policy_checkboxes_present'] ) ) {
				foreach ( [ 'enabled', 'allow_subsite_keys', 'send_subsite_header', 'prevent_core_prompt_on_exceeded' ] as $flag ) {
					$policy_raw[ $flag ] = ! empty( $policy_raw[ $flag ] );
				}
			}
			NetworkPool::save_policy( $policy_raw );
		}

		$updated_subsites = 0;
		if ( isset( $post['subsite_budgets'] ) && is_array( $post['subsite_budgets'] ) ) {
			foreach ( $post['subsite_budgets'] as $raw_blog_id => $budget_row ) {
				$blog_id = (int) $raw_blog_id;
				if ( $blog_id <= 0 || ! is_array( $budget_row ) ) {
					continue;
				}
				if ( NetworkLedger::upsert_subsite_budget( $blog_id, $budget_row ) ) {
					++$updated_subsites;
				}
			}
		}

		if ( isset( $post['ms_defaults'] ) && is_array( $post['ms_defaults'] ) ) {
			MultisiteStore::save_network_values( $post['ms_defaults'] );
		}

		if ( ! empty( $post['_wpmind_m1_locks_present'] ) || array_key_exists( '_wenpai_locked_keys', $post ) ) {
			$raw_locks = isset( $post['_wenpai_locked_keys'] ) && is_array( $post['_wenpai_locked_keys'] )
				? array_values( array_map( 'strval', $post['_wenpai_locked_keys'] ) )
				: [];
			MultisiteStore::set_locked_keys( $raw_locks );
		}

		if ( array_key_exists( '_wenpai_hide_subsite_menu', $post ) ) {
			$raw_hide = sanitize_text_field( (string) $post['_wenpai_hide_subsite_menu'] );
			$hidden   = in_array( strtolower( trim( $raw_hide ) ), [ '1', 'true', 'yes', 'on' ], true );
			MultisiteStore::set_subsite_menu_hidden( $hidden );
		}

		return [
			'saved'            => true,
			'updated_subsites' => $updated_subsites,
		];
	}

	/**
	 * WordPress network_admin_edit_wpmind_save_network_settings HTTP handler.
	 *
	 * @return void
	 */
	public static function handle_save(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is strictly verified inside process_save_request().
		$raw_post = wp_unslash( $_POST );
		$result   = self::process_save_request( $raw_post );

		if ( is_wp_error( $result ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die(
					esc_html__( '权限不足或安全校验失败，请刷新页面后重试。', 'wpmind' ),
					esc_html__( '网络管理错误', 'wpmind' ),
					[ 'response' => 403 ]
				);
			}
			return;
		}

		if ( function_exists( 'network_admin_url' ) && function_exists( 'wp_safe_redirect' ) && function_exists( 'add_query_arg' ) ) {
			$redirect = add_query_arg(
				[
					'page'    => self::MENU_SLUG,
					'updated' => 'true',
				],
				network_admin_url( 'settings.php' )
			);
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Render the Network Admin settings page (zero plaintext secret output).
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			if ( function_exists( 'wp_die' ) ) {
				wp_die( esc_html__( '您没有访问此页面的权限。', 'wpmind' ) );
			}
			return;
		}

		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}

		$policy      = NetworkPool::get_policy();
		$providers   = NetworkPool::get_providers_metadata();
		$definitions = ProviderDefinitions::all();
		$net_usage   = NetworkLedger::get_network_month_usage();
		$action_url  = function_exists( 'network_admin_url' )
			? network_admin_url( 'edit.php?action=' . self::EDIT_ACTION )
			: 'edit.php?action=' . self::EDIT_ACTION;
		$display     = class_exists( '\WPMind\Admin\SuiteIntegration', false )
			? \WPMind\Admin\SuiteIntegration::display()
			: [
				'brand'        => __( '文派心思', 'wpmind' ),
				'plugin_name'  => 'WPMind',
				'docs_url'     => 'https://wpcy.com/document',
				'feedback_url' => '',
				'whitelabel'   => false,
			];
		$whitelabel  = ! empty( $display['whitelabel'] )
			|| ( class_exists( '\WPMind\Admin\SuiteIntegration', false ) && \WPMind\Admin\SuiteIntegration::is_whitelabel_hidden() );
		$brand_copy  = class_exists( '\WPMind\Admin\SuiteIntegration', false )
			? \WPMind\Admin\SuiteIntegration::brand_copy()
			: [
				'multisite_name' => $whitelabel ? __( '多站点', 'wpmind' ) : __( '文派多站点', 'wpmind' ),
				'passport'       => $whitelabel ? __( '托管账号', 'wpmind' ) : __( '文派通行证', 'wpmind' ),
			];
		$icon_svg    = static function ( string $name ): string {
			return class_exists( 'Wenpai_Admin_Icons', false ) ? \Wenpai_Admin_Icons::svg( $name ) : '';
		};

		$shell_open = class_exists( 'Wenpai_Admin_Shell', false );
		if ( $shell_open ) {
			$shell_args = [
				'slug'           => 'wpmind',
				'name'           => (string) $display['brand'],
				'mark_html'      => $icon_svg( $whitelabel ? 'sparkle' : 'wpmind' ),
				'home_url'       => MultisiteUI::network_settings_url(),
				'current'        => 'network',
				'row_icon_style' => 'bare',
				'whitelabel'     => $whitelabel,
				'tabs'           => [
					[
						'id'        => 'network',
						'label'     => __( '多站点', 'wpmind' ),
						'url'       => MultisiteUI::network_settings_url(),
						'icon_html' => $icon_svg( 'server' ),
					],
				],
				'new_tab_label'  => __( '（在新标签页打开）', 'wpmind' ),
			];
			if ( ! $whitelabel && ! empty( $display['feedback_url'] ) ) {
				$shell_args['feedback_url']       = (string) $display['feedback_url'];
				$shell_args['feedback_label']     = __( '反馈', 'wpmind' );
				$shell_args['feedback_icon_html'] = $icon_svg( 'feedback' );
			}
			\Wenpai_Admin_Shell::open( $shell_args );
			\Wenpai_Admin_Shell::page_head(
				sprintf(
					/* translators: %s: multisite label */
					__( '%s策略', 'wpmind' ),
					$brand_copy['multisite_name']
				),
				__( '统一管理共享密钥池、默认路由参数与子站月度额度。', 'wpmind' )
			);
		} else {
			echo '<div class="wrap wenpai-app">';
		}

		MultisiteUI::render_scope_banner( true );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
		if ( isset( $_GET['updated'] ) && 'true' === $_GET['updated'] && class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::notice(
				[
					'level' => 'ok',
					'text'  => __( '网络配置与额度策略已保存。', 'wpmind' ),
				]
			);
		}

		$totals = $net_usage['totals'];
		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::metric_tiles(
				[
					'items' => [
						[
							'label' => __( '本月请求', 'wpmind' ),
							'value' => number_format_i18n( (int) $totals['request_count'] ),
							'unit'  => __( '次', 'wpmind' ),
							'sub'   => (string) $net_usage['month'],
						],
						[
							'label' => __( '美元费用', 'wpmind' ),
							'value' => '$' . number_format( (float) $totals['cost_usd'], 2 ),
							'sub'   => 'USD',
						],
						[
							'label' => __( '人民币费用', 'wpmind' ),
							'value' => '¥' . number_format( (float) $totals['cost_cny'], 2 ),
							'sub'   => 'CNY',
						],
						[
							'label' => __( '消耗积分', 'wpmind' ),
							'value' => number_format_i18n( (int) $totals['credits'] ),
							'unit'  => __( '积分', 'wpmind' ),
							'sub'   => __( '全网汇总', 'wpmind' ),
						],
					],
				]
			);
		}

		echo '<form method="post" action="' . esc_url( $action_url ) . '" id="wpmind-network-settings-form" class="wenpai-stack">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		}
		echo '<input type="hidden" name="_policy_checkboxes_present" value="1" />';

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '网络策略与月度额度', 'wpmind' ),
					'icon'  => 'shield-check',
				]
			);
		}
		self::render_switch_row( 'wpmind-net-allow-subsite', 'policy[allow_subsite_keys]', __( '允许子站自备密钥', 'wpmind' ), ! empty( $policy['allow_subsite_keys'] ), __( '仅适用于未锁定的服务商。', 'wpmind' ) );
		self::render_switch_row(
			'wpmind-net-subsite-header',
			'policy[send_subsite_header]',
			__( '传递子站归因标识', 'wpmind' ),
			! empty( $policy['send_subsite_header'] ),
			sprintf(
				/* translators: %s: passport or hosted account label */
				__( '向%s算力通道附带子站归因标识，便于按子站统计消耗。', 'wpmind' ),
				$brand_copy['passport']
			)
		);
		self::render_switch_row( 'wpmind-net-prevent-core', 'policy[prevent_core_prompt_on_exceeded]', __( '超额时拦截核心 AI 客户端', 'wpmind' ), ! empty( $policy['prevent_core_prompt_on_exceeded'] ), __( '触发超额阻断时同步拦截 WordPress 核心 AI 客户端调用。', 'wpmind' ) );
		self::render_number_row( 'policy[network_monthly_limit_usd]', __( '全网月度总上限（USD）', 'wpmind' ), (float) $policy['network_monthly_limit_usd'], __( '填 0 表示不限制。', 'wpmind' ) );
		self::render_number_row( 'policy[network_monthly_limit_cny]', __( '全网月度总上限（CNY）', 'wpmind' ), (float) $policy['network_monthly_limit_cny'], __( '填 0 表示不限制。', 'wpmind' ) );
		self::render_number_row( 'policy[default_subsite_monthly_limit_usd]', __( '子站默认月度上限（USD）', 'wpmind' ), (float) $policy['default_subsite_monthly_limit_usd'], __( '填 0 表示不限制。', 'wpmind' ) );
		self::render_number_row( 'policy[default_subsite_monthly_limit_cny]', __( '子站默认月度上限（CNY）', 'wpmind' ), (float) $policy['default_subsite_monthly_limit_cny'], __( '填 0 表示不限制。', 'wpmind' ) );

		$mode = (string) ( $policy['enforcement_mode'] ?? 'disable' );
		echo '<div class="wenpai-field wenpai-field--row field"><div class="field-label"><label class="wenpai-field__label" for="wpmind-net-enforcement">' . esc_html__( '超额执行策略', 'wpmind' ) . '</label></div><div class="field-ctl"><select id="wpmind-net-enforcement" name="policy[enforcement_mode]">';
		foreach ( [
			'disable'   => __( '超限阻断', 'wpmind' ),
			'downgrade' => __( '自动降级经济模型', 'wpmind' ),
			'alert'     => __( '仅告警放行', 'wpmind' ),
		] as $val => $label ) {
			$sel = ( $mode === $val ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( $val ) . '"' . $sel . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select></div></div>';
		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_close();
		}

		MultisiteUI::render_network_defaults_section( $definitions );

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_open(
				[
					'title' => __( '网络共享密钥池', 'wpmind' ),
					'tip'   => __( '密钥加密存储，子站只使用服务端通道且不可读取明文；留空表示保留原值。', 'wpmind' ),
					'icon'  => 'shield-check',
				]
			);
		}
		echo '<div class="wenpai-table-wrap"><table class="tbl"><thead><tr>';
		echo '<th>' . esc_html__( '服务商', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '启用共享', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '锁定全网', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '密钥（留空保留原值）', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '状态指纹', 'wpmind' ) . '</th>';
		echo '</tr></thead><tbody>';

		$ordered_ids = array_merge( [ WenpaiCloud::PROVIDER_ID ], ProviderDefinitions::ids() );
		foreach ( $ordered_ids as $pid ) {
			$def  = $definitions[ $pid ] ?? [ 'name' => $pid ];
			$meta = $providers[ $pid ] ?? [
				'enabled'         => false,
				'locked'          => false,
				'has_key'         => false,
				'key_fingerprint' => '',
			];
			echo '<tr>';
			echo '<td>' . esc_html( (string) $def['name'] ) . '</td>';
			echo '<td><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][enabled]" value="1"' . ( ! empty( $meta['enabled'] ) ? ' checked="checked"' : '' ) . ' /></td>';
			echo '<td><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][locked]" value="1"' . ( ! empty( $meta['locked'] ) ? ' checked="checked"' : '' ) . ' /></td>';
			echo '<td><input type="password" name="providers[' . esc_attr( $pid ) . '][api_key]" value="" data-wenpai-secret="1" autocomplete="new-password" placeholder="' . ( ! empty( $meta['has_key'] ) ? '••••••••••••' : esc_attr__( '输入新密钥', 'wpmind' ) ) . '" />';
			if ( ! empty( $meta['has_key'] ) ) {
				echo ' <label><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][clear_api_key]" value="1" /> ' . esc_html__( '清除', 'wpmind' ) . '</label>';
			}
			echo '</td>';
			echo '<td>' . ( ! empty( $meta['has_key'] ) ? '<code>' . esc_html( (string) $meta['key_fingerprint'] ) . '</code>' : esc_html__( '未配置', 'wpmind' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_foot(
				[
					'start'   => true,
					'meta'    => __( '保存后生效于全网默认配置与共享密钥池。', 'wpmind' ),
					'actions' => [
						[
							'label'   => __( '保存配置', 'wpmind' ),
							'variant' => 'primary',
							'type'    => 'submit',
						],
					],
				]
			);
			\Wenpai_Admin_UI::card_close();
			\Wenpai_Admin_UI::savebar(
				[
					'form'         => 'wpmind-network-settings-form',
					'message'      => __( '有未保存的网络策略更改', 'wpmind' ),
					'submit_label' => __( '保存配置', 'wpmind' ),
				]
			);
		}
		echo '</form>';

		if ( $shell_open ) {
			$ver = defined( 'WPMIND_VERSION' ) ? (string) WPMIND_VERSION : '';
			\Wenpai_Admin_Shell::close(
				[
					'version'       => ( $whitelabel ? (string) $display['brand'] : (string) $display['plugin_name'] ) . ' ' . $ver,
					'doc_url'       => (string) $display['docs_url'],
					'doc_label'     => __( '使用文档', 'wpmind' ),
					'whitelabel'    => $whitelabel,
					'new_tab_label' => __( '（在新标签页打开）', 'wpmind' ),
				]
			);
		} else {
			echo '</div>';
		}
	}

	/**
	 * Verify WordPress admin form nonce.
	 *
	 * @param string $nonce Submitted nonce string.
	 * @return bool
	 */
	private static function verify_nonce( string $nonce ): bool {
		if ( function_exists( 'wp_verify_nonce' ) ) {
			return false !== wp_verify_nonce( $nonce, self::NONCE_ACTION );
		}

		return false;
	}

	/**
	 * Render a boolean switch row.
	 *
	 * @param string $id      Input element ID.
	 * @param string $name    Field name attribute.
	 * @param string $label   Row label.
	 * @param bool   $checked Checked state.
	 * @param string $desc    Optional tip description.
	 * @return void
	 */
	private static function render_switch_row( string $id, string $name, string $label, bool $checked, string $desc = '' ): void {
		$tip = '' !== $desc && class_exists( 'Wenpai_Admin_UI', false ) ? \Wenpai_Admin_UI::tip_html( $desc ) : '';
		$ctl = class_exists( 'Wenpai_Admin_Settings', false )
			? \Wenpai_Admin_Settings::switch_html(
				[
					'id'      => $id,
					'name'    => $name,
					'checked' => $checked,
				]
			)
			: '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ' />';
		echo '<div class="wenpai-field wenpai-field--toggle wenpai-field--row wenpai-field--center field">'
			. '<div class="field-label"><label class="wenpai-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $tip . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. '<div class="field-ctl">' . $ctl . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Render a numeric input row.
	 *
	 * @param string $name  Field name attribute.
	 * @param string $label Row label.
	 * @param float  $value Current float value.
	 * @param string $desc  Optional field description.
	 * @return void
	 */
	private static function render_number_row( string $name, string $label, float $value, string $desc = '' ): void {
		echo '<div class="wenpai-field wenpai-field--row field"><div class="field-label"><span class="wenpai-field__label">' . esc_html( $label ) . '</span></div><div class="field-ctl">';
		echo '<input type="number" step="0.01" min="0" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="wpmind-num" />';
		if ( '' !== $desc ) {
			echo '<p class="wenpai-field__desc">' . esc_html( $desc ) . '</p>';
		}
		echo '</div></div>';
	}
}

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

		add_submenu_page(
			'settings.php',
			__( '文派心思 · 文派多站点共享密钥池与额度账本', 'wpmind' ),
			__( '文派心思多站点', 'wpmind' ),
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
				__( '安全校验失败（无效或过期的 Nonce）。', 'wpmind' ),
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
					esc_html( $result->get_error_message() ),
					esc_html__( 'WPMind 网络管理错误', 'wpmind' ),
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

		$policy      = NetworkPool::get_policy();
		$providers   = NetworkPool::get_providers_metadata();
		$definitions = ProviderDefinitions::all();
		$net_usage   = NetworkLedger::get_network_month_usage();
		$action_url  = function_exists( 'network_admin_url' )
			? network_admin_url( 'edit.php?action=' . self::EDIT_ACTION )
			: 'edit.php?action=' . self::EDIT_ACTION;

		echo '<div class="wrap wenpai-app">';
		echo '<h1>' . esc_html__( '文派心思 · 文派多站点共享密钥池与子站额度账本', 'wpmind' ) . '</h1>';
		MultisiteUI::render_scope_banner( true );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
		if ( isset( $_GET['updated'] ) && 'true' === $_GET['updated'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( '网络配置与额度策略已保存。', 'wpmind' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( $action_url ) . '">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		}
		echo '<input type="hidden" name="_policy_checkboxes_present" value="1" />';

		echo '<h2>' . esc_html__( '1. 网络策略与全网月度额度限制', 'wpmind' ) . '</h2>';
		echo '<div class="card"><div class="card-bd">';
		self::render_checkbox_row( 'policy[allow_subsite_keys]', __( '允许子站自备密钥（未锁定服务商）', 'wpmind' ), ! empty( $policy['allow_subsite_keys'] ) );
		self::render_checkbox_row( 'policy[send_subsite_header]', __( '向文派云附带 X-Mind-Subsite-ID 子站归因请求头', 'wpmind' ), ! empty( $policy['send_subsite_header'] ) );
		self::render_checkbox_row( 'policy[prevent_core_prompt_on_exceeded]', __( '超额阻断时同步拦截 WP 7.0+ Core AI Client 调用', 'wpmind' ), ! empty( $policy['prevent_core_prompt_on_exceeded'] ) );
		self::render_number_row( 'policy[network_monthly_limit_usd]', __( '全网月度总上限 (USD, 0=不限)', 'wpmind' ), (float) $policy['network_monthly_limit_usd'] );
		self::render_number_row( 'policy[network_monthly_limit_cny]', __( '全网月度总上限 (CNY, 0=不限)', 'wpmind' ), (float) $policy['network_monthly_limit_cny'] );
		self::render_number_row( 'policy[default_subsite_monthly_limit_usd]', __( '子站默认月度上限 (USD, 0=不限)', 'wpmind' ), (float) $policy['default_subsite_monthly_limit_usd'] );
		self::render_number_row( 'policy[default_subsite_monthly_limit_cny]', __( '子站默认月度上限 (CNY, 0=不限)', 'wpmind' ), (float) $policy['default_subsite_monthly_limit_cny'] );

		$mode = (string) ( $policy['enforcement_mode'] ?? 'disable' );
		echo '<div class="field"><div class="field-label">' . esc_html__( '超额执行策略', 'wpmind' ) . '</div><div class="field-ctl"><select name="policy[enforcement_mode]">';
		foreach ( [
			'disable'   => __( '硬阻断 (disable)', 'wpmind' ),
			'downgrade' => __( '自动降级经济模型 (downgrade)', 'wpmind' ),
			'alert'     => __( '仅告警放行 (alert)', 'wpmind' ),
		] as $val => $label ) {
			$sel = ( $mode === $val ) ? ' selected="selected"' : '';
			echo '<option value="' . esc_attr( $val ) . '"' . $sel . '>' . esc_html( $label ) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</select></div></div></div></div>';

		MultisiteUI::render_network_defaults_section( $definitions );
		echo '<h2>' . esc_html__( '3. 子站菜单可见性（文派多站点）', 'wpmind' ) . '</h2>';
		MultisiteUI::render_hide_subsite_menu_row();

		echo '<h2>' . esc_html__( '4. 网络共享密钥池（加密存储 · 子站零明文泄漏）', 'wpmind' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( '服务商', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '启用共享', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( '网络锁定（禁止子站改绑）', 'wpmind' ) . '</th>';
		echo '<th>' . esc_html__( 'API Key / 令牌（留空保留原值）', 'wpmind' ) . '</th>';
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
			echo '<td><strong>' . esc_html( $def['name'] ) . '</strong> <code>' . esc_html( $pid ) . '</code></td>';
			echo '<td><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][enabled]" value="1"' . ( ! empty( $meta['enabled'] ) ? ' checked="checked"' : '' ) . ' /></td>';
			echo '<td><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][locked]" value="1"' . ( ! empty( $meta['locked'] ) ? ' checked="checked"' : '' ) . ' /></td>';
			echo '<td><input type="password" name="providers[' . esc_attr( $pid ) . '][api_key]" value="" autocomplete="new-password" placeholder="' . ( ! empty( $meta['has_key'] ) ? '••••••••••••' : esc_attr__( '输入新密钥', 'wpmind' ) ) . '" />';
			if ( ! empty( $meta['has_key'] ) ) {
				echo ' <label><input type="checkbox" name="providers[' . esc_attr( $pid ) . '][clear_api_key]" value="1" /> ' . esc_html__( '清除', 'wpmind' ) . '</label>';
			}
			echo '</td>';
			echo '<td>' . ( ! empty( $meta['has_key'] ) ? '<code>' . esc_html( (string) $meta['key_fingerprint'] ) . '</code>' : esc_html__( '未配置', 'wpmind' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html( sprintf( /* translators: %s: YYYY-MM month */ __( '5. 本月跨子站消耗概览 (%s)', 'wpmind' ), (string) $net_usage['month'] ) ) . '</h2>';
		$totals = $net_usage['totals'];
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: request count, 2: USD cost, 3: CNY cost, 4: credits */
				__( '全网合计：%1$d 次请求 · $%2$s USD · ¥%3$s CNY · %4$d 积分', 'wpmind' ),
				(int) $totals['request_count'],
				number_format( (float) $totals['cost_usd'], 4 ),
				number_format( (float) $totals['cost_cny'], 4 ),
				(int) $totals['credits']
			)
		) . '</p>';

		if ( function_exists( 'submit_button' ) ) {
			submit_button( __( '保存网络配置', 'wpmind' ) );
		} else {
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( '保存网络配置', 'wpmind' ) . '</button></p>';
		}
		echo '</form></div>';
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
	 * Render a boolean checkbox row.
	 *
	 * @param string $name    Field name attribute.
	 * @param string $label   Row label.
	 * @param bool   $checked Checked state.
	 * @return void
	 */
	private static function render_checkbox_row( string $name, string $label, bool $checked ): void {
		echo '<div class="field"><div class="field-label">' . esc_html( $label ) . '</div><div class="field-ctl">';
		echo '<input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ' />';
		echo '</div></div>';
	}

	/**
	 * Render a numeric input row.
	 *
	 * @param string $name  Field name attribute.
	 * @param string $label Row label.
	 * @param float  $value Current float value.
	 * @return void
	 */
	private static function render_number_row( string $name, string $label, float $value ): void {
		echo '<div class="field"><div class="field-label">' . esc_html( $label ) . '</div><div class="field-ctl">';
		echo '<input type="number" step="0.01" min="0" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="regular-text" />';
		echo '</div></div>';
	}
}

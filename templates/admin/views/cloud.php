<?php
/**
 * 心思 AI 视图（AI 服务默认首屏）：四格点数状态条、官方算力开关与混用策略、折叠式换算与生态托管说明。
 *
 * @package WPMind
 */

defined( 'ABSPATH' ) || exit();

use WPMind\Admin\AdminIcons;
use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;
use WPMind\Multisite\MultisiteStore;
use WPMind\Multisite\MultisiteUI;
use WPMind\Provider\WenpaiCloud;

( static function (): void {
	$mode               = class_exists( 'Wenpai_Admin_UI', false ) ? Wenpai_Admin_UI::mode() : 'simple';
	$display            = SuiteIntegration::display();
	$brand_copy         = SuiteIntegration::brand_copy();
	$whitelabel_hidden  = ! empty( $brand_copy['whitelabel'] );
	$cloud              = SuiteIntegration::cloud_status();
	$is_pure_byok       = SuiteIntegration::is_pure_byok_mode( $cloud );
	$hide_wallet_ui     = $whitelabel_hidden || $is_pure_byok;
	$cloud_on           = ! empty( $cloud['enabled'] );
	$cloud_mode         = (string) ( $cloud['mode'] ?? get_option( 'wpmind_cloud_mode', 'primary' ) );
	$cloud_bound        = ! empty( $cloud['bound'] );
	$binding_source     = (string) ( $cloud['binding_source'] ?? ( $cloud_bound ? 'suite' : 'none' ) );
	$cloud_ready        = $cloud_on && $cloud_bound;
	$cloud_managed      = ! empty( $cloud['managed_by_suite'] );
	$wpcy_bound         = ! empty( $cloud['wpcy_bound'] );
	$wpcy_provisioned   = ! empty( $cloud['wpcy_provisioned'] );
	$wpcy_account_label = (string) ( $cloud['wpcy_account_label'] ?? '' );
	$wallet_breakdown   = is_array( $cloud['wallet_breakdown'] ?? null ) ? $cloud['wallet_breakdown'] : null;
	$breakdown_text     = (string) ( $cloud['wallet_breakdown_text'] ?? '' );
	$redeem_supported   = ! array_key_exists( 'redeem_supported', $cloud ) || ! empty( $cloud['redeem_supported'] );
	$starter_credits    = (int) ( $cloud['starter_credits'] ?? 500 );
	$unit_label         = (string) ( $cloud['unit_label'] ?? __( '积分', 'wpmind' ) );
	$base_url           = (string) ( $cloud['base_url'] ?? 'https://mind-api.wenpai.net/v1' );
	$saved_base         = (string) get_option( 'wpmind_cloud_base_url', '' );
	$bind_url           = $hide_wallet_ui ? '' : (string) ( $cloud['bind_url'] ?? '' );
	$site_uuid          = (string) ( $cloud['site_uuid'] ?? '' );
	$token_fp           = (string) ( $cloud['token_fingerprint'] ?? '' );
	$preferred_topup    = isset( $cloud['topup_url'] ) && is_string( $cloud['topup_url'] ) && '' !== trim( $cloud['topup_url'] )
		? trim( $cloud['topup_url'] )
		: null;
	$topup_url          = $hide_wallet_ui ? '' : WenpaiCloud::topup_url( $site_uuid, $preferred_topup );
	if ( $whitelabel_hidden && 0 === strpos( $topup_url, 'https://wenpai.net/' ) ) {
		$topup_url = '';
	}
	$can_one_click_provision = ! $hide_wallet_ui && $wpcy_bound && ! $wpcy_provisioned && ! $cloud_bound;
	$can_redeem_card         = ! $hide_wallet_ui && $redeem_supported && ( $cloud_bound || $wpcy_bound );
	$is_const                = defined( 'WPMIND_CLOUD_BASE_URL' ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_BASE_URL' ) );
	$is_token_const          = defined( 'WPMIND_CLOUD_TOKEN' ) && '' !== trim( (string) constant( 'WPMIND_CLOUD_TOKEN' ) );

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status notice banner.
	$cloud_notice = isset( $_GET['cloud_notice'] ) ? sanitize_key( wp_unslash( $_GET['cloud_notice'] ) ) : '';

	$gateway_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );
	if ( '' === $gateway_host ) {
		$gateway_host = 'mind-api.wenpai.net';
	}

	$ecosystems  = SuiteIntegration::ecosystem_integrations();
	$eco_count   = count( $ecosystems );
	$modules_url = AdminPage::url( [ 'tab' => 'modules' ] );
	$routing_url = AdminPage::url( [ 'tab' => 'routing' ] );

	$mode_defs = WenpaiCloud::mode_options();
	if ( $whitelabel_hidden ) {
		foreach ( $mode_defs as $mkey => $mdef ) {
			$mode_defs[ $mkey ]['desc'] = str_replace( '文派心思官方算力', __( '托管算力', 'wpmind' ), $mdef['desc'] );
		}
	}

	if ( ! isset( $mode_defs[ $cloud_mode ] ) ) {
		$cloud_mode = 'primary';
	}
	$mode_items = [];
	foreach ( $mode_defs as $mkey => $mdef ) {
		$mode_items[ $mkey ] = $mdef['label'];
	}

	$mode_switch = Wenpai_Admin_UI::mode_switch_html(
		[
			'wrap'  => false,
			'label' => __( '显示模式', 'wpmind' ),
			'items' => [
				[
					'label'   => __( '简单', 'wpmind' ),
					'href'    => AdminPage::url(
						[
							'tab'  => 'cloud',
							'mode' => 'simple',
						]
					),
					'current' => 'simple' === $mode,
				],
				[
					'label'   => __( '高级', 'wpmind' ),
					'href'    => AdminPage::url(
						[
							'tab'  => 'cloud',
							'mode' => 'advanced',
						]
					),
					'current' => 'advanced' === $mode,
				],
			],
		]
	);

	$page_lede = ( ! $hide_wallet_ui && ! $cloud_bound && $starter_credits > 0 )
		? sprintf(
			/* translators: 1: starter credits count, 2: billing unit label */
			__( '绑定站点即领 %1$s 体验%2$s，即开即用。', 'wpmind' ),
			number_format_i18n( $starter_credits ),
			$unit_label
		)
		: __( '免配多平台密钥，一站式托管站内模型调用。', 'wpmind' );

	wpmind_page_head(
		$brand_copy['cloud_tab'],
		$page_lede,
		$mode_switch
	);

	Wenpai_Admin_UI::subnav(
		[
			'label' => __( 'AI 服务子导航', 'wpmind' ),
			'items' => [
				[
					'label'   => $brand_copy['cloud_tab'],
					'href'    => AdminPage::url( [ 'tab' => 'cloud' ] ),
					'current' => true,
				],
				[
					'label'   => __( '文本服务商', 'wpmind' ),
					'href'    => AdminPage::url( [ 'tab' => 'services' ] ),
					'current' => false,
				],
				[
					'label'   => __( '图像生成', 'wpmind' ),
					'href'    => AdminPage::url(
						[
							'tab' => 'services',
							'sub' => 'image',
						]
					),
					'current' => false,
				],
				[
					'label'   => __( '智能路由', 'wpmind' ),
					'href'    => $routing_url,
					'current' => false,
				],
			],
		]
	);

	// 顶部核心四格指标（大字位仅放数字或「—」，状态词放副文或胶囊，避免大字位塞中文词）.
	$has_breakdown = is_array( $wallet_breakdown ) && '' !== $breakdown_text;
	$balance_empty = null === $cloud['credits_balance'];
	$balance_val   = ! $balance_empty
		? number_format_i18n( (int) $cloud['credits_balance'] )
		: '—';
	if ( $has_breakdown ) {
		$balance_label = __( '可用总积分', 'wpmind' );
		$balance_sub   = ! $balance_empty ? __( '积分', 'wpmind' ) : __( '待同步', 'wpmind' );
	} else {
		$balance_label = sprintf(
			/* translators: %s: billing unit label */
			__( '剩余%s', 'wpmind' ),
			$unit_label
		);
		if ( ! $balance_empty ) {
			$balance_sub = $unit_label;
		} elseif ( $cloud_bound ) {
			$balance_sub = __( '调用后同步', 'wpmind' );
		} elseif ( $can_one_click_provision ) {
			$balance_sub = __( '待开通', 'wpmind' );
		} else {
			$balance_sub = __( '待开通', 'wpmind' );
		}
	}

	$breakdown_line = '';
	if ( ( $cloud_bound || $wpcy_bound ) && $has_breakdown && ! $balance_empty ) {
		$breakdown_line = sprintf(
			/* translators: 1: formatted total available credits, 2: bucket breakdown summary */
			__( '可用总积分：%1$s（%2$s）', 'wpmind' ),
			$balance_val,
			$breakdown_text
		);
	} elseif ( ( $cloud_bound || $wpcy_bound ) && $has_breakdown ) {
		$breakdown_line = $breakdown_text;
	}

	$used_month = (int) ( $cloud['credits_used_month'] ?? 0 );
	$used_limit = $cloud['credits_limit_month'] ?? null;
	$has_limit  = null !== $used_limit && (int) $used_limit > 0;
	$used_sub   = $has_limit
		? sprintf(
			/* translators: %s: monthly credit limit */
			__( '上限 %s', 'wpmind' ),
			number_format_i18n( (int) $used_limit )
		)
		: $unit_label;

	if ( 'suite' === $binding_source ) {
		$site_status_text = '' !== $wpcy_account_label
			? sprintf(
				/* translators: %s: account label */
				__( '已绑定 · %s', 'wpmind' ),
				$wpcy_account_label
			)
			: ( '' !== $site_uuid ? __( '已绑定 · ', 'wpmind' ) . substr( $site_uuid, 0, 8 ) . '…' : $brand_copy['suite_host'] );
	} elseif ( 'standalone' === $binding_source ) {
		$site_status_text = __( '独立授权已连接', 'wpmind' );
	} elseif ( $wpcy_bound ) {
		$site_status_text = '' !== $wpcy_account_label
			? sprintf(
				/* translators: %s: account label */
				__( '待开通 · %s', 'wpmind' ),
				$wpcy_account_label
			)
			: __( '待开通通道', 'wpmind' );
	} else {
		$site_status_text = sprintf(
			/* translators: %s: passport or hosted account label */
			__( '未绑定%s', 'wpmind' ),
			$brand_copy['passport']
		);
	}

	$stat_cells = [
		[
			'id'    => 'balance',
			'icon'  => 'sparkle',
			'label' => $balance_label,
			'value' => $balance_val,
			'unit'  => $balance_sub,
			'empty' => $balance_empty,
		],
		[
			'id'    => 'used',
			'icon'  => 'pulse',
			'label' => __( '本月消耗', 'wpmind' ),
			'value' => number_format_i18n( $used_month ),
			'unit'  => $used_sub,
		],
		[
			'id'    => 'limit',
			'icon'  => 'globe',
			'label' => __( '月度上限', 'wpmind' ),
			'value' => $has_limit ? number_format_i18n( (int) $used_limit ) : '—',
			'unit'  => $has_limit ? $unit_label : __( '未设上限', 'wpmind' ),
			'empty' => ! $has_limit,
		],
		[
			'id'    => 'eco',
			'icon'  => 'lock',
			'label' => __( '联动插件', 'wpmind' ),
			'value' => (string) $eco_count,
			'unit'  => __( '个已接入', 'wpmind' ),
		],
	];

	$status_pill = $cloud_ready
		? Wenpai_Admin_UI::pill_html(
			[
				'text'  => __( '已连接', 'wpmind' ),
				'state' => 'ok',
			]
		)
		: ( $cloud_on
			? Wenpai_Admin_UI::pill_html(
				[
					'text'  => __( '待绑定', 'wpmind' ),
					'state' => 'warn',
				]
			)
			: Wenpai_Admin_UI::pill_html(
				[
					'text'  => __( '未开启', 'wpmind' ),
					'state' => 'mute',
				]
			) );
	?>

<div class="wenpai-stack" data-wenpai-mode-scope="<?php echo esc_attr( $mode ); ?>">
	<?php
	if ( '' !== $cloud_notice ) {
		$notice_map = [
			'connected'       => [
				'ok',
				sprintf(
					/* translators: 1: passport label, 2: cloud tab label */
					__( '站点已绑定%1$s，%2$s 已自动启用。', 'wpmind' ),
					$brand_copy['passport'],
					$brand_copy['cloud_tab']
				),
			],
			'disconnected'    => [ 'info', __( '已解除当前站点的独立授权令牌。', 'wpmind' ) ],
			'state_invalid'   => [ 'bad', __( '授权校验已过期或无效，请重新发起绑定。', 'wpmind' ) ],
			'exchange_failed' => [
				'bad',
				sprintf(
					/* translators: %s: passport label */
					__( '向%s换取授权令牌失败，请稍后重试。', 'wpmind' ),
					$brand_copy['passport']
				),
			],
			'missing_token'   => [ 'bad', __( '回调未包含有效授权码，请重新发起绑定。', 'wpmind' ) ],
		];
		if ( isset( $notice_map[ $cloud_notice ] ) ) {
			wpmind_notice(
				[
					'level' => $notice_map[ $cloud_notice ][0],
					'text'  => $notice_map[ $cloud_notice ][1],
				]
			);
		}
	}

	// ---- 1. 顶部四格状态条（未绑定时按渐进披露隐藏空白指标条，绑定或待一键开通后展示） ----
	if ( ! $hide_wallet_ui && ( $cloud_bound || $wpcy_bound ) ) :
		Wenpai_Admin_UI::card_open();
		?>
		<?php
		$classify_cloud_stat = static function ( array $cell ): array {
			$raw = trim( (string) ( $cell['value'] ?? '' ) );
			if ( ! empty( $cell['empty'] ) || '' === $raw || in_array( $raw, [ '—', '-', '--', '–' ], true ) ) {
				return [ 'wpmind-ov__stat-v is-empty', '—' ];
			}
			if ( 'text' === ( $cell['value_type'] ?? '' ) || 1 === preg_match( '/\p{Han}/u', $raw ) ) {
				return [ 'wpmind-ov__stat-v wpmind-ov__stat-v--text wenpai-stat__val--text', $raw ];
			}
			if ( 1 === preg_match( '/^[+-]?0+(?:\.0+)?(?:\s*%|\s*ms|\s*s|\s*px)?$/i', $raw ) ) {
				return [ 'wpmind-ov__stat-v is-zero', $raw ];
			}
			return [ 'wpmind-ov__stat-v', $raw ];
		};
		?>
		<div class="wpmind-ov__stats">
			<?php foreach ( $stat_cells as $cell ) : ?>
				<?php list( $cloud_val_class, $cloud_display_val ) = $classify_cloud_stat( $cell ); ?>
				<div class="wpmind-ov__stat">
					<span class="wpmind-ov__stat-ico"><?php echo AdminIcons::svg( $cell['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
					<div class="wpmind-ov__stat-text">
						<div class="wpmind-ov__stat-k"><?php echo esc_html( $cell['label'] ); ?></div>
						<div class="<?php echo esc_attr( $cloud_val_class ); ?>"><span id="<?php echo esc_attr( 'wpmind-cloud-stat-' . $cell['id'] ); ?>"><?php echo esc_html( $cloud_display_val ); ?></span><small id="<?php echo esc_attr( 'wpmind-cloud-stat-' . $cell['id'] . '-unit' ); ?>"><?php echo esc_html( $cell['unit'] ); ?></small></div>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<p class="wenpai-field__desc" id="wpmind-cloud-wallet-breakdown"<?php echo '' === $breakdown_line ? ' hidden' : ''; ?>><?php echo esc_html( $breakdown_line ); ?></p>
		<?php
		Wenpai_Admin_UI::card_close();
	endif;

	// ---- 1b. WPCY 通行证已绑定但心思未开通：单行一键授权开通 ----
	if ( $can_one_click_provision ) :
		$provision_desc = '' !== $wpcy_account_label
			? sprintf(
				/* translators: %s: bound WenPai account label */
				__( '当前站点已通过文派叶子绑定账号 %s，授权后自动下发心思 AI 专属令牌，无需手动复制密钥。', 'wpmind' ),
				$wpcy_account_label
			)
			: __( '当前站点已通过文派叶子绑定文派账号，授权后自动下发心思 AI 专属令牌，无需手动复制密钥。', 'wpmind' );
		Wenpai_Admin_UI::card_open( [ 'tight' => true ] );
		Wenpai_Admin_UI::row(
			[
				'icon_html'    => AdminIcons::svg( 'sparkle' ),
				'state'        => 'accent',
				'title'        => __( '文派通行证已就绪', 'wpmind' ),
				'desc'         => $provision_desc,
				'control_html' => Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '开通通道', 'wpmind' ),
						'type'    => 'button',
						'variant' => 'primary',
						'class'   => 'wpmind-cloud-provision',
						'attrs'   => [
							'data-wpmind-action' => 'provision-from-wpcy',
						],
					]
				),
			]
		);
		Wenpai_Admin_UI::card_close();
	endif;

	// ---- 2. 主设置卡：已绑定展示开关与混用策略；未绑定收束为单一连接主路径，隐藏禁用开关与混用策略 ----
	$wpmind_cloud_ready = $cloud_bound || '' !== $token_fp || $is_token_const;
	$main_card_title    = $brand_copy['cloud_service'];
	$main_card_sub      = $wpmind_cloud_ready
		? ( $whitelabel_hidden
			? $site_status_text
			: $site_status_text . ' · ' . __( '国内直连', 'wpmind' ) . ' (' . ( 'mind-api.wenpai.net' === $gateway_host ? 'mind-api' : $gateway_host ) . ')' )
		: ( $whitelabel_hidden
			? __( '配置托管站点令牌即可统一调用站内 AI 模型。', 'wpmind' )
			: __( '免海外信用卡，预付封顶不超扣，支持国内发票。', 'wpmind' ) );
	?>
	<form method="post" action="options.php" id="wpmind-cloud-settings-form">
		<?php
		settings_fields( 'wpmind_cloud_settings' );
		Wenpai_Admin_UI::card_open(
			[
				'title'             => $main_card_title,
				'sub'               => $main_card_sub,
				'tile'              => false,
				'head_actions_html' => $status_pill,
			]
		);

		$gateway_placeholder = $whitelabel_hidden ? 'https://' : $base_url;
		$gateway_desc        = $is_const
			? __( '当前由 wp-config.php 常量 WPMIND_CLOUD_BASE_URL 锁定。', 'wpmind' )
			: ( $whitelabel_hidden
				? __( '留空使用默认托管网关地址。', 'wpmind' )
				: __( '留空默认使用 https://mind-api.wenpai.net/v1。', 'wpmind' ) );
		$token_placeholder   = '' !== $token_fp
			? sprintf(
				/* translators: %s: masked token fingerprint */
				__( '已保存（指纹 %s），留空保持不变', 'wpmind' ),
				$token_fp
			)
			: ( $whitelabel_hidden
				? __( '内网或本地站可在此手动粘贴站点授权令牌', 'wpmind' )
				: __( '内网或本地站可在此手动粘贴文派通行证站点令牌', 'wpmind' ) );

		if ( $wpmind_cloud_ready ) :
			?>
		<div class="wenpai-field wenpai-field--toggle wenpai-field--row field">
			<div class="field-label"><label class="wenpai-field__label" for="wpmind-cloud-enabled"><?php echo esc_html( $whitelabel_hidden ? __( '托管算力', 'wpmind' ) : __( '官方算力', 'wpmind' ) ); ?></label></div>
			<div class="field-ctl">
				<?php
				$cloud_sw = Wenpai_Admin_Settings::switch_html(
					[
						'id'      => 'wpmind-cloud-enabled',
						'name'    => 'wpmind_cloud_enabled',
						'checked' => $cloud_on,
						'on'      => __( '已开启', 'wpmind' ),
						'off'     => __( '未开启', 'wpmind' ),
					]
				);
				echo $cloud_sw; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kit-escaped.
				?>
				<p class="wenpai-field__desc"><?php esc_html_e( '开启后无需单独配置各平台密钥即可直接调用。', 'wpmind' ); ?></p>
			</div>
		</div>

			<?php $cloud_mode_locked = class_exists( MultisiteStore::class ) && MultisiteStore::is_key_locked( 'wpmind_cloud_mode' ); ?>
		<div class="wenpai-field wenpai-field--row field<?php echo $cloud_mode_locked ? ' is-disabled' : ''; ?>">
			<div class="field-label"><span class="wenpai-field__label"><?php esc_html_e( '混用策略', 'wpmind' ); ?></span><?php echo class_exists( MultisiteUI::class ) ? MultisiteUI::provenance_badge_html( 'wpmind_cloud_mode' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
			<div class="field-ctl">
				<?php
				$mode_desc_map = [];
				foreach ( $mode_defs as $mkey => $mdef ) {
					$mode_desc_map[ $mkey ] = $mdef['desc'];
				}
				Wenpai_Admin_UI::seg_radio(
					[
						'name'     => 'wpmind_cloud_mode',
						'value'    => $cloud_mode,
						'items'    => $mode_items,
						'disabled' => $cloud_mode_locked,
						'label'    => __( '与自备 Key 混用策略', 'wpmind' ),
					]
				);
				?>
				<p class="wenpai-field__desc" id="wpmind-cloud-mode-desc" data-mode-descs="<?php echo esc_attr( (string) wp_json_encode( $mode_desc_map ) ); ?>"><?php echo esc_html( $mode_defs[ $cloud_mode ]['desc'] ); ?></p>
			</div>
		</div>

		<div class="wenpai-field wenpai-field--row field"<?php echo Wenpai_Admin_UI::mode_attrs( 'advanced' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_base_url"><?php esc_html_e( '自定义网关地址', 'wpmind' ); ?></label></div>
			<div class="field-ctl">
				<input type="url" id="wpmind_cloud_base_url" name="wpmind_cloud_base_url" value="<?php echo esc_attr( $saved_base ); ?>" placeholder="<?php echo esc_attr( $gateway_placeholder ); ?>" <?php disabled( $is_const ); ?>>
				<p class="wenpai-field__desc"><?php echo esc_html( $gateway_desc ); ?></p>
			</div>
		</div>

			<?php if ( ! $cloud_managed ) : ?>
			<div class="wenpai-field wenpai-field--row field"<?php echo Wenpai_Admin_UI::mode_attrs( 'advanced' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
				<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_token"><?php esc_html_e( '独立授权令牌', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="password" id="wpmind_cloud_token" name="wpmind_cloud_token" value="" data-wenpai-secret="1" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" placeholder="<?php echo esc_attr( $token_placeholder ); ?>" <?php disabled( $is_token_const ); ?>>
					<p class="wenpai-field__desc">
						<?php
						if ( $is_token_const ) {
							esc_html_e( '当前由 wp-config.php 常量 WPMIND_CLOUD_TOKEN 锁定。', 'wpmind' );
						} else {
							esc_html_e( '当前站点已完成授权，无需重复填写；如需更换令牌可输入新值后保存，或点击下方「解除绑定」重置。', 'wpmind' );
						}
						?>
					</p>
				</div>
			</div>
			<?php endif; ?>

			<?php
			$cloud_actions  = '<span class="wenpai-actions">';
			$cloud_actions .= Wenpai_Admin_UI::button_html(
				[
					'label'   => $cloud_bound ? __( '刷新积分', 'wpmind' ) : __( '测试连接', 'wpmind' ),
					'type'    => 'button',
					'variant' => 'secondary',
					'class'   => 'wpmind-cloud-refresh',
				]
			);
			if ( 'standalone' === $binding_source && ! $is_token_const && function_exists( 'admin_url' ) && function_exists( 'wp_nonce_url' ) ) {
				$disconnect_url = wp_nonce_url(
					admin_url( 'admin-post.php?action=wpmind_cloud_disconnect' ),
					'wpmind_cloud_disconnect'
				);
				$cloud_actions .= '<a class="btn btn-ghost" href="' . esc_url( $disconnect_url ) . '"'
					. wpmind_confirm_attrs(
						sprintf(
							/* translators: %s: cloud service tab label */
							__( '确定解除当前站点的独立授权令牌？解除后将停止通过 %s 发起请求。', 'wpmind' ),
							$brand_copy['cloud_tab']
						)
					)
					. '>' . esc_html__( '解除绑定', 'wpmind' ) . '</a>';
			}
			if ( '' !== $topup_url ) {
				$cloud_actions .= Wenpai_Admin_UI::button_html(
					[
						'label'   => sprintf(
							/* translators: %s: billing unit label */
							__( '补充%s', 'wpmind' ),
							$unit_label
						),
						'href'    => $topup_url,
						'variant' => 'secondary',
						'target'  => '_blank',
					]
				);
			}
			$cloud_actions .= Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '保存设置', 'wpmind' ),
					'type'    => 'submit',
					'name'    => 'submit',
					'variant' => 'primary',
				]
			);
			$cloud_actions .= '</span>';

			Wenpai_Admin_UI::card_foot(
				[
					'start'        => true,
					'meta'         => __( '内容零留存、不用于训练，可按需搭配自备密钥使用。', 'wpmind' ),
					'actions_html' => $cloud_actions,
				]
			);
		elseif ( ! $hide_wallet_ui ) :
			// 未绑定态：隐藏禁用开关与混用策略，聚焦单一「连接文派通行证」主路径 + 折叠手动令牌入口.
			?>
			<input type="hidden" name="wpmind_cloud_enabled" value="1">
			<input type="hidden" name="wpmind_cloud_mode" value="<?php echo esc_attr( $cloud_mode ); ?>">
			<?php
			$connect_actions = '<span class="wenpai-actions">';
			if ( ! $can_one_click_provision && '' !== $bind_url ) {
				$connect_actions .= Wenpai_Admin_UI::button_html(
					[
						'label'   => $cloud_managed
							? __( '打开文派叶子绑定', 'wpmind' )
							: __( '连接文派通行证', 'wpmind' ),
						'href'    => $bind_url,
						'variant' => 'primary',
					]
				);
			}
			$connect_actions .= Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '改用自有 API Key', 'wpmind' ),
					'href'    => AdminPage::url( [ 'tab' => 'services' ] ),
					'variant' => 'secondary',
				]
			);
			if ( '' !== $topup_url ) {
				$connect_actions .= Wenpai_Admin_UI::button_html(
					[
						'label'   => sprintf(
							/* translators: %s: billing unit label */
							__( '了解%s', 'wpmind' ),
							$unit_label
						),
						'href'    => $topup_url,
						'variant' => 'ghost',
						'target'  => '_blank',
					]
				);
			}
			$connect_actions .= '</span>';

			Wenpai_Admin_UI::empty_state(
				[
					'icon'        => 'cloud',
					'text'        => $can_one_click_provision
						? sprintf(
							/* translators: %s: managed compute label */
							__( '点击上方「开通通道」即可自动启用%s', 'wpmind' ),
							$brand_copy['cloud_service']
						)
						: sprintf(
							/* translators: %s: passport or hosted account label */
							__( '连接%s，开启全站托管算力', 'wpmind' ),
							$brand_copy['passport']
						),
					'meta'        => $starter_credits > 0
						? sprintf(
							/* translators: 1: starter credits count, 2: billing unit label */
							__( '免配多平台密钥，绑定即领 %1$s 体验%2$s；支持随时搭配自有服务商 API Key。', 'wpmind' ),
							number_format_i18n( $starter_credits ),
							$unit_label
						)
						: __( '免配多平台密钥，支持随时搭配自有服务商 API Key。', 'wpmind' ),
					'action_html' => $connect_actions,
				]
			);

			if ( ! $cloud_managed ) :
				ob_start();
				?>
				<div class="wenpai-field wenpai-field--row field">
					<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_token"><?php esc_html_e( '独立授权令牌', 'wpmind' ); ?></label></div>
					<div class="field-ctl">
						<input type="password" id="wpmind_cloud_token" name="wpmind_cloud_token" value="" data-wenpai-secret="1" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" placeholder="<?php echo esc_attr( $token_placeholder ); ?>" <?php disabled( $is_token_const ); ?>>
						<p class="wenpai-field__desc"><?php esc_html_e( '适用于内网或无法接收回调的本地开发站。', 'wpmind' ); ?></p>
					</div>
				</div>
				<div class="wenpai-field wenpai-field--row field">
					<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_base_url"><?php esc_html_e( '自定义网关地址', 'wpmind' ); ?></label></div>
					<div class="field-ctl">
						<input type="url" id="wpmind_cloud_base_url" name="wpmind_cloud_base_url" value="<?php echo esc_attr( $saved_base ); ?>" placeholder="<?php echo esc_attr( $gateway_placeholder ); ?>" <?php disabled( $is_const ); ?>>
						<p class="wenpai-field__desc"><?php echo esc_html( $gateway_desc ); ?></p>
					</div>
				</div>
				<div class="wenpai-actions">
					<?php
					Wenpai_Admin_UI::button(
						[
							'label'   => __( '保存令牌', 'wpmind' ),
							'type'    => 'submit',
							'name'    => 'submit',
							'variant' => 'secondary',
							'size'    => 'sm',
						]
					);
					Wenpai_Admin_UI::button(
						[
							'label'   => __( '测试连接', 'wpmind' ),
							'type'    => 'button',
							'variant' => 'ghost',
							'size'    => 'sm',
							'class'   => 'wpmind-cloud-refresh',
						]
					);
					?>
				</div>
				<?php
				$manual_token_body = (string) ob_get_clean();
				Wenpai_Admin_UI::fold_list(
					[
						'items' => [
							[
								'id'        => 'wpmind-cloud-manual-token',
								'title'     => __( '手动填入授权令牌（内网或本地站）', 'wpmind' ),
								'desc'      => __( '无法自动回调时可手动粘贴站点令牌并保存', 'wpmind' ),
								'open'      => 'advanced' === $mode,
								'body_html' => $manual_token_body,
							],
						],
					]
				);
			endif;
		else :
			// 纯自有密钥或白标未绑定态：直接提供干净令牌与网关入口，无禁用开关、无官方品牌露出.
			?>
			<input type="hidden" name="wpmind_cloud_enabled" value="1">
			<input type="hidden" name="wpmind_cloud_mode" value="<?php echo esc_attr( $cloud_mode ); ?>">
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_token"><?php esc_html_e( '站点授权令牌', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="password" id="wpmind_cloud_token" name="wpmind_cloud_token" value="" data-wenpai-secret="1" autocomplete="one-time-code" data-lpignore="true" data-1p-ignore="true" placeholder="<?php echo esc_attr( $token_placeholder ); ?>" <?php disabled( $is_token_const ); ?>>
					<p class="wenpai-field__desc"><?php esc_html_e( '当前站点处于自有密钥模式；如需启用托管算力，请填入站点授权令牌后保存。', 'wpmind' ); ?></p>
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field"<?php echo Wenpai_Admin_UI::mode_attrs( 'advanced' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
				<div class="field-label"><label class="wenpai-field__label" for="wpmind_cloud_base_url"><?php esc_html_e( '自定义网关地址', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="url" id="wpmind_cloud_base_url" name="wpmind_cloud_base_url" value="<?php echo esc_attr( $saved_base ); ?>" placeholder="<?php echo esc_attr( $gateway_placeholder ); ?>" <?php disabled( $is_const ); ?>>
					<p class="wenpai-field__desc"><?php echo esc_html( $gateway_desc ); ?></p>
				</div>
			</div>
			<?php
			Wenpai_Admin_UI::card_foot(
				[
					'start'   => true,
					'meta'    => __( '配置站点授权令牌后可按需搭配自有服务商密钥使用。', 'wpmind' ),
					'actions' => [
						[
							'label'   => __( '保存配置', 'wpmind' ),
							'type'    => 'submit',
							'name'    => 'submit',
							'variant' => 'primary',
						],
					],
				]
			);
		endif;
		Wenpai_Admin_UI::card_close();
		?>
	</form>

	<?php
	// ---- 2b. 静默折叠核销卡密入口（白标或纯 BYOK 时隐藏） ----
	if ( $can_redeem_card ) {
		$redeem_control = '<input type="text" id="wpmind-redeem-card-code" name="wpmind_redeem_card_code" value="" data-wenpai-secret="1" placeholder="WP-CASH-XXXX-XXXX-XXXX" autocomplete="off" spellcheck="false" data-lpignore="true" data-1p-ignore="true" aria-label="' . esc_attr__( '充值卡卡密', 'wpmind' ) . '">'
			. Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '核销充值卡', 'wpmind' ),
					'type'    => 'button',
					'variant' => 'secondary',
					'class'   => 'wpmind-redeem-card-btn',
					'attrs'   => [
						'data-wpmind-action' => 'redeem-card',
					],
				]
			);

		Wenpai_Admin_UI::disclosure(
			[
				'icon_html'    => AdminIcons::svg( 'sparkle' ),
				'title'        => __( '核销充值卡', 'wpmind' ),
				'meta'         => 'WP-CASH / WP-GIFT / WP-PROMO',
				'body_html'    => '<p class="meta" id="wpmind-redeem-card-status" role="status" aria-live="polite">' . esc_html__( '支持文派现金实付卡（WP-CASH）、通用赠卡（WP-GIFT）与定向体验卡（WP-PROMO），核销后计入共享积分余额。', 'wpmind' ) . '</p>',
				'control_html' => $redeem_control,
				'note'         => __( '大小写不敏感，核销过程不写入明文日志。', 'wpmind' ),
			]
		);
	}

	// ---- 3. 折叠参考卡 1：任务量与积分参考（渐进式披露，默认收起；白标或纯 BYOK 隐藏） ----
	if ( ! $hide_wallet_ui ) :
		$tiers = [
			[
				'icon'  => 'zap',
				'state' => 'ok',
				'title' => __( '轻量快速档', 'wpmind' ),
				'desc'  => __( 'qwen-flash / deepseek-chat · 每千积分约 2,000 条别名或 500 篇摘要', 'wpmind' ),
				'pill'  => __( '积分 0.5–2 / 次', 'wpmind' ),
				'tone'  => 'ok',
			],
			[
				'icon'  => 'sparkle',
				'state' => 'accent',
				'title' => __( '主力写作档', 'wpmind' ),
				'desc'  => __( 'qwen-plus / gpt-4o-mini · 每千积分约 100 篇长文润色或 80 次笔笙编辑器生成', 'wpmind' ),
				'pill'  => __( '积分 8–15 / 次', 'wpmind' ),
				'tone'  => 'mute',
			],
			[
				'icon'  => 'target',
				'state' => '',
				'title' => __( '深度推理档', 'wpmind' ),
				'desc'  => __( 'claude-sonnet / gpt-4o / deepseek-r1 · 每千积分约 150 次合规复核', 'wpmind' ),
				'pill'  => __( '积分 6–20 / 次', 'wpmind' ),
				'tone'  => 'mute',
			],
			[
				'icon'  => 'image',
				'state' => '',
				'title' => __( '视觉与生图', 'wpmind' ),
				'desc'  => __( 'qwen-vl / gpt-image · 每千积分约 150 张 Alt 识别或 40 张高清配图', 'wpmind' ),
				'pill'  => __( '按张计费', 'wpmind' ),
				'tone'  => 'mute',
			],
		];

		$tiers_rows_html = '';
		foreach ( $tiers as $tier ) {
			$tiers_rows_html .= Wenpai_Admin_UI::row_html(
				[
					'icon_html' => AdminIcons::svg( $tier['icon'] ),
					'state'     => $tier['state'],
					'title'     => $tier['title'],
					'desc'      => $tier['desc'],
					'pill'      => [
						'text'  => $tier['pill'],
						'state' => $tier['tone'],
					],
				]
			);
		}

		Wenpai_Admin_UI::disclosure(
			[
				'icon'      => 'sparkle',
				'title'     => __( '任务量与积分参考', 'wpmind' ),
				'meta'      => __( '每千积分 1 元 · 约耗积分 0.5–20 / 次', 'wpmind' ),
				'body_html' => '<div>' . $tiers_rows_html . '</div>',
				'note'      => __( '按实际请求长度计费，预付封顶不超扣；支持按月对公开具增值税发票。', 'wpmind' ),
			]
		);
	endif;

	// ---- 4. 折叠参考卡 2：生态共用与多站托管（默认收起；白标或纯 BYOK 模式隐藏） ----
	if ( ! $hide_wallet_ui ) :
		$eco_rows_html = Wenpai_Admin_UI::row_html(
			[
				'icon_html'    => AdminIcons::svg( 'modules' ),
				'state'        => $eco_count > 0 ? 'ok' : '',
				'title'        => __( '全站文派生态插件共用积分', 'wpmind' ),
				'desc'         => __( '文派素格、笔笙编辑器、文派备案、文派文档与文派智储共享额度，按插件独立记账。', 'wpmind' ),
				'control_html' => '<div class="wenpai-row wenpai-row--tight">'
					. Wenpai_Admin_UI::pill_html(
						[
							'text'  => sprintf(
								/* translators: %d: integrated ecosystem plugin count */
								__( '%d 个已联动', 'wpmind' ),
								$eco_count
							),
							'state' => $eco_count > 0 ? 'ok' : 'mute',
						]
					)
					. Wenpai_Admin_UI::button_html(
						[
							'label'   => __( '查看模块', 'wpmind' ),
							'href'    => $modules_url,
							'variant' => 'ghost',
							'size'    => 'sm',
						]
					)
					. '</div>',
			]
		) . Wenpai_Admin_UI::row_html(
			[
				'icon_html' => AdminIcons::svg( 'layers' ),
				'state'     => $cloud_managed ? 'ok' : '',
				'title'     => __( '建站工作室多站额度与白标托管', 'wpmind' ),
				'desc'      => __( '在文派通行证统一采购积分池并按客户站分配月度上限，客户后台不暴露主密钥。', 'wpmind' ),
				'pill'      => [
					'text'  => $cloud_managed ? __( '套件已托管', 'wpmind' ) : __( '支持白标交付', 'wpmind' ),
					'state' => $cloud_managed ? 'ok' : 'mute',
				],
			]
		);

		Wenpai_Admin_UI::disclosure(
			[
				'icon_html' => AdminIcons::svg( 'layers' ),
				'title'     => __( '生态共用与多站托管', 'wpmind' ),
				'meta'      => sprintf(
					/* translators: %d: integrated ecosystem plugin count */
					__( '已联动 %d 个插件 · 支持建站团队多站额度', 'wpmind' ),
					$eco_count
				),
				'body_html' => '<div>' . $eco_rows_html . '</div>',
			]
		);
	endif;
	?>
	<?php
	// ---- 5. 生态协同解锁门（规范底置，v0.18.9 独立卡片表面） ----
	if ( ! $can_one_click_provision && ! SuiteIntegration::is_pure_byok_mode() ) :
		$wpcy_manage_url = class_exists( 'Wenpai_Admin_Menu', false ) ? \Wenpai_Admin_Menu::url( 'wp-china-yes' ) : '';
		Wenpai_Admin_UI::unlock_gate(
			[
				'requires_plugin'     => 'wp-china-yes',
				'feature_title'       => $whitelabel_hidden
					? __( '站点托管与白标协同', 'wpmind' )
					: __( '文派通行证托管与全套白标协同', 'wpmind' ),
				'feature_desc'        => $whitelabel_hidden
					? __( '启用配套核心插件后解锁托管算力与全套白标。', 'wpmind' )
					: __( '启用文派叶子后解锁托管算力与全套白标。', 'wpmind' ),
				'active_desc'         => $whitelabel_hidden
					? __( '已联动配套核心插件，托管算力与白标已就绪。', 'wpmind' )
					: __( '已联动文派叶子，托管算力与白标已就绪。', 'wpmind' ),
				'active_status_label' => __( '已联动', 'wpmind' ),
				'manage_url'          => $wpcy_manage_url,
				'manage_label'        => __( '打开设置', 'wpmind' ),
				'whitelabel'          => $whitelabel_hidden,
			]
		);
	endif;
	?>
</div>
	<?php
} )();

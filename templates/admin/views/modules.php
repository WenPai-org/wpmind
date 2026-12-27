<?php
/**
 * 模块视图：上方已启用模块 module_grid + 更多可用模块列表 + 下方生态联动插件列表。
 *
 * @package WPMind
 */

defined( 'ABSPATH' ) || exit();

use WPMind\Admin\AdminIcons;
use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;
use WPMind\Core\ModuleLoader;
use WPMind\Modules\CostControl\UsageTracker;

( static function (): void {
	$wpmind_modules  = ModuleLoader::instance()->get_modules();
	$wpmind_on_list  = [];
	$wpmind_off_list = [];
	foreach ( $wpmind_modules as $mod_id => $mod ) {
		if ( ! empty( $mod['enabled'] ) ) {
			$wpmind_on_list[ $mod_id ] = $mod;
		} else {
			$wpmind_off_list[ $mod_id ] = $mod;
		}
	}

	$wpmind_total      = count( $wpmind_modules );
	$wpmind_enabled    = count( $wpmind_on_list );
	$ecosystem_plugins = SuiteIntegration::ecosystem_integrations();
	$whitelabel        = SuiteIntegration::is_whitelabel_hidden();

	$wpmind_module_switch = static function ( string $mod_id, array $mod ): string {
		$locked = empty( $mod['can_disable'] );
		if ( $locked ) {
			return Wenpai_Admin_UI::pill_html(
				[
					'text'  => __( '核心常开', 'wpmind' ),
					'state' => 'ok',
					'class' => 'wpmind-module-core-badge',
					'attrs' => [
						'title'          => __( '核心模块不可禁用', 'wpmind' ),
						'data-module-id' => $mod_id,
					],
				]
			);
		}

		$checked = ! empty( $mod['enabled'] );
		$name    = (string) ( $mod['name'] ?? $mod_id );

		return '<span class="wenpai-switch">'
			. '<input type="checkbox" role="switch" class="wenpai-switch__input wpmind-module-switch"'
			. ' data-module-id="' . esc_attr( $mod_id ) . '"'
			. ' aria-label="' . esc_attr( $name ) . '"'
			. ( $checked ? ' checked' : '' ) . '>'
			. '<span class="wenpai-switch__track" aria-hidden="true"></span>'
			. '</span>';
	};

	$wpmind_module_icon = static function ( string $mod_id, array $mod ): string {
		$icon_map = [
			'cost-control'       => 'dollar',
			'analytics'          => 'analytics',
			'exact-cache'        => 'database',
			'geo'                => 'globe',
			'api-gateway'        => 'cloud',
			'media-intelligence' => 'image',
			'auto-meta'          => 'sparkle',
		];
		$key      = $icon_map[ $mod_id ] ?? (string) ( $mod['icon'] ?? 'modules' );
		return AdminIcons::svg( $key ) ?: AdminIcons::svg( 'modules' );
	};

	$wpmind_entitlement_badge = static function ( string $mod_id, array $mod ): string {
		$badge = function_exists( 'apply_filters' )
			? (string) apply_filters( 'wpmind_module_badge', '', $mod_id, $mod )
			: '';
		if ( '' === $badge ) {
			return '';
		}
		return Wenpai_Admin_UI::pill_html(
			[
				'text'  => $badge,
				'state' => 'mute',
			]
		);
	};

	$lede = sprintf(
		/* translators: 1: enabled count, 2: total count */
		__( '已开启 %1$d / %2$d 个内置模块，开关即点即存。', 'wpmind' ),
		$wpmind_enabled,
		$wpmind_total
	);
	wpmind_page_head( __( '模块', 'wpmind' ), $lede );
	?>

<div class="wenpai-stack">
	<?php if ( ! empty( $wpmind_on_list ) ) : ?>
		<?php
		$grid_items = [];
		foreach ( $wpmind_on_list as $mod_id => $mod ) {
			$mod_id  = (string) $mod_id;
			$is_core = empty( $mod['can_disable'] );
			$badge   = function_exists( 'apply_filters' )
				? (string) apply_filters( 'wpmind_module_badge', '', $mod_id, $mod )
				: '';
			$status  = $is_core ? __( '核心模块', 'wpmind' ) : __( '已开启', 'wpmind' );
			if ( '' !== $badge ) {
				$status .= ' · ' . $badge;
			}

			$item = [
				'title'        => (string) ( $mod['name'] ?? $mod_id ),
				'desc'         => (string) ( $mod['description'] ?? '' ),
				'icon_html'    => $wpmind_module_icon( $mod_id, $mod ),
				'tone'         => '',
				'control_html' => $wpmind_module_switch( $mod_id, $mod ),
				'status'       => $status,
				'status_tone'  => 'ok',
				'class'        => 'wpmind-module-item is-enabled',
				'attrs'        => [ 'data-module-card' => $mod_id ],
			];
			if ( 'cost-control' === $mod_id ) {
				$item['action_label']   = __( '预算与用量', 'wpmind' );
				$item['action_url']     = AdminPage::url( [ 'tab' => 'analytics' ] );
				$item['action_variant'] = 'ghost';
			} elseif ( 'analytics' === $mod_id ) {
				$item['action_label']   = __( '查看分析', 'wpmind' );
				$item['action_url']     = AdminPage::url( [ 'tab' => 'analytics' ] );
				$item['action_variant'] = 'ghost';
			} elseif ( ! empty( $mod['settings_tab'] ) ) {
				$item['action_label']   = __( '配置', 'wpmind' );
				$item['action_url']     = AdminPage::url(
					[
						'tab'    => 'module',
						'module' => $mod_id,
					]
				);
				$item['action_variant'] = 'ghost';
			}
			$grid_items[] = $item;
		}
		Wenpai_Admin_UI::module_grid( [ 'items' => $grid_items ] );
		?>
	<?php endif; ?>

	<?php if ( ! empty( $wpmind_off_list ) ) : ?>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title'             => __( '更多可用模块', 'wpmind' ),
				'tile'              => false,
				'head_actions_html' => Wenpai_Admin_UI::pill_html(
					[
						'text'  => sprintf(
							/* translators: %d: inactive module count */
							__( '%d 项未开启', 'wpmind' ),
							count( $wpmind_off_list )
						),
						'state' => 'mute',
					]
				),
			]
		);
		foreach ( $wpmind_off_list as $mod_id => $mod ) {
			$mod_id     = (string) $mod_id;
			$badge_html = $wpmind_entitlement_badge( $mod_id, $mod );
			$title_html = esc_html( (string) ( $mod['name'] ?? $mod_id ) );
			if ( '' !== $badge_html ) {
				$title_html .= ' ' . $badge_html;
			}

			Wenpai_Admin_UI::row(
				[
					'icon_html'    => $wpmind_module_icon( $mod_id, $mod ),
					'title_html'   => $title_html,
					'desc'         => (string) ( $mod['description'] ?? '' ),
					'control_html' => $wpmind_module_switch( $mod_id, $mod ),
					'class'        => 'wpmind-module-item is-disabled',
					'attrs'        => [ 'data-module-card' => $mod_id ],
				]
			);
		}
		Wenpai_Admin_UI::card_foot(
			[
				'start' => true,
				'meta'  => __( '按需启用可减少非必要加载，核心模块不可关闭。', 'wpmind' ),
			]
		);
		Wenpai_Admin_UI::card_close();
		?>
	<?php endif; ?>

	<?php
	// ---- 列表卡：已安装并启用的文派生态插件 ----
	$eco_count       = count( $ecosystem_plugins );
	$eco_ready_count = 0;
	foreach ( $ecosystem_plugins as $eco_item ) {
		if ( 'ok' === $eco_item['status_tone'] ) {
			++$eco_ready_count;
		}
	}
	if ( 0 === $eco_count ) {
		$eco_pill_text = sprintf(
			/* translators: %d: detected ecosystem plugin count */
			__( '%d 个已识别', 'wpmind' ),
			0
		);
		$eco_pill_state = 'mute';
	} elseif ( $eco_ready_count === $eco_count ) {
		$eco_pill_text = sprintf(
			/* translators: %d: integrated ecosystem plugin count */
			__( '%d 个已联动', 'wpmind' ),
			$eco_count
		);
		$eco_pill_state = 'ok';
	} else {
		$eco_pill_text = sprintf(
			/* translators: %d: detected ecosystem plugin count */
			__( '%d 个已检测', 'wpmind' ),
			$eco_count
		);
		$eco_pill_state = $eco_ready_count > 0 ? 'ok' : 'warn';
	}

	Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '智能联动插件', 'wpmind' ),
			'tile'              => false,
			'head_actions_html' => Wenpai_Admin_UI::pill_html(
				[
					'text'  => $eco_pill_text,
					'state' => $eco_pill_state,
				]
			),
		]
	);

	if ( empty( $ecosystem_plugins ) ) {
		echo '<p class="meta">' . esc_html(
			$whitelabel
				? __( '当前未检测到已启用的生态联动插件。', 'wpmind' )
				: __( '当前未检测到已启用的文派生态插件。启用文派叶子、文派小蜜蜂、笔笙编辑器、文派素格、文派备案、文派文档或文派智储后，会自动显示在此列表。', 'wpmind' )
		) . '</p>';
	} else {
		foreach ( $ecosystem_plugins as $eco ) {
			$title_html = esc_html( $eco['name'] );
			if ( '' !== $eco['feature'] ) {
				$title_html .= ' ' . Wenpai_Admin_UI::pill_html(
					[
						'text'  => $eco['feature'],
						'state' => 'mute',
					]
				);
			}

			$desc_parts = [];
			if ( '' !== $eco['desc'] ) {
				$desc_parts[] = $eco['desc'];
			}
			if ( $eco['requests'] > 0 ) {
				$tok_fmt      = class_exists( UsageTracker::class )
					? UsageTracker::format_tokens( $eco['tokens'] )
					: number_format_i18n( $eco['tokens'] );
				$desc_parts[] = sprintf(
					/* translators: 1: request count, 2: token count */
					__( '累计 %1$s 次调用 · %2$s 词元', 'wpmind' ),
					number_format_i18n( $eco['requests'] ),
					$tok_fmt
				);
			}

			$eco_status = '' !== $eco['status']
				? $eco['status']
				: __( '已联动', 'wpmind' );
			$eco_tone   = in_array( $eco['status_tone'], [ 'ok', 'warn', 'bad', 'mute' ], true )
				? $eco['status_tone']
				: 'ok';

			$right_html = '<div class="wenpai-row wenpai-row--tight">'
				. Wenpai_Admin_UI::pill_html(
					[
						'text'  => $eco_status,
						'state' => $eco_tone,
					]
				);
			if ( '' !== $eco['settings_url'] ) {
				$right_html .= Wenpai_Admin_UI::button_html(
					[
						'label'   => __( '设置', 'wpmind' ),
						'href'    => $eco['settings_url'],
						'variant' => 'ghost',
						'size'    => 'sm',
					]
				);
			}
			$right_html .= '</div>';

			$eco_icon_key  = '' !== $eco['icon'] ? $eco['icon'] : 'plug';
			$eco_icon_html = ( class_exists( 'Wenpai_Admin_Icons', false ) && Wenpai_Admin_Icons::has( $eco_icon_key ) )
				? Wenpai_Admin_Icons::svg( $eco_icon_key )
				: ( AdminIcons::svg( $eco_icon_key )
					?: ( class_exists( 'Wenpai_Admin_Icons', false ) ? Wenpai_Admin_Icons::svg( 'plug' ) : AdminIcons::svg( 'package' ) ) );

			Wenpai_Admin_UI::row(
				[
					'icon_html'    => $eco_icon_html,
					'title_html'   => $title_html,
					'desc'         => implode( ' · ', $desc_parts ),
					'control_html' => $right_html,
				]
			);
		}
	}

	Wenpai_Admin_UI::card_foot(
		[
			'start' => true,
			'meta'  => $whitelabel
				? __( '已联动插件共用当前站点的服务商路由与预算设置。', 'wpmind' )
				: __( '生态插件共用当前站点的服务商路由、预算与统一积分账本。', 'wpmind' ),
		]
	);
	Wenpai_Admin_UI::card_close();

	$active_eco_slugs     = array_values( array_filter( array_column( $ecosystem_plugins, 'slug' ), 'is_string' ) );
	$remaining_affiliated = array_values(
		array_diff(
			[ 'wpbee', 'bisheng', 'wpslug', 'wpdocs', 'wpsss', 'wpicp' ],
			$active_eco_slugs
		)
	);

	if ( ! empty( $remaining_affiliated ) ) {
		Wenpai_Admin_UI::affiliated_plugins(
			[
				'current_slug'    => 'wpmind',
				'title'           => __( '文派联属插件', 'wpmind' ),
				'only'            => $remaining_affiliated,
				'show_all_drawer' => false,
				'show_partners'   => false,
				'show_learn_more' => true,
				'whitelabel'      => $whitelabel,
				'synergies'       => [
					'wpbee'   => __( '将站点、WooCommerce 与文派心思治理能力安全接入 Claude、ChatGPT、Cursor 等外部 MCP 客户端（权限收敛、二次确认、30 天撤销）。', 'wpmind' ),
					'bisheng' => __( '在笔笙前台编辑中直接复用文派心思大模型通道与文案改写。', 'wpmind' ),
					'wpslug'  => __( '文章、分类与媒体标题转英文别名时复用文派心思模型路由。', 'wpmind' ),
					'wpdocs'  => __( '为站点知识库文档提供 AI 摘要与语义检索支持。', 'wpmind' ),
					'wpsss'   => __( '生成的图片与媒体素材自动同步至对象存储与 CDN。', 'wpmind' ),
					'wpicp'   => __( '复用文派心思模型辅助核验页面广告法合规提示。', 'wpmind' ),
				],
			]
		);
	}
	?>
</div>
	<?php
} )();

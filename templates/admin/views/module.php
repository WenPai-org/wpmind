<?php
/**
 * 模块设置视图：外层 Shell::subpage_head（1120px 满宽）+ 模块模板。
 *
 * @package WPMind
 */

defined( 'ABSPATH' ) || exit();

use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;

$wpmind_module_id = AdminPage::current_module();
$wpmind_modules   = \WPMind\Core\ModuleLoader::instance()->get_modules();
$wpmind_module    = $wpmind_modules[ $wpmind_module_id ] ?? null;
$wpmind_display   = SuiteIntegration::display();

$wpmind_tpl = WPMIND_PLUGIN_DIR . 'modules/' . $wpmind_module_id . '/templates/settings.php';
if ( ! file_exists( $wpmind_tpl ) ) {
	$wpmind_tpl = WPMIND_PLUGIN_DIR . 'modules/' . $wpmind_module_id . '/templates/dashboard.php';
}

if ( ! file_exists( $wpmind_tpl ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	include WPMIND_PLUGIN_DIR . 'templates/admin/views/modules.php';
	return;
}

$wpmind_name = (string) ( $wpmind_module['name'] ?? $wpmind_module_id );
$wpmind_desc = (string) ( $wpmind_module['description'] ?? '' );
$wpmind_on   = ! empty( $wpmind_module['enabled'] );

$wpmind_pill_text  = $wpmind_on ? __( '已开启', 'wpmind' ) : __( '未开启', 'wpmind' );
$wpmind_pill_state = $wpmind_on ? 'ok' : 'mute';
if ( $wpmind_on && 'api-gateway' === $wpmind_module_id && '1' !== get_option( 'wpmind_gateway_enabled', '0' ) ) {
	$wpmind_pill_text  = __( '已加载 · 网关未启用', 'wpmind' );
	$wpmind_pill_state = 'warn';
} elseif ( $wpmind_on && 'exact-cache' === $wpmind_module_id && '0' === (string) get_option( 'wpmind_exact_cache_enabled', '1' ) ) {
	$wpmind_pill_text  = __( '已加载 · 缓存未启用', 'wpmind' );
	$wpmind_pill_state = 'warn';
}

$wpmind_aside_pills = [];
if ( 'geo' === $wpmind_module_id && empty( $wpmind_display['whitelabel'] ) ) {
	$wpmind_aside_pills[] = Wenpai_Admin_UI::pill_html(
		[
			'text'  => __( '由寻鹿 GEO 提供', 'wpmind' ),
			'state' => 'mute',
		]
	);
}
$wpmind_aside_pills[] = Wenpai_Admin_UI::pill_html(
	[
		'text'  => $wpmind_pill_text,
		'state' => $wpmind_pill_state,
	]
);
$wpmind_aside_html    = count( $wpmind_aside_pills ) > 1
	? '<span class="wenpai-row wenpai-row--tight">' . implode( '', $wpmind_aside_pills ) . '</span>'
	: $wpmind_aside_pills[0];

// 二级详情页头统一放在 .wenpai-stack 外侧，保持 1120px 满宽与顶栏、页脚对齐。
Wenpai_Admin_Shell::subpage_head(
	[
		'title'      => $wpmind_name,
		'back_url'   => AdminPage::url( [ 'tab' => 'modules' ] ),
		'back_label' => __( '返回模块列表', 'wpmind' ),
		'lede'       => $wpmind_desc,
		'aside_html' => $wpmind_aside_html,
	]
);
?>

<div class="wenpai-stack">
	<?php if ( ! $wpmind_on ) : ?>
		<?php
		Wenpai_Admin_UI::card_open();
		Wenpai_Admin_UI::empty_state(
			[
				'icon'   => 'tools',
				'text'   => __( '该模块尚未开启', 'wpmind' ),
				'meta'   => __( '在模块列表中开启后，即可在此配置该模块选项。', 'wpmind' ),
				'action' => [
					'label'   => __( '打开模块页', 'wpmind' ),
					'href'    => AdminPage::url( [ 'tab' => 'modules' ] ),
					'variant' => 'primary',
				],
			]
		);
		Wenpai_Admin_UI::card_close();
		?>
	<?php else : ?>
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		include $wpmind_tpl;
		?>
	<?php endif; ?>
</div>

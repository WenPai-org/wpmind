<?php
/**
 * 帮助与支持视图：基于 kit Wenpai_Admin_UI::help_page()（快速入口 + 折叠问答 + 环境与支持信息）。
 *
 * @package WPMind
 */

defined( 'ABSPATH' ) || exit();

use WPMind\Admin\AdminIcons;
use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;
use WPMind\Admin\Telemetry;
use WPMind\Core\ModuleLoader;
use WPMind\Failover\FailoverManager;

( static function (): void {
	$wpmind_display = SuiteIntegration::display();
	$brand_copy     = SuiteIntegration::brand_copy();
	$whitelabel     = ! empty( $brand_copy['whitelabel'] );

	$tools_btn = Wenpai_Admin_UI::button_html(
		[
			'label'   => __( '诊断与工具', 'wpmind' ),
			'href'    => AdminPage::url( [ 'tab' => 'tools' ] ),
			'variant' => 'secondary',
		]
	);

	wpmind_page_head(
		__( '帮助与支持', 'wpmind' ),
		'',
		$tools_btn
	);

	// 1. 快速入口（最多 3 项，白标自动隐藏官方外链）。
	$quick_links = [
		[
			'icon'  => 'sparkle',
			'title' => __( '配置 AI 服务', 'wpmind' ),
			'desc'  => __( '开启官方算力或接入模型服务商密钥', 'wpmind' ),
			'href'  => AdminPage::url( [ 'tab' => 'cloud' ] ),
		],
	];
	if ( '' !== $wpmind_display['docs_url'] ) {
		$quick_links[] = [
			'icon_html' => AdminIcons::svg( 'doc' ),
			'title'     => __( '使用文档', 'wpmind' ),
			'desc'      => __( '配置指引、模块说明与开发接口文档', 'wpmind' ),
			'href'      => $wpmind_display['docs_url'],
			'target'    => '_blank',
			'official'  => ! $whitelabel,
		];
	}
	if ( '' !== $wpmind_display['feedback_url'] ) {
		$quick_links[] = [
			'icon'     => 'feedback',
			'title'    => __( '问题反馈', 'wpmind' ),
			'desc'     => __( '提交使用问题或功能建议', 'wpmind' ),
			'href'     => $wpmind_display['feedback_url'],
			'target'   => '_blank',
			'official' => ! $whitelabel,
		];
	}

	// 2. 折叠问答分组（kit 默认无编号、可折叠、线框 bare 图标）。
	$groups = [
		[
			'title' => __( '快速配置与路由', 'wpmind' ),
			'icon'  => 'sparkle',
			'open'  => true,
			'steps' => [
				[
					'title' => $whitelabel
						? __( '托管算力与自有 API Key 可以同时启用吗？', 'wpmind' )
						: __( '官方算力与自有 API Key 可以同时启用吗？', 'wpmind' ),
					'body'  => sprintf(
						/* translators: %s: cloud service tab label */
						__( '可以。启用后两者会一起参与智能路由，可在「AI 服务 → %s」选择混用策略，或在「智能路由」页固定优先顺序。', 'wpmind' ),
						$brand_copy['cloud_tab']
					),
				],
				[
					'title' => __( '如何按需启用能力模块？', 'wpmind' ),
					'body'  => __( '进入「模块」页按需开关 GEO 优化、精确缓存、API 网关等内置模块，开关即点即存；核心模块常驻运行。', 'wpmind' ),
				],
				[
					'title' => $whitelabel
						? __( '如何联动全站其他已安装插件？', 'wpmind' )
						: __( '如何联动全站文派生态插件？', 'wpmind' ),
					'body'  => $whitelabel
						? __( '在支持站内 AI 联动的插件中开启 AI 能力后，会自动经当前网关统一路由与记账。', 'wpmind' )
						: __( '在文派素格、笔笙编辑器、文派备案、文派文档或文派智储中开启 AI 能力后，会自动经文派心思统一路由与记账。', 'wpmind' ),
				],
			],
		],
		[
			'title' => __( '密钥托管与安全', 'wpmind' ),
			'icon'  => 'shield-check',
			'open'  => false,
			'steps' => [
				[
					'title' => __( '如何通过 wp-config.php 锁定模型服务商密钥？', 'wpmind' ),
					'body'  => __( '定义 WPMIND_LOCKED_PROVIDERS 与 WPMIND_API_KEYS 常量后，对应模型服务商密钥由配置文件托管，后台自动隐藏输入框。', 'wpmind' ),
				],
				[
					'title' => __( 'API Key 在站点中如何保存？', 'wpmind' ),
					'body'  => __( '所有模型服务商的 API Key 均加密存储，后台仅显示脱敏指纹；导出端点配置与诊断包时自动剔除密钥。', 'wpmind' ),
				],
			],
		],
		[
			'title' => __( '故障排查与诊断', 'wpmind' ),
			'icon'  => 'tools',
			'open'  => false,
			'steps' => [
				[
					'title' => __( '如何排查某项模型服务暂停或连接失败？', 'wpmind' ),
					'body'  => __( '在「AI 服务 → 文本服务商」页展开对应端点点击「测试连接」，或到「工具」页导出脱敏诊断包提交支持。', 'wpmind' ),
				],
				[
					'title' => __( '批量生成任务会直接覆盖已有内容吗？', 'wpmind' ),
					'body'  => __( '不会。批量任务采用预演、审核、写入与撤销流程，仅已批准项会写入内容，且支持回退原值。', 'wpmind' ),
				],
			],
		],
	];

	// 3. 折叠环境与支持信息（支持一键复制，不含密钥）。
	$modules        = class_exists( ModuleLoader::class ) ? ModuleLoader::instance()->get_modules() : [];
	$total_modules  = count( $modules );
	$active_modules = count( array_filter( $modules, static fn( $m ) => ! empty( $m['enabled'] ) ) );

	$cloud        = SuiteIntegration::cloud_status();
	$cloud_ready  = ! empty( $cloud['enabled'] ) && ! empty( $cloud['bound'] );
	$providers    = class_exists( FailoverManager::class ) ? FailoverManager::instance()->get_status_summary() : [];
	$online_count = $cloud_ready ? 1 : 0;
	foreach ( $providers as $pid => $p ) {
		if ( 'wenpai_cloud' === (string) $pid && ! empty( $cloud['enabled'] ) ) {
			continue;
		}
		$state = (string) ( $p['state'] ?? '' );
		if ( 'healthy' === $state || 'closed' === $state ) {
			++$online_count;
		}
	}

	$wp_version   = (string) get_bloginfo( 'version' );
	$modules_text = sprintf(
		/* translators: 1: enabled module count, 2: total module count */
		__( '%1$d / %2$d 个', 'wpmind' ),
		$active_modules,
		$total_modules
	);
	$services_text = $online_count > 0
		? sprintf(
			/* translators: %d: online model service count */
			__( '%d 项在线', 'wpmind' ),
			$online_count
		)
		: __( '待配置', 'wpmind' );

	$product_label = $whitelabel ? $wpmind_display['brand'] : $wpmind_display['plugin_name'];
	$copy_lines    = [
		sprintf( '%s: %s', $product_label, WPMIND_VERSION ),
		sprintf( 'WordPress: %s', $wp_version ),
		sprintf( 'PHP: %s', PHP_VERSION ),
		sprintf( 'Modules: %d/%d', $active_modules, $total_modules ),
		sprintf( 'Online Services: %d', $online_count ),
	];

	$wpmind_help_diagnostics = [
		'title'     => __( '环境与支持信息', 'wpmind' ),
		'meta'      => sprintf( '%1$s %2$s · PHP %3$s', $product_label, WPMIND_VERSION, PHP_VERSION ),
		'items'     => [
			[
				'label' => __( '当前版本', 'wpmind' ),
				'value' => WPMIND_VERSION,
			],
			[
				'label' => __( 'WordPress / PHP', 'wpmind' ),
				'value' => sprintf( 'WordPress %1$s · PHP %2$s', $wp_version, PHP_VERSION ),
			],
			[
				'label' => __( '已启用模块', 'wpmind' ),
				'value' => $modules_text,
			],
			[
				'label' => __( '可用模型服务', 'wpmind' ),
				'value' => $services_text,
			],
		],
		'copy_text' => implode( "\n", $copy_lines ),
		'note'      => __( '提交支持工单时可复制附带，不含密钥。', 'wpmind' ),
	];

	Wenpai_Admin_UI::help_page(
		[
			'slug'             => 'wpmind',
			'whitelabel'       => $whitelabel,
			'quick_links'      => $quick_links,
			'groups'           => $groups,
			'telemetry_opt_in' => Telemetry::help_page_config( $wpmind_display ),
			'diagnostics'      => $wpmind_help_diagnostics,
		]
	);

	Wenpai_Admin_UI::affiliated_plugins(
		[
			'current_slug'    => 'wpmind',
			'only'            => [ 'wp-china-yes', 'wpbee', 'bisheng', 'wpicp', 'wpsss', 'wpslug', 'wpphoto', 'wpdocs', 'wpcomments', 'wp-chinese-converter', 'wp-multisite-dashboard' ],
			'show_all_drawer' => false,
			'show_partners'   => false,
			'whitelabel'      => $whitelabel,
			'show_learn_more' => true,
			'synergies'       => [
				'wp-china-yes'           => __( '统一托管文派通行证站点身份、全套白标与环境诊断汇总。', 'wpmind' ),
				'wpbee'                  => __( '将站点、WooCommerce 与文派心思治理能力桥接至外部 MCP 客户端。', 'wpmind' ),
				'bisheng'                => __( '在笔笙前台编辑中复用文派心思模型路由与统一积分账本。', 'wpmind' ),
				'wpicp'                  => __( '在广告法合规复核中复用文派心思站内 AI 通道。', 'wpmind' ),
				'wpsss'                  => __( '媒体与内容安全审核复用文派心思审核通道。', 'wpmind' ),
				'wpslug'                 => __( '文章、分类与媒体英文别名翻译复用文派心思模型路由。', 'wpmind' ),
				'wpphoto'                => __( '按文章语境智能推荐高清配图并输出结构化数据。', 'wpmind' ),
				'wpdocs'                 => __( '为文档站提供 AI 摘要、问答检索与 Markdown Feed 联动。', 'wpmind' ),
				'wpcomments'             => __( '提供智能垃圾评论复核与常用回复草稿辅助。', 'wpmind' ),
				'wp-chinese-converter'   => __( '提供语境地区词表校对与歧义词消歧建议。', 'wpmind' ),
				'wp-multisite-dashboard' => __( '为文派多站点每日巡检简报提供统一模型网关支持。', 'wpmind' ),
			],
		]
	);
} )();

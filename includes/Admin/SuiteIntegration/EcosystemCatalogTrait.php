<?php
/**
 * WPMind 文派生态伴生插件矩阵探测 Trait.
 *
 * @package WPMind\Admin\SuiteIntegration
 */

declare( strict_types=1 );

namespace WPMind\Admin\SuiteIntegration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 伴生插件安装/激活探测与生态集成目录构建.
 */
trait EcosystemCatalogTrait {

	/**
	 * Detect installed & active WenPai ecosystem plugins and their WPMind integration status.
	 *
	 * Uses multi-signal detection (active plugin file, version constant, or loaded class) so
	 * active companion plugins are always recognized even before WPMind has an API key configured.
	 * Ecosystem plugins may also self-register or enrich entries via the
	 * `wpmind_ecosystem_integrations` filter. Only entries with `active => true` are returned.
	 *
	 * @return array<int, array{
	 *     slug: string,
	 *     name: string,
	 *     desc: string,
	 *     feature: string,
	 *     icon: string,
	 *     version: string,
	 *     settings_url: string,
	 *     requests: int,
	 *     tokens: int,
	 *     status: string,
	 *     status_tone: string,
	 *     active: bool
	 * }>
	 */
	public static function ecosystem_integrations(): array {
		$by_caller = [];
		if ( class_exists( UsageTracker::class ) ) {
			$ctx_stats = UsageTracker::get_context_stats();
			foreach ( $ctx_stats as $ctx_key => $row ) {
				$caller = (string) ( $row['caller_plugin'] ?? '' );
				if ( '' === $caller ) {
					$caller = (string) $ctx_key;
				}
				if ( '' === $caller ) {
					continue;
				}
				if ( ! isset( $by_caller[ $caller ] ) ) {
					$by_caller[ $caller ] = [
						'requests' => 0,
						'tokens'   => 0,
					];
				}
				$by_caller[ $caller ]['requests'] += (int) ( $row['requests'] ?? 0 );
				$by_caller[ $caller ]['tokens']   += (int) ( $row['input_tokens'] ?? 0 ) + (int) ( $row['output_tokens'] ?? 0 );
			}
		}

		$menu_url = static function ( string $slug ): string {
			if ( class_exists( 'Wenpai_Admin_Menu', false ) ) {
				return (string) \Wenpai_Admin_Menu::url( $slug );
			}
			return '';
		};

		$items = [];

		// 1. 文派叶子（WPCY.COM）.
		if ( self::is_companion_active(
			[ 'wp-china-yes/wp-china-yes.php' ],
			[ 'WPCY_VERSION', 'WP_CHINA_YES_VERSION' ],
			[ 'WenPai\\ChinaYes\\Plugin', 'WP_China_Yes' ]
		) ) {
			$wpcy_ver              = defined( 'WPCY_VERSION' )
				? (string) constant( 'WPCY_VERSION' )
				: ( defined( 'WP_CHINA_YES_VERSION' ) ? (string) constant( 'WP_CHINA_YES_VERSION' ) : '' );
			$wpcy_stats            = $by_caller['wp-china-yes'] ?? ( $by_caller['wpcy'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			] );
			$items['wp-china-yes'] = [
				'slug'         => 'wp-china-yes',
				'name'         => __( '文派叶子（WPCY.COM）', 'wpmind' ),
				'desc'         => __( '共享站点通行证、服务健康汇总与官方算力托管通道。', 'wpmind' ),
				'feature'      => __( '生态中枢 / 积分托管', 'wpmind' ),
				'icon'         => 'wpcy',
				'version'      => $wpcy_ver,
				'settings_url' => $menu_url( 'wpcy' ),
				'requests'     => (int) $wpcy_stats['requests'],
				'tokens'       => (int) $wpcy_stats['tokens'],
				'status'       => __( '已联动', 'wpmind' ),
				'status_tone'  => 'ok',
				'active'       => true,
			];
		}

		// 2. 文派小蜜蜂（WPBee）.
		if ( self::is_wpbee_active() ) {
			$wpbee_ver      = defined( 'WPBEE_VERSION' )
				? (string) constant( 'WPBEE_VERSION' )
				: ( defined( 'WPBEE_CONNECT_VERSION' ) ? (string) constant( 'WPBEE_CONNECT_VERSION' ) : '' );
			$wpbee_external = self::is_wpbee_external_enabled();
			$wpbee_stats    = $by_caller['wpbee'] ?? ( $by_caller['wpbee-connect'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			] );
			$items['wpbee'] = [
				'slug'         => 'wpbee',
				'name'         => __( '文派小蜜蜂（WPBee）', 'wpmind' ),
				'desc'         => $wpbee_external
					? __( '外部 AI 客户端可通过 MCP 安全调用站点、WooCommerce 与心思治理能力。', 'wpmind' )
					: __( '已安装文派小蜜蜂，请在小蜜蜂设置中开启外部 MCP 工具接入。', 'wpmind' ),
				'feature'      => __( 'MCP 远程运维', 'wpmind' ),
				'icon'         => 'server',
				'version'      => $wpbee_ver,
				'settings_url' => self::wpbee_settings_url(),
				'requests'     => (int) $wpbee_stats['requests'],
				'tokens'       => (int) $wpbee_stats['tokens'],
				'status'       => $wpbee_external
					? __( '已联动 · 4 项治理能力', 'wpmind' )
					: __( '外部工具未开启', 'wpmind' ),
				'status_tone'  => $wpbee_external ? 'ok' : 'warn',
				'active'       => true,
			];
		}

		// 3. 笔笙编辑器（Bisheng，兼容旧版 bisheng-html）.
		$bisheng_modern = self::is_companion_active(
			[ 'bisheng/bisheng.php' ],
			[ 'BISHENG_VERSION' ],
			[ 'Bisheng_Settings', 'Bisheng_AI' ]
		);
		$bisheng_legacy = self::is_companion_active(
			[ 'bisheng-html/bisheng-html.php' ],
			[ 'BISHENG_HTML_VERSION' ],
			[ 'BishengHtml_Settings', 'BishengHtml_AI' ]
		);
		if ( $bisheng_modern || $bisheng_legacy ) {
			$bh_cb            = class_exists( 'Bisheng_AI', false ) ? [ 'Bisheng_AI', 'wpmind_available' ] : [ 'BishengHtml_AI', 'wpmind_available' ];
			$bh_ready         = is_callable( $bh_cb )
				? (bool) call_user_func( $bh_cb )
				: ( function_exists( 'wpmind_is_available' ) && wpmind_is_available() );
			$bh_req           = (int) ( $by_caller['bisheng']['requests'] ?? 0 ) + (int) ( $by_caller['bisheng-html']['requests'] ?? 0 );
			$bh_tok           = (int) ( $by_caller['bisheng']['tokens'] ?? 0 ) + (int) ( $by_caller['bisheng-html']['tokens'] ?? 0 );
			$bh_ver           = defined( 'BISHENG_VERSION' )
				? (string) constant( 'BISHENG_VERSION' )
				: ( defined( 'BISHENG_HTML_VERSION' ) ? (string) constant( 'BISHENG_HTML_VERSION' ) : '' );
			$bh_slug          = $bisheng_modern ? 'bisheng' : 'bisheng-html';
			$bh_ok            = $bh_ready || $bh_req > 0;
			$items['bisheng'] = [
				'slug'         => 'bisheng',
				'name'         => __( '笔笙编辑器（Bisheng）', 'wpmind' ),
				'desc'         => __( '前台对话改稿与页面代码生成已接入文派心思公共接口。', 'wpmind' ),
				'feature'      => __( 'AI 页面生成', 'wpmind' ),
				'icon'         => 'bisheng',
				'version'      => $bh_ver,
				'settings_url' => $menu_url( $bh_slug ),
				'requests'     => $bh_req,
				'tokens'       => $bh_tok,
				'status'       => $bh_ok ? __( '已联动', 'wpmind' ) : __( '待配置模型', 'wpmind' ),
				'status_tone'  => $bh_ok ? 'ok' : 'warn',
				'active'       => true,
			];
		}

		// 3. 文派素格（WPSlug）.
		if ( self::is_companion_active(
			[ 'wpslug/wpslug.php' ],
			[ 'WPSLUG_VERSION' ],
			[ 'WPSlug_Settings', 'WPSlug' ]
		) ) {
			$opts      = get_option( 'wpslug_options', [] );
			$opts      = is_array( $opts ) ? $opts : [];
			$mode      = (string) ( $opts['conversion_mode'] ?? 'pinyin' );
			$service   = (string) ( $opts['translation_service'] ?? 'none' );
			$pt_modes  = is_array( $opts['post_type_modes'] ?? null ) ? $opts['post_type_modes'] : [];
			$features  = [];
			$ai_modes  = [ 'semantic_pinyin', 'seo_slug', 'ai' ];
			$has_pt_ai = false;
			foreach ( $pt_modes as $pt_mode ) {
				if ( in_array( (string) $pt_mode, $ai_modes, true ) ) {
					$has_pt_ai = true;
					break;
				}
			}
			if ( in_array( $mode, $ai_modes, true ) || $has_pt_ai ) {
				$features[] = __( '语义拼音', 'wpmind' );
			}
			if ( 'wpmind' === $service ) {
				$features[] = __( 'AI 翻译', 'wpmind' );
			}
			$slug_stats      = $by_caller['wpslug'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$slug_ok         = ! empty( $features ) || $slug_stats['requests'] > 0;
			$items['wpslug'] = [
				'slug'         => 'wpslug',
				'name'         => __( '文派素格（WPSlug）', 'wpmind' ),
				'desc'         => $slug_ok
					? __( '文章、分类与媒体别名转换已接入文派心思，复用站点路由与预算。', 'wpmind' )
					: __( '已安装文派素格，开启语义拼音或 AI 翻译后自动接入文派心思。', 'wpmind' ),
				'feature'      => ! empty( $features ) ? implode( ' / ', $features ) : __( 'AI 别名转换', 'wpmind' ),
				'icon'         => 'globe',
				'version'      => defined( 'WPSLUG_VERSION' ) ? (string) constant( 'WPSLUG_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpslug' ),
				'requests'     => (int) $slug_stats['requests'],
				'tokens'       => (int) $slug_stats['tokens'],
				'status'       => $slug_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $slug_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 4. 文派文档（WPDocs）.
		if ( self::is_companion_active(
			[ 'wpdocs/wpdocs.php' ],
			[ 'WPDOCS_VERSION' ],
			[ 'WPDocs\\Plugin' ]
		) ) {
			$docs_wired      = ( function_exists( 'has_filter' ) && ( false !== has_filter( 'wpmind_llms_txt_sections' ) || false !== has_filter( 'wpmind_raw_markdown_for_post' ) ) );
			$docs_stats      = $by_caller['wpdocs'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$docs_ok         = $docs_wired || $docs_stats['requests'] > 0;
			$items['wpdocs'] = [
				'slug'         => 'wpdocs',
				'name'         => __( '文派文档（WPDocs）', 'wpmind' ),
				'desc'         => $docs_ok
					? __( '文档库已联动文派心思 GEO（llms.txt / Markdown Feed）与 AI 能力。', 'wpmind' )
					: __( '已安装文派文档，开启文档 AI 或 GEO 联动后将复用当前站点路由。', 'wpmind' ),
				'feature'      => __( 'GEO / 文档 AI', 'wpmind' ),
				'icon'         => 'doc',
				'version'      => defined( 'WPDOCS_VERSION' ) ? (string) constant( 'WPDOCS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpdocs' ),
				'requests'     => (int) $docs_stats['requests'],
				'tokens'       => (int) $docs_stats['tokens'],
				'status'       => $docs_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $docs_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 5. 文派智储（WPSSS）.
		if ( self::is_companion_active(
			[ 'wpsss/wpsss.php' ],
			[ 'WPSSS_VERSION' ],
			[ 'WPSSS', 'WPSSS\\Plugin' ]
		) ) {
			$sss_wired      = function_exists( 'has_filter' ) && false !== has_filter( 'wpsss_ci_audit_text' );
			$sss_stats      = $by_caller['wpsss'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$sss_ok         = $sss_wired || $sss_stats['requests'] > 0;
			$items['wpsss'] = [
				'slug'         => 'wpsss',
				'name'         => __( '文派智储（WPSSS）', 'wpmind' ),
				'desc'         => $sss_ok
					? __( '云端媒体与内容安全审核已联动文派心思。', 'wpmind' )
					: __( '已安装文派智储，开启内容安全审核或媒体 AI 后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '内容审核 / 媒体 AI', 'wpmind' ),
				'icon'         => 'cloud',
				'version'      => defined( 'WPSSS_VERSION' ) ? (string) constant( 'WPSSS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpsss' ),
				'requests'     => (int) $sss_stats['requests'],
				'tokens'       => (int) $sss_stats['tokens'],
				'status'       => $sss_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $sss_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 6. 文派备案（WPICP）.
		if ( self::is_companion_active(
			[ 'wpicp/wpicp.php' ],
			[ 'WPICP_VERSION' ],
			[ 'WPICP', 'WPICP\\Plugin' ]
		) ) {
			$icp_opts       = get_option( 'wpicp_settings', [] );
			$icp_opts       = is_array( $icp_opts ) ? $icp_opts : [];
			$icp_ai         = ! empty( $icp_opts['ai_review_enabled'] ) || 'wpmind' === (string) ( $icp_opts['ai_engine'] ?? '' );
			$icp_stats      = $by_caller['wpicp'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$icp_ok         = $icp_ai || $icp_stats['requests'] > 0;
			$items['wpicp'] = [
				'slug'         => 'wpicp',
				'name'         => __( '文派备案（WPICP）', 'wpmind' ),
				'desc'         => $icp_ok
					? __( '广告法极限词与合规复核已启用文派心思语义判定。', 'wpmind' )
					: __( '已安装文派备案，开启合规语义复核后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '合规语义复核', 'wpmind' ),
				'icon'         => 'shield-check',
				'version'      => defined( 'WPICP_VERSION' ) ? (string) constant( 'WPICP_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpicp' ),
				'requests'     => (int) $icp_stats['requests'],
				'tokens'       => (int) $icp_stats['tokens'],
				'status'       => $icp_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $icp_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		// 7. 文派品注（WPComments）.
		if ( self::is_companion_active(
			[ 'wpcomments/wpcomments.php' ],
			[ 'WPCOMMENTS_VERSION' ],
			[ 'WPComments', 'WPComments\\Plugin' ]
		) ) {
			$cmt_opts            = get_option( 'wpcomments_options', [] );
			$cmt_opts            = is_array( $cmt_opts ) ? $cmt_opts : [];
			$cmt_stats           = $by_caller['wpcomments'] ?? [
				'requests' => 0,
				'tokens'   => 0,
			];
			$cmt_ok              = ! empty( $cmt_opts['ai_enabled'] ) || $cmt_stats['requests'] > 0;
			$items['wpcomments'] = [
				'slug'         => 'wpcomments',
				'name'         => __( '文派品注（WPComments）', 'wpmind' ),
				'desc'         => $cmt_ok
					? __( '评论辅助回复与内容过滤已接入文派心思。', 'wpmind' )
					: __( '已安装文派品注，开启评论 AI 辅助后自动接入文派心思。', 'wpmind' ),
				'feature'      => __( '评论 AI 辅助', 'wpmind' ),
				'icon'         => 'feedback',
				'version'      => defined( 'WPCOMMENTS_VERSION' ) ? (string) constant( 'WPCOMMENTS_VERSION' ) : '',
				'settings_url' => $menu_url( 'wpcomments-settings' ),
				'requests'     => (int) $cmt_stats['requests'],
				'tokens'       => (int) $cmt_stats['tokens'],
				'status'       => $cmt_ok ? __( '已联动', 'wpmind' ) : __( '未开启 AI', 'wpmind' ),
				'status_tone'  => $cmt_ok ? 'ok' : 'mute',
				'active'       => true,
			];
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'wpmind_ecosystem_integrations', array_values( $items ), $by_caller );
			if ( is_array( $filtered ) ) {
				$items = $filtered;
			}
		}

		$normalized = [];
		foreach ( $items as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['active'] ) || empty( $entry['name'] ) ) {
				continue;
			}
			$slug        = sanitize_key( (string) ( $entry['slug'] ?? '' ) );
			$caller_stat = '' !== $slug && isset( $by_caller[ $slug ] ) ? $by_caller[ $slug ] : [
				'requests' => 0,
				'tokens'   => 0,
			];
			$tone        = (string) ( $entry['status_tone'] ?? 'ok' );
			if ( ! in_array( $tone, [ 'ok', 'warn', 'bad', 'mute' ], true ) ) {
				$tone = 'ok';
			}
			$status       = isset( $entry['status'] ) && '' !== (string) $entry['status']
				? (string) $entry['status']
				: __( '已联动', 'wpmind' );
			$normalized[] = [
				'slug'         => $slug,
				'name'         => (string) $entry['name'],
				'desc'         => (string) ( $entry['desc'] ?? '' ),
				'feature'      => (string) ( $entry['feature'] ?? '' ),
				'icon'         => (string) ( $entry['icon'] ?? 'plug' ),
				'version'      => (string) ( $entry['version'] ?? '' ),
				'settings_url' => (string) ( $entry['settings_url'] ?? '' ),
				'requests'     => isset( $entry['requests'] ) ? (int) $entry['requests'] : (int) $caller_stat['requests'],
				'tokens'       => isset( $entry['tokens'] ) ? (int) $entry['tokens'] : (int) $caller_stat['tokens'],
				'status'       => $status,
				'status_tone'  => $tone,
				'active'       => true,
			];
		}

		return $normalized;
	}

	/**
	 * Multi-signal active plugin check (constants, classes, is_plugin_active, active_plugins, multisite).
	 *
	 * @param array<int, string> $plugin_files Plugin basenames like `bisheng/bisheng.php`.
	 * @param array<int, string> $constants    Version or feature constants.
	 * @param array<int, string> $classes      Class names to check without autoloading.
	 * @return bool
	 */
	private static function is_companion_active( array $plugin_files, array $constants = [], array $classes = [] ): bool {
		foreach ( $constants as $constant ) {
			if ( defined( $constant ) ) {
				return true;
			}
		}

		foreach ( $classes as $class_name ) {
			if ( class_exists( $class_name, false ) ) {
				return true;
			}
		}

		if ( empty( $plugin_files ) ) {
			return false;
		}

		if ( function_exists( 'is_plugin_active' ) ) {
			foreach ( $plugin_files as $plugin_file ) {
				if ( is_plugin_active( $plugin_file ) ) {
					return true;
				}
			}
		}

		$active = function_exists( 'get_option' ) ? get_option( 'active_plugins', [] ) : [];
		if ( is_array( $active ) ) {
			foreach ( $plugin_files as $plugin_file ) {
				if ( in_array( $plugin_file, $active, true ) ) {
					return true;
				}
			}
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$network = get_site_option( 'active_sitewide_plugins', [] );
			if ( is_array( $network ) ) {
				foreach ( $plugin_files as $plugin_file ) {
					if ( array_key_exists( $plugin_file, $network ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}
}

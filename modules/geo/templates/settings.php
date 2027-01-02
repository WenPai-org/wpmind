<?php
/**
 * GEO 优化模块设置（kit 化）：URL 驱动 subnav + statbar + 单栏全宽 wenpai-stack + view_tabs + field--row。
 * 保留全部 input name 供 admin-geo.js 统一收集提交。
 *
 * @package WPMind
 */

defined( 'ABSPATH' ) || exit();

use WPMind\Admin\AdminPage;
use WPMind\Admin\SuiteIntegration;

( static function (): void {
	$is_enabled = static function ( string $option, string $fallback = '1' ): bool {
		$value = get_option( $option, $fallback );
		return '1' === $value || true === $value || 1 === $value;
	};

	$standalone_feed   = $is_enabled( 'wpmind_standalone_markdown_feed', '0' );
	$geo_enabled       = $is_enabled( 'wpmind_geo_enabled', '1' );
	$chinese_optimize  = $is_enabled( 'wpmind_chinese_optimize', '1' );
	$geo_signals       = $is_enabled( 'wpmind_geo_signals', '1' );
	$crawler_tracking  = $is_enabled( 'wpmind_crawler_tracking', '1' );
	$llms_txt_enabled  = $is_enabled( 'wpmind_llms_txt_enabled', '1' );
	$schema_enabled    = $is_enabled( 'wpmind_schema_enabled', '1' );
	$schema_mode       = (string) get_option( 'wpmind_schema_mode', 'auto' );
	$ai_indexing       = $is_enabled( 'wpmind_ai_indexing_enabled', '0' );
	$ai_declaration    = (string) get_option( 'wpmind_ai_default_declaration', 'original' );
	$ai_excluded_types = get_option( 'wpmind_ai_excluded_post_types', [] );
	if ( ! is_array( $ai_excluded_types ) ) {
		$ai_excluded_types = [];
	}
	$ai_sitemap_enabled = $is_enabled( 'wpmind_ai_sitemap_enabled', '0' );
	$ai_sitemap_max     = (int) get_option( 'wpmind_ai_sitemap_max_entries', 500 );
	$robots_ai_enabled  = $is_enabled( 'wpmind_robots_ai_enabled', '0' );
	$robots_ai_rules    = get_option( 'wpmind_robots_ai_rules', [] );
	if ( ! is_array( $robots_ai_rules ) ) {
		$robots_ai_rules = [];
	}
	$ai_summary_enabled    = $is_enabled( 'wpmind_ai_summary_enabled', '0' );
	$ai_summary_fallback   = (string) get_option( 'wpmind_ai_summary_fallback', 'excerpt' );
	$entity_linker_enabled = $is_enabled( 'wpmind_entity_linker_enabled', '0' );
	$brand_entity_enabled  = $is_enabled( 'wpmind_brand_entity_enabled', '0' );
	$brand_org_type        = (string) get_option( 'wpmind_brand_org_type', 'Organization' );

	$official_installed = class_exists( 'AI_Experiments\\Experiments\\Markdown_Feeds' );

	$crawler_tracker = new \WPMind\Modules\Geo\CrawlerTracker();
	$crawler_stats   = $crawler_tracker->get_stats();
	$ai_summary_data = $crawler_tracker->get_ai_summary();

	$display = SuiteIntegration::display();

	$sections = [
		'basics'   => __( '基础设置', 'wpmind' ),
		'content'  => __( '内容输出', 'wpmind' ),
		'schema'   => __( '结构化数据', 'wpmind' ),
		'control'  => __( 'AI 索引', 'wpmind' ),
		'crawlers' => __( '爬虫管理', 'wpmind' ),
		'brand'    => __( '品牌实体', 'wpmind' ),
	];
	$section  = Wenpai_Admin_UI::section( $sections, 'basics' );

	$subnav_items = [];
	foreach ( $sections as $sec_id => $sec_label ) {
		$subnav_items[] = [
			'id'      => $sec_id,
			'label'   => $sec_label,
			'url'     => AdminPage::url(
				[
					'tab'     => 'module',
					'module'  => 'geo',
					'section' => $sec_id,
				]
			),
			'current' => $section === $sec_id,
		];
	}

	$wpmind_switch = static function ( string $id, string $name, bool $checked, string $label, string $desc = '', bool $disabled = false ): void {
		$switch_html = Wenpai_Admin_Settings::switch_html(
			[
				'id'       => $id,
				'name'     => $name,
				'checked'  => $checked,
				'disabled' => $disabled,
				'on'       => __( '已开启', 'wpmind' ),
				'off'      => __( '未开启', 'wpmind' ),
			]
		);
		$tip_html    = '' !== $desc
			? ' ' . Wenpai_Admin_UI::tip_html(
				[
					'text'  => $desc,
					'label' => sprintf(
						/* translators: %s: field label */
						__( '查看「%s」说明', 'wpmind' ),
						$label
					),
				]
			)
			: '';
		echo '<div class="wenpai-field wenpai-field--toggle wenpai-field--row field">'
		. '<div class="field-label"><label class="wenpai-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $tip_html . '</div>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by tip_html().
		. '<div class="field-ctl">'
		. $switch_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		. '</div></div>';
	};
	?>

<div class="wpmind-geo-panel wenpai-stack">
	<?php
	Wenpai_Admin_UI::subnav(
		[
			'items'   => $subnav_items,
			'current' => $section,
			'label'   => __( 'GEO 优化分区', 'wpmind' ),
			'class'   => 'wpmind-geo-subnav',
			'attrs'   => [ 'data-wpmind-geo-tabs' => '1' ],
		]
	);

	Wenpai_Admin_UI::card_open();
	Wenpai_Admin_UI::statbar(
		[
			'items' => [
				[
					'label' => __( 'AI 爬虫访问', 'wpmind' ),
					'value' => number_format_i18n( (int) ( $ai_summary_data['total_ai_hits'] ?? 0 ) ),
				],
				[
					'label' => __( '搜索引擎访问', 'wpmind' ),
					'value' => number_format_i18n( (int) ( $ai_summary_data['total_search_hits'] ?? 0 ) ),
				],
				[
					'label' => __( '已识别爬虫', 'wpmind' ),
					'value' => (string) count( (array) ( $ai_summary_data['ai_crawlers'] ?? [] ) ),
				],
				( $standalone_feed || get_option( 'ai_experiments_markdown_feed_enabled', false ) )
					? [
						'label' => 'Markdown Feed',
						'value' => '2',
						'unit'  => __( '个入口', 'wpmind' ),
					]
					: [
						'label'      => 'Markdown Feed',
						'empty'      => true,
						'empty_text' => __( '未开启', 'wpmind' ),
					],
			],
		]
	);
	Wenpai_Admin_UI::card_close();
	?>

	<!-- ========== 基础设置 ========== -->
	<div id="wpmind-geo-section-basics" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'basics', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => __( 'GEO 增强', 'wpmind' ),
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-geo-enabled', 'wpmind_geo_enabled', $geo_enabled, __( 'GEO 增强', 'wpmind' ), __( '控制前台 GEO 信号与结构化输出，提升 AI 搜索可见度。', 'wpmind' ) );
		$wpmind_switch( 'wpmind-geo-zh', 'wpmind_chinese_optimize', $chinese_optimize, __( '中文内容优化', 'wpmind' ), __( '优化中英文混排、标点与段落结构。', 'wpmind' ) );
		$wpmind_switch( 'wpmind-geo-signals', 'wpmind_geo_signals', $geo_signals, __( 'GEO 信号注入', 'wpmind' ), __( '注入作者、发布日期与引用权威信号。', 'wpmind' ) );
		$wpmind_switch( 'wpmind-geo-crawler', 'wpmind_crawler_tracking', $crawler_tracking, __( 'AI 爬虫追踪', 'wpmind' ), __( '统计 GPTBot、ClaudeBot 等爬虫访问。', 'wpmind' ) );
		Wenpai_Admin_UI::card_close();

		if ( empty( $crawler_stats ) ) {
			Wenpai_Admin_UI::disclosure(
				[
					'icon'      => 'search',
					'title'     => __( 'AI 爬虫统计', 'wpmind' ),
					'meta'      => __( '当前无访问记录', 'wpmind' ),
					'body_html' => Wenpai_Admin_UI::empty_state_html(
						[
							'text' => __( '还没有爬虫访问记录', 'wpmind' ),
							'meta' => __( '开启追踪后，AI 爬虫访问会统计在这里。', 'wpmind' ),
						]
					),
				]
			);
		} else {
			Wenpai_Admin_UI::card_open(
				[
					'title' => __( 'AI 爬虫统计', 'wpmind' ),
					'tile'  => false,
				]
			);
			$bot_items = [];
			foreach ( $crawler_stats as $crawler => $data ) {
				$bot_items[] = [
					'tag'   => ! empty( $data['is_ai'] ) ? 'AI' : __( '搜索', 'wpmind' ),
					'tone'  => ! empty( $data['is_ai'] ) ? 'ok' : '',
					'title' => (string) $crawler,
					'note'  => (string) ( $data['company'] ?? '' ),
					'when'  => number_format( (int) ( $data['total_hits'] ?? 0 ) ) . ' ' . __( '次', 'wpmind' ),
				];
			}
			Wenpai_Admin_UI::tag_feed(
				[
					'scrollable' => true,
					'items'      => $bot_items,
				]
			);
			Wenpai_Admin_UI::card_close();
		}
		?>
	</div>

	<!-- ========== 内容输出 ========== -->
	<div id="wpmind-geo-section-content" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'content', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => 'Markdown Feed',
				'tile'  => false,
			]
		);
		if ( $official_installed ) {
			wpmind_notice(
				[
					'level' => 'info',
					'wrap'  => false,
					'text'  => __( '已检测到官方 AI Experiments 插件，将自动增强其 Markdown Feed。', 'wpmind' ),
				]
			);
		}
		$wpmind_switch( 'wpmind-md-feed', 'wpmind_standalone_markdown_feed', $standalone_feed, __( '独立 Markdown Feed', 'wpmind' ), __( '提供纯净 Markdown 格式供 AI 爬虫读取（/?feed=markdown 与 .md 路径）。', 'wpmind' ), $official_installed );
		?>
			<div class="wenpai-field wenpai-field--row field" data-wenpai-depends-on="wpmind_standalone_markdown_feed" data-wenpai-depends-value="1"<?php echo $standalone_feed ? '' : ' hidden'; ?>>
				<div class="field-label"><span class="wenpai-field__label"><?php esc_html_e( '访问地址', 'wpmind' ); ?></span></div>
				<div class="field-ctl">
					<div class="wenpai-row wenpai-row--tight">
						<?php echo wpmind_code_inline_html( [ 'code' => home_url( '/?feed=markdown' ) ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php echo wpmind_code_inline_html( [ 'code' => home_url( '/your-post-slug.md' ) ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
				</div>
			</div>
		<?php
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open(
			[
				'title' => 'llms.txt',
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-llms-txt', 'wpmind_llms_txt_enabled', $llms_txt_enabled, 'llms.txt', __( '在 /llms.txt 为 AI 搜索与助手提供站点导航与内容结构索引。', 'wpmind' ) );
		?>
			<div class="wenpai-field wenpai-field--row field" data-wenpai-depends-on="wpmind_llms_txt_enabled" data-wenpai-depends-value="1"<?php echo $llms_txt_enabled ? '' : ' hidden'; ?>>
				<div class="field-label"><span class="wenpai-field__label"><?php esc_html_e( '访问地址', 'wpmind' ); ?></span></div>
				<div class="field-ctl">
					<?php echo wpmind_code_inline_html( [ 'code' => \WPMind\Modules\Geo\LlmsTxtGenerator::get_public_url() ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php if ( '' === (string) get_option( 'permalink_structure' ) ) : ?>
						<p class="wenpai-field__desc"><?php esc_html_e( '朴素固定链接下请使用上方参数地址。', 'wpmind' ); ?></p>
					<?php endif; ?>
					<?php foreach ( \WPMind\Modules\Geo\LlmsTxtGenerator::detect_conflicts() as $conflict_msg ) : ?>
						<p class="wenpai-field__desc"><?php echo esc_html( $conflict_msg ); ?></p>
					<?php endforeach; ?>
				</div>
			</div>
		<?php
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open(
			[
				'title' => 'AI Sitemap',
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-ai-sitemap', 'wpmind_ai_sitemap_enabled', $ai_sitemap_enabled, 'AI Sitemap', __( '在 /ai-sitemap.xml 输出 AI 专用站点地图，包含内容声明与摘要元数据。', 'wpmind' ) );
		?>
		<div class="wenpai-field wenpai-field--row field" data-wenpai-depends-on="wpmind_ai_sitemap_enabled" data-wenpai-depends-value="1"<?php echo $ai_sitemap_enabled ? '' : ' hidden'; ?>>
			<div class="field-label"><label class="wenpai-field__label" for="wpmind-ai-sitemap-max"><?php esc_html_e( '最大条目数', 'wpmind' ); ?></label></div>
			<div class="field-ctl">
				<div class="field-ctl-row">
					<input type="number" class="wpmind-num" id="wpmind-ai-sitemap-max" name="wpmind_ai_sitemap_max_entries" value="<?php echo esc_attr( (string) $ai_sitemap_max ); ?>" min="10" max="5000" step="10">
					<span class="meta">10–5000</span>
				</div>
				<p class="wenpai-field__desc"><?php echo wpmind_code_inline_html( [ 'code' => \WPMind\Modules\Geo\AiSitemapGenerator::get_public_url() ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
			</div>
		</div>
		<?php
		Wenpai_Admin_UI::card_close();

		Wenpai_Admin_UI::card_open(
			[
				'title' => __( 'AI 摘要', 'wpmind' ),
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-ai-summary', 'wpmind_ai_summary_enabled', $ai_summary_enabled, __( 'AI 摘要', 'wpmind' ), __( '主动提供面向 AI 的文章摘要描述，输出为页面元数据与结构化摘要。', 'wpmind' ) );
		?>
		<div class="wenpai-field wenpai-field--row field" data-wenpai-depends-on="wpmind_ai_summary_enabled" data-wenpai-depends-value="1"<?php echo $ai_summary_enabled ? '' : ' hidden'; ?>>
			<div class="field-label"><label class="wenpai-field__label" for="wpmind-ai-summary-fallback"><?php esc_html_e( '无摘要时回退', 'wpmind' ); ?></label></div>
			<div class="field-ctl">
				<select id="wpmind-ai-summary-fallback" name="wpmind_ai_summary_fallback">
					<option value="excerpt" <?php selected( $ai_summary_fallback, 'excerpt' ); ?>><?php esc_html_e( '使用文章摘要', 'wpmind' ); ?></option>
					<option value="none" <?php selected( $ai_summary_fallback, 'none' ); ?>><?php esc_html_e( '不输出', 'wpmind' ); ?></option>
				</select>
			</div>
		</div>
		<?php Wenpai_Admin_UI::card_close(); ?>
	</div>

	<!-- ========== 结构化数据 ========== -->
	<div id="wpmind-geo-section-schema" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'schema', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => 'Schema.org',
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-schema-enabled', 'wpmind_schema_enabled', $schema_enabled, 'Schema.org', __( '自动输出 Article、Breadcrumb 与 WebSite JSON-LD，为文章与页面注入语义结构化数据。', 'wpmind' ) );
		?>
		<div class="wenpai-field wenpai-field--row field" data-wenpai-depends-on="wpmind_schema_enabled" data-wenpai-depends-value="1"<?php echo $schema_enabled ? '' : ' hidden'; ?>>
			<div class="field-label"><label class="wenpai-field__label" for="wpmind-schema-mode"><?php esc_html_e( '兼容模式', 'wpmind' ); ?></label></div>
			<div class="field-ctl">
				<select id="wpmind-schema-mode" name="wpmind_schema_mode">
					<option value="auto" <?php selected( $schema_mode, 'auto' ); ?>><?php esc_html_e( '自动（检测到 SEO 插件时不输出）', 'wpmind' ); ?></option>
					<option value="force" <?php selected( $schema_mode, 'force' ); ?>><?php esc_html_e( '强制输出', 'wpmind' ); ?></option>
				</select>
			</div>
		</div>
		<?php
		Wenpai_Admin_UI::card_close();

		$preview_brand_name = get_option( 'wpmind_brand_name', '' ) ?: get_bloginfo( 'name' );
		$preview_brand_url  = get_option( 'wpmind_brand_url', '' ) ?: home_url( '/' );
		$current_user       = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$author_name        = ( $current_user && ! empty( $current_user->display_name ) ) ? $current_user->display_name : 'Author';
		$preview_json       = (string) wp_json_encode(
			[
				'@context'      => 'https://schema.org',
				'@type'         => 'BlogPosting',
				'headline'      => __( '示例文章标题', 'wpmind' ),
				'author'        => [
					'@type' => 'Person',
					'name'  => $author_name,
				],
				'datePublished' => function_exists( 'wp_date' ) ? wp_date( 'c' ) : gmdate( 'c' ),
				'publisher'     => [
					'@type' => $brand_org_type,
					'name'  => $preview_brand_name,
					'url'   => $preview_brand_url,
				],
				'inLanguage'    => function_exists( 'get_locale' ) ? get_locale() : 'zh_CN',
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
		);
		$preview_bc_json    = (string) wp_json_encode(
			[
				'@context'        => 'https://schema.org',
				'@type'           => 'BreadcrumbList',
				'itemListElement' => [
					[
						'@type'    => 'ListItem',
						'position' => 1,
						'name'     => get_bloginfo( 'name' ),
						'item'     => home_url( '/' ),
					],
					[
						'@type'    => 'ListItem',
						'position' => 2,
						'name'     => __( '示例文章标题', 'wpmind' ),
					],
				],
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
		);
		$preview_site_json  = (string) wp_json_encode(
			[
				'@context'        => 'https://schema.org',
				'@type'           => 'WebSite',
				'name'            => $preview_brand_name,
				'url'             => home_url( '/' ),
				'potentialAction' => [
					'@type'       => 'SearchAction',
					'target'      => home_url( '/?s={search_term_string}' ),
					'query-input' => 'required name=search_term_string',
				],
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
		);

		$schema_tabs = Wenpai_Admin_UI::view_tabs_html(
			[
				'group'      => 'wpmind-geo-schema',
				'aria_label' => __( 'JSON-LD 预览类型', 'wpmind' ),
				'items'      => [
					[
						'id'     => 'article',
						'label'  => 'Article',
						'active' => true,
					],
					[
						'id'    => 'breadcrumb',
						'label' => 'Breadcrumb',
					],
					[
						'id'    => 'website',
						'label' => 'WebSite',
					],
				],
			]
		);
		?>
		<div data-wenpai-depends-on="wpmind_schema_enabled" data-wenpai-depends-value="1"<?php echo $schema_enabled ? '' : ' hidden'; ?>>
			<?php
			Wenpai_Admin_UI::card_open(
				[
					'title'             => __( 'JSON-LD 预览', 'wpmind' ),
					'tile'              => false,
					'head_control_html' => $schema_tabs,
				]
			);
			Wenpai_Admin_UI::view_panes(
				[
					'group' => 'wpmind-geo-schema',
					'panes' => [
						[
							'id'     => 'article',
							'active' => true,
							'html'   => wpmind_code_block_html(
								[
									'code' => $preview_json,
									'lang' => 'json',
								]
							),
						],
						[
							'id'   => 'breadcrumb',
							'html' => wpmind_code_block_html(
								[
									'code' => $preview_bc_json,
									'lang' => 'json',
								]
							),
						],
						[
							'id'   => 'website',
							'html' => wpmind_code_block_html(
								[
									'code' => $preview_site_json,
									'lang' => 'json',
								]
							),
						],
					],
				]
			);
			Wenpai_Admin_UI::card_close();
			?>
		</div>
	</div>

	<!-- ========== AI 索引 ========== -->
	<div id="wpmind-geo-section-control" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'control', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => __( 'AI 索引指令', 'wpmind' ),
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-ai-indexing', 'wpmind_ai_indexing_enabled', $ai_indexing, __( 'AI 索引指令', 'wpmind' ), __( '控制 AI 爬虫对站点内容的索引与训练权限，输出 noai / nollm 标签与 HTTP 响应头。', 'wpmind' ) );
		?>
		<div data-wenpai-depends-on="wpmind_ai_indexing_enabled" data-wenpai-depends-value="1"<?php echo $ai_indexing ? '' : ' hidden'; ?>>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-ai-declaration"><?php esc_html_e( '默认内容声明', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<select id="wpmind-ai-declaration" name="wpmind_ai_default_declaration">
						<option value="original" <?php selected( $ai_declaration, 'original' ); ?>><?php esc_html_e( '原创内容', 'wpmind' ); ?></option>
						<option value="ai-assisted" <?php selected( $ai_declaration, 'ai-assisted' ); ?>><?php esc_html_e( 'AI 辅助创作', 'wpmind' ); ?></option>
						<option value="ai-generated" <?php selected( $ai_declaration, 'ai-generated' ); ?>><?php esc_html_e( 'AI 生成内容', 'wpmind' ); ?></option>
					</select>
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label">
					<span class="wenpai-field__label"><?php esc_html_e( '排除的内容类型', 'wpmind' ); ?></span>
					<?php
					$wpmind_excluded_tip = Wenpai_Admin_UI::tip_html(
						[
							'text'  => __( '勾选类型将输出 noai 与 nollm 指令。', 'wpmind' ),
							'label' => __( '查看「排除的内容类型」说明', 'wpmind' ),
						]
					);
					echo $wpmind_excluded_tip; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by kit.
					?>
				</div>
				<div class="field-ctl">
					<ul class="wenpai-checkgroup__list">
						<?php
						$public_types = get_post_types( [ 'public' => true ], 'objects' );
						foreach ( $public_types as $type ) :
							?>
							<li><label class="chk">
								<input type="checkbox" name="wpmind_ai_excluded_post_types[]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, $ai_excluded_types, true ) ); ?>>
								<span class="wenpai-checkgroup__text"><?php echo esc_html( $type->labels->name ); ?></span>
							</label></li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
		</div>
		<?php Wenpai_Admin_UI::card_close(); ?>
	</div>

	<!-- ========== 爬虫管理 ========== -->
	<div id="wpmind-geo-section-crawlers" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'crawlers', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => __( 'robots.txt AI 管理', 'wpmind' ),
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-robots-ai', 'wpmind_robots_ai_enabled', $robots_ai_enabled, __( 'robots.txt 管理', 'wpmind' ), __( '按爬虫动态注入允许抓取或禁止抓取规则，不修改物理 robots.txt 文件。', 'wpmind' ) );
		?>
		<div data-wenpai-depends-on="wpmind_robots_ai_enabled" data-wenpai-depends-value="1"<?php echo $robots_ai_enabled ? '' : ' hidden'; ?>>
			<div class="wenpai-table-wrap">
				<table class="tbl">
					<thead>
						<tr>
							<th><?php esc_html_e( '爬虫', 'wpmind' ); ?></th>
							<th><?php esc_html_e( '机构', 'wpmind' ); ?></th>
							<th><?php esc_html_e( '规则', 'wpmind' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( \WPMind\Modules\Geo\RobotsTxtManager::AI_CRAWLERS as $bot => $info ) : ?>
							<tr>
								<td>
									<div class="t"><span class="mono"><?php echo esc_html( $bot ); ?></span></div>
									<div class="d"><?php echo esc_html( $info['description'] ); ?></div>
								</td>
								<td><?php echo esc_html( $info['company'] ); ?></td>
								<td>
									<select name="wpmind_robots_ai_rules[<?php echo esc_attr( $bot ); ?>]" class="wpmind-num">
										<option value="" <?php selected( $robots_ai_rules[ $bot ] ?? '', '' ); ?>><?php esc_html_e( '不管理', 'wpmind' ); ?></option>
										<option value="allow" <?php selected( $robots_ai_rules[ $bot ] ?? '', 'allow' ); ?>><?php esc_html_e( '允许抓取', 'wpmind' ); ?></option>
										<option value="disallow" <?php selected( $robots_ai_rules[ $bot ] ?? '', 'disallow' ); ?>><?php esc_html_e( '禁止抓取', 'wpmind' ); ?></option>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<p class="wenpai-field__desc"><?php esc_html_e( '预览地址：', 'wpmind' ); ?> <?php echo wpmind_code_inline_html( [ 'code' => home_url( '/robots.txt' ) ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
		</div>
		<?php
		Wenpai_Admin_UI::card_close();
		?>
	</div>

	<!-- ========== 品牌实体 ========== -->
	<div id="wpmind-geo-section-brand" class="wenpai-stack"<?php echo Wenpai_Admin_UI::group_attrs( 'brand', $section ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<?php
		Wenpai_Admin_UI::card_open(
			[
				'title' => __( '组织与品牌实体', 'wpmind' ),
				'tile'  => false,
			]
		);
		$wpmind_switch( 'wpmind-brand-entity', 'wpmind_brand_entity_enabled', $brand_entity_enabled, __( '品牌实体', 'wpmind' ), __( '在首页输出组织与品牌结构化信息、社交主页与权威百科链接。', 'wpmind' ) );
		?>
		<div data-wenpai-depends-on="wpmind_brand_entity_enabled" data-wenpai-depends-value="1"<?php echo $brand_entity_enabled ? '' : ' hidden'; ?>>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-org-type"><?php esc_html_e( '组织类型', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<select id="wpmind-brand-org-type" name="wpmind_brand_org_type">
						<option value="Organization" <?php selected( $brand_org_type, 'Organization' ); ?>><?php esc_html_e( '通用组织', 'wpmind' ); ?></option>
						<option value="Corporation" <?php selected( $brand_org_type, 'Corporation' ); ?>><?php esc_html_e( '企业公司', 'wpmind' ); ?></option>
						<option value="LocalBusiness" <?php selected( $brand_org_type, 'LocalBusiness' ); ?>><?php esc_html_e( '本地商户', 'wpmind' ); ?></option>
						<option value="OnlineBusiness" <?php selected( $brand_org_type, 'OnlineBusiness' ); ?>><?php esc_html_e( '在线企业', 'wpmind' ); ?></option>
						<option value="NewsMediaOrganization" <?php selected( $brand_org_type, 'NewsMediaOrganization' ); ?>><?php esc_html_e( '新闻媒体', 'wpmind' ); ?></option>
					</select>
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-name"><?php esc_html_e( '品牌名称', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="text" id="wpmind-brand-name" name="wpmind_brand_name" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_name', '' ) ); ?>" placeholder="<?php echo esc_attr( (string) get_bloginfo( 'name' ) ); ?>">
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-desc"><?php esc_html_e( '品牌描述', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<textarea id="wpmind-brand-desc" name="wpmind_brand_description" rows="3" placeholder="<?php esc_attr_e( '简要介绍品牌或组织', 'wpmind' ); ?>"><?php echo esc_textarea( (string) get_option( 'wpmind_brand_description', '' ) ); ?></textarea>
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-url"><?php esc_html_e( '品牌网址', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="url" id="wpmind-brand-url" name="wpmind_brand_url" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_url', '' ) ); ?>" placeholder="<?php echo esc_attr( home_url( '/' ) ); ?>">
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-founding"><?php esc_html_e( '创立日期', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="text" class="wpmind-num" id="wpmind-brand-founding" name="wpmind_brand_founding_date" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_founding_date', '' ) ); ?>" placeholder="2020-01-01">
				</div>
			</div>

			<?php
			$social_fields = [
				'wpmind_brand_social_facebook' => 'Facebook',
				'wpmind_brand_social_twitter'  => 'X (Twitter)',
				'wpmind_brand_social_linkedin' => 'LinkedIn',
				'wpmind_brand_social_youtube'  => 'YouTube',
				'wpmind_brand_social_github'   => 'GitHub',
				'wpmind_brand_social_weibo'    => __( '微博', 'wpmind' ),
				'wpmind_brand_social_zhihu'    => __( '知乎', 'wpmind' ),
				'wpmind_brand_social_wechat'   => __( '微信公众号', 'wpmind' ),
			];
			foreach ( $social_fields as $field_name => $label ) :
				$field_id = 'wpmind-brand-' . sanitize_html_class( str_replace( 'wpmind_brand_social_', '', $field_name ) );
				?>
				<div class="wenpai-field wenpai-field--row field">
					<div class="field-label"><label class="wenpai-field__label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label></div>
					<div class="field-ctl">
						<input type="url" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $field_name ); ?>" value="<?php echo esc_attr( (string) get_option( $field_name, '' ) ); ?>" placeholder="https://">
					</div>
				</div>
			<?php endforeach; ?>

			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-contact-email"><?php esc_html_e( '联系邮箱', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="email" id="wpmind-brand-contact-email" name="wpmind_brand_contact_email" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_contact_email', '' ) ); ?>" placeholder="<?php esc_attr_e( '填写联系邮箱', 'wpmind' ); ?>">
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-contact-phone"><?php esc_html_e( '联系电话', 'wpmind' ); ?></label></div>
				<div class="field-ctl">
					<input type="tel" id="wpmind-brand-contact-phone" name="wpmind_brand_contact_phone" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_contact_phone', '' ) ); ?>" placeholder="+86-xxx-xxxx-xxxx">
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-wikidata">Wikidata URL</label></div>
				<div class="field-ctl">
					<input type="url" id="wpmind-brand-wikidata" name="wpmind_brand_wikidata_url" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_wikidata_url', '' ) ); ?>" placeholder="https://www.wikidata.org/wiki/Q...">
				</div>
			</div>
			<div class="wenpai-field wenpai-field--row field">
				<div class="field-label"><label class="wenpai-field__label" for="wpmind-brand-wikipedia">Wikipedia URL</label></div>
				<div class="field-ctl">
					<input type="url" id="wpmind-brand-wikipedia" name="wpmind_brand_wikipedia_url" value="<?php echo esc_attr( (string) get_option( 'wpmind_brand_wikipedia_url', '' ) ); ?>" placeholder="https://en.wikipedia.org/wiki/...">
				</div>
			</div>
			<?php $wpmind_switch( 'wpmind-entity-linker', 'wpmind_entity_linker_enabled', $entity_linker_enabled, __( '文章实体关联', 'wpmind' ), __( '在编辑器中关联百科词条身份，帮助搜索引擎准确识别主题。', 'wpmind' ) ); ?>
		</div>
		<?php Wenpai_Admin_UI::card_close(); ?>
	</div>

	<?php
	Wenpai_Admin_UI::card_open();
	Wenpai_Admin_UI::card_foot(
		[
			'start'   => true,
			'meta'    => __( '一次保存全部六个分区的 GEO 设置。', 'wpmind' ),
			'actions' => [
				[
					'label'   => __( '保存 GEO 设置', 'wpmind' ),
					'variant' => 'primary',
					'attrs'   => [ 'id' => 'wpmind-save-geo' ],
				],
			],
		]
	);
	Wenpai_Admin_UI::card_close();

	$geo_guides = [
		'basics'   => [
			'meta'  => __( '什么是 GEO · 提升 AI 搜索引用可见度', 'wpmind' ),
			'items' => [
				[
					'label' => __( '结构化输出', 'wpmind' ),
					'value' => __( '输出纯净 Markdown 与 llms.txt，方便主流 AI 搜索引擎准确解析正文。', 'wpmind' ),
				],
				[
					'label' => __( '权威引用信号', 'wpmind' ),
					'value' => __( '注入作者、发布日期与品牌实体信号，提升 AI 回答中的来源引用率。', 'wpmind' ),
				],
				[
					'label' => __( '爬虫与索引权限', 'wpmind' ),
					'value' => __( '精细管理国内外 20 余种 AI 爬虫的抓取、检索与训练声明。', 'wpmind' ),
				],
			],
		],
		'content'  => [
			'meta'  => __( 'AI 内容分发 · Markdown Feed 与 llms.txt', 'wpmind' ),
			'items' => [
				[
					'label' => 'Markdown Feed',
					'value' => __( '自动去除页眉、导航与侧栏噪音，直出文章纯净 Markdown。', 'wpmind' ),
				],
				[
					'label' => 'llms.txt',
					'value' => __( '为大模型提供站点结构导航，快速发现核心栏目与重点文章。', 'wpmind' ),
				],
				[
					'label' => 'AI Sitemap',
					'value' => __( '输出面向 AI 爬虫的专用站点地图，自动跳过标记 noai 的页面。', 'wpmind' ),
				],
			],
		],
		'schema'   => [
			'meta'  => __( '结构化数据 · 自动兼容主流 SEO 插件', 'wpmind' ),
			'items' => [
				[
					'label' => __( '主流 SEO 兼容', 'wpmind' ),
					'value' => __( '自动检测 Yoast、Rank Math 与 Slim SEO，避免重复输出冲突。', 'wpmind' ),
				],
				[
					'label' => __( '中英混排字数', 'wpmind' ),
					'value' => __( '精确统计中文字数与英文词数，补全 Article 结构化属性。', 'wpmind' ),
				],
				[
					'label' => __( '品牌实体联动', 'wpmind' ),
					'value' => __( '开启「品牌实体」后自动补全发布方组织权威信息。', 'wpmind' ),
				],
			],
		],
		'control'  => [
			'meta'  => __( '索引与训练权限 · noai / nollm 声明', 'wpmind' ),
			'items' => [
				[
					'label' => __( 'noai 指令', 'wpmind' ),
					'value' => __( '声明禁止 AI 搜索引擎索引和引用当前页面内容。', 'wpmind' ),
				],
				[
					'label' => __( 'nollm 指令', 'wpmind' ),
					'value' => __( '声明页面内容不得用于大语言模型预训练与微调。', 'wpmind' ),
				],
				[
					'label' => __( '单篇覆写', 'wpmind' ),
					'value' => __( '单篇文章可在编辑器侧边栏按需覆盖全站默认策略。', 'wpmind' ),
				],
			],
		],
		'crawlers' => [
			'meta'  => __( 'AI 爬虫规则 · 覆盖 20 余种主流爬虫', 'wpmind' ),
			'items' => [
				[
					'label' => __( '主流爬虫覆盖', 'wpmind' ),
					'value' => __( '内置 GPTBot、ClaudeBot、DeepSeek 等国内外 20 余种 AI 爬虫规则。', 'wpmind' ),
				],
				[
					'label' => __( '动态安全注入', 'wpmind' ),
					'value' => __( '通过 WordPress 虚拟 robots.txt 过滤生效，不改写物理文件，随时可逆。', 'wpmind' ),
				],
			],
		],
		'brand'    => [
			'meta'  => __( '品牌实体 · 帮助 AI 准确识别官方身份', 'wpmind' ),
			'items' => [
				[
					'label' => __( '身份权威确认', 'wpmind' ),
					'value' => __( '在首页输出 Organization JSON-LD，帮助 AI 搜索确认官方主站。', 'wpmind' ),
				],
				[
					'label' => __( '跨平台关联', 'wpmind' ),
					'value' => __( '关联百科词条、维基数据与官方社媒主页，减少品牌张冠李戴。', 'wpmind' ),
				],
			],
		],
	];

	$is_whitelabel = ! empty( $display['whitelabel'] );
	foreach ( $geo_guides as $guide_key => $guide_item ) {
		$guide_attrs = [ 'data-geo-guide' => $guide_key ];
		if ( $guide_key !== $section ) {
			$guide_attrs['hidden'] = 'hidden';
		}
		$guide_args = [
			'icon'      => 'sparkle',
			'title'     => $is_whitelabel ? __( 'GEO 使用指南', 'wpmind' ) : __( '寻鹿 GEO 指南', 'wpmind' ),
			'meta'      => $guide_item['meta'],
			'open'      => 'basics' === $guide_key && 'basics' === $section,
			'attrs'     => $guide_attrs,
			'body_html' => Wenpai_Admin_UI::status_list_html(
				[
					'items' => $guide_item['items'],
				]
			),
		];
		if ( ! $is_whitelabel ) {
			$guide_args['note']         = __( '本模块 GEO 规范与观测能力由寻鹿 GEO 提供，可在寻鹿 GEO 平台开展多站 AI 搜索监测与内容治理。', 'wpmind' );
			$guide_args['control_html'] = Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '了解寻鹿 GEO', 'wpmind' ),
					'href'    => 'https://xunlu.cn/geo',
					'variant' => 'secondary',
					'size'    => 'sm',
					'target'  => '_blank',
				]
			);
		}
		Wenpai_Admin_UI::disclosure( $guide_args );
	}
	?>
</div>
	<?php
} )();

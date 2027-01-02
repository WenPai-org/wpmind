=== WPMind ===
Contributors: wenpai
Tags: ai, deepseek, qwen, wordpress-ai, artificial-intelligence
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.12.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

面向国内外 AI Provider 的 WordPress 集成插件。一个插件内提供 Provider、成本、缓存、内容、媒体、GEO 与可选 API Gateway。

== Description ==

WPMind 统一管理 WordPress 使用的 AI Provider，并支持 BYOK、预算、缓存和故障转移。
高级模块包含在同一插件中，但默认关闭，由管理员按需启用。

新安装默认启用：

* Provider 接入与 WordPress AI Client 兼容
* 成本控制与预算
* 精确缓存

内置但默认关闭：

* API Gateway
* GEO
* Auto Meta
* Media Intelligence
* Analytics

== Installation ==

1. 上传 `wpmind` 到 `/wp-content/plugins/`，或在 WordPress 后台安装。
2. 启用 WPMind。
3. 在 WPMind 设置中配置 Provider API Key 并测试连接。
4. 在“模块管理”中按需开启高级功能。

== Frequently Asked Questions ==

= 必须付费或绑定云端账号才能使用文派心思吗？ =

不需要。文派心思支持自带第三方服务商 API Key（BYOK）直接接入国内外主流模型，也支持按需选用托管算力并混用路由。

= 所有高级模块都会默认开启并拖慢站点吗？ =

不会。新安装仅默认开启基础服务商接入、费用控制与精确缓存；数据分析、API 网关、自动元数据、媒体智能与 GEO 优化均默认关闭，按需在「模块」页启用。

= 文派心思可以给其他 WordPress 插件提供 AI 能力吗？ =

可以。文派心思兼容 WordPress 7.2 AI Client SDK、Connectors 与 Abilities，同时可作为共享 AI 中枢为文派素格、文派智储等插件提供模型调用与预算管理。

== Screenshots ==

1. 概览工作台：查看今日请求量、AI 服务健康度、本月费用、缓存命中率与模块状态。
2. AI 服务设置页：管理托管算力、自备模型服务商 API Key、混用策略与智能路由。

== Changelog ==

= 0.12.0 =

* 后台升级至 `wenpai-admin-ui` v0.19.3 与 `wenpai-plugin-core` v0.4.5 双核架构，完成概览、AI 服务、智能路由、分析、任务、工具、帮助及全部 7 个模块的统一界面重构。
* 新增文派心思云端与 BYOK 混合路由、动态模型能力目录、API Key 安全轮换、Provider 健康检查与顺序故障转移，以及 Meta / Alt 人工审核、写入与撤销工作流。
* 接入 WordPress 7.2 AI Client SDK、Connectors 与 Abilities，补齐寻鹿 GEO（`/llms.txt` 与 `/ai-sitemap.xml`）及可信代理 IP 校验。
* 支持文派多站点 M1 共享密钥池、兼容 SQLite 与 MySQL 8.4 的跨站配额台账，以及新建子站默认模块策略。
* 单插件内部模块化，高级模块改为明确启用；移除 Pro/Enterprise 授权入口；修复 API Gateway 关闭后仍注册 REST 路由的问题；限流锁失败时拒绝请求。
* 加固密钥清理、5 项 Cron 计划任务卸载清理、提供商图标路径校验、全量中文翻译与发版打包过滤。

== Upgrade Notice ==

= 0.12.0 =
从 0.6.0 及更早版本直接升级时，若服务器启用了长 TTL 的 PHP OPcache，请在升级完成后清理或重载 PHP OPcache，避免命中残留的旧文件缓存。

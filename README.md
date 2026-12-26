<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".wordpress-org/og-1200x630-dark.png">
    <source media="(prefers-color-scheme: light)" srcset=".wordpress-org/og-1200x630.png">
    <img alt="文派心思（WPMind）" src=".wordpress-org/og-1200x630.png" width="100%">
  </picture>
</p>

# 文派心思（WPMind）

WordPress 原生多模型 AI 网关、GEO 优化与生态共享 AI 中枢。

文派心思（WPMind）在单个插件内统一管理国内外 AI 模型接入、密钥安全、成本预算、缓存与内容智能工作流，既可直接服务站内编辑与 AI 搜索引擎优化，也可作为 WordPress 站点的共享 AI 底座供其他插件调用。

## 0.12.0 核心能力

- **多模型 Provider 路由、BYOK 与顺序故障转移**：统一接入国内外主流 AI 服务商与文派心思云端服务，支持自带 API Key（BYOK）与云端混合路由、随包动态模型能力目录、API Key 内存验证与原子轮换（后台仅展示密钥指纹），并提供健康检查、错误中文诊断与可配置的顺序故障转移。
- **成本预算与精确缓存**：新安装默认开启「费用控制」与「精确缓存」模块，支持 Token 用量追踪、多周期预算限额与超限告警，并对相同 AI 请求返回缓存结果以降低调用开销与响应时间。
- **模块化按需启用**：所有高级功能均集成在单插件中且默认关闭，无功能锁与付费分层限制，管理员可按需在「模块管理」中独立开关：
  - **数据分析（Analytics）**：用量趋势、服务商对比与成本统计。
  - **API 网关（API Gateway）**：提供 OpenAI 兼容接口，将站点作为受控 AI 代理入口。
  - **自动元数据（Auto Meta）**：为文章与 WooCommerce 商品生成摘要、标签、分类、FAQ 与 SEO 描述，支持批量 dry-run 预览、人工审核、写入与一键撤销。
  - **媒体智能（Media Intelligence）**：为图片生成 Alt 文本与标题，支持批量预览、人工审核写入与撤销。
  - **GEO 优化（寻鹿 GEO）**：面向 AI 搜索引擎输出结构化内容。
- **GEO 搜索优化（`/llms.txt` / Markdown Feed / AI Sitemap）**：内置 `/llms.txt`、Markdown 内容输出、`/ai-sitemap.xml` 与结构化数据支持，兼容朴素固定链接查询参数、自动检测同类插件冲突并支持可信代理 IP 校验。
- **生态共享 AI 中枢与 WordPress 标准兼容**：兼容 WordPress 7.2 AI Client SDK、Connectors 与 Abilities，支持 WordPress 多站点共享密钥池与跨站配额台账（兼容 SQLite 与 MySQL 8.4），并可为文派素格（WPSlug）、文派智储（WPSSS）等文派生态插件提供共享 AI 能力。

## 界面预览

![文派心思概览工作台](.wordpress-org/screenshot-1.png)

## 运行环境

- **WordPress**：6.4 及以上（已测试至 WordPress 7.2）
- **PHP**：8.1 及以上（`Requires PHP: 8.1`）

## 安装与在线试用

### 安装插件

1. 从发布渠道或文派云桥（`updates.wenpai.net`）获取 `wpmind` 发布 ZIP 包。
2. 在 WordPress 后台进入「插件 → 安装新插件 → 上传插件」上传并启用，或解压至 `wp-content/plugins/wpmind/` 目录后在后台启用。
3. 进入「文派心思 → AI 服务」配置 Provider API Key 并测试连接，随后按需在「模块管理」中开启高级功能。

### 浏览器在线试用

无需配置服务器或 API Key，直接在浏览器中启动中文 WordPress 沙盒体验文派心思 0.12.0：

- [打开 WordPress Playground 在线试用文派心思](https://play.wenpai.net/playground.html?blueprint-url=https://play.wenpai.net/blueprints/wpmind.json&brand=wenpai)

## 相关链接

- 产品主页：https://wpcy.com/mind
- 使用文档：https://wpcy.com/document
- 更新日志：https://wpcy.com/changelog/wpmind （版本明细见 [CHANGELOG.md](CHANGELOG.md)）
- 社区支持：https://meta.cyberforums.com/c/wenpai/2

## 许可协议

本项目遵循 [GNU General Public License v2.0 或更高版本](LICENSE)（GPL-2.0-or-later）开源发布。

**Copyright © 2026 文派（广州）科技有限公司**。

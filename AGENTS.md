# 文派心思（WPMind）代理执行契约

- 仓元真源：`wenpai-plugin.json`（`slug=wpmind` / `channel=wenpai` / `multisite_profile=M1`）。
- 文档链接铁律：插件内所有面向用户的文档链接指向 `https://wpcy.com/document`（写作源在 `docs.cocobook.com`，经 `wpdocs` 渲染至 `wpcy.com`）。
- 统一验证入口：
  - `bash scripts/gate.sh lint`
  - `bash scripts/gate.sh test`
  - `bash scripts/gate.sh package`
  - `bash scripts/gate.sh verify-all`
- 仓库红线：
  - 单业务 PHP 文件 `<=500L`；严禁改动 `lib/wenpai-admin-ui/`（保持 `VENDOR_MANIFEST.sha256` 完整）；
  - 严禁在文案中出现命中 `0 积分` 的表达，计费单位统一写「每千积分 1 元」；
  - 保持 18/18 Playground Playwright E2E 通过，WP 核心包优先走国内镜像 `downloads.wenpai.net`。

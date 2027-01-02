#!/bin/bash
# WPMind 部署脚本
# 将开发目录的代码同步到 WordPress 插件目录

set -euo pipefail

APPLY=false
if [ "${1:-}" = "--apply" ]; then
    APPLY=true
fi

SOURCE_DIR="$(cd "$(dirname "$0")" && pwd)"
TARGET_DIR="${DEPLOY_TARGET:-/path/to/wordpress/wp-content/plugins/wpmind}"

echo "🚀 WPMind 部署脚本"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "源目录: $SOURCE_DIR"
echo "目标目录: $TARGET_DIR"
echo ""

# 检查目标目录是否存在
if [ ! -d "$TARGET_DIR" ]; then
    echo "❌ 目标目录不存在: $TARGET_DIR（请通过 DEPLOY_TARGET 环境变量指定）"
    exit 1
fi

# 防止误覆盖同名第三方插件（目标已有 wpmind.php 但不含 updates.wenpai.net 时拒绝覆盖）
if [ -f "$TARGET_DIR/wpmind.php" ] && ! grep -q "updates.wenpai.net" "$TARGET_DIR/wpmind.php"; then
    echo "❌ 拒绝覆盖：$TARGET_DIR/wpmind.php 不含 updates.wenpai.net，疑似非文派心思插件" >&2
    exit 1
fi

# 同步发布文件；默认只预览，必须显式传 --apply 才写入目标目录。
echo "📦 检查发布文件..."
RSYNC_ARGS=(
    -av --delete
    --exclude='.git'
    --exclude='.forgejo'
    --exclude='.wordpress-org'
    --exclude='node_modules'
    --exclude='vendor'
    --exclude='tests'
    --exclude='test-results'
    --exclude='docs'
    --exclude='deploy.sh'
    --exclude='composer.*'
    --exclude='package*.json'
    --exclude='phpunit.xml*'
    --exclude='phpcs.xml*'
    --exclude='*.log'
)

if [ "$APPLY" != true ]; then
    echo "ℹ️  dry-run：未写入目标目录；确认后使用 ./deploy.sh --apply"
    sudo rsync "${RSYNC_ARGS[@]}" --dry-run "$SOURCE_DIR/" "$TARGET_DIR/"
    exit 0
fi

# 只在实际发布时生成翻译模板。
echo "🌐 生成 .pot 翻译模板..."
mkdir -p "$SOURCE_DIR/languages"
wp i18n make-pot "$SOURCE_DIR" "$SOURCE_DIR/languages/wpmind.pot" --domain=wpmind --skip-audit --quiet

sudo rsync "${RSYNC_ARGS[@]}" "$SOURCE_DIR/" "$TARGET_DIR/"

# 修复权限（继承目标目录现有属主）
echo "🔧 修复权限..."
TARGET_OWNER="$(stat -c '%U:%G' "$TARGET_DIR" 2>/dev/null || stat -f '%Su:%Sg' "$TARGET_DIR")"
if [ -n "$TARGET_OWNER" ]; then
    sudo chown -R "$TARGET_OWNER" "$TARGET_DIR"
fi
sudo find "$TARGET_DIR" -type f -exec chmod 644 {} \;
sudo find "$TARGET_DIR" -type d -exec chmod 755 {} \;

echo ""
echo "✅ 部署完成!"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

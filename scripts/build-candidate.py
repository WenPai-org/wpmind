#!/usr/bin/env python3
"""Build and smoke-verify a deterministic WPMind candidate ZIP from committed Git HEAD."""

from __future__ import annotations

import argparse
import hashlib
import re
import subprocess
import tempfile
import zipfile
from pathlib import Path

PLUGIN_SLUG = "wpmind"
MAIN_FILE = "wpmind.php"
RUNTIME_ROOTS = ("assets/", "includes/", "languages/", "lib/wenpai-admin-ui/", "modules/", "templates/")
RUNTIME_FILES = {"wpmind.php", "uninstall.php", "readme.txt"}
FORBIDDEN_PREFIXES = (
    "lib/plugin-update-checker/",
    "lib/updatepulse-updater/",
    "tests/",
    "docs/",
    "prototypes/",
    "scripts/",
    "eng/",
    "tools/",
    ".forgejo/",
    ".github/",
    "node_modules/",
    "vendor/",
)

BOOT_SMOKE_PHP = r"""
<?php
declare(strict_types=1);
$pluginFile = $argv[1] ?? '';
$wpCliMode  = ($argv[2] ?? '0') === '1';
if ($wpCliMode) {
    define('WP_CLI', true);
    if (!class_exists('WP_CLI')) {
        class WP_CLI {
            public static function add_command($name, $callable, $args = []): bool { return true; }
            public static function log($msg): void {}
            public static function warning($msg): void {}
            public static function error($msg): void {}
        }
    }
}
define('ABSPATH', dirname($pluginFile) . '/');
$GLOBALS['_wpmind_opts'] = [];
function plugin_dir_path(string $f): string { return dirname($f) . '/'; }
function plugin_dir_url(string $f): string { return 'https://example.invalid/wp-content/plugins/wpmind/'; }
function plugin_basename(string $f): string { return 'wpmind/' . basename($f); }
function trailingslashit(string $s): string { return rtrim($s, '/\\') . '/'; }
function untrailingslashit(string $s): string { return rtrim($s, '/\\'); }
function add_action(string $tag, $cb, int $prio = 10, int $args = 1): bool { return true; }
function add_filter(string $tag, $cb, int $prio = 10, int $args = 1): bool { return true; }
function do_action(string $tag, ...$args): void {}
function apply_filters(string $tag, $val, ...$args) { return $val; }
function register_activation_hook(string $f, $cb): void {}
function register_deactivation_hook(string $f, $cb): void {}
function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function did_action(string $tag): int { return 0; }
function has_action(string $tag, $cb = false): bool { return false; }
function is_multisite(): bool { return false; }
function is_network_admin(): bool { return false; }
function is_user_logged_in(): bool { return false; }
function current_user_can(string $cap, ...$args): bool { return false; }
function __(string $t, string $d = 'default'): string { return $t; }
function _e(string $t, string $d = 'default'): void { echo $t; }
function esc_html__(string $t, string $d = 'default'): string { return $t; }
function esc_attr__(string $t, string $d = 'default'): string { return $t; }
function esc_html(string $t): string { return htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); }
function esc_attr(string $t): string { return htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw(string $u): string { return $u; }
function sanitize_key(string $k): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($k)) ?? ''; }
function sanitize_text_field(string $s): string { return trim(strip_tags($s)); }
function wp_parse_args($args, $defaults = []): array { return array_merge((array) $defaults, (array) $args); }
function get_option(string $k, $default = false) { return array_key_exists($k, $GLOBALS['_wpmind_opts']) ? $GLOBALS['_wpmind_opts'][$k] : $default; }
function update_option(string $k, $v, $autoload = null): bool { $GLOBALS['_wpmind_opts'][$k] = $v; return true; }
function add_option(string $k, $v, string $dep = '', $autoload = 'yes'): bool { $GLOBALS['_wpmind_opts'][$k] = $v; return true; }
function delete_option(string $k): bool { unset($GLOBALS['_wpmind_opts'][$k]); return true; }
function get_site_option(string $k, $default = false) { return get_option($k, $default); }
function get_transient(string $k) { return false; }
function set_transient(string $k, $v, int $exp = 0): bool { return true; }
function delete_transient(string $k): bool { return true; }
function wp_next_scheduled(string $hook, array $args = []) { return false; }
function wp_schedule_event(int $ts, string $rec, string $hook, array $args = []): bool { return true; }
function wp_clear_scheduled_hook(string $hook, array $args = []): int { return 0; }
function wp_json_encode($data, int $flags = 0, int $depth = 512) { return json_encode($data, $flags, $depth); }
function home_url(string $p = ''): string { return 'https://example.invalid' . $p; }
function admin_url(string $p = ''): string { return 'https://example.invalid/wp-admin/' . ltrim($p, '/'); }
function rest_url(string $p = ''): string { return 'https://example.invalid/wp-json/' . ltrim($p, '/'); }
function load_plugin_textdomain(string $d, $dep = false, $rel = false): bool { return true; }
function wp_register_script(...$a): bool { return true; }
function wp_register_style(...$a): bool { return true; }
function is_wp_error($v): bool { return false; }
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); }
if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
if (!defined('WEEK_IN_SECONDS')) { define('WEEK_IN_SECONDS', 604800); }

require_once $pluginFile;
if (!function_exists('WPMind\\wpmind')) {
    fwrite(STDERR, "missing WPMind\\wpmind()\n");
    exit(1);
}
if (!function_exists('WPMind\\Providers\\register_wpmind_providers')) {
    fwrite(STDERR, "missing WPMind\\Providers\\register_wpmind_providers()\n");
    exit(1);
}
$instance = \WPMind\wpmind();
if (!($instance instanceof \WPMind\WPMind)) {
    fwrite(STDERR, "WPMind\\wpmind() did not return WPMind instance\n");
    exit(1);
}
\WPMind\Providers\register_wpmind_providers();
echo "BOOT_OK mode=" . ($wpCliMode ? "wp_cli" : "standard") . "\n";
"""


def git(*args: str) -> bytes:
    return subprocess.check_output(("git", *args))


def is_runtime_path(name: str) -> bool:
    if name.startswith(FORBIDDEN_PREFIXES):
        return False
    if name in RUNTIME_FILES:
        return True
    return any(name.startswith(p) for p in RUNTIME_ROOTS)


def tracked_runtime_files() -> list[str]:
    names: list[str] = []
    for raw in git("ls-tree", "-rz", "--full-tree", "HEAD").split(b"\0"):
        if not raw:
            continue
        metadata, raw_name = raw.split(b"\t", 1)
        _mode, object_type, _oid = metadata.decode("ascii").split()
        name = raw_name.decode("utf-8")
        if object_type != "blob":
            continue
        if is_runtime_path(name):
            names.append(name)
    if MAIN_FILE not in names:
        raise SystemExit(f"candidate zip missing main file {MAIN_FILE}")
    for name in names:
        if name.startswith(FORBIDDEN_PREFIXES):
            raise SystemExit(f"refusing path in zip: {name}")
    return sorted(names, key=lambda n: n.encode("utf-8"))


def header_version() -> str:
    text = git("show", f"HEAD:{MAIN_FILE}").decode("utf-8")
    m = re.search(r"^ \* Version:\s*(.+)$", text, re.M)
    if not m:
        raise SystemExit(f"no Version header in {MAIN_FILE}")
    return m.group(1).strip()


def build(out: Path) -> str:
    version = header_version()
    names = tracked_runtime_files()
    out.parent.mkdir(parents=True, exist_ok=True)
    if out.exists():
        out.unlink()
    h = hashlib.sha256()
    with zipfile.ZipFile(out, "w", compression=zipfile.ZIP_DEFLATED) as zf:
        for name in names:
            data = git("show", f"HEAD:{name}")
            arc = f"{PLUGIN_SLUG}/{name}"
            zf.writestr(arc, data)
            h.update(data)
            h.update(arc.encode())
    sha_path = out.with_suffix(out.suffix + ".sha256")
    digest = h.hexdigest()
    sha_path.write_text(f"{digest}  {out.name}\n", encoding="utf-8")
    print(out)
    print(sha_path)
    print(f"version={version} files={len(names)} sha256={digest}")
    return digest


def check_candidate() -> int:
    with tempfile.TemporaryDirectory(prefix="wpmind-check-") as tmp:
        tmp_path = Path(tmp)
        zip_path = tmp_path / f"{PLUGIN_SLUG}-candidate.zip"
        extract_dir = tmp_path / "extracted"
        build(zip_path)

        with zipfile.ZipFile(zip_path, "r") as zf:
            members = zf.namelist()
            if f"{PLUGIN_SLUG}/{MAIN_FILE}" not in members:
                raise SystemExit(f"check failed: missing {PLUGIN_SLUG}/{MAIN_FILE}")
            prefix = f"{PLUGIN_SLUG}/"
            for member in members:
                rel = member[len(prefix) :] if member.startswith(prefix) else member
                if rel.startswith(FORBIDDEN_PREFIXES):
                    raise SystemExit(f"check failed: forbidden path in zip: {member}")
            zf.extractall(extract_dir)

        plugin_root = extract_dir / PLUGIN_SLUG
        for forbidden_dir in ("vendor", "tests"):
            if (plugin_root / forbidden_dir).exists():
                raise SystemExit(f"check failed: extracted zip contains {forbidden_dir}/")

        php_files = sorted(plugin_root.rglob("*.php"))
        for php_file in php_files:
            proc = subprocess.run(["php", "-l", str(php_file)], text=True, capture_output=True)
            if proc.returncode != 0:
                raise SystemExit(f"php -l failed on {php_file.relative_to(extract_dir)}:\n{proc.stdout}{proc.stderr}")

        runner = tmp_path / "boot-smoke.php"
        runner.write_text(BOOT_SMOKE_PHP.lstrip(), encoding="utf-8")
        main_php = plugin_root / MAIN_FILE
        for flag, label in (("0", "standard"), ("1", "wp_cli")):
            proc = subprocess.run(["php", str(runner), str(main_php), flag], text=True, capture_output=True)
            if proc.returncode != 0 or f"BOOT_OK mode={label}" not in proc.stdout:
                raise SystemExit(f"PHP boot check failed ({label}):\nstdout={proc.stdout}\nstderr={proc.stderr}")

        print(f"CHECK_OK php_lint={len(php_files)} boot_modes=standard,wp_cli forbidden=0")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument("-o", "--output", type=Path, default=Path("dist") / f"{PLUGIN_SLUG}-candidate.zip")
    ap.add_argument("--check", action="store_true", help="Build into temp dir, lint all PHP, and run isolated boot smoke checks")
    args = ap.parse_args()
    if args.check:
        return check_candidate()
    build(args.output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())

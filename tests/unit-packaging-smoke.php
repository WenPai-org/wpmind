<?php
/**
 * Standalone offline packaging & boot smoke test (zero PHPUnit/vendor dependency).
 *
 * Usage: php tests/unit-packaging-smoke.php
 *
 * @package WPMind
 */

declare(strict_types=1);

$repoRoot  = dirname(__DIR__);
$mainFile  = $repoRoot . '/wpmind.php';
$readme    = $repoRoot . '/readme.txt';
$childMode = $argv[1] ?? '';

if ($childMode === '--boot-standard' || $childMode === '--boot-wpcli') {
    if ($childMode === '--boot-wpcli') {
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

    define('ABSPATH', $repoRoot . '/');
    $GLOBALS['_wpmind_smoke_opts'] = [];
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
    function get_option(string $k, $default = false) { return array_key_exists($k, $GLOBALS['_wpmind_smoke_opts']) ? $GLOBALS['_wpmind_smoke_opts'][$k] : $default; }
    function update_option(string $k, $v, $autoload = null): bool { $GLOBALS['_wpmind_smoke_opts'][$k] = $v; return true; }
    function add_option(string $k, $v, string $dep = '', $autoload = 'yes'): bool { $GLOBALS['_wpmind_smoke_opts'][$k] = $v; return true; }
    function delete_option(string $k): bool { unset($GLOBALS['_wpmind_smoke_opts'][$k]); return true; }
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

    require_once $mainFile;

    // 1. Verify PSR-4 autoloader resolves core WPMind classes without vendor/autoload.php.
    foreach ([
        'WPMind\\Core\\ModuleLoader',
        'WPMind\\Core\\RewriteFlush',
        'WPMind\\API\\PublicAPI',
        'WPMind\\Provider\\Health\\HealthChecker',
        'WPMind\\Provider\\Catalog\\RemoteCatalog',
    ] as $cls) {
        if (!class_exists($cls)) {
            fwrite(STDERR, "FAIL: PSR-4 autoloader failed to resolve {$cls}\n");
            exit(1);
        }
    }

    // 2. Verify boot without WordPress\AiClient.
    if (class_exists('WordPress\\AiClient\\AiClient', false)) {
        fwrite(STDERR, "FAIL: unexpected WordPress\\AiClient loaded in offline smoke\n");
        exit(1);
    }
    $instance = \WPMind\wpmind();
    if (!($instance instanceof \WPMind\WPMind)) {
        fwrite(STDERR, "FAIL: WPMind\\wpmind() did not return WPMind instance\n");
        exit(1);
    }
    \WPMind\Providers\register_wpmind_providers();
    echo "OK {$childMode}\n";
    exit(0);
}

// Parent runner: check metadata headers + launch both isolated boot modes.
$failures = [];

$readmeText = (string) file_get_contents($readme);
$mainText   = (string) file_get_contents($mainFile);

if (!preg_match('/^Tested up to:\s*7\.2\s*$/m', $readmeText)) {
    $failures[] = 'readme.txt missing "Tested up to: 7.2"';
}
if (!preg_match('/^ \* Tested up to:\s*7\.2\s*$/m', $mainText)) {
    $failures[] = 'wpmind.php missing "* Tested up to: 7.2"';
}
if (!preg_match('/^ \* Update URI:\s*https:\/\/updates\.wenpai\.net\s*$/m', $mainText)) {
    $failures[] = 'wpmind.php missing "* Update URI: https://updates.wenpai.net"';
}

$phpBin = PHP_BINARY ?: 'php';
foreach (['--boot-standard', '--boot-wpcli'] as $mode) {
    $cmd    = escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($mode) . ' 2>&1';
    $output = [];
    $code   = 0;
    exec($cmd, $output, $code);
    $joined = implode("\n", $output);
    if ($code !== 0 || strpos($joined, "OK {$mode}") === false) {
        $failures[] = "boot {$mode} failed (exit={$code}): {$joined}";
    }
}

if ($failures !== []) {
    fwrite(STDERR, "PACKAGING SMOKE FAILED:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "PACKAGING_SMOKE_OK headers=7.2+UpdateURI autoload=5/5 boot=standard,wpcli\n";
exit(0);

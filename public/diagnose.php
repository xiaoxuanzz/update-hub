<?php
/**
 * UpdateHub 运行环境诊断（仅本机可访问，见 public/.htaccess）
 * 升级后新增：后缀策略、API 开关、攻击锁、白名单分级、审计表状态。
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$config = require __DIR__ . '/../config.php';
$GLOBALS['config'] = $config;

spl_autoload_register(function (string $class) use ($config) {
    $prefix = 'UpdateHub\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($file)) require $file;
});

header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>UpdateHub 诊断</title>';
echo '<style>body{font-family:ui-monospace,Consolas,monospace;background:#12131a;color:#d6d8e0;padding:24px;line-height:1.65;font-size:13px}'
   . 'h1{color:#7aa2ff;font-size:17px;margin:0 0 16px}pre{margin:0;white-space:pre-wrap}'
   . '.ok{color:#5fd68a}.bad{color:#ff6b81}.warn{color:#ffc55c}.dim{color:#7a7f93}</style></head><body>';
echo '<h1>UpdateHub 诊断报告</h1><pre>';

function line(string $label, string $value, string $cls = ''): void {
    printf("%-26s <span class=\"%s\">%s</span>\n", $label, $cls, htmlspecialchars($value));
}
function boolLine(string $label, bool $ok, string $yes = 'OK', string $no = 'FAIL'): void {
    line($label, $ok ? $yes : $no, $ok ? 'ok' : 'bad');
}

echo '<span class="dim">生成时间: ' . date('Y-m-d H:i:s') . "</span>\n";

// ── 1. 环境 ──────────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 1. PHP 环境 ===</span>\n";
line('PHP 版本', PHP_VERSION);
line('PHP_OS', PHP_OS);
line('memory_limit', (string)ini_get('memory_limit'));
line('upload_max_filesize', (string)ini_get('upload_max_filesize'));
line('post_max_size', (string)ini_get('post_max_size'));
line('max_execution_time', (string)ini_get('max_execution_time'));

echo "\n<span class=\"ok\">=== 2. 扩展 ===</span>\n";
foreach (['pdo_mysql', 'mbstring', 'json', 'fileinfo', 'openssl', 'zip', 'curl', 'session'] as $ext) {
    boolLine($ext, extension_loaded($ext), '已加载', '未加载');
}

// ── 3. 目录 ──────────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 3. 目录权限 ===</span>\n";
$uploadDir = $config['upload_dir'];
line('upload_dir', $uploadDir);
boolLine('  存在', is_dir($uploadDir));
boolLine('  可写', is_writable($uploadDir));
$dataDir = $config['data_dir'];
line('data_dir', $dataDir);
boolLine('  存在', is_dir($dataDir));
boolLine('  可写', is_writable($dataDir));
boolLine('  auth_key', file_exists($dataDir . '/auth_key'));
boolLine('  lim/ 目录', is_dir($dataDir . '/lim'));
$placeholderKey = ($config['encryption_key'] ?? '') === 'CHANGE_ME_TO_A_RANDOM_64_CHAR_HEX_STRING';
line(
    'config 加密密钥',
    $placeholderKey ? '仍为占位值（会自动生成 data/auth_key）' : '已自定义',
    $placeholderKey ? 'warn' : 'ok'
);

// ── 4. 数据库 ────────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 4. 数据库 ===</span>\n";
$pdo = null;
try {
    $cfg = $config['db'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cfg['host'], $cfg['port'], $cfg['dbname'], $cfg['charset']);
    $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    line('连接', $cfg['host'] . ':' . $cfg['port'] . ' / ' . $cfg['dbname'], 'ok');
} catch (Throwable $e) {
    line('连接', '失败: ' . $e->getMessage(), 'bad');
}

if ($pdo) {
    $required = [
        'admins', 'sessions', 'settings', 'projects', 'versions', 'downloads',
        'rate_limits', 'security_events', 'banned_ips', 'devices', 'whitelist',
        'geo_cache', 'api_keys', 'api_logs', 'audit_log',
    ];
    echo "\n<span class=\"ok\">=== 5. 数据表（本次升级新增 3 张）===</span>\n";
    foreach ($required as $tbl) {
        try {
            $pdo->query("SELECT 1 FROM `$tbl` LIMIT 1");
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
            line($tbl, "存在 ($cnt 行)", 'ok');
        } catch (Throwable $e) {
            line($tbl, '缺失 — 访问站点首页可触发自动迁移', 'bad');
        }
    }

    echo "\n<span class=\"ok\">=== 6. 列迁移 ===</span>\n";
    $expect = [
        'whitelist' => ['level', 'expires_at', 'created_by', 'hits', 'last_hit_at'],
        'downloads' => ['version_text', 'referer', 'country', 'is_crawler', 'device_model', 'mac_address'],
        'versions'  => ['changelog'],
        'projects'  => ['parent_id', 'is_folder', 'is_enabled'],
    ];
    foreach ($expect as $tbl => $cols) {
        try {
            $have = array_column($pdo->query("SHOW COLUMNS FROM `$tbl`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        } catch (Throwable $e) {
            line($tbl, '无法读取列', 'bad');
            continue;
        }
        foreach ($cols as $c) {
            boolLine("$tbl.$c", in_array($c, $have, true), '存在', '缺失');
        }
    }
}

// ── 7. 后缀策略 ──────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 7. 上传后缀策略（后台可改）===</span>\n";
if ($pdo) {
    try {
        UpdateHub\Database::init();
        $pol = UpdateHub\Settings::uploadPolicy();
        line('允许的扩展名', implode(', ', $pol['allowed']), 'ok');
        line('禁止的扩展名', implode(', ', $pol['blocked']), 'dim');
        line('严格模式', $pol['strict'] ? '开启（只允许白名单）' : '关闭', $pol['strict'] ? 'ok' : 'warn');
        line('单文件上限', $pol['maxBytes'] > 0 ? round($pol['maxBytes'] / 1048576, 1) . ' MB' : '不限制');
        line('保留版本数', (string)$pol['keep']);
        $leak = array_intersect(['php', 'phtml', 'phar', 'pht'], $pol['allowed']);
        boolLine('PHP 家族未混入白名单', empty($leak), 'OK', '发现: ' . implode(',', $leak));
    } catch (Throwable $e) {
        line('读取策略', '失败: ' . $e->getMessage(), 'bad');
    }
}

// ── 8. 安全状态 ──────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 8. 安全状态 ===</span>\n";
boolLine('攻击锁 data/__attack_lock', !file_exists($dataDir . '/__attack_lock'), '未锁定', '已锁定');
boolLine('手动关闭 data/guard_off', !file_exists($dataDir . '/guard_off'), '未设置', '已设置（自动上锁停用）');
$limFiles = glob($dataDir . '/lim/b_*') ?: [];
line('快速封禁文件数', (string)count($limFiles));

if ($pdo) {
    try {
        $n = (int)$pdo->query('SELECT COUNT(*) FROM banned_ips WHERE expires_at IS NULL OR expires_at>NOW()')->fetchColumn();
        line('当前封禁 IP 数', (string)$n, $n > 0 ? 'warn' : 'ok');
        $n = (int)$pdo->query('SELECT COUNT(*) FROM rate_limits WHERE blocked_until>UNIX_TIMESTAMP()')->fetchColumn();
        line('当前限流中', (string)$n, $n > 0 ? 'warn' : 'ok');
        $n = (int)$pdo->query('SELECT COUNT(*) FROM whitelist')->fetchColumn();
        line('白名单条目', (string)$n, 'ok');
        $n = (int)$pdo->query('SELECT COUNT(*) FROM api_keys WHERE is_revoked=0')->fetchColumn();
        line('有效 API 密钥', (string)$n, 'ok');
        $n = (int)$pdo->query('SELECT COUNT(*) FROM security_events')->fetchColumn();
        line('安全事件总数', (string)$n, ($n > 100000) ? 'warn' : 'ok');
        if ($n > 100000) {
            echo "  <span class=\"warn\">建议在安全中心执行「清理过期数据」</span>\n";
        }
    } catch (Throwable $e) {
        line('统计', '失败: ' . $e->getMessage(), 'bad');
    }
}

// ── 9. 关键文件 ──────────────────────────────────────────────────
echo "\n<span class=\"ok\">=== 9. 关键文件 ===</span>\n";
$files = [
    '../src/Settings.php', '../src/Net.php', '../src/Csrf.php', '../src/ApiKey.php',
    '../src/Router.php', '../src/Controller/SettingController.php',
    '../src/Controller/ApiController.php', '../src/Controller/SecurityController.php',
    '../views/settings.php', '../views/api.php', '../views/security.php',
    'uploads/.htaccess', '.htaccess',
];
foreach ($files as $f) {
    boolLine(str_replace('../', '', $f), file_exists(__DIR__ . '/' . $f), '存在', '缺失');
}

echo "\n<span class=\"dim\">诊断结束。</span>\n";
echo '</pre></body></html>';

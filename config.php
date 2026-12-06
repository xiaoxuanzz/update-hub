<?php
/**
 * UpdateHub 配置
 *
 * 首次部署：
 *   1. 填写下方 db 段的数据库连接信息
 *   2. 浏览器访问 /setup 创建管理员账号（首次访问会自动建表）
 *   3. 到「系统设置」调整上传后缀、安全策略与限流参数
 *
 * 加密密钥无需手填：保持占位值时系统会自动生成 data/auth_key 并持久化。
 * 请把 data/auth_key 一并备份 —— 删掉它等于所有登录态失效。
 */

$config = [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'dbname'   => 'updatehub',
        'username' => 'YOUR_DB_USER',
        'password' => 'YOUR_DB_PASSWORD',
        'charset'  => 'utf8mb4',
    ],

    'data_dir'         => __DIR__ . DIRECTORY_SEPARATOR . 'data',
    'upload_dir'       => __DIR__ . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads',
    'views_dir'        => __DIR__ . DIRECTORY_SEPARATOR . 'views',
    'token_ttl'        => 86400,
    'max_upload_bytes' => 0,   // 0 = 无限制
    'max_upload_mb'    => 0,   // 0 = 无限制，可在后台系统设置中修改
    'keep_versions'    => 10,  // 每个项目保留的历史版本数

    // 允许上传的扩展名（种子值；实际生效值存于 settings 表，后台可增删）
    'allowed_exts'     => ['zip', 'tar', 'gz', 'tgz', '7z', 'rar', 'apk'],

    // 永久禁止上传的扩展名（后台可追加，PHP 系永远在内置硬黑名单里）
    'blocked_exts'     => [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
        'cgi', 'pl', 'py', 'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx', 'cer',
        'swf', 'htaccess', 'htpasswd', 'ini', 'sh', 'bat', 'cmd', 'exe', 'dll', 'so',
    ],
    'ext_whitelist_strict' => 0,

    'login_limit'      => ['max' => 10, 'window' => 300, 'block' => 120],
    'dl_limit'         => ['max' => 60, 'window' => 60,  'block' => 120],
    'check_limit'      => ['max' => 40, 'window' => 60,  'block' => 60],
    'access_limit'     => ['max' => 60, 'window' => 60,  'block' => 120],
    'real_limit'       => ['max' => 120, 'window' => 60, 'block' => 300],

    // ── 安全策略（均可在后台系统设置中调整）─────────────────────
    'attack_guard'          => 1,
    'attack_lock_threshold' => 20,
    'auto_ban_threshold'    => 3,
    'auto_ban_hours'        => 24,
    'honeypot_enabled'      => 1,
    'block_proxy_ua'        => 1,
    'csrf_enforce'          => 1,
    'trusted_proxies'       => [],

    'encryption_key'   => 'CHANGE_ME_TO_A_RANDOM_64_CHAR_HEX_STRING',
    'encryption_iv'    => '0123456789abcdef',
];

if (!function_exists('route')) {
    function route(string $path = ''): string {
        $idx = $GLOBALS['index'] ?? '/index.php';
        if ($path === '' || $path === '/') return $idx;
        return $idx . '?route=' . ltrim($path, '/');
    }
}

return $config;
<?php
$GLOBALS['config'] = require dirname(__DIR__) . '/config.php';
$config = $GLOBALS['config'];

$scriptName = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
$scriptDir  = rtrim($scriptName, '/');
$GLOBALS['base']  = $scriptDir ?: '';
$GLOBALS['index'] = ($scriptDir ?: '') . '/index.php';

spl_autoload_register(function (string $class) use ($config) {
    $prefix = 'UpdateHub\\';
    $baseDir = dirname(__DIR__) . '/src/';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) return;
    $relative = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
    if (file_exists($file)) require $file;
});

// SUPER EARLY CHECK: attack lock + file-based IP block (zero PHP, no DB, no autoload)
$dataDir = $config['data_dir'] ?? (dirname(__DIR__) . '/data');
$realIp  = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

/**
 * Early exits must never trap an admin out of the console: a valid session
 * cookie (or a request carrying an API key) is allowed through, everything
 * else gets the maintenance / 429 page.
 */
$hasAdminCookie = !empty($_COOKIE['uh_token']) && preg_match('/^[A-Za-z0-9+\/=]+$/', $_COOKIE['uh_token']);
$hasApiKey = !empty($_SERVER['HTTP_X_API_KEY'])
    || stripos($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer ') === 0;
$isTrustedCaller = $hasAdminCookie || $hasApiKey;

$attLock = $dataDir . '/__attack_lock';
if (file_exists($attLock)) {
    $stillOn = true;
    // Respect the runtime switch: if the admin turned the guard off, drop the lock.
    if (file_exists($dataDir . '/guard_off')) { @unlink($attLock); $stillOn = false; }
    if ($stillOn && !$isTrustedCaller) {
        http_response_code(503);
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>服务器维护中</title><style>*{margin:0;padding:0;box-sizing:border-box}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;background:#1a1a2e;color:#eee;padding:20px;text-align:center}.w{max-width:380px}h1{font-size:clamp(1.3rem,5vw,2rem);margin-bottom:4px;color:#e94560}p{color:#999;margin-top:8px;font-size:.9rem;line-height:1.6}</style></head><body><div class="w"><h1>服务器被攻击中</h1><p>网站正在维护，请稍后再试</p></div></body></html>';
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        exit;
    }
}
$ipBlockFile = $dataDir . '/lim/b_' . md5($realIp);
if (!$isTrustedCaller && file_exists($ipBlockFile) && filemtime($ipBlockFile) > time() - 120) {
    http_response_code(429);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>请求过于频繁</title><style>*{margin:0;padding:0;box-sizing:border-box}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;background:#1a1a2e;color:#eee;padding:20px;text-align:center}.w{max-width:380px}h1{font-size:clamp(1.3rem,2rem,2rem);margin-bottom:4px;color:#e94560}p{color:#999;margin-top:8px;font-size:.9rem;line-height:1.6}.c{font-size:3rem;font-weight:700;color:#e94560;margin-bottom:8px}</style></head><body><div class="w"><div class="c">429</div><h1>请求过于频繁</h1><p>您的 IP 已被临时限制访问，请稍后重试</p></div></body></html>';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    exit;
}

use UpdateHub\Auth;
use UpdateHub\Csrf;
use UpdateHub\Database;
use UpdateHub\Router;
use UpdateHub\Controller\{
    PageController,
    AuthController,
    ProjectController,
    SettingController,
    VersionController,
    DownloadController,
    SecurityController,
    WhitelistController,
    ApiController
};

Database::init();

// ── security headers ───────────────────────────────────────────────
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header_remove('X-Powered-By');
header_remove('Server');

/**
 * CORS: was echoing back any Origin the client sent, which combined with
 * cookie auth is a CSRF amplifier. Now only the request's own host is ever
 * allowed, and the API surface uses key auth instead of cookies.
 */
$reqHost = $_SERVER['HTTP_HOST'] ?? '';
$reqOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($reqOrigin !== '' && $reqHost !== '') {
    $oHost = parse_url($reqOrigin, PHP_URL_HOST);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    if ($oHost !== null && strcasecmp($oHost, $reqHost) === 0) {
        header('Access-Control-Allow-Origin: ' . $scheme . '://' . $reqHost);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, X-Api-Key, Authorization, X-Client-Id');
        header('Access-Control-Max-Age: 600');
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$router = new Router();

// ── pages ──────────────────────────────────────────────────────────
$router->get('/',                          [PageController::class, 'index']);
$router->get('/setup',                     [PageController::class, 'setup']);
$router->get('/login',                     [PageController::class, 'login']);
$router->get('/dashboard',                 [PageController::class, 'dashboard']);
$router->get('/project/{id}',              [PageController::class, 'projectDetail']);
$router->get('/logs',                      [PageController::class, 'logs']);
$router->get('/security',                  [PageController::class, 'security']);
$router->get('/whitelist',                 [PageController::class, 'whitelist']);
$router->get('/settings',                  [PageController::class, 'settings']);
$router->get('/api-console',               [PageController::class, 'apiConsole']);

// ── auth ───────────────────────────────────────────────────────────
$router->post('/api/setup',                [AuthController::class, 'setup']);
$router->post('/api/login',                [AuthController::class, 'login']);
$router->post('/api/logout',               [AuthController::class, 'logout']);
$router->post('/api/change-password',      [AuthController::class, 'changePassword']);
$router->post('/api/change-username',      [AuthController::class, 'changeUsername']);
$router->get('/api/csrf',                  [AuthController::class, 'csrf']);

// ── projects & folders ─────────────────────────────────────────────
$router->get('/api/projects',              [ProjectController::class, 'index']);
$router->post('/api/projects',             [ProjectController::class, 'create']);
$router->post('/api/folders',              [ProjectController::class, 'createFolder']);
$router->post('/api/projects/{id}/edit',   [ProjectController::class, 'update']);
$router->post('/api/projects/{id}/rename', [ProjectController::class, 'rename']);
$router->post('/api/projects/{id}/move',   [ProjectController::class, 'move']);
$router->post('/api/projects/{id}/delete', [ProjectController::class, 'destroy']);
$router->get('/api/projects/{id}/breadcrumb', [ProjectController::class, 'breadcrumb']);

// ── settings / extension management ────────────────────────────────
$router->get('/api/settings',              [SettingController::class, 'index']);
$router->post('/api/settings',             [SettingController::class, 'update']);
$router->post('/api/settings/reset',       [SettingController::class, 'reset']);
$router->post('/api/projects/{id}/toggle', [SettingController::class, 'toggleProject']);
$router->get('/api/exts',                  [SettingController::class, 'exts']);
$router->post('/api/exts/add',             [SettingController::class, 'addExt']);
$router->post('/api/exts/remove',          [SettingController::class, 'removeExt']);
$router->post('/api/exts/block',           [SettingController::class, 'blockExt']);
$router->post('/api/exts/unblock',         [SettingController::class, 'unblockExt']);
$router->post('/api/exts/mode',            [SettingController::class, 'extMode']);
$router->post('/api/exts/reset',           [SettingController::class, 'resetExts']);
$router->get('/api/audit',                 [SettingController::class, 'audit']);

// ── API key console ────────────────────────────────────────────────
$router->get('/api/keys',                  [ApiController::class, 'index']);
$router->get('/api/keys/scopes',           [ApiController::class, 'scopes']);
$router->post('/api/keys/create',          [ApiController::class, 'create']);
$router->post('/api/keys/revoke',          [ApiController::class, 'revoke']);
$router->post('/api/keys/restore',         [ApiController::class, 'restore']);
$router->post('/api/keys/delete',          [ApiController::class, 'destroy']);
$router->get('/api/keys/logs',             [ApiController::class, 'logs']);
$router->post('/api/keys/logs/clear',      [ApiController::class, 'clearLogs']);
/* 注意顺序：/api/docs/export 必须在 /api/docs 之前，否则会被前缀吃掉的只有 
       精确匹配，所以这里安全；加进脚本是为了可读性 */
$router->get('/api/docs/export',           [ApiController::class, 'exportDocs']);
$router->get('/api/docs',                  [ApiController::class, 'docs']);

// ── versions ───────────────────────────────────────────────────────
$router->get('/api/projects/{id}/versions',                [VersionController::class, 'index']);
$router->post('/api/projects/{id}/upload',                 [VersionController::class, 'upload']);
$router->post('/api/projects/{pid}/versions/{vid}/push',   [VersionController::class, 'push']);
$router->post('/api/projects/{pid}/versions/{vid}/unpush', [VersionController::class, 'unpush']);
$router->post('/api/projects/{pid}/versions/{vid}/delete', [VersionController::class, 'destroy']);

// ── logs & security console ────────────────────────────────────────
$router->get('/api/logs',                  [DownloadController::class, 'logs']);
$router->get('/api/rate-status',           [SecurityController::class, 'rateStatus']);
$router->get('/api/security/stats',        [SecurityController::class, 'stats']);
$router->get('/api/security/settings',     [SecurityController::class, 'settings']);
$router->post('/api/security/settings',    [SecurityController::class, 'saveSettings']);
$router->post('/api/security/unban',       [SecurityController::class, 'unban']);
$router->post('/api/security/unrate',      [SecurityController::class, 'unrate']);
$router->post('/api/security/unban-all',   [SecurityController::class, 'unbanAll']);
$router->post('/api/security/ban',         [SecurityController::class, 'ban']);
$router->post('/api/security/cleanup',     [SecurityController::class, 'cleanup']);
$router->get('/api/security/lock',         [SecurityController::class, 'lockState']);
$router->post('/api/security/lock',        [SecurityController::class, 'setLock']);

// ── test proxies (admin only) ──────────────────────────────────────
$router->get('/api/test/check/{slug}',     [DownloadController::class, 'testCheck']);
$router->get('/api/test/dl/{slug}',        [DownloadController::class, 'testDl']);

// ── public ─────────────────────────────────────────────────────────
$router->get('/dl/{slug}',                 [DownloadController::class, 'page']);
$router->get('/changelog/{slug}',          [PageController::class, 'changelogPage']);

// ── whitelist ──────────────────────────────────────────────────────
$router->get('/api/devices',               [WhitelistController::class, 'devices']);
$router->get('/api/whitelist',             [WhitelistController::class, 'list']);
$router->post('/api/whitelist/add',        [WhitelistController::class, 'add']);
$router->post('/api/whitelist/update',     [WhitelistController::class, 'update']);
$router->post('/api/whitelist/delete',     [WhitelistController::class, 'delete']);
$router->post('/api/whitelist/ban',        [WhitelistController::class, 'ban']);
$router->post('/api/devices/clear',        [WhitelistController::class, 'clearDevices']);

// ── external API v1 (key auth, MUST be before the /api/{slug} catch-all) ──
$router->get('/api/v1/ping',               [ApiController::class, 'ping']);
$router->get('/api/v1/projects',           [ApiController::class, 'listProjects']);
$router->post('/api/v1/projects',          [ApiController::class, 'createProject']);
$router->get('/api/v1/versions',           [ApiController::class, 'listVersions']);
$router->post('/api/v1/upload',            [ApiController::class, 'upload']);
$router->post('/api/v1/push',              [ApiController::class, 'push']);
$router->post('/api/v1/delete',            [ApiController::class, 'delete']);
$router->get('/api/v1/exts',               [ApiController::class, 'exts']);
$router->post('/api/v1/exts',              [ApiController::class, 'setExts']);

// ── public download API (catch-all, MUST be last) ──────────────────
$router->get('/api/{slug}/latest',         [DownloadController::class, 'latest']);
$router->get('/api/{slug}/check',          [DownloadController::class, 'check']);
$router->get('/api/{slug}/versions',       [DownloadController::class, 'versions']);
$router->get('/api/{slug}/changelog',      [DownloadController::class, 'changelog']);

$router->dispatch();

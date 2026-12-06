<?php
namespace UpdateHub;

use UpdateHub\Controller\SecurityController;
use UpdateHub\Controller\WhitelistController;

class Router
{
    private array $routes = [];

    public function get(string $p, callable $h): self
    {
        $this->routes[] = ['GET', $p, $h];
        return $this;
    }

    public function post(string $p, callable $h): self
    {
        $this->routes[] = ['POST', $p, $h];
        return $this;
    }

    public function dispatch(): void
    {
        $started = microtime(true);
        $realIp  = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $isLoggedIn = Auth::check();
        $reqUri  = self::resolveUri();

        // ── path classification ────────────────────────────────────
        $isApiV1     = strpos($reqUri, 'api/v1/') === 0;
        $hasApiKey   = self::hasApiKeyHeader() || $isApiV1;
        $isTrusted   = $isLoggedIn || $hasApiKey;
        $isExempt    = in_array($reqUri, ['api/rate-status', 'api/security/stats', 'api/csrf'], true);

        // ── early file-based blocks (no DB) ────────────────────────
        if (!$isTrusted && !$isExempt) {
            $limDir = ($GLOBALS['config']['data_dir'] ?? dirname(__DIR__) . '/data') . '/lim';
            @mkdir($limDir, 0755, true);

            $ipBlockFile = $limDir . '/b_' . md5($realIp);
            if (file_exists($ipBlockFile) && filemtime($ipBlockFile) > time() - 120) {
                if (SecurityController::isPublicBlocked()) {
                    self::serveMaintenance();
                    return;
                }
                self::serveRateLimited(120);
                return;
            }
            if (SecurityController::isPublicBlocked()) {
                self::serveMaintenance();
                return;
            }
        }

        // ── device tracking + security gates for public traffic ────
        self::trackDevice($started);

        if (!$isTrusted && !$isExempt) {
            $ip = SecurityController::getClientIp();

            if (!WhitelistController::isWhitelisted($ip, 'rate')) {
                if (SecurityController::isBanned($ip)) {
                    SecurityController::serveBanned();
                    return;
                }

                // Tool UAs (curl / python / headless) are not real users here.
                if (Settings::getBool('block_proxy_ua', true) && SecurityController::isToolUa()) {
                    SecurityController::logEvent('tool_ua', $ip, [
                        'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200),
                    ]);
                    self::serveRateLimited(120);
                    return;
                }

                if ($r = self::checkLimit('real:' . $realIp, Settings::limit('access'))) {
                    SecurityController::logEvent('rate_block', $realIp, [
                        'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '', 'reason' => '真实IP访问超限',
                    ]);
                    if ($r['new_block']) {
                        SecurityController::autoBan($realIp, '真实IP访问超限');
                        self::touchIpBlock($realIp);
                    }
                    self::serveRateLimited($r['wait']);
                    return;
                }
                if ($r = self::checkLimit('access:' . $ip, Settings::limit('access'))) {
                    SecurityController::logEvent('rate_block', $ip, [
                        'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '', 'reason' => '全局访问限流',
                    ]);
                    if ($r['new_block']) {
                        SecurityController::autoBan($ip, '全局访问超限');
                        self::touchIpBlock($realIp);
                        self::autoBlockIfNeeded();
                    }
                    self::serveRateLimited($r['wait']);
                    return;
                }
            }
        }

        // ── route matching ─────────────────────────────────────────
        // Single source of truth: resolveUri() already handles ?route=,
        // PATH_INFO and the /index.php prefix. Keeping a second inline copy
        // here let SCRIPT_NAME == "\/login" swallow the whole path.
        $method = $_SERVER['REQUEST_METHOD'];
        $uri = '/' . self::resolveUri();

        foreach ($this->routes as [$m, $pattern, $handler]) {
            if ($m !== $method) continue;
            $regex = '#^' . preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $pattern) . '/?$#';
            if (!preg_match($regex, $uri, $matches)) continue;

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            foreach ($params as $key => $value) {
                $params[$key] = self::sanitizeInput($value);
            }

            // CSRF gate for cookie-authenticated admin writes.
            // API-key callers are exempt: they carry a secret, not an ambient cookie.
            if ($method === 'POST' && $isLoggedIn && !$hasApiKey && !$isApiV1) {
                if (Settings::getBool('csrf_enforce', true)) {
                    if (!Csrf::sameOrigin()) {
                        self::jsonOut(403, ['error' => '跨站请求被拒绝']);
                        return;
                    }
                    $check = Csrf::verify(true);
                    if (!$check['ok']) {
                        self::jsonOut(403, ['error' => $check['error'] ?? 'CSRF 校验失败']);
                        return;
                    }
                }
            }

            call_user_func_array($handler, $params);
            self::afterCall($started, $isApiV1, $uri);
            return;
        }

        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<h1>404 Not Found</h1>';
        self::afterCall($started, $isApiV1, $uri, 404);
    }

    /** Best-effort API request logging for /api/v1. */
    private static function afterCall(float $started, bool $isApiV1, string $uri, ?int $forcedStatus = null): void
    {
        if (!$isApiV1) return;
        try {
            $key = ApiKey::current();
            $ms = (int)round((microtime(true) - $started) * 1000);
            ApiKey::log(
                $key['id'] ?? null,
                $_SERVER['REQUEST_METHOD'] ?? 'GET',
                '/' . $uri,
                $forcedStatus ?? http_response_code(),
                $ms,
                $_SERVER['REMOTE_ADDR'] ?? '',
                $_SERVER['HTTP_USER_AGENT'] ?? ''
            );
        } catch (\Throwable $e) {}
    }

    private static function hasApiKeyHeader(): bool
    {
        if (!empty($_SERVER['HTTP_X_API_KEY'])) return true;
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        return stripos($auth, 'Bearer ') === 0;
    }

    /** Check a rate limit key. Returns null if OK, or blocked info array. */
    private static function checkLimit(string $key, array $cfg): ?array
    {
        $max = isset($cfg['max']) ? (int)$cfg['max'] : 30;
        $window = isset($cfg['window']) ? (int)$cfg['window'] : 60;
        $block = isset($cfg['block']) ? (int)$cfg['block'] : 120;
        $lim = RateLimiter::check($key, $max, $window, $block);
        return $lim['ok'] ? null : $lim;
    }

    /** Create attack lock file if rate_block events exceed the configured threshold. */
    private static function autoBlockIfNeeded(): void
    {
        if (!Settings::getBool('attack_guard', true)) return;
        try {
            $recent = date('Y-m-d H:i:s', time() - 60);
            $stmt = Database::pdo()->prepare(
                "SELECT COUNT(*) FROM security_events WHERE created_at>=? AND event_type='rate_block'"
            );
            $stmt->execute([$recent]);
            $cnt = (int)$stmt->fetchColumn();

            $threshold = max(1, Settings::getInt('attack_lock_threshold', 20));
            if ($cnt >= $threshold) {
                $lockFile = $GLOBALS['config']['data_dir'] . '/__attack_lock';
                if (!file_exists($lockFile)) {
                    @file_put_contents($lockFile, date('Y-m-d H:i:s'));
                    Database::setSetting('attack_mode', 'block_public');
                    Database::audit('attack_lock', 'auto', ['events' => $cnt, 'threshold' => $threshold]);
                }
            }
        } catch (\Throwable $e) {}
    }

    /** Touch a file-based IP block so subsequent requests skip the DB entirely. */
    private static function touchIpBlock(string $realIp): void
    {
        @file_put_contents(
            $GLOBALS['config']['data_dir'] . '/lim/b_' . md5($realIp),
            (string)time(),
            LOCK_EX
        );
    }

    private static function serveMaintenance(): void
    {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>服务器维护中</title><style>*{margin:0;padding:0;box-sizing:border-box}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;background:#1a1a2e;color:#eee;padding:20px}.wrap{text-align:center;max-width:400px}h1{font-size:clamp(1.5rem,5vw,2.5rem);margin-bottom:8px}p{color:#999;line-height:1.6;margin-top:8px;font-size:clamp(.85rem,3vw,1rem)}.badge{display:inline-block;background:#e94560;color:#fff;padding:6px 16px;border-radius:4px;font-size:.85rem;margin-top:20px}</style></head><body><div class="wrap"><h1>服务器被攻击中</h1><p>网站正在维护，请稍后再试</p><p class="badge">系统正在全力处理中</p></div></body></html>';
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    }

    private static function serveRateLimited(int $wait): void
    {
        http_response_code(429);
        $GLOBALS['rate_wait'] = $wait;
        require $GLOBALS['config']['views_dir'] . '/rate_limited.php';
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    }

    private static function resolveUri(): string
    {
        // ?route=... is the fallback for hosts without pretty-URL rewriting.
        $q = $_GET['route'] ?? '';
        if (is_string($q) && $q !== '') {
            return trim($q, '/');
        }

        $uri = trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '', '/');

        // Only strip a real PHP entry script. Under `php -S router.php` (and some
        // FastCGI setups) SCRIPT_NAME is the request path itself ("/login"); strip-
        // ping that eats the whole route. Requiring a .php suffix keeps the strip
        // correct for /index.php and harmless everywhere else.
        $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if ($script !== '' && preg_match('/\.php$/i', $script)) {
            $uri = preg_replace('#^.*' . preg_quote($script, '#') . '#', '', $uri);
        } elseif (!empty($_SERVER['PATH_INFO'])) {
            $uri = trim((string)$_SERVER['PATH_INFO'], '/');
        }

        return trim($uri, '/');
    }

    private static function trackDevice(float $started): void
    {
        try {
            $ip = SecurityController::getClientIp();
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $clientId = $_SERVER['HTTP_X_CLIENT_ID'] ?? ($_COOKIE['uh_cid'] ?? '');
            if (!$clientId && !$ua) return;

            $os = $_SERVER['HTTP_X_CLIENT_OS'] ?? ($_COOKIE['uh_os'] ?? '');
            $browser = $_SERVER['HTTP_X_CLIENT_BROWSER'] ?? ($_COOKIE['uh_br'] ?? '');
            if (!$os || !$browser) {
                if (stripos($ua, 'Windows NT') !== false) { $os = $os ?: 'Windows'; }
                elseif (stripos($ua, 'Mac OS X') !== false) { $os = $os ?: 'macOS'; }
                elseif (stripos($ua, 'Linux') !== false && stripos($ua, 'Android') === false) { $os = $os ?: 'Linux'; }
                elseif (stripos($ua, 'Android') !== false) { $os = $os ?: 'Android'; }
                elseif (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) { $os = $os ?: 'iOS'; }
                if (!$browser) {
                    if (stripos($ua, 'Chrome/') !== false && stripos($ua, 'Edg/') === false && stripos($ua, 'OPR/') === false) $browser = 'Chrome';
                    elseif (stripos($ua, 'Edg/') !== false) $browser = 'Edge';
                    elseif (stripos($ua, 'Firefox/') !== false) $browser = 'Firefox';
                    elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) $browser = 'Opera';
                    elseif (stripos($ua, 'Safari/') !== false && stripos($ua, 'Chrome/') === false) $browser = 'Safari';
                }
            }

            $pdo = Database::pdo();
            $e = null;
            if ($clientId) {
                $st = $pdo->prepare('SELECT id, count FROM devices WHERE client_id=?');
                $st->execute([$clientId]);
                $e = $st->fetch();
            }
            if (!$e) {
                $st = $pdo->prepare("SELECT id, count FROM devices WHERE ip=? ORDER BY client_id!='' DESC, last_seen DESC LIMIT 1");
                $st->execute([$ip]);
                $e = $st->fetch();
            }
            if ($e) {
                $pdo->prepare("UPDATE devices SET last_seen=NOW(), count=IF(TIMESTAMPDIFF(SECOND,last_seen,NOW())>=60,count+1,count), ip=?, ua=?, os=?, browser=?, client_id=COALESCE(client_id,?) WHERE id=?")
                    ->execute([$ip, $ua, $os, $browser, $clientId ?: null, $e['id']]);
            } else {
                $pdo->prepare('INSERT INTO devices(ip,client_id,ua,os,browser) VALUES(?,?,?,?,?)')
                    ->execute([$ip, $clientId ?: null, $ua, $os, $browser]);
            }
        } catch (\Throwable $e) {}
    }

    /** Sanitize route parameters to prevent path traversal and injection. */
    private static function sanitizeInput(string $value): string
    {
        $value = str_replace(['..', '..\\'], '', $value);
        $value = str_replace("\0", '', $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
        return substr($value, 0, 255);
    }

    private static function jsonOut(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

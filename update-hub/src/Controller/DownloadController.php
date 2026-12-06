<?php
namespace UpdateHub\Controller;

use UpdateHub\Database;
use UpdateHub\Auth;
use UpdateHub\RateLimiter;
use UpdateHub\Settings;
use UpdateHub\Net;
use UpdateHub\Controller\SecurityController;
use UpdateHub\Controller\WhitelistController;

class DownloadController
{
    public static function page(string $slug): void
    {
        $pdo = Database::pdo();

        $p = $pdo->prepare('SELECT * FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $p = $p->fetch();
        if (!$p) {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            echo '<h1>404 - 项目不存在</h1>';
            return;
        }

        $disabled = !$p['is_enabled'];

        $live = $pdo->prepare('SELECT * FROM versions WHERE project_id=? AND is_live=1');
        $live->execute([$p['id']]);
        $live = $live->fetch();

        $allVersions = $pdo->prepare(
            'SELECT version, filename, filesize, is_live, created_at FROM versions WHERE project_id=? ORDER BY created_at DESC'
        );
        $allVersions->execute([$p['id']]);
        $allVersions = $allVersions->fetchAll();

        $changelogs = $pdo->prepare(
            'SELECT version, changelog, created_at, is_live FROM versions WHERE project_id=? AND changelog IS NOT NULL AND changelog!="" ORDER BY created_at DESC'
        );
        $changelogs->execute([$p['id']]);
        $changelogs = $changelogs->fetchAll();

        $project = $p;
        require $GLOBALS['config']['views_dir'] . '/download_page.php';
    }

    public static function latest(string $slug): void
    {
        $maint = Settings::getBool('maintenance_mode', false);
        if ($maint) {
            self::json(503, ['error' => '系统维护中，下载已暂停']);
            return;
        }

        $ip = SecurityController::getClientIp();

        if (!WhitelistController::isWhitelisted($ip, 'rate')) {
            if (SecurityController::isBanned($ip)) {
                self::json(403, ['error' => '您的 IP 已被封禁']);
                return;
            }
            if (Settings::getBool('block_proxy_ua', true) && SecurityController::isToolUa()) {
                SecurityController::logEvent('tool_ua', $ip, [
                    'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), 'path' => 'latest',
                ]);
                self::json(403, ['error' => '请使用浏览器访问']);
                return;
            }

            $cfg = Settings::limit('dl');
            $lim = RateLimiter::check('dl:' . $ip, $cfg['max'], $cfg['window'], $cfg['block']);
            if (!$lim['ok']) {
                SecurityController::logEvent('rate_block', $ip, [
                    'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), 'path' => 'latest',
                ]);
                if ($lim['new_block'] ?? false) {
                    SecurityController::autoBan($ip, '多次触发下载限流');
                }
                self::json(429, ['error' => '请求频繁，请 ' . $lim['wait'] . ' 秒后重试']);
                return;
            }
        }

        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT * FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $p = $p->fetch();
        if (!$p) {
            self::json(404, ['error' => '资源不存在']);
            return;
        }
        if (!$p['is_enabled']) {
            self::json(503, ['error' => '此项目下载已暂停']);
            return;
        }

        $v = $pdo->prepare('SELECT * FROM versions WHERE project_id=? AND is_live=1');
        $v->execute([$p['id']]);
        $v = $v->fetch();
        if (!$v) {
            self::json(404, ['error' => '暂无可用版本']);
            return;
        }
        if (!file_exists($v['filepath'])) {
            self::json(500, ['error' => '文件异常']);
            return;
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $isCrawler = self::detectCrawler($ua);
        $country = self::resolveCountry($ip);

        $pdo->prepare('INSERT INTO downloads(project_id,version_id,version_text,ip,user_agent,referer,country,is_crawler,device_model,mac_address) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $p['id'], $v['id'], $v['version'], $ip,
                mb_substr($ua, 0, 1000), mb_substr($referer, 0, 1000), $country,
                $isCrawler ? 1 : 0,
                mb_substr($_SERVER['HTTP_X_DEVICE_MODEL'] ?? '', 0, 128),
                mb_substr($_SERVER['HTTP_X_MAC_ADDRESS'] ?? '', 0, 32),
            ]);

        // Honeypot: serve a fake file to detected crawlers.
        if ($isCrawler && Settings::getBool('honeypot_enabled', true)) {
            self::serveFakeFile($v['filename']);
            return;
        }

        $filename = basename((string)$v['filename']);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        header('Content-Length: ' . filesize($v['filepath']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($v['filepath']);
    }

    public static function check(string $slug): void
    {
        if (Settings::getBool('maintenance_mode', false)) {
            self::json(503, ['error' => '系统维护中，检测暂停']);
            return;
        }

        $ip = SecurityController::getClientIp();

        if (!WhitelistController::isWhitelisted($ip, 'rate')) {
            if (SecurityController::isBanned($ip)) {
                self::json(403, ['error' => '您的 IP 已被封禁']);
                return;
            }
            $cfg = Settings::limit('check');
            $lim = RateLimiter::check('check:' . $ip, $cfg['max'], $cfg['window'], $cfg['block']);
            if (!$lim['ok']) {
                SecurityController::logEvent('rate_block', $ip, [
                    'ua' => mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200), 'path' => 'check',
                ]);
                if ($lim['new_block'] ?? false) {
                    SecurityController::autoBan($ip, '多次触发检测限流');
                }
                self::json(429, ['error' => '请求频繁，请 ' . $lim['wait'] . ' 秒后重试']);
                return;
            }
        }

        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT name,slug,description,is_enabled FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $p = $p->fetch();
        if (!$p) {
            self::json(404, ['error' => 'Not found']);
            return;
        }
        if (!$p['is_enabled']) {
            self::json(503, ['error' => '项目已暂停']);
            return;
        }

        $v = $pdo->prepare(
            'SELECT version,filename,filesize,changelog,created_at FROM versions WHERE project_id=(SELECT id FROM projects WHERE slug=?) AND is_live=1'
        );
        $v->execute([$slug]);
        $v = $v->fetch();
        if (!$v) {
            self::json(404, ['error' => 'No live version']);
            return;
        }

        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $isCrawler = self::detectCrawler($ua);

        if ($isCrawler && Settings::getBool('honeypot_enabled', true)) {
            self::json(200, [
                'project'     => $p['name'],
                'slug'        => $p['slug'],
                'description' => $p['description'],
                'latest'      => [
                    'version'    => '0.0.0',
                    'filename'   => 'honeypot_' . $v['filename'],
                    'filesize'   => 0,
                    'created_at' => '1970-01-01 00:00:00',
                    'changelog'  => '',
                ],
            ]);
            return;
        }

        self::json(200, [
            'project'     => $p['name'],
            'slug'        => $p['slug'],
            'description' => $p['description'],
            'latest'      => [
                'version'    => $v['version'],
                'filename'   => $v['filename'],
                'filesize'   => $v['filesize'],
                'created_at' => $v['created_at'],
                'changelog'  => $v['changelog'] ?: '',
            ],
        ]);
    }

    public static function versions(string $slug): void
    {
        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT id FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $p = $p->fetch();
        if (!$p) {
            self::json(404, ['error' => 'Not found']);
            return;
        }

        $rows = $pdo->prepare(
            'SELECT version,filename,filesize,changelog,is_live,created_at FROM versions WHERE project_id=? ORDER BY created_at DESC'
        );
        $rows->execute([$p['id']]);
        self::json(200, $rows->fetchAll());
    }

    /** GET /api/test/check/{slug}?ua=python — admin-only UA override probe */
    public static function testCheck(string $slug): void
    {
        Auth::guard();
        self::applyFakeUa();
        self::check($slug);
    }

    /** GET /api/test/dl/{slug}?ua=python — admin-only download probe */
    public static function testDl(string $slug): void
    {
        Auth::guard();
        self::applyFakeUa();
        self::latest($slug);
    }

    public static function logs(): void
    {
        Auth::guard();
        $n = min(max((int)($_GET['n'] ?? 100), 1), 500);
        $rows = Database::pdo()->query("
            SELECT d.*, p.name AS pname, p.slug, v.version AS ver
            FROM downloads d
            LEFT JOIN projects p ON d.project_id=p.id
            LEFT JOIN versions v ON d.version_id=v.id
            ORDER BY d.created_at DESC LIMIT $n
        ")->fetchAll();
        self::json(200, $rows);
    }

    public static function changelog(string $slug): void
    {
        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT id FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $p = $p->fetch();
        if (!$p) {
            self::json(404, ['error' => 'Not found']);
            return;
        }

        $limit = max(1, min((int)($_GET['limit'] ?? 10), 100));
        $page = max((int)($_GET['page'] ?? 1), 1);
        $offset = ($page - 1) * $limit;

        $isLive = $_GET['is_live'] ?? null;
        $where = 'project_id=? AND changelog IS NOT NULL AND changelog!=""';
        $params = [$p['id']];
        if ($isLive !== null) {
            $where .= ' AND is_live=?';
            $params[] = (int)$isLive;
        }

        $totalStmt = $pdo->prepare('SELECT COUNT(*) FROM versions WHERE ' . $where);
        $totalStmt->execute($params);
        $total = (int)$totalStmt->fetchColumn();

        $rows = $pdo->prepare(
            'SELECT version, changelog, created_at, is_live FROM versions
             WHERE ' . $where . ' ORDER BY created_at DESC LIMIT ? OFFSET ?'
        );
        $rows->execute(array_merge($params, [$limit, $offset]));

        $nameStmt = $pdo->prepare('SELECT name FROM projects WHERE id=?');
        $nameStmt->execute([$p['id']]);
        $pname = (string)$nameStmt->fetchColumn();

        self::json(200, [
            'slug'    => $slug,
            'project' => $pname !== '' ? $pname : $slug,
            'count'   => $total,
            'page'    => $page,
            'limit'   => $limit,
            'pages'   => (int)ceil($total / $limit),
            'logs'    => $rows->fetchAll(),
        ]);
    }

    // ── helpers ────────────────────────────────────────────────────

    private static function applyFakeUa(): void
    {
        $fakeUa = $_GET['ua'] ?? '';
        if ($fakeUa === '') return;
        $map = [
            'normal'    => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
            'python'    => 'Python-requests/2.31',
            'curl'      => 'curl/8.0',
            'googlebot' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'headless'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 HeadlessChrome/120.0.0.0 Safari/537.36',
        ];
        $_SERVER['HTTP_USER_AGENT'] = $map[$fakeUa] ?? $fakeUa;
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    private static function detectCrawler(string $ua): bool
    {
        $patterns = [
            'Googlebot','Bingbot','Baiduspider','YandexBot','Sogou','Sosospider',
            'facebookexternalhit','Twitterbot','Slurp','DuckDuckBot','Discordbot',
            'TelegramBot','Slack','WhatsApp','AhrefsBot','SemrushBot','MJ12bot',
            'curl','wget','Python','Go-http','Scrapy','Axiis','HttpClient',
            'Jakarta','OkHttp','Apache-HttpClient','PhantomJS','HeadlessChrome',
        ];
        foreach ($patterns as $p) {
            if (stripos($ua, $p) !== false) return true;
        }
        return false;
    }

    private static function serveFakeFile(string $originalName): void
    {
        $warn = "This file is a honeypot.\r\nYour IP and activity have been logged.\r\nAll download attempts are monitored.\r\n\r\n";
        $warn .= str_repeat('X', 1024) . "\r\n";
        $size = 1024 * 1024;

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="fake_' . preg_replace('/[^\w.\-]/', '_', basename($originalName)) . '"');
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        echo $warn;
        $remaining = $size - strlen($warn);
        while ($remaining > 0) {
            $n = min(4096, $remaining);
            echo random_bytes($n);
            $remaining -= $n;
        }
    }

    private static function resolveCountry(string $ip): string
    {
        if (in_array($ip, ['127.0.0.1', '::1', '0.0.0.0'], true)
            || strpos($ip, '192.168.') === 0
            || strpos($ip, '10.') === 0
            || strpos($ip, '172.16.') === 0) {
            return '内网';
        }
        if (!Net::isValidIp($ip)) return '未知';

        try {
            $pdo = Database::pdo();
            $cached = $pdo->prepare('SELECT country FROM geo_cache WHERE ip=?');
            $cached->execute([$ip]);
            $r = $cached->fetch();
            if ($r) return $r['country'];
        } catch (\Throwable $e) {}

        // Never let a slow geo lookup hold the download open.
        $ctx = stream_context_create(['http' => ['timeout' => 2, 'method' => 'GET']]);
        $data = @file_get_contents('http://ip-api.com/json/' . urlencode($ip) . '?fields=country', false, $ctx);
        if ($data) {
            $json = json_decode($data, true);
            if (!empty($json['country'])) {
                $country = mb_substr((string)$json['country'], 0, 64);
                try {
                    Database::pdo()->prepare('REPLACE INTO geo_cache(ip,country) VALUES(?,?)')
                        ->execute([$ip, $country]);
                } catch (\Throwable $e) {}
                return $country;
            }
        }
        return '未知';
    }
}

<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;
use UpdateHub\Net;
use UpdateHub\Settings;

/**
 * 安全中心后端。
 *
 * 这一版把原来「半成品」的地方补齐：
 *  - 客户端 IP：只有 REMOTE_ADDR 命中 trusted_proxies 时才信任代理头，且严格校验格式
 *  - 封禁：支持 CIDR 网段匹配，进程内 30 秒缓存
 *  - 解封 / 解除限流：校验 IP，且只清该 IP 自己的行与限流文件
 *  - 自动封禁：ON DUPLICATE KEY UPDATE，阈值/时长读 Settings，写审计
 *  - 攻击锁：阈值可配，logEvent 时也会评估（不必等管理员打开页面）
 *  - 策略读写 / 手动封禁 / 过期数据清理 / 锁定开关
 */
class SecurityController
{
    /** 本控制台可读写的策略键（全部在 Settings::DEFS 中）。 */
    public const SETTING_KEYS = [
        'attack_guard', 'attack_lock_threshold', 'auto_ban_threshold', 'auto_ban_hours',
        'honeypot_enabled', 'block_proxy_ua', 'csrf_enforce',
        'login_max', 'login_window', 'login_block',
        'dl_max', 'dl_window', 'dl_block',
        'check_max', 'check_window', 'check_block',
        'access_max', 'access_window', 'access_block',
        'api_allow_query_key', 'api_rate_max', 'api_rate_window', 'api_rate_block',
    ];

    /** 限流分组（UI 按组展示）。 */
    public const LIMIT_GROUPS = ['login', 'dl', 'check', 'access'];

    /** 真实浏览器不会发出的 UA 片段（小写比较）。 */
    private const TOOL_UA_PATTERNS = [
        'curl', 'wget', 'libwww-perl', 'lwp-trivial', 'httpie',
        'python-requests', 'python-urllib', 'python/', 'aiohttp', 'httpx',
        'urllib', 'guzzle', 'zend_http', 'ruby', 'perl',
        'go-http-client', 'golang', 'node-fetch', 'undici', 'axios/',
        'java/', 'apache-httpclient', 'okhttp', 'jest', 'restsharp',
        'scrapy', 'headlesschrome', 'phantomjs', 'selenium', 'puppeteer', 'playwright',
        'postmanruntime', 'insomnia', 'httpclient',
        'masscan', 'zgrab', 'nmap', 'nikto', 'sqlmap', 'nuclei', 'wpscan',
        'dirbuster', 'gobuster', 'ffuf', 'dirb', 'hydra', 'ab/', 'wrk',
    ];

    private const BAN_CACHE_TTL = 30;

    /** ip => ['t' => int, 'v' => bool] */
    private static array $banCache = [];
    /** ['t' => int, 'rows' => array] */
    private static array $banRows = [];
    /** 最近一次进程内锁评估时间。 */
    private static int $lockCheckedAt = 0;

    // ══════════════════════════════════════════════════════════════
    //  基础工具（Router / 公共页也会调用，不能抛异常）
    // ══════════════════════════════════════════════════════════════

    public static function dataDir(): string
    {
        return $GLOBALS['config']['data_dir'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data';
    }

    public static function lockFile(): string
    {
        return self::dataDir() . DIRECTORY_SEPARATOR . '__attack_lock';
    }

    public static function guardOffFile(): string
    {
        return self::dataDir() . DIRECTORY_SEPARATOR . 'guard_off';
    }

    /**
     * 真实客户端 IP。
     * 只有直接对端 REMOTE_ADDR 命中 trusted_proxies（IP 或 CIDR）时，
     * 才采信 CF-Connecting-IP / X-Forwarded-For，且候选值必须能通过格式校验。
     */
    public static function getClientIp(): string
    {
        $remote = Net::normalize((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote === '') $remote = '0.0.0.0';

        $trusted = self::_trustedProxies();
        if (!$trusted) return $remote;
        if (!self::_matchesAny($remote, $trusted)) return $remote;

        $candidates = [];
        $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if ($cf !== '') $candidates[] = $cf;

        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            foreach (explode(',', $xff) as $chunk) $candidates[] = $chunk;
        }

        foreach ($candidates as $cand) {
            $ip = Net::normalize($cand);
            if (Net::isValidIp($ip)) return $ip;
        }
        return $remote;
    }

    /** @return string[] trusted_proxies 里的 IP / CIDR */
    private static function _trustedProxies(): array
    {
        try {
            $list = Settings::getList('trusted_proxies', []);
        } catch (\Throwable $e) {
            $list = (array)($GLOBALS['config']['trusted_proxies'] ?? []);
        }
        $out = [];
        foreach ($list as $item) {
            $item = Net::normalize((string)$item);
            if ($item !== '' && Net::isValidPattern($item)) $out[] = $item;
        }
        return $out;
    }

    /** Net::matchesAny 的大小写无关包装（IPv6 十六进制大小写不该影响判定）。 */
    private static function _matchesAny(string $ip, array $patterns): bool
    {
        $ip = Net::normalize($ip);
        $lower = strpos($ip, ':') !== false ? strtolower($ip) : $ip;
        foreach ($patterns as $p) {
            $p = trim((string)$p);
            if ($p === '') continue;
            if (strpos($p, ':') !== false) $p = strtolower($p);
            if (Net::matches($lower, $p)) return true;
        }
        return false;
    }

    /** 是否被封禁：支持 CIDR，结果按 IP 缓存 30 秒。 */
    public static function isBanned(string $ip): bool
    {
        $ip = Net::normalize($ip);
        if ($ip === '' || !Net::isValidIp($ip)) return false;

        $now = time();
        if (isset(self::$banCache[$ip]) && $now - self::$banCache[$ip]['t'] < self::BAN_CACHE_TTL) {
            return self::$banCache[$ip]['v'];
        }

        $rows = self::_activeBans();
        $hit = false;
        foreach ($rows as $row) {
            if (self::_matchesAny($ip, [(string)$row])) { $hit = true; break; }
        }
        self::$banCache[$ip] = ['t' => $now, 'v' => $hit];
        return $hit;
    }

    /** @return string[] 未过期封禁条目（含 CIDR），进程内缓存 30 秒 */
    private static function _activeBans(): array
    {
        $now = time();
        if (!empty(self::$banRows) && $now - self::$banRows['t'] < self::BAN_CACHE_TTL) {
            return self::$banRows['rows'];
        }
        $rows = [];
        try {
            $rows = Database::pdo()->query(
                'SELECT ip FROM banned_ips WHERE expires_at IS NULL OR expires_at>NOW()'
            )->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            $rows = [];
        }
        self::$banRows = ['t' => $now, 'rows' => $rows ?: []];
        return self::$banRows['rows'];
    }

    private static function _flushBanCache(): void
    {
        self::$banCache = [];
        self::$banRows = [];
    }

    /** 供 WhitelistController 等其它 lane 在改了 banned_ips 后让缓存失效。 */
    public static function flushBanCache(): void
    {
        self::_flushBanCache();
    }

    /** 写入安全事件（details 序列化后截断到 2000 字符）。 */
    public static function logEvent(string $type, string $ip, array $details = []): void
    {
        try {
            $json = json_encode($details, JSON_UNESCAPED_UNICODE);
            if ($json === false) $json = '{}';
            if (mb_strlen($json, 'UTF-8') > 2000) $json = mb_substr($json, 0, 2000, 'UTF-8');

            $ip = Net::normalize($ip);
            if (mb_strlen($ip, 'UTF-8') > 45) $ip = mb_substr($ip, 0, 45, 'UTF-8');

            Database::pdo()->prepare(
                'INSERT INTO security_events(event_type,ip,details) VALUES(?,?,?)'
            )->execute([mb_substr($type, 0, 32), $ip, $json]);
        } catch (\Throwable $e) {
            return;
        }

        // 攻击进行中即使没人打开安全页也要能自动上锁（限流事件本身就是信号）。
        if ($type === 'rate_block' || $type === 'tool_ua') self::_maybeAutoLockThrottled();
    }

    // ══════════════════════════════════════════════════════════════
    //  攻击锁
    // ══════════════════════════════════════════════════════════════

    public static function isPublicBlocked(): bool
    {
        if (file_exists(self::guardOffFile())) {
            // 管理员关掉自动上锁：残留锁文件不再生效。
            if (file_exists(self::lockFile())) @unlink(self::lockFile());
            return false;
        }
        return file_exists(self::lockFile());
    }

    public static function serveBanned(): void
    {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        require $GLOBALS['config']['views_dir'] . '/banned.php';
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    }

    /** 近 60 秒 rate_block 事件数。 */
    private static function _recentBlocks(int $seconds = 60): int
    {
        try {
            $since = date('Y-m-d H:i:s', time() - max(1, $seconds));
            $stmt = Database::pdo()->prepare(
                "SELECT COUNT(*) FROM security_events WHERE event_type='rate_block' AND created_at>=?"
            );
            $stmt->execute([$since]);
            return (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 在热路径上评估上锁，最多每 5 秒一次，避免每条事件都查库。 */
    private static function _maybeAutoLockThrottled(): void
    {
        $now = time();
        if ($now - self::$lockCheckedAt < 5) return;
        self::$lockCheckedAt = $now;
        try { self::_evaluateLock(); } catch (\Throwable $e) {}
    }

    /**
     * 按 attack_lock_threshold 决定是否上锁。
     * guard_off 存在时永不上锁，并且顺手清掉残留锁。
     *
     * @return array{locked:bool,recent:int,threshold:int,guardOff:bool,guardOn:bool}
     */
    private static function _evaluateLock(): array
    {
        $threshold = max(1, Settings::getInt('attack_lock_threshold', 20));
        $recent = self::_recentBlocks(60);
        $guardOn = Settings::getBool('attack_guard', true);
        $guardOff = file_exists(self::guardOffFile());

        if ($guardOff) {
            if (file_exists(self::lockFile())) {
                @unlink(self::lockFile());
                Database::setSetting('attack_mode', '');
            }
            return ['locked' => false, 'recent' => $recent, 'threshold' => $threshold,
                    'guardOff' => true, 'guardOn' => $guardOn];
        }
        if (!$guardOn) {
            if (file_exists(self::lockFile())) {
                @unlink(self::lockFile());
                Database::setSetting('attack_mode', '');
            }
            return ['locked' => false, 'recent' => $recent, 'threshold' => $threshold,
                    'guardOff' => false, 'guardOn' => false];
        }

        $lockFile = self::lockFile();
        if ($recent >= $threshold) {
            if (!file_exists($lockFile)) {
                @file_put_contents($lockFile, date('Y-m-d H:i:s'), LOCK_EX);
                Database::setSetting('attack_mode', 'block_public');
                Database::audit('attack_lock', 'auto', ['events' => $recent, 'threshold' => $threshold]);
                self::logEvent('attack_lock', 'system', ['reason' => 'auto', 'events' => $recent]);
            }
            return ['locked' => true, 'recent' => $recent, 'threshold' => $threshold,
                    'guardOff' => false, 'guardOn' => true];
        }

        // 攻击流量回落到阈值以下：自动解锁，避免站点永久停摆。
        if (file_exists($lockFile) && $recent < max(1, (int)floor($threshold / 2))) {
            @unlink($lockFile);
            Database::setSetting('attack_mode', '');
            Database::audit('attack_unlock', 'auto', ['events' => $recent, 'threshold' => $threshold]);
        }
        return ['locked' => file_exists($lockFile), 'recent' => $recent, 'threshold' => $threshold,
                'guardOff' => false, 'guardOn' => true];
    }

    /**
     * 保留旧签名（stats 之外若还有调用方）。
     * under_attack → 上锁；normal → 解锁；defending → 不动当前状态。
     */
    public static function autoToggleBlock(string $attackStatus): void
    {
        try {
            if (file_exists(self::guardOffFile())) { self::_evaluateLock(); return; }
            if ($attackStatus === 'under_attack') {
                $threshold = max(1, Settings::getInt('attack_lock_threshold', 20));
                $recent = self::_recentBlocks(60);
                if ($recent >= $threshold) self::_evaluateLock();
                return;
            }
            if ($attackStatus === 'normal') self::_evaluateLock();
        } catch (\Throwable $e) {}
    }

    /** GET /api/security/lock */
    public static function lockState(): void
    {
        Auth::guard();
        $lockFile = self::lockFile();
        $guardOff = file_exists(self::guardOffFile());
        $locked = file_exists($lockFile) && !$guardOff;

        $since = null;
        if (file_exists($lockFile)) {
            $raw = trim((string)@file_get_contents($lockFile));
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw)) {
                $since = $raw;
            } else {
                $mtime = @filemtime($lockFile);
                if ($mtime) $since = date('Y-m-d H:i:s', $mtime);
            }
        }

        self::json(200, [
            'locked'        => $locked,
            'since'         => $since,
            'guard_off'     => $guardOff,
            'attack_guard'  => Settings::getBool('attack_guard', true),
            'threshold'     => max(1, Settings::getInt('attack_lock_threshold', 20)),
            'recent_blocks' => self::_recentBlocks(60),
            'attack_mode'   => Database::getSetting('attack_mode', ''),
        ]);
    }

    /** POST /api/security/lock  {locked: bool} */
    public static function setLock(): void
    {
        Auth::guard();
        $in = self::_input();
        $locked = self::_bool($in['locked'] ?? false);

        $lockFile = self::lockFile();
        $guardOffFile = self::guardOffFile();

        if ($locked) {
            if (file_exists($guardOffFile)) @unlink($guardOffFile);
            @file_put_contents($lockFile, date('Y-m-d H:i:s'), LOCK_EX);
            Database::setSetting('attack_mode', 'block_public');
            Database::audit('attack_lock_manual', 'on', ['by' => Auth::username()]);
            self::logEvent('attack_lock', 'manual', ['action' => 'on', 'by' => Auth::username()]);
            self::json(200, ['ok' => true, 'locked' => true, 'guard_off' => false]);
            return;
        }

        if (file_exists($lockFile)) @unlink($lockFile);
        Database::setSetting('attack_mode', '');
        @file_put_contents($guardOffFile, date('Y-m-d H:i:s'), LOCK_EX);
        Database::audit('attack_lock_manual', 'off', ['by' => Auth::username()]);
        self::logEvent('attack_lock', 'manual', ['action' => 'off', 'by' => Auth::username()]);
        self::json(200, ['ok' => true, 'locked' => false, 'guard_off' => true]);
    }

    // ══════════════════════════════════════════════════════════════
    //  封禁 / 解封
    // ══════════════════════════════════════════════════════════════

    /** POST /api/security/ban  {ip, reason, hours} */
    public static function ban(): void
    {
        Auth::guard();
        $in = self::_input();
        $pattern = Net::normalize((string)($in['ip'] ?? ''));
        $reason = trim((string)($in['reason'] ?? ''));
        $hours = (int)($in['hours'] ?? 0);

        if ($pattern === '') { self::json(400, ['error' => 'IP 或网段不能为空']); return; }
        if (!Net::isValidPattern($pattern)) {
            self::json(400, ['error' => 'IP 格式非法（支持 1.2.3.4 或 10.0.0.0/8）']);
            return;
        }
        if ($hours < 0) $hours = 0;
        if ($hours > 87600) $hours = 87600; // 上限 10 年，0 = 永久
        if ($reason === '') $reason = '管理员手动封禁';
        $reason = mb_substr($reason, 0, 200, 'UTF-8');

        $expiresAt = $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null;

        try {
            $pdo = Database::pdo();
            $pdo->prepare(
                'INSERT INTO banned_ips(ip,reason,banned_at,expires_at) VALUES(?,?,NOW(),?)
                 ON DUPLICATE KEY UPDATE reason=VALUES(reason), banned_at=NOW(), expires_at=VALUES(expires_at)'
            )->execute([$pattern, $reason, $expiresAt]);

            // 白名单优先于封禁，被本次封禁覆盖的条目必须一并清掉，否则封不住。
            $removed = self::_purgeWhitelistCoveredBy($pdo, $pattern);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '写入封禁记录失败']);
            return;
        }

        self::_flushBanCache();
        if ($removed > 0) WhitelistController::flushCache();
        Database::audit('ban_ip', $pattern, [
            'reason' => $reason, 'hours' => $hours, 'expires_at' => $expiresAt,
            'whitelist_removed' => $removed,
        ]);
        self::logEvent('manual_ban', $pattern, ['reason' => $reason, 'hours' => $hours]);

        $selfCovered = false;
        try { $selfCovered = self::_matchesAny(self::getClientIp(), [$pattern]); } catch (\Throwable $e) {}

        self::json(200, [
            'ok'                => true,
            'ip'                => $pattern,
            'kind'              => Net::describe($pattern),
            'permanent'         => $expiresAt === null,
            'expires_at'        => $expiresAt,
            'whitelist_removed' => $removed,
            'self_covered'      => $selfCovered,
        ]);
    }

    /**
     * 删除与当前封禁范围「区间相交」的白名单条目，返回删除条数。
     *
     * 为什么必须做区间相交而不是字符串相等：Router 里
     *   if (!isWhitelisted($ip,'rate')) { if (isBanned($ip)) ... }
     * 意味着 level=rate 的条目会直接跳过封禁检查。所以只要白名单条目
     * 与封禁范围有重叠（单 IP 落在 CIDR 里，或两个 CIDR 相交），
     * 不删掉它这次封禁就是空操作。
     */
    private static function _purgeWhitelistCoveredBy(\PDO $pdo, string $pattern): int
    {
        $rows = $pdo->query('SELECT id, ip FROM whitelist')->fetchAll(\PDO::FETCH_ASSOC);
        $ids = [];
        foreach ($rows as $row) {
            $wip = Net::normalize((string)$row['ip']);
            if ($wip === '') continue;

            $hit = false;
            if (!Net::isValidPattern($wip)) {
                // 脏数据：只能退化成字符串比对
                $hit = Net::normalize($wip) === $pattern;
            } elseif (Net::isValidPattern($pattern)) {
                $hit = self::_rangesOverlap($pattern, $wip);
            }
            if ($hit) $ids[] = (int)$row['id'];
        }
        if (!$ids) return 0;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("DELETE FROM whitelist WHERE id IN ($marks)")->execute($ids);
        return count($ids);
    }

    /**
     * 两个 IP/CIDR 表达式的地址区间是否相交（IPv4 与 IPv6 各自比较）。
     * @return array{0:string,1:string}|null [startBin, endBin]
     */
    private static function _rangeOf(string $pattern): ?array
    {
        $pattern = Net::normalize($pattern);
        if ($pattern === '' || !Net::isValidPattern($pattern)) return null;

        if (strpos($pattern, ':') !== false) $pattern = strtolower($pattern);
        $parts = explode('/', $pattern, 2);
        $net = $parts[0];
        $bin = @inet_pton($net);
        if ($bin === false) return null;
        $bits = strlen($bin) * 8;
        $len = isset($parts[1]) ? (int)$parts[1] : $bits;
        if ($len < 0) $len = 0;
        if ($len > $bits) $len = $bits;

        $whole = intdiv($len, 8);
        $rem = $len % 8;

        $start = '';
        for ($i = 0; $i < strlen($bin); $i++) {
            if ($i < $whole) {
                $start .= $bin[$i];
            } elseif ($i === $whole && $rem > 0) {
                $mask = (0xFF << (8 - $rem)) & 0xFF;
                $start .= chr(ord($bin[$i]) & $mask);
            } else {
                $start .= chr(0);
            }
        }
        $end = $start;
        for ($i = 0; $i < strlen($end); $i++) {
            if ($i < $whole) continue;
            if ($i === $whole && $rem > 0) {
                $mask = ~((0xFF << (8 - $rem)) & 0xFF) & 0xFF;
                $end[$i] = chr(ord($end[$i]) | $mask);
            } else {
                $end[$i] = chr(0xFF);
            }
        }
        return [$start, $end];
    }

    private static function _rangesOverlap(string $a, string $b): bool
    {
        $ra = self::_rangeOf($a);
        $rb = self::_rangeOf($b);
        if ($ra === null || $rb === null) return false;
        if (strlen($ra[0]) !== strlen($rb[0])) return false; // 跨族
        return strcmp($ra[0], $rb[1]) <= 0 && strcmp($rb[0], $ra[1]) <= 0;
    }

    /** POST /api/security/unban  {ip} */
    public static function unban(): void
    {
        Auth::guard();
        $in = self::_input();
        $ip = Net::normalize((string)($in['ip'] ?? ''));
        if ($ip === '') { self::json(400, ['error' => 'IP 不能为空']); return; }
        if (!Net::isValidPattern($ip)) { self::json(400, ['error' => 'IP 或网段格式非法']); return; }

        try {
            $pdo = Database::pdo();
            $stmt = $pdo->prepare('DELETE FROM banned_ips WHERE ip=?');
            $stmt->execute([$ip]);
            $deleted = $stmt->rowCount();
            $cleared = self::_clearRateRows($pdo, $ip);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '解封失败']);
            return;
        }

        self::_clearLimFile($ip);
        self::_flushBanCache();
        Database::audit('unban_ip', $ip, ['rows' => $deleted, 'rate_rows' => $cleared]);
        self::json(200, ['ok' => true, 'ip' => $ip, 'removed' => $deleted, 'rate_cleared' => $cleared]);
    }

    /** POST /api/security/unrate  {ip} */
    public static function unrate(): void
    {
        Auth::guard();
        $in = self::_input();
        $ip = Net::normalize((string)($in['ip'] ?? ''));
        if ($ip === '') { self::json(400, ['error' => 'IP 不能为空']); return; }
        if (!Net::isValidPattern($ip)) { self::json(400, ['error' => 'IP 或网段格式非法']); return; }

        try {
            $cleared = self::_clearRateRows(Database::pdo(), $ip);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '解除限流失败']);
            return;
        }
        self::_clearLimFile($ip);
        Database::audit('unrate_ip', $ip, ['rate_rows' => $cleared]);
        self::json(200, ['ok' => true, 'ip' => $ip, 'rate_cleared' => $cleared]);
    }

    /** POST /api/security/unban-all */
    public static function unbanAll(): void
    {
        Auth::guard();
        $removedEvents = 0;
        try {
            $pdo = Database::pdo();
            $bans = (int)$pdo->query('SELECT COUNT(*) FROM banned_ips')->fetchColumn();
            $rates = (int)$pdo->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn();
            $pdo->exec('DELETE FROM banned_ips');
            $pdo->exec('DELETE FROM rate_limits');

            // 证据保留：只删 1 小时以前的 rate_block，最近 1 小时仍在排查范围内。
            $cut = date('Y-m-d H:i:s', time() - 3600);
            $stmt = $pdo->prepare("DELETE FROM security_events WHERE event_type='rate_block' AND created_at<?");
            $stmt->execute([$cut]);
            $removedEvents = $stmt->rowCount();
        } catch (\Throwable $e) {
            self::json(500, ['error' => '一键解封失败']);
            return;
        }

        $files = self::_clearAllLimFiles();
        self::_flushBanCache();
        Database::audit('unban_all', 'global', [
            'bans' => $bans, 'rate_rows' => $rates, 'old_rate_events' => $removedEvents, 'lim_files' => $files,
        ]);
        self::json(200, [
            'ok' => true, 'bans' => $bans, 'rate_rows' => $rates,
            'old_events' => $removedEvents, 'lim_files' => $files,
        ]);
    }

    /**
     * 只清这个 IP / 网段的限流行（任何前缀都覆盖）。
     * 单个 IP 走 SQL LIKE；网段必须取回 key 用 Net 匹配后再删。
     */
    private static function _clearRateRows(\PDO $pdo, string $pattern): int
    {
        $pattern = Net::normalize($pattern);
        if ($pattern === '') return 0;

        if (strpos($pattern, '/') === false) {
            $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE `key` LIKE ?');
            $stmt->execute(['%:' . $pattern]);
            return $stmt->rowCount();
        }

        $keys = [];
        foreach ($pdo->query('SELECT `key` FROM rate_limits')->fetchAll(\PDO::FETCH_COLUMN) as $key) {
            $parts = explode(':', (string)$key, 2);
            if (count($parts) !== 2) continue;
            $cand = Net::normalize($parts[1]);
            if ($cand !== '' && self::_matchesAny($cand, [$pattern])) $keys[] = (string)$key;
        }
        if (!$keys) return 0;

        $deleted = 0;
        foreach (array_chunk($keys, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("DELETE FROM rate_limits WHERE `key` IN ($marks)");
            $stmt->execute($chunk);
            $deleted += $stmt->rowCount();
        }
        return $deleted;
    }

    /**
     * 删除该 IP / 网段对应的文件封禁（lim/b_<md5(ip)>）。
     * 文件名是 md5，无法反查，所以网段场景借助 devices 表里的历史 IP 反推。
     */
    private static function _clearLimFile(string $pattern): void
    {
        try {
            $pattern = Net::normalize($pattern);
            if ($pattern === '') return;
            $dir = self::dataDir() . DIRECTORY_SEPARATOR . 'lim';
            if (!is_dir($dir)) return;

            if (strpos($pattern, '/') === false) {
                if (!Net::isValidIp($pattern)) return;
                $f = $dir . DIRECTORY_SEPARATOR . 'b_' . md5($pattern);
                if (file_exists($f)) @unlink($f);
                return;
            }

            $ips = [];
            try {
                foreach (Database::pdo()->query('SELECT DISTINCT ip FROM devices')->fetchAll(\PDO::FETCH_COLUMN) as $ip) {
                    $ip = Net::normalize((string)$ip);
                    if ($ip !== '' && self::_matchesAny($ip, [$pattern])) $ips[] = $ip;
                }
            } catch (\Throwable $e) {}
            foreach ($ips as $ip) {
                $f = $dir . DIRECTORY_SEPARATOR . 'b_' . md5($ip);
                if (file_exists($f)) @unlink($f);
            }
        } catch (\Throwable $e) {}
    }

    /** 全量清理文件封禁（仅用于一键解封）。 */
    private static function _clearAllLimFiles(): int
    {
        $n = 0;
        try {
            $dir = self::dataDir() . DIRECTORY_SEPARATOR . 'lim';
            if (!is_dir($dir)) return 0;
            foreach (glob($dir . DIRECTORY_SEPARATOR . 'b_*') ?: [] as $f) {
                if (@unlink($f)) $n++;
            }
        } catch (\Throwable $e) {}
        return $n;
    }

    /**
     * 自动封禁：限流轮次达到 auto_ban_threshold 时封 auto_ban_hours 小时（0 = 永久）。
     * 用 ON DUPLICATE KEY UPDATE，保证「永久封禁 → 解封 → 再次触发」仍然生效。
     */
    public static function autoBan(string $ip, string $reason = '多次触发限流'): void
    {
        try {
            $ip = Net::normalize($ip);
            if (!Net::isValidIp($ip)) return;
            if ($ip === '0.0.0.0' || $ip === '::1') return;
            if (WhitelistController::isWhitelisted($ip, 'rate')) return;

            $threshold = max(1, Settings::getInt('auto_ban_threshold', 3));
            $hours = max(0, Settings::getInt('auto_ban_hours', 24));

            $pdo = Database::pdo();

            // 已有一条永久封禁就不重复写。
            $exists = $pdo->prepare(
                'SELECT expires_at FROM banned_ips WHERE ip=? AND (expires_at IS NULL OR expires_at>NOW()) LIMIT 1'
            );
            $exists->execute([$ip]);
            $row = $exists->fetch(\PDO::FETCH_ASSOC);
            if ($row) return;

            // 24 小时内按 120 秒一档统计触发轮次。
            $since = date('Y-m-d H:i:s', time() - 86400);
            $cnt = $pdo->prepare(
                "SELECT COUNT(*) FROM (
                    SELECT 1 FROM security_events
                    WHERE ip=? AND event_type='rate_block' AND created_at>=?
                    GROUP BY FLOOR(UNIX_TIMESTAMP(created_at)/120)
                 ) t"
            );
            $cnt->execute([$ip, $since]);
            if ((int)$cnt->fetchColumn() < $threshold) return;

            $expiresAt = $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null;
            $pdo->prepare(
                'INSERT INTO banned_ips(ip,reason,banned_at,expires_at) VALUES(?,?,NOW(),?)
                 ON DUPLICATE KEY UPDATE reason=VALUES(reason), banned_at=NOW(), expires_at=VALUES(expires_at)'
            )->execute([$ip, mb_substr($reason, 0, 200, 'UTF-8'), $expiresAt]);

            // 同步 rate_limits，避免解封时间对不上继续 429。
            $until = $hours > 0 ? time() + $hours * 3600 : time() + 86400 * 365;
            $pdo->prepare('UPDATE rate_limits SET blocked_until=? WHERE `key` LIKE ? AND blocked_until>0')
                ->execute([$until, '%:' . $ip]);

            self::_flushBanCache();
            Database::audit('ban_ip', $ip, [
                'auto' => true, 'reason' => $reason, 'threshold' => $threshold,
                'hours' => $hours, 'expires_at' => $expiresAt,
            ]);
            self::logEvent('auto_ban', $ip, ['reason' => $reason, 'hours' => $hours]);
        } catch (\Throwable $e) {}
    }

    // ══════════════════════════════════════════════════════════════
    //  过期数据清理
    // ══════════════════════════════════════════════════════════════

    /** POST /api/security/cleanup */
    public static function cleanup(): void
    {
        Auth::guard();
        $in = self::_input();

        $eventsDays  = self::_clampInt($in['events_days'] ?? 30, 1, 3650, 30);
        $rateMinutes = self::_clampInt($in['rate_minutes'] ?? 60, 5, 43200, 60);
        $devicesDays = self::_clampInt($in['devices_days'] ?? 90, 1, 3650, 90);
        $geoDays     = self::_clampInt($in['geo_days'] ?? 30, 1, 3650, 30);

        $out = ['events' => 0, 'rate_limits' => 0, 'devices' => 0, 'geo' => 0, 'whitelist' => 0];
        try {
            $pdo = Database::pdo();

            $stmt = $pdo->prepare('DELETE FROM security_events WHERE created_at < ?');
            $stmt->execute([date('Y-m-d H:i:s', time() - $eventsDays * 86400)]);
            $out['events'] = $stmt->rowCount();

            $cutoff = time() - $rateMinutes * 60;
            $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE window_start < ? AND blocked_until < ?');
            $stmt->execute([$cutoff, $cutoff]);
            $out['rate_limits'] = $stmt->rowCount();

            $stmt = $pdo->prepare('DELETE FROM geo_cache WHERE updated_at < ?');
            $stmt->execute([date('Y-m-d H:i:s', time() - $geoDays * 86400)]);
            $out['geo'] = $stmt->rowCount();

            $stmt = $pdo->prepare('DELETE FROM whitelist WHERE expires_at IS NOT NULL AND expires_at < NOW()');
            $stmt->execute();
            $out['whitelist'] = $stmt->rowCount();

            $out['devices'] = self::_cleanupDevices($pdo, $devicesDays);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '清理失败：' . $e->getMessage()]);
            return;
        }

        Database::audit('security_cleanup', 'global', [
            'events_days' => $eventsDays, 'rate_minutes' => $rateMinutes,
            'devices_days' => $devicesDays, 'geo_days' => $geoDays, 'removed' => $out,
        ]);
        self::json(200, [
            'ok' => true,
            'removed' => $out,
            'params' => [
                'events_days' => $eventsDays, 'rate_minutes' => $rateMinutes,
                'devices_days' => $devicesDays, 'geo_days' => $geoDays,
            ],
        ]);
    }

    /** 过期设备清理：排除被白名单（含网段）覆盖的 IP。 */
    private static function _cleanupDevices(\PDO $pdo, int $days): int
    {
        $cut = date('Y-m-d H:i:s', time() - $days * 86400);
        $stmt = $pdo->prepare('SELECT id, ip FROM devices WHERE last_seen < ? LIMIT 20000');
        $stmt->execute([$cut]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) return 0;

        $patterns = [];
        foreach ($pdo->query('SELECT ip FROM whitelist')->fetchAll(\PDO::FETCH_COLUMN) as $w) {
            $w = trim((string)$w);
            if ($w !== '' && Net::isValidPattern($w)) $patterns[] = $w;
        }

        $ids = [];
        foreach ($rows as $row) {
            $ip = Net::normalize((string)$row['ip']);
            if ($patterns && self::_matchesAny($ip, $patterns)) continue;
            $ids[] = (int)$row['id'];
        }
        if (!$ids) return 0;

        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("DELETE FROM devices WHERE id IN ($marks)");
            $stmt->execute($chunk);
            $deleted += $stmt->rowCount();
        }
        return $deleted;
    }

    // ══════════════════════════════════════════════════════════════
    //  策略读写
    // ══════════════════════════════════════════════════════════════

    /** GET /api/security/settings */
    public static function settings(): void
    {
        Auth::guard();
        self::json(200, [
            'ok'      => true,
            'values'  => self::_settingsValues(),
            'limits'  => self::_limitsSnapshot(),
            'keys'    => self::SETTING_KEYS,
            'groups'  => self::LIMIT_GROUPS,
        ]);
    }

    /** POST /api/security/settings */
    public static function saveSettings(): void
    {
        Auth::guard();
        $in = self::_input();
        $payload = isset($in['values']) && is_array($in['values']) ? $in['values'] : $in;

        $allowed = array_flip(array_merge(self::SETTING_KEYS, ['trusted_proxies']));
        $pending = [];
        $errors  = [];

        foreach ($payload as $key => $raw) {
            if (!isset($allowed[$key])) continue;

            if ($key === 'trusted_proxies') {
                // Settings::normalize 的 list 校验器是给扩展名写的（[a-z0-9]{1,16}），
                // 直接走会把 IP 判成非法，所以这里用 Net 自己校验。
                $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw);
                $clean = [];
                foreach ($items ?: [] as $item) {
                    $item = Net::normalize((string)$item);
                    if ($item === '') continue;
                    if (!Net::isValidPattern($item)) {
                        $errors[] = "trusted_proxies 中的 $item 不是合法 IP 或网段";
                        continue;
                    }
                    $clean[] = $item;
                }
                $pending[$key] = implode(',', array_values(array_unique($clean)));
                continue;
            }

            $res = Settings::normalize($key, $raw);
            if (!$res['ok']) {
                $errors[] = $res['error'] ?? "$key 非法";
                continue;
            }
            $pending[$key] = (string)$res['value'];
        }

        if ($errors) {
            self::json(400, ['error' => implode('；', $errors), 'errors' => $errors]);
            return;
        }
        if (!$pending) {
            self::json(400, ['error' => '没有可保存的策略项']);
            return;
        }

        try {
            foreach ($pending as $key => $value) Settings::set($key, $value);
            Settings::flush();
        } catch (\Throwable $e) {
            self::json(500, ['error' => '保存失败']);
            return;
        }

        // 关掉自动上锁时立即生效；打开时清掉 guard_off，让守护重新接管。
        if (array_key_exists('attack_guard', $pending)) {
            if ($pending['attack_guard'] === '0') {
                Database::setSetting('attack_mode', '');
            } else {
                if (file_exists(self::guardOffFile())) @unlink(self::guardOffFile());
            }
        }

        Database::audit('security_settings', 'global', $pending);

        self::json(200, [
            'ok'     => true,
            'saved'  => array_keys($pending),
            'values' => self::_settingsValues(),
            'limits' => self::_limitsSnapshot(),
        ]);
    }

    /** @return array<string,string> */
    private static function _settingsValues(): array
    {
        $out = [];
        foreach (self::SETTING_KEYS as $key) $out[$key] = Settings::get($key);
        $out['trusted_proxies'] = implode(',', self::_trustedProxies());
        $out['attack_mode'] = Database::getSetting('attack_mode', '');
        return $out;
    }

    /** @return array<string,array{max:int,window:int,block:int}> */
    private static function _limitsSnapshot(): array
    {
        $out = [];
        foreach (self::LIMIT_GROUPS as $g) $out[$g] = Settings::limit($g);
        return $out;
    }

    // ══════════════════════════════════════════════════════════════
    //  仪表盘数据
    // ══════════════════════════════════════════════════════════════

    /** GET /api/security/stats */
    public static function stats(): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $now = time();

        $todayStart = date('Y-m-d 00:00:00');
        $weekStart  = date('Y-m-d 00:00:00', strtotime('-7 days'));
        $monthStart = date('Y-m-d 00:00:00', strtotime('-30 days'));

        $todayDownloads   = self::_count($pdo, 'SELECT COUNT(*) FROM downloads WHERE created_at>=?', [$todayStart]);
        $todayCrawlers    = self::_count($pdo, 'SELECT COUNT(*) FROM downloads WHERE created_at>=? AND is_crawler=1', [$todayStart]);
        $todayBlocked     = self::_count($pdo, "SELECT COUNT(*) FROM security_events WHERE created_at>=? AND event_type='rate_block'", [$todayStart]);
        $todayFailedLogin = self::_count($pdo, "SELECT COUNT(*) FROM security_events WHERE created_at>=? AND event_type='failed_login'", [$todayStart]);
        $toolUaToday      = self::_count($pdo, "SELECT COUNT(*) FROM security_events WHERE created_at>=? AND event_type='tool_ua'", [$todayStart]);
        $weekDownloads    = self::_count($pdo, 'SELECT COUNT(*) FROM downloads WHERE created_at>=?', [$weekStart]);
        $monthDownloads   = self::_count($pdo, 'SELECT COUNT(*) FROM downloads WHERE created_at>=?', [$monthStart]);

        $bannedCount = self::_count($pdo, 'SELECT COUNT(*) FROM banned_ips WHERE expires_at IS NULL OR expires_at>NOW()');
        $expiredBanned = self::_count($pdo, 'SELECT COUNT(*) FROM banned_ips WHERE expires_at IS NOT NULL AND expires_at<=NOW()');
        $whitelistCount = self::_count($pdo, 'SELECT COUNT(*) FROM whitelist WHERE expires_at IS NULL OR expires_at>NOW()');

        $bannedList = [];
        try {
            $bannedList = $pdo->query(
                'SELECT ip, reason, banned_at, expires_at FROM banned_ips
                 WHERE expires_at IS NULL OR expires_at>NOW()
                 ORDER BY banned_at DESC LIMIT 50'
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}
        foreach ($bannedList as &$b) {
            $b['kind'] = Net::isValidPattern((string)$b['ip']) ? Net::describe((string)$b['ip']) : '非法条目';
            $b['permanent'] = $b['expires_at'] === null;
        }
        unset($b);

        $rateBlocked = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT `key`, attempts, blocked_until FROM rate_limits
                 WHERE blocked_until>? ORDER BY blocked_until DESC LIMIT 30"
            );
            $stmt->execute([$now]);
            $rateBlocked = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}
        foreach ($rateBlocked as &$r) {
            $r['ip'] = preg_replace('/^[a-z]+:/', '', (string)$r['key']);
            $r['left'] = max(0, (int)$r['blocked_until'] - $now);
            $r['attempts'] = (int)$r['attempts'];
            $r['blocked_until'] = (int)$r['blocked_until'];
        }
        unset($r);

        $topIps = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT ip, COUNT(*) AS cnt,
                    MAX(CASE WHEN event_type='rate_block' THEN 1 ELSE 0 END) AS has_block,
                    MAX(CASE WHEN event_type='failed_login' THEN 1 ELSE 0 END) AS has_login,
                    MAX(CASE WHEN event_type='tool_ua' THEN 1 ELSE 0 END) AS has_tool
                 FROM security_events WHERE created_at>=?
                 GROUP BY ip ORDER BY cnt DESC LIMIT 10"
            );
            $stmt->execute([$monthStart]);
            $topIps = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}

        $events = [];
        try {
            $events = $pdo->query(
                'SELECT id, event_type, ip, details, created_at FROM security_events
                 ORDER BY id DESC LIMIT 30'
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {}

        // 攻击等级：阈值来自 Settings，窗口固定 60 秒（与 Router 上锁口径一致）。
        $threshold = max(1, Settings::getInt('attack_lock_threshold', 20));
        $recentBlocks = self::_recentBlocks(60);
        $attackScore = 0;
        $attackStatus = 'normal';
        $attackLabel = '正常';
        if ($recentBlocks >= $threshold) {
            $attackScore = 100; $attackStatus = 'under_attack'; $attackLabel = '被攻击中';
        } elseif ($recentBlocks > 0) {
            $attackScore = $recentBlocks >= max(1, (int)floor($threshold / 2)) ? 60 : 30;
            $attackStatus = 'defending'; $attackLabel = '防御中';
        }

        // 有人看页面时再补一次评估（热路径上 logEvent 已经在做）。
        try { self::autoToggleBlock($attackStatus); } catch (\Throwable $e) {}

        $guardOff = file_exists(self::guardOffFile());
        $locked = file_exists(self::lockFile()) && !$guardOff;

        self::json(200, [
            'todayDownloads'   => $todayDownloads,
            'todayCrawlers'    => $todayCrawlers,
            'todayBlocked'     => $todayBlocked,
            'todayFailedLogin' => $todayFailedLogin,
            'toolUaToday'      => $toolUaToday,
            'weekDownloads'    => $weekDownloads,
            'monthDownloads'   => $monthDownloads,
            'bannedCount'      => $bannedCount,
            'expiredBanned'    => $expiredBanned,
            'bannedList'       => $bannedList,
            'whitelistCount'   => $whitelistCount,
            'rateBlocked'      => $rateBlocked,
            'topIps'           => $topIps,
            'events'           => $events,
            'attackScore'      => $attackScore,
            'attackStatus'     => $attackStatus,
            'attackLabel'      => $attackLabel,
            'attackThreshold'  => $threshold,
            'recentBlocks'     => $recentBlocks,
            'locked'           => $locked,
            'lockedSince'      => $locked ? self::_lockSince() : null,
            'attackGuard'      => Settings::getBool('attack_guard', true),
            'guardOff'         => $guardOff,
        ]);
    }

    private static function _lockSince(): ?string
    {
        $f = self::lockFile();
        if (!file_exists($f)) return null;
        $raw = trim((string)@file_get_contents($f));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw)) return $raw;
        $m = @filemtime($f);
        return $m ? date('Y-m-d H:i:s', $m) : null;
    }

    /** GET /api/rate-status — 公开，给 429 页面用 */
    public static function rateStatus(): void
    {
        try {
            $ip = self::getClientIp();
            $now = time();
            $stmt = Database::pdo()->prepare(
                'SELECT `key`, blocked_until FROM rate_limits
                 WHERE `key` IN (?,?,?,?) AND blocked_until>? ORDER BY blocked_until DESC LIMIT 1'
            );
            $stmt->execute(['access:' . $ip, 'real:' . $ip, 'dl:' . $ip, 'check:' . $ip, $now]);
            $r = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($r) {
                self::json(429, ['blocked' => true, 'wait' => (int)$r['blocked_until'] - $now]);
                return;
            }
        } catch (\Throwable $e) {}
        self::json(200, ['blocked' => false]);
    }

    /**
     * UA 是否像命令行工具 / 无头浏览器。
     * 只按片段匹配，空 UA 不判定（部分隐私浏览器会剥离 UA）。
     */
    public static function isToolUa(): bool
    {
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($ua === '') return false;
        $low = strtolower($ua);
        foreach (self::TOOL_UA_PATTERNS as $needle) {
            if (strpos($low, $needle) !== false) return true;
        }
        return false;
    }

    // ══════════════════════════════════════════════════════════════
    //  小工具
    // ══════════════════════════════════════════════════════════════

    private static function _count(\PDO $pdo, string $sql, array $args = []): int
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            return (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** @return array<string,mixed> */
    private static function _input(): array
    {
        $in = $_POST ?: [];
        $r  = \UpdateHub\Request::json();
        if (!$r['ok']) {
            self::json(400, ['error' => (string)$r['error']]);
            exit; // 已输出响应，终止，避免调用方再输出一次
        }
        if (!$r['empty']) $in = array_merge($in, $r['data']);
        return $in;
    }

    private static function _bool($v): bool
    {
        if (is_bool($v)) return $v;
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true);
    }

    private static function _clampInt($v, int $min, int $max, int $default): int
    {
        if (!is_numeric($v)) return $default;
        $n = (int)$v;
        if ($n < $min) $n = $min;
        if ($n > $max) $n = $max;
        return $n;
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

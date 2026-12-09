<?php
namespace UpdateHub;

/**
 * External API key management.
 *
 * Keys are shown exactly once at creation time; only a SHA-256 hash is stored.
 * Each key carries a scope list and an optional expiry, so a key handed to a
 * build server can be limited to "read" while a release bot gets "write".
 */
class ApiKey
{
    /** All scopes the system understands. */
    public const SCOPES = [
        'read'    => '读取项目 / 版本 / 日志',
        'write'   => '创建项目 / 推送版本 / 修改状态',
        'upload'  => '上传版本文件',
        'delete'  => '删除项目 / 版本',
        'manage'  => '管理白名单与限流',
    ];

    public const PREFIX_LIVE = 'uh_live_';
    public const PREFIX_TEST = 'uh_test_';

    /** Resolved caller, attached to the request after authentication. */
    private static ?array $current = null;

    /** True when the raw key arrived via ?api_key= instead of a header. */
    private static bool $fromQuery = false;

    /** Why the last resolve() rejected the caller (null = success or no key). */
    private static ?string $lastError = null;

    /** Cooldown seconds when lastError === 'rate_limited'. */
    private static int $lastWait = 0;

    // ── creation ───────────────────────────────────────────────────

    /**
     * @return array{ok:bool,id?:int,key?:string,error?:string}
     */
    public static function create(string $name, array $scopes, int $expiresDays = 0, bool $testMode = false, string $note = '', string $allowedIps = ''): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 64) {
            return ['ok' => false, 'error' => '名称必填，最长 64 字符'];
        }
        $scopes = self::cleanScopes($scopes);
        if (!$scopes) {
            return ['ok' => false, 'error' => '至少选择一个权限范围'];
        }

        // IP 允许列表：格式非法直接拒绝，避免存进去却永远匹配不上
        $allowedIps = trim($allowedIps);
        if ($allowedIps !== '') {
            foreach (preg_split('/[\s,]+/', $allowedIps) ?: [] as $pat) {
                $pat = trim($pat);
                if ($pat === '') continue;
                if (!Net::isValidPattern($pat)) {
                    return ['ok' => false, 'error' => '来源 IP 格式不合法：' . $pat];
                }
            }
        }

        $prefix = $testMode ? self::PREFIX_TEST : self::PREFIX_LIVE;
        $secret = $prefix . bin2hex(random_bytes(24)); // 48 hex chars of entropy
        $hash   = hash('sha256', $secret);
        $hint   = substr($secret, 0, 12) . '…' . substr($secret, -4);

        $expiresAt = null;
        if ($expiresDays > 0) {
            $expiresAt = date('Y-m-d H:i:s', time() + $expiresDays * 86400);
        }

        try {
            Database::pdo()->prepare(
                'INSERT INTO api_keys(name, key_hash, key_hint, scopes, note, is_test, expires_at, allowed_ips)
                 VALUES(?,?,?,?,?,?,?,?)'
            )->execute([
                $name, $hash, $hint, implode(',', $scopes), $note,
                $testMode ? 1 : 0, $expiresAt, $allowedIps,
            ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => '写入失败'];
        }

        return ['ok' => true, 'id' => (int)Database::pdo()->lastInsertId(), 'key' => $secret];
    }

    /** @return string[] */
    public static function cleanScopes(array $raw): array
    {
        $allowed = array_keys(self::SCOPES);
        $out = [];
        foreach ($raw as $s) {
            $s = strtolower(trim((string)$s));
            if (in_array($s, $allowed, true)) $out[] = $s;
        }
        return array_values(array_unique($out));
    }

    // ── authentication ─────────────────────────────────────────────

    /**
     * Authenticate the incoming request. Accepts either
     *   Authorization: Bearer uh_live_xxx
     *   X-Api-Key: uh_live_xxx
     *   ?api_key=uh_live_xxx
     */
    /**
     * Resolve + authenticate the incoming API key.
     *
     * Hardening applied here (each guards a real failure mode):
     *  1. Constant-time hash comparison via hash_equals — the DB lookup is by
     *     hash so it cannot be compared in PHP, but we re-verify before trusting
     *     the row (defends a tampered/partial index result).
     *  2. Query-string keys are rejected for anything but an explicit debug flag:
     *     `?api_key=` ends up in access logs, Referer headers and browser history.
     *  3. Per-key burst rate limit, so one leaked key cannot be used as a free
     *     unlimited quota. Uses the shared RateLimiter table.
     *  4. Optional IP pinning: if a key has allowed_ips set, the caller must
     *     match it.
     *  5. Expiry is evaluated against the DB clock, not the PHP clock, so a
     *     skewed host cannot extend a key.
     */
    public static function resolve(): ?array
    {
        if (self::$current !== null) return self::$current;

        $raw = self::extractRawKey();
        if ($raw === null) return null;

        // 2) Reject query-string keys unless the admin explicitly enabled it.
        if (self::$fromQuery && !Settings::getBool('api_allow_query_key', false)) {
            self::noteFailure('query_key_rejected');
            return null;
        }

        // Cheap shape check before touching the DB — nothing but our prefixes.
        if (!preg_match('/^uh_(live|test)_[0-9a-f]{16,64}$/', $raw)) {
            self::noteFailure('malformed_key', self::fingerprint($raw));
            return null;
        }

        $hash = hash('sha256', $raw);
        try {
            $stmt = Database::pdo()->prepare('SELECT * FROM api_keys WHERE key_hash=? LIMIT 1');
            $stmt->execute([$hash]);
            $row = $stmt->fetch();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) {
            self::noteFailure('unknown_key', self::fingerprint($raw));
            return null;
        }

        // 1) Constant-time confirmation of the stored hash.
        if (!hash_equals((string)$row['key_hash'], $hash)) {
            self::noteFailure('hash_mismatch', self::fingerprint($raw));
            return null;
        }

        if ((int)$row['is_revoked'] === 1) {
            self::noteFailure('revoked_key', self::fingerprint($raw));
            return null;
        }

        // 5) Expiry judged against the DB clock.
        if (!empty($row['expires_at'])) {
            try {
                $exp = Database::pdo()->prepare('SELECT ? < NOW() AS is_expired');
                $exp->execute([$row['expires_at']]);
                if ((int)$exp->fetchColumn() === 1) {
                    self::noteFailure('expired_key', self::fingerprint($raw));
                    return null;
                }
            } catch (\Throwable $e) {
                if (strtotime($row['expires_at']) < time()) {
                    self::noteFailure('expired_key', self::fingerprint($raw));
                    return null;
                }
            }
        }

        // 4) Optional IP allow-list per key.
        $ip = self::clientIp();
        if (!empty($row['allowed_ips'])) {
            $patterns = preg_split('/[\s,]+/', (string)$row['allowed_ips']) ?: [];
            if (!Net::matchesAny($ip, $patterns)) {
                self::noteFailure('ip_not_allowed', self::fingerprint($raw), $ip);
                return null;
            }
        }

        // 3) Burst limit per key (independent from the site-wide access limiter).
        $burstMax    = max(1, Settings::getInt('api_rate_max', 120));
        $burstWindow = max(1, Settings::getInt('api_rate_window', 60));
        $burstBlock  = max(1, Settings::getInt('api_rate_block', 60));
        if ($burstMax > 0) {
            $lim = RateLimiter::check('apikey:' . $row['id'], $burstMax, $burstWindow, $burstBlock);
            if (!$lim['ok']) {
                self::noteFailure('rate_limited', self::fingerprint($raw), $ip);
                self::$lastError = 'rate_limited';
                self::$lastWait  = (int)($lim['wait'] ?? 60);
                return null;
            }
        }

        $row['scope_list'] = $row['scopes'] === '' ? [] : explode(',', $row['scopes']);
        self::$current = $row;

        try {
            Database::pdo()->prepare(
                'UPDATE api_keys SET last_used_at=NOW(), last_used_ip=?, use_count=use_count+1 WHERE id=?'
            )->execute([$ip, $row['id']]);
        } catch (\Throwable $e) {}

        return self::$current;
    }

    /** Last rejection reason, so controllers can return a useful hint. */
    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    public static function lastWait(): int
    {
        return self::$lastWait;
    }

    /** Pull the raw key out of headers only (query string flagged separately). */
    private static function extractRawKey(): ?string
    {
        self::$fromQuery = false;

        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($auth === '' && function_exists('apache_request_headers')) {
            foreach ((array)apache_request_headers() as $k => $v) {
                if (strcasecmp((string)$k, 'Authorization') === 0) { $auth = (string)$v; break; }
            }
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', trim((string)$auth), $m)) {
            return trim($m[1]);
        }
        $hk = $_SERVER['HTTP_X_API_KEY'] ?? '';
        if ($hk !== '') return trim((string)$hk);

        // Query/body fallback — accepted only when the admin opts in.
        $q = $_GET['api_key'] ?? $_POST['api_key'] ?? '';
        if ($q !== '') {
            self::$fromQuery = true;
            return trim((string)$q);
        }
        return null;
    }

    /** Short non-reversible label for logs (never the key itself). */
    private static function fingerprint(string $raw): string
    {
        return 'fp:' . substr(hash('sha256', $raw), 0, 12);
    }

    private static function noteFailure(string $reason, string $fp = '', string $ip = ''): void
    {
        self::$lastError = $reason;
        try {
            Controller\SecurityController::logEvent('api_auth_fail', $ip !== '' ? $ip : self::clientIp(), [
                'reason' => $reason,
                'fp'     => $fp,
                'path'   => mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 200),
            ]);
        } catch (\Throwable $e) {}
    }

    private static function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
    public static function current(): ?array
    {
        return self::$current;
    }

    public static function hasScope(string $scope): bool
    {
        $k = self::$current;
        if (!$k) return false;
        return in_array($scope, $k['scope_list'], true);
    }

    /** List keys without leaking secrets. */
    public static function all(): array
    {
        try {
            $rows = Database::pdo()->query(
                'SELECT id,name,key_hint,scopes,note,is_test,is_revoked,expires_at,allowed_ips,
                        last_used_at,last_used_ip,use_count,created_at
                 FROM api_keys ORDER BY created_at DESC LIMIT 200'
            )->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }
        foreach ($rows as &$r) {
            $r['scope_list'] = $r['scopes'] === '' ? [] : explode(',', $r['scopes']);
            $r['expired'] = !empty($r['expires_at']) && strtotime($r['expires_at']) < time();
        }
        return $rows;
    }

    public static function revoke(int $id): bool
    {
        try {
            Database::pdo()->prepare('UPDATE api_keys SET is_revoked=1 WHERE id=?')->execute([$id]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function restore(int $id): bool
    {
        try {
            Database::pdo()->prepare('UPDATE api_keys SET is_revoked=0 WHERE id=?')->execute([$id]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function destroy(int $id): bool
    {
        try {
            Database::pdo()->prepare('DELETE FROM api_keys WHERE id=?')->execute([$id]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Request log for the API console. */
    public static function recentLogs(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        try {
            return Database::pdo()->query(
                "SELECT * FROM api_logs ORDER BY id DESC LIMIT $limit"
            )->fetchAll();
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function log(?int $keyId, string $method, string $path, int $status, int $ms, string $ip, string $ua = ''): void
    {
        try {
            Database::pdo()->prepare(
                'INSERT INTO api_logs(key_id,method,path,status,ms,ip,ua) VALUES(?,?,?,?,?,?,?)'
            )->execute([$keyId, $method, mb_substr($path, 0, 255), $status, $ms, $ip, mb_substr($ua, 0, 255)]);
        } catch (\Throwable $e) {}
    }
}

<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;
use UpdateHub\Net;

/**
 * 白名单：分级 + 网段 + 过期 + 命中统计。
 *
 * 等级语义（grant ⊇ need 才算命中）：
 *   login  ── 只免登录限流
 *   rate   ── 免限流、免自动封禁，也覆盖 login
 *   full   ── 全免（任何 need 都满足）
 *
 * Router 调用 isWhitelisted($ip, 'rate') 决定是否跳过限流与封禁；
 * DownloadController 调用 isWhitelisted($ip)（默认 'rate'）。
 */
class WhitelistController
{
    public const LEVELS = ['full', 'rate', 'login'];

    /** need => 能覆盖它的等级集合 */
    private const NEED_MATRIX = [
        'full'  => ['full'],
        'rate'  => ['full', 'rate'],
        'login' => ['full', 'rate', 'login'],
    ];

    private const CACHE_TTL = 60;

    /**
     * 判定缓存：键必须是 (ip, need) 复合。
     * 只用 ip 做键会串味——同一请求里 Router 先问 'rate'（true），
     * 后面若有人问 'full' 就会直接读到 true，把「仅免限流」误判成「全免」。
     * ip => [need => ['t'=>int,'hit'=>bool]]
     */
    private static array $cache = [];
    /** 白名单全表快照（进程内） */
    private static ?array $rows = null;
    private static int $rowsAt = 0;

    // ══════════════════════════════════════════════════════════════
    //  判定
    // ══════════════════════════════════════════════════════════════

    /**
     * 该 IP 是否命中白名单。
     * @param string $need full | rate | login
     */
    public static function isWhitelisted(string $ip, string $need = 'rate'): bool
    {
        $ip = Net::normalize($ip);
        if ($ip === '' || !Net::isValidIp($ip)) return false;

        $need = strtolower(trim($need));
        if (!isset(self::NEED_MATRIX[$need])) $need = 'rate';
        $granted = self::NEED_MATRIX[$need];

        $now = time();
        if (isset(self::$cache[$ip][$need]) && $now - self::$cache[$ip][$need]['t'] < self::CACHE_TTL) {
            return self::$cache[$ip][$need]['hit'];
        }

        $rows = self::_rows();
        $hit = null;
        foreach ($rows as $row) {
            $pattern = trim((string)($row['ip'] ?? ''));
            if ($pattern === '') continue;
            if (!in_array((string)$row['level'], $granted, true)) continue;
            if (!self::_matchRow($ip, $pattern)) continue;
            $hit = $row;
            break;
        }

        $ok = $hit !== null;
        self::$cache[$ip][$need] = ['t' => $now, 'hit' => $ok];
        if ($ok) self::_touchHit($hit);
        return $ok;
    }

    /** 行级匹配：单 IP 精确比对，网段走 Net::matches。 */
    private static function _matchRow(string $ip, string $pattern): bool
    {
        if (!Net::isValidPattern($pattern)) {
            // 历史脏数据：退化成原字符串比较，不让整表判定崩掉。
            return Net::normalize($pattern) === $ip;
        }
        return self::_match($ip, $pattern);
    }

    /** 大小写无关的 Net::matches（IPv6 十六进制大小写不该影响判定）。 */
    private static function _match(string $ip, string $pattern): bool
    {
        $ip = Net::normalize($ip);
        $pattern = trim($pattern);
        if (strpos($ip, ':') !== false) $ip = strtolower($ip);
        if (strpos($pattern, ':') !== false) $pattern = strtolower($pattern);
        if (!Net::isValidPattern($pattern)) return false;
        return Net::matches($ip, $pattern);
    }

    /** 命中计数：单条 UPDATE，5 秒内不重复写，写失败绝不影响判定。 */
    private static function _touchHit(array $row): void
    {
        $id = (int)($row['id'] ?? 0);
        if ($id <= 0) return;
        try {
            @Database::pdo()->prepare(
                'UPDATE whitelist SET hits=hits+1, last_hit_at=NOW()
                 WHERE id=? AND (last_hit_at IS NULL OR last_hit_at < DATE_SUB(NOW(), INTERVAL 5 SECOND))'
            )->execute([$id]);
        } catch (\Throwable $e) {
            return;
        }
    }

    /** @return array[] 未过期白名单行（进程内缓存 60 秒） */
    private static function _rows(): array
    {
        $now = time();
        if (self::$rows !== null && $now - self::$rowsAt < self::CACHE_TTL) return self::$rows;

        try {
            $rows = Database::pdo()->query(
                "SELECT id, ip, level, expires_at FROM whitelist
                 WHERE expires_at IS NULL OR expires_at>NOW()"
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $rows = [];
        }
        self::$rows = $rows ?: [];
        self::$rowsAt = $now;
        return self::$rows;
    }

    private static function _flushCache(): void
    {
        self::$cache = [];
        self::$rows = null;
        self::$rowsAt = 0;
    }

    /** 供 SecurityController 在封禁时连带清理白名单后失效缓存。 */
    public static function flushCache(): void
    {
        self::_flushCache();
    }

    // ══════════════════════════════════════════════════════════════
    //  列表
    // ══════════════════════════════════════════════════════════════

    /** GET /api/whitelist */
    public static function list(): void
    {
        Auth::guard();
        $q = trim((string)($_GET['q'] ?? ''));
        $pdo = Database::pdo();

        $sql = "SELECT w.id, w.device_id, w.ip, w.client_id, w.label, w.reason, w.level,
                       w.created_at, w.created_by, w.expires_at, w.hits, w.last_hit_at,
                       d.os, d.browser, d.ua, d.last_seen, d.count
                FROM whitelist w
                LEFT JOIN devices d ON w.device_id=d.id";
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE w.ip LIKE ? OR w.label LIKE ? OR w.reason LIKE ? OR w.client_id LIKE ?';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like, $like];
        }
        $sql .= ' ORDER BY w.created_at DESC, w.id DESC LIMIT 500';

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '读取白名单失败']);
            return;
        }

        $now = time();
        foreach ($rows as &$r) {
            $r['id']       = (int)$r['id'];
            $r['device_id']= $r['device_id'] === null ? null : (int)$r['device_id'];
            $r['hits']     = (int)$r['hits'];
            $r['count']    = $r['count'] === null ? null : (int)$r['count'];
            $r['level']    = self::_normLevel((string)($r['level'] ?? 'full'));
            $r['ip_kind']  = Net::isValidPattern((string)$r['ip']) ? Net::describe((string)$r['ip']) : '非法条目';
            $r['is_expired'] = $r['expires_at'] !== null && strtotime((string)$r['expires_at']) < $now;
        }
        unset($r);

        self::json(200, $rows);
    }

    /** GET /api/devices */
    public static function devices(): void
    {
        Auth::guard();
        $q = trim((string)($_GET['q'] ?? ''));
        $filter = ($_GET['filter'] ?? 'normal') === 'all' ? 'all' : 'normal';
        $limit = (int)($_GET['limit'] ?? 200);
        if ($limit < 1 || $limit > 1000) $limit = 200;

        $pdo = Database::pdo();
        // 只取最近的一段原始行，聚合与过滤都在 PHP 里做：
        // 原来那条「GROUP BY + NOT EXISTS 子查询」在 devices 上无法走索引。
        $sql = 'SELECT id, ip, client_id, ua, os, browser, label, count, first_seen, last_seen
                FROM devices';
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE ip LIKE ? OR client_id LIKE ? OR os LIKE ? OR browser LIKE ? OR label LIKE ?';
            $like = '%' . $q . '%';
            $args = [$like, $like, $like, $like, $like];
        }
        $sql .= ' ORDER BY last_seen DESC, id DESC LIMIT 800';

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($args);
            $raw = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '读取设备列表失败']);
            return;
        }

        // 按 IP 聚合（原 SQL 的 GROUP BY d.ip 等价物）
        $agg = [];
        foreach ($raw as $row) {
            $ip = Net::normalize((string)$row['ip']);
            if ($ip === '') continue;
            if (!isset($agg[$ip])) {
                $agg[$ip] = [
                    'ip' => $ip, 'client_ids' => [], 'os' => '', 'browser' => '',
                    'ua' => '', 'label' => '', 'count' => 0,
                    'first_seen' => (string)$row['first_seen'], 'last_seen' => (string)$row['last_seen'],
                ];
            }
            $a = &$agg[$ip];
            $cid = (string)($row['client_id'] ?? '');
            if ($cid !== '' && !in_array($cid, $a['client_ids'], true)) $a['client_ids'][] = $cid;
            foreach (['os', 'browser', 'label'] as $f) {
                if ($a[$f] === '' && (string)($row[$f] ?? '') !== '') $a[$f] = (string)$row[$f];
            }
            if ((string)($row['ua'] ?? '') !== '') $a['ua'] = (string)$row['ua'];
            $a['count'] += (int)$row['count'];
            if ((string)$row['last_seen'] > $a['last_seen']) $a['last_seen'] = (string)$row['last_seen'];
            if ($a['first_seen'] === '' || (string)$row['first_seen'] < $a['first_seen']) {
                $a['first_seen'] = (string)$row['first_seen'];
            }
            unset($a);
        }

        $wlRows = self::_rows();
        $blocked = self::_blockedIpSet($pdo);

        $out = [];
        foreach ($agg as $ip => $a) {
            $a['client_ids'] = implode(',', $a['client_ids']);
            $a['wid'] = null;
            $a['wlevel'] = null;
            $a['wexpires_at'] = null;
            $a['wip'] = null;
            foreach ($wlRows as $w) {
                if (!self::_matchRow($ip, trim((string)($w['ip'] ?? '')))) continue;
                $a['wid'] = (int)$w['id'];
                $a['wlevel'] = self::_normLevel((string)$w['level']);
                $a['wexpires_at'] = $w['expires_at'];
                $a['wip'] = $w['ip'];
                break;
            }
            $a['is_blocked'] = isset($blocked[$ip]);

            if ($filter === 'normal') {
                if ($a['wid'] !== null) continue;
                if ($a['is_blocked']) continue;
                if (self::_isUnknown($a['os']) || self::_isUnknown($a['browser'])) continue;
            }
            $out[] = $a;
            if (count($out) >= $limit) break;
        }

        self::json(200, $out);
    }

    private static function _isUnknown(string $v): bool
    {
        $v = trim($v);
        return $v === '' || $v === '-' || strcasecmp($v, 'unknown') === 0;
    }

    /** @return array<string,bool> 当前被限流的 IP 集合 */
    private static function _blockedIpSet(\PDO $pdo): array
    {
        $set = [];
        try {
            $stmt = $pdo->prepare('SELECT `key` FROM rate_limits WHERE blocked_until>?');
            $stmt->execute([time()]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $key) {
                $parts = explode(':', (string)$key, 2);
                if (count($parts) === 2) $set[Net::normalize($parts[1])] = true;
            }
        } catch (\Throwable $e) {}
        return $set;
    }

    // ══════════════════════════════════════════════════════════════
    //  增删改
    // ══════════════════════════════════════════════════════════════

    /** POST /api/whitelist/add  {ip|device_id, level, expires_days, label, reason} */
    public static function add(): void
    {
        Auth::guard();
        $in = self::_input();
        $deviceId = (int)($in['device_id'] ?? 0);
        $ip = Net::normalize((string)($in['ip'] ?? ''));
        $level = self::_normLevel((string)($in['level'] ?? 'full'));
        $days = self::_days($in['expires_days'] ?? 0);
        $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 120, 'UTF-8');
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 200, 'UTF-8');
        $clientId = null;

        $pdo = Database::pdo();

        if ($deviceId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM devices WHERE id=?');
            $stmt->execute([$deviceId]);
            $d = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$d) { self::json(404, ['error' => '设备不存在']); return; }
            if ($ip === '') $ip = Net::normalize((string)$d['ip']);
            $clientId = $d['client_id'] ?? null;
            if ($label === '') {
                $label = trim((string)($d['label'] ?? ''));
                if ($label === '') $label = trim(((string)($d['os'] ?? '')) . ' ' . ((string)($d['browser'] ?? '')));
            }
        }

        if ($ip === '') { self::json(400, ['error' => 'ip 或 device_id 必填']); return; }
        if (!Net::isValidPattern($ip)) {
            self::json(400, ['error' => 'IP 格式非法（支持 1.2.3.4 或 10.0.0.0/8）']);
            return;
        }

        $exists = $pdo->prepare('SELECT id, level, expires_at FROM whitelist WHERE ip=? LIMIT 1');
        $exists->execute([$ip]);
        $row = $exists->fetch(\PDO::FETCH_ASSOC);
        if ($row) {
            self::json(409, [
                'error' => '该 IP / 网段已在白名单中（等级：' . self::_levelLabel((string)$row['level']) . '）',
                'existing' => [
                    'id' => (int)$row['id'],
                    'level' => self::_normLevel((string)$row['level']),
                    'expires_at' => $row['expires_at'],
                ],
            ]);
            return;
        }

        $expiresAt = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
        try {
            $pdo->prepare(
                'INSERT INTO whitelist(device_id, ip, client_id, label, reason, level, expires_at, created_by)
                 VALUES(?,?,?,?,?,?,?,?)'
            )->execute([
                $deviceId > 0 ? $deviceId : null, $ip, $clientId, $label, $reason,
                $level, $expiresAt, Auth::username(),
            ]);
            $id = (int)$pdo->lastInsertId();
        } catch (\PDOException $e) {
            if ((string)$e->getCode() === '23000') {
                self::json(409, ['error' => '该 IP / 网段已在白名单中']);
                return;
            }
            self::json(500, ['error' => '写入白名单失败']);
            return;
        } catch (\Throwable $e) {
            self::json(500, ['error' => '写入白名单失败']);
            return;
        }

        self::_flushCache();
        Database::audit('whitelist_add', $ip, [
            'id' => $id, 'level' => $level, 'expires_days' => $days,
            'expires_at' => $expiresAt, 'device_id' => $deviceId ?: null, 'label' => $label,
        ]);

        self::json(200, [
            'ok' => true, 'id' => $id, 'ip' => $ip, 'level' => $level,
            'expires_at' => $expiresAt, 'ip_kind' => Net::describe($ip),
        ]);
    }

    /** POST /api/whitelist/update  {id, level?, label?, reason?, expires_days?} */
    public static function update(): void
    {
        Auth::guard();
        $in = self::_input();
        $id = (int)($in['id'] ?? 0);
        if ($id <= 0) { self::json(400, ['error' => 'id 必填']); return; }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM whitelist WHERE id=?');
        $stmt->execute([$id]);
        $cur = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$cur) { self::json(404, ['error' => '白名单条目不存在']); return; }

        $sets = [];
        $args = [];
        $changed = [];

        if (array_key_exists('level', $in)) {
            $level = self::_normLevel((string)$in['level']);
            $sets[] = '`level`=?';
            $args[] = $level;
            $changed['level'] = ['from' => $cur['level'], 'to' => $level];
        }
        if (array_key_exists('label', $in)) {
            $label = mb_substr(trim((string)$in['label']), 0, 120, 'UTF-8');
            $sets[] = '`label`=?';
            $args[] = $label;
            $changed['label'] = $label;
        }
        if (array_key_exists('reason', $in)) {
            $reason = mb_substr(trim((string)$in['reason']), 0, 200, 'UTF-8');
            $sets[] = '`reason`=?';
            $args[] = $reason;
            $changed['reason'] = $reason;
        }
        if (array_key_exists('expires_days', $in)) {
            $days = self::_days($in['expires_days']);
            $expiresAt = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            $sets[] = '`expires_at`=?';
            $args[] = $expiresAt;
            $changed['expires_days'] = $days;
            $changed['expires_at'] = $expiresAt;
        }

        if (!$sets) { self::json(400, ['error' => '没有需要更新的字段']); return; }
        $args[] = $id;
        try {
            $pdo->prepare('UPDATE whitelist SET ' . implode(',', $sets) . ' WHERE id=?')->execute($args);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '更新失败']);
            return;
        }

        self::_flushCache();
        Database::audit('whitelist_update', (string)$cur['ip'], ['id' => $id] + $changed);
        self::json(200, ['ok' => true, 'id' => $id, 'changed' => $changed]);
    }

    /** POST /api/whitelist/delete  {id} */
    public static function delete(): void
    {
        Auth::guard();
        $in = self::_input();
        $id = (int)($in['id'] ?? 0);
        if ($id <= 0) { self::json(400, ['error' => 'id 必填']); return; }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT ip, level FROM whitelist WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) { self::json(404, ['error' => '白名单条目不存在']); return; }

        try {
            $pdo->prepare('DELETE FROM whitelist WHERE id=?')->execute([$id]);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '删除失败']);
            return;
        }

        self::_flushCache();
        Database::audit('whitelist_delete', (string)$row['ip'], ['id' => $id, 'level' => $row['level']]);
        self::json(200, ['ok' => true, 'id' => $id, 'ip' => $row['ip']]);
    }

    /** POST /api/whitelist/ban  {id} — 移出白名单并永久封禁 */
    public static function ban(): void
    {
        Auth::guard();
        $in = self::_input();
        $id = (int)($in['id'] ?? 0);
        $reason = mb_substr(trim((string)($in['reason'] ?? '')), 0, 200, 'UTF-8');
        if ($reason === '') $reason = '从白名单手动封禁';

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM whitelist WHERE id=?');
        if ($id > 0) $stmt->execute([$id]);
        else $stmt->execute([-1]);
        $w = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$w && $id <= 0) {
            // 兼容 {ip} 直接封禁的调用方（老前端可能只传 ip）。
            $ipIn = Net::normalize((string)($in['ip'] ?? ''));
            if ($ipIn !== '' && Net::isValidPattern($ipIn)) {
                $s2 = $pdo->prepare('SELECT * FROM whitelist WHERE ip=? LIMIT 1');
                $s2->execute([$ipIn]);
                $w = $s2->fetch(\PDO::FETCH_ASSOC);
                if (!$w) $w = ['id' => 0, 'ip' => $ipIn];
            }
        }
        if (!$w) { self::json(404, ['error' => '条目不存在']); return; }

        $ip = Net::normalize((string)$w['ip']);
        if (!Net::isValidPattern($ip)) { self::json(400, ['error' => '该条目的 IP 非法，无法封禁']); return; }

        try {
            if ((int)($w['id'] ?? 0) > 0) {
                $pdo->prepare('DELETE FROM whitelist WHERE id=?')->execute([(int)$w['id']]);
            }
            $pdo->prepare(
                'INSERT INTO banned_ips(ip,reason,banned_at,expires_at) VALUES(?,?,NOW(),NULL)
                 ON DUPLICATE KEY UPDATE reason=VALUES(reason), banned_at=NOW(), expires_at=NULL'
            )->execute([$ip, $reason]);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '封禁失败']);
            return;
        }

        SecurityController::flushBanCache();
        self::_flushCache();
        Database::audit('whitelist_ban', $ip, ['id' => (int)($w['id'] ?? 0), 'reason' => $reason]);
        SecurityController::logEvent('manual_ban', $ip, ['reason' => $reason, 'source' => 'whitelist']);
        self::json(200, ['ok' => true, 'ip' => $ip, 'permanent' => true]);
    }

    /** POST /api/devices/clear */
    public static function clearDevices(): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        try {
            $before = (int)$pdo->query('SELECT COUNT(*) FROM devices')->fetchColumn();
            // 用 PHP 侧匹配，支持白名单里的网段条目
            $patterns = [];
            foreach ($pdo->query('SELECT ip FROM whitelist')->fetchAll(\PDO::FETCH_COLUMN) as $w) {
                $w = trim((string)$w);
                if ($w !== '' && Net::isValidPattern($w)) $patterns[] = $w;
            }
            $ids = [];
            foreach ($pdo->query('SELECT id, ip FROM devices')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $ip = Net::normalize((string)$row['ip']);
                $keep = false;
                foreach ($patterns as $p) {
                    if (self::_match($ip, $p)) { $keep = true; break; }
                }
                if (!$keep) $ids[] = (int)$row['id'];
            }
            $deleted = 0;
            foreach (array_chunk($ids, 500) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare("DELETE FROM devices WHERE id IN ($marks)");
                $stmt->execute($chunk);
                $deleted += $stmt->rowCount();
            }
            $after = (int)$pdo->query('SELECT COUNT(*) FROM devices')->fetchColumn();
        } catch (\Throwable $e) {
            self::json(500, ['error' => '清空设备失败']);
            return;
        }

        Database::audit('devices_clear', 'devices', ['before' => $before, 'deleted' => $deleted, 'after' => $after]);
        self::json(200, [
            'ok' => true, 'deleted' => $deleted, 'before' => $before, 'after' => $after,
            'msg' => '已清除未添加白名单的设备记录（' . $deleted . ' 条）',
        ]);
    }

    // ══════════════════════════════════════════════════════════════
    //  小工具
    // ══════════════════════════════════════════════════════════════

    public static function levelLabel(string $level): string
    {
        return self::_levelLabel($level);
    }

    private static function _levelLabel(string $level): string
    {
        switch (self::_normLevel($level)) {
            case 'full':  return '完全信任';
            case 'rate':  return '仅免限流';
            default:      return '仅免登录限流';
        }
    }

    private static function _normLevel(string $level): string
    {
        $level = strtolower(trim($level));
        return in_array($level, self::LEVELS, true) ? $level : 'full';
    }

    private static function _days($v): int
    {
        if (!is_numeric($v)) return 0;
        $n = (int)$v;
        if ($n < 0) return 0;
        return min($n, 3650);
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

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

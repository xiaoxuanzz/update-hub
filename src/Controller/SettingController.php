<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;
use UpdateHub\Settings;

/**
 * 系统设置 + 上传后缀在线管理 + 操作审计。
 *
 * 路由见 public/index.php：
 *   GET  /api/settings             index
 *   POST /api/settings             update
 *   POST /api/settings/reset       reset
 *   GET  /api/exts                 exts
 *   POST /api/exts/add             addExt
 *   POST /api/exts/remove          removeExt
 *   POST /api/exts/block           blockExt
 *   POST /api/exts/unblock         unblockExt
 *   POST /api/exts/mode            extMode
 *   POST /api/exts/reset           resetExts
 *   GET  /api/audit                audit
 *   POST /api/projects/{id}/toggle toggleProject
 *
 * CSRF 由 Router 统一拦截 POST，这里不再重复校验。
 */
class SettingController
{
    /**
     * 硬黑名单：PHP 家族 + Apache 配置文件名。永远不能进 allow 列表，
     * 也永远不能 unblock。与 Settings::uploadPolicy() 的 $alwaysBlocked 保持一致。
     */
    public const BUILTIN_BLOCKED = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8',
        'phtml', 'phar', 'pht', 'htaccess', 'htpasswd',
    ];

    /** 允许通过 /api/settings 批量写入的键（等同 Settings::DEFS 的键集合）。 */
    private const WRITABLE = [
        'allowed_exts', 'blocked_exts', 'max_upload_mb', 'keep_versions', 'ext_whitelist_strict',
        'maintenance_mode', 'attack_guard', 'honeypot_enabled', 'block_proxy_ua',
        'trusted_proxies', 'csrf_enforce', 'api_enabled',
        'login_max', 'login_window', 'login_block',
        'dl_max', 'dl_window', 'dl_block',
        'check_max', 'check_window', 'check_block',
        'access_max', 'access_window', 'access_block',
        'auto_ban_threshold', 'auto_ban_hours', 'attack_lock_threshold',
        // 外部 API 防护（设置页「安全策略 → 外部 API 防护」写入的四个键）
        'api_allow_query_key', 'api_rate_max', 'api_rate_window', 'api_rate_block',
    ];

    // ── GET /api/settings ──────────────────────────────────────────────

    /** 全量当前配置。 */
    public static function index(): void
    {
        Auth::guard();
        self::json(200, array_merge(['ok' => true], Settings::snapshot()));
    }

    // ── POST /api/settings ─────────────────────────────────────────────

    /** 批量更新：逐键 normalize，失败收进 errors，成功的落库并审计。 */
    public static function update(): void
    {
        Auth::guard();
        $body = self::body();

        $applied = [];
        $errors  = [];

        foreach ($body as $key => $raw) {
            $key = (string)$key;
            if (!in_array($key, self::WRITABLE, true) || !array_key_exists($key, Settings::DEFS)) {
                $errors[] = ['key' => $key, 'error' => '未知配置项'];
                continue;
            }

            // 扩展名列表：与 addExt / blockExt 同一套规整逻辑
            if ($key === 'allowed_exts' || $key === 'blocked_exts') {
                $res = self::applyExtList($key, $raw);
                if (empty($res['ok'])) { $errors[] = ['key' => $key, 'error' => $res['error']]; continue; }
                Settings::set($key, (string)$res['value']);
                $applied[$key] = (string)$res['value'];
                continue;
            }

            // 可信代理：normalize() 的 list 分支用扩名正则，会把 10.0.0.1 判非法，
            // 这里走 IP/CIDR 专用规整（地基缺口，见汇报）。
            if ($key === 'trusted_proxies') {
                $res = self::normalizeIpList($raw);
                if (empty($res['ok'])) { $errors[] = ['key' => $key, 'error' => $res['error']]; continue; }
                Settings::set($key, (string)$res['value']);
                $applied[$key] = (string)$res['value'];
                continue;
            }

            $n = Settings::normalize($key, $raw);
            if (empty($n['ok'])) {
                $errors[] = ['key' => $key, 'error' => $n['error'] ?? '校验失败'];
                continue;
            }
            Settings::set($key, (string)$n['value']);
            $applied[$key] = (string)$n['value'];
        }

        Settings::flush();

        // 攻击锁开关 → data 目录标记文件（public/index.php 依赖它解除攻击锁）
        if (array_key_exists('attack_guard', $applied)) {
            self::syncGuardMarker($applied['attack_guard'] === '1');
        }

        if (!empty($applied)) {
            Database::audit('settings_update', 'bulk', $applied);
        }

        self::json(empty($errors) ? 200 : 400, [
            'ok'      => empty($errors),
            'applied' => $applied,
            'errors'  => $errors,
            'current' => Settings::snapshot(),
        ]);
    }

    // ── POST /api/settings/reset ───────────────────────────────────────

    /** 把某键恢复为 config.php 种子值：删掉 settings 表里那一行。 */
    public static function reset(): void
    {
        Auth::guard();
        $body = self::body();
        $key  = (string)($body['key'] ?? '');

        if ($key === '' || !array_key_exists($key, Settings::DEFS)) {
            self::json(400, ['ok' => false, 'error' => '未知配置项']);
            return;
        }

        try {
            Database::pdo()->prepare('DELETE FROM `settings` WHERE `key`=?')->execute([$key]);
        } catch (\Throwable $e) {
            self::json(500, ['ok' => false, 'error' => '写库失败: ' . $e->getMessage()]);
            return;
        }
        Settings::flush();

        if ($key === 'attack_guard') {
            self::syncGuardMarker(Settings::getBool('attack_guard', true));
        }

        Database::audit('settings_reset', $key, ['value' => Settings::get($key)]);

        self::json(200, [
            'ok'     => true,
            'key'    => $key,
            'value'  => Settings::get($key),
            'policy' => self::policyPayload(),
        ]);
    }

    // ── GET /api/exts ──────────────────────────────────────────────────

    /** 当前生效的上传后缀策略。 */
    public static function exts(): void
    {
        Auth::guard();
        self::json(200, self::policyPayload());
    }

    // ── POST /api/exts/add ─────────────────────────────────────────────

    /** 添加允许后缀。支持 {ext:"zip"} / {exts:"zip,apk"} / {exts:["zip","apk"]}。 */
    public static function addExt(): void
    {
        Auth::guard();
        $body = self::body();
        $list = self::splitExts($body['exts'] ?? ($body['ext'] ?? ''));

        if (empty($list)) {
            self::json(400, ['ok' => false, 'error' => '缺少扩展名参数']);
            return;
        }

        $pol     = Settings::uploadPolicy();
        $allowed = $pol['allowed'];
        $blocked = $pol['blocked'];
        $added   = [];
        $errors  = [];

        foreach ($list as $ext) {
            if (!preg_match('/^[a-z0-9]{1,16}$/', $ext)) {
                $errors[] = "非法扩展名：$ext（仅字母数字，1-16 位）";
                continue;
            }
            if (in_array($ext, self::BUILTIN_BLOCKED, true)) {
                $errors[] = ".$ext 属于 PHP 家族/服务器配置后缀，受系统保护，永不允许上传";
                continue;
            }
            // 若当前在禁止列表里，先从禁止列表移除再加入允许列表
            if (in_array($ext, $blocked, true)) {
                $blocked = array_values(array_diff($blocked, [$ext]));
            }
            if (!in_array($ext, $allowed, true)) {
                $allowed[] = $ext;
                $added[]   = $ext;
            }
        }

        if (!empty($errors)) {
            self::json(400, [
                'ok'      => false,
                'error'   => implode('；', $errors),
                'errors'  => $errors,
                'allowed' => $pol['allowed'],
                'blocked' => $pol['blocked'],
            ]);
            return;
        }

        self::savePolicy($allowed, $blocked);
        Database::audit('ext_add', implode(',', $added), ['added' => $added]);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'    => true,
            'added' => $added,
            'msg'   => empty($added) ? '已存在，无变化' : ('已添加 ' . implode(', ', $added)),
        ]));
    }

    // ── POST /api/exts/remove ──────────────────────────────────────────

    /** 从允许列表移除。 */
    public static function removeExt(): void
    {
        Auth::guard();
        $body = self::body();
        $list = self::splitExts($body['ext'] ?? ($body['exts'] ?? ''));
        if (empty($list)) {
            self::json(400, ['ok' => false, 'error' => '缺少扩展名参数']);
            return;
        }

        $pol     = Settings::uploadPolicy();
        $allowed = array_values(array_diff($pol['allowed'], $list));

        self::savePolicy($allowed, $pol['blocked']);
        Database::audit('ext_remove', implode(',', $list), ['removed' => $list]);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'  => true,
            'msg' => '已移除 ' . implode(', ', $list),
        ]));
    }

    // ── POST /api/exts/block ───────────────────────────────────────────

    /** 加入禁止列表并从允许列表移除。允许封禁任意后缀（exe 也行）。 */
    public static function blockExt(): void
    {
        Auth::guard();
        $body = self::body();
        $list = self::splitExts($body['ext'] ?? ($body['exts'] ?? ''));
        if (empty($list)) {
            self::json(400, ['ok' => false, 'error' => '缺少扩展名参数']);
            return;
        }

        $pol     = Settings::uploadPolicy();
        $blocked = $pol['blocked'];
        $allowed = $pol['allowed'];
        $bad     = [];

        foreach ($list as $ext) {
            if (!preg_match('/^[a-z0-9]{1,16}$/', $ext)) { $bad[] = $ext; continue; }
            // 内置 PHP 家族重复加入不报错
            if (!in_array($ext, $blocked, true)) $blocked[] = $ext;
            $allowed = array_values(array_diff($allowed, [$ext]));
        }

        if (!empty($bad)) {
            self::json(400, ['ok' => false, 'error' => '非法扩展名：' . implode(', ', $bad)]);
            return;
        }

        self::savePolicy($allowed, $blocked);
        Database::audit('ext_block', implode(',', $list), ['blocked' => $list]);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'  => true,
            'msg' => '已封禁 ' . implode(', ', $list),
        ]));
    }

    // ── POST /api/exts/unblock ─────────────────────────────────────────

    /** 从禁止列表移除；内置 PHP 家族永远拒绝。 */
    public static function unblockExt(): void
    {
        Auth::guard();
        $body = self::body();
        $list = self::splitExts($body['ext'] ?? ($body['exts'] ?? ''));
        if (empty($list)) {
            self::json(400, ['ok' => false, 'error' => '缺少扩展名参数']);
            return;
        }

        $locked = array_values(array_intersect($list, self::BUILTIN_BLOCKED));
        if (!empty($locked)) {
            self::json(400, [
                'ok'      => false,
                'error'   => '.' . implode(', .', $locked) . ' 属于 PHP 家族，受系统硬保护，永不可解封',
                'locked'  => $locked,
                'blocked' => Settings::uploadPolicy()['blocked'],
            ]);
            return;
        }

        $pol     = Settings::uploadPolicy();
        $blocked = array_values(array_diff($pol['blocked'], $list));

        self::savePolicy($pol['allowed'], $blocked);
        Database::audit('ext_unblock', implode(',', $list), ['unblocked' => $list]);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'  => true,
            'msg' => '已解禁 ' . implode(', ', $list),
        ]));
    }

    // ── POST /api/exts/mode ────────────────────────────────────────────

    /** 切换严格白名单模式。 */
    public static function extMode(): void
    {
        Auth::guard();
        $body   = self::body();
        $strict = $body['strict'] ?? ($body['ext_whitelist_strict'] ?? null);

        $n = Settings::normalize('ext_whitelist_strict', $strict);
        if (empty($n['ok'])) {
            self::json(400, ['ok' => false, 'error' => $n['error'] ?? '参数错误']);
            return;
        }
        Settings::set('ext_whitelist_strict', (string)$n['value']);
        Settings::flush();
        Database::audit('ext_mode', 'ext_whitelist_strict', ['strict' => $n['value'] === '1']);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'  => true,
            'msg' => $n['value'] === '1' ? '已开启严格白名单模式' : '已关闭严格白名单模式',
        ]));
    }

    // ── POST /api/exts/reset ───────────────────────────────────────────

    /** allowed_exts / blocked_exts 一起回退到 config.php 种子。 */
    public static function resetExts(): void
    {
        Auth::guard();
        try {
            $del = Database::pdo()->prepare('DELETE FROM `settings` WHERE `key`=?');
            $del->execute(['allowed_exts']);
            $del->execute(['blocked_exts']);
        } catch (\Throwable $e) {
            self::json(500, ['ok' => false, 'error' => '写库失败: ' . $e->getMessage()]);
            return;
        }
        Settings::flush();
        Database::audit('ext_reset', 'allowed_exts,blocked_exts', ['to' => 'config_seed']);

        self::json(200, array_merge(self::policyPayload(), [
            'ok'  => true,
            'msg' => '已恢复默认后缀列表',
        ]));
    }

    // ── GET /api/audit ─────────────────────────────────────────────────

    /** 操作审计。?action= 过滤，?limit=1..500（默认 100）。 */
    public static function audit(): void
    {
        Auth::guard();

        $limit = (int)($_GET['limit'] ?? 100);
        if ($limit < 1)   $limit = 1;
        if ($limit > 500) $limit = 500;

        $action = trim((string)($_GET['action'] ?? ''));
        $where  = '';
        $args   = [];
        if ($action !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $action)) {
            $where  = ' WHERE `action`=?';
            $args[] = $action;
        }

        try {
            $pdo  = Database::pdo();
            $stmt = $pdo->prepare(
                'SELECT `id`, `admin_id`, `admin_name`, `action`, `target`, `detail`, `ip`, `created_at`
                 FROM `audit_log`' . $where . ' ORDER BY `id` DESC LIMIT ' . $limit
            );
            $stmt->execute($args);
            $rows = $stmt->fetchAll();

            $acts    = $pdo->query('SELECT DISTINCT `action` FROM `audit_log` ORDER BY `action` ASC')->fetchAll();
            $actions = array_map(static function ($r) { return (string)$r['action']; }, $acts ?: []);
        } catch (\Throwable $e) {
            self::json(500, ['ok' => false, 'error' => '读取审计失败: ' . $e->getMessage(), 'items' => []]);
            return;
        }

        $items = [];
        foreach ($rows ?: [] as $r) {
            $items[] = [
                'id'         => (int)$r['id'],
                'admin_id'   => $r['admin_id'] === null ? null : (int)$r['admin_id'],
                'admin_name' => (string)($r['admin_name'] ?? ''),
                'action'     => (string)$r['action'],
                'target'     => (string)($r['target'] ?? ''),
                'detail'     => (string)($r['detail'] ?? ''),
                'ip'         => (string)($r['ip'] ?? ''),
                'created_at' => (string)($r['created_at'] ?? ''),
            ];
        }

        self::json(200, [
            'ok'      => true,
            'items'   => $items,
            'count'   => count($items),
            'actions' => $actions,
            'limit'   => $limit,
            'filter'  => $action,
        ]);
    }

    // ── POST /api/projects/{id}/toggle ─────────────────────────────────

    /** 切换项目下载开关。 */
    public static function toggleProject(string $id): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT is_enabled, name FROM projects WHERE id=? AND is_folder=0');
        $p->execute([$id]);
        $p = $p->fetch();
        if (!$p) { self::json(404, ['ok' => false, 'error' => 'Not found']); return; }

        $new = $p['is_enabled'] ? 0 : 1;
        $pdo->prepare('UPDATE projects SET is_enabled=? WHERE id=?')->execute([$new, $id]);

        Database::audit('project_toggle', (string)$id, [
            'name'       => $p['name'],
            'is_enabled' => $new,
        ]);

        self::json(200, ['ok' => true, 'is_enabled' => $new]);
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** 后缀策略统一载荷（exts 与 ext* 系列共用）。 */
    private static function policyPayload(): array
    {
        $pol = Settings::uploadPolicy();
        return [
            'ok'             => true,
            'allowed'        => $pol['allowed'],
            'blocked'        => $pol['blocked'],
            'strict'         => $pol['strict'],
            'maxUploadMb'    => (int)Settings::getInt('max_upload_mb', 0),
            'keepVersions'   => (int)$pol['keep'],
            'builtinBlocked' => self::BUILTIN_BLOCKED,
            'maxBytes'       => (int)$pol['maxBytes'],
        ];
    }

    /** 写入 allowed/blocked（PHP 家族永远强制留在 blocked 里）。 */
    private static function savePolicy(array $allowed, array $blocked): void
    {
        $blocked = array_values(array_unique(array_merge($blocked, self::BUILTIN_BLOCKED)));
        $allowed = array_values(array_diff(array_unique($allowed), $blocked));
        sort($blocked);
        sort($allowed);

        Settings::set('allowed_exts', implode(',', $allowed));
        Settings::set('blocked_exts', implode(',', $blocked));
        Settings::flush();
    }

    /**
     * update() 里的 allowed_exts / blocked_exts 走这里：与 addExt / blockExt 同一套规整，
     * 且拒绝把硬黑名单塞进 allowed。
     * @return array{ok:bool,value?:string,error?:string}
     */
    private static function applyExtList(string $key, $raw): array
    {
        $list = self::splitExts($raw);
        $bad  = [];
        foreach ($list as $ext) {
            if (!preg_match('/^[a-z0-9]{1,16}$/', $ext)) $bad[] = $ext;
        }
        if (!empty($bad)) {
            return ['ok' => false, 'error' => '非法扩展名：' . implode(', ', $bad) . '（仅字母数字，1-16 位）'];
        }

        if ($key === 'allowed_exts') {
            $hard = array_values(array_intersect($list, self::BUILTIN_BLOCKED));
            if (!empty($hard)) {
                return ['ok' => false, 'error' => '.' . implode(', .', $hard) . ' 受系统硬保护，不能加入允许列表'];
            }
            $list = array_values(array_unique($list));
            sort($list);
            return ['ok' => true, 'value' => implode(',', $list)];
        }

        $list = array_values(array_unique(array_merge($list, self::BUILTIN_BLOCKED)));
        sort($list);
        return ['ok' => true, 'value' => implode(',', $list)];
    }

    /**
     * IP / CIDR 列表规整。Settings::normalize() 的 list 分支用 `^[a-z0-9]{1,16}$`，
     * 会把 10.0.0.1 判成非法扩名，所以 trusted_proxies 单独走这里。
     * @return array{ok:bool,value?:string,error?:string}
     */
    private static function normalizeIpList($raw): array
    {
        $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw);
        $out   = [];
        $bad   = [];
        foreach ($items ?: [] as $item) {
            $item = trim((string)$item);
            if ($item === '') continue;
            $ip   = $item;
            $bits = null;
            if (strpos($item, '/') !== false) {
                $parts = explode('/', $item, 2);
                $ip    = $parts[0];
                $bits  = $parts[1];
                if (!ctype_digit($bits)) { $bad[] = $item; continue; }
                $bits = (int)$bits;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) { $bad[] = $item; continue; }
            if ($bits !== null) {
                $max = strpos($ip, ':') !== false ? 128 : 32;
                if ($bits < 0 || $bits > $max) { $bad[] = $item; continue; }
            }
            $out[] = $bits === null ? $ip : ($ip . '/' . $bits);
        }

        if (!empty($bad)) {
            return ['ok' => false, 'error' => '非法 IP/CIDR：' . implode(', ', $bad)];
        }
        return ['ok' => true, 'value' => implode(',', array_values(array_unique($out)))];
    }

    /** 把任意输入切成规整化后缀数组（小写、去点、去 *.、去重）。 */
    private static function splitExts($raw): array
    {
        $items = is_array($raw) ? $raw : preg_split('/[\s,;、]+/', (string)$raw);
        $out   = [];
        foreach ($items ?: [] as $item) {
            $item = strtolower(trim((string)$item));
            $item = ltrim($item, '.');
            if (strpos($item, '*.') === 0) $item = substr($item, 2);
            $item = trim($item);
            if ($item === '') continue;
            $out[] = $item;
        }
        return array_values(array_unique($out));
    }

    /**
     * 攻击锁开关 → data 目录下的 guard_off 标记文件。
     * public/index.php 检测到它就会 unlink 攻击锁，解除隔离。
     */
    private static function syncGuardMarker(bool $guardOn): void
    {
        $dir  = $GLOBALS['config']['data_dir'] ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data');
        $base = rtrim($dir, '/\\');
        $flag = $base . DIRECTORY_SEPARATOR . 'guard_off';
        $lock = $base . DIRECTORY_SEPARATOR . '__attack_lock';
        try {
            if ($guardOn) {
                if (file_exists($flag)) @unlink($flag);
            } else {
                if (!is_dir($base)) @mkdir($base, 0755, true);
                if (!file_exists($flag)) @file_put_contents($flag, '');
                // 关掉开关时顺手解除正在生效的攻击锁
                if (file_exists($lock)) @unlink($lock);
            }
        } catch (\Throwable $e) {
            // 标记文件失败不影响配置本身
        }
    }

    /** 读取请求体（JSON 优先，回退表单）。 */
    private static function body(): array
    {
        $r = \UpdateHub\Request::json();
        if (!$r['ok']) {
            self::json(400, ['error' => (string)$r['error']]);
            exit; // 已输出响应，终止，避免调用方再输出一次
        }
        if ($r['empty'] && !empty($_POST)) return $_POST;
        return $r['data'];
    }

    /** 统一 JSON 输出。 */
    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

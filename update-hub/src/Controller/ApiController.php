<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\ApiKey;
use UpdateHub\Database;
use UpdateHub\Settings;

/**
 * 外部 API 控制台 + 对外开放的 v1 接口。
 *
 * 控制台部分（/api/keys/*、/api/docs）走登录态 + CSRF，由 Router 统一拦截；
 * v1 部分（/api/v1/*）只认 API Key，不认 Cookie，因此不受 CSRF 影响。
 *
 * 所有 v1 响应统一为：
 *   成功  {ok:true,  data:...}
 *   失败  {ok:false, error:{code,message,hint}}
 */
class ApiController
{
    /**
     * 永远不允许进入 allowed 的扩展名。
     * Settings::uploadPolicy() 内部已经有一层硬黑名单，这里再拦一次，
     * 是为了在写入 settings 之前就把请求打回去，不留下脏配置。
     */
    private const HARD_BLOCKED = [
        'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8',
        'phtml', 'phar', 'pht', 'phps', 'inc',
        'htaccess', 'htpasswd', 'ini',
        'cgi', 'fcgi', 'pl', 'py', 'rb', 'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx',
        'sh', 'bash', 'bat', 'cmd', 'ps1', 'exe', 'dll', 'so', 'com', 'scr',
    ];

    // ══════════════════════════════════════════════════════════════
    //  统一响应 / 请求解析
    // ══════════════════════════════════════════════════════════════

    private static function json(int $code, $data): void
    {
        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** 成功信封。 */
    private static function ok($data): void
    {
        self::json(200, ['ok' => true, 'data' => $data]);
    }

    /** 失败信封。$hint 给调用方一条可执行的修复建议。 */
    private static function fail(int $code, string $message, string $hint = ''): void
    {
        self::json($code, [
            'ok'    => false,
            'error' => ['code' => $code, 'message' => $message, 'hint' => $hint],
        ]);
    }

    /** 上一次 body() 的解析失败原因；空字符串表示没有问题。 */
    private static string $bodyError = '';

    /** 读 JSON body，回退到表单。解析失败时输出 400 并返回 null。 */
    private static function body(): ?array
    {
        self::$bodyError = '';
        $raw = @file_get_contents('php://input');
        if (!is_string($raw) || $raw === '') {
            return is_array($_POST) ? $_POST : [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) return $decoded;

        // 看着像 JSON 却解析不出来：格式错误，或字节不是合法 UTF-8。
        // 直接回退到 $_POST 只会让调用方收到「字段必填」这种误导性报错。
        $trimmed = ltrim($raw);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            if (!self::isUtf8($raw)) {
                self::$bodyError = '请求体不是合法 UTF-8。Windows 命令行直接传中文参数会被转成 GBK，改用 --data-binary @body.json 从文件发送';
            } else {
                self::$bodyError = '请求体不是合法 JSON: ' . json_last_error_msg();
            }
            self::fail(400, self::$bodyError);
            return null;
        }

        return is_array($_POST) ? $_POST : [];
    }

    /**
     * v1 统一鉴权 + 额度检查。
     * 通过时返回 key 行；失败时已经输出响应，调用方 `return` 即可。
     */
    /**
     * v1 鉴权 + 权限校验。
     * 失败时给出精确原因（限流 / 过期 / IP 不符 / 被撤销），而不是笼统的 401。
     */
    private static function authV1(?string $scope): ?array
    {
        if (!Settings::getBool('api_enabled', true)) {
            self::fail(503, 'API 已被管理员停用', '登录后台 → 系统设置 → 打开「外部 API」开关');
            return null;
        }

        $key = ApiKey::resolve();
        if (!$key) {
            // 区分「没带 key」与「带了但被拒」，后者给可执行的修复方向
            $reason = ApiKey::lastError();
            $hasAny = !empty($_SERVER['HTTP_X_API_KEY'])
                || stripos((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''), 'Bearer ') === 0
                || isset($_GET['api_key']);

            if (!$hasAny) {
                self::fail(
                    401,
                    '缺少 API Key',
                    '在请求头带 X-Api-Key: uh_live_xxx 或 Authorization: Bearer uh_live_xxx'
                );
                return null;
            }

            switch ($reason) {
                case 'rate_limited':
                    $wait = ApiKey::lastWait();
                    header('Retry-After: ' . $wait);
                    self::fail(429, '该密钥调用过于频繁', '请 ' . $wait . ' 秒后重试，或在系统设置里调高 API 限流阈值');
                    break;
                case 'expired_key':
                    self::fail(401, 'API Key 已过期', '到「API 接口 → 密钥管理」续期或新建一把');
                    break;
                case 'revoked_key':
                    self::fail(401, 'API Key 已被撤销', '到「API 接口 → 密钥管理」恢复该密钥，或换用其它密钥');
                    break;
                case 'ip_not_allowed':
                    self::fail(403, '来源 IP 不在该密钥的允许列表内', '在密钥设置里补充来源 IP / 网段，或改用不限来源的密钥');
                    break;
                case 'query_key_rejected':
                    self::fail(401, '不接受 URL 参数中的 API Key', '请改用请求头。URL 里的 key 会进入访问日志与 Referer', 'header_only');
                    break;
                case 'malformed_key':
                    self::fail(401, 'API Key 格式不正确', 'Key 应以 uh_live_ 或 uh_test_ 开头，后接十六进制字符');
                    break;
                default:
                    self::fail(401, '无效的 API Key', '核对 key 是否完整复制、是否属于本站点');
            }
            return null;
        }

        if ($scope !== null && !in_array($scope, $key['scope_list'], true)) {
            self::fail(
                403,
                '权限不足',
                '该接口需要 ' . $scope . ' 权限，当前 key 只拥有: '
                    . (empty($key['scope_list']) ? '（空）' : implode(', ', $key['scope_list']))
            );
            return null;
        }

        return $key;
    }
    /** 站点根地址（不带 /api/v1）。 */
    private static function siteBase(): string
    {
        $https  = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        $scheme = $https ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'your-domain.com';
        $sub    = rtrim((string)($GLOBALS['base'] ?? ''), '/');
        return $scheme . '://' . $host . $sub;
    }

    /** 把 {BASE} 换成真实的 v1 根地址。 */
    private static function tpl(string $tpl, string $base): string
    {
        return str_replace('{BASE}', $base, $tpl);
    }

    /** 按 id 或 slug 找到项目。 */
    private static function resolveProject(array $b): ?array
    {
        $pdo = Database::pdo();

        $pid = isset($b['project_id']) ? (int)$b['project_id'] : 0;
        if ($pid > 0) {
            $st = $pdo->prepare('SELECT * FROM projects WHERE id=? AND is_folder=0 LIMIT 1');
            $st->execute([$pid]);
            $p = $st->fetch();
            return $p ?: null;
        }

        $slug = trim((string)($b['slug'] ?? ''));
        if ($slug !== '') {
            $st = $pdo->prepare('SELECT * FROM projects WHERE slug=? AND is_folder=0 LIMIT 1');
            $st->execute([$slug]);
            $p = $st->fetch();
            return $p ?: null;
        }

        return null;
    }

    /** 把 id / slug 归一化成项目，找不到时输出 404 并返回 null。 */
    private static function requireProject(array $b): ?array
    {
        $p = self::resolveProject($b);
        if (!$p) {
            self::fail(404, '项目不存在', '先用 GET /api/v1/projects 查一下 slug，或用 POST /api/v1/projects 创建');
            return null;
        }
        return $p;
    }

    private static function str(array $b, string $key, string $default = ''): string
    {
        return trim((string)($b[$key] ?? $default));
    }

    /** 真值判断，兼容 JSON bool / 1 / "1" / "true" / "on"。 */
    private static function truthy($v): bool
    {
        if (is_bool($v)) return $v;
        if (is_int($v)) return $v !== 0;
        return in_array(strtolower(trim((string)$v)), ['1', 'true', 'on', 'yes'], true);
    }

    /** 把任意输入摊平成一个去空的小写字符串数组。 */
    private static function toList($v): array
    {
        if (is_array($v)) {
            $items = $v;
        } elseif (is_string($v) && trim($v) !== '') {
            $items = preg_split('/[\s,;]+/', $v) ?: [];
        } else {
            $items = [];
        }
        $out = [];
        foreach ($items as $item) {
            $item = strtolower(ltrim(trim((string)$item), '.'));
            if ($item !== '') $out[] = $item;
        }
        return array_values(array_unique($out));
    }

    private static function isHardBlocked(string $ext): bool
    {
        return in_array(strtolower(ltrim($ext, '.')), self::HARD_BLOCKED, true);
    }

    /**
     * 请求体必须是合法 UTF-8。
     * 老客户端用 GBK / Latin-1 发请求时，MySQL 会在插入阶段抛字符集错误，
     * 表现得像「服务器挂了」；这里提前拦成 400，调用方立刻知道要改编码。
     */
    private static function isUtf8(string $s): bool
    {
        return $s === '' || preg_match('//u', $s) === 1;
    }

    /** 校验一组字符串字段，任一非法时输出 400 并返回 false。 */
    private static function guardUtf8(array $fields): bool
    {
        foreach ($fields as $label => $value) {
            if (!self::isUtf8((string)$value)) {
                self::fail(
                    400,
                    $label . ' 含非法 UTF-8 字节',
                    '请求体必须是 UTF-8。Windows 命令行里直接用中文参数常被转成 GBK，改用 --data-binary @body.json 从文件发'
                );
                return false;
            }
        }
        return true;
    }

    /** 上传目录解析：优先配置，退到 data/uploads，必要时自己建。 */
    private static function resolveUploadDir(): ?string
    {
        $candidates = [];
        $cfgDir = (string)($GLOBALS['config']['upload_dir'] ?? '');
        if ($cfgDir !== '') $candidates[] = $cfgDir;
        $candidates[] = (string)($GLOBALS['config']['data_dir'] ?? dirname(__DIR__, 2) . '/data') . '/uploads';

        foreach ($candidates as $dir) {
            if ($dir === '') continue;
            if (is_dir($dir) && is_writable($dir)) return $dir;
            if (!is_dir($dir) && @mkdir($dir, 0755, true) && is_writable($dir)) return $dir;
        }
        return null;
    }

    /** $_FILES 错误码 → 中文。 */
    private static function uploadErrorText(int $code): string
    {
        $map = [
            UPLOAD_ERR_INI_SIZE   => '文件超过 php.ini 的 upload_max_filesize',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单 MAX_FILE_SIZE',
            UPLOAD_ERR_PARTIAL    => '文件只上传了一部分',
            UPLOAD_ERR_NO_FILE    => '没有选择文件（字段名必须是 file）',
            UPLOAD_ERR_NO_TMP_DIR => '缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '写入磁盘失败',
            UPLOAD_ERR_EXTENSION  => 'PHP 扩展中断了上传',
        ];
        return $map[$code] ?? ('上传错误码 ' . $code);
    }

    /**
     * 按 keep_versions 清理旧版本（删文件 + 删行）。
     * 与 VersionController 的清理逻辑保持一致，避免两条路径行为分叉。
     */
    private static function cleanOld(\PDO $pdo, int $projectId): void
    {
        $keep = max(1, Settings::uploadPolicy()['keep']);
        $st = $pdo->prepare('SELECT id, filepath FROM versions WHERE project_id=? ORDER BY created_at DESC, id DESC');
        $st->execute([$projectId]);
        $rows = $st->fetchAll();

        foreach (array_slice($rows, $keep) as $old) {
            if (!empty($old['filepath']) && is_file($old['filepath'])) {
                @unlink($old['filepath']);
            }
            $pdo->prepare('DELETE FROM versions WHERE id=?')->execute([$old['id']]);
        }
    }

    /** 把某项目下的版本置为 live，其余下线。 */
    private static function makeLive(\PDO $pdo, int $projectId, int $versionId): void
    {
        $pdo->prepare('UPDATE versions SET is_live=0 WHERE project_id=?')->execute([$projectId]);
        $pdo->prepare('UPDATE versions SET is_live=1 WHERE id=? AND project_id=?')->execute([$versionId, $projectId]);
    }

    // ══════════════════════════════════════════════════════════════
    //  控制台：密钥管理
    // ══════════════════════════════════════════════════════════════

    /** GET /api/keys */
    public static function index(): void
    {
        Auth::guard();

        $keys = ApiKey::all();
        $now  = time();
        $active = 0;
        $revoked = 0;
        $expired = 0;

        foreach ($keys as &$k) {
            $isRevoked = (int)$k['is_revoked'] === 1;
            $isExpired = !empty($k['expires_at']) && strtotime((string)$k['expires_at']) < $now;

            if ($isRevoked) {
                $k['status'] = 'revoked';
                $revoked++;
            } elseif ($isExpired) {
                $k['status'] = 'expired';
                $expired++;
            } else {
                $k['status'] = 'active';
                $active++;
            }

            $k['id']         = (int)$k['id'];
            $k['is_test']    = (int)$k['is_test'] === 1;
            $k['is_revoked'] = $isRevoked;
            $k['expired']    = $isExpired;
            $k['use_count']  = (int)$k['use_count'];
            $k['scope_list'] = is_array($k['scope_list']) ? array_values($k['scope_list']) : [];
        }
        unset($k);

        self::ok([
            'keys'        => $keys,
            'scopes'      => ApiKey::SCOPES,
            'api_enabled' => Settings::getBool('api_enabled', true),
            'stats'       => [
                'total'   => count($keys),
                'active'  => $active,
                'revoked' => $revoked,
                'expired' => $expired,
            ],
        ]);
    }

    /** GET /api/keys/scopes */
    public static function scopes(): void
    {
        Auth::guard();
        self::ok(['scopes' => ApiKey::SCOPES]);
    }

    /** POST /api/keys/create — 明文 key 只在这里出现一次。 */
    public static function create(): void
    {
        Auth::guard();
        $b = self::body();
        if ($b === null) return;

        $name = self::str($b, 'name');
        $note = self::str($b, 'note');

        $rawScopes = $b['scopes'] ?? [];
        if (is_string($rawScopes)) {
            $rawScopes = preg_split('/[\s,;]+/', $rawScopes) ?: [];
        }
        if (!is_array($rawScopes)) $rawScopes = [];
        $scopeList = ApiKey::cleanScopes($rawScopes);

        $expiresDays = (int)($b['expires_days'] ?? 0);
        if ($expiresDays < 0) $expiresDays = 0;
        if ($expiresDays > 3650) $expiresDays = 3650;

        $testMode = self::truthy($b['test_mode'] ?? false);

        if ($name === '') {
            self::fail(400, '名称必填', '给 key 起一个能看出用途的名字，例如 ci-bot');
            return;
        }
        if (!$scopeList) {
            self::fail(400, '至少选择一个权限范围', '可选值: ' . implode(', ', array_keys(ApiKey::SCOPES)));
            return;
        }

        $allowedIps = self::str($b, 'allowed_ips');
        $res = ApiKey::create($name, $scopeList, $expiresDays, $testMode, $note, $allowedIps);
        if (empty($res['ok'])) {
            self::fail(400, (string)($res['error'] ?? '创建失败'));
            return;
        }

        $plain = (string)$res['key'];
        $id    = (int)$res['id'];

        Database::audit('api_key_create', $name, [
            'id'     => $id,
            'scopes' => $scopeList,
            'days'   => $expiresDays,
            'test'   => $testMode,
        ]);

        self::ok([
            'id'         => $id,
            'key'        => $plain,               // ← 只此一次
            'hint'       => substr($plain, 0, 12) . '…' . substr($plain, -4),
            'name'       => $name,
            'scopes'     => $scopeList,
            'note'       => $note,
            'is_test'    => $testMode,
            'expires_at' => $expiresDays > 0 ? date('Y-m-d H:i:s', time() + $expiresDays * 86400) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** POST /api/keys/revoke */
    public static function revoke(): void
    {
        Auth::guard();
        $b  = self::body();
        if ($b === null) return;
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            self::fail(400, '缺少 id');
            return;
        }
        if (!ApiKey::revoke($id)) {
            self::fail(500, '撤销失败');
            return;
        }
        Database::audit('api_key_revoke', (string)$id, null);
        self::ok(['id' => $id, 'status' => 'revoked']);
    }

    /** POST /api/keys/restore */
    public static function restore(): void
    {
        Auth::guard();
        $b  = self::body();
        if ($b === null) return;
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            self::fail(400, '缺少 id');
            return;
        }
        if (!ApiKey::restore($id)) {
            self::fail(500, '恢复失败');
            return;
        }
        Database::audit('api_key_restore', (string)$id, null);
        self::ok(['id' => $id, 'status' => 'active']);
    }

    /** POST /api/keys/delete */
    public static function destroy(): void
    {
        Auth::guard();
        $b  = self::body();
        if ($b === null) return;
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            self::fail(400, '缺少 id');
            return;
        }
        if (!ApiKey::destroy($id)) {
            self::fail(500, '删除失败');
            return;
        }
        Database::audit('api_key_delete', (string)$id, null);
        self::ok(['id' => $id, 'deleted' => true]);
    }

    /**
     * GET /api/keys/logs?limit=&key_id=&status=
     * 过滤在 PHP 里做，先取 500 条再筛，保证筛选结果不是空窗。
     */
    public static function logs(): void
    {
        Auth::guard();

        $limit = (int)($_GET['limit'] ?? 200);
        $limit = max(1, min($limit, 500));

        $keyId = isset($_GET['key_id']) && $_GET['key_id'] !== '' ? (int)$_GET['key_id'] : null;
        $status = strtolower(trim((string)($_GET['status'] ?? '')));

        $rows = ApiKey::recentLogs(500);
        $out  = [];
        foreach ($rows as $r) {
            if ($keyId !== null && (int)$r['key_id'] !== $keyId) continue;

            if ($status !== '') {
                $st = (int)$r['status'];
                if ($status === '2xx') {
                    if ($st < 200 || $st >= 300) continue;
                } elseif ($status === '4xx') {
                    if ($st < 400 || $st >= 500) continue;
                } elseif ($status === '5xx') {
                    if ($st < 500 || $st >= 600) continue;
                } elseif (ctype_digit($status)) {
                    if ($st !== (int)$status) continue;
                }
            }

            $r['id']     = (int)$r['id'];
            $r['key_id'] = $r['key_id'] === null ? null : (int)$r['key_id'];
            $r['status'] = (int)$r['status'];
            $r['ms']     = (int)$r['ms'];
            $out[] = $r;
            if (count($out) >= $limit) break;
        }

        self::ok([
            'logs'      => $out,
            'total'     => count($out),
            'scanned'   => count($rows),
            'limit'     => $limit,
            'filters'   => ['key_id' => $keyId, 'status' => $status],
        ]);
    }

    /** POST /api/keys/logs/clear */
    public static function clearLogs(): void
    {
        Auth::guard();

        $deleted = 0;
        try {
            $pdo = Database::pdo();
            $deleted = (int)$pdo->exec('DELETE FROM api_logs');
        } catch (\Throwable $e) {
            self::fail(500, '清空失败');
            return;
        }

        Database::audit('api_logs_clear', 'api_logs', ['deleted' => $deleted]);
        self::ok(['deleted' => $deleted]);
    }

    // ══════════════════════════════════════════════════════════════
    //  控制台：接口文档（机器可读，界面负责渲染）
    // ══════════════════════════════════════════════════════════════

    /** GET /api/docs */
    public static function docs(): void
    {
        Auth::guard();
        self::ok(self::buildDocs());
    }

    /**
     * 文档数据源。控制台渲染与文档导出共用这一份，避免两处描述漂移。
     * @return array
     */
    private static function buildDocs(): array
    {
        $base = self::siteBase() . '/api/v1';

        // ── 响应样例 ───────────────────────────────────────────────
        $rPing = <<<'JSON'
{
  "ok": true,
  "data": {
    "time": "2026-12-06 20:12:33",
    "version": "v1",
    "key": { "name": "ci-bot", "scopes": ["read","write"], "is_test": false },
    "server": "UpdateHub"
  }
}
JSON;

        $rProjects = <<<'JSON'
{
  "ok": true,
  "data": {
    "total": 2,
    "limit": 50,
    "offset": 0,
    "projects": [
      {
        "id": 3,
        "name": "桌面客户端",
        "slug": "desktop-client",
        "description": "Windows / macOS 客户端",
        "parent_id": null,
        "is_enabled": true,
        "version_count": 12,
        "live_version": "1.8.2",
        "download_count": 3481,
        "created_at": "2026-10-02 09:14:00"
      }
    ]
  }
}
JSON;

        $rCreate = <<<'JSON'
{
  "ok": true,
  "data": { "id": 14, "name": "安卓端", "slug": "android-app", "created_at": "2026-12-06 20:13:02" }
}
JSON;

        $rVersions = <<<'JSON'
{
  "ok": true,
  "data": {
    "project": { "id": 3, "name": "桌面客户端", "slug": "desktop-client" },
    "total": 2,
    "versions": [
      {
        "id": 88,
        "version": "1.8.2",
        "filename": "desktop-1.8.2.zip",
        "filesize": 18432000,
        "is_live": true,
        "changelog": "- 修复自动更新卡住\n- 提升启动速度",
        "download_url": "https://your-domain.com/dl/desktop-client",
        "created_at": "2026-12-06 18:02:11"
      }
    ]
  }
}
JSON;

        $rUpload = <<<'JSON'
{
  "ok": true,
  "data": {
    "version_id": 91,
    "slug": "desktop-client",
    "version": "1.8.3",
    "is_live": true,
    "filesize": 19005440,
    "filename": "desktop-1.8.3.zip",
    "kept": 10,
    "pruned": 0
  }
}
JSON;

        $rPush = <<<'JSON'
{
  "ok": true,
  "data": { "project_id": 3, "version_id": 91, "version": "1.8.3", "is_live": true }
}
JSON;

        $rDelete = <<<'JSON'
{
  "ok": true,
  "data": { "type": "version", "deleted": 1, "files": 1 }
}
JSON;

        $rExts = <<<'JSON'
{
  "ok": true,
  "data": {
    "allowed": ["zip","tar","gz","tgz","7z","rar","apk"],
    "blocked": ["php","phtml","phar","cgi","pl","jsp","asp","aspx","sh","bat","exe","dll"],
    "strict": false,
    "maxUploadMb": 0,
    "keepVersions": 10
  }
}
JSON;

        $rExtsSet = <<<'JSON'
{
  "ok": true,
  "data": {
    "allowed": ["zip","tar","gz","tgz","7z","rar","apk","dmg","exe"],
    "blocked": ["php","phtml","phar","cgi","pl","jsp","asp","aspx","sh","bat","exe","dll","msi"],
    "added": ["dmg","exe"],
    "removed": [],
    "blockedAdded": ["msi"]
  }
}
JSON;

        // ── 接口清单 ───────────────────────────────────────────────
        $endpoints = [
            [
                'method' => 'GET',
                'path'   => '/ping',
                'scope'  => 'read',
                'desc'   => '健康检查。验证 key 是否有效、API 是否被停用，返回服务器时间与当前 key 信息。',
                'params' => [],
                'example_curl' => self::tpl('curl -s -H "X-Api-Key: $KEY" {BASE}/ping', $base),
                'example_response' => $rPing,
            ],
            [
                'method' => 'GET',
                'path'   => '/projects',
                'scope'  => 'read',
                'desc'   => '列出全部项目（文件夹不计入），附带版本数、当前 live 版本、下载量。支持搜索与分页。',
                'params' => [
                    ['name' => 'q',      'type' => 'string', 'required' => false, 'desc' => '按 name 或 slug 模糊搜索'],
                    ['name' => 'limit',  'type' => 'int',    'required' => false, 'desc' => '每页条数 1..200，默认 50'],
                    ['name' => 'offset', 'type' => 'int',    'required' => false, 'desc' => '偏移量，默认 0'],
                ],
                'example_curl' => self::tpl('curl -s -H "X-Api-Key: $KEY" "{BASE}/projects?q=client&limit=20"', $base),
                'example_response' => $rProjects,
            ],
            [
                'method' => 'POST',
                'path'   => '/projects',
                'scope'  => 'write',
                'desc'   => '创建项目。slug 是全局唯一标识，会出现在下载地址 /dl/{slug} 里，创建后不可重复。',
                'params' => [
                    ['name' => 'name',        'type' => 'string', 'required' => true,  'desc' => '项目名称，最长 128'],
                    ['name' => 'slug',        'type' => 'string', 'required' => true,  'desc' => '标识，/^[a-zA-Z0-9_-]{2,32}$/'],
                    ['name' => 'description', 'type' => 'string', 'required' => false, 'desc' => '项目描述'],
                    ['name' => 'parent_id',   'type' => 'int',    'required' => false, 'desc' => '放入某个文件夹的 id'],
                ],
                'example_curl' => self::tpl(
                    'curl -s -X POST -H "X-Api-Key: $KEY" -H "Content-Type: application/json" \\' . "\n"
                        . '  -d \'{"name":"安卓端","slug":"android-app","description":"Android 客户端"}\' \\' . "\n"
                        . '  {BASE}/projects',
                    $base
                ),
                'example_response' => $rCreate,
            ],
            [
                'method' => 'GET',
                'path'   => '/versions',
                'scope'  => 'read',
                'desc'   => '列出某个项目的全部版本，最新在前。slug 与 project_id 二选一。',
                'params' => [
                    ['name' => 'slug',       'type' => 'string', 'required' => false, 'desc' => '项目标识，与 project_id 二选一'],
                    ['name' => 'project_id', 'type' => 'int',    'required' => false, 'desc' => '项目 id，与 slug 二选一'],
                    ['name' => 'limit',      'type' => 'int',    'required' => false, 'desc' => '最多返回条数 1..500，默认 100'],
                ],
                'example_curl' => self::tpl('curl -s -H "X-Api-Key: $KEY" "{BASE}/versions?slug=desktop-client"', $base),
                'example_response' => $rVersions,
            ],
            [
                'method' => 'POST',
                'path'   => '/upload',
                'scope'  => 'upload',
                'desc'   => '上传版本文件（multipart/form-data）。扩展名与大小按后台的上传策略校验；push=1 时上传完成即刻设为 live。',
                'params' => [
                    ['name' => 'file',      'type' => 'file',   'required' => true,  'desc' => '文件字段，字段名固定为 file'],
                    ['name' => 'slug',      'type' => 'string', 'required' => false, 'desc' => '项目标识，与 project_id 二选一'],
                    ['name' => 'project_id','type' => 'int',    'required' => false, 'desc' => '项目 id，与 slug 二选一'],
                    ['name' => 'version',   'type' => 'string', 'required' => true,  'desc' => '版本号，最长 64'],
                    ['name' => 'changelog', 'type' => 'string', 'required' => false, 'desc' => '更新日志，最长 20000'],
                    ['name' => 'push',      'type' => 'bool',   'required' => false, 'desc' => '1 = 上传后立即设为 live'],
                ],
                'example_curl' => self::tpl(
                    'curl -s -X POST -H "X-Api-Key: $KEY" \\' . "\n"
                        . '  -F "file=@desktop-1.8.3.zip" \\' . "\n"
                        . '  -F "slug=desktop-client" \\' . "\n"
                        . '  -F "version=1.8.3" \\' . "\n"
                        . '  -F "changelog=修复自动更新" \\' . "\n"
                        . '  -F "push=1" \\' . "\n"
                        . '  {BASE}/upload',
                    $base
                ),
                'example_response' => $rUpload,
            ],
            [
                'method' => 'POST',
                'path'   => '/push',
                'scope'  => 'write',
                'desc'   => '把指定版本设为 live（同一项目其余版本自动下线）。version_id 与 version 二选一。',
                'params' => [
                    ['name' => 'slug',       'type' => 'string', 'required' => false, 'desc' => '项目标识，与 project_id 二选一'],
                    ['name' => 'project_id', 'type' => 'int',    'required' => false, 'desc' => '项目 id，与 slug 二选一'],
                    ['name' => 'version_id', 'type' => 'int',    'required' => false, 'desc' => '版本 id，与 version 二选一'],
                    ['name' => 'version',    'type' => 'string', 'required' => false, 'desc' => '版本号，如 1.8.3'],
                ],
                'example_curl' => self::tpl(
                    'curl -s -X POST -H "X-Api-Key: $KEY" -H "Content-Type: application/json" \\' . "\n"
                        . '  -d \'{"slug":"desktop-client","version":"1.8.3"}\' \\' . "\n"
                        . '  {BASE}/push',
                    $base
                ),
                'example_response' => $rPush,
            ],
            [
                'method' => 'POST',
                'path'   => '/delete',
                'scope'  => 'delete',
                'desc'   => '删除版本（连带本地文件）或整项目（级联删子项目与全部版本文件）。不可恢复。',
                'params' => [
                    ['name' => 'type',       'type' => 'string', 'required' => true,  'desc' => 'version 或 project'],
                    ['name' => 'id',         'type' => 'int',    'required' => false, 'desc' => '项目 id（type=project 时用它定位）'],
                    ['name' => 'slug',       'type' => 'string', 'required' => false, 'desc' => '项目标识，与 id 二选一'],
                    ['name' => 'version_id', 'type' => 'int',    'required' => false, 'desc' => '版本 id（type=version）'],
                    ['name' => 'version',    'type' => 'string', 'required' => false, 'desc' => '版本号（type=version，与 version_id 二选一）'],
                ],
                'example_curl' => self::tpl(
                    'curl -s -X POST -H "X-Api-Key: $KEY" -H "Content-Type: application/json" \\' . "\n"
                        . '  -d \'{"type":"version","slug":"desktop-client","version":"1.8.1"}\' \\' . "\n"
                        . '  {BASE}/delete',
                    $base
                ),
                'example_response' => $rDelete,
            ],
            [
                'method' => 'GET',
                'path'   => '/exts',
                'scope'  => 'read',
                'desc'   => '读取当前生效的上传扩展名策略：白名单、黑名单、是否严格模式、体积上限、保留版本数。',
                'params' => [],
                'example_curl' => self::tpl('curl -s -H "X-Api-Key: $KEY" {BASE}/exts', $base),
                'example_response' => $rExts,
            ],
            [
                'method' => 'POST',
                'path'   => '/exts',
                'scope'  => 'write',
                'desc'   => '增量修改扩展名策略。add 追加白名单、remove 从白名单移除、block 追加黑名单。PHP 家族与可执行后缀永远无法进入白名单。',
                'params' => [
                    ['name' => 'add',    'type' => 'array', 'required' => false, 'desc' => '追加到白名单的扩展名，如 ["dmg","msi"]'],
                    ['name' => 'remove', 'type' => 'array', 'required' => false, 'desc' => '从白名单移除的扩展名'],
                    ['name' => 'block',  'type' => 'array', 'required' => false, 'desc' => '追加到黑名单的扩展名'],
                ],
                'example_curl' => self::tpl(
                    'curl -s -X POST -H "X-Api-Key: $KEY" -H "Content-Type: application/json" \\' . "\n"
                        . '  -d \'{"add":["dmg"],"block":["msi"]}\' \\' . "\n"
                        . '  {BASE}/exts',
                    $base
                ),
                'example_response' => $rExtsSet,
            ],
        ];

        // ── 错误码表 ───────────────────────────────────────────────
        $errors = [
            ['code' => 400, 'meaning' => '请求参数不合法',     'detail' => '缺少必填字段、slug 格式错误、扩展名被策略拒绝、版本号缺失或超长。看 error.hint。'],
            ['code' => 401, 'meaning' => '缺少或无效的 API Key', 'detail' => '没带 key、key 不存在、已被撤销、或已过期。检查请求头是否拼写正确。'],
            ['code' => 403, 'meaning' => '权限不足',           'detail' => '当前 key 的 scope 不包含该接口要求的能力，到控制台补授权或换一把 key。'],
            ['code' => 404, 'meaning' => '资源不存在',         'detail' => 'slug / project_id / version_id 找不到，或该项目已被删除。'],
            ['code' => 409, 'meaning' => '资源冲突',           'detail' => '创建项目时 slug 已被占用，换一个标识。'],
            ['code' => 413, 'meaning' => '文件过大',           'detail' => '超过后台设置的单文件上限（max_upload_mb）。0 表示不限制。'],
            ['code' => 429, 'meaning' => '请求过于频繁',       'detail' => '触发站点的访问限流，稍后重试，或把调用方 IP 加进白名单。'],
            ['code' => 500, 'meaning' => '服务器内部错误',     'detail' => '数据库写入失败、落盘失败等。检查服务端错误日志与上传目录权限。'],
            ['code' => 503, 'meaning' => '服务不可用',         'detail' => '管理员在系统设置里关掉了外部 API，或站点处于维护 / 攻击锁定状态。'],
        ];

        // ── 权限说明 ───────────────────────────────────────────────
        $scopeDocs = [];
        foreach (ApiKey::SCOPES as $k => $v) {
            $scopeDocs[] = ['scope' => $k, 'desc' => $v];
        }

        return [
            'base'   => $base,
            'name'   => 'UpdateHub External API',
            'version'=> 'v1',
            'auth'   => [
                'type'    => 'header',
                'headers' => [
                    'X-Api-Key: uh_live_xxx',
                    'Authorization: Bearer uh_live_xxx',
                ],
                'alt_method' => '也接受 ?api_key=uh_live_xxx（仅限调试，不要写进生产脚本）',
                'note'    => 'key 只在创建时显示一次，服务端只存 SHA-256。uh_test_ 前缀是测试态，行为与生产一致，便于在灰度前验证。',
            ],
            'scopes' => $scopeDocs,
            'errors' => $errors,
            'endpoints' => $endpoints,
            'notes' => [
                '所有 POST 请求体请用 application/json；/upload 例外，必须 multipart/form-data。',
                '响应统一为 {ok, data} 或 {ok, error:{code,message,hint}}，不会返回裸数组。',
                'Controller 不写日志表：每次 /api/v1 调用的方法、路径、状态码、耗时、IP、UA 由 Router 自动记录，到「调用日志」页查看。',
            ],
        ];
    }

    /**
     * GET /api/docs/export?format=md|json|postman|all
     * 生成并下载接口文档。只允许登录态访问；文档内不含任何真实密钥。
     */
    public static function exportDocs(): void
    {
        Auth::guard();

        $format = strtolower(trim((string)($_GET['format'] ?? 'md')));
        if (!in_array($format, ['md', 'json', 'postman', 'all'], true)) {
            self::fail(400, '不支持的导出格式', '可选: md / json / postman / all');
            return;
        }

        try {
            $exporter = new \UpdateHub\DocsExport(self::buildDocs());
            $file = $exporter->render($format);
        } catch (\RuntimeException $e) {
            self::fail(500, '生成失败', $e->getMessage());
            return;
        } catch (\Throwable $e) {
            self::fail(500, '生成失败', '服务端内部错误');
            return;
        }

        // 文档里可能含大量中文，文件名用 RFC 5987 编码
        $filename = $file['filename'];
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);

        header('Content-Type: ' . $file['mime']);
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Content-Length: ' . strlen($file['body']));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $file['body'];

        Database::audit('api_docs_export', $format, ['bytes' => strlen($file['body'])]);
    }
    // ══════════════════════════════════════════════════════════════
    //  外部 v1
    // ══════════════════════════════════════════════════════════════

    /** GET /api/v1/ping */
    public static function ping(): void
    {
        $key = self::authV1('read');
        if (!$key) return;

        self::ok([
            'time'    => date('Y-m-d H:i:s'),
            'version' => 'v1',
            'key'     => [
                'name'    => $key['name'],
                'scopes'  => $key['scope_list'],
                'is_test' => (int)$key['is_test'] === 1,
            ],
            'server'  => 'UpdateHub',
        ]);
    }

    /** GET /api/v1/projects */
    public static function listProjects(): void
    {
        $key = self::authV1('read');
        if (!$key) return;

        $q      = trim((string)($_GET['q'] ?? ''));
        $limit  = max(1, min((int)($_GET['limit'] ?? 50), 200));
        $offset = max(0, (int)($_GET['offset'] ?? 0));

        $where  = ['p.is_folder=0'];
        $params = [];
        if ($q !== '') {
            $where[]  = '(p.name LIKE ? OR p.slug LIKE ?)';
            $like     = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        try {
            $pdo = Database::pdo();

            $cnt = $pdo->prepare('SELECT COUNT(*) FROM projects p ' . $whereSql);
            $cnt->execute($params);
            $total = (int)$cnt->fetchColumn();

            // LIMIT/OFFSET 已 intval，直接拼进 SQL（PDO 在 emulate=false 下不吃占位符的 LIMIT）
            $sql = 'SELECT p.id, p.name, p.slug, p.description, p.parent_id, p.is_enabled, p.created_at,
                       (SELECT COUNT(*) FROM versions v WHERE v.project_id=p.id) AS version_count,
                       (SELECT v.version FROM versions v WHERE v.project_id=p.id AND v.is_live=1 ORDER BY v.created_at DESC LIMIT 1) AS live_version,
                       (SELECT COUNT(*) FROM downloads d WHERE d.project_id=p.id) AS download_count
                    FROM projects p ' . $whereSql . '
                    ORDER BY p.name ASC
                    LIMIT ' . $limit . ' OFFSET ' . $offset;
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();
        } catch (\Throwable $e) {
            self::fail(500, '查询项目失败');
            return;
        }

        $site = self::siteBase();
        $out  = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'             => (int)$r['id'],
                'name'           => $r['name'],
                'slug'           => $r['slug'],
                'description'    => (string)($r['description'] ?? ''),
                'parent_id'      => $r['parent_id'] === null ? null : (int)$r['parent_id'],
                'is_enabled'     => (int)$r['is_enabled'] === 1,
                'version_count'  => (int)$r['version_count'],
                'live_version'   => $r['live_version'],
                'download_count' => (int)$r['download_count'],
                'download_url'   => $site . '/dl/' . $r['slug'],
                'created_at'     => $r['created_at'],
            ];
        }

        self::ok([
            'total'    => $total,
            'limit'    => $limit,
            'offset'   => $offset,
            'projects' => $out,
        ]);
    }

    /** POST /api/v1/projects */
    public static function createProject(): void
    {
        $key = self::authV1('write');
        if (!$key) return;

        $b    = self::body();

        if ($b === null) return;
        $name = self::str($b, 'name');
        $slug = self::str($b, 'slug');
        $desc = self::str($b, 'description');

        if ($name === '' || $slug === '') {
            self::fail(400, 'name 与 slug 必填', '参考: {"name":"安卓端","slug":"android-app"}');
            return;
        }
        if (mb_strlen($name) > 128) {
            self::fail(400, '名称最长 128 字符');
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{2,32}$/', $slug)) {
            self::fail(400, 'slug 格式不合法', '只允许字母、数字、下划线、短横线，长度 2-32');
            return;
        }

        $parentId = null;
        if (isset($b['parent_id']) && $b['parent_id'] !== '' && $b['parent_id'] !== null) {
            $parentId = (int)$b['parent_id'];
            $st = Database::pdo()->prepare('SELECT id FROM projects WHERE id=? AND is_folder=1 LIMIT 1');
            $st->execute([$parentId]);
            if (!$st->fetch()) {
                self::fail(400, 'parent_id 指向的文件夹不存在');
                return;
            }
        }

        try {
            $pdo = Database::pdo();
            $dup = $pdo->prepare('SELECT id FROM projects WHERE slug=? LIMIT 1');
            $dup->execute([$slug]);
            if ($dup->fetch()) {
                self::fail(409, 'slug 已被占用', '换一个标识，或用 GET /api/v1/projects?q=' . $slug . ' 查一下');
                return;
            }

            $pdo->prepare('INSERT INTO projects(name, slug, description, parent_id, is_folder) VALUES(?,?,?,?,0)')
                ->execute([$name, $slug, $desc, $parentId]);
            $newId = (int)$pdo->lastInsertId();
        } catch (\PDOException $e) {
            self::fail(409, 'slug 已被占用', '换一个标识重试');
            return;
        } catch (\Throwable $e) {
            self::fail(500, '创建项目失败');
            return;
        }

        Database::audit('api_project_create', $slug, ['id' => $newId, 'key' => $key['name']]);

        self::ok([
            'id'         => $newId,
            'name'       => $name,
            'slug'       => $slug,
            'description'=> $desc,
            'parent_id'  => $parentId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** GET /api/v1/versions */
    public static function listVersions(): void
    {
        $key = self::authV1('read');
        if (!$key) return;

        if (self::str($_GET, 'slug') === '' && self::str($_GET, 'project_id') === '') {
            self::fail(400, '缺少 slug 或 project_id', '示例: /api/v1/versions?slug=desktop-client');
            return;
        }

        $project = self::requireProject($_GET);
        if (!$project) return;

        $limit = max(1, min((int)($_GET['limit'] ?? 100), 500));

        try {
            $st = Database::pdo()->prepare(
                'SELECT id, version, filename, filesize, is_live, changelog, created_at
                 FROM versions WHERE project_id=? ORDER BY created_at DESC, id DESC LIMIT ' . $limit
            );
            $st->execute([$project['id']]);
            $rows = $st->fetchAll();
        } catch (\Throwable $e) {
            self::fail(500, '查询版本失败');
            return;
        }

        $site = self::siteBase();
        $out  = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'           => (int)$r['id'],
                'version'      => $r['version'],
                'filename'     => $r['filename'],
                'filesize'     => (int)$r['filesize'],
                'is_live'      => (int)$r['is_live'] === 1,
                'changelog'    => (string)($r['changelog'] ?? ''),
                'download_url' => $site . '/dl/' . $project['slug'],
                'created_at'   => $r['created_at'],
            ];
        }

        self::ok([
            'project'  => [
                'id'   => (int)$project['id'],
                'name' => $project['name'],
                'slug' => $project['slug'],
            ],
            'total'    => count($out),
            'versions' => $out,
        ]);
    }

    /** POST /api/v1/upload — multipart/form-data */
    public static function upload(): void
    {
        $key = self::authV1('upload');
        if (!$key) return;

        if (!isset($_FILES['file'])) {
            self::fail(400, '没有收到文件', '必须用 multipart/form-data，字段名固定为 file: -F "file=@app.zip"');
            return;
        }
        if ((int)$_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $code = (int)$_FILES['file']['error'];
            self::fail($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE ? 413 : 400, self::uploadErrorText($code));
            return;
        }

        $project = self::resolveProject($_POST);
        if (!$project) {
            self::fail(404, '项目不存在', 'slug 或 project_id 必须指向一个已存在的项目，可用 POST /api/v1/projects 创建');
            return;
        }

        $version = trim((string)($_POST['version'] ?? ''));
        if ($version === '') {
            self::fail(400, 'version 必填', '加上 -F "version=1.8.3"');
            return;
        }
        if (mb_strlen($version) > 64) {
            self::fail(400, 'version 最长 64 字符');
            return;
        }

        $changelog = trim((string)($_POST['changelog'] ?? ''));
        if (mb_strlen($changelog) > 20000) {
            self::fail(400, 'changelog 最长 20000 字符');
            return;
        }

        $doPush = self::truthy($_POST['push'] ?? false);

        $file = $_FILES['file'];
        $origName = (string)($file['name'] ?? '');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        // multipart 字段不走 body()，单独校验编码：GBK 客户端会把中文
        // 塞成非法 UTF-8，落到 MySQL 才炸成 1366，提前拦成 400 更好排查。
        if (!self::guardUtf8([
            'version'   => $version,
            'changelog' => $changelog,
            'filename'  => $origName,
        ])) {
            return;
        }

        // ── 扩展名策略 ────────────────────────────────────────────
        $check = Settings::checkExtension($ext);
        if (empty($check['ok'])) {
            Database::audit('api_upload_reject', $ext, ['reason' => $check['reason'] ?? '', 'name' => $origName]);
            self::fail(400, (string)($check['reason'] ?? '不支持的文件类型'), '到「系统设置 → 上传策略」把该扩展名加入白名单');
            return;
        }

        // ── 体积上限 ──────────────────────────────────────────────
        $policy = Settings::uploadPolicy();
        if ($policy['maxBytes'] > 0 && (int)$file['size'] > $policy['maxBytes']) {
            self::fail(
                413,
                '文件超过上限 ' . round($policy['maxBytes'] / 1048576, 1) . ' MB',
                '到「系统设置 → 上传策略」调整 max_upload_mb，或换更小的包'
            );
            return;
        }

        // ── 落盘 ──────────────────────────────────────────────────
        $dir = self::resolveUploadDir();
        if ($dir === null) {
            self::fail(500, '找不到可写的上传目录', '检查 public/uploads 的权限，或让 data/uploads 可写');
            return;
        }

        $safe = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $origName);
        $dest = $dir . DIRECTORY_SEPARATOR . $safe;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            self::fail(500, '文件保存失败', '目标目录: ' . $dir);
            return;
        }
        @chmod($dest, 0644);

        $pdo = Database::pdo();
        $pruned = 0;
        try {
            $pdo->beginTransaction();

            $pdo->prepare(
                'INSERT INTO versions(project_id, version, filename, filepath, filesize, changelog, is_live)
                 VALUES(?,?,?,?,?,?,0)'
            )->execute([
                $project['id'], $version, $origName, $dest, (int)$file['size'], $changelog,
            ]);
            $versionId = (int)$pdo->lastInsertId();

            if ($doPush) {
                self::makeLive($pdo, (int)$project['id'], $versionId);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (is_file($dest)) @unlink($dest);
            error_log('[UpdateHub api/upload] ' . get_class($e) . ': ' . $e->getMessage());
            self::fail(500, '写入版本记录失败', '版本号 / 文件名 / 更新日志可能含非法字符。检查服务端错误日志定位');
            return;
        }

        // 事务外清理：先取清理前数量，便于在响应里告诉调用方砍掉了几条
        $before = 0;
        try {
            $st = $pdo->prepare('SELECT COUNT(*) FROM versions WHERE project_id=?');
            $st->execute([$project['id']]);
            $before = (int)$st->fetchColumn();
        } catch (\Throwable $e) {}

        try {
            self::cleanOld($pdo, (int)$project['id']);
        } catch (\Throwable $e) {}

        $after = 0;
        try {
            $st = $pdo->prepare('SELECT COUNT(*) FROM versions WHERE project_id=?');
            $st->execute([$project['id']]);
            $after = (int)$st->fetchColumn();
        } catch (\Throwable $e) {}

        $pruned = max(0, $before - $after);

        Database::audit('api_version_upload', $project['slug'], [
            'version_id' => $versionId,
            'version'    => $version,
            'size'       => (int)$file['size'],
            'push'       => $doPush,
            'key'        => $key['name'],
        ]);

        self::ok([
            'version_id' => $versionId,
            'slug'       => $project['slug'],
            'version'    => $version,
            'is_live'    => $doPush,
            'filesize'   => (int)$file['size'],
            'filename'   => $origName,
            'kept'       => $after,
            'pruned'     => $pruned,
        ]);
    }

    /** POST /api/v1/push */
    public static function push(): void
    {
        $key = self::authV1('write');
        if (!$key) return;

        $b = self::body();

        if ($b === null) return;
        $project = self::requireProject($b);
        if (!$project) return;

        $pdo = Database::pdo();
        $versionId = (int)($b['version_id'] ?? 0);
        $version   = self::str($b, 'version');

        if ($versionId <= 0 && $version === '') {
            self::fail(400, '缺少 version_id 或 version', '示例: {"slug":"desktop-client","version":"1.8.3"}');
            return;
        }

        try {
            if ($versionId > 0) {
                $st = $pdo->prepare('SELECT id, version FROM versions WHERE id=? AND project_id=? LIMIT 1');
                $st->execute([$versionId, $project['id']]);
            } else {
                $st = $pdo->prepare('SELECT id, version FROM versions WHERE project_id=? AND version=? ORDER BY created_at DESC, id DESC LIMIT 1');
                $st->execute([$project['id'], $version]);
            }
            $row = $st->fetch();
        } catch (\Throwable $e) {
            self::fail(500, '查询版本失败');
            return;
        }

        if (!$row) {
            self::fail(404, '版本不存在', '用 GET /api/v1/versions?slug=' . $project['slug'] . ' 看有哪些版本');
            return;
        }

        try {
            $pdo->beginTransaction();
            self::makeLive($pdo, (int)$project['id'], (int)$row['id']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            self::fail(500, '推送失败');
            return;
        }

        Database::audit('api_version_push', $project['slug'], [
            'version_id' => (int)$row['id'],
            'version'    => $row['version'],
            'key'        => $key['name'],
        ]);

        self::ok([
            'project_id' => (int)$project['id'],
            'slug'       => $project['slug'],
            'version_id' => (int)$row['id'],
            'version'    => $row['version'],
            'is_live'    => true,
        ]);
    }

    /** POST /api/v1/delete */
    public static function delete(): void
    {
        $key = self::authV1('delete');
        if (!$key) return;

        $b    = self::body();

        if ($b === null) return;
        $type = strtolower(self::str($b, 'type'));

        if ($type !== 'version' && $type !== 'project') {
            self::fail(400, 'type 必须是 version 或 project', '示例: {"type":"version","slug":"app","version":"1.0.0"}');
            return;
        }

        $pdo = Database::pdo();

        // ── 删版本 ────────────────────────────────────────────────
        if ($type === 'version') {
            $versionId = (int)($b['version_id'] ?? 0);
            $version   = self::str($b, 'version');

            if ($versionId <= 0 && $version === '') {
                self::fail(400, '缺少 version_id 或 version');
                return;
            }

            try {
                if ($versionId > 0) {
                    // 允许只给 version_id，不必带项目
                    $st = $pdo->prepare(
                        'SELECT v.id, v.version, v.filepath, v.project_id
                         FROM versions v WHERE v.id=? LIMIT 1'
                    );
                    $st->execute([$versionId]);
                } else {
                    $project = self::requireProject($b);
                    if (!$project) return;
                    $st = $pdo->prepare(
                        'SELECT v.id, v.version, v.filepath, v.project_id
                         FROM versions v WHERE v.project_id=? AND v.version=?
                         ORDER BY v.created_at DESC, v.id DESC LIMIT 1'
                    );
                    $st->execute([$project['id'], $version]);
                }
                $row = $st->fetch();
            } catch (\Throwable $e) {
                self::fail(500, '查询版本失败');
                return;
            }

            if (!$row) {
                self::fail(404, '版本不存在');
                return;
            }

            $files = 0;
            if (!empty($row['filepath']) && is_file($row['filepath'])) {
                if (@unlink($row['filepath'])) $files = 1;
            }

            try {
                $pdo->prepare('DELETE FROM versions WHERE id=?')->execute([$row['id']]);
            } catch (\Throwable $e) {
                self::fail(500, '删除版本记录失败');
                return;
            }

            Database::audit('api_version_delete', (string)$row['project_id'], [
                'version_id' => (int)$row['id'],
                'version'    => $row['version'],
                'key'        => $key['name'],
            ]);

            self::ok([
                'type'    => 'version',
                'id'      => (int)$row['id'],
                'version' => $row['version'],
                'deleted' => 1,
                'files'   => $files,
            ]);
            return;
        }

        // ── 删项目（递归）─────────────────────────────────────────
        $project = self::requireProject($b);
        if (!$project) return;

        $files = 0;
        $versions = 0;
        try {
            $pdo->beginTransaction();
            $files += self::deleteProjectTree($pdo, (int)$project['id'], $versions);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            self::fail(500, '删除项目失败');
            return;
        }

        Database::audit('api_project_delete', $project['slug'], [
            'id' => (int)$project['id'],
            'versions' => $versions,
            'files' => $files,
            'key' => $key['name'],
        ]);

        self::ok([
            'type'     => 'project',
            'slug'     => $project['slug'],
            'deleted'  => 1,
            'versions' => $versions,
            'files'    => $files,
        ]);
    }

    /** 递归删除项目子树，返回删掉的文件数，$versions 累加版本行数。 */
    private static function deleteProjectTree(\PDO $pdo, int $id, int &$versions): int
    {
        $files = 0;

        $kids = $pdo->prepare('SELECT id FROM projects WHERE parent_id=?');
        $kids->execute([$id]);
        foreach ($kids->fetchAll() as $kid) {
            $files += self::deleteProjectTree($pdo, (int)$kid['id'], $versions);
        }

        $vers = $pdo->prepare('SELECT filepath FROM versions WHERE project_id=?');
        $vers->execute([$id]);
        foreach ($vers->fetchAll() as $v) {
            if (!empty($v['filepath']) && is_file($v['filepath'])) {
                if (@unlink($v['filepath'])) $files++;
            }
        }

        $cnt = $pdo->prepare('SELECT COUNT(*) FROM versions WHERE project_id=?');
        $cnt->execute([$id]);
        $versions += (int)$cnt->fetchColumn();

        $pdo->prepare('DELETE FROM versions WHERE project_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM projects WHERE id=?')->execute([$id]);

        return $files;
    }

    /** GET /api/v1/exts */
    public static function exts(): void
    {
        $key = self::authV1('read');
        if (!$key) return;

        $pol = Settings::uploadPolicy();
        $mb  = Settings::getInt('max_upload_mb', (int)($GLOBALS['config']['max_upload_mb'] ?? 0));

        self::ok([
            'allowed'      => $pol['allowed'],
            'blocked'      => $pol['blocked'],
            'strict'       => $pol['strict'],
            'maxUploadMb'  => $mb,
            'maxBytes'     => $pol['maxBytes'],
            'keepVersions' => $pol['keep'],
        ]);
    }

    /** POST /api/v1/exts — 增量修改扩展名策略 */
    public static function setExts(): void
    {
        $key = self::authV1('write');
        if (!$key) return;

        $b = self::body();

        if ($b === null) return;

        $add    = self::toList($b['add'] ?? []);
        $remove = self::toList($b['remove'] ?? []);
        $block  = self::toList($b['block'] ?? []);

        if (!$add && !$remove && !$block) {
            self::fail(400, '没有要改的内容', '至少给一个 add / remove / block 数组');
            return;
        }

        // PHP 家族与可执行后缀一律拒绝进入白名单
        $bad = [];
        foreach ($add as $e) {
            if (self::isHardBlocked($e)) $bad[] = $e;
        }
        if ($bad) {
            self::fail(
                400,
                '不能把这些扩展名加入白名单',
                '被拒绝: ' . implode(', ', $bad) . '。PHP 家族与可执行后缀在系统硬黑名单里，无法放行。'
            );
            return;
        }

        $pol     = Settings::uploadPolicy();
        $allowed = $pol['allowed'];
        $blocked = $pol['blocked'];

        $allowed = array_values(array_unique(array_merge($allowed, $add)));
        $allowed = array_values(array_diff($allowed, $remove));
        $blockedMerged = array_values(array_unique(array_merge($blocked, $block)));

        // 黑名单优先：同一扩展名同时出现时，从白名单抹掉
        $allowed = array_values(array_diff($allowed, $blockedMerged));

        $nAllowed = Settings::normalize('allowed_exts', $allowed);
        if (empty($nAllowed['ok'])) {
            self::fail(400, '白名单校验失败: ' . (string)($nAllowed['error'] ?? ''));
            return;
        }
        $nBlocked = Settings::normalize('blocked_exts', $blockedMerged);
        if (empty($nBlocked['ok'])) {
            self::fail(400, '黑名单校验失败: ' . (string)($nBlocked['error'] ?? ''));
            return;
        }

        try {
            Settings::set('allowed_exts', (string)$nAllowed['value']);
            Settings::set('blocked_exts', (string)$nBlocked['value']);
        } catch (\Throwable $e) {
            self::fail(500, '写入设置失败');
            return;
        }
        Settings::flush();

        // 回读一遍，用真正生效的策略作为响应
        $now = Settings::uploadPolicy();

        Database::audit('api_exts_update', 'upload_policy', [
            'add'    => $add,
            'remove' => $remove,
            'block'  => $block,
            'key'    => $key['name'],
        ]);

        self::ok([
            'allowed'      => $now['allowed'],
            'blocked'      => $now['blocked'],
            'strict'       => $now['strict'],
            'maxUploadMb'  => Settings::getInt('max_upload_mb', (int)($GLOBALS['config']['max_upload_mb'] ?? 0)),
            'keepVersions' => $now['keep'],
            'added'        => array_values(array_intersect($add, $now['allowed'])),
            'removed'      => $remove,
            'blockedAdded' => array_values(array_intersect($block, $now['blocked'])),
        ]);
    }
}

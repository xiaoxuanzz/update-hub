<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;
use UpdateHub\RateLimiter;
use UpdateHub\Controller\SecurityController;

class AuthController
{
    /** POST /api/setup */
    public static function setup(): void
    {
        if (Auth::hasAdmin()) {
            self::json(403, ['error' => 'Already initialized']);
            return;
        }

        // CSRF: a setup POST from a cross-site page must not create the admin.
        if (!\UpdateHub\Csrf::sameOrigin()) {
            self::json(403, ['error' => '跨站请求被拒绝']);
            return;
        }
        $csrf = \UpdateHub\Csrf::verify(false);
        if (!$csrf['ok']) {
            self::json(403, ['error' => $csrf['error'] ?? 'CSRF 校验失败']);
            return;
        }

        $b = self::body();
        $u = trim($b['username'] ?? '');
        $p = $b['password'] ?? '';

        // 如果 JSON 为空，尝试从 POST 表单读取
        if ($u === '' && $p === '') {
            $u = trim($_POST['username'] ?? '');
            $p = $_POST['password'] ?? '';
        }

        if ($u === '' || $p === '' || strlen($p) < 8) {
            self::json(400, [
                'error'   => '用户名必填，密码至少8位',
            ]);
            return;
        }

        try {
            $hash = password_hash($p, PASSWORD_BCRYPT, ['cost' => 12]);
            if ($hash === false) {
                self::json(500, ['error' => '密码处理失败']);
                return;
            }
            Database::pdo()->prepare(
                'INSERT INTO admins(username, password_hash) VALUES(?, ?)'
            )->execute([$u, $hash]);
            self::json(200, ['ok' => true]);
        } catch (\Exception $e) {
            self::json(500, ['error' => '数据库写入失败']);
        }
    }

    /** POST /api/login */
public static function login(): void
{
    try {
        $ip = SecurityController::getClientIp();

        // 1. Rate limit check FIRST (before any other logic).
        // Reads the live settings row, not config.php, so the login throttling
        // numbers edited in 安全中心 actually take effect.
        $cfg = \UpdateHub\Settings::limit('login');
        $max = $cfg['max'];
        $window = $cfg['window'];
        $block = $cfg['block'];

        if (!WhitelistController::isWhitelisted($ip, 'login')) {
            $lim = RateLimiter::check('login:' . $ip, $max, $window, $block);
            if (!$lim['ok']) {
                self::json(429, ['error' => '登录过于频繁，请 ' . $lim['wait'] . ' 秒后重试']);
                return;
            }
        }

        // 2. IP ban check
        if (SecurityController::isBanned($ip)) {
            self::json(403, ['error' => 'IP 已被封禁']);
            return;
        }

        // 3. CSRF Token验证
        if (!\UpdateHub\Csrf::sameOrigin()) {
            self::json(403, ['error' => '跨站请求被拒绝']);
            return;
        }
        $csrf = \UpdateHub\Csrf::verify(false);
        if (!$csrf['ok']) {
            self::json(403, ['error' => $csrf['error'] ?? 'CSRF 校验失败']);
            return;
        }

        // 4. Get input
        $b = self::body();
        $u = trim($b['username'] ?? '');
        $p = $b['password'] ?? '';

        if ($u === '' && $p === '') {
            $u = trim($_POST['username'] ?? '');
            $p = $_POST['password'] ?? '';
        }

        if ($u === '' || $p === '') {
            self::json(400, ['error' => '请输入用户名和密码']);
            return;
        }

        // 5. Verify credentials
        $a = Database::pdo()->prepare('SELECT * FROM admins WHERE username=?');
        $a->execute([$u]);
        $a = $a->fetch(\PDO::FETCH_ASSOC);

        if (!$a || !password_verify($p, $a['password_hash'])) {
            SecurityController::logEvent('failed_login', $ip, ['reason' => 'invalid_credentials', 'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '']);
            SecurityController::autoBan($ip, '多次登录失败');
            $remaining = isset($lim['left']) ? $lim['left'] : $max;
            self::json(401, ['error' => '用户名或密码错误', 'remaining' => $remaining]);
            return;
        }

        Auth::createSession((int)$a['id']);
        self::json(200, ['ok' => true]);

    } catch (\Throwable $e) {
        self::json(500, [
            'error'   => '内部错误',
        ]);
    }
}


    /** GET /api/csrf — hand the current token to the client */
    public static function csrf(): void
    {
        header('Cache-Control: no-store');
        self::json(200, ['token' => \UpdateHub\Csrf::token()]);
    }

    /** POST /api/logout */
    public static function logout(): void
    {
        Auth::logout();
        header('Content-Type: application/json');
        echo '{"ok":true}';
    }

    /**
     * POST /api/change-username — 修改登录用户名。
     *
     * 安全要求：
     *   1. 必须验证当前密码（改用户名等同于改账号身份，不能只靠已登录状态）
     *   2. 校验格式（3-64 字符，字母数字下划线点横线）
     *   3. 与其它管理员重名时拒绝
     *   4. 写入审计日志
     * 改完用户名后当前会话保持有效（会话绑定的是 admin_id，不是用户名）。
     */
    public static function changeUsername(): void
    {
        Auth::guard();

        $b   = self::body();
        $new = trim((string)($b['new_username'] ?? ''));
        $pwd = (string)($b['password'] ?? '');

        if ($new === '' && $pwd === '') {
            $new = trim((string)($_POST['new_username'] ?? ''));
            $pwd = (string)($_POST['password'] ?? '');
        }

        if ($new === '') {
            self::json(400, ['error' => '请输入新用户名']);
            return;
        }
        if ($pwd === '') {
            self::json(400, ['error' => '请输入当前密码以确认身份']);
            return;
        }

        // 格式：3-64 位，字母数字下划线点横线，必须以字母或数字开头
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,63}$/', $new)) {
            self::json(400, ['error' => '用户名需 3-64 位，只能用字母、数字、下划线、点、横线，且以字母或数字开头']);
            return;
        }

        $pdo = Database::pdo();
        $me  = Auth::adminId();
        if ($me === null) { self::json(401, ['error' => '会话已失效']); return; }

        // 当前用户名
        $cur = $pdo->prepare('SELECT username, password_hash FROM admins WHERE id=?');
        $cur->execute([$me]);
        $row = $cur->fetch(\PDO::FETCH_ASSOC);
        if (!$row) { self::json(401, ['error' => '账号不存在']); return; }

        if ($new === (string)$row['username']) {
            self::json(400, ['error' => '新用户名与当前用户名相同']);
            return;
        }

        // 身份确认
        if (!password_verify($pwd, (string)$row['password_hash'])) {
            SecurityController::logEvent('failed_username_change', SecurityController::getClientIp(), [
                'admin' => $row['username'],
                'want'  => $new,
            ]);
            self::json(401, ['error' => '当前密码不正确']);
            return;
        }

        // 重名检查
        $dup = $pdo->prepare('SELECT id FROM admins WHERE username=? AND id<>?');
        $dup->execute([$new, $me]);
        if ($dup->fetch()) {
            self::json(409, ['error' => '该用户名已被占用']);
            return;
        }

        try {
            $pdo->prepare('UPDATE admins SET username=? WHERE id=?')->execute([$new, $me]);
        } catch (\PDOException $e) {
            // 唯一索引冲突（并发时可能发生）
            self::json(409, ['error' => '该用户名已被占用']);
            return;
        }

        Database::audit('username_change', 'admin:' . $me, [
            'from' => (string)$row['username'],
            'to'   => $new,
        ]);

        self::json(200, ['ok' => true, 'username' => $new]);
    }
    /** POST /api/change-password */
    public static function changePassword(): void
    {
        Auth::guard();
        $b = self::body();
        $old = $b['old_password'] ?? '';
        $np = $b['new_password'] ?? '';

        if ($old === '' && $np === '') {
            $old = $_POST['old_password'] ?? '';
            $np = $_POST['new_password'] ?? '';
        }

        if ($old === '' || strlen($np) < 8) {
            self::json(400, ['error' => 'Fill all fields, new pw >= 8']);
            return;
        }

        $a = Database::pdo()->prepare('SELECT password_hash FROM admins WHERE id=?');
        $a->execute([Auth::adminId()]);
        $a = $a->fetch(\PDO::FETCH_ASSOC);
        if (!$a) { self::json(401, ['error' => '账号不存在']); return; }

        if (!password_verify($old, $a['password_hash'])) {
            SecurityController::logEvent('failed_password_change', SecurityController::getClientIp(), [
                'admin' => Auth::username(),
            ]);
            self::json(401, ['error' => 'Wrong old password']);
            return;
        }

        $hash = password_hash($np, PASSWORD_BCRYPT, ['cost' => 12]);
        Database::pdo()->prepare('UPDATE admins SET password_hash=? WHERE id=?')
            ->execute([$hash, Auth::adminId()]);

        // Password rotation invalidates every other session for this admin.
        $pdo = Database::pdo();
        $cur = $_COOKIE['uh_token'] ?? '';
        $keep = null;
        if ($cur !== '') {
            $tok = Auth::decryptPublic($cur);
            if ($tok !== null) $keep = hash('sha256', $tok);
        }
        if ($keep !== null) {
            $pdo->prepare('DELETE FROM sessions WHERE admin_id=? AND token_hash<>?')
                ->execute([Auth::adminId(), $keep]);
        } else {
            $pdo->prepare('DELETE FROM sessions WHERE admin_id=?')->execute([Auth::adminId()]);
        }

        \UpdateHub\Csrf::rotate();
        Database::audit('password_change', 'admin:' . Auth::adminId(), []);
        self::json(200, ['ok' => true]);
    }

    // ── 工具方法 ──

    private static function body(): array
    {
        $r = \UpdateHub\Request::json();
        if (!$r['ok']) {
            self::json(400, ['error' => (string)$r['error']]);
            exit; // 已输出响应，终止，避免调用方再输出一次
        }
        return $r['data'];
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

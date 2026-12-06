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
        $raw = file_get_contents('php://input');
        if (empty($raw)) return [];
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}

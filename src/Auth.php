<?php
namespace UpdateHub;

class Auth
{
    private static ?int $aid = null;
    private static ?string $auser = null;

    public static function check(): bool
    {
        $raw = $_COOKIE['uh_token'] ?? '';
        if ($raw === '') return false;
        $token = self::decrypt($raw);
        if ($token === null) return false;
        $hash = hash('sha256', $token);
        $stmt = Database::pdo()->prepare(
            "SELECT s.*, a.username, a.id AS aid
             FROM sessions s
             JOIN admins a ON a.id = s.admin_id
             WHERE s.token_hash = ? AND s.expires_at > NOW()"
        );
        $stmt->execute([$hash]);
        $s = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$s) return false;
        // IP 绑定：cookie 只能来自创建它的地址。
        //
        // 但「本机回环」必须视为同一来源：浏览器用 localhost 访问时
        // REMOTE_ADDR 是 ::1，用 127.0.0.1 访问时是 127.0.0.1。
        // 严格比较会让用户在这两个写法之间切换时被判定为「会话被盗」并登出，
        // 表现就是随机掉登录、页面停在加载中。
        $reqIp  = Net::normalize($_SERVER['REMOTE_ADDR'] ?? '');
        $sessIp = Net::normalize((string)($s['ip'] ?? ''));
        if ($sessIp !== '' && $sessIp !== $reqIp
            && !(self::isLoopback($sessIp) && self::isLoopback($reqIp))) {
            // 真正的跨地址使用：删会话并拒绝
            $stmt2 = Database::pdo()->prepare('DELETE FROM sessions WHERE id=?');
            $stmt2->execute([$s['id']]);
            return false;
        }
        self::$aid = (int)$s['aid'];
        self::$auser = $s['username'];
        return true;
    }

    /** 是否本机回环地址（127.0.0.0/8、::1、localhost 解析结果）。 */
    public static function isLoopback(string $ip): bool
    {
        $ip = Net::normalize($ip);
        if ($ip === '' ) return false;
        if ($ip === '::1' || $ip === 'localhost') return true;
        return strpos($ip, '127.') === 0;
    }

    public static function adminId(): ?int
    {
        return self::$aid;
    }

    public static function username(): ?string
    {
        return self::$auser;
    }

    public static function guard(): void
    {
        if (!self::check()) {
            header('Location: /login');
            exit;
        }
    }

    public static function guestOrRedirect(): void
    {
        if (self::check()) {
            header('Location: /dashboard');
            exit;
        }
    }

    public static function hasAdmin(): bool
    {
        return (bool)Database::pdo()->query('SELECT 1 FROM admins LIMIT 1')->fetch();
    }

    public static function createSession(int $adminId): string
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $ttl = $GLOBALS['config']['token_ttl'] ?? 86400;
        $exp = date('Y-m-d H:i:s', time() + $ttl);
        $ip = \UpdateHub\Net::normalize($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);

        // Drop expired leftovers for this admin before issuing a new one.
        try {
            self::pdo()->prepare('DELETE FROM sessions WHERE expires_at < NOW()')->execute();
        } catch (\Throwable $e) {}

        self::pdo()->prepare(
            'INSERT INTO sessions(admin_id, token_hash, ip, user_agent, expires_at) VALUES(?,?,?,?,?)'
        )->execute([$adminId, $hash, $ip, $ua, $exp]);

        $encrypted = self::encrypt($token);
        setcookie('uh_token', $encrypted, [
            'expires'  => time() + $ttl,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);

        // New privilege level → new CSRF token, and a fresh session id.
        \UpdateHub\Csrf::rotate();
        return $token;
    }

    public static function logout(): void
    {
        $raw = $_COOKIE['uh_token'] ?? '';
        if ($raw) {
            $token = self::decrypt($raw);
            if ($token !== null) {
                self::pdo()->prepare('DELETE FROM sessions WHERE token_hash=?')
                    ->execute([hash('sha256', $token)]);
            }
        }
        setcookie('uh_token', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        \UpdateHub\Csrf::rotate();
    }

    private static function pdo(): \PDO
    {
        return Database::pdo();
    }

    private static function encryptionKey(): string
    {
        // Use config key if set (and not the placeholder)
        $cfg = $GLOBALS['config']['encryption_key'] ?? '';
        if ($cfg !== '' && $cfg !== 'CHANGE_ME_TO_A_RANDOM_64_CHAR_HEX_STRING') {
            return $cfg;
        }
        // Otherwise auto-generate and persist to data dir
        $keyFile = ($GLOBALS['config']['data_dir'] ?? dirname(__DIR__) . '/data') . '/auth_key';
        if (file_exists($keyFile)) {
            return trim(file_get_contents($keyFile));
        }
        $key = bin2hex(random_bytes(32));
        @file_put_contents($keyFile, $key, LOCK_EX);
        return $key;
    }

    /**
     * 加密并编码为 **cookie 安全**的字符串。
     *
     * 早期用 base64_encode，会产出 '+' '/' '=' 三个字符：
     *   - '+' 在 cookie 传输中会被解码成空格
     *   - '/' 在部分中间件/网关里会被改写
     *   - '=' 是 cookie 的键值分隔符，容易截断
     * 后果是会话时好时坏：用户随机被踢回登录页、页面停在加载中。
     * 这里改用 base64url（- 和 _，去掉补位 =），只用 A-Za-z0-9-_。
     */
    private static function encrypt(string $data): string
    {
        $key = self::encryptionKey();
        $iv  = random_bytes(16);
        $enc = openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return self::b64urlEncode($iv . $enc);
    }

    private static function decrypt(string $payload): ?string
    {
        $key = self::encryptionKey();

        // 先按 base64url 解；解不出来再回退旧 base64（兼容已发出的旧 cookie）。
        $decoded = self::b64urlDecode($payload);
        if ($decoded === null) {
            $decoded = base64_decode($payload, true);
        }
        if ($decoded === false || $decoded === null || strlen($decoded) < 32) return null;

        $iv  = substr($decoded, 0, 16);
        $enc = substr($decoded, 16);
        $res = openssl_decrypt($enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $res === false ? null : $res;
    }

    /** base64url：把 +/ 换成 -_，并去掉补位 =。cookie 里最安全的字符集。 */
    private static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $s): ?string
    {
        if ($s === '' || !preg_match('/^[A-Za-z0-9\-_]+$/', $s)) return null;
        $b = strtr($s, '-_', '+/');
        $pad = strlen($b) % 4;
        if ($pad) $b .= str_repeat('=', 4 - $pad);
        $d = base64_decode($b, true);
        return $d === false ? null : $d;
    }

    /** Public wrapper used by the password-change flow to keep the current token. */
    public static function decryptPublic(string $payload): ?string
    {
        return self::decrypt($payload);
    }

    /** Public wrapper so tooling (tests/render_check.php) can mint a cookie. */
    public static function encryptPublic(string $data): string
    {
        return self::encrypt($data);
    }
}
